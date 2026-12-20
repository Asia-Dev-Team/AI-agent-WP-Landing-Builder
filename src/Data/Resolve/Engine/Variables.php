<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Validity;

/**
 * Typed variables and their substitution.
 *
 * Definition: { type, value?, validity?, description? } or {"$off": true}. Types: string, number, boolean,
 * datetime, url, image (media reference {attachment: <id>, …}), array, object, ref ({kind: resource|landing|node,
 * id}). Scopes: constructor (`data.variables`) → project (`variables` resources of `uses.resources`, later
 * ones win) → landing (`variables`) → nodes (`variables` of a node, visible in its subtree). Lookup goes from
 * the place of use up. A value may itself use variables: they are looked up from the scope where the
 * variable is defined. Cycles (depth-first, limit 32) and missing values are errors with paths.
 *
 * Substitution: "{{var.a.b}}" inside strings (text form; an image gives its URL), {"$var": "a.b"} (+ "$default")
 * replaces the whole value keeping its type, {"$value": X, "$validity": {…}} — a value with its own validity
 * window; system values {{page.url|path|lang|region|locale|title|id}}, {{project.name|id}}.
 * Outside its window a value follows on_expire: keep (stays, warning), fallback (reserve value), hide: the
 * string or key is removed, and the tree node that holds it is hidden.
 */
final class Variables
{
	public const TYPES = ['string', 'number', 'boolean', 'datetime', 'url', 'image', 'array', 'object', 'ref'];
	public const REF_KINDS = ['resource', 'landing', 'node', 'version', 'template'];
	public const RESERVED = ['var', 'page', 'project', 'param'];

	/** @var array<string, array<string, array{def:mixed, origin:array, path:string, entity:?string}>> scope => name => definition */
	private array $defs = [];

	/** @var array<string, mixed> "scope|name" => value or Marker */
	private array $memo = [];

	/** @var array<string, array> "scope|name" => validity status of the evaluation */
	private array $status = [];

	/** @var array<string, true> "scope|name" used by the page */
	private array $used = [];

	/** @var array<string, mixed> page.* and project.* (page.title is computed lazily) */
	private array $system = [];

	private ?PathMatcher $skip = null;

	/** @var (callable(array): ?array)|null attachment data by a media reference */
	private $media;

	/** @var (callable(string, mixed, mixed): list<array>)|null check of a substituted value at a path */
	private $check;

	private ?string $titleTemplate = null;

	private Tree $tree;

	public function __construct(private readonly Run $run, ?callable $media = null, ?callable $check = null)
	{
		$this->media = $media;
		$this->check = $check;
		$this->tree = new Tree();
	}

	// ---------------------------------------------------------------- set-up

	/** @param list<array> $levels Inheritance::$levels */
	public function define(array $levels, array $nodes, Tree $tree): void
	{
		$this->tree = $tree;
		foreach ($levels as $L) {
			$scope = match ($L['level']) {
				'constructor' => 'constructor',
				'project' => 'project',
				default => 'landing',
			};
			foreach ($L['variables'] ?? [] as $name => $def) {
				$name = (string) $name;
				$base = $L['level'] === 'constructor' ? '/data.variables' : ($L['level'] === 'project' ? '/payload/variables' : '/variables');
				$this->defs[$scope][$name] = [
					'def' => $def,
					'origin' => Inheritance::origin($L),
					'path' => $base . '/' . JsonPointer::escape($name),
					'entity' => $L['level'] === 'landing' ? $this->run->landingId : ($L['id'] ?? 'defaults'),
				];
			}
		}
		foreach ($tree->order as $id) {
			$vars = $nodes[$id]['variables'] ?? null;
			if (!is_array($vars) || $vars === []) {
				continue;
			}
			foreach ($vars as $name => $def) {
				$name = (string) $name;
				$this->defs['n:' . $id][$name] = [
					'def' => $def,
					'origin' => ['level' => 'node', 'id' => $id],
					'path' => '/tree/nodes/' . JsonPointer::escape($id) . '/variables/' . JsonPointer::escape($name),
					'entity' => $this->run->landingId,
				];
			}
		}
	}

