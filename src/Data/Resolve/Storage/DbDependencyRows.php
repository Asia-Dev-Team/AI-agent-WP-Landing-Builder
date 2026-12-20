<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/** DependencyRowsInterface on MySQL (trl_dependencies). */
final class DbDependencyRows implements DependencyRowsInterface
{
	/** Rows per INSERT statement. */
	private const CHUNK = 200;

	public function __construct(private readonly Schema $schema)
	{
	}

	public function replace(string $fromType, string $fromId, array $rows): void
	{
		global $wpdb;
		$this->deleteFrom($fromType, $fromId);
		$table = $this->schema->table('dependencies');
		foreach (array_chunk($rows, self::CHUNK) as $chunk) {
			$values = [];
			$args = [];
			foreach ($chunk as $r) {
				$rev = $r['to_revision'] ?? null;
				$values[] = '(%s, %s, %s, %s, ' . ($rev === null ? 'NULL' : '%d') . ', %s)';
				array_push($args, $fromType, $fromId, (string) $r['to_type'], mb_substr((string) $r['to_id'], 0, 64));
				if ($rev !== null) {
					$args[] = (int) $rev;
				}
				$args[] = mb_substr((string) ($r['context'] ?? ''), 0, 512);
			}
			$this->exec($wpdb->prepare(
				"INSERT INTO `{$table}` (`from_type`, `from_id`, `to_type`, `to_id`, `to_revision`, `context`) VALUES " . implode(', ', $values),
				...$args,
			));
		}
	}

	public function from(string $fromType, string $fromId): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $this->schema->table('dependencies') . '` WHERE `from_type` = %s AND `from_id` = %s ORDER BY `id` ASC', $fromType, $fromId), ARRAY_A);
		return array_map([self::class, 'row'], is_array($rows) ? $rows : []);
	}

	public function to(array $toTypes, string $toId): array
	{
		global $wpdb;
		if ($toTypes === []) {
			return [];
		}
		$in = implode(', ', array_fill(0, count($toTypes), '%s'));
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $this->schema->table('dependencies') . "` WHERE `to_type` IN ({$in}) AND `to_id` = %s ORDER BY `id` ASC", ...[...$toTypes, $toId]), ARRAY_A);
		return array_map([self::class, 'row'], is_array($rows) ? $rows : []);
	}

	public function deleteFrom(string $fromType, string $fromId): void
	{
		global $wpdb;
		$this->exec($wpdb->prepare('DELETE FROM `' . $this->schema->table('dependencies') . '` WHERE `from_type` = %s AND `from_id` = %s', $fromType, $fromId));
	}

	private function exec(string $sql): void
	{
		global $wpdb;
		if ($wpdb->query($sql) === false) {
			error_log('[ai-agent-wp-landing-builder] database error in trl_dependencies: ' . $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
	}

	private static function row(array $r): array
	{
		return [
			'from_type' => (string) $r['from_type'],
			'from_id' => (string) $r['from_id'],
			'to_type' => (string) $r['to_type'],
			'to_id' => (string) $r['to_id'],
			'to_revision' => $r['to_revision'] === null ? null : (int) $r['to_revision'],
			'context' => (string) ($r['context'] ?? ''),
		];
	}
}
