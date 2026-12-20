<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * The module's own path normalizer. sanitize_title() is never used: cyr2lat
 * transliterates everything that goes through it, and the agent's path must never be changed.
 *
 * Rules: the path starts with "/"; no query or fragment; percent-encoding is decoded and the text is
 * brought to Unicode NFC; double slashes collapse; the trailing slash follows the policy (always |
 * never); letter case is kept as given (comparison is case-insensitive through the key). Forbidden:
 * an encoded "/" (%2F) or "\" (%5C) inside a segment, NUL and other control characters, bidirectional
 * text controls, the dot segments "." and "..", invalid UTF-8, a broken percent sequence, more than
 * MAX_LENGTH bytes in the canonical form. With %2F the module would see one segment "a%2Fpurge%2Fb"
 * while nginx decodes $uri and routes "/a/purge/b" to the cache purge location.
 */
final class PathNormalizer
{
	public const ALWAYS = 'always';
	public const NEVER = 'never';
	public const POLICIES = [self::ALWAYS, self::NEVER];

	/** Bytes of the canonical form (trl_routes.path is varchar(2048)). */
	public const MAX_LENGTH = 2048;

	/** Characters kept literal in the canonical form besides ALPHA / DIGIT: RFC 3986 unreserved + sub-delims (except "*") + ":" "@". */
	private const LITERAL = '-._~!$&\'()+,;=:@';

	/**
	 * Normalize a path given by the agent.
	 *
	 * @param string $pointer JSON Pointer of the field, for the error item
	 * @throws TrlException trl_route_invalid_path (reason: empty, not_absolute, query_not_allowed, fragment_not_allowed,
	 *                      invalid_percent_encoding, invalid_utf8, encoded_slash, backslash, control_character,
	 *                      dot_segment, too_long, bad_policy)
	 */
	public static function normalize(string $input, string $policy = self::ALWAYS, string $pointer = '/path'): NormalizedPath
	{
		if (!in_array($policy, self::POLICIES, true)) {
			throw self::error('Unknown trailing slash policy.', $pointer, 'bad_policy', self::POLICIES);
		}
		$parsed = self::parse($input, $pointer);
		return self::build($parsed['segments'], $policy === self::ALWAYS, $pointer);
	}

	/**
	 * Path of an incoming request (REQUEST_URI before "?"), trailing slash as requested.
	 * Null when it cannot be a route path (invalid encoding, %2F, dot segments…): such requests are left to WordPress.
	 */
	public static function parseRequest(string $rawPath): ?NormalizedPath
	{
		try {
			$parsed = self::parse($rawPath, '');
			return self::build($parsed['segments'], $parsed['trailing'], '');
		} catch (TrlException) {
			return null;
		}
	}

	/** The same path with another trailing slash policy. */
	public static function withPolicy(NormalizedPath $p, string $policy): NormalizedPath
	{
		return self::build($p->segments, $policy === self::ALWAYS, '');
	}

	/**
	 * Path as nginx must receive it in the purge location: every "%" doubled to "%25". nginx decodes the
	 * purge URI once ($1 of `location ~ /purge(/.*)`), so "/purge/%25D0%25BF/" gives exactly the raw cache
	 * key "/%D0%BF/" of the page (verified: 200, then MISS; the plain form answers 412).
	 */
	public static function purgeEncode(string $canonical): string
	{
		return str_replace('%', '%25', $canonical);
	}

