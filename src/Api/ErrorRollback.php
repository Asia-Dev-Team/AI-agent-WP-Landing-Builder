<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal A write of a transactional route answered with an error: its transaction (or savepoint) is rolled back. */
final class ErrorRollback extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	public function __construct(public readonly \WP_REST_Response $response)
	{
		parent::__construct('Error answer: rolled back');
	}
}
