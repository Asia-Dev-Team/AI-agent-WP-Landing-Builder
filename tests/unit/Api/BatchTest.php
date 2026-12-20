<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\BatchAbort;
use AsiaDevTeam\LandingBuilder\Api\RootController;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Api\Support\ApiTestCase;

/**
 * POST /batch: атомарный режим (откат всего, rolled_back у успешных до упавшей, статус и retryable наследуются от
 * упавшей операции — 409/429/5xx, её элементы ошибок с путём /operations/{i}/body/…), неатомарный (точка сохранения
 * на операцию, и внутри внешней транзакции), лимит операций, неизвестный маршрут, batch = false, права, тело {}
 * сохраняется, content_type — только JSON, X-Agent-Confirm — только литерал, подстановки ${id:/ptr} (только на
 * успешные, в path — URL-кодирование, "$${" — литерал), args маршрута, ошибки WordPress — в формате модуля, title,
 * ключи Idempotency-Key операций игнорируются, dry_run и Idempotency-Key — на пакет целиком.
 */
#[CoversClass(Batch::class)]
#[CoversClass(BatchAbort::class)]
final class BatchTest extends ApiTestCase
{
    private function batch(): Batch
    {
        return $this->c->get(Batch::class);
    }

    private function ok(array $body): array
    {
        $r = $this->batch()->handle($body);
        self::assertSame(200, $r->get_status());
        return $r->get_data();
    }

