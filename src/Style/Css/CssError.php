<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

/** Internal: a CSS problem found while checking (converted to error items / issues by callers). */
final class CssError extends \RuntimeException
{
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly ?array $allowed = null,
		public readonly ?int $offset = null,
	) {
		parent::__construct($message);
	}
}
