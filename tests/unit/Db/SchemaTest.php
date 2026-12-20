<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\FakeDatabase;

/**
 * Tables v1: names, dbDelta() format, columns used by Api\Idempotency and Api\Jobs, strict sql_mode,
 * key sizes, install() and verify().
 */
#[CoversClass(Schema::class)]
final class SchemaTest extends TestCase
{
    private const COLLATE = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';

    private \TrlTestWpdb $db;

    protected function setUp(): void
    {
        trl_tests_reset_wp_state();
        $this->db = trl_tests_wpdb();
    }

    public function testTablesHaveTheModulePrefix(): void
    {
        $schema = new Schema();
        self::assertSame(Schema::TABLES, array_keys($schema->tables()));
        self::assertCount(15, Schema::TABLES);
        foreach ($schema->tables() as $name => $full) {
            self::assertSame('wp_trl_' . $name, $full);
        }
        self::assertSame('wp_trl_', $schema->prefix());
        self::assertSame('wp_trl_landings', $schema->table('landings'));

        $this->db->prefix = 'x9_';
        self::assertSame('x9_trl_jobs', (new Schema())->table('jobs'), 'prefix is read from $wpdb when used');
        self::assertSame('tmp_jobs', (new Schema('tmp_'))->table('jobs'));
    }

