<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal Rolls back one failed operation of a non-atomic batch (its own transaction or savepoint). */
final class BatchOpFailed extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	/** @param array{index:int, id:?string, status:int, headers:array, body:mixed} $result */
	public function __construct(public readonly array $result)
	{
		parent::__construct('Batch operation ' . $result['index'] . ' failed');
	}
}
