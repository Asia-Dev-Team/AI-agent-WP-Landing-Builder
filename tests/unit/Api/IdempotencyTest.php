<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\IdempotencyRelease;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Api\Support\ApiTestCase;

/**
 * Idempotency-Key на TrlCoreTestDb: аренда ключа (захват — отдельными запросами autocommit), повтор во время работы —
 * 409 trl_idempotency_in_progress с retry_after = 2; хранятся только ответы 2xx/3xx; ошибка освобождает ключ (у tx-маршрута
 * — вместе с откатом операции); исход unknown помечает ключ, повторы — trl_outcome_unknown; не-tx маршрут с истёкшей арендой
 * — unknown без повторного выполнения; tx-маршрут — перехват ключа с продлением expires_at; просроченный ключ удаляется только
 * без живой аренды (и сборкой мусора); канонический хэш запроса; некорректный ключ — 400.
 */
#[CoversClass(Idempotency::class)]
#[CoversClass(IdempotencyRelease::class)]
final class IdempotencyTest extends ApiTestCase
{
    private const T = 'wp_trl_idempotency';

    private int $calls = 0;

    private function idem(): Idempotency
    {
        return $this->c->get(Idempotency::class);
    }

    private function post(array $query = [], string $body = '{"n":1}', string $route = '/ai-landing/v1/items', string $method = 'POST', array $headers = ['Content-Type' => 'application/json']): \WP_REST_Request
    {
        return self::request($method, $route, $headers, $query, $body);
    }

    /** Операция: пишет строку в wp_trl_items и отвечает $status с ETag, Location и лишним заголовком. */
    private function op(int $status = 201, ?\Closure $during = null): \Closure
    {
        return function () use ($status, $during): \WP_REST_Response {
            $this->calls++;
            $this->db->insert('wp_trl_items', ['id' => 'it_' . $this->calls]);
            if ($during !== null) {
                $during();
            }
            $r = new \WP_REST_Response(['id' => 'it_' . $this->calls, 'in_tx' => $this->db->inTransaction()], $status);
            $r->header('ETag', '"1"');
            $r->header('Location', 'http://example.test/wp-json/ai-landing/v1/items/it_' . $this->calls);
            $r->header('X-Debug', 'not stored');
            return $r;
        };
    }

    private function throwing(\Throwable $e): \Closure
    {
        return function () use ($e): never {
            $this->calls++;
            $this->db->insert('wp_trl_items', ['id' => 'it_' . $this->calls]);
            throw $e;
        };
    }

