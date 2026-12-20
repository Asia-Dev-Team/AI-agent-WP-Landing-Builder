<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Base REST controller of ai-landing/v1. Conventions:
 * - permission: capability trl_manage on every route (on top of the agent gate of AI-agent WP Access);
 * - JSON bodies; invalid JSON → trl_invalid_json;
 * - ?dry_run=1 on a write → the answer the operation would give, nothing saved (see route() meta tx/dry_run);
 * - Idempotency-Key on a write → the stored answer of the first successful run (Idempotency);
 * - revisions: responses carry "revision" and ETag; writes need If-Match (428 without, 409 stale);
 * - DELETE needs X-Agent-Confirm equal to the id of the deleted entity — checked here for every DELETE
 *   route (meta confirm), also inside POST /batch where the AI-agent WP Access gate does not see operations;
 *   the agent also sends ?id=<id>: the AI-agent WP Access gate compares the header with it before routing;
 * - lists: page, per_page (≤ api.per_page_max), X-WP-Total, X-WP-TotalPages;
 * - errors: TrlException → { code, message, data: { status, errors: [ items ] } }.
 */
abstract class Controller
{
	public const NS = 'ai-landing/v1';

	/** Defaults key (declared by Describe): the address of the API as the agent reaches it (the agent door). */
	public const AGENT_BASE_URL_KEY = 'describe.agent_base_url';

	public function __construct(protected readonly Container $c)
	{
	}

	/**
	 * Address of a route for the agent (Location, href of GET /schema, links of GET /): $path after the
	 * namespace ("/landings/lnd_…") on describe.agent_base_url, or on this site's REST address when it is empty.
	 */
	public static function agentUrl(Defaults $defaults, string $path = ''): string
	{
		$base = $defaults->has(self::AGENT_BASE_URL_KEY) ? trim((string) $defaults->get(self::AGENT_BASE_URL_KEY)) : '';
		return rtrim($base !== '' ? $base : (string) rest_url(self::NS), '/') . $path;
	}

	/** Register routes with $this->route(). Called on rest_api_init. */
	abstract public function register(): void;

