<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Minimal service container: lazy factories, shared instances.
 * Modules register their services in ModuleInterface::register() and fetch others with get().
 */
final class Container
{
	/** @var array<string, callable(self): object> */
	private array $factories = [];

	/** @var array<string, object> */
	private array $instances = [];

	/** @param callable(self): object $factory */
	public function set(string $id, callable $factory): void
	{
		$this->factories[$id] = $factory;
		unset($this->instances[$id]);
	}

	public function instance(string $id, object $service): void
	{
		$this->instances[$id] = $service;
	}

	public function has(string $id): bool
	{
		return isset($this->instances[$id]) || isset($this->factories[$id]);
	}

	/**
	 * @template T of object
	 * @param class-string<T>|string $id
	 * @return T
	 */
	public function get(string $id): object
	{
		if (isset($this->instances[$id])) {
			return $this->instances[$id];
		}
		if (!isset($this->factories[$id])) {
			throw new \LogicException("Service not registered: {$id}");
		}
		return $this->instances[$id] = ($this->factories[$id])($this);
	}
}
