<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;

/** State of one graph build: issues, entities to include, values linked to visible nodes. */
final class GraphRun
{
	/** @var list<array> */
	public array $issues = [];

	/** @var array<string, array{node: string, value: mixed}> JSON Pointer of the property => linked node and its value */
	public array $linked = [];

	/** @var array<string, string> entity id => first path that wants it */
	private array $wanted = [];

	/** @var array<string, true> */
	private array $taken = [];

	private ?TreeReader $tree = null;

	public function __construct(public readonly ComputedState $state, public readonly SeoInput $in, public readonly string $base)
	{
	}

	public function tree(): TreeReader
	{
		return $this->tree ??= TreeReader::of($this->state);
	}

	public function want(string $rid, string $path): void
	{
		$this->wanted[$rid] ??= $path;
	}

	/** @return array{0: string, 1: string}|null next entity to include: [id, path] */
	public function nextEntity(): ?array
	{
		foreach ($this->wanted as $rid => $path) {
			if (!isset($this->taken[$rid])) {
				$this->taken[$rid] = true;
				return [$rid, $path];
			}
		}
		return null;
	}

	/** @var array<string, array{0: ?array, 1: ?string}> entity id => [node, problem] (read once per graph) */
	private array $entities = [];

	/** @return array{0: ?array, 1: ?string} the JSON-LD node of an entity with its final @id, or [null, problem] */
	public function entity(string $rid, Entities $entities): array
	{
		return $this->entities[$rid] ??= $entities->node($rid, $this->state, $this->in);
	}

	/** @id of an entity (its own "@id" or <site>/#<resource id>). */
	public function entityId(string $rid, Entities $entities): string
	{
		[$node] = $this->entity($rid, $entities);
		return is_array($node) ? (string) $node['@id'] : Entities::idOf([], $rid);
	}
}
