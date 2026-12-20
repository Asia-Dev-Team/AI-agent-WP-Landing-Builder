<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Api\Support\ApiTestCase;

/**
 * Базовый REST-контроллер через тестовый наследник: регистрация маршрута и meta (tx, dry_run, confirm), права,
 * перевод исключений, каждая запись tx-маршрута — в транзакции (ответ ≥ 400 откатывает), универсальный dry_run,
 * Idempotency-Key для всех записей, тело JSON, If-Match и ревизии, автоматическая проверка X-Agent-Confirm,
 * пагинация, queryString, ответы с ETag и X-WP-Total, GET / через register_route с override.
 */
#[CoversClass(Controller::class)]
final class ControllerTest extends ApiTestCase
{
    private function req(string $method = 'POST', array $headers = [], array $query = [], ?string $body = null): \WP_REST_Request
    {
        return self::request($method, '/ai-landing/v1/test', $headers, $query, $body);
    }

    private function error(callable $fn): TrlException
    {
        try {
            $fn();
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('TrlException expected');
    }

    // ---------------------------------------------------------------- регистрация и права

    public function testRouteRegistersWithWordPressAndInRoutes(): void
    {
        $calls = array_values(array_filter($GLOBALS['trl_test_wp']['rest_routes'], static fn (array $r): bool => $r['route'] === '/items/(?P<id>it_[0-9]+)'));
        self::assertCount(3, $calls, 'GET, PATCH, DELETE одного шаблона');
        self::assertSame('ai-landing/v1', $calls[0]['namespace']);
        self::assertSame(['GET'], $calls[0]['args']['methods']);
        self::assertSame(['PATCH'], $calls[1]['args']['methods'], 'методы — в верхнем регистре');
        self::assertSame([$this->ctrl, 'permission'], $calls[0]['args']['permission_callback']);
        self::assertInstanceOf(\Closure::class, $calls[0]['args']['callback']);
        self::assertSame([], $calls[0]['args']['args']);

        $this->ctrl->addRoute('/things/{thing_id}/parts/{n}', ['get', 'post'], static fn (): array => [], [
            'params' => ['n' => '\d+'], 'summary' => 'S', 'description' => 'D', 'tags' => ['t'], 'request' => 'req', 'response' => 'resp',
            'query' => ['q' => 'x'], 'batch' => false, 'args' => ['q' => ['type' => 'string']],
        ]);
        $all = $this->c->get(Routes::class)->all();
        $r = $all[count($all) - 1];
        self::assertSame('/things/{thing_id}/parts/{n}', $r['template']);
        self::assertSame('/things/(?P<thing_id>[^/]+)/parts/(?P<n>\d+)', $r['regex']);
        self::assertSame(['GET', 'POST'], $r['methods']);
        self::assertSame(['S', 'D', ['t'], ['n' => '\d+'], 'req', 'resp', ['q' => 'x'], false], [$r['summary'], $r['description'], $r['tags'], $r['params'], $r['request'], $r['response'], $r['query'], $r['batch']]);
        $wp = $GLOBALS['trl_test_wp']['rest_routes'][count($GLOBALS['trl_test_wp']['rest_routes']) - 1];
        self::assertSame(['q' => ['type' => 'string']], $wp['args']['args']);
        self::assertSame($wp['args']['callback'], $r['callback'], 'тот же обёрнутый обработчик — и для REST, и для batch');

        $first = $all[0]; // POST /items: заданы только summary и tags
        self::assertSame(['/items', 'Create item.', ['test'], '', [], null, null, [], true, true, true, false],
            [$first['regex'], $first['summary'], $first['tags'], $first['description'], $first['params'], $first['request'], $first['response'], $first['query'], $first['batch'], $first['tx'], $first['dry_run'], $first['confirm']],
            'значения meta по умолчанию: tx = batch, dry_run — универсальный для tx, confirm — только у DELETE');
        self::assertSame([false, false, false], [$r['tx'], $r['dry_run'], $r['confirm']], 'batch = false → tx = false, без dry_run');
    }

    private function lastRoute(): array
    {
        $all = $this->c->get(Routes::class)->all();
        return $all[count($all) - 1];
    }

    public function testMetaTxDryRunConfirm(): void
    {
        $this->ctrl->addRoute('/a', 'POST', static fn (): array => [], ['batch' => false, 'dry_run' => true]);
        self::assertSame([false, false, true], [$this->lastRoute()['batch'], $this->lastRoute()['tx'], $this->lastRoute()['dry_run']]);
        $this->ctrl->addRoute('/b', 'POST', static fn (): array => [], ['batch' => false, 'tx' => true]);
        self::assertSame([false, true, true], [$this->lastRoute()['batch'], $this->lastRoute()['tx'], $this->lastRoute()['dry_run']]);
        $this->ctrl->addRoute('/c/{id}', ['GET', 'DELETE'], static fn (): array => []);
        self::assertSame('id', $this->lastRoute()['confirm']);
        $this->ctrl->addRoute('/d/{slug}', 'DELETE', static fn (): array => [], ['confirm' => 'slug']);
        self::assertSame('slug', $this->lastRoute()['confirm']);
        $this->ctrl->addRoute('/e', 'DELETE', static fn (): array => [], ['confirm' => false]);
        self::assertFalse($this->lastRoute()['confirm']);
        $this->ctrl->addRoute('/f/{id}', 'POST', static fn (): array => [], ['confirm' => 'nope']);
        self::assertFalse($this->lastRoute()['confirm'], 'confirm — только у DELETE');
    }

    public function testBatchRouteMustBeTransactional(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('/x: a route usable in POST /batch must be transactional (meta tx).');
        $this->ctrl->addRoute('/x', 'POST', static fn (): array => [], ['tx' => false]);
    }

    /** @return iterable<string, array{string, array}> */
    public static function deleteWithoutConfirmParam(): iterable
    {
        yield 'без {id}' => ['/x', []];
        yield 'другой параметр' => ['/x/{slug}', []];
        yield 'confirm на отсутствующий' => ['/x/{id}', ['confirm' => 'slug']];
    }

    #[DataProvider('deleteWithoutConfirmParam')]
    public function testDeleteRouteNeedsConfirmParameter(string $template, array $meta): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('set meta confirm');
        $this->ctrl->addRoute($template, ['GET', 'delete'], static fn (): array => [], $meta);
    }

