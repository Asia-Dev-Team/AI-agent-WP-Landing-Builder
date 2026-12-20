<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;

/** Emitter for tests: throws EmittedResponse instead of sending and exiting. */
final class RecordingEmitter implements Emitter
{
	public function emit(int $status, array $headers, string $body, bool $headOnly): never
	{
		throw new EmittedResponse($status, $headers, $headOnly ? '' : $body);
	}
}
