<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Landings in memory: get(), query() by project, status and ids (insertion order, queries counted), document included; published ones have version ver_<id>. */
final class FakeLandings implements LandingStoreInterface
{
	/** @var array<string, array> */
	public array $items = [];

	public int $queries = 0;

	public function add(string $id, string $name, string $status = 'published', array $links = [], string $project = 'prj_1', string $lang = 'ru', string $publishedAt = '2026-12-01 00:00:00'): void
	{
		$this->items[$id] = ['id' => $id, 'name' => $name, 'status' => $status, 'project_id' => $project, 'lang' => $lang, 'published_at' => $publishedAt, 'published_version_id' => $status === 'published' ? 'ver_' . $id : null,
			'document' => ['meta' => ['name' => $name, 'lang' => $lang], 'links' => $links]];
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
		$all = array_values(array_filter($this->items, static fn (array $l): bool => (!isset($filters['status']) || $l['status'] === $filters['status']) && (!isset($filters['project_id']) || $l['project_id'] === $filters['project_id']) && (!isset($filters['ids']) || in_array($l['id'], $filters['ids'], true))));
		$this->queries++;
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
