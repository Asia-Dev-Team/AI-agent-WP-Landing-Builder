<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Repository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\CompositeKeyRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\DependencyRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\JsonOnNonTextRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\LogRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\ProjectRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\RouteRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\SignedRepository;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\UnknownJsonColumnRepository;

require_once __DIR__ . '/Fixture/BadRepositories.php';

/**
 * Base repository on the $wpdb stub: SQL it builds, values it encodes and decodes, errors (by code:
 * HTTP status and retryable come from the Errors catalog, tested in Core\Framework\ErrorsTest).
 */
#[CoversClass(Repository::class)]
final class RepositoryTest extends TestCase
{
    private const ULID = '[0-7][0-9a-hjkmnp-tv-z]{25}';
    private const DATE = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    private \TrlTestWpdb $db;

    private string $log;

    private string $oldLog;

    protected function setUp(): void
    {
        trl_tests_reset_wp_state();
        $GLOBALS['trl_test_wp']['user_id'] = 7;
        $this->db = trl_tests_wpdb();
        Ids::resetState();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'trl-log');
        $this->oldLog = (string) ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->oldLog);
        @unlink($this->log);
    }

    /** Queries of the repository, without the transaction statements of Tx (they are Tx's own business). */
    private function repositoryQueries(): array
    {
        return array_values(array_filter($this->db->queries, static fn (string $q): bool => preg_match('/^(START TRANSACTION|COMMIT|ROLLBACK|SELECT CONNECTION_ID\(\)|(SAVEPOINT|RELEASE SAVEPOINT|ROLLBACK TO SAVEPOINT) trl_sp_\d+)$/', $q) !== 1));
    }

    /** A projects row as MySQL returns it: strings or null. */
    private static function row(array $over = []): array
    {
        return $over + [
            'id' => 'prj_01', 'external_id' => 'ext-1', 'name' => 'Пример', 'status' => 'active',
            'data' => '{"tz":"Asia/Jakarta","n":1.0}', 'revision' => '3',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 11:00:00',
            'created_by' => '7', 'updated_by' => '0',
        ];
    }

    public function testTableNameAndColumnsComeFromTheSchema(): void
    {
        $repo = new ProjectRepository();
        self::assertSame('wp_trl_projects', $repo->tableName());
        self::assertSame(['id', 'external_id', 'name', 'status', 'data', 'revision', 'created_at', 'updated_at', 'created_by', 'updated_by'], $repo->columns());
    }

    public function testInsertFillsIdRevisionDatesAndAuthors(): void
    {
        $id = (new ProjectRepository())->insert(['name' => "O'Brien / Пример", 'data' => ['url' => 'https://x.test/a', 'ru' => 'пляж'], 'external_id' => null]);

        self::assertMatchesRegularExpression('/^prj_' . self::ULID . '$/D', (string) $id);
        [$sql, $args] = $this->db->prepared[0];
        self::assertSame(
            'INSERT INTO `wp_trl_projects` (`name`, `data`, `external_id`, `id`, `revision`, `created_at`, `updated_at`, `created_by`, `updated_by`) VALUES (%s, %s, NULL, %s, %d, %s, %s, %d, %d)',
            $sql,
        );
        self::assertSame("O'Brien / Пример", $args[0]);
        self::assertSame('{"url":"https://x.test/a","ru":"пляж"}', $args[1], 'Json::encode: Unicode and slashes as they are');
        self::assertSame($id, $args[2]);
        self::assertSame(1, $args[3]);
        self::assertMatchesRegularExpression(self::DATE, $args[4]);
        self::assertSame($args[4], $args[5]);
        self::assertSame([7, 7], [$args[6], $args[7]]);
        self::assertStringContainsString("'O\\'Brien / Пример'", $this->db->queries[0], 'the value went through prepare()');
    }

    public function testInsertKeepsGivenValuesAndConvertsDatesToUtc(): void
    {
        $id = (new ProjectRepository())->insert([
            'id' => 'prj_given', 'data' => new \stdClass(), 'revision' => 4, 'created_by' => 0,
            'created_at' => new \DateTimeImmutable('2026-12-19 17:30:00', new \DateTimeZone('Asia/Jakarta')),
            'updated_at' => '2026-12-19T17:30:00+07:00',
        ]);
        self::assertSame('prj_given', $id);
        self::assertSame(['prj_given', '{}', 4, 0, '2026-12-19 10:30:00', '2026-12-19 10:30:00', 7], $this->db->prepared[0][1], '{} from stdClass');
    }

    public function testDatesAsTimestampsAndDatabaseStrings(): void
    {
        (new ProjectRepository())->insert(['data' => [], 'created_at' => 0, 'updated_at' => '2026-01-02 03:04:05']);
        $args = $this->db->prepared[0][1];
        self::assertContains('1970-01-01 00:00:00', $args);
        self::assertContains('2026-01-02 03:04:05', $args);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badInserts(): iterable
    {
        yield 'unknown column' => [['data' => [], 'nope' => 1], 'unknown columns of projects: nope'];
        yield 'NULL in NOT NULL' => [['data' => [], 'name' => null], 'name cannot be NULL'];
        yield 'required column missing' => [['name' => 'x'], 'required columns missing: data'];
        yield 'int column gets text' => [['data' => [], 'revision' => 'many'], 'bad value for revision: expected an integer from 0 to 4294967295, got string'];
        yield 'int column gets a bool' => [['data' => [], 'revision' => true], 'bad value for revision: expected an integer from 0 to 4294967295, got bool'];
        yield 'int column gets a float' => [['data' => [], 'revision' => 2.0], 'got float'];
        yield 'int string with overflow' => [['data' => [], 'created_by' => '9999999999999999999'], 'bad value for created_by: expected an integer from 0 to ' . PHP_INT_MAX];
        yield 'negative in an unsigned column' => [['data' => [], 'revision' => -1], 'bad value for revision: expected an integer from 0 to 4294967295, got int'];
        yield 'negative string in an unsigned column' => [['data' => [], 'created_by' => '-5'], 'bad value for created_by'];
        yield 'above int unsigned' => [['data' => [], 'revision' => 4294967296], 'bad value for revision'];
        yield 'int string with a space' => [['data' => [], 'revision' => ' 5'], 'bad value for revision'];
        yield 'int string with a plus' => [['data' => [], 'revision' => '+5'], 'bad value for revision'];
        yield 'int string with a leading zero' => [['data' => [], 'revision' => '05'], 'bad value for revision'];
        yield 'bad date' => [['data' => [], 'created_at' => 'yesterday'], "bad value for created_at: expected a date: 'Y-m-d H:i:s' (UTC) or ISO 8601"];
        yield 'February 30' => [['data' => [], 'created_at' => '2026-02-30 12:00:00'], 'bad value for created_at'];
        yield 'month 99, hour 99' => [['data' => [], 'created_at' => '2026-99-99 99:99:99'], 'bad value for created_at'];
        yield 'ISO February 30 (no rollover to March 2)' => [['data' => [], 'created_at' => '2026-02-30T12:00:00Z'], 'bad value for created_at'];
        yield 'hour 24' => [['data' => [], 'created_at' => '2026-01-01 24:00:00'], 'bad value for created_at'];
        yield 'ISO offset beyond 23:59' => [['data' => [], 'created_at' => '2026-01-01T10:00:00+24:00'], 'bad value for created_at'];
        yield 'year below 1000' => [['data' => [], 'created_at' => '0999-12-31 23:59:59'], 'bad value for created_at'];
        yield 'timestamp beyond 9999' => [['data' => [], 'created_at' => 253402300800], 'bad value for created_at'];
        yield 'array in a text column' => [['data' => [], 'name' => ['a']], 'bad value for name: expected a string, got array'];
        yield 'value JSON cannot encode' => [['data' => ['x' => NAN]], 'data cannot be encoded as JSON'];
    }

    #[DataProvider('badInserts')]
    public function testInsertRejectsBadData(array $data, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        try {
            (new ProjectRepository())->insert($data);
        } finally {
            self::assertSame([], $this->db->queries, 'nothing reached the database');
        }
    }

    public function testDuplicateKeyIsAConflictWithThePath(): void
    {
        $this->db->on('/^INSERT /', false, "Duplicate entry 'ext-1' for key 'wp_trl_projects.external_id'");
        try {
            (new ProjectRepository())->insert(['external_id' => 'ext-1', 'data' => []]);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_conflict', $e->errorCode);
            self::assertSame('/external_id', $e->errors[0]['path']);
            self::assertSame('duplicate', $e->errors[0]['reason']);
            self::assertStringContainsString('duplicate value of external_id', $e->getMessage());
        }
    }

    public function testExternalIdWithAStaticFileEndingIsRejected(): void
    {
        foreach (['logo.png', 'feed.JSON', 'a.b.woff2'] as $bad) {
            foreach ([fn () => (new ProjectRepository())->insert(['external_id' => $bad, 'data' => []]), fn () => (new ProjectRepository())->update('prj_01', ['external_id' => $bad])] as $write) {
                try {
                    $write();
                    self::fail("{$bad}: no exception");
                } catch (TrlException $e) {
                    self::assertSame('trl_validation_failed', $e->errorCode);
                    self::assertSame(['/external_id', 'static_extension'], [$e->errors[0]['path'], $e->errors[0]['reason']]);
                }
            }
        }
        self::assertSame([], $this->db->queries, 'nothing reached the database');
        (new ProjectRepository())->insert(['external_id' => 'logo-png', 'data' => []]);
        (new ProjectRepository())->insert(['external_id' => 'v1.2', 'data' => []]);
        self::assertCount(2, $this->db->queriesMatching('/^INSERT /'));
    }

    public function testOtherDatabaseErrorsAreInternalAndLogged(): void
    {
        $this->db->on('/^INSERT /', false, "Table 'db.wp_trl_projects' doesn't exist");
        try {
            (new ProjectRepository())->insert(['data' => []]);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
            self::assertSame('Database error.', $e->getMessage(), 'no SQL details in the response');
        }
        self::assertStringContainsString("database error in wp_trl_projects: Table 'db.wp_trl_projects' doesn't exist", (string) file_get_contents($this->log));
    }

    public function testFindDecodesTheRow(): void
    {
        $this->db->on('/^SELECT \* FROM `wp_trl_projects` WHERE `id` = \'prj_01\' LIMIT 1$/', self::row());
        $row = (new ProjectRepository())->find('prj_01');
        self::assertSame(3, $row['revision']);
        self::assertSame(7, $row['created_by']);
        self::assertSame(['tz' => 'Asia/Jakarta', 'n' => 1.0], $row['data']);
        self::assertSame('Пример', $row['name']);
        self::assertSame('2026-12-01 10:00:00', $row['created_at']);
    }

    public function testFindAndGetOfAMissingRow(): void
    {
        $repo = new ProjectRepository();
        self::assertNull($repo->find('prj_none'));
        try {
            $repo->get('prj_none');
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_not_found', $e->errorCode);
            self::assertSame('Project not found: prj_none', $e->getMessage());
        }
    }

    public function testReadErrorIsNotTakenForAMissingRow(): void
    {
        $this->db->on('/^SELECT /', null, 'Lost connection to MySQL server');
        $this->expectException(TrlException::class);
        $this->expectExceptionMessage('Database error.');
        (new ProjectRepository())->find('prj_01');
    }

    public function testBrokenStoredJsonIsAnInternalError(): void
    {
        $this->db->on('/^SELECT /', self::row(['data' => '{"a":']));
        try {
            (new ProjectRepository())->find('prj_01');
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
        }
        self::assertStringContainsString('broken JSON in wp_trl_projects.data', (string) file_get_contents($this->log));
    }

    public function testFindByExternal(): void
    {
        $this->db->on("/WHERE `external_id` = 'ext-1' LIMIT 1$/", self::row());
        self::assertSame('prj_01', (new ProjectRepository())->findByExternal('ext-1')['id']);
        self::assertNull((new ProjectRepository())->findByExternal('ext-2'));

        $this->expectException(\LogicException::class);
        (new DependencyRepository())->findByExternal('x');
    }

    public function testUpdateIsOneAtomicCompareAndSet(): void
    {
        $this->db->on('/^UPDATE /', 1);
        $this->db->on('/^SELECT \* FROM `wp_trl_projects` WHERE `id` = \'prj_01\' LIMIT 1$/', self::row(['revision' => '4', 'name' => 'New']));

        $row = (new ProjectRepository())->update('prj_01', ['name' => 'New', 'data' => ['a' => 1]], 3);

        self::assertSame(4, $row['revision']);
        self::assertSame('New', $row['name']);
        [$sql, $args] = $this->db->prepared[0];
        self::assertSame(
            'UPDATE `wp_trl_projects` SET `name` = %s, `data` = %s, `updated_at` = %s, `updated_by` = %d, `revision` = `revision` + 1 WHERE `id` = %s AND `revision` = %d',
            $sql,
        );
        self::assertSame(['New', '{"a":1}'], array_slice($args, 0, 2));
        self::assertSame([7, 'prj_01', 3], array_slice($args, 3));
    }

    public function testUpdateWithoutExpectedRevisionStillCountsTheRevision(): void
    {
        $this->db->on('/^UPDATE /', 1);
        $this->db->on('/^SELECT /', self::row());
        (new ProjectRepository())->update('prj_01', ['status' => 'archived', 'updated_by' => 9]);
        self::assertSame(
            'UPDATE `wp_trl_projects` SET `status` = %s, `updated_by` = %d, `updated_at` = %s, `revision` = `revision` + 1 WHERE `id` = %s',
            $this->db->prepared[0][0],
        );
    }

    public function testStaleRevisionIsAConflictWithTheCurrentRevision(): void
    {
        $this->db->on('/^UPDATE /', 0);
        $this->db->on('/^SELECT \* FROM `wp_trl_projects` WHERE `id` = \'prj_01\' LIMIT 1 FOR SHARE$/', self::row(['revision' => '5']));
        try {
            (new ProjectRepository())->update('prj_01', ['name' => 'x'], 3);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_revision_conflict', $e->errorCode);
            self::assertSame(['current_revision' => 5, 'expected_revision' => 3], $e->extra);
            self::assertSame('/revision', $e->errors[0]['path']);
            self::assertSame('prj_01', $e->errors[0]['entity_id']);
            self::assertSame(5, $e->toWpError()->get_error_data()['current_revision']);
        }
    }

    public function testConflictEvenIfASnapshotShowsTheExpectedRevision(): void
    {
        // 0 rows with the CAS condition is a conflict, whatever the follow-up read says.
        $this->db->on('/^UPDATE /', 0);
        $this->db->on('/FOR SHARE$/', self::row(['revision' => '3']));
        $this->expectException(TrlException::class);
        $this->expectExceptionMessage('expected revision 3, current 3');
        (new ProjectRepository())->update('prj_01', ['name' => 'x'], 3);
    }

    public function testUpdateOfAMissingRowIsNotFound(): void
    {
        $this->db->on('/^UPDATE /', 0);
        $this->expectException(TrlException::class);
        $this->expectExceptionMessage('Project not found: prj_x');
        (new ProjectRepository())->update('prj_x', ['name' => 'x'], 1);
    }

    public function testUpdateCannotChangeTheKeyOrTheRevision(): void
    {
        $repo = new ProjectRepository();
        foreach ([['id' => 'prj_other'], ['revision' => 9]] as $data) {
            try {
                $repo->update('prj_01', $data);
                self::fail('no exception for ' . json_encode($data));
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->db->queries);
            }
        }
        $this->db->on('/^UPDATE /', 1);
        $this->db->on('/^SELECT /', self::row());
        $repo->update('prj_01', ['id' => 'prj_01', 'name' => 'same id is fine']);
        self::assertStringStartsWith('UPDATE `wp_trl_projects` SET `name` = %s, ', $this->db->prepared[0][0]);
    }

    public function testUpdateOfATableWithoutRevision(): void
    {
        $this->db->on('/^UPDATE /', 0);   // same values: MySQL reports 0 changed rows
        $this->db->on('/FOR SHARE$/', ['id' => '5', 'from_type' => 'landing', 'from_id' => 'lnd_1', 'to_type' => 'media', 'to_id' => '10', 'to_revision' => null, 'context' => '/tree']);
        $row = (new DependencyRepository())->update(5, ['context' => '/tree']);
        self::assertSame(5, $row['id']);
        self::assertNull($row['to_revision']);
        self::assertSame('UPDATE `wp_trl_dependencies` SET `context` = %s WHERE `id` = %d', $this->db->prepared[0][0]);

        $this->expectException(\LogicException::class);
        (new DependencyRepository())->update(5, ['context' => '/x'], 2);
    }

    public function testDelete(): void
    {
        $repo = new ProjectRepository();
        $this->db->on('/^DELETE FROM `wp_trl_projects` WHERE `id` = \'prj_01\'$/', 1, '', 1);
        self::assertTrue($repo->delete('prj_01'));
        self::assertFalse($repo->delete('prj_01'), 'nothing to delete');

        $this->db->on('/^DELETE /', 0);
        $this->db->on('/FOR SHARE$/', self::row(['revision' => '6']));
        try {
            $repo->delete('prj_01', 4);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_revision_conflict', $e->errorCode);
            self::assertSame(6, $e->extra['current_revision']);
        }
        self::assertSame("DELETE FROM `wp_trl_projects` WHERE `id` = 'prj_01' AND `revision` = 4", $this->db->queriesMatching('/^DELETE/')[2]);
    }

    public function testListBuildsAFilteredSortedPage(): void
    {
        $this->db->on('/^SELECT COUNT\(\*\)/', '42');
        $this->db->on('/^SELECT \* FROM/', [self::row(), self::row(['id' => 'prj_02', 'revision' => '1'])]);

        $page = (new ProjectRepository())->list(
            ['status' => 'active', 'updated_at >=' => '2026-01-01 00:00:00', 'external_id' => null, 'id' => ['prj_01', 'prj_02'], 'revision !=' => [9]],
            '50%_off',
            'name',
            'asc',
            10,
            20,
        );

        self::assertSame(42, $page['total']);
        self::assertSame(['prj_01', 'prj_02'], array_column($page['items'], 'id'));
        self::assertSame([3, 1], array_column($page['items'], 'revision'));
        $where = "`status` = 'active' AND `updated_at` >= '2026-01-01 00:00:00' AND `external_id` IS NULL AND `id` IN ('prj_01', 'prj_02') AND `revision` NOT IN (9)"
            . " AND (`name` LIKE '%50\\\\%\\\\_off%' OR `external_id` LIKE '%50\\\\%\\\\_off%')";
        self::assertSame([
            "SELECT COUNT(*) FROM `wp_trl_projects` WHERE {$where}",
            "SELECT * FROM `wp_trl_projects` WHERE {$where} ORDER BY `name` ASC, `id` ASC LIMIT 10 OFFSET 20",
        ], $this->db->queries);
    }

    public function testListDefaultsAndColumnSelection(): void
    {
        $this->db->on('/^SELECT COUNT/', '0');
        (new ProjectRepository())->list(columns: ['name', 'status']);
        self::assertSame([
            'SELECT COUNT(*) FROM `wp_trl_projects` WHERE 1 = 1',
            'SELECT `id`, `name`, `status` FROM `wp_trl_projects` WHERE 1 = 1 ORDER BY `created_at` DESC, `id` DESC LIMIT 20 OFFSET 0',
        ], $this->db->queries);

        $this->db->queries = [];
        (new DependencyRepository())->list(['to_type' => 'media', 'id <' => 100, 'from_id' => []], orderBy: 'id');
        self::assertSame(
            "SELECT * FROM `wp_trl_dependencies` WHERE `to_type` = 'media' AND `id` < 100 AND 0 = 1 ORDER BY `id` DESC LIMIT 20 OFFSET 0",
            $this->db->queries[1],
            'no created_at: sorted by the primary key; an empty IN list matches nothing',
        );
    }

    /** @return iterable<string, array{\Closure(Repository): mixed, string, ?list<string>}> */
    public static function badLists(): iterable
    {
        $sortable = ['created_at', 'updated_at', 'name', 'id'];
        yield 'unknown filter' => [static fn (Repository $r) => $r->list(['owner' => 1]), 'unknown_filter', null];
        yield 'JSON column filter' => [static fn (Repository $r) => $r->list(['data' => 'x']), 'unknown_filter', null];
        yield 'injection in the filter name' => [static fn (Repository $r) => $r->list(['id = id OR 1' => 1]), 'unknown_filter', null];
        yield 'bad operator' => [static fn (Repository $r) => $r->list(['revision LIKE' => 1]), 'unknown_filter', null];
        yield 'operator with a list' => [static fn (Repository $r) => $r->list(['revision >' => [1]]), 'invalid_filter_value', null];
        yield 'bad value kind' => [static fn (Repository $r) => $r->list(['revision' => 'abc']), 'invalid_filter_value', null];
        yield 'not sortable' => [static fn (Repository $r) => $r->list(orderBy: 'status'), 'not_sortable', $sortable];
        yield 'injection in orderby' => [static fn (Repository $r) => $r->list(orderBy: 'name; DROP TABLE x'), 'not_sortable', $sortable];
        yield 'bad order' => [static fn (Repository $r) => $r->list(order: 'sideways'), 'invalid_order', ['asc', 'desc']];
    }

    /** @param \Closure(Repository): mixed $call */
    #[DataProvider('badLists')]
    public function testListRejectsWhatIsNotWhitelisted(\Closure $call, string $reason, ?array $allowed): void
    {
        try {
            $call(new ProjectRepository());
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame($reason, $e->errors[0]['reason']);
            if ($allowed !== null) {
                self::assertSame($allowed, $e->errors[0]['allowed']);
            }
            self::assertSame([], $this->db->queries, 'nothing reached the database');
        }
    }

    public function testUnknownFilterListsTheFilterableColumns(): void
    {
        try {
            (new ProjectRepository())->list(['owner' => 1]);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame(['id', 'external_id', 'name', 'status', 'revision', 'created_at', 'updated_at', 'created_by', 'updated_by'], $e->errors[0]['allowed']);
        }
    }

    public function testSearchNeedsSearchColumnsAndPagingIsChecked(): void
    {
        try {
            (new DependencyRepository())->list(search: 'x');
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('not_searchable', $e->errors[0]['reason']);
        }
        $this->expectException(\InvalidArgumentException::class);
        (new ProjectRepository())->list(limit: 0);
    }

    public function testLockForUpdateOnlyInsideATransaction(): void
    {
        $repo = new ProjectRepository();
        try {
            $repo->lockForUpdate('prj_01');
            self::fail('no exception');
        } catch (\LogicException $e) {
            self::assertStringContainsString('inside Tx::run()', $e->getMessage());
        }

        $this->db->on('/FOR UPDATE$/', self::row());
        $row = Tx::run(static fn (): array => $repo->lockForUpdate('prj_01'));
        self::assertSame(3, $row['revision']);
        self::assertSame("SELECT * FROM `wp_trl_projects` WHERE `id` = 'prj_01' LIMIT 1 FOR UPDATE", $this->repositoryQueries()[0]);
        self::assertSame(['START TRANSACTION', 'COMMIT'], [$this->db->queries[0], end($this->db->queries)], 'inside the transaction');

        $this->db->clearRules();
        $this->db->queries = [];
        try {
            Tx::run(static fn (): array => $repo->lockForUpdate('prj_none'));
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_not_found', $e->errorCode);
        }
        self::assertSame('ROLLBACK', end($this->db->queries));
    }

    public function testComputedColumnIsReadOnlyAndBooleansAreBooleans(): void
    {
        $repo = new RouteRepository();
        try {
            $repo->insert(['path' => '/a/', 'path_hash' => str_repeat('a', 64), 'type' => 'live', 'active_path_hash' => str_repeat('a', 64)]);
            self::fail('no exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('active_path_hash is computed by the database', $e->getMessage());
        }

        $repo->insert(['path' => '/a/', 'path_hash' => str_repeat('a', 64), 'type' => 'working', 'active' => false]);
        self::assertStringContainsString('`active`', $this->db->prepared[0][0]);
        self::assertContains(0, $this->db->prepared[0][1]);
        self::assertStringNotContainsString('revision', $this->db->prepared[0][0], 'routes have no revision');

        $this->db->on('/^SELECT /', ['id' => 'rte_1', 'path' => '/a/', 'path_hash' => 'h', 'active_path_hash' => null, 'type' => 'working', 'landing_id' => null, 'target' => null, 'status_code' => '200', 'active' => '0', 'created_at' => 'x', 'updated_at' => 'y']);
        $row = $repo->get('rte_1');
        self::assertFalse($row['active']);
        self::assertSame(200, $row['status_code']);
        self::assertNull($row['active_path_hash']);
    }

    public function testAutoIncrementKeyIsReturnedFromInsertId(): void
    {
        $db = $this->db;
        $this->db->on('/^INSERT /', static function () use ($db): int {
            $db->insert_id = 42;
            return 1;
        });
        $id = (new DependencyRepository())->insert(['from_type' => 'landing', 'from_id' => 'lnd_1', 'to_type' => 'resource', 'to_id' => 'res_1', 'to_revision' => 3]);
        self::assertSame(42, $id);
        self::assertSame(
            'INSERT INTO `wp_trl_dependencies` (`from_type`, `from_id`, `to_type`, `to_id`, `to_revision`) VALUES (%s, %s, %s, %s, %d)',
            $this->db->prepared[0][0],
            'no id, no automatic dates or revision: the table has none',
        );
    }

    public function testIntegersWithinTheColumnRangeAreAccepted(): void
    {
        $route = new RouteRepository();
        $route->insert(['path' => '/a/', 'path_hash' => str_repeat('a', 64), 'type' => 'live', 'status_code' => '301']);
        self::assertContains(301, $this->db->prepared[0][1], 'canonical decimal string → int');
        try {
            $route->insert(['path' => '/a/', 'path_hash' => str_repeat('a', 64), 'type' => 'live', 'status_code' => 65536]);
            self::fail('no exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('bad value for status_code: expected an integer from 0 to 65535', $e->getMessage(), 'smallint unsigned');
        }

        $this->db->prepared = [];
        $signed = new SignedRepository(SignedRepository::schema());
        $signed->insert(['id' => '-9223372036854775808', 'delta' => -2147483648, 'small' => '-128', 'big' => PHP_INT_MAX]);
        self::assertSame([PHP_INT_MIN, -2147483648, -128, PHP_INT_MAX], $this->db->prepared[0][1], 'signed: negatives are fine');
        foreach ([['delta' => 2147483648], ['small' => 128], ['small' => '-129']] as $bad) {
            try {
                $signed->insert(['id' => 1] + $bad);
                self::fail('no exception for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('expected an integer from ' . (isset($bad['delta']) ? '-2147483648 to 2147483647' : '-128 to 127'), $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string|int}> */
    public static function badIntegerKeys(): iterable
    {
        yield 'trailing text' => ['12abc'];
        yield 'text' => ['abc'];
        yield 'empty' => [''];
        yield 'leading space' => [' 12'];
        yield 'plus sign' => ['+12'];
        yield 'leading zero' => ['012'];
        yield 'minus zero' => ['-0'];
        yield 'fraction' => ['12.0'];
        yield 'negative in an unsigned key' => ['-1'];
        yield 'negative int in an unsigned key' => [-1];
        yield 'overflow' => ['99999999999999999999'];
    }

    /** An integer key that is not an int or a canonical decimal string matches no row: never a silent (int) cast to another row. */
    #[DataProvider('badIntegerKeys')]
    public function testBadIntegerKeyFindsNoRow(string|int $id): void
    {
        // Any query would find a row: only the absence of queries makes these calls "not found".
        $this->db->on('/./', ['id' => '12', 'from_type' => 'landing', 'from_id' => 'lnd_1', 'to_type' => 'media', 'to_id' => '10', 'to_revision' => null, 'context' => '']);
        $repo = new DependencyRepository();

        self::assertNull($repo->find($id));
        self::assertFalse($repo->delete($id));
        foreach ([static fn () => $repo->get($id), static fn () => $repo->update($id, ['context' => '/x']), static fn () => Tx::run(static fn () => $repo->lockForUpdate($id))] as $call) {
            try {
                $call();
                self::fail('no exception');
            } catch (TrlException $e) {
                self::assertSame('trl_not_found', $e->errorCode);
                self::assertSame('Dependency not found: ' . $id, $e->getMessage());
            }
        }
        self::assertSame([], $this->repositoryQueries(), 'no query by the key at all');
    }

    public function testCanonicalIntegerKeys(): void
    {
        $this->db->on('/WHERE `id` = 12 LIMIT 1$/', ['id' => '12', 'from_type' => 'landing', 'from_id' => 'lnd_1', 'to_type' => 'media', 'to_id' => '10', 'to_revision' => null, 'context' => '']);
        $repo = new DependencyRepository();
        self::assertSame(12, $repo->find('12')['id']);
        self::assertSame(12, $repo->find(12)['id']);
        self::assertNull($repo->find('0'), 'zero is a valid key, just no such row');
        self::assertSame('SELECT * FROM `wp_trl_dependencies` WHERE `id` = 0 LIMIT 1', end($this->db->queries));
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function dateFilters(): iterable
    {
        // [filter column of projects (datetime) or log (datetime6), value, value in SQL]
        yield 'datetime drops the fraction' => ['created_at', '2026-01-01 12:00:00.123456', '2026-01-01 12:00:00'];
        yield 'datetime(6) keeps it' => ['at', '2026-01-01 12:00:00.123456', '2026-01-01 12:00:00.123456'];
        yield 'datetime(6) pads a short fraction' => ['at', '2026-01-01 12:00:00.5', '2026-01-01 12:00:00.500000'];
        yield 'datetime(6) adds a zero fraction' => ['at', '2026-01-01 12:00:00', '2026-01-01 12:00:00.000000'];
        yield 'ISO without seconds, Z' => ['created_at', '2026-12-19T10:30Z', '2026-12-19 10:30:00'];
        yield 'ISO without a zone is UTC' => ['created_at', '2026-12-19T10:30:15', '2026-12-19 10:30:15'];
        yield 'ISO offset +0700' => ['created_at', '2026-12-19T10:30:00+0700', '2026-12-19 03:30:00'];
        yield 'ISO offset into the previous year' => ['created_at', '2026-01-01T01:00:00+05:30', '2025-12-31 19:30:00'];
        yield 'ISO fraction cut to microseconds' => ['at', '2026-12-19T10:30:00.1234567-02:00', '2026-12-19 12:30:00.123456'];
        yield 'leap day' => ['created_at', '2028-02-29 00:00:00', '2028-02-29 00:00:00'];
        yield 'DateTimeInterface with micro into datetime' => ['created_at', new \DateTimeImmutable('2026-12-19 17:30:00.75', new \DateTimeZone('Asia/Jakarta')), '2026-12-19 10:30:00'];
        yield 'timestamp into datetime(6)' => ['at', 86400, '1970-01-02 00:00:00.000000'];
    }

    #[DataProvider('dateFilters')]
    public function testDatesAreStoredInTheFormatOfTheColumn(string $column, mixed $value, string $sql): void
    {
        $repo = $column === 'at' ? new LogRepository() : new ProjectRepository();
        $repo->list([$column . ' >=' => $value]);
        self::assertStringContainsString("WHERE `{$column}` >= '{$sql}'", $this->db->queries[0]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badFilterValues(): iterable
    {
        yield 'negative in an unsigned column' => [['revision >' => -1], 'Bad value of filter revision >: revision must be an integer from 0 to 4294967295.'];
        yield 'bool for an integer' => [['revision' => true], 'Bad value of filter revision: revision must be an integer from 0 to 4294967295.'];
        yield 'text in a list' => [['revision' => [1, 'x']], 'Bad value of filter revision: revision must be an integer from 0 to 4294967295.'];
        yield 'invalid calendar date' => [['created_at <' => '2026-02-30 12:00:00'], "Bad value of filter created_at <: created_at must be a date: 'Y-m-d H:i:s' (UTC) or ISO 8601 (2026-12-19T10:30:00Z), years 1000-9999."];
        yield 'array for a string' => [['name' => [['a']]], 'Bad value of filter name: name must be a string.'];
        yield 'null in a list' => [['name' => ['a', null]], 'Bad value of filter name: a list cannot contain null.'];
        yield 'operator with null' => [['revision >=' => null], 'Bad value of filter revision >=: >= needs a single value, not null or a list.'];
    }

    /** The message reaches the API response: column and expected type, no PHP class names. */
    #[DataProvider('badFilterValues')]
    public function testBadFilterValueMessageNamesTheColumnNotAClass(array $filters, string $message): void
    {
        try {
            (new ProjectRepository())->list($filters);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame('invalid_filter_value', $e->errors[0]['reason']);
            self::assertSame($message, $e->getMessage());
            self::assertSame($message, $e->errors[0]['message']);
            self::assertStringNotContainsString('\\', $e->getMessage(), 'no namespaced class name');
            self::assertStringNotContainsString('Repository', $e->getMessage());
        }
        self::assertSame([], $this->db->queries);
    }

    public function testMisconfiguredRepositoriesAreRejected(): void
    {
        $cases = [
            CompositeKeyRepository::class => 'one-column primary key',
            UnknownJsonColumnRepository::class => 'JSON: no column nope',
            JsonOnNonTextRepository::class => 'not a text column',
        ];
        foreach ($cases as $class => $message) {
            try {
                new $class();
                self::fail("no exception for {$class}");
            } catch (\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