    private function failing(array $body): TrlException
    {
        try {
            $this->batch()->handle($body);
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('TrlException expected');
    }

    /** Одна операция неатомарно — её результат. */
    private function one(mixed $op): array
    {
        return $this->ok(['atomic' => false, 'operations' => [$op]])['results'][0];
    }

    // ---------------------------------------------------------------- форма запроса

    public function testOperationsMustBeNonEmptyList(): void
    {
        foreach ([[], ['operations' => []], ['operations' => 'x'], ['operations' => ['a' => ['method' => 'GET', 'path' => '/list']]]] as $body) {
            $e = $this->failing($body);
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame('/operations', $e->errors[0]['path']);
            self::assertSame('required', $e->errors[0]['reason']);
        }
    }

    public function testOperationLimitComesFromDefaults(): void
    {
        $this->c->get(Defaults::class)->apply(['api.batch_max_operations' => 2]);
        $this->db->queries = [];
        $ops = array_fill(0, 3, ['method' => 'GET', 'path' => '/list']);
        $e = $this->failing(['operations' => $ops]);
        self::assertSame('trl_payload_too_large', $e->errorCode);
        self::assertSame(413, $e->status());
        self::assertSame(['/operations', 'too_many_operations', [2]], [$e->errors[0]['path'], $e->errors[0]['reason'], $e->errors[0]['allowed']]);
        self::assertSame([], $this->db->queries, 'ничего не выполнено');
        self::assertCount(2, $this->ok(['operations' => array_slice($ops, 0, 2)])['results'], 'ровно лимит — можно');
    }

    public function testBadOperationShape(): void
    {
        foreach ([
            ['method' => 'FOO', 'path' => '/list'],
            ['method' => 'GET', 'path' => 'list'],
            ['method' => 'GET'],
            ['path' => '/list'],
            'not-an-object',
            ['method' => 'HEAD', 'path' => '/list'],
        ] as $op) {
            $res = $this->one($op);
            self::assertSame(422, $res['status'], json_encode($op));
            self::assertSame('trl_validation_failed', $res['body']['code']);
            self::assertSame('/operations/0', $res['body']['data']['errors'][0]['path']);
            self::assertSame('bad_operation', $res['body']['data']['errors'][0]['reason']);
            self::assertNull($res['id']);
        }
        self::assertSame(200, $this->one(['method' => 'get', 'path' => '/list'])['status'], 'метод без учёта регистра');
    }

    public function testUnknownRouteAndNonBatchRoute(): void
    {
        foreach ([['GET', '/nope'], ['DELETE', '/list'], ['POST', '/nobatch'], ['POST', '/batch']] as [$method, $path]) {
            $res = $this->one(['method' => $method, 'path' => $path, 'id' => 'x']);
            self::assertSame(404, $res['status'], "{$method} {$path}");
            self::assertSame('trl_not_found', $res['body']['code']);
            self::assertSame('/operations/0/path', $res['body']['data']['errors'][0]['path']);
            self::assertSame('no_route', $res['body']['data']['errors'][0]['reason']);
            self::assertSame('x', $res['id']);
        }
        self::assertArrayNotHasKey('echo', $this->ctrl->calls, 'маршрут с batch = false не вызван');
    }

    public function testRootBatchRouteIsNotAvailableInsideBatch(): void
    {
        (new RootController($this->c))->register();
        $res = $this->one(['method' => 'POST', 'path' => '/batch', 'body' => ['operations' => [['method' => 'GET', 'path' => '/list']]]]);
        self::assertSame('no_route', $res['body']['data']['errors'][0]['reason'], 'вложенный batch запрещён');
        foreach ([['PATCH', '/defaults'], ['POST', '/jobs/job_' . str_repeat('a', 26) . '/run']] as [$m, $p]) {
            self::assertSame('no_route', $this->one(['method' => $m, 'path' => $p])['body']['data']['errors'][0]['reason'] ?? null, "{$m} {$p} — batch = false");
        }
        self::assertSame(200, $this->one(['method' => 'GET', 'path' => '/defaults'])['status']);
    }

    // ---------------------------------------------------------------- атомарный режим

    public function testAtomicSuccessRunsInOneTransaction(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 5]],
            ['id' => 'b', 'method' => 'GET', 'path' => '/items/${a:/id}'],
            ['method' => 'GET', 'path' => '/list?per_page=2'],
        ]]);
        self::assertSame(['atomic' => true, 'status' => 'applied'], ['atomic' => $data['atomic'], 'status' => $data['status']]);
        [$a, $b, $c] = $data['results'];
        self::assertSame(['index' => 0, 'id' => 'a', 'status' => 201], ['index' => $a['index'], 'id' => $a['id'], 'status' => $a['status']]);
        self::assertSame(['ETag' => '"1"', 'Location' => 'http://example.test/wp-json/ai-landing/v1/items/it_1'], $a['headers'], 'только ETag, Location, X-WP-Total(Pages)');
        self::assertSame(['id' => 'it_1', 'revision' => 1, 'n' => 5, 'tags' => []], $a['body']);
        self::assertSame(['index' => 1, 'id' => 'b', 'method' => 'GET', 'path' => '/items/${a:/id}', 'status' => 200, 'headers' => ['ETag' => '"1"'], 'body' => ['id' => 'it_1', 'revision' => 1, 'n' => 5]], $b);
        self::assertSame('Batch: 3 ok, 0 failed — POST /items; GET /items/${a:/id}; GET /list?per_page=2', $data['title']);
        self::assertSame(['created it_1'], $this->ctrl->effects, 'afterCommit операций — после коммита пакета');
        self::assertSame(['X-WP-Total' => '45', 'X-WP-TotalPages' => '23'], $c['headers']);
        self::assertSame([1, 2], $c['body']);
        self::assertNull($c['id']);
        self::assertSame(['START TRANSACTION', 'COMMIT'], $this->db->queriesMatching('/^(START TRANSACTION|COMMIT|ROLLBACK)$/'), 'вложенные Tx обработчиков присоединились');
        self::assertCount(1, $this->db->rows('wp_trl_items'));
    }

    public function testAtomicFailureRollsBackEverythingAndStops(): void
    {
        $e = $this->failing(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]],
            ['id' => 'b', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 2]],
            ['id' => 'c', 'method' => 'POST', 'path' => '/fail'],
            ['id' => 'd', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 4]],
        ]]);
        self::assertSame('trl_batch_failed', $e->errorCode);
        self::assertSame(422, $e->status());
        self::assertSame('/operations/2', $e->errors[0]['path']);
        self::assertSame('trl_validation_failed', $e->errors[0]['reason'], 'reason — код ошибки операции');
        self::assertSame('Operation c failed with status 422 (trl_validation_failed); nothing was applied.', $e->errors[0]['message']);
        self::assertFalse($e->errors[0]['retryable']);
        self::assertSame(['trl_validation_failed', '/operations/2/body/n', 'minimum'], [$e->errors[1]['code'], $e->errors[1]['path'], $e->errors[1]['reason']], 'элементы ошибки операции — с путём в её теле');
        self::assertCount(2, $e->errors);
        self::assertSame([201, 201, 422], array_column($e->extra['results'], 'status'), 'после первой ошибки — стоп');
        self::assertSame([true, true], [$e->extra['results'][0]['rolled_back'] ?? null, $e->extra['results'][1]['rolled_back'] ?? null], 'успешные до упавшей — откачены');
        self::assertArrayNotHasKey('rolled_back', $e->extra['results'][2]);
        self::assertSame([], $this->ctrl->effects, 'afterCommit отброшены');
        self::assertSame('trl_validation_failed', $e->extra['results'][2]['body']['code']);
        self::assertSame(2, $this->ctrl->calls['create']);
        self::assertSame([], $this->db->rows('wp_trl_items'), 'всё откатилось');
        self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->db->queriesMatching('/^(START TRANSACTION|COMMIT|ROLLBACK)$/'));

        $data = $e->toWpError()->get_error_data();
        self::assertSame(422, $data['status']);
        self::assertCount(3, $data['results'], 'результаты — в data ответа');
    }

    public function testAtomicFailureWithoutIdUsesIndexAndInternalErrorRollsBack(): void
    {
        $e = $this->failing(['operations' => [
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]],
            ['method' => 'POST', 'path' => '/boom'],
        ]]);
        self::assertSame('Operation 1 failed with status 500 (trl_internal); nothing was applied.', $e->errors[0]['message']);
        self::assertSame('trl_internal', $e->errors[0]['reason']);
        self::assertSame(500, $e->status(), '5xx операции — статус пакета');
        self::assertTrue($e->errors[0]['retryable']);
        self::assertSame('/operations/1', $e->errors[1]['path'], 'элемент без пути — путь операции');
        self::assertSame([], $this->db->rows('wp_trl_items'));
        self::assertStringNotContainsString('secret', (string) json_encode($e->extra));
    }

    public function testAtomicFailureOnNotFoundAndOnBadOperation(): void
    {
        $e = $this->failing(['operations' => [['method' => 'POST', 'path' => '/items'], ['method' => 'GET', 'path' => '/nowhere']]]);
        self::assertSame('trl_not_found', $e->errors[0]['reason']);
        self::assertSame([], $this->db->rows('wp_trl_items'));
        $e = $this->failing(['atomic' => true, 'operations' => [['method' => 'POST', 'path' => '/items'], ['method' => 'BREW', 'path' => '/items']]]);
        self::assertSame('/operations/1', $e->errors[0]['path']);
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    public function testAtomicAfterCommitEffectsRunOnlyOnSuccess(): void
    {
        $effects = 0;
        $this->ctrl->addRoute('/effect', 'POST', static function () use (&$effects): array {
            \AsiaDevTeam\LandingBuilder\Core\Tx::afterCommit(static function () use (&$effects): void {
                $effects++;
            });
            return ['ok' => true];
        });
        $this->failing(['operations' => [['method' => 'POST', 'path' => '/effect'], ['method' => 'POST', 'path' => '/fail']]]);
        self::assertSame(0, $effects, 'откат — побочные эффекты отброшены');
        $this->ok(['operations' => [['method' => 'POST', 'path' => '/effect'], ['method' => 'POST', 'path' => '/effect']]]);
        self::assertSame(2, $effects, 'после коммита пачки');
    }

    // ---------------------------------------------------------------- неатомарный режим

    public function testNonAtomicAppliesEachOperationOnItsOwn(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => [
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]],
            ['method' => 'POST', 'path' => '/fail'],
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 3]],
        ]]);
        self::assertSame(['atomic' => false, 'status' => 'partial'], ['atomic' => $data['atomic'], 'status' => $data['status']]);
        self::assertSame([201, 422, 201], array_column($data['results'], 'status'));
        self::assertSame(['it_1', 'it_2'], array_column($this->db->rows('wp_trl_items'), 'id'), 'удачные операции сохранены');
        self::assertSame(['START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'COMMIT'], $this->db->queriesMatching('/^(START TRANSACTION|COMMIT|ROLLBACK)$/'), 'своя транзакция у каждой');
        self::assertSame('Batch: 2 ok, 1 failed — POST /items; POST /fail; POST /items', $data['title']);
    }

    public function testNonAtomicFailedOperationLeavesNoTraceAlsoInsideOuterTransaction(): void
    {
        $ops = ['atomic' => false, 'operations' => [
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]],
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 2, 'status' => 409]],
            ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 3, 'throw' => 'trl_conflict']],
        ]];
        $data = $this->ok($ops);
        self::assertSame([201, 409, 409], array_column($data['results'], 'status'));
        self::assertSame(['1'], array_column($this->db->rows('wp_trl_items'), 'n'), 'записи упавших операций откачены');
        self::assertSame(['created it_1'], $this->ctrl->effects);

        $this->db->tables = [];
        $this->db->queries = [];
        $this->ctrl->effects = [];
        $data = \AsiaDevTeam\LandingBuilder\Core\Tx::run(fn (): array => $this->batch()->handle($ops)->get_data());
        self::assertSame('partial', $data['status']);
        self::assertSame(['1'], array_column($this->db->rows('wp_trl_items'), 'n'));
        self::assertSame(['SAVEPOINT trl_sp_1', 'RELEASE SAVEPOINT trl_sp_1', 'SAVEPOINT trl_sp_1', 'ROLLBACK TO SAVEPOINT trl_sp_1', 'SAVEPOINT trl_sp_1', 'ROLLBACK TO SAVEPOINT trl_sp_1'],
            $this->db->queriesMatching('/^(SAVEPOINT|RELEASE SAVEPOINT|ROLLBACK TO SAVEPOINT) trl_sp_1$/'), 'внутри внешней транзакции — точка сохранения на операцию');
        self::assertSame(['created it_1'], $this->ctrl->effects);
    }

    public function testNonAtomicStatusAppliedAndFailed(): void
    {
        self::assertSame('applied', $this->ok(['atomic' => false, 'operations' => [['method' => 'GET', 'path' => '/list']]])['status']);
        self::assertSame('failed', $this->ok(['atomic' => false, 'operations' => [['method' => 'POST', 'path' => '/fail'], ['method' => 'GET', 'path' => '/x']]])['status']);
        foreach ([0, 'false', 1, []] as $bad) {
            $e = $this->failing(['atomic' => $bad, 'operations' => [['method' => 'GET', 'path' => '/list']]]);
            self::assertSame(['trl_validation_failed', '/atomic', 'type'], [$e->errorCode, $e->errors[0]['path'], $e->errors[0]['reason']], var_export($bad, true));
        }
    }

    /** @return iterable<string, array{array, int, bool}> */
    public static function inheritedFailures(): iterable
    {
        yield '409 trl_conflict' => [['status' => 409, 'code' => 'trl_conflict'], 409, false];
        yield '409 trl_revision_conflict' => [['status' => 409, 'code' => 'trl_revision_conflict'], 409, true];
        yield '503 trl_busy' => [['status' => 503, 'code' => 'trl_busy'], 503, true];
        yield '429 код шлюза' => [['status' => 429, 'code' => 'ai_agent_access_rate'], 429, true];
        yield '502 чужой код' => [['status' => 502, 'code' => 'upstream'], 502, true];
        yield '404 → 422' => [['status' => 404, 'code' => 'trl_not_found'], 422, false];
        yield '400 чужой код → 422' => [['status' => 400, 'code' => 'other'], 422, false];
    }

    #[DataProvider('inheritedFailures')]
    public function testAtomicFailureInheritsStatusAndRetryable(array $fail, int $status, bool $retryable): void
    {
        $e = $this->failing(['operations' => [['method' => 'POST', 'path' => '/items'], ['method' => 'POST', 'path' => '/items', 'body' => $fail]]]);
        self::assertSame([$status, $retryable], [$e->status(), $e->errors[0]['retryable']]);
        self::assertSame($fail['code'], $e->errors[0]['reason']);
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    // ---------------------------------------------------------------- права

    public function testPermissionIsCheckedPerOperation(): void
    {
        $GLOBALS['trl_test_wp']['caps'] = [];
        $res = $this->one(['method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]]);
        self::assertSame(403, $res['status']);
        self::assertSame('trl_forbidden', $res['body']['code']);
        self::assertSame('trl_forbidden', $res['body']['data']['errors'][0]['code']);
        self::assertArrayNotHasKey('create', $this->ctrl->calls, 'обработчик не вызван');

        trl_tests_set_user(null);
        self::assertSame(401, $this->one(['method' => 'GET', 'path' => '/list'])['status']);

        $e = $this->failing(['operations' => [['method' => 'GET', 'path' => '/list']]]);
        self::assertSame('trl_forbidden', $e->errors[0]['reason'], 'атомарно — отказ в правах прерывает пачку');
    }

    public function testPermissionCallbackReturningFalseIsForbidden(): void
    {
        $this->ctrl->addRoute('/closed', 'GET', static fn (): array => ['secret' => 1]);
        $routes = $this->c->get(\AsiaDevTeam\LandingBuilder\Api\Routes::class);
        $all = $routes->all();
        $last = $all[count($all) - 1];
        $last['permission'] = static fn (): bool => false;
        $fresh = new \AsiaDevTeam\LandingBuilder\Api\Routes();
        $fresh->add($last);
        $res = (new Batch($fresh, $this->c->get(Defaults::class)))->handle(['atomic' => false, 'operations' => [['method' => 'GET', 'path' => '/closed']]])->get_data()['results'][0];
        self::assertSame(403, $res['status']);
        self::assertSame('trl_forbidden', $res['body']['code']);
        self::assertArrayNotHasKey('secret', $res['body']);
    }

    // ---------------------------------------------------------------- запрос операции

    public function testOperationRequestIsBuiltFromMethodPathQueryHeadersBody(): void
    {
        $res = $this->one(['method' => 'patch', 'path' => '/echo?x=1&arr[]=2&dry_run=1', 'headers' => ['If-Match' => '"3"', 'X-Agent-Confirm' => 'it_1'], 'body' => ['a' => ['b' => 1]]]);
        self::assertSame(200, $res['status']);
        $b = $res['body'];
        self::assertSame('PATCH', $b['method']);
        self::assertSame('/ai-landing/v1/echo', $b['route']);
        self::assertSame(['x' => '1', 'arr' => ['2'], 'dry_run' => '1'], $b['query']);
        self::assertTrue($b['dry_run']);
        self::assertSame('"3"', $b['headers']['if_match']);
        self::assertSame('it_1', $b['headers']['x_agent_confirm']);
        self::assertSame('application/json', $b['headers']['content_type']);
        self::assertSame(['a' => ['b' => 1]], $b['body']);

        $noBody = $this->one(['method' => 'GET', 'path' => '/echo/%D1%84/x%2Fy']);
        self::assertSame(['a' => 'ф', 'b' => 'x/y'], $noBody['body']['url'], 'параметры URL раскодированы');
        self::assertArrayNotHasKey('content_type', $noBody['body']['headers'], 'без тела — без Content-Type');
        self::assertNull($noBody['body']['raw']);

        $patch = $this->one(['method' => 'PATCH', 'path' => '/echo', 'content_type' => 'application/json-patch+json', 'body' => [['op' => 'add', 'path' => '/a', 'value' => 1]]]);
        self::assertSame('application/json-patch+json', $patch['body']['headers']['content_type']);
        self::assertSame([['op' => 'add', 'path' => '/a', 'value' => 1]], $patch['body']['body']);

        $null = $this->one(['method' => 'POST', 'path' => '/echo', 'body' => null]);
        self::assertSame(400, $null['status'], 'тело null уходит как JSON null — обработчик отвечает body_not_object');
        self::assertSame('body_not_object', $null['body']['data']['errors'][0]['reason']);
    }

    public function testDeleteInsideBatchNeedsItsOwnConfirmHeader(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items'],
            ['method' => 'DELETE', 'path' => '/items/${a:/id}?id=${a:/id}'],
            ['method' => 'DELETE', 'path' => '/items/${a:/id}', 'headers' => ['x-agent-confirm' => '${a:/id}']],
            ['method' => 'DELETE', 'path' => '/items/${a:/id}', 'headers' => ['X-Agent-Confirm' => 'it_1']],
        ]]);
        self::assertSame([201, 400, 422, 200], array_column($data['results'], 'status'));
        self::assertSame('trl_confirm_required', $data['results'][1]['body']['code'], 'ядро проверяет X-Agent-Confirm и внутри пакета');
        self::assertSame(['confirm_reference', '/operations/2/headers/x-agent-confirm'], [$data['results'][2]['body']['data']['errors'][0]['reason'], $data['results'][2]['body']['data']['errors'][0]['path']], 'удаление подтверждает литерал, не ссылка');
        self::assertSame([], $this->db->rows('wp_trl_items'));
    }

    public function testEmptyObjectInOperationBodyStaysObject(): void
    {
        $json = '{"atomic":false,"operations":[{"method":"POST","path":"/echo","body":{"o":{},"l":[],"n":{"e":{}}}},{"method":"POST","path":"/echo","body":{}}]}';
        $data = $this->batch()->handle(json_decode($json, true), json_decode($json))->get_data();
        self::assertSame('{"o":{},"l":[],"n":{"e":{}}}', $data['results'][0]['body']['raw']);
        self::assertSame('{}', $data['results'][1]['body']['raw']);
        $assoc = $this->batch()->handle(json_decode($json, true))->get_data();
        self::assertSame('{"o":[],"l":[],"n":{"e":[]}}', $assoc['results'][0]['body']['raw'], 'без $raw — ассоциативное декодирование превращает {} в []');

        (new RootController($this->c))->register();
        $r = $this->dispatch('POST', '/batch', [], [], $json);
        self::assertSame('{"o":{},"l":[],"n":{"e":{}}}', $r->get_data()['results'][0]['body']['raw'], 'маршрут передаёт $raw');
    }

    /** @return iterable<string, array{array, ?string}> */
    public static function contentTypes(): iterable
    {
        yield 'по умолчанию' => [[], 'application/json'];
        yield 'merge-patch' => [['content_type' => 'application/merge-patch+json'], 'application/merge-patch+json'];
        yield 'json-patch, charset' => [['content_type' => 'application/json-patch+json; charset=UTF-8'], 'application/json-patch+json; charset=UTF-8'];
        yield 'из headers операции' => [['headers' => ['content-type' => 'application/merge-patch+json']], 'application/merge-patch+json'];
        yield 'content_type побеждает headers' => [['content_type' => 'application/json', 'headers' => ['Content-Type' => 'application/merge-patch+json']], 'application/json'];
        yield 'text/plain' => [['content_type' => 'text/plain'], null];
        yield 'multipart в headers' => [['headers' => ['Content-Type' => 'multipart/form-data']], null];
        yield 'CRLF' => [['content_type' => "application/json\r\nX-Evil: 1"], null];
        yield 'другой charset' => [['content_type' => 'application/json; charset=latin1'], null];
        yield 'не строка' => [['content_type' => 5], null];
    }

    #[DataProvider('contentTypes')]
    public function testContentTypeOnlyJsonMediaTypes(array $op, ?string $expected): void
    {
        $res = $this->one(['method' => 'POST', 'path' => '/echo', 'body' => ['a' => 1]] + $op);
        if ($expected === null) {
            self::assertSame(422, $res['status']);
            self::assertSame(['bad_content_type', '/operations/0/content_type'], [$res['body']['data']['errors'][0]['reason'], $res['body']['data']['errors'][0]['path']]);
            self::assertArrayNotHasKey('echo', $this->ctrl->calls);
        } else {
            self::assertSame($expected, $res['body']['headers']['content_type']);
        }
    }

    public function testHeaderNamesAndValuesAreChecked(): void
    {
        foreach ([['X Bad' => 'v'], ['X-Ok' => 5], ['X-Ok' => "a\nb"], [str_repeat('a', 65) => 'v'], ['0' => 'v']] as $headers) {
            $res = $this->one(['method' => 'GET', 'path' => '/echo', 'headers' => $headers]);
            self::assertSame(422, $res['status'], json_encode($headers));
            self::assertSame('bad_header', $res['body']['data']['errors'][0]['reason']);
        }
        $ref = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 'e', 'method' => 'POST', 'path' => '/echo', 'body' => ['nl' => "a\r\nX-Evil: 1"]],
            ['method' => 'GET', 'path' => '/echo', 'headers' => ['X-From' => '${e:/body/nl}']],
        ]])['results'][1];
        self::assertSame(['bad_header', '/operations/1/headers/X-From'], [$ref['body']['data']['errors'][0]['reason'], $ref['body']['data']['errors'][0]['path']], 'управляющие символы и после подстановки');
        self::assertSame(422, $this->one(['method' => 'GET', 'path' => '/echo', 'headers' => 'x'])['status']);
    }

    // ---------------------------------------------------------------- подстановки

    public function testWholeStringReferenceKeepsJsonType(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 5, 'tags' => ['x', 'y']]],
            ['id' => 'e', 'method' => 'POST', 'path' => '/echo', 'body' => [
                'n' => '${a:/n}', 'rev' => '${a:/revision}', 'tags' => '${a:/tags}', 'first' => '${a:/tags/0}', 'whole' => '${a:}',
                'nested' => ['deep' => ['${a:/id}', 'plain', 7, null, true]], '${a:/id}' => 'key is not substituted',
            ]],
        ]]);
        $body = $data['results'][1]['body']['body'];
        self::assertSame(5, $body['n'], 'целое остаётся целым');
        self::assertSame(1, $body['rev']);
        self::assertSame(['x', 'y'], $body['tags'], 'массив остаётся массивом');
        self::assertSame('x', $body['first']);
        self::assertSame(['id' => 'it_1', 'revision' => 1, 'n' => 5, 'tags' => ['x', 'y']], $body['whole'], 'пустой указатель — всё тело');
        self::assertSame(['it_1', 'plain', 7, null, true], $body['nested']['deep'], 'рекурсивно');
        self::assertSame('key is not substituted', $body['${a:/id}']);
    }

    public function testInlineReferencesAreStringified(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 5, 'tags' => ['x', 'y']]],
            ['id' => 'e', 'method' => 'POST', 'path' => '/echo?for=${a:/id}', 'headers' => ['If-Match' => '"${a:/revision}"'], 'body' => [
                's' => 'id=${a:/id}, n=${a:/n}', 'arr' => 'tags: ${a:/tags}', 'two' => '${a:/id}${a:/id}', 'not' => '$a:/id}', 'open' => '${a:/id',
            ]],
        ]]);
        $echo = $data['results'][1]['body'];
        self::assertSame(['for' => 'it_1'], $echo['query']);
        self::assertSame('"1"', $echo['headers']['if_match']);
        self::assertSame('id=it_1, n=5', $echo['body']['s']);
        self::assertSame('tags: ["x","y"]', $echo['body']['arr'], 'массив внутри строки — JSON');
        self::assertSame('it_1it_1', $echo['body']['two']);
        self::assertSame('$a:/id}', $echo['body']['not']);
        self::assertSame('${a:/id', $echo['body']['open'], 'незакрытая ссылка — текст');
    }

    public function testReferenceToUnknownOrLaterOperation(): void
    {
        foreach ([
            [['id' => 'a', 'method' => 'GET', 'path' => '/echo?x=${zz:/id}'], 'Reference to an unknown, later or failed operation: zz.'],
            [['id' => 'a', 'method' => 'POST', 'path' => '/echo', 'body' => ['x' => '${b:/id}']], 'Reference to an unknown, later or failed operation: b.'],
            [['id' => 'a', 'method' => 'POST', 'path' => '/echo', 'body' => ['x' => '${a:/id}']], 'Reference to an unknown, later or failed operation: a.'],
            [['id' => 'a', 'method' => 'GET', 'path' => '/echo', 'headers' => ['X' => 'v ${q:/x}']], 'Reference to an unknown, later or failed operation: q.'],
        ] as [$op, $message]) {
            $data = $this->ok(['atomic' => false, 'operations' => [$op, ['id' => 'b', 'method' => 'POST', 'path' => '/items']]]);
            $res = $data['results'][0];
            self::assertSame(422, $res['status'], $message);
            self::assertSame('trl_validation_failed', $res['body']['code']);
            self::assertSame('bad_reference', $res['body']['data']['errors'][0]['reason']);
            self::assertSame($message, $res['body']['message']);
        }
        self::assertArrayNotHasKey('echo', $this->ctrl->calls);
    }

    public function testReferencePointingToNothing(): void
    {
        foreach (['/missing', '/tags/5', 'no-slash', '/n/deeper'] as $ptr) {
            $data = $this->ok(['atomic' => false, 'operations' => [
                ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 5, 'tags' => ['x']]],
                ['method' => 'POST', 'path' => '/echo', 'body' => ['x' => '${a:' . $ptr . '}']],
            ]]);
            $res = $data['results'][1];
            self::assertSame(422, $res['status'], $ptr);
            self::assertSame('bad_reference', $res['body']['data']['errors'][0]['reason']);
            self::assertSame('Reference ${a:' . $ptr . '} points to nothing.', $res['body']['message']);
        }
    }

    public function testReferenceOnlyToSuccessfulOperations(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 'f', 'method' => 'POST', 'path' => '/fail'],
            ['method' => 'POST', 'path' => '/echo', 'body' => ['code' => '${f:/code}']],
        ]]);
        self::assertSame(422, $data['results'][1]['status']);
        self::assertSame('bad_reference', $data['results'][1]['body']['data']['errors'][0]['reason'], 'тело ошибки упавшей операции не подставляется');
        self::assertArrayNotHasKey('echo', $this->ctrl->calls);
    }

    public function testReferenceInPathIsUrlEncoded(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'e', 'method' => 'POST', 'path' => '/echo', 'body' => ['v' => 'a/b?c=1&d=ф', 'n' => 7]],
            ['id' => 'p', 'method' => 'GET', 'path' => '/echo/${e:/body/v}/${e:/body/n}?q=${e:/body/v}'],
        ]]);
        $echo = $data['results'][1]['body'];
        self::assertSame('/ai-landing/v1/echo/a%2Fb%3Fc%3D1%26d%3D%D1%84/7', $echo['route'], 'значение не меняет маршрут');
        self::assertSame(['a' => 'a/b?c=1&d=ф', 'b' => '7'], $echo['url']);
        self::assertSame(['q' => 'a/b?c=1&d=ф'], $echo['query'], 'и не добавляет параметров запроса');
        $bad = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 'e', 'method' => 'POST', 'path' => '/echo', 'body' => ['arr' => [1]]],
            ['method' => 'GET', 'path' => '/echo/${e:/body/arr}/x'],
        ]])['results'][1];
        self::assertSame(['bad_reference', '/operations/1/path'], [$bad['body']['data']['errors'][0]['reason'], $bad['body']['data']['errors'][0]['path']]);
    }

    public function testDoubleDollarIsLiteral(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items'],
            ['method' => 'POST', 'path' => '/echo?x=$${a:/id}', 'headers' => ['X-Lit' => '$${a:/id}'], 'body' => ['s' => '$${a:/id}', 'mix' => '$${a:/id} = ${a:/id}', 'whole' => '$${x}']],
        ]]);
        $echo = $data['results'][1]['body'];
        self::assertSame(['${a:/id}', '${a:/id} = it_1', '${x}'], [$echo['body']['s'], $echo['body']['mix'], $echo['body']['whole']]);
        self::assertSame(['x' => '${a:/id}'], $echo['query']);
        self::assertSame('${a:/id}', $echo['headers']['x_lit']);
    }

    public function testRouteArgsAreAppliedToOperations(): void
    {
        $this->ctrl->addRoute('/typed', 'POST', static fn (\WP_REST_Request $r): array => ['n' => $r->get_param('n'), 'mode' => $r->get_param('mode')], ['args' => [
            'n' => ['type' => 'integer', 'required' => true],
            'mode' => ['type' => 'string', 'default' => 'fast', 'validate_callback' => static fn ($v): bool => in_array($v, ['fast', 'slow'], true)],
        ]]);
        self::assertSame(['n' => 5, 'mode' => 'fast'], $this->one(['method' => 'POST', 'path' => '/typed?n=5'])['body'], 'default и sanitize (integer)');
        $missing = $this->one(['method' => 'POST', 'path' => '/typed']);
        self::assertSame([400, 'trl_validation_failed', 'rest_missing_callback_param'], [$missing['status'], $missing['body']['code'], $missing['body']['data']['wp_code']], 'ошибка WordPress — в формате модуля');
        self::assertSame(['/n', 'required'], [$missing['body']['data']['errors'][0]['path'], $missing['body']['data']['errors'][0]['reason']]);
        $invalid = $this->one(['method' => 'POST', 'path' => '/typed', 'body' => ['n' => 1, 'mode' => 'turbo']]);
        self::assertSame([400, '/mode', 'invalid_param'], [$invalid['status'], $invalid['body']['data']['errors'][0]['path'], $invalid['body']['data']['errors'][0]['reason']]);
        $type = $this->one(['method' => 'POST', 'path' => '/typed?n=abc']);
        self::assertSame([400, 'trl_validation_failed'], [$type['status'], $type['body']['code']]);
    }

    public function testWpErrorOfHandlerIsConvertedToModuleFormat(): void
    {
        $this->ctrl->addRoute('/wperr', 'POST', static fn (): \WP_Error => new \WP_Error('rest_invalid_param', 'Invalid parameter(s): n', ['status' => 400, 'params' => ['n' => 'n must be positive.']]));
        $res = $this->one(['method' => 'POST', 'path' => '/wperr']);
        self::assertSame([400, 'trl_validation_failed'], [$res['status'], $res['body']['code']]);
        self::assertSame(['/n', 'n must be positive.'], [$res['body']['data']['errors'][0]['path'], $res['body']['data']['errors'][0]['message']]);
        $e = $this->failing(['operations' => [['method' => 'POST', 'path' => '/wperr']]]);
        self::assertSame(['/operations/0/body/n'], array_column(array_slice($e->errors, 1), 'path'));
    }

    public function testTitleIsCutTo300Characters(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => array_fill(0, 30, ['method' => 'GET', 'path' => '/echo?' . str_repeat('x', 30)])]);
        self::assertSame(300, mb_strlen($data['title']));
        self::assertStringStartsWith('Batch: 30 ok, 0 failed — GET /echo?xxx', $data['title']);
    }

    public function testDuplicateOperationIdsReferToTheLatest(): void
    {
        $data = $this->ok(['operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items'],
            ['id' => 'a', 'method' => 'POST', 'path' => '/items'],
            ['method' => 'GET', 'path' => '/echo?x=${a:/id}'],
        ]]);
        self::assertSame(['x' => 'it_2'], $data['results'][2]['body']['query']);
    }

    public function testNonStringOperationIdIsIgnored(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 5, 'method' => 'POST', 'path' => '/items'],
            ['method' => 'GET', 'path' => '/echo?x=${5:/id}'],
        ]]);
        self::assertNull($data['results'][0]['id']);
        self::assertSame(422, $data['results'][1]['status'], 'на операцию без строкового id сослаться нельзя');
    }

    // ---------------------------------------------------------------- через маршрут POST /batch

    public function testThroughRootControllerRoute(): void
    {
        (new RootController($this->c))->register();
        $ok = $this->dispatch('POST', '/batch', [], [], ['operations' => [['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 2]]]]);
        self::assertSame(200, $ok->get_status());
        self::assertSame('applied', $ok->get_data()['status']);

        $bad = $this->dispatch('POST', '/batch', [], [], ['operations' => [['method' => 'POST', 'path' => '/items'], ['method' => 'POST', 'path' => '/fail']]]);
        self::assertSame(422, $bad->get_status());
        self::assertSame('trl_batch_failed', self::code($bad));
        self::assertCount(2, $bad->get_data()['data']['results']);
        self::assertCount(1, $this->db->rows('wp_trl_items'), 'вторая пачка откатилась');

        self::assertSame('trl_invalid_json', self::code($this->dispatch('POST', '/batch', [], [], '{')));
        $GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = false;
        self::assertSame(403, $this->dispatch('POST', '/batch', [], [], ['operations' => [['method' => 'GET', 'path' => '/list']]])->get_status());
    }

    public function testIdempotencyKeysOfOperationsAreIgnored(): void
    {
        foreach ([true, false] as $atomic) {
            $data = $this->ok(['atomic' => $atomic, 'operations' => [
                ['method' => 'POST', 'path' => '/items', 'headers' => ['Idempotency-Key' => 'k'], 'body' => ['n' => 1]],
                ['method' => 'POST', 'path' => '/items', 'headers' => ['Idempotency-Key' => 'k'], 'body' => ['n' => 1]],
            ]]);
            self::assertSame([201, 201], array_column($data['results'], 'status'));
        }
        self::assertSame(4, $this->ctrl->calls['create'], 'идемпотентная единица — пакет, не операция');
        self::assertSame([], $this->db->rows('wp_trl_idempotency'));
    }

    public function testIdempotencyKeyAndDryRunApplyToTheWholeBatch(): void
    {
        (new RootController($this->c))->register();
        $body = ['operations' => [['method' => 'POST', 'path' => '/items', 'body' => ['n' => 1]], ['method' => 'POST', 'path' => '/items', 'body' => ['n' => 2]]]];
        $dry = $this->dispatch('POST', '/batch', [], ['dry_run' => '1'], $body);
        self::assertSame([200, '1', 'applied'], [$dry->get_status(), $dry->get_headers()['X-TRL-Dry-Run'] ?? null, $dry->get_data()['status']]);
        self::assertSame([201, 201], array_column($dry->get_data()['results'], 'status'), 'результаты операций есть');
        self::assertSame([], $this->db->rows('wp_trl_items'), 'ничего не применено');
        self::assertSame([], $this->ctrl->effects);

        $failedDry = $this->dispatch('POST', '/batch', [], ['dry_run' => '1'], ['operations' => [['method' => 'POST', 'path' => '/items'], ['method' => 'POST', 'path' => '/fail']]]);
        self::assertSame([422, 'trl_batch_failed'], [$failedDry->get_status(), self::code($failedDry)]);

        $first = $this->dispatch('POST', '/batch', ['Idempotency-Key' => 'b1'], [], $body);
        $again = $this->dispatch('POST', '/batch', ['Idempotency-Key' => 'b1'], [], $body);
        self::assertSame($first->get_data(), $again->get_data());
        self::assertSame('true', $again->get_headers()['Idempotent-Replayed'] ?? null);
        self::assertCount(2, $this->db->rows('wp_trl_items'), 'пакет применён один раз');
    }

    /**
     * Тело POST /batch не проверяется по объявленной схеме «batch» (RootController::batch → Batch::handle):
     * "atomic": "false" (строка) превращается в true, лишние поля операций молча игнорируются, id не по шаблону.
     * RootController.php:87–90 — перед handle() вызвать SchemaRegistry::assert('batch', $body).
     */
    public function testBatchBodyIsValidatedAgainstItsSchema(): void
    {
        (new RootController($this->c))->register();
        $r = $this->dispatch('POST', '/batch', [], [], ['atomic' => 'false', 'operations' => [['method' => 'GET', 'path' => '/list', 'bogus' => 1]]]);
        self::assertSame(422, $r->get_status());
        self::assertSame('trl_validation_failed', self::code($r));
    }

    /**
     * Ссылка на всю строку пути/заголовка сохраняет тип значения, а путь и заголовки ждут строку:
     * path "${a:/n}" (целое) → предупреждение PHP «Trying to access array offset on int» (Batch.php:85–86),
     * header "${a:/tags}" (массив) → «Array to string conversion» (Batch.php:103). Нужно: значение-не-строка
     * в path/headers — 422 bad_reference без предупреждений (или подставлять только строки и числа).
     */
    public function testWholeReferenceInPathOrHeaderToNonStringIsCleanError(): void
    {
        $data = $this->ok(['atomic' => false, 'operations' => [
            ['id' => 'a', 'method' => 'POST', 'path' => '/items', 'body' => ['n' => 5, 'tags' => ['x']]],
            ['method' => 'GET', 'path' => '${a:/n}'],
            ['method' => 'GET', 'path' => '/echo', 'headers' => ['X-Tags' => '${a:/tags}']],
        ]]);
        self::assertSame(422, $data['results'][1]['status']);
        self::assertSame(422, $data['results'][2]['status']);
    }
}
