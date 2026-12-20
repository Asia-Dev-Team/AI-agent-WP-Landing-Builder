<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Collections of pluggable implementations that several modules contribute to.
 * Kinds (constants below): REST controllers, <head> contributors, script contributors,
 * document validators, cache purgers, publish hooks. Job handlers register in Api\Jobs. Single-implementation services (resolver, body renderer,
 * style compiler, route service, media service) live in the Container under their interface name.
 */
final class Registry
{
	public const CONTROLLERS = 'controllers';
	public const HEAD = 'head';
	public const SCRIPTS = 'scripts';
	public const VALIDATORS = 'validators';
	public const PURGERS = 'purgers';
	public const PUBLISH_HOOKS = 'publish_hooks';

	/** @var array<string, list<object>> */
	private array $items = [];

	public function add(string $kind, object $impl): void
	{
		$this->items[$kind][] = $impl;
	}

	/** @return list<object> */
	public function all(string $kind): array
	{
		return $this->items[$kind] ?? [];
	}
}
