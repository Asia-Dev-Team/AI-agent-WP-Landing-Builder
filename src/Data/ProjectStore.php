<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Projects: containers of landings and shared resources. data.settings — project-level overrides
 * of the constructor defaults (read by the Resolver through settings()); data.publish — shared publishing
 * parameters. Deleting is allowed only for an empty project (no landings, templates or resources).
 *
 * Record: id, title, external_id, name, status, data {settings, publish}, revision, created_at,
 * updated_at, created_by, updated_by (+ counts for a single project).
 */
final class ProjectStore implements ProjectStoreInterface
{
	public const STATUSES = ['active', 'archived'];

	/** Action after a project is created or changed (inside the transaction): (string $projectId, int $revision). */
	public const SAVED_ACTION = 'trl_project_saved';

	/** Action after a project is deleted (inside the transaction): (string $projectId). */
	public const DELETED_ACTION = 'trl_project_deleted';

	/** What POST /projects/{id}/duplicate can copy besides the project itself. */
	public const INCLUDE = ['resources', 'templates', 'media'];

	public function __construct(private readonly Container $c)
	{
	}

	public function repository(): ProjectRepository
	{
		return $this->c->get(ProjectRepository::class);
	}

	// ---------------------------------------------------------------- reading

	/** ProjectStoreInterface. @throws TrlException trl_not_found */
	public function get(string $id, bool $withCounts = false): array
	{
		$row = $this->repository()->get($id);
		return $this->present($row, $withCounts ? $this->counts($id) : null);
	}

	public function exists(string $id): bool
	{
		return $this->repository()->find($id) !== null;
	}

	/** ProjectStoreInterface: data.settings of the project ([] if none or no such project). */
	public function settings(string $projectId): array
	{
		$row = $this->repository()->find($projectId);
		$data = is_array($row['data'] ?? null) ? $row['data'] : [];
		return is_array($data['settings'] ?? null) ? $data['settings'] : [];
	}

	public function findByExternal(string $externalId): ?array
	{
		$row = $this->repository()->findByExternal($externalId);
		return $row === null ? null : $this->present($row, $this->counts((string) $row['id']));
	}

	/** @return array{items: list<array>, total: int} */
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array
	{
		$res = $this->repository()->list($filters, $search, $orderBy, $order, $limit, $offset);
		return ['items' => array_map(fn (array $row): array => $this->present($row), $res['items']), 'total' => $res['total']];
	}

	/** @return array{landings: int, templates: int, resources: int, media: int} */
	public function counts(string $id): array
	{
		$copier = new ResourceCopier($this->c);
		return [
			'landings' => $this->c->get(LandingRepository::class)->countByProject($id),
			'templates' => $this->c->get(TemplateRepository::class)->countByProject($id),
			'resources' => $copier->countResources($id),
			'media' => $copier->countMedia($id),
		];
	}

	public function present(array $row, ?array $counts = null): array
	{
		$data = is_array($row['data'] ?? null) ? $row['data'] : [];
		$out = [
			'id' => (string) $row['id'],
			'title' => Present::title((string) ($row['name'] ?? ''), (string) $row['id']),
			'external_id' => Present::nullableString($row['external_id'] ?? null),
			'name' => (string) ($row['name'] ?? ''),
			'status' => (string) ($row['status'] ?? 'active'),
			'data' => [
				'settings' => is_array($data['settings'] ?? null) ? $data['settings'] : [],
				'publish' => is_array($data['publish'] ?? null) ? $data['publish'] : [],
			],
			'revision' => (int) ($row['revision'] ?? 1),
			'created_at' => Present::date($row['created_at'] ?? null),
			'updated_at' => Present::date($row['updated_at'] ?? null),
			'created_by' => (int) ($row['created_by'] ?? 0),
			'updated_by' => (int) ($row['updated_by'] ?? 0),
		];
		if ($counts !== null) {
			$out['counts'] = $counts;
		}
		return $out;
	}

