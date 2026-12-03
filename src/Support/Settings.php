<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Support;

/**
 * 驱动配置(来自 SeAT 全局设置 `seat-connector.drivers.rallyvox`,令牌已由调用方解密)。
 */
final class Settings
{
    public const DRIVER = 'rallyvox';

    public const DEFAULT_FORMAT = '[%corp_ticker%] %main_name%';

    // 失去全部权限时的处置:降为游客 / 踢出社区 / 踢出并拉黑
    public const KICK_MODES = ['demote_guest', 'kick', 'ban'];

    // RallyVox 昵称上限(服务端同样按 24 字截断)
    public const NAME_LIMIT = 24;

    public function __construct(
        public readonly string $baseUrl,
        public readonly string $token,
        public readonly string $nicknameFormat = self::DEFAULT_FORMAT,
        public readonly bool $syncAlts = true,
        public readonly string $kickMode = 'kick',
        public readonly bool $syncBlacklist = false,
    ) {
    }

    /**
     * 按昵称模板生成昵称。可用占位符:%main_name% %corp_ticker% %corp_name% %alliance_ticker% %alliance_name%。
     * 军团 / 联盟缩写为空时连同包着它的括号一起去掉,免得出现 "[] 名字"。
     *
     * @param  array<string, string>  $vars
     */
    public function nickname(array $vars): string
    {
        $name = preg_replace_callback('/%([a-z_]+)%/', fn ($m) => $vars[$m[1]] ?? '', $this->nicknameFormat);
        $name = trim(preg_replace(['/\[\s*\]|\(\s*\)|<\s*>/u', '/\s+/u'], ['', ' '], $name));

        return mb_substr($name !== '' ? $name : ($vars['main_name'] ?? ''), 0, self::NAME_LIMIT);
    }

    /** 界面上脱敏显示的令牌:只留前 12 位(与 RallyVox 令牌列表一致) */
    public static function mask(string $token): string
    {
        return $token === '' ? '' : substr($token, 0, 12) . str_repeat('•', 8);
    }
}
