<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Target of a redirect or a replacement URL: exactly one of
 *   {"landing_id": "lnd_…"} — the current public URL of a landing (followed when the landing moves: no chains);
 *   {"path": "/new/"}       — a path of this site (normalized; its trailing slash is kept as given);
 *   {"url": "https://…"}    — an absolute http(s) URL (another site or this one with a query string).
 */
final class RedirectTarget
{
	public const KINDS = ['landing_id', 'path', 'url'];

	/**
	 * @return array{landing_id: string}|array{path: string}|array{url: string}
	 * @throws TrlException trl_route_invalid_target
	 */
	public static function parse(mixed $target, string $pointer): array
	{
		if (!is_array($target) || array_is_list($target) && $target !== []) {
			throw self::error('Target must be an object with one of: landing_id, path, url.', $pointer, 'not_object');
		}
		$given = array_values(array_intersect(array_keys($target), self::KINDS));
		$unknown = array_values(array_diff(array_keys($target), self::KINDS));
		if (count($given) !== 1 || $unknown !== []) {
			throw self::error('Target must have exactly one of: landing_id, path, url.', $pointer, 'one_of', self::KINDS);
		}
		$kind = $given[0];
		$value = $target[$kind];
		if (!is_string($value) || $value === '') {
			throw self::error("Target {$kind} must be a non-empty string.", $pointer . '/' . $kind, 'type');
		}
		switch ($kind) {
			case 'landing_id':
				if (preg_match('/^lnd_[0-9a-z]{26}$/D', $value) !== 1) {
					throw self::error('Not a landing id.', $pointer . '/landing_id', 'pattern');
				}
				return ['landing_id' => $value];
			case 'path':
				$np = PathNormalizer::normalize($value, str_ends_with($value, '/') ? PathNormalizer::ALWAYS : PathNormalizer::NEVER, $pointer . '/path');
				return ['path' => $np->canonical];
			default:
				return ['url' => self::url($value, $pointer . '/url')];
		}
	}

	/** Absolute http(s) URL: no credentials, no whitespace or control characters, at most 2048 bytes. */
	public static function url(string $value, string $pointer): string
	{
		if (strlen($value) > 2048) {
			throw self::error('URL is too long (max 2048).', $pointer, 'too_long', [2048]);
		}
		if (preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
			throw self::error('URL cannot contain spaces or control characters (percent-encode them).', $pointer, 'invalid_url');
		}
		// the URL also goes into a Link header <…>: these would end it and add parameters
		if (strpbrk($value, '<>"') !== false) {
			throw self::error('URL cannot contain <, > or " (percent-encode them).', $pointer, 'invalid_url');
		}
		$parts = parse_url($value);
		$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
		if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
			throw self::error('URL must be absolute http:// or https://.', $pointer, 'invalid_url', ['http', 'https']);
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			throw self::error('URL cannot contain credentials.', $pointer, 'credentials');
		}
		// the shared check of links that end up in HTML and Location headers (schemes hidden by spaces, entities…)
		if (!\AsiaDevTeam\LandingBuilder\Schema\FormatRegistry::defaults()->check('safe-url', $value)) {
			throw self::error('URL is not a safe link.', $pointer, 'unsafe_url');
		}
		return $value;
	}

	/** @param list<mixed>|null $allowed */
	private static function error(string $message, string $pointer, string $reason, ?array $allowed = null): TrlException
	{
		return new TrlException('trl_route_invalid_target', $message, [Errors::item('trl_route_invalid_target', $message, $pointer, null, $reason, $allowed)]);
	}
}
