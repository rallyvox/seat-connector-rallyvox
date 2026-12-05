<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Driver;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RallyVox\Seat\Connector\Api\ApiClient;
use RallyVox\Seat\Connector\Support\Directory;
use RallyVox\Seat\Connector\Support\Settings;
use Seat\Eveapi\Models\Alliances\Alliance;
use Seat\Eveapi\Models\Corporation\CorporationInfo;
use Warlof\Seat\Connector\Events\EventLogger;
use Warlof\Seat\Connector\Exceptions\DriverSettingsException;
use Warlof\Seat\Connector\Models\User;

/**
 * Directory 的 SeAT 实现:读驱动配置、已关联的身份,以及每个 SeAT 账号的主号 / 小号 / 军团资料。
 */
class SeatDirectory implements Directory
{
    public const SETTING = 'seat-connector.drivers.' . Settings::DRIVER;

    public const ALIASES = 'seat_rallyvox_aliases';

    /** @var array<int, object|null> 同一进程内按 id 记住查过的军团 / 联盟 */
    private static array $corporations = [];

    private static array $alliances = [];

    /**
     * @throws \Warlof\Seat\Connector\Exceptions\DriverSettingsException
     */
    public static function settings(): Settings
    {
        $raw = setting(self::SETTING, true);

        if (! is_object($raw) || empty($raw->base_url) || empty($raw->bot_token_encrypted)) {
            throw new DriverSettingsException('The RallyVox driver has not been configured yet.');
        }

        return new Settings(
            $raw->base_url,
            Crypt::decryptString($raw->bot_token_encrypted),
            $raw->nickname_format ?: Settings::DEFAULT_FORMAT,
            (bool) $raw->sync_alts,
            $raw->kick_mode,
            (bool) $raw->sync_blacklist,
            // 升级前保存的配置里没有这一项,按默认 20% 开启
            (int) ($raw->removal_guard ?? Settings::REMOVAL_GUARD),
        );
    }

    public static function api(): ApiClient
    {
        $settings = self::settings();

        return new ApiClient($settings->baseUrl, $settings->token);
    }

    public function linked(): array
    {
        return User::where('connector_type', Settings::DRIVER)->pluck('connector_id')->all();
    }

    public function profile(string $memberId): ?array
    {
        $profile = User::where('connector_type', Settings::DRIVER)->where('connector_id', $memberId)->first();

        return $profile ? self::describe($profile, self::settings(), $this->alias((int) $profile->user_id)) : null;
    }

    public function alias(int $userId): string
    {
        return (string) DB::table(self::ALIASES)->where('user_id', $userId)->value('alias');
    }

    /** 保存外号;空串表示清除 */
    public function saveAlias(int $userId, string $alias): void
    {
        if ($alias === '') {
            DB::table(self::ALIASES)->where('user_id', $userId)->delete();

            return;
        }

        DB::table(self::ALIASES)->updateOrInsert(['user_id' => $userId], ['alias' => $alias, 'updated_at' => now()]);
    }

    public function relink(string $oldMemberId, string $newMemberId): void
    {
        User::where('connector_type', Settings::DRIVER)->where('connector_id', $oldMemberId)->update(['connector_id' => $newMemberId]);
    }

    public function log(string $level, string $message): void
    {
        logger()->log($level, 'RallyVox: ' . $message);

        event(new EventLogger(Settings::DRIVER, $level, 'policy', $message));
    }

    /**
     * 把一个 SeAT 账号换算成同步参数里的外部身份、昵称与角色清单(主号在前,最多 20 个)。
     * 账号下已经没有任何角色时(授权全部失效),退回注册时记下的主号 id,不再刷新角色清单。
     * $alias 是该账号自填的外号,只在昵称模板含 %alias% 时用得上;User Mapping 里的覆盖名仍优先于模板。
     *
     * @return array{externalId: string, name: string, identities: ?array}
     */
    public static function describe(User $profile, Settings $settings, string $alias = ''): array
    {
        $user = $profile->user;
        $main = $user->main_character ?? $user->characters->first();

        if ($main === null) {
            return ['externalId' => substr((string) $profile->unique_id, 4), 'name' => $profile->connector_name, 'identities' => null];
        }

        $characters = $settings->syncAlts
            ? $user->characters->reject(fn ($character) => $character->character_id == $main->character_id)->prepend($main)->take(20)
            : collect([$main]);

        $identities = $characters->map(fn ($character) => self::identity($character, $character->character_id == $main->character_id))->values()->all();

        return [
            'externalId' => $identities[0]['id'],
            'name'       => $profile->name_override ?: $settings->nickname([
                'main_name'       => $identities[0]['name'],
                'corp_ticker'     => $identities[0]['corpTicker'],
                'corp_name'       => $identities[0]['corpName'],
                'alliance_ticker' => $identities[0]['allianceTicker'],
                'alliance_name'   => $identities[0]['allianceName'],
                'alias'           => $alias,
            ]),
            'identities' => $identities,
        ];
    }

    private static function identity($character, bool $main): array
    {
        $corporationId = $character->affiliation?->corporation_id;
        $allianceId = $character->affiliation?->alliance_id;
        $corporation = $corporationId ? (self::$corporations[$corporationId] ??= CorporationInfo::find($corporationId)) : null;
        $alliance = $allianceId ? (self::$alliances[$allianceId] ??= Alliance::find($allianceId)) : null;

        return [
            'provider'       => 'eve',
            'id'             => (string) $character->character_id,
            'name'           => (string) $character->name,
            'corpId'         => (string) ($corporationId ?? ''),
            'corpName'       => (string) ($corporation->name ?? ''),
            'corpTicker'     => (string) ($corporation->ticker ?? ''),
            'allianceId'     => (string) ($allianceId ?? ''),
            'allianceName'   => (string) ($alliance->name ?? ''),
            'allianceTicker' => (string) ($alliance->ticker ?? ''),
            'main'           => $main,
        ];
    }
}
