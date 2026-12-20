<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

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
	 */
	public function __construct(
		public readonly array $nodes = [],
		public readonly mixed $landing = null,
		public readonly ?string $projectId = null,
		public readonly mixed $elementId = null,
		public readonly array $place = [],
		public readonly array $defaults = [],
	) {
	}

	/** Same context for another place of use. */
	public function at(array $place): self
	{
		return new self($this->nodes, $this->landing, $this->projectId, $this->elementId, $place, $this->defaults);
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
