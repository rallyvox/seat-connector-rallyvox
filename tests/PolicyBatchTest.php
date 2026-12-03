<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use RallyVox\Seat\Connector\Support\PolicyBatch;
use RallyVox\Seat\Connector\Support\SetMapper;
use RallyVox\Seat\Connector\Support\Settings;

class PolicyBatchTest extends TestCase
{
    private FakeDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new FakeDirectory();
    }

    private function batch(array $responses, string $kickMode = 'kick', bool $syncBlacklist = false): PolicyBatch
    {
        return new PolicyBatch($this->api($responses), new Settings(self::BASE, self::TOKEN, kickMode: $kickMode, syncBlacklist: $syncBlacklist), $this->directory);
    }

    public function testFiveHundredMembersNeedOnlyFiveRequests(): void
    {
        $batch = $this->batch(array_fill(0, 5, self::batchReply()));

        foreach (range(1, 500) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, ['role:member', 'group:g-super']);
        }

        $report = $batch->flush();

        // 500 人全量同步 = 5 次 sync-batch,不撞 60 次/分钟
        $this->assertSame(array_fill(0, 5, 'POST /api/v1/members/sync-batch'), $this->allSent());
        $this->assertCount(100, $this->body(4)['members']);
        $this->assertSame(500, $report['synced']);
        $this->assertSame(0, $report['failed'] + $report['removed'] + $report['banned']);
        $this->assertSame(0, $batch->pending());
    }

    public function testPayloadCarriesRoleGroupsNicknameAndIdentities(): void
    {
        $this->directory->link('m9001', '[ALPHA] Xerxes');
        $batch = $this->batch([self::batchReply()]);

        $batch->queue('m9001', ['group:g-super', 'role:vip', 'group:g-scout', 'role:member']);
        $batch->flush();

        $this->assertSame([
            'provider'   => 'eve',
            'externalId' => '9001',
            'name'       => '[ALPHA] Xerxes',
            'identities' => [['provider' => 'eve', 'id' => '9001', 'name' => '[ALPHA] Xerxes', 'main' => true]],
            'role'       => 'vip',
            'scope'      => null,
            'groups'     => ['g-scout', 'g-super'],
        ], $this->body(0)['members'][0]);
    }

    public function testMembersWithoutSeatAccountAreLeftAlone(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply()]);

        $batch->queue('m1', ['role:member']);
        // m2 是本地注册的成员,没有关联 SeAT 账号:就算没有任何集合也不能踢
        $batch->queue('m2', []);
        $batch->flush();

        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(['1'], array_column($this->body(0)['members'], 'externalId'));
    }

    public function testKickModeDemoteGuestKeepsTheAccount(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply()], 'demote_guest');

        $batch->queue('m1', []);
        $report = $batch->flush();

        // 只随批降为游客并清空权限组,不发 DELETE
        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(['guest', []], [$this->body(0)['members'][0]['role'], $this->body(0)['members'][0]['groups']]);
        $this->assertSame(0, $report['removed'] + $report['banned']);
        $this->assertSame('guest', $report['members']['m1']['role']);
    }

    public function testKickModeKickRemovesAfterDemotingInTheSameBatch(): void
    {
        $this->directory->link('m1')->link('m2');
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true])], 'kick');

        $batch->queue('m1', ['role:member']);
        $batch->queue('m2', []);
        $report = $batch->flush();

        // 退团的人先随批降为游客(权限当场收回),再踢出;不带 ban
        $this->assertSame(['POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/m2'], $this->allSent());
        $this->assertSame('guest', $this->body(0)['members'][1]['role']);
        $this->assertSame([1, 0], [$report['removed'], $report['banned']]);
        $this->assertSame(['m2'], $report['gone']);
        $this->assertArrayNotHasKey('m2', $report['members']);
        $this->assertArrayHasKey('m1', $report['members']);
    }

    public function testKickModeBanRemovesAndBlacklists(): void
    {
        $this->directory->link('m2');
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true, 'ban' => ['id' => 'b1']])], 'ban');

        $batch->queue('m2', []);
        $report = $batch->flush();

        $this->assertSame('DELETE /api/v1/members/m2?ban=1&reason=SeAT', $this->sent(1));
        $this->assertSame([0, 1], [$report['removed'], $report['banned']]);
    }

    public function testSingleFailuresAreLoggedAndDoNotStopTheBatch(): void
    {
        $this->directory->link('m1')->link('m2')->link('m3')->link('m4');
        $batch = $this->batch([self::batchReply([
            1 => ['ok' => false, 'status' => 409, 'code' => 'err.eveBoundOther', 'error' => '这个外部角色已绑定到其他成员。'],
            2 => ['ok' => false, 'status' => 403, 'code' => 'err.banned', 'error' => '已在黑名单。'],
        ])]);

        foreach (['m1', 'm2', 'm3', 'm4'] as $id) {
            $batch->queue($id, ['role:member']);
        }

        $report = $batch->flush();

        $this->assertSame([2, 2], [$report['synced'], $report['failed']]);
        $this->assertSame(['m1', 'm4'], array_keys($report['members']));

        $errors = $this->directory->messages('error');
        $this->assertCount(2, $errors);
        $this->assertStringContainsString('err.eveBoundOther', $errors[0]);
        $this->assertStringContainsString('err.banned', $errors[1]);
    }

    public function testAlreadyBannedMemberIsNotRemovedAgain(): void
    {
        $this->directory->link('m1')->link('m2');
        $batch = $this->batch([
            self::batchReply([
                0 => ['ok' => false, 'status' => 403, 'code' => 'err.banned', 'error' => '已在黑名单。'],
                1 => ['ok' => false, 'status' => 409, 'code' => 'err.eveBoundOther', 'error' => '冲突。'],
            ]),
            self::json(['ok' => true]),
        ], 'kick');

        $batch->queue('m1', []);
        $batch->queue('m2', []);
        $batch->flush();

        // m1 已在 RallyVox 黑名单(本就不在社区)不再移出;m2 降级失败但人还在,照常踢出
        $this->assertSame(['POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/m2'], $this->allSent());
    }

    public function testProtectedRolesAreNeverRemoved(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply([0 => ['protected' => true, 'member' => self::member('m1', 'owner')]])], 'ban');

        $batch->queue('m1', []);
        $report = $batch->flush();

        // OW / VP / MA:服务端保留原身份(protected: true),插件不发 DELETE,只记一条警告
        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(0, $report['removed'] + $report['banned']);
        $this->assertCount(1, $this->directory->messages('warning'));
        $this->assertStringContainsString('protected', $this->directory->messages('warning')[0]);
    }

    public function testProtectedRoleErrorOnRemovalIsLoggedNotFatal(): void
    {
        $this->directory->link('m1')->link('m2');
        $batch = $this->batch([self::batchReply(), self::error(403, 'err.botProtectedRole'), self::json(['ok' => true])], 'kick');

        $batch->queue('m1', []);
        $batch->queue('m2', []);
        $report = $batch->flush();

        $this->assertSame([1, 1], [$report['removed'], $report['failed']]);
        $this->assertStringContainsString('err.botProtectedRole', $this->directory->messages('error')[0]);
    }

    public function testBlacklistSetBansEvenInDemoteMode(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true, 'ban' => ['id' => 'b1']])], 'demote_guest', true);

        // 命中黑名单集合时,哪怕同时还命中成员集合也一律踢出并拉黑
        $batch->queue('m1', ['role:member', SetMapper::BLACKLIST]);
        $report = $batch->flush();

        $this->assertSame('guest', $this->body(0)['members'][0]['role']);
        $this->assertSame('DELETE /api/v1/members/m1?ban=1&reason=SeAT', $this->sent(1));
        $this->assertSame(1, $report['banned']);
    }

    public function testBlacklistSetIsIgnoredWhenSyncBlacklistIsOff(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply()], 'kick', false);

        $batch->queue('m1', ['role:member', SetMapper::BLACKLIST]);
        $batch->flush();

        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame('member', $this->body(0)['members'][0]['role']);
    }

    public function testRemovalsStopAtRateLimitAndAreReportedAsPostponed(): void
    {
        $this->directory->link('m1')->link('m2')->link('m3');
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true]), self::error(429, 'err.botRate'), self::error(429, 'err.botRate')], 'kick');

        foreach (['m1', 'm2', 'm3'] as $id) {
            $batch->queue($id, []);
        }

        $report = $batch->flush();

        // 被限流的人已随批降为游客,留到下一轮再踢
        $this->assertSame([1, 2, 0], [$report['removed'], $report['deferred'], $report['failed']]);
        $this->assertStringContainsString('postponed', $this->directory->messages('warning')[0]);
    }

    public function testRemovalsAreCappedPerRun(): void
    {
        $count = PolicyBatch::MAX_REMOVALS + 5;
        $batch = $this->batch([self::batchReply(), ...array_fill(0, PolicyBatch::MAX_REMOVALS, self::json(['ok' => true]))], 'kick');

        foreach (range(1, $count) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        $this->assertSame([PolicyBatch::MAX_REMOVALS, 5], [$report['removed'], $report['deferred']]);
        $this->assertCount(1 + PolicyBatch::MAX_REMOVALS, $this->history);
    }

    public function testMemberAlreadyGoneCountsAsRemoved(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::batchReply(), self::error(404, 'err.memberMissing')], 'kick');

        $batch->queue('m1', []);
        $report = $batch->flush();

        $this->assertSame([1, 0], [$report['removed'], $report['failed']]);
    }

    public function testNewMemberCreatedForChangedMainIsRelinkedAndOldOneRemoved(): void
    {
        // SeAT 里关联的是 old-7,但主角色换成了 RallyVox 不认识的角色,服务端另建了成员 m7
        $this->directory->profiles['old-7'] = ['externalId' => '7', 'name' => 'Pilot 7', 'identities' => [['provider' => 'eve', 'id' => '7', 'name' => 'Pilot 7', 'main' => true]]];
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true])], 'kick');

        $batch->queue('old-7', ['role:member']);
        $report = $batch->flush();

        $this->assertSame(['old-7' => 'm7'], $report['relinked']);
        $this->assertSame('DELETE /api/v1/members/old-7', $this->sent(1));
        $this->assertSame(['m7'], array_keys($report['members']));
    }

    public function testIdentitiesAreOmittedWhenSeatAccountHasNoCharacterLeft(): void
    {
        $this->directory->profiles['m1'] = ['externalId' => '1', 'name' => 'Pilot 1', 'identities' => null];
        $batch = $this->batch([self::batchReply()], 'demote_guest');

        $batch->queue('m1', []);
        $batch->flush();

        // 不带 identities 字段,服务端保留原有角色清单
        $this->assertArrayNotHasKey('identities', $this->body(0)['members'][0]);
    }
}
