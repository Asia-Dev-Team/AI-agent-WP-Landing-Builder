<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db;

use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Step-by-step database migrations.
 *
 * Core: steps migrations\MigrationNNN (MigrationInterface), version in the option trl_db_version,
 * run through Plugin::MIGRATE_ACTION when it is below TRL_DB_VERSION (migrate()).
 *
 * Modules: their own tables and steps, version per module in trl_db_version_<module>:
 *
 *   // in ModuleInterface::register()
 *   $schema = $c->get(Schema::class);
 *   $schema->define('media_meta', ['columns' => [...], 'primary' => [...], 'keys' => [...]]);
 *   $c->get(Migrator::class)->register('media', 1, static fn (Schema $s) => $s->install(['media_meta']), 'Media meta table');
 *
 * DbModule runs pending module steps on `init` (priority 6, after the core migration at 5) —
 * migrateModules(); Plugin::activate() runs them with $throw = true. The fast path is one autoloaded
 * option per module, no queries. Module steps run only when the core is at TRL_DB_VERSION (they may
 * rely on core tables, trl_log at least); a failed module is retried not before
 * trl_migrate_retry_at_<module> (RETRY_SECONDS later), activation ignores that pause.
 *
 * - Steps run in ascending order; the version option is updated after every successful step: a
 *   failure leaves the last good version, and the next run starts from the failed step (steps are
 *   idempotent).
 * - One process at a time: lock() = MySQL GET_LOCK, per database and table prefix (the MySQL server
 *   is shared by several sites, a plain name would let them block each other). migrate() and
 *   migrateModules() wait for it up to LOCK_WAIT seconds in the module's REST requests, WP-CLI, cron
 *   and activation (requestWait()); ordinary requests of the site only try (0 s) and after a busy lock
 *   skip the try for BUSY_PAUSE seconds. The same connection
 *   may take it again (MySQL counts it), so a caller may hold lock() around migrate(). After the lock
 *   the stored versions are re-read from the database, not from the options cache, and the steps
 *   start right after them.
 * - Every applied step goes to trl_log (action db.migrate, entity db/<module>, revision_before — the
 *   version it started from, actor — the current user and login); errors go to the PHP error log and
 *   come out as TrlException trl_internal.
 */
final class Migrator
{
	public const OPTION = 'trl_db_version';

	public const CORE = 'core';

	/** Prefix of the options with the time (Unix) before which a failed module is not retried. */
	public const RETRY_OPTION = 'trl_migrate_retry_at_';

	/** Pause after a failed module step, seconds. */
	public const RETRY_SECONDS = 300;

	/** How long migrate() and migrateModules() wait for the migration lock, seconds. */
	public const LOCK_WAIT = 5;

	/** Ordinary request of the site found the lock busy: no new try for this many seconds (transient BUSY_TRANSIENT). */
	public const BUSY_PAUSE = 45;

	public const BUSY_TRANSIENT = 'trl_migrate_busy';

	private const MODULE_RE = '/^[a-z][a-z0-9_]{0,31}$/D';

	/** @var array<string, array<int, array{up: callable(Schema): void, description: string}>> */
	private array $modules = [];

	/**
	 * @param array<int, MigrationInterface>|null $migrations core steps by version (tests);
	 *                                                         null — classes migrations\MigrationNNN
	 */
	public function __construct(
		private readonly Schema $schema,
		private readonly ?array $migrations = null,
	) {
	}

	/** Option with the stored version: trl_db_version (core), trl_db_version_<module>. */
	public static function optionName(string $module = self::CORE): string
	{
		return $module === self::CORE ? self::OPTION : self::OPTION . '_' . $module;
	}

	/** Option with the retry time of a failed module: trl_migrate_retry_at_<module>. */
	public static function retryOptionName(string $module): string
	{
		return self::RETRY_OPTION . $module;
	}

	/** Version of the core tables the code needs (TRL_DB_VERSION). */
	public static function coreVersion(): int
	{
		return defined('TRL_DB_VERSION') ? (int) constant('TRL_DB_VERSION') : 0;
	}

	/** Name of the migration lock: per database and table prefix, at most 64 characters (MySQL limit). */
	public function lockName(): string
	{
		$db = defined('DB_NAME') ? (string) constant('DB_NAME') : '';
		return 'trl_migrate_' . substr(md5($db . '|' . $this->schema->prefix()), 0, 16);
	}

