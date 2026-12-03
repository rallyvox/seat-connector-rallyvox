<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Support;

use RallyVox\Seat\Connector\Api\ApiClient;
use RallyVox\Seat\Connector\Api\ApiException;

/**
 * 把「每位成员期望持有的集合」攒起来,一次性按 100 人/批走 /api/v1/members/sync-batch,
 * 并对失去全部集合(或命中黑名单集合)的成员按 Kick Mode 处置。
 *
 * 不依赖 Laravel / SeAT:SeAT 侧的资料与日志都经 Directory 接口。
 */
final class PolicyBatch
{
    // 每次冲刷最多发起的移出请求数(每次 1 个请求),给 60 次/分钟的限流留余量;剩下的下一轮接着处理
    public const MAX_REMOVALS = 40;

    /** @var array<string, string[]> 成员 id => 期望持有的集合 id */
    private array $queue = [];

    public function __construct(
        private readonly ApiClient $api,
        private readonly Settings $settings,
        private readonly Directory $directory,
    ) {
    }

    /** @param string[] $setIds */
    public function queue(string $memberId, array $setIds): void
    {
        $this->queue[$memberId] = array_values($setIds);
    }

    public function pending(): int
    {
        return count($this->queue);
    }

    /**
     * 组装一条同步参数;$access 为 null 表示没有任何权限,降为游客并清空权限组。
     *
     * @param  array{externalId: string, name: string, identities: ?array}  $profile
     */
    public static function payload(array $profile, ?array $access): array
    {
        // identities 为 null(SeAT 账号下已没有角色)时不带这个字段,服务端保留原有的角色清单
        return [
            'provider'   => 'eve',
            'externalId' => $profile['externalId'],
            'name'       => $profile['name'],
        ] + ($profile['identities'] === null ? [] : ['identities' => $profile['identities']])
          + ($access ?? ['role' => 'guest', 'scope' => null, 'groups' => []]);
    }

    /**
     * 提交队列里的全部成员。单条失败只记日志,不中断其余成员。
     *
     * @return array{synced: int, failed: int, removed: int, banned: int, deferred: int, members: array<string, array>, gone: string[], relinked: array<string, string>}
     */
    public function flush(): array
    {
        $report = ['synced' => 0, 'failed' => 0, 'removed' => 0, 'banned' => 0, 'deferred' => 0, 'members' => [], 'gone' => [], 'relinked' => []];
        $payloads = $owners = $removals = [];

        foreach ($this->queue as $id => $sets) {
            // 没有关联 SeAT 账号的成员(本地注册的、别的系统建的)一律不动
            if (($profile = $this->directory->profile($id)) === null) {
                continue;
            }

            $blacklisted = $this->settings->syncBlacklist && in_array(SetMapper::BLACKLIST, $sets, true);
            $access = $blacklisted ? null : SetMapper::resolve(array_values(array_diff($sets, [SetMapper::BLACKLIST])));

            // 要移出的人也先随批降为游客:就算移出请求被限流推到下一轮,权限也已当场收回
            if ($blacklisted || ($access === null && $this->settings->kickMode !== 'demote_guest')) {
                $removals[$id] = $blacklisted || $this->settings->kickMode === 'ban';
            }

            $payloads[] = self::payload($profile, $access);
            $owners[] = $id;
        }

        $this->queue = [];

        foreach ($this->api->syncBatch($payloads) as $result) {
            $id = $owners[$result['index']];

            if (! $result['ok']) {
                $report['failed']++;
                // 已在 RallyVox 黑名单里时成员本就不在社区,不必再移出;其余失败(冲突、参数)仍照常移出
                if ($result['code'] === 'err.banned') {
                    unset($removals[$id]);
                }
                $this->directory->log('error', sprintf('Unable to sync %s: %s (%s).', $payloads[$result['index']]['name'], $result['error'], $result['code']));

                continue;
            }

            $report['synced']++;
            $member = $result['member'];

            // OW / VP / MA 受 RallyVox 保护,不能被外部接口移出
            if (($result['protected'] ?? false) && isset($removals[$id])) {
                unset($removals[$id]);
                $this->directory->log('warning', sprintf('%s lost all access in SeAT but is a protected OW / VP / MA in RallyVox; handle it manually.', $member['name']));
            }

            // 主角色换成了 RallyVox 不认识的角色时服务端会另建一个成员:改关联到新成员,并移出旧的
            // (本来就要移出的,新旧两个都按同样的方式移出)
            if ($member['id'] !== $id) {
                $report['relinked'][$id] = $member['id'];

                if (isset($removals[$id])) {
                    $removals[$member['id']] = $removals[$id];
                } else {
                    $removals[$id] = false;
                }
            }

            $report['members'][$member['id']] = $member;
        }

        foreach ($removals as $id => $ban) {
            if ($report['removed'] + $report['banned'] >= self::MAX_REMOVALS) {
                $report['deferred']++;

                continue;
            }

            try {
                $this->api->removeMember($id, $ban, $ban ? 'SeAT' : '');
            } catch (ApiException $e) {
                if ($e->is('err.botRate')) {
                    $report['deferred']++;

                    continue;
                }

                if (! $e->is('err.memberMissing')) {
                    $report['failed']++;
                    $this->directory->log('error', sprintf('Unable to remove member %s: %s (%s).', $id, $e->getMessage(), $e->errorCode));

                    continue;
                }
            }

            $report[$ban ? 'banned' : 'removed']++;
            $report['gone'][] = $id;
            unset($report['members'][$id]);
        }

        if ($report['deferred'] > 0) {
            $this->directory->log('warning', sprintf('%d removal(s) postponed to the next run to stay under the rate limit; those members are already demoted to guest.', $report['deferred']));
        }

        return $report;
    }
}
