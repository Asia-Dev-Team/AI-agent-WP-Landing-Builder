<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Заглушка базы TrlCoreTestDb (tests/stubs/core-db.php): на ней держатся тесты Tx, Idempotency, Jobs, Audit,
 * поэтому её SQL проверяется отдельно — так же, как его выполнил бы MySQL.
 */
#[CoversNothing]
final class CoreTestDbTest extends TestCase
{
    private \TrlCoreTestDb $db;

    protected function setUp(): void
    {
        $this->db = new \TrlCoreTestDb();
    }

    public function testPrepareQuotesLikeWordPress(): void
    {
        self::assertSame("SELECT * FROM t WHERE a = 'it\\'s' AND b = 5 AND c = 1.500000 AND `x``y` = 1 AND d LIKE '50%'",
            $this->db->prepare("SELECT * FROM t WHERE a = %s AND b = %d AND c = %f AND %i = 1 AND d LIKE '50%%'", "it's", '5x', 1.5, 'x`y'));
        self::assertSame("a = 'q' AND b = 'q'", $this->db->prepare('a = %1$s AND b = %1$s', ['q']));
        $this->expectException(\ArgumentCountError::class);
        $this->db->prepare('a = %s AND b = %s', 'only-one');
    }

    public function testInsertSelectReturnsStringsAndNulls(): void
    {
        self::assertSame(1, $this->db->insert('wp_t', ['id' => 'a', 'n' => 5, 'f' => true, 'x' => null, 's' => "it's \\ \"q\"\n"]));
        $row = $this->db->get_row("SELECT * FROM wp_t WHERE id = 'a'", ARRAY_A);
        self::assertSame(['id' => 'a', 'n' => '5', 'f' => '1', 'x' => null, 's' => "it's \\ \"q\"\n"], $row);
        self::assertSame('a', $this->db->get_row("SELECT * FROM wp_t WHERE id = 'a'")->id, 'OBJECT по умолчанию');
        self::assertSame('a', $this->db->get_row("SELECT * FROM wp_t WHERE id = 'a' FOR UPDATE", ARRAY_A)['id']);
        self::assertNull($this->db->get_row("SELECT * FROM wp_t WHERE id = 'zzz'", ARRAY_A));
        self::assertSame('1', $this->db->get_var('SELECT COUNT(*) FROM wp_t'));
        self::assertSame([], $this->db->get_results('SELECT * FROM wp_missing', ARRAY_A));
    }

    public function testUniqueKeysInsertIgnoreReplace(): void
    {
        $this->db->insert('wp_trl_idempotency', ['key_hash' => 'k', 'state' => 'in_progress']);
        self::assertFalse($this->db->insert('wp_trl_idempotency', ['key_hash' => 'k', 'state' => 'x']));
        self::assertStringContainsString('Duplicate entry', $this->db->last_error);
        self::assertSame(0, $this->db->query("INSERT IGNORE INTO wp_trl_idempotency (key_hash, state) VALUES ('k', 'y')"));
        self::assertSame(1, $this->db->query("INSERT IGNORE INTO wp_trl_idempotency (key_hash, state) VALUES ('k2', 'y')"));
        $this->db->replace('wp_trl_idempotency', ['key_hash' => 'k', 'state' => 'replaced']);
        self::assertSame(['k2', 'k'], $this->db->get_col('SELECT key_hash FROM wp_trl_idempotency'));
        self::assertSame('replaced', $this->db->get_var("SELECT state FROM wp_trl_idempotency WHERE key_hash = 'k'"));
    }

