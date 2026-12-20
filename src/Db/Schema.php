<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db;

use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Tables of the module: definitions, CREATE TABLE statements for dbDelta(),
 * installation and the check of the live database against the definitions.
 *
 * Core tables (TABLES) are described here and always in their latest structure: Migration001
 * installs them; a later core migration changes the definitions here, calls install() again (dbDelta
 * adds what is missing) and moves data. A module may add its own tables: define() in register(),
 * install([...]) in its migration (Migrator::register()). All tables are `{$wpdb->prefix}trl_<name>`.
 *
 * dbDelta() format, followed strictly: one column or key per line; types in lower case (dbDelta
 * compares them with DESCRIBE as plain strings); `PRIMARY KEY  (…)` with two spaces; `KEY` and
 * `UNIQUE KEY` always with a name, never `INDEX`; no column named `key` (dbDelta takes such a line
 * for an index — hence trl_resources.res_key).
 *
 * Strict sql_mode (MySQL 8.4 default; WordPress relaxes it for its own connection, other clients may
 * not): a NOT NULL column has a DEFAULT, or it is required and every writer sets it. No zero dates:
 * DATETIME NOT NULL columns have no DEFAULT and the writer sets them (UTC, gmdate()). TEXT/LONGTEXT
 * cannot have a literal DEFAULT, so NOT NULL text columns are always written. Documents and snapshots
 * are LONGTEXT, never the JSON type: MySQL would reorder keys and checksums, ETags and diffs would drift.
 *
 * Identifiers, hashes and paths use the binary collation of the table charset (binary()): in the
 * default *_520_ci `ABC` = `abc` and `e` = `é`, which would break uniqueness and lookups. Other text —
 * the table default.
 */
final class Schema
{
	/** Prefix of the module's tables after $wpdb->prefix. */
	public const PREFIX = 'trl_';

	/** Short names of the core tables, in creation order. */
	public const TABLES = [
		'projects',
		'landings',
		'versions',
		'resources',
		'resource_revisions',
		'templates',
		'routes',
		'dependencies',
		'links',
		'preview_tokens',
		'idempotency',
		'jobs',
		'log',
		'render_cache',
		'media_projects',
	];

	/** Words dbDelta() reads as the start of an index line: never a column name. */
	public const DBDELTA_RESERVED = ['primary', 'index', 'fulltext', 'unique', 'key', 'spatial'];

	private const NAME_RE = '/^[a-z][a-z0-9_]{0,47}$/D';

	/** @var array<string, array{columns: array<string, string>, primary: list<string>, unique: array<string, list<string>>, keys: array<string, list<string>>}>|null */
	private ?array $core = null;

	/** @var array<string, array{columns: array<string, string>, primary: list<string>, unique: array<string, list<string>>, keys: array<string, list<string>>}> */
	private array $moduleTables = [];

	/**
	 * @param string|null $tablePrefix full prefix of the tables (default: $wpdb->prefix . 'trl_');
	 *                                 another one — for checks in a scratch set of tables
	 */
	public function __construct(private readonly ?string $tablePrefix = null)
	{
	}

	/** Full prefix of the module's tables, e.g. `wp_trl_`. */
	public function prefix(): string
	{
		global $wpdb;
		return $this->tablePrefix ?? $wpdb->prefix . self::PREFIX;
	}

	/**
	 * Column attribute of the binary collation of the table charset, for identifiers, hashes and paths:
	 * ` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` ('' if $wpdb has no charset). For module definitions:
	 * "varchar(40){$schema->binary()} NOT NULL".
	 */
	public function binary(): string
	{
		global $wpdb;
		$charset = is_string($wpdb->charset ?? null) ? $wpdb->charset : '';
		return $charset !== '' ? " CHARACTER SET {$charset} COLLATE {$charset}_bin" : '';
	}

	/** Full table name for a short one: table('landings') → `wp_trl_landings`. */
	public function table(string $name): string
	{
		$this->definition($name);
		return $this->prefix() . $name;
	}

