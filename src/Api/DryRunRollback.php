<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal Rolls back the transaction of a dry run and carries the answer the operation would have given. */
final class DryRunRollback extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	public function __construct(public readonly \WP_REST_Response $response)
	{
		parent::__construct('Dry run: rolled back');
	}
}
