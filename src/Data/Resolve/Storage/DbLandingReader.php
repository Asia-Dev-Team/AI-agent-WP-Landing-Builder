<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * LandingReaderInterface: landings and projects through their owner's contracts (LandingStoreInterface,
 * ProjectStoreInterface of the Data store) when they are registered, else read-only queries; versions —
 * read-only queries to trl_versions (no contract reads snapshots).
 */
final class DbLandingReader implements LandingReaderInterface
{
	/** @var array<string, ?array> per-request cache of projects */
	private array $projects = [];

	public function __construct(private readonly Schema $schema, private readonly ?Container $c = null)
	{
	}

	private function landingStore(): ?LandingStoreInterface
	{
		return $this->c !== null && $this->c->has(LandingStoreInterface::class) ? $this->c->get(LandingStoreInterface::class) : null;
	}

	private static function fromRecord(array $rec): array
	{
		return [
			'id' => (string) $rec['id'],
			'project_id' => (string) ($rec['project_id'] ?? ''),
			'name' => (string) ($rec['name'] ?? ''),
			'status' => (string) ($rec['status'] ?? ''),
			'revision' => (int) ($rec['revision'] ?? 0),
			'published_version_id' => isset($rec['published_version_id']) && $rec['published_version_id'] !== '' ? (string) $rec['published_version_id'] : null,
			'document' => is_array($rec['document'] ?? null) ? $rec['document'] : [],
		];
	}

	public function landing(string $id): ?array
	{
		$store = $this->landingStore();
		if ($store !== null) {
			return $store->exists($id) ? self::fromRecord($store->get($id)) : null;
		}
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT `id`, `project_id`, `name`, `status`, `revision`, `published_version_id`, `state` FROM `' . $this->schema->table('landings') . '` WHERE `id` = %s LIMIT 1', $id), ARRAY_A);
		$this->check();
		return is_array($row) ? self::landingRow($row) : null;
	}

	public function project(string $id): ?array
	{
		if (array_key_exists($id, $this->projects)) {
			return $this->projects[$id];
		}
		if ($this->c !== null && $this->c->has(ProjectStoreInterface::class)) {
			$ps = $this->c->get(ProjectStoreInterface::class);
			if (!$ps->exists($id)) {
				return $this->projects[$id] = null;
			}
			$p = $ps->get($id);
			return $this->projects[$id] = ['id' => (string) $p['id'], 'name' => (string) ($p['name'] ?? ''), 'status' => (string) ($p['status'] ?? ''), 'data' => is_array($p['data'] ?? null) ? $p['data'] : []];
		}
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT `id`, `name`, `status`, `data` FROM `' . $this->schema->table('projects') . '` WHERE `id` = %s LIMIT 1', $id), ARRAY_A);
		$this->check();
		if (!is_array($row)) {
			return $this->projects[$id] = null;
		}
		$data = self::json($row['data'] ?? null);
		return $this->projects[$id] = [
			'id' => (string) $row['id'],
			'name' => (string) $row['name'],
			'status' => (string) $row['status'],
			'data' => is_array($data) ? $data : [],
		];
	}

