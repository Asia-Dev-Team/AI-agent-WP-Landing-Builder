<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Constructor-level defaults — the top of the inheritance chain
 * "constructor → project → landing → section → component".
 *
 * Every default is documented (description + JSON Schema), readable and overridable through
 * GET/PATCH /defaults, except "locked" ones (security and integrity limits). Overrides live in
 * the option trl_defaults; the option trl_defaults_revision guards concurrent PATCHes (read past the
 * object cache and compared under a MySQL named lock, together with the write). apply() never runs
 * inside a database transaction (options are cached in Redis, a rollback would not reach it).
 *
 * Per-environment built-in values: the constant TRL_DEFAULTS in wp-config.php (an array key => value)
 * replaces the plugin's built-in value of a key — also of a locked one, e.g. cache.purge_base that differs
 * between sites. A value that does not match the key's schema is ignored (logged).
 */
final class Defaults
{
	public const OPTION = 'trl_defaults';
	public const REVISION_OPTION = 'trl_defaults_revision';

	/** @var array<string, array{value:mixed, schema:array, description:string, module:string, locked:bool}> */
	private array $defs = [];

	/** @var array<string, mixed>|null */
	private ?array $overrides = null;

	/** @var array<string, array{0: bool, 1: mixed}> key => [from wp-config, value], checked once per request */
	private array $builtin = [];

	/** @var array{revision_before:int, old:array<string,mixed>}|null what the last apply() found under the lock */
	private ?array $lastApplied = null;

	public function __construct(private readonly SchemaRegistry $schemas)
	{
	}

