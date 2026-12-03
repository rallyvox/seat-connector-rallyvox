<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RallyVox\Seat\Connector\Api\ApiClient;

/**
 * 公共夹具:用 Guzzle 的 MockHandler 充当 HTTP Transport,并记录发出的每个请求。
 */
abstract class TestCase extends BaseTestCase
{
    public const BASE = 'https://voice.example.com';

    public const TOKEN = 'rvx_bot_test-token';

    /** @var array<int, array<string, mixed>> Guzzle 记录的已发出请求 */
    protected array $history = [];

    protected MockHandler $mock;

    /** 按顺序排好应答的客户端;应答可以是 Response、异常,或按请求现算的闭包 */
    protected function api(array $responses = []): ApiClient
    {
        $this->history = [];
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));

        // 故意带一个结尾斜杠,顺带验证地址拼接
        return new ApiClient(self::BASE . '/', self::TOKEN, new Client(['handler' => $stack]));
    }

    protected static function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    protected static function error(int $status, string $code, string $message = 'failed'): Response
    {
        return self::json(['error' => $message, 'code' => $code], $status);
    }

    /** sync-batch 的应答:默认每条都成功并回成员(id 为 m<外部 id>);$override 按批内下标改写个别结果 */
    protected static function batchReply(array $override = []): Closure
    {
        return function ($request) use ($override) {
            $results = [];

            foreach (json_decode((string) $request->getBody(), true)['members'] as $index => $input) {
                $results[] = ($override[$index] ?? []) + [
                    'index'     => $index,
                    'ok'        => true,
                    'created'   => false,
                    'protected' => false,
                    'member'    => self::member('m' . $input['externalId'], $input['role'], $input['groups'] ?? [], ['name' => $input['name'], 'scope' => $input['scope'] ?? null]),
                ];
            }

            return self::json(['results' => $results, 'summary' => ['total' => count($results)]]);
        };
    }

    /** 一条 /api/v1/members 记录 */
    protected static function member(string $id, string $role = 'member', array $groups = [], array $extra = []): array
    {
        $number = preg_replace('/\D/', '', $id) ?: '1';

        return $extra + [
            'id'               => $id,
            'name'             => 'Pilot ' . $number,
            'role'             => $role,
            'scope'            => null,
            'muted'            => false,
            'online'           => false,
            'room'             => null,
            'joinedAt'         => 1763900000000,
            'groups'           => $groups,
            'voiceSeconds'     => 0,
            'weekVoiceSeconds' => 0,
            'active'           => false,
            'level'            => 1,
            'identities'       => [[
                'provider' => 'eve', 'id' => $number, 'name' => 'Pilot ' . $number,
                'corpTicker' => 'ALPHA', 'corpName' => 'Alpha Corp', 'allianceTicker' => 'AAA', 'main' => true,
            ]],
        ];
    }

    /** GET /api/v1/meta 的应答体:两个顶级频道、一个隐藏的二级频道、两个权限组 */
    protected static function meta(string $lang = 'zh-CN'): array
    {
        $room = fn (string $id, string $name, ?string $parent, bool $hidden = false) => [
            'id' => $id, 'num' => 1001, 'name' => $name, 'parent' => $parent, 'mode' => 'free', 'minRole' => null, 'hidden' => $hidden, 'allowedGroups' => [],
        ];

        return [
            'guild'  => ['name' => 'Alpha', 'number' => 12345678, 'reception' => 'r-lobby', 'lang' => $lang, 'timeZone' => 'Asia/Shanghai'],
            'rooms'  => [$room('r-lobby', '大厅', null), $room('r-fleet', '舰队', null), $room('r-scout', '侦察', 'r-fleet', true)],
            'groups' => [['id' => 'g-super', 'name' => '超旗组'], ['id' => 'g-scout', 'name' => '侦察组']],
            'roles'  => [
                ['id' => 'ca', 'name' => '子频道管理员', 'nameEn' => 'Channel Admin'],
                ['id' => 'ca2', 'name' => '二级子频道管理员', 'nameEn' => 'Sub-channel Admin'],
                ['id' => 'member', 'name' => '成员', 'nameEn' => 'Member'],
                ['id' => 'vip', 'name' => 'VIP', 'nameEn' => 'VIP'],
                ['id' => 'guest', 'name' => '游客', 'nameEn' => 'Guest'],
            ],
        ];
    }

    /** 第 $index 个已发出请求的「方法 路径?查询」 */
    protected function sent(int $index): string
    {
        $request = $this->history[$index]['request'];
        $query = $request->getUri()->getQuery();

        return $request->getMethod() . ' ' . $request->getUri()->getPath() . ($query === '' ? '' : '?' . $query);
    }

    /** 第 $index 个已发出请求的 JSON 请求体 */
    protected function body(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }

    /** @return string[] 全部已发出请求的「方法 路径?查询」 */
    protected function allSent(): array
    {
        return array_map(fn (int $index) => $this->sent($index), array_keys($this->history));
    }
}
