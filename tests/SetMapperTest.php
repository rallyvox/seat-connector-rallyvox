<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use RallyVox\Seat\Connector\Support\SetMapper;
use RallyVox\Seat\Connector\Support\Settings;

class SetMapperTest extends TestCase
{
    public function testMetaBecomesGroupAndRoleSets(): void
    {
        $sets = SetMapper::fromMeta(self::meta('zh-CN'));

        $this->assertSame([
            'group:g-super'     => '权限组 — 超旗组',
            'group:g-scout'     => '权限组 — 侦察组',
            'role:member'       => '成员',
            'role:vip'          => 'VIP',
            // 顶级子频道给 ca,二级频道给 ca2(与服务端 err.caScope / err.ca2Scope 的规则一致)
            'role:ca:r-lobby'   => '子频道管理员 — 大厅',
            'role:ca:r-fleet'   => '子频道管理员 — 舰队',
            'role:ca2:r-scout'  => '二级子频道管理员 — 侦察',
        ], $sets);
    }

    public function testSetNamesFollowCommunityLanguage(): void
    {
        $sets = SetMapper::fromMeta(self::meta('en'));

        $this->assertSame('Group — 超旗组', $sets['group:g-super']);
        $this->assertSame('Member', $sets['role:member']);
        $this->assertSame('Sub-channel Admin — 侦察', $sets['role:ca2:r-scout']);
    }

    public function testBlacklistSetOnlyExistsWhenEnabled(): void
    {
        $this->assertArrayNotHasKey(SetMapper::BLACKLIST, SetMapper::fromMeta(self::meta()));
        $this->assertArrayHasKey(SetMapper::BLACKLIST, SetMapper::fromMeta(self::meta(), true));
    }

    public function testMemberSetsReflectRoleAndGroups(): void
    {
        $this->assertSame(['group:g-super', 'group:g-scout', 'role:vip'], SetMapper::memberSets(self::member('m1', 'vip', ['g-super', 'g-scout'])));
        $this->assertSame(['role:ca:r-fleet'], SetMapper::memberSets(self::member('m1', 'ca', [], ['scope' => 'r-fleet'])));
        $this->assertSame(['role:ca2:r-scout'], SetMapper::memberSets(self::member('m1', 'ca2', [], ['scope' => 'r-scout'])));

        // 游客与受保护的 OW / VP / MA 不对应任何 role:* 集合,但权限组照常算
        $this->assertSame([], SetMapper::memberSets(self::member('m1', 'guest')));
        $this->assertSame(['group:g-super'], SetMapper::memberSets(self::member('m1', 'owner', ['g-super'])));
    }

    public function testResolveKeepsEveryGroupAndPicksHighestRole(): void
    {
        // 多个 group:* 全部保留(一人同时进超旗密室 + 侦察密室)
        $this->assertSame(
            ['role' => 'vip', 'scope' => null, 'groups' => ['g-scout', 'g-super']],
            SetMapper::resolve(['role:member', 'group:g-super', 'role:vip', 'group:g-scout']),
        );

        // 阶梯 ca > ca2 > vip > member
        $this->assertSame('ca', SetMapper::resolve(['role:vip', 'role:ca2:r-scout', 'role:ca:r-fleet', 'role:member'])['role']);
        $this->assertSame('r-fleet', SetMapper::resolve(['role:ca2:r-scout', 'role:ca:r-fleet'])['scope']);
        $this->assertSame(['role' => 'ca2', 'scope' => 'r-scout', 'groups' => []], SetMapper::resolve(['role:vip', 'role:ca2:r-scout']));
    }

    public function testResolveDefaultsToMemberWhenOnlyGroupsMatch(): void
    {
        $this->assertSame(['role' => 'member', 'scope' => null, 'groups' => ['g-super']], SetMapper::resolve(['group:g-super']));
    }

    public function testResolveReturnsNullWithoutAnySet(): void
    {
        $this->assertNull(SetMapper::resolve([]));
    }

    public function testResolveNeverGrantsRolesOutsideTheLadder(): void
    {
        // 就算库里残留了奇怪的集合 id,也不会合成出 OW / VP / MA 或游客
        $access = SetMapper::resolve(['role:owner', 'role:ma', 'role:guest', 'group:g-super']);

        $this->assertSame('member', $access['role']);
    }

    public function testNicknameTemplate(): void
    {
        $vars = ['main_name' => 'Xerxes', 'corp_ticker' => 'ALPHA', 'corp_name' => 'Alpha Corp', 'alliance_ticker' => 'AAA', 'alliance_name' => 'Alpha Alliance'];
        $settings = fn (string $format) => new Settings(self::BASE, self::TOKEN, $format);

        $this->assertSame('[ALPHA] Xerxes', $settings(Settings::DEFAULT_FORMAT)->nickname($vars));
        $this->assertSame('AAA.ALPHA Xerxes', $settings('%alliance_ticker%.%corp_ticker% %main_name%')->nickname($vars));

        // 缩写为空时连空括号一起去掉
        $this->assertSame('Xerxes', $settings(Settings::DEFAULT_FORMAT)->nickname(['main_name' => 'Xerxes', 'corp_ticker' => '']));
        $this->assertSame('Xerxes', $settings('<%alliance_ticker%> (%corp_ticker%) %main_name%')->nickname(['main_name' => 'Xerxes']));

        // 模板算出空串时退回角色名;超过 128 个字按字符(不是字节)截断
        $this->assertSame('Xerxes', $settings('%corp_ticker%')->nickname(['main_name' => 'Xerxes', 'corp_ticker' => '']));
        $this->assertSame(str_repeat('指挥', 20), $settings('%main_name%')->nickname(['main_name' => str_repeat('指挥', 20)]));
        $this->assertSame(128, mb_strlen($settings('%main_name%')->nickname(['main_name' => str_repeat('指挥', 100)])));
    }

    public function testTokenMaskKeepsOnlyThePrefix(): void
    {
        $masked = Settings::mask('rvx_bot_abcdEFGHijklMNOPqrstUVWXyz0123456789abcdefg');

        $this->assertStringStartsWith('rvx_bot_abcd', $masked);
        $this->assertStringNotContainsString('EFGH', $masked);
        $this->assertSame('', Settings::mask(''));
    }
}
