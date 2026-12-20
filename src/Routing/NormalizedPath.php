<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

/**
 * A public path in its normalized forms:
 * - canonical — what is stored and served: ASCII, percent-encoding with upper-case hex for everything
 *   outside the unreserved characters and `!$&'()+,;=:@`, Unicode NFC, no double slashes, trailing slash
 *   by the policy. Exactly what a browser sends for a link to it, the nginx cache key and the purge path;
 * - display — the same path decoded (Unicode), for people;
 * - key — the fully decoded path in lower case without the trailing slash ("/" for the root): two paths
 *   with the same key are the same public address (case, encoding and trailing slash do not matter);
 * - segments — decoded segments (for the nginx, system and file checks).
 */
final class NormalizedPath
{
	/**
	 * @param list<string> $segments decoded (Unicode NFC) segments, original case
	 */
	public function __construct(
		public readonly string $canonical,
		public readonly string $display,
		public readonly string $key,
		public readonly array $segments,
		public readonly bool $trailingSlash,
	) {
	}

	/** SHA-256 of the key: trl_routes.path_hash. */
	public function hash(): string
	{
		return self::hashKey($this->key);
	}

	public static function hashKey(string $key): string
	{
		return hash('sha256', $key);
	}

	public function isRoot(): bool
	{
		return $this->segments === [];
	}

	/** The canonical form contains percent-encoded bytes (non-ASCII letters, spaces…). */
	public function hasEncoded(): bool
	{
		return str_contains($this->canonical, '%');
	}

	/** Decoded path without the trailing slash, original case: "/a/b" ("/" for the root). */
	public function decodedTrimmed(): string
	{
		return '/' . implode('/', $this->segments);
	}

	/** @return list<string> lower-case decoded segments */
	public function lowerSegments(): array
	{
		return array_map(static fn (string $s): string => mb_strtolower($s, 'UTF-8'), $this->segments);
	}
}
