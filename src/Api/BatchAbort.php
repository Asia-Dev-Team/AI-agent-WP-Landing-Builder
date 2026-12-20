<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal Aborts an atomic batch on the first failed operation (rolls back the transaction). */
final class BatchAbort extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	public function __construct(public readonly int $index)
	{
		parent::__construct("Batch operation {$index} failed");
	}
}
