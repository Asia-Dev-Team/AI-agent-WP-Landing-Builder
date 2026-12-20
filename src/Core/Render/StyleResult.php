<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/** Output of the style compiler for one page. */
final class StyleResult
{
	/**
	 * @param string $css minified, scoped CSS of the page (inlined into <head> when small)
	 * @param list<HeadTag> $headTags font preloads, external stylesheet links
	 * @param list<array> $issues
	 */
	public function __construct(
		public readonly string $css = '',
		public readonly array $headTags = [],
		public readonly array $issues = [],
	) {
	}
}
