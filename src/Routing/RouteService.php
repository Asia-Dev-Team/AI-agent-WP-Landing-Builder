<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\CachePurgerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\Lang\LangGroups;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * Public paths of landings. Route types:
 * - live — the public URL of the published version of a landing (200, rendered by the Lifecycle module);
 * - working — the path reserved by the working copy (draft): answered with the module's own 404 + noindex;
 * - redirect — 301/302 to a landing (its current URL), a path or an external URL;
 * - gone — 410 (own minimal page, optional replacement URL);
 * - notfound — 404 (own page): an address taken out of service and still held.
 *
 * The target column (JSON) of a route:
 *   live:     { origin: "publish", meta: { indexable, expiry (Expiry), version_id } }
 *   working:  null
 *   redirect: { origin: "agent"|"publish"|"unpublish"|"release", to: RedirectTarget, rev, note }
 *   gone / notfound: { origin, replacement: ?RedirectTarget, rev, note }
 * "origin": who made the route — the agent (/redirects), publishing (old path of a moved landing),
 * taking down (unpublish), deleting the landing (release). "rev" — revision of agent-editable routes.
 *
 * Lifecycle methods (reserve, activate, retire, release, applyPublication) join the caller's transaction
 * (Tx::run is re-entrant); they return the URLs whose nginx cache must be purged — the caller purges
 * after commit (the Lifecycle module synchronously before answering). Own API operations purge themselves
 * through Tx::afterCommit.
 */
final class RouteService implements RouteServiceInterface
{
	public const TYPES = ['live', 'working', 'redirect', 'gone', 'notfound'];

	public function __construct(
		private readonly RouteStore $store,
		private readonly RouteMap $map,
		private readonly ConflictChecker $checker,
		private readonly Defaults $defaults,
		private readonly Container $c,
	) {
	}

	// ------------------------------------------------------------------ contract

	public function normalize(string $path): string
	{
		return PathNormalizer::normalize($path, $this->policy(null))->canonical;
	}

	/**
	 * @return array{available: bool, path: string, display_path: string, url: string, trailing_slash: string,
	 *               conflicts: list<array>, warnings: list<array>, owned_route: ?array}
	 */
	public function check(string $path, ?string $landingId = null, ?string $trailingSlash = null): array
	{
		$policy = $this->policy($trailingSlash);
		$np = PathNormalizer::normalize($path, $policy);
		$res = $this->checker->check($np, $landingId, ['tolerate_owned' => true]);
		return [
			'available' => $res['conflicts'] === [],
			'input' => $path,
			'path' => $np->canonical,
			'display_path' => $np->display,
			'url' => Site::url($np->canonical),
			'trailing_slash' => $policy,
			'conflicts' => $res['conflicts'],
			'warnings' => $res['warnings'],
			'owned_route' => $res['owned'] !== null ? $this->view($res['owned']) : null,
			'nginx_cache' => $this->isNginxCacheable($np->canonical),
		];
	}

	public function publicUrl(string $landingId): ?string
	{
		$live = $this->map->liveOf($landingId);
		return $live !== null ? Site::url($live['path']) : null;
	}

	// ------------------------------------------------------------------ helpers

	public function policy(?string $given): string
	{
		$p = $given ?? (string) $this->defaults->get('routing.trailing_slash');
		return in_array($p, PathNormalizer::POLICIES, true) ? $p : PathNormalizer::ALWAYS;
	}

	/** Pages with %XX in the path are cached by nginx unless cache.encoded_paths = bypass (then X-Accel-Expires: 0). */
	public function isNginxCacheable(string $canonical): bool
	{
		return !str_contains($canonical, '%') || $this->defaults->get('cache.encoded_paths') !== 'bypass';
	}

	/**
	 * Routes of a landing: live, working, retired (gone/notfound/redirect made on unpublish), and the
	 * redirects from its previous addresses.
	 *
	 * @return array{live: ?array, working: ?array, retired: ?array, previous: list<array>, final_url: ?string}
	 */
	public function routesOf(string $landingId): array
	{
		$out = ['live' => null, 'working' => null, 'retired' => null, 'previous' => [], 'final_url' => null];
		foreach ($this->store->activeByLanding($landingId) as $r) {
			$v = $this->view($r);
			$origin = $r['target']['origin'] ?? null;
			if ($r['type'] === 'live') {
				$out['live'] = $v;
			} elseif ($r['type'] === 'working') {
				$out['working'] = $v;
			} elseif ($origin === 'unpublish') {
				$out['retired'] = $v;
			} else {
				$out['previous'][] = $v;
			}
		}
		$out['final_url'] = $out['working']['url'] ?? $out['live']['url'] ?? null;
		return $out;
	}

