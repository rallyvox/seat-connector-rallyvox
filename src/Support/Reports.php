<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Support;

/**
 * 总监面板的数据整形:把 /api/v1/members、/meta、/alts 的原始数据变成表格行与 CSV。纯函数,不发请求。
 */
final class Reports
{
    /**
     * 语音活跃度报表。$inactiveOnly 为 true 时只留近 7 天完全没上语音的人(清理僵尸号用)。
     * 排序:近 7 天时长从多到少,其次累计时长。
     *
     * @param  array<int, array<string, mixed>>  $members
     * @param  array<string, string>  $roomNames  频道 id => 名称
     */
    public static function activity(array $members, array $roomNames, bool $inactiveOnly = false): array
    {
        if ($inactiveOnly) {
            $members = array_filter($members, fn (array $member) => $member['weekVoiceSeconds'] === 0);
        }

        usort($members, fn (array $a, array $b) => [$b['weekVoiceSeconds'], $b['voiceSeconds']] <=> [$a['weekVoiceSeconds'], $a['voiceSeconds']]);

        return array_map(fn (array $member) => self::person($member) + [
            'role'             => $member['role'],
            'voiceSeconds'     => $member['voiceSeconds'],
            'weekVoiceSeconds' => $member['weekVoiceSeconds'],
            'active'           => $member['active'],
            'level'            => $member['level'],
            'online'           => $member['online'],
            'room'             => $member['room'] === null ? '' : ($roomNames[$member['room']] ?? ''),
        ], $members);
    }

    /**
     * 作战频道花名册(语音 PAP 快照):此刻在频道里的人,按军团缩写再按角色名排序。
     *
     * @param  array<int, array<string, mixed>>  $members  GET /members?room=<id> 的结果
     */
    public static function rollcall(array $members): array
    {
        $rows = array_map(fn (array $member) => self::person($member) + ['muted' => $member['muted']], $members);

        usort($rows, fn (array $a, array $b) => [$a['corpTicker'], $a['character']] <=> [$b['corpTicker'], $b['character']]);

        return $rows;
    }

    /**
     * 同设备多号分组(/api/v1/alts)整形:每组保留入群先后顺序。
     *
     * @param  array<int, array<int, array<string, mixed>>>  $groups
     */
    public static function alts(array $groups): array
    {
        return array_map(fn (array $group) => array_map(
            fn (array $member) => self::person($member) + ['role' => $member['role'], 'joinedAt' => (int) ($member['joinedAt'] / 1000)],
            $group,
        ), $groups);
    }

    /**
     * 导出 CSV(带 UTF-8 BOM,Excel 直接打开不乱码)。$columns 为 行字段 => 表头。
     * 以 = + - @ 开头的单元格前加单引号,防表格软件把昵称当公式执行。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $columns
     */
    public static function csv(array $rows, array $columns): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_values($columns));

        foreach ($rows as $row) {
            fputcsv($out, array_map(function (string $key) use ($row) {
                $cell = is_bool($row[$key]) ? (int) $row[$key] : (string) $row[$key];

                return is_string($cell) && preg_match('/^[=+\-@]/', $cell) ? "'" . $cell : $cell;
            }, array_keys($columns)));
        }

        rewind($out);

        return "\xEF\xBB\xBF" . stream_get_contents($out);
    }

    /** 秒数显示成 "12h 05m";不足一分钟但非零显示 "<1m" */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds > 0 ? '<1m' : '0m';
        }

        return $seconds < 3600 ? sprintf('%dm', intdiv($seconds, 60)) : sprintf('%dh %02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /**
     * 频道下拉的选项:顶级频道后面紧跟它的二级频道。
     *
     * @return array<int, array{id: string, name: string, child: bool, hidden: bool}>
     */
    public static function rooms(array $meta): array
    {
        $options = [];

        foreach ($meta['rooms'] as $room) {
            if ($room['parent'] !== null) {
                continue;
            }

            $options[] = ['id' => $room['id'], 'name' => $room['name'], 'child' => false, 'hidden' => $room['hidden']];

            foreach ($meta['rooms'] as $child) {
                if ($child['parent'] === $room['id']) {
                    $options[] = ['id' => $child['id'], 'name' => $child['name'], 'child' => true, 'hidden' => $child['hidden']];
                }
            }
        }

        return $options;
    }

    /** 成员的语音昵称与主角色(EVE 角色名、军团 / 联盟缩写);没有外部身份时角色名退回昵称 */
    private static function person(array $member): array
    {
        $main = [];

        foreach ($member['identities'] ?? [] as $identity) {
            if ($identity['main']) {
                $main = $identity;
            }
        }

        return [
            'id'             => $member['id'],
            'name'           => $member['name'],
            'character'      => $main['name'] ?? $member['name'],
            'corpTicker'     => $main['corpTicker'] ?? '',
            'corpName'       => $main['corpName'] ?? '',
            'allianceTicker' => $main['allianceTicker'] ?? '',
        ];
    }
}
