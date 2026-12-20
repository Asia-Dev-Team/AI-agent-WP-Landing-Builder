<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Module checks of a computed landing for GET /validate and publishing: returns Issues
 * (blocking errors stop publishing; warnings and info never change data). Registered in
 * Registry::VALIDATORS. Integrity checks on every save are a different phase: the WordPress filter
 * trl_validate_document (see the modules' common rules).
 */
interface ValidatorContributorInterface
{
	/** @return list<array> Issues::make() items */
	public function validate(ComputedState $state, RenderContext $ctx): array;
}
