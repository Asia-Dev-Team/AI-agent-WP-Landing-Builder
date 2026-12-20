<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Sanitize;

/** An SVG that cannot be made safe; $reason — machine-readable cause (see Svg::file()). */
final class SvgRejected extends \InvalidArgumentException
{
	public function __construct(public readonly string $reason, string $message)
	{
		parent::__construct($message);
	}
}
