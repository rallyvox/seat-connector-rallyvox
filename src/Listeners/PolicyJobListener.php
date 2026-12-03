<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Listeners;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use RallyVox\Seat\Connector\Driver\RallyVoxClient;
use RallyVox\Seat\Connector\Support\Settings;
use Throwable;
use Warlof\Seat\Connector\Events\EventLogger;
use Warlof\Seat\Connector\Jobs\DriverApplyPolicies;

/**
 * 连接器的策略任务(seat-connector:apply:policies)没有给驱动留「开始 / 结束」钩子,
 * 这里借队列事件在任务前后调用 begin() / commit(),把逐人的集合变更攒成 100 人/批的 sync-batch。
 * 排队执行与 --sync 直接执行都会触发这些事件。
 */
class PolicyJobListener
{
    public function handle(JobProcessing|JobProcessed|JobExceptionOccurred $event): void
    {
        if ($event->job->resolveName() !== DriverApplyPolicies::class) {
            return;
        }

        // 任务对象只公开了 tags():['connector', <驱动名>, ('terminator')]。
        // 只允许还原这一个任务类:它的属性都是标量 / 数组,负载里若混进别的对象也不会被实例化
        $job = unserialize($event->job->payload()['data']['command'], ['allowed_classes' => [DriverApplyPolicies::class]]);

        if (! in_array(Settings::DRIVER, $job->tags(), true)) {
            return;
        }

        try {
            $client = RallyVoxClient::getInstance();

            if ($event instanceof JobProcessing) {
                $client->begin();

                return;
            }

            $report = $client->commit();

            event(new EventLogger(Settings::DRIVER, 'info', 'policy', sprintf(
                'Batch sync done: %d synced, %d failed, %d removed, %d banned, %d postponed.',
                $report['synced'], $report['failed'], $report['removed'], $report['banned'], $report['deferred'],
            )));
        } catch (Throwable $e) {
            // 驱动没配好或接口不通:记进连接器日志,不让监听器把队列进程带崩
            event(new EventLogger(Settings::DRIVER, 'error', 'policy', $e->getMessage()));
        }
    }
}
