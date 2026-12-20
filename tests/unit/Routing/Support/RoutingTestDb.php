<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

/**
 * Minimal $wpdb for the Routing tests (the routes themselves live in MemoryRouteStore): transactions and
 * savepoints of Core\Tx, CONNECTION_ID(), $wpdb->insert() of the journal (Audit) with rollback.
 */
final class RoutingTestDb
{
	public string $prefix = 'wp_';
	public string $base_prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;

	/** @var array<string, list<array>> */
	public array $tables = [];

	/** @var list<array{name: ?string, tables: array}> */
	private array $stack = [];

	/** @var list<string> */
	public array $queries = [];

	public function query($sql)
	{
		$sql = trim((string) $sql);
		$this->queries[] = $sql;
		if (preg_match('/^(START TRANSACTION|BEGIN)$/i', $sql)) {
			$this->stack = [['name' => null, 'tables' => $this->tables]];
			return true;
		}
		if (preg_match('/^COMMIT$/i', $sql)) {
			$this->stack = [];
			return true;
		}
		if (preg_match('/^ROLLBACK$/i', $sql)) {
			if ($this->stack !== []) {
				$this->tables = $this->stack[0]['tables'];
			}
			$this->stack = [];
			return true;
		}
		if (preg_match('/^SAVEPOINT (\w+)$/i', $sql, $m)) {
			$this->stack[] = ['name' => $m[1], 'tables' => $this->tables];
			return true;
		}
		if (preg_match('/^RELEASE SAVEPOINT (\w+)$/i', $sql, $m)) {
			while ($this->stack !== [] && ($top = array_pop($this->stack))['name'] !== $m[1]) {
			}
			return true;
		}
		if (preg_match('/^ROLLBACK TO SAVEPOINT (\w+)$/i', $sql, $m)) {
			for ($i = count($this->stack) - 1; $i >= 0; $i--) {
				if ($this->stack[$i]['name'] === $m[1]) {
					$this->tables = $this->stack[$i]['tables'];
					$this->stack = array_slice($this->stack, 0, $i + 1);
					return true;
				}
			}
			return false;
		}
		return 0;
	}

	public function get_var($sql = null)
	{
		return preg_match('/CONNECTION_ID\(\)/i', (string) $sql) ? '1' : null;
	}

	public function get_results($sql = null, $output = 'OBJECT')
	{
		return [];
	}

	public function insert($table, $data, $format = null)
	{
		$this->tables[(string) $table][] = (array) $data;
		return 1;
	}

	public function prepare($query, ...$args)
	{
		return (string) $query;
	}

	public function esc_like($text)
	{
		return addcslashes((string) $text, '_%\\');
	}

	/** @return list<array> */
	public function rows(string $table): array
	{
		return $this->tables[$table] ?? [];
	}
}
