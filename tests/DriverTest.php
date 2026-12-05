<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use RallyVox\Seat\Connector\Driver\RallyVoxClient;
use RallyVox\Seat\Connector\Driver\RallyVoxSet;
use RallyVox\Seat\Connector\Driver\RallyVoxUser;
use RallyVox\Seat\Connector\Support\Settings;
use Warlof\Seat\Connector\Drivers\IClient;
use Warlof\Seat\Connector\Drivers\ISet;
use Warlof\Seat\Connector\Drivers\IUser;
use Warlof\Seat\Connector\Events\EventLogger;
use Warlof\Seat\Connector\Exceptions\DriverException;
use Warlof\Seat\Connector\Exceptions\InvalidDriverIdentityException;

/**
 * 驱动层:对着 warlof/seat-connector 3.x 的真实接口与真实策略代码验证。
 */
class DriverTest extends TestCase
{
    private FakeDirectory $directory;

    /** @var EventLogger[] 连接器策略代码发出的日志事件 */
    private array $events = [];

    protected function setUp(): void
    {
        $this->directory = new FakeDirectory();
        $this->events = [];

        // 连接器的策略代码用 event() 记日志,给它一个最小容器
        $container = new Container();
        $dispatcher = new Dispatcher($container);
        $dispatcher->listen(EventLogger::class, function (EventLogger $event): void {
            $this->events[] = $event;
        });
        $container->instance('events', $dispatcher);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
    }

    private function client(array $responses, string $kickMode = 'kick', bool $syncBlacklist = false): RallyVoxClient
    {
        return new RallyVoxClient($this->api($responses), new Settings(self::BASE, self::TOKEN, kickMode: $kickMode, syncBlacklist: $syncBlacklist), $this->directory);
    }

    public function testImplementsConnectorContracts(): void
    {
        $client = $this->client([self::json(self::meta()), self::json(['members' => [self::member('m1')]])]);
        $this->directory->link('m1');

        $this->assertInstanceOf(IClient::class, $client);
        $this->assertContainsOnlyInstancesOf(ISet::class, $client->getSets());
        $this->assertContainsOnlyInstancesOf(IUser::class, $client->getUsers());
    }

    public function testSetsComeFromMetaAndAreCached(): void
    {
        $client = $this->client([self::json(self::meta())]);

        $ids = array_map(fn (ISet $set) => $set->getId(), $client->getSets());

        $this->assertSame(['group:g-super', 'group:g-scout', 'role:member', 'role:vip', 'role:ca:r-lobby', 'role:ca:r-fleet', 'role:ca2:r-scout'], $ids);
        $this->assertSame('权限组 — 超旗组', $client->getSet('group:g-super')->getName());
        $this->assertNull($client->getSet('group:missing'));

        // 多次取集合只请求一次 /meta
        $this->assertSame(['GET /api/v1/meta'], $this->allSent());
    }

    public function testUsersAreLimitedToMembersLinkedInSeat(): void
    {
        $this->directory->link('m1')->link('m2');
        $client = $this->client([
            self::json(['members' => [self::member('m1', 'vip', ['g-super']), self::member('m2', 'guest'), self::member('m3', 'owner')]]),
            self::json(self::meta()),
        ]);

        $users = $client->getUsers();

        // m3 没有关联 SeAT 账号,不交给连接器
        $this->assertSame(['m1', 'm2'], array_map(fn (IUser $user) => $user->getClientId(), $users));
        $this->assertSame('eve:1', $users[0]->getUniqueId());
        $this->assertSame('Pilot 1', $users[0]->getName());
        $this->assertSame(['group:g-super', 'role:vip'], array_map(fn (ISet $set) => $set->getId(), $users[0]->getSets()));
        $this->assertSame([], $users[1]->getSets());

        // 集合成员:持有 group:g-super 的只有 m1
        $this->assertSame(['m1'], array_map(fn (IUser $user) => $user->getClientId(), $client->getSet('group:g-super')->getMembers()));
    }

    public function testUnknownMemberIsReportedAsInvalidIdentity(): void
    {
        $client = $this->client([self::json(['members' => []])]);

        $this->expectException(InvalidDriverIdentityException::class);

        $client->getUser('gone');
    }

