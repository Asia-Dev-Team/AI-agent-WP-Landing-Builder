<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * POST /batch — several operations in one request (atomic application of related
 * changes, batch processing; one request for the request limit of the agent door).
 *
 * Body: { "atomic": true, "operations": [ { "id": "a", "method": "POST", "path": "/landings",
 *         "headers": { "If-Match": "3" }, "body": { … } }, … ] }
 * References to results of earlier successful operations: "${a:/id}" in path, header values and body
 * strings. A whole-string reference in the body keeps the JSON type of the value; inside a string the
 * value is inserted as text; in path it is URL-encoded (it can never change the route or add query
 * parameters). "$${" is a literal "${".
 * atomic=true (default): one transaction; the first failure rolls everything back → trl_batch_failed
 * with per-operation results; its status and retryable come from the failed operation (409/429/5xx are
 * passed through, others → 422). atomic=false: each operation in its own transaction (a savepoint when
 * the batch itself runs in one) — a failed operation leaves no trace, the others stay; status
 * applied | partial | failed. Idempotency-Key and dry_run apply to the batch request as a whole.
 */
final class Batch
{
	private const REF = '/\$\$\{|\$\{([A-Za-z0-9_-]+):([^}]*)\}/';

	public function __construct(private readonly Routes $routes, private readonly Defaults $defaults)
	{
	}

	/**
	 * @param array $body the batch request (associative arrays, validated against the schema "batch")
	 * @param \stdClass|null $raw the same request decoded with objects kept, so that an empty object {} in an
	 *        operation body stays an object (associative decoding turns it into [])
	 */
	public function handle(array $body, ?\stdClass $raw = null): \WP_REST_Response
	{
		$ops = $body['operations'] ?? null;
		$atomic = $body['atomic'] ?? true;
		if (!is_bool($atomic)) {
			throw TrlException::of('trl_validation_failed', 'atomic must be true or false.', '/atomic', null, 'type', [true, false]);
		}
		if (!is_array($ops) || !array_is_list($ops) || $ops === []) {
			throw TrlException::of('trl_validation_failed', 'operations must be a non-empty list.', '/operations', null, 'required');
		}
		$max = (int) $this->defaults->get('api.batch_max_operations');
		if (count($ops) > $max) {
			throw TrlException::of('trl_payload_too_large', "Too many operations (max {$max}).", '/operations', null, 'too_many_operations', [$max]);
		}
		$rawOps = $raw !== null && is_array($raw->operations ?? null) ? $raw->operations : [];
		foreach ($ops as $i => $op) {
			$rawOp = $rawOps[$i] ?? null;
			if (is_array($op) && $rawOp instanceof \stdClass && property_exists($rawOp, 'body')) {
				$ops[$i]['body'] = $rawOp->body;
			}
		}

		$results = [];
		$refs = [];
		if ($atomic) {
			try {
				Tx::run(function () use ($ops, &$results, &$refs): void {
					foreach ($ops as $i => $op) {
						$res = $this->runOne($i, is_array($op) ? $op : [], $refs);
						$results[] = $res;
						if ($res['status'] >= 400) {
							throw new BatchAbort($i);
						}
						self::remember($res, $refs);
					}
				});
			} catch (BatchAbort $abort) {
				foreach ($results as $n => $res) {
					if ($n < $abort->index) {
						$results[$n]['rolled_back'] = true;
					}
				}
				throw self::failure($results[$abort->index], $abort->index, $results);
			}
			return new \WP_REST_Response(['atomic' => true, 'status' => 'applied', 'title' => self::title($results), 'results' => $results], 200);
		}

		foreach ($ops as $i => $op) {
			try {
				$res = Tx::run(function () use ($i, $op, $refs): array {
					$res = $this->runOne($i, is_array($op) ? $op : [], $refs);
					if ($res['status'] >= 400) {
						throw new BatchOpFailed($res);
					}
					return $res;
				});
				self::remember($res, $refs);
			} catch (BatchOpFailed $failed) {
				$res = $failed->result;
			}
			$results[] = $res;
		}
		$failedCount = count(array_filter($results, static fn (array $r): bool => $r['status'] >= 400));
		return new \WP_REST_Response([
			'atomic' => false,
			'status' => $failedCount === 0 ? 'applied' : ($failedCount === count($results) ? 'failed' : 'partial'),
			'title' => self::title($results),
			'results' => $results,
		], 200);
	}

