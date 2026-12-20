<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Cache;

use AsiaDevTeam\LandingBuilder\Core\Contracts\CachePurgerInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Targeted purge of page caches through every registered purger (Registry::PURGERS: nginx — Routing).
 * Never a global purge. After the outermost transaction commits: synchronously, with the report
 * (the publish answer carries it); inside a transaction (an operation of POST /batch) — scheduled with
 * Tx::afterCommit, the report says "scheduled".
 */
final class Purger
{
	public function __construct(private readonly Registry $registry)
	{
	}

	/**
	 * @param list<string> $urls absolute URLs
	 * @return array{status: string, urls: list<string>, report: list<array>}
	 */
	public function purge(array $urls): array
	{
		$urls = self::clean($urls);
		if ($urls === []) {
			return ['status' => 'nothing', 'urls' => [], 'report' => []];
		}
		if (Tx::active()) {
			Tx::afterCommit(function () use ($urls): void {
				$this->now($urls);
			});
			return ['status' => 'scheduled', 'urls' => $urls, 'report' => []];
		}
		return ['status' => 'done', 'urls' => $urls, 'report' => $this->now($urls)];
	}

	/**
	 * @param list<string> $urls
	 * @return list<array> one entry per URL: {url, …report of the purger}; with several purgers — {url, purgers: [reports]}
	 */
	public function now(array $urls): array
	{
		$byUrl = [];
		foreach ($this->registry->all(Registry::PURGERS) as $purger) {
			if (!$purger instanceof CachePurgerInterface) {
				continue;
			}
			try {
				$report = $purger->purge($urls);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] cache purge failed: ' . $e::class . ': ' . $e->getMessage());
				$report = array_fill_keys($urls, ['result' => 'error', 'error' => 'purger failed']);
			}
			foreach ($urls as $url) {
				$entry = $report[$url] ?? ['skipped' => 'not_reported'];
				$byUrl[$url][] = is_array($entry) ? $entry : ['result' => $entry];
			}
		}
		$out = [];
		foreach ($urls as $url) {
			$list = $byUrl[$url] ?? [['skipped' => 'no_purger']];
			$out[] = ['url' => $url] + (count($list) === 1 ? $list[0] : ['purgers' => $list]);
		}
		return $out;
	}

	/** Counts of a report for summaries: purged, not_cached, error, skipped. @param list<array> $report */
	public static function summary(array $report): array
	{
		$s = ['urls' => count($report), 'purged' => 0, 'not_cached' => 0, 'errors' => 0, 'skipped' => 0];
		foreach ($report as $e) {
			if (isset($e['purgers'])) {
				$e = ['results' => array_merge(...array_map(static fn (array $p): array => array_filter([$p['get']['result'] ?? null, $p['head']['result'] ?? null, $p['result'] ?? null]), $e['purgers']))];
			}
			if (isset($e['skipped'])) {
				$s['skipped']++;
				continue;
			}
			$results = $e['results'] ?? array_filter([$e['get']['result'] ?? null, $e['head']['result'] ?? null, $e['result'] ?? null]);
			if (in_array('error', $results, true)) {
				$s['errors']++;
			} elseif (in_array('purged', $results, true)) {
				$s['purged']++;
			} else {
				$s['not_cached']++;
			}
		}
		return $s;
	}

	/** @return list<string> */
	private static function clean(array $urls): array
	{
		return array_values(array_unique(array_filter($urls, static fn (mixed $u): bool => is_string($u) && $u !== '')));
	}
}