    public function testApiFailureIsWrappedAsDriverException(): void
    {
        $client = $this->client([self::error(401, 'err.botToken', '令牌无效')]);

        try {
            $client->getSets();
            $this->fail('应当抛出 DriverException');
        } catch (DriverException $e) {
            $this->assertStringContainsString('err.botToken', $e->getMessage());
        }
    }

    /**
     * seat-connector:apply:policies 的完整一轮:连接器逐人 addSet / removeSet / setName,
     * 驱动把它们攒成一批,整轮只发 1 次 sync-batch(外加退团者的 DELETE)。
     */
    public function testPolicyRunIsSubmittedAsOneBatch(): void
    {
        foreach (['m1', 'm2', 'm3', 'm4'] as $id) {
            $this->directory->link($id);
        }

        $client = $this->client([
            self::json(self::meta()),
            self::json(['members' => [
                self::member('m1', 'member'),                      // 晋升:应加上 vip 与超旗组
                self::member('m2', 'vip', ['g-super', 'g-scout']), // 被撤掉侦察组并降回成员
                self::member('m3', 'member', ['g-scout']),         // 退团:失去全部集合
                self::member('m4', 'member'),                      // 没变化
                self::member('m5', 'member'),                      // 未关联 SeAT,不归连接器管
            ]]),
            self::json(self::meta()),                              // 提交时核对权限组
            self::batchReply(),
            self::json(['ok' => true]),
        ]);
        $harness = new PolicyHarness($client);
        $allowed = [
            'm1' => ['role:member', 'role:vip', 'group:g-super'],
            'm2' => ['role:member', 'group:g-super'],
            'm3' => [],
            'm4' => ['role:member'],
        ];

        // 与 Jobs\DriverApplyPolicies::handle() 相同的顺序
        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), $allowed[$user->getClientId()]), $user);
        }

        // 提交前一个写请求都没有发出
        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members'], $this->allSent());

        $report = $client->commit();

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'GET /api/v1/meta', 'POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/m3'], $this->allSent());

        $sent = array_column($this->body(3)['members'], null, 'externalId');
        // 只有已关联的 4 人进批次(PHP 会把数字字符串键转成整数)
        $this->assertSame([1, 2, 3, 4], array_keys($sent));
        $this->assertSame(['vip', ['g-super']], [$sent['1']['role'], $sent['1']['groups']]);
        $this->assertSame(['member', ['g-super']], [$sent['2']['role'], $sent['2']['groups']]);
        $this->assertSame(['guest', []], [$sent['3']['role'], $sent['3']['groups']]);
        $this->assertSame(['member', []], [$sent['4']['role'], $sent['4']['groups']]);

        $this->assertSame([4, 1, 0], [$report['synced'], $report['removed'], $report['failed']]);

        // 提交后缓存里的成员已是最新状态,被踢的人不在了
        $this->assertSame(['group:g-super', 'role:vip'], array_map(fn (ISet $set) => $set->getId(), $client->getUser('m1')->getSets()));
        $this->assertSame(['m1', 'm2', 'm4'], array_map(fn (IUser $user) => $user->getClientId(), $client->getUsers()));
    }

    public function testTerminatorRunRevokesEverySetFromEveryone(): void
    {
        $this->directory->link('m1')->link('m2');
        $client = $this->client([
            self::json(self::meta()),
            self::json(['members' => [self::member('m1', 'vip', ['g-super']), self::member('m2', 'member')]]),
            self::batchReply(),
        ], 'demote_guest');
        $harness = new PolicyHarness($client);
        $harness->terminator = true;

        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), ['role:vip', 'group:g-super']), $user);
        }

        $client->commit();

        // 「Reset Everybody」:全部降为游客并清空权限组
        $this->assertSame(['guest', 'guest'], array_column($this->body(2)['members'], 'role'));
        $this->assertSame([[], []], array_column($this->body(2)['members'], 'groups'));
    }

    /**
     * 策略任务之外(角色归属变更、角色 / 小队变动触发的 NotifyDriver)没有批次,变更当场提交:退团秒踢。
     */
    public function testAffiliationChangeOutsideTheJobKicksImmediately(): void
    {
        $this->directory->link('m1');
        $client = $this->client([
            self::json(self::meta()),
            self::json(['members' => [self::member('m1', 'member')]]),
            self::batchReply(),
            self::json(['ok' => true]),
        ], 'kick');

        // 与 Observers\AbstractIdentityObserver::notifyDrivers() 相同的顺序
        $client->getSets();
        $client->getUsers();
        (new PolicyHarness($client))->apply(FakeProfile::make('m1', []), $client->getUser('m1'));

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'POST /api/v1/members/sync-batch', 'DELETE /api/v1/members/m1'], $this->allSent());
        $this->assertSame([], $client->getUsers());
    }

    public function testNicknameFollowsDriverTemplateNotConnectorMask(): void
    {
        $this->directory->link('m1', '[ALPHA] Xerxes')->link('m2', 'Pilot 2');
        $client = $this->client([
            self::json(['members' => [self::member('m1'), self::member('m2')]]),
            self::json(self::meta()),
            self::batchReply(),
        ]);
        $harness = new PolicyHarness($client);

        $client->begin();
        [$renamed, $same] = $client->getUsers();
        $first = FakeProfile::make('m1', ['role:member']);
        $second = FakeProfile::make('m2', ['role:member']);
        $harness->apply($first, $renamed);
        $harness->apply($second, $same);
        $client->commit();

        // 连接器想改成它的全局掩码昵称,驱动只认自己的模板;没变化的人不触发改名记录
        $this->assertSame('[ALPHA] Xerxes', $renamed->getName());
        $this->assertSame('[ALPHA] Xerxes', $first->connector_name);
        $this->assertTrue($first->saved);
        $this->assertFalse($second->saved);
        $this->assertSame(['[ALPHA] Xerxes', 'Pilot 2'], array_column($this->body(2)['members'], 'name'));
    }

    public function testRelinkedMemberIsReportedToSeat(): void
    {
        $this->directory->profiles['old-7'] = ['externalId' => '7', 'name' => 'Pilot 7', 'identities' => []];
        $client = $this->client([
            self::json(['members' => [self::member('old-7')]]),
            self::batchReply(),
            self::json(['ok' => true]),
        ]);

        $client->begin();
        $client->getUsers();
        $client->commit();

        $this->assertSame(['old-7' => 'm7'], $this->directory->relinked);
    }

    public function testSetAndUserHelpersDelegateToEachOther(): void
    {
        $this->directory->link('m1');
        $client = $this->client([
            self::json(self::meta()),
            self::json(['members' => [self::member('m1', 'member')]]),
            self::json(self::meta()),
            self::batchReply(),
            self::batchReply(),
        ]);
        /** @var RallyVoxSet $set */
        $set = $client->getSet('group:g-scout');
        /** @var RallyVoxUser $user */
        $user = $client->getUser('m1');

        // 加组:当场提交前先核对权限组(GET /meta)
        $set->addMember($user);
        $this->assertSame(['g-scout'], $this->body(3)['members'][0]['groups']);

        // 撤组后只剩 role:member,没有要核对的集合,直接提交
        $set->removeMember($client->getUser('m1'));
        $this->assertSame([], $this->body(4)['members'][0]['groups']);
        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'GET /api/v1/meta', 'POST /api/v1/members/sync-batch', 'POST /api/v1/members/sync-batch'], $this->allSent());
    }

    /** 权限组在策略任务进行中被删(60 秒集合缓存里还有):提交时现取 /meta,这个组跳过,其余集合照常 */
    public function testGroupDeletedDuringThePolicyRunIsLeftOut(): void
    {
        $this->directory->link('m1');
        $before = self::meta();
        $before['groups'][] = ['id' => 'g-old', 'name' => '旧组'];
        $client = $this->client([
            self::json($before),
            self::json(['members' => [self::member('m1', 'vip', ['g-super'])]]),
            self::json(self::meta()),
            self::batchReply(),
        ]);
        $harness = new PolicyHarness($client);

        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), ['role:vip', 'group:g-super', 'group:g-old']), $user);
        }

        $report = $client->commit();

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(['vip', ['g-super']], [$this->body(3)['members'][0]['role'], $this->body(3)['members'][0]['groups']]);
        $this->assertSame([1, 0], [$report['synced'], $report['failed']]);
        $this->assertStringContainsString('Set group:g-old no longer matches a RallyVox access group', $this->directory->messages('warning')[0]);
    }

    /**
     * 集合清单缓存 60 秒:任务开始时还在的频道 r-old 在提交前被删了,连接器照旧把 role:ca:r-old 加给成员。
     * 提交时现取 /meta 核对,这条集合按 member 同步,不再让服务端以 err.caScope 拒掉整条同步。
     */
    public function testChannelDeletedDuringThePolicyRunIsSyncedAsMember(): void
    {
        $this->directory->link('m1');
        $before = self::meta();
        $before['rooms'][] = ['id' => 'r-old', 'num' => 1004, 'name' => '旧舰队', 'parent' => null, 'mode' => 'free', 'minRole' => null, 'hidden' => false, 'allowedGroups' => []];
        $client = $this->client([
            self::json($before),
            self::json(['members' => [self::member('m1', 'member')]]),
            self::json(self::meta()),
            self::batchReply(),
        ]);
        $harness = new PolicyHarness($client);

        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), ['role:member', 'role:ca:r-old', 'group:g-super']), $user);
        }

        $report = $client->commit();

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(['member', null, ['g-super']], [$this->body(3)['members'][0]['role'], $this->body(3)['members'][0]['scope'], $this->body(3)['members'][0]['groups']]);
        $this->assertSame([1, 0], [$report['synced'], $report['failed']]);
        $this->assertStringContainsString('role:ca:r-old', $this->directory->messages('warning')[0]);
    }

    /**
     * 一轮策略里 7 名受管成员有 6 人失去全部集合(如 ESI 故障):超过 max(5, ceil(7 × 20%)) = 5,
     * 这 6 人原样不动,只同步没受影响的那一位。
     */
    public function testPolicyRunHeldByTheRemovalGuardLeavesEveryoneInPlace(): void
    {
        $members = [];

        foreach (range(1, 7) as $n) {
            $this->directory->link('m' . $n);
            $members[] = self::member('m' . $n, 'member', ['g-super']);
        }

        $client = $this->client([self::json(self::meta()), self::json(['members' => $members]), self::json(self::meta()), self::batchReply()], 'ban');
        $harness = new PolicyHarness($client);

        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), $user->getClientId() === 'm7' ? ['role:member', 'group:g-super'] : []), $user);
        }

        $report = $client->commit();

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members', 'GET /api/v1/meta', 'POST /api/v1/members/sync-batch'], $this->allSent());
        $this->assertSame(['7'], array_map('strval', array_column($this->body(3)['members'], 'externalId')));
        $this->assertSame([6, 0, 0], [$report['held'], $report['removed'], $report['banned']]);
        $this->assertCount(7, $client->getUsers());
        $this->assertStringContainsString('Removal guard: 6 of 7', $this->directory->messages('error')[0]);
    }

    /** 「Reset Everybody」(终结模式)同样受熔断约束:人数超过上限时整轮不动,要真的全部撤销须先把熔断设为 0 */
    public function testResetEverybodyIsHeldByTheRemovalGuardToo(): void
    {
        $members = [];

        foreach (range(1, 6) as $n) {
            $this->directory->link('m' . $n);
            $members[] = self::member('m' . $n, 'vip');
        }

        $client = $this->client([self::json(self::meta()), self::json(['members' => $members])], 'kick');
        $harness = new PolicyHarness($client);
        $harness->terminator = true;

        $client->begin();
        $client->getSets();

        foreach ($client->getUsers() as $user) {
            $harness->apply(FakeProfile::make($user->getClientId(), ['role:vip']), $user);
        }

        $report = $client->commit();

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members'], $this->allSent());
        $this->assertSame(6, $report['held']);
    }
}
