<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/**
 * Result of the Resolver: the document with inheritance applied ("constructor → project →
 * landing → section → component"), variables substituted, linked library components and shared
 * resources expanded (latest revisions for a working copy, pinned revisions for a version),
 * validity rules applied. Everything a renderer needs; nothing is looked up later.
 */
final class ComputedState
{
	/**
	 * @param array $doc computed document (same shape as the stored one)
	 * @param array<string, array{level:string, id:?string, state:string}> $sources JSON Pointer => where the final value came
	 *        from: level constructor|project|landing|node, state own|inherited|disabled
	 * @param list<array{type:string, id:string, revision:?int, context:string}> $dependencies used resources, media, fonts, landings
	 * @param list<array> $issues Issues::make() items found while resolving (missing values, cycles, expired data)
	 */
	public function __construct(
		public readonly array $doc,
		public readonly array $sources = [],
		public readonly array $dependencies = [],
		public readonly array $issues = [],
	) {
	}

	public function node(string $id): ?array
	{
		return $this->doc['tree']['nodes'][$id] ?? null;
	}

	public function rootId(): ?string
	{
		$r = $this->doc['tree']['root'] ?? null;
		return is_string($r) ? $r : null;
	}

	/** @return list<array> children of a node in order */
	public function children(string $id): array
	{
		$node = $this->node($id);
		$out = [];
		foreach (($node['children'] ?? []) as $childId) {
			if (is_string($childId) && ($child = $this->node($childId)) !== null) {
				$out[] = $child;
			}
		}
		return $out;
	}

	public function section(string $name): mixed
	{
		return $this->doc[$name] ?? null;
	}
}
