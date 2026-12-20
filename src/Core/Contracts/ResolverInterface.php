<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;

/**
 * Data module (A2). Resolves a stored document into the computed state: inheritance
 * "constructor → project → landing → section → component" with the source of every final value
 * (ComputedState::$sources: JSON Pointer → {level, id, state: own|inherited|disabled}), typed variables
 * with cycle and missing-value detection, linked library components and shared resources, validity
 * windows. WORKING mode reads current data (latest revisions unless pinned — in the
 * document's uses or by ResolveContext::$pins);
 * VERSION mode reads only ResolveContext::$snapshot — no resource tables, no /defaults, no project.
 * Container id: ResolverInterface::class.
 */
interface ResolverInterface
{
	public function resolve(array $document, ResolveContext $ctx): ComputedState;
}
