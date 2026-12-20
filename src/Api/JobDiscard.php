<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

/** @internal The job was cancelled or its lock taken over while a portion ran: the portion's writes are rolled back. */
final class JobDiscard extends \RuntimeException implements \AsiaDevTeam\LandingBuilder\Core\TxControl
{
	public function __construct(public readonly array $state)
	{
		parent::__construct('Job portion discarded');
	}
}
