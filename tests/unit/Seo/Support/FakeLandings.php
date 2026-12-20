<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Landings in memory: records by id, query by status in insertion order. */
final class FakeLandings implements LandingStoreInterface
{
	/** @var array<string, array> */
	public array $items = [];

	public function add(array $record): void
	{
		$this->items[$record['id']] = $record + ['project_id' => 'prj_1', 'status' => 'draft', 'published_version_id' => null, 'published_at' => null, 'post_id' => null];
	}

	public function get(string $id): array
	{
		return $this->items[$id] ?? throw TrlException::notFound('Landing', $id);
	}

	public function exists(string $id): bool
	{
		return isset($this->items[$id]);
	}

	public function findByExternal(string $externalId): ?array
	{
		return null;
	}

	public function findByPostId(int $postId): ?array
	{
		return null;
	}

	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		$all = array_values(array_filter($this->items, static fn (array $l): bool => !isset($filters['status']) || $l['status'] === $filters['status']));
		return ['items' => array_slice($all, $offset, $limit), 'total' => count($all)];
	}

	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		throw new \LogicException('not used');
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array
	{
		throw new \LogicException('not used');
	}

	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}
}
