<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use RallyVox\Seat\Connector\Support\Reports;

class ReportsTest extends TestCase
{
    public function testActivityShowsVoiceTimeAndCurrentRoom(): void
    {
        $rows = Reports::activity([
            self::member('m1', 'member', [], ['voiceSeconds' => 45296, 'weekVoiceSeconds' => 12030, 'active' => true, 'level' => 3, 'online' => true, 'room' => 'r-fleet']),
            self::member('m2', 'vip', [], ['voiceSeconds' => 90000, 'weekVoiceSeconds' => 40000, 'active' => true, 'level' => 5]),
            self::member('m3', 'member', [], ['voiceSeconds' => 500, 'weekVoiceSeconds' => 0]),
        ], ['r-fleet' => '舰队']);

        // 近 7 天时长从多到少
        $this->assertSame(['m2', 'm1', 'm3'], array_column($rows, 'id'));
        $this->assertSame([
            'id' => 'm1', 'name' => 'Pilot 1', 'character' => 'Pilot 1', 'corpTicker' => 'ALPHA', 'corpName' => 'Alpha Corp', 'allianceTicker' => 'AAA',
            'role' => 'member', 'voiceSeconds' => 45296, 'weekVoiceSeconds' => 12030, 'active' => true, 'level' => 3, 'online' => true, 'room' => '舰队',
        ], $rows[1]);
        $this->assertSame('', $rows[2]['room']);
    }

    public function testActivityInactiveFilterKeepsOnlyZeroVoiceInSevenDays(): void
    {
        $rows = Reports::activity([
            self::member('m1', 'member', [], ['weekVoiceSeconds' => 12030]),
            self::member('m2', 'member', [], ['weekVoiceSeconds' => 0, 'voiceSeconds' => 99]),
            // 上过一点语音但不满 3 小时:不算「未上语音」
            self::member('m3', 'member', [], ['weekVoiceSeconds' => 60]),
            self::member('m4', 'guest', [], ['weekVoiceSeconds' => 0]),
        ], [], true);

        $this->assertSame(['m2', 'm4'], array_column($rows, 'id'));
    }

    public function testRollcallListsMainCharacterAndTicker(): void
    {
        $rows = Reports::rollcall([
            self::member('m2', 'member', [], ['name' => '[BETA] Zed', 'muted' => true, 'identities' => [
                ['provider' => 'eve', 'id' => '20', 'name' => 'Zed Alt', 'corpTicker' => 'BETA', 'main' => false],
                ['provider' => 'eve', 'id' => '21', 'name' => 'Zed', 'corpTicker' => 'BETA', 'corpName' => 'Beta Corp', 'allianceTicker' => 'BBB', 'main' => true],
            ]]),
            self::member('m1'),
            // 本地注册、没有外部身份的成员:角色名退回语音昵称
            self::member('m3', 'guest', [], ['name' => '路人', 'identities' => []]),
        ]);

        // 按军团缩写再按角色名排序
        $this->assertSame(['路人', 'Pilot 1', 'Zed'], array_column($rows, 'character'));
        $this->assertSame(['', 'ALPHA', 'BETA'], array_column($rows, 'corpTicker'));
        $this->assertSame([false, false, true], array_column($rows, 'muted'));
        $this->assertSame('[BETA] Zed', $rows[2]['name']);
    }

    public function testCsvHasBomHeaderAndNeutralisesFormulas(): void
    {
        $csv = Reports::csv(
            [
                ['character' => 'Xerxes', 'corpTicker' => 'ALPHA', 'muted' => false],
                ['character' => '=HYPERLINK("http://evil")', 'corpTicker' => '-X', 'muted' => true],
                ['character' => 'Quote "Q", Comma', 'corpTicker' => '', 'muted' => false],
            ],
            ['character' => '主角色', 'corpTicker' => '军团', 'muted' => '被禁言'],
        );

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertSame('主角色,军团,被禁言', $lines[0]);
        $this->assertSame('Xerxes,ALPHA,0', $lines[1]);
        // 以 = 或 - 开头的单元格前加单引号,表格软件不会当公式执行
        $this->assertSame(["'=HYPERLINK(\"http://evil\")", "'-X", '1'], str_getcsv($lines[2]));
        $this->assertSame(['Quote "Q", Comma', '', '0'], str_getcsv($lines[3]));
    }

    public function testDurationFormatting(): void
    {
        $this->assertSame('0m', Reports::duration(0));
        $this->assertSame('<1m', Reports::duration(59));
        $this->assertSame('5m', Reports::duration(300));
        $this->assertSame('12h 34m', Reports::duration(45296));
        $this->assertSame('1h 00m', Reports::duration(3600));
    }

    public function testRoomOptionsNestChildrenAndFlagHiddenRooms(): void
    {
        $this->assertSame([
            ['id' => 'r-lobby', 'name' => '大厅', 'child' => false, 'hidden' => false],
            ['id' => 'r-fleet', 'name' => '舰队', 'child' => false, 'hidden' => false],
            ['id' => 'r-scout', 'name' => '侦察', 'child' => true, 'hidden' => true],
        ], Reports::rooms(self::meta()));
    }

    public function testAltsKeepGroupsAndConvertJoinTime(): void
    {
        $groups = Reports::alts([[
            ['id' => 'a', 'name' => '成员A', 'role' => 'member', 'joinedAt' => 1763900000000, 'identities' => []],
            ['id' => 'b', 'name' => '成员B', 'role' => 'guest', 'joinedAt' => 1763901000000, 'identities' => [
                ['provider' => 'eve', 'id' => '9', 'name' => 'Spy', 'corpTicker' => 'HOST', 'corpName' => 'Hostile', 'main' => true],
            ]],
        ]]);

        $this->assertCount(1, $groups);
        $this->assertSame(['成员A', '成员B'], array_column($groups[0], 'name'));
        $this->assertSame(['成员A', 'Spy'], array_column($groups[0], 'character'));
        $this->assertSame(['', 'HOST'], array_column($groups[0], 'corpTicker'));
        $this->assertSame([1763900000, 1763901000], array_column($groups[0], 'joinedAt'));
    }
}
