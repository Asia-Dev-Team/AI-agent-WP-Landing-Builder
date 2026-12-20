<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;

/**
 * Registry of component types (base and composite). Other modules may add their own types in
 * register() through the container service ComponentRegistry::class; GET /registry/components
 * lists them all with describe().
 */
final class ComponentRegistry
{
	/** @var array<string, ComponentTypeInterface> */
	private array $types = [];

	public function add(ComponentTypeInterface $type): void
	{
		$id = $type->id();
		if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id)) {
			throw new \InvalidArgumentException("Bad component type id: {$id}");
		}
		if (isset($this->types[$id])) {
			throw new \LogicException("Component type already registered: {$id}");
		}
		$this->types[$id] = $type;
	}

	public function has(string $id): bool
	{
		return isset($this->types[$id]);
	}

	public function get(string $id): ?ComponentTypeInterface
	{
		return $this->types[$id] ?? null;
	}

	/** @return list<string> */
	public function ids(): array
	{
		return array_keys($this->types);
	}

	/** @return array<string, ComponentTypeInterface> */
	public function all(): array
	{
		return $this->types;
	}

	public function isComposite(string $id): bool
	{
		return ($this->types[$id] ?? null) instanceof AbstractComposite;
	}

	/** @return list<array> */
	public function describeAll(?string $category = null): array
	{
		$out = [];
		foreach ($this->types as $t) {
			if ($category === null || $t->category() === $category) {
				$out[] = $t->describe();
			}
		}
		return $out;
	}
}
