<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

/**
 * Re-point references after objects were copied with new IDs: every string value and every object key
 * equal to an old ID becomes the new ID, at any depth. IDs are prefixed ULIDs, so an unrelated string
 * never matches by accident.
 */
final class IdRemap
{
	/** @param array<string, string> $map old id => new id */
	public static function apply(mixed $value, array $map): mixed
	{
		if ($map === []) {
			return $value;
		}
		if (is_string($value)) {
			return $map[$value] ?? $value;
		}
		if (!is_array($value)) {
			return $value;
		}
		if (array_is_list($value)) {
			return array_map(static fn (mixed $v): mixed => self::apply($v, $map), $value);
		}
		$out = [];
		foreach ($value as $key => $child) {
			$out[is_string($key) ? ($map[$key] ?? $key) : $key] = self::apply($child, $map);
		}
		return $out;
	}
}
