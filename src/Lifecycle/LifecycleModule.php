<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle;

use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PageResponderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;
use AsiaDevTeam\LandingBuilder\Core\Http\PhpEmitter;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Db\Migrator;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Lifecycle\Api\BundleController;
use AsiaDevTeam\LandingBuilder\Lifecycle\Api\LifecycleController;
use AsiaDevTeam\LandingBuilder\Lifecycle\Api\ResultController;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\Exporter;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\Importer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\ImportJob;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Invalidator;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Purger;
use AsiaDevTeam\LandingBuilder\Lifecycle\Expiry\ExpiryRunner;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PageResponder;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PreviewHandler;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PreviewHead;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\BatchJob;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\ImportStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\RenderCacheStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Module "lifecycle" (H): versions, publication (single and batch), unpublishing,
 * restore and rollback, the public page responder with the render cache, preview links, cache
 * invalidation, export and import, validity rules, diagnostics.
 */
final class LifecycleModule implements ModuleInterface
{
	public const ID = 'lifecycle';
	public const EXPIRY_HOOK = 'trl_lifecycle_expiry';
	public const CRON_SCHEDULE = 'trl_five_minutes';
	private const CLEANUP_CURSOR = 'trl_lifecycle_cache_cursor';

	public function id(): string
	{
		return self::ID;
	}

	public function register(Container $c): void
	{
		ApiSchemas::register($c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class));
		ImportStore::define($c->get(Schema::class));
		$c->set(VersionStore::class, static fn (Container $c): VersionStore => new VersionStore($c->get(Schema::class)));
		$c->set(\AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface::class, static fn (Container $c): VersionStore => $c->get(VersionStore::class));
		$c->set(RenderCacheStore::class, static fn (Container $c): RenderCacheStore => new RenderCacheStore($c->get(Schema::class)));
		$c->set(PreviewTokenStore::class, static fn (Container $c): PreviewTokenStore => new PreviewTokenStore($c->get(Schema::class)));
		$c->set(ImportStore::class, static fn (Container $c): ImportStore => new ImportStore($c->get(Schema::class)));
		$c->set(PageRenderer::class, static fn (Container $c): PageRenderer => new PageRenderer($c));
		$c->set(AfterResponse::class, static fn (): AfterResponse => new AfterResponse());
		$c->set(Purger::class, static fn (Container $c): Purger => new Purger($c->get(Registry::class)));
		$c->set(Invalidator::class, static fn (Container $c): Invalidator => new Invalidator($c, $c->get(RenderCacheStore::class), $c->get(Purger::class)));
		if (!$c->has(Emitter::class)) {
			$c->set(Emitter::class, static fn (): Emitter => new PhpEmitter());
		}
		$c->set(PageResponder::class, static fn (Container $c): PageResponder => new PageResponder($c, $c->get(VersionStore::class), $c->get(RenderCacheStore::class), $c->get(PageRenderer::class), $c->get(Emitter::class)));
		$c->set(PageResponderInterface::class, static fn (Container $c): PageResponderInterface => $c->get(PageResponder::class));
		$c->set(PreviewHandler::class, static fn (Container $c): PreviewHandler => new PreviewHandler($c, $c->get(PreviewTokenStore::class), $c->get(VersionStore::class), $c->get(PageRenderer::class), $c->get(Emitter::class)));
		$c->set(Publisher::class, static fn (Container $c): Publisher => new Publisher($c, $c->get(VersionStore::class), $c->get(Invalidator::class), $c->get(Purger::class), $c->get(PageRenderer::class), $c->get(AfterResponse::class)));
		$c->set(ExpiryRunner::class, static fn (Container $c): ExpiryRunner => new ExpiryRunner($c, $c->get(Publisher::class)));
		$c->set(Exporter::class, static fn (Container $c): Exporter => new Exporter($c));
		$c->set(Importer::class, static fn (Container $c): Importer => new Importer($c, $c->get(ImportStore::class)));
		$c->set(Diagnostics::class, static fn (Container $c): Diagnostics => new Diagnostics($c, $c->get(VersionStore::class), $c->get(RenderCacheStore::class), $c->get(PageRenderer::class), $c->get(PageResponder::class)));

