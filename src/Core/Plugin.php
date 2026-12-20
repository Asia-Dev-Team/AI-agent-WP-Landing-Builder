<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Entry point. Boot order: core services → every available module register() → boot() →
 * init (CPT, migrations) → rest_api_init (controllers from Registry::CONTROLLERS).
 * Modules that are not present yet (class missing) are skipped, so the plugin works while it is
 * being built module by module.
 */
final class Plugin
{
	/** Module classes in load order. */
	private const MODULES = [
		CoreModule::class,
		'AsiaDevTeam\\LandingBuilder\\Db\\DbModule',
		'AsiaDevTeam\\LandingBuilder\\Data\\DataModule',
		'AsiaDevTeam\\LandingBuilder\\Components\\ComponentsModule',
		'AsiaDevTeam\\LandingBuilder\\Style\\StyleModule',
		'AsiaDevTeam\\LandingBuilder\\Routing\\RoutingModule',
		'AsiaDevTeam\\LandingBuilder\\Media\\MediaModule',
		'AsiaDevTeam\\LandingBuilder\\Seo\\SeoModule',
		'AsiaDevTeam\\LandingBuilder\\Actions\\ActionsModule',
		'AsiaDevTeam\\LandingBuilder\\Integrations\\IntegrationsModule',
		'AsiaDevTeam\\LandingBuilder\\Lifecycle\\LifecycleModule',
		'AsiaDevTeam\\LandingBuilder\\Describe\\DescribeModule',
		'AsiaDevTeam\\LandingBuilder\\Admin\\AdminModule',
	];

	/** WordPress action fired when the stored DB version is lower than TRL_DB_VERSION: (int $from, int $to). */
	public const MIGRATE_ACTION = 'trl_migrate';

	/** Option: text of the last failed migration (shown in GET /), removed after a successful one. */
	public const MIGRATE_ERROR_OPTION = 'trl_migrate_error';

	/** Option: unix time before which a failed migration is not retried on ordinary requests. */
	public const MIGRATE_RETRY_OPTION = 'trl_migrate_retry_at';

	private const MIGRATE_RETRY_SECONDS = 300;

	private static ?Container $container = null;

	/** @var list<string> */
	private static array $loaded = [];

	public static function container(): Container
	{
		if (self::$container === null) {
			self::boot();
		}
		return self::$container;
	}

	/** @return list<string> ids of loaded modules */
	public static function loadedModules(): array
	{
		return self::$loaded;
	}

	public static function boot(): void
	{
		if (self::$container !== null) {
			return;
		}
		$c = new Container();
		self::$container = $c;
		$c->instance(Container::class, $c);
		$c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
		$c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
		$c->set(Document::class, static fn (): Document => new Document());
		$c->set(Registry::class, static fn (): Registry => new Registry());
		$c->set(Routes::class, static fn (): Routes => new Routes());
		$c->set(Idempotency::class, static fn (Container $c): Idempotency => new Idempotency($c->get(Defaults::class)));
		$c->set(Batch::class, static fn (Container $c): Batch => new Batch($c->get(Routes::class), $c->get(Defaults::class)));
		$c->set(Jobs::class, static fn (Container $c): Jobs => new Jobs((float) $c->get(Defaults::class)->get('api.job_step_seconds')));
		$c->set(Pipeline::class, static fn (Container $c): Pipeline => new Pipeline($c));
		Capabilities::boot();
		\AsiaDevTeam\LandingBuilder\Api\ErrorFormat::boot();

		$modules = [];
		foreach (self::MODULES as $class) {
			if (class_exists($class)) {
				$m = new $class();
				if ($m instanceof ModuleInterface) {
					$modules[] = $m;
				}
			}
		}
		foreach ($modules as $m) {
			$m->register($c);
			self::$loaded[] = $m->id();
		}
		foreach ($modules as $m) {
			$m->boot($c);
		}

		add_action('init', [self::class, 'init'], 5);
		add_action('rest_api_init', [self::class, 'restInit']);
	}

	public static function init(): void
	{
		PostType::register();
		self::maybeMigrate();
	}

