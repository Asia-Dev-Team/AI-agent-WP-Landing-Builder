<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Inheritance of `settings` and `tokens` down the levels
 * constructor → project (project `data.settings`, `design` resources of `uses.resources` in their order)
 * → landing → nodes (down the tree).
 *
 * States of a key at a level: absent — inherited; a value — own (also "" or 0); {"$off": true} — explicitly
 * disabled (stays disabled below until a lower level sets its own value). Reset = remove the key.
 *
 * Computed document: `settings` — every declared key with its final value (null = disabled);
 * node `settings` — every node-level key with its final value at that node; `tokens` — the final landing
 * tokens (null = disabled); node `tokens` — only the node's own tokens (CSS custom properties cascade by
 * themselves; the full set at a node — effectiveTokens()). Sources: JSON Pointer => {level, id, state,
 * revision?} with state own | inherited | disabled.
 */
final class Inheritance
{
	/** @var list<array{level:string, id:?string, revision?:int, settings?:array, tokens?:array, variables?:array, path:string}> */
	public array $levels = [];

	/** @var array<string, array{value:mixed, off:bool, origin:array}> */
	public array $landingSettings = [];

	/** @var array<string, array<string, array{value:mixed, off:bool, origin:array}>> */
	public array $nodeSettings = [];

	/** @var array<string, array{value:mixed, off:bool, origin:array}> */
	public array $landingTokens = [];

	/** @var array<string, array<string, array{value:mixed, off:bool, origin:array}>> own tokens of nodes */
	public array $nodeTokens = [];

	public function __construct(private readonly InheritableRegistry $registry, private readonly SchemaRegistry $schemas)
	{
	}

	/**
	 * Token groups to flat names: {"color": {"primary": "#06f"}} → {"color-primary": "#06f"}, so every token
	 * inherits on its own. Leaves: scalars, {"$off": true}, {"$var": …}, {"$value", "$validity"}.
	 */
	public static function flattenTokens(array $tokens, string $prefix = ''): array
	{
		$out = [];
		foreach ($tokens as $k => $v) {
			$name = $prefix === '' ? (string) $k : $prefix . '-' . $k;
			if (is_array($v) && $v !== [] && !array_is_list($v) && !self::isOff($v) && !isset($v['$var']) && !array_key_exists('$validity', $v)) {
				$out += self::flattenTokens($v, $name);
			} else {
				$out[$name] = $v;
			}
		}
		return $out;
	}

	public static function isOff(mixed $v): bool
	{
		return is_array($v) && count($v) === 1 && ($v['$off'] ?? null) === true;
	}

