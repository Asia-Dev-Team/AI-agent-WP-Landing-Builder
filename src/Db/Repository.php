<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Base of the modules' repositories: one table of Schema with a one-column primary key.
 *
 * A subclass sets TABLE and, if needed, the other constants. Columns, their kinds, NULL-ability and
 * the primary key come from Schema: the whitelist of column names is the table definition itself,
 * and nothing else ever reaches the SQL text. All values go through $wpdb->prepare().
 *
 *   final class LandingRepository extends Repository {
 *       protected const TABLE = 'landings';
 *       protected const JSON = ['state'];
 *       protected const ID_PREFIX = 'lnd';
 *       protected const ENTITY = 'Landing';
 *       protected const SEARCH = ['name', 'external_id'];
 *       protected const SORTABLE = ['created_at', 'updated_at', 'name', 'published_at'];
 *   }
 *
 * Values in and out:
 * - JSON columns (JSON): written with Json::encode(), read with Json::decode(). PHP null is SQL NULL.
 *   An empty object must be passed as \stdClass to be stored as {} (see Core\Json).
 * - integer columns — int; tinyint(1) — bool; datetime — 'Y-m-d H:i:s' in UTC, datetime(6) — with
 *   '.uuuuuu'. Other columns — string.
 * - On write an integer is an int or its canonical decimal string ('42', not '042', ' 42', '+42', 42.0,
 *   true) within the range of the column type (unsigned — not negative). A date is
 *   \DateTimeInterface, a Unix timestamp, 'Y-m-d H:i:s[.u]' (UTC) or ISO 8601
 *   'Y-m-d\TH:i[:s[.frac]][Z|±hh:mm]' (no zone — UTC), parsed strictly (2026-02-30 is not a date, not
 *   March 2), years 1000–9999; it is stored in the format of the column (datetime drops the fraction).
 * - Primary key of an integer column: an int or a canonical decimal string; anything else matches no
 *   row (find() → null, get()/update()/lockForUpdate() → trl_not_found, delete() → false), never
 *   another row through a silent (int) cast.
 *
 * Automatic values: insert() — the primary key (Ids::new(ID_PREFIX)) unless given or AUTO_INCREMENT,
 * revision = 1, created_at/updated_at = now (UTC), created_by/updated_by = current user, then
 * defaults(); update() — updated_at, updated_by and revision = revision + 1 in the same statement.
 *
 * Errors: an unknown or computed column, NULL in a NOT NULL column, a missing required column, a value
 * of the wrong kind — \InvalidArgumentException (a bug of the caller). Duplicate key — trl_conflict
 * (reason duplicate, path — the column). Stale revision — trl_revision_conflict (extra:
 * current_revision, expected_revision). Unknown filter, sort column or order in list() —
 * trl_validation_failed with the allowed values. Other database errors — trl_internal (details go to
 * the PHP error log, not to the response).
 */
abstract class Repository
{
	/** Short table name from Schema::TABLES. */
	protected const TABLE = '';

	/** Columns stored as JSON (text columns only). */
	protected const JSON = [];

	/** Prefix of generated IDs (Ids::new()); '' — the caller gives the ID, or the column is AUTO_INCREMENT. */
	protected const ID_PREFIX = '';

	/** Entity name in messages: "Landing not found: lnd_…". */
	protected const ENTITY = 'Entity';

	/** Columns searched by list($filters, $search) with LIKE '%…%'; [] — no search. */
	protected const SEARCH = [];

	/** Columns list() can sort by (the primary key always can); [] — created_at and updated_at, if the table has them. */
	protected const SORTABLE = [];

	/** Default sort column of list(); '' — created_at if the table has it, else the primary key. */
	protected const DEFAULT_ORDERBY = '';

	/** Default sort direction of list(): ASC | DESC. */
	protected const DEFAULT_ORDER = 'DESC';

	private const OPERATORS = ['=', '!=', '<', '<=', '>', '>='];