	// ---------------------------------------------------------------- writing

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('project-create', $input);
		$note ??= self::noteOf($input);
		$row = [
			'name' => trim((string) $input['name']),
			'status' => (string) ($input['status'] ?? 'active'),
			'external_id' => isset($input['external_id']) ? (string) $input['external_id'] : null,
			'data' => self::data($input['data'] ?? []),
		];
		$this->assertExternalFree($row['external_id'], null);
		if ($dryRun) {
			$now = gmdate('Y-m-d H:i:s');
			return $this->present($row + ['id' => Ids::new('prj'), 'revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => get_current_user_id(), 'updated_by' => get_current_user_id()]) + ['dry_run' => true];
		}
		$id = Tx::run(function () use ($row, $note): string {
			$id = (string) $this->repository()->insert($row);
			Audit::record('create', 'project', $id, null, 1, "Created project «{$row['name']}».", null, $note);
			do_action(self::SAVED_ACTION, $id, 1);
			return $id;
		});
		return $this->get($id, true);
	}

	/** PUT: name, status (default active) and data (default empty) are replaced; external_id only when given. */
	public function replace(string $id, array $input, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('project-create', $input);
		$note ??= self::noteOf($input);
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$next = [
			'name' => $input['name'],
			'status' => $input['status'] ?? 'active',
			'external_id' => array_key_exists('external_id', $input) ? $input['external_id'] : Present::nullableString($current['external_id']),
			'data' => $input['data'] ?? [],
		];
		return $this->write($current, $next, $expectedRevision, $dryRun, $note);
	}

	/** PATCH: JSON Merge Patch or JSON Patch over {name, status, external_id, data}. */
	public function patch(string $id, array $patch, bool $jsonPatch, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$rep = $this->editable($current);
		$next = $jsonPatch ? JsonPatch::apply($rep, $patch) : JsonPatch::merge($rep, $patch);
		$this->assertValid('project-create', $next);
		$next += ['status' => 'active', 'external_id' => null, 'data' => []];
		return $this->write($current, $next, $expectedRevision, $dryRun, $note);
	}

	/**
	 * Delete an empty project (no landings, templates, resources); its media bindings are removed (the
	 * attachments stay).
	 */
	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$this->assertEmpty($id);
		$result = ['id' => $id, 'title' => Present::title((string) $current['name'], $id), 'deleted' => !$dryRun];
		if ($dryRun) {
			return $result + ['dry_run' => true];
		}
		Tx::run(function () use ($id, $expectedRevision, $current, $note): void {
			$this->repository()->lockForUpdate($id);   // landing creation locks the project too
			$this->assertEmpty($id);
			(new ResourceCopier($this->c))->unbindMedia($id);
			if (!$this->repository()->delete($id, $expectedRevision)) {
				throw TrlException::notFound('Project', $id);
			}
			Audit::record('delete', 'project', $id, $expectedRevision, null, "Deleted project «{$current['name']}».", null, $note);
			do_action(self::DELETED_ACTION, $id);
		});
		return $result;
	}

