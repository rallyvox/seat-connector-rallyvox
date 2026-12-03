<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Api;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * RallyVox 外部管理接口 `/api/v1/*` 的 HTTP 客户端(契约见主仓 docs/BOT-API.md,v0.5.4)。
 * 只负责收发与把错误统一成 ApiException,不含任何 SeAT 业务规则。
 */
class ApiClient
{
    public const BATCH_SIZE = 100;

    // sync-batch 请求体上限 256 KB,单批控制在 200 KB 以内
    public const BATCH_BYTES = 200_000;

    private readonly ClientInterface $http;

    private readonly string $baseUrl;

    public function __construct(string $baseUrl, private readonly string $token, ?ClientInterface $http = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = $http ?? new Client(['timeout' => 15, 'connect_timeout' => 5]);
    }

    /** 社区信息、频道、横向权限组与可授予身份(members:read) */
    public function meta(): array
    {
        return $this->request('GET', '/meta');
    }

    /**
     * 成员列表(members:read)。$query 可带 provider + externalId、online、room。
     *
     * @return array<int, array<string, mixed>>
     */
    public function members(array $query = []): array
    {
        return $this->request('GET', '/members', ['query' => $query])['members'];
    }

    /** 幂等建号 / 更新单个成员(members:write),返回 { member, created, protected? } */
    public function sync(array $member): array
    {
        return $this->request('POST', '/members/sync', ['json' => $member]);
    }

    /**
     * 批量同步(members:write):自动按 100 人(且不超过 200 KB)一批切片,每批只算 1 次限流。
     * 返回与输入一一对应的结果(index 已换算成整份输入里的下标);单条失败只记在该条里,不抛错。
     *
     * @param  array<int, array<string, mixed>>  $members
     * @return array<int, array<string, mixed>>
     */
    public function syncBatch(array $members): array
    {
        $results = $chunk = [];
        $bytes = $offset = 0;

        $send = function () use (&$results, &$chunk, &$bytes, &$offset): void {
            if ($chunk === []) {
                return;
            }

            $reply = $this->request('POST', '/members/sync-batch', ['json' => ['members' => $chunk]]);

            foreach ($reply['results'] as $result) {
                $result['index'] += $offset;
                $results[] = $result;
            }

            $offset += count($chunk);
            $chunk = [];
            $bytes = 0;
        };

        foreach (array_values($members) as $member) {
            $size = strlen(json_encode($member));

            // 满 100 人或再加一人就超过字节预算时先发出去(每人带满 20 个角色约 5 KB,100 人会超过 256 KB)
            if (count($chunk) === self::BATCH_SIZE || ($chunk !== [] && $bytes + $size > self::BATCH_BYTES)) {
                $send();
            }

            $chunk[] = $member;
            $bytes += $size;
        }

        $send();

        return $results;
    }

    /** 15 分钟一次性确认登录链接(members:write),返回 { url, expiresAt } */
    public function activate(string $memberId): array
    {
        return $this->request('POST', '/members/activate', ['json' => ['memberId' => $memberId]]);
    }

    /** 踢出社区;$ban 为 true 时同时拉黑(members:write) */
    public function removeMember(string $memberId, bool $ban = false, string $reason = ''): array
    {
        $query = $ban ? array_filter(['ban' => 1, 'reason' => $reason]) : [];

        return $this->request('DELETE', '/members/' . rawurlencode($memberId), ['query' => $query]);
    }

    /** 黑名单列表(members:read) */
    public function bans(): array
    {
        return $this->request('GET', '/bans')['bans'];
    }

    /** 按成员 id 或外部身份拉黑(members:write);还没进过语音的角色写预拉黑记录 */
    public function ban(array $body): array
    {
        return $this->request('POST', '/bans', ['json' => $body]);
    }

    /**
     * 同设备多号分组(audit:read)。
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function alts(): array
    {
        return $this->request('GET', '/alts')['groups'];
    }

    /** 发布作战通知(alerts:write),返回 { alert } */
    public function alert(array $body): array
    {
        return $this->request('POST', '/alerts', ['json' => $body]);
    }

    /**
     * 探测令牌的权限范围(/meta 不返回它)。读接口直接调用;写接口发空请求体试探:
     * 服务端先查权限范围再校验参数,有权限回 400、没有回 403 err.botScope,两种都不产生任何改动。
     *
     * @return array<string, bool>
     */
    public function scopes(): array
    {
        $probe = function (string $method, string $path): bool {
            try {
                $this->request($method, $path, $method === 'POST' ? ['json' => (object) []] : []);
            } catch (ApiException $e) {
                if ($e->is('err.botScope')) {
                    return false;
                }

                if ($e->status !== 400) {
                    throw $e;
                }
            }

            return true;
        };

        return [
            'members:read'  => $probe('GET', '/meta'),
            'members:write' => $probe('POST', '/members/sync'),
            'alerts:write'  => $probe('POST', '/alerts'),
            'audit:read'    => $probe('GET', '/alts'),
        ];
    }

    private function request(string $method, string $path, array $options = []): array
    {
        try {
            $response = $this->http->request($method, $this->baseUrl . '/api/v1' . $path, $options + [
                'http_errors' => false,
                'headers'     => ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw new ApiException(0, ApiException::NETWORK, $e->getMessage());
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);

        if ($status >= 400 || ! is_array($body)) {
            throw new ApiException($status, $body['code'] ?? 'err.http', $body['error'] ?? sprintf('HTTP %d', $status));
        }

        return $body;
    }
}
