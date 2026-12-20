<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Db\Repository без SQL: строки — в таблицах TrlCoreTestDb ($GLOBALS['wpdb']->tables) в виде, как из MySQL
 * (строки, NULL, JSON-текст), поэтому откат Tx возвращает и их, а собственный SQL репозиториев модуля
 * (setPostId, updateSystem, каскадное удаление) работает с теми же строками. Поведение — как у
 * Db\Repository: автоматические значения, ревизии и trl_revision_conflict, уникальные ключи и trl_conflict,
 * фильтры, поиск, сортировка, белые списки колонок.
 */
trait MemoryRepository
{
	public function find(string|int $id): ?array
	{
		$i = $this->indexOf($id);
		return $i === null ? null : $this->hydrate($this->rows()[$i]);
	}

	public function get(string|int $id): array
	{
		return $this->find($id) ?? throw TrlException::notFound(static::ENTITY, (string) $id);
	}

	public function findByExternal(string $externalId): ?array
	{
		foreach ($this->rows() as $row) {
			if (($row['external_id'] ?? null) === $externalId) {
				return $this->hydrate($row);
			}
		}
		return null;
	}

	public function insert(array $data): string|int
	{
		$def = $this->schema->definition(static::TABLE);
		$pk = $def['primary'][0];
		if (!array_key_exists($pk, $data)) {
			$data[$pk] = Ids::new(static::ID_PREFIX);
		}
		$now = gmdate('Y-m-d H:i:s');
		$user = get_current_user_id();
		foreach (['revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $user, 'updated_by' => $user] as $column => $value) {
			if (isset($def['columns'][$column]) && !array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}
		foreach ($this->defaults() as $column => $value) {
			if (!array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}
		$row = [];
		foreach ($def['columns'] as $column => $sql) {
			$row[$column] = array_key_exists($column, $data) ? $this->encodeValue($column, $data[$column]) : $this->columnDefault($column, $sql);
		}
		$this->assertKnown($data);
		$this->assertUnique($row, null);
		$db = $GLOBALS['wpdb'];
		$db->tables[$this->tableName()][] = $row;
		return (string) $data[$pk];
	}

	public function update(string|int $id, array $data, ?int $expectedRevision = null): array
	{
		$i = $this->indexOf($id);
		if ($i === null) {
			throw TrlException::notFound(static::ENTITY, (string) $id);
		}
		$this->assertKnown($data);
		$row = $this->rows()[$i];
		if ($expectedRevision !== null && (int) $row['revision'] !== $expectedRevision) {
			throw $this->conflict((string) $id, $expectedRevision, (int) $row['revision']);
		}
		$def = $this->schema->definition(static::TABLE);
		foreach (['updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => get_current_user_id()] as $column => $value) {
			if (isset($def['columns'][$column]) && !array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}
		foreach ($data as $column => $value) {
			$row[$column] = $this->encodeValue($column, $value);
		}
		if (isset($def['columns']['revision'])) {
			$row['revision'] = (string) ((int) $row['revision'] + 1);
		}
		$this->assertUnique($row, $i);
		$db = $GLOBALS['wpdb'];
		$db->tables[$this->tableName()][$i] = $row;
		return $this->hydrate($row);
	}

	public function delete(string|int $id, ?int $expectedRevision = null): bool
	{
		$i = $this->indexOf($id);
		if ($i === null) {
			return false;
		}
		$row = $this->rows()[$i];
		if ($expectedRevision !== null && (int) $row['revision'] !== $expectedRevision) {
			throw $this->conflict((string) $id, $expectedRevision, (int) $row['revision']);
		}
		$db = $GLOBALS['wpdb'];
		unset($db->tables[$this->tableName()][$i]);
		$db->tables[$this->tableName()] = array_values($db->tables[$this->tableName()]);
		return true;
	}

	public function list(array $filters = [], ?string $search = null, ?string $orderBy = null, ?string $order = null, int $limit = 20, int $offset = 0, ?array $columns = null): array
	{
		$def = $this->schema->definition(static::TABLE);
		$pk = $def['primary'][0];
		$rows = $this->rows();
		foreach ($filters as $key => $value) {
			if (!is_string($key) || preg_match('/^([a-z_][a-z0-9_]*)\s*(=|!=|<>|<=|>=|<|>)?$/D', trim($key), $m) !== 1 || !isset($def['columns'][$m[1]]) || in_array($m[1], static::JSON, true)) {
				throw TrlException::of('trl_validation_failed', "Unknown filter: {$key}.", null, null, 'unknown_filter');
			}
			$column = $m[1];
			$op = ($m[2] ?? '') === '' ? '=' : ($m[2] === '<>' ? '!=' : $m[2]);
			$rows = array_filter($rows, function (array $row) use ($column, $op, $value): bool {
				$have = $row[$column];
				if ($value === null) {
					return $op === '=' ? $have === null : $have !== null;
				}
				if (is_array($value)) {
					$in = in_array($have, array_map(fn (mixed $v): ?string => $this->encodeValue($column, $v), $value), true);
					return $op === '=' ? $in : !$in && $have !== null;
				}
				if ($have === null) {
					return false;
				}
				$c = self::cmp($have, $this->encodeValue($column, $value));
				return match ($op) { '=' => $c === 0, '!=' => $c !== 0, '<' => $c < 0, '<=' => $c <= 0, '>' => $c > 0, '>=' => $c >= 0 };
			});
		}
		if ($search !== null && $search !== '') {
			$rows = array_filter($rows, static function (array $row) use ($search): bool {
				foreach (static::SEARCH as $column) {
					if ($row[$column] !== null && mb_stripos((string) $row[$column], $search) !== false) {
						return true;
					}
				}
				return false;
			});
		}
		$sortable = static::SORTABLE !== [] ? static::SORTABLE : array_values(array_intersect(['created_at', 'updated_at'], array_keys($def['columns'])));
		$sortable[] = $pk;
		$orderBy ??= isset($def['columns']['created_at']) ? 'created_at' : $pk;
		if (!in_array($orderBy, $sortable, true)) {
			throw TrlException::of('trl_validation_failed', "Cannot sort by {$orderBy}.", null, null, 'not_sortable', array_values(array_unique($sortable)));
		}
		$dir = strtoupper($order ?? static::DEFAULT_ORDER);
		if ($dir !== 'ASC' && $dir !== 'DESC') {
			throw TrlException::of('trl_validation_failed', "Sort order must be asc or desc, got {$order}.", null, null, 'invalid_order', ['asc', 'desc']);
		}
		$rows = array_values($rows);
		usort($rows, static function (array $a, array $b) use ($orderBy, $pk, $dir): int {
			$c = self::cmp($a[$orderBy], $b[$orderBy]);
			if ($c === 0) {
				$c = self::cmp($a[$pk], $b[$pk]);
			}
			return $dir === 'DESC' ? -$c : $c;
		});
		$total = count($rows);
		$rows = array_slice($rows, $offset, $limit);
		if ($columns !== null) {
			$keep = array_flip([$pk, ...$columns]);
			$rows = array_map(static fn (array $r): array => array_intersect_key($r, $keep), $rows);
		}
		return ['items' => array_map(fn (array $r): array => $this->hydrate($r), $rows), 'total' => $total];
	}

	public function lockForUpdate(string|int $id): array
	{
		if (!Tx::active()) {
			throw new \LogicException(static::class . '::lockForUpdate() must run inside Tx::run().');
		}
		return $this->get($id);
	}

	/** @return list<array<string, ?string>> */
	private function rows(): array
	{
		return $GLOBALS['wpdb']->tables[$this->tableName()] ?? [];
	}

	private function indexOf(string|int $id): ?int
	{
		$pk = $this->schema->definition(static::TABLE)['primary'][0];
		foreach ($this->rows() as $i => $row) {
			if ((string) $row[$pk] === (string) $id) {
				return $i;
			}
		}
		return null;
	}

	private function encodeValue(string $column, mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		if (in_array($column, static::JSON, true)) {
			return Json::encode($value);
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}
		if ($value instanceof \DateTimeInterface) {
			return $value->format('Y-m-d H:i:s');
		}
		if (is_array($value) || is_object($value)) {
			throw new \InvalidArgumentException(static::class . ": bad value for {$column}.");
		}
		return (string) $value;
	}

	private function columnDefault(string $column, string $sql): ?string
	{
		if (preg_match("/DEFAULT '([^']*)'/", $sql, $m) === 1) {
			return $m[1];
		}
		if (preg_match('/DEFAULT (-?\d+)/', $sql, $m) === 1) {
			return $m[1];
		}
		if (Schema::isNullable($sql) || Schema::isGenerated($sql) || stripos($sql, 'auto_increment') !== false) {
			return null;
		}
		throw new \InvalidArgumentException(static::class . "::insert(): required column {$column} is missing.");
	}

	private function assertKnown(array $data): void
	{
		$columns = $this->schema->definition(static::TABLE)['columns'];
		foreach (array_keys($data) as $column) {
			if (!isset($columns[$column])) {
				throw new \InvalidArgumentException(static::class . ": unknown column {$column}.");
			}
		}
	}

	private function assertUnique(array $row, ?int $self): void
	{
		$def = $this->schema->definition(static::TABLE);
		foreach (['PRIMARY' => $def['primary']] + $def['unique'] as $columns) {
			$values = array_map(static fn (string $c): ?string => $row[$c], $columns);
			if (in_array(null, $values, true)) {
				continue;
			}
			foreach ($this->rows() as $i => $other) {
				if ($i !== $self && array_map(static fn (string $c): ?string => $other[$c], $columns) === $values) {
					$message = static::ENTITY . ': duplicate value of ' . implode(', ', $columns) . '.';
					throw new TrlException('trl_conflict', $message, [Errors::item('trl_conflict', $message, '/' . $columns[count($columns) - 1], null, 'duplicate')]);
				}
			}
		}
	}

	private function conflict(string $id, int $expected, int $current): TrlException
	{
		$message = sprintf('%s %s was changed by another request: expected revision %d, current %d.', static::ENTITY, $id, $expected, $current);
		return new TrlException('trl_revision_conflict', $message, [Errors::item('trl_revision_conflict', $message, '/revision', $id, 'stale_revision')], null, ['current_revision' => $current, 'expected_revision' => $expected]);
	}

	private static function cmp(?string $a, ?string $b): int
	{
		if ($a === null || $b === null) {
			return ($a === null ? 0 : 1) - ($b === null ? 0 : 1);
		}
		if (is_numeric($a) && is_numeric($b)) {
			return (float) $a <=> (float) $b;
		}
		return strcmp($a, $b) <=> 0;
	}
}
