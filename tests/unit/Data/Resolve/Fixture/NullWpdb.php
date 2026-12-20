<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture;

/**
 * $wpdb for tests whose data lives in memory: accepts transaction statements (START, SAVEPOINT, COMMIT,
 * ROLLBACK, CONNECTION_ID), named locks (GET_LOCK / RELEASE_LOCK — granted) and journal inserts (Audit),
 * records them; nothing else is expected.
 */
final class NullWpdb
{
	public string $prefix = 'wp_';
	public string $base_prefix = 'wp_';
	public string $charset = 'utf8mb4';
	public string $last_error = '';
	public int $insert_id = 0;

	/** @var list<string> */
	public array $queries = [];

	/** @var list<array{table:string, data:array}> */
	public array $inserts = [];

	public function query($sql)
	{
		$this->queries[] = (string) $sql;
		return 1;
	}

	public function get_var($sql = null)
	{
		$sql = (string) $sql;
		$this->queries[] = $sql;
		return match (true) {
			str_contains($sql, 'CONNECTION_ID') => '7',
			str_contains($sql, 'GET_LOCK'), str_contains($sql, 'RELEASE_LOCK') => '1',
			default => null,
		};
	}

	public function get_row($sql = null)
	{
		$this->queries[] = (string) $sql;
		return null;
	}

	public function get_results($sql = null)
	{
		$this->queries[] = (string) $sql;
		return [];
	}

	public function insert($table, $data, $format = null)
	{
		$this->inserts[] = ['table' => (string) $table, 'data' => (array) $data];
		return 1;
	}

	public function prepare($query, ...$args)
	{
		return (string) $query;
	}

	public function esc_like($t)
	{
		return addcslashes((string) $t, '_%\\');
	}

	/** @return list<array> journal records (trl_log inserts) */
	public function journal(): array
	{
		return array_values(array_map(static fn (array $i): array => $i['data'], array_filter($this->inserts, static fn (array $i): bool => str_ends_with($i['table'], 'trl_log'))));
	}
}
