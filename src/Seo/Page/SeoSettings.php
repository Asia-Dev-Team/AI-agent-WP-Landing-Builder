<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

use AsiaDevTeam\LandingBuilder\Core\Defaults;

/**
 * Inheritable SEO settings, declared by SeoModule (seo.index, seo.follow, seo.sitemap, seo.jsonld_mode,
 * seo.title_suffix, seo.site_name): the final value is the one the Resolver put into `settings` of the computed
 * document (constructor → project → landing, the landing fields such as /indexing/index included), so a
 * published version keeps the values it was published with. A key missing there — the constructor default.
 */
final class SeoSettings
{
	public const JSONLD_MODES = ['auto', 'manual', 'combined', 'off'];

	public function __construct(private readonly Defaults $defaults)
	{
	}

	/** Final value of a setting; null — explicitly disabled ({"$off": true}) or unknown. */
	public function get(array $doc, string $key): mixed
	{
		$settings = is_array($doc['settings'] ?? null) ? $doc['settings'] : [];
		if (array_key_exists($key, $settings)) {
			$v = $settings[$key];
			return is_array($v) && ($v['$off'] ?? false) === true ? null : $v;
		}
		// declared through the Resolver's registry: absent when the Data module is not loaded
		return $this->defaults->has($key) ? $this->defaults->get($key) : null;
	}

	public function bool(array $doc, string $key): bool
	{
		return $this->get($doc, $key) === true;
	}

	public function string(array $doc, string $key): string
	{
		$v = $this->get($doc, $key);
		return is_string($v) ? $v : '';
	}

	public function jsonldMode(array $doc): string
	{
		$v = $this->get($doc, 'seo.jsonld_mode');
		return is_string($v) && in_array($v, self::JSONLD_MODES, true) ? $v : 'off';
	}

	/** A constructor default of the module (seo.canonical_strip_params). */
	public function option(string $key): mixed
	{
		return $this->defaults->get($key);
	}
}
