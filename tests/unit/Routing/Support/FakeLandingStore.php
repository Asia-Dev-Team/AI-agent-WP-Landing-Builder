<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Landings: id => {id, project_id, lang, region, post_id, live_route_id, working_route_id}. */
final class FakeLandingStore implements LandingStoreInterface
{
	/** @var array<string, array> */
	public array $landings = [];

	/** @var list<array> updateRecord() calls */
	public array $updates = [];

	public function add(string $id, string $project = 'prj_1', ?int $postId = null): void
	{
		$this->landings[$id] = ['id' => $id, 'project_id' => $project, 'post_id' => $postId, 'live_route_id' => null, 'working_route_id' => null, 'revision' => 1];
	}

	public function get(string $id): array
	{
		return $this->landings[$id] ?? throw TrlException::notFound('Landing', $id);
	}

	public function exists(string $id): bool
	{
		return isset($this->landings[$id]);
	}

	public function findByExternal(string $externalId): ?array
	{
		return null;
	}

	public function findByPostId(int $postId): ?array
	{
		foreach ($this->landings as $l) {
			if ($l['post_id'] === $postId) {
				return $l;
			}
		}
		return null;
	}

	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		$items = array_values(array_filter($this->landings, static fn (array $l): bool => !isset($filters['post_id']) || $l['post_id'] === $filters['post_id']));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}

	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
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

	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		$this->updates[] = [$id, $fields, $action];
		$this->landings[$id] = array_merge($this->landings[$id], $fields);
		return $this->landings[$id];
	}
}
