<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;

/**
 * Linked library components: a node with
 * `library: {ref: "res_…", mode: "linked", params: {…}, overrides: {…}}` is expanded with the content of the
 * `component` resource at the revision that applies (pinned by `uses.resources.<id>.revision`, the latest
 * one, or the snapshot copy).
 *
 * Resource payload (type `component`, declared by the Components module):
 *   { root: "<node id>", nodes: { "<id>": node, … }, params: { "<name>": {type?, default?, required?, description?} } }
 *
 * Expansion:
 * 1. {{param.x}} in strings and {"$param": "x"} (typed) inside the resource nodes get the instance values
 *    (`library.params`), else the parameter default; a missing required value is an error.
 * 2. Linked instances inside the resource expand recursively (depth limit, cycles are errors).
 * 3. `library.overrides` — "<id in the resource>" => JSON Merge Patch of that node.
 * 4. IDs: the resource root becomes the instance node itself (its id, parent, order stay); every other node
 *    gets the stable id "<instance id>__<id in the resource>", so styles and events can address it.
 *    Fields of the instance node other than id/parent/order/type/children/library are merged over the root
 *    (JSON Merge Patch) — e.g. its own `style` or `attrs`. Children of the instance itself are ignored.
 * 5. Expanded nodes carry `$origin` {instance, resource, revision, node}.
 * References to nodes from inside an instance (targets of show / hide / toggle actions) follow the same ids:
 * resolveRef().
 */
final class LibraryExpander
{
	public const SEP = '__';

	/** @param array<string, array> $nodes */
	public function expand(array $nodes, Run $run): array
	{
		$run->expandedNodes = count($nodes);
		foreach (array_keys($nodes) as $id) {
			$node = $nodes[$id] ?? null;
			if (is_array($node) && self::isLinked($node)) {
				$nodes = $this->expandInMap($nodes, (string) $id, $run, [], 1, '/tree/nodes/' . JsonPointer::escape((string) $id));
			}
		}
		return $nodes;
	}

	public static function isLinked(array $node): bool
	{
		$lib = $node['library'] ?? null;
		return is_array($lib) && ($lib['mode'] ?? null) === 'linked' && isset($lib['ref']) && is_string($lib['ref']) && $lib['ref'] !== '';
	}

	/**
	 * A node id named from the node $from of the expanded tree, by the same rule as the ids of an instance (step 4):
	 * inside a linked instance (also a nested one, innermost component first) $ref is the id of a node of the
	 * component — mapped to its id in the tree through every enclosing component (the root of a component is its
	 * instance, any other node "<instance>__<id>"; a nested instance that is itself the root of the component around
	 * it is mapped further the same way); otherwise $ref is a full id of the tree (a landing node or a node of another
	 * instance "<instance>__<id>"). A node removed from the tree ($removed: id => …, a validity window or a hidden
	 * value) still answers — so a node of the component hidden there is never taken for a landing node with the same
	 * id. Null — no such node.
	 *
	 * @param array<string, mixed> $nodes computed nodes (with $origin)
	 * @param array<string, mixed> $removed nodes removed from the tree (ResolveResult::removedNodes)
	 */
	public static function resolveRef(array $nodes, string $from, string $ref, array $removed = []): ?string
	{
		$chain = [];
		for ($o = $nodes[$from]['$origin'] ?? null; is_array($o) && count($chain) < 32; $o = $o['nested'] ?? null) {
			$chain[] = $o;
		}
		// per depth (outermost first): [instance id in the component around it (the tree for depth 0), root id inside the component]
		$scopes = [];
		foreach ($chain as $depth => $o) {
			$local = $o['instance'] ?? null;
			if (!is_string($local) || $local === '') {
				break;
			}
			$instance = $depth === 0 ? $local : self::toTree($scopes, $depth - 1, $local);
			$at = $nodes[$instance]['$origin'] ?? null;
			for ($i = 0; $i < $depth && is_array($at); $i++) {
				$at = $at['nested'] ?? null;
			}
			$root = is_array($at) ? ($at['node'] ?? null) : null;
			if (!is_string($root) || !is_array($nodes[$instance] ?? null)) {
				break;
			}
			$scopes[$depth] = [$local, $root];
		}
		$exists = static fn (string $id): bool => is_array($nodes[$id] ?? null) || array_key_exists($id, $removed);
		for ($depth = count($scopes) - 1; $depth >= 0; $depth--) {
			$id = self::toTree($scopes, $depth, $ref);
			if ($exists($id)) {
				return $id;
			}
		}
		return $exists($ref) ? $ref : null;
	}

	/**
	 * Id in the tree of the id $local of the component at depth $depth: map_0(map_1(…map_depth($local))),
	 * map_j(x) = x is the root of component j ? its instance : "<instance>__x".
	 *
	 * @param array<int, array{0: string, 1: string}> $scopes
	 */
	private static function toTree(array $scopes, int $depth, string $local): string
	{
		for ($j = $depth; $j >= 0; $j--) {
			[$instance, $root] = $scopes[$j];
			$local = $local === $root ? $instance : $instance . self::SEP . $local;
		}
		return $local;
	}

