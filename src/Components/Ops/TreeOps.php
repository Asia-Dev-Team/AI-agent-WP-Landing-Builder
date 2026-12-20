<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Ops;

use AsiaDevTeam\LandingBuilder\Components\ComponentRegistry;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Settings;
use AsiaDevTeam\LandingBuilder\Components\Tree\IdFactory;
use AsiaDevTeam\LandingBuilder\Components\Tree\Tree;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Operations over the component tree of a landing document — pure functions document →
 * document, so a batch of operations is applied in memory and saved once (atomic), and a node change
 * never touches unrelated nodes. Integrity of the result is checked on save (TreeValidator).
 *
 * Result of an operation: { doc, id (main node), created: [ids], deleted: [ids], id_map: {old: new},
 * warnings: [error items] }.
 */
final class TreeOps
{
	public const NODE_FIELDS = ['id', 'type', 'name', 'parent', 'order', 'role', 'tag', 'content', 'props', 'settings', 'tokens', 'variables', 'style', 'visibility', 'attrs', 'classes', 'anchor', 'actions', 'events', 'children', 'library'];

	/** Action types (actions module) whose "target" is a node id of the landing. */
	private const NODE_TARGET_ACTIONS = ['show', 'hide', 'toggle'];

	private const ID_REF_ATTRS = ['aria-controls', 'aria-labelledby', 'aria-describedby', 'aria-owns', 'aria-activedescendant', 'aria-details', 'aria-errormessage', 'aria-flowto', 'popovertarget'];

	public const MAX_BUILD_DEPTH = 48;

	public function __construct(
		private readonly ComponentRegistry $registry,
		private readonly SchemaRegistry $schemas,
		private readonly Settings $settings,
	) {
	}

	// ---------------------------------------------------------------- reading

	/** @return array<string, array> */
	public static function nodes(array $doc): array
	{
		$n = $doc['tree']['nodes'] ?? [];
		return is_array($n) ? $n : [];
	}

	public static function root(array $doc): string
	{
		return (string) ($doc['tree']['root'] ?? '');
	}

	public function node(array $doc, string $id, string $path = ''): array
	{
		$n = self::nodes($doc)[$id] ?? null;
		if (!is_array($n)) {
			throw new TrlException('trl_components_node_not_found', "Node not found: {$id}", [Errors::item('trl_components_node_not_found', 'Node not found in the landing tree.', $path, $id, 'node_not_found')]);
		}
		return $n;
	}

	/** Node with computed parent, order, depth, path (ancestor ids from the root) and optionally the nested subtree. */
	public function present(array $doc, string $id, bool $subtree = false): array
	{
		$nodes = self::nodes($doc);
		$n = $this->node($doc, $id);
		$pm = Tree::parentMap($nodes);
		$anc = Tree::ancestors($nodes, $id, $pm);
		$out = $n;
		$out['parent'] = $pm[$id] ?? null;
		$out['order'] = isset($pm[$id]) ? Tree::indexOf($nodes, $pm[$id], $id) : null;
		$out['depth'] = count($anc);
		$out['path'] = array_reverse($anc);
		if ($subtree) {
			$out['subtree'] = $this->nested($nodes, $id, 0);
		}
		return $out;
	}

	private function nested(array $nodes, string $id, int $depth): array
	{
		$out = [];
		if ($depth > self::MAX_BUILD_DEPTH) {
			return $out;
		}
		foreach (Tree::childIds($nodes, $id) as $c) {
			$out[] = $nodes[$c] + ['subtree' => $this->nested($nodes, $c, $depth + 1)];
		}
		return $out;
	}

	/**
	 * Nodes in document order with filters: type (comma list), role, tag, parent, ancestor, search
	 * (id, name, text content; case-insensitive).
	 *
	 * @return list<array>
	 */
	public function list(array $doc, array $filters): array
	{
		$nodes = self::nodes($doc);
		$root = self::root($doc);
		if (!isset($nodes[$root])) {
			return [];
		}
		$pm = Tree::parentMap($nodes);
		$types = is_string($filters['type'] ?? null) ? array_filter(explode(',', $filters['type'])) : [];
		$scope = null;
		if (is_string($filters['ancestor'] ?? null)) {
			$scope = array_flip(Tree::descendants($nodes, $filters['ancestor']));
		}
		$search = is_string($filters['search'] ?? null) ? mb_strtolower($filters['search']) : null;
		$out = [];
		foreach ([$root, ...Tree::descendants($nodes, $root)] as $id) {
			$n = $nodes[$id];
			if ($types !== [] && !in_array($n['type'] ?? null, $types, true)) {
				continue;
			}
			if (is_string($filters['role'] ?? null) && ($n['role'] ?? null) !== $filters['role']) {
				continue;
			}
			if (is_string($filters['tag'] ?? null) && ($n['tag'] ?? null) !== $filters['tag']) {
				continue;
			}
			if (is_string($filters['parent'] ?? null) && ($pm[$id] ?? null) !== $filters['parent']) {
				continue;
			}
			if ($scope !== null && !isset($scope[$id])) {
				continue;
			}
			if ($search !== null) {
				$hay = mb_strtolower($id . ' ' . (string) ($n['name'] ?? '') . ' ' . Tree::text([$id => ['content' => $n['content'] ?? []]], $id, 4000));
				if (!str_contains($hay, $search)) {
					continue;
				}
			}
			$item = $n;
			$item['parent'] = $pm[$id] ?? null;
			$item['order'] = isset($pm[$id]) ? Tree::indexOf($nodes, $pm[$id], $id) : null;
			$out[] = $item;
		}
		return $out;
	}

