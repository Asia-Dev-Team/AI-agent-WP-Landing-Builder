<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Tree;

use AsiaDevTeam\LandingBuilder\Components\ComponentRegistry;
use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;

/**
 * Integrity of the component tree — blocking errors on save, through
 * the filter trl_validate_document: one root; parent/children consistent; every node attached
 * once; no cycles; depth limit; known types; children allowed by the type; HTML content model
 * (li in lists, summary first in details, figcaption in figure, dt/dd in dl, no block content in
 * phrasing elements, no interactive content inside links and buttons); required roles of
 * composite components; unique anchors/element ids; unsafe HTML/SVG, disallowed URLs and embed
 * sources. JSON Schema of the nodes is checked by the document schema (data module).
 */
final class TreeValidator
{
	private const CODE = 'trl_components_invalid_tree';
	private const MODEL = 'trl_components_content_model';
	private const INTERACTIVE_TAGS = ['a', 'button', 'iframe', 'details', 'summary', 'video', 'select', 'textarea', 'input', 'label', 'embed', 'object'];

	public function __construct(private readonly ComponentRegistry $registry, private readonly int $maxNodes = 5000, private readonly int $maxDepth = 48)
	{
	}

	/** Filter trl_validate_document: (array $errors, array $document, ?string $landingId) → errors. */
	public function filter(mixed $errors, mixed $document = null, mixed $landingId = null): array
	{
		$errors = is_array($errors) ? $errors : [];
		if (!is_array($document) || !array_key_exists('tree', $document)) {
			return $errors;
		}
		return array_merge($errors, $this->validate($document['tree'], $document, '/tree'));
	}

