<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Driver;

use RallyVox\Seat\Connector\Support\SetMapper;
use Warlof\Seat\Connector\Drivers\ISet;
use Warlof\Seat\Connector\Drivers\IUser;

/**
 * 一名 RallyVox 成员。集合的增减只改期望状态并交给客户端:
 * 定时策略任务里攒成 100 人一批,其余场合(归属变更、删除关联)当场提交。
 */
class RallyVoxUser implements IUser
{
    /** @var string[] 期望持有的集合 id */
    private array $sets;

    /**
     * @param  array<string, mixed>  $member  /api/v1/members 的一条记录
     */
    public function __construct(private array $member, private readonly RallyVoxClient $client)
    {
        $this->sets = SetMapper::memberSets($member);
    }

    public function getClientId(): string
    {
        return $this->member['id'];
    }

    public function getUniqueId(): string
    {
        foreach ($this->member['identities'] ?? [] as $identity) {
            if ($identity['main']) {
                return $identity['provider'] . ':' . $identity['id'];
            }
        }

        return $this->member['id'];
    }

    public function getName(): string
    {
        return $this->member['name'];
    }

    /**
     * 昵称以本驱动的昵称模板(或 SeAT 里给该用户单独设的覆盖名)为准,不用连接器全局的前缀掩码,
     * 所以忽略传入的 $name;没有变化时返回 false,免得连接器每轮都记一条改名日志。
     */
    public function setName(string $name): bool
    {
        $own = $this->client->nickname($this->member['id']);

        if ($own === null || $own === $this->member['name']) {
            return false;
        }

        $this->member['name'] = $own;
        $this->client->push($this);

        return true;
    }

    public function getSets(): array
    {
        return array_values(array_filter(array_map(fn (string $id) => $this->client->getSet($id), $this->sets)));
    }

    public function addSet(ISet $group)
    {
        if (! in_array($group->getId(), $this->sets, true)) {
            $this->sets[] = $group->getId();
        }

        $this->client->push($this);
    }

    public function removeSet(ISet $group)
    {
        $this->sets = array_values(array_diff($this->sets, [$group->getId()]));

        $this->client->push($this);
    }

    /** @return string[] */
    public function setIds(): array
    {
        return $this->sets;
    }

    /** @return array<string, mixed> */
    public function member(): array
    {
        return $this->member;
    }
}