	public static function restInit(): void
	{
		foreach (self::container()->get(Registry::class)->all(Registry::CONTROLLERS) as $controller) {
			$controller->register();
		}
	}

	/**
	 * Run migrations when the stored DB version is behind. The lock is the Migrator's named MySQL lock
	 * (unique per database: several sites may share one MySQL server). On ordinary requests a failed
	 * migration is logged, recorded for GET / and not retried for MIGRATE_RETRY_SECONDS (no lock and
	 * dbDelta on every page view); the site keeps working. On activation it is re-thrown.
	 */
	public static function maybeMigrate(bool $throw = false): void
	{
		$from = (int) get_option('trl_db_version', 0);
		if ($from >= TRL_DB_VERSION) {
			return;
		}
		if (!$throw && (int) get_option(self::MIGRATE_RETRY_OPTION, 0) > time()) {
			return;
		}
		$c = self::container();
		$migrator = $c->has(\AsiaDevTeam\LandingBuilder\Db\Migrator::class) ? $c->get(\AsiaDevTeam\LandingBuilder\Db\Migrator::class) : null;
		// wait for a migration running in another process only in activation, the module's REST requests,
		// WP-CLI and cron; ordinary requests of the site only try, and after a busy lock pause the tries
		$wait = $throw ? 10 : \AsiaDevTeam\LandingBuilder\Db\Migrator::requestWait();
		if ($migrator !== null && !$throw && \AsiaDevTeam\LandingBuilder\Db\Migrator::paused($wait)) {
			return;
		}
		try {
			if ($migrator !== null && !$migrator->lock($wait)) {
				if ($throw) {
					throw new \RuntimeException('Another migration holds the lock; activation could not migrate the database.');
				}
				\AsiaDevTeam\LandingBuilder\Db\Migrator::busy($wait);
				return;
			}
			try {
				// another process may have migrated while we waited: the stored version straight from the database
				$current = $migrator !== null ? $migrator->storedVersion() : (int) get_option('trl_db_version', 0);
				if ($current < TRL_DB_VERSION) {
					do_action(self::MIGRATE_ACTION, $current, TRL_DB_VERSION);
					$current = $migrator !== null ? $migrator->storedVersion() : (int) get_option('trl_db_version', 0);
				}
			} finally {
				$migrator?->unlock();
			}
			if ($current >= TRL_DB_VERSION && get_option(self::MIGRATE_ERROR_OPTION, '') !== '') {
				delete_option(self::MIGRATE_ERROR_OPTION);
				delete_option(self::MIGRATE_RETRY_OPTION);
			}
		} catch (\Throwable $e) {
			// the full text (SQL, paths) goes to the PHP log; GET / shows only what failed and when
			error_log('[ai-agent-wp-landing-builder] migration failed: ' . $e::class . ': ' . $e->getMessage());
			$code = $e instanceof TrlException ? $e->errorCode : 'trl_internal';
			update_option(self::MIGRATE_ERROR_OPTION, gmdate('Y-m-d H:i:s') . ' UTC: database migration failed (' . $code . '); details are in the PHP error log', false);
			update_option(self::MIGRATE_RETRY_OPTION, time() + self::MIGRATE_RETRY_SECONDS, false);
			if ($throw) {
				throw $e;
			}
		}
	}

	public static function activate(): void
	{
		self::boot();
		PostType::register();
		self::maybeMigrate(true);
		// tables of modules (registered with Migrator::register) — now, not on the next request's init
		$c = self::container();
		if ($c->has(\AsiaDevTeam\LandingBuilder\Db\Migrator::class)) {
			$c->get(\AsiaDevTeam\LandingBuilder\Db\Migrator::class)->migrateModules(true);
		}
	}

	/** WordPress action fired on deactivation, before the plugin stops: modules purge the nginx cache of live routes, remove generated files (sitemap). */
	public const DEACTIVATE_ACTION = 'trl_deactivate';

	public static function deactivate(): void
	{
		self::boot();
		try {
			do_action(self::DEACTIVATE_ACTION);
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] deactivate: ' . $e->getMessage());
		}
		wp_clear_scheduled_hook(Jobs::CRON_HOOK);
	}
}
