<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Adds elements to the landing <head> (SEO meta, canonical, hreflang, OG/Twitter, JSON-LD,
 * icons, manifest, theme-color, preloads). Registered in Registry::HEAD. Tags are de-duplicated by
 * key; a later contributor wins and a warning is recorded.
 */
interface HeadContributorInterface
{
	/** @return list<HeadTag> */
	public function head(ComputedState $state, RenderContext $ctx): array;
}
