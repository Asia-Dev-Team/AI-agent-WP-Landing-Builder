<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

/**
 * Breakpoints (mobile-first, managed breakpoints): name => minimum viewport width.
 * "base" is the range below the smallest breakpoint (no media query). Values: "768px", "48em",
 * "48rem" or a number (pixels). Ranges of a breakpoint end just below the next one
 * (max-width: next − 0.02px), as in common CSS frameworks.
 */
final class Breakpoints
{
	public const NAME = '/^[a-z][a-z0-9_-]{0,31}$/D';

	public const DEFAULT = ['sm' => '640px', 'md' => '768px', 'lg' => '1024px', 'xl' => '1280px', 'xxl' => '1536px'];

	/** Canonical value ("768px", "48em") or null if not a breakpoint value. */
	public static function value(mixed $v): ?string
	{
		if (is_int($v) || (is_float($v) && is_finite($v))) {
			$v = $v . 'px';
		}
		if (!is_string($v) || !preg_match('/^(\d{1,5}(?:\.\d{1,4})?)(px|em|rem)$/D', trim($v), $m)) {
			return null;
		}
		$n = (float) $m[1];
		$px = $m[2] === 'px' ? $n : $n * 16;
		if ($px < 1 || $px > 10000) {
			return null;
		}
		return $m[1] . $m[2];
	}

	/** Pixel equivalent (em/rem × 16) for ordering. */
	public static function px(string $value): float
	{
		preg_match('/^([\d.]+)(px|em|rem)$/D', $value, $m);
		return isset($m[1]) ? ((float) $m[1]) * (($m[2] ?? 'px') === 'px' ? 1 : 16) : 0.0;
	}

	/** Upper bound of the range that ends at $value: 768px → 767.98px, 48em → 47.99875em. */
	public static function below(string $value): string
	{
		preg_match('/^([\d.]+)(px|em|rem)$/D', $value, $m);
		$n = (float) ($m[1] ?? 0);
		$unit = $m[2] ?? 'px';
		$v = $unit === 'px' ? $n - 0.02 : $n - 0.00125;
		return rtrim(rtrim(number_format($v, 5, '.', ''), '0'), '.') . $unit;
	}

	/**
	 * Merge layers (lower first); a layer value {"$off": true} or null removes a breakpoint.
	 *
	 * @param list<mixed> $layers
	 * @return array<string, string> name => value, ordered by width
	 */
	public static function merge(array $layers): array
	{
		$out = [];
		foreach ($layers as $layer) {
			if (!is_array($layer)) {
				continue;
			}
			foreach ($layer as $name => $v) {
				if (!is_string($name) || !preg_match(self::NAME, $name) || $name === 'base') {
					continue;
				}
				if ($v === null || (is_array($v) && ($v['$off'] ?? false) === true)) {
					unset($out[$name]);
					continue;
				}
				$val = self::value($v);
				if ($val !== null) {
					$out[$name] = $val;
				}
			}
		}
		uasort($out, static fn (string $a, string $b): int => self::px($a) <=> self::px($b));
		return $out;
	}
}