	/** @return array<string, string> short name => full name: core tables, then module tables */
	public function tables(): array
	{
		$out = [];
		foreach (array_keys($this->definitions()) as $name) {
			$out[$name] = $this->prefix() . $name;
		}
		return $out;
	}

	/**
	 * Add a module table (in ModuleInterface::register()); it is created by the module's own migration
	 * with install([$name]).
	 *
	 * @param array{columns: array<string, string>, primary: list<string>, unique?: array<string, list<string>>, keys?: array<string, list<string>>} $definition
	 *        columns: name => SQL after the name in dbDelta form (lower-case type, e.g. 'bigint unsigned NOT NULL');
	 *        primary: columns of the primary key; unique/keys: key name => columns
	 */
	public function define(string $name, array $definition): void
	{
		if (preg_match(self::NAME_RE, $name) !== 1 || in_array($name, self::TABLES, true) || isset($this->moduleTables[$name])) {
			throw new \InvalidArgumentException("Table name is invalid or already defined: {$name}");
		}
		$list = static fn (mixed $columns): mixed => is_array($columns) ? array_values($columns) : $columns;
		$def = [
			'columns' => $definition['columns'] ?? [],
			'primary' => array_values($definition['primary'] ?? []),
			'unique' => array_map($list, $definition['unique'] ?? []),   // lists: verify() compares them strictly
			'keys' => array_map($list, $definition['keys'] ?? []),
		];
		if ($def['columns'] === [] || $def['primary'] === []) {
			throw new \InvalidArgumentException("Table {$name}: columns and primary key are required.");
		}
		foreach ($def['columns'] as $column => $sql) {
			if (!is_string($column) || preg_match(self::NAME_RE, $column) !== 1 || in_array($column, self::DBDELTA_RESERVED, true)) {
				throw new \InvalidArgumentException("Table {$name}: invalid column name {$column}.");
			}
			$type = preg_match('/^[^ ]+/', (string) $sql, $m) === 1 ? $m[0] : '';
			if ($type === '' || $type !== strtolower($type) || str_contains((string) $sql, "\n")) {
				throw new \InvalidArgumentException("Table {$name}.{$column}: the definition must start with a lower-case type and be one line.");
			}
		}
		foreach (['primary' => ['PRIMARY' => $def['primary']]] + ['unique' => $def['unique'], 'keys' => $def['keys']] as $group => $keys) {
			foreach ($keys as $key => $columns) {
				if (($group !== 'primary' && preg_match(self::NAME_RE, (string) $key) !== 1) || !is_array($columns) || $columns === []) {
					throw new \InvalidArgumentException("Table {$name}: invalid key {$key}.");
				}
				foreach ($columns as $column) {
					if (!isset($def['columns'][$column])) {
						throw new \InvalidArgumentException("Table {$name}: key {$key} uses unknown column {$column}.");
					}
				}
			}
		}
		$this->moduleTables[$name] = $def;
	}

	/**
	 * Definition of one table: columns (name => SQL definition after the name), primary key columns,
	 * unique keys and plain keys (name => columns).
	 *
	 * @return array{columns: array<string, string>, primary: list<string>, unique: array<string, list<string>>, keys: array<string, list<string>>}
	 */
	public function definition(string $name): array
	{
		$defs = $this->definitions();
		if (!isset($defs[$name])) {
			throw new \InvalidArgumentException("Unknown table: {$name}");
		}
		return $defs[$name];
	}

	/** @return array<string, array{columns: array<string, string>, primary: list<string>, unique: array<string, list<string>>, keys: array<string, list<string>>}> core, then module tables */
	public function definitions(): array
	{
		return ($this->core ??= $this->build()) + $this->moduleTables;
	}

