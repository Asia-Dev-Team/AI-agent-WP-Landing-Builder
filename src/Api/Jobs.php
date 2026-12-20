<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobCancellableInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Long operations (status of long operations, recovery after an error).
 * Table {prefix}trl_jobs. Status: queued → running → done | failed | cancelled.
 * A portion runs on POST /jobs/{id}/run (time budget api.job_step_seconds) and on the cron hook
 * trl_jobs_tick; GET /jobs/{id} only reads. One worker at a time: a lock with an owner token
 * (locked_until + lock_token, atomic UPDATE); the result of a portion is saved only while the worker
 * still owns the lock and the job was not cancelled meanwhile. A retryable error keeps the job running
 * (up to MAX_RETRIES portions in a row), any other error fails it; a portion that dies without an
 * exception (time limit, memory) is counted by "attempts" and the job fails after MAX_ATTEMPTS such
 * portions. Finished jobs are removed after KEEP_DAYS days.
 */
final class Jobs
{
	public const CRON_HOOK = 'trl_jobs_tick';

	private const MAX_RETRIES = 5;

	/** Portions started in a row without a saved result (the process died: time limit, memory). */
	private const MAX_ATTEMPTS = 3;

	private const KEEP_DAYS = 30;

	/** Time budget of one cron tick, seconds (the tick also runs inside ordinary page requests). */
	private const TICK_BUDGET = 20.0;

	/** @var array<string, JobHandlerInterface> */
	private array $handlers = [];

	public function __construct(private readonly float $stepSeconds = 8.0)
	{
	}

	public static function table(): string
	{
		global $wpdb;
		return $wpdb->prefix . 'trl_jobs';
	}

	public function register(JobHandlerInterface $h): void
	{
		$this->handlers[$h->type()] = $h;
	}

	/** @return list<string> */
	public function types(): array
	{
		return array_keys($this->handlers);
	}

	public function create(string $type, array $params): array
	{
		global $wpdb;
		$h = $this->handlers[$type] ?? throw TrlException::of('trl_validation_failed', "Unknown job type: {$type}.", '/type', null, 'unknown_job_type', $this->types());
		$id = Ids::new('job');
		$state = $h->start($params, $id);
		$now = gmdate('Y-m-d H:i:s');
		$inserted = $wpdb->insert(self::table(), [
			'id' => $id,
			'type' => $type,
			'status' => 'queued',
			'params' => self::json($params),
			'state' => self::json($state),
			'progress_done' => 0,
			'progress_total' => max(0, (int) ($state['total'] ?? 0)),
			'result' => null,
			'error' => null,
			'lock_token' => '',
			'attempts' => 0,
			'created_by' => get_current_user_id(),
			'created_at' => $now,
			'updated_at' => $now,
		]);
		if ($inserted === false) {
			throw new TrlException('trl_internal', 'Could not create the job.');
		}
		// cron lives in the "cron" option (object cache): schedule only after the transaction commits
		Tx::afterCommit(static function (): void {
			if (!wp_next_scheduled(self::CRON_HOOK)) {
				wp_schedule_single_event(time() + 30, self::CRON_HOOK);
			}
		});
		return $this->get($id);
	}

