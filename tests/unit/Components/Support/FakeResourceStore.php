<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/** Общие объекты в памяти: типы, создание (ревизия 1, схема типа), чтение. */
final class FakeResourceStore implements ResourceStoreInterface
{
	/** @var array<string, array> */
	public array $resources = [];

	/** @var array<string, array{schema:array, module:string, description:string}> */
	private array $types = [];

	private int $seq = 0;

	public function __construct(private readonly SchemaRegistry $schemas)
	{
	}

	private function newId(): string
	{
		$this->seq++;
		return 'res_0' . str_pad((string) $this->seq, 25, '0', STR_PAD_LEFT);
	}

	public function get(string $id, ?int $revision = null): array
	{
		if (!isset($this->resources[$id])) {
			throw TrlException::notFound('Resource', $id);
		}
		return $this->resources[$id];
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

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
		$this->types[$type] = ['schema' => $payloadSchema, 'module' => $module, 'description' => $description];
	}

	public function types(): array
	{
		return $this->types;
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$type = (string) $input['type'];
		if (!isset($this->types[$type])) {
			throw TrlException::of('trl_validation_failed', 'Unknown type', '/type');
		}
		$errors = [];
		foreach ($this->schemas->check($input['payload'], $this->types[$type]['schema']) as $e) {
			$errors[] = Errors::item('trl_validation_failed', $e['message'], '/payload' . $e['path']);
		}
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$rec = ['id' => $this->newId(), 'project_id' => (string) $input['project_id'], 'type' => $type, 'key' => $input['key'] ?? null, 'revision' => 1, 'payload' => $input['payload'], 'status' => 'active', 'note' => $note];
		if (!$dryRun) {
			$this->resources[$rec['id']] = $rec;
		}
		return $rec;
	}

	public function put(string $project, array $payload, string $type = 'component'): string
	{
		$id = $this->newId();
		$this->resources[$id] = ['id' => $id, 'project_id' => $project, 'type' => $type, 'key' => null, 'revision' => 1, 'payload' => $payload, 'status' => 'active'];
		return $id;
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		throw new \LogicException('not used');
	}

	public function byExternal(string $externalId): array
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
		throw new \LogicException('not used');
	}

	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}
}