    public function testWhereLogicNullsInOrderLimit(): void
    {
        foreach ([['a', 'queued', null, '2026-01-01 00:00:03'], ['b', 'running', '2026-01-01 00:10:00', '2026-01-01 00:00:01'],
            ['c', 'done', null, '2026-01-01 00:00:02'], ['d', 'running', '2026-01-01 00:01:00', '2026-01-01 00:00:04']] as [$id, $s, $l, $c]) {
            $this->db->insert('wp_trl_jobs', ['id' => $id, 'status' => $s, 'locked_until' => $l, 'created_at' => $c]);
        }
        $ids = fn (string $sql): array => $this->db->get_col($sql);
        self::assertSame(['a', 'b', 'd'], $ids("SELECT id FROM wp_trl_jobs WHERE status IN ('queued','running')"));
        self::assertSame(['c'], $ids("SELECT id FROM wp_trl_jobs WHERE status NOT IN ('queued','running')"));
        self::assertSame(['a', 'd'], $ids("SELECT id FROM wp_trl_jobs WHERE status IN ('queued','running') AND (locked_until IS NULL OR locked_until < '2026-01-01 00:05:00')"));
        self::assertSame(['b', 'd'], $ids("SELECT id FROM wp_trl_jobs WHERE locked_until > '2026-01-01 00:00:00'"), 'NULL > x — не истина');
        self::assertSame([], $ids("SELECT id FROM wp_trl_jobs WHERE NOT (locked_until > '2026-01-01 00:00:00') AND locked_until IS NOT NULL"));
        self::assertSame(['a', 'b', 'c', 'd'], $ids('SELECT id FROM wp_trl_jobs WHERE (1) = 1'));
        self::assertSame(['b', 'c', 'a', 'd'], $ids('SELECT id FROM wp_trl_jobs WHERE 1=1 ORDER BY created_at'));
        self::assertSame(['a', 'c'], $ids('SELECT id FROM wp_trl_jobs ORDER BY created_at DESC LIMIT 2 OFFSET 1'));
        self::assertSame('4', $this->db->get_var('SELECT COUNT(*) FROM wp_trl_jobs WHERE 1=1'));
        self::assertSame([['id' => 'c']], $this->db->get_results("SELECT id FROM wp_trl_jobs WHERE status = 'done'", ARRAY_A));
    }

    public function testUpdateCountsChangedRowsAndEvaluatesLeftToRight(): void
    {
        $this->db->insert('wp_trl_jobs', ['id' => 'a', 'status' => 'queued', 'n' => '1']);
        $this->db->insert('wp_trl_jobs', ['id' => 'b', 'status' => 'running', 'n' => '1']);
        self::assertSame(2, $this->db->query("UPDATE wp_trl_jobs SET status = IF(status = 'queued', 'running', status), n = 2 WHERE 1=1"));
        self::assertSame(['running', 'running'], $this->db->get_col('SELECT status FROM wp_trl_jobs'));
        self::assertSame(0, $this->db->query('UPDATE wp_trl_jobs SET n = 2'), 'без изменений — 0 строк');
        self::assertSame(1, $this->db->update('wp_trl_jobs', ['n' => null], ['id' => 'a']));
        self::assertNull($this->db->get_var("SELECT n FROM wp_trl_jobs WHERE id = 'a'"));
        self::assertSame(1, $this->db->delete('wp_trl_jobs', ['id' => 'a']));
        self::assertSame(['b'], $this->db->get_col('SELECT id FROM wp_trl_jobs'));
    }

    public function testTransactionsSnapshotAndRollback(): void
    {
        $this->db->insert('wp_t', ['id' => 'keep']);
        $this->db->query('START TRANSACTION');
        self::assertTrue($this->db->inTransaction());
        $this->db->insert('wp_t', ['id' => 'gone']);
        $this->db->query('ROLLBACK');
        self::assertSame(['keep'], $this->db->get_col('SELECT id FROM wp_t'));
        $this->db->query('START TRANSACTION');
        $this->db->insert('wp_t', ['id' => 'stays']);
        $this->db->query('COMMIT');
        self::assertFalse($this->db->inTransaction());
        self::assertSame(['keep', 'stays'], $this->db->get_col('SELECT id FROM wp_t'));
    }