	/** @param array<string, mixed> $system page.* / project.* values; $titleTemplate — seo.title (or meta.name) for page.title */
	public function system(array $system, ?string $titleTemplate): void
	{
		$this->system = $system;
		$this->titleTemplate = $titleTemplate;
	}

	/** @param list<string> $patterns JSON Pointer patterns where nothing is substituted */
	public function skip(array $patterns): void
	{
		$this->skip = new PathMatcher($patterns);
	}

	// ---------------------------------------------------------------- document

	/** Substitute everything in the document (sections at landing scope, nodes at their own scope). */
	public function substituteDocument(array $doc): array
	{
		$skip = $this->skip ?? new PathMatcher([]);
		$state = $skip->start();
		foreach ($doc as $section => $value) {
			$section = (string) $section;
			[$hit, $sub] = $skip->step($state, $section);
			if ($hit || $section === 'tree' || $section === 'format_version') {
				continue;
			}
			$r = $this->walk($value, '/' . JsonPointer::escape($section), 'landing', [], null, $sub, true);
			if ($r instanceof Marker) {
				unset($doc[$section]);
			} else {
				$doc[$section] = $r;
			}
		}
		[$treeHit, $treeState] = $skip->step($state, 'tree');
		if (!$treeHit && is_array($doc['tree']['nodes'] ?? null)) {
			[, $nodesState] = $skip->step($treeState, 'nodes');
			foreach ($doc['tree']['nodes'] as $id => $node) {
				$id = (string) $id;
				if (!is_array($node)) {
					continue;
				}
				[$nodeHit, $nodeState] = $skip->step($nodesState, $id);
				if ($nodeHit) {
					continue;
				}
				$scope = 'n:' . $id;
				$prefix = '/tree/nodes/' . JsonPointer::escape($id);
				foreach ($node as $k => $v) {
					$k = (string) $k;
					if (in_array($k, ['id', 'parent', 'children', 'type', 'library', 'variables', '$origin'], true)) {
						continue;
					}
					[$hit, $sub] = $skip->step($nodeState, $k);
					if ($hit) {
						continue;
					}
					$r = $this->walk($v, $prefix . '/' . JsonPointer::escape($k), $scope, [], $id, $sub, true);
					if ($r instanceof Marker) {
						unset($node[$k]);
					} else {
						$node[$k] = $r;
					}
				}
				$doc['tree']['nodes'][$id] = $node;
			}
		}
		return $doc;
	}

	/**
	 * Computed `variables` maps (values only; null — missing, disabled or hidden) and their sources; values the page
	 * does not use are evaluated without issues.
	 *
	 * @return array{landing: array<string, mixed>, nodes: array<string, array<string, mixed>>}
	 */
	public function computedMaps(): array
	{
		$this->run->muted++;
		try {
			$landing = [];
			foreach (['constructor', 'project', 'landing'] as $scope) {
				foreach (array_keys($this->defs[$scope] ?? []) as $name) {
					$landing[$name] = true;
				}
			}
			ksort($landing);
			foreach (array_keys($landing) as $name) {
				$name = (string) $name;
				[$scope, $entry] = $this->lookup($name, 'landing') ?? [null, null];
				$v = $entry === null ? Marker::missing() : $this->evaluate($name, 'landing', []);
				$landing[$name] = $v instanceof Marker ? null : $v;
				$off = $entry !== null && Inheritance::isOff($entry['def']);
				$this->run->sources['/variables/' . JsonPointer::escape($name)] = Inheritance::source(['origin' => $entry['origin'] ?? ['level' => 'constructor', 'id' => null], 'off' => $off], 'landing', $this->run->landingId);
			}
			$nodes = [];
			foreach ($this->defs as $scope => $defs) {
				if (!str_starts_with($scope, 'n:')) {
					continue;
				}
				$id = substr($scope, 2);
				foreach ($defs as $name => $entry) {
					$v = $this->evaluate((string) $name, $scope, []);
					$nodes[$id][(string) $name] = $v instanceof Marker ? null : $v;
					$this->run->sources['/tree/nodes/' . JsonPointer::escape($id) . '/variables/' . JsonPointer::escape((string) $name)] = Inheritance::source(['origin' => $entry['origin'], 'off' => Inheritance::isOff($entry['def'])], 'node', $id);
				}
			}
			return ['landing' => $landing, 'nodes' => $nodes];
		} finally {
			$this->run->muted--;
		}
	}

