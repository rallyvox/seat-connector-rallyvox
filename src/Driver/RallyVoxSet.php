<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Driver;

use Warlof\Seat\Connector\Drivers\ISet;
use Warlof\Seat\Connector\Drivers\IUser;

/**
 * 一个可在 SeAT Access Management 里映射的集合:横向权限组、马甲或黑名单(id 规则见 Support\SetMapper)。
 */
class RallyVoxSet implements ISet
{
    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly RallyVoxClient $client,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMembers(): array
    {
        return array_values(array_filter($this->client->getUsers(), fn (RallyVoxUser $user) => in_array($this->id, $user->setIds(), true)));
    }

    public function addMember(IUser $user)
    {
        $user->addSet($this);
    }

    public function removeMember(IUser $user)
    {
        $user->removeSet($this);
    }
}
