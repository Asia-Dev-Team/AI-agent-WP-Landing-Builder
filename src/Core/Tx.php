<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Database transaction with real nesting: the outermost run() opens and commits/rolls back the
 * transaction, an inner run() is a savepoint. A failed inner level rolls back only its own work
 * (ROLLBACK TO SAVEPOINT) — the outer level may catch the exception and go on (POST /batch with
 * atomic:false, a handler that answers 4xx after a failed inner step, a dry run inside a batch).
 *
 * Callbacks are kept per level: afterCommit() of an inner level that succeeds joins its parent and
 * runs only when the outermost transaction commits; afterRollback() runs when the level that
 * registered it (or any level above it) rolls back.
 *
 * A deadlock makes InnoDB roll back the whole transaction, savepoints included; a lost connection
 * makes wpdb reconnect and go on in autocommit; DDL commits implicitly. All of them are detected by
 * the base savepoint trl_sp_0 set right after START TRANSACTION (it is gone afterwards): the
 * transaction is marked broken, every later run() fails, and the outermost level ends with a rollback
 * and an error — trl_busy (retryable: nothing was applied) only when the loss showed itself as a lock
 * error on the failing statement and the exception went straight up; trl_outcome_unknown (not retryable)
 * in every other case — never with a silent partial commit. While a transaction is broken, the "query"
 * filter of wpdb refuses every statement but ROLLBACK: nothing can slip into autocommit after the loss.
 * Exceptions marked TxControl (dry run, batch abort) roll back without being translated. Every rollback
 * fires Hooks::CACHE_RESET, so modules drop request caches of the rolled-back work.
 *
 * Rule: inside a transaction write only the module's own tables. WordPress objects that live in the
 * object cache (options, cron, posts, post meta) are written in afterCommit(): a MySQL rollback does not
 * roll back Redis, and a cached value of a rolled-back write would stay. Routes whose handlers break
 * this rule must be declared 'tx' => false (Api\Controller::route()).
 */
final class Tx
{
	/** @var list<array{commit: list<callable(): void>, rollback: list<callable(): void>}> [0] — the outermost level */
	private static array $frames = [];

	private static bool $broken = false;

	/** Savepoint set right after START TRANSACTION: it disappears with a lost transaction. */
	private const BASE = 'trl_sp_0';

	/** The loss was seen as a lock error (deadlock) on the statement that failed: nothing of ours survived. */
	private static bool $lostAtLock = false;

	private static bool $guarded = false;

	public static function isBroken(): bool
	{
		return self::$broken;
	}

	/**
	 * wpdb "query" filter: while the transaction is broken, every statement except ROLLBACK is replaced by one
	 * that fails, so the operation cannot go on in autocommit after the loss.
	 */
	public static function filterQuery(mixed $query): mixed
	{
		if (self::$broken && self::$frames !== [] && is_string($query) && !preg_match('/^\s*ROLLBACK\b/i', $query)) {
			return 'SELECT trl_transaction_lost_refused()';
		}
		return $query;
	}

	public static function active(): bool
	{
		return self::$frames !== [];
	}

	public static function depth(): int
	{
		return count(self::$frames);
	}

	/**
	 * Defer a side effect (cache purge, file write, outgoing ping) until the outermost transaction
	 * commits; dropped on rollback. Outside a transaction — runs immediately.
	 */
	public static function afterCommit(callable $fn): void
	{
		if (self::$frames === []) {
			$fn();
			return;
		}
		self::$frames[array_key_last(self::$frames)]['commit'][] = $fn;
	}

	/**
	 * Clean-up for state outside MySQL that an operation touched inside the transaction (object cache
	 * keys of the module, in-memory registries, temporary files): runs if this level or a level above
	 * it rolls back. Outside a transaction — ignored.
	 */
	public static function afterRollback(callable $fn): void
	{
		if (self::$frames !== []) {
			self::$frames[array_key_last(self::$frames)]['rollback'][] = $fn;
		}
	}

