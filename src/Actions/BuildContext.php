<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\LibraryExpander;

/**
 * What the action builder needs besides the action: the page (nodes for anchors and modals), how to find other
 * landings, element ids by the rule of the components module, the place of use. The server HTML is the same for
 * every visitor: values of the visit are inserted by the client script.
 */
final class BuildContext
{
	/**
	 * @param array<string, array> $nodes computed tree nodes of the page
	 * @param (callable(string): ?array{url: ?string, status: string, project_id: string, name?: string})|null $landing
	 *        landing by id: public URL (null — none), status (published | draft | unpublished | archived)
	 * @param (callable(array, bool): ?string)|null $elementId element id of a node (components toolkit; true — required)
	 * @param array<string, string> $place node.id, node.name, node.type, node.role, node.tag, action.id, action.name, action.type, placement
	 * @param array{open?: array<string, string>, map_provider?: string, if_unpublished?: string, home?: string} $defaults
	 * @param array<string, string> $removed nodes the resolver removed from the tree with a hidden node (validity window,
	 *        hidden value): id => id of that node (ResolveResult::removedNodes)
	 */
	public function __construct(
		public readonly array $nodes = [],
		public readonly mixed $landing = null,
		public readonly ?string $projectId = null,
		public readonly mixed $elementId = null,
		public readonly array $place = [],
		public readonly array $defaults = [],
		public readonly array $removed = [],
	) {
	}

	/** Same context for another place of use. */
	public function at(array $place): self
	{
		return new self($this->nodes, $this->landing, $this->projectId, $this->elementId, $place, $this->defaults, $this->removed);
	}

	/**
	 * Id of the node $ref names from the place of use: inside a linked library component — a node of that component
	 * (its instance id), else a full id of the page (LibraryExpander::resolveRef); it may be a removed node (see
	 * $removed). Null — not on the page.
	 */
	public function resolveNode(string $ref): ?string
	{
		$from = (string) ($this->place['node.id'] ?? '');
		if ($from !== '' && is_array($this->nodes[$from] ?? null)) {
			return LibraryExpander::resolveRef($this->nodes, $from, $ref, $this->removed);
		}
		return is_array($this->nodes[$ref] ?? null) || array_key_exists($ref, $this->removed) ? $ref : null;
	}

	/** The node and its ancestors are not hidden (visibility.hidden): its element is in the HTML. */
	public function rendered(string $id): bool
	{
		for ($i = 0; $i < 1000 && is_array($this->nodes[$id] ?? null); $i++) {
			$n = $this->nodes[$id];
			if (($n['visibility']['hidden'] ?? false) === true) {
				return false;
			}
			$parent = $n['parent'] ?? null;
			if (!is_string($parent) || $parent === '') {
				$parent = null;
				foreach ($this->nodes as $pid => $p) {
					if (is_array($p) && in_array($id, (array) ($p['children'] ?? []), true)) {
						$parent = (string) $pid;
						break;
					}
				}
			}
			if ($parent === null) {
				return true;
			}
			$id = $parent;
		}
		return true;
	}

	public function landing(string $id): ?array
	{
		if (!is_callable($this->landing)) {
			return null;
		}
		$r = ($this->landing)($id);
		return is_array($r) ? $r : null;
	}

	/** Element id of a node as the components module renders it; without the toolkit — its anchor. */
	public function elementId(array $node, bool $require): ?string
	{
		if (is_callable($this->elementId)) {
			$id = ($this->elementId)($node, $require);
			return is_string($id) && $id !== '' ? $id : null;
		}
		return is_string($node['anchor'] ?? null) && $node['anchor'] !== '' ? $node['anchor'] : null;
	}

	public function home(string $path): string
	{
		$home = $this->defaults['home'] ?? null;
		if (is_string($home) && $home !== '') {
			return rtrim($home, '/') . '/' . ltrim($path, '/');
		}
		return function_exists('home_url') ? (string) home_url($path) : $path;
	}

	/** Node type of the place of use ('' when unknown). */
	public function nodeType(): string
	{
		return (string) ($this->place['node.type'] ?? '');
	}
}
