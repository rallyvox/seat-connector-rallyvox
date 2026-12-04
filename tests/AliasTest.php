<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RallyVox\Seat\Connector\Driver\SeatDirectory;
use RallyVox\Seat\Connector\RallyVoxConnectorServiceProvider;
use RallyVox\Seat\Connector\Support\Settings;
use ReflectionClass;

/**
 * 128 字昵称与自填外号:模板里的 %alias%、空外号时的分隔符清理、覆盖名优先、外号的存取。
 */
class AliasTest extends TestCase
{
    private const VARS = ['main_name' => 'Alex', 'corp_ticker' => 'CORP', 'corp_name' => '星海', 'alliance_ticker' => 'AAA', 'alliance_name' => 'Alpha Alliance'];

    private const MIGRATION = __DIR__ . '/../src/database/migrations/2026_12_04_000000_create_seat_rallyvox_aliases_table.php';

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function settings(string $format): Settings
    {
        return new Settings(self::BASE, self::TOKEN, $format);
    }

    public function testNicknameKeeps128CharactersAndCutsTheRest(): void
    {
        $settings = $this->settings('【%corp_name%】%main_name%/%alias%');
        $alias = str_repeat('王', 32);
        // 【 + 89 + 】 + Alex + / + 32 = 128
        $corp = str_repeat('星', 89);

        $name = $settings->nickname(['corp_name' => $corp, 'alias' => $alias] + self::VARS);

        $this->assertSame(128, Settings::NAME_LIMIT);
        $this->assertSame('【' . $corp . '】Alex/' . $alias, $name);
        $this->assertSame(128, mb_strlen($name));

        $cut = $settings->nickname(['corp_name' => str_repeat('星', 200), 'alias' => $alias] + self::VARS);

        $this->assertSame(128, mb_strlen($cut));
        $this->assertSame('【' . str_repeat('星', 127), $cut);
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> 模板、有外号「老王」时的昵称、没有外号时的昵称 */
    public static function aliasFormats(): array
    {
        return [
            ['【%corp_name%】%main_name%/%alias%', '【星海】Alex/老王', '【星海】Alex'],
            ['[%corp_ticker%] %main_name% - %alias%', '[CORP] Alex - 老王', '[CORP] Alex'],
            ['%main_name% (%alias%)', 'Alex (老王)', 'Alex'],
            ['【%alias%】%main_name%', '【老王】Alex', 'Alex'],
            ['%alias%/%main_name%', '老王/Alex', 'Alex'],
            ['%main_name% | %alias% | %corp_ticker%', 'Alex | 老王 | CORP', 'Alex | CORP'],
            ['%main_name%·%alias%', 'Alex·老王', 'Alex'],
            ['%main_name% %alias%', 'Alex 老王', 'Alex'],
            // 模板里没有 %alias%:外号不影响昵称
            ['[%corp_ticker%] %main_name%', '[CORP] Alex', '[CORP] Alex'],
        ];
    }

    #[DataProvider('aliasFormats')]
    public function testAliasPlaceholderLeavesNoDanglingSeparator(string $format, string $with, string $without): void
    {
        $settings = $this->settings($format);

        $this->assertSame($with, $settings->nickname(['alias' => '老王'] + self::VARS));
        $this->assertSame($without, $settings->nickname(['alias' => ''] + self::VARS));
        // 目录没给 alias 这一项时与空外号一样
        $this->assertSame($without, $settings->nickname(self::VARS));
    }

    public function testEmptyAliasKeepsSeparatorsThatBelongToOtherPlaceholders(): void
    {
        // 角色名里自带的 / 与 - 不能被当成外号的分隔符吃掉
        $settings = $this->settings('%main_name%/%alias%');

        $this->assertSame('A/B - C', $settings->nickname(['main_name' => 'A/B - C', 'alias' => '']));
        $this->assertSame('A/B - C/老王', $settings->nickname(['main_name' => 'A/B - C', 'alias' => '老王']));
    }

    public function testUsesAliasFollowsTheFormat(): void
    {
        $this->assertTrue($this->settings('【%corp_name%】%main_name%/%alias%')->usesAlias());
        $this->assertFalse($this->settings(Settings::DEFAULT_FORMAT)->usesAlias());
    }

    public function testCleanAliasTrimsControlCharactersAndLength(): void
    {
        $this->assertSame('老王', Settings::cleanAlias("  老王\r\n\t "));
        $this->assertSame('a b', Settings::cleanAlias("a\x00\x07\n b"));
        $this->assertSame('', Settings::cleanAlias(" \n\t "));
        $this->assertSame(str_repeat('王', 32), Settings::cleanAlias(str_repeat('王', 40)));
    }

    public function testNameOverrideWinsOverTemplateAndAlias(): void
    {
        $main = (object) ['character_id' => 9001, 'name' => 'Alex', 'affiliation' => null];
        $profile = FakeProfile::make('m1', []);
        $profile->setRelation('user', (object) ['id' => 1, 'name' => 'seat-user', 'main_character' => $main, 'characters' => collect([$main])]);
        $settings = $this->settings('[%corp_ticker%] %main_name%/%alias%');

        // 没有军团资料:空的 [] 连同括号去掉
        $this->assertSame('Alex/老王', SeatDirectory::describe($profile, $settings, '老王')['name']);
        $this->assertSame('Alex', SeatDirectory::describe($profile, $settings)['name']);
        $this->assertSame('9001', SeatDirectory::describe($profile, $settings, '老王')['externalId']);

        $profile->forceFill(['name_override' => 'FC 指定名']);

        $this->assertSame('FC 指定名', SeatDirectory::describe($profile, $settings, '老王')['name']);
    }

    public function testMigrationCreatesTheTableAndAliasCanBeSavedAndCleared(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $container = new Container();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);

        $migration = require self::MIGRATION;
        $migration->up();

        $this->assertTrue(Schema::hasTable(SeatDirectory::ALIASES));
        $this->assertSame(['user_id', 'alias', 'created_at', 'updated_at'], Schema::getColumnListing(SeatDirectory::ALIASES));

        $directory = new SeatDirectory();

        $this->assertSame('', $directory->alias(7));

        $directory->saveAlias(7, '老王');
        $directory->saveAlias(8, 'Other');
        $this->assertSame('老王', $directory->alias(7));

        // 再存一次是更新,不会多出一行
        $directory->saveAlias(7, '小王');
        $this->assertSame('小王', $directory->alias(7));
        $this->assertSame(2, $capsule->getConnection()->table(SeatDirectory::ALIASES)->count());

        // 存空串即清除,别人的不受影响
        $directory->saveAlias(7, '');
        $this->assertSame('', $directory->alias(7));
        $this->assertSame('Other', $directory->alias(8));
        $this->assertSame(1, $capsule->getConnection()->table(SeatDirectory::ALIASES)->count());

        $migration->down();
        $this->assertFalse(Schema::hasTable(SeatDirectory::ALIASES));
    }

    public function testProviderLoadsTheMigrations(): void
    {
        $this->assertFileExists(self::MIGRATION);
        $this->assertStringContainsString(
            "loadMigrationsFrom(__DIR__ . '/database/migrations')",
            file_get_contents((new ReflectionClass(RallyVoxConnectorServiceProvider::class))->getFileName()),
        );
    }
}
