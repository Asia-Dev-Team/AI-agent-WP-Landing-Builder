<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks as CoreHooks;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Routing\Api\LangGroupsController;
use AsiaDevTeam\LandingBuilder\Routing\Api\RedirectsController;
use AsiaDevTeam\LandingBuilder\Routing\Api\RoutesController;
use AsiaDevTeam\LandingBuilder\Routing\Cache\NginxCachePurger;
use AsiaDevTeam\LandingBuilder\Routing\Cache\PurgeConfig;
use AsiaDevTeam\LandingBuilder\Core\Http\PhpEmitter;
use AsiaDevTeam\LandingBuilder\Routing\Http\RequestHandler;
use AsiaDevTeam\LandingBuilder\Core\Http\StatusPages;
use AsiaDevTeam\LandingBuilder\Routing\Lang\LangGroups;
use AsiaDevTeam\LandingBuilder\Routing\Probe\WordPressProbe;
use AsiaDevTeam\LandingBuilder\Routing\Probe\WpProbe;
use AsiaDevTeam\LandingBuilder\Routing\Store\DbRouteStore;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteRepository;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Module D — public URLs (with targeted cache invalidation): document
 * section "route", path normalization and conflict check, reservation and lifecycle of routes, the public
 * request handler (do_parse_request, priority 1), redirects, language groups and alternates, the nginx
 * cache purger.
 */
final class RoutingModule implements ModuleInterface
{
	/** Pause before the repeated purge of live pages after deactivation, seconds. */
	public const REPURGE_DELAY = 1;

	public function id(): string
	{
		return 'routing';
	}

	public function register(Container $c): void
	{
		self::registerErrors();
		self::defaults($c->get(Defaults::class));
		$c->get(Document::class)->section('route', RouteSection::schema(), [], 'routing', 'Public URL of the landing: path from the domain root, trailing slash policy, redirect from the previous path when it changes.');
		self::schemas($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_route_url' => 'The public URL of the landing.',
			'trl_route_warning' => 'A warning about the public path (see reason).',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'routing');
		}

		$c->set(RouteRepository::class, static fn (Container $c): RouteRepository => new RouteRepository($c->has(Schema::class) ? $c->get(Schema::class) : null));
		$c->set(RouteStore::class, static fn (Container $c): RouteStore => new DbRouteStore($c->get(RouteRepository::class)));
		$c->set(WordPressProbe::class, static fn (): WordPressProbe => new WpProbe());
		// lazy store and TTL: an ordinary page request with the map in the object cache builds nothing else
		$c->set(RouteMap::class, static fn (Container $c): RouteMap => new RouteMap(
			static fn (): RouteStore => $c->get(RouteStore::class),
			static fn (): int => (int) $c->get(Defaults::class)->get('routing.map_ttl'),
		));
		$c->set(ConflictChecker::class, static fn (Container $c): ConflictChecker => new ConflictChecker($c->get(RouteStore::class), $c->get(WordPressProbe::class), $c->get(Defaults::class)));
		$c->set(RouteService::class, static fn (Container $c): RouteService => new RouteService($c->get(RouteStore::class), $c->get(RouteMap::class), $c->get(ConflictChecker::class), $c->get(Defaults::class), $c));
		$c->set(RouteServiceInterface::class, static fn (Container $c): RouteServiceInterface => $c->get(RouteService::class));
		$c->set(RouteSection::class, static fn (Container $c): RouteSection => new RouteSection($c->get(RouteService::class), $c->get(ConflictChecker::class)));
		$c->set(LangGroups::class, static fn (Container $c): LangGroups => new LangGroups($c, $c->get(RouteMap::class)));
		$c->set(RequestHandler::class, static fn (Container $c): RequestHandler => new RequestHandler($c->get(RouteMap::class), $c, $c->get(Defaults::class), new PhpEmitter()));
		$c->set(RoutingHooks::class, static fn (Container $c): RoutingHooks => new RoutingHooks($c));