	/** Public view of a route row. */
	public function view(array $r): array
	{
		$np = PathNormalizer::parseRequest((string) $r['path']);
		$t = is_array($r['target'] ?? null) ? $r['target'] : [];
		$v = [
			'id' => (string) $r['id'],
			'type' => (string) $r['type'],
			'path' => (string) $r['path'],
			'display_path' => $np?->display ?? (string) $r['path'],
			'url' => Site::url((string) $r['path']),
			'landing_id' => $r['landing_id'],
			'status_code' => (int) $r['status_code'],
			'active' => (bool) $r['active'],
			'origin' => $t['origin'] ?? null,
		];
		if ($r['type'] === 'redirect') {
			$v['target'] = $t['to'] ?? null;
			$v['target_url'] = isset($t['to']) ? $this->resolveTarget((array) $t['to']) : null;
		}
		if ($r['type'] === 'gone' || $r['type'] === 'notfound') {
			$v['replacement'] = $t['replacement'] ?? null;
			$v['replacement_url'] = isset($t['replacement']) ? $this->resolveTarget((array) $t['replacement']) : null;
		}
		if ($r['type'] === 'live') {
			$v['meta'] = $t['meta'] ?? null;
			$v['nginx_cache'] = $this->isNginxCacheable((string) $r['path']);
		}
		if (in_array($r['type'], ['redirect', 'gone', 'notfound'], true)) {
			$v['revision'] = (int) ($t['rev'] ?? 1);
			$v['note'] = $t['note'] ?? null;
		}
		$v['created_at'] = self::iso($r['created_at'] ?? null);
		$v['updated_at'] = self::iso($r['updated_at'] ?? null);
		return $v;
	}

	/** Absolute URL a target points to now; null for an unpublished landing. */
	public function resolveTarget(array $to): ?string
	{
		if (isset($to['landing_id'])) {
			return $this->publicUrl((string) $to['landing_id']);
		}
		if (isset($to['path'])) {
			return Site::url((string) $to['path']);
		}
		return isset($to['url']) ? (string) $to['url'] : null;
	}

	/** Purge the nginx cache of URLs after the transaction commits (all registered purgers). */
	public function schedulePurge(array $urls): void
	{
		$urls = array_values(array_unique(array_filter($urls, 'is_string')));
		if ($urls === []) {
			return;
		}
		Tx::afterCommit(function () use ($urls): void {
			foreach ($this->c->get(Registry::class)->all(Registry::PURGERS) as $purger) {
				if ($purger instanceof CachePurgerInterface) {
					$purger->purge($urls);
				}
			}
		});
	}

	// ------------------------------------------------------------------ lifecycle

	/**
	 * Reserve the path of the working copy:
	 * called on every save of the landing (trl_landing_saved) and by the Lifecycle module. The landing's
	 * own routes at the same address (live, retired, previous) already hold it. No path — the reservation
	 * is released.
	 *
	 * @param array $route document section "route": {path, trailing_slash?}
	 * @return array|null the working route (view), or null when no separate reservation is needed
	 * @throws TrlException trl_route_conflict, trl_route_invalid_path
	 */
	public function reserve(string $landingId, array $route): ?array
	{
		return Tx::run(function () use ($landingId, $route): ?array {
			$owned = $this->store->activeByLanding($landingId, true);
			$working = self::firstOfType($owned, 'working');
			$path = $route['path'] ?? null;
			if (!is_string($path) || $path === '') {
				if ($working !== null) {
					$this->store->delete($working['id']);
					Audit::record('route.release', 'route', $working['id'], null, null, 'Reservation released: the working copy has no path (' . $working['path'] . ').');
					$this->map->invalidate();
				}
				$this->syncPointers($landingId);
				return null;
			}
			$np = PathNormalizer::normalize($path, $this->policy($route['trailing_slash'] ?? null), '/route/path');
			foreach ($owned as $r) {
				if ($r['path_hash'] !== $np->hash()) {
					continue;
				}
				$changed = false;
				if ($working !== null && $working['id'] !== $r['id']) {
					$this->store->delete($working['id']);
					$changed = true;
				}
				if ($r['type'] === 'working' && $r['path'] !== $np->canonical) {
					$r = $this->store->update($r['id'], ['path' => $np->canonical]);
					$changed = true;
				}
				if ($changed) {
					Audit::record('route.reserve', 'route', $r['id'], null, null, 'Working copy path ' . $np->display . ' (held by the landing\'s own route).');
					$this->map->invalidate();
				}
				$this->syncPointers($landingId);
				return $r['type'] === 'working' ? $this->view($r) : null;
			}
			$res = $this->checker->check($np, $landingId);
			if ($res['conflicts'] !== []) {
				throw self::conflictException($res['conflicts'], '/route/path');
			}
			try {
				if ($working !== null) {
					$row = $this->store->update($working['id'], ['path' => $np->canonical, 'path_hash' => $np->hash()]);
					$summary = 'Working copy path changed ' . $working['path'] . ' → ' . $np->canonical . '.';
				} else {
					$id = $this->store->insert(['path' => $np->canonical, 'path_hash' => $np->hash(), 'type' => 'working', 'landing_id' => $landingId, 'target' => null, 'status_code' => 404, 'active' => true]);
					$row = $this->store->find($id) ?? throw new TrlException('trl_internal');
					$summary = 'Path ' . $np->canonical . ' reserved for the working copy.';
				}
			} catch (TrlException $e) {
				throw $e->errorCode === 'trl_conflict' ? self::takenException($np, '/route/path') : $e;
			}
			Audit::record('route.reserve', 'route', $row['id'], null, null, $summary . ' Landing ' . $landingId . '.');
			$this->map->invalidate();
			$this->syncPointers($landingId);
			return $this->view($row);
		});
	}

