<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\CachePurgerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\PostType;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Routing\Lang\LangGroups;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * WordPress and module events the Routing module reacts to. Every handler is cheap on ordinary requests:
 * services are created only when an event concerns the builder.
 */
final class RoutingHooks
{
	public function __construct(private readonly Container $c)
	{
	}

	/** Hooks::LANDING_SAVED (inside the save transaction): reserve the working copy path, keep the landing's route pointers. */
	public function landingSaved(mixed $landingId, mixed $document = [], mixed $revision = null): void
	{
		if (!is_string($landingId)) {
			return;
		}
		$route = is_array($document) && is_array($document['route'] ?? null) ? $document['route'] : [];
		$this->c->get(RouteService::class)->reserve($landingId, $route);
	}

	/** Hooks::LANDING_DELETED (inside the delete transaction): release the reservation, keep 410 on old addresses. */
	public function landingDeleted(mixed $landingId): void
	{
		if (!is_string($landingId)) {
			return;
		}
		$svc = $this->c->get(RouteService::class);
		$res = $svc->release($landingId);
		$svc->schedulePurge($res['purge_urls']);
	}

	/** post_type_link: the public URL of a trl_landing post (Recrawler, the agent's journal, get_permalink()). */
	public function postTypeLink(mixed $link, mixed $post = null): mixed
	{
		if (!$post instanceof \WP_Post || $post->post_type !== PostType::NAME) {
			return $link;
		}
		try {
			$landingId = $this->landingIdByPost((int) $post->ID);
			if ($landingId === null) {
				return $link;
			}
			$routes = $this->c->get(RouteService::class)->routesOf($landingId);
			return $routes['live']['url'] ?? $routes['retired']['url'] ?? $routes['working']['url'] ?? $link;
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] post_type_link: ' . $e->getMessage());
			return $link;
		}
	}

	/**
	 * transition_post_status: a WordPress post published later at a path a landing route answers on is
	 * unreachable at its address (the landing answers before WordPress). Recorded in the journal and shown by
	 * GET /routes/conflicts.
	 */
	public function postStatusChanged(mixed $new, mixed $old, mixed $post = null): void
	{
		if ($new !== 'publish' || $old === 'publish' || !$post instanceof \WP_Post || in_array($post->post_type, [PostType::NAME, 'revision', 'nav_menu_item', 'customize_changeset'], true)) {
			return;
		}
		try {
			$link = get_permalink($post);
			$path = is_string($link) ? wp_parse_url($link, PHP_URL_PATH) : null;
			$np = is_string($path) ? PathNormalizer::parseRequest($path) : null;
			$entry = $np !== null ? $this->c->get(RouteMap::class)->lookup($np->key) : null;
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] transition_post_status: ' . $e->getMessage());
			return;
		}
		if ($np === null || $entry === null) {
			return;
		}
		Audit::record('route.wp_conflict', 'route', (string) $entry['id'], null, null,
			'WordPress ' . $post->post_type . ' #' . $post->ID . ' «' . mb_substr((string) $post->post_title, 0, 120) . '» was published at ' . $np->display
			. ', where the ' . $entry['type'] . ' route ' . $entry['id'] . ($entry['landing_id'] !== null ? ' of landing ' . $entry['landing_id'] : '') . ' answers: the post is unreachable at this address.');
	}

	/** Hooks::RESOURCE_CHANGED: a language group changed — purge the pages of its old and new members (hreflang). */
	public function resourceChanged(mixed $resource, mixed $previousRevision = null): void
	{
		if (!is_array($resource) || ($resource['type'] ?? null) !== LangGroups::TYPE) {
			return;
		}
		$groups = $this->c->get(LangGroups::class);
		$groups->forget();
		$old = null;
		if (is_int($previousRevision) && $this->c->has(ResourceStoreInterface::class)) {
			try {
				$old = $this->c->get(ResourceStoreInterface::class)->get((string) $resource['id'], $previousRevision)['payload'] ?? null;
			} catch (\Throwable) {
				$old = null;
			}
		}
		$this->c->get(RouteService::class)->schedulePurge($groups->urlsOfPayloads($old, $resource['payload'] ?? null));
	}

	public function resourceDeleted(mixed $resource): void
	{
		if (!is_array($resource) || ($resource['type'] ?? null) !== LangGroups::TYPE) {
			return;
		}
		$groups = $this->c->get(LangGroups::class);
		$groups->forget();
		$this->c->get(RouteService::class)->schedulePurge($groups->urlsOfPayloads($resource['payload'] ?? null));
	}

	/**
	 * trl_validate_resource (proposed hook of the resource store): integrity of lang_group payloads written
	 * through /resources directly.
	 */
	public function validateResource(mixed $errors, mixed $type = null, mixed $payload = null, mixed $projectId = null, mixed $resourceId = null): mixed
	{
		if ($type !== LangGroups::TYPE || !is_array($errors)) {
			return $errors;
		}
		return array_merge($errors, $this->c->get(LangGroups::class)->validate($payload, is_string($projectId) ? $projectId : '', is_string($resourceId) ? $resourceId : null, '/payload/members'));
	}

	/** Deactivation and re-activation: purge every live landing page (GET and HEAD keys). */
	public function purgeAllLive(): array
	{
		$urls = [];
		foreach ($this->c->get(RouteStore::class)->allActive() as $r) {
			if ($r['type'] === 'live') {
				$urls[] = Site::url((string) $r['path']);
			}
		}
		$report = [];
		if ($urls !== []) {
			foreach ($this->c->get(Registry::class)->all(Registry::PURGERS) as $p) {
				if ($p instanceof CachePurgerInterface) {
					$report[] = $p->purge($urls);
				}
			}
		}
		return $report;
	}

	private function landingIdByPost(int $postId): ?string
	{
		if ($postId <= 0 || !$this->c->has(LandingStoreInterface::class)) {
			return null;
		}
		$rec = $this->c->get(LandingStoreInterface::class)->findByPostId($postId);
		return is_array($rec) && isset($rec['id']) ? (string) $rec['id'] : null;
	}
}
