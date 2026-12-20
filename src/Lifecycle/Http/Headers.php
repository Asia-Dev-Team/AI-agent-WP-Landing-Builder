<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Http;

/** Header helpers of the page responder and the preview. */
final class Headers
{
	/** Headers the responder owns: a page header with such a name (from a render) is ignored. */
	private const OWNED = ['content-type', 'content-length', 'content-encoding', 'transfer-encoding', 'cache-control', 'expires',
		'pragma', 'set-cookie', 'location', 'status', 'connection', 'etag', 'last-modified', 'vary', 'x-accel-expires',
		'x-accel-redirect', 'x-accel-buffering'];

	/** "x-robots-tag" → "X-Robots-Tag". */
	public static function canonical(string $name): string
	{
		return implode('-', array_map(static fn (string $p): string => ucfirst(strtolower($p)), explode('-', $name)));
	}

	/**
	 * Page headers of a render (RenderResult::$headers, lower-case names) in canonical form, without the ones
	 * the responder owns and without control characters.
	 *
	 * @param array<string, mixed> $headers
	 * @return array<string, string>
	 */
	public static function fromRender(array $headers): array
	{
		$out = [];
		foreach ($headers as $name => $value) {
			$name = strtolower((string) $name);
			if (!is_scalar($value) || in_array($name, self::OWNED, true) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $name) !== 1) {
				continue;
			}
			$value = (string) $value;
			if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
				continue;
			}
			$out[self::canonical($name)] = $value;
		}
		return $out;
	}

	/** HTTP date of a Unix time. */
	public static function httpDate(int $time): string
	{
		return gmdate('D, d M Y H:i:s', $time) . ' GMT';
	}

	/** Does If-None-Match (a list, weak or strong forms, or *) match the entity tag? */
	public static function etagMatches(string $ifNoneMatch, string $etag): bool
	{
		$ifNoneMatch = trim($ifNoneMatch);
		if ($ifNoneMatch === '') {
			return false;
		}
		if ($ifNoneMatch === '*') {
			return true;
		}
		$bare = self::bareTag($etag);
		foreach (explode(',', $ifNoneMatch) as $candidate) {
			if (self::bareTag($candidate) === $bare) {
				return true;
			}
		}
		return false;
	}

	private static function bareTag(string $tag): string
	{
		$tag = trim($tag);
		if (str_starts_with($tag, 'W/')) {
			$tag = substr($tag, 2);
		}
		$tag = trim($tag, '"');
		// nginx gzip may append "-gzip" to a strong tag it weakens
		return (string) preg_replace('/-gzip$/', '', $tag);
	}
}