	/** CREATE TABLE statement of one table, in dbDelta() format. */
	public function createStatement(string $name): string
	{
		global $wpdb;
		$def = $this->definition($name);
		$lines = [];
		foreach ($def['columns'] as $column => $sql) {
			$lines[] = "{$column} {$sql}";
		}
		$lines[] = 'PRIMARY KEY  (' . implode(',', $def['primary']) . ')';
		foreach ($def['unique'] as $key => $columns) {
			$lines[] = "UNIQUE KEY {$key} (" . implode(',', $columns) . ')';
		}
		foreach ($def['keys'] as $key => $columns) {
			$lines[] = "KEY {$key} (" . implode(',', $columns) . ')';
		}
		$options = trim('ENGINE=InnoDB ' . $wpdb->get_charset_collate());
		return 'CREATE TABLE ' . $this->table($name) . " (\n" . implode(",\n", $lines) . "\n) {$options}";
	}

	/**
	 * @param list<string>|null $names short names; null — the core tables
	 * @return array<string, string> full table name => CREATE TABLE statement
	 */
	public function createStatements(?array $names = null): array
	{
		$out = [];
		foreach ($names ?? self::TABLES as $name) {
			$out[$this->table($name)] = $this->createStatement($name);
		}
		return $out;
	}

	/**
	 * Create or update tables with dbDelta(), one table per call, then check the result against the
	 * definitions. $wpdb->last_error is cleared before every table and read after it: dbDelta() ends
	 * with the table's own CREATE/ALTER, so an error of one table is neither lost behind the next one
	 * nor taken from an earlier, unrelated query.
	 *
	 * @param list<string>|null $names short names; null — the core tables; [] — nothing to do
	 * @return array<string, string> what dbDelta() did (its messages; empty — nothing to change)
	 * @throws TrlException trl_internal: a database error or a table that does not match the definitions
	 */
	public function install(?array $names = null): array
	{
		global $wpdb;
		if ($names === []) {
			return [];
		}
		if (!function_exists('dbDelta')) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$done = $errors = [];
		foreach ($this->createStatements($names) as $table => $statement) {
			$wpdb->last_error = '';
			$result = dbDelta($statement);
			if ((string) $wpdb->last_error !== '') {
				$errors[] = "database error in {$table}: {$wpdb->last_error}";
			}
			if (is_array($result)) {
				$done += $result;
			}
		}
		$problems = [...$errors, ...$this->verify($names)];
		if ($problems !== []) {
			throw new TrlException('trl_internal', 'Database schema install failed: ' . implode('; ', $problems));
		}
		return $done;
	}

	/**
	 * Compare the live database with the definitions: tables, columns (type, NULL, binary collation of
	 * the columns declared with binary(), STORED/VIRTUAL GENERATED, auto_increment), keys (columns,
	 * order, uniqueness). Extra columns and keys are not reported (dbDelta never drops them).
	 *
	 * @param list<string>|null $names short names; null — the core tables
	 * @return list<string> problems; empty — the database matches
	 */
	public function verify(?array $names = null): array
	{
		global $wpdb;
		$problems = [];
		foreach ($names ?? self::TABLES as $name) {
			$def = $this->definition($name);
			$table = $this->table($name);
			if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
				$problems[] = "{$table}: table is missing";
				continue;
			}

			$actual = [];
			foreach ((array) $wpdb->get_results("SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A) as $row) {
				$actual[strtolower((string) $row['Field'])] = $row;
			}
			foreach ($def['columns'] as $column => $sql) {
				$row = $actual[$column] ?? null;
				if ($row === null) {
					$problems[] = "{$table}.{$column}: column is missing";
					continue;
				}
				$want = self::normalizeType(self::columnType($sql));
				$have = self::normalizeType((string) $row['Type']);
				if ($want !== $have) {
					$problems[] = "{$table}.{$column}: type is {$have}, expected {$want}";
				}
				$wantNull = self::isNullable($sql);
				$haveNull = strtoupper((string) $row['Null']) === 'YES';
				if ($wantNull !== $haveNull) {
					$problems[] = "{$table}.{$column}: " . ($haveNull ? 'NULL' : 'NOT NULL') . ', expected ' . ($wantNull ? 'NULL' : 'NOT NULL');
				}
				$wantCollation = self::binaryCollation($sql);
				$haveCollation = (string) ($row['Collation'] ?? '');
				if ($wantCollation !== null && strcasecmp($wantCollation, $haveCollation) !== 0) {
					$problems[] = "{$table}.{$column}: collation is " . ($haveCollation !== '' ? $haveCollation : 'none') . ", expected {$wantCollation}";
				}
				$extra = strtolower((string) ($row['Extra'] ?? ''));
				foreach (self::requiredExtra($sql) as $flag) {
					if (!str_contains($extra, strtolower($flag))) {
						$problems[] = "{$table}.{$column}: extra is '" . trim($extra) . "', expected {$flag}";
					}
				}
			}

			$indexes = [];
			foreach ((array) $wpdb->get_results("SHOW INDEX FROM `{$table}`", ARRAY_A) as $row) {
				$key = (string) $row['Key_name'];
				$indexes[$key]['unique'] = (string) $row['Non_unique'] === '0';
				$indexes[$key]['columns'][(int) $row['Seq_in_index']] = strtolower((string) $row['Column_name']);
			}
			$expected = ['PRIMARY' => [true, $def['primary']]];
			foreach ($def['unique'] as $key => $columns) {
				$expected[$key] = [true, $columns];
			}
			foreach ($def['keys'] as $key => $columns) {
				$expected[$key] = [false, $columns];
			}
			foreach ($expected as $key => [$unique, $columns]) {
				if (!isset($indexes[$key])) {
					$problems[] = "{$table}: key {$key} is missing";
					continue;
				}
				ksort($indexes[$key]['columns']);
				$have = array_values($indexes[$key]['columns']);
				if ($have !== $columns || $indexes[$key]['unique'] !== $unique) {
					$problems[] = "{$table}: key {$key} is " . ($indexes[$key]['unique'] ? 'UNIQUE ' : '') . '(' . implode(',', $have) . '), expected ' . ($unique ? 'UNIQUE ' : '') . '(' . implode(',', $columns) . ')';
				}
			}
		}
		return $problems;
	}