	/**
	 * @param bool $subtree library payload: the root may name a parent outside
	 * @param bool $computed computed state (linked components expanded: ids "<instance>__<id>" may be longer)
	 * @return list<array> Errors::item()
	 */
	public function validate(mixed $tree, array $doc, string $base = '/tree', bool $subtree = false, bool $computed = false): array
	{
		if (!is_array($tree)) {
			return [Errors::item(self::CODE, 'The tree must be an object {root, nodes}.', $base, null, 'not_object')];
		}
		$root = $tree['root'] ?? null;
		$nodes = $tree['nodes'] ?? null;
		if (!is_string($root) || !is_array($nodes) || ($nodes !== [] && array_is_list($nodes))) {
			return [Errors::item(self::CODE, 'The tree needs "root" (node id) and "nodes" (object id → node).', $base, null, 'bad_shape')];
		}
		$p = static fn (string $id, string $suffix = ''): string => $base . '/nodes/' . Kit::esc($id) . $suffix;
		$errors = [];
		if (count($nodes) > $this->maxNodes) {
			return [Errors::item(self::CODE, "Too many nodes (max {$this->maxNodes}).", $base . '/nodes', null, 'too_many_nodes', [$this->maxNodes])];
		}
		if (!isset($nodes[$root]) || !is_array($nodes[$root])) {
			return [Errors::item(self::CODE, "Root node \"{$root}\" is not in nodes.", $base . '/root', $root, 'root_missing')];
		}

		// 1. children lists: existing ids, one parent per node, the root is nobody's child
		$parentOf = [];
		foreach ($nodes as $id => $n) {
			$id = (string) $id;
			if (!$computed && !Ids::isNodeId($id)) {
				$errors[] = Errors::item(self::CODE, "Invalid node id \"{$id}\" (expected ^[a-z][a-z0-9_-]{0,63}$).", $p($id), $id, 'bad_id');
			}
			if (!is_array($n)) {
				$errors[] = Errors::item(self::CODE, 'A node must be an object.', $p($id), $id, 'not_object');
				continue;
			}
			if (isset($n['id']) && $n['id'] !== $id) {
				$errors[] = Errors::item(self::CODE, "Node id \"" . (is_scalar($n['id']) ? (string) $n['id'] : '?') . "\" differs from its key \"{$id}\".", $p($id, '/id'), $id, 'id_mismatch', [$id]);
			}
			$children = $n['children'] ?? [];
			if (!is_array($children) || ($children !== [] && !array_is_list($children))) {
				$errors[] = Errors::item(self::CODE, 'children must be a list of node ids.', $p($id, '/children'), $id, 'bad_children');
				continue;
			}
			$seen = [];
			foreach ($children as $i => $c) {
				$cp = $p($id, '/children/' . $i);
				if (!is_string($c)) {
					$errors[] = Errors::item(self::CODE, 'Child id must be a string.', $cp, $id, 'bad_child');
				} elseif (isset($seen[$c])) {
					$errors[] = Errors::item(self::CODE, "Child \"{$c}\" is listed twice.", $cp, $c, 'duplicate_child');
				} elseif (!isset($nodes[$c])) {
					$errors[] = Errors::item(self::CODE, "Child \"{$c}\" does not exist.", $cp, $c, 'missing_child');
				} elseif ($c === $root) {
					$errors[] = Errors::item(self::CODE, 'The root cannot be a child.', $cp, $c, 'root_as_child');
				} elseif ($c === $id) {
					$errors[] = Errors::item(self::CODE, 'A node cannot be its own child.', $cp, $c, 'self_child');
				} elseif (isset($parentOf[$c])) {
					$errors[] = Errors::item(self::CODE, "Node \"{$c}\" is a child of both \"{$parentOf[$c]}\" and \"{$id}\".", $cp, $c, 'multiple_parents', [$parentOf[$c]]);
				} else {
					$parentOf[$c] = $id;
				}
				if (is_string($c)) {
					$seen[$c] = true;
				}
			}
		}

		// 2. parent and order mirrors; orphans
		foreach ($nodes as $id => $n) {
			$id = (string) $id;
			if (!is_array($n)) {
				continue;
			}
			$parent = $n['parent'] ?? null;
			if ($id === $root) {
				if (!$subtree && $parent !== null) {
					$errors[] = Errors::item(self::CODE, 'The root has no parent.', $p($id, '/parent'), $id, 'root_has_parent');
				}
				continue;
			}
			if (!isset($parentOf[$id])) {
				$errors[] = Errors::item(self::CODE, "Node \"{$id}\" is not in the children of any node (orphan).", $p($id), $id, 'orphan', is_string($parent) ? [$parent] : null);
				continue;
			}
			if ($parent !== null && $parent !== $parentOf[$id]) {
				$errors[] = Errors::item(self::CODE, "parent is \"" . (is_scalar($parent) ? (string) $parent : '?') . "\" but the node is listed in the children of \"{$parentOf[$id]}\".", $p($id, '/parent'), $id, 'parent_mismatch', [$parentOf[$id]]);
			}
			if (array_key_exists('order', $n)) {
				$index = array_search($id, (array) $nodes[$parentOf[$id]]['children'], true);
				if ($n['order'] !== $index) {
					$errors[] = Errors::item(self::CODE, "order must equal the position in the parent's children ({$index}) — or be omitted.", $p($id, '/order'), $id, 'order_mismatch', [$index]);
				}
			}
		}

		// 3. reachability, cycles, depth; per node checks top-down
		$reached = [];
		$queue = [[$root, 0, null, null]]; // id, depth, interactive ancestor id, parent id
		$htmlIds = [];
		while ($queue !== []) {
			[$id, $depth, $interactive, $parentId] = array_shift($queue);
			if (isset($reached[$id])) {
				continue;
			}
			$reached[$id] = true;
			$n = $nodes[$id];
			if ($depth > $this->maxDepth) {
				$errors[] = Errors::item(self::CODE, "The tree is deeper than {$this->maxDepth} levels.", $p($id), $id, 'too_deep', [$this->maxDepth]);
				continue;
			}
			$type = $this->registry->get((string) ($n['type'] ?? ''));
			if ($type === null) {
				$errors[] = Errors::item('trl_components_unknown_type', 'Unknown component type "' . (is_scalar($n['type'] ?? null) ? (string) $n['type'] : '') . '".', $p($id, '/type'), $id, 'unknown_type', $this->registry->ids());
			}
			$tag = $type instanceof AbstractType ? $type->renderedTag($n) : (string) ($n['tag'] ?? 'div');
			$isInteractive = $type instanceof AbstractType && $type->interactive($n);
			if ($type instanceof AbstractType) {
				if (($n['type'] ?? '') === 'page' && $id !== $root) {
					$errors[] = Errors::item(self::MODEL, 'Type "page" is only for the root.', $p($id, '/type'), $id, 'page_not_root');
				}
				array_push($errors, ...$type->check($n, $p($id), $doc));
			}
			if ($interactive !== null && $isInteractive && $tag !== 'summary') {
				$errors[] = Errors::item(self::MODEL, "Interactive content (<{$tag}>) inside the link/button \"{$interactive}\" is not allowed.", $p($id), $id, 'nested_interactive', [$interactive]);
			}
			if ($type instanceof AbstractComposite && !self::linked($n)) {
				array_push($errors, ...$type->checkStructure($nodes, $id, $p($id)));
			}
			foreach ([$n['anchor'] ?? null, $n['attrs']['id'] ?? null] as $hid) {
				if (is_string($hid) && $hid !== '') {
					if (isset($htmlIds[$hid]) && $htmlIds[$hid] !== $id) {
						$errors[] = Errors::item('trl_components_duplicate_html_id', "Element id \"{$hid}\" is already used by node \"{$htmlIds[$hid]}\".", $p($id, isset($n['anchor']) && $n['anchor'] === $hid ? '/anchor' : '/attrs/id'), $id, 'duplicate_html_id', [$htmlIds[$hid]]);
					}
					$htmlIds[$hid] = $id;
				}
			}
			if (is_string($n['anchor'] ?? null) && is_string($n['attrs']['id'] ?? null) && $n['anchor'] !== $n['attrs']['id']) {
				$errors[] = Errors::item(self::CODE, 'anchor and attrs.id differ; set only one of them.', $p($id, '/attrs/id'), $id, 'anchor_id_conflict', [$n['anchor']]);
			}

			$childIds = Tree::childIds($nodes, $id);
			$rule = $type instanceof AbstractType ? $type->childrenRule($n) : AbstractType::CHILDREN_FLOW;
			if ($childIds !== [] && $rule === AbstractType::CHILDREN_NONE && !self::linked($n)) {
				$errors[] = Errors::item(self::MODEL, 'Type "' . (string) ($n['type'] ?? '') . '" has no children.', $p($id, '/children'), $id, 'children_not_allowed');
			}
			foreach ($childIds as $i => $cid) {
				$c = $nodes[$cid];
				if (!is_array($c)) {
					continue;
				}
				$ct = $this->registry->get((string) ($c['type'] ?? ''));
				$ctag = $ct instanceof AbstractType ? $ct->renderedTag($c) : (string) ($c['tag'] ?? 'div');
				array_push($errors, ...$this->contentModel($n, $tag, $rule, $c, $ctag, $i, count($childIds), $p($cid)));
				$queue[] = [$cid, $depth + 1, $interactive ?? ($isInteractive && in_array($tag, ['a', 'button'], true) ? $id : null), $id];
			}
		}
		foreach ($nodes as $id => $n) {
			$id = (string) $id;
			if (!isset($reached[$id]) && isset($parentOf[$id])) {
				$errors[] = Errors::item(self::CODE, "Node \"{$id}\" is not reachable from the root (cycle).", $p($id), $id, 'cycle');
			}
		}
		return $errors;
	}

