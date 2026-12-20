<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

/**
 * Registry of analytics adapters: Yandex Metrika, GA4, GTM, Meta Pixel, Clarity — and adapters added by
 * code through the filter FILTER (array<string, Adapter> $adapters): array — a new provider needs no change of
 * the data model (a connection is {provider, public_id, init, …}).
 */
final class Providers
{
	public const FILTER = 'trl_integrations_providers';
	public const BUILTIN_IDS = ['yandex_metrika', 'ga4', 'gtm', 'meta_pixel', 'clarity'];

	/** @var array<string, Adapter>|null */
	private ?array $all = null;

	/** @return array<string, Adapter> */
	public function all(): array
	{
		if ($this->all === null) {
			$builtin = [];
			foreach ([new YandexMetrika(), new Ga4(), new Gtm(), new MetaPixel(), new Clarity()] as $a) {
				$builtin[$a->id()] = $a;
			}
			$list = function_exists('apply_filters') ? apply_filters(self::FILTER, $builtin) : $builtin;
			$this->all = [];
			foreach (is_array($list) ? $list : $builtin as $id => $a) {
				if ($a instanceof Adapter && $a->id() === $id && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $id) === 1) {
					$this->all[$id] = $a;
				}
			}
		}
		return $this->all;
	}

	public function get(string $id): ?Adapter
	{
		return $this->all()[$id] ?? null;
	}

	/** @return list<string> */
	public function ids(): array
	{
		return array_keys($this->all());
	}
}