	/**
	 * Full variable set visible at a node with sources (explain).
	 *
	 * @return array<string, array{value:mixed, source:array}>
	 */
	public function effectiveAt(string $nodeId): array
	{
		$names = [];
		$scopes = ['constructor', 'project', 'landing', ...array_map(static fn (string $id): string => 'n:' . $id, [...array_reverse($this->tree->ancestors($nodeId)), $nodeId])];
		foreach ($scopes as $s) {
			foreach (array_keys($this->defs[$s] ?? []) as $n) {
				$names[(string) $n] = true;
			}
		}
		ksort($names);
		$out = [];
		$this->run->muted++;
		try {
			foreach (array_keys($names) as $name) {
				$found = $this->lookup((string) $name, 'n:' . $nodeId);
				if ($found === null) {
					continue;
				}
				$v = $this->evaluate((string) $name, 'n:' . $nodeId, []);
				$out[(string) $name] = ['value' => $v instanceof Marker ? null : $v, 'source' => Inheritance::source(['origin' => $found[1]['origin'], 'off' => Inheritance::isOff($found[1]['def'])], 'node', $nodeId)];
			}
		} finally {
			$this->run->muted--;
		}
		return $out;
	}

	/** @return list<array> validity of the evaluated variables: {path, entity_id, name, status, rule, applied, from, to, used} */
	public function statuses(): array
	{
		$out = [];
		foreach ($this->status as $k => $s) {
			$out[] = $s + ['used' => isset($this->used[$k])];
		}
		return $out;
	}

	// ---------------------------------------------------------------- evaluation

	/** @return array{0:string, 1:array}|null [defining scope, entry] */
	private function lookup(string $name, string $scope): ?array
	{
		for ($s = $scope; $s !== null; $s = $this->parentScope($s)) {
			if (isset($this->defs[$s][$name])) {
				return [$s, $this->defs[$s][$name]];
			}
		}
		return null;
	}

	private function parentScope(string $scope): ?string
	{
		if (str_starts_with($scope, 'n:')) {
			$p = $this->tree->parent[substr($scope, 2)] ?? null;
			return $p === null ? 'landing' : 'n:' . $p;
		}
		return match ($scope) {
			'landing' => 'project',
			'project' => 'constructor',
			default => null,
		};
	}