	/**
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public static function run(callable $fn): mixed
	{
		global $wpdb;
		$outer = self::$frames === [];
		$savepoint = 'trl_sp_' . count(self::$frames);
		if ($outer) {
			self::$broken = false;
			self::$lostAtLock = false;
			if (!self::$guarded && function_exists('add_filter')) {
				add_filter('query', [self::class, 'filterQuery'], PHP_INT_MAX);
				self::$guarded = true;
			}
			if ($wpdb->query('START TRANSACTION') === false || $wpdb->query('SAVEPOINT ' . self::BASE) === false) {
				$wpdb->query('ROLLBACK');
				throw new TrlException('trl_internal', 'Could not start a database transaction.');
			}
		} else {
			if (self::$broken) {
				throw self::brokenError();
			}
			if ($wpdb->query('SAVEPOINT ' . $savepoint) === false) {
				self::$broken = true;
				throw self::brokenError();
			}
		}
		self::$frames[] = ['commit' => [], 'rollback' => []];

		try {
			$result = $fn();
		} catch (\Throwable $e) {
			$lockError = self::lastErrorIsLock();
			$frame = array_pop(self::$frames);
			if ($outer) {
				$intact = !self::$broken && $wpdb->query('ROLLBACK TO SAVEPOINT ' . self::BASE) !== false;
				if (!$intact && !self::$broken) {
					self::$lostAtLock = $lockError;
				}
				$atLock = self::$lostAtLock;
				$wpdb->query('ROLLBACK');
				self::$broken = false;
				self::$lostAtLock = false;
				self::runCallbacks($frame['rollback'], 'after-rollback');
				self::resetCaches();
				if (!$intact && !$atLock) {
					// the transaction was lost and the cause was not a lock error on the failing statement
					// (reconnect, implicit commit, or work went on after the loss): the outcome is unknown
					throw self::lostError($e);
				}
				if (!$intact && $e instanceof TxControl) {
					throw self::brokenError();
				}
				throw self::translate($e, $lockError);
			}
			if (self::$broken || $wpdb->query('ROLLBACK TO SAVEPOINT ' . $savepoint) === false) {
				// the savepoint is gone: InnoDB rolled back the whole transaction (deadlock) or the connection was lost
				if (!self::$broken) {
					self::$lostAtLock = $lockError;
				}
				self::$broken = true;
			}
			self::runCallbacks($frame['rollback'], 'after-rollback');
			self::resetCaches();
			throw self::translate($e, $lockError);
		}

		$frame = array_pop(self::$frames);
		if (!$outer) {
			if (self::$broken || $wpdb->query('RELEASE SAVEPOINT ' . $savepoint) === false) {
				self::$broken = true;
				self::runCallbacks($frame['rollback'], 'after-rollback');
				self::resetCaches();
				throw self::$lostAtLock ? self::brokenError() : self::lostError(null);
			}
			$parent = array_key_last(self::$frames);
			array_push(self::$frames[$parent]['commit'], ...$frame['commit']);
			array_push(self::$frames[$parent]['rollback'], ...$frame['rollback']);
			return $result;
		}

		if (self::$broken || $wpdb->query('RELEASE SAVEPOINT ' . self::BASE) === false) {
			// the transaction was lost and the operation still went on (an inner failure was caught, or an
			// error of wpdb was ignored): the outcome is unknown
			$wpdb->query('ROLLBACK');
			self::$broken = false;
			self::$lostAtLock = false;
			self::runCallbacks($frame['rollback'], 'after-rollback');
			self::resetCaches();
			throw self::lostError(null);
		}
		if ($wpdb->query('COMMIT') === false) {
			$wpdb->query('ROLLBACK');
			self::runCallbacks($frame['rollback'], 'after-rollback');
			self::resetCaches();
			// the server may or may not have committed
			throw new TrlException('trl_outcome_unknown', 'Could not commit the database transaction; it may or may not be applied. Re-read the entity before retrying.', [], null, ['outcome' => 'unknown']);
		}
		self::runCallbacks($frame['commit'], 'after-commit');
		return $result;
	}

	/** @param list<callable(): void> $callbacks rollback clean-ups run in reverse order (last registered first) */
	private static function runCallbacks(array $callbacks, string $what): void
	{
		if ($what === 'after-rollback') {
			$callbacks = array_reverse($callbacks);
		}
		foreach ($callbacks as $cb) {
			try {
				$cb();
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] ' . $what . ' callback failed: ' . $e::class . ': ' . $e->getMessage());
			}
		}
	}

	private static function resetCaches(): void
	{
		if (function_exists('do_action')) {
			try {
				do_action(Hooks::CACHE_RESET);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] cache reset failed: ' . $e::class . ': ' . $e->getMessage());
			}
		}
	}

	/** Deadlock (1213) or lock wait timeout (1205) in the last statement of wpdb. */
	public static function lastErrorIsLock(): bool
	{
		global $wpdb;
		if (isset($wpdb->dbh) && $wpdb->dbh instanceof \mysqli) {
			$no = mysqli_errno($wpdb->dbh);
			if ($no === 1205 || $no === 1213) {
				return true;
			}
		}
		$err = (string) ($wpdb->last_error ?? '');
		return $err !== '' && (stripos($err, 'Deadlock found') !== false || stripos($err, 'Lock wait timeout') !== false);
	}

	/** A statement that failed because of locking becomes a retryable trl_busy (unless it is already a specific error or a TxControl). */
	private static function translate(\Throwable $e, bool $lockError): \Throwable
	{
		if ($lockError && !$e instanceof TxControl && (!$e instanceof TrlException || $e->errorCode === 'trl_internal')) {
			return new TrlException('trl_busy', '', [], null, [], $e);
		}
		return $e;
	}

	/** The transaction was lost and the outcome is unknown: never retry blindly. */
	private static function lostError(?\Throwable $previous): TrlException
	{
		error_log('[ai-agent-wp-landing-builder] database transaction lost during the operation (deadlock, reconnect or implicit commit); outcome unknown');
		return new TrlException('trl_outcome_unknown', '', [], null, ['outcome' => 'unknown'], $previous);
	}

	private static function brokenError(): TrlException
	{
		return new TrlException('trl_busy', 'The database transaction was rolled back by the server (deadlock or lost connection); nothing was applied. Retry the request.');
	}
}
