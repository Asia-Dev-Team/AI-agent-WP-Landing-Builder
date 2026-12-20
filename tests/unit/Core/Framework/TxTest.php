<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Core\TxControl;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Транзакции с настоящей вложенностью: внешний уровень — START TRANSACTION + базовая точка trl_sp_0, вложенный —
 * своя точка сохранения; ошибка вложенного откатывает только его; afterCommit/afterRollback по уровням;
 * потеря транзакции (deadlock, переподключение) — «сломанная» транзакция: trl_busy, только если потеря видна как
 * ошибка блокировки и исключение ушло наверх сразу, иначе trl_outcome_unknown (outcome = unknown); пока транзакция
 * сломана, фильтр "query" отказывает всем запросам, кроме ROLLBACK; сбои START / RELEASE / COMMIT; lock wait timeout;
 * TxControl не переводится в код ошибки; каждый откат — Hooks::CACHE_RESET.
 */
#[CoversClass(Tx::class)]
final class TxTest extends CoreTestCase
{
    private function txQueries(): array
    {
        return $this->db->queriesMatching('/^(START TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT|RELEASE SAVEPOINT|ROLLBACK TO SAVEPOINT)/');
    }

    private function ids(): array
    {
        return $this->db->get_col('SELECT id FROM wp_t');
    }

    private function insert(string $id): void
    {
        $this->db->insert('wp_t', ['id' => $id]);
    }

