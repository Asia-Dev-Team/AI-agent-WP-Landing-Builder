<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Versions in memory: id => {landing_id, snapshot}; reads are counted. */
final class FakeVersions implements VersionReaderInterface
{
	/** @var array<string, array> */
	public array $items = [];

	public int $reads = 0;

	public function add(string $id, string $landingId, array $snapshot): void
	{
		$this->items[$id] = ['id' => $id, 'landing_id' => $landingId, 'number' => 1, 'snapshot' => $snapshot];
	}

	public function version(string $id, bool $withSnapshot = true): array
	{
		$this->reads++;
		return $this->items[$id] ?? throw TrlException::notFound('Version', $id);
	}

	public function ofLanding(string $landingId, string|int $ref, bool $withSnapshot = true, string $path = '/version'): array
	{
		$v = $this->version((string) $ref);
		return $v['landing_id'] === $landingId ? $v : throw TrlException::notFound('Version', (string) $ref);
	}
}
