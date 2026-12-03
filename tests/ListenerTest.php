<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusContract;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\SyncQueue;
use RallyVox\Seat\Connector\Driver\RallyVoxClient;
use RallyVox\Seat\Connector\Listeners\PolicyJobListener;
use RallyVox\Seat\Connector\Support\Settings;
use Warlof\Seat\Connector\Events\EventLogger;
use Warlof\Seat\Connector\Jobs\DriverApplyPolicies;

/**
 * 用 Laravel 真实的同步队列跑 warlof/seat-connector 真实的 DriverApplyPolicies 任务,
 * 验证监听器确实在任务前后调到了驱动的 begin() / commit()(与服务提供者里注册的事件一致)。
 */
class ListenerTest extends TestCase
{
    /** @var EventLogger[] */
    private array $events = [];

    private SyncQueue $queue;

    protected function setUp(): void
    {
        $this->events = [];

        $container = new Container();
        $dispatcher = new Dispatcher($container);
        $dispatcher->listen([JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class], PolicyJobListener::class);
        $dispatcher->listen(EventLogger::class, function (EventLogger $event): void {
            $this->events[] = $event;
        });

        // 最小容器:补上队列执行任务时要解析的几个契约
        $container->instance(\Illuminate\Contracts\Container\Container::class, $container);
        $container->instance(\Illuminate\Contracts\Events\Dispatcher::class, $dispatcher);
        $container->instance('events', $dispatcher);
        $container->instance('config', new Repository(['seat-connector' => ['drivers' => [
            'rallyvox' => ['client' => RallyVoxClient::class],
            'other'    => ['client' => RallyVoxClient::class],
        ]]]));
        $container->instance(BusContract::class, new BusDispatcher($container));
        Container::setInstance($container);

        $this->queue = new SyncQueue();
        $this->queue->setContainer($container);
    }

    protected function tearDown(): void
    {
        RallyVoxClient::tearDown();
        Container::setInstance(null);
    }

    private function swapClient(array $responses): void
    {
        RallyVoxClient::swap(new RallyVoxClient($this->api($responses), new Settings(self::BASE, self::TOKEN), new FakeDirectory()));
    }

    /** @return string[] 连接器日志事件的「级别: 正文」 */
    private function logged(): array
    {
        return array_map(fn (EventLogger $event) => $event->level . ': ' . $event->message, $this->events);
    }

    public function testRealPolicyJobIsWrappedInBeginAndCommit(): void
    {
        // 没有任何已关联成员:任务读完集合与成员就结束,不碰数据库
        $this->swapClient([self::json(self::meta()), self::json(['members' => [self::member('m1')]])]);

        $this->queue->push(new DriverApplyPolicies('rallyvox'));

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members'], $this->allSent());
        // 任务结束后监听器提交了批次并记了一条汇总
        $this->assertContains('info: Batch sync done: 0 synced, 0 failed, 0 removed, 0 banned, 0 postponed.', $this->logged());
    }

    public function testBatchIsStillCommittedWhenTheJobThrows(): void
    {
        // /meta 报错让任务中途抛异常:监听器在 JobExceptionOccurred 里照样收尾,不留半截批次
        $this->swapClient([self::error(401, 'err.botToken', '令牌无效')]);

        try {
            $this->queue->push(new DriverApplyPolicies('rallyvox'));
            $this->fail('任务应当抛出异常');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('err.botToken', $e->getMessage());
        }

        $this->assertContains('info: Batch sync done: 0 synced, 0 failed, 0 removed, 0 banned, 0 postponed.', $this->logged());
    }

    public function testJobCarryingANestedObjectIsStillRecognised(): void
    {
        // 监听器只允许还原 DriverApplyPolicies 本身;任务带着别的对象(这里是延迟时间)时照样认得出来
        $this->swapClient([self::json(self::meta()), self::json(['members' => []])]);

        $this->queue->push((new DriverApplyPolicies('rallyvox'))->delay(new \DateTimeImmutable('+1 minute')));

        $this->assertSame(['GET /api/v1/meta', 'GET /api/v1/members'], $this->allSent());
        $this->assertContains('info: Batch sync done: 0 synced, 0 failed, 0 removed, 0 banned, 0 postponed.', $this->logged());
    }

    public function testJobsOfOtherDriversAreIgnored(): void
    {
        $this->swapClient([self::json(self::meta()), self::json(['members' => []])]);

        $this->queue->push(new DriverApplyPolicies('other'));

        // 别的驱动的任务不触发本驱动的攒批与汇总
        $this->assertSame([], array_filter($this->logged(), fn (string $line) => str_contains($line, 'Batch sync done')));
    }
}