    public function testRootRouteReplacesCoreNamespaceIndex(): void
    {
        $GLOBALS['trl_test_wp']['server_routes'] = [];
        $this->ctrl->addRoute('/', 'GET', static fn (): array => ['root' => true]);
        $calls = $GLOBALS['trl_test_wp']['server_routes'];
        self::assertCount(1, $calls);
        self::assertSame(['ai-landing/v1', '/ai-landing/v1', true], [$calls[0]['namespace'], $calls[0]['route'], $calls[0]['override']]);
        self::assertSame(['GET'], $calls[0]['args'][0]['methods']);
        self::assertSame($this->lastRoute()['callback'], $calls[0]['args'][0]['callback'], 'тот же обёрнутый обработчик');
        self::assertSame([$this->ctrl, 'permission'], $calls[0]['args'][0]['permission_callback']);
        $this->ctrl->addRoute('/other', 'GET', static fn (): array => []);
        self::assertCount(1, $GLOBALS['trl_test_wp']['server_routes'], 'только для «/»');
    }

    public function testRootRouteWithoutServerRegisterRouteOnlyRegistersNormally(): void
    {
        $GLOBALS['wp_rest_server'] = new \stdClass();
        try {
            $this->ctrl->addRoute('/', 'GET', static fn (): array => []);
        } finally {
            unset($GLOBALS['wp_rest_server']);
        }
        self::assertSame('/', $this->lastRoute()['template']);
    }

    public function testPermissionRequiresManageCapability(): void
    {
        self::assertTrue($this->ctrl->permission($this->req()));

        $GLOBALS['trl_test_wp']['caps'] = [];
        $err = $this->ctrl->permission($this->req());
        self::assertInstanceOf(\WP_Error::class, $err);
        self::assertSame('trl_forbidden', $err->get_error_code());
        self::assertSame(403, $err->get_error_data()['status'], 'вошёл, но без права — 403');
        self::assertSame('trl_forbidden', $err->get_error_data()['errors'][0]['code']);

        trl_tests_set_user(null);
        self::assertSame(401, $this->ctrl->permission($this->req())->get_error_data()['status'], 'гость — 401');
        self::assertSame(401, $this->dispatch('GET', '/list')->get_status());
        self::assertArrayNotHasKey('echo', $this->ctrl->calls);
        $GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
        self::assertSame(200, $this->dispatch('GET', '/list')->get_status());
    }

    // ---------------------------------------------------------------- обёртка: ответы и исключения

    public function testHandlerResultsAreWrappedIntoResponses(): void
    {
        $r = $this->dispatch('GET', '/echo/x/y');
        self::assertSame(200, $r->get_status());
        self::assertSame(['a' => 'x', 'b' => 'y'], $r->get_data()['url']);

        $created = $this->dispatch('POST', '/items', [], [], ['n' => 5]);
        self::assertSame(201, $created->get_status(), 'WP_REST_Response обработчика — как есть');
        self::assertSame('"1"', $created->get_headers()['ETag']);
    }

