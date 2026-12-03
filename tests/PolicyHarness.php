<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Warlof\Seat\Connector\Drivers\IClient;
use Warlof\Seat\Connector\Drivers\IUser;
use Warlof\Seat\Connector\Models\User;
use Warlof\Seat\Connector\Traits\ConnectorPolicyManagement;

/**
 * 直接复用 warlof/seat-connector 自己的策略代码(ConnectorPolicyManagement),
 * 走的就是 seat-connector:apply:policies 任务与归属变更观察者对驱动的真实调用序列。
 */
class PolicyHarness
{
    use ConnectorPolicyManagement;

    public bool $terminator = false;

    public function __construct(public IClient $client)
    {
    }

    /** 与 Jobs\DriverApplyPolicies::applyPolicy() 相同的两步 */
    public function apply(User $profile, IUser $identity): void
    {
        $this->handleSetsUpdate($profile, $identity);

        $this->handleNicknameUpdate($profile, $identity);
    }
}
