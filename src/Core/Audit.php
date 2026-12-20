<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Journal of changing operations (author, time and content of changes; every
 * changing operation is logged). Table {prefix}trl_log. Written inside the caller's transaction, so a rolled
 * back operation leaves no record. Never stores secrets: callers pass summaries and JSON diffs of
 * builder data only.
 */
final class Audit
{
	private static ?string $requestId = null;

	public static function table(): string
	{
		global $wpdb;
		return $wpdb->prefix . 'trl_log';
	}

	/** One id per HTTP request, to group the records of a batch. */
	public static function requestId(): string
	{
		return self::$requestId ??= Ids::new('req');
	}

	/**
	 * @param array|null $diff JsonDiff changes (path, op, old, value) — kept compact
	 */
	public static function record(
		string $action,
		string $entityType,
		string $entityId,
		?int $revisionBefore = null,
		?int $revisionAfter = null,
		string $summary = '',
		?array $diff = null,
		?string $note = null,
	): void {
		global $wpdb;
		$user = wp_get_current_user();
		$ok = $wpdb->insert(self::table(), [
			'id' => Ids::new('log'),
			'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
			'actor' => (int) $user->ID,
			'actor_login' => (string) ($user->user_login ?? ''),
			'action' => $action,
			'entity_type' => $entityType,
			'entity_id' => $entityId,
			'revision_before' => $revisionBefore,
			'revision_after' => $revisionAfter,
			'summary' => mb_substr($summary, 0, 2000),
			'diff' => $diff === null ? null : self::compactDiff($diff),
			'request_id' => self::requestId(),
			'actor_ext' => self::externalActor(),
			'note' => $note === null ? null : mb_substr($note, 0, 2000),
		]);
		if ($ok === false) {
			// the journal is required: no journal entry — no change
			throw new TrlException('trl_internal', 'Could not write the change journal.');
		}
	}

	/** Author on the agent side: header X-TRL-Actor (free text, up to 191 characters, control characters removed). */
	public static function externalActor(): ?string
	{
		$v = isset($_SERVER['HTTP_X_TRL_ACTOR']) ? (string) $_SERVER['HTTP_X_TRL_ACTOR'] : '';
		$v = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $v));
		return $v === '' ? null : mb_substr($v, 0, 191);
	}

	/**
	 * @return array{items: list<array>, total: int}
	 */
	public static function query(?string $entityType, ?string $entityId, int $offset, int $limit, ?string $action = null): array
	{
		global $wpdb;
		$t = self::table();
		$where = '1=1';
		$args = [];
		foreach (['entity_type' => $entityType, 'entity_id' => $entityId, 'action' => $action] as $col => $val) {
			if ($val !== null && $val !== '') {
				$where .= " AND {$col} = %s";
				$args[] = $val;
			}
		}
		$total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE {$where}", ...$args) : "SELECT COUNT(*) FROM {$t}");
		$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE {$where} ORDER BY at DESC, id DESC LIMIT %d OFFSET %d", ...[...$args, max(0, $limit), max(0, $offset)]), ARRAY_A) ?: [];
		foreach ($rows as &$r) {
			$r['diff'] = $r['diff'] ? json_decode((string) $r['diff'], true) : null;
			foreach (['actor', 'revision_before', 'revision_after'] as $k) {
				if (!array_key_exists($k, $r)) {
					continue;
				}
				$r[$k] = $r[$k] === null ? null : (int) $r[$k];
			}
		}
		return ['items' => $rows, 'total' => $total];
	}

	/** Keep the journal small: at most 500 changes, long values cut. */
	private static function compactDiff(array $diff): string
	{
		$out = [];
		foreach (array_slice($diff, 0, 500) as $d) {
			foreach (['old', 'value'] as $k) {
				if (array_key_exists($k, $d)) {
					$json = (string) wp_json_encode($d[$k], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
					if (strlen($json) > 2000) {
						$d[$k] = ['$truncated' => true, 'bytes' => strlen($json)];
					}
				}
			}
			$out[] = $d;
		}
		if (count($diff) > 500) {
			$out[] = ['$truncated' => true, 'changes' => count($diff)];
		}
		return (string) wp_json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
}
