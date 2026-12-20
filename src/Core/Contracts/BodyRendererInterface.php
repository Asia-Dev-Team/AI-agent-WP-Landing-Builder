<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Components module (B). Renders the component tree of the computed state into HTML by the
 * component registry; renderNode() is used by composite components for their children.
 * Container id: BodyRendererInterface::class.
 */
interface BodyRendererInterface
{
	public function render(ComputedState $state, RenderContext $ctx): string;

	public function renderNode(string $nodeId, RenderContext $ctx): string;
}
