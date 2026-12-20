<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/** Google Tag Manager: gtm.js from www.googletagmanager.com; events — dataLayer.push({event: name, …params}). */
final class Gtm extends Adapter
{
	public function id(): string
	{
		return 'gtm';
	}

	public function title(): string
	{
		return 'Google Tag Manager';
	}

	public function idPattern(): string
	{
		return '/^GTM-[A-Z0-9]{4,12}$/D';
	}

	public function idExample(): string
	{
		return 'GTM-ABC1234';
	}

	public function initSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'data_layer' => ['type' => 'string', 'pattern' => self::RESERVED_GLOBALS . '[A-Za-z_$][A-Za-z0-9_$]{0,63}$', 'description' => 'Name of the data layer (default dataLayer). Containers on one layer share every push: an event is pushed to a layer once.'],
		]];
	}

	public function hosts(): array
	{
		return ['www.googletagmanager.com'];
	}

	public function events(): string
	{
		return '<data_layer>.push({<params>, event: <event_name>}) — once per layer even when several containers on it are recipients; use a Custom Event trigger with this name in the container.';
	}

	public function noscript(array $connection): ?string
	{
		$id = (string) ($connection['public_id'] ?? '');
		return $this->validId($id) ? '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . self::esc($id) . '" height="0" width="0" style="display:none;visibility:hidden" title="GTM"></iframe></noscript>' : null;
	}
}