	public function version(string $id): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT `id`, `landing_id`, `number`, `snapshot`, `deps`, `created_at` FROM `' . $this->schema->table('versions') . '` WHERE `id` = %s LIMIT 1', $id), ARRAY_A);
		$this->check();
		if (!is_array($row)) {
			return null;
		}
		$snapshot = self::json($row['snapshot'] ?? null);
		$deps = self::json($row['deps'] ?? null);
		return [
			'id' => (string) $row['id'],
			'landing_id' => (string) $row['landing_id'],
			'number' => (int) $row['number'],
			'snapshot' => is_array($snapshot) ? $snapshot : [],
			'deps' => is_array($deps) ? $deps : [],
			'created_at' => (string) $row['created_at'],
		];
	}

	public function landingsMeta(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique(array_map('strval', $ids)));
		if ($ids === []) {
			return [];
		}
		$store = $this->landingStore();
		if ($store !== null) {
			$out = [];
			foreach (array_chunk($ids, 100) as $chunk) {
				foreach ($store->query(['ids' => $chunk], 100, 0, ['id', 'project_id', 'name', 'status', 'published_version_id'])['items'] as $rec) {
					$l = self::fromRecord($rec);
					unset($l['document'], $l['revision']);
					$out[$l['id']] = $l;
				}
			}
			return $out;
		}
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '%s'));
			$rows = $wpdb->get_results($wpdb->prepare('SELECT `id`, `project_id`, `name`, `status`, `published_version_id` FROM `' . $this->schema->table('landings') . "` WHERE `id` IN ({$in})", ...$chunk), ARRAY_A);
			$this->check();
			foreach (is_array($rows) ? $rows : [] as $r) {
				$out[(string) $r['id']] = [
					'id' => (string) $r['id'],
					'project_id' => (string) $r['project_id'],
					'name' => (string) $r['name'],
					'status' => (string) $r['status'],
					'published_version_id' => $r['published_version_id'] === null ? null : (string) $r['published_version_id'],
				];
			}
		}
		return $out;
	}

	public function versionsMeta(array $ids): array
	{
		global $wpdb;
		$ids = array_values(array_unique(array_map('strval', $ids)));
		if ($ids === []) {
			return [];
		}
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '%s'));
			$rows = $wpdb->get_results($wpdb->prepare('SELECT `id`, `landing_id`, `number`, `created_at` FROM `' . $this->schema->table('versions') . "` WHERE `id` IN ({$in})", ...$chunk), ARRAY_A);
			$this->check();
			foreach (is_array($rows) ? $rows : [] as $r) {
				$out[(string) $r['id']] = ['id' => (string) $r['id'], 'landing_id' => (string) $r['landing_id'], 'number' => (int) $r['number'], 'created_at' => (string) $r['created_at']];
			}
		}
		return $out;
	}

	public function versionIds(string $landingId): array
	{
		global $wpdb;
		$ids = $wpdb->get_col($wpdb->prepare('SELECT `id` FROM `' . $this->schema->table('versions') . '` WHERE `landing_id` = %s', $landingId));
		$this->check();
		return array_map('strval', is_array($ids) ? $ids : []);
	}

	public function landings(?string $projectId, int $limit, int $offset): array
	{
		$store = $this->landingStore();
		if ($store !== null) {
			$filters = $projectId !== null ? ['project_id' => $projectId] : [];
			return array_map([self::class, 'fromRecord'], $store->query($filters, $limit, $offset, ['id', 'project_id', 'name', 'status', 'revision', 'published_version_id', 'document'])['items']);
		}
		global $wpdb;
		$table = $this->schema->table('landings');
		$cols = '`id`, `project_id`, `name`, `status`, `revision`, `published_version_id`, `state`';
		$sql = $projectId !== null
			? $wpdb->prepare("SELECT {$cols} FROM `{$table}` WHERE `project_id` = %s ORDER BY `id` ASC LIMIT %d OFFSET %d", $projectId, $limit, $offset)
			: $wpdb->prepare("SELECT {$cols} FROM `{$table}` ORDER BY `id` ASC LIMIT %d OFFSET %d", $limit, $offset);
		$rows = $wpdb->get_results($sql, ARRAY_A);
		$this->check();
		return array_map([self::class, 'landingRow'], is_array($rows) ? $rows : []);
	}

	private static function landingRow(array $row): array
	{
		$doc = self::json($row['state'] ?? null);
		return [
			'id' => (string) $row['id'],
			'project_id' => (string) $row['project_id'],
			'name' => (string) ($row['name'] ?? ''),
			'status' => (string) ($row['status'] ?? ''),
			'revision' => (int) ($row['revision'] ?? 0),
			'published_version_id' => ($row['published_version_id'] ?? null) === null ? null : (string) $row['published_version_id'],
			'document' => is_array($doc) ? $doc : [],
		];
	}

	private static function json(mixed $value): mixed
	{
		if (!is_string($value) || $value === '') {
			return null;
		}
		try {
			return Json::decode($value);
		} catch (TrlException) {
			error_log('[ai-agent-wp-landing-builder] broken JSON in a landing/project/version row');
			return null;
		}
	}

	private function check(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			error_log('[ai-agent-wp-landing-builder] database error: ' . $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
	}
}