    public function testTrlExceptionBecomesWpError(): void
    {
        $r = $this->dispatch('POST', '/fail');
        self::assertSame(422, $r->get_status());
        $d = $r->get_data();
        self::assertSame('trl_validation_failed', $d['code']);
        self::assertSame('Bad n.', $d['message']);
        self::assertSame(422, $d['data']['status']);
        self::assertSame(['code' => 'trl_validation_failed', 'message' => 'Bad n.', 'entity_id' => null, 'path' => '/n', 'reason' => 'minimum', 'allowed' => [1], 'retryable' => false], $d['data']['errors'][0]);

        $nf = $this->dispatch('GET', '/items/it_9');
        self::assertSame(404, $nf->get_status());
        self::assertSame('trl_not_found', self::code($nf));
    }

    public function testThrowableBecomesInternalErrorWithoutLeakingMessage(): void
    {
        $r = $this->dispatch('POST', '/boom');
        self::assertSame(500, $r->get_status());
        $d = $r->get_data();
        self::assertSame('trl_internal', $d['code']);
        self::assertSame('Internal error.', $d['message']);
        self::assertTrue($d['data']['errors'][0]['retryable']);
        self::assertStringNotContainsString('secret', (string) json_encode($d, JSON_UNESCAPED_SLASHES));
        self::assertStringNotContainsString('/srv/app', (string) json_encode($d, JSON_UNESCAPED_SLASHES));
        $log = $this->errorLog();
        self::assertStringContainsString('RuntimeException: secret path /srv/app/db-password-here', $log, 'подробности — только в журнал сервера');
        self::assertStringContainsString('TestController.php:', $log);
    }

    public function testJsonExceptionOutsideBodyIsInternal(): void
    {
        $this->ctrl->addRoute('/json', 'POST', static fn (): string => json_encode(['bad' => "\xff"], JSON_THROW_ON_ERROR));
        $r = $this->dispatch('POST', '/json');
        self::assertSame(500, $r->get_status());
        self::assertSame('trl_internal', self::code($r), 'сбой кодирования ответа — не ошибка клиента');
        self::assertStringContainsString('JsonException', $this->errorLog());
    }

    public function testErrorTypedAsErrorAlsoBecomesInternal(): void
    {
        $this->ctrl->addRoute('/type-error', 'POST', static fn (): int => strlen([]));
        $r = $this->dispatch('POST', '/type-error');
        self::assertSame('trl_internal', self::code($r));
        self::assertStringContainsString('TypeError', $this->errorLog());
    }

    public function testIdempotencyIsUsedForEveryWriteWithKeyButNotForReadsAndDryRun(): void
    {
        $this->dispatch('POST', '/items', ['Idempotency-Key' => 'k1'], [], ['n' => 1]);
        $again = $this->dispatch('POST', '/items', ['Idempotency-Key' => 'k1'], [], ['n' => 1]);
        self::assertSame('true', $again->get_headers()['Idempotent-Replayed'] ?? null);
        self::assertSame(1, $this->ctrl->calls['create']);

        $this->dispatch('POST', '/items', [], [], ['n' => 1]);
        self::assertSame(2, $this->ctrl->calls['create'], 'без ключа — без защиты');

        foreach (['PUT', 'PATCH', 'DELETE'] as $i => $method) {
            $this->dispatch($method, '/echo', ['Idempotency-Key' => 'w' . $i]);
            $replay = $this->dispatch($method, '/echo', ['Idempotency-Key' => 'w' . $i]);
            self::assertSame('true', $replay->get_headers()['Idempotent-Replayed'] ?? null, $method);
        }
        self::assertSame(3, $this->ctrl->calls['echo'], 'PUT, PATCH, DELETE — по разу');

        $this->dispatch('GET', '/echo', ['Idempotency-Key' => 'g']);
        $this->dispatch('GET', '/echo', ['Idempotency-Key' => 'g']);
        self::assertSame(5, $this->ctrl->calls['echo'], 'чтение — без ключа');

        $this->dispatch('POST', '/echo', ['Idempotency-Key' => 'k2'], ['dry_run' => '1'], ['n' => 1]);
        $this->dispatch('POST', '/echo', ['Idempotency-Key' => 'k2'], ['dry_run' => '1'], ['n' => 1]);
        self::assertSame(7, $this->ctrl->calls['echo'], 'dry_run — ключ не запоминается');
        self::assertCount(4, $this->db->rows('wp_trl_idempotency'));
    }

    public function testBlankIdempotencyKeyIsBadRequest(): void
    {
        $r = $this->dispatch('POST', '/items', ['Idempotency-Key' => '  '], [], ['n' => 1]);
        self::assertSame(400, $r->get_status());
        self::assertSame('bad_idempotency_key', $r->get_data()['data']['errors'][0]['reason']);
        self::assertArrayNotHasKey('create', $this->ctrl->calls);
    }

    // ---------------------------------------------------------------- транзакция на запись tx-маршрута