	/**
	 * @param string|list<string> $methods
	 * @param callable(\WP_REST_Request): mixed $handler returns array|\WP_REST_Response|\WP_Error
	 * @param array{params?:array<string,string>, summary?:string, description?:string, tags?:list<string>,
	 *              request?:?string, response?:?string, query?:array, batch?:bool, tx?:bool, dry_run?:bool,
	 *              confirm?:string|false, args?:array} $meta
	 *   params    URL parameter => regex (default [^/]+);
	 *   request, response — schema names; query — query args for the documentation;
	 *   batch     the route may be an operation of POST /batch (default true);
	 *   tx        the handler writes only the module's tables (WordPress objects, files and pings only in
	 *             Tx::afterCommit) and may run inside a transaction (default: the value of batch).
	 *             Every write of such a route runs in a transaction, and an error answer rolls it back —
	 *             with or without Idempotency-Key, in a batch or alone: an error means nothing was applied.
	 *             ?dry_run=1 is universal: the transaction is always rolled back, afterCommit work is
	 *             dropped; an Idempotency-Key answer is stored in the same transaction as the writes;
	 *   dry_run   the handler implements ?dry_run=1 itself (isDryRun()). Required for a route with
	 *             tx = false to accept dry_run (else 400, reason dry_run_unsupported); for a tx route
	 *             it is optional — the handler can skip expensive work, the rollback stays anyway;
	 *   confirm   for DELETE: the URL parameter that X-Agent-Confirm must equal (default "id");
	 *   idempotent  false — Idempotency-Key is ignored and the answer is never stored (an answer that carries a
	 *             secret shown once, e.g. a preview token; a repeat simply creates a new one). Default true;
	 *   args      WordPress argument definitions (also applied to operations of POST /batch);
	 *   query     query parameters: name => description, or a JSON Schema with "description" (and "required": true
	 *             for a parameter without which the route answers 422);
	 *   list      false — a GET with page / per_page that answers one object (not a list page).
	 */
	protected function route(string $template, string|array $methods, callable $handler, array $meta = []): void
	{
		$methods = array_map('strtoupper', (array) $methods);
		$params = $meta['params'] ?? [];
		$regex = preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/', static function (array $m) use ($params): string {
			$pattern = $params[$m[1]] ?? '[^/]+';
			return '(?P<' . $m[1] . '>' . $pattern . ')';
		}, $template);
		$batch = (bool) ($meta['batch'] ?? true);
		$opts = [
			'tx' => (bool) ($meta['tx'] ?? $batch),
			'dry_run' => (bool) ($meta['dry_run'] ?? false),
			'confirm' => $meta['confirm'] ?? 'id',
			'idempotent' => (bool) ($meta['idempotent'] ?? true),
		];
		if ($batch && !$opts['tx']) {
			throw new \LogicException("{$template}: a route usable in POST /batch must be transactional (meta tx).");
		}
		if (in_array('DELETE', $methods, true) && $opts['confirm'] !== false && !str_contains($template, '{' . $opts['confirm'] . '}')) {
			throw new \LogicException("DELETE {$template}: no URL parameter {{$opts['confirm']}} for X-Agent-Confirm; set meta confirm.");
		}
		$callback = $this->wrap($handler, $opts);
		$permission = [$this, 'permission'];
		$args = $meta['args'] ?? [];
		register_rest_route(self::NS, $regex, [
			'methods' => $methods,
			'callback' => $callback,
			'permission_callback' => $permission,
			'args' => $args,
		]);
		if ($template === '/') {
			// register_rest_route() stores "/ns/" (with a trailing slash) while WordPress strips the slash of
			// the request, so GET /wp-json/<ns>/ lands on the core namespace index. Replace that index for
			// this namespace only.
			$server = rest_get_server();
			if (method_exists($server, 'register_route')) {
				$server->register_route(self::NS, '/' . self::NS, [[
					'methods' => $methods,
					'callback' => $callback,
					'permission_callback' => $permission,
					'args' => $args,
				]], true);
			}
		}
		$this->c->get(Routes::class)->add([
			'template' => $template,
			'regex' => $regex,
			'methods' => $methods,
			'callback' => $callback,
			'permission' => $permission,
			'summary' => $meta['summary'] ?? '',
			'description' => $meta['description'] ?? '',
			'tags' => $meta['tags'] ?? [],
			'params' => $params,
			'request' => $meta['request'] ?? null,
			'response' => $meta['response'] ?? null,
			'query' => $meta['query'] ?? [],
			'list' => isset($meta['list']) ? (bool) $meta['list'] : null,
			'batch' => $batch,
			'tx' => $opts['tx'],
			'dry_run' => $opts['tx'] || $opts['dry_run'],
			'confirm' => in_array('DELETE', $methods, true) ? $opts['confirm'] : false,
			'idempotent' => $opts['idempotent'],
			'args' => $args,
		]);
	}

	public function permission(\WP_REST_Request $request): bool|\WP_Error
	{
		if (Capabilities::current()) {
			return true;
		}
		return new \WP_Error('trl_forbidden', Errors::message('trl_forbidden'), [
			'status' => rest_authorization_required_code(),
			'errors' => [Errors::item('trl_forbidden')],
		]);
	}

	/**
	 * Delete confirmation, dry run, Idempotency-Key, exceptions → WP_Error.
	 *
	 * @param array{tx:bool, dry_run:bool, confirm:string|false, idempotent:bool} $opts
	 */
	private function wrap(callable $handler, array $opts): \Closure
	{
		return function (\WP_REST_Request $request) use ($handler, $opts) {
			try {
				$method = $request->get_method();
				if ($method === 'DELETE' && $opts['confirm'] !== false) {
					$this->confirmDelete($request, $this->urlParam($request, $opts['confirm']));
				}
				$plain = static fn (): \WP_REST_Response => self::toResponse($handler($request));
				if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
					return $plain();
				}
				$run = $opts['tx'] ? static function () use ($plain): \WP_REST_Response {
					try {
						return Tx::run(static function () use ($plain): \WP_REST_Response {
							$response = $plain();
							if ($response->get_status() >= 400) {
								throw new ErrorRollback($response);
							}
							return $response;
						});
					} catch (ErrorRollback $rolledBack) {
						return $rolledBack->response;
					}
				} : $plain;
				if ($this->isDryRun($request)) {
					return $this->dryRun($run, $opts);
				}
				$header = $request->get_header('Idempotency-Key');
				if ($header !== null && $opts['idempotent'] && !Tx::active()) {
					// a blank header is a client error, not "no key": Idempotency rejects it
					return $this->c->get(Idempotency::class)->run(trim((string) $header), $request, $run, $opts['tx']);
				}
				return $run();
			} catch (TrlException $e) {
				return $e->toWpError();
			} catch (\Throwable $e) {
				// body() reports invalid request JSON itself; any other failure (including a JsonException while
				// encoding an answer) is an internal error: details to the PHP log, not to the agent
				error_log('[ai-agent-wp-landing-builder] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
				return (new TrlException('trl_internal'))->toWpError();
			}
		};
	}

	/** @param array{tx:bool, dry_run:bool, confirm:string|false} $opts */
	private function dryRun(callable $run, array $opts): \WP_REST_Response
	{
		if ($opts['tx']) {
			try {
				Tx::run(static function () use ($run): never {
					throw new DryRunRollback($run());
				});
			} catch (DryRunRollback $d) {
				$response = $d->response;
			}
		} elseif ($opts['dry_run']) {
			$response = $run();
		} else {
			throw TrlException::of('trl_bad_request', 'This operation has no dry run (it changes files or WordPress objects). Send it without dry_run.', null, null, 'dry_run_unsupported');
		}
		$response->header('X-TRL-Dry-Run', '1');
		return $response;
	}

	private static function toResponse(mixed $result): \WP_REST_Response
	{
		if ($result instanceof \WP_REST_Response) {
			return $result;
		}
		if ($result instanceof \WP_Error) {
			return rest_convert_error_to_response($result);
		}
		$response = rest_ensure_response($result);
		return $response instanceof \WP_REST_Response ? $response : new \WP_REST_Response($result);
	}

	/** JSON body as an associative array ([] for an empty body). */
	protected function body(\WP_REST_Request $request): array
	{
		$raw = (string) $request->get_body();
		if (trim($raw) === '') {
			return [];
		}
		$data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
		if (json_last_error() !== JSON_ERROR_NONE) {
			throw new TrlException('trl_invalid_json', 'Request body is not valid JSON: ' . json_last_error_msg());
		}
		if (!is_array($data)) {
			throw TrlException::of('trl_bad_request', 'Request body must be a JSON object or array.', '', null, 'body_not_object');
		}
		return $data;
	}

	/**
	 * A URL (route) parameter. Never use $request['x'] for route parameters: in WordPress the JSON body
	 * and the query string take precedence over URL parameters, so a body field "id" would replace the
	 * id from the path (POST /jobs/A/cancel with {"id":"B"} would cancel B).
	 */
	protected function urlParam(\WP_REST_Request $request, string $name): string
	{
		$v = $request->get_url_params()[$name] ?? '';
		return is_scalar($v) ? (string) $v : '';
	}

	/** A query-string parameter only (not the body, not the URL). */
	protected function queryParam(\WP_REST_Request $request, string $name): mixed
	{
		return $request->get_query_params()[$name] ?? null;
	}

	/** A query-string filter: a non-empty string, else null (?status= means "no filter"). */
	protected function queryString(\WP_REST_Request $request, string $name): ?string
	{
		$v = $this->queryParam($request, $name);
		return is_string($v) && $v !== '' ? $v : null;
	}

	/** ?dry_run=1|true|yes|on (query string only: a body field "dry_run" is data, not a flag). */
	protected function isDryRun(\WP_REST_Request $request): bool
	{
		$v = $this->queryParam($request, 'dry_run');
		if ($v === null) {
			return false;
		}
		$v = is_scalar($v) ? strtolower(trim((string) $v)) : 'bad';
		if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
			return true;
		}
		if (in_array($v, ['', '0', 'false', 'no', 'off'], true)) {
			return false;
		}
		throw TrlException::of('trl_bad_request', 'dry_run must be 1 or 0.', null, null, 'bad_dry_run', ['1', '0']);
	}

	/** Revision from If-Match ("12", W/"12", 12) or ?if_match=12; null if absent. */
	protected function ifMatch(\WP_REST_Request $request): ?int
	{
		$h = (string) $request->get_header('If-Match');
		if ($h === '') {
			$q = $this->queryParam($request, 'if_match');
			$h = is_scalar($q) ? (string) $q : '';
		}
		if ($h === '') {
			return null;
		}
		if (preg_match('/^\s*(?:W\/)?"?(\d{1,18})"?\s*$/D', $h, $m)) {
			return (int) $m[1];
		}
		throw TrlException::of('trl_bad_request', 'If-Match must be the entity revision, e.g. If-Match: "12".', null, null, 'bad_if_match');
	}

	/** Optimistic concurrency check for writes. */
	protected function requireRevision(\WP_REST_Request $request, int $current, string $entityId): void
	{
		$given = $this->ifMatch($request);
		if ($given === null) {
			if ($this->c->get(Defaults::class)->get('api.require_if_match')) {
				throw new TrlException('trl_precondition_required', '', [
					Errors::item('trl_precondition_required', null, null, $entityId, 'if_match_missing', [$current]),
				], null, ['current_revision' => $current]);
			}
			return;
		}
		if ($given !== $current) {
			throw new TrlException('trl_revision_conflict', '', [
				Errors::item('trl_revision_conflict', null, null, $entityId, 'stale_revision', [$current]),
			], null, ['current_revision' => $current]);
		}
	}

	/**
	 * DELETE confirmation: header X-Agent-Confirm equal to the id of the deleted entity. wrap() calls it
	 * for every DELETE route (meta confirm); a handler may call it again for another parameter.
	 */
	protected function confirmDelete(\WP_REST_Request $request, string $id): void
	{
		$given = (string) $request->get_header('X-Agent-Confirm');
		if ($id === '' || !hash_equals($id, $given)) {
			throw TrlException::of('trl_confirm_required', '', null, $id !== '' ? $id : null, 'confirm_mismatch', $id !== '' ? [$id] : null);
		}
	}

	/** @return array{page:int, per_page:int, offset:int} */
	protected function paging(\WP_REST_Request $request): array
	{
		$d = $this->c->get(Defaults::class);
		$max = (int) $d->get('api.per_page_max');
		$qp = $this->queryParam($request, 'per_page');
		$per = is_numeric($qp) ? (int) $qp : (int) $d->get('api.per_page_default');
		$per = max(1, min($max, $per));
		$qg = $this->queryParam($request, 'page');
		// clamp: a huge ?page= would overflow into a float offset
		$page = is_numeric($qg) ? max(1, min(1000000, (int) $qg)) : 1;
		return ['page' => $page, 'per_page' => $per, 'offset' => ($page - 1) * $per];
	}

	protected function respond(mixed $data, int $status = 200, array $headers = []): \WP_REST_Response
	{
		$r = new \WP_REST_Response($data, $status);
		foreach ($headers as $k => $v) {
			$r->header($k, (string) $v);
		}
		return $r;
	}

	/** Entity response with ETag = revision. */
	protected function respondEntity(array $entity, int $status = 200): \WP_REST_Response
	{
		// a landing document: empty maps as {} by its schema on every path (stored JSON decodes them as [];
		// GET, a save, "unchanged", dry_run, restore and a version view answer the same)
		if (is_array($entity['document'] ?? null) && isset($entity['document']['tree']) && $this->c->has(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class)) {
			$schemas = $this->c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class);
			if ($schemas->has(\AsiaDevTeam\LandingBuilder\Core\Document::SCHEMA_NAME)) {
				$entity['document'] = $schemas->normalize(\AsiaDevTeam\LandingBuilder\Core\Document::SCHEMA_NAME, $entity['document']);
			}
		}
		$headers = isset($entity['revision']) ? ['ETag' => '"' . (int) $entity['revision'] . '"'] : [];
		return $this->respond($entity, $status, $headers);
	}

	protected function respondList(array $items, int $total, int $page, int $perPage): \WP_REST_Response
	{
		return $this->respond($items, 200, [
			'X-WP-Total' => $total,
			'X-WP-TotalPages' => (int) ceil($total / max(1, $perPage)),
		]);
	}
}
