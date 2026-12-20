<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** Resources with revisions and the write methods of the Data module's store (create, replace, delete, byExternal, search). */
final class FakeResourceStore implements ResourceStoreInterface
{
	/** @var array<string, array> id => current record */
	public array $res = [];

	/** @var array<string, array<int, array>> id => revision => record */
	public array $history = [];

	public array $types = [];

	public function get(string $id, ?int $revision = null): array
	{
		$r = $revision === null ? ($this->res[$id] ?? null) : ($this->history[$id][$revision] ?? null);
		return $r ?? throw TrlException::notFound('Resource', $id);
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		foreach ($this->res as $r) {
			if ($r['project_id'] === $projectId && $r['type'] === $type && $r['key'] === $key) {
				return $r;
			}
		}
		return null;
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		return array_values(array_filter($this->res, static fn (array $r): bool => $r['project_id'] === $projectId && ($type === null || $r['type'] === $type)));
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
		$errors = apply_filters('trl_validate_resource', [], $input['type'], $input['payload'], $input['project_id'], null);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$r = ['id' => Ids::new('res'), 'title' => 'x', 'external_id' => $input['external_id'] ?? null, 'project_id' => $input['project_id'], 'type' => $input['type'], 'key' => $input['key'] ?? null, 'revision' => 1, 'payload' => $input['payload'], 'status' => $input['status'] ?? 'active', 'created_at' => null, 'updated_at' => null];
		if (!$dryRun) {
			$this->res[$r['id']] = $r;
			$this->history[$r['id']][1] = $r;
			do_action('trl_resource_changed', $r, null);
		}
		return $r;
	}

	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$cur = $this->get($id);
		if ($expectedRevision !== null && $expectedRevision !== $cur['revision']) {
			throw new TrlException('trl_revision_conflict', '', [Errors::item('trl_revision_conflict')]);
		}
		$next = array_merge($cur, ['payload' => $input['payload'], 'revision' => $cur['revision'] + 1]);
		foreach (['key', 'external_id', 'status'] as $k) {
			if (array_key_exists($k, $input)) {
				$next[$k] = $input[$k] === '' ? null : $input[$k];
			}
		}
		if (!$dryRun) {
			$this->res[$id] = $next;
			$this->history[$id][$next['revision']] = $next;
			do_action('trl_resource_changed', $next, $cur['revision']);
		}
		return $next;
	}

	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function dependents(string $id): array
	{
		return [];
	}

	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		return [];
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		$cur = $this->get($id);
		if (!$dryRun) {
			unset($this->res[$id]);
			do_action('trl_resource_deleted', $cur);
		}
		return ['id' => $id, 'title' => 'x', 'deleted' => !$dryRun, 'warnings' => []];
	}

	public function byExternal(string $externalId): array
	{
		foreach ($this->res as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		throw TrlException::notFound('Resource', $externalId);
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		$items = array_values(array_filter($this->res, static fn (array $r): bool => (!isset($filters['type']) || $r['type'] === $filters['type']) && (!isset($filters['project_id']) || $r['project_id'] === $filters['project_id'])));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}
}