	/**
	 * Publishing (Lifecycle, inside its transaction): the landing's live route moves to the path of the
	 * published version. The previous public address (old live route, or the route left on unpublish)
	 * becomes a redirect to the landing by redirect_from_previous (301 | 302 | "none" — the address is freed).
	 * A path the landing does not hold yet is checked again (WordPress content may have appeared since
	 * the reservation); a path it already serves is not (the landing keeps answering on it).
	 *
	 * @param array $route document section "route" of the published version: {path, trailing_slash?, redirect_from_previous?}
	 * @param array $meta  {indexable?: bool, expiry?: array (see Expiry), version_id?: string}
	 * @return array{route: array, previous: ?array, purge_urls: list<string>}
	 * @throws TrlException trl_route_conflict, trl_route_invalid_path
	 */
	public function activate(string $landingId, array $route, array $meta = []): array
	{
		return Tx::run(function () use ($landingId, $route, $meta): array {
			$path = $route['path'] ?? null;
			if (!is_string($path) || $path === '') {
				throw new TrlException('trl_route_invalid_path', 'The landing has no public path (document /route/path).', [
					Errors::item('trl_route_invalid_path', 'A public path is required to publish.', '/route/path', $landingId, 'required'),
				]);
			}
			$np = PathNormalizer::normalize($path, $this->policy($route['trailing_slash'] ?? null), '/route/path');
			$redirectOld = $route['redirect_from_previous'] ?? $this->defaults->get('routing.redirect_from_previous');
			$owned = $this->store->activeByLanding($landingId, true);
			$atKey = $this->store->activeByHash($np->hash(), true);
			if ($atKey !== null && $atKey['landing_id'] !== $landingId) {
				$res = $this->checker->check($np, $landingId, ['wordpress' => false]);
				throw self::conflictException($res['conflicts'] ?: [$this->checker->item(ConflictChecker::ROUTE_REASONS[$atKey['type']] ?? 'redirect', 'route_' . $atKey['type'], 'The address is taken by route ' . $atKey['id'] . '.', ['type' => 'route', 'id' => $atKey['id']])], '/route/path');
			}
			$live = self::firstOfType($owned, 'live');
			$alreadyLiveHere = $live !== null && $live['path_hash'] === $np->hash();
			if (!$alreadyLiveHere) {
				$res = $this->checker->check($np, $landingId, ['routes' => false, 'fresh' => true]);
				if ($res['conflicts'] !== []) {
					throw self::conflictException($res['conflicts'], '/route/path');
				}
			}
			$purge = [Site::url($np->canonical)];
			$target = ['origin' => 'publish', 'meta' => [
				'indexable' => (bool) ($meta['indexable'] ?? true),
				'expiry' => Expiry::normalize($meta['expiry'] ?? null),
				'version_id' => isset($meta['version_id']) && is_string($meta['version_id']) ? $meta['version_id'] : null,
			]];
			if ($atKey !== null) {
				if ($atKey['path'] !== $np->canonical) {
					$purge[] = Site::url($atKey['path']);
				}
				$row = $this->store->update($atKey['id'], ['type' => 'live', 'path' => $np->canonical, 'status_code' => 200, 'target' => $target, 'landing_id' => $landingId]);
			} else {
				$id = $this->store->insert(['path' => $np->canonical, 'path_hash' => $np->hash(), 'type' => 'live', 'landing_id' => $landingId, 'target' => $target, 'status_code' => 200, 'active' => true]);
				$row = $this->store->find($id) ?? throw new TrlException('trl_internal');
			}

			// previous public addresses of the landing: old live route, route left on unpublish
			$previous = null;
			foreach ($owned as $r) {
				if ($r['path_hash'] === $np->hash()) {
					continue;
				}
				$isPrevLive = $r['type'] === 'live';
				$isRetired = ($r['target']['origin'] ?? null) === 'unpublish';
				if (!$isPrevLive && !$isRetired) {
					continue;
				}
				$purge[] = Site::url($r['path']);
				if ($redirectOld === 301 || $redirectOld === 302 || $redirectOld === '301' || $redirectOld === '302') {
					$previous = $this->store->update($r['id'], ['type' => 'redirect', 'status_code' => (int) $redirectOld, 'target' => ['origin' => 'publish', 'to' => ['landing_id' => $landingId], 'rev' => (int) ($r['target']['rev'] ?? 0) + 1, 'note' => null]]);
				} elseif ($isPrevLive) {
					$this->store->delete($r['id']);
					$previous = $r + ['deleted' => true];
				}
			}
			Audit::record('route.activate', 'route', $row['id'], null, null, 'Landing ' . $landingId . ' published at ' . $np->canonical
				. ($previous !== null ? '; previous address ' . $previous['path'] . (isset($previous['deleted']) ? ' freed' : ' redirects (' . $redirectOld . ')') : '') . '.');
			$this->map->invalidate();
			$this->syncPointers($landingId);
			$purge = array_merge($purge, $this->neighborUrls($landingId));
			return ['route' => $this->view($row), 'previous' => $previous !== null && !isset($previous['deleted']) ? $this->view($previous) : $previous, 'purge_urls' => array_values(array_unique($purge))];
		});
	}

