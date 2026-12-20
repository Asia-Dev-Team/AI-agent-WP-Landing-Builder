<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture;

use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;

/** ResourceRowsInterface in memory (same semantics as DbResourceRows; rollback-aware via snapshot()/restore()). */
final class MemoryResourceRows implements ResourceRowsInterface
{
	/** @var array<string, array> */
	public array $rows = [];

	/** @var array<string, array<int, array>> */
	public array $revs = [];

	public int $reads = 0;

	public function find(string $id): ?array
	{
		$this->reads++;
		return $this->rows[$id] ?? null;
	}

	public function lock(string $id): ?array
	{
		return $this->find($id);
	}

	public function findByExternal(string $externalId): ?array
	{
		foreach ($this->rows as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		return null;
	}

	public function findByKey(string $projectId, string $type, string $key): ?array
	{
		foreach ($this->rows as $r) {
			if ($r['project_id'] === $projectId && $r['type'] === $type && $r['key'] === $key) {
				return $r;
			}
		}
		return null;
	}

	public function list(array $filters, ?string $search, string $orderBy, string $order, int $limit, int $offset): array
	{
		$items = array_values(array_filter($this->rows, static function (array $r) use ($filters, $search): bool {
			foreach ($filters as $col => $v) {
				$col = $col === 'key' ? 'key' : $col;
				if (is_array($v) ? !in_array($r[$col], $v, true) : $r[$col] !== $v) {
					return false;
				}
			}
			return $search === null || str_contains((string) $r['key'], $search) || str_contains((string) $r['external_id'], $search);
		}));
		usort($items, static fn (array $a, array $b): int => ($order === 'asc' ? 1 : -1) * (strcmp((string) $a[$orderBy], (string) $b[$orderBy]) ?: strcmp($a['id'], $b['id'])));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}

	public function insert(array $row): void
	{
		if (isset($this->rows[$row['id']])) {
			throw new \LogicException('duplicate id');
		}
		$this->rows[$row['id']] = $row;
	}

	public function update(string $id, array $fields, int $expectedRevision, bool $bump): ?array
	{
		$row = $this->rows[$id] ?? null;
		if ($row === null || (int) $row['revision'] !== $expectedRevision) {
			return null;
		}
		$row = array_merge($row, $fields);
		if ($bump) {
			$row['revision'] = $expectedRevision + 1;
		}
		$row['updated_at'] = gmdate('Y-m-d H:i:s');
		return $this->rows[$id] = $row;
	}

	public function delete(string $id): void
	{
		unset($this->rows[$id], $this->revs[$id]);
	}

	public function insertRevision(string $id, int $revision, mixed $payload, ?string $note): void
	{
		$this->revs[$id][$revision] = ['resource_id' => $id, 'revision' => $revision, 'payload' => $payload, 'note' => $note, 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 0];
	}

	public function revision(string $id, int $revision): ?array
	{
		return $this->revs[$id][$revision] ?? null;
	}

	public function revisions(string $id, int $limit, int $offset, bool $withPayload): array
	{
		$all = $this->revs[$id] ?? [];
		krsort($all);
		$items = array_map(static function (array $r) use ($withPayload): array {
			if (!$withPayload) {
				unset($r['payload']);
			}
			return $r;
		}, array_values($all));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}

	/** Put a resource directly (tests). */
	public function seed(string $id, string $projectId, string $type, mixed $payload, ?string $key = null, int $revision = 1, array $history = []): array
	{
		$row = [
			'id' => $id, 'external_id' => null, 'project_id' => $projectId, 'type' => $type, 'key' => $key, 'payload' => $payload,
			'revision' => $revision, 'draft_payload' => null, 'draft_base_revision' => null, 'status' => 'active',
			'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00', 'created_by' => 0, 'updated_by' => 0,
		];
		$this->rows[$id] = $row;
		foreach ($history as $rev => $p) {
			$this->insertRevision($id, (int) $rev, $p, null);
		}
		$this->insertRevision($id, $revision, $payload, null);
		return $row;
	}
}
