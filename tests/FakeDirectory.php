<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use RallyVox\Seat\Connector\Support\Directory;

/**
 * Directory 的内存实现:代替 SeAT 数据库里的身份关联与角色资料。
 */
class FakeDirectory implements Directory
{
    /** @var array<string, array> 成员 id => SeAT 资料 */
    public array $profiles = [];

    /** @var array<int, array{0: string, 1: string}> */
    public array $logs = [];

    /** @var array<string, string> */
    public array $relinked = [];

    /** @var array<int, string> SeAT 账号 id => 自填外号 */
    public array $aliases = [];

    /** 登记一个已关联 SeAT 账号的成员;主角色 id 取成员 id 里的数字 */
    public function link(string $memberId, ?string $name = null): static
    {
        $externalId = preg_replace('/\D/', '', $memberId) ?: '1';
        $name ??= 'Pilot ' . $externalId;

        $this->profiles[$memberId] = [
            'externalId' => $externalId,
            'name'       => $name,
            'identities' => [['provider' => 'eve', 'id' => $externalId, 'name' => $name, 'main' => true]],
        ];

        return $this;
    }

    public function linked(): array
    {
        return array_keys($this->profiles);
    }

    public function profile(string $memberId): ?array
    {
        return $this->profiles[$memberId] ?? null;
    }

    public function alias(int $userId): string
    {
        return $this->aliases[$userId] ?? '';
    }

    public function relink(string $oldMemberId, string $newMemberId): void
    {
        $this->relinked[$oldMemberId] = $newMemberId;
    }

    public function log(string $level, string $message): void
    {
        $this->logs[] = [$level, $message];
    }

    /** @return string[] 指定级别的日志正文 */
    public function messages(string $level): array
    {
        return array_values(array_column(array_filter($this->logs, fn (array $log) => $log[0] === $level), 1));
    }
}
