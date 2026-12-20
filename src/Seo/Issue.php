<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

use AsiaDevTeam\LandingBuilder\Core\Render\Issues;

/**
 * An SEO issue (Core\Render\Issues shape) with its kind of check, so the checks stay separate:
 * meta, canonical, hreflang, indexing, sitemap, headings, json, jsonld, vocabulary, integrity, ids, profiles,
 * validity, visible.
 */
final class Issue
{
	public static function make(string $level, string $code, string $message, ?string $path, string $check, ?bool $blocking = null): array
	{
		return Issues::make($level, $code, $message, $path, null, $blocking, ['check' => $check, 'module' => 'seo']);
	}
}
