<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * RouteStore in memory with the MySQL guarantees the module relies on: one active route per path_hash
 * (UNIQUE active_path_hash) → trl_conflict "duplicate"; a rollback of a Tx level (savepoints included)
 * restores the rows: every write inside a transaction registers Tx::afterRollback with the state before it;
 * a rollback runs the callbacks of the rolled-back levels in order and only the oldest one applies.
 */
final class MemoryRouteStore implements RouteStore
{
	/** @var array<string, array> */
	public array $rows = [];

	private int $clock = 0;

	private int $seq = 0;

	/** Sequence number of the restore applied in the current rollback burst, null when none. */
	private ?int $burst = null;

	public function find(string $id): ?array
	{
		return $this->rows[$id] ?? null;
	}

	public function lock(string $id): ?array
	{
		return $this->find($id);
	}

	public function activeByHash(string $hash, bool $lock = false): ?array
	{
		foreach ($this->rows as $r) {
			if ($r['active'] && $r['path_hash'] === $hash) {
				return $r;
			}
		}
		return null;
	}

	public function activeByLanding(string $landingId, bool $lock = false): array
	{
		return array_values(array_filter($this->rows, static fn (array $r): bool => $r['active'] && $r['landing_id'] === $landingId));
	}

	public function allActive(): array
	{
		return array_values(array_filter($this->rows, static fn (array $r): bool => (bool) $r['active']));
	}

	public function activeReferencing(string $landingId): array
	{
		return array_values(array_filter($this->allActive(), static function (array $r) use ($landingId): bool {
			$t = is_array($r['target'] ?? null) ? $r['target'] : [];
			return (($t['to']['landing_id'] ?? null) === $landingId) || (($t['replacement']['landing_id'] ?? null) === $landingId);
		}));
	}

	public function insert(array $row): string
	{
		$this->remember();
		$row += ['id' => Ids::new('rte'), 'landing_id' => null, 'target' => null, 'status_code' => 200, 'active' => true];
		$row['active'] = (bool) $row['active'];
		$this->assertUnique($row, null);
		$row['created_at'] = $row['updated_at'] = $this->now();
		$this->rows[$row['id']] = $row;
		return $row['id'];
	}

	public function update(string $id, array $fields): array
	{
		$this->remember();
		if (!isset($this->rows[$id])) {
			throw TrlException::notFound('Route', $id);
		}
		$row = array_merge($this->rows[$id], $fields);
		$row['active'] = (bool) $row['active'];
		$this->assertUnique($row, $id);
		$row['updated_at'] = $this->now();
		return $this->rows[$id] = $row;
	}

	public function delete(string $id): bool
	{
		$this->remember();
		$had = isset($this->rows[$id]);
		unset($this->rows[$id]);
		return $had;
	}

	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array
	{
		$rows = array_values(array_filter($this->rows, static function (array $r) use ($filters, $search): bool {
			foreach ($filters as $col => $val) {
				$v = $r[$col] ?? null;
				if (is_array($val) ? !in_array($v, $val, true) : $v !== $val) {
					return false;
				}
			}
			return $search === null || str_contains(mb_strtolower(rawurldecode((string) $r['path'])), mb_strtolower(rawurldecode($search)));
		}));
		$col = $orderBy ?? 'created_at';
		usort($rows, static fn (array $a, array $b): int => [$a[$col], $a['id']] <=> [$b[$col], $b['id']]);
		if (strtolower($order ?? 'desc') === 'desc') {
			$rows = array_reverse($rows);
		}
		return ['items' => array_slice($rows, $offset, $limit), 'total' => count($rows)];
	}

	private function assertUnique(array $row, ?string $self): void
	{
		if (!$row['active']) {
			return;
		}
		foreach ($this->rows as $id => $r) {
			if ($id !== $self && $r['active'] && $r['path_hash'] === $row['path_hash']) {
				throw new TrlException('trl_conflict', 'Route: duplicate value of active_path_hash.', [Errors::item('trl_conflict', 'duplicate', '/active_path_hash', null, 'duplicate')]);
			}
		}
	}

	private function remember(): void
	{
		$this->burst = null;
		if (!Tx::active()) {
			return;
		}
		$seq = ++$this->seq;
		$before = $this->rows;
		Tx::afterRollback(function () use ($seq, $before): void {
			if ($this->burst === null || $seq < $this->burst) {
				$this->rows = $before;
				$this->burst = $seq;
			}
		});
	}

	private function now(): string
	{
		return gmdate('Y-m-d H:i:s', 1_766_000_000 + $this->clock++);
	}
}
