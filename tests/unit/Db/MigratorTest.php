<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\DbModule;
use AsiaDevTeam\LandingBuilder\Db\MigrationInterface;
use AsiaDevTeam\LandingBuilder\Db\migrations\Migration001;
use AsiaDevTeam\LandingBuilder\Db\Migrator;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Tests\Db\Fixture\FakeDatabase;

/**
 * Core and module migrations: order, version after each step, the lock (with a wait), the journal,
 * the core-first rule and the retry pause of modules, DbModule hooks.
 */
#[CoversClass(Migrator::class)]
#[CoversClass(Migration001::class)]
#[CoversClass(DbModule::class)]
final class MigratorTest extends TestCase
{
    private \TrlTestWpdb $db;

    private string $log;

    private string $oldLog;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        trl_tests_reset_wp_state();
        $this->db = trl_tests_wpdb();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'trl-log');
        $this->oldLog = (string) ini_set('error_log', $this->log);
        $this->ran = [];
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->oldLog);
        @unlink($this->log);
    }

    /**
     * The lock is free (taken with the 5-second wait); the stored version is the value of the stub
     * option (as if read from the table), unless $stored overrides it (the database differs from the cache).
     *
     * @param array<string, int> $stored option => value in the "database"
     */
    private function freeLock(array $stored = []): void
    {
        $this->db->on('/^SELECT GET_LOCK\(\'trl_migrate_[0-9a-f]{16}\', 5\)$/', '1');
        $this->db->on("/^SELECT option_value FROM wp_options WHERE option_name = '([a-z_]+)' LIMIT 1$/", static fn (string $sql, array $m): mixed => $stored[$m[1]] ?? get_option($m[1], null));
    }

    /** Core tables at TRL_DB_VERSION: module migrations may run. */
    private function coreMigrated(): void
    {
        update_option('trl_db_version', TRL_DB_VERSION);
    }

    private function log(): string
    {
        return (string) file_get_contents($this->log);
    }

    private function step(string $name, bool $fail = false): MigrationInterface
    {
        $ran = &$this->ran;
        return new class ($name, $fail, $ran) implements MigrationInterface {
            /** @param list<string> $ran */
            public function __construct(private string $name, private bool $fail, private array &$ran)
            {
            }

            public function description(): string
            {
                return "step {$this->name}";
            }

            public function up(Schema $schema): void
            {
                $this->ran[] = $this->name;
                if ($this->fail) {
                    throw new \RuntimeException("boom in {$this->name}");
                }
            }
        };
    }

    public function testMigration001InstallsTheCoreTablesAndRecordsTheVersion(): void
    {
        $schema = new Schema();
        FakeDatabase::install($this->db, $schema);
        $this->freeLock();

        self::assertTrue((new Migrator($schema))->migrate(0, 1));

        self::assertSame(1, get_option('trl_db_version'));
        self::assertCount(15, $this->db->dbDeltaCalls, 'one dbDelta() per table');
        $journal = $this->db->queriesMatching('/^INSERT INTO `wp_trl_log`/');
        self::assertCount(1, $journal);
        self::assertMatchesRegularExpression("/VALUES \\('log_[0-9a-z]{26}', '\\d{4}-\\d\\d-\\d\\d \\d\\d:\\d\\d:\\d\\d\\.\\d{6}', 0, '', 'db\\.migrate', 'db', 'core', 0, 1, 'DB migration core 001: Create the tables/", $journal[0]);
        self::assertSame("SELECT RELEASE_LOCK('" . (new Migrator($schema))->lockName() . "')", end($this->db->queries));
    }

    public function testStepsRunInOrderAndTheVersionIsSavedAfterEach(): void
    {
        $this->freeLock();
        $m = new Migrator(new Schema(), [1 => $this->step('a'), 2 => $this->step('b'), 3 => $this->step('c', true), 4 => $this->step('d')]);
        try {
            $m->migrate(0, 4);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
            self::assertSame('DB migration core 003 (step c) failed: boom in c', $e->getMessage());
        }
        self::assertSame(['a', 'b', 'c'], $this->ran);
        self::assertSame(2, get_option('trl_db_version'), 'the last good step');
        self::assertStringContainsString('DB migration core 003 (step c) failed: boom in c', (string) file_get_contents($this->log));
        self::assertStringStartsWith('SELECT RELEASE_LOCK(', (string) end($this->db->queries), 'lock released after a failure');

        $this->ran = [];
        $m2 = new Migrator(new Schema(), [1 => $this->step('a'), 2 => $this->step('b'), 3 => $this->step('c'), 4 => $this->step('d')]);
        self::assertTrue($m2->migrate(2, 4));
        self::assertSame(['c', 'd'], $this->ran, 'the next run starts from the failed step');
        self::assertSame(4, get_option('trl_db_version'));
    }

    public function testStartsFromTheVersionStoredInTheDatabase(): void
    {
        $this->freeLock();
        update_option('trl_db_version', 2);   // another process finished while this one waited
        (new Migrator(new Schema(), [1 => $this->step('a'), 2 => $this->step('b'), 3 => $this->step('c')]))->migrate(0, 3);
        self::assertSame(['c'], $this->ran);
    }

    public function testStartsRightAfterTheStoredVersionEvenIfTheCachedFromIsHigher(): void
    {
        // $from comes from the options cache; the database says 1: steps 2 and 3 must not be skipped.
        $this->freeLock(['trl_db_version' => 1]);
        $m = new Migrator(new Schema(), [1 => $this->step('a'), 2 => $this->step('b'), 3 => $this->step('c'), 4 => $this->step('d')]);
        self::assertTrue($m->migrate(3, 4));
        self::assertSame(['b', 'c', 'd'], $this->ran);
        $journal = $this->db->queriesMatching('/^INSERT INTO `wp_trl_log`/');
        self::assertStringContainsString("'db', 'core', 1, 2, 'DB migration core 002", $journal[0]);
        self::assertStringContainsString("'db', 'core', 3, 4, 'DB migration core 004", $journal[2]);
    }

    public function testMigrateWaitsForTheLock(): void
    {
        $this->freeLock();
        (new Migrator(new Schema(), [1 => $this->step('a')]))->migrate(0, 1);
        self::assertMatchesRegularExpression("/^SELECT GET_LOCK\('trl_migrate_[0-9a-f]{16}', 5\)$/", $this->db->queries[0]);
    }

    public function testJournalHasTheCurrentUserAndLogin(): void
    {
        $this->freeLock();
        trl_tests_set_user(new \WP_User(5, 'mike'));
        (new Migrator(new Schema(), [1 => $this->step('a')]))->migrate(0, 1);
        $journal = $this->db->queriesMatching('/^INSERT INTO `wp_trl_log`/');
        self::assertStringContainsString(", 5, 'mike', 'db.migrate', 'db', 'core', 0, 1, ", $journal[0]);
    }

    public function testBusyLockSkipsWithoutDoingAnything(): void
    {
        $this->db->on('/^SELECT GET_LOCK/', '0');
        self::assertFalse((new Migrator(new Schema(), [1 => $this->step('a')]))->migrate(0, 1));
        self::assertSame([], $this->ran);
        self::assertFalse(get_option('trl_db_version'));
        self::assertCount(1, $this->db->queries, 'only GET_LOCK, no RELEASE_LOCK of a lock not taken');
        self::assertStringContainsString('another process holds the migration lock', (string) file_get_contents($this->log));
    }

    public function testMissingStepFails(): void
    {
        $this->freeLock();
        $this->expectException(TrlException::class);
        $this->expectExceptionMessage('DB migration core 002 is missing.');
        (new Migrator(new Schema(), [1 => $this->step('a')]))->migrate(0, 2);
    }

    public function testNothingToDo(): void
    {
        self::assertTrue((new Migrator(new Schema()))->migrate(1, 1));
        self::assertSame([], $this->db->queries);
    }

    public function testLockApi(): void
    {
        $m = new Migrator(new Schema());
        self::assertMatchesRegularExpression('/^trl_migrate_[0-9a-f]{16}$/', $m->lockName());
        self::assertNotSame($m->lockName(), (new Migrator(new Schema('other_trl_')))->lockName(), 'per database and prefix');
        $this->db->on('/^SELECT GET_LOCK\(\'trl_migrate_[0-9a-f]{16}\', 5\)$/', '1');
        self::assertTrue($m->lock(5));
        self::assertFalse($m->lock(), 'no rule for wait 0: NULL from the stub');
        $m->unlock();
        self::assertSame("SELECT RELEASE_LOCK('{$m->lockName()}')", end($this->db->queries));
    }

    public function testModuleMigrationsHaveTheirOwnVersions(): void
    {
        $this->freeLock();
        $this->coreMigrated();
        $schema = new Schema();
        $m = new Migrator($schema);
        $ran = &$this->ran;
        $m->register('media', 2, static function (Schema $s) use (&$ran): void {
            $ran[] = 'media2';
        });
        $m->register('media', 1, static function (Schema $s) use (&$ran): void {
            $ran[] = 'media1';
        }, 'Media meta table');
        $m->register('seo', 1, static function (Schema $s) use (&$ran): void {
            $ran[] = 'seo1';
        });
        update_option('trl_db_version_seo', 1);

        self::assertSame(['media' => 2], $m->pendingModules());
        $this->db->queries = [];
        self::assertTrue($m->migrateModules());
        self::assertMatchesRegularExpression("/^SELECT GET_LOCK\('trl_migrate_[0-9a-f]{16}', 5\)$/", $this->db->queries[0], 'waits for the lock');
        self::assertSame("SELECT option_value FROM wp_options WHERE option_name = 'trl_db_version' LIMIT 1", $this->db->queries[1], 'core version re-read from the database after the lock');
        self::assertSame(['media1', 'media2'], $this->ran, 'ascending, whatever the registration order');
        self::assertSame(2, get_option('trl_db_version_media'));
        self::assertSame([], $m->pendingModules());
        $journal = $this->db->queriesMatching('/^INSERT INTO `wp_trl_log`/');
        self::assertStringContainsString("'db', 'media', 0, 1, 'DB migration media 001: Media meta table'", $journal[0]);
        self::assertStringContainsString("'db', 'media', 1, 2, 'DB migration media 002: media v2'", $journal[1]);

        $this->db->queries = [];
        self::assertTrue($m->migrateModules());
        self::assertSame([], $this->db->queries, 'nothing pending: no queries at all');
    }

    public function testJournalOfAModuleWithAGapInVersions(): void
    {
        $this->freeLock();
        $this->coreMigrated();
        $m = new Migrator(new Schema());
        foreach ([1, 3, 7] as $v) {
            $m->register('seo', $v, static fn () => null);
        }
        update_option('trl_db_version_seo', 1);
        self::assertTrue($m->migrateModules());
        $journal = $this->db->queriesMatching('/^INSERT INTO `wp_trl_log`/');
        self::assertCount(2, $journal);
        self::assertStringContainsString("'db', 'seo', 1, 3, ", $journal[0], 'revision_before — the real previous version');
        self::assertStringContainsString("'db', 'seo', 3, 7, ", $journal[1]);
    }

    public function testModulesWaitForTheCoreMigration(): void
    {
        $this->freeLock();
        $m = new Migrator(new Schema());
        $ran = &$this->ran;
        $m->register('media', 1, static function () use (&$ran): void {
            $ran[] = 'media1';
        });

        // The options cache says the core is behind: nothing at all, not even the lock.
        update_option('trl_db_version', TRL_DB_VERSION - 1);
        self::assertFalse($m->migrateModules());
        self::assertSame([], $this->ran);
        self::assertSame([], $this->db->queries);
        self::assertSame('', $this->log(), 'Plugin logs the failed core migration; no noise on every request');
        try {
            $m->migrateModules(true);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('trl_internal', $e->errorCode);
            self::assertStringContainsString('wait for the core DB migration to version ' . TRL_DB_VERSION, $e->getMessage());
        }

        // The cache says it is done, the database (read after the lock) says it is not.
        $this->coreMigrated();
        $this->db->clearRules();
        $this->freeLock(['trl_db_version' => TRL_DB_VERSION - 1]);
        $this->db->queries = [];
        self::assertFalse($m->migrateModules());
        self::assertSame([], $this->ran);
        self::assertStringStartsWith('SELECT RELEASE_LOCK(', (string) end($this->db->queries), 'lock released');
        self::assertFalse(get_option('trl_db_version_media'));

        $this->db->clearRules();
        $this->freeLock();
        self::assertTrue($m->migrateModules());
        self::assertSame(['media1'], $this->ran);
    }

    public function testBusyLockForModules(): void
    {
        $this->coreMigrated();
        $this->db->on('/^SELECT GET_LOCK/', '0');
        $m = new Migrator(new Schema());
        $m->register('media', 1, static fn () => null);
        self::assertFalse($m->migrateModules());
        self::assertStringContainsString('module DB migrations skipped: another process holds the migration lock', $this->log());
        self::assertSame([], $this->db->queriesMatching('/RELEASE_LOCK/'), 'no RELEASE_LOCK of a lock not taken');
        $this->expectException(TrlException::class);
        $this->expectExceptionMessage('another process holds the migration lock');
        $m->migrateModules(true);
    }

    public function testOrdinaryRequestsOfTheSiteDoNotWaitForTheLock(): void
    {
        $this->coreMigrated();
        $m = new Migrator(new Schema());
        $m->register('media', 1, static fn () => null);
        try {
            $_SERVER['REQUEST_URI'] = '/some-page/?x=1';
            self::assertSame(0, Migrator::requestWait());
            $this->db->on("/^SELECT GET_LOCK\\('trl_migrate_[0-9a-f]{16}', 0\\)$/", '0');
            self::assertFalse($m->migrateModules());
            self::assertCount(1, $this->db->queries, 'one try without waiting');
            self::assertNotFalse(get_transient(Migrator::BUSY_TRANSIENT), 'a short pause after a busy lock');
            $this->db->queries = [];
            self::assertFalse($m->migrateModules());
            self::assertSame([], $this->db->queries, 'paused: not even a try');

            $_SERVER['REQUEST_URI'] = '/wp-json/ai-landing/v1/landings';
            self::assertSame(Migrator::LOCK_WAIT, Migrator::requestWait(), 'requests of the module wait');
            $_SERVER['REQUEST_URI'] = '/?rest_route=/ai-landing/v1/landings';
            $_GET['rest_route'] = '/ai-landing/v1/landings';
            self::assertSame(Migrator::LOCK_WAIT, Migrator::requestWait());
            $this->db->clearRules();
            $this->freeLock();
            self::assertTrue($m->migrateModules(), 'the pause is only for requests that do not wait');
        } finally {
            unset($_SERVER['REQUEST_URI'], $_GET['rest_route']);
        }
        self::assertSame(Migrator::LOCK_WAIT, Migrator::requestWait(), 'outside HTTP (CLI)');
    }

    public function testFailedModuleWaitsForItsRetryTime(): void
    {
        $this->freeLock();
        $this->coreMigrated();
        $m = new Migrator(new Schema());
        $fail = true;
        $calls = 0;
        $m->register('media', 1, static function () use (&$fail, &$calls): void {
            $calls++;
            if ($fail) {
                throw new \RuntimeException('disk full');
            }
        });

        $before = time();
        self::assertFalse($m->migrateModules(), 'no exception on an ordinary request');
        self::assertSame(1, $calls);
        $retryAt = get_option('trl_migrate_retry_at_media');
        self::assertIsInt($retryAt);
        self::assertGreaterThanOrEqual($before + Migrator::RETRY_SECONDS, $retryAt);
        self::assertLessThanOrEqual(time() + Migrator::RETRY_SECONDS, $retryAt);
        self::assertSame('trl_migrate_retry_at_media', Migrator::retryOptionName('media'));

        // Before the retry time: not tried, no lock, no queries.
        $this->db->queries = [];
        self::assertFalse($m->migrateModules());
        self::assertSame(1, $calls);
        self::assertSame([], $this->db->queries);

        // Activation ignores the pause and throws the failure.
        try {
            $m->migrateModules(true);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('DB migration media 001 (media v1) failed: disk full', $e->getMessage());
        }
        self::assertSame(2, $calls);

        // Another module runs while this one waits: false — something is still pending.
        $m->register('seo', 1, static fn () => null);
        self::assertFalse($m->migrateModules());
        self::assertSame(1, get_option('trl_db_version_seo'));
        self::assertSame(2, $calls, 'media still waits');

        // After the retry time: tried again; success removes the pause.
        update_option('trl_migrate_retry_at_media', time() - 1);
        $fail = false;
        self::assertTrue($m->migrateModules());
        self::assertSame(3, $calls);
        self::assertSame(1, get_option('trl_db_version_media'));
        self::assertFalse(get_option('trl_migrate_retry_at_media'));
    }

    public function testFailedModuleDoesNotStopTheOthers(): void
    {
        $this->freeLock();
        $this->coreMigrated();
        $m = new Migrator(new Schema());
        $ran = &$this->ran;
        $m->register('aaa', 1, static function () use (&$ran): void {
            $ran[] = 'aaa';
            throw new \RuntimeException('no space');
        });
        $m->register('bbb', 1, static function () use (&$ran): void {
            $ran[] = 'bbb';
        });
        try {
            $m->migrateModules(true);
            self::fail('no exception');
        } catch (TrlException $e) {
            self::assertSame('DB migration aaa 001 (aaa v1) failed: no space', $e->getMessage());
        }
        self::assertSame(['aaa', 'bbb'], $this->ran);
        self::assertFalse(get_option('trl_db_version_aaa'));
        self::assertSame(1, get_option('trl_db_version_bbb'));
        self::assertIsInt(get_option('trl_migrate_retry_at_aaa'));
        self::assertFalse(get_option('trl_migrate_retry_at_bbb'));
    }

    public function testModuleTableThroughDefineAndInstall(): void
    {
        $schema = new Schema();
        $schema->define('media_meta', ['columns' => ['attachment_id' => 'bigint unsigned NOT NULL'], 'primary' => ['attachment_id']]);
        FakeDatabase::install($this->db, $schema);
        $this->freeLock();
        $this->coreMigrated();
        $m = new Migrator($schema);
        $m->register('media', 1, static fn (Schema $s) => $s->install(['media_meta']));
        $m->migrateModules();
        self::assertSame([$schema->createStatement('media_meta')], $this->db->dbDeltaCalls);
    }

    public function testBadModuleRegistrations(): void
    {
        $m = new Migrator(new Schema());
        $m->register('media', 1, static fn () => null);
        foreach ([['core', 1], ['Media', 1], ['media', 0], ['media', 1]] as [$module, $version]) {
            try {
                $m->register($module, $version, static fn () => null);
                self::fail("no exception for {$module} {$version}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('trl_db_version', Migrator::optionName());
        self::assertSame('trl_db_version_media', Migrator::optionName('media'));
    }

    public function testDbModuleRegistersServicesAndHooks(): void
    {
        $c = new Container();
        $module = new DbModule();
        self::assertSame('db', $module->id());
        $module->register($c);
        self::assertInstanceOf(Schema::class, $c->get(Schema::class));
        self::assertInstanceOf(Migrator::class, $c->get(Migrator::class));
        $module->boot($c);
        self::assertTrue(has_action(Plugin::MIGRATE_ACTION));
        self::assertTrue(has_action('init'));

        // Core migration through the action, as Plugin::maybeMigrate() fires it.
        FakeDatabase::install($this->db, $c->get(Schema::class));
        $this->freeLock();
        do_action(Plugin::MIGRATE_ACTION, 0, 1);
        self::assertSame(1, get_option('trl_db_version'));

        // A failing module migration on init does not escape (the site stays up); it is logged.
        $c->get(Migrator::class)->register('media', 1, static function (): void {
            throw new \RuntimeException('disk full');
        });
        do_action('init');
        self::assertFalse(get_option('trl_db_version_media'));
        self::assertStringContainsString('DB migration media 001 (media v1) failed: disk full', $this->log());
    }

    public function testDbModuleLogsAnUnexpectedErrorWithItsOrigin(): void
    {
        $c = new Container();
        $module = new DbModule();
        $module->register($c);
        $module->boot($c);
        $this->coreMigrated();
        $c->get(Migrator::class)->register('media', 1, static fn () => null);
        $this->db->on('/^SELECT GET_LOCK/', static function (): never {
            throw new \LogicException('connection object is gone');
        });

        do_action('init');   // does not escape

        self::assertMatchesRegularExpression(
            '~\[ai-agent-wp-landing-builder\] module DB migrations: LogicException: connection object is gone in \S+MigratorTest\.php:\d+~',
            $this->log(),
        );
    }
}
