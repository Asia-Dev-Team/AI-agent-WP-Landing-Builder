<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Store;

/** RouteStore on MySQL (trl_routes). */
final class DbRouteStore implements RouteStore
{
	public function __construct(private readonly RouteRepository $repo)
	{
	}

	public function find(string $id): ?array
	{
		return $this->repo->find($id);
	}

	public function lock(string $id): ?array
	{
		$rows = $this->repo->select('`id` = %s', [$id], 'LIMIT 1 FOR UPDATE');
		return $rows[0] ?? null;
	}

	public function activeByHash(string $hash, bool $lock = false): ?array
	{
		$rows = $this->repo->select('`path_hash` = %s AND `active` = 1', [$hash], 'LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
		return $rows[0] ?? null;
	}

	public function activeByLanding(string $landingId, bool $lock = false): array
	{
		return $this->repo->select('`landing_id` = %s AND `active` = 1', [$landingId], 'ORDER BY `created_at` ASC' . ($lock ? ' FOR UPDATE' : ''));
	}

	public function allActive(): array
	{
		return $this->repo->select('`active` = 1', []);
	}

	public function activeReferencing(string $landingId): array
	{
		global $wpdb;
		$rows = $this->repo->select('`active` = 1 AND `target` LIKE %s', ['%' . $wpdb->esc_like($landingId) . '%']);
		return array_values(array_filter($rows, static function (array $r) use ($landingId): bool {
			$t = is_array($r['target'] ?? null) ? $r['target'] : [];
			return (($t['to']['landing_id'] ?? null) === $landingId) || (($t['replacement']['landing_id'] ?? null) === $landingId);
		}));
	}

	public function insert(array $row): string
	{
		return (string) $this->repo->insert($row);
	}

	public function update(string $id, array $fields): array
	{
		return $this->repo->update($id, $fields);
	}

	public function delete(string $id): bool
	{
		return $this->repo->delete($id);
	}

	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array
	{
		if ($search === null || $search === '') {
			return $this->repo->list($filters, null, $orderBy, $order, $limit, $offset);
		}
		// paths are stored percent-encoded with their case: search the decoded text case-insensitively
		// (routes are counted in hundreds or thousands — filtered in PHP)
		$where = ['1 = 1'];
		$args = [];
		foreach ($filters as $col => $val) {
			if (!in_array($col, ['type', 'landing_id', 'active', 'status_code'], true)) {
				throw \AsiaDevTeam\LandingBuilder\Core\TrlException::of('trl_validation_failed', "Unknown filter: {$col}.", null, null, 'unknown_filter', ['type', 'landing_id', 'active', 'status_code']);
			}
			if (is_array($val)) {
				$where[] = $val === [] ? '0 = 1' : "`{$col}` IN (" . implode(', ', array_fill(0, count($val), '%s')) . ')';
				array_push($args, ...array_map('strval', $val));
			} else {
				$where[] = "`{$col}` = " . (is_bool($val) || is_int($val) ? '%d' : '%s');
				$args[] = is_bool($val) ? (int) $val : $val;
			}
		}
		$orderBy = in_array($orderBy, ['created_at', 'updated_at', 'path', 'type', 'id'], true) ? $orderBy : 'created_at';
		$dir = strtolower((string) $order) === 'asc' ? 'ASC' : 'DESC';
		$needle = mb_strtolower(rawurldecode($search), 'UTF-8');
		$rows = array_values(array_filter(
			$this->repo->select(implode(' AND ', $where), $args, "ORDER BY `{$orderBy}` {$dir}, `id` {$dir}"),
			static fn (array $r): bool => str_contains(mb_strtolower(rawurldecode((string) $r['path']), 'UTF-8'), $needle),
		));
		return ['items' => array_slice($rows, max(0, $offset), max(1, $limit)), 'total' => count($rows)];
	}
}
