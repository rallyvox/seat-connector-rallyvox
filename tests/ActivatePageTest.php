<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

/**
 * 激活页的真实渲染(真实的 Blade 模板、语言包与路由表;SeAT 的页面布局用 tests/stubs 里的桩顶替):
 * 昵称模板含 %alias% 时才出现外号表单,其余情况与原来一样一键进入。
 */
class ActivatePageTest extends TestCase
{
    private const SRC = __DIR__ . '/../src';

    private const READY = [
        'url'       => 'https://voice.example.com/api/auth/activate?token=abc',
        'expiresAt' => 1764850000,
        'member'    => ['id' => 'm1', 'name' => '【星海】Alex/老王'],
        'error'     => null,
    ];

    protected function tearDown(): void
    {
        Container::setInstance(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function render(array $data, string $locale = 'en'): string
    {
        $container = new Container();
        Container::setInstance($container);
        // 同一个用例里渲染多次:门面不能还握着上一次的路由器
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $files = new Filesystem();

        // 路由表:本插件的 routes.php,外加连接器自己的身份页(模板里的「返回」链接)
        $router = new Router(new Dispatcher($container), $container);
        $container->instance('router', $router);
        require self::SRC . '/Http/routes.php';
        $router->get('/seat-connector/identities', fn () => '')->name('seat-connector.identities');
        $router->getRoutes()->refreshNameLookups();
        $container->instance('url', new UrlGenerator($router->getRoutes(), Request::create('https://seat.example.com/')));

        $loader = new FileLoader($files, sys_get_temp_dir());
        $loader->addNamespace('seat-connector-rallyvox', self::SRC . '/resources/lang');
        $container->instance('translator', new Translator($loader, $locale));
        // @csrf 向会话要令牌
        $container->instance('session', new class
        {
            public function token(): string
            {
                return 'csrf-test-token';
            }
        });

        $resolver = new EngineResolver();
        $resolver->register('blade', fn () => new CompilerEngine(new BladeCompiler($files, sys_get_temp_dir()), $files));
        $factory = new Factory($resolver, new FileViewFinder($files, []), new Dispatcher($container));
        $factory->addNamespace('seat-connector-rallyvox', self::SRC . '/resources/views');
        $factory->addNamespace('web', __DIR__ . '/stubs/web');
        $container->instance('view', $factory);

        return $factory->make('seat-connector-rallyvox::activate', $data)->render();
    }

    public function testAliasFormIsShownWhenTheFormatUsesAlias(): void
    {
        $html = $this->render(self::READY + ['aliasEnabled' => true, 'alias' => '老王']);

        // 一键进入照旧:昵称预览与绿色按钮都在,不用先填表
        $this->assertStringContainsString('【星海】Alex/老王', $html);
        $this->assertStringContainsString('href="https://voice.example.com/api/auth/activate?token=abc" class="btn btn-success btn-lg"', $html);
        $this->assertStringContainsString('Enter RallyVox Voice', $html);

        $this->assertStringContainsString('<form method="post" action="https://seat.example.com/seat-connector/registration/rallyvox/alias"', $html);
        $this->assertStringContainsString('name="_token" value="csrf-test-token"', $html);
        $this->assertStringContainsString('name="alias" value="老王" maxlength="32"', $html);
        $this->assertStringContainsString('Custom alias (optional)', $html);
        $this->assertStringContainsString('Save &amp; update nickname', $html);
        $this->assertStringContainsString('no need to reconnect voice', $html);
    }

    public function testAliasFormIsPrefilledEmptyAndEscaped(): void
    {
        $empty = $this->render(self::READY + ['aliasEnabled' => true, 'alias' => '']);
        $this->assertStringContainsString('name="alias" value="" maxlength="32"', $empty);

        // 外号原样回填时要转义,不能把属性截断
        $odd = $this->render(self::READY + ['aliasEnabled' => true, 'alias' => 'a"><b>']);
        $this->assertStringContainsString('value="a&quot;&gt;&lt;b&gt;"', $odd);
        $this->assertStringNotContainsString('<b>', $odd);
    }

    public function testAliasFormIsHiddenWhenTheFormatHasNoAlias(): void
    {
        $html = $this->render(self::READY + ['aliasEnabled' => false, 'alias' => '']);

        $this->assertStringContainsString('Enter RallyVox Voice', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('name="alias"', $html);
    }

    public function testAliasFormIsHiddenOnError(): void
    {
        $html = $this->render(['url' => null, 'expiresAt' => null, 'member' => null, 'error' => 'No access', 'aliasEnabled' => false, 'alias' => '']);

        $this->assertStringContainsString('No access', $html);
        $this->assertStringContainsString('href="https://seat.example.com/seat-connector/identities"', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('btn-success', $html);
    }

    public function testAliasFormIsTranslated(): void
    {
        $html = $this->render(self::READY + ['aliasEnabled' => true, 'alias' => '老王'], 'zh-CN');

        $this->assertStringContainsString('自定义外号(选填)', $html);
        $this->assertStringContainsString('保存并更新语音昵称', $html);
        $this->assertStringContainsString('保存后会立即同步到 RallyVox,无需重连语音。', $html);
        $this->assertStringContainsString('进入 RallyVox 语音', $html);
    }
}
