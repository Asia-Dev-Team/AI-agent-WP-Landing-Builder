<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\Builder;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Describe module (I): machine-readable self-description of the builder (defaults documented): OpenAPI 3.1 generated from the core route registry and the schema
 * registry (GET /openapi), checked examples (GET /registry/examples), links from GET / of the core to the
 * registries of the modules and to the examples.
 * Nothing is stored: everything is computed from the installed modules on each request.
 */
final class DescribeModule implements ModuleInterface
{
	public function id(): string
	{
		return 'describe';
	}

	public function register(Container $c): void
	{
		$c->set(Examples::class, static fn (Container $c): Examples => new Examples($c));
		$c->set(Builder::class, static fn (Container $c): Builder => new Builder($c->get(Routes::class), $c->get(SchemaRegistry::class), $c->get(Defaults::class), $c->get(Examples::class)));
		$c->get(Defaults::class)->define(
			Builder::BASE_URL_KEY,
			'',
			['type' => 'string', 'maxLength' => 300, 'pattern' => '^(https?://[^\\s]+)?$'],
			'Address of the API as the agent reaches it (the agent door): the first server of GET /openapi and the base of the links of GET /. Empty — this site\'s REST address. Set per environment with TRL_DEFAULTS in wp-config.php.',
			'describe',
			true,
		);
		ApiSchemas::register($c->get(SchemaRegistry::class));

		$c->get(Registry::class)->add(Registry::CONTROLLERS, new DescribeController($c));
	}

	public function boot(Container $c): void
	{
		add_filter('rest_post_dispatch', static fn (mixed $response, mixed $server = null, mixed $request = null): mixed => self::gateErrors(self::rootLinks($c, $response, $request), $request), 15, 3);
	}

	/**
	 * Links of GET / (the core entry point) to the rest of the self-description: the core lists openapi,
	 * schemas, defaults, errors; Describe adds the registries of the modules and the examples. Existing
	 * keys are never replaced. Every link starts with the address of the API for the agent
	 * (describe.agent_base_url). Only the namespace index route is touched (inside POST /batch GET / is
	 * answered without the links added here — the batch calls the handler directly; the core links are
	 * built for the agent there too, Controller::agentUrl()).
	 */
	public static function rootLinks(Container $c, mixed $response, mixed $request): mixed
	{
		if (!$response instanceof \WP_HTTP_Response || !$request instanceof \WP_REST_Request || $request->get_method() !== 'GET') {
			return $response;
		}
		$route = rtrim((string) $request->get_route(), '/');
		if ($route !== '/' . Controller::NS || (int) $response->get_status() !== 200) {
			return $response;
		}
		$data = $response->get_data();
		if (!is_array($data) || !is_array($data['links'] ?? null)) {
			return $response;
		}
		$local = rtrim((string) rest_url(Controller::NS), '/');
		$base = Builder::baseUrl($c->get(Defaults::class));
		$data['links'] += self::links($c);
		foreach ($data['links'] as $k => $url) {
			if (is_string($url) && str_starts_with($url, $local)) {
				$data['links'][$k] = $base . substr($url, strlen($local));
			}
		}
		$response->set_data($data);
		return $response;
	}

	/**
	 * Codes of the agent door (plugin AI-agent WP Access): answered before the module, in the same error
	 * format. Core Errors accepts only trl_* codes, so they join the catalog here: GET /registry/errors and
	 * x-trl-errors of GET /openapi list the same codes.
	 */
	public const GATE_ERRORS = [
		'ai_agent_access_door' => ['status' => 401, 'message' => 'The AI agent token is accepted only through the agent door.', 'retryable' => false, 'module' => 'agent-gate'],
		'ai_agent_access_disabled' => ['status' => 403, 'message' => 'AI agent access is disabled in admin settings.', 'retryable' => false, 'module' => 'agent-gate'],
		'ai_agent_access_route' => ['status' => 403, 'message' => 'This route is not available to the AI agent.', 'retryable' => false, 'module' => 'agent-gate'],
		'ai_agent_access_confirm' => ['status' => 400, 'message' => 'DELETE needs the header X-Agent-Confirm equal to the id.', 'retryable' => false, 'module' => 'agent-gate'],
		'ai_agent_access_rate' => ['status' => 429, 'message' => 'Too many requests per minute.', 'retryable' => true, 'module' => 'agent-gate'],
	];

	/** @return array<string, array{status:int, message:string, retryable:bool, module:string}> every code: module ones and the agent door */
	public static function errorCatalog(): array
	{
		$all = \AsiaDevTeam\LandingBuilder\Core\Errors::catalog() + self::GATE_ERRORS;
		ksort($all);
		return $all;
	}

	/** GET /registry/errors of the core: the codes of the agent door are added. */
	public static function gateErrors(mixed $response, mixed $request): mixed
	{
		if ($response instanceof \WP_HTTP_Response && $request instanceof \WP_REST_Request && $request->get_method() === 'GET'
			&& rtrim((string) $request->get_route(), '/') === '/' . Controller::NS . '/registry/errors' && (int) $response->get_status() === 200 && is_array($response->get_data())) {
			$data = $response->get_data() + self::GATE_ERRORS;
			ksort($data);
			$response->set_data($data);
		}
		return $response;
	}

	/** Registries served by the modules (link name => path); a path no installed module serves is left out. */
	public const REGISTRIES = [
		'components' => '/registry/components',
		'styles' => '/registry/styles',
		'actions' => '/registry/actions',
		'integrations' => '/registry/integrations',
		'events' => '/registry/events',
		'resource_types' => '/resources/types',
		'inheritable' => '/settings/inheritable',
		'examples' => '/registry/examples',
	];

	/** @return array<string, string> */
	public static function links(Container $c): array
	{
		$base = Builder::baseUrl($c->get(Defaults::class));
		$links = [];
		$routes = $c->get(Routes::class);
		foreach (self::REGISTRIES as $name => $path) {
			if ($routes->match('GET', $path) !== null) {
				$links[$name] = $base . $path;
			}
		}
		return $links;
	}
}
