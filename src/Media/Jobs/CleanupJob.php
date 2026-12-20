<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Jobs;

use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Media\Derivatives;
use AsiaDevTeam\LandingBuilder\Media\LibraryInterface;
use AsiaDevTeam\LandingBuilder\Media\MetaStore;

/**
 * Long operation "media.derivatives-cleanup": removes the derivative files of attachments that no
 * landing and no version (old ones included — they may be published again) references in
 * trl_dependencies, and of attachments that no longer exist. report_only — only lists them.
 */
final class CleanupJob implements JobHandlerInterface
{
	public const TYPE = 'media.derivatives-cleanup';

	public function __construct(
		private readonly Derivatives $derivatives,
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
		return ['total' => 0, 'done' => 0, 'after' => 0, 'removed' => [], 'files' => 0, 'kept' => 0];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$dry = !empty($params['report_only']);
		while (microtime(true) < $deadline) {
			$ids = $this->store->withDerivatives((int) $state['after'], 50);
			if ($ids === []) {
				$state['finished'] = true;
				$state['failed'] = false;
				$state['result'] = ['report_only' => $dry, 'removed_attachments' => $state['removed'], 'files_removed' => $state['files'], 'kept' => $state['kept']];
				return $state;
			}
			$used = [];
			foreach ($this->store->dependents($ids) as $d) {
				$used[$d['to_id']] = true;
			}
			foreach ($ids as $id) {
				$state['after'] = $id;
				$state['done']++;
				$state['total'] = max((int) $state['total'], (int) $state['done']);
				if (isset($used[$id]) && $this->library->get($id) !== null) {
					$state['kept']++;
					continue;
				}
				if (count($state['removed']) < 500) {
					$state['removed'][] = $id;
				}
				if (!$dry) {
					$state['files'] += $this->derivatives->deleteAll($id);
					$this->store->updateIndex($id, static fn (array $index): array => []);
				}
			}
		}
		return $state;
	}
}
