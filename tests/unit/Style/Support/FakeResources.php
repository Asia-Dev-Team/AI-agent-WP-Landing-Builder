<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Хранилище общих объектов в памяти (для тестов шрифтов и наборов оформления). */
final class FakeResources implements ResourceStoreInterface
{
	/** @var array<string, array> id => record */
	public array $items = [];

	/** @var array<string, array<int, array>> id => revision => payload */
	public array $history = [];

	/** @var array<string, array> */
	public array $types = [];

	/** @var array<string, array> id => dependents */
	public array $deps = [];

	/** @var list<array> calls: [method, args] */
	public array $calls = [];

	private int $n = 0;

	public function get(string $id, ?int $revision = null): array
	{
		$r = $this->items[$id] ?? throw TrlException::notFound('Resource', $id);
		if ($revision !== null && $revision !== $r['revision']) {
			$p = $this->history[$id][$revision] ?? throw TrlException::notFound('Resource revision', $id);
			$r['payload'] = $p;
			$r['revision'] = $revision;
		}
		return $r;
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		foreach ($this->items as $r) {
			if ($r['project_id'] === $projectId && $r['type'] === $type && $r['key'] === $key) {
				return $r;
			}
		}
		return null;
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		return array_values(array_filter($this->items, static fn (array $r): bool => $r['project_id'] === $projectId && ($type === null || $r['type'] === $type)));
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		$this->calls[] = ['search', $filters, $search, $orderBy, $order];
		$items = array_values(array_filter($this->items, static function (array $r) use ($filters, $search): bool {
			foreach ($filters as $k => $v) {
				if (($r[$k] ?? null) !== $v) {
					return false;
				}
			}
			return $search === null || str_contains((string) $r['key'] . ' ' . (string) $r['external_id'], $search);
		}));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
		$this->types[$type] = ['schema' => $payloadSchema, 'module' => $module, 'description' => $description];
	}

	public function types(): array
	{
		return $this->types;
	}

	public function byExternal(string $externalId): array
	{
		foreach ($this->items as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		throw TrlException::notFound('Resource', $externalId);
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->calls[] = ['create', $input, $dryRun, $note];
		$id = sprintf('res_%026d', ++$this->n);
		$r = ['id' => $id, 'external_id' => $input['external_id'] ?? null, 'project_id' => $input['project_id'], 'type' => $input['type'], 'key' => $input['key'] ?? null, 'revision' => 1, 'payload' => $input['payload'], 'draft' => null, 'status' => 'active', 'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00'];
		if (!$dryRun) {
			$this->items[$id] = $r;
			$this->history[$id][1] = $input['payload'];
		}
		return $r;
	}

	public function add(string $projectId, string $type, string $key, array $payload): array
	{
		return $this->create(['project_id' => $projectId, 'type' => $type, 'key' => $key, 'payload' => $payload]);
	}

	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$this->calls[] = ['replace', $id, $input, $expectedRevision, $dryRun, $note];
		$r = $this->get($id);
		if ($expectedRevision !== null && $expectedRevision !== $r['revision']) {
			throw new TrlException('trl_revision_conflict', '', [Errors::item('trl_revision_conflict', null, null, $id, 'stale_revision', [$r['revision']])]);
		}
		$r['payload'] = $input['payload'];
		if (array_key_exists('external_id', $input)) {
			$r['external_id'] = $input['external_id'] === '' ? null : $input['external_id'];
		}
		$r['revision']++;
		if (!$dryRun) {
			$this->items[$id] = $r;
			$this->history[$id][$r['revision']] = $r['payload'];
		}
		return $r;
	}

	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		$this->calls[] = ['delete', $id, $expectedRevision, $dryRun];
		$r = $this->get($id);
		$d = $this->deps[$id] ?? null;
		if ($d !== null && ($d['working'] !== [] || array_filter($d['versions'], static fn (array $v): bool => $v['current_published']) !== [])) {
			throw new TrlException('trl_dependency_conflict', 'in use', [Errors::item('trl_dependency_conflict', 'Used.', null, $id)]);
		}
		if (!$dryRun) {
			unset($this->items[$id]);
			do_action('trl_resource_deleted', $r);
		}
		return ['id' => $id, 'title' => $id, 'deleted' => !$dryRun, 'warnings' => []];
	}

	public function dependents(string $id): array
	{
		$this->get($id);
		return ['resource_id' => $id, 'revision' => $this->items[$id]['revision']] + ($this->deps[$id] ?? ['working' => [], 'versions' => [], 'resources' => []]);
	}

	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}
}