	/** Type part of a column definition, as dbDelta reads it: `int unsigned NOT NULL` → `int unsigned`. */
	public static function columnType(string $sql): string
	{
		preg_match('/^([^ ]+)( unsigned)?/i', $sql, $m);
		return strtolower($m[0] ?? '');
	}

	/** Column accepts NULL. */
	public static function isNullable(string $sql): bool
	{
		return stripos($sql, 'NOT NULL') === false;
	}

	/** Column is computed by MySQL (GENERATED ALWAYS AS): it is never written. */
	public static function isGenerated(string $sql): bool
	{
		return stripos($sql, ' GENERATED ALWAYS AS ') !== false;
	}

	/** Binary collation the definition asks for (`… COLLATE utf8mb4_bin …`, see binary()); null — none. */
	public static function binaryCollation(string $sql): ?string
	{
		return preg_match('/ COLLATE ([a-z0-9_]+_bin)\b/i', $sql, $m) === 1 ? strtolower($m[1]) : null;
	}

	/**
	 * What SHOW COLUMNS must show in Extra for the definition: STORED GENERATED / VIRTUAL GENERATED for
	 * a computed column, auto_increment.
	 *
	 * @return list<string>
	 */
	private static function requiredExtra(string $sql): array
	{
		$out = [];
		if (self::isGenerated($sql)) {
			$out[] = preg_match('/\)\s*STORED\b/i', $sql) === 1 ? 'STORED GENERATED' : 'VIRTUAL GENERATED';
		}
		if (stripos($sql, 'auto_increment') !== false) {
			$out[] = 'auto_increment';
		}
		return $out;
	}

	/** Type for comparison: lower case, without the display width of integers (MySQL 8 drops it). */
	private static function normalizeType(string $type): string
	{
		$type = strtolower(trim($type));
		return (string) preg_replace('/^(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', $type);
	}

