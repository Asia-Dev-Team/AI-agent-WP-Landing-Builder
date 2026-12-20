<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;

/**
 * Reading the `$computed` block the Resolver adds to the computed document (until ComputedState gets its own
 * fields for it): { mode, now, next_boundary, expiry, validity, hidden_nodes, removed_nodes, pins, resources, fixed }.
 */
final class ResolveResult
{
	/** @return array<string, mixed> */
	public static function meta(ComputedState $s): array
	{
		$m = $s->doc['$computed'] ?? [];
		return is_array($m) ? $m : [];
	}

	/** Nearest future validity boundary (ISO 8601 UTC) of the values in use, or null — for the cache key and X-Accel-Expires. */
	public static function nextBoundary(ComputedState $s): ?string
	{
		$v = self::meta($s)['next_boundary'] ?? null;
		return is_string($v) ? $v : null;
	}

	/** Seconds until the nearest boundary (null — none), counted from $now. */
	public static function secondsToBoundary(ComputedState $s, ?\DateTimeImmutable $now = null): ?int
	{
		$b = self::nextBoundary($s);
		if ($b === null) {
			return null;
		}
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		return max(0, (new \DateTimeImmutable($b))->getTimestamp() - $now->getTimestamp());
	}

	/** Landing `expiry` status: { status: active|pending|expired, from, to, tz, on_expire, replacement, redirect_status, next_boundary }. */
	public static function expiry(ComputedState $s): array
	{
		$e = self::meta($s)['expiry'] ?? [];
		return is_array($e) ? $e : [];
	}

	/** Content fixed in the snapshot by a module (VERSION mode), or null. */
	public static function fixed(ComputedState $s, string $module): mixed
	{
		return self::meta($s)['fixed'][$module] ?? null;
	}

	/** @return array<string, array{reason:string, path:string}> nodes removed by validity rules */
	public static function hiddenNodes(ComputedState $s): array
	{
		$h = self::meta($s)['hidden_nodes'] ?? [];
		return is_array($h) ? $h : [];
	}

	/** @return array<string, string> every node removed from the tree (hidden ones and their subtrees): id => id of the hidden node */
	public static function removedNodes(ComputedState $s): array
	{
		$r = self::meta($s)['removed_nodes'] ?? [];
		return is_array($r) ? $r : [];
	}
}
