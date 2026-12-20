<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;

/** Public URLs of landings in memory; check() reports a live route of a landing at its path. */
final class FakeRoutes implements RouteServiceInterface
{
	/** @param array<string, string> $urls landing id => public URL */
	public function __construct(public array $urls = [])
	{
	}

	public function normalize(string $path): string
	{
		return str_ends_with($path, '/') ? $path : $path . '/';
	}

	public function check(string $path, ?string $landingId = null, ?string $trailingSlash = null): array
	{
		$conflicts = [];
		foreach ($this->urls as $id => $url) {
			if ((string) parse_url($url, PHP_URL_PATH) === $path) {
				$conflicts[] = ['code' => 'trl_route_conflict', 'reason' => 'landing', 'object' => ['type' => 'route', 'route_type' => 'live', 'landing_id' => $id, 'path' => $path]];
			}
		}
		return ['available' => $conflicts === [], 'input' => $path, 'path' => $path, 'display_path' => $path, 'url' => '', 'trailing_slash' => 'always', 'conflicts' => $conflicts, 'warnings' => [], 'owned_route' => null, 'nginx_cache' => true];
	}

	public function publicUrl(string $landingId): ?string
	{
		return $this->urls[$landingId] ?? null;
	}

	public function routesOf(string $landingId): array
	{
		return ['live' => null, 'working' => null, 'retired' => null, 'previous' => [], 'final_url' => null];
	}

	public function reserve(string $landingId, array $route): ?array
	{
		return null;
	}

	public function activate(string $landingId, array $route, array $meta = []): array
	{
		return ['route' => [], 'previous' => null, 'purge_urls' => []];
	}

	public function retire(string $landingId, string $behavior, ?array $target = null, int $status = 301): array
	{
		return ['route' => null, 'purge_urls' => []];
	}

	public function release(string $landingId): array
	{
		return ['purge_urls' => [], 'changed' => []];
	}

	public function applyPublication(array $changes): array
	{
		return ['results' => [], 'purge_urls' => []];
	}

	public function schedulePurge(array $urls): void
	{
	}
}
