<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Jobs;

use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Media\Derivatives;
use AsiaDevTeam\LandingBuilder\Media\LibraryInterface;
use AsiaDevTeam\LandingBuilder\Media\MetaStore;

/**
 * Long operation "media.derivatives": makes the queued derivative images (pending in the index of
 * trl_media_meta) portion by portion. After each portion fires
 * do_action(Hooks::MEDIA_DERIVATIVES_READY, list<int> $attachmentIds): pages that showed fallbacks can
 * be re-rendered (render cache, nginx cache of dependent published pages).
 */
final class DerivativesJob implements JobHandlerInterface
{
	public const TYPE = 'media.derivatives';

	/** Portions in a row without progress before the job gives up (another process holds the files). */
	private const MAX_IDLE = 5;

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
		return ['total' => $this->store->pendingTotal(), 'done' => 0, 'failed' => 0, 'idle' => 0, 'attachments' => []];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$r = $this->derivatives->processQueue($deadline);
		$state['done'] = (int) ($state['done'] ?? 0) + $r['done'];
		$state['failed'] = (int) ($state['failed'] ?? 0) + $r['failed'];
		$state['total'] = $state['done'] + $state['failed'] + $r['left'];
		$state['attachments'] = array_values(array_unique([...(array) ($state['attachments'] ?? []), ...$r['attachments']]));
		$state['idle'] = ($r['done'] + $r['failed']) === 0 ? (int) ($state['idle'] ?? 0) + 1 : 0;
		if ($r['attachments'] !== []) {
			$this->library->action(Hooks::MEDIA_DERIVATIVES_READY, $r['attachments']);
		}
		if ($r['left'] === 0 || $state['idle'] >= self::MAX_IDLE) {
			$state['finished'] = true;
			$state['failed'] = false;
			$state['result'] = ['generated' => $state['done'], 'failed' => $state['failed'], 'left' => $r['left'], 'attachments' => $state['attachments']];
			if ($r['left'] > 0) {
				$state['errors'] = [['code' => 'trl_media_derivatives_pending', 'message' => "{$r['left']} derivative(s) are still pending (locked by another process); start the operation again.", 'retryable' => true]];
			}
		}
		return $state;
	}
}