	/** Summary for the agent journal of AI-agent WP Access, which sees only "POST /batch": "Batch: 3 ok, 1 failed — DELETE /landings/…". */
	private static function title(array $results): string
	{
		$ok = count(array_filter($results, static fn (array $r): bool => $r['status'] < 400));
		$ops = array_map(static fn (array $r): string => ($r['method'] ?? '') . ' ' . ($r['path'] ?? ''), $results);
		$title = "Batch: {$ok} ok, " . (count($results) - $ok) . ' failed — ' . implode('; ', $ops);
		return mb_substr($title, 0, 300);
	}

	/** A successful operation with an id can be referenced; its body is kept as plain JSON arrays. */
	private static function remember(array $res, array &$refs): void
	{
		if ($res['id'] !== null && $res['status'] < 400) {
			$body = $res['body'];
			$refs[$res['id']] = is_scalar($body) || $body === null ? $body : json_decode((string) wp_json_encode($body), true);
		}
	}

	private static function failure(array $failed, int $index, array $results): TrlException
	{
		$body = is_array($failed['body']) ? $failed['body'] : [];
		$code = is_string($body['code'] ?? null) ? $body['code'] : null;
		$status = (int) $failed['status'];
		$retryable = $code !== null && str_starts_with($code, 'trl_') ? Errors::retryable($code) : ($status >= 500 || $status === 429);
		$label = $failed['id'] ?? (string) $index;
		$items = [Errors::item('trl_batch_failed', "Operation {$label} failed with status {$status}" . ($code !== null ? " ({$code})" : '') . '; nothing was applied.', '/operations/' . $index, null, $code, null, $retryable)];
		$inner = $body['data']['errors'] ?? [];
		foreach (is_array($inner) ? $inner : [] as $item) {
			if (is_array($item)) {
				$p = is_string($item['path'] ?? null) ? $item['path'] : '';
				$item['path'] = '/operations/' . $index . ($p !== '' ? '/body' . $p : '');
				$items[] = $item;
			}
		}
		$httpStatus = ($status === 409 || $status === 429 || $status >= 500) ? $status : 422;
		return new TrlException('trl_batch_failed', '', $items, $httpStatus, ['results' => $results]);
	}