	/**
	 * @return array{segments: list<string>, trailing: bool}
	 */
	private static function parse(string $input, string $pointer): array
	{
		if ($input === '') {
			throw self::error('Path is empty.', $pointer, 'empty');
		}
		if ($input[0] !== '/') {
			throw self::error('Path must start with "/" (a path from the domain root, not a URL).', $pointer, 'not_absolute');
		}
		if (str_contains($input, '?')) {
			throw self::error('Path cannot contain "?" (query strings are not part of the path; encode a literal "?" as %3F).', $pointer, 'query_not_allowed');
		}
		if (str_contains($input, '#')) {
			throw self::error('Path cannot contain "#" (encode a literal "#" as %23).', $pointer, 'fragment_not_allowed');
		}
		if (preg_match('/%(?![0-9A-Fa-f]{2})/', $input) === 1) {
			throw self::error('Broken percent-encoding: "%" must be followed by two hex digits.', $pointer, 'invalid_percent_encoding');
		}
		if (str_contains($input, '\\')) {
			throw self::error('Path cannot contain "\\".', $pointer, 'backslash');
		}
		$trailing = str_ends_with($input, '/');
		$segments = [];
		foreach (explode('/', $input) as $seg) {
			if ($seg === '') {
				continue;   // leading slash, double slashes, trailing slash
			}
			$segments[] = self::decodeSegment($seg, $pointer);
		}
		return ['segments' => $segments, 'trailing' => $trailing];
	}

	private static function decodeSegment(string $seg, string $pointer): string
	{
		$dec = rawurldecode($seg);
		if (str_contains($dec, '/')) {
			throw self::error('A segment cannot contain an encoded "/" (%2F).', $pointer, 'encoded_slash');
		}
		if (str_contains($dec, '\\')) {
			throw self::error('A segment cannot contain "\\" (%5C).', $pointer, 'backslash');
		}
		if (preg_match('/[\x00-\x1F\x7F]/', $dec) === 1) {
			throw self::error('Path cannot contain control characters (including %00).', $pointer, 'control_character');
		}
		if (!mb_check_encoding($dec, 'UTF-8')) {
			throw self::error('Path is not valid UTF-8 after percent-decoding.', $pointer, 'invalid_utf8');
		}
		// C1 controls and bidirectional text controls (they make a path look different from what it is).
		if (preg_match('/[\x{80}-\x{9F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $dec) === 1) {
			throw self::error('Path cannot contain control or bidirectional formatting characters.', $pointer, 'control_character');
		}
		if (class_exists(\Normalizer::class)) {
			$nfc = \Normalizer::normalize($dec, \Normalizer::FORM_C);
			if ($nfc === false) {
				throw self::error('Path is not valid Unicode.', $pointer, 'invalid_utf8');
			}
			$dec = $nfc;
		}
		if ($dec === '.' || $dec === '..') {
			throw self::error('Dot segments "." and ".." are not allowed.', $pointer, 'dot_segment');
		}
		return $dec;
	}

	/** @param list<string> $segments */
	private static function build(array $segments, bool $trailing, string $pointer): NormalizedPath
	{
		$encoded = array_map([self::class, 'encodeSegment'], $segments);
		$tail = ($trailing && $segments !== []) ? '/' : '';
		$canonical = '/' . implode('/', $encoded) . $tail;
		if (strlen($canonical) > self::MAX_LENGTH) {
			throw self::error('Path is too long (max ' . self::MAX_LENGTH . ' bytes when percent-encoded).', $pointer, 'too_long', [self::MAX_LENGTH]);
		}
		$display = '/' . implode('/', $segments) . $tail;
		$key = '/' . implode('/', array_map(static fn (string $s): string => mb_strtolower($s, 'UTF-8'), $segments));
		return new NormalizedPath($canonical, $display, $key, $segments, $tail === '/');
	}

	private static function encodeSegment(string $segment): string
	{
		$out = '';
		$len = strlen($segment);
		for ($i = 0; $i < $len; $i++) {
			$ch = $segment[$i];
			$o = ord($ch);
			if (($o >= 0x30 && $o <= 0x39) || ($o >= 0x41 && $o <= 0x5A) || ($o >= 0x61 && $o <= 0x7A) || str_contains(self::LITERAL, $ch)) {
				$out .= $ch;
			} else {
				$out .= '%' . strtoupper(bin2hex($ch));
			}
		}
		return $out;
	}

	/** @param list<mixed>|null $allowed */
	private static function error(string $message, string $pointer, string $reason, ?array $allowed = null): TrlException
	{
		return new TrlException('trl_route_invalid_path', $message, [
			Errors::item('trl_route_invalid_path', $message, $pointer === '' ? null : $pointer, null, $reason, $allowed),
		]);
	}
}
