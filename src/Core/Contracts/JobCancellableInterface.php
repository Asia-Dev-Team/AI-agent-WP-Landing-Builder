<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Optional for a JobHandlerInterface: clean-up after a job is cancelled (temporary files, reserved
 * addresses…). Called after the transaction that set the status "cancelled" commits, with the last
 * saved state; if a portion was running at that moment, its result is discarded and cancel() is called
 * once more with the state that portion produced. Must be idempotent.
 */
interface JobCancellableInterface
{
	public function cancel(array $params, array $state, string $jobId): void;
}