    private function txError(callable $fn): \Throwable
    {
        try {
            Tx::run($fn);
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('exception expected');
    }

    /** Управляющее исключение (как DryRunRollback, BatchAbort). */
    private static function control(): \RuntimeException&TxControl
    {
        return new class ('control') extends \RuntimeException implements TxControl {
        };
    }

    // ---------------------------------------------------------------- коммит и вложенность

    public function testOuterLevelCommitsWithBaseSavepoint(): void
    {
        self::assertFalse(Tx::active());
        $result = Tx::run(function (): string {
            self::assertTrue(Tx::active());
            self::assertSame(1, Tx::depth());
            $this->insert('a');
            return 'ok';
        });
        self::assertSame('ok', $result);
        self::assertFalse(Tx::active());
        self::assertSame(['START TRANSACTION', 'SAVEPOINT trl_sp_0', "INSERT INTO `wp_t` (`id`) VALUES ('a')", 'RELEASE SAVEPOINT trl_sp_0', 'COMMIT'], $this->db->queries);
        self::assertSame(['a'], $this->ids());
    }

    public function testInnerLevelsAreSavepoints(): void
    {
        $r = Tx::run(static fn (): int => Tx::run(static function (): int {
            self::assertSame(2, Tx::depth());
            return Tx::run(static fn (): int => Tx::depth()) + 10;
        }));
        self::assertSame(13, $r);
        self::assertSame(['START TRANSACTION', 'SAVEPOINT trl_sp_0', 'SAVEPOINT trl_sp_1', 'SAVEPOINT trl_sp_2', 'RELEASE SAVEPOINT trl_sp_2',
            'RELEASE SAVEPOINT trl_sp_1', 'RELEASE SAVEPOINT trl_sp_0', 'COMMIT'], $this->txQueries());
    }

    public function testInnerFailureRollsBackOnlyItsLevelAndOuterCommits(): void
    {
        $inner = new TrlException('trl_conflict');
        $caught = null;
        Tx::run(function () use ($inner, &$caught): void {
            $this->insert('outer-before');
            try {
                Tx::run(function () use ($inner): void {
                    $this->insert('inner');
                    throw $inner;
                });
            } catch (TrlException $e) {
                $caught = $e;
            }
            $this->insert('outer-after');
        });
        self::assertSame($inner, $caught, 'наружу — то же исключение');
        self::assertSame(['outer-before', 'outer-after'], $this->ids(), 'работа вложенного уровня откачена, внешнего — сохранена');
        self::assertSame(['START TRANSACTION', 'SAVEPOINT trl_sp_0', 'SAVEPOINT trl_sp_1', 'ROLLBACK TO SAVEPOINT trl_sp_1',
            'RELEASE SAVEPOINT trl_sp_0', 'COMMIT'], $this->txQueries());
    }

    public function testOuterExceptionRollsBackEverythingAndIsRethrown(): void
    {
        $e = new \DomainException('boom');
        $caught = $this->txError(function () use ($e): void {
            $this->insert('a');
            Tx::run(fn () => $this->insert('b'));
            throw $e;
        });
        self::assertSame($e, $caught);
        self::assertSame([], $this->ids());
        self::assertSame(['ROLLBACK TO SAVEPOINT trl_sp_0', 'ROLLBACK'], array_slice($this->txQueries(), -2));
        self::assertFalse(Tx::active());
        self::assertSame('next', Tx::run(static fn (): string => 'next'), 'следующая транзакция — с чистого листа');
    }

    // ---------------------------------------------------------------- колбэки по уровням

    public function testAfterCommitOfSuccessfulInnerLevelRunsOnlyAfterOuterCommit(): void
    {
        $log = [];
        Tx::run(function () use (&$log): void {
            Tx::afterCommit(function () use (&$log): void {
                $log[] = 'outer:' . ($this->db->inTransaction() ? 'in-tx' : 'committed');
            });
            Tx::run(static function () use (&$log): void {
                Tx::afterCommit(static function () use (&$log): void {
                    $log[] = 'inner';
                });
            });
            $log[] = 'outer body end';
        });
        self::assertSame(['outer body end', 'outer:committed', 'inner'], $log, 'внутренний уровень передал колбэк родителю');
    }

    public function testFailedInnerLevelRunsItsAfterRollbackAndDropsItsAfterCommit(): void
    {
        $log = [];
        Tx::run(static function () use (&$log): void {
            Tx::afterRollback(static function () use (&$log): void {
                $log[] = 'outer rollback';
            });
            try {
                Tx::run(static function () use (&$log): void {
                    Tx::afterCommit(static function () use (&$log): void {
                        $log[] = 'inner commit';
                    });
                    Tx::afterRollback(static function () use (&$log): void {
                        $log[] = 'inner rollback 1';
                    });
                    Tx::afterRollback(static function () use (&$log): void {
                        $log[] = 'inner rollback 2';
                    });
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
                $log[] = 'caught';
            }
        });
        self::assertSame(['inner rollback 2', 'inner rollback 1', 'caught'], $log, 'откат уровня — его afterRollback (последний первым); afterCommit отброшен; внешний закоммичен');
    }

    public function testOuterRollbackRunsAfterRollbackOfJoinedInnerLevelsLifo(): void
    {
        $log = [];
        $this->txError(static function () use (&$log): void {
            Tx::afterRollback(static function () use (&$log): void {
                $log[] = 'outer';
            });
            Tx::run(static function () use (&$log): void {
                Tx::afterRollback(static function () use (&$log): void {
                    $log[] = 'inner';
                });
                Tx::afterCommit(static function () use (&$log): void {
                    $log[] = 'inner commit';
                });
            });
            throw new \RuntimeException('outer');
        });
        self::assertSame(['inner', 'outer'], $log);
    }

    public function testAfterCommitOutsideTransactionRunsNowAfterRollbackIsIgnored(): void
    {
        $ran = [];
        Tx::afterCommit(static function () use (&$ran): void {
            $ran[] = 'commit';
        });
        Tx::afterRollback(static function () use (&$ran): void {
            $ran[] = 'rollback';
        });
        Tx::run(static fn () => null);
        $this->txError(static fn () => throw new \RuntimeException('x'));
        self::assertSame(['commit'], $ran);
    }

    public function testCallbackExceptionsAreOnlyLogged(): void
    {
        $ran = [];
        $result = Tx::run(static function () use (&$ran): string {
            Tx::afterCommit(static fn () => throw new \RuntimeException('purge failed'));
            Tx::afterCommit(static function () use (&$ran): void {
                $ran[] = 'second commit';
            });
            return 'done';
        });
        self::assertSame('done', $result, 'сбой побочного эффекта не отменяет закоммиченную операцию');
        $original = new \DomainException('original');
        $caught = $this->txError(static function () use (&$ran, $original): void {
            Tx::afterRollback(static function () use (&$ran): void {
                $ran[] = 'first rollback';
            });
            Tx::afterRollback(static fn () => throw new \RuntimeException('cleanup failed'));
            throw $original;
        });
        self::assertSame($original, $caught, 'наружу — исходная ошибка');
        self::assertSame(['second commit', 'first rollback'], $ran);
        self::assertStringContainsString('after-commit callback failed: RuntimeException: purge failed', $this->errorLog());
        self::assertStringContainsString('after-rollback callback failed: RuntimeException: cleanup failed', $this->errorLog());
    }

    // ---------------------------------------------------------------- deadlock и lock wait timeout

    public function testDeadlockInInnerLevelBreaksTheTransaction(): void
    {
        $this->db->deadlockOn('/^UPDATE/');
        $seen = [];
        $e = $this->txError(function () use (&$seen): void {
            $this->insert('before');
            try {
                Tx::run(function (): void {
                    if ($this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'before'") === false) {
                        throw new TrlException('trl_internal', 'write failed');
                    }
                });
            } catch (TrlException $inner) {
                $seen[] = $inner->errorCode;
            }
            self::assertTrue(Tx::isBroken());
            try {
                Tx::run(static fn () => null);
            } catch (TrlException $later) {
                $seen[] = 'later:' . $later->errorCode;
            }
            $seen[] = 'insert:' . var_export($this->db->insert('wp_t', ['id' => 'after']), true);
        });
        self::assertSame(['trl_busy', 'later:trl_busy', 'insert:false'], $seen, 'deadlock → trl_busy; каждый следующий Tx::run — тоже; запись после потери не выполняется');
        self::assertContains('SELECT trl_transaction_lost_refused()', $this->db->queries, 'фильтр "query" подменил INSERT');
        self::assertInstanceOf(TrlException::class, $e);
        self::assertSame('trl_outcome_unknown', $e->errorCode, 'внешний уровень продолжил работу после потери — исход неизвестен');
        self::assertSame(['outcome' => 'unknown'], $e->extra);
        self::assertSame(500, $e->status());
        self::assertSame('ROLLBACK', $this->txQueries()[count($this->txQueries()) - 1]);
        self::assertStringContainsString('database transaction lost', $this->errorLog());
        self::assertSame([], $this->ids(), 'до deadlock — откачено сервером; после — ничего не ушло в autocommit');
        self::assertFalse(Tx::isBroken());
        self::assertSame('ok', Tx::run(static fn (): string => 'ok'), 'флаг «сломана» сброшен для следующей транзакции');
    }

    public function testDeadlockInInnerLevelThatGoesStraightUpIsBusy(): void
    {
        $this->db->deadlockOn('/^UPDATE/');
        $e = $this->txError(function (): void {
            $this->insert('a');
            Tx::run(function (): void {
                if ($this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'a'") === false) {
                    throw new \RuntimeException('db error');
                }
            });
        });
        self::assertSame('trl_busy', $e instanceof TrlException ? $e->errorCode : null, 'ничего не применено — можно повторить');
        self::assertSame([], $this->ids());
    }

    public function testTxControlAfterLockLossIsBusy(): void
    {
        $this->db->deadlockOn('/^UPDATE/');
        $e = $this->txError(function (): void {
            $this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'a'");
            throw self::control();
        });
        self::assertSame('trl_busy', $e instanceof TrlException ? $e->errorCode : null, 'ответ сухого прогона/пакета после deadlock не отдаётся');
    }

    public function testDeadlockAtOuterLevelIsRetryableBusy(): void
    {
        $this->db->deadlockOn('/^UPDATE/');
        $e = $this->txError(function (): void {
            $this->insert('a');
            if ($this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'a'") === false) {
                throw new \RuntimeException('db error');
            }
        });
        self::assertInstanceOf(TrlException::class, $e);
        self::assertSame('trl_busy', $e->errorCode);
        self::assertSame(503, $e->status());
        self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        self::assertSame([], $this->ids());
    }

    public function testDeadlockKeepsSpecificErrorCodes(): void
    {
        $this->db->deadlockOn('/^UPDATE/');
        $specific = new TrlException('trl_conflict');
        $e = $this->txError(function () use ($specific): void {
            $this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'x'");
            throw $specific;
        });
        self::assertSame($specific, $e, 'конкретная ошибка обработчика не подменяется');
    }

    public function testLockWaitTimeoutInInnerLevelIsBusyAndOuterMayGoOn(): void
    {
        $this->db->lockWaitTimeoutOn('/^UPDATE/');
        $code = null;
        Tx::run(function () use (&$code): void {
            $this->insert('a');
            try {
                Tx::run(function (): void {
                    $this->insert('inner');
                    if ($this->db->query("UPDATE wp_t SET n = 1 WHERE id = 'a'") === false) {
                        throw new TrlException('trl_internal', 'write failed');
                    }
                });
            } catch (TrlException $e) {
                $code = $e->errorCode;
            }
            $this->insert('b');
        });
        self::assertSame('trl_busy', $code);
        self::assertSame(['a', 'b'], $this->ids(), 'транзакция цела: внешний уровень закоммичен, вложенный откачен');
    }

    public function testLockWaitTimeoutAtOuterLevelIsBusy(): void
    {
        $this->db->lockWaitTimeoutOn('/^INSERT/');
        $e = $this->txError(function (): void {
            if ($this->db->insert('wp_t', ['id' => 'a']) === false) {
                throw new TrlException('trl_internal', 'write failed');
            }
        });
        self::assertSame('trl_busy', $e instanceof TrlException ? $e->errorCode : null);
    }

    // ---------------------------------------------------------------- потеря соединения, сбои START / RELEASE / COMMIT

    public function testReconnectDuringOperationIsUnknownOutcome(): void
    {
        $effects = [];
        $e = $this->txError(function () use (&$effects): void {
            Tx::afterCommit(static function () use (&$effects): void {
                $effects[] = 'commit';
            });
            Tx::afterRollback(static function () use (&$effects): void {
                $effects[] = 'rollback';
            });
            $this->insert('lost');
            $this->db->reconnect();
            $this->insert('autocommitted');
        });
        self::assertInstanceOf(TrlException::class, $e);
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown']], [$e->errorCode, $e->extra]);
        self::assertSame(['rollback'], $effects, 'afterCommit не выполнен');
        self::assertSame(['autocommitted'], $this->ids());
    }

    public function testFailedStartOrBaseSavepoint(): void
    {
        foreach (['/^START TRANSACTION$/', '/^SAVEPOINT trl_sp_0$/'] as $regex) {
            $this->db->queries = [];
            $this->db->failOn($regex, 'MySQL server has gone away', 1);
            $ran = false;
            $e = $this->txError(static function () use (&$ran): void {
                $ran = true;
            });
            self::assertSame('trl_internal', $e instanceof TrlException ? $e->errorCode : null, $regex);
            self::assertFalse($ran, 'операция не выполняется');
            self::assertSame('ROLLBACK', $this->db->queries[count($this->db->queries) - 1]);
            self::assertFalse(Tx::active());
        }
    }

    public function testFailedReleaseOfBaseSavepointIsUnknownOutcome(): void
    {
        $this->db->failOn('/^RELEASE SAVEPOINT trl_sp_0$/', 'SAVEPOINT trl_sp_0 does not exist', 1);
        $committed = false;
        $e = $this->txError(function () use (&$committed): void {
            $this->insert('a');
            Tx::afterCommit(static function () use (&$committed): void {
                $committed = true;
            });
        });
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown']], [$e->errorCode, $e->extra]);
        self::assertFalse($committed);
        self::assertSame([], $this->ids(), 'ROLLBACK');
        self::assertSame([], $this->db->queriesMatching('/^COMMIT$/'));
    }

    public function testFailedCommitIsUnknownOutcome(): void
    {
        $this->db->failOn('/^COMMIT$/', 'MySQL server has gone away', 1);
        $effects = [];
        $e = $this->txError(static function () use (&$effects): void {
            Tx::afterCommit(static function () use (&$effects): void {
                $effects[] = 'commit';
            });
            Tx::afterRollback(static function () use (&$effects): void {
                $effects[] = 'rollback';
            });
        });
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown']], [$e->errorCode, $e->extra]);
        self::assertSame(['rollback'], $effects);
        self::assertSame(['COMMIT', 'ROLLBACK'], array_slice($this->db->queries, -2));
    }

    // ---------------------------------------------------------------- TxControl

    public function testTxControlRollsBackWithoutTranslation(): void
    {
        $control = self::control();
        $this->db->lockWaitTimeoutOn('/^INSERT/');
        $e = $this->txError(function () use ($control): void {
            $this->db->insert('wp_t', ['id' => 'x']); // последняя ошибка — lock wait timeout
            throw $control;
        });
        self::assertSame($control, $e, 'управляющее исключение не превращается в trl_busy');
        $inner = null;
        Tx::run(function () use (&$inner): void {
            try {
                Tx::run(function (): void {
                    $this->insert('dry');
                    throw self::control();
                });
            } catch (TxControl $c) {
                $inner = $c;
            }
        });
        self::assertInstanceOf(TxControl::class, $inner);
        self::assertSame([], $this->ids(), 'уровень с TxControl откачен');
    }

    public function testTxControlAfterLostTransactionIsUnknownOutcome(): void
    {
        $control = self::control();
        $e = $this->txError(function () use ($control): void {
            $this->db->reconnect();
            $this->insert('autocommitted');
            throw $control;
        });
        self::assertSame(['trl_outcome_unknown', ['outcome' => 'unknown']], [$e->errorCode, $e->extra]);
        self::assertSame($control, $e->getPrevious());
    }

    /** Потеря транзакции, после которой операция упала обычной ошибкой: часть записей уже в autocommit — исход неизвестен. */
    public function testOrdinaryExceptionAfterLostTransactionIsUnknownOutcome(): void
    {
        $e = $this->txError(function (): void {
            $this->insert('lost');
            $this->db->reconnect();
            $this->insert('autocommitted');
            throw TrlException::of('trl_validation_failed', 'Bad n.', '/n');
        });
        self::assertSame(['autocommitted'], $this->ids(), 'предпосылка: часть операции применена');
        self::assertSame('trl_outcome_unknown', $e instanceof TrlException ? $e->errorCode : null);
        self::assertSame('unknown', $e instanceof TrlException ? ($e->extra['outcome'] ?? null) : null);
        self::assertFalse(Errors::retryable('trl_outcome_unknown'));
    }

    // ---------------------------------------------------------------- фильтр "query" и сброс кэшей

    public function testFilterQueryRefusesAllButRollbackOnlyWhileBroken(): void
    {
        self::assertSame('UPDATE t SET a = 1', Tx::filterQuery('UPDATE t SET a = 1'), 'транзакция цела');
        Tx::run(static function (): void {
            self::assertSame('INSERT INTO t (a) VALUES (1)', Tx::filterQuery('INSERT INTO t (a) VALUES (1)'));
            self::setStatic(Tx::class, 'broken', true);
            foreach (['INSERT INTO t (a) VALUES (1)', 'SELECT 1', 'COMMIT', 'SAVEPOINT trl_sp_1', 'ROLLBACK TO SAVEPOINT trl_sp_0'] as $q) {
                // ROLLBACK TO … начинается с ROLLBACK — тоже пропускается (откатывает только внутри транзакции)
                $expected = str_starts_with($q, 'ROLLBACK') ? $q : 'SELECT trl_transaction_lost_refused()';
                self::assertSame($expected, Tx::filterQuery($q), $q);
            }
            self::assertSame('  rollback', Tx::filterQuery('  rollback'));
            self::assertSame(['not', 'a string'], Tx::filterQuery(['not', 'a string']));
            self::setStatic(Tx::class, 'broken', false);
        });
        self::setStatic(Tx::class, 'broken', true);
        self::assertSame('UPDATE t SET a = 1', Tx::filterQuery('UPDATE t SET a = 1'), 'вне транзакции — без подмены');
        self::setStatic(Tx::class, 'broken', false);
        self::assertSame(PHP_INT_MAX, has_filter('query', [Tx::class, 'filterQuery']), 'Tx повесил фильтр на wpdb');
    }

    public function testEveryRollbackResetsCaches(): void
    {
        $resets = static fn (): int => did_action(Hooks::CACHE_RESET);
        Tx::run(static fn () => null);
        self::assertSame(0, $resets(), 'коммит — без сброса');
        Tx::run(static function (): void {
            try {
                Tx::run(static fn () => throw new \RuntimeException('inner'));
            } catch (\RuntimeException) {
            }
        });
        self::assertSame(1, $resets(), 'откат вложенного уровня');
        $this->txError(static fn () => throw new \RuntimeException('outer'));
        self::assertSame(2, $resets(), 'откат внешнего');
        $this->db->failOn('/^COMMIT$/', 'gone', 1);
        $this->txError(static fn () => null);
        self::assertSame(3, $resets(), 'сбой COMMIT');
        $this->db->failOn('/^RELEASE SAVEPOINT trl_sp_0$/', 'gone', 1);
        $this->txError(static fn () => null);
        self::assertSame(4, $resets(), 'потеря транзакции');
        add_action(Hooks::CACHE_RESET, static fn () => throw new \RuntimeException('cache down'));
        $original = new \DomainException('original');
        self::assertSame($original, $this->txError(static fn () => throw $original), 'сбой сброса кэша не подменяет ошибку');
        self::assertStringContainsString('cache reset failed: RuntimeException: cache down', $this->errorLog());
    }
}