	/**
	 * Value of a variable seen from $scope.
	 *
	 * @param list<string> $stack "scope|name" being evaluated (cycle guard)
	 */
	private function evaluate(string $name, string $scope, array $stack): mixed
	{
		$found = $this->lookup($name, $scope);
		if ($found === null) {
			return Marker::missing();
		}
		[$defScope, $entry] = $found;
		$key = $defScope . '|' . $name;
		if ($this->run->muted === 0) {
			$this->used[$key] = true;
		}
		$def = $entry['def'];
		if (Inheritance::isOff($def)) {
			return Marker::off();
		}
		if (array_key_exists($key, $this->memo)) {
			return $this->memo[$key];
		}
		if (in_array($key, $stack, true)) {
			$chain = array_map(static fn (string $k): string => substr($k, strpos($k, '|') + 1), [...array_slice($stack, (int) array_search($key, $stack, true)), $key]);
			$this->run->error('trl_data_variable_cycle', 'Variables refer to each other in a cycle: ' . implode(' → ', $chain) . '.', $entry['path'] . '/value', $entry['entity'], ['cycle' => $chain]);
			return Marker::missing();
		}
		if (count($stack) >= $this->run->depthLimit) {
			$this->run->error('trl_data_variable_depth', "Variables nest deeper than {$this->run->depthLimit} levels.", $entry['path'] . '/value', $entry['entity']);
			return Marker::missing();
		}
		if (!is_array($def)) {
			$this->run->error('trl_data_variable_invalid', "Variable {$name} must be an object {type, value}.", $entry['path'], $entry['entity']);
			return $this->memo[$key] = Marker::missing();
		}
		$raw = $this->select($name, $key, $def, $entry);
		if ($raw instanceof Marker) {
			return $this->memo[$key] = $raw;
		}
		$value = $this->walk($raw[0], $entry['path'] . $raw[1], $defScope, [...$stack, $key], null, [], false);
		if ($value instanceof Marker && $value->kind === Marker::REMOVE) {
			$value = Marker::missing();
		}
		if (!$value instanceof Marker) {
			$type = is_string($def['type'] ?? null) ? $def['type'] : null;
			$problem = $type === null ? null : self::typeProblem($type, $value);
			if ($problem !== null) {
				$this->run->error('trl_data_variable_type', "Variable {$name} ({$type}): {$problem}", $entry['path'] . $raw[1], $entry['entity'], ['allowed' => [$type]]);
			}
		}
		return $this->memo[$key] = $value;
	}

	/**
	 * The raw value that applies now: value, fallback, or a Marker.
	 *
	 * @return array{0:mixed, 1:string}|Marker [value, pointer suffix in the definition]
	 */
	private function select(string $name, string $key, array $def, array $entry): array|Marker
	{
		$validity = is_array($def['validity'] ?? null) ? $def['validity'] : null;
		if ($validity === null) {
			if (!array_key_exists('value', $def) || $def['value'] === null) {
				$this->run->error('trl_data_variable_no_value', "Variable {$name} has no value.", $entry['path'] . '/value', $entry['entity']);
				return Marker::missing();
			}
			return [$def['value'], '/value'];
		}
		$w = Validity::evaluate($validity, $this->run->now, $this->run->input->timezone());
		foreach ($w['problems'] as $p) {
			$this->run->warning('trl_data_validity_invalid', $p['message'], $entry['path'] . '/validity' . $p['path'], $entry['entity']);
		}
		$this->run->boundary($w['next']);
		$applied = 'value';
		$out = null;
		if ($w['status'] === Validity::ACTIVE) {
			$out = array_key_exists('value', $def) && $def['value'] !== null ? [$def['value'], '/value'] : null;
		} else {
			$when = $w['status'] === Validity::PENDING ? 'not started yet (from ' . Validity::iso($w['from']) . ')' : 'expired (to ' . Validity::iso($w['to']) . ')';
			switch ($w['rule']) {
				case Validity::FALLBACK:
					$applied = 'fallback';
					if ($w['has_fallback']) {
						$out = [$w['fallback'], '/validity/fallback'];
						$this->run->info('trl_data_value_fallback', "Variable {$name} is {$when}: the fallback value is used.", $entry['path'] . '/validity', $entry['entity']);
					} else {
						$this->run->error('trl_data_fallback_missing', "Variable {$name} is {$when} and its rule is \"fallback\", but there is no fallback value.", $entry['path'] . '/validity/fallback', $entry['entity']);
						$this->recordStatus($key, $name, $entry, $w, 'missing');
						return Marker::missing();
					}
					break;
				case Validity::HIDE:
					$this->run->info('trl_data_value_hidden', "Variable {$name} is {$when}: places that use it are hidden.", $entry['path'] . '/validity', $entry['entity']);
					$this->recordStatus($key, $name, $entry, $w, 'hidden');
					return Marker::hidden();
				default:
					$applied = 'kept';
					$out = array_key_exists('value', $def) && $def['value'] !== null ? [$def['value'], '/value'] : null;
					if ($w['status'] === Validity::EXPIRED) {
						$this->run->warning('trl_data_value_expired', "Variable {$name} is {$when}; the value is still shown (rule \"keep\").", $entry['path'] . '/validity', $entry['entity']);
					} else {
						$this->run->info('trl_data_value_pending', "Variable {$name} is {$when}; the value is already shown (rule \"keep\").", $entry['path'] . '/validity', $entry['entity']);
					}
			}
		}
		$this->recordStatus($key, $name, $entry, $w, $out === null ? 'missing' : $applied);
		if ($out === null) {
			$this->run->error('trl_data_variable_no_value', "Variable {$name} has no value.", $entry['path'] . '/value', $entry['entity']);
			return Marker::missing();
		}
		return $out;
	}

