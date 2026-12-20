<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Registry entry that builds MediaValidator only when a validation runs (the plugin loads on every request). */
final class LazyValidator implements ValidatorContributorInterface
{
	/** @param \Closure(): ValidatorContributorInterface $factory */
	public function __construct(private readonly \Closure $factory)
	{
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		return ($this->factory)()->validate($state, $ctx);
	}
}
