<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Http\Controllers;

use RallyVox\Seat\Connector\Api\ApiException;
use RallyVox\Seat\Connector\Driver\SeatDirectory;
use RallyVox\Seat\Connector\Support\PolicyBatch;
use RallyVox\Seat\Connector\Support\SetMapper;
use RallyVox\Seat\Connector\Support\Settings;
use Seat\Web\Http\Controllers\Controller;
use Warlof\Seat\Connector\Events\EventLogger;
use Warlof\Seat\Connector\Exceptions\DriverSettingsException;
use Warlof\Seat\Connector\Models\User;

/**
 * 玩家一键免密进语音(Connector → Identities → RallyVox):
 * 按 SeAT 策略算出主号 / 小号 / 昵称 / 马甲与权限组 → sync 幂等建号 → activate 拿 15 分钟一次性确认登录链接。
 */
class RegistrationController extends Controller
{
    public function activate()
    {
        try {
            $settings = SeatDirectory::settings();
            $api = SeatDirectory::api();
        } catch (DriverSettingsException) {
            return $this->fail(trans('seat-connector-rallyvox::seat.not_configured'));
        }

        // 还没注册过时用一条未保存的记录来算策略(allowedSets 只依赖 connector_type 与 user_id)
        $profile = User::firstOrNew(['connector_type' => Settings::DRIVER, 'user_id' => auth()->user()->id]);
        $sets = $profile->allowedSets();
        $described = SeatDirectory::describe($profile, $settings);

        if ($described['identities'] === null) {
            return $this->fail(trans('seat-connector-rallyvox::seat.no_character'));
        }

        try {
            // 命中黑名单集合:把名下每个角色都预拉黑(还没进过语音的也拦得住),不建号
            if ($settings->syncBlacklist && in_array(SetMapper::BLACKLIST, $sets, true)) {
                foreach ($described['identities'] as $identity) {
                    $api->ban(['provider' => 'eve', 'externalId' => $identity['id'], 'name' => $identity['name'], 'reason' => 'SeAT']);
                }

                return $this->fail(trans('seat-connector-rallyvox::seat.errors.banned'));
            }

            $access = SetMapper::resolve(array_values(array_diff($sets, [SetMapper::BLACKLIST])));

            if ($access === null) {
                return $this->fail(trans('seat-connector-rallyvox::seat.no_access'));
            }

            $member = $api->sync(PolicyBatch::payload($described, $access))['member'];

            // 这个语音账号已经关联在别的 SeAT 账号上(多半是角色换了账号):不抢,交给管理员在 User Mapping 里清理
            if (User::where('connector_type', Settings::DRIVER)->where('connector_id', $member['id'])->where('user_id', '<>', auth()->user()->id)->exists()) {
                event(new EventLogger(Settings::DRIVER, 'error', 'registration', sprintf(
                    'User %s (%d) tried to link RallyVox member %s which is already linked to another SeAT account.',
                    auth()->user()->name, auth()->user()->id, $member['id'],
                )));

                return $this->fail(trans('seat-connector-rallyvox::seat.already_linked'));
            }

            // 重新激活拿到的是另一个语音账号(主号换成了 RallyVox 不认识的角色):移出旧账号,免得它带着权限留在社区里
            if ($profile->exists && $profile->connector_id !== $member['id']) {
                try {
                    $api->removeMember($profile->connector_id);
                } catch (ApiException $e) {
                    if (! $e->is('err.memberMissing', 'err.botProtectedRole')) {
                        throw $e;
                    }
                }
            }

            $profile->fill([
                'connector_id'   => $member['id'],
                'unique_id'      => 'eve:' . $described['externalId'],
                'connector_name' => $member['name'],
            ])->save();

            $link = $api->activate($member['id']);
        } catch (ApiException $e) {
            return $this->fail(ErrorText::of($e));
        }

        event(new EventLogger(Settings::DRIVER, 'notice', 'registration', sprintf(
            'User %s (%d) has been registered with ID %s and UID %s',
            $profile->connector_name, $profile->user_id, $profile->connector_id, $profile->unique_id,
        )));

        return view('seat-connector-rallyvox::activate', [
            'url'       => $link['url'],
            'expiresAt' => (int) ($link['expiresAt'] / 1000),
            'member'    => $member,
            'error'     => null,
        ]);
    }

    /** 没有第三方授权回跳,这条约定路由只负责回到身份页 */
    public function callback()
    {
        return redirect()->route('seat-connector.identities');
    }

    private function fail(string $message)
    {
        return view('seat-connector-rallyvox::activate', ['url' => null, 'expiresAt' => null, 'member' => null, 'error' => $message]);
    }
}
