<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Versions in memory: ver_<landing id> holds the landing document as published (changed later only by $published). */
final class FakeVersions implements VersionReaderInterface
{
	/** @var array<string, array> version id => snapshot */
	public array $snapshots = [];

	public function __construct(private readonly FakeLandings $landings)
	{
	}

	public function version(string $id, bool $withSnapshot = true): array
	{
		$snap = $this->snapshots[$id] ?? null;
		if ($snap === null) {
			$lid = substr($id, 4);
			$l = $this->landings->items[$lid] ?? throw TrlException::notFound('Version', $id);
			$snap = ['document' => $l['document'], 'resources' => [], 'fixed' => []];
		}
		return ['id' => $id, 'landing_id' => substr($id, 4), 'number' => 1, 'snapshot' => $snap];
	}

	public function ofLanding(string $landingId, string|int $ref, bool $withSnapshot = true, string $path = '/version'): array
	{
		return $this->version(is_string($ref) ? $ref : 'ver_' . $landingId, $withSnapshot);
	}
}
