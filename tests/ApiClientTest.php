<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use RallyVox\Seat\Connector\Api\ApiException;

class ApiClientTest extends TestCase
{
    public function testMetaSendsBearerTokenToVersionedPath(): void
    {
        $meta = $this->api([self::json(self::meta())])->meta();

        $this->assertSame('Alpha', $meta['guild']['name']);
        $this->assertSame('GET /api/v1/meta', $this->sent(0));

        $request = $this->history[0]['request'];
        $this->assertSame('voice.example.com', $request->getUri()->getHost());
        $this->assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
    }

    public function testMembersPassesRoomFilterForRollCall(): void
    {
        $members = $this->api([self::json(['members' => [self::member('m1')]])])->members(['room' => 'r-fleet']);

        $this->assertCount(1, $members);
        $this->assertSame('GET /api/v1/members?room=r-fleet', $this->sent(0));
    }

    public function testSyncPostsMemberAndReturnsCreatedFlag(): void
    {
        $result = $this->api([self::json(['member' => self::member('m9001'), 'created' => true], 201)])
            ->sync(['provider' => 'eve', 'externalId' => '9001', 'role' => 'member']);

        $this->assertTrue($result['created']);
        $this->assertSame('POST /api/v1/members/sync', $this->sent(0));
        $this->assertSame('9001', $this->body(0)['externalId']);
    }

    public function testSyncBatchSlicesInto100PerRequestAndRebasesIndexes(): void
    {
        $members = array_map(fn (int $n) => ['provider' => 'eve', 'externalId' => (string) $n, 'name' => 'P' . $n, 'role' => 'member'], range(1, 250));

        $results = $this->api([self::batchReply(), self::batchReply(), self::batchReply()])->syncBatch($members);

        // 250 人 = 3 次请求(100 / 100 / 50),每次只算 1 次限流
        $this->assertSame(array_fill(0, 3, 'POST /api/v1/members/sync-batch'), $this->allSent());
        $this->assertSame([100, 100, 50], array_map(fn (int $i) => count($this->body($i)['members']), [0, 1, 2]));

        // 结果与整份输入一一对应
        $this->assertSame(range(0, 249), array_column($results, 'index'));
        $this->assertSame('m250', $results[249]['member']['id']);
    }

    public function testSyncBatchAlsoSplitsByBodySizeToStayUnder256Kb(): void
    {
        // 100 人、每人带满 20 个角色:单个请求体约 500 KB,超过服务端 256 KB 上限,必须再按字节切
        $identity = fn (int $n) => [
            'provider' => 'eve', 'id' => (string) (2112000000 + $n), 'name' => 'Character Name Number ' . $n, 'corpId' => '98000001', 'corpName' => 'Some Long Corporation Name Here',
            'corpTicker' => 'ALPHA', 'allianceId' => '99000001', 'allianceName' => 'Some Long Alliance Name Here', 'allianceTicker' => 'AAAAA', 'main' => $n % 20 === 0,
        ];
        $members = array_map(fn (int $m) => [
            'provider' => 'eve', 'externalId' => (string) $m, 'name' => 'P' . $m, 'role' => 'member', 'groups' => [],
            'identities' => array_map(fn (int $i) => $identity($m * 20 + $i), range(0, 19)),
        ], range(1, 100));

        $this->assertGreaterThan(262144, strlen(json_encode(['members' => $members])));

        $results = $this->api(array_fill(0, 5, self::batchReply()))->syncBatch($members);

        $this->assertGreaterThan(1, count($this->history));

        foreach ($this->history as $entry) {
            $this->assertLessThan(262144, $entry['request']->getBody()->getSize());
        }

        // 切片后结果仍与输入一一对应,一个不多一个不少
        $this->assertSame(range(0, 99), array_column($results, 'index'));
        $this->assertSame('m100', $results[99]['member']['id']);
        $this->assertSame(100, array_sum(array_map(fn (int $i) => count($this->body($i)['members']), array_keys($this->history))));
    }

    public function testSyncBatchWithNothingToSendMakesNoRequest(): void
    {
        $this->assertSame([], $this->api()->syncBatch([]));
        $this->assertCount(0, $this->history);
    }