	/**
	 * Taking a landing down (404, 410 or redirect to a replacement URL): its live route becomes
	 * notfound / gone (optional replacement URL shown on the page) / redirect (301|302).
	 *
	 * @param string $behavior "404" | "410" | "redirect"
	 * @param array|null $target RedirectTarget: required for "redirect", the replacement for 404/410
	 * @return array{route: ?array, purge_urls: list<string>}
	 */
	public function retire(string $landingId, string $behavior, ?array $target = null, int $status = 301): array
	{
		return Tx::run(function () use ($landingId, $behavior, $target, $status): array {
			if (!in_array($behavior, ['404', '410', 'redirect'], true)) {
				throw TrlException::of('trl_validation_failed', 'Behavior must be 404, 410 or redirect.', '/behavior', $landingId, 'enum', ['404', '410', 'redirect']);
			}
			$live = self::firstOfType($this->store->activeByLanding($landingId, true), 'live');
			if ($live === null) {
				return ['route' => null, 'purge_urls' => []];
			}
			$to = $target !== null ? RedirectTarget::parse($target, '/target') : null;
			$np = PathNormalizer::parseRequest($live['path']) ?? throw new TrlException('trl_internal', 'Stored path is invalid.');
			if ($behavior === 'redirect') {
				if ($to === null) {
					throw TrlException::of('trl_route_invalid_target', 'A redirect needs a target (landing_id, path or url).', '/target', $landingId, 'required');
				}
				if (($to['landing_id'] ?? null) === $landingId) {
					throw TrlException::of('trl_route_redirect_loop', 'A landing cannot redirect to itself.', '/target', $landingId, 'loop');
				}
				if (!in_array($status, [301, 302], true)) {
					throw TrlException::of('trl_validation_failed', 'Redirect status must be 301 or 302.', '/status', $landingId, 'enum', [301, 302]);
				}
				$this->assertGraph($np, $to, $live['id']);
				$fields = ['type' => 'redirect', 'status_code' => $status, 'target' => ['origin' => 'unpublish', 'to' => $to, 'rev' => 1, 'note' => null]];
			} else {
				$fields = ['type' => $behavior === '410' ? 'gone' : 'notfound', 'status_code' => (int) $behavior, 'target' => ['origin' => 'unpublish', 'replacement' => $to, 'rev' => 1, 'note' => null]];
			}
			$row = $this->store->update($live['id'], $fields);
			$this->syncPointers($landingId);
			Audit::record('route.retire', 'route', $row['id'], null, null, 'Landing ' . $landingId . ' taken down at ' . $live['path'] . ': ' . $behavior . ($to !== null ? ' → ' . (string) ($this->resolveTarget($to) ?? json_encode($to)) : '') . '.');
			$this->map->invalidate();
			return ['route' => $this->view($row), 'purge_urls' => array_values(array_unique(array_merge([Site::url($live['path'])], $this->neighborUrls($landingId))))];
		});
	}

