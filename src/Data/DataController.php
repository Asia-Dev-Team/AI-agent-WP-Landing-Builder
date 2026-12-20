<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Shared helpers of the data module controllers. Parameters are read only from their own place:
 * URL parameters with urlParam(), the query string with queryParam()/queryString(), the body with body() —
 * a JSON body can never replace the ID from the path.
 *
 * Every route of the module is a transactional route (meta tx = batch = true, the core defaults): handlers
 * write only the module tables inside the transaction; the CPT post of a landing is written in
 * Tx::afterCommit(). ?dry_run=1 is handled by the stores (nothing is written) and, on top of it, by the core
 * (the handler runs in a transaction that is always rolled back). X-Agent-Confirm of DELETE is checked by
 * the core against the URL parameter {id}.
 */
abstract class DataController extends Controller
{
	/** ULID part of IDs in route regexes (the exact form is checked by the stores). */
	protected const ULID = '[0-9a-z]{26}';

	protected const EXTERNAL = '[^/]+';

	/** JSON response normalized by a schema (empty objects as {}); ETag = revision unless it is a dry run. */
	protected function out(string $schema, array $entity, int $status = 200, array $headers = []): \WP_REST_Response
	{
		$data = $this->c->get(SchemaRegistry::class)->normalize($schema, $entity);
		if (isset($entity['revision']) && empty($entity['dry_run'])) {
			$headers['ETag'] = '"' . (int) $entity['revision'] . '"';
		}
		return $this->respond($data, $status, $headers);
	}

	/** @param array{items: list<array>, total: int} $res */
	protected function outList(string $schema, array $res, array $paging): \WP_REST_Response
	{
		$reg = $this->c->get(SchemaRegistry::class);
		$items = array_map(static fn (array $item): mixed => $reg->normalize($schema, $item), $res['items']);
		return $this->respondList($items, $res['total'], $paging['page'], $paging['per_page']);
	}

	/** Created entity: 201 + Location; a dry run — 200 without Location. */
	protected function outCreated(string $schema, array $entity, string $collection): \WP_REST_Response
	{
		if (!empty($entity['dry_run'])) {
			return $this->out($schema, $entity);
		}
		return $this->out($schema, $entity, 201, ['Location' => self::agentUrl($this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class), '/' . $collection . '/' . $entity['id'])]);
	}

	/** Change note: body field "note" (removed from the body) or ?note=. */
	protected function note(\WP_REST_Request $request, ?array &$body = null): ?string
	{
		$note = null;
		if (is_array($body) && array_key_exists('note', $body) && !array_is_list($body)) {
			$note = is_string($body['note']) ? $body['note'] : null;
			unset($body['note']);
		}
		$q = $this->queryParam($request, 'note');
		if ($note === null && is_string($q) && $q !== '') {
			$note = $q;
		}
		return $note === null ? null : mb_substr($note, 0, 2000);
	}

	/**
	 * PATCH body: JSON Patch (Content-Type application/json-patch+json, a list of operations) or JSON Merge
	 * Patch (any other JSON type, an object).
	 *
	 * @return array{0: bool, 1: array, 2: ?string} [is JSON Patch, patch, note]
	 */
	protected function patchBody(\WP_REST_Request $request, bool $noteInBody = true): array
	{
		$type = $request->get_content_type();
		$jsonPatch = is_array($type) && ($type['value'] ?? '') === 'application/json-patch+json';
		$body = $this->body($request);
		if ($jsonPatch) {
			if ($body !== [] && !array_is_list($body)) {
				throw TrlException::of('trl_bad_request', 'A JSON Patch (application/json-patch+json) is an array of operations.', '', null, 'patch_not_array');
			}
			return [true, $body, $this->note($request)];
		}
		if ($body !== [] && array_is_list($body)) {
			throw TrlException::of('trl_bad_request', 'A JSON Merge Patch is an object; send a list of operations with Content-Type: application/json-patch+json.', '', null, 'merge_patch_not_object');
		}
		$note = $noteInBody ? $this->note($request, $body) : $this->note($request);
		return [false, $body, $note];
	}

	/** Revision the change is made against: If-Match (required unless api.require_if_match is off). */
	protected function expected(\WP_REST_Request $request, int $current, string $id): int
	{
		$this->requireRevision($request, $current, $id);
		return $this->ifMatch($request) ?? $current;
	}

	/** Query parameter as a list: "a,b" or a[]=a&a[]=b. @return list<string> */
	protected function csv(\WP_REST_Request $request, string $name): array
	{
		$v = $this->queryParam($request, $name);
		if (is_string($v)) {
			$v = explode(',', $v);
		}
		if (!is_array($v)) {
			return [];
		}
		return array_values(array_filter(array_map(static fn (mixed $x): string => is_scalar($x) ? trim((string) $x) : '', $v), static fn (string $x): bool => $x !== ''));
	}

	protected function flag(\WP_REST_Request $request, string $name): bool
	{
		$v = $this->queryParam($request, $name);
		return $v !== null && $v !== '' && $v !== '0' && $v !== 'false';
	}

	/**
	 * A query filter with allowed values; a comma list gives IN.
	 *
	 * @param list<string> $allowed
	 * @return string|list<string>|null
	 */
	protected function enumFilter(\WP_REST_Request $request, string $name, array $allowed): string|array|null
	{
		$values = $this->csv($request, $name);
		if ($values === []) {
			return null;
		}
		foreach ($values as $v) {
			if (!in_array($v, $allowed, true)) {
				throw TrlException::of('trl_validation_failed', "Unknown {$name}: {$v}.", '/' . $name, null, 'enum', $allowed);
			}
		}
		return count($values) === 1 ? $values[0] : $values;
	}

	/** @return array{0: ?string, 1: ?string} orderby and order from the query */
	protected function sorting(\WP_REST_Request $request): array
	{
		return [$this->queryString($request, 'orderby'), $this->queryString($request, 'order')];
	}

	/** List query docs shared by the list routes. */
	protected static function listQuery(array $extra): array
	{
		return $extra + [
			'search' => 'substring of name or external ID',
			'orderby' => 'created_at (default) | updated_at | name',
			'order' => 'desc (default) | asc',
			'page' => 'page number, from 1',
			'per_page' => 'items per page, up to 100',
		];
	}
}