	private function recordStatus(string $key, string $name, array $entry, array $w, string $applied): void
	{
		if (isset($this->status[$key])) {
			return;
		}
		$this->status[$key] = [
			'kind' => 'variable',
			'name' => $name,
			'path' => $entry['path'] . '/validity',
			'entity_id' => $entry['entity'],
			'origin' => $entry['origin'],
			'status' => $w['status'],
			'rule' => $w['rule'],
			'applied' => $applied,
			'from' => Validity::iso($w['from']),
			'to' => Validity::iso($w['to']),
			'tz' => $w['tz'],
		];
	}

	/**
	 * Substitute inside a value.
	 *
	 * @param list<string> $stack variables being evaluated
	 * @param ?string $nodeId tree node that holds the value (hidden parts hide it); null — outside the tree / a variable value
	 * @param list<array{0:int, 1:int}> $skipState PathMatcher state ([] — no patterns)
	 * @param bool $doc substituting the document (checks run; strings are final)
	 */
	private function walk(mixed $v, string $path, string $scope, array $stack, ?string $nodeId, array $skipState, bool $doc): mixed
	{
		if (is_string($v)) {
			if (!str_contains($v, '{{')) {
				return $v;
			}
			$r = Template::replace($v, Template::NAMESPACES, fn (string $ns, string $p): string|Marker => $this->textOf($ns, $p, $scope, $stack, $path), true, $this->run, $path);
			if ($r instanceof Marker) {
				return $this->hiddenAt($r, $nodeId, $path, $doc);
			}
			return $doc && $r !== $v ? $this->checked($path, $r, $v) : $r;
		}
		if (!is_array($v)) {
			return $v;
		}
		$ref = Template::typedRef($v);
		if ($ref !== null) {
			$r = $ref[0] === 'param' ? $this->paramOutside($path) : $this->typedOf($ref[1], $ref[2], $ref[3], $scope, $stack, $path);
			if ($r instanceof Marker) {
				return $this->hiddenAt($r, $nodeId, $path, $doc);
			}
			return $doc ? $this->checked($path, $r, $v) : $r;
		}
		if (array_key_exists('$validity', $v) && array_key_exists('$value', $v) && count($v) === 2) {
			$r = $this->timed($v, $path, $scope, $stack, $nodeId, $doc);
			return $r instanceof Marker ? $this->hiddenAt($r, $nodeId, $path, $doc) : $r;
		}
		if (isset($v['$var']) || isset($v['$param'])) {
			$this->run->error('trl_data_bad_reference', 'A reference object may only have "$var" (or "$param") and "$default".', $path);
		}
		$list = array_is_list($v);
		$out = [];
		foreach ($v as $k => $item) {
			$ks = (string) $k;
			$childState = [];
			if ($skipState !== []) {
				[$hit, $childState] = $this->skip?->step($skipState, $ks) ?? [false, []];
				if ($hit) {
					$out[$k] = $item;
					continue;
				}
			}
			$r = $this->walk($item, $path . '/' . JsonPointer::escape($ks), $scope, $stack, $nodeId, $childState, $doc);
			if ($r instanceof Marker) {
				if ($r->kind === Marker::HIDDEN && !$doc) {
					return $r;   // a variable value with a hidden part is hidden as a whole
				}
				continue;
			}
			if ($list) {
				$out[] = $r;
			} else {
				$out[(!$list && str_starts_with($ks, '$$')) ? substr($ks, 1) : $k] = $r;
			}
		}
		return $out;
	}