	/**
	 * The landing is deleted: its reservation is dropped; addresses it served keep answering 410 (or the
	 * 404/410 they had) without an owner; redirects and replacements pointing to it become 410.
	 *
	 * @return array{purge_urls: list<string>, changed: list<string>}
	 */
	public function release(string $landingId): array
	{
		return Tx::run(function () use ($landingId): array {
			$purge = $changed = [];
			foreach ($this->store->activeByLanding($landingId, true) as $r) {
				if ($r['type'] === 'working') {
					$this->store->delete($r['id']);
				} elseif ($r['type'] === 'live' || $r['type'] === 'redirect') {
					$purge[] = Site::url($r['path']);
					$this->store->update($r['id'], ['type' => 'gone', 'status_code' => 410, 'landing_id' => null, 'target' => ['origin' => 'release', 'replacement' => null, 'rev' => (int) ($r['target']['rev'] ?? 0) + 1, 'note' => 'Landing ' . $landingId . ' deleted.']]);
				} else {
					$this->store->update($r['id'], ['landing_id' => null]);
				}
				$changed[] = $r['id'];
			}
			foreach ($this->store->activeReferencing($landingId) as $r) {
				if (in_array($r['id'], $changed, true)) {
					continue;
				}
				$t = (array) $r['target'];
				if ($r['type'] === 'redirect') {
					$this->store->update($r['id'], ['type' => 'gone', 'status_code' => 410, 'target' => ['origin' => 'release', 'replacement' => null, 'rev' => (int) ($t['rev'] ?? 0) + 1, 'note' => 'Redirect target landing ' . $landingId . ' deleted.']]);
				} else {
					$t['replacement'] = null;
					$t['rev'] = (int) ($t['rev'] ?? 0) + 1;
					$this->store->update($r['id'], ['target' => $t]);
				}
				$changed[] = $r['id'];
			}
			if ($changed !== []) {
				Audit::record('route.release', 'landing', $landingId, null, null, 'Landing deleted: routes ' . implode(', ', $changed) . ' released or turned into 410.');
				$this->map->invalidate();
			}
			return ['purge_urls' => array_values(array_unique($purge)), 'changed' => $changed];
		});
	}

	/**
	 * Switch the routes of many landings in one call (batch publish / rollback).
	 * Each change: {landing_id, action: "publish", route, meta?} or {landing_id, action: "unpublish",
	 * behavior, target?, status?}. All or nothing (one transaction).
	 *
	 * @param list<array> $changes
	 * @return array{results: list<array>, purge_urls: list<string>}
	 */
	public function applyPublication(array $changes): array
	{
		return Tx::run(function () use ($changes): array {
			$results = $purge = [];
			foreach ($changes as $i => $ch) {
				$id = (string) ($ch['landing_id'] ?? '');
				$res = match ($ch['action'] ?? '') {
					'publish' => $this->activate($id, (array) ($ch['route'] ?? []), (array) ($ch['meta'] ?? [])),
					'unpublish' => $this->retire($id, (string) ($ch['behavior'] ?? '404'), isset($ch['target']) ? (array) $ch['target'] : null, (int) ($ch['status'] ?? 301)),
					default => throw TrlException::of('trl_validation_failed', 'action must be publish or unpublish.', "/{$i}/action", $id, 'enum', ['publish', 'unpublish']),
				};
				$results[] = ['landing_id' => $id] + $res;
				array_push($purge, ...$res['purge_urls']);
			}
			return ['results' => $results, 'purge_urls' => array_values(array_unique($purge))];
		});
	}

	// ------------------------------------------------------------------ redirects (agent API)

	/** @return array redirect view */
	public function getRedirect(string $id): array
	{
		$r = $this->store->find($id);
		if ($r === null || $r['type'] !== 'redirect' || !$r['active']) {
			throw TrlException::notFound('Redirect', $id);
		}
		return $this->redirectView($r);
	}