	// ---------------------------------------------------------------- building

	/** Environment of composite blueprints: interface strings of the landing language. */
	private function env(array $doc): array
	{
		return [
			't' => fn (string $k, string|int ...$a): string => $this->settings->t($doc, $k, ...$a),
			'lang' => Settings::lang($doc),
		];
	}

	/**
	 * Nodes of a nested node spec (create, full replacement, composite expansion): ids from the spec or
	 * derived from the parent id and the role/type; composite types without children are expanded from
	 * "params".
	 *
	 * @param list<array> $errors collected Errors::item() (paths under $path)
	 * @return array{0: ?string, 1: array<string, array>}
	 */
	public function build(array $doc, array $spec, ?string $parentId, IdFactory $ids, string $path, array &$errors, int $depth = 0, string $hint = ''): array
	{
		if ($depth > self::MAX_BUILD_DEPTH) {
			$errors[] = Errors::item('trl_components_invalid_tree', 'Nesting is too deep.', $path, null, 'too_deep');
			return [null, []];
		}
		$typeId = is_string($spec['type'] ?? null) ? $spec['type'] : '';
		$type = $this->registry->get($typeId);
		if ($type === null) {
			$errors[] = Errors::item('trl_components_unknown_type', $typeId === '' ? 'Node type is required.' : "Unknown component type \"{$typeId}\".", $path . '/type', null, 'unknown_type', $this->registry->ids());
			return [null, []];
		}
		foreach (array_keys($spec) as $k) {
			if (!in_array($k, self::NODE_FIELDS, true) && $k !== 'params') {
				$errors[] = Errors::item('trl_validation_failed', "Unknown node field \"{$k}\".", $path . '/' . Kit::esc((string) $k), null, 'unknown_field', [...self::NODE_FIELDS, 'params']);
			}
		}
		if (array_key_exists('id', $spec)) {
			$id = $spec['id'];
			if (!is_string($id) || !$ids->claim($id)) {
				$taken = is_string($id) && $ids->isUsed($id);
				$errors[] = Errors::item($taken ? 'trl_components_id_conflict' : 'trl_validation_failed', $taken ? "Node id \"{$id}\" is already used in this landing." : 'Invalid node id (expected ^[a-z][a-z0-9_-]{0,63}$).', $path . '/id', is_string($id) ? $id : null, $taken ? 'id_taken' : 'bad_id');
				$id = $ids->generated();
			}
		} else {
			$base = is_string($spec['role'] ?? null) && $spec['role'] !== '' ? $spec['role'] : $typeId;
			$id = $ids->make($hint !== '' ? $hint . '-' . $base : $base);
		}
		$node = ['id' => $id, 'type' => $typeId];
		foreach (self::NODE_FIELDS as $k) {
			if (!in_array($k, ['id', 'type', 'parent', 'order', 'children'], true) && array_key_exists($k, $spec) && $spec[$k] !== null) {
				$node[$k] = $spec[$k];
			}
		}
		if ($parentId !== null) {
			$node['parent'] = $parentId;
		}
		$childSpecs = $spec['children'] ?? null;
		$linked = is_array($spec['library'] ?? null) && ($spec['library']['mode'] ?? null) === 'linked';
		if (array_key_exists('params', $spec) && !$type instanceof AbstractComposite) {
			$errors[] = Errors::item('trl_validation_failed', '"params" is only for composite types; build base nodes with content/props/children.', $path . '/params', $id, 'params_not_allowed');
		}
		if ($type instanceof AbstractComposite && $childSpecs === null && !$linked) {
			$params = $spec['params'] ?? [];
			$schema = $type->paramsSchema();
			if (!is_array($params)) {
				$errors[] = Errors::item('trl_validation_failed', 'params must be an object.', $path . '/params', $id, 'type');
			} else {
				$problems = $this->schemas->check($params, $schema);
				foreach ($problems as $e) {
					$errors[] = Errors::item('trl_validation_failed', $e['message'], $path . '/params' . $e['path'], $id, $e['keyword'], $e['allowed']);
				}
				if ($problems === []) {
					$bp = $type->blueprint($params, $this->env($doc));
					foreach ((array) ($bp['root'] ?? []) as $k => $v) {
						if (!in_array($k, ['content', 'props', 'tag', 'attrs', 'classes'], true) || $v === [] || $v === null) {
							continue;
						}
						$node[$k] = is_array($v) && is_array($node[$k] ?? null) ? array_replace($v, $node[$k]) : ($node[$k] ?? $v);
					}
					$childSpecs = array_values(array_filter((array) ($bp['children'] ?? [])));
				}
			}
		}
		$nodes = [];
		$children = [];
		if (is_array($childSpecs)) {
			foreach (array_values($childSpecs) as $i => $cs) {
				if (!is_array($cs) || ($cs !== [] && array_is_list($cs)) || $cs === []) {
					$errors[] = Errors::item('trl_validation_failed', 'Children of a new node are node objects (nested), not ids.', $path . '/children/' . $i, $id, 'child_not_object');
					continue;
				}
				[$cid, $cnodes] = $this->build($doc, $cs, $id, $ids, $path . '/children/' . $i, $errors, $depth + 1, $id);
				if ($cid !== null) {
					$children[] = $cid;
					$nodes += $cnodes;
				}
			}
		} elseif ($childSpecs !== null) {
			$errors[] = Errors::item('trl_validation_failed', 'children must be a list of node objects.', $path . '/children', $id, 'type');
		}
		if ($children !== []) {
			$node['children'] = $children;
		}
		return [$id, [$id => $node] + $nodes];
	}

