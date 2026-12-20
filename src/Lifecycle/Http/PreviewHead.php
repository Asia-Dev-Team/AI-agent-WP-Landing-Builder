<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Http;

use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * <head> of a preview: <meta name="referrer" content="no-referrer"> as the first tag after charset
 * (order −1000) — the token in the address never leaves in a Referer, also from links and resources of the
 * page — and robots noindex, nofollow; the response headers Referrer-Policy and X-Robots-Tag the same.
 * Nothing in other modes. Registered last (Lifecycle loads after SEO), so its robots tag wins in preview.
 */
final class PreviewHead implements HeadContributorInterface
{
	public function head(ComputedState $state, RenderContext $ctx): array
	{
		if (!$ctx->isPreview()) {
			return [];
		}
		$ctx->header('Referrer-Policy', 'no-referrer');
		$ctx->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
		return [
			HeadTag::meta('referrer', 'no-referrer', 'name', -1000),
			HeadTag::meta('robots', 'noindex, nofollow, noarchive', 'name', -999),
		];
	}
}
