<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Support;

/**
 * 驱动向 SeAT 一侧要资料的入口(正式实现见 Driver\SeatDirectory,单测里换成内存假实现)。
 */
interface Directory
{
    /**
     * 已关联 SeAT 账号的 RallyVox 成员 id。
     *
     * @return string[]
     */
    public function linked(): array;

    /**
     * 成员对应的 SeAT 资料;没有关联 SeAT 账号时返回 null。
     *
     * @return array{externalId: string, name: string, identities: ?array<int, array<string, mixed>>}|null
     */
    public function profile(string $memberId): ?array;

    /** SeAT 账号在激活页自填的外号(昵称模板里的 %alias%);没填过为空串 */
    public function alias(int $userId): string;

    /** 服务端为同一个 SeAT 账号另建了成员时,把关联改到新成员上 */
    public function relink(string $oldMemberId, string $newMemberId): void;

    public function log(string $level, string $message): void;
}