    public function testSavepointsConnectionIdAndNamedLocks(): void
    {
        $this->db->query('START TRANSACTION');
        $this->db->insert('wp_t', ['id' => 'a']);
        $this->db->query('SAVEPOINT sp1');
        $this->db->insert('wp_t', ['id' => 'b']);
        $this->db->query('SAVEPOINT sp2');
        $this->db->insert('wp_t', ['id' => 'c']);
        self::assertTrue($this->db->query('ROLLBACK TO SAVEPOINT sp1'));
        self::assertSame(['a'], $this->db->get_col('SELECT id FROM wp_t'), 'откат к sp1 — без b и c');
        self::assertFalse($this->db->query('RELEASE SAVEPOINT sp2'), 'точки после sp1 исчезли');
        self::assertSame('SAVEPOINT sp2 does not exist', $this->db->last_error);
        self::assertTrue($this->db->query('RELEASE SAVEPOINT sp1'));
        $this->db->query('COMMIT');
        self::assertFalse($this->db->query('ROLLBACK TO SAVEPOINT sp1'), 'после COMMIT точек нет');

        self::assertSame('1', $this->db->get_var('SELECT CONNECTION_ID()'));
        $this->db->connectionId = '7';
        self::assertSame('7', $this->db->get_var('SELECT CONNECTION_ID()'));

        self::assertSame('1', $this->db->get_var("SELECT GET_LOCK('n', 5)"));
        self::assertSame('1', $this->db->get_var("SELECT RELEASE_LOCK('n')"));
        self::assertNull($this->db->get_var("SELECT RELEASE_LOCK('n')"), 'не взята — NULL');
        $this->db->locksHeldElsewhere = ['busy'];
        self::assertSame('0', $this->db->get_var("SELECT GET_LOCK('busy', 5)"));
    }

