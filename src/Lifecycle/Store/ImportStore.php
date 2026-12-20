<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Store;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Repository;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Import sessions of the Lifecycle module (own tables, migration "lifecycle" v1):
 * - trl_imports — one per import: status receiving → ready → queued → running → done | failed, expected parts,
 *   bytes received, SHA-256 of the whole bundle, the job, expiry of the session;
 * - trl_import_items — the bundle in parts (kind "part", key = zero-padded number), the bundle laid out once
 *   per entity when the import starts (kind "ent", key "<type>:<n>"), and the map of created objects
 *   (kind "map", key "<type>:<source id>" → target), written in the same transaction as the object, so a
 *   repeated portion of the import job never creates an object twice.
 * The bundle is kept in MySQL, not in uploads/ (nginx would serve a .json file there to anyone).
 */
final class ImportStore extends Repository
{
	public const IMPORTS = 'imports';
	public const ITEMS = 'import_items';

	protected const TABLE = self::IMPORTS;
	protected const ID_PREFIX = 'imp';
	protected const ENTITY = 'Import';

	public static function define(Schema $schema): void
	{
		$bin = $schema->binary();
		$schema->define(self::IMPORTS, [
			'columns' => [
				'id' => "varchar(40){$bin} NOT NULL",
				'status' => "varchar(16) NOT NULL DEFAULT 'receiving'",
				'scope' => "varchar(16) NOT NULL DEFAULT 'landing'",
				'parts_expected' => 'int unsigned DEFAULT NULL',
				'bytes' => 'bigint unsigned NOT NULL DEFAULT 0',
				'sha256' => "char(64){$bin} NOT NULL DEFAULT ''",
				'job_id' => "varchar(40){$bin} DEFAULT NULL",
				'note' => 'text DEFAULT NULL',
				'created_at' => 'datetime NOT NULL',
				'updated_at' => 'datetime NOT NULL',
				'expires_at' => 'datetime NOT NULL',
				'created_by' => 'bigint unsigned NOT NULL DEFAULT 0',
			],
			'primary' => ['id'],
			'unique' => [],
			'keys' => ['expires_at' => ['expires_at']],
		]);
		$schema->define(self::ITEMS, [
			'columns' => [
				'import_id' => "varchar(40){$bin} NOT NULL",
				'kind' => "varchar(8){$bin} NOT NULL",
				'item_key' => "varchar(191){$bin} NOT NULL",
				'value' => 'longtext NOT NULL',
				'bytes' => 'int unsigned NOT NULL DEFAULT 0',
				'created_at' => 'datetime NOT NULL',
			],
			'primary' => ['import_id', 'kind', 'item_key'],
			'unique' => [],
			'keys' => [],
		]);
	}

	protected function defaults(): array
	{
		return ['bytes' => 0, 'job_id' => null, 'note' => null];
	}

	public function items(): string
	{
		return $this->schema->table(self::ITEMS);
	}

	public function open(string $scope, int $parts, ?string $sha256, int $ttl, ?string $note, int $now): array
	{
		$id = (string) $this->insert([
			'id' => Ids::new('imp'),
			'status' => 'receiving',
			'scope' => $scope,
			'parts_expected' => $parts,
			'sha256' => $sha256 === null ? '' : strtolower($sha256),
			'note' => $note === null ? null : mb_substr($note, 0, 2000),
			'expires_at' => $now + $ttl,
		]);
		return $this->session($id);
	}

	/** Session with the parts received and the map of created objects. @throws TrlException trl_not_found */
	public function session(string $id): array
	{
		$row = $this->get($id);
		$parts = $this->rows("SELECT `item_key` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'part' ORDER BY `item_key`", [$id]);
		return [
			'id' => (string) $row['id'],
			'title' => 'Import · ' . $row['id'],
			'status' => (string) $row['status'],
			'scope' => (string) $row['scope'],
			'parts_expected' => $row['parts_expected'],
			'parts_received' => array_map(static fn (array $p): int => (int) $p['item_key'], $parts),
			'bytes' => (int) $row['bytes'],
			'sha256' => $row['sha256'] !== '' ? $row['sha256'] : null,
			'job_id' => $row['job_id'],
			'note' => $row['note'],
			'map' => $this->map($id),
			'created_at' => self::iso($row['created_at']),
			'updated_at' => self::iso($row['updated_at']),
			'expires_at' => self::iso($row['expires_at']),
		];
	}

