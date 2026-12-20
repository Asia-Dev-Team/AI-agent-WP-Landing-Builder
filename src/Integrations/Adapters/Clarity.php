<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/** Microsoft Clarity: www.clarity.ms/tag/<id>; events — clarity("event", name), parameters as clarity("set", key, value). */
final class Clarity extends Adapter
{
	public function id(): string
	{
		return 'clarity';
	}

	public function title(): string
	{
		return 'Microsoft Clarity';
	}

	public function idPattern(): string
	{
		return '/^[a-z0-9]{6,20}$/D';
	}

	public function idExample(): string
	{
		return 'abcd12345e';
	}

	public function initSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => []];
	}

	public function hosts(): array
	{
		return ['www.clarity.ms', 'scripts.clarity.ms'];
	}

	public function multiple(): bool
	{
		return false;
	}

	public function events(): string
	{
		return 'clarity("set", <param>, <value>) for each parameter, then clarity("event", <event_name>). One Clarity project per page.';
	}
}
