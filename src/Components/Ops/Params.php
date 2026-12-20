<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Ops;

/**
 * Parameters of a library component inserted as an independent copy: {{param.name}} (and
 * {{param.a.b}}) in strings and {"$param": "name"} as a whole value are replaced at insertion; other
 * placeholders ({{var.x}}, {{page.url}}) are left for the resolver. A linked instance keeps its
 * parameters (library.params) — the resolver substitutes them on every render.
 */
final class Params
{
	/**
	 * @param array<string, array> $defs parameter definitions {type, default, required, description}
	 * @param array<string, mixed> $given values of the insertion
	 * @return array{values: array<string, mixed>, missing: list<string>, unknown: list<string>}
	 */
	public static function values(array $defs, array $given): array
	{
		$values = [];
		$missing = [];
		foreach ($defs as $name => $def) {
			if (array_key_exists($name, $given) && $given[$name] !== null) {
				$values[$name] = $given[$name];
			} elseif (is_array($def) && array_key_exists('default', $def)) {
				$values[$name] = $def['default'];
			} elseif (is_array($def) && ($def['required'] ?? false) === true) {
				$missing[] = (string) $name;
			}
		}
		$unknown = array_values(array_map('strval', array_diff(array_keys($given), array_keys($defs))));
		return ['values' => $values, 'missing' => $missing, 'unknown' => $unknown];
	}

	/** Substitute parameters in a value (node, map of nodes). */
	public static function apply(mixed $value, array $values): mixed
	{
		if (is_array($value)) {
			if (count($value) === 1 && isset($value['$param']) && is_string($value['$param'])) {
				return self::lookup($values, $value['$param']) ?? '';
			}
			foreach ($value as $k => $v) {
				$value[$k] = self::apply($v, $values);
			}
			return $value;
		}
		if (!is_string($value) || !str_contains($value, '{{')) {
			return $value;
		}
		return (string) preg_replace_callback('/(?<!\\\\)\{\{\s*param\.([a-z][a-z0-9_]*(?:\.[A-Za-z0-9_]+)*)\s*\}\}/', static function (array $m) use ($values): string {
			$v = self::lookup($values, $m[1]);
			if ($v === null) {
				return '';
			}
			return is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}, $value);
	}

	private static function lookup(array $values, string $path): mixed
	{
		$parts = explode('.', $path);
		$cur = $values;
		foreach ($parts as $p) {
			if (!is_array($cur) || !array_key_exists($p, $cur)) {
				return null;
			}
			$cur = $cur[$p];
		}
		return $cur;
	}
}
