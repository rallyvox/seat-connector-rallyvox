<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Driver;

use RallyVox\Seat\Connector\Api\ApiClient;
use RallyVox\Seat\Connector\Api\ApiException;
use RallyVox\Seat\Connector\Support\Directory;
use RallyVox\Seat\Connector\Support\PolicyBatch;
use RallyVox\Seat\Connector\Support\SetMapper;
use RallyVox\Seat\Connector\Support\Settings;
use Warlof\Seat\Connector\Drivers\IClient;
use Warlof\Seat\Connector\Drivers\ISet;
use Warlof\Seat\Connector\Drivers\IUser;
use Warlof\Seat\Connector\Exceptions\DriverException;
use Warlof\Seat\Connector\Exceptions\InvalidDriverIdentityException;

/**
 * warlof/seat-connector 驱动入口。
 *
 * 连接器的策略任务是「逐人 addSet / removeSet / setName」;本驱动把这些调用只当作期望状态的变更,
 * 在任务开始时 begin()、结束时 commit(),一次性按 100 人/批提交(见 Listeners\PolicyJobListener)。
 */
class RallyVoxClient implements IClient
{
    // 队列进程是常驻的:频道 / 成员清单只缓存这么多秒,免得归属变更批量触发时每次都重新拉取
    private const TTL = 60;

    private static ?RallyVoxClient $instance = null;

    /** @var array<string, RallyVoxSet>|null */
    private ?array $sets = null;

    /** @var array<string, RallyVoxUser>|null */
    private ?array $users = null;

    private int $setsAt = 0;

    private int $usersAt = 0;

    private bool $batching = false;

    private readonly PolicyBatch $batch;

    public function __construct(
        private readonly ApiClient $api,
        private readonly Settings $settings,
        private readonly Directory $directory,
    ) {
        $this->batch = new PolicyBatch($api, $settings, $directory);
    }

    public static function getInstance(): IClient
    {
        return self::$instance ??= new RallyVoxClient(SeatDirectory::api(), SeatDirectory::settings(), new SeatDirectory());
    }

    /** 配置保存后与单测收尾时丢弃单例 */
    public static function tearDown(): void
    {
        self::$instance = null;
    }

    /** 单测里换入一个接好 Mock Transport 的实例 */
    public static function swap(RallyVoxClient $client): void
    {
        self::$instance = $client;
    }

    public function getSets(): array
    {
        if ($this->sets === null || time() - $this->setsAt > self::TTL) {
            $meta = $this->call(fn () => $this->api->meta());
            $this->sets = [];

            foreach (SetMapper::fromMeta($meta, $this->settings->syncBlacklist) as $id => $name) {
                $this->sets[$id] = new RallyVoxSet($id, $name, $this);
            }

            $this->setsAt = time();
        }

        return array_values($this->sets);
    }

    public function getSet(string $id): ?ISet
    {
        $this->getSets();

        return $this->sets[$id] ?? null;
    }

    /**
     * 只返回已关联 SeAT 账号的成员:本地注册或别的系统建的成员不归 SeAT 管,也不让连接器逐个报「未知身份」。
     */
    public function getUsers(): array
    {
        if ($this->users === null || time() - $this->usersAt > self::TTL) {
            $linked = array_flip($this->directory->linked());
            $this->users = [];

            foreach ($this->call(fn () => $this->api->members()) as $member) {
                if (isset($linked[$member['id']])) {
                    $this->users[$member['id']] = new RallyVoxUser($member, $this);
                }
            }

            $this->usersAt = time();

            // 策略任务里每个已关联成员都进批次:没有集合变化的人也借此刷新昵称与角色归属
            if ($this->batching) {
                foreach ($this->users as $user) {
                    $this->batch->queue($user->getClientId(), $user->setIds());
                }
            }
        }

        return array_values($this->users);
    }

    public function getUser(string $id): ?IUser
    {
        $this->getUsers();

        // 与官方 Discord 驱动一致:平台上找不到这个人时抛「身份无效」,连接器据此清理关联
        return $this->users[$id] ?? throw new InvalidDriverIdentityException(sprintf('Member %s is not found in the RallyVox community.', $id));
    }

    /** 开始攒批(策略任务开始时调用);丢掉缓存,保证按最新成员清单计算 */
    public function begin(): void
    {
        $this->batching = true;
        $this->users = null;
    }

    /**
     * 提交攒下的变更(策略任务结束时调用),返回 PolicyBatch::flush() 的统计。
     */
    public function commit(): array
    {
        $this->batching = false;
        $report = $this->call(fn () => $this->batch->flush());

        foreach ($report['relinked'] as $old => $new) {
            $this->directory->relink($old, $new);
        }

        foreach ($report['members'] as $id => $member) {
            $this->users[$id] = new RallyVoxUser($member, $this);
        }

        foreach ($report['gone'] as $id) {
            unset($this->users[$id]);
        }

        return $report;
    }

    /** 登记一名成员的期望集合;不在策略任务里时当场提交 */
    public function push(RallyVoxUser $user): void
    {
        $this->batch->queue($user->getClientId(), $user->setIds());

        if (! $this->batching) {
            $this->commit();
        }
    }

    /** 按本驱动的昵称模板算出的昵称;成员没有关联 SeAT 账号时为 null */
    public function nickname(string $memberId): ?string
    {
        return $this->directory->profile($memberId)['name'] ?? null;
    }

    private function call(callable $request)
    {
        try {
            return $request();
        } catch (ApiException $e) {
            throw new DriverException(sprintf('RallyVox: %s (%s)', $e->getMessage(), $e->errorCode), $e->status, $e);
        }
    }
}