	/**
	 * Copy of a project: name (+ data.copy_suffix), status and data; include: resources (new IDs),
	 * templates (references to copied resources re-pointed), media (bindings). Landings are not copied.
	 */
	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('project-duplicate', $input);
		$note ??= self::noteOf($input);
		$source = $this->repository()->get($id);
		$include = array_values(array_unique((array) ($input['include'] ?? [])));
		$name = isset($input['name']) ? trim((string) $input['name']) : mb_substr((string) $source['name'] . (string) $this->c->get(Defaults::class)->get('data.copy_suffix'), 0, 255);
		$sourceData = is_array($source['data'] ?? null) ? $source['data'] : [];
		$row = [
			'name' => $name,
			'status' => (string) ($input['status'] ?? $source['status']),
			'external_id' => isset($input['external_id']) ? (string) $input['external_id'] : null,
			'data' => self::data($sourceData),
		];
		$this->assertExternalFree($row['external_id'], null);
		if ($dryRun) {
			$counts = $this->counts($id);
			$now = gmdate('Y-m-d H:i:s');
			return $this->present($row + ['id' => Ids::new('prj'), 'revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => get_current_user_id(), 'updated_by' => get_current_user_id()])
				+ ['source_id' => $id, 'include' => $include, 'would_copy' => array_intersect_key($counts, array_flip($include)), 'dry_run' => true];
		}
		[$newId, $copied] = Tx::run(function () use ($id, $row, $include, $note): array {
			$newId = (string) $this->repository()->insert($row);
			$copier = new ResourceCopier($this->c);
			$copied = [];
			$resources = [];
			if (in_array('resources', $include, true)) {
				$resources = $copier->copyResources($id, $newId, $note);
				$copied['resources'] = $resources;
			}
			if (in_array('templates', $include, true)) {
				$copied['templates'] = $this->c->get(TemplateStore::class)->copyProjectTemplates($id, $newId, $resources, $note);
			}
			if (in_array('media', $include, true)) {
				$copied['media'] = $copier->copyMedia($id, $newId);
			}
			Audit::record('duplicate', 'project', $newId, null, 1, "Copy of project {$id}" . ($include !== [] ? ' with ' . implode(', ', $include) : '') . '.', null, $note);
			do_action(self::SAVED_ACTION, $newId, 1);
			return [$newId, $copied];
		});
		return $this->get($newId, true) + ['source_id' => $id, 'copied' => $copied];
	}

	// ---------------------------------------------------------------- internals

	private static function noteOf(array $input): ?string
	{
		return isset($input['note']) && is_string($input['note']) ? $input['note'] : null;
	}

	/** @param array{name: mixed, status: mixed, external_id: mixed, data: mixed} $next */
	private function write(array $current, array $next, int $expectedRevision, bool $dryRun, ?string $note): array
	{
		$id = (string) $current['id'];
		$fields = [
			'name' => trim((string) $next['name']),
			'status' => (string) $next['status'],
			'external_id' => $next['external_id'] === null ? null : (string) $next['external_id'],
			'data' => self::data(is_array($next['data']) ? $next['data'] : []),
		];
		$old = $this->editable($current);
		$diff = JsonDiff::diff($old, ['name' => $fields['name'], 'status' => $fields['status'], 'external_id' => $fields['external_id'], 'data' => self::plain($fields['data'])]);
		if ($diff === []) {
			return $this->present($current, $this->counts($id)) + ['unchanged' => true] + ($dryRun ? ['dry_run' => true] : []);
		}
		if ($fields['external_id'] !== $old['external_id']) {
			$this->assertExternalFree($fields['external_id'], $id);
		}
		if ($dryRun) {
			return $this->present(array_merge($current, $fields, ['data' => self::plain($fields['data']), 'revision' => $expectedRevision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')])) + ['dry_run' => true];
		}
		Tx::run(function () use ($id, $fields, $expectedRevision, $diff, $note): void {
			$row = $this->repository()->update($id, $fields, $expectedRevision);
			Audit::record('update', 'project', $id, $expectedRevision, (int) $row['revision'], "Updated project «{$fields['name']}».", $diff, $note);
			do_action(self::SAVED_ACTION, $id, (int) $row['revision']);
		});
		return $this->get($id, true);
	}

	/** @return array{name: string, status: string, external_id: ?string, data: array{settings: array, publish: array}} */
	private function editable(array $row): array
	{
		$p = $this->present($row);
		return ['name' => $p['name'], 'status' => $p['status'], 'external_id' => $p['external_id'], 'data' => $p['data']];
	}

	/** data as stored: both keys, empty objects as {}. */
	private static function data(mixed $data): array
	{
		$data = is_array($data) ? $data : [];
		$obj = static fn (mixed $v): mixed => is_array($v) && $v !== [] ? $v : new \stdClass();
		return ['settings' => $obj($data['settings'] ?? []), 'publish' => $obj($data['publish'] ?? [])];
	}

	/** @return array{settings: array, publish: array} */
	private static function plain(array $data): array
	{
		return [
			'settings' => is_array($data['settings']) ? $data['settings'] : [],
			'publish' => is_array($data['publish']) ? $data['publish'] : [],
		];
	}

	private function assertEmpty(string $id): void
	{
		$landings = $this->c->get(LandingRepository::class)->list(['project_id' => $id], null, 'created_at', 'asc', 20, 0, ['name']);
		$templates = $this->c->get(TemplateRepository::class)->list(['project_id' => $id], null, 'created_at', 'asc', 20, 0, ['name']);
		$copier = new ResourceCopier($this->c);
		$resources = $copier->countResources($id);
		if ($landings['total'] === 0 && $templates['total'] === 0 && $resources === 0) {
			return;
		}
		$items = [];
		$dependents = [];
		foreach (['landing' => $landings, 'template' => $templates] as $type => $res) {
			if ($res['total'] > 0) {
				$items[] = Errors::item('trl_dependency_conflict', "Project has {$res['total']} {$type}(s): delete them first.", null, $id, "has_{$type}s");
				foreach ($res['items'] as $r) {
					$dependents[] = ['type' => $type, 'id' => (string) $r['id'], 'name' => (string) $r['name']];
				}
			}
		}
		if ($resources > 0) {
			$items[] = Errors::item('trl_dependency_conflict', "Project has {$resources} shared resource(s): delete them first.", null, $id, 'has_resources');
			array_push($dependents, ...$copier->sampleResources($id));
		}
		throw new TrlException('trl_dependency_conflict', "Project {$id} is not empty.", $items, null, ['dependents' => $dependents]);
	}

	private function assertExternalFree(?string $externalId, ?string $selfId): void
	{
		if ($externalId === null) {
			return;
		}
		$found = $this->repository()->findByExternal($externalId);
		if ($found !== null && (string) $found['id'] !== $selfId) {
			throw TrlException::of('trl_conflict', "external_id \"{$externalId}\" is already used by project {$found['id']}.", '/external_id', (string) $found['id'], 'duplicate');
		}
	}

	private function assertRevision(string $id, int $current, int $expected): void
	{
		if ($current === $expected) {
			return;
		}
		$message = sprintf('Project %s was changed by another request: expected revision %d, current %d.', $id, $expected, $current);
		throw new TrlException('trl_revision_conflict', $message, [
			Errors::item('trl_revision_conflict', $message, '/revision', $id, 'stale_revision', [$current]),
		], null, ['current_revision' => $current, 'expected_revision' => $expected]);
	}

	private function assertValid(string $schema, array $input): void
	{
		$errors = $this->c->get(SchemaRegistry::class)->validate($schema, $input);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}
}
