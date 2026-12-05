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

    private function batch(array $responses, string $kickMode = 'kick', bool $syncBlacklist = false, int $removalGuard = Settings::REMOVAL_GUARD): PolicyBatch
    {
        return new PolicyBatch($this->api($responses), new Settings(self::BASE, self::TOKEN, kickMode: $kickMode, syncBlacklist: $syncBlacklist, removalGuard: $removalGuard), $this->directory);
    }

    /** 登记 $count 个只持 role:member 的正常成员(id 从 m1001 起),给熔断比例垫底 */
    private function queueHealthy(PolicyBatch $batch, int $count): void
    {
        foreach (range(1001, 1000 + $count) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, ['role:member']);
        }
    }

    public function testFiveHundredMembersNeedFiveBatchesAndOneMetaCheck(): void
    {
        $batch = $this->batch([self::json(self::meta()), ...array_fill(0, 5, self::batchReply())]);

        foreach (range(1, 500) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, ['role:member', 'group:g-super']);
        }

        $report = $batch->flush();

        // 500 人全量同步 = 1 次 /meta 核对 + 5 次 sync-batch,不撞 60 次/分钟
        $this->assertSame(['GET /api/v1/meta', ...array_fill(0, 5, 'POST /api/v1/members/sync-batch')], $this->allSent());
        $this->assertCount(100, $this->body(5)['members']);
        $this->assertSame(500, $report['synced']);
        $this->assertSame(0, $report['failed'] + $report['removed'] + $report['banned']);
        $this->assertSame(0, $batch->pending());
    }

    public function testPayloadCarriesRoleGroupsNicknameAndIdentities(): void
    {
        $this->directory->link('m9001', '[ALPHA] Xerxes');
        $batch = $this->batch([self::json(self::meta()), self::batchReply()]);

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
        ], $this->body(1)['members'][0]);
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
        // 45 人全部失权会触发移出熔断;这里关掉熔断,单看每轮 40 人的限流上限
        $batch = $this->batch([self::batchReply(), ...array_fill(0, PolicyBatch::MAX_REMOVALS, self::json(['ok' => true]))], 'kick', removalGuard: 0);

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

    public function testRemovalLimitIsTwentyPercentButNeverBelowFive(): void
    {
        $settings = new Settings(self::BASE, self::TOKEN);

        $this->assertSame([5, 5, 5, 6, 6, 100], array_map(fn (int $managed) => $settings->removalLimit($managed), [0, 1, 25, 26, 30, 500]));
        $this->assertSame(15, (new Settings(self::BASE, self::TOKEN, removalGuard: 50))->removalLimit(30));
        $this->assertNull((new Settings(self::BASE, self::TOKEN, removalGuard: 0))->removalLimit(30));
    }

    /**
     * 30 名受管成员里 7 人失权(上限 max(5, ceil(30 × 20%)) = 6):这 7 人整轮不动——不进批次(不降级)、不 DELETE;
     * 其余 23 人照常同步,并记一条错误日志。
     */
    public function testRemovalGuardHoldsEveryoneWhoWouldLoseAccess(): void
    {
        $batch = $this->batch([self::batchReply()], 'kick');
        $this->queueHealthy($batch, 23);

        foreach (range(1, 7) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertCount(23, $this->body(0)['members']);
        $this->assertSame(['member'], array_values(array_unique(array_column($this->body(0)['members'], 'role'))));
        $this->assertSame([23, 7, 0, 0], [$report['synced'], $report['held'], $report['removed'], $report['banned']]);
        $this->assertSame([], $report['gone']);

        $errors = $this->directory->messages('error');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Removal guard: 7 of 30 linked members would lose access in this run (limit 6)', $errors[0]);
    }

    public function testRemovalsUpToTheLimitStillGoThrough(): void
    {
        $batch = $this->batch([self::batchReply(), ...array_fill(0, 6, self::json(['ok' => true]))], 'kick');
        $this->queueHealthy($batch, 24);

        foreach (range(1, 6) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        // 30 人里 6 人失权,正好等于上限:照常降级并踢出
        $this->assertSame([6, 0], [$report['removed'], $report['held']]);
        $this->assertSame([], $this->directory->messages('error'));
    }

    public function testSmallCommunitiesMayAlwaysLoseFive(): void
    {
        $batch = $this->batch([self::batchReply(), ...array_fill(0, 5, self::json(['ok' => true]))], 'kick');

        // 只有 5 名受管成员、5 人全部退团:20% 只有 1 人,但下限是 5 人,照常踢出
        foreach (range(1, 5) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        $this->assertSame([5, 0], [$report['removed'], $report['held']]);
    }

    public function testRemovalGuardAlsoHoldsDemotionsAndBlacklistBans(): void
    {
        $batch = $this->batch([self::batchReply()], 'demote_guest', true);
        $this->queueHealthy($batch, 23);

        // 3 人失去全部集合(本应降为游客)+ 4 人命中黑名单集合(本应踢出并拉黑)= 7 人,超过上限 6
        foreach (range(1, 7) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, $n <= 3 ? [] : ['role:member', SetMapper::BLACKLIST]);
        }

        $report = $batch->flush();

        $this->assertSame(['POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertNotContains('guest', array_column($this->body(0)['members'], 'role'));
        $this->assertSame([7, 0], [$report['held'], $report['banned']]);
    }

    public function testRemovalGuardCanBeTurnedOffOrLoosened(): void
    {
        foreach ([0, 50] as $guard) {
            $this->directory = new FakeDirectory();
            $batch = $this->batch([self::batchReply(), ...array_fill(0, 7, self::json(['ok' => true]))], 'kick', removalGuard: $guard);
            $this->queueHealthy($batch, 23);

            foreach (range(1, 7) as $n) {
                $this->directory->link('m' . $n);
                $batch->queue('m' . $n, []);
            }

            $report = $batch->flush();

            $this->assertSame([7, 0], [$report['removed'], $report['held']], 'removal guard ' . $guard);
        }
    }

    public function testRemovalGuardOnlyCountsMembersLinkedToSeat(): void
    {
        $batch = $this->batch([self::batchReply()], 'kick');
        $this->queueHealthy($batch, 20);

        // 100 个本地注册的成员(未关联 SeAT):若也算进受管成员,上限会被撑到 ceil(127 × 20%) = 26
        foreach (range(1, 100) as $n) {
            $batch->queue('local' . $n, []);
        }

        foreach (range(1, 7) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        // 受管 27 人,上限 max(5, ceil(5.4)) = 6,7 人失权 → 熔断;手工账号既不进批次也不撑松上限
        $this->assertSame(7, $report['held']);
        $this->assertCount(20, $this->body(0)['members']);
        $this->assertStringContainsString('7 of 27 linked members', $this->directory->messages('error')[0]);
    }

    public function testRelinkCleanupIsNotHeldByTheGuard(): void
    {
        // 主角色换了、服务端另建成员 m7:旧成员 old-7 的清理不是「失权」,熔断时照常移出
        $this->directory->profiles['old-7'] = ['externalId' => '7', 'name' => 'Pilot 7', 'identities' => [['provider' => 'eve', 'id' => '7', 'name' => 'Pilot 7', 'main' => true]]];
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true])], 'kick');
        $this->queueHealthy($batch, 22);
        $batch->queue('old-7', ['role:member']);

        foreach (range(1, 7) as $n) {
            $this->directory->link('m' . $n);
            $batch->queue('m' . $n, []);
        }

        $report = $batch->flush();

        $this->assertSame(7, $report['held']);
        $this->assertSame(['old-7' => 'm7'], $report['relinked']);
        $this->assertSame(['POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/old-7'], $this->allSent());
    }

    /**
     * 映射里的管辖频道已删除(r-gone)或层级不符(ca 指向二级频道 r-scout、ca2 指向顶级频道 r-fleet):
     * 这条集合按 role:member 计,其余集合照常;每个失效集合只记一条警告(带人数),整批只取一次 /meta。
     */
    public function testStaleChannelSetsFallBackToMember(): void
    {
        foreach (['m1', 'm2', 'm3', 'm4', 'm5', 'm6'] as $id) {
            $this->directory->link($id);
        }

        $batch = $this->batch([self::json(self::meta()), self::batchReply()]);
        $batch->queue('m1', ['role:ca:r-gone', 'group:g-super']);
        $batch->queue('m2', ['role:ca:r-scout']);
        $batch->queue('m3', ['role:ca2:r-fleet']);
        $batch->queue('m4', ['role:ca:r-gone', 'role:vip']);
        $batch->queue('m5', ['role:ca:r-fleet', 'role:ca2:r-scout']);
        $batch->queue('m6', ['role:ca2:r-scout']);
        $report = $batch->flush();

        $this->assertSame(['GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());

        $sent = array_map(fn (array $item) => [$item['role'], $item['scope'], $item['groups']], $this->body(1)['members']);
        $this->assertSame([
            ['member', null, ['g-super']],
            ['member', null, []],
            ['member', null, []],
            ['vip', null, []],
            ['ca', 'r-fleet', []],
            ['ca2', 'r-scout', []],
        ], $sent);
        $this->assertSame([6, 0, 0], [$report['synced'], $report['removed'], $report['failed']]);

        $warnings = $this->directory->messages('warning');
        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('Set role:ca:r-gone no longer matches a RallyVox channel', $warnings[0]);
        $this->assertStringContainsString('2 member(s) synced as plain members', $warnings[0]);
        $this->assertStringContainsString('role:ca:r-scout', $warnings[1]);
        $this->assertStringContainsString('role:ca2:r-fleet', $warnings[2]);
    }

    public function testStaleChannelSetAloneKeepsAccess(): void
    {
        $this->directory->link('m1');
        $batch = $this->batch([self::json(self::meta()), self::batchReply()], 'kick');

        // 只命中一个失效的管辖集合:丢掉管辖但仍有准入,不能因此被当作失权踢出
        $batch->queue('m1', ['role:ca:r-gone']);
        $report = $batch->flush();

        $this->assertSame(['GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame('member', $this->body(1)['members'][0]['role']);
        $this->assertSame([0, 0], [$report['removed'], $report['held']]);
    }

    public function testMetaIsOnlyFetchedWhenDynamicSetsAreQueued(): void
    {
        $this->directory->link('m1')->link('m2');
        $batch = $this->batch([self::batchReply(), self::json(['ok' => true])]);

        $batch->queue('m1', ['role:vip', 'role:member']);
        $batch->queue('m2', []);
        $batch->flush();

        // 只有固定集合(role:member / role:vip)时不多发 /meta;带 group:* 或 role:ca* 才核对
        $this->assertSame(['POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/m2'], $this->allSent());
    }

    /**
     * 已删除的权限组 g-gone:这个组跳过,其余集合照常;只命中它的人按 role:member 保住准入,不被当作失权踢出;
     * 失效组与失效管辖集合各记一条警告(按人数聚合)。
     */
    public function testStaleGroupSetsAreLeftOut(): void
    {
        foreach (['m1', 'm2', 'm3'] as $id) {
            $this->directory->link($id);
        }

        $batch = $this->batch([self::json(self::meta()), self::batchReply()], 'kick');
        $batch->queue('m1', ['group:g-gone', 'group:g-super', 'role:vip']);
        $batch->queue('m2', ['group:g-gone']);
        $batch->queue('m3', ['group:g-gone', 'role:ca:r-gone', 'group:g-scout']);
        $report = $batch->flush();

        $this->assertSame(['GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame([
            ['vip', null, ['g-super']],
            ['member', null, []],
            ['member', null, ['g-scout']],
        ], array_map(fn (array $item) => [$item['role'], $item['scope'], $item['groups']], $this->body(1)['members']));
        $this->assertSame([3, 0, 0, 0], [$report['synced'], $report['failed'], $report['removed'], $report['held']]);

        $warnings = $this->directory->messages('warning');
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('Set group:g-gone no longer matches a RallyVox access group (the group was deleted); it was left out for 3 member(s)', $warnings[0]);
        $this->assertStringContainsString('Set role:ca:r-gone no longer matches a RallyVox channel', $warnings[1]);
    }
}
