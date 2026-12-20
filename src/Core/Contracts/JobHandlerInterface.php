<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * A long operation type (batch publish, batch rollback, import, sitemap rebuild…).
 * Jobs are processed in portions: on POST /jobs/{id}/run and on the cron tick, so they do not
 * depend on WP-Cron being enabled. Register in your module's register():
 * $c->get(\AsiaDevTeam\LandingBuilder\Api\Jobs::class)->register($handler).
 *
 * A portion runs inside a transaction together with the saving of its state: its writes to module tables
 * and the new state are committed together, or rolled back together (failure, cancellation, lost lock).
 * External effects (files, WordPress objects, pings) go through Tx::afterCommit(). After a crash the same
 * portion runs again from the last saved state.
 */
interface JobHandlerInterface
{
	/** Job type, e.g. "publish.batch". */
	public function type(): string;

	/**
	 * Validate params and build the initial state. Throw TrlException on bad params.
	 * $jobId — id of the job being created (for logs, locks, names of temporary files).
	 *
	 * @return array{total:int}&array<string,mixed> state; "total" — number of steps for progress
	 */
	public function start(array $params, string $jobId): array;

	/**
	 * Do as much work as fits before $deadline (microtime(true) seconds). Return the new state:
	 * "done" (int, steps finished), optionally "total" (int, a refined total); when complete —
	 * "finished" => true with "result" (array), "errors" (list of error items for parts that failed)
	 * and "failed" (bool: the job as a whole failed; default — failed if there are errors and no result).
	 * A retryable TrlException (trl_busy…) keeps the job running: the portion is retried later.
	 */
	public function step(array $params, array $state, float $deadline, string $jobId): array;
}
