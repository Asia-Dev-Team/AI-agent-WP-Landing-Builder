<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;

/** Job handler that builds the real one only when a job of its type is started or advanced. */
final class LazyJob implements JobHandlerInterface
{
	private ?JobHandlerInterface $handler = null;

	/** @param \Closure(): JobHandlerInterface $factory */
	public function __construct(private readonly string $type, private readonly \Closure $factory)
	{
	}

	public function type(): string
	{
		return $this->type;
	}

	public function start(array $params, string $jobId): array
	{
		return $this->handler()->start($params, $jobId);
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		return $this->handler()->step($params, $state, $deadline, $jobId);
	}

	private function handler(): JobHandlerInterface
	{
		return $this->handler ??= ($this->factory)();
	}
}