	// ---------------------------------------------------------------- structure helpers

	/** Insert a child into a parent's children at $index (null — at the end; clamped). */
	public static function insertChild(array $nodes, string $parentId, string $childId, ?int $index): array
	{
		$children = Tree::childIds($nodes, $parentId);
		$children = array_values(array_filter($children, static fn (string $c): bool => $c !== $childId));
		$index = $index === null ? count($children) : max(0, min(count($children), $index));
		array_splice($children, $index, 0, [$childId]);
		$nodes[$parentId]['children'] = $children;
		$nodes[$childId]['parent'] = $parentId;
		return self::syncOrder($nodes, $parentId);
	}

	public static function detach(array $nodes, string $id): array
	{
		$pm = Tree::parentMap($nodes);
		if (isset($pm[$id])) {
			$p = $pm[$id];
			$nodes[$p]['children'] = array_values(array_filter(Tree::childIds($nodes, $p), static fn (string $c): bool => $c !== $id));
			if ($nodes[$p]['children'] === []) {
				unset($nodes[$p]['children']);
			}
			$nodes = self::syncOrder($nodes, $p);
		}
		return $nodes;
	}

	/** Keep "order" mirrors of the children of a parent consistent (only where the agent uses them). */
	public static function syncOrder(array $nodes, string $parentId): array
	{
		foreach (Tree::childIds($nodes, $parentId) as $i => $c) {
			if (array_key_exists('order', $nodes[$c])) {
				$nodes[$c]['order'] = $i;
			}
		}
		return $nodes;
	}

	/** @return list<string> html ids (anchors, attrs.id) used by nodes */
	private static function htmlIds(array $nodes): array
	{
		$out = [];
		foreach ($nodes as $n) {
			foreach ([$n['anchor'] ?? null, $n['attrs']['id'] ?? null] as $h) {
				if (is_string($h) && $h !== '') {
					$out[$h] = true;
				}
			}
		}
		return array_keys($out);
	}

	/**
	 * Copy of a subtree for another place (same or another landing): new node ids unique in the target,
	 * new anchors/element ids unique on the target page, internal references (children, parent,
	 * props.opens, aria-* id references) remapped.
	 *
	 * @return array{0: string, 1: array<string, array>, 2: array<string, string>} new root id, nodes, id map
	 */
	public function cloneSubtree(array $src, string $rootId, array $target, ?string $newParent, ?string $forceRootId = null): array
	{
		$ids = new IdFactory(array_keys($target));
		$order = [$rootId, ...Tree::descendants($src, $rootId)];
		$map = [];
		if ($forceRootId !== null) {
			if (!$ids->claim($forceRootId)) {
				throw TrlException::of('trl_components_id_conflict', "Node id \"{$forceRootId}\" is already used in the target landing.", '/id', $forceRootId, 'id_taken');
			}
			$map[$rootId] = $forceRootId;
		}
		foreach ($order as $old) {
			$map[$old] ??= $ids->make($old);
		}
		$used = array_fill_keys(self::htmlIds($target), true);
		$anchorMap = [];
		$uniqueHtml = static function (string $h) use (&$used): string {
			$stem = (string) preg_replace('/-\d+$/', '', $h);
			$cand = $h;
			for ($i = 2; isset($used[$cand]); $i++) {
				$cand = substr($stem, 0, 90) . '-' . $i;
			}
			$used[$cand] = true;
			return $cand;
		};
		$pm = Tree::parentMap($src);
		$out = [];
		foreach ($order as $old) {
			$n = $src[$old];
			$n['id'] = $map[$old];
			if ($old === $rootId) {
				unset($n['order']);
				if ($newParent !== null) {
					$n['parent'] = $newParent;
				} else {
					unset($n['parent']);
				}
			} elseif (isset($pm[$old], $map[$pm[$old]])) {
				$n['parent'] = $map[$pm[$old]];
			}
			if (isset($n['children']) && is_array($n['children'])) {
				$n['children'] = array_values(array_map(static fn ($c) => is_string($c) && isset($map[$c]) ? $map[$c] : $c, array_filter($n['children'], static fn ($c): bool => is_string($c) && isset($src[$c]))));
			}
			foreach (['anchor' => null, 'attrs' => 'id'] as $field => $sub) {
				$h = $sub === null ? ($n[$field] ?? null) : ($n[$field][$sub] ?? null);
				if (is_string($h) && $h !== '') {
					$new = $anchorMap[$h] ?? $uniqueHtml($h);
					$anchorMap[$h] = $new;
					if ($sub === null) {
						$n[$field] = $new;
					} else {
						$n[$field][$sub] = $new;
					}
				}
			}
			$out[$map[$old]] = $n;
		}
		foreach ($out as $id => $n) {
			if (is_string($n['props']['opens'] ?? null) && isset($map[$n['props']['opens']])) {
				$out[$id]['props']['opens'] = $map[$n['props']['opens']];
			}
			foreach (self::ID_REF_ATTRS as $a) {
				if (is_string($n['attrs'][$a] ?? null)) {
					$tokens = preg_split('/\s+/', trim($n['attrs'][$a])) ?: [];
					$out[$id]['attrs'][$a] = implode(' ', array_map(static fn (string $t): string => $anchorMap[$t] ?? $t, $tokens));
				}
			}
		}
		return [$map[$rootId], $out, $map];
	}

