<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\RootController;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobCancellableInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Tests\Api\Support\ApiTestCase;

/**
 * Длительные операции на TrlCoreTestDb: создание (неизвестный тип, cron после коммита, $jobId в start), порция под
 * блокировкой с токеном (второй воркер — busy), порция и сохранение итога — одна транзакция: отмена или перехват
 * блокировки во время порции откатывают её записи (discarded), отменённой — повторная уборка JobCancellableInterface;
 * retryable-ошибка — running до MAX_RETRIES, прочие — failed; attempts > 3 — failed; ошибки кодирования JSON;
 * GET только читает; отмена — Audit и уборка после коммита; список; тик cron (минимум одна порция, бюджет, чистка).
 */
#[CoversClass(Jobs::class)]
final class JobsTest extends ApiTestCase
{
    private const T = 'wp_trl_jobs';

    /** @var list<array{params:array, state:array, deadline:float}> */
    public array $steps = [];

    /** @var list<string> «start:<id>» / «step:<id>» — какой $jobId получил обработчик */
    public array $jobIds = [];

    /** @var \Closure(array, array, float): array|null */
    public ?\Closure $onStep = null;

    private function jobs(float $stepSeconds = 8.0): Jobs
    {
        $j = new Jobs($stepSeconds);
        $j->register($this->handler('test.count'));
        return $j;
    }

    /** Обработчик: total = params.n; каждая порция делает params.per шагов; onStep — подменить поведение. */
    private function handler(string $type): JobHandlerInterface
    {
        $t = $this;
        return new class ($type, $t) implements JobHandlerInterface {
            public function __construct(private string $type, private JobsTest $t)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function start(array $params, string $jobId): array
            {
                $this->t->jobIds[] = 'start:' . $jobId;
                if (!isset($params['n']) || !is_int($params['n'])) {
                    throw TrlException::of('trl_validation_failed', 'n is required.', '/params/n', null, 'required');
                }
                return ['total' => $params['n'], 'done' => 0];
            }

            public function step(array $params, array $state, float $deadline, string $jobId): array
            {
                $this->t->jobIds[] = 'step:' . $jobId;
                $this->t->steps[] = ['params' => $params, 'state' => $state, 'deadline' => $deadline];
                if ($this->t->onStep !== null) {
                    return ($this->t->onStep)($params, $state, $deadline);
                }
                $state['done'] = min($state['total'], $state['done'] + ($params['per'] ?? 1));
                if ($state['done'] >= $state['total']) {
                    $state['finished'] = true;
                    $state['result'] = ['counted' => $state['done']];
                }
                return $state;
            }
        };
    }

