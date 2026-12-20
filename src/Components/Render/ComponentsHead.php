<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * <style id="trl-components-css"> with the base CSS of the page (always: visually hidden text, skip
 * link, the hidden attribute, media max-width — the style module relies on it) and of the components
 * used on the page, and the node-specific structural rules (menu collapse breakpoints, space reserved for sticky bars). The
 * style module's page CSS comes later in <head>, so agent styles override it.
 */
final class ComponentsHead implements HeadContributorInterface
{
	public function __construct(private readonly Kit $kit)
	{
	}

	public function head(ComputedState $state, RenderContext $ctx): array
	{
		$rs = $ctx->get(RenderState::BAG_KEY);
		if (!$rs instanceof RenderState) {
			return [];
		}
		$css = $this->kit->settings->get($state->doc, 'components.base_css', true) === false ? '' : BaseCss::css(array_keys($rs->features));
		ksort($rs->nodeCss);
		$css .= implode('', $rs->nodeCss);
		return $css === '' ? [] : [new HeadTag('style', ['id' => 'trl-components-css'], $css, 'components-css', 45)];
	}
}
