<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Migrator;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Plugin::maybeMigrate(): миграции (действие trl_migrate) запускаются, когда сохранённая версия базы ниже
 * TRL_DB_VERSION, под блокировкой Migrator (обычный запрос ждёт Migrator::LOCK_WAIT, активация — 10 с); версия
 * перечитывается из базы после блокировки и после миграции; сбой на обычном запросе — полный текст в журнал PHP, в
 * опцию (GET / её показывает) — только код и время, повтор — не раньше чем через 300 с (сайт работает); при
 * активации ($throw) пауза не действует и ошибка пробрасывается; запись об ошибке убирается, только когда база
 * действительно дошла до нужной версии. Plugin::boot() не вызывается (он загрузил бы модули этапа 2): контейнер
 * подставляется в статическое поле; $wpdb — маленькая заглушка: GET_LOCK/RELEASE_LOCK и чтение версии из опций.
 */
#[CoversClass(Plugin::class)]
final class PluginTest extends CoreTestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    private Container $c;

    private object $wpdb;

    private int $calls = 0;

    /** @var list<array{0:int, 1:int}> */
    private array $args = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['container', 'loaded'] as $p) {
            $this->saved[$p] = self::getStatic(Plugin::class, $p);
        }
        $this->c = new Container();
        self::setStatic(Plugin::class, 'container', $this->c);
        $this->calls = 0;
        $this->args = [];
        $this->wpdb = new class {
            public string $prefix = 'wp_';
            public string $options = 'wp_options';
            public string $last_error = '';
            /** @var list<string> */
            public array $queries = [];
            /** @var list<string> */
            public array $heldElsewhere = [];
            /** @var list<\Closure> вызвать перед следующим GET_LOCK */
            public array $beforeLock = [];

            public function prepare($query, ...$args)
            {
                return (new \TrlCoreTestDb())->prepare($query, ...$args);
            }

            public function get_var($query = null)
            {
                $sql = (string) $query;
                $this->queries[] = $sql;
                if (preg_match("/^SELECT GET_LOCK\\('([^']+)', (\\d+)\\)$/", $sql, $m)) {
                    while ($fn = array_shift($this->beforeLock)) {
                        $fn();
                    }
                    return in_array($m[1], $this->heldElsewhere, true) ? '0' : '1';
                }
                if (preg_match("/^SELECT RELEASE_LOCK\\('([^']+)'\\)$/", $sql)) {
                    return '1';
                }
                if (preg_match("/^SELECT option_value FROM wp_options WHERE option_name = '([^']+)' LIMIT 1$/", $sql, $m)) {
                    $v = get_option($m[1], null);
                    return $v === null ? null : (string) $v;
                }
                throw new \LogicException('PluginTest $wpdb: unexpected SQL ' . $sql);
            }
        };
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $p => $v) {
            self::setStatic(Plugin::class, $p, $v);
        }
        parent::tearDown();
    }

    /** Миграция-слушатель trl_migrate: $fail — исключение; $reach — до какой версии доводит базу. */
    private function migration(?\Throwable $fail = null, ?int $reach = null): void
    {
        add_action(Plugin::MIGRATE_ACTION, function (int $from, int $to) use ($fail, $reach): void {
            $this->calls++;
            $this->args[] = [$from, $to];
            if ($fail !== null) {
                throw $fail;
            }
            update_option('trl_db_version', $reach ?? $to);
        }, 10, 2);
    }

    private function withMigrator(): Migrator
    {
        $m = new Migrator(new Schema('wp_trl_'));
        $this->c->instance(Migrator::class, $m);
        return $m;
    }

    /** @return list<string> */
    private function lockQueries(): array
    {
        return array_values(array_filter($this->wpdb->queries, static fn (string $q): bool => str_contains($q, '_LOCK(')));
    }

    public function testUpToDateDatabaseDoesNothing(): void
    {
        update_option('trl_db_version', TRL_DB_VERSION);
        $this->migration();
        $this->withMigrator();
        Plugin::maybeMigrate();
        self::assertSame(0, $this->calls);
        self::assertSame([], $this->wpdb->queries, 'без блокировки');
        update_option('trl_db_version', TRL_DB_VERSION + 1);
        Plugin::maybeMigrate(true);
        self::assertSame(0, $this->calls, 'база новее кода — тоже ничего');
    }

    public function testMigratesFromStoredVersionUnderLock(): void
    {
        $m = $this->withMigrator();
        $this->migration();
        Plugin::maybeMigrate();
        self::assertSame([[0, TRL_DB_VERSION]], $this->args);
        self::assertSame(TRL_DB_VERSION, get_option('trl_db_version'));
        self::assertSame([
            "SELECT GET_LOCK('" . $m->lockName() . "', " . Migrator::LOCK_WAIT . ')',
            "SELECT RELEASE_LOCK('" . $m->lockName() . "')",
        ], $this->lockQueries(), 'обычный запрос ждёт миграцию другого процесса недолго');
        self::assertFalse(get_option(Plugin::MIGRATE_ERROR_OPTION));
    }

    public function testVersionIsReadFromDatabaseAfterTheLock(): void
    {
        $this->withMigrator();
        $this->migration();
        // другой процесс закончил миграцию, пока этот ждал блокировку
        $this->wpdb->beforeLock[] = static function (): void {
            update_option('trl_db_version', TRL_DB_VERSION);
        };
        Plugin::maybeMigrate();
        self::assertSame(0, $this->calls, 'версия перечитана после блокировки — миграция не повторяется');
        self::assertCount(1, array_filter($this->wpdb->queries, static fn (string $q): bool => str_contains($q, 'RELEASE_LOCK')), 'блокировка отпущена');
    }

    public function testStartsFromVersionStoredInDatabase(): void
    {
        $this->withMigrator();
        $this->migration();
        update_option('trl_db_version', TRL_DB_VERSION - 1);
        $this->wpdb->beforeLock[] = static function (): void {
            update_option('trl_db_version', -5); // «в базе» — другое значение, чем было при первом чтении
        };
        Plugin::maybeMigrate();
        self::assertSame([[-5, TRL_DB_VERSION]], $this->args, 'шаги — от версии, прочитанной под блокировкой');
    }

    public function testLockHeldElsewhereSkipsOnOrdinaryRequestAndFailsActivation(): void
    {
        $m = $this->withMigrator();
        $this->wpdb->heldElsewhere = [$m->lockName()];
        $this->migration();
        Plugin::maybeMigrate();
        self::assertSame(0, $this->calls);
        self::assertFalse(get_option(Plugin::MIGRATE_ERROR_OPTION), 'миграция идёт в другом процессе — не ошибка');
        self::assertFalse(get_option(Plugin::MIGRATE_RETRY_OPTION));

        try {
            Plugin::maybeMigrate(true);
            self::fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Another migration holds the lock', $e->getMessage());
        }
        self::assertSame("SELECT GET_LOCK('" . $m->lockName() . "', 10)", $this->wpdb->queries[1], 'активация ждёт до 10 с');
        self::assertNotFalse(get_option(Plugin::MIGRATE_ERROR_OPTION));
        self::assertSame([], array_values(array_filter($this->wpdb->queries, static fn (string $q): bool => str_contains($q, 'RELEASE_LOCK'))), 'чужую блокировку не отпускает');
    }

    public function testFailureIsLoggedRecordedWithoutDetailsAndPaused(): void
    {
        $this->withMigrator();
        $this->migration(new \RuntimeException('dbDelta failed: Access denied for user secret@localhost'));
        $t0 = time();
        Plugin::maybeMigrate();
        self::assertSame(1, $this->calls);
        self::assertStringContainsString('[ai-agent-wp-landing-builder] migration failed: RuntimeException: dbDelta failed: Access denied for user secret@localhost', $this->errorLog(), 'полный текст — в журнал PHP');
        $err = (string) get_option(Plugin::MIGRATE_ERROR_OPTION);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC: database migration failed \(trl_internal\); details are in the PHP error log$/D', $err);
        self::assertStringNotContainsString('secret', $err, 'в опцию (GET /) — без подробностей');
        self::assertEqualsWithDelta($t0 + 300, (int) get_option(Plugin::MIGRATE_RETRY_OPTION), 5);
        self::assertCount(1, array_filter($this->wpdb->queries, static fn (string $q): bool => str_contains($q, 'RELEASE_LOCK')), 'блокировка отпущена и при сбое');

        $this->wpdb->queries = [];
        Plugin::maybeMigrate();
        self::assertSame(1, $this->calls, 'в паузе — без повтора');
        self::assertSame([], $this->wpdb->queries, 'и без блокировки');
    }

    public function testTrlExceptionCodeIsRecorded(): void
    {
        $this->migration(new TrlException('trl_busy', 'Lock wait timeout on wp_trl_routes'));
        Plugin::maybeMigrate();
        $err = (string) get_option(Plugin::MIGRATE_ERROR_OPTION);
        self::assertStringContainsString('database migration failed (trl_busy)', $err);
        self::assertStringNotContainsString('wp_trl_routes', $err);
    }

    public function testRetryAfterPauseAndActivationIgnoresPause(): void
    {
        update_option(Plugin::MIGRATE_RETRY_OPTION, time() + 100);
        $this->migration(new \DomainException('still broken'));
        Plugin::maybeMigrate();
        self::assertSame(0, $this->calls, 'пауза ещё идёт');

        try {
            Plugin::maybeMigrate(true);
            self::fail('DomainException expected');
        } catch (\DomainException $e) {
            self::assertSame('still broken', $e->getMessage(), 'при активации — та же ошибка наружу');
        }
        self::assertSame(1, $this->calls, 'активация пробует сразу');
        self::assertNotFalse(get_option(Plugin::MIGRATE_ERROR_OPTION));

        update_option(Plugin::MIGRATE_RETRY_OPTION, time() - 1);
        Plugin::maybeMigrate();
        self::assertSame(2, $this->calls, 'пауза прошла — повтор');
    }

    public function testSuccessAfterFailureClearsTheRecord(): void
    {
        $this->withMigrator();
        update_option(Plugin::MIGRATE_ERROR_OPTION, '2026-12-19 10:00:00 UTC: database migration failed (trl_internal); details are in the PHP error log');
        update_option(Plugin::MIGRATE_RETRY_OPTION, time() - 1);
        $this->migration();
        Plugin::maybeMigrate();
        self::assertSame(1, $this->calls);
        self::assertFalse(get_option(Plugin::MIGRATE_ERROR_OPTION));
        self::assertFalse(get_option(Plugin::MIGRATE_RETRY_OPTION));
    }

    public function testRecordStaysWhenMigrationDidNotReachTheVersion(): void
    {
        $this->withMigrator();
        update_option(Plugin::MIGRATE_ERROR_OPTION, 'old failure');
        update_option(Plugin::MIGRATE_RETRY_OPTION, time() - 1);
        $this->migration(null, TRL_DB_VERSION - 1);
        Plugin::maybeMigrate();
        self::assertSame(1, $this->calls);
        self::assertSame('old failure', get_option(Plugin::MIGRATE_ERROR_OPTION), 'версия не достигнута — запись об ошибке остаётся');
    }

    public function testWithoutMigratorServiceRunsWithoutLock(): void
    {
        $this->migration();
        Plugin::maybeMigrate();
        self::assertSame(1, $this->calls);
        self::assertSame([], $this->wpdb->queries);
        self::assertSame(TRL_DB_VERSION, get_option('trl_db_version'));
    }
}