	/** @return list<array> */
	private function contentModel(array $parent, string $ptag, string $rule, array $child, string $ctag, int $index, int $count, string $path): array
	{
		$id = (string) ($child['id'] ?? '');
		$out = [];
		$err = static function (string $msg, string $reason, ?array $allowed = null) use (&$out, $path, $id): void {
			$out[] = Errors::item(self::MODEL, $msg, $path, $id, $reason, $allowed);
		};
		$parentIsList = ($parent['type'] ?? '') === 'list';
		$headingInSummary = $ptag === 'summary' && preg_match('/^h[1-6]$/', $ctag) === 1;
		if ($rule === AbstractType::CHILDREN_PHRASING && !in_array($ctag, Html::PHRASING, true) && !$headingInSummary) {
			$err("<{$ctag}> cannot be inside <{$ptag}> (only inline content).", 'block_in_phrasing', Html::PHRASING);
		}
		if ($ctag === 'li' && !in_array($ptag, ['ul', 'ol', 'menu'], true) && !$parentIsList) {
			$err('<li> must be a child of a list (ul, ol, menu, or the list component).', 'li_outside_list');
		}
		if (in_array($ptag, ['ul', 'ol', 'menu'], true) && !$parentIsList && $ctag !== 'li') {
			$err("Children of <{$ptag}> must have the tag li.", 'list_child_not_li', ['li']);
		}
		if ($ctag === 'summary' && ($ptag !== 'details' || $index !== 0)) {
			$err('<summary> must be the first child of <details>.', 'summary_position');
		}
		if ($ctag === 'figcaption' && ($ptag !== 'figure' || ($index !== 0 && $index !== $count - 1))) {
			$err('<figcaption> must be the first or the last child of <figure>.', 'figcaption_position');
		}
		if (in_array($ctag, ['dt', 'dd'], true) && !in_array($ptag, ['dl', 'div'], true)) {
			$err("<{$ctag}> must be inside <dl>.", 'dt_dd_outside_dl');
		}
		if ($ptag === 'dl' && !in_array($ctag, ['dt', 'dd', 'div'], true)) {
			$err('Children of <dl> must be dt, dd or div.', 'dl_child', ['dt', 'dd', 'div']);
		}
		if ($ctag === 'main' && in_array($ptag, ['article', 'aside', 'header', 'footer', 'nav'], true)) {
			$err("<main> cannot be inside <{$ptag}>.", 'main_nested');
		}
		return $out;
	}

	private static function linked(array $n): bool
	{
		return is_array($n['library'] ?? null) && ($n['library']['mode'] ?? '') === 'linked';
	}
}