	/**
	 * Expand the instance $id inside $map (the landing tree or a resource-local tree).
	 *
	 * @param array<string, array> $map
	 * @param list<string> $stack resource ids being expanded (cycle guard)
	 */
	private function expandInMap(array $map, string $id, Run $run, array $stack, int $depth, string $path): array
	{
		$instance = $map[$id];
		$lib = $instance['library'];
		$ref = (string) $lib['ref'];
		$libPath = $path . '/library';
		if ($depth > $run->libraryDepthLimit) {
			$run->error('trl_data_library_depth', "Linked components are nested deeper than {$run->libraryDepthLimit} levels.", $libPath . '/ref', $ref);
			return $map;
		}
		if (in_array($ref, $stack, true)) {
			$run->error('trl_data_library_cycle', 'Linked component includes itself: ' . implode(' → ', [...$stack, $ref]) . '.', $libPath . '/ref', $ref);
			return $map;
		}
		$res = $run->input->resource($ref, $run->pins[$ref] ?? null);
		if ($res === null) {
			$pin = $run->pins[$ref] ?? null;
			$run->error('trl_data_library_missing', "Library component {$ref}" . ($pin !== null ? " (revision {$pin})" : '') . ' is not available.', $libPath . '/ref', $ref);
			return $map;
		}
		if ($res['type'] !== 'component') {
			$run->error('trl_data_library_type', "Resource {$ref} is a \"{$res['type']}\", not a component.", $libPath . '/ref', $ref);
			return $map;
		}
		$payload = is_array($res['payload']) ? $res['payload'] : [];
		$root = $payload['root'] ?? null;
		$local = $payload['nodes'] ?? null;
		if (!is_string($root) || !is_array($local) || !is_array($local[$root] ?? null)) {
			$run->error('trl_data_library_invalid', "Component {$ref} has no root node (payload.root, payload.nodes).", $libPath . '/ref', $ref);
			return $map;
		}
		// the root takes the place of the instance node; nested instances count their own nodes
		if ($run->expandedNodes + count($local) - 1 > $run->maxNodes) {
			$run->limit('trl_data_library_node_limit', "Linked components expand to more than {$run->maxNodes} nodes (components.max_nodes); the rest is not expanded.", $libPath . '/ref', $ref);
			return $map;
		}
		$run->expandedNodes += count($local) - 1;

		// 1. parameters
		$defs = is_array($payload['params'] ?? null) ? $payload['params'] : [];
		$given = is_array($lib['params'] ?? null) ? $lib['params'] : [];
		foreach (array_keys($given) as $name) {
			if (!isset($defs[$name])) {
				$run->warning('trl_data_param_unknown', "Component {$ref} has no parameter \"{$name}\".", $libPath . '/params/' . JsonPointer::escape((string) $name), $ref);
			}
		}
		$values = [];
		foreach ($defs as $name => $def) {
			if (array_key_exists($name, $given) && $given[$name] !== null) {
				$values[$name] = $given[$name];
			} elseif (is_array($def) && array_key_exists('default', $def)) {
				$values[$name] = $def['default'];
			} elseif (is_array($def) && !empty($def['required'])) {
				$run->error('trl_data_param_missing', "Required parameter \"{$name}\" of component {$ref} has no value.", $libPath . '/params/' . JsonPointer::escape((string) $name), $ref);
			}
		}
		foreach ($given as $name => $v) {
			$values[$name] ??= $v;
		}
		foreach ($local as $lid => $lnode) {
			if (is_array($lnode)) {
				$local[$lid] = $this->params($lnode, $values, $run, $libPath, $ref);
			}
		}

		// 2. nested linked instances
		foreach (array_keys($local) as $lid) {
			if (is_array($local[$lid] ?? null) && self::isLinked($local[$lid])) {
				$local = $this->expandInMap($local, (string) $lid, $run, [...$stack, $ref], $depth + 1, $path . '/library/(' . $ref . ')/nodes/' . JsonPointer::escape((string) $lid));
			}
		}

		// 3. overrides
		$overrides = is_array($lib['overrides'] ?? null) ? $lib['overrides'] : [];
		foreach ($overrides as $lid => $patch) {
			if (!is_array($local[$lid] ?? null)) {
				$run->warning('trl_data_override_unknown', "Component {$ref} has no node \"{$lid}\" to override.", $libPath . '/overrides/' . JsonPointer::escape((string) $lid), $ref);
				continue;
			}
			if (is_array($patch)) {
				$local[$lid] = JsonPatch::merge($local[$lid], $patch);
			}
		}

		// 4. ids
		$mapId = static fn (string $lid): string => $lid === $root ? $id : $id . self::SEP . $lid;
		if (!empty($instance['children'])) {
			$run->warning('trl_data_library_children', 'Children of a linked component instance are ignored: the content comes from the component.', $path . '/children', $id);
		}
		foreach ($local as $lid => $lnode) {
			if (!is_array($lnode)) {
				continue;
			}
			$lid = (string) $lid;
			$newId = $mapId($lid);
			$lnode['id'] = $newId;
			if (isset($lnode['children']) && is_array($lnode['children'])) {
				$lnode['children'] = array_values(array_map(static fn (mixed $c): mixed => is_string($c) && isset($local[$c]) ? $mapId($c) : $c, $lnode['children']));
			}
			$lnode['$origin'] = ['instance' => $id, 'resource' => $ref, 'revision' => $res['revision'], 'node' => $lid] + (isset($lnode['$origin']) && is_array($lnode['$origin']) ? ['nested' => $lnode['$origin']] : []);
			if ($lid === $root) {
				$own = $instance;
				unset($own['id'], $own['parent'], $own['order'], $own['type'], $own['children'], $own['library'], $own['$origin']);
				$lnode = JsonPatch::merge($lnode, $own);
				foreach (['parent', 'order'] as $k) {
					if (array_key_exists($k, $instance)) {
						$lnode[$k] = $instance[$k];
					} else {
						unset($lnode[$k]);
					}
				}
				$lnode['library'] = $lib;
				if (isset($instance['$origin'])) {
					$lnode['$origin']['outer'] = $instance['$origin'];
				}
				$map[$id] = $lnode;
				continue;
			}
			if (isset($lnode['parent']) && is_string($lnode['parent']) && isset($local[$lnode['parent']])) {
				$lnode['parent'] = $mapId($lnode['parent']);
			}
			if (isset($map[$newId])) {
				$run->error('trl_data_library_id_collision', "Node id {$newId} of the expanded component {$ref} is already used in the tree.", '/tree/nodes/' . JsonPointer::escape($newId), $ref);
				continue;
			}
			$map[$newId] = $lnode;
		}
		return $map;
	}

