<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Support;

/**
 * URL building for actions: RFC 3986 percent-encoding
 * of components, query parameters set / replaced / removed without touching the rest of the query, IDN hosts,
 * placeholders of the visit ({{visit.name|default}}) and of the place of use ({{node.id}}, {{node.name}},
 * {{action.id}}, {{placement}}).
 *
 * Query parameters are compared by their decoded names; untouched pairs keep their original encoding.
 */
final class Url
{
	/** {{visit.utm_source}}, {{visit.utm_source|direct}}, {{node.id}}, {{action.id}}, {{placement}} */
	public const PLACEHOLDER_RE = '/(?<!\\\\)\{\{\s*(visit\.[A-Za-z0-9_.\-]{1,64}|node\.(?:id|name|type|role)|action\.(?:id|name|type)|placement)\s*(?:\|([^}]{0,200}))?\}\}/';

	/** A string with a placeholder resolved in the browser ({{visit.…}}). */
	public static function hasVisitPlaceholder(string $s): bool
	{
		if (!str_contains($s, '{{') || preg_match_all(self::PLACEHOLDER_RE, $s, $all) === 0) {
			return false;
		}
		foreach ($all[1] as $key) {
			if (str_starts_with($key, 'visit.')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace placeholders: visit values (missing → the default after "|", else ''), place of use values.
	 *
	 * @param array<string, string> $visit decoded visit parameters
	 * @param array<string, string> $place keys node.id, node.name, node.type, node.role, action.id, action.name, action.type, placement
	 */
	public static function substitute(string $s, array $visit, array $place): string
	{
		if (!str_contains($s, '{{')) {
			return $s;
		}
		return (string) preg_replace_callback(self::PLACEHOLDER_RE, static function (array $m) use ($visit, $place): string {
			$key = $m[1];
			$default = isset($m[2]) ? trim($m[2]) : '';
			if (str_starts_with($key, 'visit.')) {
				$v = $visit[substr($key, 6)] ?? null;
				return is_string($v) && $v !== '' ? $v : $default;
			}
			$v = $place[$key] ?? null;
			return is_string($v) && $v !== '' ? $v : $default;
		}, $s);
	}

	/** RFC 3986 encoding of a component (query name or value, path segment). */
	public static function encode(string $s): string
	{
		return rawurlencode($s);
	}

	/**
	 * Make a URL safe to print: keep valid percent-escapes and reserved characters, encode spaces,
	 * non-ASCII (UTF-8 bytes) and characters not allowed in URLs; the host goes to punycode when intl is
	 * available. Control characters are removed.
	 */
	public static function normalize(string $url): string
	{
		$url = (string) preg_replace('/[\x00-\x1F\x7F]/', '', trim($url));
		if ($url === '') {
			return '';
		}
		if (preg_match('#^([a-z][a-z0-9+.\-]*://)([^/?\#]*)(.*)$#Di', $url, $m) === 1) {
			return strtolower($m[1]) . self::host($m[2]) . self::encodeLoose($m[3]);
		}
		return self::encodeLoose($url);
	}

	private static function host(string $authority): string
	{
		$userinfo = '';
		$at = strrpos($authority, '@');
		if ($at !== false) {
			$userinfo = self::encodeLoose(substr($authority, 0, $at)) . '@';
			$authority = substr($authority, $at + 1);
		}
		$port = '';
		if (preg_match('/^(.*?)(:\d{1,5})$/D', $authority, $m) === 1 && !str_starts_with($authority, '[')) {
			$authority = $m[1];
			$port = $m[2];
		}
		if (preg_match('/[^\x20-\x7E]/', $authority) === 1 && function_exists('idn_to_ascii')) {
			$ascii = idn_to_ascii($authority, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
			if (is_string($ascii) && $ascii !== '') {
				$authority = $ascii;
			}
		}
		return $userinfo . strtolower($authority) . $port;
	}

	/** Percent-encode what is not allowed in a URL, keeping existing %XX and the reserved set. */
	public static function encodeLoose(string $s): string
	{
		$out = '';
		$len = strlen($s);
		for ($i = 0; $i < $len; $i++) {
			$ch = $s[$i];
			$o = ord($ch);
			if ($ch === '%' && $i + 2 < $len && ctype_xdigit($s[$i + 1] . $s[$i + 2])) {
				$out .= '%' . strtoupper($s[$i + 1] . $s[$i + 2]);
				$i += 2;
				continue;
			}
			if ($o > 0x20 && $o < 0x7F && strpos('"<>\\^`{|}%', $ch) === false) {
				$out .= $ch;
				continue;
			}
			$out .= sprintf('%%%02X', $o);
		}
		return $out;
	}

	/**
	 * Split a URL: everything before "?", the query pairs (raw), the fragment (raw, without "#").
	 *
	 * @return array{base: string, query: list<array{0: string, 1: ?string}>, fragment: ?string}
	 */
	public static function split(string $url): array
	{
		$fragment = null;
		$hash = strpos($url, '#');
		if ($hash !== false) {
			$fragment = substr($url, $hash + 1);
			$url = substr($url, 0, $hash);
		}
		$query = [];
		$q = strpos($url, '?');
		if ($q !== false) {
			foreach (explode('&', substr($url, $q + 1)) as $pair) {
				if ($pair === '') {
					continue;
				}
				$eq = strpos($pair, '=');
				$query[] = $eq === false ? [$pair, null] : [substr($pair, 0, $eq), substr($pair, $eq + 1)];
			}
			$url = substr($url, 0, $q);
		}
		return ['base' => $url, 'query' => $query, 'fragment' => $fragment];
	}

	/** @param array{base: string, query: list<array{0: string, 1: ?string}>, fragment: ?string} $parts */
	public static function join(array $parts): string
	{
		$out = $parts['base'];
		if ($parts['query'] !== []) {
			$out .= '?' . implode('&', array_map(static fn (array $p): string => $p[1] === null ? $p[0] : $p[0] . '=' . $p[1], $parts['query']));
		}
		if ($parts['fragment'] !== null && $parts['fragment'] !== '') {
			$out .= '#' . $parts['fragment'];
		}
		return $out;
	}

	/** Decoded name of a raw query key ("+" is a space in form encoding). */
	public static function decodeName(string $raw): string
	{
		return rawurldecode(str_replace('+', ' ', $raw));
	}

	/**
	 * Set, replace or remove query parameters.
	 *
	 * @param array<string, string> $set decoded name => decoded value; '' removes the parameter
	 * @param list<string> $remove decoded names to remove
	 */
	public static function withParams(string $url, array $set, array $remove = []): string
	{
		if ($set === [] && $remove === []) {
			return $url;
		}
		$parts = self::split($url);
		$drop = array_flip($remove);
		$present = [];
		$query = [];
		foreach ($parts['query'] as $pair) {
			$name = self::decodeName($pair[0]);
			if (isset($drop[$name])) {
				continue;
			}
			if (array_key_exists($name, $set)) {
				continue; // replaced below, at the end
			}
			$present[$name] = true;
			$query[] = $pair;
		}
		foreach ($set as $name => $value) {
			$name = (string) $name;
			if ($value === '' || isset($present[$name]) || isset($drop[$name])) {
				continue;
			}
			$query[] = [self::encode($name), self::encode($value)];
		}
		$parts['query'] = $query;
		return self::join($parts);
	}

	/**
	 * URL from a template: base + ordered query pairs (decoded; a null name — the whole query is the value)
	 * + fragment. Pairs with an empty value are left out.
	 *
	 * @param list<array{0: ?string, 1: string}> $pairs
	 */
	public static function fromParts(string $base, array $pairs, ?string $fragment = null): string
	{
		$q = [];
		foreach ($pairs as [$name, $value]) {
			if ($value === '') {
				continue;
			}
			$q[] = $name === null ? self::encode($value) : self::encode($name) . '=' . self::encode($value);
		}
		$sep = str_contains($base, '?') ? '&' : '?';
		$url = $base . ($q !== [] ? $sep . implode('&', $q) : '');
		if ($fragment !== null && $fragment !== '') {
			$url .= '#' . self::encodeFragment($fragment);
		}
		return $url;
	}

	/** Fragment (anchor) encoding: unreserved and sub-delims kept, the rest percent-encoded. */
	public static function encodeFragment(string $s): string
	{
		return (string) preg_replace_callback('/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?%]/', static fn (array $m): string => rawurlencode($m[0]), $s);
	}

	/** Scheme in lower case, or null for a relative reference. */
	public static function scheme(string $url): ?string
	{
		return preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $url, $m) === 1 ? strtolower($m[1]) : null;
	}

	/** Host of an absolute or protocol-relative http(s) URL, lower case; null otherwise. */
	public static function hostOf(string $url): ?string
	{
		$h = parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url, PHP_URL_HOST);
		return is_string($h) && $h !== '' ? strtolower($h) : null;
	}

	/** Absolute http(s) URL (or protocol-relative). */
	public static function isHttp(string $url): bool
	{
		$s = self::scheme($url);
		return $s === 'http' || $s === 'https' || ($s === null && str_starts_with($url, '//'));
	}
}