	/** Bits of the MySQL integer types. */
	private const INT_BITS = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'integer' => 32, 'bigint' => 64];

	protected readonly Schema $schema;

	private readonly string $pk;

	/** @var array<string, string> column => int | bool | json | datetime | datetime6 | string */
	private readonly array $kinds;

	/** @var array<string, array{0: int, 1: int}> integer column => [min, max] of its type (unsigned: min 0) */
	private readonly array $intRange;

	/** @var array<string, true> */
	private readonly array $nullable;

	/** @var array<string, true> computed by MySQL, never written */
	private readonly array $generated;

	/** @var list<string> NOT NULL without DEFAULT: insert() must have them */
	private readonly array $required;

	private readonly bool $autoIncrement;

	/** @var array<string, list<string>> key name => columns: PRIMARY and UNIQUE keys */
	private readonly array $uniqueKeys;

	public function __construct(?Schema $schema = null)
	{
		$this->schema = $schema ?? new Schema();
		$def = $this->schema->definition(static::TABLE);
		if (count($def['primary']) !== 1) {
			throw new \LogicException(static::class . ': a repository needs a one-column primary key, ' . static::TABLE . ' has (' . implode(',', $def['primary']) . ').');
		}
		$this->pk = $def['primary'][0];

		$kinds = $intRange = $nullable = $generated = $required = [];
		foreach ($def['columns'] as $column => $sql) {
			$type = Schema::columnType($sql);
			$int = preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint)\b/', $type, $t) === 1 ? $t[1] : null;
			$kinds[$column] = match (true) {
				in_array($column, static::JSON, true) => 'json',
				$type === 'tinyint(1)' => 'bool',
				$int !== null => 'int',
				str_starts_with($type, 'datetime(') => 'datetime6',
				$type === 'datetime' => 'datetime',
				default => 'string',
			};
			if ($kinds[$column] === 'int') {
				$bits = self::INT_BITS[$int];
				$unsigned = str_ends_with($type, ' unsigned');
				$intRange[$column] = match (true) {
					$bits === 64 => [$unsigned ? 0 : PHP_INT_MIN, PHP_INT_MAX],   // bigint unsigned above PHP_INT_MAX: not representable
					$unsigned => [0, (1 << $bits) - 1],
					default => [-(1 << ($bits - 1)), (1 << ($bits - 1)) - 1],
				};
			}
			if ($kinds[$column] === 'json' && !str_contains($type, 'text')) {
				throw new \LogicException(static::class . ": JSON column {$column} is not a text column.");
			}
			if (Schema::isNullable($sql)) {
				$nullable[$column] = true;
			}
			if (Schema::isGenerated($sql)) {
				$generated[$column] = true;
			} elseif (!Schema::isNullable($sql) && stripos($sql, ' DEFAULT ') === false && stripos($sql, 'auto_increment') === false) {
				$required[] = $column;
			}
		}
		$this->kinds = $kinds;
		$this->intRange = $intRange;
		$this->nullable = $nullable;
		$this->generated = $generated;
		$this->required = $required;
		$this->autoIncrement = stripos($def['columns'][$this->pk], 'auto_increment') !== false;
		$this->uniqueKeys = ['PRIMARY' => $def['primary']] + $def['unique'];

		foreach (['JSON' => static::JSON, 'SEARCH' => static::SEARCH, 'SORTABLE' => static::SORTABLE] as $const => $columns) {
			foreach ($columns as $column) {
				if (!isset($this->kinds[$column])) {
					throw new \LogicException(static::class . "::{$const}: no column {$column} in " . static::TABLE . '.');
				}
			}
		}
		if (static::DEFAULT_ORDERBY !== '' && !in_array(static::DEFAULT_ORDERBY, $this->sortable(), true)) {
			throw new \LogicException(static::class . '::DEFAULT_ORDERBY ' . static::DEFAULT_ORDERBY . ' is not sortable.');
		}
	}

	/** Full table name, e.g. `wp_trl_landings`. */
	public function tableName(): string
	{
		return $this->schema->table(static::TABLE);
	}

	/** @return list<string> column names of the table */
	public function columns(): array
	{
		return array_keys($this->kinds);
	}

	/** Row by primary key, null if there is none. */
	public function find(string|int $id): ?array
	{
		return $this->fetch($id);
	}

	/**
	 * Row by primary key.
	 *
	 * @throws TrlException trl_not_found
	 */
	public function get(string|int $id): array
	{
		return $this->fetch($id) ?? throw TrlException::notFound(static::ENTITY, (string) $id);
	}

	/** Row by external ID of the agent, null if there is none. */
	public function findByExternal(string $externalId): ?array
	{
		global $wpdb;
		if (!isset($this->kinds['external_id'])) {
			throw new \LogicException(static::class . ': ' . static::TABLE . ' has no external_id.');
		}
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM `' . $this->tableName() . '` WHERE `external_id` = %s LIMIT 1', $externalId), ARRAY_A);
		$this->failOnError();
		return is_array($row) ? $this->hydrate($row) : null;
	}

	/** Endings nginx answers itself before PHP (the usual static files location of an nginx configuration). */
	public const STATIC_EXTENSIONS = ['js', 'css', 'png', 'jpg', 'jpeg', 'gif', 'ico', 'woff', 'woff2', 'ttf', 'svg', 'eot', 'otf', 'webp', 'avif', 'json', 'xml', 'mp4', 'ogg', 'webm', 'ttc', 'csv'];

	/**
	 * An external ID must be reachable at GET …/by-external/{external_id}: no ending of a static file
	 * (".png", ".JSON"…) — nginx would answer 404 itself and the request never reaches the API.
	 *
	 * @throws TrlException trl_validation_failed (reason static_extension)
	 */
	public static function assertExternalId(mixed $value, string $path = '/external_id'): void
	{
		if (is_string($value) && preg_match('/\.(' . implode('|', self::STATIC_EXTENSIONS) . ')$/iD', $value) === 1) {
			throw TrlException::of('trl_validation_failed', 'external_id cannot end with a static file extension (.' . implode(', .', self::STATIC_EXTENSIONS) . '): the web server answers such addresses itself, GET …/by-external/{external_id} would not reach the API. Use another ending, e.g. "logo-png".', $path, null, 'static_extension', self::STATIC_EXTENSIONS);
		}
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data column => value
	 * @return string|int the primary key (generated, given or AUTO_INCREMENT)
	 * @throws TrlException trl_conflict (duplicate key), trl_internal
	 */
	public function insert(array $data): string|int
	{
		global $wpdb;
		if (!array_key_exists($this->pk, $data) && !$this->autoIncrement) {
			if (static::ID_PREFIX === '') {
				throw new \InvalidArgumentException(static::class . "::insert(): the primary key {$this->pk} is required.");
			}
			$data[$this->pk] = Ids::new(static::ID_PREFIX);
		}
		$now = self::now();
		$user = get_current_user_id();
		foreach (['revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $user, 'updated_by' => $user] as $column => $value) {
			if (isset($this->kinds[$column]) && !array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}
		foreach ($this->defaults() as $column => $value) {
			if (!array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}
		if (isset($this->kinds['external_id'])) {
			self::assertExternalId($data['external_id'] ?? null);
		}
		$missing = array_diff($this->required, array_keys($data));
		if ($missing !== []) {
			throw new \InvalidArgumentException(static::class . '::insert(): required columns missing: ' . implode(', ', $missing) . '.');
		}

		[$columns, $placeholders, $values] = $this->encodeRow($data);
		$this->run(
			'INSERT INTO `' . $this->tableName() . '` (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', $placeholders) . ')',
			$values,
		);
		if ($this->autoIncrement && !array_key_exists($this->pk, $data)) {
			return (int) $wpdb->insert_id;
		}
		return $this->kinds[$this->pk] === 'int' ? (int) $data[$this->pk] : (string) $data[$this->pk];
	}

	/**
	 * Update a row in one statement. Tables with `revision`: revision = revision + 1; with
	 * $expectedRevision the row is changed only if its revision is still that one (optimistic lock).
	 *
	 * @param array<string, mixed> $data column => value; the primary key and revision are not changed here
	 * @return array the row after the update
	 * @throws TrlException trl_revision_conflict (extra: current_revision, expected_revision), trl_not_found,
	 *                      trl_conflict (duplicate key), trl_internal
	 */
	public function update(string|int $id, array $data, ?int $expectedRevision = null): array
	{
		if (array_key_exists($this->pk, $data)) {
			if ((string) $data[$this->pk] !== (string) $id) {
				throw new \InvalidArgumentException(static::class . "::update(): the primary key {$this->pk} cannot change.");
			}
			unset($data[$this->pk]);
		}
		$versioned = isset($this->kinds['revision']);
		if ($versioned && array_key_exists('revision', $data)) {
			throw new \InvalidArgumentException(static::class . '::update(): revision is managed by update() itself.');
		}
		if ($expectedRevision !== null && !$versioned) {
			throw new \LogicException(static::class . ': ' . static::TABLE . ' has no revision.');
		}
		if (isset($this->kinds['external_id'])) {
			self::assertExternalId($data['external_id'] ?? null);
		}
		foreach (['updated_at' => self::now(), 'updated_by' => get_current_user_id()] as $column => $value) {
			if (isset($this->kinds[$column]) && !array_key_exists($column, $data)) {
				$data[$column] = $value;
			}
		}

		[$columns, $placeholders, $values] = $this->encodeRow($data);
		$sets = [];
		foreach ($columns as $i => $column) {
			$sets[] = "`{$column}` = {$placeholders[$i]}";
		}
		if ($versioned) {
			$sets[] = '`revision` = `revision` + 1';
		}
		if ($sets === []) {
			return $this->get($id);
		}
		[$keyPlaceholder, $key] = $this->key($id) ?? throw TrlException::notFound(static::ENTITY, (string) $id);
		$sql = 'UPDATE `' . $this->tableName() . '` SET ' . implode(', ', $sets) . " WHERE `{$this->pk}` = {$keyPlaceholder}";
		$values[] = $key;
		if ($expectedRevision !== null) {
			$sql .= ' AND `revision` = %d';
			$values[] = $expectedRevision;
		}

		if ($this->run($sql, $values) === 0) {
			// Locking read: the latest committed row, also inside a REPEATABLE READ transaction.
			$current = $this->fetch($id, 'FOR SHARE') ?? throw TrlException::notFound(static::ENTITY, (string) $id);
			if ($expectedRevision !== null) {
				throw $this->revisionConflict($id, $expectedRevision, (int) $current['revision']);
			}
			return $current;   // no revision column and nothing changed
		}
		return $this->get($id);
	}

	/**
	 * Delete a row; with $expectedRevision — only if its revision is still that one.
	 *
	 * @return bool true — deleted, false — there was no such row
	 * @throws TrlException trl_revision_conflict, trl_internal
	 */
	public function delete(string|int $id, ?int $expectedRevision = null): bool
	{
		if ($expectedRevision !== null && !isset($this->kinds['revision'])) {
			throw new \LogicException(static::class . ': ' . static::TABLE . ' has no revision.');
		}
		$k = $this->key($id);
		if ($k === null) {
			return false;   // no row can have this key
		}
		[$keyPlaceholder, $key] = $k;
		$sql = 'DELETE FROM `' . $this->tableName() . "` WHERE `{$this->pk}` = {$keyPlaceholder}";
		$values = [$key];
		if ($expectedRevision !== null) {
			$sql .= ' AND `revision` = %d';
			$values[] = $expectedRevision;
		}
		if ($this->run($sql, $values) > 0) {
			return true;
		}
		if ($expectedRevision !== null) {
			$current = $this->fetch($id, 'FOR SHARE');
			if ($current !== null) {
				throw $this->revisionConflict($id, $expectedRevision, (int) $current['revision']);
			}
		}
		return false;
	}

	/**
	 * A page of rows and the total count.
	 *
	 * @param array<string, mixed> $filters `column` or `column OP` (OP: = != < <= > >=) => value;
	 *                                      null — IS NULL / IS NOT NULL; a list — IN / NOT IN. JSON columns cannot be filtered.
	 * @param string|null          $search  substring searched in the SEARCH columns (LIKE, OR)
	 * @param string|null          $orderBy a SORTABLE column or the primary key; ties are ordered by the primary key
	 * @param string|null          $order   asc | desc
	 * @param list<string>|null    $columns columns to select (the primary key is always added); null — all
	 * @return array{items: list<array>, total: int}
	 * @throws TrlException trl_validation_failed (unknown filter or sort column, bad order or value), trl_internal
	 */
	public function list(
		array $filters = [],
		?string $search = null,
		?string $orderBy = null,
		?string $order = null,
		int $limit = 20,
		int $offset = 0,
		?array $columns = null,
	): array {
		global $wpdb;
		if ($limit < 1 || $offset < 0) {
			throw new \InvalidArgumentException(static::class . "::list(): bad limit {$limit} or offset {$offset}.");
		}
		[$where, $values] = $this->where($filters, $search);

		$orderBy ??= $this->defaultOrderBy();
		if (!in_array($orderBy, $this->sortable(), true)) {
			throw TrlException::of('trl_validation_failed', "Cannot sort by {$orderBy}.", null, null, 'not_sortable', $this->sortable());
		}
		$direction = strtoupper($order ?? static::DEFAULT_ORDER);
		if ($direction !== 'ASC' && $direction !== 'DESC') {
			throw TrlException::of('trl_validation_failed', "Sort order must be asc or desc, got {$order}.", null, null, 'invalid_order', ['asc', 'desc']);
		}
		$orderSql = "`{$orderBy}` {$direction}" . ($orderBy !== $this->pk ? ", `{$this->pk}` {$direction}" : '');

		$select = '*';
		if ($columns !== null) {
			$unknown = array_diff($columns, $this->columns());
			if ($unknown !== []) {
				throw new \InvalidArgumentException(static::class . '::list(): unknown columns: ' . implode(', ', $unknown) . '.');
			}
			$select = '`' . implode('`, `', array_values(array_unique([$this->pk, ...$columns]))) . '`';
		}

		$table = $this->tableName();
		$countSql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where}";
		$total = (int) $wpdb->get_var($values === [] ? $countSql : $wpdb->prepare($countSql, ...$values));
		$this->failOnError();
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT {$select} FROM `{$table}` WHERE {$where} ORDER BY {$orderSql} LIMIT %d OFFSET %d",
			...[...$values, $limit, $offset],
		), ARRAY_A);
		$this->failOnError();

		return ['items' => array_map([$this, 'hydrate'], is_array($rows) ? array_values($rows) : []), 'total' => $total];
	}

	/**
	 * Lock the row until the transaction ends (SELECT … FOR UPDATE) and return it.
	 * Only inside Tx::run(): without a transaction the lock would be released at once.
	 *
	 * @throws TrlException trl_not_found, trl_internal
	 */
	public function lockForUpdate(string|int $id): array
	{
		if (!Tx::active()) {
			throw new \LogicException(static::class . '::lockForUpdate() must run inside Tx::run().');
		}
		return $this->fetch($id, 'FOR UPDATE') ?? throw TrlException::notFound(static::ENTITY, (string) $id);
	}

	/**
	 * Values for columns absent from insert() (after the automatic ones), e.g. ['state' => new \stdClass()].
	 *
	 * @return array<string, mixed>
	 */
	protected function defaults(): array
	{
		return [];
	}

	/** Database row → PHP values by column kind. */
	protected function hydrate(array $row): array
	{
		foreach ($row as $column => $value) {
			if ($value === null || !isset($this->kinds[$column])) {
				continue;
			}
			$row[$column] = match ($this->kinds[$column]) {
				'int' => (int) $value,
				'bool' => (bool) (int) $value,
				'json' => $this->decodeJson($column, (string) $value),
				default => (string) $value,
			};
		}
		return $row;
	}

	/** Current time for DATETIME columns, UTC. */
	protected static function now(): string
	{
		return gmdate('Y-m-d H:i:s');
	}

	/** @param string $lock '' | 'FOR SHARE' | 'FOR UPDATE' */
	private function fetch(string|int $id, string $lock = ''): ?array
	{
		global $wpdb;
		$k = $this->key($id);
		if ($k === null) {
			return null;   // no row can have this key
		}
		[$keyPlaceholder, $key] = $k;
		$sql = 'SELECT * FROM `' . $this->tableName() . "` WHERE `{$this->pk}` = {$keyPlaceholder} LIMIT 1" . ($lock !== '' ? " {$lock}" : '');
		$row = $wpdb->get_row($wpdb->prepare($sql, $key), ARRAY_A);
		$this->failOnError();
		return is_array($row) ? $this->hydrate($row) : null;
	}

	/**
	 * @return array{0: string, 1: string|int}|null placeholder and value of the primary key; null — no row
	 *                                               can have it (integer key: not an int or a canonical
	 *                                               decimal string in the range of the column)
	 */
	private function key(string|int $id): ?array
	{
		if ($this->kinds[$this->pk] !== 'int') {
			return ['%s', (string) $id];
		}
		$int = $this->toInt($this->pk, $id);
		return $int !== null ? ['%d', $int] : null;
	}

	/** Integer for an integer column: an int or a canonical decimal string within the column range; else null. */
	private function toInt(string $column, mixed $value): ?int
	{
		if (is_string($value)) {
			$parsed = filter_var($value, FILTER_VALIDATE_INT);   // false on overflow; trims and takes '+1' —
			$value = is_int($parsed) && (string) $parsed === $value ? $parsed : null;   // hence the round trip
		}
		if (!is_int($value)) {
			return null;
		}
		[$min, $max] = $this->intRange[$column];
		return $value >= $min && $value <= $max ? $value : null;
	}

	/** What a column accepts, for messages (no PHP class names: it may reach an API response). */
	private function expected(string $column): string
	{
		return match ($this->kinds[$column]) {
			'int' => sprintf('an integer from %d to %d', ...$this->intRange[$column]),
			'bool' => 'true or false (or 0, 1)',
			'datetime', 'datetime6' => "a date: 'Y-m-d H:i:s' (UTC) or ISO 8601 (2026-12-19T10:30:00Z), years 1000-9999",
			'json' => 'a value that can be encoded as JSON',
			default => 'a string',
		};
	}

	/** @return list<string> */
	private function sortable(): array
	{
		$columns = static::SORTABLE !== [] ? static::SORTABLE : array_values(array_intersect(['created_at', 'updated_at'], $this->columns()));
		return array_values(array_unique([...$columns, $this->pk]));
	}

	private function defaultOrderBy(): string
	{
		if (static::DEFAULT_ORDERBY !== '') {
			return static::DEFAULT_ORDERBY;
		}
		return isset($this->kinds['created_at']) ? 'created_at' : $this->pk;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{0: list<string>, 1: list<string>, 2: list<mixed>} columns, placeholders (NULL inline), values
	 */
	private function encodeRow(array $data): array
	{
		$unknown = array_filter(array_keys($data), fn (int|string $c): bool => !is_string($c) || !isset($this->kinds[$c]));
		if ($unknown !== []) {
			throw new \InvalidArgumentException(static::class . ': unknown columns of ' . static::TABLE . ': ' . implode(', ', $unknown) . '.');
		}
		$columns = $placeholders = $values = [];
		foreach ($data as $column => $value) {
			if (isset($this->generated[$column])) {
				throw new \InvalidArgumentException(static::class . ": {$column} is computed by the database and cannot be written.");
			}
			[$placeholder, $encoded] = $this->encode($column, $value);
			$columns[] = $column;
			$placeholders[] = $placeholder;
			array_push($values, ...$encoded);
		}
		return [$columns, $placeholders, $values];
	}

	/** @return array{0: string, 1: list<string|int>} placeholder and its value ([] for NULL) */
	private function encode(string $column, mixed $value): array
	{
		if ($value === null) {
			if (!isset($this->nullable[$column])) {
				throw new \InvalidArgumentException(static::class . ": {$column} cannot be NULL.");
			}
			return ['NULL', []];
		}
		$kind = $this->kinds[$column];
		switch ($kind) {
			case 'json':
				try {
					return ['%s', [Json::encode($value)]];
				} catch (\JsonException $e) {
					throw new \InvalidArgumentException(static::class . ": {$column} cannot be encoded as JSON: " . $e->getMessage(), 0, $e);
				}
			case 'int':
				$int = $this->toInt($column, $value);
				if ($int !== null) {
					return ['%d', [$int]];
				}
				break;
			case 'bool':
				if (is_bool($value) || $value === 0 || $value === 1 || $value === '0' || $value === '1') {
					return ['%d', [(int) (bool) $value]];
				}
				break;
			case 'datetime':
			case 'datetime6':
				$date = self::formatDate($value, $kind === 'datetime6');
				if ($date !== null) {
					return ['%s', [$date]];
				}
				break;
			default:
				if (is_string($value)) {
					return ['%s', [$value]];
				}
				if (is_int($value) || is_float($value) || $value instanceof \Stringable) {
					return ['%s', [(string) $value]];
				}
		}
		throw new \InvalidArgumentException(static::class . ": bad value for {$column}: expected " . $this->expected($column) . ', got ' . get_debug_type($value) . '.');
	}

	/** DATETIME value in UTC in the format of the column; null if $value is not a valid date in 1000–9999. */
	private static function formatDate(mixed $value, bool $micro): ?string
	{
		try {
			$date = match (true) {
				$value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value),
				is_int($value) => new \DateTimeImmutable('@' . $value),
				is_string($value) => self::parseDate($value),
				default => null,
			};
		} catch (\Exception) {
			return null;
		}
		if ($date === null) {
			return null;
		}
		$date = $date->setTimezone(new \DateTimeZone('UTC'));
		$year = (int) $date->format('Y');
		if ($year < 1000 || $year > 9999) {
			return null;   // outside the DATETIME range: strict sql_mode would fail the query
		}
		return $date->format($micro ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s');
	}

	/**
	 * Strict parse of 'Y-m-d H:i:s[.u]' (UTC) and ISO 8601 'Y-m-d\TH:i[:s[.frac]][Z|±hh[:]mm]' (no zone —
	 * UTC; the fraction is cut to microseconds). No rollover: 2026-02-30 or 25:00 is not a date.
	 */
	private static function parseDate(string $value): ?\DateTimeImmutable
	{
		if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/D', $value, $m) === 1) {
			[$base, $fraction, $zone] = ["{$m[1]} {$m[2]}", $m[3] ?? '', 'Z'];
		} elseif (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::(\d{2})(?:\.(\d+))?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value, $m) === 1) {
			$seconds = ($m[3] ?? '') !== '' ? $m[3] : '00';
			[$base, $fraction, $zone] = ["{$m[1]} {$m[2]}:{$seconds}", substr($m[4] ?? '', 0, 6), ($m[5] ?? '') !== '' ? $m[5] : 'Z'];
		} else {
			return null;
		}
		if ($zone === 'Z') {
			$tz = new \DateTimeZone('UTC');
		} else {
			$digits = str_replace(':', '', substr($zone, 1));
			[$hours, $minutes] = [(int) substr($digits, 0, 2), (int) substr($digits, 2, 2)];
			if ($hours > 23 || $minutes > 59) {
				return null;
			}
			$tz = new \DateTimeZone(sprintf('%s%02d:%02d', $zone[0], $hours, $minutes));
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $base, $tz);
		$errors = \DateTimeImmutable::getLastErrors();
		if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d H:i:s') !== $base) {
			return null;
		}
		if ($fraction === '') {
			return $date;
		}
		return $date->setTime((int) $date->format('G'), (int) $date->format('i'), (int) $date->format('s'), (int) str_pad($fraction, 6, '0'));
	}

	/**
	 * @param array<string, mixed> $filters
	 * @return array{0: string, 1: list<string|int>} WHERE condition and its values
	 */
	private function where(array $filters, ?string $search): array
	{
		global $wpdb;
		$filterable = array_keys(array_filter($this->kinds, static fn (string $k): bool => $k !== 'json'));
		$parts = $values = [];
		foreach ($filters as $key => $value) {
			if (!is_string($key) || preg_match('/^([a-z_][a-z0-9_]*)\s*(=|!=|<>|<=|>=|<|>)?$/D', trim($key), $m) !== 1 || !in_array($m[1], $filterable, true)) {
				throw TrlException::of('trl_validation_failed', "Unknown filter: {$key}.", null, null, 'unknown_filter', $filterable);
			}
			$column = $m[1];
			$op = ($m[2] ?? '') === '' ? '=' : ($m[2] === '<>' ? '!=' : $m[2]);
			if (!in_array($op, self::OPERATORS, true)) {
				throw TrlException::of('trl_validation_failed', "Unknown filter: {$key}.", null, null, 'unknown_filter', $filterable);
			}
			if ($value === null || is_array($value)) {
				if ($op !== '=' && $op !== '!=') {
					throw self::badFilter($key, "{$op} needs a single value, not null or a list.");
				}
				if ($value === null) {
					$parts[] = "`{$column}` IS " . ($op === '=' ? 'NULL' : 'NOT NULL');
					continue;
				}
				if ($value === []) {
					$parts[] = $op === '=' ? '0 = 1' : '1 = 1';
					continue;
				}
				$placeholders = [];
				foreach ($value as $item) {
					if ($item === null) {
						throw self::badFilter($key, 'a list cannot contain null.');
					}
					$placeholders[] = $this->filterValue($key, $column, $item, $values);
				}
				$parts[] = "`{$column}` " . ($op === '=' ? 'IN' : 'NOT IN') . ' (' . implode(', ', $placeholders) . ')';
				continue;
			}
			$parts[] = "`{$column}` {$op} " . $this->filterValue($key, $column, $value, $values);
		}

		if ($search !== null && $search !== '') {
			if (static::SEARCH === []) {
				throw TrlException::of('trl_validation_failed', static::ENTITY . ' list has no search.', null, null, 'not_searchable');
			}
			$like = '%' . $wpdb->esc_like($search) . '%';
			$parts[] = '(' . implode(' OR ', array_map(static fn (string $c): string => "`{$c}` LIKE %s", static::SEARCH)) . ')';
			array_push($values, ...array_fill(0, count(static::SEARCH), $like));
		}
		return [$parts === [] ? '1 = 1' : implode(' AND ', $parts), $values];
	}

	/**
	 * Placeholder of one filter value; its encoded value is appended to $values.
	 *
	 * @param list<mixed> $values
	 * @throws TrlException trl_validation_failed — by the column name and what it accepts (the message
	 *                      of encode() names PHP classes and must not reach the response)
	 */
	private function filterValue(string $key, string $column, mixed $value, array &$values): string
	{
		try {
			[$placeholder, $encoded] = $this->encode($column, $value);
		} catch (\InvalidArgumentException) {
			throw self::badFilter($key, "{$column} must be " . $this->expected($column) . '.');
		}
		array_push($values, ...$encoded);
		return $placeholder;
	}

	private static function badFilter(string $key, string $detail): TrlException
	{
		return TrlException::of('trl_validation_failed', "Bad value of filter {$key}: {$detail}", null, null, 'invalid_filter_value');
	}

	/**
	 * @param list<mixed> $values
	 * @return int affected rows
	 */
	private function run(string $sql, array $values): int
	{
		global $wpdb;
		$result = $wpdb->query($values === [] ? $sql : $wpdb->prepare($sql, ...$values));
		if ($result === false) {
			throw $this->dbError();
		}
		return (int) $result;
	}

	private function failOnError(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			throw $this->dbError();
		}
	}

	private function dbError(): TrlException
	{
		global $wpdb;
		$error = (string) $wpdb->last_error;
		if (preg_match("/^Duplicate entry '.*' for key '(?:[^']*\\.)?([^'.]+)'$/sD", $error, $m) === 1) {
			$columns = $this->uniqueKeys[$m[1]] ?? [];
			$column = $columns !== [] ? $columns[count($columns) - 1] : null;
			$message = static::ENTITY . ': duplicate value of ' . ($columns !== [] ? implode(', ', $columns) : $m[1]) . '.';
			return new TrlException('trl_conflict', $message, [Errors::item('trl_conflict', $message, $column !== null ? "/{$column}" : null, null, 'duplicate')]);
		}
		error_log('[ai-agent-wp-landing-builder] database error in ' . $this->tableName() . ': ' . $error);
		return new TrlException('trl_internal', 'Database error.');
	}

	private function revisionConflict(string|int $id, int $expected, int $current): TrlException
	{
		$message = sprintf('%s %s was changed by another request: expected revision %d, current %d.', static::ENTITY, $id, $expected, $current);
		return new TrlException(
			'trl_revision_conflict',
			$message,
			[Errors::item('trl_revision_conflict', $message, '/revision', (string) $id, 'stale_revision')],
			null,
			['current_revision' => $current, 'expected_revision' => $expected],
		);
	}

	private function decodeJson(string $column, string $value): mixed
	{
		if ($value === '') {
			return null;
		}
		try {
			return Json::decode($value);
		} catch (TrlException $e) {
			error_log('[ai-agent-wp-landing-builder] broken JSON in ' . $this->tableName() . ".{$column}: " . $e->getMessage());
			throw new TrlException('trl_internal', 'Stored data is damaged.');
		}
	}
}