	/**
	 * Seconds this request may wait for the migration lock: LOCK_WAIT in REST requests of the module, WP-CLI,
	 * cron and outside HTTP; 0 on ordinary requests of the site — a long migration in another process must
	 * not hold every uncached page view.
	 */
	public static function requestWait(): int
	{
		if (!isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI']) || (defined('WP_CLI') && constant('WP_CLI')) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
			return self::LOCK_WAIT;
		}
		// the module's namespace (Api\Controller::NS); the agent door calls these routes directly
		$uri = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
		$prefix = '/' . trim((string) (function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json'), '/') . '/ai-landing/';
		$route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
		return str_contains($uri, $prefix) || str_starts_with($route, '/ai-landing/') ? self::LOCK_WAIT : 0;
	}

	/** Without waiting ($wait 0) and the lock was busy less than BUSY_PAUSE seconds ago: do not try now. */
	public static function paused(int $wait): bool
	{
		return $wait === 0 && get_transient(self::BUSY_TRANSIENT) !== false;
	}

	/** The lock was busy for a request that does not wait: the next ones skip the try for BUSY_PAUSE seconds. */
	public static function busy(int $wait): void
	{
		if ($wait === 0) {
			set_transient(self::BUSY_TRANSIENT, 1, self::BUSY_PAUSE);
		}
	}

	/**
	 * Take the migration lock (GET_LOCK). Re-entrant within one connection; every lock() needs an unlock().
	 *
	 * @param int $wait seconds to wait for another process; 0 — do not wait
	 */
	public function lock(int $wait = 0): bool
	{
		global $wpdb;
		return (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->lockName(), $wait)) === '1';
	}

	/** Release the migration lock (RELEASE_LOCK). */
	public function unlock(): void
	{
		global $wpdb;
		$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName()));
	}

	/**
	 * Take the core tables to version $to. $from (from the options cache) only decides whether to start;
	 * the steps start right after the version stored in the database, read after the lock.
	 *
	 * @return bool true — the database is at $to; false — another process held the migration lock for
	 *              LOCK_WAIT seconds (nothing was done here)
	 * @throws TrlException trl_internal: a step failed or is missing (also written to the PHP error log)
	 */
	public function migrate(int $from, int $to): bool
	{
		if ($to <= $from) {
			return true;
		}
		if (!$this->lock(self::LOCK_WAIT)) {
			error_log("[ai-agent-wp-landing-builder] DB migration {$from} -> {$to} skipped: another process holds the migration lock.");
			return false;
		}
		try {
			$stored = $this->storedVersion();
			$this->apply(self::CORE, $stored, $stored < $to ? range($stored + 1, $to) : [], fn (int $v): array => $this->coreStep($v));
		} finally {
			$this->unlock();
		}
		return true;
	}

	/**
	 * Register a step of a module's migrations (in ModuleInterface::register()).
	 *
	 * @param string                 $module      [a-z][a-z0-9_]{0,31}, not "core"; version option trl_db_version_<module>
	 * @param int                    $version     1, 2, …; steps run in ascending order
	 * @param callable(Schema): void $up          idempotent; throws on failure
	 */
	public function register(string $module, int $version, callable $up, string $description = ''): void
	{
		if (preg_match(self::MODULE_RE, $module) !== 1 || $module === self::CORE) {
			throw new \InvalidArgumentException("Invalid module name for migrations: {$module}");
		}
		if ($version < 1 || isset($this->modules[$module][$version])) {
			throw new \InvalidArgumentException("Invalid or repeated migration version {$module} {$version}");
		}
		$this->modules[$module][$version] = ['up' => $up, 'description' => $description !== '' ? $description : "{$module} v{$version}"];
		ksort($this->modules[$module]);
	}

	/**
	 * Modules with steps not applied yet, by the options cache (no queries), retry pause or not.
	 *
	 * @return array<string, int> module => latest registered version
	 */
	public function pendingModules(): array
	{
		$out = [];
		foreach ($this->modules as $module => $steps) {
			$target = (int) array_key_last($steps);
			if ((int) get_option(self::optionName($module), 0) < $target) {
				$out[$module] = $target;
			}
		}
		return $out;
	}

	/**
	 * Apply pending steps of all modules. A failed module does not stop the others.
	 *
	 * Runs only when the core is at TRL_DB_VERSION (trl_db_version: the options cache first, the
	 * database after the lock). Takes the lock waiting up to LOCK_WAIT seconds, then re-reads each
	 * module's version from the database. A module whose step failed gets
	 * trl_migrate_retry_at_<module> = now + RETRY_SECONDS and is skipped until then (unless $throw);
	 * success removes that option.
	 *
	 * @param bool $throw true (Plugin::activate()): ignore the retry pause; a failed step, a busy lock
	 *                    or a core behind TRL_DB_VERSION throw instead of returning false
	 * @return bool true — nothing pending is left; false — something is: the core is behind, the lock
	 *              was busy, a module waits for its retry time or a step failed (in the PHP error log)
	 * @throws TrlException trl_internal, only with $throw: the first failed step, a busy lock, a core
	 *                      behind TRL_DB_VERSION
	 */
	public function migrateModules(bool $throw = false): bool
	{
		$all = $this->pendingModules();
		if ($all === []) {
			return true;
		}
		$pending = $all;
		if (!$throw) {
			$now = time();
			$pending = array_filter($all, static fn (string $module): bool => (int) get_option(self::retryOptionName($module), 0) <= $now, ARRAY_FILTER_USE_KEY);
			if ($pending === []) {
				return false;   // all of them wait for their retry time
			}
		}
		$core = self::coreVersion();
		if ((int) get_option(self::OPTION, 0) < $core) {
			// The core migration has not finished (Plugin logs its failures): module steps would run on
			// a database without the core tables.
			return $this->notRun("module DB migrations wait for the core DB migration to version {$core}.", $throw, $throw);
		}
		$wait = $throw ? self::LOCK_WAIT : self::requestWait();
		if (!$throw && self::paused($wait)) {
			return false;
		}
		if (!$this->lock($wait)) {
			self::busy($wait);
			return $this->notRun('module DB migrations skipped: another process holds the migration lock.', $throw);
		}
		$failure = null;
		$coreBehind = false;
		try {
			if ($this->storedVersion() < $core) {
				$coreBehind = true;
			} else {
				foreach (array_keys($pending) as $module) {
					$stored = $this->storedVersion($module);
					$versions = array_values(array_filter(array_keys($this->modules[$module]), static fn (int $v): bool => $v > $stored));
					try {
						$this->apply($module, $stored, $versions, fn (int $v): array => [$this->modules[$module][$v]['description'], $this->modules[$module][$v]['up']]);
					} catch (TrlException $e) {
						update_option(self::retryOptionName($module), time() + self::RETRY_SECONDS, true);
						$failure ??= $e;
						continue;
					}
					if (get_option(self::retryOptionName($module), false) !== false) {
						delete_option(self::retryOptionName($module));
					}
				}
			}
		} finally {
			$this->unlock();
		}
		if ($coreBehind) {
			return $this->notRun("module DB migrations wait for the core DB migration to version {$core}.", $throw);
		}
		if ($failure !== null) {
			if ($throw) {
				throw $failure;
			}
			return false;
		}
		return count($pending) === count($all);   // false: some modules still wait for their retry time
	}

	/**
	 * Module migrations did not run: false, or with $throw — TrlException trl_internal.
	 *
	 * @throws TrlException
	 */
	private function notRun(string $message, bool $throw, bool $log = true): bool
	{
		if ($log) {
			error_log('[ai-agent-wp-landing-builder] ' . $message);
		}
		if ($throw) {
			throw new TrlException('trl_internal', ucfirst($message));
		}
		return false;
	}

	/** Version stored in the database right now (not from the options cache). */
	public function storedVersion(string $module = self::CORE): int
	{
		global $wpdb;
		return (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::optionName($module)));
	}

	/**
	 * @param int                                                      $stored   version in the database before the steps
	 * @param list<int>                                                $versions ascending, all above $stored
	 * @param callable(int): array{0: string, 1: callable(Schema): void} $step     version => [description, up]
	 */
	private function apply(string $module, int $stored, array $versions, callable $step): void
	{
		$previous = $stored;
		foreach ($versions as $version) {
			[$description, $up] = $step($version);
			try {
				$up($this->schema);
			} catch (\Throwable $e) {
				$message = sprintf('DB migration %s %03d (%s) failed: %s', $module, $version, $description, $e->getMessage());
				error_log('[ai-agent-wp-landing-builder] ' . $message);
				throw new TrlException('trl_internal', $message);
			}
			update_option(self::optionName($module), $version, true);
			$this->journal($module, $previous, $version, $description);
			$previous = $version;
		}
	}

	/** @return array{0: string, 1: callable(Schema): void} */
	private function coreStep(int $version): array
	{
		if ($this->migrations !== null) {
			$step = $this->migrations[$version] ?? null;
		} else {
			$class = __NAMESPACE__ . '\\migrations\\Migration' . sprintf('%03d', $version);
			$step = class_exists($class) ? new $class() : null;
		}
		if (!$step instanceof MigrationInterface) {
			$message = sprintf('DB migration core %03d is missing.', $version);
			error_log('[ai-agent-wp-landing-builder] ' . $message);
			throw new TrlException('trl_internal', $message);
		}
		return [$step->description(), $step->up(...)];
	}

	/**
	 * Record the applied step in trl_log; a failure here does not fail the migration.
	 *
	 * @param int $before the version the step started from (the previous applied one, not $version - 1:
	 *                    versions of a module may have gaps)
	 */
	private function journal(string $module, int $before, int $version, string $description): void
	{
		global $wpdb;
		$at = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
		$summary = sprintf('DB migration %s %03d: %s', $module, $version, $description);
		$user = get_current_user_id();
		$login = $user > 0 && function_exists('wp_get_current_user') ? (string) wp_get_current_user()->user_login : '';
		$ok = $wpdb->query($wpdb->prepare(
			'INSERT INTO `' . $this->schema->table('log') . "` (id, at, actor, actor_login, action, entity_type, entity_id, revision_before, revision_after, summary) VALUES (%s, %s, %d, %s, 'db.migrate', 'db', %s, %d, %d, %s)",
			Ids::new('log'), $at, $user, mb_substr($login, 0, 60), $module, $before, $version, $summary,
		));
		if ($ok === false) {
			error_log('[ai-agent-wp-landing-builder] DB migration journal entry failed: ' . $wpdb->last_error);
		}
	}
}