    public function testUnknownTableIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Schema())->table('posts');
    }

    /** @return iterable<string, array{string}> */
    public static function tables(): iterable
    {
        foreach (Schema::TABLES as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('tables')]
    public function testCreateStatementIsInDbDeltaFormat(string $name): void
    {
        $sql = (new Schema())->createStatement($name);
        self::assertStringStartsWith("CREATE TABLE wp_trl_{$name} (\n", $sql);
        self::assertStringEndsWith("\n) ENGINE=InnoDB " . self::COLLATE, $sql);
        self::assertStringNotContainsString(';', $sql);
        self::assertStringNotContainsString('IF NOT EXISTS', $sql);
        self::assertDoesNotMatchRegularExpression('/\bINDEX\b/', $sql, 'dbDelta wants KEY, not INDEX');

        preg_match('|\((.*)\)|ms', $sql, $body);   // exactly how dbDelta() cuts the body
        $lines = explode("\n", trim($body[1]));
        $primary = 0;
        foreach ($lines as $i => $line) {
            if ($i < count($lines) - 1) {
                self::assertStringEndsWith(',', $line, "one definition per line: {$line}");
            }
            $line = trim($line, " \t\n\r\0\x0B,");
            preg_match('|^([^ ]*)|', $line, $first);
            $word = strtolower(trim($first[1], '`'));
            if (in_array($word, Schema::DBDELTA_RESERVED, true)) {
                self::assertMatchesRegularExpression('/^(PRIMARY KEY  \(|UNIQUE KEY [a-z_]+ \(|KEY [a-z_]+ \()[a-z_,]+\)$/', $line, "key line: {$line}");
                $primary += str_starts_with($line, 'PRIMARY KEY') ? 1 : 0;
                continue;
            }
            // dbDelta compares the type with DESCRIBE as a string: it must be lower case.
            preg_match('|^' . preg_quote($first[1], '|') . ' ([^ ]*( unsigned)?)|i', $line, $type);
            self::assertSame(strtolower($type[1]), $type[1], "type in lower case: {$line}");
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $first[1], 'plain column name');
        }
        self::assertSame(1, $primary, 'one PRIMARY KEY, with two spaces');
    }

    public function testNoColumnHasANameDbDeltaReadsAsAKey(): void
    {
        foreach ((new Schema())->definitions() as $table => $def) {
            foreach (array_keys($def['columns']) as $column) {
                self::assertNotContains($column, Schema::DBDELTA_RESERVED, "{$table}.{$column}");
            }
        }
        self::assertArrayHasKey('res_key', (new Schema())->definition('resources')['columns']);
    }

    public function testIdempotencyTableHasExactlyTheColumnsOfApiIdempotency(): void
    {
        $columns = (new Schema())->definition('idempotency')['columns'];
        self::assertSame(
            ['key_hash', 'route', 'method', 'request_hash', 'state', 'status', 'response', 'user_id', 'owner', 'lease_until', 'created_at', 'expires_at'],
            array_keys($columns),
        );
        self::assertSame(['key_hash'], (new Schema())->definition('idempotency')['primary']);
        self::assertArrayHasKey('expires_at', (new Schema())->definition('idempotency')['keys']);
        // INSERT IGNORE … VALUES (…, 'in_progress', 0, '', …): response '' fits a NOT NULL longtext.
        self::assertSame('longtext NOT NULL', $columns['response']);
        // Short claim of the key with a lease: the holder's token (binary, '' — nobody) and its end.
        self::assertSame("char(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''", $columns['owner']);
        self::assertSame('datetime DEFAULT NULL', $columns['lease_until']);
    }

    public function testJobsTableHasExactlyTheColumnsOfApiJobs(): void
    {
        $columns = (new Schema())->definition('jobs')['columns'];
        self::assertSame(
            ['id', 'type', 'status', 'params', 'state', 'progress_done', 'progress_total', 'result', 'error', 'locked_until', 'attempts', 'lock_token', 'created_by', 'created_at', 'updated_at', 'finished_at'],
            array_keys($columns),
        );
        self::assertSame("char(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''", $columns['lock_token']);
        // Jobs::create() writes result/error = null and no finished_at; step() writes locked_until = null.
        foreach (['result', 'error', 'locked_until', 'finished_at'] as $nullable) {
            self::assertTrue(Schema::isNullable($columns[$nullable]), $nullable);
        }
        self::assertSame(['status', 'created_at'], (new Schema())->definition('jobs')['keys']['status_created']);
    }

    /**
     * Strict sql_mode: a NOT NULL column without DEFAULT must be written by every INSERT. This list is
     * the contract for writers; it changes only on purpose.
     */
    public function testNotNullColumnsWithoutDefaultAreTheRequiredOnes(): void
    {
        $required = [];
        foreach ((new Schema())->definitions() as $table => $def) {
            foreach ($def['columns'] as $column => $sql) {
                if (!Schema::isNullable($sql) && stripos($sql, ' DEFAULT ') === false && stripos($sql, 'auto_increment') === false && !Schema::isGenerated($sql)) {
                    $required[$table][] = $column;
                }
            }
        }
        self::assertSame([
            'projects' => ['id', 'data', 'created_at', 'updated_at'],
            'landings' => ['id', 'project_id', 'state', 'created_at', 'updated_at'],
            'versions' => ['id', 'landing_id', 'number', 'snapshot', 'deps', 'created_at'],
            'resources' => ['id', 'project_id', 'type', 'payload', 'created_at', 'updated_at'],
            'resource_revisions' => ['resource_id', 'revision', 'payload', 'created_at'],
            'templates' => ['id', 'parts', 'payload', 'created_at', 'updated_at'],
            'routes' => ['id', 'path', 'path_hash', 'type', 'created_at', 'updated_at'],
            'dependencies' => ['from_type', 'from_id', 'to_type', 'to_id'],
            'links' => ['from_landing', 'to_landing'],
            'preview_tokens' => ['id', 'token_hash', 'landing_id', 'expires_at', 'created_at'],
            'idempotency' => ['key_hash', 'response', 'created_at', 'expires_at'],
            'jobs' => ['id', 'params', 'state', 'created_at', 'updated_at'],
            'log' => ['id', 'at', 'action', 'entity_type', 'entity_id', 'summary'],
            'render_cache' => ['version_id', 'variant', 'hash', 'html', 'css', 'created_at'],
            'media_projects' => ['attachment_id', 'project_id', 'created_at'],
        ], $required);
    }

    public function testNoZeroDatesAndNoLiteralDefaultsOnText(): void
    {
        foreach ((new Schema())->definitions() as $table => $def) {
            foreach ($def['columns'] as $column => $sql) {
                self::assertStringNotContainsString('0000-00-00', $sql, "{$table}.{$column}");
                $type = Schema::columnType($sql);
                if (str_starts_with($type, 'datetime') && !Schema::isNullable($sql)) {
                    self::assertStringNotContainsStringIgnoringCase('DEFAULT', $sql, "{$table}.{$column}: the writer sets the date (UTC)");
                }
                if (str_contains($type, 'text')) {
                    self::assertDoesNotMatchRegularExpression("/DEFAULT '/i", $sql, "{$table}.{$column}: TEXT has no literal DEFAULT");
                }
            }
        }
    }

    #[DataProvider('tables')]
    public function testKeysUseExistingColumnsAndFitTheInnoDbLimit(string $name): void
    {
        $def = (new Schema())->definition($name);
        $keys = ['PRIMARY' => $def['primary']] + $def['unique'] + $def['keys'];
        foreach ($keys as $key => $columns) {
            $bytes = 0;
            foreach ($columns as $column) {
                self::assertArrayHasKey($column, $def['columns'], "{$name}: key {$key}");
                $type = Schema::columnType($def['columns'][$column]);
                $bytes += match (true) {
                    (bool) preg_match('/^(?:var)?char\((\d+)\)/', $type, $m) => 4 * (int) $m[1],   // utf8mb4
                    str_starts_with($type, 'bigint') => 8,
                    str_starts_with($type, 'int') => 4,
                    str_starts_with($type, 'smallint') => 2,
                    str_starts_with($type, 'tinyint') => 1,
                    $type === 'datetime(6)' => 8,
                    $type === 'datetime' => 5,
                    default => self::fail("{$name}.{$column}: {$type} in key {$key}"),
                };
            }
            self::assertLessThanOrEqual(3072, $bytes, "{$name}: key {$key} is {$bytes} bytes");
        }
    }

    public function testExternalIdsAndResourceKeysAreUniqueAndExact(): void
    {
        $schema = new Schema();
        foreach (['projects', 'landings', 'resources', 'templates'] as $table) {
            $def = $schema->definition($table);
            self::assertSame(['external_id'], $def['unique']['external_id'], $table);
            self::assertSame('varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', $def['columns']['external_id'], $table);
        }
        $resources = $schema->definition('resources');
        self::assertSame(['project_id', 'type', 'res_key'], $resources['unique']['project_type_key']);
        self::assertTrue(Schema::isNullable($resources['columns']['res_key']));

        $this->db->charset = '';
        self::assertSame('varchar(191) DEFAULT NULL', (new Schema())->definition('projects')['columns']['external_id'], 'no charset — no collation');
    }

    public function testActivePathHashIsComputedAndUniqueOnlyAmongActiveRoutes(): void
    {
        $def = (new Schema())->definition('routes');
        $sql = $def['columns']['active_path_hash'];
        self::assertTrue(Schema::isGenerated($sql));
        self::assertSame('char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (if(active <> 0, path_hash, NULL)) STORED', $sql);
        self::assertSame('varchar(16) NOT NULL', $def['columns']['type'], 'live | working | redirect | gone | notfound: always written');
        self::assertSame(['active_path_hash'], $def['unique']['active_path_hash']);
        self::assertSame(['path_hash'], $def['keys']['path_hash']);
        self::assertArrayNotHasKey('path', $def['keys'], 'varchar(2048) is too long for an index');
    }

    /** Identifiers, hashes and paths compare byte by byte: in *_520_ci ABC = abc and e = é. */
    public function testIdentifiersHashesAndPathsUseTheBinaryCollation(): void
    {
        $binary = ['external_id', 'res_key', 'path', 'path_hash', 'active_path_hash', 'token_hash', 'key_hash', 'request_hash', 'checksum', 'hash', 'variant', 'node_id', 'from_landing', 'to_landing', 'owner', 'lock_token'];
        $seen = 0;
        foreach ((new Schema())->definitions() as $table => $def) {
            foreach ($def['columns'] as $column => $sql) {
                if (!preg_match('/^(var)?char\(/', $sql)) {
                    continue;
                }
                $want = $column === 'id' || str_ends_with($column, '_id') || in_array($column, $binary, true);
                self::assertSame($want, str_contains($sql, ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'), "{$table}.{$column}: {$sql}");
                $seen += $want ? 1 : 0;
            }
        }
        self::assertGreaterThan(40, $seen);
        self::assertSame(' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', (new Schema())->binary());
    }

    public function testLandingsHaveLiveAndWorkingRoutes(): void
    {
        $columns = (new Schema())->definition('landings')['columns'];
        self::assertArrayNotHasKey('route_id', $columns);
        self::assertSame('varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', $columns['live_route_id']);
        self::assertSame('varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', $columns['working_route_id']);
    }

    public function testMediaProjectsAndLogAuthorColumns(): void
    {
        $media = (new Schema())->definition('media_projects');
        self::assertSame(['attachment_id', 'project_id', 'created_at'], array_keys($media['columns']));
        self::assertSame('bigint unsigned NOT NULL', $media['columns']['attachment_id']);
        self::assertSame(['attachment_id', 'project_id'], $media['primary']);
        self::assertSame(['project_id' => ['project_id']], $media['keys']);

        $log = (new Schema())->definition('log')['columns'];
        self::assertSame('varchar(191) DEFAULT NULL', $log['actor_ext']);
        self::assertSame('text DEFAULT NULL', $log['note']);
    }

    public function testKeysOfTheOtherTables(): void
    {
        $schema = new Schema();
        self::assertSame(['landing_id', 'number'], $schema->definition('versions')['unique']['landing_number']);
        self::assertSame(['resource_id', 'revision'], $schema->definition('resource_revisions')['primary']);
        self::assertSame(['version_id', 'variant'], $schema->definition('render_cache')['primary']);
        self::assertSame('varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL', $schema->definition('render_cache')['columns']['variant'], 'SHA-256 fingerprint, hex');
        self::assertSame(['token_hash'], $schema->definition('preview_tokens')['unique']['token_hash']);
        $deps = $schema->definition('dependencies');
        self::assertStringContainsString('auto_increment', $deps['columns']['id']);
        self::assertSame(['from_ref' => ['from_type', 'from_id'], 'to_ref' => ['to_type', 'to_id']], $deps['keys']);
        self::assertSame(['from_landing' => ['from_landing'], 'to_landing' => ['to_landing']], $schema->definition('links')['keys']);
        $log = $schema->definition('log');
        self::assertSame('datetime(6) NOT NULL', $log['columns']['at']);
        self::assertSame(['entity_type', 'entity_id', 'at'], $log['keys']['entity']);
        self::assertSame(['at'], $log['keys']['at']);
        self::assertTrue(Schema::isNullable($log['columns']['revision_before']));
        self::assertTrue(Schema::isNullable($log['columns']['revision_after']));
    }

    public function testColumnHelpers(): void
    {
        self::assertSame('int unsigned', Schema::columnType('int unsigned NOT NULL DEFAULT 1'));
        self::assertSame('varchar(191)', Schema::columnType('varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL'));
        self::assertSame('datetime(6)', Schema::columnType('datetime(6) NOT NULL'));
        self::assertTrue(Schema::isNullable('text DEFAULT NULL'));
        self::assertFalse(Schema::isNullable('text NOT NULL'));
        self::assertFalse(Schema::isGenerated('char(64) NOT NULL'));
        self::assertSame('utf8mb4_bin', Schema::binaryCollation('varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL'));
        self::assertNull(Schema::binaryCollation('varchar(40) NOT NULL'));
        self::assertNull(Schema::binaryCollation('varchar(40) COLLATE utf8mb4_unicode_520_ci NOT NULL'));
    }

    public function testVerifyAcceptsAMatchingDatabase(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema);
        self::assertSame([], $schema->verify());
        self::assertSame(['SHOW TABLES LIKE \'wp\\\\_trl\\\\_projects\''], array_slice($this->db->queries, 0, 1), 'LIKE wildcards in the name are escaped');
        self::assertSame('SHOW FULL COLUMNS FROM `wp_trl_projects`', $this->db->queries[1], 'FULL: with Collation');
    }

    public function testVerifyChecksBinaryCollationGeneratedAndAutoIncrement(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema, [], static function (string $table, array $rows): array {
            foreach ($rows as &$r) {
                if ($table === 'projects' && $r['Field'] === 'external_id') {
                    $r['Collation'] = 'utf8mb4_unicode_520_ci';   // created without binary(): ABC = abc
                }
                if ($table === 'routes' && $r['Field'] === 'active_path_hash') {
                    $r['Extra'] = '';   // a plain column: never recomputed, UNIQUE among all routes
                }
                if ($table === 'dependencies' && $r['Field'] === 'id') {
                    $r['Extra'] = '';
                }
                if ($table === 'links' && $r['Field'] === 'id') {
                    $r['Extra'] = 'auto_increment';   // as expected
                }
                if ($table === 'projects' && $r['Field'] === 'name') {
                    $r['Collation'] = 'utf8mb4_bin';   // not declared binary: not checked
                }
            }
            return $rows;
        });
        self::assertSame([
            'wp_trl_projects.external_id: collation is utf8mb4_unicode_520_ci, expected utf8mb4_bin',
            "wp_trl_routes.active_path_hash: extra is '', expected STORED GENERATED",
            "wp_trl_dependencies.id: extra is '', expected auto_increment",
        ], $schema->verify());
    }

    public function testVerifyWithoutCharsetChecksNoCollation(): void
    {
        $this->db->charset = '';
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema, [], static function (string $table, array $rows): array {
            return array_map(static fn (array $r): array => ['Collation' => 'latin1_swedish_ci'] + $r, $rows);
        });
        self::assertSame([], $schema->verify(), 'no binary() in the definitions — nothing to compare');
    }

    public function testDefineNormalizesKeyColumnLists(): void
    {
        $schema = new Schema();
        $schema->define('t_lists', [
            'columns' => ['a' => 'int NOT NULL', 'b' => 'int NOT NULL', 'c' => 'int NOT NULL'],
            'primary' => [3 => 'a'],
            'unique' => ['bc' => [5 => 'b', 9 => 'c']],
            'keys' => ['cb' => ['x' => 'c', 'y' => 'b']],
        ]);
        $def = $schema->definition('t_lists');
        self::assertSame(['a'], $def['primary']);
        self::assertSame(['bc' => ['b', 'c']], $def['unique']);
        self::assertSame(['cb' => ['c', 'b']], $def['keys']);
        self::assertStringContainsString("UNIQUE KEY bc (b,c),\nKEY cb (c,b)\n", $schema->createStatement('t_lists'));
        FakeDatabase::install($this->db, $schema);
        self::assertSame([], $schema->verify(['t_lists']), 'lists compare strictly with SHOW INDEX');
    }

    public function testVerifyReportsDifferences(): void
    {
        $schema = new Schema();
        FakeDatabase::install(
            $this->db,
            $schema,
            ['links'],
            static function (string $table, array $rows): array {
                if ($table === 'landings') {
                    $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['Field'] !== 'live_route_id'));
                }
                if ($table === 'jobs') {
                    foreach ($rows as &$r) {
                        if ($r['Field'] === 'progress_done') {
                            $r['Type'] = 'smallint unsigned';
                        }
                        if ($r['Field'] === 'result') {
                            $r['Null'] = 'NO';
                        }
                    }
                }
                return $rows;
            },
            static function (string $table, array $rows): array {
                if ($table === 'versions') {
                    $rows = array_values(array_filter($rows, static fn (array $r): bool => !($r['Key_name'] === 'landing_number' && $r['Column_name'] === 'number')));
                }
                if ($table === 'routes') {
                    $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['Key_name'] !== 'type_active'));
                }
                return $rows;
            },
        );
        self::assertSame([
            'wp_trl_landings.live_route_id: column is missing',
            'wp_trl_versions: key landing_number is UNIQUE (landing_id), expected UNIQUE (landing_id,number)',
            'wp_trl_routes: key type_active is missing',
            'wp_trl_links: table is missing',
            'wp_trl_jobs.progress_done: type is smallint unsigned, expected int unsigned',
            'wp_trl_jobs.result: NOT NULL, expected NULL',
        ], $schema->verify());
    }

    public function testInstallRunsDbDeltaTableByTableAndChecksTheResult(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema);
        $this->db->dbDeltaResult = [
            'wp_trl_projects' => 'Created table wp_trl_projects',
            'wp_trl_jobs.lock_token' => 'Added column wp_trl_jobs.lock_token',
        ];

        self::assertSame($this->db->dbDeltaResult, $schema->install());
        self::assertSame(array_values($schema->createStatements()), $this->db->dbDeltaCalls, 'one dbDelta() call per table, each a single statement');
        self::assertCount(15, $this->db->dbDeltaCalls);
    }

    public function testInstallOfNothingDoesNothing(): void
    {
        $this->db->last_error = 'an old error of an unrelated query';
        self::assertSame([], (new Schema())->install([]));
        self::assertSame([], $this->db->dbDeltaCalls);
        self::assertSame([], $this->db->queries);
    }

    public function testInstallReportsTheErrorOfEachTableAndIgnoresAnOldOne(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema);
        // An error left by an unrelated earlier query is not taken for an install error…
        $this->db->last_error = 'an old error of an unrelated query';
        self::assertSame([], $schema->install(['projects', 'landings']));

        // …and an error of an early table is not lost behind the later, successful ones.
        $this->db->dbDeltaErrors = [
            'wp_trl_landings' => 'Specified key was too long; max key length is 3072 bytes',
            'wp_trl_log' => "Invalid default value for 'at'",
        ];
        try {
            $schema->install();
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
            self::assertStringContainsString('database error in wp_trl_landings: Specified key was too long', $e->getMessage());
            self::assertStringContainsString("database error in wp_trl_log: Invalid default value for 'at'", $e->getMessage());
            self::assertStringNotContainsString('old error', $e->getMessage());
        }
    }

    public function testModuleTableIsDefinedAndInstalledOnItsOwn(): void
    {
        $schema = new Schema();
        $schema->define('media_meta', [
            'columns' => ['attachment_id' => 'bigint unsigned NOT NULL', 'project_id' => "varchar(40){$schema->binary()} NOT NULL", 'alt' => 'text DEFAULT NULL'],
            'primary' => ['attachment_id', 'project_id'],
            'keys' => ['project_id' => ['project_id']],
        ]);
        self::assertSame('wp_trl_media_meta', $schema->table('media_meta'));
        self::assertSame('wp_trl_media_meta', $schema->tables()['media_meta']);
        self::assertSame(Schema::TABLES, array_slice(array_keys($schema->tables()), 0, 15), 'core tables first');
        self::assertArrayNotHasKey('wp_trl_media_meta', $schema->createStatements(), 'core install() does not create module tables');
        self::assertSame(
            "CREATE TABLE wp_trl_media_meta (\nattachment_id bigint unsigned NOT NULL,\nproject_id varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,\nalt text DEFAULT NULL,\nPRIMARY KEY  (attachment_id,project_id),\nKEY project_id (project_id)\n) ENGINE=InnoDB " . self::COLLATE,
            $schema->createStatement('media_meta'),
        );

        FakeDatabase::install($this->db, $schema);
        $schema->install(['media_meta']);
        self::assertSame([$schema->createStatement('media_meta')], $this->db->dbDeltaCalls);
        self::assertSame([], $schema->verify(['media_meta']));
    }

    /** @return iterable<string, array{string, array}> */
    public static function badModuleTables(): iterable
    {
        $ok = ['columns' => ['a' => 'int NOT NULL'], 'primary' => ['a']];
        yield 'core name' => ['jobs', $ok];
        yield 'bad name' => ['Media', $ok];
        yield 'no primary key' => ['t', ['columns' => ['a' => 'int NOT NULL']]];
        yield 'column dbDelta reads as a key' => ['t', ['columns' => ['key' => 'int NOT NULL'], 'primary' => ['key']]];
        yield 'upper-case type' => ['t', ['columns' => ['a' => 'INT NOT NULL'], 'primary' => ['a']]];
        yield 'two lines' => ['t', ['columns' => ['a' => "int\nNOT NULL"], 'primary' => ['a']]];
        yield 'key on an unknown column' => ['t', $ok + ['keys' => ['b' => ['b']]]];
        yield 'bad key name' => ['t', $ok + ['unique' => ['b c' => ['a']]]];
    }

    #[DataProvider('badModuleTables')]
    public function testBadModuleTablesAreRejected(string $name, array $definition): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Schema())->define($name, $definition);
    }

    public function testModuleTableCannotBeDefinedTwice(): void
    {
        $schema = new Schema();
        $schema->define('t', ['columns' => ['a' => 'int NOT NULL'], 'primary' => ['a']]);
        $this->expectException(\InvalidArgumentException::class);
        $schema->define('t', ['columns' => ['a' => 'int NOT NULL'], 'primary' => ['a']]);
    }

    public function testInstallFailsWhenTheDatabaseDoesNotMatch(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema, ['jobs']);
        try {
            $schema->install();
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
            self::assertStringContainsString('wp_trl_jobs: table is missing', $e->getMessage());
        }
    }
}
