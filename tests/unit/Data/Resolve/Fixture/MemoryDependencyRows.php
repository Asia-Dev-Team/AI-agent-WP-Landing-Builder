<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture;

use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DependencyRowsInterface;

final class MemoryDependencyRows implements DependencyRowsInterface
{
	/** @var list<array> */
	public array $rows = [];

	public function replace(string $fromType, string $fromId, array $rows): void
	{
		$this->deleteFrom($fromType, $fromId);
		foreach ($rows as $r) {
			$this->rows[] = ['from_type' => $fromType, 'from_id' => $fromId, 'to_type' => $r['to_type'], 'to_id' => $r['to_id'], 'to_revision' => $r['to_revision'] ?? null, 'context' => (string) ($r['context'] ?? '')];
		}
	}

	public function from(string $fromType, string $fromId): array
	{
		return array_values(array_filter($this->rows, static fn (array $r): bool => $r['from_type'] === $fromType && $r['from_id'] === $fromId));
	}

	public function to(array $toTypes, string $toId): array
	{
		return array_values(array_filter($this->rows, static fn (array $r): bool => in_array($r['to_type'], $toTypes, true) && $r['to_id'] === $toId));
	}

	public function deleteFrom(string $fromType, string $fromId): void
	{
		$this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => !($r['from_type'] === $fromType && $r['from_id'] === $fromId)));
	}
}