	/** {{param.x}} and {"$param": "x"} in one resource node. */
	private function params(array $node, array $values, Run $run, string $libPath, string $ref): array
	{
		$walk = function (mixed $v, string $at) use (&$walk, $values, $run, $libPath, $ref): mixed {
			if (is_string($v)) {
				if (!str_contains($v, '{{')) {
					return $v;
				}
				return Template::replace($v, ['param'], function (string $ns, string $name) use ($values, $run, $libPath, $ref, $at): string|Marker {
					$parts = explode('.', $name);
					$base = array_shift($parts);
					if (!array_key_exists($base, $values)) {
						$run->error('trl_data_param_missing', "Parameter \"{$base}\" of component {$ref} has no value.", $libPath . '/params/' . JsonPointer::escape($base), $ref, ['resource_path' => $at]);
						return '';
					}
					$val = self::dig($values[$base], $parts);
					$text = Template::text($val);
					if ($text === null) {
						$run->warning('trl_data_param_not_text', "Parameter \"{$name}\" of component {$ref} is not text; inserted as JSON.", $libPath . '/params/' . JsonPointer::escape($base), $ref, ['resource_path' => $at]);
						return $val === null ? '' : (string) json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
					}
					return $text;
				}, false, $run, $libPath, $ref);
			}
			if (!is_array($v)) {
				return $v;
			}
			$ref2 = Template::typedRef($v);
			if ($ref2 !== null && $ref2[0] === 'param') {
				$parts = explode('.', $ref2[1]);
				$base = array_shift($parts);
				if (array_key_exists($base, $values)) {
					$val = self::dig($values[$base], $parts);
					// every use counts: parameters passed down through nested instances multiply
					return $run->spend(Variables::bytes($val), $libPath . '/params/' . JsonPointer::escape($base), $ref) ? $val : Marker::remove();
				}
				if ($ref2[2]) {
					return $ref2[3];
				}
				$run->error('trl_data_param_missing', "Parameter \"{$base}\" of component {$ref} has no value.", $libPath . '/params/' . JsonPointer::escape($base), $ref, ['resource_path' => $at]);
				return Marker::remove();
			}
			$out = [];
			$list = array_is_list($v);
			foreach ($v as $k => $item) {
				if (!$list && ($k === 'id' || $k === 'children' || $k === 'parent')) {
					$out[$k] = $item;
					continue;
				}
				$r = $walk($item, $at . '/' . JsonPointer::escape((string) $k));
				if ($r instanceof Marker) {
					continue;
				}
				if ($list) {
					$out[] = $r;
				} else {
					$out[$k] = $r;
				}
			}
			return $out;
		};
		$id = (string) ($node['id'] ?? '');
		$r = $walk($node, "/payload/nodes/{$id}");
		return is_array($r) ? $r : $node;
	}

	private static function dig(mixed $v, array $parts): mixed
	{
		foreach ($parts as $p) {
			if (is_array($v) && array_key_exists($p, $v)) {
				$v = $v[$p];
			} elseif (is_array($v) && ctype_digit($p) && array_key_exists((int) $p, $v)) {
				$v = $v[(int) $p];
			} else {
				return null;
			}
		}
		return $v;
	}
}