    public function testDeadlockAbortsWholeTransactionLockWaitTimeoutOnlyTheStatement(): void
    {
        $this->db->insert('wp_t', ['id' => 'keep']);
        $this->db->query('START TRANSACTION');
        $this->db->query('SAVEPOINT sp');
        $this->db->insert('wp_t', ['id' => 'x']);
        $this->db->lockWaitTimeoutOn('/^INSERT/');
        self::assertFalse($this->db->insert('wp_t', ['id' => 'y']));
        self::assertSame(\TrlCoreTestDb::LOCK_WAIT_TIMEOUT, $this->db->last_error);
        self::assertTrue($this->db->inTransaction(), 'lock wait timeout: транзакция продолжается');
        self::assertSame(['keep', 'x'], $this->db->get_col('SELECT id FROM wp_t'));

        $this->db->deadlockOn("/^UPDATE/");
        self::assertFalse($this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'keep'"));
        self::assertSame(\TrlCoreTestDb::DEADLOCK, $this->db->last_error);
        self::assertFalse($this->db->inTransaction(), 'deadlock: транзакции больше нет');
        self::assertSame(['keep'], $this->db->get_col('SELECT id FROM wp_t'), 'вся транзакция откачена');
        self::assertFalse($this->db->query('ROLLBACK TO SAVEPOINT sp'), 'точки сохранения пропали');
        $this->db->insert('wp_t', ['id' => 'auto']);
        $this->db->query('ROLLBACK');
        self::assertSame(['keep', 'auto'], $this->db->get_col('SELECT id FROM wp_t'), 'дальше — autocommit');
    }

    public function testReconnectRollsBackAndChangesConnection(): void
    {
        $this->db->query('START TRANSACTION');
        $this->db->query('SAVEPOINT trl_sp_0');
        $this->db->insert('wp_t', ['id' => 'lost']);
        $this->db->reconnect();
        self::assertSame('2', $this->db->get_var('SELECT CONNECTION_ID()'));
        self::assertFalse($this->db->inTransaction());
        self::assertSame([], $this->db->get_col('SELECT id FROM wp_t'));
        self::assertFalse($this->db->query('RELEASE SAVEPOINT trl_sp_0'));
    }

    public function testDeleteLimitArithmeticAndGreatest(): void
    {
        foreach (['a', 'b', 'c'] as $i => $id) {
            $this->db->insert('wp_trl_jobs', ['id' => $id, 'status' => 'done', 'attempts' => $i, 'exp' => '2026-01-0' . ($i + 1) . ' 00:00:00']);
        }
        self::assertSame(2, $this->db->query("DELETE FROM wp_trl_jobs WHERE status = 'done' LIMIT 2"));
        self::assertSame(['c'], $this->db->get_col('SELECT id FROM wp_trl_jobs'), 'первые по порядку таблицы');
        self::assertSame(1, $this->db->query("UPDATE wp_trl_jobs SET attempts = attempts + 1, exp = GREATEST(exp, '2026-06-01 00:00:00') WHERE id = 'c'"));
        self::assertSame(['3', '2026-06-01 00:00:00'], array_values($this->db->get_row("SELECT attempts, exp FROM wp_trl_jobs WHERE id = 'c'", ARRAY_A)));
        $this->db->query("UPDATE wp_trl_jobs SET attempts = attempts - 1, exp = GREATEST(exp, '2020-01-01 00:00:00') WHERE id = 'c'");
        self::assertSame(['2', '2026-06-01 00:00:00'], array_values($this->db->get_row("SELECT attempts, exp FROM wp_trl_jobs WHERE id = 'c'", ARRAY_A)));
        $this->db->query("UPDATE wp_trl_jobs SET attempts = NULL WHERE id = 'c'");
        $this->db->query("UPDATE wp_trl_jobs SET attempts = attempts + 1 WHERE id = 'c'");
        self::assertNull($this->db->get_var("SELECT attempts FROM wp_trl_jobs WHERE id = 'c'"), 'NULL + 1 — NULL');
    }

    public function testInjectedFailuresAndHooks(): void
    {
        $seen = [];
        $this->db->before('/^UPDATE/', static function (string $sql) use (&$seen): void {
            $seen[] = $sql;
        }, 1);
        $this->db->failOn('/^DELETE/', 'boom', 1);
        self::assertFalse($this->db->query("DELETE FROM wp_t WHERE id = 'x'"));
        self::assertSame('boom', $this->db->last_error);
        self::assertSame(0, $this->db->query("DELETE FROM wp_t WHERE id = 'x'"), 'отказ — один раз');
        $this->db->query("UPDATE wp_t SET a = 1 WHERE id = 'x'");
        $this->db->query("UPDATE wp_t SET a = 2 WHERE id = 'x'");
        self::assertCount(1, $seen);
    }

    public function testUnsupportedSqlFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);
        $this->db->query('SELECT a FROM t1 JOIN t2');
    }

    public function testQueryFilterUnknownFunctionAndExternalCommit(): void
    {
        $db = new \TrlCoreTestDb();
        $GLOBALS['trl_test_wp']['filters'] = [];
        add_filter('query', static fn (string $q): string => str_replace('wp_a', 'wp_b', $q));
        $db->query("INSERT INTO wp_a (id) VALUES ('1')");
        self::assertSame(["INSERT INTO wp_b (id) VALUES ('1')"], $db->queries, 'фильтр "query" — как в wpdb');
        $GLOBALS['trl_test_wp']['filters'] = [];
        self::assertFalse($db->query('SELECT trl_nope()'));
        self::assertSame('FUNCTION trl_nope does not exist', $db->last_error);

        $db->query('START TRANSACTION');
        $db->query("INSERT INTO wp_b (id) VALUES ('2')");
        $db->query('SAVEPOINT s');
        $db->external("UPDATE wp_b SET v = 'x' WHERE id = '1'");
        $db->query('ROLLBACK TO SAVEPOINT s');
        self::assertSame([['id' => '1', 'v' => 'x'], ['id' => '2']], $db->rows('wp_b'));
        $db->query('ROLLBACK');
        self::assertSame([['id' => '1', 'v' => 'x']], $db->rows('wp_b'), 'закоммиченное другим соединением откат не возвращает');
        self::assertSame([], $db->queriesMatching('/^UPDATE/'), 'external — не в журнале запросов');
    }
}