	private static function result(array $doc, string $id, array $extra = []): array
	{
		return $extra + ['doc' => $doc, 'id' => $id, 'created' => [], 'deleted' => [], 'id_map' => [], 'warnings' => []];
	}

	private function requireParent(array $nodes, mixed $parent, string $path): string
	{
		if (!is_string($parent) || !is_array($nodes[$parent] ?? null)) {
			throw TrlException::of('trl_validation_failed', 'Parent node not found.', $path, is_string($parent) ? $parent : null, 'parent_not_found');
		}
		$type = $this->registry->get((string) ($nodes[$parent]['type'] ?? ''));
		if ($type instanceof AbstractType && $type->childrenRule($nodes[$parent]) === AbstractType::CHILDREN_NONE) {
			throw TrlException::of('trl_components_content_model', 'Type "' . (string) $nodes[$parent]['type'] . '" has no children.', $path, $parent, 'children_not_allowed');
		}
		return $parent;
	}

	private static function index(mixed $index, string $path): ?int
	{
		if ($index === null) {
			return null;
		}
		if (!is_int($index) || $index < 0) {
			throw TrlException::of('trl_validation_failed', 'index must be a non-negative integer (position among the children).', $path, null, 'bad_index');
		}
		return $index;
	}

	// ---------------------------------------------------------------- operations

	/** Create a node (or a whole nested subtree, or an expanded composite) under a parent. */
	public function create(array $doc, array $args, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$parent = $this->requireParent($nodes, $args['parent'] ?? self::root($doc), $path . '/parent');
		$index = self::index($args['index'] ?? null, $path . '/index');
		$spec = $args['node'] ?? null;
		if (!is_array($spec) || ($spec !== [] && array_is_list($spec))) {
			throw TrlException::of('trl_validation_failed', '"node" (the node to create) is required.', $path . '/node', null, 'required');
		}
		$errors = [];
		[$id, $new] = $this->build($doc, $spec, $parent, new IdFactory(array_keys($nodes)), $path . '/node', $errors);
		if ($errors !== [] || $id === null) {
			throw TrlException::validation($errors);
		}
		$nodes += $new;
		$doc['tree']['nodes'] = self::insertChild($nodes, $parent, $id, $index);
		return self::result($doc, $id, ['created' => array_keys($new)]);
	}

	/**
	 * Full replacement of a node (PUT): every own field is replaced; "children" — absent: kept;
	 * list of ids: a new order of the same children; list of node objects (or params of a composite):
	 * a new subtree replaces the old one.
	 */
	public function replace(array $doc, string $id, array $spec, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$old = $this->node($doc, $id);
		if (array_key_exists('id', $spec) && $spec['id'] !== $id) {
			throw TrlException::of('trl_validation_failed', 'Node id is immutable.', $path . '/id', $id, 'immutable');
		}
		unset($spec['parent'], $spec['order']);
		$spec['type'] ??= $old['type'] ?? null;
		$spec['id'] = $id;
		$current = Tree::childIds($nodes, $id);
		$children = $spec['children'] ?? null;
		$type = $this->registry->get((string) $spec['type']);
		$replaceSubtree = (is_array($children) && $children !== [] && !self::allStrings($children))
			|| ($children === null && $type instanceof AbstractComposite && array_key_exists('params', $spec))
			|| $children === [];
		$deleted = [];
		if ($replaceSubtree) {
			$deleted = Tree::descendants($nodes, $id);
			foreach ($deleted as $d) {
				unset($nodes[$d]);
			}
			unset($nodes[$id]['children']);
		} elseif (is_array($children)) {
			$sorted = $children;
			sort($sorted);
			$cur = $current;
			sort($cur);
			if ($sorted !== $cur) {
				throw TrlException::of('trl_validation_failed', 'children as ids must be the same children in a new order; to add or remove nodes use create, delete or move — or send node objects to replace the subtree.', $path . '/children', $id, 'children_mismatch', $current);
			}
			$spec['children'] = [];
		} else {
			$spec['children'] = [];
		}
		$ids = new IdFactory(array_keys(array_diff_key($nodes, [$id => true])));
		$errors = [];
		$parent = Tree::parentMap($nodes)[$id] ?? null;
		[, $new] = $this->build($doc, $spec, $parent, $ids, $path, $errors);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$created = array_values(array_diff(array_keys($new), [$id]));
		if (!$replaceSubtree) {
			$keep = is_array($children) ? $children : $current;
			if ($keep !== []) {
				$new[$id]['children'] = array_values($keep);
			}
		}
		if (array_key_exists('order', $old)) {
			$new[$id]['order'] = $old['order'];
		}
		if ($parent === null) {
			unset($new[$id]['parent']);
		}
		foreach ($new as $nid => $n) {
			$nodes[$nid] = $n;
		}
		$nodes = self::syncOrder($nodes, $id);
		$doc['tree']['nodes'] = $nodes;
		return self::result($doc, $id, ['created' => $created, 'deleted' => array_values(array_diff($deleted, array_keys($new)))]);
	}