	/**
	 * In the document a HIDDEN value inside a node hides the node, elsewhere the key is removed; inside a
	 * variable value HIDDEN goes up (the variable is hidden as a whole).
	 */
	private function hiddenAt(Marker $m, ?string $nodeId, string $path, bool $doc): Marker
	{
		if (!$doc || $m->kind !== Marker::HIDDEN) {
			return $m;
		}
		if ($nodeId !== null) {
			$this->run->hide[$nodeId] = true;
			$this->run->hidden[$nodeId] ??= ['reason' => 'hidden_value', 'path' => $path];
			return $m;
		}
		return Marker::remove();
	}

	/** {"$value": X, "$validity": {…}} */
	private function timed(array $v, string $path, string $scope, array $stack, ?string $nodeId, bool $doc): mixed
	{
		$w = Validity::evaluate(is_array($v['$validity']) ? $v['$validity'] : null, $this->run->now, $this->run->input->timezone());
		foreach ($w['problems'] as $p) {
			$this->run->warning('trl_data_validity_invalid', $p['message'], $path . '/$validity' . $p['path']);
		}
		$this->run->boundary($w['next']);
		$applied = 'value';
		$raw = $v['$value'];
		$suffix = '/$value';
		if ($w['status'] !== Validity::ACTIVE) {
			if ($w['rule'] === Validity::HIDE) {
				$applied = 'hidden';
				$raw = Marker::hidden();
			} elseif ($w['rule'] === Validity::FALLBACK) {
				$applied = 'fallback';
				if ($w['has_fallback']) {
					$raw = $w['fallback'];
					$suffix = '/$validity/fallback';
				} else {
					$this->run->error('trl_data_fallback_missing', 'The value is outside its validity window and its rule is "fallback", but there is no fallback.', $path . '/$validity/fallback');
					$raw = Marker::remove();
				}
			} else {
				$applied = 'kept';
				if ($w['status'] === Validity::EXPIRED) {
					$this->run->warning('trl_data_value_expired', 'The value is expired (to ' . Validity::iso($w['to']) . '); it is still shown (rule "keep").', $path . '/$validity');
				}
			}
		}
		if ($this->run->muted === 0) {
			$this->status['@' . $path] = [
				'kind' => 'value', 'name' => null, 'path' => $path . '/$validity', 'entity_id' => $this->run->landingId, 'origin' => null,
				'status' => $w['status'], 'rule' => $w['rule'], 'applied' => $applied, 'from' => Validity::iso($w['from']), 'to' => Validity::iso($w['to']), 'tz' => $w['tz'],
			];
			$this->used['@' . $path] = true;
		}
		if ($raw instanceof Marker) {
			return $raw;
		}
		return $this->walk($raw, $path . $suffix, $scope, $stack, $nodeId, [], $doc);
	}