	/**
	 * @param array $input {source, target, status?, note?}
	 * @return array redirect view (would-be view on dry run)
	 */
	public function createRedirect(array $input, bool $dryRun = false): array
	{
		[$np, $to, $status, $note] = $this->redirectInput($input);
		return Tx::run(function () use ($np, $to, $status, $note, $dryRun): array {
			$res = $this->checker->check($np, null);
			if ($res['conflicts'] !== []) {
				throw self::conflictException($res['conflicts'], '/source');
			}
			$this->assertTargetLanding($to);
			$this->assertGraph($np, $to, null);
			$row = ['path' => $np->canonical, 'path_hash' => $np->hash(), 'type' => 'redirect', 'landing_id' => null, 'target' => ['origin' => 'agent', 'to' => $to, 'rev' => 1, 'note' => $note], 'status_code' => $status, 'active' => true];
			if ($dryRun) {
				return $this->redirectView($row + ['id' => null, 'created_at' => null, 'updated_at' => null]) + ['dry_run' => true, 'warnings' => $res['warnings']];
			}
			try {
				$id = $this->store->insert($row);
			} catch (TrlException $e) {
				throw $e->errorCode === 'trl_conflict' ? self::takenException($np, '/source') : $e;
			}
			$saved = $this->store->find($id) ?? throw new TrlException('trl_internal');
			Audit::record('redirect.create', 'route', $id, null, 1, 'Redirect ' . $np->canonical . ' → ' . self::targetLabel($to) . " ({$status}).", null, $note);
			$this->map->invalidate();
			$this->schedulePurge([Site::url($np->canonical)]);
			return $this->redirectView($saved) + ['warnings' => $res['warnings']];
		});
	}

	/**
	 * Full replacement of a redirect (PUT) — PATCH builds the full input from the current view.
	 *
	 * @return array redirect view
	 */
	public function updateRedirect(string $id, array $input, int $expectedRevision, bool $dryRun = false): array
	{
		return Tx::run(function () use ($id, $input, $expectedRevision, $dryRun): array {
			$cur = $dryRun ? $this->store->find($id) : $this->store->lock($id);
			if ($cur === null || $cur['type'] !== 'redirect' || !$cur['active']) {
				throw TrlException::notFound('Redirect', $id);
			}
			$rev = (int) ($cur['target']['rev'] ?? 1);
			if ($rev !== $expectedRevision) {
				throw new TrlException('trl_revision_conflict', '', [Errors::item('trl_revision_conflict', null, '/revision', $id, 'stale_revision', [$rev])], null, ['current_revision' => $rev]);
			}
			[$np, $to, $status, $note] = $this->redirectInput($input);
			$warnings = [];
			if ($np->hash() !== $cur['path_hash']) {
				$res = $this->checker->check($np, $cur['landing_id'], ['exclude_route_id' => $id]);
				if ($res['conflicts'] !== []) {
					throw self::conflictException($res['conflicts'], '/source');
				}
				$warnings = $res['warnings'];
			}
			$this->assertTargetLanding($to);
			$this->assertGraph($np, $to, $id);
			$target = ['origin' => $cur['target']['origin'] ?? 'agent', 'to' => $to, 'rev' => $rev + 1, 'note' => $note];
			$fields = ['path' => $np->canonical, 'path_hash' => $np->hash(), 'status_code' => $status, 'target' => $target];
			if ($dryRun) {
				return $this->redirectView(array_merge($cur, $fields)) + ['dry_run' => true, 'warnings' => $warnings];
			}
			try {
				$row = $this->store->update($id, $fields);
			} catch (TrlException $e) {
				throw $e->errorCode === 'trl_conflict' ? self::takenException($np, '/source') : $e;
			}
			Audit::record('redirect.update', 'route', $id, $rev, $rev + 1, 'Redirect ' . $np->canonical . ' → ' . self::targetLabel($to) . " ({$status})" . ($cur['path'] !== $np->canonical ? ', was from ' . $cur['path'] : '') . '.', null, $note);
			$this->map->invalidate();
			$this->schedulePurge([Site::url($cur['path']), Site::url($np->canonical)]);
			return $this->redirectView($row) + ['warnings' => $warnings];
		});
	}

	public function deleteRedirect(string $id, ?string $note = null): array
	{
		return $this->deleteRoute($id, $note, ['redirect']);
	}

	/**
	 * Delete a route the agent may free: redirect, gone, notfound (live and working routes follow the
	 * landing: change its path, unpublish or delete it).
	 *
	 * @param list<string> $types allowed types
	 * @return array the deleted route (view)
	 */
	public function deleteRoute(string $id, ?string $note = null, array $types = ['redirect', 'gone', 'notfound']): array
	{
		return Tx::run(function () use ($id, $note, $types): array {
			$r = $this->store->lock($id);
			if ($r === null || !$r['active'] || !in_array($r['type'], $types, true)) {
				if ($r !== null && in_array($r['type'], ['live', 'working'], true)) {
					throw TrlException::of('trl_route_protected', 'A ' . $r['type'] . ' route follows its landing: change the landing path, unpublish or delete the landing.', null, $id, 'protected_type', $types);
				}
				throw TrlException::notFound('Route', $id);
			}
			$this->store->delete($id);
			Audit::record($r['type'] === 'redirect' ? 'redirect.delete' : 'route.delete', 'route', $id, (int) ($r['target']['rev'] ?? 1), null, ucfirst($r['type']) . ' route ' . $r['path'] . ' deleted; the address is free.', null, $note);
			$this->map->invalidate();
			$this->schedulePurge([Site::url($r['path'])]);
			return $this->view($r);
		});
	}

