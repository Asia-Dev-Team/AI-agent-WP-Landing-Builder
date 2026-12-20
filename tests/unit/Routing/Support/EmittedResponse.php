<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

/** A response the request handler sent (status, headers, body). */
final class EmittedResponse extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Routing\Http\ResponseSent
{
	/** @param array<string, string> $headers */
	public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body)
	{
		parent::__construct("HTTP {$status}");
	}
}
