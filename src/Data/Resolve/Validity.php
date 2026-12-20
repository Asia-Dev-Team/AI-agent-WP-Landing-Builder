<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

/**
 * Validity windows: { from, to, tz, on_expire, fallback } of variables, values, nodes and
 * the landing (`expiry`).
 *
 * Moments: RFC 3339 with an offset ("2026-12-31T23:59:59+07:00", "…Z") — absolute; a local date-time
 * without an offset ("2026-12-31T18:00", "2026-12-31 18:00:00") — in `tz`; a date ("2026-12-31") —
 * `from`: the start of that day in `tz`, `to`: the whole day is included (the window ends at the
 * next midnight). `tz` — IANA name; absent — the default (`data.timezone`).
 * The window is [from, to): active when from ≤ now < to (a missing end is open).
 *
 * Status: active | pending (before `from`) | expired (at or after `to`). Outside the window the rule
 * `on_expire` applies (keep — the value stays with a warning, fallback — the reserve value, hide —
 * the value or element is hidden); the landing has its own rules (see Schemas::expiry()).
 */
final class Validity
{
	public const ACTIVE = 'active';
	public const PENDING = 'pending';
	public const EXPIRED = 'expired';

	public const KEEP = 'keep';
	public const FALLBACK = 'fallback';
	public const HIDE = 'hide';

	private const RFC3339 = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/Di';
	private const LOCAL = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?$/D';
	private const DATE = '/^\d{4}-\d{2}-\d{2}$/D';

	/** @var array<string, bool> */
	private static array $tzCache = [];

	/** A moment string in one of the accepted forms (the calendar date must exist). */
	public static function isMoment(string $value): bool
	{
		if (preg_match(self::RFC3339, $value) !== 1 && preg_match(self::LOCAL, $value) !== 1 && preg_match(self::DATE, $value) !== 1) {
			return false;
		}
		[$y, $m, $d] = array_map('intval', explode('-', substr($value, 0, 10)));
		return checkdate($m, $d, $y);
	}

	/** IANA time zone name known to PHP (or "UTC"). */
	public static function isTimezone(string $tz): bool
	{
		if ($tz === '') {
			return false;
		}
		if (!isset(self::$tzCache[$tz])) {
			try {
				new \DateTimeZone($tz);
				// Offsets like "+07:00" are accepted by DateTimeZone, but the window needs a named zone or UTC.
				self::$tzCache[$tz] = $tz === 'UTC' || preg_match('/^[A-Za-z]+(?:[\/_-][A-Za-z0-9_+-]+)*$/D', $tz) === 1;
			} catch (\Exception) {
				self::$tzCache[$tz] = false;
			}
		}
		return self::$tzCache[$tz];
	}

	/**
	 * The moment as an absolute time (UTC), null for an invalid value. $isEnd — a bare date means the end
	 * of that day (next midnight).
	 */
	public static function moment(string $value, string $tz, bool $isEnd): ?\DateTimeImmutable
	{
		if (!self::isMoment($value)) {
			return null;
		}
		$utc = new \DateTimeZone('UTC');
		try {
			$zone = new \DateTimeZone(self::isTimezone($tz) ? $tz : 'UTC');
			if (preg_match(self::DATE, $value) === 1) {
				$day = new \DateTimeImmutable($value . ' 00:00:00', $zone);
				return ($isEnd ? $day->modify('+1 day') : $day)->setTimezone($utc);
			}
			$normalized = str_replace(' ', 'T', $value);
			if (preg_match(self::RFC3339, $value) === 1) {
				return (new \DateTimeImmutable($normalized))->setTimezone($utc);
			}
			return (new \DateTimeImmutable($normalized, $zone))->setTimezone($utc);
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * Evaluate a window at $now.
	 *
	 * @param array|null $validity { from?, to?, tz?, on_expire?, fallback? } (null or [] — always active)
	 * @return array{status:string, rule:string, from:?\DateTimeImmutable, to:?\DateTimeImmutable, tz:string,
	 *               next:?\DateTimeImmutable, has_fallback:bool, fallback:mixed, problems:list<array{path:string, message:string}>}
	 *         next — the nearest future boundary (from or to), null if none; problems — invalid parts
	 *         (an invalid moment is ignored, as if absent)
	 */
	public static function evaluate(?array $validity, \DateTimeImmutable $now, string $defaultTz, string $defaultRule = self::KEEP): array
	{
		$validity ??= [];
		$problems = [];
		$tz = $validity['tz'] ?? null;
		if (!is_string($tz) || $tz === '') {
			$tz = $defaultTz;
		} elseif (!self::isTimezone($tz)) {
			$problems[] = ['path' => '/tz', 'message' => "Unknown time zone \"{$tz}\"; {$defaultTz} is used."];
			$tz = $defaultTz;
		}
		$from = $to = null;
		foreach (['from', 'to'] as $k) {
			$v = $validity[$k] ?? null;
			if ($v === null || $v === '') {
				continue;
			}
			$m = is_string($v) ? self::moment($v, $tz, $k === 'to') : null;
			if ($m === null) {
				$problems[] = ['path' => '/' . $k, 'message' => 'Not a date-time: expected RFC 3339 ("2026-12-31T18:00:00+07:00"), a local date-time ("2026-12-31T18:00") or a date ("2026-12-31").'];
				continue;
			}
			${$k} = $m;
		}
		if ($from !== null && $to !== null && $to <= $from) {
			$problems[] = ['path' => '/to', 'message' => '"to" must be later than "from".'];
		}
		$now = $now->setTimezone(new \DateTimeZone('UTC'));
		$status = self::ACTIVE;
		$next = null;
		if ($from !== null && $now < $from) {
			$status = self::PENDING;
			$next = $from;
		} elseif ($to !== null && $now >= $to) {
			$status = self::EXPIRED;
		} elseif ($to !== null) {
			$next = $to;
		}
		$rule = $validity['on_expire'] ?? null;
		if (!is_string($rule) || $rule === '') {
			$rule = $defaultRule;
		}
		return [
			'status' => $status,
			'rule' => $rule,
			'from' => $from,
			'to' => $to,
			'tz' => $tz,
			'next' => $next,
			'has_fallback' => array_key_exists('fallback', $validity) && $validity['fallback'] !== null,
			'fallback' => $validity['fallback'] ?? null,
			'problems' => $problems,
		];
	}

	/** ISO 8601 in UTC ("2026-12-31T17:00:00Z") or null. */
	public static function iso(?\DateTimeImmutable $t): ?string
	{
		return $t?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}

	/** The earlier of two optional moments. */
	public static function earliest(?\DateTimeImmutable $a, ?\DateTimeImmutable $b): ?\DateTimeImmutable
	{
		if ($a === null) {
			return $b;
		}
		if ($b === null) {
			return $a;
		}
		return $a <= $b ? $a : $b;
	}
}