	public function redirectView(array $r): array
	{
		$t = is_array($r['target'] ?? null) ? $r['target'] : [];
		$np = PathNormalizer::parseRequest((string) $r['path']);
		$to = $t['to'] ?? null;
		$id = $r['id'] ?? null;
		return [
			'id' => $id,
			'title' => ($np?->display ?? $r['path']) . ' → ' . (is_array($to) ? self::targetLabel($to) : '?') . ($id !== null ? ' · ' . $id : ''),
			'source' => (string) $r['path'],
			'source_display' => $np?->display ?? (string) $r['path'],
			'source_url' => Site::url((string) $r['path']),
			'target' => $to,
			'target_url' => is_array($to) ? $this->resolveTarget($to) : null,
			'status' => (int) $r['status_code'],
			'owner_landing_id' => $r['landing_id'] ?? null,
			'origin' => $t['origin'] ?? 'agent',
			'note' => $t['note'] ?? null,
			'revision' => (int) ($t['rev'] ?? 1),
			'created_at' => self::iso($r['created_at'] ?? null),
			'updated_at' => self::iso($r['updated_at'] ?? null),
		];
	}

	/** Stored UTC datetime → ISO 8601 ("2026-12-19T10:00:00Z"), as the other modules answer. */
	public static function iso(?string $date): ?string
	{
		return $date === null || $date === '' ? null : str_replace(' ', 'T', substr($date, 0, 19)) . 'Z';
	}

	/**
	 * Current conflicts of active routes with WordPress content and the server (posts published later on a
	 * landing path, new files…), a page of routes at a time.
	 *
	 * @return array{items: list<array>, total: int}
	 */
	public function currentConflicts(int $limit, int $offset): array
	{
		$page = $this->store->list(['active' => true], null, 'created_at', 'asc', $limit, $offset);
		$items = [];
		foreach ($page['items'] as $r) {
			$np = PathNormalizer::parseRequest((string) $r['path']);
			if ($np === null) {
				continue;
			}
			$res = $this->checker->check($np, $r['landing_id'], ['routes' => false]);
			if ($res['conflicts'] !== []) {
				$items[] = ['route' => $this->view($r), 'conflicts' => $res['conflicts']];
			}
		}
		return ['items' => $items, 'total' => $page['total']];
	}

	// ------------------------------------------------------------------ internals

	/**
	 * Write live_route_id / working_route_id of the landing record when they differ from the routes (no revision
	 * change: lifecycle fields of LandingStoreInterface::updateRecord). The routes table stays the source of truth.
	 */
	public function syncPointers(string $landingId): void
	{
		if (!$this->c->has(LandingStoreInterface::class)) {
			return;
		}
		$landings = $this->c->get(LandingStoreInterface::class);
		if (!$landings->exists($landingId)) {
			return;
		}
		$live = $working = null;
		foreach ($this->store->activeByLanding($landingId) as $r) {
			if ($r['type'] === 'live') {
				$live = $r['id'];
			} elseif ($r['type'] === 'working') {
				$working = $r['id'];
			}
		}
		$rec = $landings->get($landingId);
		$fields = [];
		if (array_key_exists('live_route_id', $rec) && $rec['live_route_id'] !== $live) {
			$fields['live_route_id'] = $live;
		}
		if (array_key_exists('working_route_id', $rec) && $rec['working_route_id'] !== $working) {
			$fields['working_route_id'] = $working;
		}
		if ($fields !== []) {
			$landings->updateRecord($landingId, $fields, null, 'route.pointers', 'Route pointers of the landing updated.');
		}
	}


	/** URLs of the other published members of the landing's language group (their hreflang changes). */
	public function neighborUrls(string $landingId): array
	{
		try {
			return $this->c->has(LangGroups::class) ? $this->c->get(LangGroups::class)->neighborUrls($landingId) : [];
		} catch (\Throwable) {
			return [];
		}
	}