	/**
	 * Partial change of a node: JSON Patch (paths relative to the node, e.g. /content/text) or JSON
	 * Merge Patch of the node object. id and parent are immutable here (move changes the parent);
	 * children may only be reordered.
	 */
	public function patch(array $doc, string $id, array $patch, bool $jsonPatch, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$old = $this->node($doc, $id);
		$new = $jsonPatch ? JsonPatch::apply($old, $patch) : JsonPatch::merge($old, $patch);
		if (($new['id'] ?? null) !== $id) {
			throw TrlException::of('trl_validation_failed', 'Node id is immutable.', $path . '/id', $id, 'immutable');
		}
		if (($new['parent'] ?? null) !== ($old['parent'] ?? null)) {
			throw TrlException::of('trl_validation_failed', 'The parent is changed by the move operation (POST …/components/{id}/move).', $path . '/parent', $id, 'use_move');
		}
		$a = Tree::childIds($nodes, $id);
		$b = is_array($new['children'] ?? null) ? array_values($new['children']) : [];
		$sa = $a;
		$sb = $b;
		sort($sa);
		sort($sb);
		if ($sa !== $sb) {
			throw TrlException::of('trl_validation_failed', 'children can only be reordered here; add, remove or move nodes with the component operations.', $path . '/children', $id, 'children_mismatch', $a);
		}
		$nodes[$id] = $new;
		$doc['tree']['nodes'] = self::syncOrder($nodes, $id);
		return self::result($doc, $id);
	}

	/** Change the parent and/or the position (index in the parent's children after the move). */
	public function move(array $doc, string $id, mixed $parent, mixed $index, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$this->node($doc, $id);
		if ($id === self::root($doc)) {
			throw TrlException::of('trl_validation_failed', 'The root cannot be moved.', $path, $id, 'root_locked');
		}
		$pm = Tree::parentMap($nodes);
		$parent = $this->requireParent($nodes, $parent ?? ($pm[$id] ?? null), $path . '/parent');
		if ($parent === $id || in_array($parent, Tree::descendants($nodes, $id), true)) {
			throw TrlException::of('trl_validation_failed', 'A node cannot be moved into itself or its descendants.', $path . '/parent', $id, 'cycle');
		}
		$index = self::index($index, $path . '/index');
		$nodes = self::detach($nodes, $id);
		$doc['tree']['nodes'] = self::insertChild($nodes, $parent, $id, $index);
		return self::result($doc, $id);
	}

	/** Duplicate a node with its subtree (new ids); by default right after the original. */
	public function duplicate(array $doc, string $id, mixed $parent = null, mixed $index = null, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$this->node($doc, $id);
		if ($id === self::root($doc)) {
			throw TrlException::of('trl_validation_failed', 'The root cannot be duplicated.', $path, $id, 'root_locked');
		}
		$pm = Tree::parentMap($nodes);
		$parent = $this->requireParent($nodes, $parent ?? $pm[$id] ?? null, $path . '/parent');
		$index = self::index($index, $path . '/index');
		if ($index === null && $parent === ($pm[$id] ?? null)) {
			$index = (int) Tree::indexOf($nodes, $parent, $id) + 1;
		}
		[$newRoot, $new, $map] = $this->cloneSubtree($nodes, $id, $nodes, $parent);
		$nodes += $new;
		$doc['tree']['nodes'] = self::insertChild($nodes, $parent, $newRoot, $index);
		// the actions stay shared with the original: one that targets a copied node keeps acting on the original
		[$doc, $warnings] = self::retarget($doc, $new, $map, []);
		return self::result($doc, $newRoot, ['created' => array_keys($new), 'id_map' => $map, 'warnings' => $warnings]);
	}

	/** Delete a node with its subtree. */
	public function delete(array $doc, string $id, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$this->node($doc, $id);
		if ($id === self::root($doc)) {
			throw TrlException::of('trl_validation_failed', 'The root cannot be deleted.', $path, $id, 'root_locked');
		}
		$gone = [$id, ...Tree::descendants($nodes, $id)];
		$nodes = self::detach($nodes, $id);
		foreach ($gone as $g) {
			unset($nodes[$g]);
		}
		$doc['tree']['nodes'] = $nodes;
		return self::result($doc, $id, ['deleted' => $gone]);
	}

