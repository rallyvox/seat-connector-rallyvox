<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use PhpToken;
use RallyVox\Seat\Connector\Driver\RallyVoxClient;
use RallyVox\Seat\Connector\RallyVoxConnectorServiceProvider;
use ReflectionClass;
use Seat\Services\AbstractSeatPlugin;
use Warlof\Seat\Connector\Drivers\Driver;

/**
 * 与 SeAT 5(eveseat/web ^5.0)和 warlof/seat-connector ^3.0 的结构契约:
 * 驱动定义、约定路由、侧边栏、权限、语言包、模板。不启动完整的 SeAT,只用它们各自的校验与编译组件。
 */
class ContractTest extends TestCase
{
    private const SRC = __DIR__ . '/../src';

    private const NS = 'seat-connector-rallyvox::seat.';

    public function testEveryClassLoadsAgainstInstalledSeatPackages(): void
    {
        // 逐个加载 src 下的类:父类 / 接口缺失或方法签名不兼容会在这里直接致命错误
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        $loaded = 0;

        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::SRC) + 1));

            if (! preg_match('#^(?!Config/|Http/routes|resources/|database/)(.+)\.php$#', $relative, $match)) {
                continue;
            }

            $class = 'RallyVox\\Seat\\Connector\\' . str_replace('/', '\\', $match[1]);
            $this->assertTrue(class_exists($class) || interface_exists($class), $class . ' 无法加载');
            $loaded++;
        }

        $this->assertSame(17, $loaded);
    }

    public function testDriverDefinitionPassesConnectorValidation(): void
    {
        $config = require self::SRC . '/Config/seat-connector.config.php';

        // 连接器 Settings 页就是用这个类校验并渲染驱动卡片的:结构不对会抛异常
        $driver = new Driver($config);

        $this->assertSame('rallyvox', $driver->getName());
        $this->assertSame(RallyVoxClient::class, $driver->getClient());
        $this->assertSame(
            ['base_url', 'bot_token', 'nickname_format', 'sync_alts', 'kick_mode', 'sync_blacklist', 'removal_guard'],
            $driver->getSettings()->map(fn ($field) => $field->getName())->all(),
        );
    }

    public function testProviderIsASeatPluginDiscoverableByComposer(): void
    {
        $provider = new ReflectionClass(RallyVoxConnectorServiceProvider::class);

        $this->assertTrue($provider->isSubclassOf(AbstractSeatPlugin::class));
        $this->assertTrue($provider->isInstantiable());

        $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

        $this->assertSame('seat-plugin', $composer['type']);
        $this->assertSame('GPL-2.0-or-later', $composer['license']);
        $this->assertSame([RallyVoxConnectorServiceProvider::class], $composer['extra']['laravel']['providers']);
        $this->assertSame('^5.0', $composer['require']['eveseat/web']);
        // 2.x 只支持 SeAT 4;SeAT 5 对应 3.x
        $this->assertSame('^3.0', $composer['require']['warlof/seat-connector']);

        // SeAT 用这两个值拼 Packagist 地址检查插件更新
        $instance = $provider->newInstanceWithoutConstructor();
        $this->assertSame($composer['name'], $instance->getPackagistVendorName() . '/' . $instance->getPackagistPackageName());
    }

    public function testRoutesRequiredByConnectorAreRegistered(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $container->instance('router', $router);
        Facade::setFacadeApplication($container);

        require self::SRC . '/Http/routes.php';

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        $routes = [];

        foreach ($router->getRoutes() as $route) {
            $routes[$route->getName()] = [implode('|', array_diff($route->methods(), ['HEAD'])), $route->uri(), $route->gatherMiddleware()];
        }

        // warlof/seat-connector 的 docs/ImplementDriver.md 规定的三条(名称与路径)
        $this->assertSame(['GET', 'seat-connector/registration/rallyvox'], array_slice($routes['seat-connector.drivers.rallyvox.registration'], 0, 2));
        $this->assertSame(['GET', 'seat-connector/registration/rallyvox/callback'], array_slice($routes['seat-connector.drivers.rallyvox.registration.callback'], 0, 2));
        $this->assertSame(['POST', 'seat-connector/settings/rallyvox'], array_slice($routes['seat-connector.drivers.rallyvox.settings'], 0, 2));
        // 激活页「自定义外号」表单的提交地址
        $this->assertSame(['POST', 'seat-connector/registration/rallyvox/alias'], array_slice($routes['seat-connector.drivers.rallyvox.alias'], 0, 2));

        // 每条路由都要登录,并各有一道 SeAT 权限
        $expected = [
            'seat-connector.drivers.rallyvox.registration'          => 'can:seat-connector.view',
            'seat-connector.drivers.rallyvox.registration.callback' => 'can:seat-connector.view',
            'seat-connector.drivers.rallyvox.alias'                 => 'can:seat-connector.view',
            'seat-connector.drivers.rallyvox.settings'              => 'can:global.superuser',
            'rallyvox.settings'                                     => 'can:global.superuser',
            'rallyvox.settings.test'                                => 'can:global.superuser',
            'rallyvox.activity'                                     => 'can:rallyvox.reports',
            'rallyvox.rollcall'                                     => 'can:rallyvox.reports',
            'rallyvox.rollcall.export'                              => 'can:rallyvox.reports',
            'rallyvox.alts'                                         => 'can:rallyvox.audit',
            'rallyvox.alerts'                                       => 'can:rallyvox.alerts',
            'rallyvox.alerts.send'                                  => 'can:rallyvox.alerts',
        ];

        $this->assertSame(array_keys($expected), array_keys($routes));

        foreach ($expected as $name => $permission) {
            $this->assertSame(['web', 'auth', 'locale', $permission], $routes[$name][2], $name);
        }
    }

    public function testSidebarAndPermissionsAreConsistent(): void
    {
        $menu = (require self::SRC . '/Config/rallyvox.sidebar.php')['rallyvox'];
        $permissions = array_map(fn (string $key) => 'rallyvox.' . $key, array_keys(require self::SRC . '/Config/rallyvox.permissions.php'));
        $routes = file_get_contents(self::SRC . '/Http/routes.php');

        // SeAT 的 AbstractMenu::validate_menu 要求的键
        foreach (['name', 'icon', 'route_segment', 'entries'] as $key) {
            $this->assertArrayHasKey($key, $menu);
        }

        foreach ($menu['entries'] as $entry) {
            foreach (['name', 'icon', 'route', 'permission', 'label'] as $key) {
                $this->assertArrayHasKey($key, $entry);
            }

            $this->assertStringContainsString("name('" . $entry['route'] . "')", $routes);
            $this->assertContains($entry['permission'], [...$permissions, 'global.superuser']);
        }

        // 父菜单对持有任一子权限的人可见
        $this->assertSame([...$permissions, 'global.superuser'], $menu['permission']);
    }

    public function testEnglishAndChineseLanguagePacksMatch(): void
    {
        $en = $this->flatten(require self::SRC . '/resources/lang/en/seat.php');
        $zh = $this->flatten(require self::SRC . '/resources/lang/zh-CN/seat.php');

        $this->assertSame(array_keys($en), array_keys($zh), '中英语言包的键必须一一对应且顺序一致');

        foreach ($en as $key => $text) {
            // 占位符(:guild、:count ...)两边要一致
            preg_match_all('/:[a-z_]+/', $text, $a);
            preg_match_all('/:[a-z_]+/', $zh[$key], $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], $key . ' 的占位符不一致');
            $this->assertNotSame('', trim($zh[$key]), $key);
        }
    }

    public function testEveryTranslationKeyUsedInCodeExists(): void
    {
        $known = $this->flatten(require self::SRC . '/resources/lang/en/seat.php');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        $used = [];

        foreach ($files as $file) {
            preg_match_all("/seat-connector-rallyvox::seat\.([A-Za-z0-9_.]+)(')?/", file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                // 以点或下划线结尾的是运行时拼接的前缀(errors.<code>、kick_mode_<mode> 等),下面单独核对
                if (isset($match[2]) && ! preg_match('/[._]$/', $match[1])) {
                    $used[$match[1]] = true;
                }
            }
        }

        $this->assertGreaterThan(80, count($used));
        $this->assertSame([], array_values(array_diff(array_keys($used), array_keys($known))), '代码里用到了语言包没有的键');

        // 运行时拼接的键
        foreach (['demote_guest', 'kick', 'ban'] as $mode) {
            $this->assertArrayHasKey('kick_mode_' . $mode, $known);
        }

        foreach (['ca', 'ca2', 'vip', 'member', 'guest'] as $role) {
            $this->assertArrayHasKey('role_' . $role, $known);
        }

        // BOT-API.md 第 2 节列出的错误码都有对应说明(外加激活接口实际会回的 err.botCrossGuild)
        foreach (['params', 'caScope', 'ca2Scope', 'botToken', 'botScope', 'botProtectedRole', 'banned', 'memberMissing', 'eveBoundOther', 'memberLimit', 'tooLarge', 'botRate',
            'alertTitle', 'alertRoom', 'alertStart', 'alertScope', 'alertNobody', 'alertRate', 'botCrossGuild', 'network'] as $code) {
            $this->assertArrayHasKey('errors.' . $code, $known);
        }
    }

    public function testBladeViewsCompileToValidPhp(): void
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $views = glob(self::SRC . '/resources/views/*.blade.php');

        $this->assertCount(6, $views);

        foreach ($views as $view) {
            $compiled = $compiler->compileString(file_get_contents($view));

            // TOKEN_PARSE 会对编译结果做完整语法分析,有错即抛 ParseError
            $this->assertNotEmpty(PhpToken::tokenize($compiled, TOKEN_PARSE), basename($view));
            // 凡是表单都带 CSRF 令牌
            $this->assertSame(substr_count($compiled, 'method="post"'), substr_count($compiled, 'csrf_field()'), basename($view));
            // 不用 {!! !!} 输出未转义内容
            $this->assertStringNotContainsString('{!!', file_get_contents($view), basename($view));
        }
    }

    /** @return array<string, string> 点号路径 => 文本 */
    private function flatten(array $lines, string $prefix = ''): array
    {
        $flat = [];

        foreach ($lines as $key => $value) {
            $flat += is_array($value) ? $this->flatten($value, $prefix . $key . '.') : [$prefix . $key => $value];
        }

        return $flat;
    }
}
