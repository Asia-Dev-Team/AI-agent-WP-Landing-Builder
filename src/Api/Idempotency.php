<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Protection against repeated application of a write. A write (POST, PUT, PATCH, DELETE)
 * with the header Idempotency-Key:
 * - claims the key with a lease: single autocommit statements, no long locks, no deadlocks;
 * - runs the operation; for a transactional route (Controller meta 'tx', the default) the answer is
 *   stored in the same transaction as the operation's own writes — "applied" and "remembered" cannot
 *   diverge; for other routes it is stored right after the operation;
 * - a successful answer (2xx, 3xx) is stored: a repeat with the same key and the same request
 *   (method, route, query, canonical JSON body, uploaded files) gets it again, with the header
 *   Idempotent-Replayed: true, and the operation does not run again;
 * - an error answer is not stored: the key is released, a repeat runs the operation again (an error
 *   means nothing was applied — for a transactional route an error answer also rolls the operation
 *   back — so a repeat after fixing the cause can succeed);
 * - an unknown outcome (the transaction was lost or COMMIT failed: trl_outcome_unknown) marks the key
 *   "unknown": every repeat with it gets trl_outcome_unknown (not retryable) until the key expires — the
 *   agent re-reads the entity and decides, with a new key; a non-transactional route whose worker died
 *   (lease over, nothing stored) is "unknown" too, it is never run a second time blindly;
 * - a transactional route whose worker dies (fatal error) releases its key at shutdown: MySQL rolls the
 *   transaction back when the connection closes, so a repeat is safe;
 * - the same key while the first request still runs → 409 trl_idempotency_in_progress (retryable,
 *   retry_after a few seconds); the lease of a crashed worker ends after LEASE_SECONDS, then the key
 *   can be claimed again; a claimed key never expires before its lease;
 * - the same key with a different request → 422 trl_idempotency_mismatch.
 * Keys are per user and kept api.idempotency_ttl seconds. Inside POST /batch the keys of single
 * operations are ignored: the batch request is the idempotent unit. Table {prefix}trl_idempotency.
 */
final class Idempotency
{
	public const LEASE_SECONDS = 300;

	/** Hint for a concurrent duplicate: the first request usually finishes within seconds. */
	private const RETRY_AFTER = 2;

	private const KEEP_HEADERS = ['ETag', 'Location', 'X-WP-Total', 'X-WP-TotalPages', 'X-TRL-Dry-Run'];

	/** @var array<string, string> keyHash => owner of keys claimed by this request for transactional routes and not settled yet */
	private array $pending = [];

	private bool $shutdownHooked = false;

	public function __construct(private readonly Defaults $defaults)
	{
	}

	public static function table(): string
	{
		global $wpdb;
		return $wpdb->prefix . 'trl_idempotency';
	}

	/** @param callable(): \WP_REST_Response $run */
	public function run(string $key, \WP_REST_Request $request, callable $run, bool $tx = true): \WP_REST_Response
	{
		if (strlen($key) > 255 || preg_match('/[^\x21-\x7e]/', $key) || $key === '') {
			throw TrlException::of('trl_bad_request', 'Idempotency-Key must be 1 to 255 visible ASCII characters.', null, null, 'bad_idempotency_key');
		}
		$keyHash = hash('sha256', get_current_user_id() . ':' . $key);
		$reqHash = self::requestHash($request);
		$this->collectGarbage();

		$claim = $this->claim($keyHash, $reqHash, $request, $tx);
		if ($claim instanceof \WP_REST_Response) {
			return $claim;
		}
		$owner = $claim;
		if ($tx) {
			$this->watchShutdown($keyHash, $owner);
		}

		if (!$tx) {
			try {
				$response = $run();
			} catch (\Throwable $e) {
				$this->releaseUnlessUnknown($keyHash, $owner, $e);
				throw $e;
			}
			if (!self::storable($response)) {
				$this->release($keyHash, $owner);
				return $response;
			}
			try {
				$this->store($keyHash, $owner, $response);
			} catch (\Throwable $e) {
				// the operation is applied; the claim stays until its lease ends, so a quick repeat gets 409, not a second run
				error_log('[ai-agent-wp-landing-builder] idempotent answer not stored: ' . $e->getMessage());
			}
			return $response;
		}

		try {
			$response = Tx::run(function () use ($run, $keyHash, $owner): \WP_REST_Response {
				$response = $run();
				if (!self::storable($response)) {
					// an error answer: roll the operation back, so a repeat starts from the same state
					throw new IdempotencyRelease($response);
				}
				$this->store($keyHash, $owner, $response);
				return $response;
			});
		} catch (IdempotencyRelease $released) {
			$this->release($keyHash, $owner);
			return $released->response;
		} catch (\Throwable $e) {
			$this->releaseUnlessUnknown($keyHash, $owner, $e);
			throw $e;
		} finally {
			unset($this->pending[$keyHash]);
		}
		return $response;
	}