	/** @return array{0: NormalizedPath, 1: array, 2: int, 3: ?string} */
	private function redirectInput(array $input): array
	{
		$errors = [];
		$unknown = array_diff(array_keys($input), ['source', 'target', 'status', 'note', 'trailing_slash', 'id', 'revision']);
		foreach ($unknown as $k) {
			$errors[] = Errors::item('trl_validation_failed', 'Unknown field.', '/' . $k, null, 'additional_property', ['source', 'target', 'status', 'note', 'trailing_slash']);
		}
		if (!isset($input['source']) || !is_string($input['source'])) {
			$errors[] = Errors::item('trl_validation_failed', 'source (path) is required.', '/source', null, 'required');
		}
		if (!array_key_exists('target', $input)) {
			$errors[] = Errors::item('trl_validation_failed', 'target is required: {landing_id} | {path} | {url}.', '/target', null, 'required');
		}
		$status = $input['status'] ?? 301;
		if (!in_array($status, [301, 302], true)) {
			$errors[] = Errors::item('trl_validation_failed', 'status must be 301 or 302.', '/status', null, 'enum', [301, 302]);
		}
		$note = $input['note'] ?? null;
		if ($note !== null && (!is_string($note) || mb_strlen($note) > 2000)) {
			$errors[] = Errors::item('trl_validation_failed', 'note must be a string up to 2000 characters.', '/note', null, 'type');
		}
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$source = (string) $input['source'];
		$policy = isset($input['trailing_slash']) ? $this->policy((string) $input['trailing_slash']) : (str_ends_with($source, '/') ? PathNormalizer::ALWAYS : PathNormalizer::NEVER);
		$np = PathNormalizer::normalize($source, $policy, '/source');
		$to = RedirectTarget::parse($input['target'], '/target');
		return [$np, $to, (int) $status, $note];
	}

	private function assertTargetLanding(array $to): void
	{
		if (!isset($to['landing_id']) || !$this->c->has(LandingStoreInterface::class)) {
			return;
		}
		if (!$this->c->get(LandingStoreInterface::class)->exists((string) $to['landing_id'])) {
			throw TrlException::of('trl_route_invalid_target', 'Landing not found.', '/target/landing_id', (string) $to['landing_id'], 'not_found');
		}
	}

	/** @throws TrlException trl_route_redirect_loop | trl_route_redirect_chain */
	private function assertGraph(NormalizedPath $source, array $to, ?string $excludeId): void
	{
		$routes = array_values(array_filter($this->store->allActive(), static fn (array $r): bool => $r['id'] !== $excludeId));
		$g = (new RedirectGraph($routes, Site::host()))->check($source, $to);
		if ($g['loop'] !== null) {
			$msg = 'Redirect loop: ' . implode(' → ', $g['loop']) . '.';
			throw new TrlException('trl_route_redirect_loop', $msg, [Errors::item('trl_route_redirect_loop', $msg, '/target', null, 'loop', $g['loop'])], null, ['chain' => $g['loop']]);
		}
		if ($g['chain'] !== null && !$this->defaults->get('routing.allow_redirect_chains')) {
			$msg = 'Redirect chain: ' . implode(' → ', $g['chain']) . '. Point every redirect straight at the final address (or allow chains: routing.allow_redirect_chains).';
			throw new TrlException('trl_route_redirect_chain', $msg, [Errors::item('trl_route_redirect_chain', $msg, '/target', null, 'chain', $g['chain'])], null, ['chain' => $g['chain']]);
		}
	}

	/** @param list<array> $conflicts ConflictChecker items */
	public static function conflictException(array $conflicts, string $pointer): TrlException
	{
		$items = [];
		foreach ($conflicts as $c) {
			$o = $c['object'] ?? [];
			$entity = isset($o['id']) ? (($o['type'] ?? '') === 'route' ? (string) $o['id'] : ($o['type'] ?? 'object') . ':' . $o['id']) : null;
			$items[] = Errors::item('trl_route_conflict', $c['message'], $pointer, $entity, $c['reason'], null);
		}
		$first = $conflicts[0]['message'] ?? 'The path is not available.';
		return new TrlException('trl_route_conflict', 'The path is not available: ' . $first, $items, null, ['conflicts' => $conflicts]);
	}

	private static function takenException(NormalizedPath $np, string $pointer): TrlException
	{
		$msg = 'The address ' . $np->display . ' was taken by another route at the same moment.';
		return new TrlException('trl_route_conflict', $msg, [Errors::item('trl_route_conflict', $msg, $pointer, null, 'landing', null, true)], null, ['conflicts' => []]);
	}

	private static function targetLabel(array $to): string
	{
		return (string) ($to['path'] ?? $to['url'] ?? (isset($to['landing_id']) ? 'landing ' . $to['landing_id'] : '?'));
	}

	/** @param list<array> $rows */
	private static function firstOfType(array $rows, string $type): ?array
	{
		foreach ($rows as $r) {
			if ($r['type'] === $type) {
				return $r;
			}
		}
		return null;
	}
}
