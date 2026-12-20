<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * ResourceStoreInterface для тестов хранилища: ресурсы — в памяти ($resources: id => запись),
 * get() — по ID (ревизия не учитывается), copyToProject() — копии с ID «res_01jg» + хвост исходного ID.
 * Таблицу trl_resources не трогает; изменяющие методы, которые хранилище лендингов не вызывает, — LogicException.
 */
class FakeResourceStore implements ResourceStoreInterface
{
	/** @var array<string, array> */
	public array $resources = [];

	public function add(string $id, string $projectId, string $type = 'design', array $payload = []): void
	{
		$this->resources[$id] = ['id' => $id, 'external_id' => null, 'project_id' => $projectId, 'type' => $type, 'key' => null, 'revision' => 1, 'payload' => $payload, 'draft' => null, 'status' => 'active'];
	}

	public function get(string $id, ?int $revision = null): array
	{
		return $this->resources[$id] ?? throw TrlException::notFound('Resource', $id);
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		foreach ($this->resources as $r) {
			if ($r['project_id'] === $projectId && $r['type'] === $type && $r['key'] === $key) {
				return $r;
			}
		}
		return null;
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		return array_values(array_filter($this->resources, static fn (array $r): bool => $r['project_id'] === $projectId && ($type === null || $r['type'] === $type)));
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		throw new \LogicException('not used by the store tests');
	}

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
	}

	public function types(): array
	{
		return [];
	}

	public function byExternal(string $externalId): array
	{
		foreach ($this->resources as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		throw TrlException::notFound('Resource', $externalId);
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used by the store tests');
	}

	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used by the store tests');
	}

	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used by the store tests');
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		throw new \LogicException('not used by the store tests');
	}

	public function dependents(string $id): array
	{
		return ['resource_id' => $id, 'revision' => 1, 'working' => [], 'versions' => [], 'resources' => []];
	}

	/** @var list<array{0: string, 1: string, 2: ?string}> вызовы copyToProject */
	public array $copies = [];

	/** Копии ресурсов проекта: новые ID «res_01jg» + хвост исходного, те же тип и данные. */
	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		$this->copies[] = [$fromProject, $toProject, $note];
		$map = [];
		foreach ($this->listByProject($fromProject) as $r) {
			$new = 'res_01jg' . substr($r['id'], 8);
			$map[$r['id']] = $new;
			$this->add($new, $toProject, $r['type'], $r['payload']);
		}
		return $map;
	}
}