	/** Wrap sibling nodes into a new container node (default {type: group, tag: div}) at the place of the first one. */
	public function group(array $doc, mixed $ids, mixed $spec, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		if (!is_array($ids) || $ids === [] || !self::allStrings($ids)) {
			throw TrlException::of('trl_validation_failed', '"nodes" — list of sibling node ids to group.', $path . '/nodes', null, 'required');
		}
		$ids = array_values(array_unique($ids));
		$pm = Tree::parentMap($nodes);
		$parent = null;
		foreach ($ids as $i => $nid) {
			$this->node($doc, $nid, $path . '/nodes/' . $i);
			if ($nid === self::root($doc)) {
				throw TrlException::of('trl_validation_failed', 'The root cannot be grouped.', $path . '/nodes/' . $i, $nid, 'root_locked');
			}
			$parent ??= $pm[$nid] ?? null;
			if (($pm[$nid] ?? null) !== $parent) {
				throw TrlException::of('trl_validation_failed', 'Only siblings (nodes of one parent) can be grouped.', $path . '/nodes/' . $i, $nid, 'not_siblings', [$parent]);
			}
		}
		$spec = is_array($spec) && $spec !== [] ? $spec : ['type' => 'group', 'tag' => 'div'];
		$type = $this->registry->get((string) ($spec['type'] ?? ''));
		if ($type instanceof AbstractComposite || ($type instanceof AbstractType && $type->childrenRule($spec) === AbstractType::CHILDREN_NONE)) {
			throw TrlException::of('trl_validation_failed', 'The group node must be a base container type (group, section, container, row, column, grid, link…).', $path . '/node/type', null, 'not_container');
		}
		$siblings = Tree::childIds($nodes, (string) $parent);
		usort($ids, static fn (string $a, string $b): int => array_search($a, $siblings, true) <=> array_search($b, $siblings, true));
		$first = (int) array_search($ids[0], $siblings, true);
		$errors = [];
		unset($spec['children']);
		[$gid, $new] = $this->build($doc, $spec + ['children' => []], (string) $parent, new IdFactory(array_keys($nodes)), $path . '/node', $errors);
		if ($errors !== [] || $gid === null) {
			throw TrlException::validation($errors);
		}
		foreach ($ids as $nid) {
			$nodes = self::detach($nodes, $nid);
		}
		$nodes += $new;
		$nodes[$gid]['children'] = $ids;
		foreach ($ids as $nid) {
			$nodes[$nid]['parent'] = $gid;
		}
		$nodes = self::syncOrder($nodes, $gid);
		$doc['tree']['nodes'] = self::insertChild($nodes, (string) $parent, $gid, $first);
		return self::result($doc, $gid, ['created' => [$gid]]);
	}

	/** Replace a node by its children (in its place). */
	public function ungroup(array $doc, string $id, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$this->node($doc, $id);
		if ($id === self::root($doc)) {
			throw TrlException::of('trl_validation_failed', 'The root cannot be ungrouped.', $path, $id, 'root_locked');
		}
		$parent = Tree::parentMap($nodes)[$id] ?? null;
		if ($parent === null) {
			throw TrlException::of('trl_components_invalid_tree', 'The node is not attached to a parent.', $path, $id, 'orphan');
		}
		$children = Tree::childIds($nodes, $id);
		$siblings = Tree::childIds($nodes, $parent);
		$pos = (int) array_search($id, $siblings, true);
		array_splice($siblings, $pos, 1, $children);
		$nodes[$parent]['children'] = $siblings;
		foreach ($children as $c) {
			$nodes[$c]['parent'] = $parent;
		}
		unset($nodes[$id]);
		if ($siblings === []) {
			unset($nodes[$parent]['children']);
		}
		$doc['tree']['nodes'] = self::syncOrder($nodes, $parent);
		return self::result($doc, $parent, ['deleted' => [$id], 'moved' => $children]);
	}

	/**
	 * Copy a subtree from a source document into a target document (new ids unique in the target).
	 * Missing actions/events of the target: copied from the source sections when $copyRefs, else warnings.
	 */
	public function copyInto(array $src, string $id, array $target, mixed $parent, mixed $index, bool $copyRefs, string $path = ''): array
	{
		$this->node($src, $id);
		$tnodes = self::nodes($target);
		$parent = $this->requireParent($tnodes, $parent ?? self::root($target), $path . '/parent');
		$index = self::index($index, $path . '/index');
		[$newRoot, $new, $map] = $this->cloneSubtree(self::nodes($src), $id, $tnodes, $parent);
		$tnodes += $new;
		$target['tree']['nodes'] = self::insertChild($tnodes, $parent, $newRoot, $index);
		$warnings = [];
		$fresh = [];
		foreach (['actions', 'events'] as $section) {
			$refs = [];
			foreach ($new as $n) {
				foreach (Kit::idList($n[$section] ?? []) as $r) {
					$refs[$r] = true;
				}
			}
			foreach (array_keys($refs) as $r) {
				if (is_array($target[$section] ?? null) && array_key_exists($r, $target[$section])) {
					continue;
				}
				if ($copyRefs && is_array($src[$section] ?? null) && array_key_exists($r, $src[$section]) && is_array($target[$section] ?? null)) {
					$target[$section][$r] = $src[$section][$r];
					if ($section === 'actions') {
						$fresh[$r] = true;
					}
					continue;
				}
				$warnings[] = Errors::item('trl_components_missing_reference', ucfirst(rtrim($section, 's')) . " \"{$r}\" used by the copied nodes is not defined in the target landing" . ($copyRefs ? ' (not found in the source either)' : ' (send copy_refs: true to copy it)') . '.', '/' . $section . '/' . Kit::esc($r), $r, 'missing_' . rtrim($section, 's'));
			}
		}
		[$target, $more] = self::retarget($target, $new, $map, $fresh);
		return self::result($target, $newRoot, ['created' => array_keys($new), 'id_map' => $map, 'warnings' => [...$warnings, ...$more]]);
	}

