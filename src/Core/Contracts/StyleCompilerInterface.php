<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\StyleResult;

/**
 * Style module (C). Tokens, node styles (base, breakpoints, states, pseudo-elements), keyframes,
 * fonts, the agent's custom CSS — validated and scoped to the landing, minified.
 * Container id: StyleCompilerInterface::class.
 */
interface StyleCompilerInterface
{
	public function compile(ComputedState $state, RenderContext $ctx): StyleResult;
}