    private function runError(string $key, \WP_REST_Request $req, \Closure $run, bool $tx = true): TrlException
    {
        try {
            $this->idem()->run($key, $req, $run, $tx);
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('TrlException expected');
    }

    private function row(): ?array
    {
        return $this->db->rows(self::T)[0] ?? null;
    }

    private static function at(int $offset): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    /** Строка ключа «упавшего воркера»: in_progress, чужой владелец, аренда и срок — со сдвигом от «сейчас». */
    private function deadClaim(string $key, \WP_REST_Request $req, ?int $leaseOffset, int $expiresOffset, string $state = 'in_progress'): void
    {
        $this->db->insert(self::T, [
            'key_hash' => hash('sha256', '7:' . $key), 'route' => $req->get_route(), 'method' => $req->get_method(),
            'request_hash' => Idempotency::requestHash($req), 'state' => $state, 'status' => $state === 'done' ? 200 : 0,
            'response' => $state === 'done' ? '{"data":{"old":true},"headers":{}}' : '', 'user_id' => 7, 'owner' => str_repeat('d', 32),
            'lease_until' => $leaseOffset === null ? null : self::at($leaseOffset), 'created_at' => self::at(-90000), 'expires_at' => self::at($expiresOffset),
        ]);
    }

    private function shape(): array
    {
        return array_map(static fn (string $q): string => (string) preg_replace('/^(INSERT IGNORE|UPDATE|SELECT|DELETE|INSERT)\b.*$/s', '$1', $q), $this->db->queries);
    }

    // ---------------------------------------------------------------- захват, выполнение, сохранение

    public function testTxRouteClaimsWithLeaseAndStoresInTheOperationTransaction(): void
    {
        $during = null;
        $resp = $this->idem()->run('key-1', $this->post(['b' => '2', 'a' => '1']), $this->op(201, function () use (&$during): void {
            $during = $this->row();
        }));
        self::assertSame(201, $resp->get_status());
        self::assertTrue($resp->get_data()['in_tx'], 'операция — в транзакции');
        self::assertSame('not stored', $resp->get_headers()['X-Debug'], 'первый ответ — как есть');
        self::assertArrayNotHasKey('Idempotent-Replayed', $resp->get_headers());
        self::assertSame(['SELECT', 'INSERT IGNORE', 'START TRANSACTION', 'SAVEPOINT trl_sp_0', 'INSERT', 'UPDATE', 'RELEASE SAVEPOINT trl_sp_0', 'COMMIT'], $this->shape(),
            'захват — в autocommit до транзакции; ответ — в той же транзакции, что и запись операции');

        self::assertSame('in_progress', $during['state']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $during['owner']);
        self::assertEqualsWithDelta(time() + Idempotency::LEASE_SECONDS, strtotime($during['lease_until'] . ' UTC'), 5, 'аренда');

        $row = $this->row();
        self::assertSame(hash('sha256', '7:key-1'), $row['key_hash'], 'ключ — на пользователя');
        self::assertSame(['/ai-landing/v1/items', 'POST', 'done', '201', '7', null], [$row['route'], $row['method'], $row['state'], $row['status'], $row['user_id'], $row['lease_until']]);
        self::assertSame(['data' => ['id' => 'it_1', 'in_tx' => true], 'headers' => ['ETag' => '"1"', 'Location' => 'http://example.test/wp-json/ai-landing/v1/items/it_1']], json_decode((string) $row['response'], true));
        self::assertSame(86400, strtotime($row['expires_at'] . ' UTC') - strtotime($row['created_at'] . ' UTC'), 'api.idempotency_ttl');
    }

    public function testRepeatReplaysStoredAnswerWithoutRunning(): void
    {
        $this->idem()->run('key-1', $this->post(), $this->op());
        $this->db->queries = [];
        $again = $this->idem()->run('key-1', $this->post(), $this->op());
        self::assertSame(1, $this->calls, 'операция не повторяется');
        self::assertSame([201, ['id' => 'it_1', 'in_tx' => true]], [$again->get_status(), $again->get_data()]);
        self::assertSame(['ETag' => '"1"', 'Location' => 'http://example.test/wp-json/ai-landing/v1/items/it_1', 'Idempotent-Replayed' => 'true'], $again->get_headers());
        self::assertSame(['SELECT'], $this->shape(), 'повтор — одно чтение, без транзакции и блокировок');
    }

    public function testSameKeyWhileFirstRunsIsInProgressWithRetryAfter(): void
    {
        $inner = null;
        $this->idem()->run('key-1', $this->post(), $this->op(201, function () use (&$inner): void {
            $inner = $this->runError('key-1', $this->post(), $this->op());
        }));
        self::assertSame('trl_idempotency_in_progress', $inner->errorCode);
        self::assertSame(409, $inner->status());
        self::assertSame(['retry_after' => 2], $inner->extra);
        self::assertSame(2, $inner->toWpError()->get_error_data()['retry_after']);
        self::assertSame(1, $this->calls, 'дубль не выполнялся');
        self::assertSame('done', $this->row()['state'], 'первый запрос дошёл до конца');
    }

    public function testDifferentRequestWithSameKeyIsMismatch(): void
    {
        $this->idem()->run('key-1', $this->post(), $this->op());
        $e = $this->runError('key-1', $this->post([], '{"n":2}'), $this->op());
        self::assertSame(['trl_idempotency_mismatch', 422, 'different_request'], [$e->errorCode, $e->status(), $e->errors[0]['reason']]);
        self::assertSame(1, $this->calls);
    }

    public function testKeysArePerUser(): void
    {
        $this->idem()->run('key-1', $this->post(), $this->op());
        trl_tests_set_user(new \WP_User(8, 'other', ['administrator'], []));
        $this->idem()->run('key-1', $this->post(), $this->op());
        self::assertSame(2, $this->calls);
        self::assertCount(2, $this->db->rows(self::T));
    }

    // ---------------------------------------------------------------- только 2xx/3xx; ошибка освобождает ключ

    /** @return iterable<string, array{int, bool}> */
    public static function statuses(): iterable
    {
        yield '200' => [200, true];
        yield '204' => [204, true];
        yield '302' => [302, true];
        yield '399' => [399, true];
        yield '400' => [400, false];
        yield '409' => [409, false];
        yield '422' => [422, false];
        yield '500' => [500, false];
        yield '503' => [503, false];
    }

    #[DataProvider('statuses')]
    public function testOnlySuccessfulAnswersAreStored(int $status, bool $stored): void
    {
        foreach ([true, false] as $tx) {
            $this->db->tables = [];
            $this->calls = 0;
            $first = $this->idem()->run('k', $this->post(), $this->op($status), $tx);
            self::assertSame($status, $first->get_status());
            self::assertSame($stored ? 'done' : null, $this->row()['state'] ?? null, 'tx=' . var_export($tx, true));
            $second = $this->idem()->run('k', $this->post(), $this->op($status), $tx);
            self::assertSame($stored ? 1 : 2, $this->calls, 'после ошибки повтор выполняет операцию снова');
            self::assertSame($stored ? 'true' : null, $second->get_headers()['Idempotent-Replayed'] ?? null);
            if (!$stored) {
                self::assertCount($tx ? 0 : 2, $this->db->rows('wp_trl_items'), $tx ? 'ответ-ошибка tx-маршрута откатывает операцию' : 'не-tx: записи — дело маршрута');
            }
        }
    }

    public function testExceptionRollsBackTxOperationAndReleasesKey(): void
    {
        $boom = new TrlException('trl_conflict');
        self::assertSame($boom, $this->runError('k', $this->post(), $this->throwing($boom)));
        self::assertSame([], $this->db->rows('wp_trl_items'), 'запись операции откачена');
        self::assertSame([], $this->db->rows(self::T), 'ключ освобождён');
        $this->idem()->run('k', $this->post(), $this->op());
        self::assertSame(2, $this->calls);

        $this->db->tables = [];
        $this->calls = 0;
        $plain = new \RuntimeException('bug');
        try {
            $this->idem()->run('k', $this->post(), $this->throwing($plain), false);
            self::fail('exception expected');
        } catch (\RuntimeException $e) {
            self::assertSame($plain, $e);
        }
        self::assertSame([], $this->db->rows(self::T), 'не-tx: ключ освобождён');
        self::assertCount(1, $this->db->rows('wp_trl_items'));
    }

    // ---------------------------------------------------------------- исход неизвестен

    public function testFailedCommitMarksKeyUnknownAndRepeatsGetOutcomeUnknown(): void
    {
        $this->db->failOn('/^COMMIT$/', 'MySQL server has gone away', 1);
        $e = $this->runError('k', $this->post(), $this->op());
        self::assertSame('trl_outcome_unknown', $e->errorCode);
        self::assertSame(['unknown', null], [$this->row()['state'], $this->row()['lease_until']]);

        $again = $this->runError('k', $this->post(), $this->op());
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown'], 500], [$again->errorCode, $again->extra, $again->status()]);
        self::assertSame(1, $this->calls, 'вслепую не повторяется');
    }

    public function testUnknownOutcomeOfNonTxOperationMarksKey(): void
    {
        $e = $this->runError('k', $this->post(), $this->throwing(new TrlException('trl_outcome_unknown', '', [], null, ['outcome' => 'unknown'])), false);
        self::assertSame('trl_outcome_unknown', $e->errorCode);
        self::assertSame('unknown', $this->row()['state']);
    }

    public function testNonTxKeyWithExpiredLeaseIsUnknownAndNotRunAgain(): void
    {
        $req = $this->post();
        $this->deadClaim('k', $req, -10, 3600);
        $e = $this->runError('k', $req, $this->op(), false);
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown']], [$e->errorCode, $e->extra]);
        self::assertSame(0, $this->calls, 'упавший воркер мог применить операцию — второй раз не выполняется');
        self::assertSame(['unknown', null], [$this->row()['state'], $this->row()['lease_until']]);
        self::assertSame('trl_outcome_unknown', $this->runError('k', $req, $this->op(), false)->errorCode);
    }

    public function testTxKeyWithExpiredLeaseIsTakenOverAndKeptAlive(): void
    {
        $req = $this->post();
        $this->deadClaim('k', $req, -10, 60);
        $owner = null;
        $resp = $this->idem()->run('k', $req, $this->op(201, function () use (&$owner): void {
            $owner = $this->row();
        }));
        self::assertSame(201, $resp->get_status());
        self::assertSame(1, $this->calls, 'tx-маршрут: упавший воркер откачен MySQL — перехват безопасен');
        self::assertNotSame(str_repeat('d', 32), $owner['owner']);
        self::assertEqualsWithDelta(time() + Idempotency::LEASE_SECONDS, strtotime($owner['lease_until'] . ' UTC'), 5);
        self::assertEqualsWithDelta(time() + 86400, strtotime($this->row()['expires_at'] . ' UTC'), 5, 'expires_at продлён за новую аренду');
        self::assertSame('done', $this->row()['state']);
    }

    public function testLiveLeaseOfAnotherWorkerIsInProgress(): void
    {
        $req = $this->post();
        $this->deadClaim('k', $req, 100, 3600);
        self::assertSame('trl_idempotency_in_progress', $this->runError('k', $req, $this->op())->errorCode);
        self::assertSame(0, $this->calls);
    }

    public function testLostLeaseWhileStoringIsInProgressAndRollsBack(): void
    {
        $e = $this->runError('k', $this->post(), $this->op(201, function (): void {
            // аренда кончилась, ключ перехватил другой запрос
            $this->db->external("UPDATE wp_trl_idempotency SET owner = 'other' WHERE state = 'in_progress'");
        }));
        self::assertSame('trl_idempotency_in_progress', $e->errorCode);
        self::assertSame([], $this->db->rows('wp_trl_items'), 'операция откачена');
        self::assertSame(['other', 'in_progress'], [$this->row()['owner'], $this->row()['state']], 'чужой захват не тронут: освобождается только свой (по owner)');
    }

    public function testNonTxStoreFailureKeepsClaimSoQuickRepeatIsInProgress(): void
    {
        $this->db->failOn("/^UPDATE wp_trl_idempotency SET state = 'done'/", 'gone', 1);
        $resp = $this->idem()->run('k', $this->post(), $this->op(), false);
        self::assertSame(201, $resp->get_status(), 'операция применена — ответ отдаётся');
        self::assertSame('in_progress', $this->row()['state']);
        self::assertStringContainsString('idempotent answer not stored', $this->errorLog());
        self::assertSame('trl_idempotency_in_progress', $this->runError('k', $this->post(), $this->op(), false)->errorCode);
        self::assertSame(1, $this->calls);
    }

    // ---------------------------------------------------------------- срок и сборка мусора

    public function testExpiredKeyIsDeletedOnlyWithoutLiveLease(): void
    {
        $req = $this->post();
        $this->deadClaim('k', $req, null, -10, 'done');
        $resp = $this->idem()->run('k', $req, $this->op());
        self::assertSame(1, $this->calls, 'просроченный готовый ключ свободен');
        self::assertArrayNotHasKey('Idempotent-Replayed', $resp->get_headers());

        $this->db->tables = [];
        $this->deadClaim('k', $req, 100, -10);
        self::assertSame('trl_idempotency_in_progress', $this->runError('k', $req, $this->op())->errorCode, 'живая аренда держит ключ и после срока');
        self::assertCount(1, $this->db->rows(self::T));
    }

    public function testGarbageCollectionKeepsLiveLeases(): void
    {
        $rows = [
            'done-old' => ['done', null, -10],
            'lease-live' => ['in_progress', 100, -10],
            'lease-dead' => ['in_progress', -100, -10],
            'unknown-old' => ['unknown', null, -10],
            'fresh' => ['done', null, 3600],
        ];
        foreach ($rows as $key => [$state, $lease, $expires]) {
            $this->deadClaim($key, $this->post([], '{"k":"' . $key . '"}'), $lease, $expires, $state);
        }
        mt_srand(self::seedWithCleanup());
        $this->idem()->run('new', $this->post(), $this->op());
        self::assertCount(1, $this->db->queriesMatching('/^DELETE FROM wp_trl_idempotency WHERE expires_at < .* LIMIT 500$/'));
        $left = array_column($this->db->rows(self::T), 'key_hash');
        self::assertEqualsCanonicalizing([hash('sha256', '7:lease-live'), hash('sha256', '7:fresh'), hash('sha256', '7:new')], $left);
    }

    public function testWithoutGarbageCollectionNothingIsDeleted(): void
    {
        $this->idem()->run('new', $this->post(), $this->op());
        self::assertSame([], $this->db->queriesMatching('/^DELETE/'));
    }

    // ---------------------------------------------------------------- ключ и хэш запроса

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'пустой' => [''];
        yield '256 знаков' => [str_repeat('a', 256)];
        yield 'не ASCII' => ['ключ'];
        yield 'пробел' => ['a b'];
        yield 'управляющий' => ["a\tb"];
    }