	/** Levels above the nodes: constructor, project parts, landing. */
	public function levels(array $doc, Run $run): array
	{
		$levels = [];
		$constructorSettings = [];
		foreach (array_keys($this->registry->all()) as $key) {
			$constructorSettings[$key] = $run->input->setting($key);
		}
		$levels[] = ['level' => 'constructor', 'id' => null, 'settings' => $constructorSettings, 'tokens' => self::flattenTokens($run->input->constructorTokens()), 'variables' => $run->input->constructorVariables(), 'path' => '/defaults'];

		$project = $run->input->project();
		if ($project !== null) {
			$levels[] = ['level' => 'project', 'id' => $project['id'], 'settings' => $this->checkSettings($project['settings'], InheritableRegistry::PROJECT, $run, '/data/settings', $project['id']), 'path' => '/data'];
		}
		$uses = $doc['uses']['resources'] ?? [];
		foreach (is_array($uses) ? $uses : [] as $rid => $entry) {
			$rid = (string) $rid;
			$res = $run->input->resource($rid, $run->pins[$rid] ?? null);
			$at = '/uses/resources/' . JsonPointer::escape($rid);
			if ($res === null) {
				$pin = $run->pins[$rid] ?? null;
				$run->error('trl_data_resource_missing', "Resource {$rid}" . ($pin !== null ? " revision {$pin}" : '') . ' is not available.', $at, $rid);
				continue;
			}
			if ($project !== null && $res['project_id'] !== null && $res['project_id'] !== $project['id']) {
				$run->error('trl_data_foreign_resource', "Resource {$rid} belongs to another project.", $at, $rid);
				continue;
			}
			$payload = is_array($res['payload']) ? $res['payload'] : [];
			if ($res['type'] === 'design') {
				$levels[] = [
					'level' => 'project', 'id' => $rid, 'revision' => $res['revision'],
					'settings' => $this->checkSettings(is_array($payload['settings'] ?? null) ? $payload['settings'] : [], InheritableRegistry::PROJECT, $run, '/payload/settings', $rid),
					'tokens' => self::flattenTokens(is_array($payload['tokens'] ?? null) ? $payload['tokens'] : []),
					'path' => '/payload',
				];
			} elseif ($res['type'] === 'variables') {
				$levels[] = ['level' => 'project', 'id' => $rid, 'revision' => $res['revision'], 'variables' => is_array($payload['variables'] ?? null) ? $payload['variables'] : [], 'path' => '/payload'];
			}
		}

		$landingSettings = is_array($doc['settings'] ?? null) ? $doc['settings'] : [];
		foreach ($this->registry->all() as $key => $p) {
			if ($p['landing_path'] !== null && in_array(InheritableRegistry::LANDING, $p['levels'], true) && JsonPointer::has($doc, $p['landing_path'])) {
				$v = JsonPointer::get($doc, $p['landing_path']);
				if ($v !== null) {
					if (array_key_exists($key, $landingSettings) && !\AsiaDevTeam\LandingBuilder\Core\Json::equals($landingSettings[$key], $v)) {
						$run->warning('trl_data_setting_twice', "Setting {$key} is set both in /settings and in {$p['landing_path']}; {$p['landing_path']} is used.", '/settings/' . JsonPointer::escape($key));
					}
					$landingSettings[$key] = $v;
				}
			}
		}
		$levels[] = [
			'level' => 'landing', 'id' => $run->landingId,
			'settings' => $this->checkSettings($landingSettings, InheritableRegistry::LANDING, $run, '/settings', null),
			'tokens' => self::flattenTokens(is_array($doc['tokens'] ?? null) ? $doc['tokens'] : []),
			'variables' => is_array($doc['variables'] ?? null) ? $doc['variables'] : [],
			'path' => '',
		];
		return $this->levels = $levels;
	}

	/** Apply settings and tokens inheritance to the document. */
	public function apply(array $doc, Tree $tree, Run $run): array
	{
		// landing level
		$this->landingSettings = [];
		$this->landingTokens = [];
		foreach ($this->levels as $L) {
			$origin = self::origin($L);
			foreach ($L['settings'] ?? [] as $k => $v) {
				$this->landingSettings[(string) $k] = ['value' => self::isOff($v) ? null : $v, 'off' => self::isOff($v), 'origin' => $origin];
			}
			foreach ($L['tokens'] ?? [] as $k => $v) {
				$this->landingTokens[(string) $k] = ['value' => self::isOff($v) ? null : $v, 'off' => self::isOff($v), 'origin' => $origin];
			}
		}
		ksort($this->landingSettings);
		$settingsOut = [];
		foreach ($this->landingSettings as $k => $e) {
			$settingsOut[$k] = $e['value'];
			$run->sources['/settings/' . JsonPointer::escape($k)] = self::source($e, 'landing', $run->landingId);
		}
		$tokensOut = [];
		foreach ($this->landingTokens as $k => $e) {
			$tokensOut[$k] = $e['value'];
			$run->sources['/tokens/' . JsonPointer::escape($k)] = self::source($e, 'landing', $run->landingId);
		}
		$doc['settings'] = $settingsOut;
		$doc['tokens'] = $tokensOut;

		// nodes
		$nodeKeys = array_flip($this->registry->keysFor(InheritableRegistry::NODE));
		$base = array_intersect_key($this->landingSettings, $nodeKeys);
		$this->nodeSettings = [];
		$this->nodeTokens = [];
		foreach ($tree->order as $id) {
			if (!is_array($doc['tree']['nodes'][$id] ?? null)) {
				continue;
			}
			$node = $doc['tree']['nodes'][$id];
			$p = $tree->parent[$id] ?? null;
			$eff = $p !== null && isset($this->nodeSettings[$p]) ? $this->nodeSettings[$p] : $base;
			$origin = ['level' => 'node', 'id' => $id];
			$prefix = '/tree/nodes/' . JsonPointer::escape($id);
			$own = $this->checkSettings(is_array($node['settings'] ?? null) ? $node['settings'] : [], InheritableRegistry::NODE, $run, $prefix . '/settings', null);
			foreach ($own as $k => $v) {
				$eff[(string) $k] = ['value' => self::isOff($v) ? null : $v, 'off' => self::isOff($v), 'origin' => $origin];
			}
			ksort($eff);
			$this->nodeSettings[$id] = $eff;
			$out = [];
			foreach ($eff as $k => $e) {
				$out[$k] = $e['value'];
				$run->sources[$prefix . '/settings/' . JsonPointer::escape($k)] = self::source($e, 'node', $id);
			}
			$node['settings'] = $out;

			$ownTokens = [];
			$tokOut = [];
			foreach (self::flattenTokens(is_array($node['tokens'] ?? null) ? $node['tokens'] : []) as $k => $v) {
				$e = ['value' => self::isOff($v) ? null : $v, 'off' => self::isOff($v), 'origin' => $origin];
				$ownTokens[(string) $k] = $e;
				$tokOut[(string) $k] = $e['value'];
				$run->sources[$prefix . '/tokens/' . JsonPointer::escape((string) $k)] = self::source($e, 'node', $id);
			}
			$this->nodeTokens[$id] = $ownTokens;
			$node['tokens'] = $tokOut;
			$doc['tree']['nodes'][$id] = $node;
		}
		return $doc;
	}

