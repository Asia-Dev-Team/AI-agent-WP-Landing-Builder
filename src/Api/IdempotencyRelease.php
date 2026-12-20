<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal Rolls back an idempotent operation that answered with an error, so the key can be released for a retry. */
final class IdempotencyRelease extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	public function __construct(public readonly \WP_REST_Response $response)
	{
		parent::__construct('Idempotent operation answered ' . $response->get_status());
	}
}
