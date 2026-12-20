<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Database layer: table definitions (Schema), migrations (Migrator). Core migrations run on
 * Plugin::MIGRATE_ACTION; module migrations (Migrator::register()) on `init` at priority 6, right
 * after the core check (Plugin::init, priority 5) — Migrator::migrateModules() itself skips them
 * while the core is behind TRL_DB_VERSION.
 */
final class DbModule implements ModuleInterface
{
	public function id(): string
	{
		return 'db';
	}

	public function register(Container $c): void
	{
		$c->set(Schema::class, static fn (): Schema => new Schema());
		$c->set(Migrator::class, static fn (Container $c): Migrator => new Migrator($c->get(Schema::class)));
	}

	public function boot(Container $c): void
	{
		add_action(Plugin::MIGRATE_ACTION, static function (mixed $from, mixed $to) use ($c): void {
			$c->get(Migrator::class)->migrate((int) $from, (int) $to);
		}, 10, 2);

		add_action('init', static function () use ($c): void {
			try {
				$c->get(Migrator::class)->migrateModules();
			} catch (TrlException) {
				// Already in the PHP error log (Migrator). A failed module migration must not take the
				// site down; the module's version option stays, it is retried after the pause.
			} catch (\Throwable $e) {
				// Not expected (lock, options, a bug): logged with where it came from, the site stays up.
				error_log(sprintf('[ai-agent-wp-landing-builder] module DB migrations: %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
			}
		}, 6);
	}
}
