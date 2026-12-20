<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/** Google Analytics 4: gtag.js from www.googletagmanager.com, gtag("config", id, init); events — gtag("event", name, {…params, send_to: id}). */
final class Ga4 extends Adapter
{
	public function id(): string
	{
		return 'ga4';
	}

	public function title(): string
	{
		return 'Google Analytics 4';
	}

	public function idPattern(): string
	{
		return '/^G-[A-Z0-9]{4,20}$/D';
	}

	public function idExample(): string
	{
		return 'G-ABC123DEF4';
	}

	public function initSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'send_page_view' => ['type' => 'boolean', 'description' => 'Automatic page_view on load (default true).'],
			'cookie_domain' => ['type' => 'string', 'maxLength' => 253],
			'cookie_flags' => ['type' => 'string', 'maxLength' => 100],
			'linker' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['domains' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'pattern' => '^[a-z0-9.-]{1,253}$']]], 'description' => 'Cross-domain measurement.'],
		]];
	}

	public function hosts(): array
	{
		return ['www.googletagmanager.com'];
	}

	public function events(): string
	{
		return 'gtag("event", <event_name>, {<params>, send_to: <public_id>}) — only this stream gets it when several are on the page.';
	}
}
