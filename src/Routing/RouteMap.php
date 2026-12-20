<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * The map of all active routes for the request handler (fast path): one
 * versioned object-cache key, so a request for an ordinary page of the site is answered "not ours" from
 * the map without touching the database; on a cache miss — one query loads the whole map.
 *
 * Version: the option trl_routes_map_version (autoloaded, read from alloptions), a new random value
 * after every committed change. A rolled-back change leaves the version as it was. Inside a
 * transaction the map is read straight from the database once (kept until invalidate(), the commit or a
 * rollback) and never stored in the object cache (uncommitted rows must not leak to other requests). Redis may evict the key at any time — the map is
 * only an acceleration; the table is the truth.
 *
 * Entry: { id, path, type, landing_id, status, target }.
 */
final class RouteMap
{
	public const OPTION = 'trl_routes_map_version';
	public const GROUP = 'trl';

	/** @var array{routes: array<string, array>, live: array<string, string>, owned: array<string, list<string>>}|null */
	private ?array $local = null;

	/** @var array{routes: array<string, array>, live: array<string, string>, owned: array<string, list<string>>}|null the map inside the current transaction */
	private ?array $txLocal = null;

	/**
	 * @param RouteStore|\Closure(): RouteStore $store resolved only when the map is (re)built
	 * @param int|\Closure(): int $ttl lifetime of the cache key, resolved only when the map is stored
	 */
	public function __construct(private RouteStore|\Closure $store, private int|\Closure $ttl = 86400)
	{
	}

	/** Entry of the active route at an address key (NormalizedPath::$key), or null. */
	public function lookup(string $key): ?array
	{
		return $this->data()['routes'][NormalizedPath::hashKey($key)] ?? null;
	}

	/** Entry by path hash. */
	public function lookupHash(string $hash): ?array
	{
		return $this->data()['routes'][$hash] ?? null;
	}

	/** The live route of a landing, or null. */
	public function liveOf(string $landingId): ?array
	{
		$hash = $this->data()['live'][$landingId] ?? null;
		return $hash !== null ? ($this->data()['routes'][$hash] ?? null) : null;
	}

	/** @return list<array> active routes owned by a landing */
	public function ownedBy(string $landingId): array
	{
		$d = $this->data();
		$out = [];
		foreach ($d['owned'][$landingId] ?? [] as $hash) {
			if (isset($d['routes'][$hash])) {
				$out[] = $d['routes'][$hash];
			}
		}
		return $out;
	}

	public function count(): int
	{
		return count($this->data()['routes']);
	}

	/**
	 * After a change of routes: inside a transaction — new version after commit, local copy dropped now
	 * and again after rollback; outside — at once.
	 */
	public function invalidate(): void
	{
		$this->local = null;
		$this->txLocal = null;
		Tx::afterRollback(function (): void {
			$this->local = null;
		});
		Tx::afterCommit(function (): void {
			$this->local = null;
			update_option(self::OPTION, bin2hex(random_bytes(8)), true);
		});
	}

	/** @return array{routes: array<string, array>, live: array<string, string>, owned: array<string, list<string>>} */
	private function data(): array
	{
		if (Tx::active()) {
			// uncommitted state: never in the object cache; kept for this transaction until a change of
			// routes (invalidate()), its commit or a rollback
			if ($this->txLocal === null) {
				$this->txLocal = $this->build();
				Tx::afterCommit(function (): void {
					$this->txLocal = null;
				});
				Tx::afterRollback(function (): void {
					$this->txLocal = null;
				});
			}
			return $this->txLocal;
		}
		if ($this->local !== null) {
			return $this->local;
		}
		$version = (string) get_option(self::OPTION, '0');
		$cacheKey = 'routes_map_' . $version;
		$found = false;
		$cached = wp_cache_get($cacheKey, self::GROUP, false, $found);
		if ($found && is_array($cached) && isset($cached['routes'], $cached['live'], $cached['owned'])) {
			return $this->local = $cached;
		}
		$data = $this->build();
		if ($this->ttl instanceof \Closure) {
			$this->ttl = (int) ($this->ttl)();
		}
		wp_cache_set($cacheKey, $data, self::GROUP, $this->ttl);
		return $this->local = $data;
	}

	/** @return array{routes: array<string, array>, live: array<string, string>, owned: array<string, list<string>>} */
	private function build(): array
	{
		if ($this->store instanceof \Closure) {
			$this->store = ($this->store)();
		}
		$routes = $live = $owned = [];
		foreach ($this->store->allActive() as $r) {
			$hash = (string) $r['path_hash'];
			$routes[$hash] = [
				'id' => (string) $r['id'],
				'path' => (string) $r['path'],
				'type' => (string) $r['type'],
				'landing_id' => $r['landing_id'] !== null ? (string) $r['landing_id'] : null,
				'status' => (int) $r['status_code'],
				'target' => is_array($r['target'] ?? null) ? $r['target'] : null,
			];
			if ($r['landing_id'] !== null) {
				$owned[(string) $r['landing_id']][] = $hash;
				if ($r['type'] === 'live') {
					$live[(string) $r['landing_id']] = $hash;
				}
			}
		}
		return ['routes' => $routes, 'live' => $live, 'owned' => $owned];
	}
}
