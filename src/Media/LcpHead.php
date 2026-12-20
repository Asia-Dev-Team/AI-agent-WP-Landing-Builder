<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * <head> contributor of the media module: preload of the main (LCP) image (priority loading of
 * the main image). The image itself is rendered in <body> first; imageHtml() leaves the preload data in
 * RenderContext under "lcp_image": [{href, imagesrcset, imagesizes, type, media}].
 */
final class LcpHead implements HeadContributorInterface
{
	public function head(ComputedState $state, RenderContext $ctx): array
	{
		$tags = [];
		foreach ((array) $ctx->get('lcp_image', []) as $i => $p) {
			if (!is_array($p) || !isset($p['href']) || !is_string($p['href']) || $p['href'] === '') {
				continue;
			}
			$attrs = ['as' => 'image', 'fetchpriority' => 'high'];
			if (!empty($p['imagesrcset'])) {
				$attrs['imagesrcset'] = (string) $p['imagesrcset'];
				$attrs['imagesizes'] = (string) ($p['imagesizes'] ?? '100vw');
			}
			if (!empty($p['type'])) {
				$attrs['type'] = (string) $p['type'];
			}
			if (!empty($p['media'])) {
				$attrs['media'] = (string) $p['media'];
			}
			$tags[] = HeadTag::link('preload', ImageRenderer::url($p['href']), $attrs, 'link:preload:lcp:' . $i, 15);
		}
		return $tags;
	}
}