		$reg = $c->get(Registry::class);
		$reg->add(Registry::CONTROLLERS, new RoutesController($c));
		$reg->add(Registry::CONTROLLERS, new RedirectsController($c));
		$reg->add(Registry::CONTROLLERS, new LangGroupsController($c));
		$reg->add(Registry::PURGERS, new NginxCachePurger($c->get(Defaults::class)));
		$reg->add(Registry::VALIDATORS, new class ($c) implements ValidatorContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function validate(ComputedState $state, RenderContext $ctx): array
			{
				return $this->c->get(RouteSection::class)->validate($state, $ctx);
			}
		});

		if ($c->has(ResourceStoreInterface::class)) {
			$c->get(ResourceStoreInterface::class)->defineType(LangGroups::TYPE, LangGroups::payloadSchema(), 'routing', 'Group of language versions of a page: members {landing_id, lang, region?, x_default?}; mutual hreflang and x-default between published indexable members. Managed through /lang-groups.');
		}
	}

	public function boot(Container $c): void
	{
		$hooks = static fn (): RoutingHooks => $c->get(RoutingHooks::class);
		add_filter('do_parse_request', static fn (mixed $continue = true): mixed => $c->get(RequestHandler::class)->handle($continue), 1, 1);
		add_filter(CoreHooks::VALIDATE_DOCUMENT, static fn (mixed $errors, mixed $document = [], mixed $landingId = null, mixed $projectId = null): array => $c->get(RouteSection::class)->validateDocument($errors, $document, $landingId), 10, 4);
		add_action(CoreHooks::LANDING_SAVED, static fn (mixed $id, mixed $doc = [], mixed $rev = null) => $hooks()->landingSaved($id, $doc, $rev), 10, 3);
		add_action(CoreHooks::LANDING_DELETED, static fn (mixed $id) => $hooks()->landingDeleted($id), 10, 1);
		add_filter('post_type_link', static fn (mixed $link, mixed $post = null): mixed => $hooks()->postTypeLink($link, $post), 10, 2);
		add_action('transition_post_status', static fn (mixed $new, mixed $old, mixed $post = null) => $hooks()->postStatusChanged($new, $old, $post), 10, 3);
		add_filter('trl_lang_alternates', static fn (mixed $value, mixed $landingId = null, mixed $options = []): mixed => is_string($landingId)
			? $c->get(LangGroups::class)->alternates($landingId, !is_array($options) || ($options['indexable_only'] ?? true) !== false)
			: $value, 10, 3);
		add_action(CoreHooks::RESOURCE_CHANGED, static fn (mixed $res, mixed $prev = null) => $hooks()->resourceChanged($res, $prev), 10, 2);
		add_action('trl_resource_deleted', static fn (mixed $res) => $hooks()->resourceDeleted($res), 10, 1);
		add_filter('trl_validate_resource', static fn (mixed $errors, mixed $type = null, mixed $payload = null, mixed $project = null, mixed $id = null): mixed => $hooks()->validateResource($errors, $type, $payload, $project, $id), 10, 5);
		add_action(CoreHooks::DEACTIVATE, static function () use ($hooks): void {
			$hooks()->purgeAllLive();
			// a request that started before the purge may still put a page into the nginx cache: purge again
			// after the answer and a pause (as Publisher after a switch)
			add_action('shutdown', static function () use ($hooks): void {
				if (function_exists('ignore_user_abort')) {
					ignore_user_abort(true);
				}
				if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
					fastcgi_finish_request();
				}
				sleep(self::REPURGE_DELAY);
				try {
					$hooks()->purgeAllLive();
				} catch (\Throwable $e) {
					error_log('[ai-agent-wp-landing-builder] repeated purge after deactivation failed: ' . $e->getMessage());
				}
			}, 1000);
		});
		add_action('activated_plugin', static function (mixed $plugin = '') use ($hooks): void {
			if (defined('TRL_FILE') && is_string($plugin) && function_exists('plugin_basename') && $plugin === plugin_basename(TRL_FILE)) {
				$hooks()->purgeAllLive();
			}
		}, 10, 1);
	}

	/** Error codes of the module (public: also for tests of single classes). */
	public static function registerErrors(): void
	{
		Errors::register('trl_route_conflict', 409, 'The path is not available: it conflicts with an existing address (reason and conflicting object in the error items, data.conflicts).', false, 'routing');
		Errors::register('trl_route_invalid_path', 422, 'The path is not valid (see reason): it must start with "/", without "?", "#", %2F, %5C, control characters or "." / ".." segments.', false, 'routing');
		Errors::register('trl_route_invalid_target', 422, 'The redirect target is not valid: exactly one of landing_id, path, url (absolute http/https).', false, 'routing');
		Errors::register('trl_route_redirect_loop', 409, 'The redirect would create a loop (data.chain lists the addresses).', false, 'routing');
		Errors::register('trl_route_redirect_chain', 409, 'The redirect would create a chain of redirects (data.chain lists the addresses): point it straight at the final address.', false, 'routing');
		Errors::register('trl_route_protected', 409, 'Live and working routes follow their landing: change the landing path, unpublish or delete the landing.', false, 'routing');
		Errors::register('trl_route_lang_group_invalid', 422, 'The language group is not valid (members, languages, x-default).', false, 'routing');
		Errors::register('trl_route_lang_group_conflict', 409, 'A landing can be in one language group only.', false, 'routing');
	}

	private static function defaults(Defaults $d): void
	{
		$d->define('routing.trailing_slash', PathNormalizer::ALWAYS, ['enum' => PathNormalizer::POLICIES], 'Trailing slash of canonical landing URLs (as WordPress: always). A landing overrides it in /route/trailing_slash. Other forms of the address answer 301.', 'routing');
		$d->define('routing.redirect_from_previous', 301, ['enum' => [301, 302, 'none']], 'When a published landing is published at another path, its previous address redirects to it (301/302) or is freed ("none"). A landing overrides it in /route/redirect_from_previous.', 'routing');
		$d->define('routing.allow_front_page', false, ['type' => 'boolean'], 'Allow a landing at "/" (the front page of the site). Changed only in code.', 'routing', true);
		$d->define('routing.allow_redirect_chains', false, ['type' => 'boolean'], 'Allow redirects that lead to another redirect (A → B → C). Loops are always refused.', 'routing');
		$d->define('routing.reserved_paths', [], ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^/'], 'maxItems' => 500], 'Extra reserved paths: the path and everything under it is refused for landings and redirects (reason "reserved").', 'routing');
		$d->define('routing.redirect_browser_cache', 3600, ['type' => 'integer', 'minimum' => 0, 'maximum' => 31536000], 'Browser cache of 301 answers of the module, seconds (0 — no-store). 302 is never cached; nginx never caches redirects.', 'routing');
		$d->define('routing.map_ttl', 86400, ['type' => 'integer', 'minimum' => 60, 'maximum' => 604800], 'Lifetime of the route map in the object cache, seconds (it is replaced on every change anyway).', 'routing');
		$d->define('routing.status_pages', StatusPages::DEFAULTS, StatusPages::schema(), 'Texts and language of the module\'s own 404 / 410 / 503 pages (retired and reserved addresses).', 'routing');
		$d->define('cache.purge_enabled', true, ['type' => 'boolean'], 'Targeted purge of the nginx page cache after publishing, unpublishing, URL changes and redirect changes.', 'routing');
		$d->define('cache.purge_base', PurgeConfig::defaultBase(), ['type' => 'string', 'format' => 'uri'], 'Where purge requests go (GET and HEAD /purge<path>): 127.0.0.1 or the siteurl host only. Not set — no purge. Config only: TRL_CACHE_PURGE_BASE in wp-config.php.', 'routing', true);
		$d->define('cache.purge_host', PurgeConfig::defaultHost(), ['type' => 'string'], 'Host header of purge requests (the cache key host). Config only: TRL_CACHE_PURGE_HOST.', 'routing', true);
		$d->define('cache.purge_timeout', 3, ['type' => 'number', 'minimum' => 0.5, 'maximum' => 10], 'Timeout of one purge request, seconds.', 'routing');
		$d->define('cache.encoded_paths', 'purge', ['enum' => ['purge', 'bypass']], 'Pages whose path has %XX (Cyrillic, spaces…): "purge" — cached by nginx and purged with "%" doubled (verified); "bypass" — not cached by nginx (X-Accel-Expires: 0).', 'routing');
	}

	private static function schemas(SchemaRegistry $s): void
	{
		$target = [
			'type' => 'object',
			'description' => 'Exactly one of: landing_id (its current public URL), path (of this site), url (absolute http/https).',
			'properties' => [
				'landing_id' => ['type' => 'string', 'pattern' => '^lnd_[0-9a-z]{26}$'],
				'path' => ['type' => 'string', 'pattern' => '^/'],
				'url' => ['type' => 'string', 'format' => 'safe-url', 'pattern' => '^https?://', 'description' => 'Absolute http(s) URL (goes to the Location header).'],
			],
			'minProperties' => 1,
			'maxProperties' => 1,
			'additionalProperties' => false,
		];
		$s->add('redirect-target', $target);
		$s->add('route-section', RouteSection::schema());
		$s->add('redirect-input', [
			'title' => 'Redirect',
			'type' => 'object',
			'required' => ['source', 'target'],
			'properties' => [
				'source' => ['type' => 'string', 'pattern' => '^/', 'description' => 'Path that redirects (checked like a landing path: it cannot take an existing address).'],
				'target' => ['$ref' => SchemaRegistry::ID_PREFIX . 'redirect-target'],
				'status' => ['enum' => [301, 302], 'default' => 301],
				'trailing_slash' => ['enum' => PathNormalizer::POLICIES, 'description' => 'Canonical form of the source; default — as given.'],
				'note' => ['type' => 'string', 'maxLength' => 2000],
			],
			'additionalProperties' => false,
		]);
		$s->add('lang-group-input', [
			'title' => 'Language group',
			'type' => 'object',
			'properties' => [
				'project_id' => ['type' => 'string', 'description' => 'Project (on create).'],
				'name' => ['type' => 'string', 'maxLength' => 255],
				'key' => ['type' => ['string', 'null']],
				'external_id' => ['type' => ['string', 'null']],
				'status' => ['enum' => ['active', 'archived']],
				'members' => LangGroups::payloadSchema()['properties']['members'],
				'note' => ['type' => 'string', 'maxLength' => 2000],
			],
			'required' => ['members'],
			'additionalProperties' => false,
		]);
		$s->add('route-check', [
			'title' => 'Result of GET /routes/check',
			'type' => 'object',
			'properties' => [
				'available' => ['type' => 'boolean'],
				'input' => ['type' => 'string'],
				'path' => ['type' => 'string', 'description' => 'Canonical path (percent-encoded).'],
				'display_path' => ['type' => 'string'],
				'url' => ['type' => 'string', 'description' => 'Final public URL.'],
				'trailing_slash' => ['enum' => PathNormalizer::POLICIES],
				'conflicts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
					'code' => ['const' => 'trl_route_conflict'],
					'reason' => ['enum' => ['system', 'nginx', 'file', 'wp_content', 'landing', 'working', 'redirect', 'gone', 'notfound', 'reserved']],
					'detail' => ['type' => 'string'],
					'message' => ['type' => 'string'],
					'object' => ['type' => 'object'],
				]]],
				'warnings' => ['type' => 'array'],
				'owned_route' => ['type' => ['object', 'null']],
				'nginx_cache' => ['type' => 'boolean'],
			],
		]);
	}
}