	/** An unknown outcome marks the key "unknown" (repeats get trl_outcome_unknown); any other failure releases it. */
	private function releaseUnlessUnknown(string $keyHash, string $owner, \Throwable $e): void
	{
		if ($e instanceof TrlException && ($e->extra['outcome'] ?? null) === 'unknown') {
			$this->markUnknown($keyHash, $owner);
			return;
		}
		$this->release($keyHash, $owner);
	}

	private function markUnknown(string $keyHash, string $owner): void
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = 'unknown', lease_until = NULL WHERE key_hash = %s AND owner = %s AND state = 'in_progress'",
			$keyHash, $owner,
		));
	}

	/** A fatal error of a transactional route: the transaction is rolled back by MySQL, the key can be released. */
	private function watchShutdown(string $keyHash, string $owner): void
	{
		$this->pending[$keyHash] = $owner;
		if (!$this->shutdownHooked) {
			$this->shutdownHooked = true;
			register_shutdown_function(function (): void {
				foreach ($this->pending as $hash => $own) {
					try {
						$this->release($hash, $own);
					} catch (\Throwable) {
						// the lease ends anyway
					}
				}
				$this->pending = [];
			});
		}
	}

	/**
	 * Fingerprint of the request: method, route, sorted query, canonical JSON body (key order and
	 * formatting do not matter; {} and [] stay different), uploaded files (name, size, sha1).
	 */
	public static function requestHash(\WP_REST_Request $request): string
	{
		$query = $request->get_query_params();
		self::sortKeys($query);
		$body = (string) $request->get_body();
		if (trim($body) === '') {
			$body = '';
		}
		$ct = $request->get_content_type();
		$type = is_array($ct) ? strtolower((string) ($ct['value'] ?? '')) : '';
		if ($body !== '' && ($type === '' || str_contains($type, 'json'))) {
			try {
				$decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
				$body = (string) json_encode(self::canonical($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				// not JSON: the raw body is the fingerprint
			}
		}
		$files = [];
		foreach ((method_exists($request, 'get_file_params') ? (array) $request->get_file_params() : []) as $name => $f) {
			if (!is_array($f) || !isset($f['tmp_name'])) {
				continue;
			}
			// one file or a multi-file field (arrays of names, sizes, tmp_names)
			$tmp = (array) $f['tmp_name'];
			$names = (array) ($f['name'] ?? []);
			$sizes = (array) ($f['size'] ?? []);
			foreach ($tmp as $i => $path) {
				if (is_string($path) && is_file($path)) {
					$files[(string) $name . '#' . $i] = [(string) ($names[$i] ?? ''), (int) ($sizes[$i] ?? 0), (string) sha1_file($path)];
				}
			}
		}
		ksort($files);
		return hash('sha256', $request->get_method() . ' ' . $request->get_route() . '?' . http_build_query($query) . "\n" . $body . "\n" . json_encode($files));
	}

	/** @return string|\WP_REST_Response owner token of the claimed key, or the stored answer to replay */
	private function claim(string $keyHash, string $reqHash, \WP_REST_Request $request, bool $tx = true): string|\WP_REST_Response
	{
		global $wpdb;
		$t = self::table();
		$ttl = (int) $this->defaults->get('api.idempotency_ttl');
		for ($attempt = 0; $attempt < 4; $attempt++) {
			$now = time();
			$nowSql = gmdate('Y-m-d H:i:s', $now);
			// a consistent read: never waits for the lock of a request that is storing its answer
			$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE key_hash = %s", $keyHash), ARRAY_A);
			if (is_array($row)) {
				$leaseLive = $row['state'] !== 'done' && ($row['lease_until'] ?? null) !== null && (string) $row['lease_until'] >= $nowSql;
				if ((string) $row['expires_at'] < $nowSql && !$leaseLive) {
					// expired and nobody works on it: the key is free again
					$wpdb->query($wpdb->prepare(
						"DELETE FROM {$t} WHERE key_hash = %s AND expires_at < %s AND (state = 'done' OR lease_until IS NULL OR lease_until < %s)",
						$keyHash, $nowSql, $nowSql,
					));
					continue;
				}
				if (!hash_equals((string) $row['request_hash'], $reqHash)) {
					throw TrlException::of('trl_idempotency_mismatch', '', null, null, 'different_request');
				}
				if ($row['state'] === 'done') {
					return $this->replay($row);
				}
				if ($row['state'] === 'unknown') {
					throw new TrlException('trl_outcome_unknown', '', [], null, ['outcome' => 'unknown']);
				}
				if ($leaseLive) {
					throw new TrlException('trl_idempotency_in_progress', '', [], null, ['retry_after' => self::RETRY_AFTER]);
				}
				if (!$tx) {
					// a worker of a non-transactional route died with the key claimed: it may have applied the
					// operation (files, WordPress objects) — never run it a second time blindly
					$this->markUnknown($keyHash, (string) ($row['owner'] ?? ''));
					throw new TrlException('trl_outcome_unknown', '', [], null, ['outcome' => 'unknown']);
				}
				// the lease of a crashed worker is over: take the key over (and keep the row alive past the new lease)
				$owner = bin2hex(random_bytes(16));
				$leaseUntil = gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS);
				$took = $wpdb->query($wpdb->prepare(
					"UPDATE {$t} SET owner = %s, lease_until = %s, expires_at = GREATEST(expires_at, %s) WHERE key_hash = %s AND state = 'in_progress' AND owner = %s AND (lease_until IS NULL OR lease_until < %s)",
					$owner, $leaseUntil, gmdate('Y-m-d H:i:s', $now + max($ttl, self::LEASE_SECONDS)), $keyHash, (string) ($row['owner'] ?? ''), $nowSql,
				));
				if ($took === 1) {
					return $owner;
				}
				continue;
			}
			$owner = bin2hex(random_bytes(16));
			$res = $wpdb->query($wpdb->prepare(
				"INSERT IGNORE INTO {$t} (key_hash, route, method, request_hash, state, status, response, user_id, owner, lease_until, created_at, expires_at) VALUES (%s, %s, %s, %s, 'in_progress', 0, '', %d, %s, %s, %s, %s)",
				$keyHash, substr($request->get_route(), 0, 255), $request->get_method(), $reqHash, get_current_user_id(), $owner,
				gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS), $nowSql, gmdate('Y-m-d H:i:s', $now + max($ttl, self::LEASE_SECONDS)),
			));
			if ($res === 1) {
				return $owner;
			}
			if ($res === false && !Tx::lastErrorIsLock()) {
				throw new TrlException('trl_internal', 'Could not claim the Idempotency-Key.');
			}
			// 0 — a concurrent request inserted the key first; a lock error — the same race: look again
		}
		throw new TrlException('trl_idempotency_in_progress');
	}

	private function replay(array $row): \WP_REST_Response
	{
		$stored = json_decode((string) $row['response'], true);
		$resp = new \WP_REST_Response(is_array($stored) ? ($stored['data'] ?? null) : null, (int) $row['status']);
		foreach ((is_array($stored) ? (array) ($stored['headers'] ?? []) : []) as $h => $v) {
			$resp->header((string) $h, (string) $v);
		}
		$resp->header('Idempotent-Replayed', 'true');
		return $resp;
	}

	private function store(string $keyHash, string $owner, \WP_REST_Response $response): void
	{
		global $wpdb;
		$headers = self::keepHeaders($response->get_headers());
		$json = wp_json_encode(['data' => $response->get_data(), 'headers' => $headers]);
		if (!is_string($json)) {
			throw new TrlException('trl_internal', 'Could not encode the idempotent answer.');
		}
		$res = $wpdb->query($wpdb->prepare(
			'UPDATE ' . self::table() . " SET state = 'done', status = %d, response = %s, lease_until = NULL WHERE key_hash = %s AND owner = %s AND state = 'in_progress'",
			$response->get_status(), $json, $keyHash, $owner,
		));
		if ($res === false) {
			throw new TrlException('trl_internal', 'Could not store the idempotent answer.');
		}
		if ($res !== 1) {
			// the lease ran out while the operation ran and another request took the key over
			throw new TrlException('trl_idempotency_in_progress', 'The lease of this Idempotency-Key ran out during the operation and another request took the key over.');
		}
	}

	private function release(string $keyHash, string $owner): void
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . " WHERE key_hash = %s AND owner = %s AND state = 'in_progress'", $keyHash, $owner));
	}

	private function collectGarbage(): void
	{
		global $wpdb;
		if (mt_rand(1, 100) === 1) {
			$now = gmdate('Y-m-d H:i:s');
			$wpdb->query($wpdb->prepare(
				'DELETE FROM ' . self::table() . " WHERE expires_at < %s AND (state = 'done' OR lease_until IS NULL OR lease_until < %s) LIMIT 500",
				$now, $now,
			));
		}
	}

	/** Headers worth replaying (names compared case-insensitively). */
	public static function keepHeaders(array $headers): array
	{
		$keep = array_flip(array_map('strtolower', self::KEEP_HEADERS));
		$out = [];
		foreach ($headers as $name => $value) {
			if (isset($keep[strtolower((string) $name)])) {
				$out[(string) $name] = $value;
			}
		}
		return $out;
	}

	private static function storable(\WP_REST_Response $response): bool
	{
		$s = $response->get_status();
		return $s >= 200 && $s < 400;
	}

	private static function sortKeys(array &$a): void
	{
		ksort($a, SORT_STRING);
		foreach ($a as &$v) {
			if (is_array($v)) {
				self::sortKeys($v);
			}
		}
	}

	private static function canonical(mixed $v): mixed
	{
		if ($v instanceof \stdClass) {
			$props = get_object_vars($v);
			ksort($props, SORT_STRING);
			$o = new \stdClass();
			foreach ($props as $k => $x) {
				$o->{$k} = self::canonical($x);
			}
			return $o;
		}
		if (is_array($v)) {
			return array_map([self::class, 'canonical'], $v);
		}
		return $v;
	}
}
