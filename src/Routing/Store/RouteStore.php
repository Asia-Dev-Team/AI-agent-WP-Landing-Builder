<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Store;

/**
 * Storage of public routes (table trl_routes). One active route per address: the unique key
 * active_path_hash (= path_hash of active rows, NULL otherwise) guarantees it in MySQL.
 *
 * Row: { id, path (canonical), path_hash, type (live|working|redirect|gone|notfound), landing_id,
 *        target (array|null — see RouteService), status_code (int), active (bool), created_at, updated_at }
 */
interface RouteStore
{
	public function find(string $id): ?array;

	/** The row locked until the transaction ends (SELECT … FOR UPDATE), or null. */
	public function lock(string $id): ?array;

	/** The active route at an address (path_hash), or null. $lock — SELECT … FOR UPDATE (inside Tx). */
	public function activeByHash(string $hash, bool $lock = false): ?array;

	/** @return list<array> active routes owned by a landing */
	public function activeByLanding(string $landingId, bool $lock = false): array;

	/** @return list<array> all active routes (for the route map) */
	public function allActive(): array;

	/** @return list<array> active routes whose target mentions the landing (redirects to it, replacements) */
	public function activeReferencing(string $landingId): array;

	/**
	 * @param array<string, mixed> $row columns (id generated if absent)
	 * @return string the id
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_conflict (reason duplicate) when the address is taken
	 */
	public function insert(array $row): string;

	/** @return array the row after the update */
	public function update(string $id, array $fields): array;

	public function delete(string $id): bool;

	/**
	 * @param array<string, mixed> $filters column => value (type, landing_id, active, status_code)
	 * @return array{items: list<array>, total: int}
	 */
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array;
}