		if ($c->has(Migrator::class)) {
			$c->get(Migrator::class)->register(self::ID, 1, static fn (Schema $s) => $s->install([ImportStore::IMPORTS, ImportStore::ITEMS]), 'Import sessions of the lifecycle module');
		}
		self::defaults($c->get(Defaults::class));
		self::errors();

		$reg = $c->get(Registry::class);
		$reg->add(Registry::CONTROLLERS, new LifecycleController($c));
		$reg->add(Registry::CONTROLLERS, new ResultController($c));
		$reg->add(Registry::CONTROLLERS, new BundleController($c));
		$reg->add(Registry::HEAD, new PreviewHead());

		if ($c->has(Jobs::class)) {
			$jobs = $c->get(Jobs::class);
			$jobs->register(new BatchJob('publish.batch', $c));
			$jobs->register(new BatchJob('rollback.batch', $c));
			$jobs->register(new ImportJob($c));
		}
	}

	public function boot(Container $c): void
	{
		// before the Routing handler (priority 1): ?trl_preview= on any path
		add_filter('do_parse_request', static fn (mixed $continue = true): mixed => $c->get(PreviewHandler::class)->handle($continue), 0, 1);
		$inv = static fn (): Invalidator => $c->get(Invalidator::class);
		add_action(Hooks::RESOURCE_CHANGED, static fn (mixed $res, mixed $prev = null) => $inv()->onResourceChanged($res, $prev), 10, 2);
		add_action(Hooks::RESOURCE_DELETED, static fn (mixed $res) => $inv()->onResourceDeleted($res), 10, 1);
		add_action(Hooks::LANDING_DELETING, static fn (mixed $id) => $inv()->onLandingDeleting($id), 10, 1);
		add_action(Hooks::MEDIA_DERIVATIVES_READY, static fn (mixed $ids) => $inv()->onMedia(is_array($ids) ? $ids : []), 10, 1);
		add_action(Hooks::MEDIA_CHANGED, static fn (mixed $id) => $inv()->onMedia([$id]), 10, 1);

		// validity rules and clean-up every 5 minutes (WP-Cron; where it is off — POST /expiry/run)
		add_filter('cron_schedules', static function (mixed $s): mixed {
			if (is_array($s)) {
				$s[self::CRON_SCHEDULE] = ['interval' => 300, 'display' => 'Every 5 minutes (ai-agent-wp-landing-builder)'];
			}
			return $s;
		});
		add_action('init', static function (): void {
			if (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::EXPIRY_HOOK)) {
				wp_schedule_event(time() + 300, self::CRON_SCHEDULE, self::EXPIRY_HOOK);
			}
		}, 20);
		add_action(self::EXPIRY_HOOK, static fn () => self::tick($c));
		add_action(Hooks::DEACTIVATE, static fn () => wp_clear_scheduled_hook(self::EXPIRY_HOOK));
	}

	/** Cron: validity rules, then clean-up of preview links, import sessions and render cache of versions no longer published. */
	public static function tick(Container $c): void
	{
		$now = time();
		$parts = [
			'expiry' => static fn () => $c->get(ExpiryRunner::class)->run($now),
			'preview links' => static fn () => $c->get(PreviewTokenStore::class)->cleanup((int) $c->get(Defaults::class)->get('lifecycle.preview_keep_days'), $now),
			'imports' => static function () use ($c, $now): void {
				$jobs = $c->get(Jobs::class);
				$c->get(ImportStore::class)->cleanup($now, static function (?string $job) use ($jobs): bool {
					try {
						return $job !== null && $job !== '' && in_array($jobs->get($job)['status'], ['queued', 'running'], true);
					} catch (\Throwable) {
						return false;
					}
				});
			},
			'render cache' => static fn () => self::cleanRenderCache($c),
		];
		foreach ($parts as $what => $fn) {
			try {
				$fn();
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] lifecycle cron, ' . $what . ': ' . $e::class . ': ' . $e->getMessage());
			}
		}
	}

	/** Render cache of versions that are no longer published — one page of the table per tick (cursor in an option). */
	private static function cleanRenderCache(Container $c): void
	{
		$after = (string) get_option(self::CLEANUP_CURSOR, '');
		$cached = $c->get(RenderCacheStore::class)->versionIds($after, 500);
		update_option(self::CLEANUP_CURSOR, count($cached) < 500 ? '' : (string) end($cached), false);
		if ($cached === []) {
			return;
		}
		$owners = $c->get(VersionStore::class)->landingsOf($cached);
		$published = [];
		foreach (array_chunk(array_values(array_unique($owners)), 100) as $chunk) {
			foreach ($c->get(LandingStoreInterface::class)->query(['ids' => $chunk], 100, 0, ['id', 'published_version_id'])['items'] as $l) {
				$published[(string) ($l['published_version_id'] ?? '')] = true;
			}
		}
		$c->get(RenderCacheStore::class)->forget(array_values(array_filter($cached, static fn (string $v): bool => !isset($published[$v]))));
	}

	private static function defaults(Defaults $d): void
	{
		$m = self::ID;
		$d->define('lifecycle.preview_ttl', 604800, ['type' => 'integer', 'minimum' => 60, 'maximum' => 7776000], 'Lifetime of a new preview link, seconds (POST /landings/{landing}/preview-links without ttl). Default 7 days.', $m);
		$d->define('lifecycle.preview_ttl_max', 7776000, ['type' => 'integer'], 'Longest lifetime of a preview link, seconds (90 days).', $m, true);
		$d->define('lifecycle.preview_keep_days', 30, ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650], 'Expired or revoked preview links are removed after this many days.', $m);
		$d->define('lifecycle.page_ttl', 3600, ['type' => 'integer', 'minimum' => 0, 'maximum' => 86400], 'nginx cache lifetime of a public page (X-Accel-Expires), seconds; never past a validity boundary. 0 — nginx does not cache landings.', $m);
		$d->define('export.inline_max_bytes', 15728640, ['type' => 'integer', 'minimum' => 1048576, 'maximum' => 18874368], 'Largest bundle with inline_media (files inside, base64); larger — export files as a manifest.', $m);
		$d->define('diagnostics.self_base', \AsiaDevTeam\LandingBuilder\Core\Http\SelfFetch::defaultBase(), ['type' => 'string'], 'Where GET /landings/{id}/diagnostics fetches the public page through nginx: 127.0.0.1 or the siteurl host only. Config only (TRL_DEFAULTS).', $m, true);
		$d->define('diagnostics.self_host', \AsiaDevTeam\LandingBuilder\Core\Http\SelfFetch::defaultHost(), ['type' => 'string'], 'Host header of that fetch. Config only (TRL_DEFAULTS).', $m, true);
	}

	private static function errors(): void
	{
		foreach ([
			'trl_publish_blocked' => [422, 'Publishing is blocked by integrity errors (see errors); nothing was changed.'],
			'trl_lifecycle_not_published' => [409, 'The landing is not published.'],
			'trl_lifecycle_export_too_large' => [413, 'The bundle with inline files would be too large; export files as a manifest.'],
			'trl_lifecycle_import_incompatible' => [422, 'The bundle format or document format is not supported.'],
			'trl_lifecycle_import_invalid' => [422, 'The bundle is malformed or cannot be imported.'],
			'trl_lifecycle_import_conflict' => [409, 'The import conflicts with existing objects.'],
			'trl_lifecycle_import_incomplete' => [409, 'Parts of the bundle are missing or do not match its checksum.'],
		] as $code => [$status, $message]) {
			Errors::register($code, $status, $message, false, self::ID);
		}
	}
}
