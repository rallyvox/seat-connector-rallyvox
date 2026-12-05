<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use RallyVox\Seat\Connector\Api\ApiException;
use RallyVox\Seat\Connector\Driver\RallyVoxClient;
use RallyVox\Seat\Connector\Driver\SeatDirectory;
use RallyVox\Seat\Connector\Support\Settings;
use Seat\Web\Http\Controllers\Controller;
use Warlof\Seat\Connector\Exceptions\DriverSettingsException;

class SettingsController extends Controller
{
    public function index()
    {
        return view('seat-connector-rallyvox::settings', ['settings' => setting(SeatDirectory::SETTING, true)]);
    }

    /**
     * 保存配置。连接器自带的设置卡片与本插件的配置页都提交到这里。
     * 令牌只存密文(bot_token_encrypted);bot_token 存脱敏值,供两处表单回显。
     */
    public function store(Request $request)
    {
        $request->validate([
            'base_url'        => 'required|url|max:200',
            'bot_token'       => 'nullable|string|max:120',
            'nickname_format' => 'nullable|string|max:120',
            'kick_mode'       => 'nullable|in:' . implode(',', Settings::KICK_MODES),
            'removal_guard'   => 'nullable|integer|min:0|max:100',
        ]);

        $old = setting(SeatDirectory::SETTING, true);
        $token = (string) $request->input('bot_token');

        // 留空或原样提交脱敏值 = 不改令牌
        $encrypted = $token !== '' && $token !== ($old->bot_token ?? null)
            ? Crypt::encryptString($token)
            : ($old->bot_token_encrypted ?? null);

        if ($encrypted === null) {
            return redirect()->back()->withInput($request->except('bot_token'))
                ->with('error', trans('seat-connector-rallyvox::seat.token_required'));
        }

        setting([SeatDirectory::SETTING, (object) [
            'base_url'            => rtrim($request->input('base_url'), '/'),
            'bot_token'           => Settings::mask(Crypt::decryptString($encrypted)),
            'bot_token_encrypted' => $encrypted,
            'nickname_format'     => $request->input('nickname_format') ?: Settings::DEFAULT_FORMAT,
            'sync_alts'           => $request->boolean('sync_alts'),
            'kick_mode'           => $request->input('kick_mode') ?: 'kick',
            'sync_blacklist'      => $request->boolean('sync_blacklist'),
            // 留空 = 默认 20;填 0 = 关闭熔断
            'removal_guard'       => $request->filled('removal_guard') ? (int) $request->input('removal_guard') : Settings::REMOVAL_GUARD,
        ]], true);

        RallyVoxClient::tearDown();

        // 保存后顺带测一次连接,结果随跳转回显
        return $this->test();
    }

    /**
     * 测试连接:拉 /meta 回显社区名称与频道数,并探测令牌的权限范围。
     */
    public function test()
    {
        try {
            $api = SeatDirectory::api();
            $meta = $api->meta();
            $scopes = array_keys(array_filter($api->scopes()));
        } catch (DriverSettingsException) {
            return redirect()->back()->with('error', trans('seat-connector-rallyvox::seat.not_configured'));
        } catch (ApiException $e) {
            return redirect()->back()->with('error', trans('seat-connector-rallyvox::seat.test_failed', ['reason' => ErrorText::of($e)]));
        }

        $message = trans('seat-connector-rallyvox::seat.test_ok', [
            'guild'  => $meta['guild']['name'],
            'rooms'  => count($meta['rooms']),
            'groups' => count($meta['groups']),
            'scopes' => implode(', ', $scopes),
        ]);

        // 建号、踢人、拉黑都要 members:write,缺了就明确提醒
        if (! in_array('members:write', $scopes, true)) {
            return redirect()->back()->with('warning', $message . ' ' . trans('seat-connector-rallyvox::seat.test_no_write'));
        }

        return redirect()->back()->with('success', $message);
    }
}