	/**
	 * @return array<string, array{columns: array<string, string>, primary: list<string>, unique: array<string, list<string>>, keys: array<string, list<string>>}>
	 */
	private function build(): array
	{
		$bin = $this->binary();

		$id = "varchar(40){$bin} NOT NULL";                 // own ID: <prefix>_<ulid>, 30 chars
		$ref = "varchar(40){$bin} NOT NULL";                // reference to an own ID
		$refNull = "varchar(40){$bin} DEFAULT NULL";
		$anyId = "varchar(64){$bin} NOT NULL";              // own ID, attachment ID or node ID
		$external = "varchar(191){$bin} DEFAULT NULL";      // external ID of the agent; NULL — none (UNIQUE allows many NULLs)
		$hash = "char(64){$bin} NOT NULL";                  // SHA-256, hex
		$revision = 'int unsigned NOT NULL DEFAULT 1';
		$date = 'datetime NOT NULL';                        // UTC, set by the writer
		$dateNull = 'datetime DEFAULT NULL';
		$user = 'bigint unsigned NOT NULL DEFAULT 0';       // WordPress user ID, 0 — system
		$json = 'longtext NOT NULL';                        // JSON text, never the JSON type (key order is kept)
		$jsonNull = 'longtext DEFAULT NULL';
		$textNull = 'text DEFAULT NULL';
		$authors = ['created_at' => $date, 'updated_at' => $date, 'created_by' => $user, 'updated_by' => $user];

		return [
			'projects' => [
				'columns' => [
					'id' => $id,
					'external_id' => $external,
					'name' => "varchar(255) NOT NULL DEFAULT ''",
					'status' => "varchar(20) NOT NULL DEFAULT 'active'",
					'data' => $json,
					'revision' => $revision,
				] + $authors,
				'primary' => ['id'],
				'unique' => ['external_id' => ['external_id']],
				'keys' => ['status' => ['status'], 'updated_at' => ['updated_at']],
			],
			'landings' => [
				'columns' => [
					'id' => $id,
					'external_id' => $external,
					'project_id' => $ref,
					'post_id' => 'bigint unsigned DEFAULT NULL',
					'name' => "varchar(255) NOT NULL DEFAULT ''",
					'lang' => "varchar(20) NOT NULL DEFAULT ''",
					'region' => "varchar(10) NOT NULL DEFAULT ''",
					'status' => "varchar(20) NOT NULL DEFAULT 'draft'",   // draft | published | unpublished | archived
					'state' => $json,
					'revision' => $revision,
					'published_version_id' => $refNull,
					'live_route_id' => $refNull,      // route that serves the published version
					'working_route_id' => $refNull,   // path reserved by the working copy
					'created_at' => $date,
					'updated_at' => $date,
					'published_at' => $dateNull,
					'created_by' => $user,
					'updated_by' => $user,
				],
				'primary' => ['id'],
				'unique' => ['external_id' => ['external_id']],
				'keys' => [
					'project_status' => ['project_id', 'status'],
					'status_updated' => ['status', 'updated_at'],
					'updated_at' => ['updated_at'],
					'post_id' => ['post_id'],
				],
			],
			'versions' => [
				'columns' => [
					'id' => $id,
					'landing_id' => $ref,
					'number' => 'int unsigned NOT NULL',
					'snapshot' => $json,   // self-contained: document + payloads of pinned resource revisions + resolved_context
					'deps' => $json,
					'checksum' => "char(64){$bin} NOT NULL DEFAULT ''",
					'note' => $textNull,
					'created_at' => $date,
					'created_by' => $user,
				],
				'primary' => ['id'],
				'unique' => ['landing_number' => ['landing_id', 'number']],
				'keys' => ['created_at' => ['created_at']],
			],
			'resources' => [
				'columns' => [
					'id' => $id,
					'external_id' => $external,
					'project_id' => $ref,
					'type' => 'varchar(32) NOT NULL',   // variables, design, component, collection, entity, integration, action, font, link_rule
					'res_key' => "varchar(191){$bin} DEFAULT NULL",   // the resource "key" (a column cannot be named key: dbDelta)
					'payload' => $json,
					'revision' => $revision,
					'draft_payload' => $jsonNull,
					'draft_base_revision' => 'int unsigned DEFAULT NULL',
					'status' => "varchar(20) NOT NULL DEFAULT 'active'",
				] + $authors,
				'primary' => ['id'],
				'unique' => [
					'external_id' => ['external_id'],
					'project_type_key' => ['project_id', 'type', 'res_key'],
				],
				'keys' => ['status' => ['status'], 'updated_at' => ['updated_at']],
			],
			'resource_revisions' => [
				'columns' => [
					'resource_id' => $ref,
					'revision' => 'int unsigned NOT NULL',
					'payload' => $json,
					'note' => $textNull,
					'created_at' => $date,
					'created_by' => $user,
				],
				'primary' => ['resource_id', 'revision'],
				'unique' => [],
				'keys' => [],
			],
			'templates' => [
				'columns' => [
					'id' => $id,
					'external_id' => $external,
					'project_id' => $refNull,   // NULL — shared by all projects
					'name' => "varchar(255) NOT NULL DEFAULT ''",
					'parts' => 'text NOT NULL',
					'payload' => $json,
					'revision' => $revision,
				] + $authors,
				'primary' => ['id'],
				'unique' => ['external_id' => ['external_id']],
				'keys' => ['project_id' => ['project_id'], 'updated_at' => ['updated_at']],
			],
			'routes' => [
				'columns' => [
					'id' => $id,
					'path' => "varchar(2048){$bin} NOT NULL",   // normalized; too long for an index — path_hash is indexed
					'path_hash' => $hash,                         // SHA-256 of the fully decoded path in lower case
					// = path_hash for active routes, NULL otherwise: UNIQUE only among the active ones. Computed by MySQL, never written.
					'active_path_hash' => "char(64){$bin} GENERATED ALWAYS AS (if(active <> 0, path_hash, NULL)) STORED",
					'type' => 'varchar(16) NOT NULL',   // live | working | redirect | gone | notfound
					'landing_id' => $refNull,
					'target' => $textNull,
					'status_code' => 'smallint unsigned NOT NULL DEFAULT 200',
					'active' => 'tinyint(1) NOT NULL DEFAULT 1',
					'created_at' => $date,
					'updated_at' => $date,
				],
				'primary' => ['id'],
				'unique' => ['active_path_hash' => ['active_path_hash']],
				'keys' => [
					'path_hash' => ['path_hash'],
					'landing_id' => ['landing_id'],
					'type_active' => ['type', 'active'],
				],
			],
			'dependencies' => [
				'columns' => [
					'id' => 'bigint unsigned NOT NULL auto_increment',
					'from_type' => 'varchar(32) NOT NULL',   // landing | version | resource | template
					'from_id' => $anyId,
					'to_type' => 'varchar(32) NOT NULL',     // resource | media | font | landing | template
					'to_id' => $anyId,
					'to_revision' => 'int unsigned DEFAULT NULL',
					'context' => "varchar(512) NOT NULL DEFAULT ''",   // JSON Pointer in the document
				],
				'primary' => ['id'],
				'unique' => [],
				'keys' => ['from_ref' => ['from_type', 'from_id'], 'to_ref' => ['to_type', 'to_id']],
			],
			'links' => [
				'columns' => [
					'id' => 'bigint unsigned NOT NULL auto_increment',
					'from_landing' => $ref,
					'to_landing' => $ref,
					'node_id' => "varchar(80){$bin} NOT NULL DEFAULT ''",
					'anchor' => $textNull,
					'attrs' => $textNull,
					'kind' => "varchar(16) NOT NULL DEFAULT 'manual'",   // manual | auto | nav | breadcrumb | catalog
				],
				'primary' => ['id'],
				'unique' => [],
				'keys' => ['from_landing' => ['from_landing'], 'to_landing' => ['to_landing']],
			],
			'preview_tokens' => [
				'columns' => [
					'id' => $id,
					'token_hash' => $hash,
					'landing_id' => $ref,
					'version_id' => $refNull,   // NULL — the working copy
					'expires_at' => $date,
					'revoked_at' => $dateNull,
					'created_at' => $date,
					'created_by' => $user,
					'note' => $textNull,
				],
				'primary' => ['id'],
				'unique' => ['token_hash' => ['token_hash']],
				'keys' => ['landing_id' => ['landing_id'], 'expires_at' => ['expires_at']],
			],
			// Columns of Api\Idempotency: the key is claimed for a short lease (owner, lease_until), the response is stored after.
			'idempotency' => [
				'columns' => [
					'key_hash' => $hash,
					'route' => "varchar(255) NOT NULL DEFAULT ''",
					'method' => "varchar(10) NOT NULL DEFAULT ''",
					'request_hash' => "char(64){$bin} NOT NULL DEFAULT ''",
					'state' => "varchar(16) NOT NULL DEFAULT 'in_progress'",
					'status' => 'smallint unsigned NOT NULL DEFAULT 0',
					'response' => $json,
					'user_id' => $user,
					'owner' => "char(32){$bin} NOT NULL DEFAULT ''",   // token of the process that holds the key ('' — nobody)
					'lease_until' => $dateNull,                        // the holder's lease ends (UTC); NULL — not held
					'created_at' => $date,
					'expires_at' => $date,
				],
				'primary' => ['key_hash'],
				'unique' => [],
				'keys' => ['expires_at' => ['expires_at']],
			],
			// Columns of Api\Jobs: a worker holds the job until locked_until under its lock_token.
			'jobs' => [
				'columns' => [
					'id' => $id,
					'type' => "varchar(64) NOT NULL DEFAULT ''",
					'status' => "varchar(16) NOT NULL DEFAULT 'queued'",   // queued | running | done | failed | cancelled
					'params' => $json,
					'state' => $json,
					'progress_done' => 'int unsigned NOT NULL DEFAULT 0',
					'progress_total' => 'int unsigned NOT NULL DEFAULT 0',
					'result' => $jsonNull,
					'error' => $jsonNull,
					'locked_until' => $dateNull,
					'attempts' => 'smallint unsigned NOT NULL DEFAULT 0',   // portions started since the last saved one (crash guard)
					'lock_token' => "char(32){$bin} NOT NULL DEFAULT ''",   // token of the worker that holds locked_until ('' — none)
					'created_by' => $user,
					'created_at' => $date,
					'updated_at' => $date,
					'finished_at' => $dateNull,
				],
				'primary' => ['id'],
				'unique' => [],
				'keys' => ['status_created' => ['status', 'created_at'], 'created_at' => ['created_at']],
			],
			'log' => [
				'columns' => [
					'id' => $id,
					'at' => 'datetime(6) NOT NULL',
					'actor' => $user,
					'actor_login' => "varchar(60) NOT NULL DEFAULT ''",
					'actor_ext' => 'varchar(191) DEFAULT NULL',   // author on the agent side (header X-TRL-Actor)
					'action' => 'varchar(64) NOT NULL',
					'entity_type' => 'varchar(32) NOT NULL',
					'entity_id' => $anyId,
					'revision_before' => 'int unsigned DEFAULT NULL',
					'revision_after' => 'int unsigned DEFAULT NULL',
					'summary' => 'text NOT NULL',
					'note' => $textNull,
					'diff' => $jsonNull,
					'request_id' => "varchar(64){$bin} DEFAULT NULL",
				],
				'primary' => ['id'],
				'unique' => [],
				'keys' => [
					'entity' => ['entity_type', 'entity_id', 'at'],
					'at' => ['at'],
					'request_id' => ['request_id'],
				],
			],
			'render_cache' => [
				'columns' => [
					'version_id' => $ref,
					'variant' => "varchar(64){$bin} NOT NULL",   // fingerprint of the render variant (SHA-256, hex)
					'hash' => $hash,
					'html' => 'longtext NOT NULL',
					'css' => 'longtext NOT NULL',
					'created_at' => $date,
				],
				'primary' => ['version_id', 'variant'],
				'unique' => [],
				'keys' => [],
			],
			// An attachment of the media library can belong to several projects.
			'media_projects' => [
				'columns' => [
					'attachment_id' => 'bigint unsigned NOT NULL',
					'project_id' => $ref,
					'created_at' => $date,
				],
				'primary' => ['attachment_id', 'project_id'],
				'unique' => [],
				'keys' => ['project_id' => ['project_id']],
			],
		];
	}
}
