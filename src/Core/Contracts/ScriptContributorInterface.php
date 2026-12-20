<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Requests client modules and their config via $ctx->useScript() (actions, events, analytics
 * adapters, interactive components). Registered in Registry::SCRIPTS. In preview mode analytics
 * must run in test mode (no production events).
 */
interface ScriptContributorInterface
{
	public function scripts(ComputedState $state, RenderContext $ctx): void;
}