	/** Declare a default. Keys are dotted: "<module>.<name>", e.g. "routing.trailing_slash". */
	public function define(string $key, mixed $value, array $schema, string $description, string $module, bool $locked = false): void
	{
		if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D', $key)) {
			throw new \InvalidArgumentException("Bad default key: {$key}");
		}
		if (isset($this->defs[$key]) && $this->defs[$key]['module'] !== $module) {
			throw new \LogicException("Default {$key} already belongs to module " . $this->defs[$key]['module']);
		}
		$this->defs[$key] = ['value' => $value, 'schema' => $schema, 'description' => $description, 'module' => $module, 'locked' => $locked];
		unset($this->builtin[$key]);
	}

	public function has(string $key): bool
	{
		return isset($this->defs[$key]);
	}

	public function get(string $key): mixed
	{
		if (!isset($this->defs[$key])) {
			throw new \LogicException("Unknown default: {$key}");
		}
		$o = $this->overrides();
		return (!$this->defs[$key]['locked'] && array_key_exists($key, $o)) ? $o[$key] : $this->builtin($key)[1];
	}

	/** @return array{0: bool, 1: mixed} [comes from TRL_DEFAULTS in wp-config, built-in value] */
	private function builtin(string $key): array
	{
		if (!isset($this->builtin[$key])) {
			$this->builtin[$key] = [false, $this->defs[$key]['value']];
			$env = defined('TRL_DEFAULTS') ? constant('TRL_DEFAULTS') : null;
			if ($env !== null && !is_array($env)) {
				error_log('[ai-agent-wp-landing-builder] TRL_DEFAULTS in wp-config must be an array key => value; ignored');
			}
			if (is_array($env) && array_key_exists($key, $env)) {
				if ($this->schemas->check($env[$key], $this->defs[$key]['schema']) === []) {
					$this->builtin[$key] = [true, $env[$key]];
				} else {
					error_log("[ai-agent-wp-landing-builder] TRL_DEFAULTS['{$key}'] does not match its schema; the plugin's value is used");
				}
			}
		}
		return $this->builtin[$key];
	}

	/** Effective values of all defaults: key => value. */
	public function values(): array
	{
		$out = [];
		foreach (array_keys($this->defs) as $key) {
			$out[$key] = $this->get($key);
		}
		ksort($out);
		return $out;
	}

	/** Full description for the API. */
	public function describe(): array
	{
		$o = $this->overrides();
		$items = [];
		foreach ($this->defs as $key => $d) {
			[$fromConfig, $builtin] = $this->builtin($key);
			$items[$key] = [
				'value' => $this->get($key),
				'default' => $builtin,
				'default_source' => $fromConfig ? 'wp-config' : 'plugin',
				'overridden' => !$d['locked'] && array_key_exists($key, $o),
				'locked' => $d['locked'],
				'module' => $d['module'],
				'description' => $d['description'],
				'schema' => $d['schema'],
			];
		}
		ksort($items);
		return ['revision' => $this->revision(), 'items' => $items];
	}

	public function revision(): int
	{
		return (int) get_option(self::REVISION_OPTION, 0);
	}

	/**
	 * Apply overrides: key => value, or key => null to reset to the built-in default.
	 * Validates every value against its schema; unknown or locked keys are errors. All or nothing.
	 * $expectedRevision (If-Match) is compared with the stored revision under a lock, right before the
	 * write: of two concurrent PATCHes with the same revision only one passes (trl_revision_conflict).
	 *
	 * $journal(int $revisionBefore, array $oldValues, array $result) runs under the same lock right after the
	 * write (the change journal): if it fails, the options are put back and the change does not happen.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function apply(array $changes, bool $dryRun = false, ?int $expectedRevision = null, ?callable $journal = null): array
	{
		if (Tx::active()) {
			// options live in the object cache: a rolled-back transaction would leave Redis with values MySQL never kept
			throw new \LogicException('Defaults::apply() writes WordPress options and must not run inside a database transaction.');
		}
		$this->lastApplied = null;
		$errors = [];
		$o = $this->overrides();
		foreach ($changes as $key => $value) {
			$path = '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
			if (!isset($this->defs[$key])) {
				$errors[] = Errors::item('trl_validation_failed', 'Unknown default.', $path, null, 'unknown_key', array_keys($this->defs));
				continue;
			}
			if ($this->defs[$key]['locked']) {
				$errors[] = Errors::item('trl_locked_default', null, $path);
				continue;
			}
			if ($value === null) {
				unset($o[$key]);
				continue;
			}
			foreach ($this->schemas->check($value, $this->defs[$key]['schema']) as $e) {
				$errors[] = Errors::item('trl_validation_failed', $e['message'], $path . ($e['path'] === '' ? '' : $e['path']), null, $e['keyword'], $e['allowed']);
			}
			$o[$key] = $value;
		}
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		if ($changes === []) {
			return $this->describe();
		}
		if ($dryRun) {
			// the answer a real PATCH would give: the revision is checked, the result carries the next revision
			$current = (int) $this->freshOption(self::REVISION_OPTION, 0);
			$this->assertRevision($expectedRevision, $current);
			$stored = $this->freshOption(self::OPTION, []);
			$saved = $this->overrides;
			$this->overrides = self::merged(is_array($stored) ? $stored : [], $changes);
			try {
				return ['revision' => $current + 1] + $this->describe();
			} finally {
				$this->overrides = $saved;
			}
		}
		$lock = $this->lock();
		try {
			// fresh values from the database, not this request's caches: another request may have written meanwhile
			$current = (int) $this->freshOption(self::REVISION_OPTION, 0);
			$this->assertRevision($expectedRevision, $current);
			$stored = $this->freshOption(self::OPTION, []);
			$before = is_array($stored) ? $stored : [];
			$this->overrides = $before;
			$old = [];
			foreach (array_keys($changes) as $key) {
				$old[$key] = $this->get($key);
			}
			$o = self::merged($before, $changes);
			update_option(self::OPTION, $o, false);
			$written = $this->freshOption(self::OPTION, []);
			if ($written !== $o || !update_option(self::REVISION_OPTION, $current + 1, false)) {
				// keep overrides and revision together: put the old overrides back
				update_option(self::OPTION, $before, false);
				$this->overrides = $before;
				throw new TrlException('trl_internal', 'Could not store the defaults.');
			}
			$this->overrides = $o;
			$this->lastApplied = ['revision_before' => $current, 'old' => $old];
			// the answer is built under the lock: a concurrent PATCH cannot slip in between
			$result = ['revision' => $current + 1] + $this->describe();
			if ($journal !== null) {
				try {
					$journal($current, $old, $result);
				} catch (\Throwable $e) {
					// no journal entry — no change
					update_option(self::OPTION, $before, false);
					update_option(self::REVISION_OPTION, $current, false);
					$this->overrides = $before;
					$this->lastApplied = null;
					throw $e;
				}
			}
			return $result;
		} finally {
			$this->unlock($lock);
		}
	}

	/** What the last successful apply() found under the lock: the revision before it and the old effective values of the changed keys. */
	public function lastApplied(): ?array
	{
		return $this->lastApplied;
	}

	/** @param array<string, mixed> $changes key => value; null removes the override */
	private static function merged(array $overrides, array $changes): array
	{
		foreach ($changes as $key => $value) {
			if ($value === null) {
				unset($overrides[$key]);
			} else {
				$overrides[$key] = $value;
			}
		}
		ksort($overrides);
		return $overrides;
	}

	private function assertRevision(?int $expected, int $current): void
	{
		if ($expected !== null && $current !== $expected) {
			throw new TrlException('trl_revision_conflict', '', [
				Errors::item('trl_revision_conflict', null, null, 'defaults', 'stale_revision', [$current]),
			], null, ['current_revision' => $current]);
		}
	}

	/** An option read past the object cache (including the "notoptions" list): the value in the database now. */
	private function freshOption(string $name, mixed $default): mixed
	{
		wp_cache_delete($name, 'options');
		$not = wp_cache_get('notoptions', 'options');
		if (is_array($not) && isset($not[$name])) {
			unset($not[$name]);
			wp_cache_set('notoptions', $not, 'options');
		}
		return get_option($name, $default);
	}

	/** MySQL named lock around read-check-write; null — no lock available (no database in unit tests, lock error). */
	private function lock(): ?string
	{
		global $wpdb;
		if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
			return null;
		}
		$name = 'trl_defaults_' . substr(md5((string) ($wpdb->dbname ?? '') . '|' . (string) ($wpdb->prefix ?? '')), 0, 16);
		$got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 5));
		if ((string) $got !== '1') {
			// 0 — another PATCH holds it; NULL — a lock error: never write without the lock
			throw new TrlException('trl_busy', 'Defaults are being changed by another request. Retry.');
		}
		return $name;
	}

	private function unlock(?string $name): void
	{
		global $wpdb;
		if ($name !== null) {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
		}
	}

	/** @return array<string, mixed> */
	private function overrides(): array
	{
		if ($this->overrides === null) {
			$v = get_option(self::OPTION, []);
			$this->overrides = is_array($v) ? $v : [];
		}
		return $this->overrides;
	}
}