	/**
	 * Store (or replace) part $n under the lock of the session: only while receiving; the total counts a
	 * replaced part once.
	 *
	 * @throws TrlException trl_conflict (not receiving), trl_payload_too_large
	 */
	public function putPart(string $id, int $n, string $bytes, int $maxTotal): array
	{
		return Tx::run(function () use ($id, $n, $bytes, $maxTotal): array {
			$row = $this->lockForUpdate($id);
			if ($row['status'] !== 'receiving') {
				throw TrlException::of('trl_conflict', "Import {$id} is {$row['status']}: parts are no longer accepted.", '/status', $id, 'not_receiving', ['receiving']);
			}
			$key = sprintf('%06d', $n);
			$old = $this->rows("SELECT `bytes` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'part' AND `item_key` = %s", [$id, $key]);
			$total = (int) $row['bytes'] - (int) ($old[0]['bytes'] ?? 0) + strlen($bytes);
			if ($total > $maxTotal) {
				throw TrlException::of('trl_payload_too_large', "The bundle would exceed {$maxTotal} bytes.", '/data', $id, 'too_large', [$maxTotal]);
			}
			$this->exec("REPLACE INTO `{$this->items()}` (`import_id`, `kind`, `item_key`, `value`, `bytes`, `created_at`) VALUES (%s, 'part', %s, %s, %d, %s)", [$id, $key, base64_encode($bytes), strlen($bytes), gmdate('Y-m-d H:i:s')]);
			if ($total !== (int) $row['bytes']) {
				$this->update($id, ['bytes' => $total]);
			}
			return $this->session($id);
		});
	}

	/**
	 * The whole bundle: exactly parts 1…N, SHA-256 checked, parts read one by one.
	 *
	 * @throws TrlException trl_lifecycle_import_incomplete
	 */
	public function assemble(string $id): string
	{
		$s = $this->session($id);
		$expected = (int) ($s['parts_expected'] ?? 0);
		$received = $s['parts_received'];
		if ($expected < 1 || $received !== range(1, $expected)) {
			$missing = array_slice(array_values(array_diff(range(1, max(1, $expected)), $received)), 0, 50);
			throw new TrlException('trl_lifecycle_import_incomplete', 'The parts of the bundle are not exactly 1…' . $expected . '.', [
				Errors::item('trl_lifecycle_import_incomplete', 'Send the missing parts with PUT /imports/{id}/parts/{n}.', '/parts', $id, 'parts_missing', $missing),
			]);
		}
		$out = '';
		foreach ($received as $n) {
			$v = $this->rows("SELECT `value` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'part' AND `item_key` = %s", [$id, sprintf('%06d', $n)]);
			$chunk = base64_decode((string) ($v[0]['value'] ?? ''), true);
			if ($chunk === false) {
				throw new TrlException('trl_internal', 'A stored part of the bundle is damaged.');
			}
			$out .= $chunk;
		}
		if ($s['sha256'] !== null && !hash_equals($s['sha256'], hash('sha256', $out))) {
			throw new TrlException('trl_lifecycle_import_incomplete', 'SHA-256 of the assembled bundle does not match the declared one.', [
				Errors::item('trl_lifecycle_import_incomplete', 'The assembled bundle differs from the declared sha256: re-send the parts.', '/sha256', $id, 'checksum_mismatch'),
			]);
		}
		return $out;
	}

	/** Decoded bundle of the session (an object). @throws TrlException */
	public function bundle(string $id): array
	{
		$v = Json::decode($this->assemble($id));
		if (!is_array($v) || ($v !== [] && array_is_list($v))) {
			throw TrlException::of('trl_lifecycle_import_invalid', 'The bundle must be a JSON object.', '', $id, 'not_object');
		}
		return $v;
	}

	/**
	 * Move the session to "queued" for job $jobId — once: of two concurrent runs only one passes.
	 *
	 * @throws TrlException trl_conflict
	 */
	public function queue(string $id): void
	{
		$n = $this->exec("UPDATE `{$this->tableName()}` SET `status` = 'queued', `updated_at` = %s WHERE `id` = %s AND `status` IN ('receiving', 'ready')", [gmdate('Y-m-d H:i:s'), $id]);
		if ($n !== 1) {
			$s = $this->session($id);
			throw TrlException::of('trl_conflict', "Import {$id} is already {$s['status']}.", '/status', $id, 'already_run', ['receiving', 'ready']);
		}
	}

