<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/** A store whose database is unavailable (table missing, server gone). */
abstract class FailingStore implements RouteStore
{
	private static function fail(): never
	{
		throw new TrlException('trl_internal', 'Database error.');
	}

	public function find(string $id): ?array { self::fail(); }
	public function lock(string $id): ?array { self::fail(); }
	public function activeByHash(string $hash, bool $lock = false): ?array { self::fail(); }
	public function activeByLanding(string $landingId, bool $lock = false): array { self::fail(); }
	public function allActive(): array { self::fail(); }
	public function activeReferencing(string $landingId): array { self::fail(); }
	public function insert(array $row): string { self::fail(); }
	public function update(string $id, array $fields): array { self::fail(); }
	public function delete(string $id): bool { self::fail(); }
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array { self::fail(); }
}
