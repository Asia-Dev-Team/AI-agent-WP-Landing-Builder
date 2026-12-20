<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/** Yandex Metrika: tag.js from mc.yandex.ru, ym(id, "init", init); events — ym(id, "reachGoal", name, params). */
final class YandexMetrika extends Adapter
{
	public function id(): string
	{
		return 'yandex_metrika';
	}

	public function title(): string
	{
		return 'Yandex Metrika';
	}

	public function idPattern(): string
	{
		return '/^\d{4,12}$/D';
	}

	public function idExample(): string
	{
		return '12345678';
	}

	public function initSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'clickmap' => ['type' => 'boolean'],
			'trackLinks' => ['type' => 'boolean'],
			'accurateTrackBounce' => ['anyOf' => [['type' => 'boolean'], ['type' => 'integer', 'minimum' => 0]]],
			'webvisor' => ['type' => 'boolean'],
			'trackHash' => ['type' => 'boolean'],
			'ecommerce' => ['anyOf' => [['type' => 'boolean'], ['type' => 'string', 'pattern' => self::RESERVED_GLOBALS . '[A-Za-z_$][A-Za-z0-9_$]{0,63}$']]],
			'defer' => ['type' => 'boolean', 'description' => 'No automatic page view hit (send it with a page_view event).'],
		]];
	}

	public function hosts(): array
	{
		return ['mc.yandex.ru'];
	}

	public function events(): string
	{
		return 'ym(<public_id>, "reachGoal", <event_name>, <params>) — a goal of the counter (create a JavaScript-event goal with this name in the Metrika account).';
	}

	public function noscript(array $connection): ?string
	{
		$id = (string) ($connection['public_id'] ?? '');
		return $this->validId($id) ? '<noscript><div><img src="https://mc.yandex.ru/watch/' . self::esc($id) . '" style="position:absolute;left:-9999px" alt=""></div></noscript>' : null;
	}
}