    private function row(string $id): array
    {
        foreach ($this->db->rows(self::T) as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        self::fail("no job {$id}");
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

    // ---------------------------------------------------------------- создание

    public function testTableTypesAndCronHook(): void
    {
        self::assertSame('wp_trl_jobs', Jobs::table());
        self::assertSame('trl_jobs_tick', Jobs::CRON_HOOK);
        $j = $this->jobs();
        $j->register($this->handler('publish.batch'));
        $j->register($this->handler('test.count'));
        self::assertSame(['test.count', 'publish.batch'], $j->types(), 'повторная регистрация заменяет обработчик');
    }

    public function testCreateUnknownType(): void
    {
        $e = $this->error(fn () => $this->jobs()->create('nope', []));
        self::assertSame('trl_validation_failed', $e->errorCode);
        self::assertSame(['/type', 'unknown_job_type', ['test.count']], [$e->errors[0]['path'], $e->errors[0]['reason'], $e->errors[0]['allowed']]);
        self::assertSame([], $this->db->rows(self::T));
    }

    public function testCreateWithBadParamsStoresNothing(): void
    {
        $e = $this->error(fn () => $this->jobs()->create('test.count', ['n' => 'x']));
        self::assertSame('/params/n', $e->errors[0]['path']);
        self::assertSame([], $this->db->rows(self::T));
        self::assertFalse(wp_next_scheduled(Jobs::CRON_HOOK));
    }

    public function testCreateInsertsQueuedJobAndSchedulesTick(): void
    {
        $job = $this->jobs()->create('test.count', ['n' => 3, 'per' => 2]);
        self::assertTrue(Ids::isValid($job['id'], 'job'));
        self::assertSame('test.count', $job['type']);
        self::assertSame('queued', $job['status']);
        self::assertSame(['done' => 0, 'total' => 3], $job['progress']);
        self::assertSame(['n' => 3, 'per' => 2], $job['params']);
        self::assertNull($job['result']);
        self::assertSame([], $job['errors']);
        self::assertNull($job['error']);
        self::assertNull($job['finished_at']);
        self::assertSame($job['created_at'], $job['updated_at']);
        self::assertEqualsWithDelta(time(), strtotime($job['created_at'] . ' UTC'), 5);

        $row = $this->row($job['id']);
        self::assertSame(['7', '{"total":3,"done":0}', null, null, '', '0'], [$row['created_by'], $row['state'], $row['result'], $row['error'], $row['lock_token'], $row['attempts']]);
        self::assertSame(['start:' . $job['id']], $this->jobIds, 'start получает id задачи');

        $next = wp_next_scheduled(Jobs::CRON_HOOK);
        self::assertIsInt($next);
        self::assertEqualsWithDelta(time() + 30, $next, 5);
        $this->jobs()->create('test.count', ['n' => 1]);
        self::assertCount(1, $GLOBALS['trl_test_wp']['cron'], 'уже запланирован — не дублируется');
    }

    public function testCronIsScheduledOnlyAfterCommit(): void
    {
        $seenInside = null;
        Tx::run(function () use (&$seenInside): void {
            $this->jobs()->create('test.count', ['n' => 1]);
            $seenInside = wp_next_scheduled(Jobs::CRON_HOOK);
        });
        self::assertFalse($seenInside, 'внутри транзакции cron (опция в объектном кэше) не трогается');
        self::assertIsInt(wp_next_scheduled(Jobs::CRON_HOOK));
    }

    public function testCronIsNotScheduledOnRollback(): void
    {
        try {
            Tx::run(function (): void {
                $this->jobs()->create('test.count', ['n' => 1]);
                throw new \RuntimeException('later failure');
            });
        } catch (\RuntimeException) {
        }
        self::assertFalse(wp_next_scheduled(Jobs::CRON_HOOK));
        self::assertSame([], $this->db->rows(self::T));
    }

    // ---------------------------------------------------------------- чтение

    public function testGetUnknownIsNotFound(): void
    {
        $e = $this->error(fn () => $this->jobs()->get('job_' . str_repeat('0', 26)));
        self::assertSame('trl_not_found', $e->errorCode);
        self::assertSame(404, $e->status());
    }

    public function testGetOnlyReads(): void
    {
        $job = $this->jobs()->create('test.count', ['n' => 2]);
        $this->db->queries = [];
        $again = $this->jobs()->get($job['id']);
        self::assertSame($job, $again);
        self::assertSame([], $this->steps, 'порция не выполняется');
        self::assertSame([], $this->db->queriesMatching('/^(UPDATE|INSERT|DELETE)/'));
    }

    // ---------------------------------------------------------------- порции

    public function testStepRunsPortionsUntilDone(): void
    {
        $jobs = $this->jobs(5.0);
        $job = $jobs->create('test.count', ['n' => 3, 'per' => 2]);

        $t0 = microtime(true);
        $s1 = $jobs->step($job['id']);
        self::assertSame('running', $s1['status']);
        self::assertSame(['done' => 2, 'total' => 3], $s1['progress']);
        self::assertNull($s1['finished_at']);
        self::assertCount(1, $this->steps);
        self::assertSame(['n' => 3, 'per' => 2], $this->steps[0]['params']);
        self::assertSame(['total' => 3, 'done' => 0], $this->steps[0]['state']);
        self::assertEqualsWithDelta($t0 + 5.0, $this->steps[0]['deadline'], 1.0, 'срок порции — api.job_step_seconds');
        self::assertNull($this->row($job['id'])['locked_until'], 'блокировка снята после порции');

        $s2 = $jobs->step($job['id']);
        self::assertSame('done', $s2['status']);
        self::assertSame(['done' => 3, 'total' => 3], $s2['progress']);
        self::assertSame(['counted' => 3], $s2['result']);
        self::assertSame([], $s2['errors']);
        self::assertNotNull($s2['finished_at']);
        self::assertSame(['total' => 3, 'done' => 2], $this->steps[1]['state'], 'состояние — из прошлой порции');
        self::assertSame(['start:' . $job['id'], 'step:' . $job['id'], 'step:' . $job['id']], $this->jobIds, 'step получает id задачи');

        $s3 = $jobs->step($job['id']);
        self::assertCount(2, $this->steps, 'завершённая — не выполняется');
        self::assertSame($s2, $s3);
    }

    public function testLockQueryShape(): void
    {
        $jobs = $this->jobs(8.0);
        $job = $jobs->create('test.count', ['n' => 5]);
        $jobs->step($job['id']);
        $lock = $this->db->queriesMatching("/^UPDATE wp_trl_jobs SET locked_until/")[0];
        self::assertMatchesRegularExpression("/SET locked_until = '([0-9: -]+)', lock_token = '[0-9a-f]{32}', status = 'running', attempts = attempts \\+ 1, updated_at = '[0-9: -]+' WHERE id = '{$job['id']}' AND status IN \\('queued','running'\\) AND \\(locked_until IS NULL OR locked_until < '[0-9: -]+'\\)$/", $lock);
        self::assertLessThan(array_search('START TRANSACTION', $this->db->queries, true), array_search($lock, $this->db->queries, true), 'блокировка — в autocommit, до транзакции порции');
        preg_match("/locked_until = '([0-9: -]+)'/", $lock, $m);
        self::assertEqualsWithDelta(time() + 8 + 60, strtotime($m[1] . ' UTC'), 5, 'блокировка на срок порции + 60 с');
    }

    public function testParallelStepDoesNotRunWhileLocked(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $inner = null;
        $this->onStep = function (array $params, array $state) use ($jobs, $job, &$inner): array {
            $this->onStep = null;
            $inner = $jobs->step($job['id']); // второй воркер, пока первый держит блокировку
            $state['done'] = 1;
            return $state;
        };
        $outer = $jobs->step($job['id']);
        self::assertCount(1, $this->steps, 'обработчик вызван один раз');
        self::assertSame('running', $inner['status']);
        self::assertTrue($inner['busy'], 'второй воркер — busy');
        self::assertSame(0, $inner['progress']['done'], 'второй вернул текущее состояние без выполнения');
        self::assertSame(1, $outer['progress']['done']);
        self::assertArrayNotHasKey('busy', $outer);
        self::assertArrayNotHasKey('busy', $jobs->step($jobs->create('test.count', ['n' => 1])['id']));
    }

    public function testLockTokenIsHeldDuringPortionAndClearedAfter(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $during = null;
        $this->onStep = function (array $p, array $s) use ($job, &$during): array {
            $during = $this->row($job['id']);
            return ['done' => 1] + $s;
        };
        $jobs->step($job['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $during['lock_token']);
        self::assertSame(['running', '1'], [$during['status'], $during['attempts']]);
        self::assertSame(['', null, '0'], [$this->row($job['id'])['lock_token'], $this->row($job['id'])['locked_until'], $this->row($job['id'])['attempts']], 'после порции — токен, блокировка и attempts сброшены');
    }

    /** Задача с уборкой после отмены; порция пишет строку в таблицу модуля. */
    private function cancellable(Jobs $jobs, ?\Closure $during = null): JobHandlerInterface
    {
        $t = $this;
        $h = new class ($t, $during) implements JobHandlerInterface, JobCancellableInterface {
            /** @var list<array{array, array, string}> */
            public array $cancels = [];

            public function __construct(private JobsTest $t, private ?\Closure $during)
            {
            }

            public function type(): string
            {
                return 'test.cancellable';
            }

            public function start(array $params, string $jobId): array
            {
                return ['total' => 2, 'done' => 0];
            }

            public function step(array $params, array $state, float $deadline, string $jobId): array
            {
                global $wpdb;
                $wpdb->insert('wp_trl_items', ['id' => 'portion-' . ($state['done'] + 1)]);
                if ($this->during !== null) {
                    ($this->during)($jobId);
                }
                return ['done' => $state['done'] + 1, 'files' => ['tmp-' . ($state['done'] + 1)]] + $state;
            }

            public function cancel(array $params, array $state, string $jobId): void
            {
                $this->cancels[] = [$params, $state, $jobId];
            }
        };
        $jobs->register($h);
        return $h;
    }

    public function testCancelDuringPortionRollsBackItsWritesAndCleansUpAgain(): void
    {
        $jobs = $this->jobs();
        $h = $this->cancellable($jobs, function (string $id): void {
            // отмена из другого запроса — закоммичена, пока порция работала
            $this->db->external("UPDATE wp_trl_jobs SET status = 'cancelled', locked_until = NULL, lock_token = '' WHERE id = '{$id}'");
        });
        $job = $jobs->create('test.cancellable', ['p' => 1]);
        $res = $jobs->step($job['id']);
        self::assertTrue($res['discarded']);
        self::assertSame(['cancelled', 0], [$res['status'], $res['progress']['done']]);
        self::assertSame([], $this->db->rows('wp_trl_items'), 'записи порции откачены');
        self::assertSame('{"total":2,"done":0}', $this->row($job['id'])['state'], 'итог порции не сохранён');
        self::assertSame([[['p' => 1], ['done' => 1, 'files' => ['tmp-1'], 'total' => 2], $job['id']]], $h->cancels, 'уборка — с состоянием отброшенной порции');
    }

    public function testLockTakenOverDuringPortionDiscardsItsResult(): void
    {
        $jobs = $this->jobs();
        $h = $this->cancellable($jobs, function (string $id): void {
            $this->db->external("UPDATE wp_trl_jobs SET lock_token = 'other-worker' WHERE id = '{$id}'");
        });
        $job = $jobs->create('test.cancellable', []);
        $res = $jobs->step($job['id']);
        self::assertTrue($res['discarded']);
        self::assertSame(['running', 0], [$res['status'], $res['progress']['done']]);
        self::assertSame([], $this->db->rows('wp_trl_items'));
        self::assertSame('other-worker', $this->row($job['id'])['lock_token'], 'блокировку нового воркера не трогаем');
        self::assertSame([], $h->cancels, 'не отмена — без уборки');
    }

    public function testRetryableErrorKeepsJobRunningUpToMaxRetries(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn () => throw new TrlException('trl_busy');
        for ($i = 1; $i <= 5; $i++) {
            $res = $jobs->step($job['id']);
            self::assertSame('running', $res['status'], "повтор {$i}");
            self::assertSame('trl_busy', $res['error']['code']);
            self::assertSame($i, json_decode((string) $this->row($job['id'])['state'], true)['_retries']);
            self::assertNull($this->row($job['id'])['locked_until'], 'следующая порция — сразу');
        }
        $res = $jobs->step($job['id']);
        self::assertSame('failed', $res['status'], 'после MAX_RETRIES — failed');
        self::assertNotNull($res['finished_at']);

        $ok = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn () => throw new TrlException('trl_busy');
        $jobs->step($ok['id']);
        $this->onStep = null;
        $jobs->step($ok['id']);
        self::assertArrayNotHasKey('_retries', json_decode((string) $this->row($ok['id'])['state'], true), 'удачная порция сбрасывает счётчик');
        self::assertSame(['total' => 2, 'done' => 0], array_diff_key($this->steps[count($this->steps) - 1]['state'], ['_retries' => 0]));
    }

    public function testInternalAndOtherErrorsFailAtOnce(): void
    {
        $jobs = $this->jobs();
        foreach ([new TrlException('trl_internal', 'Disk full.'), new TrlException('trl_conflict'), new \RuntimeException('bug')] as $e) {
            $this->onStep = static fn () => throw $e;
            $res = $jobs->step($jobs->create('test.count', ['n' => 2])['id']);
            self::assertSame('failed', $res['status'], $e::class . ' ' . $e->getMessage());
        }
    }

    public function testPortionsThatDiedRepeatedlyFailTheJob(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->db->update(self::T, ['attempts' => 3], ['id' => $job['id']]); // три порции подряд умерли (лимит времени, память)
        $res = $jobs->step($job['id']);
        self::assertSame('failed', $res['status']);
        self::assertSame('trl_internal', $res['error']['code']);
        self::assertStringContainsString('did not finish 3 times in a row', $res['error']['message']);
        self::assertSame([], $this->steps, 'обработчик не вызван');

        $ok = $jobs->create('test.count', ['n' => 2]);
        $this->db->update(self::T, ['attempts' => 2], ['id' => $ok['id']]);
        self::assertSame('running', $jobs->step($ok['id'])['status'], 'третья попытка ещё выполняется');
        self::assertSame('0', $this->row($ok['id'])['attempts']);
    }

    public function testDataThatCannotBeEncodedAsJson(): void
    {
        $jobs = $this->jobs();
        $e = $this->error(fn () => $jobs->create('test.count', ['n' => 1, 'bad' => "\xff"]));
        self::assertSame(['trl_internal', 'Job data could not be encoded as JSON.'], [$e->errorCode, $e->getMessage()]);
        self::assertInstanceOf(\JsonException::class, $e->getPrevious());
        self::assertSame([], $this->db->rows(self::T), 'пустой колонки не бывает — ошибка');

        $job = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn (array $p, array $s): array => ['done' => 1, 'note' => "\xff"] + $s;
        $res = $jobs->step($job['id']);
        self::assertSame(['failed', 'trl_internal', 'Job data could not be encoded as JSON.'], [$res['status'], $res['error']['code'], $res['error']['message']]);
        self::assertSame('{"total":2,"done":0}', $this->row($job['id'])['state']);
    }

    public function testForeignLockBlocksUntilExpired(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->db->update(self::T, ['locked_until' => gmdate('Y-m-d H:i:s', time() + 600), 'status' => 'running'], ['id' => $job['id']]);
        $res = $jobs->step($job['id']);
        self::assertSame([], $this->steps);
        self::assertSame(0, $res['progress']['done']);

        $this->db->update(self::T, ['locked_until' => gmdate('Y-m-d H:i:s', time() - 1)], ['id' => $job['id']]);
        $res = $jobs->step($job['id']);
        self::assertCount(1, $this->steps, 'истёкшая блокировка (упавший воркер) перехватывается');
        self::assertSame(1, $res['progress']['done']);
    }

    public function testFinishedWithErrors(): void
    {
        $jobs = $this->jobs();
        $item = ['code' => 'trl_not_found', 'message' => 'Landing not found.', 'entity_id' => 'lnd_1', 'path' => null, 'reason' => null, 'allowed' => null, 'retryable' => false];

        $this->onStep = static fn (array $p, array $s): array => ['done' => 2, 'finished' => true, 'result' => ['published' => 1], 'errors' => [$item]] + $s;
        $partial = $jobs->step($jobs->create('test.count', ['n' => 2])['id']);
        self::assertSame('done', $partial['status'], 'частичный успех — done с ошибками');
        self::assertSame(['published' => 1], $partial['result']);
        self::assertSame([$item], $partial['errors']);

        $this->onStep = static fn (array $p, array $s): array => ['done' => 2, 'finished' => true, 'errors' => [$item]] + $s;
        $failed = $jobs->step($jobs->create('test.count', ['n' => 2])['id']);
        self::assertSame('failed', $failed['status'], 'только ошибки — failed');
        self::assertSame([], $failed['result']);
        self::assertSame([$item], $failed['errors']);
        self::assertNotNull($failed['finished_at']);
    }

    public function testHandlerTrlExceptionFailsJob(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn () => throw TrlException::of('trl_conflict', 'Route taken.', '/route', 'lnd_1', 'taken');
        $res = $jobs->step($job['id']);
        self::assertSame('failed', $res['status']);
        self::assertNotNull($res['finished_at']);
        self::assertSame('trl_conflict', $res['error']['code']);
        self::assertSame('Route taken.', $res['error']['message']);
        self::assertSame('taken', $res['error']['errors'][0]['reason']);
        self::assertNull($this->row($job['id'])['locked_until']);
        self::assertSame(0, $res['progress']['done'], 'прогресс не тронут');

        $jobs->step($job['id']);
        self::assertCount(1, $this->steps, 'упавшая — больше не выполняется');
    }

    public function testHandlerThrowableFailsJobAsInternal(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn () => throw new \RuntimeException('boom');
        $res = $jobs->step($job['id']);
        self::assertSame('failed', $res['status']);
        self::assertSame('trl_internal', $res['error']['code']);
    }

    /**
     * Сообщение внутреннего исключения (\Throwable не TrlException) уходит агенту в GET /jobs/{id} → error.message —
     * а Controller для тех же ошибок нарочно отвечает «Internal error.» и пишет подробности только в error_log
     * (пути файлов, SQL, данные). Jobs.php:136 — для не-TrlException: message = Errors::message('trl_internal'),
     * подробности — в error_log.
     */
    public function testHandlerThrowableMessageIsNotLeaked(): void
    {
        $jobs = $this->jobs();
        $job = $jobs->create('test.count', ['n' => 2]);
        $this->onStep = static fn () => throw new \RuntimeException('SQLSTATE[HY000] /srv/app/secret');
        $res = $jobs->step($job['id']);
        self::assertStringNotContainsString('/srv/app/secret', (string) json_encode($res, JSON_UNESCAPED_SLASHES));
        self::assertSame('Internal error.', $res['error']['message'] ?? null);
    }

    public function testJobWithoutHandlerFails(): void
    {
        $job = $this->jobs()->create('test.count', ['n' => 2]);
        $res = (new Jobs())->step($job['id']);
        self::assertSame('failed', $res['status']);
        self::assertSame('trl_internal', $res['error']['code']);
        self::assertSame('No handler for job type test.count.', $res['error']['message']);
    }

    // ---------------------------------------------------------------- отмена и список

    public function testCancel(): void
    {
        $jobs = $this->jobs();
        $queued = $jobs->create('test.count', ['n' => 2]);
        $c = $jobs->cancel($queued['id']);
        self::assertSame('cancelled', $c['status']);
        self::assertNotNull($c['finished_at']);
        $jobs->step($queued['id']);
        self::assertSame([], $this->steps, 'отменённая не выполняется');

        $running = $jobs->create('test.count', ['n' => 3]);
        $jobs->step($running['id']);
        self::assertSame('cancelled', $jobs->cancel($running['id'])['status']);

        $done = $jobs->create('test.count', ['n' => 1]);
        $d = $jobs->step($done['id']);
        self::assertSame('done', $d['status']);
        self::assertSame($d, $jobs->cancel($done['id']), 'завершённую не отменить — без изменений');

        $e = $this->error(fn () => $jobs->cancel('job_' . str_repeat('1', 26)));
        self::assertSame('trl_not_found', $e->errorCode);
    }

    public function testCancelIsJournaledAndCleansUpAfterCommit(): void
    {
        $jobs = $this->jobs();
        $h = $this->cancellable($jobs);
        $job = $jobs->create('test.cancellable', ['p' => 1]);
        $jobs->step($job['id']);
        $seenInside = null;
        Tx::run(function () use ($jobs, $job, $h, &$seenInside): void {
            $jobs->cancel($job['id']);
            $seenInside = count($h->cancels);
        });
        self::assertSame(0, $seenInside, 'уборка — только после коммита');
        self::assertSame([[['p' => 1], ['done' => 1, 'files' => ['tmp-1'], 'total' => 2], $job['id']]], $h->cancels);
        $log = $this->db->rows('wp_trl_log');
        self::assertCount(1, $log);
        self::assertSame(['cancel', 'job', $job['id'], 'Job cancelled: test.cancellable'], [$log[0]['action'], $log[0]['entity_type'], $log[0]['entity_id'], $log[0]['summary']]);

        $jobs->cancel($job['id']);
        self::assertCount(1, $h->cancels, 'повторная отмена — без записи и уборки');
        self::assertCount(1, $this->db->rows('wp_trl_log'));

        $rolledBack = $jobs->create('test.cancellable', []);
        try {
            Tx::run(static function () use ($jobs, $rolledBack): void {
                $jobs->cancel($rolledBack['id']);
                throw new \RuntimeException('later');
            });
        } catch (\RuntimeException) {
        }
        self::assertCount(1, $h->cancels, 'откат — без уборки');
        self::assertSame('queued', $jobs->get($rolledBack['id'])['status']);
    }

    public function testCancelRouteDryRunChangesNothing(): void
    {
        $jobs = $this->jobs();
        $h = $this->cancellable($jobs);
        $this->c->instance(Jobs::class, $jobs);
        (new RootController($this->c))->register();
        $job = $jobs->create('test.cancellable', []);
        $dry = $this->dispatch('POST', '/jobs/' . $job['id'] . '/cancel', [], ['dry_run' => '1']);
        self::assertSame(['cancelled', '1'], [$dry->get_data()['status'], $dry->get_headers()['X-TRL-Dry-Run'] ?? null]);
        self::assertSame('queued', $jobs->get($job['id'])['status']);
        self::assertSame([], $this->db->rows('wp_trl_log'));
        self::assertSame([], $h->cancels, 'уборка сухого прогона не выполняется');
    }

    public function testList(): void
    {
        $jobs = $this->jobs();
        $jobs->register($this->handler('other'));
        $rows = [];
        foreach ([['test.count', 'queued', '2026-12-01 10:00:01'], ['other', 'done', '2026-12-01 10:00:03'], ['test.count', 'done', '2026-12-01 10:00:02'], ['test.count', 'failed', '2026-12-01 10:00:04']] as $i => [$type, $status, $at]) {
            $id = 'job_' . str_pad((string) $i, 26, '0', STR_PAD_LEFT);
            $rows[] = $id;
            $this->db->insert(self::T, ['id' => $id, 'type' => $type, 'status' => $status, 'params' => '{}', 'state' => '{}', 'progress_done' => 0, 'progress_total' => 0,
                'result' => null, 'error' => null, 'created_by' => 7, 'created_at' => $at, 'updated_at' => $at]);
        }
        $all = $jobs->list(0, 10);
        self::assertSame(4, $all['total']);
        self::assertSame([$rows[3], $rows[1], $rows[2], $rows[0]], array_column($all['items'], 'id'), 'новые первыми');
        self::assertSame([], $all['items'][0]['params']);

        $done = $jobs->list(0, 10, 'done');
        self::assertSame(2, $done['total']);
        self::assertSame([$rows[1], $rows[2]], array_column($done['items'], 'id'));

        $one = $jobs->list(0, 10, 'done', 'test.count');
        self::assertSame([$rows[2]], array_column($one['items'], 'id'));

        $page = $jobs->list(1, 2);
        self::assertSame(4, $page['total']);
        self::assertSame([$rows[1], $rows[2]], array_column($page['items'], 'id'));

        self::assertSame(['items' => [], 'total' => 0], $jobs->list(0, 10, "x' OR '1'='1"));
    }

    // ---------------------------------------------------------------- cron

    public function testTickAdvancesUnfinishedJobsAndReschedules(): void
    {
        $jobs = $this->jobs();
        $a = $jobs->create('test.count', ['n' => 2]);
        $b = $jobs->create('test.count', ['n' => 1]);
        $done = $jobs->create('test.count', ['n' => 1]);
        $jobs->step($done['id']);
        $this->steps = [];
        $GLOBALS['trl_test_wp']['cron'] = [];

        $jobs->tick();
        self::assertCount(2, $this->steps, 'по порции каждой незавершённой');
        self::assertSame('running', $jobs->get($a['id'])['status']);
        self::assertSame('done', $jobs->get($b['id'])['status']);
        $next = wp_next_scheduled(Jobs::CRON_HOOK);
        self::assertEqualsWithDelta(time() + 60, $next, 5, 'осталась работа — следующий тик');

        $GLOBALS['trl_test_wp']['cron'] = [];
        $jobs->tick();
        self::assertSame('done', $jobs->get($a['id'])['status']);
        self::assertIsInt(wp_next_scheduled(Jobs::CRON_HOOK), 'планируется до работы: если тик умрёт, следующий придёт');

        $GLOBALS['trl_test_wp']['cron'] = [];
        $jobs->tick();
        self::assertFalse(wp_next_scheduled(Jobs::CRON_HOOK), 'всё сделано — не планируется');
    }

    public function testTickRunsAtLeastOnePortionAndKeepsItsBudget(): void
    {
        $jobs = $this->jobs(21.0);
        foreach ([1, 2, 3] as $i) {
            $jobs->create('test.count', ['n' => 5]);
        }
        $jobs->tick();
        self::assertCount(1, $this->steps, 'порция длиннее бюджета тика — одна, но обязательно');
        $this->steps = [];
        $this->jobs(15.0)->tick();
        self::assertCount(3, $this->steps, 'быстрые порции — сколько влезет');
    }

    public function testTickSkipsLockedJobsAndRemovesOldFinished(): void
    {
        $jobs = $this->jobs();
        $locked = $jobs->create('test.count', ['n' => 5]);
        $this->db->update(self::T, ['locked_until' => gmdate('Y-m-d H:i:s', time() + 600), 'status' => 'running'], ['id' => $locked['id']]);
        $old = gmdate('Y-m-d H:i:s', time() - 31 * 86400);
        $recent = gmdate('Y-m-d H:i:s', time() - 29 * 86400);
        foreach ([['done', $old], ['failed', $old], ['cancelled', $old], ['done', $recent], ['running', $old]] as $i => [$status, $finished]) {
            $this->db->insert(self::T, ['id' => sprintf('job_old%023d', $i), 'type' => 'test.count', 'status' => $status, 'params' => '{}', 'state' => '{}', 'progress_done' => 0, 'progress_total' => 0,
                'result' => null, 'error' => null, 'created_by' => 7, 'created_at' => $old, 'updated_at' => $old, 'finished_at' => $finished, 'locked_until' => gmdate('Y-m-d H:i:s', time() + 600)]);
        }
        $jobs->tick();
        self::assertSame([], $this->steps, 'заблокированные пропущены');
        self::assertEqualsCanonicalizing([$locked['id'], 'job_old' . sprintf('%023d', 3), 'job_old' . sprintf('%023d', 4)], array_column($this->db->rows(self::T), 'id'), 'завершённые старше 30 дней удалены');
        self::assertCount(1, $this->db->queriesMatching("/^DELETE FROM wp_trl_jobs WHERE status IN \\('done','failed','cancelled'\\) AND finished_at < '[0-9: -]+' LIMIT 100$/"));
    }

    public function testTickTakesAtMostTenOldestJobs(): void
    {
        $jobs = $this->jobs();
        for ($i = 0; $i < 12; $i++) {
            $at = sprintf('2026-12-01 10:00:%02d', 59 - $i);
            $this->db->insert(self::T, ['id' => sprintf('job_%026d', $i), 'type' => 'test.count', 'status' => 'queued', 'params' => '{"n":5}', 'state' => '{"total":5,"done":0}',
                'progress_done' => 0, 'progress_total' => 5, 'result' => null, 'error' => null, 'created_by' => 7, 'created_at' => $at, 'updated_at' => $at, 'locked_until' => null]);
        }
        $jobs->tick();
        self::assertCount(10, $this->steps);
        $untouched = array_column(array_filter($this->db->rows(self::T), static fn (array $r): bool => $r['status'] === 'queued'), 'id');
        self::assertSame([sprintf('job_%026d', 0), sprintf('job_%026d', 1)], array_values($untouched), 'самые новые подождут');
    }

    public function testCoreModuleBootHooksTickToCron(): void
    {
        (new \AsiaDevTeam\LandingBuilder\Core\CoreModule())->boot($this->c);
        self::assertTrue(has_action(Jobs::CRON_HOOK));
        do_action(Jobs::CRON_HOOK);
        self::assertSame(1, did_action(Jobs::CRON_HOOK), 'тик без задач проходит без ошибок');
    }

    // ---------------------------------------------------------------- маршруты

    public function testRoutesGetOnlyReadsRunStepsCancelCancels(): void
    {
        $jobs = $this->jobs();
        $this->c->instance(Jobs::class, $jobs);
        (new RootController($this->c))->register();
        $job = $jobs->create('test.count', ['n' => 2]);

        $get = $this->dispatch('GET', '/jobs/' . $job['id']);
        self::assertSame(200, $get->get_status());
        self::assertSame('queued', $get->get_data()['status']);
        self::assertSame([], $this->steps, 'GET /jobs/{id} не выполняет порцию');

        $run = $this->dispatch('POST', '/jobs/' . $job['id'] . '/run');
        self::assertSame('running', $run->get_data()['status']);
        self::assertCount(1, $this->steps);

        $list = $this->dispatch('GET', '/jobs', [], ['status' => 'running', 'per_page' => '1']);
        self::assertSame([$job['id']], array_column($list->get_data(), 'id'));
        self::assertSame('1', $list->get_headers()['X-WP-Total']);

        self::assertSame('cancelled', $this->dispatch('POST', '/jobs/' . $job['id'] . '/cancel')->get_data()['status']);
        self::assertSame(404, $this->dispatch('GET', '/jobs/job_' . str_repeat('z', 26))->get_status());
        self::assertNull($this->c->get(\AsiaDevTeam\LandingBuilder\Api\Routes::class)->match('GET', '/jobs/not-a-job-id'));
    }
}