	/** @return array{index:int, id:?string, status:int, headers:array, body:mixed} */
	private function runOne(int $i, array $op, array $refs): array
	{
		$id = isset($op['id']) && is_string($op['id']) ? $op['id'] : null;
		$out = ['index' => $i, 'id' => $id, 'method' => is_string($op['method'] ?? null) ? strtoupper($op['method']) : '', 'path' => is_string($op['path'] ?? null) ? mb_substr($op['path'], 0, 200) : '', 'status' => 0, 'headers' => [], 'body' => null];
		try {
			$method = is_string($op['method'] ?? null) ? strtoupper($op['method']) : '';
			$rawPath = is_string($op['path'] ?? null) ? $op['path'] : '';
			if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || $rawPath === '' || $rawPath[0] !== '/') {
				throw TrlException::of('trl_validation_failed', 'Each operation needs method (GET|POST|PUT|PATCH|DELETE) and path starting with "/".', "/operations/{$i}", null, 'bad_operation');
			}
			[$pathPart, $queryPart] = str_contains($rawPath, '?') ? explode('?', $rawPath, 2) : [$rawPath, ''];
			$path = $this->substituteUrl($pathPart, $refs, "/operations/{$i}/path");
			$query = [];
			parse_str($this->substituteUrl($queryPart, $refs, "/operations/{$i}/path"), $query);

			$match = $this->routes->match($method, $path);
			if ($match === null || !$match[0]['batch']) {
				throw TrlException::of('trl_not_found', "No route {$method} {$path} available in a batch.", "/operations/{$i}/path", null, 'no_route');
			}
			[$route, $params] = $match;
			$req = new \WP_REST_Request($method, '/' . Controller::NS . $path);
			$req->set_url_params($params);
			$req->set_query_params($query);

			$headers = $op['headers'] ?? [];
			if (!is_array($headers)) {
				throw TrlException::of('trl_validation_failed', 'headers must be an object of strings.', "/operations/{$i}/headers", null, 'type');
			}
			$headerType = null;
			foreach ($headers as $h => $v) {
				$hPath = "/operations/{$i}/headers/" . str_replace(['~', '/'], ['~0', '~1'], (string) $h);
				if (!is_string($h) || !preg_match('/^[A-Za-z0-9-]{1,64}$/D', $h) || !is_string($v)) {
					throw TrlException::of('trl_validation_failed', 'A header needs a name of letters, digits and "-" and a string value.', $hPath, null, 'bad_header');
				}
				if (strcasecmp($h, 'X-Agent-Confirm') === 0 && str_contains($v, '${')) {
					// a deletion is confirmed by the agent itself, never by a value computed from another operation
					throw TrlException::of('trl_validation_failed', 'X-Agent-Confirm must be the literal id, not a reference.', $hPath, null, 'confirm_reference');
				}
				if (strcasecmp($h, 'Content-Type') === 0) {
					$headerType = $v;
					continue;
				}
				$hv = $this->substitute($v, $refs);
				if (!is_string($hv) && !is_int($hv) && !is_float($hv)) {
					throw TrlException::of('trl_validation_failed', 'A reference in a header must point to a string or a number.', $hPath, null, 'bad_reference');
				}
				$hv = (string) $hv;
				if (preg_match('/[\x00-\x1f\x7f]/', $hv)) {
					throw TrlException::of('trl_validation_failed', 'A header value must not contain control characters.', $hPath, null, 'bad_header');
				}
				$req->set_header($h, $hv);
			}
			if (array_key_exists('body', $op)) {
				$type = $op['content_type'] ?? $headerType ?? 'application/json';
				// the body is always sent as JSON: only JSON media types (also keeps CR/LF out of the header)
				if (!is_string($type) || !preg_match('#^application/(json|merge-patch\+json|json-patch\+json)(\s*;\s*charset=utf-8)?$#iD', $type)) {
					throw TrlException::of('trl_validation_failed', 'content_type must be application/json, application/merge-patch+json or application/json-patch+json.', "/operations/{$i}/content_type", null, 'bad_content_type', ['application/json', 'application/merge-patch+json', 'application/json-patch+json']);
				}
				$json = wp_json_encode($this->substitute($op['body'], $refs));
				if (!is_string($json)) {
					throw TrlException::of('trl_validation_failed', 'The operation body could not be encoded as JSON.', "/operations/{$i}/body", null, 'bad_body');
				}
				$req->set_header('Content-Type', $type);
				$req->set_body($json);
			}

			$resp = $this->checkArgs($req, (array) ($route['args'] ?? []));
			if ($resp === null) {
				$allowed = ($route['permission'])($req);
				if ($allowed !== true) {
					$resp = rest_convert_error_to_response($allowed instanceof \WP_Error ? $allowed : new \WP_Error('trl_forbidden', Errors::message('trl_forbidden'), ['status' => 403, 'errors' => [Errors::item('trl_forbidden')]]));
				} else {
					$result = ($route['callback'])($req);
					$resp = $result instanceof \WP_Error ? rest_convert_error_to_response($result) : rest_ensure_response($result);
				}
			}
			$out['status'] = $resp->get_status();
			$out['headers'] = Idempotency::keepHeaders($resp->get_headers());
			$data = $resp->get_data();
			// errors that did not come from a TrlException (WordPress argument checks, a WP_Error of a handler) — module format
			if ($out['status'] >= 400 && is_array($data) && is_string($data['code'] ?? null) && !isset($data['data']['errors'])) {
				$data = ErrorFormat::convert($data, $out['status']);
			}
			$out['body'] = $data;
		} catch (TrlException $e) {
			$out['status'] = $e->status();
			$out['body'] = rest_get_server()->response_to_data(rest_convert_error_to_response($e->toWpError()), false);
		}
		return $out;
	}

	/** WordPress argument definitions of the route — defaults, validation, sanitization — as the REST server applies them. */
	private function checkArgs(\WP_REST_Request $req, array $args): ?\WP_REST_Response
	{
		if ($args === []) {
			return null;
		}
		$defaults = [];
		foreach ($args as $name => $arg) {
			if (is_array($arg) && array_key_exists('default', $arg)) {
				$defaults[$name] = $arg['default'];
			}
		}
		$req->set_default_params($defaults);
		$req->set_attributes(['args' => $args]);
		$valid = $req->has_valid_params();
		if ($valid === true) {
			$valid = $req->sanitize_params();
		}
		return $valid instanceof \WP_Error ? rest_convert_error_to_response($valid) : null;
	}

	/** References inside a path or query string: the value is URL-encoded. */
	private function substituteUrl(string $part, array $refs, string $path): string
	{
		if (!str_contains($part, '${')) {
			return $part;
		}
		return $this->replaceRefs($part, $refs, static function (mixed $v) use ($path): string {
			if (!is_string($v) && !is_int($v) && !is_float($v)) {
				throw TrlException::of('trl_validation_failed', 'A reference in path must point to a string or a number.', $path, null, 'bad_reference');
			}
			return rawurlencode((string) $v);
		});
	}

	/** Replace ${opId:/json/pointer} references in a body value or a header value. */
	private function substitute(mixed $value, array $refs): mixed
	{
		if ($value instanceof \stdClass) {
			$out = new \stdClass();
			foreach (get_object_vars($value) as $k => $v) {
				$out->{$k} = $this->substitute($v, $refs);
			}
			return $out;
		}
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = $this->substitute($v, $refs);
			}
			return $value;
		}
		if (!is_string($value) || !str_contains($value, '${')) {
			return $value;
		}
		if (preg_match('/^\$\{([A-Za-z0-9_-]+):([^}]*)\}$/D', $value, $m)) {
			return $this->resolve($m[1], $m[2], $refs);
		}
		return $this->replaceRefs($value, $refs, static fn (mixed $v): string => is_string($v) ? $v : (string) wp_json_encode($v));
	}

	/** @param callable(mixed): string $format */
	private function replaceRefs(string $s, array $refs, callable $format): string
	{
		return (string) preg_replace_callback(self::REF, function (array $m) use ($refs, $format): string {
			if ($m[0] === '$${') {
				return '${';
			}
			return $format($this->resolve($m[1], $m[2], $refs));
		}, $s);
	}

	private function resolve(string $opId, string $pointer, array $refs): mixed
	{
		if (!array_key_exists($opId, $refs)) {
			throw TrlException::of('trl_validation_failed', "Reference to an unknown, later or failed operation: {$opId}.", null, null, 'bad_reference');
		}
		$doc = $refs[$opId];
		if ($pointer === '') {
			return $doc;
		}
		try {
			return JsonPointer::get(is_array($doc) ? $doc : [], $pointer);
		} catch (\Throwable) {
			throw TrlException::of('trl_validation_failed', "Reference \${{$opId}:{$pointer}} points to nothing.", null, null, 'bad_reference');
		}
	}
}
