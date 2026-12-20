<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/** ResourceRowsInterface on MySQL: trl_resources through Db\Repository, history and draft columns — direct SQL. */
final class DbResourceRows implements ResourceRowsInterface
{
	private readonly ResourceRepository $repo;

	public function __construct(private readonly Schema $schema)
	{
		$this->repo = new ResourceRepository($schema);
	}

	public function find(string $id): ?array
	{
		return self::fromDb($this->repo->find($id));
	}

	public function lock(string $id): ?array
	{
		try {
			return self::fromDb($this->repo->lockForUpdate($id));
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_not_found') {
				return null;
			}
			throw $e;
		}
	}

	public function findByExternal(string $externalId): ?array
	{
		return self::fromDb($this->repo->findByExternal($externalId));
	}

	public function findByKey(string $projectId, string $type, string $key): ?array
	{
		$res = $this->repo->list(['project_id' => $projectId, 'type' => $type, 'res_key' => $key], null, 'updated_at', 'desc', 1, 0);
		return self::fromDb($res['items'][0] ?? null);
	}

	public function list(array $filters, ?string $search, string $orderBy, string $order, int $limit, int $offset): array
	{
		if (array_key_exists('key', $filters)) {
			$filters['res_key'] = $filters['key'];
			unset($filters['key']);
		}
		$res = $this->repo->list($filters, $search, $orderBy === 'key' ? 'res_key' : $orderBy, $order, $limit, $offset);
		return ['items' => array_map(static fn (array $r): array => (array) self::fromDb($r), $res['items']), 'total' => $res['total']];
	}

	public function insert(array $row): void
	{
		$this->repo->insert(self::toDb($row));
	}

	public function update(string $id, array $fields, int $expectedRevision, bool $bump): ?array
	{
		$fields = self::toDb($fields);
		if ($bump) {
			try {
				return self::fromDb($this->repo->update($id, $fields, $expectedRevision));
			} catch (TrlException $e) {
				if ($e->errorCode === 'trl_revision_conflict' || $e->errorCode === 'trl_not_found') {
					return null;
				}
				throw $e;
			}
		}
		global $wpdb;
		$allowed = ['draft_payload', 'draft_base_revision', 'status'];
		$sets = [];
		$values = [];
		foreach ($fields as $col => $value) {
			if (!in_array($col, $allowed, true)) {
				throw new \InvalidArgumentException("DbResourceRows::update(): {$col} cannot change without a new revision.");
			}
			if ($value === null) {
				$sets[] = "`{$col}` = NULL";
				continue;
			}
			$sets[] = "`{$col}` = " . ($col === 'draft_base_revision' ? '%d' : '%s');
			$values[] = $col === 'draft_payload' ? Json::encode($value) : $value;
		}
		$sets[] = '`updated_at` = %s';
		$values[] = gmdate('Y-m-d H:i:s');
		$sets[] = '`updated_by` = %d';
		$values[] = get_current_user_id();
		$values[] = $id;
		$values[] = $expectedRevision;
		$table = $this->repo->tableName();
		$affected = $wpdb->query($wpdb->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = %s AND `revision` = %d', ...$values));
		if ($affected === false) {
			error_log('[ai-agent-wp-landing-builder] database error in ' . $table . ': ' . $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
		$row = $this->find($id);
		return $row !== null && (int) $row['revision'] === $expectedRevision ? $row : null;
	}

	public function delete(string $id): void
	{
		global $wpdb;
		$this->repo->delete($id);
		$this->exec($wpdb->prepare('DELETE FROM `' . $this->schema->table('resource_revisions') . '` WHERE `resource_id` = %s', $id));
	}

	public function insertRevision(string $id, int $revision, mixed $payload, ?string $note): void
	{
		global $wpdb;
		$table = $this->schema->table('resource_revisions');
		$sql = "INSERT INTO `{$table}` (`resource_id`, `revision`, `payload`, `note`, `created_at`, `created_by`) VALUES (%s, %d, %s, "
			. ($note === null ? 'NULL' : '%s') . ', %s, %d)';
		$args = [$id, $revision, Json::encode($payload)];
		if ($note !== null) {
			$args[] = mb_substr($note, 0, 2000);
		}
		$args[] = gmdate('Y-m-d H:i:s');
		$args[] = get_current_user_id();
		$this->exec($wpdb->prepare($sql, ...$args));
	}

	public function revision(string $id, int $revision): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM `' . $this->schema->table('resource_revisions') . '` WHERE `resource_id` = %s AND `revision` = %d LIMIT 1', $id, $revision), ARRAY_A);
		return is_array($row) ? self::revisionRow($row) : null;
	}

	public function revisions(string $id, int $limit, int $offset, bool $withPayload): array
	{
		global $wpdb;
		$table = $this->schema->table('resource_revisions');
		$total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `resource_id` = %s", $id));
		$cols = $withPayload ? '*' : '`resource_id`, `revision`, `note`, `created_at`, `created_by`';
		$rows = $wpdb->get_results($wpdb->prepare("SELECT {$cols} FROM `{$table}` WHERE `resource_id` = %s ORDER BY `revision` DESC LIMIT %d OFFSET %d", $id, $limit, $offset), ARRAY_A);
		return ['items' => array_map([self::class, 'revisionRow'], is_array($rows) ? $rows : []), 'total' => $total];
	}

	private function exec(string $sql): void
	{
		global $wpdb;
		if ($wpdb->query($sql) === false) {
			error_log('[ai-agent-wp-landing-builder] database error: ' . $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
	}

	private static function revisionRow(array $r): array
	{
		$out = [
			'resource_id' => (string) $r['resource_id'],
			'revision' => (int) $r['revision'],
			'note' => $r['note'] ?? null,
			'created_at' => (string) $r['created_at'],
			'created_by' => (int) ($r['created_by'] ?? 0),
		];
		if (array_key_exists('payload', $r)) {
			$out['payload'] = $r['payload'] === null || $r['payload'] === '' ? null : Json::decode((string) $r['payload']);
		}
		return $out;
	}

	private static function fromDb(?array $row): ?array
	{
		if ($row === null) {
			return null;
		}
		if (array_key_exists('res_key', $row)) {
			$row['key'] = $row['res_key'];
			unset($row['res_key']);
		}
		return $row;
	}

	private static function toDb(array $row): array
	{
		if (array_key_exists('key', $row)) {
			$row['res_key'] = $row['key'];
			unset($row['key']);
		}
		foreach (['payload', 'draft_payload'] as $col) {
			if (isset($row[$col]) && $row[$col] === []) {
				$row[$col] = new \stdClass();
			}
		}
		return $row;
	}
}
