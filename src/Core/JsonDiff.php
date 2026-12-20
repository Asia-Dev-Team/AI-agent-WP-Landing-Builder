<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\Exception as LibraryException;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonDiff as Diff;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonPatch as Patch;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonPointer as Pointer;

/**
 * Field-level difference of two JSON documents (version comparison, shared object diffs) —
 * a facade over swaggest/json-diff.
 *
 * Change: { op: add|remove|replace, path: JSON Pointer, old?: value before, value?: value after }
 *   add — value only, remove — old only, replace — both.
 * Objects are compared member by member, arrays element by element by index; the changes in order
 * form a valid JSON Patch (paths of removed array elements count the elements removed before).
 * [] equals {}. Values come back with associative arrays.
 */
final class JsonDiff
{
	/**
	 * @return list<array{op:string, path:string, old?:mixed, value?:mixed}>
	 */
	public static function diff(mixed $from, mixed $to): array
	{
		$work = self::toJson($from);
		$ops = Patch::export((new Diff($work, self::toJson($to), Diff::SKIP_JSON_MERGE_PATCH))->getPatch());
		$changes = [];
		$old = null;
		foreach ($ops as $op) {
			switch ($op->op) {
				case 'test': // the old value of the "replace" that follows
					$old = $op->value;
					continue 2;
				case 'replace':
					$changes[] = ['op' => 'replace', 'path' => $op->path, 'old' => self::plain($old), 'value' => self::plain($op->value)];
					break;
				case 'remove':
					try {
						$removed = Pointer::get($work, Pointer::splitPath($op->path));
					} catch (LibraryException) {
						$removed = null;
					}
					$changes[] = ['op' => 'remove', 'path' => $op->path, 'old' => self::plain($removed)];
					break;
				default: // add
					$changes[] = ['op' => 'add', 'path' => $op->path, 'value' => self::plain($op->value)];
			}
			// the document follows the changes, so the next "remove" reads the value it removes
			// (an array that became an object cannot follow: its later old values are null)
			try {
				Patch::import([$op])->apply($work);
			} catch (LibraryException) {
			}
			$old = null;
		}
		return $changes;
	}

	/** Decoded JSON → JSON objects (\stdClass); [] stays an array. */
	private static function toJson(mixed $value): mixed
	{
		return json_decode(Json::encode($value), false, Json::MAX_DEPTH);
	}

	private static function plain(mixed $value): mixed
	{
		return json_decode(Json::encode($value), true, Json::MAX_DEPTH);
	}
}
