<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Warlof\Seat\Connector\Models\User;

/**
 * 连接器的身份记录(seat_connector_users)的替身:策略结果直接给定,不查库、不落库。
 */
class FakeProfile extends User
{
    /** @var string[] SeAT Access Management 算出的可持有集合 */
    public array $allowed = [];

    /** 连接器按全局前缀掩码算出的昵称(本驱动应当忽略它) */
    public string $connectorNickname = 'Connector Format';

    public bool $saved = false;

    public static function make(string $memberId, array $allowed): static
    {
        $profile = new static();
        $profile->forceFill(['connector_type' => 'rallyvox', 'connector_id' => $memberId, 'user_id' => 1]);
        $profile->setRelation('user', (object) ['id' => 1, 'name' => 'seat-user']);
        $profile->allowed = $allowed;

        return $profile;
    }

    public function allowedSets(): array
    {
        return $this->allowed;
    }

    public function buildConnectorNickname(): string
    {
        return $this->connectorNickname;
    }

    public function save(array $options = [])
    {
        return $this->saved = true;
    }
}
