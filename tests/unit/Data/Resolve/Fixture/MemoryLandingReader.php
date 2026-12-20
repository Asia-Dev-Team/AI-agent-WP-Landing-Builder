<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;

/** Projects, landings and versions in memory; also a minimal LandingStoreInterface (saveDocument fires trl_landing_saved). */
final class MemoryLandingReader implements LandingReaderInterface, LandingStoreInterface
{
	/** @var array<string, array> */
	public array $projects = [];

	/** @var array<string, array> */
	public array $landings = [];

	/** @var array<string, array> */
	public array $versions = [];

	/** @var list<array> */
	public array $saved = [];

	public bool $forbidden = false;

	public function landing(string $id): ?array
	{
		if ($this->forbidden) {
			throw new \LogicException('landing table read in VERSION mode');
		}
		return $this->landings[$id] ?? null;
	}

	public function project(string $id): ?array
	{
		if ($this->forbidden) {
			throw new \LogicException('project table read in VERSION mode');
		}
		return $this->projects[$id] ?? null;
	}

	public function version(string $id): ?array
	{
		return $this->versions[$id] ?? null;
	}

	public function landingsMeta(array $ids): array
	{
		$out = [];
		foreach ($ids as $id) {
			if (isset($this->landings[$id])) {
				$l = $this->landings[$id];
				$out[$id] = ['id' => $id, 'project_id' => $l['project_id'], 'name' => $l['name'], 'status' => $l['status'], 'published_version_id' => $l['published_version_id']];
			}
		}
		return $out;
	}

	public function versionsMeta(array $ids): array
	{
		$out = [];
		foreach ($ids as $id) {
			if (isset($this->versions[$id])) {
				$v = $this->versions[$id];
				$out[$id] = ['id' => $id, 'landing_id' => $v['landing_id'], 'number' => $v['number'], 'created_at' => $v['created_at']];
			}
		}
		return $out;
	}

	public function versionIds(string $landingId): array
	{
		return array_values(array_map(static fn (array $v): string => $v['id'], array_filter($this->versions, static fn (array $v): bool => $v['landing_id'] === $landingId)));
	}

	public function landings(?string $projectId, int $limit, int $offset): array
	{
		$all = array_values(array_filter($this->landings, static fn (array $l): bool => $projectId === null || $l['project_id'] === $projectId));
		return array_slice($all, $offset, $limit);
	}

	// ---------------------------------------------------------------- LandingStoreInterface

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
		return null;
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array
	{
		throw new \LogicException('not used by the Resolve tests');
	}

	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		do_action('trl_landing_deleting', $id, $this->get($id));
		unset($this->landings[$id]);
		do_action('trl_landing_deleted', $id);
		return ['id' => $id, 'deleted' => true];
	}

	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used by the Resolve tests');
	}

	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		$all = array_values(array_filter($this->landings, static function (array $l) use ($filters): bool {
			if (isset($filters['project_id']) && $l['project_id'] !== $filters['project_id']) {
				return false;
			}
			return !isset($filters['ids']) || in_array($l['id'], $filters['ids'], true);
		}));
		return ['items' => array_slice($all, $offset, $limit), 'total' => count($all)];
	}

	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
	{
		$l = $this->get($id);
		if ($l['revision'] !== $expectedRevision) {
			throw new TrlException('trl_revision_conflict');
		}
		$l['document'] = $document;
		$l['revision']++;
		$this->landings[$id] = $l;
		$this->saved[] = ['id' => $id, 'action' => $action, 'summary' => $summary, 'document' => $document];
		do_action('trl_landing_saved', $id, $document, $l['revision']);
		return $l;
	}

	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		$this->landings[$id] = array_merge($this->get($id), $fields);
		return $this->landings[$id];
	}

	// ---------------------------------------------------------------- seeding

	public function addProject(string $id, string $name, array $settings = []): void
	{
		$this->projects[$id] = ['id' => $id, 'name' => $name, 'status' => 'active', 'data' => ['settings' => $settings]];
	}

	public function addLanding(string $id, string $projectId, array $document, string $name = 'Landing', ?string $publishedVersionId = null): void
	{
		$this->landings[$id] = ['id' => $id, 'project_id' => $projectId, 'name' => $name, 'status' => $publishedVersionId ? 'published' : 'draft', 'revision' => 1, 'published_version_id' => $publishedVersionId, 'document' => $document];
	}

	public function addVersion(string $id, string $landingId, int $number, array $snapshot): void
	{
		$this->versions[$id] = ['id' => $id, 'landing_id' => $landingId, 'number' => $number, 'snapshot' => $snapshot, 'deps' => $snapshot['deps'] ?? [], 'created_at' => '2026-12-10 00:00:00'];
	}
}