    public function testEveryWriteOfTxRouteRunsInTransactionReadsDoNot(): void
    {
        self::assertTrue($this->dispatch('POST', '/echo')->get_data()['in_tx']);
        self::assertSame(['START TRANSACTION', 'SAVEPOINT trl_sp_0', 'RELEASE SAVEPOINT trl_sp_0', 'COMMIT'], $this->db->queries);
        self::assertFalse($this->dispatch('GET', '/echo')->get_data()['in_tx']);
        self::assertTrue($this->dispatch('DELETE', '/echo')->get_data()['in_tx']);
        self::assertFalse($this->dispatch('POST', '/nobatch')->get_data()['in_tx'], 'tx = false — без транзакции');
    }

    public function testErrorAnswerOfTxRouteRollsBackItsWrites(): void
    {
        $r = $this->dispatch('POST', '/items', [], [], ['n' => 1, 'status' => 409, 'code' => 'trl_conflict']);
        self::assertSame(409, $r->get_status(), 'ответ-ошибка отдаётся как есть');
        self::assertSame('trl_conflict', self::code($r));
        self::assertSame([], $this->db->rows('wp_trl_items'), 'запись обработчика откачена');
        self::assertSame([], $this->ctrl->effects, 'afterCommit не выполнен');
        self::assertSame('ROLLBACK', $this->db->queries[count($this->db->queries) - 1]);

        $e = $this->dispatch('POST', '/items', [], [], ['n' => 1, 'throw' => 'trl_validation_failed']);
        self::assertSame(422, $e->get_status());
        self::assertSame([], $this->db->rows('wp_trl_items'), 'исключение — тоже откат');

        $ok = $this->dispatch('POST', '/items', [], [], ['n' => 1]);
        self::assertSame(201, $ok->get_status());
        self::assertCount(1, $this->db->rows('wp_trl_items'));
        self::assertSame(['created it_1'], $this->ctrl->effects);
    }

    public function testErrorAnswerOfNonTxRouteKeepsItsWrites(): void
    {
        $r = $this->dispatch('POST', '/files', [], [], ['status' => 409]);
        self::assertSame(409, $r->get_status());
        self::assertCount(1, $this->db->rows('wp_trl_items'), 'не-tx маршрут сам отвечает за свои записи');
        self::assertSame([], $this->db->queriesMatching('/^START TRANSACTION/'));
    }

    // ---------------------------------------------------------------- dry_run

