<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use RallyVox\Seat\Connector\Listeners\PolicyJobListener;
use Seat\Services\AbstractSeatPlugin;

class RallyVoxConnectorServiceProvider extends AbstractSeatPlugin
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            include __DIR__ . '/Http/routes.php';
        }

        $this->loadViewsFrom(__DIR__ . '/resources/views', 'seat-connector-rallyvox');
        $this->loadTranslationsFrom(__DIR__ . '/resources/lang', 'seat-connector-rallyvox');
        $this->loadMigrationsFrom(__DIR__ . '/database/migrations');

        // 策略任务前后攒批 / 提交,见 PolicyJobListener
        Event::listen([JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class], PolicyJobListener::class);
    }

    public function register(): void
    {
        // 驱动发现:warlof/seat-connector 遍历 seat-connector.drivers.* 找到本驱动
        $this->mergeConfigFrom(__DIR__ . '/Config/seat-connector.config.php', 'seat-connector.drivers.rallyvox');
        $this->mergeConfigFrom(__DIR__ . '/Config/rallyvox.sidebar.php', 'package.sidebar');

        $this->registerPermissions(__DIR__ . '/Config/rallyvox.permissions.php', 'rallyvox');
    }

    public function getName(): string
    {
        return 'RallyVox Connector';
    }

    public function getPackageRepositoryUrl(): string
    {
        return 'https://github.com/rallyvox/seat-connector-rallyvox';
    }

    public function getPackagistPackageName(): string
    {
        return 'seat-connector-rallyvox';
    }

    public function getPackagistVendorName(): string
    {
        return 'rallyvox';
    }
}
