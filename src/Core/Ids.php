<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Internal identifiers: `<prefix>_<ulid>`, the ULID in lower-case Crockford base32 (26 chars:
 * 10 for the time in milliseconds, 16 for 80 random bits from random_bytes()).
 *
 * IDs sort by creation time as plain strings. Within one process they are strictly increasing,
 * also for several IDs in the same millisecond (the random part is incremented) and when the
 * clock steps back (the last time is kept). Across processes only the millisecond order holds.
 *
 * Tree nodes: the agent's own IDs (`hero`, `cta-main`) or generated `n_<ulid>`.
 */
final class Ids
{
	public const NODE_PREFIX = 'n';

	private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';
	private const ULID_RE = '[0-7][0-9a-hjkmnp-tv-z]{25}';
	private const PREFIX_RE = '[a-z][a-z0-9]{0,15}';
	private const NODE_RE = '/^[a-z][a-z0-9_-]{0,63}$/D';
	private const MAX_TIME = 0xFFFFFFFFFFFF; // 48 bits
	private const HALF_MAX = 0xFFFFFFFFFF;   // 40 bits: the random part is kept as two halves

	private static int $lastMs = -1;
	private static int $randHi = 0;
	private static int $randLo = 0;

	/** New ID `<prefix>_<ulid>`, e.g. Ids::new('lnd') → `lnd_01jfx…`. A trailing "_" in the prefix is accepted. */
	public static function new(string $prefix): string
	{
		return self::checkPrefix($prefix) . '_' . self::ulid();
	}

	/** New generated tree node ID `n_<ulid>`. */
	public static function newNode(): string
	{
		return self::NODE_PREFIX . '_' . self::ulid();
	}

	/**
	 * A bare ULID (26 chars, lower case). $ms — time in milliseconds (default: now); monotonicity
	 * is kept against the previous call in this process whatever time is given.
	 */
	public static function ulid(?int $ms = null): string
	{
		$ms ??= (int) floor(microtime(true) * 1000);
		if ($ms < 0 || $ms > self::MAX_TIME) {
			throw new \InvalidArgumentException("ULID time out of range: {$ms}");
		}

		if ($ms <= self::$lastMs) {
			// Same millisecond (or the clock went back): keep the last time, increment the random part.
			$ms = self::$lastMs;
			if (self::$randLo < self::HALF_MAX) {
				self::$randLo++;
			} elseif (self::$randHi < self::HALF_MAX) {
				self::$randLo = 0;
				self::$randHi++;
			} else {
				// 2^80 IDs in one millisecond: move on to the next one.
				$ms++;
				if ($ms > self::MAX_TIME) {
					throw new \OverflowException('ULID time overflow');
				}
				self::fillRandom();
			}
		} else {
			self::fillRandom();
		}
		self::$lastMs = $ms;

		return self::encode($ms, 10) . self::encode(self::$randHi, 8) . self::encode(self::$randLo, 8);
	}

	/**
	 * `<prefix>_<ulid>` with a lower-case ULID; with $prefix — only that prefix.
	 */
	public static function isValid(string $id, ?string $prefix = null): bool
	{
		if ($prefix !== null) {
			$prefix = rtrim($prefix, '_');
			if (preg_match('/^' . self::PREFIX_RE . '$/D', $prefix) !== 1) {
				return false;
			}
			return preg_match('/^' . $prefix . '_' . self::ULID_RE . '$/D', $id) === 1;
		}
		return preg_match('/^' . self::PREFIX_RE . '_' . self::ULID_RE . '$/D', $id) === 1;
	}

	/** Tree node ID: the agent's own `^[a-z][a-z0-9_-]{0,63}$` or a generated `n_<ulid>`. */
	public static function isNodeId(string $id): bool
	{
		return preg_match(self::NODE_RE, $id) === 1;
	}

	/** Creation time of an ID in milliseconds, null if it is not `<prefix>_<ulid>`. */
	public static function time(string $id): ?int
	{
		if (!self::isValid($id)) {
			return null;
		}
		$ulid = substr($id, strrpos($id, '_') + 1);
		$ms = 0;
		for ($i = 0; $i < 10; $i++) {
			$ms = ($ms << 5) | strpos(self::ALPHABET, $ulid[$i]);
		}
		return $ms;
	}

	/** @internal Tests: forget the monotonic state. */
	public static function resetState(): void
	{
		self::$lastMs = -1;
		self::$randHi = 0;
		self::$randLo = 0;
	}

	private static function checkPrefix(string $prefix): string
	{
		$clean = str_ends_with($prefix, '_') ? substr($prefix, 0, -1) : $prefix;
		if (preg_match('/^' . self::PREFIX_RE . '$/D', $clean) !== 1) {
			throw new \InvalidArgumentException("Invalid ID prefix: \"{$prefix}\" (expected [a-z][a-z0-9]{0,15})");
		}
		return $clean;
	}

	private static function fillRandom(): void
	{
		$bytes = random_bytes(10);
		$hi = 0;
		$lo = 0;
		for ($i = 0; $i < 5; $i++) {
			$hi = ($hi << 8) | ord($bytes[$i]);
			$lo = ($lo << 8) | ord($bytes[$i + 5]);
		}
		self::$randHi = $hi;
		self::$randLo = $lo;
	}

	/** $value as $chars base32 characters, most significant first. */
	private static function encode(int $value, int $chars): string
	{
		$out = '';
		for ($i = 0; $i < $chars; $i++) {
			$out = self::ALPHABET[$value & 31] . $out;
			$value >>= 5;
		}
		return $out;
	}
}
