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

    // RallyVox 昵称上限(服务端同样按 128 字截断)
    public const NAME_LIMIT = 128;

    // 团员自填外号(昵称模板里的 %alias%)的上限
    public const ALIAS_LIMIT = 32;

    // 移出熔断:策略任务里失权的人超过受管成员的这个百分比(且多于 5 人)时整轮不处置;0 表示关闭
    public const REMOVAL_GUARD = 20;

    public const REMOVAL_GUARD_FLOOR = 5;

    public function __construct(
        public readonly string $baseUrl,
        public readonly string $token,
        public readonly string $nicknameFormat = self::DEFAULT_FORMAT,
        public readonly bool $syncAlts = true,
        public readonly string $kickMode = 'kick',
        public readonly bool $syncBlacklist = false,
        public readonly int $removalGuard = self::REMOVAL_GUARD,
    ) {
    }

    /** 一轮最多允许多少人失权:max(5, ceil(受管成员数 × 百分比));熔断关闭时为 null */
    public function removalLimit(int $managed): ?int
    {
        return $this->removalGuard === 0 ? null : max(self::REMOVAL_GUARD_FLOOR, (int) ceil($managed * $this->removalGuard / 100));
    }

    /**
     * 按昵称模板生成昵称。可用占位符:%main_name% %corp_ticker% %corp_name% %alliance_ticker% %alliance_name% %alias%。
     * 军团 / 联盟缩写为空时连同包着它的括号一起去掉,免得出现 "[] 名字"。
     * 没填外号时,连同紧挨着 %alias% 的分隔符(/ - | · ~)或包着它的括号一起去掉,免得出现 "名字/" "名字 ()"。
     *
     * @param  array<string, string>  $vars
     */
    public function nickname(array $vars): string
    {
        $format = ($vars['alias'] ?? '') === ''
            ? preg_replace(['/\s*[\/\-|·~／｜—–]+\s*%alias%/u', '/%alias%\s*[\/\-|·~／｜—–]+\s*/u'], '', $this->nicknameFormat)
            : $this->nicknameFormat;
        $name = preg_replace_callback('/%([a-z_]+)%/', fn ($m) => $vars[$m[1]] ?? '', $format);
        $name = trim(preg_replace(['/\[\s*\]|\(\s*\)|<\s*>|【\s*】|（\s*）/u', '/\s+/u'], ['', ' '], $name));

        return mb_substr($name !== '' ? $name : ($vars['main_name'] ?? ''), 0, self::NAME_LIMIT);
    }

    /** 昵称模板里用了 %alias%:激活页据此显示外号输入框 */
    public function usesAlias(): bool
    {
        return str_contains($this->nicknameFormat, '%alias%');
    }

    /** 玩家提交的外号:控制字符与连续空白收成一个空格,去掉首尾空白,最长 32 个字 */
    public static function cleanAlias(string $alias): string
    {
        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $alias)), 0, self::ALIAS_LIMIT);
    }

    /** 界面上脱敏显示的令牌:只留前 12 位(与 RallyVox 令牌列表一致) */
    public static function mask(string $token): string
    {
        return $token === '' ? '' : substr($token, 0, 12) . str_repeat('•', 8);
    }
}
