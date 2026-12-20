<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support;

/**
 * $wpdb для тестов модуля data: TrlCoreTestDb (строки таблиц в памяти) плюс то, что использует Tx ядра и чего
 * нет в разборщике TrlCoreTestDb: SAVEPOINT / ROLLBACK TO SAVEPOINT / RELEASE SAVEPOINT (снимки таблиц) и
 * SELECT CONNECTION_ID(). Всё остальное — как у TrlCoreTestDb (свойства и методы передаются ему; $db->tables
 * изменяется по ссылке).
 */
final class DataTestDb
{
	public readonly \TrlCoreTestDb $inner;

	/** @var list<array{0: string, 1: array}> имя точки сохранения и снимок таблиц */
	private array $savepoints = [];

	public function __construct()
	{
		$this->inner = new \TrlCoreTestDb();
	}

	public function &__get(string $name): mixed
	{
		return $this->inner->$name;
	}

	public function __set(string $name, mixed $value): void
	{
		$this->inner->$name = $value;
	}

	public function __isset(string $name): bool
	{
		return isset($this->inner->$name);
	}

	public function __call(string $name, array $args): mixed
	{
		return $this->inner->$name(...$args);
	}

	public function prepare($query, ...$args)
	{
		return $this->inner->prepare($query, ...$args);
	}

	public function esc_like($text)
	{
		return $this->inner->esc_like($text);
	}

	public function query($query)
	{
		$sql = trim((string) $query);
		if (preg_match('/^SAVEPOINT (\w+)$/i', $sql, $m) === 1) {
			$this->inner->queries[] = $sql;
			$this->savepoints[] = [$m[1], $this->inner->tables];
			return true;
		}
		if (preg_match('/^ROLLBACK TO SAVEPOINT (\w+)$/i', $sql, $m) === 1) {
			$this->inner->queries[] = $sql;
			for ($i = count($this->savepoints) - 1; $i >= 0; $i--) {
				if ($this->savepoints[$i][0] === $m[1]) {
					$this->inner->tables = $this->savepoints[$i][1];
					$this->savepoints = array_slice($this->savepoints, 0, $i + 1);
					return true;
				}
			}
			return false;
		}
		if (preg_match('/^RELEASE SAVEPOINT (\w+)$/i', $sql, $m) === 1) {
			$this->inner->queries[] = $sql;
			for ($i = count($this->savepoints) - 1; $i >= 0; $i--) {
				if ($this->savepoints[$i][0] === $m[1]) {
					$this->savepoints = array_slice($this->savepoints, 0, $i);
					return true;
				}
			}
			return false;
		}
		if (preg_match('/^(START TRANSACTION|BEGIN|COMMIT|ROLLBACK)$/i', $sql) === 1) {
			$this->savepoints = [];
		}
		return $this->inner->query($query);
	}

	public function get_var($query = null, $x = 0, $y = 0)
	{
		if (preg_match('/^SELECT CONNECTION_ID\(\)$/i', trim((string) $query)) === 1) {
			return '1';
		}
		return $this->inner->get_var($query, $x, $y);
	}

	public function get_row($query = null, $output = OBJECT, $y = 0)
	{
		return $this->inner->get_row($query, $output, $y);
	}

	public function get_col($query = null, $x = 0)
	{
		return $this->inner->get_col($query, $x);
	}

	public function get_results($query = null, $output = OBJECT)
	{
		return $this->inner->get_results($query, $output);
	}

	public function insert($table, $data, $format = null)
	{
		return $this->inner->insert($table, $data, $format);
	}

	public function replace($table, $data, $format = null)
	{
		return $this->inner->replace($table, $data, $format);
	}

	public function update($table, $data, $where, $format = null, $where_format = null)
	{
		return $this->inner->update($table, $data, $where, $format, $where_format);
	}

	public function delete($table, $where, $where_format = null)
	{
		return $this->inner->delete($table, $where, $where_format);
	}
}
