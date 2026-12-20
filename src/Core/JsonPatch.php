<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\Exception as LibraryException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\InvalidFieldTypeException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonMergePatch;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonPatch as Patch;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\MissingFieldException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\PatchTestOperationFailedException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\PathException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\UnknownOperationException;

/**
 * JSON Patch (RFC 6902) and JSON Merge Patch (RFC 7396) over decoded JSON — a facade over
 * swaggest/json-diff. The document goes to it as JSON objects and comes back with associative
 * arrays. An empty [] in the document is an empty object for a member name and an empty array for
 * "0" or "-"; an empty [] in a merge patch is {}.
 *
 * apply() is atomic: operations run on a copy, the first failure throws and nothing is returned,
 * the caller's document is never changed. Error — TrlException trl_patch_failed (422):
 *   message  "Patch operation 2 (replace /a/b) failed: …" (operations are numbered from 0)
 *   item     { path: the failing pointer (path or from), reason }
 *   extra    { operation: index, op: name }
 * Reasons: invalid_patch, too_many_operations, copy_budget_exceeded, invalid_operation, unknown_op,
 * invalid_path, missing_value, missing_from, invalid_from, invalid_move, invalid_target,
 * test_failed, path_not_found, not_container, invalid_index, index_out_of_range.
 */
final class JsonPatch
{
	public const OPS = ['add', 'remove', 'replace', 'move', 'copy', 'test'];

	public const MAX_OPERATIONS = 1000;

	/** "copy" can double the document on every step: the total size of copied values is limited. */
	public const MAX_COPY_BYTES = 16777216;

	/**
	 * @param list<array<string, mixed>|\stdClass> $ops
	 * @throws TrlException trl_patch_failed
	 */
	public static function apply(array $doc, array $ops): array
	{
		if (!array_is_list($ops)) {
			throw self::fail(null, null, 'invalid_patch', 'A JSON Patch must be an array of operations.', '');
		}
		if (count($ops) > self::MAX_OPERATIONS) {
			throw self::fail(null, null, 'too_many_operations', 'A JSON Patch may have at most ' . self::MAX_OPERATIONS . ' operations.', '');
		}
		$work = self::toJson($doc);
		$copied = 0;
		foreach ($ops as $i => $op) {
			$op = self::toJson($op);
			$name = is_object($op) && is_string($op->op ?? null) ? $op->op : null;
			$path = is_object($op) && is_string($op->path ?? null) ? $op->path : '';
			$from = is_object($op) && is_string($op->from ?? null) ? $op->from : '';
			try {
				$patch = Patch::import([$op]);
				if (!JsonPointer::isValid($path)) {
					throw self::fail($i, $name, 'invalid_path', '"path" must be a JSON Pointer string', $path);
				}
				if (($name === 'move' || $name === 'copy') && !JsonPointer::isValid($from)) {
					throw self::fail($i, $name, 'invalid_from', '"from" must be a JSON Pointer string', $path);
				}
				if ($name === 'remove' && $path === '') {
					throw self::fail($i, $name, 'invalid_target', 'The document root cannot be removed.', '');
				}
				if ($name === 'move' && str_starts_with($path, $from . '/')) {
					throw self::fail($i, $name, 'invalid_move', "a value cannot be moved into its own child (from \"{$from}\")", $path);
				}
				if ($name === 'copy') {
					// the library would copy an object by reference: the copy goes in as "add" of a new value
					$json = Json::encode(self::read($work, $from, $i, $name, $path));
					$copied += strlen($json);
					if ($copied > self::MAX_COPY_BYTES) {
						throw self::fail($i, $name, 'copy_budget_exceeded', 'Copied values exceed ' . self::MAX_COPY_BYTES . ' bytes in one patch.', $path);
					}
					$patch = Patch::import([(object) ['op' => 'add', 'path' => $path, 'value' => json_decode($json, false, Json::MAX_DEPTH)]]);
				}
				if ($name !== 'test' && $path !== '') {
					// the parent must be an object or an array (the library fails with a PHP error on a scalar)
					$tokens = JsonPointer::parse($path);
					$parent = self::read($work, array_slice($tokens, 0, -1), $i, $name, $path);
					if (!is_array($parent) && !$parent instanceof \stdClass) {
						throw self::fail($i, $name, 'not_container', 'Cannot address "' . end($tokens) . '" inside a ' . get_debug_type($parent) . ' value.', $path);
					}
					if ($name === 'replace' && $parent instanceof \stdClass) {
						// in place: the library's replace is remove + add, which moves a member to the end
						self::read($work, $path, $i, $name, $path);
						$patch = Patch::import([(object) ['op' => 'add', 'path' => $path, 'value' => $op->value]]);
					}
				}
				if ($name === 'move' && $from === $path) {
					self::read($work, $from, $i, $name, $path);
					continue;
				}
				$patch->apply($work);
				if (!is_array($work) && !$work instanceof \stdClass) {
					throw self::fail($i, $name, 'invalid_target', 'The document root must be an object or an array.', '');
				}
			} catch (TrlException $e) {
				if ($e->errorCode === 'trl_patch_failed') {
					throw $e;
				}
				throw self::fail($i, $name, (string) ($e->errors[0]['reason'] ?? 'invalid_path'), $e->getMessage(), $path);
			} catch (MissingFieldException $e) {
				$field = $e->getMissingField();
				throw self::fail($i, $name, match ($field) {
					'op' => 'unknown_op',
					'path' => 'invalid_path',
					'value' => 'missing_value',
					default => 'missing_from',
				}, $field === 'op' ? '"op" must be one of: ' . implode(', ', self::OPS) : "\"{$field}\" is required", $field === 'op' ? '' : $path, $field === 'op' ? self::OPS : null);
			} catch (InvalidFieldTypeException $e) {
				$field = $e->getField();
				throw self::fail($i, $field === 'op' ? null : $name, ['op' => 'unknown_op', 'path' => 'invalid_path'][$field] ?? 'invalid_from', "\"{$field}\" must be a " . ($field === 'op' ? 'string: ' . implode(', ', self::OPS) : 'JSON Pointer string'), $field === 'op' ? '' : $path, $field === 'op' ? self::OPS : null);
			} catch (UnknownOperationException) {
				throw self::fail($i, null, 'unknown_op', '"op" must be one of: ' . implode(', ', self::OPS), '', self::OPS);
			} catch (PatchTestOperationFailedException $e) {
				throw self::fail($i, $name, 'test_failed', 'the value at the path is ' . self::preview($e->getActualValue()) . ', expected ' . self::preview($op->value), $path);
			} catch (PathException $e) {
				$message = $e->getMessage();
				$reason = match (true) {
					str_starts_with($message, 'Invalid key for array operation'), str_starts_with($message, 'Negative index') => 'invalid_index',
					str_starts_with($message, 'Index is greater than') => 'index_out_of_range',
					default => 'path_not_found',
				};
				throw self::fail($i, $name, $reason, $message, $e->getField() === 'from' ? $from : $path, null, $path);
			} catch (LibraryException $e) {
				throw self::fail($i, $name, 'invalid_operation', $e->getMessage(), $path);
			}
		}
		return self::plain($work);
	}