	/**
	 * show / hide / toggle actions bound to copied nodes whose target was copied too under another id ($map): an
	 * action copied into $doc by this operation ($fresh) is re-pointed to the copy; one shared with other nodes
	 * keeps its target — a warning (the copy would act on the original node). Shared actions ({"ref"}) without an
	 * own "target" are left as they are.
	 *
	 * @param array<string, array> $new copied nodes
	 * @param array<string, string> $map old id => new id
	 * @param array<string, true> $fresh ids of actions copied into $doc now
	 * @return array{0: array, 1: list<array>}
	 */
	private static function retarget(array $doc, array $new, array $map, array $fresh): array
	{
		$warnings = [];
		$seen = [];
		foreach ($new as $n) {
			foreach (Kit::idList($n['actions'] ?? []) as $aid) {
				if (isset($seen[$aid])) {
					continue;
				}
				$seen[$aid] = true;
				$a = $doc['actions'][$aid] ?? null;
				$old = is_array($a) ? ($a['target'] ?? null) : null;
				if (!is_string($old) || !in_array($a['type'] ?? null, self::NODE_TARGET_ACTIONS, true) || !isset($map[$old]) || $map[$old] === $old) {
					continue;
				}
				if (isset($fresh[$aid])) {
					$doc['actions'][$aid]['target'] = $map[$old];
					continue;
				}
				$warnings[] = Errors::item('trl_components_action_target_shared', "Action \"{$aid}\" of the copied nodes targets node \"{$old}\", copied as \"{$map[$old]}\": the action is shared with the original and still acts on \"{$old}\" (bind the copy to its own action).", '/actions/' . Kit::esc($aid) . '/target', $aid, 'target_not_copied');
			}
		}
		return [$doc, $warnings];
	}

	// ---------------------------------------------------------------- library

	/**
	 * Payload of a "component" resource from one node or several sibling nodes (a group: wrapped in a
	 * group root). Node ids are kept (they are local to the resource).
	 */
	public function payload(array $doc, array $ids, array $args, ?string $landingId, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		if ($ids === [] || !self::allStrings($ids)) {
			throw TrlException::of('trl_validation_failed', 'Nothing to save.', $path . '/nodes', null, 'required');
		}
		$pm = Tree::parentMap($nodes);
		foreach ($ids as $i => $nid) {
			$this->node($doc, $nid, $path . '/nodes/' . $i);
			if ($nid === self::root($doc)) {
				throw TrlException::of('trl_validation_failed', 'The page root cannot be saved as a component.', $path . '/nodes/' . $i, $nid, 'root_locked');
			}
			if (($pm[$nid] ?? null) !== ($pm[$ids[0]] ?? null)) {
				throw TrlException::of('trl_validation_failed', 'A group of components is saved from sibling nodes.', $path . '/nodes/' . $i, $nid, 'not_siblings');
			}
		}
		$siblings = Tree::childIds($nodes, (string) ($pm[$ids[0]] ?? ''));
		usort($ids, static fn (string $a, string $b): int => array_search($a, $siblings, true) <=> array_search($b, $siblings, true));
		$local = [];
		foreach ($ids as $nid) {
			foreach ([$nid, ...Tree::descendants($nodes, $nid)] as $d) {
				$local[$d] = $nodes[$d];
			}
		}
		if (count($ids) === 1) {
			$root = $ids[0];
			unset($local[$root]['parent'], $local[$root]['order']);
		} else {
			$root = (new IdFactory(array_keys($local)))->make('group');
			foreach ($ids as $nid) {
				$local[$nid]['parent'] = $root;
				unset($local[$nid]['order']);
			}
			$local = [$root => ['id' => $root, 'type' => 'group', 'tag' => 'div', 'children' => $ids]] + $local;
		}
		$payload = ['root' => $root, 'nodes' => $local];
		foreach (['title', 'description'] as $k) {
			if (is_string($args[$k] ?? null) && $args[$k] !== '') {
				$payload[$k] = $args[$k];
			}
		}
		$payload['title'] ??= (string) ($nodes[$ids[0]]['name'] ?? $nodes[$ids[0]]['type'] ?? 'component');
		if (is_array($args['params'] ?? null) && $args['params'] !== []) {
			$payload['params'] = $args['params'];
		}
		$payload['source'] = ['landing_id' => $landingId, 'nodes' => $ids, 'at' => gmdate('c')];
		return $payload;
	}

