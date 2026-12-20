<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Jobs;

use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Media\LibraryInterface;
use AsiaDevTeam\LandingBuilder\Media\MetaStore;
use AsiaDevTeam\LandingBuilder\Media\UsageFinder;

/**
 * Long operation "media.usage-scan": full scan of post contents (wp_posts is large) for the given
 * attachments; the result is stored in trl_media_meta.usage_scan and counts for deletion and
 * replacement checks during media.usage_scan_ttl seconds.
 */
final class UsageScanJob implements JobHandlerInterface
{
	public const TYPE = 'media.usage-scan';

	public function __construct(
		private readonly UsageFinder $usage,
		private readonly MetaStore $store,
		private readonly LibraryInterface $library,
	) {
	}

	public function type(): string
	{
		return self::TYPE;
	}

	public function start(array $params, string $jobId): array
	{
		$ids = $params['attachments'] ?? null;
		if (!is_array($ids) || $ids === [] || count($ids) > 200 || array_filter($ids, static fn (mixed $v): bool => !is_int($v) || $v < 1) !== []) {
			throw TrlException::of('trl_validation_failed', 'attachments must be a list of 1..200 attachment IDs.', '/attachments', null, 'invalid', [200]);
		}
		return ['total' => count($ids), 'done' => 0, 'queue' => array_values($ids), 'results' => []];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$queue = (array) ($state['queue'] ?? []);
		$results = (array) ($state['results'] ?? []);
		while ($queue !== [] && microtime(true) < $deadline) {
			$id = (int) array_shift($queue);
			$att = $this->library->get($id);
			if ($att === null) {
				$results[(string) $id] = ['error' => 'not_found'];
			} else {
				$scan = $this->usage->scanPosts($att);
				$this->store->saveUsageScan($id, $scan);
				$results[(string) $id] = $scan;
			}
			$state['done'] = (int) ($state['done'] ?? 0) + 1;
		}
		$state['queue'] = $queue;
		$state['results'] = $results;
		if ($queue === []) {
			$state['finished'] = true;
			$state['failed'] = false;
			$state['result'] = ['attachments' => $results];
		}
		return $state;
	}
}