	/** JSON Merge Patch (RFC 7396) of an object document; see mergeValue(). */
	public static function merge(array $doc, array $patch): array
	{
		$out = self::mergeValue($doc, $patch);
		return is_array($out) ? $out : [];
	}

	/** MergePatch(target, patch) of RFC 7396 on any JSON values. */
	public static function mergeValue(mixed $target, mixed $patch): mixed
	{
		$work = self::toJson($target);
		JsonMergePatch::apply($work, self::mergePatch($patch));
		return self::plain($work);
	}

	/**
	 * JsonPointer::get() for apply(): its error becomes the patch error.
	 *
	 * @param string|list<string> $pointer
	 */
	private static function read(mixed $work, string|array $pointer, int $i, ?string $name, string $opPath): mixed
	{
		try {
			return JsonPointer::get($work, $pointer);
		} catch (TrlException $e) {
			$item = $e->errors[0] ?? [];
			throw self::fail($i, $name, (string) ($item['reason'] ?? 'path_not_found'), $e->getMessage(), (string) ($item['path'] ?? $opPath), null, $opPath);
		}
	}

	/** Decoded JSON → JSON objects (\stdClass); [] stays an array. */
	private static function toJson(mixed $value): mixed
	{
		return json_decode(Json::encode($value), false, Json::MAX_DEPTH);
	}

	/** JSON objects → associative arrays. */
	private static function plain(mixed $value): mixed
	{
		return json_decode(Json::encode($value), true, Json::MAX_DEPTH);
	}

	/** A merge patch as JSON objects, where an empty [] is {} (no change), not "replace with []". */
	private static function mergePatch(mixed $value): mixed
	{
		if ($value instanceof \stdClass) {
			$value = get_object_vars($value);
		}
		if (!is_array($value)) {
			return $value;
		}
		$value = array_map(self::mergePatch(...), $value);
		return $value !== [] && array_is_list($value) ? $value : (object) $value;
	}

	/** @param list<mixed>|null $allowed */
	private static function fail(?int $index, ?string $op, string $reason, string $detail, string $path, ?array $allowed = null, ?string $opPath = null): TrlException
	{
		$opPath ??= $path;
		if ($index === null) {
			$message = $detail;
		} else {
			$what = $op === null ? '' : " ({$op} " . ($opPath === '' ? '""' : $opPath) . ')';
			$message = "Patch operation {$index}{$what} failed: {$detail}";
		}
		return new TrlException(
			'trl_patch_failed',
			$message,
			[Errors::item('trl_patch_failed', $message, $path, null, $reason, $allowed)],
			null,
			$index === null ? [] : ['operation' => $index, 'op' => $op],
		);
	}

	private static function preview(mixed $value): string
	{
		try {
			$json = Json::encode($value);
		} catch (\JsonException) {
			return get_debug_type($value);
		}
		return mb_strlen($json) > 80 ? mb_substr($json, 0, 77) . '...' : $json;
	}
}