    public function testActivateReturnsOneTimeLink(): void
    {
        $link = $this->api([self::json(['url' => self::BASE . '/api/auth/activate?token=abc', 'expiresAt' => 1763900900000])])->activate('m1');

        $this->assertStringContainsString('/api/auth/activate?token=', $link['url']);
        $this->assertSame(['memberId' => 'm1'], $this->body(0));
    }

    public function testRemoveMemberKicksOrBans(): void
    {
        $api = $this->api([self::json(['ok' => true]), self::json(['ok' => true, 'ban' => ['id' => 'b1']])]);

        $api->removeMember('m1');
        $api->removeMember('m2', true, 'SeAT');

        $this->assertSame(['DELETE /api/v1/members/m1', 'DELETE /api/v1/members/m2?ban=1&reason=SeAT'], $this->allSent());
    }

    public function testBanAndAlertPostTheirBodies(): void
    {
        $api = $this->api([self::json(['ban' => ['id' => 'b1'], 'created' => true], 201), self::json(['alert' => 'a1'], 201)]);

        $api->ban(['provider' => 'eve', 'externalId' => '9001', 'reason' => 'SeAT']);
        $alert = $api->alert(['title' => 'Form up', 'room' => 'r-fleet', 'level' => 'urgent', 'external' => true]);

        $this->assertSame(['POST /api/v1/bans', 'POST /api/v1/alerts'], $this->allSent());
        $this->assertSame('a1', $alert['alert']);
        $this->assertTrue($this->body(1)['external']);
    }

    public function testErrorResponseBecomesApiExceptionWithCode(): void
    {
        try {
            $this->api([self::error(403, 'err.banned', '已在黑名单')])->sync(['provider' => 'eve', 'externalId' => '9001', 'role' => 'member']);
            $this->fail('应当抛出 ApiException');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('err.banned', $e->errorCode);
            $this->assertSame('已在黑名单', $e->getMessage());
            $this->assertTrue($e->is('err.botProtectedRole', 'err.banned'));
        }
    }

    public function testAltsWithoutAuditScopeIsRecognisable(): void
    {
        try {
            $this->api([self::error(403, 'err.botScope')])->alts();
            $this->fail('应当抛出 ApiException');
        } catch (ApiException $e) {
            $this->assertTrue($e->is('err.botScope'));
        }
    }

    public function testNetworkFailureAndNonJsonBodyAreNormalised(): void
    {
        try {
            $this->api([new ConnectException('timeout', new Request('GET', '/'))])->meta();
            $this->fail('应当抛出 ApiException');
        } catch (ApiException $e) {
            $this->assertSame(0, $e->status);
            $this->assertSame(ApiException::NETWORK, $e->errorCode);
        }

        try {
            $this->api([new Response(502, [], '<html>Bad Gateway</html>')])->meta();
            $this->fail('应当抛出 ApiException');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('err.http', $e->errorCode);
        }
    }

    public function testScopesProbeDistinguishesGrantedFromDenied(): void
    {
        $scopes = $this->api([
            self::json(self::meta()),               // members:read 有
            self::error(400, 'err.params'),         // members:write 有(过了权限检查才会报参数错)
            self::error(403, 'err.botScope'),       // alerts:write 没有
            self::error(403, 'err.botScope'),       // audit:read 没有
        ])->scopes();

        $this->assertSame(['members:read' => true, 'members:write' => true, 'alerts:write' => false, 'audit:read' => false], $scopes);
        $this->assertSame(['GET /api/v1/meta', 'POST /api/v1/members/sync', 'POST /api/v1/alerts', 'GET /api/v1/alts'], $this->allSent());

        // 试探用的写请求必须是空对象,不带任何会生效的字段
        $this->assertSame('{}', (string) $this->history[1]['request']->getBody());
    }

    public function testScopesProbeDoesNotSwallowAuthFailure(): void
    {
        $this->expectException(ApiException::class);

        $this->api([self::error(401, 'err.botToken')])->scopes();
    }
}
