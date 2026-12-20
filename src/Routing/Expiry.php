<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

/**
 * Validity window of a published landing (document section "expiry" of the published version):
 * checked by the request handler against the current time, so the rule applies at
 * the exact moment, without cron.
 *
 * Stored with the live route (given by the Lifecycle module on publish) in a compact form:
 *   { from: ?int, to: ?int (Unix time), on_expire: "404"|"410"|"redirect"|"version"|"keep",
 *     replacement: ?array (RedirectTarget for redirect, {version_id} for version), status: 301|302 }
 * Accepted input: from/to as ISO 8601 (an offset, or "tz" — IANA zone — for local times) or Unix time;
 * on_expire also as unpublish_404 / unpublish_410 / publish_version; replacement as a target object, a
 * path, a URL, or a version id "ver_…".
 */
final class Expiry
{
	public const ACTIONS = ['404', '410', 'redirect', 'version', 'keep'];

	/** @return array{from: ?int, to: ?int, on_expire: string, replacement: ?array, status: int}|null */
	public static function normalize(mixed $in): ?array
	{
		if (!is_array($in) || $in === []) {
			return null;
		}
		$tz = isset($in['tz']) && is_string($in['tz']) && $in['tz'] !== '' ? $in['tz'] : 'UTC';
		$from = self::time($in['from'] ?? null, $tz);
		$to = self::time($in['to'] ?? null, $tz);
		$action = (string) ($in['on_expire'] ?? 'keep');
		$action = match ($action) {
			'unpublish_404', 'notfound' => '404',
			'unpublish_410', 'gone' => '410',
			'publish_version' => 'version',
			'' => 'keep',
			default => $action,
		};
		if (!in_array($action, self::ACTIONS, true)) {
			$action = 'keep';
		}
		$replacement = null;
		$r = $in['replacement'] ?? null;
		if ($action === 'version') {
			$v = is_array($r) ? ($r['version_id'] ?? null) : $r;
			$replacement = is_string($v) && $v !== '' ? ['version_id' => $v] : null;
			if ($replacement === null) {
				$action = 'keep';
			}
		} elseif ($r !== null) {
			try {
				if (is_string($r)) {
					$r = str_starts_with($r, '/') ? ['path' => $r] : (str_starts_with($r, 'lnd_') ? ['landing_id' => $r] : ['url' => $r]);
				}
				$replacement = RedirectTarget::parse($r, '/expiry/replacement');
			} catch (\Throwable) {
				$replacement = null;
			}
		}
		if ($action === 'redirect' && $replacement === null) {
			$action = '404';
		}
		if ($from === null && $to === null) {
			return null;
		}
		$status = (int) ($in['status'] ?? 302);
		return ['from' => $from, 'to' => $to, 'on_expire' => $action, 'replacement' => $replacement, 'status' => in_array($status, [301, 302], true) ? $status : 302];
	}

	/**
	 * State at a moment: "before" (from in the future: the page is not shown yet), "active", "expired".
	 */
	public static function state(?array $e, int $now): string
	{
		if ($e === null) {
			return 'active';
		}
		if ($e['from'] !== null && $now < $e['from']) {
			return 'before';
		}
		if ($e['to'] !== null && $now >= $e['to']) {
			return 'expired';
		}
		return 'active';
	}

	/** The nearest future boundary (Unix time) or null: nginx must not cache the page past it. */
	public static function nextBoundary(?array $e, int $now): ?int
	{
		if ($e === null) {
			return null;
		}
		$b = array_filter([$e['from'], $e['to']], static fn (?int $t): bool => $t !== null && $t > $now);
		return $b === [] ? null : min($b);
	}

	private static function time(mixed $v, string $tz): ?int
	{
		if (is_int($v)) {
			return $v;
		}
		if (!is_string($v) || $v === '') {
			return null;
		}
		try {
			$zone = new \DateTimeZone($tz);
		} catch (\Throwable) {
			$zone = new \DateTimeZone('UTC');
		}
		try {
			return (new \DateTimeImmutable($v, $zone))->getTimestamp();
		} catch (\Throwable) {
			return null;
		}
	}
}