    #[DataProvider('badKeys')]
    public function testBadKeyIsBadRequest(string $key): void
    {
        $e = $this->runError($key, $this->post(), $this->op());
        self::assertSame(['trl_bad_request', 400, 'bad_idempotency_key'], [$e->errorCode, $e->status(), $e->errors[0]['reason']]);
        self::assertSame(0, $this->calls);
        self::assertSame([], $this->db->queries);
    }

    public function testLongestVisibleAsciiKeyIsAccepted(): void
    {
        $this->idem()->run(str_repeat('~', 255), $this->post(), $this->op());
        self::assertSame(1, $this->calls);
    }

    public function testCanonicalRequestHash(): void
    {
        $h = static fn (\WP_REST_Request $r): string => Idempotency::requestHash($r);
        $base = $h($this->post(['b' => ['y' => '2', 'x' => '1'], 'a' => '1'], '{"a":1,"b":{"d":[1,2],"c":"x"}}'));
        self::assertSame($base, $h($this->post(['a' => '1', 'b' => ['x' => '1', 'y' => '2']], " {\n \"b\" : {\"c\":\"x\",\"d\":[1, 2]}, \"a\":1}\n")), 'порядок ключей, пробелы и порядок query не важны');
        self::assertNotSame($base, $h($this->post(['a' => '1', 'b' => ['x' => '1', 'y' => '2']], '{"a":1,"b":{"d":[2,1],"c":"x"}}')), 'порядок списка важен');
        self::assertNotSame($h($this->post([], '{"o":{}}')), $h($this->post([], '{"o":[]}')), '{} ≠ []');
        self::assertNotSame($h($this->post([], '{"n":1.0}')), $h($this->post([], '{"n":1}')), '1.0 ≠ 1');
        self::assertSame($h($this->post([], '')), $h($this->post([], "  \n")), 'пустое тело');
        self::assertNotSame($h($this->post()), $h($this->post([], '{"n":1}', '/ai-landing/v1/items', 'PUT')), 'метод');
        self::assertNotSame($h($this->post()), $h($this->post([], '{"n":1}', '/ai-landing/v1/other')), 'маршрут');
        self::assertNotSame($h($this->post([], '{"a":1,"b":2}', headers: ['Content-Type' => 'text/plain'])), $h($this->post([], '{"b":2,"a":1}', headers: ['Content-Type' => 'text/plain'])), 'не JSON — сырое тело');

        $tmp = (string) tempnam(sys_get_temp_dir(), 'trl-idem-');
        try {
            file_put_contents($tmp, 'one');
            $withFile = $this->post();
            $withFile->set_file_params(['file' => ['name' => 'a.png', 'size' => 3, 'tmp_name' => $tmp]]);
            $first = $h($withFile);
            self::assertNotSame($h($this->post()), $first, 'файлы учитываются');
            file_put_contents($tmp, 'two');
            self::assertNotSame($first, $h($withFile), 'содержимое файла (sha1)');
        } finally {
            unlink($tmp);
        }
    }
}
