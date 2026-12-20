<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/**
 * Registry of the module's REST routes. Filled by Controller::route() on rest_api_init.
 * Used by POST /batch (direct dispatch of sub-operations, bypassing the REST server so that a
 * batch counts as one request for the agent rate limit) and by the OpenAPI generator.
 */
final class Routes
{
	/**
	 * @var list<array{
	 *   template:string, regex:string, methods:list<string>, callback:callable, permission:callable,
	 *   summary:string, description:string, tags:list<string>, params:array<string,string>,
	 *   request:?string, response:?string, query:array, batch:bool, tx:bool, dry_run:bool,
	 *   confirm:string|false, idempotent:bool, args:array
	 * }>
	 */
	private array $routes = [];

	public function add(array $route): void
	{
		$this->routes[] = $route;
	}

	public function all(): array
	{
		return $this->routes;
	}

	/**
	 * Find the route for a method and a path relative to the namespace, e.g. "/landings/lnd_…".
	 *
	 * @return array{0: array, 1: array<string,string>}|null route and URL params
	 */
	public function match(string $method, string $path): ?array
	{
		$method = strtoupper($method);
		// like the WordPress REST server: a trailing slash does not matter
		$path = rtrim($path, '/');
		if ($path === '') {
			$path = '/';
		}
		foreach ($this->routes as $r) {
			if (!in_array($method, $r['methods'], true)) {
				continue;
			}
			// case-insensitive, like the WordPress REST server
			if (preg_match('#^' . str_replace('#', '\\#', $r['regex']) . '$#Di', $path, $m)) {
				$params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
				return [$r, array_map('rawurldecode', $params)];
			}
		}
		return null;
	}
}