	/** Text of a placeholder. */
	private function textOf(string $ns, string $p, string $scope, array $stack, string $path): string|Marker
	{
		if ($ns === 'param') {
			$this->paramOutside($path);
			return '';
		}
		$v = $ns === 'var' ? $this->varPath($p, $scope, $stack, $path) : $this->systemValue($ns . '.' . $p, $stack, $path);
		if ($v instanceof Marker) {
			return $v;
		}
		if (is_array($v) && isset($v['attachment'])) {
			$a = $this->media !== null ? ($this->media)($v) : null;
			if (is_array($a) && isset($a['url']) && is_string($a['url'])) {
				return $a['url'];
			}
			$this->run->warning('trl_data_media_url', "{{{$ns}.{$p}}} is an image without a known URL; nothing is inserted.", $path);
			return '';
		}
		$t = Template::text($v);
		if ($t === null) {
			if ($v === null) {
				return '';
			}
			$this->run->warning('trl_data_not_text', "{{{$ns}.{$p}}} is " . (array_is_list((array) $v) ? 'an array' : 'an object') . '; inserted as JSON. Use {"$var": …} to keep the type.', $path);
			return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		return $t;
	}

	/** Typed value of {"$var": …}. */
	private function typedOf(string $p, bool $hasDefault, mixed $default, string $scope, array $stack, string $path): mixed
	{
		$first = explode('.', $p, 2)[0];
		$v = in_array($first, ['page', 'project'], true) ? $this->systemValue($p, $stack, $path) : $this->varPath($p, $scope, $stack, $path, $hasDefault);
		if ($v instanceof Marker && $v->kind !== Marker::HIDDEN && $hasDefault) {
			return $default;
		}
		if ($v instanceof Marker) {
			return $v->kind === Marker::HIDDEN ? $v : Marker::remove();
		}
		// every use counts: values built of other values grow with each level (memory guard)
		if (!$this->run->spend(self::bytes($v), $path)) {
			return Marker::remove();
		}
		return $v;
	}

	/** Size of a substituted value for Run::spend. */
	public static function bytes(mixed $v): int
	{
		return match (true) {
			is_string($v) => strlen($v),
			is_array($v) => strlen((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)),
			default => 8,
		};
	}

	/** "price" or "contacts.phone" or "list.0" (+ image fields url, alt, width, height). */
	private function varPath(string $p, string $scope, array $stack, string $path, bool $quietMissing = false): mixed
	{
		$parts = explode('.', $p);
		$name = array_shift($parts);
		if ($this->lookup($name, $scope) === null) {
			if (!$quietMissing) {
				$this->run->error('trl_data_variable_missing', "Variable {$name} is not defined (at this node, its parents, the landing, the project or the constructor).", $path, null, ['variable' => $name]);
			}
			return Marker::missing();
		}
		$v = $this->evaluate($name, $scope, $stack);
		if ($v instanceof Marker) {
			if ($v->kind === Marker::OFF && !$quietMissing) {
				$this->run->warning('trl_data_variable_disabled', "Variable {$name} is explicitly disabled here; nothing is inserted.", $path, null, ['variable' => $name]);
			}
			return $v;
		}
		foreach ($parts as $i => $seg) {
			if (is_array($v) && array_key_exists($seg, $v)) {
				$v = $v[$seg];
			} elseif (is_array($v) && array_is_list($v) && ctype_digit($seg) && array_key_exists((int) $seg, $v)) {
				$v = $v[(int) $seg];
			} elseif (is_array($v) && isset($v['attachment']) && in_array($seg, ['url', 'alt', 'width', 'height', 'title', 'caption'], true)) {
				$a = $this->media !== null ? ($this->media)($v) : null;
				if (!is_array($a) || !array_key_exists($seg, $a)) {
					$this->run->warning('trl_data_media_url', "{$p}: image data is not available.", $path);
					return Marker::missing();
				}
				$v = $seg === 'alt' && isset($v['alt']) && is_string($v['alt']) ? $v['alt'] : $a[$seg];
			} else {
				if (!$quietMissing) {
					$this->run->error('trl_data_variable_path', "Variable {$name} has no field \"" . implode('.', array_slice($parts, 0, $i + 1)) . '".', $path, null, ['variable' => $name]);
				}
				return Marker::missing();
			}
		}
		return $v;
	}

	/** page.* / project.* */
	private function systemValue(string $p, array $stack, string $path): mixed
	{
		if ($p === 'page.title') {
			if (in_array('page.title', $stack, true)) {
				$this->run->error('trl_data_variable_cycle', 'page.title refers to itself (seo.title uses {{page.title}}).', '/seo/title');
				return Marker::missing();
			}
			if (!array_key_exists('page.title', $this->system)) {
				$t = $this->titleTemplate ?? '';
				$r = $this->walk($t, '/seo/title', 'landing', [...$stack, 'page.title'], null, [], false);
				$this->system['page.title'] = $r instanceof Marker ? '' : $r;
			}
			return $this->system['page.title'];
		}
		if (array_key_exists($p, $this->system)) {
			return $this->system[$p];
		}
		$this->run->error('trl_data_variable_missing', "Unknown system value {$p} (page.url, page.path, page.lang, page.region, page.locale, page.title, page.id, project.name, project.id).", $path);
		return Marker::missing();
	}

	private function paramOutside(string $path): Marker
	{
		$this->run->error('trl_data_param_outside_component', '{{param.…}} / {"$param": …} work only inside a linked library component.', $path);
		return Marker::remove();
	}

	/** Re-check of a substituted value by the module that owns the place (filter trl_resolve_value_check). */
	private function checked(string $path, mixed $new, mixed $original): mixed
	{
		if ($this->check === null) {
			return $new;
		}
		$issues = ($this->check)($path, $new, $original);
		$bad = false;
		foreach ($issues as $i) {
			if (is_array($i)) {
				$this->run->issue((string) ($i['level'] ?? 'error'), (string) ($i['code'] ?? 'trl_data_value_invalid'), (string) ($i['message'] ?? 'Invalid value after substitution.'), (string) ($i['path'] ?? $path), isset($i['entity_id']) ? (string) $i['entity_id'] : null);
				$bad = $bad || ($i['level'] ?? 'error') === 'error';
			}
		}
		return $bad ? Marker::remove() : $new;
	}

	/** Why a value does not match a variable type, or null. */
	public static function typeProblem(string $type, mixed $v): ?string
	{
		return match ($type) {
			'string' => is_string($v) ? null : 'expected a string.',
			'number' => is_int($v) || is_float($v) ? null : 'expected a number.',
			'boolean' => is_bool($v) ? null : 'expected true or false.',
			'datetime' => is_string($v) && Validity::isMoment($v) ? null : 'expected a date-time (RFC 3339, local "2026-12-31T18:00" or a date).',
			'url' => self::urlProblem($v),
			'image' => is_array($v) && isset($v['attachment']) && (is_int($v['attachment']) || (is_string($v['attachment']) && ctype_digit($v['attachment']))) && (int) $v['attachment'] > 0 ? null : 'expected a media reference {"attachment": <attachment id>}.',
			'array' => is_array($v) && array_is_list($v) ? null : 'expected an array.',
			'object' => is_array($v) && ($v === [] || !array_is_list($v)) ? null : 'expected an object.',
			'ref' => is_array($v) && in_array($v['kind'] ?? null, self::REF_KINDS, true) && isset($v['id']) && is_string($v['id']) && $v['id'] !== '' ? null : 'expected {"kind": "' . implode('|', self::REF_KINDS) . '", "id": "…"}.',
			default => 'unknown type (allowed: ' . implode(', ', self::TYPES) . ').',
		};
	}

	private static function urlProblem(mixed $v): ?string
	{
		if (!is_string($v) || $v === '' || preg_match('/[\s\x00-\x1F\x7F]/', $v) === 1) {
			return 'expected a URL without spaces.';
		}
		$formats = \AsiaDevTeam\LandingBuilder\Schema\FormatRegistry::defaults();
		if ($formats->has('safe-url')) {
			return $formats->check('safe-url', $v) ? null : 'not a safe link (allowed: http(s) URL, mailto:, tel:, //host/…, or a relative reference /path, #anchor, ?query).';
		}
		if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $v, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel', 'sms', 'whatsapp', 'tg', 'viber'], true)) {
			return "the scheme \"{$m[1]}:\" is not allowed (http, https, mailto, tel, sms, whatsapp, tg, viber or a relative URL).";
		}
		return null;
	}
}