	/** Insert a library component as an independent copy (parameters substituted now). */
	public function insertCopy(array $doc, array $resource, array $args, string $path = ''): array
	{
		$payload = is_array($resource['payload'] ?? null) ? $resource['payload'] : [];
		[$root, $local] = self::payloadTree($payload, (string) ($resource['id'] ?? ''), $path);
		$v = Params::values(is_array($payload['params'] ?? null) ? $payload['params'] : [], is_array($args['params'] ?? null) ? $args['params'] : []);
		if ($v['missing'] !== []) {
			throw TrlException::validation(array_map(static fn (string $m): array => Errors::item('trl_validation_failed', "Required parameter \"{$m}\" of the component has no value.", $path . '/params/' . Kit::esc($m), (string) ($resource['id'] ?? ''), 'param_missing'), $v['missing']));
		}
		$local = Params::apply($local, $v['values']);
		$nodes = self::nodes($doc);
		$parent = $this->requireParent($nodes, $args['parent'] ?? self::root($doc), $path . '/parent');
		$index = self::index($args['index'] ?? null, $path . '/index');
		$force = is_string($args['id'] ?? null) ? $args['id'] : null;
		[$newRoot, $new, $map] = $this->cloneSubtree($local, $root, $nodes, $parent, $force);
		$new[$newRoot]['library'] = ['ref' => (string) $resource['id'], 'mode' => 'copy'];
		$nodes += $new;
		$doc['tree']['nodes'] = self::insertChild($nodes, $parent, $newRoot, $index);
		$warnings = array_map(static fn (string $u): array => Errors::item('trl_components_unknown_param', "The component has no parameter \"{$u}\".", $path . '/params/' . Kit::esc($u), null, 'unknown_param'), $v['unknown']);
		[$doc, $more] = self::retarget($doc, $new, $map, []);
		return self::result($doc, $newRoot, ['created' => array_keys($new), 'id_map' => $map, 'warnings' => [...$warnings, ...$more]]);
	}

	/**
	 * Insert a linked instance (central management): a node with library {ref, mode: linked, params,
	 * overrides}; the resolver expands it from the resource on every render (revision pinned in
	 * uses.resources when $args.pin_revision is given).
	 */
	public function insertLinked(array $doc, array $resource, array $args, string $path = ''): array
	{
		$payload = is_array($resource['payload'] ?? null) ? $resource['payload'] : [];
		[$root, $local] = self::payloadTree($payload, (string) ($resource['id'] ?? ''), $path);
		$nodes = self::nodes($doc);
		$parent = $this->requireParent($nodes, $args['parent'] ?? self::root($doc), $path . '/parent');
		$index = self::index($args['index'] ?? null, $path . '/index');
		$ids = new IdFactory(array_keys($nodes));
		if (is_string($args['id'] ?? null)) {
			if (!$ids->claim($args['id'])) {
				throw TrlException::of('trl_components_id_conflict', "Node id \"{$args['id']}\" is already used in this landing.", $path . '/id', $args['id'], 'id_taken');
			}
			$id = $args['id'];
		} else {
			$id = $ids->make($root);
		}
		$library = ['ref' => (string) $resource['id'], 'mode' => 'linked'];
		if (is_array($args['params'] ?? null) && $args['params'] !== []) {
			$library['params'] = $args['params'];
		}
		if (is_array($args['overrides'] ?? null) && $args['overrides'] !== []) {
			$library['overrides'] = $args['overrides'];
		}
		$node = ['id' => $id, 'type' => (string) ($local[$root]['type'] ?? 'group'), 'parent' => $parent, 'library' => $library];
		if (is_string($args['name'] ?? null) && $args['name'] !== '') {
			$node['name'] = $args['name'];
		}
		$nodes[$id] = $node;
		$doc['tree']['nodes'] = self::insertChild($nodes, $parent, $id, $index);
		if (is_int($args['pin_revision'] ?? null)) {
			$doc['uses']['resources'][(string) $resource['id']] = ['revision' => $args['pin_revision']];
		}
		$warnings = [];
		$defs = is_array($payload['params'] ?? null) ? $payload['params'] : [];
		$v = Params::values($defs, $library['params'] ?? []);
		foreach ($v['missing'] as $m) {
			$warnings[] = Errors::item('trl_components_param_missing', "Required parameter \"{$m}\" has no value: the page will report an error until it is set (library.params).", $path . '/params/' . Kit::esc($m), $id, 'param_missing');
		}
		return self::result($doc, $id, ['created' => [$id], 'warnings' => $warnings]);
	}

	/** Replace saved nodes with one linked instance of the new resource (save-to-library with replace). */
	public function replaceWithInstance(array $doc, array $ids, array $resource, string $path = ''): array
	{
		$nodes = self::nodes($doc);
		$pm = Tree::parentMap($nodes);
		$parent = (string) $pm[$ids[0]];
		$siblings = Tree::childIds($nodes, $parent);
		$positions = array_map(static fn (string $i): int => (int) array_search($i, $siblings, true), $ids);
		$index = min($positions);
		$deleted = [];
		foreach ($ids as $nid) {
			$r = $this->delete($doc, $nid, $path);
			$doc = $r['doc'];
			$deleted = [...$deleted, ...$r['deleted']];
		}
		$args = ['parent' => $parent, 'index' => $index];
		if (count($ids) === 1) {
			$args['id'] = $ids[0];
		}
		$r = $this->insertLinked($doc, $resource, $args, $path);
		$r['deleted'] = array_values(array_diff($deleted, [$r['id']]));
		return $r;
	}

	/** @return array{0: string, 1: array<string, array>} */
	private static function payloadTree(array $payload, string $ref, string $path): array
	{
		$root = $payload['root'] ?? null;
		$local = $payload['nodes'] ?? null;
		if (!is_string($root) || !is_array($local) || !is_array($local[$root] ?? null)) {
			throw TrlException::of('trl_components_library_invalid', "Library component {$ref} has no root node (payload.root, payload.nodes).", $path . '/ref', $ref, 'library_invalid');
		}
		return [$root, $local];
	}

	private static function allStrings(array $a): bool
	{
		foreach ($a as $v) {
			if (!is_string($v)) {
				return false;
			}
		}
		return true;
	}
}
