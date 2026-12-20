<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Admin\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/** Routes of landings for the dashboard tests: live / working path per landing (route views as RouteService::view()). */
final class FakeRoutes implements RouteServiceInterface
{
	/** @var array<string, array{live: ?string, working: ?string}> landing id => paths */
	public array $paths = [];

	public function set(string $landingId, ?string $live, ?string $working): void
	{
		$this->paths[$landingId] = ['live' => $live, 'working' => $working];
	}

	/** Route rows as the route store keeps them (for FakeRouteStore). @return list<array> */
	public function rows(): array
	{
		$out = [];
		foreach ($this->paths as $id => $p) {
			foreach (['live', 'working'] as $type) {
				if ($p[$type] !== null) {
					$out[] = ['id' => 'rte_' . $type . '_' . $id, 'type' => $type, 'path' => $p[$type], 'landing_id' => $id, 'active' => 1];
				}
			}
		}
		return $out;
	}

	public function normalize(string $path): string
	{
		return $path;
	}

	public function check(string $path, ?string $landingId = null, ?string $trailingSlash = null): array
	{
		throw new \LogicException('not used by the dashboard');
	}

	public function publicUrl(string $landingId): ?string
	{
		$live = $this->paths[$landingId]['live'] ?? null;
		return $live === null ? null : 'http://example.test' . $live;
	}

	public function routesOf(string $landingId): array
	{
		$view = static fn (?string $path, string $type): ?array => $path === null ? null : [
			'id' => 'rte_' . $type . '_' . $landingId, 'type' => $type, 'path' => $path, 'display_path' => $path,
			'url' => 'http://example.test' . $path, 'landing_id' => $landingId, 'status_code' => 200, 'active' => true, 'origin' => null,
		];
		$p = $this->paths[$landingId] ?? ['live' => null, 'working' => null];
		$live = $view($p['live'], 'live');
		$working = $view($p['working'], 'working');
		return ['live' => $live, 'working' => $working, 'retired' => null, 'previous' => [], 'final_url' => $working['url'] ?? $live['url'] ?? null];
	}

	public function reserve(string $landingId, array $route): ?array
	{
		return null;
	}

	public function activate(string $landingId, array $route, array $meta = []): array
	{
		throw new \LogicException('not used by the dashboard');
	}

	public function retire(string $landingId, string $behavior, ?array $target = null, int $status = 301): array
	{
		throw new \LogicException('not used by the dashboard');
	}

	public function release(string $landingId): array
	{
		return ['purge_urls' => [], 'changed' => []];
	}

	public function applyPublication(array $changes): array
	{
		throw new \LogicException('not used by the dashboard');
	}

	public function schedulePurge(array $urls): void
	{
	}
}

/** Route store for the address search: list() with type / active filters and a substring of the path. */
final class FakeRouteStore implements RouteStore
{
	/** @var list<array{filters: array, search: ?string}> */
	public array $calls = [];

	public function __construct(private readonly FakeRoutes $routes)
	{
	}

	public function find(string $id): ?array
	{
		return null;
	}

	public function lock(string $id): ?array
	{
		return null;
	}

	public function activeByHash(string $hash, bool $lock = false): ?array
	{
		return null;
	}

	public function activeByLanding(string $landingId, bool $lock = false): array
	{
		return [];
	}

	public function allActive(): array
	{
		return $this->routes->rows();
	}

	public function activeReferencing(string $landingId): array
	{
		return [];
	}

	public function insert(array $row): string
	{
		throw new \LogicException('read only');
	}

	public function update(string $id, array $fields): array
	{
		throw new \LogicException('read only');
	}

	public function delete(string $id): bool
	{
		throw new \LogicException('read only');
	}

	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array
	{
		$this->calls[] = ['filters' => $filters, 'search' => $search];
		$rows = array_values(array_filter($this->routes->rows(), static fn (array $r): bool
			=> (!isset($filters['type']) || in_array($r['type'], (array) $filters['type'], true))
			&& ($search === null || $search === '' || str_contains(mb_strtolower(rawurldecode($r['path'])), mb_strtolower(rawurldecode($search))))));
		return ['items' => array_slice($rows, $offset, $limit), 'total' => count($rows)];
	}
}
