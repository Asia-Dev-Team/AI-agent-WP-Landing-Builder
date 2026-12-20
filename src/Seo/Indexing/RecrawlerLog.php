<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Indexing;

/**
 * Read-only view of Recrawler's journal {prefix}recrawler_log (log_id, created_at GMT, level, search_engine,
 * direction, status_code, message): the rows written during one notification. Absent table — no rows.
 * Not final: unit tests replace the reader.
 */
class RecrawlerLog
{
	private const MESSAGE_MAX = 300;

	private ?string $table = null;

	private bool $checked = false;

	private function table(): ?string
	{
		global $wpdb;
		if (!$this->checked && is_object($wpdb)) {
			$t = $wpdb->prefix . 'recrawler_log';
			// "_" is a LIKE wildcard: escaped
			$this->table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t ? $t : null;
			$this->checked = true;
		}
		return $this->table;
	}

	public function maxId(): int
	{
		global $wpdb;
		$t = $this->table();
		return $t === null ? 0 : (int) $wpdb->get_var("SELECT MAX(log_id) FROM `{$t}`");
	}

	/**
	 * Rows written after $afterId (the maximum before the call), in order.
	 *
	 * @return list<array{log_id: int, at: string, engine: string, level: string, status_code: int, message: string}>
	 */
	public function since(int $afterId): array
	{
		global $wpdb;
		$t = $this->table();
		if ($t === null) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare("SELECT log_id, created_at, level, search_engine, status_code, message FROM `{$t}` WHERE log_id > %d ORDER BY log_id LIMIT 100", $afterId), ARRAY_A) ?: [];
		$out = [];
		foreach ($rows as $r) {
			$msg = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($r['message'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			// the link of a success is in the href: keep it visible after strip_tags
			if (preg_match('/href\s*=\s*(["\'])(.*?)\1/i', (string) ($r['message'] ?? ''), $m) === 1) {
				$href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
				if (!str_contains($msg, $href)) {
					$msg = $href . ' ' . $msg;
				}
			}
			$out[] = [
				'log_id' => (int) $r['log_id'],
				'at' => (string) $r['created_at'],
				'engine' => (string) $r['search_engine'],
				'level' => strtolower((string) $r['level']),
				'status_code' => (int) $r['status_code'],
				'message' => mb_substr($msg, 0, self::MESSAGE_MAX),
			];
		}
		return $out;
	}
}
