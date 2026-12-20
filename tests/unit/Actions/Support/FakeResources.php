<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Resources in memory: get() (any revision — the current payload), listByProject(); type definitions recorded. */
final class FakeResources implements ResourceStoreInterface
{
	/** @var array<string, array> */
	public array $items = [];

	/** @var array<string, array> */
	public array $defined = [];

	public function add(string $id, string $type, mixed $payload, string $projectId = 'prj_1'): void
	{
		$this->items[$id] = ['id' => $id, 'type' => $type, 'project_id' => $projectId, 'revision' => 1, 'payload' => $payload];
	}

	public function get(string $id, ?int $revision = null): array
	{
		return $this->items[$id] ?? throw TrlException::notFound('Resource', $id);
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		return null;
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		return array_values(array_filter($this->items, static fn (array $r): bool => $r['project_id'] === $projectId && ($type === null || $r['type'] === $type)));
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		return ['items' => [], 'total' => 0];
	}

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
		$this->defined[$type] = ['schema' => $payloadSchema, 'module' => $module, 'description' => $description];
	}

	public function types(): array
	{
		return $this->defined;
	}

	public function byExternal(string $externalId): array
	{
		throw TrlException::notFound('Resource', $externalId);
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		throw new \LogicException('not used');
	}

	public function dependents(string $id): array
	{
		return ['resource_id' => $id, 'revision' => 1, 'working' => [], 'versions' => [], 'resources' => []];
	}

	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		return [];
	}
}
