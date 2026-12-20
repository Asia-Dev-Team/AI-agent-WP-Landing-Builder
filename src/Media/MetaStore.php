<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Tables of the media module: trl_media_meta (module data about attachments — not in postmeta:
 * writes there flush the WordPress query cache in Redis) and trl_media_projects (attachment ↔ project,
 * many to many); reads of trl_dependencies (who uses an attachment), trl_projects, trl_landings and
 * trl_versions. All SQL through $wpdb->prepare(); table names from Db\Schema.
 *
 * Row of trl_media_meta, as returned: { attachment_id, owned (bool), external_id, original_name, sha256,
 *   focal ([x, y] | null), derivatives (key => entry), pending, usage_scan (array | null), revision,
 *   created_at, updated_at, created_by, updated_by }.
 * Not final: unit tests replace it with an in-memory store.
 * revision counts changes made through the API (focal point, fields, replacement, external_id); the
 * derivative index is a cache and does not change it.
 */
class MetaStore
{
	public const TABLE = 'media_meta';

	public function __construct(private readonly Schema $schema)
	{
	}

	/** Definition of trl_media_meta (registered by MediaModule, created by its migration). */
	public static function define(Schema $schema): void
	{
		$bin = $schema->binary();
		$schema->define(self::TABLE, [
			'columns' => [
				'attachment_id' => 'bigint unsigned NOT NULL',
				'owned' => 'tinyint(1) NOT NULL DEFAULT 0',          // uploaded through POST /media/upload
				'external_id' => "varchar(191){$bin} DEFAULT NULL",  // external ID of the agent (UNIQUE allows many NULLs)
				'original_name' => "varchar(255) NOT NULL DEFAULT ''",
				'sha256' => "char(64){$bin} NOT NULL DEFAULT ''",     // of the current file ('' — not computed)
				'focal_x' => 'decimal(6,5) DEFAULT NULL',
				'focal_y' => 'decimal(6,5) DEFAULT NULL',
				'derivatives' => 'longtext DEFAULT NULL',             // JSON: key => entry (index for listing and clean-up)
				'pending' => 'int unsigned NOT NULL DEFAULT 0',       // derivatives waiting for generation
				'usage_scan' => 'longtext DEFAULT NULL',              // JSON: last full scan of post contents
				'revision' => 'int unsigned NOT NULL DEFAULT 1',
				'created_at' => 'datetime NOT NULL',
				'updated_at' => 'datetime NOT NULL',
				'created_by' => 'bigint unsigned NOT NULL DEFAULT 0',
				'updated_by' => 'bigint unsigned NOT NULL DEFAULT 0',
			],
			'primary' => ['attachment_id'],
			'unique' => ['external_id' => ['external_id']],
			'keys' => ['sha256' => ['sha256'], 'owned' => ['owned'], 'pending' => ['pending']],
		]);
	}

	public function table(string $name = self::TABLE): string
	{
		return $this->schema->table($name);
	}

