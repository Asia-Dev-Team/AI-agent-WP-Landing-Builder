<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Http;

/** Sends a complete response and ends the request (tests substitute a recorder). */
interface Emitter
{
	/** @param array<string, string> $headers */
	public function emit(int $status, array $headers, string $body, bool $headOnly): never;
}
