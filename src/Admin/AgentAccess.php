<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Admin;

use AsiaDevTeam\LandingBuilder\Api\Controller;

/**
 * The agent door (plugin AI-agent WP Access): the builder is managed only by the AI agent through it, so without
 * the door, with access turned off or with the builder's routes not allowed, nobody can manage landings.
 * Reads the door's own functions and its journal (option ai_agent_access_log); changes nothing.
 */
final class AgentAccess
{
	public const LOG_OPTION = 'ai_agent_access_log';
	public const SCREEN = 'tools.php?page=ai-agent-access';

	/** @var callable(string): ?callable */
	private $resolve;

	/** @param (callable(string): ?callable)|null $resolve a function of the door by name, or null (tests replace it) */
	public function __construct(?callable $resolve = null)
	{
		$this->resolve = $resolve ?? static fn (string $name): ?callable => function_exists($name) ? $name : null;
	}

	/**
	 * @return array{loaded: bool, enabled: bool, routes: bool, ok: bool, screen_url: ?string,
	 *               requests: list<array{t: int, what: string, status: int, id: int, title: string}>}
	 */
	public function state(int $requests = 10): array
	{
		$enabled = ($this->resolve)('ai_agent_access_enabled');
		$allowed = ($this->resolve)('ai_agent_access_route_allowed');
		$loaded = $enabled !== null;
		$on = $loaded && (bool) $enabled();
		$routes = $loaded && $allowed !== null && (bool) $allowed('/' . Controller::NS, 'GET');
		$out = [
			'loaded' => $loaded,
			'enabled' => $on,
			'routes' => $routes,
			'ok' => $loaded && $on && $routes,
			'screen_url' => ($this->resolve)('ai_agent_access_admin_page') !== null ? admin_url(self::SCREEN) : null,
			'requests' => [],
		];
		if ($loaded) {
			$log = get_option(self::LOG_OPTION, []);
			foreach (is_array($log) ? $log : [] as $row) {
				if (!is_array($row) || preg_match('~^[A-Z]+ /' . preg_quote(Controller::NS, '~') . '(/|$)~', (string) ($row['what'] ?? '')) !== 1) {
					continue;
				}
				$out['requests'][] = ['t' => (int) ($row['t'] ?? 0), 'what' => (string) $row['what'], 'status' => (int) ($row['status'] ?? 0), 'id' => (int) ($row['id'] ?? 0), 'title' => (string) ($row['title'] ?? '')];
				if (count($out['requests']) >= $requests) {
					break;
				}
			}
		}
		return $out;
	}
}
