<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Support;

/**
 * RallyVox 的「横向权限组 + 马甲」与 SeAT Connector「集合(Set)」之间的换算。
 *
 * 集合 id:
 *   group:<组 id>      横向权限组(可多选叠加,互不隶属)
 *   role:member        普通成员
 *   role:vip           VIP
 *   role:ca:<频道 id>  子频道管理员(仅顶级子频道)
 *   role:ca2:<频道 id> 二级子频道管理员(仅二级频道)
 *   blacklist          黑名单(开启 Sync Blacklist 才有;命中即踢出并拉黑)
 */
final class SetMapper
{
    public const BLACKLIST = 'blacklist';

    // 马甲阶梯,从高到低;同时命中多个 role:* 时取最靠前的
    private const LADDER = ['ca', 'ca2', 'vip', 'member'];

    /**
     * 把 GET /api/v1/meta 映射成集合清单,名称语言跟随社区默认语言。
     *
     * @return array<string, string> 集合 id => 集合名称
     */
    public static function fromMeta(array $meta, bool $blacklist = false): array
    {
        $zh = str_starts_with($meta['guild']['lang'] ?? '', 'zh');
        $roleNames = array_column($meta['roles'], $zh ? 'name' : 'nameEn', 'id');
        $sets = [];

        foreach ($meta['groups'] as $group) {
            $sets['group:' . $group['id']] = ($zh ? '权限组 — ' : 'Group — ') . $group['name'];
        }

        $sets['role:member'] = $roleNames['member'];
        $sets['role:vip'] = $roleNames['vip'];

        foreach ($meta['rooms'] as $room) {
            $role = $room['parent'] === null ? 'ca' : 'ca2';
            $sets[sprintf('role:%s:%s', $role, $room['id'])] = sprintf('%s — %s', $roleNames[$role], $room['name']);
        }

        if ($blacklist) {
            $sets[self::BLACKLIST] = $zh ? '黑名单 — 命中即踢出并拉黑' : 'Blacklist — kick and ban on match';
        }

        return $sets;
    }

    /**
     * 成员当前持有的集合(按 /api/v1/members 的一条记录算)。
     * 游客与受保护的 OW / VP / MA 不对应任何 role:* 集合。
     *
     * @return string[]
     */
    public static function memberSets(array $member): array
    {
        $sets = array_map(fn ($id) => 'group:' . $id, $member['groups'] ?? []);

        if (in_array($member['role'], ['member', 'vip'], true)) {
            $sets[] = 'role:' . $member['role'];
        } elseif (in_array($member['role'], ['ca', 'ca2'], true)) {
            $sets[] = sprintf('role:%s:%s', $member['role'], $member['scope']);
        }

        return $sets;
    }

    /**
     * 把一组集合 id 合成为同步参数:全部 group:* 合集进 groups;role:* 按阶梯取最高;
     * 只命中 group:* 时默认 member。一个集合都没有时返回 null(交给 Kick Mode 处置)。
     *
     * @param  string[]  $setIds
     * @return array{role: string, scope: ?string, groups: string[]}|null
     */
    public static function resolve(array $setIds): ?array
    {
        if ($setIds === []) {
            return null;
        }

        sort($setIds);
        $groups = [];
        $best = ['role' => 'member', 'scope' => null];
        $bestRank = array_search('member', self::LADDER, true);

        foreach ($setIds as $id) {
            [$kind, $value, $scope] = explode(':', $id, 3) + [null, null, null];
            $rank = array_search($value, self::LADDER, true);

            if ($kind === 'group') {
                $groups[] = $value;
            } elseif ($kind === 'role' && $rank !== false && $rank < $bestRank) {
                $best = ['role' => $value, 'scope' => $scope];
                $bestRank = $rank;
            }
        }

        return $best + ['groups' => array_values(array_unique($groups))];
    }
}
