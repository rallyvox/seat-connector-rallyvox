<?php

// SPDX-License-Identifier: GPL-2.0-or-later

use Illuminate\Support\Facades\Route;

Route::group([
    'namespace'  => 'RallyVox\Seat\Connector\Http\Controllers',
    'middleware' => ['web', 'auth', 'locale'],
], function (): void {

    // warlof/seat-connector 要求每个驱动注册的三条路由(名称与路径都是约定)
    Route::group(['prefix' => 'seat-connector'], function (): void {
        Route::get('/registration/rallyvox', 'RegistrationController@activate')
            ->name('seat-connector.drivers.rallyvox.registration')
            ->middleware('can:seat-connector.view');

        Route::get('/registration/rallyvox/callback', 'RegistrationController@callback')
            ->name('seat-connector.drivers.rallyvox.registration.callback')
            ->middleware('can:seat-connector.view');

        // 激活页的「自定义外号」表单(昵称模板含 %alias% 时才显示)
        Route::post('/registration/rallyvox/alias', 'RegistrationController@saveAlias')
            ->name('seat-connector.drivers.rallyvox.alias')
            ->middleware('can:seat-connector.view');

        Route::post('/settings/rallyvox', 'SettingsController@store')
            ->name('seat-connector.drivers.rallyvox.settings')
            ->middleware('can:global.superuser');
    });

    Route::group(['prefix' => 'rallyvox'], function (): void {
        Route::group(['middleware' => 'can:global.superuser'], function (): void {
            Route::get('/settings', 'SettingsController@index')->name('rallyvox.settings');
            Route::post('/settings/test', 'SettingsController@test')->name('rallyvox.settings.test');
        });

        Route::group(['middleware' => 'can:rallyvox.reports'], function (): void {
            Route::get('/activity', 'DirectorController@activity')->name('rallyvox.activity');
            Route::get('/rollcall', 'DirectorController@rollcall')->name('rallyvox.rollcall');
            Route::get('/rollcall/export', 'DirectorController@export')->name('rallyvox.rollcall.export');
        });

        Route::get('/alts', 'DirectorController@alts')->name('rallyvox.alts')->middleware('can:rallyvox.audit');

        Route::group(['middleware' => 'can:rallyvox.alerts'], function (): void {
            Route::get('/alerts', 'DirectorController@alertForm')->name('rallyvox.alerts');
            Route::post('/alerts', 'DirectorController@sendAlert')->name('rallyvox.alerts.send');
        });
    });
});
