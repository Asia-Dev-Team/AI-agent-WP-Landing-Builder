<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

/**
 * Placeholders in strings: {{var.price}}, {{var.contacts.phone}}, {{page.url}}, {{project.name}},
 * {{param.title}} (inside a linked library component); spaces inside the braces are allowed.
 * "\{{" is a literal "{{" (the backslash is removed in the final pass).
 * Typed references — objects {"$var": "price"} (+ optional "$default") and {"$param": "title"}.
 */
final class Template
{
	public const NAMESPACES = ['var', 'page', 'project', 'param'];

	private const RE = '/\\\\\{\{|\{\{\s*(var|page|project|param)\.([A-Za-z0-9_][A-Za-z0-9_.\-]*)\s*\}\}/';

	/** Quick test: the string has a placeholder or an escape. */
	public static function has(string $s): bool
	{
		return str_contains($s, '{{');
	}

	/**
	 * Replace placeholders of the given namespaces.
	 *
	 * @param list<string> $namespaces handled namespaces; others stay as they are
	 * @param callable(string $ns, string $path): (string|Marker) $resolve
	 * @param bool $unescape "\{{" → "{{" (final pass only)
	 * @param ?Run $run limits of the resolve: the result at most Run::MAX_STRING bytes, inserted bytes counted
	 *                  (Run::spend); over a limit — an error at $path and REMOVE
	 * @return string|Marker the string, or the first Marker HIDDEN / REMOVE returned (the whole string is dropped)
	 */
	public static function replace(string $s, array $namespaces, callable $resolve, bool $unescape, ?Run $run = null, ?string $path = null, ?string $entityId = null): string|Marker
	{
		if (!str_contains($s, '{{')) {
			return $s;
		}
		$stop = null;
		$len = strlen($s);
		$out = preg_replace_callback(self::RE, static function (array $m) use ($namespaces, $resolve, $unescape, &$stop, &$len, $run, $path, $entityId): string {
			if ($m[0][0] === '\\') {
				return $unescape ? '{{' : $m[0];
			}
			if (!in_array($m[1], $namespaces, true)) {
				return $m[0];
			}
			if ($stop !== null) {
				return '';
			}
			$v = $resolve($m[1], $m[2]);
			if ($v instanceof Marker) {
				if ($v->kind === Marker::HIDDEN || $v->kind === Marker::REMOVE) {
					$stop = $v;
				}
				return '';
			}
			if ($run !== null) {
				$len += strlen($v);
				if ($len > Run::MAX_STRING) {
					$run->limit('trl_data_expansion_limit', 'A string is longer than ' . Run::MAX_STRING . ' bytes after substitution; it is dropped.', $path, $entityId);
					$stop = Marker::remove();
					return '';
				}
				if (!$run->spend(strlen($v), $path, $entityId)) {
					$stop = Marker::remove();
					return '';
				}
			}
			return $v;
		}, $s);
		return $stop ?? (string) $out;
	}

	/** The typed reference of an object, or null: ['var', 'price.amount', default?] / ['param', 'title']. */
	public static function typedRef(array $v): ?array
	{
		if (isset($v['$var']) && is_string($v['$var'])) {
			$extra = array_diff(array_keys($v), ['$var', '$default']);
			return $extra === [] ? ['var', $v['$var'], array_key_exists('$default', $v), $v['$default'] ?? null] : null;
		}
		if (isset($v['$param']) && is_string($v['$param'])) {
			$extra = array_diff(array_keys($v), ['$param', '$default']);
			return $extra === [] ? ['param', $v['$param'], array_key_exists('$default', $v), $v['$default'] ?? null] : null;
		}
		return null;
	}

	/** The value has a placeholder, a typed reference or a timed value somewhere inside. */
	public static function containsReference(mixed $v): bool
	{
		if (is_string($v)) {
			return str_contains($v, '{{');
		}
		if (!is_array($v)) {
			return false;
		}
		if (isset($v['$var']) || isset($v['$param']) || array_key_exists('$validity', $v)) {
			return true;
		}
		foreach ($v as $item) {
			if (self::containsReference($item)) {
				return true;
			}
		}
		return false;
	}

	/** Scalar to text inside a string. */
	public static function text(mixed $v): ?string
	{
		return match (true) {
			is_string($v) => $v,
			is_int($v) => (string) $v,
			is_float($v) => self::number($v),
			is_bool($v) => $v ? 'true' : 'false',
			default => null,
		};
	}

	private static function number(float $f): string
	{
		if (is_finite($f) && floor($f) === $f && abs($f) < 1e15) {
			return (string) (int) $f;
		}
		$s = rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
		return $s === '' || $s === '-' ? '0' : $s;
	}
}
