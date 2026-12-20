<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Hooks;

/**
 * Inheritable parameters: settings that go down the chain
 * "constructor → project → landing → section → component".
 *
 * A module declares a parameter once — key, JSON Schema, default value, description, levels where it may
 * be overridden. The constructor level is the core default with the same key (Defaults): declare() defines
 * it there if the module has not, so the value is documented and changeable with PATCH /defaults.
 * Overrides: project — `data.settings` of the project and `payload.settings` of the design resources the
 * landing uses; landing — `settings` of the document (or the section field `landing_path`, e.g.
 * "/indexing/index"); node — `settings` of a tree node (inherited by its descendants).
 *
 * How a module declares (in its ModuleInterface::register()):
 *   add_action(InheritableRegistry::ACTION, static function ($registry): void {
 *       $registry->declare('media.lazy', true, ['type' => 'boolean'], 'Lazy-load images below the fold.', 'media', ['project', 'landing', 'node']);
 *   });
 * The action fires in the Data module's boot(), before any request is served. A module that already depends
 * on the Data module may also call $container->get(InheritableRegistry::class)->declare(...) directly.
 *
 * Renderers read the final values from the computed state (ComputedState::$doc['settings'][key], and for
 * node-level keys — the node's `settings`), never from Defaults directly: a published version keeps the
 * values it was published with (snapshot `resolved_context.defaults`).
 */
final class InheritableRegistry
{
	/** WordPress action: (InheritableRegistry $registry) — declare parameters. */
	public const ACTION = Hooks::INHERITABLE_PARAMS;

	public const PROJECT = 'project';
	public const LANDING = 'landing';
	public const NODE = 'node';
	public const LEVELS = [self::PROJECT, self::LANDING, self::NODE];

	private const KEY_RE = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D';

	/** @var array<string, array{schema:array, levels:list<string>, module:string, description:string, landing_path:?string}> */
	private array $params = [];

	public function __construct(private readonly Defaults $defaults)
	{
	}

	/**
	 * @param list<string> $levels where the value may be overridden: project, landing, node
	 * @param string|null $landingPath JSON Pointer of a document field that holds the landing-level value
	 *        (besides `settings`), e.g. "/indexing/index"
	 */
	public function declare(string $key, mixed $default, array $schema, string $description, string $module, array $levels = self::LEVELS, ?string $landingPath = null): void
	{
		if (preg_match(self::KEY_RE, $key) !== 1) {
			throw new \InvalidArgumentException("Bad inheritable key: {$key} (expected <module>.<name>)");
		}
		$bad = array_diff($levels, self::LEVELS);
		if ($bad !== []) {
			throw new \InvalidArgumentException("Unknown inheritance levels for {$key}: " . implode(', ', $bad));
		}
		if ($landingPath !== null && ($landingPath === '' || $landingPath[0] !== '/')) {
			throw new \InvalidArgumentException("landing_path of {$key} must be a JSON Pointer.");
		}
		if (!$this->defaults->has($key)) {
			$this->defaults->define($key, $default, $schema, $description, $module);
		}
		$this->params[$key] = [
			'schema' => $schema,
			'levels' => array_values(array_intersect(self::LEVELS, $levels)),
			'module' => $module,
			'description' => $description,
			'landing_path' => $landingPath,
		];
	}

	public function has(string $key): bool
	{
		return isset($this->params[$key]);
	}

	/** @return array{schema:array, levels:list<string>, module:string, description:string, landing_path:?string}|null */
	public function get(string $key): ?array
	{
		return $this->params[$key] ?? null;
	}

	/** @return array<string, array{schema:array, levels:list<string>, module:string, description:string, landing_path:?string}> */
	public function all(): array
	{
		ksort($this->params);
		return $this->params;
	}

	/** @return list<string> keys that may be overridden at $level */
	public function keysFor(string $level): array
	{
		$out = [];
		foreach ($this->all() as $key => $p) {
			if (in_array($level, $p['levels'], true)) {
				$out[] = $key;
			}
		}
		return $out;
	}

	public function allows(string $key, string $level): bool
	{
		return isset($this->params[$key]) && in_array($level, $this->params[$key]['levels'], true);
	}

	/** Effective constructor-level value (built-in default or PATCH /defaults override). */
	public function constructorValue(string $key): mixed
	{
		return $this->defaults->has($key) ? $this->defaults->get($key) : null;
	}

	/** Built-in default from the code (ignores PATCH /defaults) — for snapshots made before a key existed. */
	public function builtInValue(string $key): mixed
	{
		if (!$this->defaults->has($key)) {
			return null;
		}
		$d = $this->defaults->describe();
		return $d['items'][$key]['default'] ?? null;
	}

	/** Description for the API (GET /settings/inheritable). */
	public function describe(): array
	{
		$out = [];
		foreach ($this->all() as $key => $p) {
			$out[] = [
				'key' => $key,
				'levels' => ['constructor', ...$p['levels']],
				'value' => $this->constructorValue($key),
				'schema' => $p['schema'],
				'module' => $p['module'],
				'description' => $p['description'],
				'landing_path' => $p['landing_path'],
			];
		}
		return $out;
	}
}