    public function testUniversalDryRunOfTxRouteRollsBack(): void
    {
        $r = $this->dispatch('POST', '/items', [], ['dry_run' => '1'], ['n' => 5]);
        self::assertSame(201, $r->get_status(), 'ответ, который дала бы операция');
        self::assertSame(['id' => 'it_1', 'revision' => 1, 'n' => 5, 'tags' => []], $r->get_data());
        self::assertSame('1', $r->get_headers()['X-TRL-Dry-Run'] ?? null);
        self::assertSame('"1"', $r->get_headers()['ETag']);
        self::assertSame(1, $this->ctrl->calls['create'], 'обработчик выполнен');
        self::assertSame([], $this->db->rows('wp_trl_items'), 'записи откачены');
        self::assertSame([], $this->ctrl->effects, 'afterCommit отброшен');
        self::assertSame(['ROLLBACK TO SAVEPOINT trl_sp_0', 'ROLLBACK'], array_slice($this->db->queries, -2));
        self::assertSame([], $this->db->queriesMatching('/^COMMIT$/'));

        $err = $this->dispatch('POST', '/items', [], ['dry_run' => 'on'], ['status' => 409]);
        self::assertSame([409, '1'], [$err->get_status(), $err->get_headers()['X-TRL-Dry-Run'] ?? null], 'ответ-ошибка сухого прогона — с заголовком');
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    public function testDryRunOfNonTxRouteWithoutSupportIsRefused(): void
    {
        $r = $this->dispatch('POST', '/nobatch', [], ['dry_run' => 'true']);
        self::assertSame(400, $r->get_status());
        self::assertSame('trl_bad_request', self::code($r));
        self::assertSame('dry_run_unsupported', $r->get_data()['data']['errors'][0]['reason']);
        self::assertArrayNotHasKey('echo', $this->ctrl->calls, 'обработчик не вызван');
        self::assertSame(200, $this->dispatch('POST', '/nobatch', [], ['dry_run' => '0'])->get_status(), 'dry_run=0 — обычный запрос');
    }

    public function testDryRunOfNonTxRouteWithSupportIsDoneByHandler(): void
    {
        $r = $this->dispatch('POST', '/files', [], ['dry_run' => 'yes'], ['n' => 1]);
        self::assertSame(201, $r->get_status());
        self::assertSame(['id' => 'f_1', 'in_tx' => false, 'dry_run' => true], $r->get_data(), 'без транзакции ядра, обработчик видит isDryRun');
        self::assertSame('1', $r->get_headers()['X-TRL-Dry-Run'] ?? null);
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    public function testBadDryRunValueIsBadRequestBeforeHandler(): void
    {
        $r = $this->dispatch('POST', '/items', [], ['dry_run' => 'maybe'], ['n' => 1]);
        self::assertSame(400, $r->get_status());
        self::assertSame(['bad_dry_run', ['1', '0']], [$r->get_data()['data']['errors'][0]['reason'], $r->get_data()['data']['errors'][0]['allowed']]);
        self::assertArrayNotHasKey('create', $this->ctrl->calls);
    }

    // ---------------------------------------------------------------- тело

    public function testBodyEmptyAndWhitespaceIsEmptyArray(): void
    {
        self::assertSame([], $this->ctrl->callBody($this->req()));
        self::assertSame([], $this->ctrl->callBody($this->req('POST', [], [], " \n\t ")));
    }

    public function testBodyObjectsAndListsAndBigIntegers(): void
    {
        self::assertSame(['a' => ['b' => 1], 'big' => '123456789012345678901234567890'], $this->ctrl->callBody($this->req('POST', [], [], '{"a":{"b":1},"big":123456789012345678901234567890}')));
        self::assertSame([1, 'x'], $this->ctrl->callBody($this->req('POST', [], [], '[1,"x"]')));
    }

    public function testBodyInvalidJson(): void
    {
        $e = $this->error(fn () => $this->ctrl->callBody($this->req('POST', [], [], '{"a":')));
        self::assertSame('trl_invalid_json', $e->errorCode);
        self::assertSame(400, $e->status());
        self::assertStringStartsWith('Request body is not valid JSON: ', $e->getMessage());
        self::assertStringContainsString('Syntax error', $e->getMessage());

        $e = $this->error(fn () => $this->ctrl->callBody($this->req('POST', [], [], "\"\xff\"")));
        self::assertSame('trl_invalid_json', $e->errorCode, 'невалидный UTF-8');
    }

    /** @return iterable<string, array{string}> */
    public static function nonObjectBodies(): iterable
    {
        yield 'number' => ['5'];
        yield 'string' => ['"text"'];
        yield 'true' => ['true'];
        yield 'null' => ['null'];
    }

    #[DataProvider('nonObjectBodies')]
    public function testBodyMustBeObjectOrArray(string $raw): void
    {
        $e = $this->error(fn () => $this->ctrl->callBody($this->req('POST', [], [], $raw)));
        self::assertSame('trl_bad_request', $e->errorCode);
        self::assertSame('body_not_object', $e->errors[0]['reason']);
        self::assertSame('', $e->errors[0]['path'], 'JSON Pointer корня');
    }

    public function testBodyErrorsReachTheClientThroughTheRoute(): void
    {
        $r = $this->dispatch('POST', '/echo', [], [], '{broken');
        self::assertSame(400, $r->get_status());
        self::assertSame('trl_invalid_json', self::code($r));
    }

    // ---------------------------------------------------------------- dry_run

    /** @return iterable<string, array{mixed, bool}> */
    public static function dryRunValues(): iterable
    {
        yield 'absent' => [null, false];
        yield 'empty' => ['', false];
        yield '"0"' => ['0', false];
        yield '"false"' => ['false', false];
        yield 'false' => [false, false];
        yield '"1"' => ['1', true];
        yield '"true"' => ['true', true];
        yield 'true' => [true, true];
        yield '1' => [1, true];
        yield '"yes"' => ['yes', true];
        yield '" ON "' => [' ON ', true];
        yield '"no"' => ['no', false];
        yield '"off"' => ['off', false];
    }

    #[DataProvider('dryRunValues')]
    public function testIsDryRun(mixed $value, bool $expected): void
    {
        $r = $this->req('POST', [], $value === null ? [] : ['dry_run' => $value]);
        self::assertSame($expected, $this->ctrl->callIsDryRun($r));
    }

    public function testIsDryRunBadValueAndBodyFieldIsData(): void
    {
        foreach (['maybe', '2', ['1']] as $bad) {
            $e = $this->error(fn () => $this->ctrl->callIsDryRun($this->req('POST', [], ['dry_run' => $bad])));
            self::assertSame(['trl_bad_request', 'bad_dry_run'], [$e->errorCode, $e->errors[0]['reason']]);
        }
        self::assertFalse($this->ctrl->callIsDryRun($this->req('POST', [], [], '{"dry_run":true}')), 'поле тела — данные, не флаг');
    }

    public function testQueryString(): void
    {
        $r = $this->req('GET', [], ['status' => 'done', 'type' => '', 'arr' => ['x'], 'zero' => '0']);
        self::assertSame('done', $this->ctrl->callQueryString($r, 'status'));
        self::assertNull($this->ctrl->callQueryString($r, 'type'), '?type= — нет фильтра');
        self::assertNull($this->ctrl->callQueryString($r, 'arr'));
        self::assertNull($this->ctrl->callQueryString($r, 'missing'));
        self::assertSame('0', $this->ctrl->callQueryString($r, 'zero'));
        self::assertNull($this->ctrl->callQueryString($this->req('POST', [], [], '{"status":"done"}'), 'status'), 'только строка запроса');
    }

    // ---------------------------------------------------------------- If-Match и ревизии

    /** @return iterable<string, array{array, array, ?int}> */
    public static function ifMatchValues(): iterable
    {
        yield 'absent' => [[], [], null];
        yield 'quoted' => [['If-Match' => '"12"'], [], 12];
        yield 'weak' => [['If-Match' => 'W/"12"'], [], 12];
        yield 'bare' => [['If-Match' => '12'], [], 12];
        yield 'spaces' => [['If-Match' => '  "12"  '], [], 12];
        yield 'zero' => [['If-Match' => '"0"'], [], 0];
        yield 'query' => [[], ['if_match' => '12'], 12];
        yield 'query quoted' => [[], ['if_match' => '"7"'], 7];
        yield 'header wins' => [['If-Match' => '"3"'], ['if_match' => '12'], 3];
        yield 'empty header → query' => [['If-Match' => ''], ['if_match' => '5'], 5];
    }

    #[DataProvider('ifMatchValues')]
    public function testIfMatch(array $headers, array $query, ?int $expected): void
    {
        self::assertSame($expected, $this->ctrl->callIfMatch($this->req('PATCH', $headers, $query)));
    }

    /** @return iterable<string, array{string}> */
    public static function badIfMatch(): iterable
    {
        foreach (['abc', '*', '"1", "2"', 'W/abc', '1.5', '-1', 'w/"1"', '"a1"'] as $v) {
            yield "«{$v}»" => [$v];
        }
    }

    #[DataProvider('badIfMatch')]
    public function testIfMatchGarbageIsBadRequest(string $value): void
    {
        $e = $this->error(fn () => $this->ctrl->callIfMatch($this->req('PATCH', ['If-Match' => $value])));
        self::assertSame('trl_bad_request', $e->errorCode);
        self::assertSame(400, $e->status());
        self::assertSame('bad_if_match', $e->errors[0]['reason']);
    }

    public function testRequireRevisionWithoutIfMatchIs428(): void
    {
        $e = $this->error(fn () => $this->ctrl->callRequireRevision($this->req('PATCH'), 5, 'lnd_1'));
        self::assertSame('trl_precondition_required', $e->errorCode);
        self::assertSame(428, $e->status());
        self::assertSame(['current_revision' => 5], $e->extra);
        self::assertSame(['lnd_1', 'if_match_missing', [5], true], [$e->errors[0]['entity_id'], $e->errors[0]['reason'], $e->errors[0]['allowed'], $e->errors[0]['retryable']]);
        $data = $e->toWpError()->get_error_data();
        self::assertSame(5, $data['current_revision'], 'current_revision — в data ответа');
        self::assertSame(428, $data['status']);
    }

    public function testRequireRevisionOptionalWhenDefaultIsOff(): void
    {
        $this->c->get(Defaults::class)->apply(['api.require_if_match' => false]);
        $this->ctrl->callRequireRevision($this->req('PATCH'), 5, 'lnd_1');
        $e = $this->error(fn () => $this->ctrl->callRequireRevision($this->req('PATCH', ['If-Match' => '"4"']), 5, 'lnd_1'));
        self::assertSame('trl_revision_conflict', $e->errorCode, 'присланный If-Match проверяется всегда');
    }

    public function testRequireRevisionStaleIs409(): void
    {
        $e = $this->error(fn () => $this->ctrl->callRequireRevision($this->req('PATCH', ['If-Match' => 'W/"4"']), 5, 'lnd_1'));
        self::assertSame('trl_revision_conflict', $e->errorCode);
        self::assertSame(409, $e->status());
        self::assertSame(['current_revision' => 5], $e->extra);
        self::assertSame(['lnd_1', 'stale_revision', [5], true], [$e->errors[0]['entity_id'], $e->errors[0]['reason'], $e->errors[0]['allowed'], $e->errors[0]['retryable']]);
        self::assertSame(5, $e->toWpError()->get_error_data()['current_revision']);
    }

    public function testRequireRevisionMatchPasses(): void
    {
        $this->ctrl->callRequireRevision($this->req('PATCH', ['If-Match' => '"5"']), 5, 'lnd_1');
        $this->ctrl->callRequireRevision($this->req('PATCH', [], ['if_match' => '5']), 5, 'lnd_1');
        $this->addToAssertionCount(2);
    }

    public function testRevisionFlowThroughRoute(): void
    {
        $this->dispatch('POST', '/items', [], [], ['n' => 1]);
        self::assertSame(428, $this->dispatch('PATCH', '/items/it_1', [], [], ['n' => 2])->get_status());
        $stale = $this->dispatch('PATCH', '/items/it_1', ['If-Match' => '"0"'], [], ['n' => 2]);
        self::assertSame(409, $stale->get_status());
        self::assertSame(1, $stale->get_data()['data']['current_revision']);
        $ok = $this->dispatch('PATCH', '/items/it_1', ['If-Match' => '"1"'], [], ['n' => 2]);
        self::assertSame(200, $ok->get_status());
        self::assertSame('"2"', $ok->get_headers()['ETag']);
        self::assertSame(['id' => 'it_1', 'revision' => 2, 'n' => 2], $ok->get_data());
    }

    // ---------------------------------------------------------------- подтверждение удаления

    public function testConfirmDeleteNeedsHeaderEqualToId(): void
    {
        $this->ctrl->callConfirmDelete($this->req('DELETE', ['X-Agent-Confirm' => 'lnd_1']), 'lnd_1');
        $this->addToAssertionCount(1);

        foreach ([[], ['X-Agent-Confirm' => ''], ['X-Agent-Confirm' => 'lnd_2'], ['X-Agent-Confirm' => 'LND_1'], ['X-Agent-Confirm' => ' lnd_1']] as $headers) {
            $e = $this->error(fn () => $this->ctrl->callConfirmDelete($this->req('DELETE', $headers), 'lnd_1'));
            self::assertSame('trl_confirm_required', $e->errorCode);
            self::assertSame(400, $e->status());
            self::assertSame(['lnd_1', 'confirm_mismatch', ['lnd_1']], [$e->errors[0]['entity_id'], $e->errors[0]['reason'], $e->errors[0]['allowed']]);
        }
    }

    public function testConfirmDeleteIgnoresQueryParameter(): void
    {
        $e = $this->error(fn () => $this->ctrl->callConfirmDelete($this->req('DELETE', [], ['confirm' => 'lnd_1', 'id' => 'lnd_1']), 'lnd_1'));
        self::assertSame('trl_confirm_required', $e->errorCode, '?confirm= больше не принимается');
    }

    public function testDeleteIsConfirmedByCoreBeforeHandler(): void
    {
        $this->dispatch('POST', '/items', [], [], ['n' => 1]);
        self::assertSame('trl_confirm_required', self::code($this->dispatch('DELETE', '/items/it_1')), 'обработчик сам не проверяет — проверило ядро');
        self::assertSame('trl_confirm_required', self::code($this->dispatch('DELETE', '/items/it_1', ['X-Agent-Confirm' => 'it_2'])));
        self::assertSame('trl_confirm_required', self::code($this->dispatch('DELETE', '/items/it_1', [], ['dry_run' => '1'])), 'и в сухом прогоне');
        $dry = $this->dispatch('DELETE', '/items/it_1', ['X-Agent-Confirm' => 'it_1'], ['dry_run' => '1']);
        self::assertSame([200, '1'], [$dry->get_status(), $dry->get_headers()['X-TRL-Dry-Run'] ?? null]);
        self::assertCount(1, $this->db->rows('wp_trl_items'));
        self::assertSame('trl_confirm_required', self::code($this->dispatch('DELETE', '/things/t1', ['X-Agent-Confirm' => 'id'])), 'confirm = thing_id');
        self::assertArrayNotHasKey('echo', $this->ctrl->calls);
        self::assertSame(200, $this->dispatch('DELETE', '/things/t1', ['X-Agent-Confirm' => 't1'])->get_status());
        self::assertSame(200, $this->dispatch('DELETE', '/echo')->get_status(), 'confirm = false — без проверки');
        $ok = $this->dispatch('DELETE', '/items/it_1', ['X-Agent-Confirm' => 'it_1']);
        self::assertSame(['deleted' => true, 'id' => 'it_1'], $ok->get_data());
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    // ---------------------------------------------------------------- пагинация и ответы

    /** @return iterable<string, array{array, array{page:int, per_page:int, offset:int}}> */
    public static function pagingValues(): iterable
    {
        yield 'defaults' => [[], ['page' => 1, 'per_page' => 20, 'offset' => 0]];
        yield 'page 3' => [['page' => '3', 'per_page' => '10'], ['page' => 3, 'per_page' => 10, 'offset' => 20]];
        yield 'per_page 0 → 1' => [['per_page' => '0'], ['page' => 1, 'per_page' => 1, 'offset' => 0]];
        yield 'per_page negative → 1' => [['per_page' => '-5'], ['page' => 1, 'per_page' => 1, 'offset' => 0]];
        yield 'per_page above max → 100' => [['per_page' => '1000'], ['page' => 1, 'per_page' => 100, 'offset' => 0]];
        yield 'per_page 100' => [['per_page' => 100, 'page' => 2], ['page' => 2, 'per_page' => 100, 'offset' => 100]];
        yield 'per_page garbage → default' => [['per_page' => 'abc'], ['page' => 1, 'per_page' => 20, 'offset' => 0]];
        yield 'page 0 → 1' => [['page' => '0'], ['page' => 1, 'per_page' => 20, 'offset' => 0]];
        yield 'page negative → 1' => [['page' => '-3'], ['page' => 1, 'per_page' => 20, 'offset' => 0]];
        yield 'page garbage → 1' => [['page' => 'x'], ['page' => 1, 'per_page' => 20, 'offset' => 0]];
    }

    #[DataProvider('pagingValues')]
    public function testPaging(array $query, array $expected): void
    {
        self::assertSame($expected, $this->ctrl->callPaging($this->req('GET', [], $query)));
    }

    public function testPagingUsesOverriddenDefaultButNeverExceedsLockedMax(): void
    {
        $d = $this->c->get(Defaults::class);
        $d->apply(['api.per_page_default' => 50]);
        self::assertSame(50, $this->ctrl->callPaging($this->req('GET'))['per_page']);
        update_option(Defaults::OPTION, ['api.per_page_max' => 1000]);
        $fresh = $this->container();
        $ctrl = new \AsiaDevTeam\LandingBuilder\Tests\Api\Fixtures\TestController($fresh);
        self::assertSame(100, $ctrl->callPaging($this->req('GET', [], ['per_page' => '500']))['per_page'], 'api.per_page_max — locked');
    }

    /**
     * Огромный ?page= (а он приходит от агента как есть) даёт offset типа float: (PHP_INT_MAX − 1) × per_page
     * переполняет int. Дальше offset уходит в типизированный int-параметр (Audit::query, Jobs::list при
     * strict_types) — TypeError → 500 trl_internal вместо пустой страницы или 400.
     * Controller.php:188–189 — ограничить page (например, ≤ PHP_INT_MAX / max) или считать offset с проверкой.
     */
    public function testPagingOffsetStaysIntegerForHugePage(): void
    {
        $p = $this->ctrl->callPaging($this->req('GET', [], ['page' => '99999999999999999999']));
        self::assertIsInt($p['offset']);
    }

    public function testRespondEntitySetsEtagFromRevision(): void
    {
        $r = $this->ctrl->callRespondEntity(['id' => 'x', 'revision' => '7'], 201);
        self::assertSame(201, $r->get_status());
        self::assertSame(['ETag' => '"7"'], $r->get_headers());
        self::assertSame(['id' => 'x', 'revision' => '7'], $r->get_data());
        self::assertSame([], $this->ctrl->callRespondEntity(['id' => 'x'])->get_headers(), 'без ревизии — без ETag');
        self::assertSame(['ETag' => '"0"'], $this->ctrl->callRespondEntity(['revision' => 0])->get_headers());
        self::assertSame([], $this->ctrl->callRespondEntity(['revision' => null])->get_headers());
    }

    public function testRespondListSetsTotals(): void
    {
        $r = $this->ctrl->callRespondList([1, 2], 45, 3, 20);
        self::assertSame(200, $r->get_status());
        self::assertSame([1, 2], $r->get_data());
        self::assertSame(['X-WP-Total' => '45', 'X-WP-TotalPages' => '3'], $r->get_headers());
        self::assertSame(['X-WP-Total' => '0', 'X-WP-TotalPages' => '0'], $this->ctrl->callRespondList([], 0, 1, 20)->get_headers());
        self::assertSame('1', $this->ctrl->callRespondList([], 20, 1, 20)->get_headers()['X-WP-TotalPages']);
        self::assertSame('5', $this->ctrl->callRespondList([], 5, 1, 0)->get_headers()['X-WP-TotalPages'], 'деление на ноль невозможно');

        $page = $this->dispatch('GET', '/list', [], ['page' => '3', 'per_page' => '20']);
        self::assertSame(range(41, 45), $page->get_data());
        self::assertSame('3', $page->get_headers()['X-WP-TotalPages']);
    }

    public function testRespondCastsHeadersToStrings(): void
    {
        $r = $this->ctrl->callRespond(['a' => 1], 202, ['X-Count' => 5, 'X-Flag' => true]);
        self::assertSame(202, $r->get_status());
        self::assertSame(['X-Count' => '5', 'X-Flag' => '1'], $r->get_headers());
    }
}