	public function setStatus(string $id, string $status, ?string $jobId = null): void
	{
		$this->update($id, ['status' => $status] + ($jobId !== null ? ['job_id' => $jobId] : []));
		if ($status === 'done') {
			$this->exec("DELETE FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` IN ('part', 'ent')", [$id]);
		}
	}

	/** Lay the bundle out per entity (once, when the import starts): $entities — type => list of values. */
	public function layout(string $id, array $entities): void
	{
		$this->exec("DELETE FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'ent'", [$id]);
		foreach ($entities as $type => $list) {
			foreach (array_values($list) as $n => $value) {
				$json = Json::encode($value);
				$this->exec("INSERT INTO `{$this->items()}` (`import_id`, `kind`, `item_key`, `value`, `bytes`, `created_at`) VALUES (%s, 'ent', %s, %s, %d, %s)", [$id, $type . ':' . sprintf('%06d', $n), $json, strlen($json), gmdate('Y-m-d H:i:s')]);
			}
		}
	}

	/** Laid-out entities of a type, in order. @return list<mixed> */
	public function entities(string $id, string $type): array
	{
		$out = [];
		foreach ($this->rows("SELECT `item_key`, `value` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'ent' ORDER BY `item_key`", [$id]) as $r) {
			if (str_starts_with((string) $r['item_key'], $type . ':')) {
				$out[] = Json::decode((string) $r['value']);
			}
		}
		return $out;
	}

	/** Target of an object created by this import, or null. */
	public function mapped(string $id, string $type, string $sourceId): ?string
	{
		$r = $this->rows("SELECT `value` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'map' AND `item_key` = %s", [$id, self::mapKey($type, $sourceId)]);
		return $r === [] ? null : (string) $r[0]['value'];
	}

	/** @return array<string, array<string, string>> type => source id => target id */
	public function map(string $id): array
	{
		$out = [];
		foreach ($this->rows("SELECT `value` FROM `{$this->items()}` WHERE `import_id` = %s AND `kind` = 'map'", [$id]) as $r) {
			$v = Json::decode((string) $r['value']);
			if (is_array($v)) {
				$out[(string) $v[0]][(string) $v[1]] = (string) $v[2];
			}
		}
		return $out;
	}

	public function putMap(string $id, string $type, string $sourceId, string $targetId): void
	{
		$this->exec("REPLACE INTO `{$this->items()}` (`import_id`, `kind`, `item_key`, `value`, `bytes`, `created_at`) VALUES (%s, 'map', %s, %s, 0, %s)", [$id, self::mapKey($type, $sourceId), Json::encode([$type, $sourceId, $targetId]), gmdate('Y-m-d H:i:s')]);
	}

	/**
	 * Drop expired sessions whose job is not queued or running ($busy tells it by the job id).
	 *
	 * @param callable(?string): bool $busy
	 */
	public function cleanup(int $now, callable $busy): int
	{
		$n = 0;
		foreach ($this->list(['expires_at <' => $now, 'status !=' => ['queued', 'running']], null, null, null, 50, 0, ['job_id'])['items'] as $r) {
			if ($busy($r['job_id'] ?? null)) {
				continue;
			}
			$this->exec("DELETE FROM `{$this->items()}` WHERE `import_id` = %s", [(string) $r['id']]);
			$this->delete((string) $r['id']);
			$n++;
		}
		return $n;
	}

	/** Key of a map item: readable when short, else hashed (the column holds 191 characters). */
	private static function mapKey(string $type, string $sourceId): string
	{
		$key = $type . ':' . $sourceId;
		return strlen($key) <= 191 ? $key : $type . ':#' . hash('sha256', $sourceId);
	}

	private static function iso(?string $d): ?string
	{
		return $d === null ? null : str_replace(' ', 'T', $d) . 'Z';
	}

	/** @return list<array<string, ?string>> */
	private function rows(string $sql, array $args): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
		if ((string) $wpdb->last_error !== '') {
			$this->fail();
		}
		return is_array($rows) ? array_values($rows) : [];
	}

	private function exec(string $sql, array $args): int
	{
		global $wpdb;
		$n = $wpdb->query($wpdb->prepare($sql, ...$args));
		if ($n === false) {
			$this->fail();
		}
		return (int) $n;
	}

	private function fail(): never
	{
		global $wpdb;
		error_log('[ai-agent-wp-landing-builder] database error (imports): ' . (string) $wpdb->last_error);
		throw new TrlException('trl_internal', 'Database error.');
	}
}