	public function get(string $id): array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %s', $id), ARRAY_A);
		if (!$row) {
			throw TrlException::notFound('Job', $id);
		}
		return $this->present($row);
	}

	/** @return array{items: list<array>, total: int} */
	public function list(int $offset, int $limit, ?string $status = null, ?string $type = null): array
	{
		global $wpdb;
		$t = self::table();
		$where = '1=1';
		$args = [];
		if ($status !== null) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		if ($type !== null) {
			$where .= ' AND type = %s';
			$args[] = $type;
		}
		$total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE {$where}", ...$args) : "SELECT COUNT(*) FROM {$t} WHERE {$where}");
		$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", ...[...$args, $limit, $offset]), ARRAY_A) ?: [];
		return ['items' => array_map([$this, 'present'], $rows), 'total' => $total];
	}

	/**
	 * Process one portion of a job if it is not finished and no other worker holds it. The answer is
	 * the job; "busy": true — another worker is running a portion right now; "discarded": true — the
	 * job was cancelled (or its lock expired and was taken over) while this portion ran.
	 */
	public function step(string $id): array
	{
		global $wpdb;
		$t = self::table();
		$now = gmdate('Y-m-d H:i:s');
		$token = bin2hex(random_bytes(16));
		$lockUntil = gmdate('Y-m-d H:i:s', time() + (int) ceil($this->stepSeconds) + 60);
		// the lock is taken in autocommit, so other workers see it at once
		$locked = $wpdb->query($wpdb->prepare(
			"UPDATE {$t} SET locked_until = %s, lock_token = %s, status = 'running', attempts = attempts + 1, updated_at = %s WHERE id = %s AND status IN ('queued','running') AND (locked_until IS NULL OR locked_until < %s)",
			$lockUntil, $token, $now, $id, $now,
		));
		if ($locked === false) {
			throw new TrlException('trl_internal', 'Could not lock the job.');
		}
		if ($locked !== 1) {
			$job = $this->get($id);
			if (in_array($job['status'], ['queued', 'running'], true)) {
				$job['busy'] = true;
			}
			return $job;
		}
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id = %s", $id), ARRAY_A);
		if (!is_array($row)) {
			throw TrlException::notFound('Job', $id);
		}
		$h = $this->handlers[$row['type']] ?? null;
		$params = json_decode((string) $row['params'], true) ?: [];
		$state = json_decode((string) $row['state'], true) ?: [];
		$discarded = false;
		try {
			// the portion and the saving of its result are one transaction: if the job was cancelled or the lock
			// was taken over meanwhile, the portion's own writes are rolled back too, not only its state
			Tx::run(function () use ($h, $row, $params, $state, $id, $token): void {
				if (!$h) {
					throw new TrlException('trl_internal', "No handler for job type {$row['type']}.");
				}
				if ((int) ($row['attempts'] ?? 0) > self::MAX_ATTEMPTS) {
					throw new TrlException('trl_internal', 'The job stopped: its portion did not finish ' . self::MAX_ATTEMPTS . ' times in a row (time limit or memory).');
				}
				$next = $h->step($params, $state, microtime(true) + $this->stepSeconds, $id);
				unset($next['_retries']);
				$update = ['locked_until' => null, 'lock_token' => '', 'attempts' => '0', 'error' => null, 'state' => self::json($next), 'progress_done' => (string) max(0, (int) ($next['done'] ?? 0))];
				if (isset($next['total'])) {
					$update['progress_total'] = (string) max(0, (int) $next['total']);
				}
				if (!empty($next['finished'])) {
					$failed = array_key_exists('failed', $next) ? (bool) $next['failed'] : (!empty($next['errors']) && empty($next['result']));
					$update['status'] = $failed ? 'failed' : 'done';
					$update['result'] = self::json(['result' => $next['result'] ?? [], 'errors' => $next['errors'] ?? []]);
					$update['finished_at'] = gmdate('Y-m-d H:i:s');
				}
				if ($this->save($id, $token, $update) === 0) {
					throw new JobDiscard($next);
				}
			});
		} catch (JobDiscard $d) {
			$discarded = true;
			$job = $this->get($id);
			if ($job['status'] === 'cancelled' && $h instanceof JobCancellableInterface) {
				// cancelled while this portion ran: its writes are rolled back; files it made are cleaned up here
				$this->runCancelHook($h, $params, $d->state, $id);
			}
		} catch (\Throwable $e) {
			$retries = (int) ($state['_retries'] ?? 0) + 1;
			if ($e instanceof TrlException) {
				$error = ['code' => $e->errorCode, 'message' => $e->getMessage(), 'errors' => $e->errors];
				$retryable = Errors::retryable($e->errorCode) && $e->errorCode !== 'trl_internal';
			} else {
				// internal details go to the PHP log, not to the agent
				error_log('[ai-agent-wp-landing-builder] job ' . $id . ' failed: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
				$error = ['code' => 'trl_internal', 'message' => Errors::message('trl_internal'), 'errors' => []];
				$retryable = false;
			}
			$update = ['locked_until' => null, 'lock_token' => '', 'attempts' => '0', 'error' => self::json($error)];
			if ($retryable && $retries <= self::MAX_RETRIES) {
				$update['state'] = self::json(['_retries' => $retries] + $state);
			} else {
				$update['status'] = 'failed';
				$update['finished_at'] = gmdate('Y-m-d H:i:s');
			}
			if ($this->save($id, $token, $update) === 0) {
				$discarded = true;
			}
		}
		$job = $this->get($id);
		if ($discarded) {
			$job['discarded'] = true;
		}
		return $job;
	}

	/** Save a portion's result while this worker still owns the lock and nobody cancelled the job; rows changed (0 or 1). */
	private function save(string $id, string $token, array $update): int
	{
		global $wpdb;
		$update['updated_at'] = gmdate('Y-m-d H:i:s');
		$sets = [];
		$vals = [];
		foreach ($update as $col => $val) {
			if ($val === null) {
				$sets[] = "{$col} = NULL";
			} else {
				$sets[] = "{$col} = %s";
				$vals[] = (string) $val;
			}
		}
		array_push($vals, $id, $token);
		$saved = $wpdb->query($wpdb->prepare('UPDATE ' . self::table() . ' SET ' . implode(', ', $sets) . " WHERE id = %s AND lock_token = %s AND status = 'running'", ...$vals));
		if ($saved === false) {
			throw new TrlException('trl_internal', 'Could not save the job state.');
		}
		return (int) $saved;
	}

	public function cancel(string $id): array
	{
		global $wpdb;
		$now = gmdate('Y-m-d H:i:s');
		$res = $wpdb->query($wpdb->prepare(
			'UPDATE ' . self::table() . " SET status = 'cancelled', locked_until = NULL, lock_token = '', finished_at = %s, updated_at = %s WHERE id = %s AND status IN ('queued','running')",
			$now, $now, $id,
		));
		if ($res === false) {
			throw new TrlException('trl_internal', 'Could not cancel the job.');
		}
		$job = $this->get($id);
		if ($res === 1) {
			Audit::record('cancel', 'job', $id, null, null, 'Job cancelled: ' . $job['type']);
			$h = $this->handlers[$job['type']] ?? null;
			if ($h instanceof JobCancellableInterface) {
				$row = $wpdb->get_row($wpdb->prepare('SELECT params, state FROM ' . self::table() . ' WHERE id = %s', $id), ARRAY_A) ?: [];
				$params = json_decode((string) ($row['params'] ?? ''), true) ?: [];
				$state = json_decode((string) ($row['state'] ?? ''), true) ?: [];
				Tx::afterCommit(fn () => $this->runCancelHook($h, $params, $state, $id));
			}
		}
		return $job;
	}

	private function runCancelHook(JobCancellableInterface $h, array $params, array $state, string $id): void
	{
		try {
			$h->cancel($params, $state, $id);
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] job ' . $id . ' cancel clean-up failed: ' . $e::class . ': ' . $e->getMessage());
		}
	}

	/** JSON for a column; a value that cannot be encoded is an error, never an empty column. */
	private static function json(mixed $value): string
	{
		try {
			return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new TrlException('trl_internal', 'Job data could not be encoded as JSON.', [], null, [], $e);
		}
	}

	/** Cron: advance unfinished jobs within the time budget; keep the queue moving; remove old finished jobs. */
	public function tick(): void
	{
		global $wpdb;
		$t = self::table();
		$started = microtime(true);
		$pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status IN ('queued','running')");
		if ($pending > 0 && !wp_next_scheduled(self::CRON_HOOK)) {
			// scheduled before the work: if this run dies on a time limit, the next tick still comes
			wp_schedule_single_event(time() + 60, self::CRON_HOOK);
		}
		$now = gmdate('Y-m-d H:i:s');
		$ids = $pending > 0 ? ($wpdb->get_col($wpdb->prepare(
			"SELECT id FROM {$t} WHERE status IN ('queued','running') AND (locked_until IS NULL OR locked_until < %s) ORDER BY created_at, id LIMIT 10",
			$now,
		)) ?: []) : [];
		foreach ($ids as $n => $id) {
			// at least one portion per tick, also when api.job_step_seconds is close to the budget
			if ($n > 0 && microtime(true) - $started + $this->stepSeconds > self::TICK_BUDGET) {
				break;
			}
			try {
				$this->step((string) $id);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] job tick ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
			}
		}
		$wpdb->query($wpdb->prepare(
			"DELETE FROM {$t} WHERE status IN ('done','failed','cancelled') AND finished_at < %s LIMIT 100",
			gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400),
		));
	}

	private function present(array $row): array
	{
		$result = $row['result'] ? json_decode((string) $row['result'], true) : null;
		return [
			'id' => $row['id'],
			'type' => $row['type'],
			'status' => $row['status'],
			'progress' => ['done' => (int) $row['progress_done'], 'total' => (int) $row['progress_total']],
			'params' => json_decode((string) $row['params'], true),
			'result' => $result['result'] ?? null,
			'errors' => $result['errors'] ?? [],
			'error' => $row['error'] ? json_decode((string) $row['error'], true) : null,
			'created_at' => $row['created_at'],
			'updated_at' => $row['updated_at'],
			'finished_at' => $row['finished_at'] ?? null,
		];
	}
}