	public function get(int $id, bool $forUpdate = false): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM `' . $this->table() . '` WHERE attachment_id = %d LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''), $id), ARRAY_A);
		$this->failOnError();
		return is_array($row) ? $this->hydrate($row) : null;
	}

	/** @param list<int> $ids @return array<int, array> */
	public function getMany(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		if ($ids === []) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $this->table() . '` WHERE attachment_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', ...$ids), ARRAY_A);
		$this->failOnError();
		$out = [];
		foreach ((array) $rows as $r) {
			$h = $this->hydrate($r);
			$out[$h['attachment_id']] = $h;
		}
		return $out;
	}

	/** Revision for ETag/If-Match: 0 while the module keeps no data about the attachment. */
	public function revision(int $id): int
	{
		return (int) ($this->get($id)['revision'] ?? 0);
	}

	/** Create the row of an attachment if missing (revision 0, not owned). */
	public function ensure(int $id): void
	{
		global $wpdb;
		$now = gmdate('Y-m-d H:i:s');
		$wpdb->query($wpdb->prepare(
			'INSERT IGNORE INTO `' . $this->table() . '` (attachment_id, owned, revision, created_at, updated_at, created_by, updated_by) VALUES (%d, 0, 0, %s, %s, %d, %d)',
			$id, $now, $now, get_current_user_id(), get_current_user_id(),
		));
		$this->failOnError();
	}

	/**
	 * Row of an attachment uploaded through the module.
	 *
	 * @param array{original_name: string, sha256: string, external_id?: ?string, focal?: ?array} $data
	 * @throws TrlException trl_conflict (external_id taken)
	 */
	public function insertOwned(int $id, array $data): void
	{
		global $wpdb;
		$now = gmdate('Y-m-d H:i:s');
		$focal = $data['focal'] ?? null;
		$external = isset($data['external_id']) && $data['external_id'] !== '' ? (string) $data['external_id'] : null;
		$cols = ['attachment_id' => '%d', 'owned' => '1', 'original_name' => '%s', 'sha256' => '%s', 'revision' => '1', 'created_at' => '%s', 'updated_at' => '%s', 'created_by' => '%d', 'updated_by' => '%d'];
		$values = [$id, mb_substr($data['original_name'], 0, 255), $data['sha256'], $now, $now, get_current_user_id(), get_current_user_id()];
		if ($external !== null) {
			$cols['external_id'] = '%s';
			$values[] = $external;
		}
		if (is_array($focal)) {
			$cols['focal_x'] = '%f';
			$cols['focal_y'] = '%f';
			$values[] = (float) $focal[0];
			$values[] = (float) $focal[1];
		}
		$ok = $wpdb->query($wpdb->prepare(
			'INSERT INTO `' . $this->table() . '` (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', $cols) . ')',
			...$values,
		));
		if ($ok === false) {
			throw $this->dbError('/external_id');
		}
	}

	/**
	 * Change fields the API manages and raise the revision (optimistic check with $expected).
	 *
	 * @param array{focal?: ?array, external_id?: ?string, original_name?: string, sha256?: string, owned?: bool} $fields
	 * @throws TrlException trl_revision_conflict, trl_conflict
	 */
	public function update(int $id, array $fields, ?int $expected): array
	{
		global $wpdb;
		$this->ensure($id);
		$sets = [];
		$values = [];
		if (array_key_exists('focal', $fields)) {
			if ($fields['focal'] === null) {
				$sets[] = 'focal_x = NULL, focal_y = NULL';
			} else {
				$sets[] = 'focal_x = %f, focal_y = %f';
				$values[] = (float) $fields['focal'][0];
				$values[] = (float) $fields['focal'][1];
			}
		}
		if (array_key_exists('external_id', $fields)) {
			if ($fields['external_id'] === null || $fields['external_id'] === '') {
				$sets[] = 'external_id = NULL';
			} else {
				$sets[] = 'external_id = %s';
				$values[] = (string) $fields['external_id'];
			}
		}
		foreach (['original_name', 'sha256'] as $col) {
			if (array_key_exists($col, $fields)) {
				$sets[] = "{$col} = %s";
				$values[] = (string) $fields[$col];
			}
		}
		if (array_key_exists('owned', $fields)) {
			$sets[] = 'owned = %d';
			$values[] = $fields['owned'] ? 1 : 0;
		}
		$sets[] = 'revision = revision + 1, updated_at = %s, updated_by = %d';
		$values[] = gmdate('Y-m-d H:i:s');
		$values[] = get_current_user_id();
		$sql = 'UPDATE `' . $this->table() . '` SET ' . implode(', ', $sets) . ' WHERE attachment_id = %d';
		$values[] = $id;
		if ($expected !== null) {
			$sql .= ' AND revision = %d';
			$values[] = $expected;
		}
		$n = $wpdb->query($wpdb->prepare($sql, ...$values));
		if ($n === false) {
			throw $this->dbError('/external_id');
		}
		if ($n === 0 && $expected !== null) {
			$current = $this->revision($id);
			$message = "Media {$id} was changed by another request: expected revision {$expected}, current {$current}.";
			throw new TrlException('trl_revision_conflict', $message, [Errors::item('trl_revision_conflict', $message, '/revision', (string) $id, 'stale_revision', [$current])], null, ['current_revision' => $current]);
		}
		return $this->get($id) ?? [];
	}

	/**
	 * Change the derivative index of an attachment under a row lock (read-modify-write in its own
	 * transaction, or the caller's). $fn receives the index (key => entry) and returns the new one.
	 * The revision does not change: the index is a cache.
	 *
	 * @param callable(array): array $fn
	 */
	public function updateIndex(int $id, callable $fn): array
	{
		return Tx::run(function () use ($id, $fn): array {
			global $wpdb;
			$this->ensure($id);
			$row = $this->get($id, true);
			$index = $fn($row['derivatives'] ?? []);
			$pending = count(array_filter($index, static fn (array $e): bool => ($e['status'] ?? '') === 'pending'));
			$ok = $wpdb->query($wpdb->prepare(
				'UPDATE `' . $this->table() . '` SET derivatives = %s, pending = %d WHERE attachment_id = %d',
				$index === [] ? '{}' : Json::encode($index), $pending, $id,
			));
			if ($ok === false) {
				throw $this->dbError(null);
			}
			return $index;
		});
	}

	public function saveUsageScan(int $id, array $scan): void
	{
		global $wpdb;
		$this->ensure($id);
		$wpdb->query($wpdb->prepare('UPDATE `' . $this->table() . '` SET usage_scan = %s WHERE attachment_id = %d', Json::encode($scan), $id));
		$this->failOnError();
	}

	public function delete(int $id): void
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare('DELETE FROM `' . $this->table() . '` WHERE attachment_id = %d', $id));
		$wpdb->query($wpdb->prepare('DELETE FROM `' . $this->table('media_projects') . '` WHERE attachment_id = %d', $id));
		$this->failOnError();
	}

	public function findByExternal(string $externalId): ?int
	{
		global $wpdb;
		$v = $wpdb->get_var($wpdb->prepare('SELECT attachment_id FROM `' . $this->table() . '` WHERE external_id = %s LIMIT 1', $externalId));
		$this->failOnError();
		return $v === null ? null : (int) $v;
	}

	/** Owned attachments with this content. @return list<int> */
	public function findBySha(string $sha): array
	{
		global $wpdb;
		$col = $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM `' . $this->table() . '` WHERE sha256 = %s AND owned = 1 ORDER BY attachment_id', $sha));
		$this->failOnError();
		return array_map('intval', (array) $col);
	}

	/** Attachments with derivatives waiting. @return list<array> */
	public function withPending(int $limit): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . $this->table() . '` WHERE pending > 0 ORDER BY updated_at LIMIT %d', $limit), ARRAY_A);
		$this->failOnError();
		return array_map([$this, 'hydrate'], (array) $rows);
	}

	public function pendingTotal(): int
	{
		global $wpdb;
		return (int) $wpdb->get_var('SELECT COALESCE(SUM(pending), 0) FROM `' . $this->table() . '` WHERE pending > 0');
	}

	/** Attachment IDs that have derivatives in the index, after $after. @return list<int> */
	public function withDerivatives(int $after, int $limit): array
	{
		global $wpdb;
		$col = $wpdb->get_col($wpdb->prepare("SELECT attachment_id FROM `" . $this->table() . "` WHERE attachment_id > %d AND derivatives IS NOT NULL AND derivatives <> '{}' ORDER BY attachment_id LIMIT %d", $after, $limit));
		$this->failOnError();
		return array_map('intval', (array) $col);
	}

	// ------------------------------------------------------------ projects

	/** @return list<string> project IDs the attachment is bound to */
	public function projects(int $id): array
	{
		return $this->projectsMany([$id])[$id] ?? [];
	}

	/** @param list<int> $ids @return array<int, list<string>> */
	public function projectsMany(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		if ($ids === []) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare('SELECT attachment_id, project_id FROM `' . $this->table('media_projects') . '` WHERE attachment_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ') ORDER BY project_id', ...$ids), ARRAY_A);
		$this->failOnError();
		$out = [];
		foreach ((array) $rows as $r) {
			$out[(int) $r['attachment_id']][] = (string) $r['project_id'];
		}
		return $out;
	}

	/** @return bool true — bound now, false — it was bound already */
	public function bind(int $id, string $projectId): bool
	{
		global $wpdb;
		$n = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO `' . $this->table('media_projects') . '` (attachment_id, project_id, created_at) VALUES (%d, %s, %s)', $id, $projectId, gmdate('Y-m-d H:i:s')));
		if ($n === false) {
			throw $this->dbError(null);
		}
		return (int) $n > 0;
	}

	/** @return bool true — unbound, false — was not bound */
	public function unbind(int $id, string $projectId): bool
	{
		global $wpdb;
		$n = $wpdb->query($wpdb->prepare('DELETE FROM `' . $this->table('media_projects') . '` WHERE attachment_id = %d AND project_id = %s', $id, $projectId));
		if ($n === false) {
			throw $this->dbError(null);
		}
		return (int) $n > 0;
	}

	public function projectExists(string $projectId): bool
	{
		global $wpdb;
		$v = $wpdb->get_var($wpdb->prepare('SELECT id FROM `' . $this->table('projects') . '` WHERE id = %s LIMIT 1', $projectId));
		$this->failOnError();
		return $v !== null;
	}

	/** Project of a landing (null — no such landing). */
	public function landingProject(string $landingId): ?string
	{
		global $wpdb;
		$v = $wpdb->get_var($wpdb->prepare('SELECT project_id FROM `' . $this->table('landings') . '` WHERE id = %s LIMIT 1', $landingId));
		$this->failOnError();
		return $v === null ? null : (string) $v;
	}

	// ------------------------------------------------------------ dependencies

	/**
	 * Rows of trl_dependencies that point to attachments.
	 *
	 * @param list<int> $ids
	 * @return list<array{from_type: string, from_id: string, to_id: int, context: string}>
	 */
	public function dependents(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		if ($ids === []) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT from_type, from_id, to_id, context FROM `" . $this->table('dependencies') . "` WHERE to_type = 'media' AND to_id IN (" . implode(', ', array_fill(0, count($ids), '%s')) . ') ORDER BY from_type, from_id',
			...array_map('strval', $ids),
		), ARRAY_A);
		$this->failOnError();
		return array_map(static fn (array $r): array => ['from_type' => (string) $r['from_type'], 'from_id' => (string) $r['from_id'], 'to_id' => (int) $r['to_id'], 'context' => (string) $r['context']], (array) $rows);
	}

	/** @return array<int, array{landings: int, versions: int}> */
	public function dependentCounts(array $ids): array
	{
		$out = [];
		foreach ($this->dependents($ids) as $d) {
			$out[$d['to_id']] ??= ['landings' => [], 'versions' => []];
			$out[$d['to_id']][$d['from_type'] === 'version' ? 'versions' : 'landings'][$d['from_id']] = true;
		}
		return array_map(static fn (array $c): array => ['landings' => count($c['landings']), 'versions' => count($c['versions'])], $out);
	}

	/** Attachment IDs used by any landing or version. @return list<int> */
	public function usedIds(): array
	{
		global $wpdb;
		$col = $wpdb->get_col("SELECT DISTINCT to_id FROM `" . $this->table('dependencies') . "` WHERE to_type = 'media'");
		$this->failOnError();
		return array_values(array_filter(array_map('intval', (array) $col), static fn (int $i): bool => $i > 0));
	}

	/** @param list<string> $ids @return array<string, array{id: string, name: string, status: string, project_id: string, published_version_id: ?string}> */
	public function landings(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique($ids));
		if ($ids === []) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare('SELECT id, name, status, project_id, published_version_id FROM `' . $this->table('landings') . '` WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')', ...$ids), ARRAY_A);
		$this->failOnError();
		$out = [];
		foreach ((array) $rows as $r) {
			$out[(string) $r['id']] = ['id' => (string) $r['id'], 'name' => (string) $r['name'], 'status' => (string) $r['status'], 'project_id' => (string) $r['project_id'], 'published_version_id' => $r['published_version_id'] === null ? null : (string) $r['published_version_id']];
		}
		return $out;
	}

	/** @param list<string> $ids @return array<string, array{id: string, landing_id: string, number: int}> */
	public function versions(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique($ids));
		if ($ids === []) {
			return [];
		}
		$rows = $wpdb->get_results($wpdb->prepare('SELECT id, landing_id, number FROM `' . $this->table('versions') . '` WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')', ...$ids), ARRAY_A);
		$this->failOnError();
		$out = [];
		foreach ((array) $rows as $r) {
			$out[(string) $r['id']] = ['id' => (string) $r['id'], 'landing_id' => (string) $r['landing_id'], 'number' => (int) $r['number']];
		}
		return $out;
	}

	private function hydrate(array $r): array
	{
		$decode = static function (mixed $v): ?array {
			if (!is_string($v) || $v === '') {
				return null;
			}
			try {
				$d = Json::decode($v);
			} catch (TrlException) {
				return null;
			}
			return is_array($d) ? $d : null;
		};
		return [
			'attachment_id' => (int) $r['attachment_id'],
			'owned' => (bool) (int) ($r['owned'] ?? 0),
			'external_id' => isset($r['external_id']) && $r['external_id'] !== '' ? (string) $r['external_id'] : null,
			'original_name' => (string) ($r['original_name'] ?? ''),
			'sha256' => (string) ($r['sha256'] ?? ''),
			'focal' => isset($r['focal_x'], $r['focal_y']) ? [(float) $r['focal_x'], (float) $r['focal_y']] : null,
			'derivatives' => $decode($r['derivatives'] ?? null) ?? [],
			'pending' => (int) ($r['pending'] ?? 0),
			'usage_scan' => $decode($r['usage_scan'] ?? null),
			'revision' => (int) ($r['revision'] ?? 0),
			'created_at' => (string) ($r['created_at'] ?? ''),
			'updated_at' => (string) ($r['updated_at'] ?? ''),
			'created_by' => (int) ($r['created_by'] ?? 0),
			'updated_by' => (int) ($r['updated_by'] ?? 0),
		];
	}

	private function failOnError(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			throw $this->dbError(null);
		}
	}

	private function dbError(?string $path): TrlException
	{
		global $wpdb;
		$error = (string) $wpdb->last_error;
		if (str_starts_with($error, 'Duplicate entry')) {
			return TrlException::of('trl_conflict', 'external_id is already used by another attachment.', $path, null, 'duplicate');
		}
		error_log('[ai-agent-wp-landing-builder] media: database error: ' . $error);
		return new TrlException('trl_internal', 'Database error.');
	}
}