	/**
	 * Full token set at a node (landing tokens + own tokens of the ancestors and the node), for explain.
	 *
	 * @return array<string, array{value:mixed, source:array}>
	 */
	public function effectiveTokens(string $nodeId, Tree $tree): array
	{
		$eff = $this->landingTokens;
		foreach ([...array_reverse($tree->ancestors($nodeId)), $nodeId] as $id) {
			foreach ($this->nodeTokens[$id] ?? [] as $k => $e) {
				$eff[$k] = $e;
			}
		}
		ksort($eff);
		$out = [];
		foreach ($eff as $k => $e) {
			$out[$k] = ['value' => $e['value'], 'source' => self::source($e, 'node', $nodeId)];
		}
		return $out;
	}

	/** @return array{level:string, id:?string, state:string, revision?:int} */
	public static function source(array $entry, string $atLevel, ?string $atId): array
	{
		$o = $entry['origin'];
		$state = $entry['off'] ? 'disabled' : (($o['level'] === $atLevel && $o['id'] === $atId) ? 'own' : 'inherited');
		$s = ['level' => $o['level'], 'id' => $o['id'], 'state' => $state];
		if (isset($o['revision'])) {
			$s['revision'] = $o['revision'];
		}
		return $s;
	}

	/** @return array{level:string, id:?string, revision?:int} */
	public static function origin(array $level): array
	{
		$o = ['level' => $level['level'], 'id' => $level['id']];
		if (isset($level['revision'])) {
			$o['revision'] = $level['revision'];
		}
		return $o;
	}

	/** Known keys allowed at the level with a valid value (or $off); others — warnings, dropped. */
	private function checkSettings(array $settings, string $level, Run $run, string $base, ?string $entityId): array
	{
		$out = [];
		foreach ($settings as $key => $value) {
			$key = (string) $key;
			$at = $base . '/' . JsonPointer::escape($key);
			$p = $this->registry->get($key);
			if ($p === null) {
				$run->warning('trl_data_unknown_setting', "Unknown setting {$key} is ignored (GET /settings/inheritable lists the settings).", $at, $entityId);
				continue;
			}
			if (!in_array($level, $p['levels'], true)) {
				$run->warning('trl_data_setting_level', "Setting {$key} cannot be overridden at the {$level} level (allowed: " . implode(', ', $p['levels']) . ').', $at, $entityId);
				continue;
			}
			if ($value === null) {
				continue;
			}
			if (!self::isOff($value) && !Template::containsReference($value)) {
				$errors = $this->schemas->check($value, $p['schema'], 3);
				if ($errors !== []) {
					$run->warning('trl_data_setting_invalid', "Setting {$key} is ignored at this level: " . $errors[0]['message'], $at . $errors[0]['path'], $entityId);
					continue;
				}
			}
			$out[$key] = $value;
		}
		return $out;
	}
}
