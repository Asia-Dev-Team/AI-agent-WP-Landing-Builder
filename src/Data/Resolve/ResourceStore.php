<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Shared project objects with revisions.
 *
 * - Every change of the content (payload, key, external_id, status) is a new revision; the history keeps
 *   every revision (trl_resource_revisions). Rollback = a new revision with the content of an old one.
 * - Prepared changes: one draft per resource (`draft_payload` + `draft_base_revision`); it does not change
 *   the revision; diff draft ↔ current; apply makes the draft the next revision — refused with
 *   trl_revision_conflict (reason draft_stale) if the resource got a new revision after the draft was made.
 * - Pages never change by themselves: a working copy follows the latest revision unless it pins one
 *   (`uses.resources.<id>.revision`), a published version holds a copy of the revision in its snapshot.
 *   apply {pin_others: true} pins the working copies that were not selected on the previous revision.
 * - Deleting a resource used by a working copy or by a currently published version is refused
 *   (trl_dependency_conflict with the list); use by older versions is a warning.
 *
 * Record: { id, title, external_id, project_id, type, key, revision, payload, draft, status, created_at,
 *           updated_at, created_by, updated_by }; draft — null or { payload, base_revision, stale }.
 */
final class ResourceStore implements ResourceStoreInterface
{
	public const STATUSES = ['active', 'archived'];

	public const TYPE_RE = '/^[a-z][a-z0-9_]{0,31}$/D';
	public const KEY_RE = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$/D';

	/** @var array<string, array{schema:array, module:string, description:string}> */
	private array $types = [];

	public function __construct(
		private readonly ResourceRowsInterface $rows,
		private readonly DependencyService $deps,
		private readonly LandingReaderInterface $landings,
		private readonly SchemaRegistry $schemas,
		private readonly ?Container $c = null,
	) {
	}

	// ---------------------------------------------------------------- ResourceStoreInterface

	public function get(string $id, ?int $revision = null): array
	{
		$row = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		if ($revision === null || $revision === (int) $row['revision']) {
			return $this->record($row);
		}
		$rev = $this->rows->revision($id, $revision) ?? throw new TrlException('trl_not_found', "Resource {$id} has no revision {$revision}.", [
			Errors::item('trl_not_found', "No revision {$revision}.", '/revision', $id, 'revision_not_found', [1, (int) $row['revision']]),
		]);
		$record = $this->record($row);
		$record['current_revision'] = $record['revision'];
		$record['revision'] = $revision;
		$record['payload'] = $rev['payload'];
		$record['revision_note'] = $rev['note'];
		$record['revision_created_at'] = self::iso($rev['created_at']);
		$record['draft'] = null;
		return $record;
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		$row = $this->rows->findByKey($projectId, $type, $key);
		return $row === null ? null : $this->record($row);
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		$filters = ['project_id' => $projectId];
		if ($type !== null) {
			$filters['type'] = $type;
		}
		$out = [];
		$offset = 0;
		do {
			$page = $this->rows->list($filters, null, 'created_at', 'asc', 100, $offset);
			foreach ($page['items'] as $row) {
				$out[] = $this->record($row);
			}
			$offset += 100;
		} while ($offset < $page['total']);
		return $out;
	}

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
		if (preg_match(self::TYPE_RE, $type) !== 1) {
			throw new \InvalidArgumentException("Bad resource type: {$type}");
		}
		$this->types[$type] = ['schema' => $payloadSchema, 'module' => $module, 'description' => $description];
		$this->schemas->add(self::schemaName($type), $payloadSchema + ['title' => "Resource payload: {$type}", 'description' => $description]);
	}

	public function types(): array
	{
		ksort($this->types);
		return $this->types;
	}

	/** Name of the payload schema of a type: resource-<type> ("link_rule" → "resource-link-rule"). */
	public static function schemaName(string $type): string
	{
		return 'resource-' . str_replace('_', '-', $type);
	}

	// ---------------------------------------------------------------- reads

	/** By external ID of the agent. @throws TrlException trl_not_found */
	public function byExternal(string $externalId): array
	{
		$row = $this->rows->findByExternal($externalId) ?? throw TrlException::notFound('Resource', $externalId);
		return $this->record($row);
	}

	/** Raw current row (for the Resolver), null if missing. */
	public function row(string $id): ?array
	{
		return $this->rows->find($id);
	}

	/**
	 * @param array{project_id?:string, type?:string|list<string>, status?:string, key?:string} $filters
	 * @return array{items: list<array>, total: int}
	 */
	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		$orderBy ??= 'updated_at';
		$allowed = ['key', 'type', 'created_at', 'updated_at', 'id'];
		if (!in_array($orderBy, $allowed, true)) {
			throw TrlException::of('trl_validation_failed', "Cannot sort by {$orderBy}.", null, null, 'not_sortable', $allowed);
		}
		$order = strtolower($order ?? 'desc');
		if ($order !== 'asc' && $order !== 'desc') {
			throw TrlException::of('trl_validation_failed', 'order must be asc or desc.', null, null, 'invalid_order', ['asc', 'desc']);
		}
		$res = $this->rows->list($filters, $search, $orderBy, $order, $limit, $offset);
		$items = [];
		foreach ($res['items'] as $row) {
			$r = $this->record($row);
			if (!$withPayload) {
				unset($r['payload']);
				$r['draft'] = $r['draft'] === null ? null : ['base_revision' => $r['draft']['base_revision'], 'stale' => $r['draft']['stale']];
			}
			$items[] = $r;
		}
		return ['items' => $items, 'total' => $res['total']];
	}

	/** @return array{items: list<array>, total: int} */
	public function revisions(string $id, int $limit, int $offset, bool $withPayload): array
	{
		$this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		$res = $this->rows->revisions($id, $limit, $offset, $withPayload);
		$items = array_map(static function (array $r): array {
			$r['created_at'] = self::iso($r['created_at']);
			return $r;
		}, $res['items']);
		return ['items' => $items, 'total' => $res['total']];
	}

	// ---------------------------------------------------------------- writes

	/**
	 * Create (revision 1).
	 *
	 * @param array{project_id:string, type:string, payload:mixed, key?:?string, external_id?:?string, status?:string} $input
	 */
	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertShape($input, 'resource-create');
		$type = (string) $input['type'];
		$this->assertType($type);
		$projectId = (string) $input['project_id'];
		if (!$this->projectExists($projectId)) {
			throw new TrlException('trl_not_found', "Project not found: {$projectId}", [Errors::item('trl_not_found', 'Project not found.', '/project_id', $projectId, 'project_not_found')]);
		}
		$payload = $input['payload'];
		$this->assertPayload($type, $payload, null, $projectId);
		$key = isset($input['key']) && $input['key'] !== '' ? (string) $input['key'] : null;
		$external = isset($input['external_id']) && $input['external_id'] !== '' ? (string) $input['external_id'] : null;
		$this->assertUnique($projectId, $type, $key, $external, null);

		$now = gmdate('Y-m-d H:i:s');
		$row = [
			'id' => Ids::new('res'),
			'external_id' => $external,
			'project_id' => $projectId,
			'type' => $type,
			'key' => $key,
			'payload' => $payload,
			'revision' => 1,
			'draft_payload' => null,
			'draft_base_revision' => null,
			'status' => (string) ($input['status'] ?? 'active'),
			'created_at' => $now,
			'updated_at' => $now,
			'created_by' => get_current_user_id(),
			'updated_by' => get_current_user_id(),
		];
		if ($dryRun) {
			return $this->record($row);
		}
		return Tx::run(function () use ($row, $note): array {
			$this->rows->insert($row);
			$this->rows->insertRevision($row['id'], 1, $row['payload'], $note);
			$record = $this->record($this->rows->find($row['id']) ?? $row);
			Audit::record('resource.create', 'resource', $row['id'], null, 1, "Created {$row['type']} resource " . self::label($row), null, $note);
			do_action(Hooks::RESOURCE_CHANGED, $record, null);
			return $record;
		});
	}

	/**
	 * Full replacement of the content: payload (required), key, external_id, status (kept when absent).
	 */
	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertShape($input, 'resource-put');
		return $this->write($id, $expectedRevision, $dryRun, function (array $row) use ($input): array {
			foreach (['id', 'type', 'project_id'] as $f) {
				if (array_key_exists($f, $input) && $input[$f] !== $row[$f]) {
					throw TrlException::of('trl_validation_failed', "{$f} of a resource cannot change (duplicate or import it instead).", '/' . $f, (string) $row['id'], 'immutable', [$row[$f]]);
				}
			}
			$next = [
				'payload' => $input['payload'],
				'key' => array_key_exists('key', $input) ? ($input['key'] === '' ? null : $input['key']) : $row['key'],
				'external_id' => array_key_exists('external_id', $input) ? ($input['external_id'] === '' ? null : $input['external_id']) : $row['external_id'],
				'status' => $input['status'] ?? $row['status'],
			];
			return $next;
		}, 'resource.update', $note);
	}

	/**
	 * Partial change of { key, external_id, status, payload }: JSON Patch (paths like /payload/variables/price/value)
	 * or JSON Merge Patch (null removes a member).
	 */
	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		return $this->write($id, $expectedRevision, $dryRun, function (array $row) use ($patch, $jsonPatch): array {
			$editable = ['key' => $row['key'], 'external_id' => $row['external_id'], 'status' => $row['status'], 'payload' => $row['payload']];
			$next = $jsonPatch ? JsonPatch::apply($editable, $patch) : JsonPatch::merge($editable, $patch);
			$unknown = array_diff(array_keys($next), ['key', 'external_id', 'status', 'payload']);
			if ($unknown !== []) {
				throw TrlException::of('trl_validation_failed', 'Only key, external_id, status and payload can be changed.', '/' . reset($unknown), $row['id'], 'not_editable', ['key', 'external_id', 'status', 'payload']);
			}
			if (!array_key_exists('payload', $next)) {
				throw TrlException::of('trl_validation_failed', 'payload cannot be removed.', '/payload', $row['id'], 'required');
			}
			return [
				'payload' => $next['payload'],
				'key' => $next['key'] ?? null,
				'external_id' => $next['external_id'] ?? null,
				'status' => $next['status'] ?? 'active',
			];
		}, 'resource.update', $note);
	}

	/**
	 * Roll back the content to an old revision: a new revision with its payload (key, external_id and status
	 * stay). Working copies that follow the latest revision get it; published versions do not change.
	 */
	public function rollback(string $id, int $toRevision, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$old = $this->rows->revision($id, $toRevision);
		if ($old === null) {
			$this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
			throw new TrlException('trl_not_found', "Resource {$id} has no revision {$toRevision}.", [Errors::item('trl_not_found', "No revision {$toRevision}.", '/revision', $id, 'revision_not_found')]);
		}
		$note = trim("Rollback to revision {$toRevision}. " . ($note ?? ''));
		return $this->write($id, $expectedRevision, $dryRun, static fn (array $row): array => [
			'payload' => $old['payload'],
			'key' => $row['key'],
			'external_id' => $row['external_id'],
			'status' => $row['status'],
		], 'resource.rollback', $note);
	}

	/** Current draft: { resource_id, revision, base_revision, stale, payload, changes }. @throws TrlException trl_data_no_draft */
	public function draft(string $id): array
	{
		$row = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		if ($row['draft_payload'] === null) {
			throw TrlException::of('trl_data_no_draft', "Resource {$id} has no prepared changes.", null, $id, 'no_draft');
		}
		return $this->draftView($row);
	}

	/** Prepare changes: the whole new payload. The draft is based on the current revision. */
	public function setDraft(string $id, mixed $payload, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		return $this->writeDraft($id, $expectedRevision, $dryRun, static fn (array $row): mixed => $payload, $note);
	}

	/**
	 * Prepare changes by a patch over the payload (paths like /variables/price/value): over the existing draft,
	 * or over the current payload when there is no draft. A draft made on an older revision cannot be patched
	 * (trl_revision_conflict, reason draft_stale): replace it with PUT or discard it.
	 */
	public function patchDraft(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		return $this->writeDraft($id, $expectedRevision, $dryRun, function (array $row) use ($patch, $jsonPatch): mixed {
			if ($row['draft_payload'] !== null && (int) $row['draft_base_revision'] !== (int) $row['revision']) {
				throw $this->staleDraft($row);
			}
			$base = $row['draft_payload'] ?? $row['payload'];
			$base = is_array($base) ? $base : [];
			return $jsonPatch ? JsonPatch::apply($base, $patch) : JsonPatch::merge($base, $patch);
		}, $note);
	}

	/** Discard the prepared changes. */
	public function discardDraft(string $id, ?int $expectedRevision, ?string $note = null): array
	{
		return Tx::run(function () use ($id, $expectedRevision, $note): array {
			$row = $this->lockAndCheck($id, $expectedRevision);
			if ($row['draft_payload'] === null) {
				throw TrlException::of('trl_data_no_draft', "Resource {$id} has no prepared changes.", null, $id, 'no_draft');
			}
			$updated = $this->rows->update($id, ['draft_payload' => null, 'draft_base_revision' => null], (int) $row['revision'], false) ?? throw $this->conflict($id, (int) $row['revision']);
			Audit::record('resource.draft_discard', 'resource', $id, (int) $row['revision'], (int) $row['revision'], 'Discarded prepared changes of ' . self::label($row), null, $note);
			return $this->record($updated);
		});
	}

	/**
	 * Field difference. $from / $to: a revision number, "current" or "draft". Default: current → draft.
	 *
	 * @return array{resource_id:string, from:array, to:array, changes:list<array>, draft_stale:?bool, dependents:array}
	 */
	public function diff(string $id, int|string|null $from = null, int|string|null $to = null): array
	{
		$row = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		$from ??= 'current';
		$to ??= 'draft';
		[$fromRef, $fromPayload] = $this->payloadAt($row, $from, 'from');
		[$toRef, $toPayload] = $this->payloadAt($row, $to, 'to');
		return [
			'resource_id' => $id,
			'title' => self::title($row),
			'from' => $fromRef,
			'to' => $toRef,
			'changes' => JsonDiff::diff($fromPayload, $toPayload),
			'draft_stale' => $row['draft_payload'] === null ? null : (int) $row['draft_base_revision'] !== (int) $row['revision'],
			'dependents' => $this->dependents($id),
		];
	}

	/**
	 * Apply the prepared changes: the draft becomes the next revision.
	 *
	 * @param array{note?:?string, pin_others?:bool, landings?:?list<string>} $options
	 *        landings — working copies that take the new revision (default: all that follow the latest);
	 *        selected ones pinned on an older revision are unpinned; pin_others — the other working copies
	 *        that follow the latest revision are pinned on the previous one (they do not take the change)
	 * @return array{id:string, title:string, resource:array, previous_revision:int, revision:int, follows:list<string>, pinned:list<string>, unpinned:list<string>, ignored:list<string>, published:list<array>}
	 */
	public function apply(string $id, ?int $expectedRevision, array $options = [], bool $dryRun = false): array
	{
		$this->assertShape($options, 'resource-apply');
		$note = isset($options['note']) && is_string($options['note']) ? $options['note'] : null;
		$pinOthers = (bool) ($options['pin_others'] ?? false);
		$selected = isset($options['landings']) && is_array($options['landings']) ? array_values(array_map('strval', $options['landings'])) : null;

		$run = function () use ($id, $expectedRevision, $note, $pinOthers, $selected, $dryRun): array {
			$row = $dryRun ? ($this->rows->find($id) ?? throw TrlException::notFound('Resource', $id)) : $this->lockAndCheck($id, $expectedRevision);
			if ($dryRun && $expectedRevision !== null && $expectedRevision !== (int) $row['revision']) {
				throw $this->conflict($id, (int) $row['revision'], $expectedRevision);
			}
			if ($row['draft_payload'] === null) {
				throw TrlException::of('trl_data_no_draft', "Resource {$id} has no prepared changes to apply.", null, $id, 'no_draft');
			}
			if ((int) $row['draft_base_revision'] !== (int) $row['revision']) {
				throw $this->staleDraft($row);
			}
			$this->assertPayload((string) $row['type'], $row['draft_payload'], $id, (string) $row['project_id'], '/draft/payload');
			$previous = (int) $row['revision'];

			$dependents = $this->dependents($id);
			$follows = $pinned = $unpinned = $ignored = [];
			$working = [];
			foreach ($dependents['working'] as $w) {
				$working[$w['landing_id']] = $w;
			}
			if ($selected !== null) {
				foreach ($selected as $lid) {
					if (!isset($working[$lid])) {
						$ignored[] = $lid;
					}
				}
			}
			foreach ($working as $lid => $w) {
				$isSelected = $selected === null || in_array($lid, $selected, true);
				if ($w['pinned_revision'] !== null) {
					if ($selected !== null && $isSelected) {
						$unpinned[] = $lid;
						$follows[] = $lid;
					}
					continue;
				}
				if (!$isSelected && $pinOthers) {
					$pinned[] = $lid;
				} else {
					$follows[] = $lid;
				}
			}
			$published = array_values(array_filter($dependents['versions'], static fn (array $v): bool => $v['current_published']));

			if ($dryRun) {
				$would = $row;
				$would['payload'] = $row['draft_payload'];
				$would['revision'] = $previous + 1;
				$would['draft_payload'] = null;
				$would['draft_base_revision'] = null;
				$record = $this->record($would);
			} else {
				$updated = $this->rows->update($id, ['payload' => $row['draft_payload'], 'draft_payload' => null, 'draft_base_revision' => null], $previous, true)
					?? throw $this->conflict($id, $previous);
				$this->rows->insertRevision($id, (int) $updated['revision'], $updated['payload'], $note);
				$record = $this->record($updated);
				Audit::record('resource.apply', 'resource', $id, $previous, (int) $updated['revision'], 'Applied prepared changes of ' . self::label($row) . ($pinned !== [] ? '; pinned ' . count($pinned) . ' working copies on revision ' . $previous : ''), self::prefixDiff(JsonDiff::diff($row['payload'], $updated['payload']), '/payload'), $note);
				do_action(Hooks::RESOURCE_CHANGED, $record, $previous);
				foreach ($pinned as $lid) {
					$this->pinLanding($lid, $id, $previous, "Pinned resource {$id} on revision {$previous} (revision " . ($previous + 1) . ' applied to other pages).');
				}
				foreach ($unpinned as $lid) {
					$this->pinLanding($lid, $id, null, "Resource {$id} now follows the latest revision (" . ($previous + 1) . ').');
				}
			}
			return [
				'id' => $id,
				'title' => self::title($row),
				'resource' => $record,
				'previous_revision' => $previous,
				'revision' => $previous + 1,
				'follows' => array_values($follows),
				'pinned' => array_values($pinned),
				'unpinned' => array_values($unpinned),
				'ignored' => array_values($ignored),
				'published' => $published,
			];
		};
		return $dryRun ? $run() : Tx::run($run);
	}

	/**
	 * Delete (the caller checked X-Agent-Confirm). Refused while a working copy, a currently published version
	 * or another resource of the project uses it; old versions — warnings.
	 *
	 * @return array{id:string, title:string, deleted:bool, warnings:list<array>}
	 */
	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		$run = function () use ($id, $expectedRevision, $dryRun): array {
			$row = $dryRun ? ($this->rows->find($id) ?? throw TrlException::notFound('Resource', $id)) : $this->lockAndCheck($id, $expectedRevision);
			$referencing = $this->dependents($id)['resources'];
			try {
				$warnings = $this->deps->assertDeletable($row['type'] === 'font' ? 'font' : 'resource', $id);
			} catch (TrlException $e) {
				if ($e->errorCode !== 'trl_dependency_conflict') {
					throw $e;
				}
				$errors = $e->errors;
				foreach ($referencing as $r) {
					$errors[] = Errors::item('trl_dependency_conflict', "Referenced by resource {$r['id']} ({$r['type']}).", null, $r['id'], 'resource');
				}
				throw new TrlException('trl_dependency_conflict', 'The resource is in use: ' . count($errors) . ' dependent object(s).', $errors, null, $e->extra);
			}
			if ($referencing !== []) {
				$errors = [];
				foreach ($referencing as $r) {
					$errors[] = Errors::item('trl_dependency_conflict', "Referenced by resource {$r['id']} ({$r['type']}).", null, $r['id'], 'resource');
				}
				throw new TrlException('trl_dependency_conflict', 'The resource is in use: ' . count($errors) . ' dependent object(s).', $errors);
			}
			if (!$dryRun) {
				$this->rows->delete($id);
				Audit::record('resource.delete', 'resource', $id, (int) $row['revision'], null, 'Deleted ' . $row['type'] . ' resource ' . self::label($row));
				do_action(Hooks::RESOURCE_DELETED, $this->record($row));
			}
			return ['id' => $id, 'title' => self::title($row), 'deleted' => !$dryRun, 'warnings' => $warnings];
		};
		return $dryRun ? $run() : Tx::run($run);
	}

	/**
	 * Copy as a new resource (revision 1, current payload, no draft, no external_id unless given).
	 *
	 * @param array{key?:?string, external_id?:?string, project_id?:string, status?:string} $input
	 */
	public function duplicate(string $id, array $input = [], bool $dryRun = false, ?string $note = null): array
	{
		$this->assertShape($input, 'resource-duplicate');
		$src = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		$projectId = (string) ($input['project_id'] ?? $src['project_id']);
		$key = array_key_exists('key', $input) ? $input['key'] : $this->freeKey($projectId, (string) $src['type'], $src['key']);
		return $this->create([
			'project_id' => $projectId,
			'type' => $src['type'],
			'key' => $key,
			'external_id' => $input['external_id'] ?? null,
			'status' => $input['status'] ?? $src['status'],
			'payload' => $src['payload'],
		], $dryRun, trim("Duplicate of {$id}. " . ($note ?? '')));
	}

	/**
	 * Copy every resource of a project into another one (POST /projects/{id}/duplicate?include=resources):
	 * the current revision becomes revision 1 of a new resource (new id, no external_id, same type, key, status;
	 * no draft); references between the copied resources (ids inside payloads) point to the copies.
	 *
	 * @return array<string, string> old resource id => new resource id
	 */
	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		if (!$this->projectExists($toProject)) {
			throw new TrlException('trl_not_found', "Project not found: {$toProject}", [Errors::item('trl_not_found', 'Project not found.', '/project_id', $toProject, 'project_not_found')]);
		}
		$src = $this->listByProject($fromProject);
		if ($src === []) {
			return [];
		}
		$map = [];
		foreach ($src as $r) {
			$map[$r['id']] = Ids::new('res');
		}
		return Tx::run(function () use ($src, $map, $fromProject, $toProject, $note): array {
			$created = [];
			foreach ($src as $r) {
				$now = gmdate('Y-m-d H:i:s');
				$row = [
					'id' => $map[$r['id']],
					'external_id' => null,
					'project_id' => $toProject,
					'type' => $r['type'],
					'key' => $this->freeKey($toProject, (string) $r['type'], $r['key']),
					'payload' => self::repoint($r['payload'], $map),
					'revision' => 1,
					'draft_payload' => null,
					'draft_base_revision' => null,
					'status' => $r['status'],
					'created_at' => $now,
					'updated_at' => $now,
					'created_by' => get_current_user_id(),
					'updated_by' => get_current_user_id(),
				];
				$this->rows->insert($row);
				$this->rows->insertRevision($row['id'], 1, $row['payload'], trim("Copy of {$r['id']} (project {$fromProject}). " . ($note ?? '')));
				Audit::record('resource.create', 'resource', $row['id'], null, 1, "Copied {$r['type']} resource {$r['id']} from project {$fromProject}", null, $note);
				$created[] = $this->record($this->rows->find($row['id']) ?? $row);
			}
			foreach ($created as $record) {
				do_action(Hooks::RESOURCE_CHANGED, $record, null);
			}
			return $map;
		});
	}

	/** Replace resource ids (string values and object keys) by their copies. @param array<string, string> $map */
	private static function repoint(mixed $v, array $map): mixed
	{
		if (is_string($v)) {
			return $map[$v] ?? $v;
		}
		if (!is_array($v)) {
			return $v;
		}
		$list = array_is_list($v);
		$out = [];
		foreach ($v as $k => $item) {
			$item = self::repoint($item, $map);
			if ($list) {
				$out[] = $item;
			} else {
				$out[is_string($k) && isset($map[$k]) ? $map[$k] : $k] = $item;
			}
		}
		return $out;
	}

	/** Export: { resource_format, exported_at, resource: {…}, revisions? }. */
	public function export(string $id, bool $history = false): array
	{
		$row = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		$out = [
			'resource_format' => 1,
			'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'resource' => [
				'source_id' => $row['id'],
				'type' => $row['type'],
				'key' => $row['key'],
				'external_id' => $row['external_id'],
				'status' => $row['status'],
				'revision' => (int) $row['revision'],
				'payload' => $row['payload'],
			],
		];
		if ($history) {
			$all = [];
			$offset = 0;
			do {
				$page = $this->rows->revisions($id, 100, $offset, true);
				foreach ($page['items'] as $r) {
					$all[] = ['revision' => $r['revision'], 'payload' => $r['payload'] ?? null, 'note' => $r['note'], 'created_at' => self::iso($r['created_at'])];
				}
				$offset += 100;
			} while ($offset < $page['total']);
			usort($all, static fn (array $a, array $b): int => $a['revision'] <=> $b['revision']);
			$out['revisions'] = $all;
		}
		return $out;
	}

	/**
	 * Import an export into a project as a new resource.
	 *
	 * @param array{project_id:string, data:array, key?:?string, external_id?:?string, keep_history?:bool} $body
	 *        keep_history — the exported revisions become the history (renumbered from 1)
	 */
	public function import(array $body, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertShape($body, 'resource-import');
		$data = $body['data'];
		if ((int) ($data['resource_format'] ?? 0) !== 1) {
			throw TrlException::of('trl_validation_failed', 'Unsupported resource_format.', '/data/resource_format', null, 'unsupported_format', [1]);
		}
		$res = $data['resource'];
		$projectId = (string) $body['project_id'];
		$type = (string) $res['type'];
		$key = array_key_exists('key', $body) ? $body['key'] : $this->freeKey($projectId, $type, $res['key'] ?? null);
		$history = !empty($body['keep_history']) && isset($data['revisions']) && is_array($data['revisions']) && $data['revisions'] !== [];
		if (!$history) {
			return $this->create([
				'project_id' => $projectId,
				'type' => $type,
				'key' => $key,
				'external_id' => $body['external_id'] ?? null,
				'status' => $res['status'] ?? 'active',
				'payload' => $res['payload'],
			], $dryRun, trim('Imported' . (isset($res['source_id']) ? " from {$res['source_id']}" : '') . '. ' . ($note ?? '')));
		}
		// With history: revisions 1..n in the exported order, the current payload is the last one.
		$revisions = $data['revisions'];
		usort($revisions, static fn (array $a, array $b): int => ((int) ($a['revision'] ?? 0)) <=> ((int) ($b['revision'] ?? 0)));
		foreach ($revisions as $i => $r) {
			if (!is_array($r) || !array_key_exists('payload', $r)) {
				throw TrlException::of('trl_validation_failed', 'Every revision needs a payload.', "/data/revisions/{$i}/payload", null, 'required');
			}
		}
		$first = $revisions[0];
		return Tx::run(function () use ($projectId, $type, $key, $body, $res, $revisions, $first, $dryRun, $note): array {
			$created = $this->create([
				'project_id' => $projectId,
				'type' => $type,
				'key' => $key,
				'external_id' => $body['external_id'] ?? null,
				'status' => $res['status'] ?? 'active',
				'payload' => $first['payload'],
			], $dryRun, $first['note'] ?? 'Imported revision 1');
			if ($dryRun) {
				$created['payload'] = end($revisions)['payload'];
				$created['revision'] = count($revisions);
				return $created;
			}
			$rev = 1;
			foreach (array_slice($revisions, 1) as $r) {
				$created = $this->write($created['id'], $rev, false, static fn (array $row): array => [
					'payload' => $r['payload'], 'key' => $row['key'], 'external_id' => $row['external_id'], 'status' => $row['status'],
				], 'resource.import', (string) ($r['note'] ?? "Imported revision {$r['revision']}"));
				$rev = (int) $created['revision'];
			}
			Audit::record('resource.import', 'resource', $created['id'], null, $rev, 'Imported with ' . count($revisions) . ' revisions', null, $note);
			return $created;
		});
	}

	// ---------------------------------------------------------------- dependents

	/**
	 * Who uses the resource: working copies (pinned revision or following the latest), version snapshots
	 * (with the revision and whether the version is the published one), resources of the project that
	 * reference it (e.g. a component inside a component).
	 *
	 * @return array{resource_id:string, revision:int, working:list<array>, versions:list<array>, resources:list<array>}
	 */
	public function dependents(string $id): array
	{
		$row = $this->rows->find($id) ?? throw TrlException::notFound('Resource', $id);
		$d = $this->deps->dependents($row['type'] === 'font' ? 'font' : 'resource', $id);
		$working = [];
		foreach ($d['working'] as $w) {
			$working[] = [
				'landing_id' => $w['landing_id'],
				'name' => $w['name'] ?? null,
				'status' => $w['status'] ?? null,
				'pinned_revision' => $w['revision'],
				'follows_latest' => $w['revision'] === null,
				'revision_used' => $w['revision'] ?? (int) $row['revision'],
				'contexts' => $w['contexts'] ?? [$w['context']],
			];
		}
		$versions = [];
		foreach ($d['published'] as $p) {
			$versions[] = [
				'version_id' => $p['version_id'],
				'landing_id' => $p['landing_id'],
				'number' => $p['number'] ?? null,
				'revision' => $p['revision'],
				'current_published' => $p['current'],
				'outdated' => $p['revision'] !== null && $p['revision'] < (int) $row['revision'],
			];
		}
		$referencing = [];
		foreach ($this->listByProject((string) $row['project_id']) as $other) {
			if ($other['id'] !== $id && str_contains(Json::encode($other['payload']), '"' . $id . '"')) {
				$referencing[] = ['id' => $other['id'], 'type' => $other['type'], 'key' => $other['key']];
			}
		}
		return [
			'resource_id' => $id,
			'revision' => (int) $row['revision'],
			'working' => $working,
			'versions' => $versions,
			'resources' => $referencing,
		];
	}

	// ---------------------------------------------------------------- record shape

	public function record(array $row): array
	{
		$draft = null;
		if (($row['draft_payload'] ?? null) !== null) {
			$draft = [
				'payload' => $row['draft_payload'],
				'base_revision' => (int) $row['draft_base_revision'],
				'stale' => (int) $row['draft_base_revision'] !== (int) $row['revision'],
			];
		}
		return [
			'id' => (string) $row['id'],
			'title' => self::title($row),
			'external_id' => $row['external_id'] ?? null,
			'project_id' => (string) $row['project_id'],
			'type' => (string) $row['type'],
			'key' => $row['key'] ?? null,
			'revision' => (int) $row['revision'],
			'payload' => $row['payload'],
			'draft' => $draft,
			'status' => (string) ($row['status'] ?? 'active'),
			'created_at' => self::iso($row['created_at'] ?? null),
			'updated_at' => self::iso($row['updated_at'] ?? null),
			'created_by' => (int) ($row['created_by'] ?? 0),
			'updated_by' => (int) ($row['updated_by'] ?? 0),
		];
	}

	public static function title(array $row): string
	{
		return self::label($row) . ' · ' . $row['id'];
	}

	// ---------------------------------------------------------------- internals

	private static function label(array $row): string
	{
		$key = $row['key'] ?? null;
		return is_string($key) && $key !== '' ? $key : (string) $row['type'];
	}

	/**
	 * A content change as a new revision.
	 *
	 * @param callable(array): array{payload:mixed, key:?string, external_id:?string, status:string} $change
	 */
	private function write(string $id, ?int $expectedRevision, bool $dryRun, callable $change, string $action, ?string $note): array
	{
		$run = function () use ($id, $expectedRevision, $dryRun, $change, $action, $note): array {
			$row = $dryRun ? ($this->rows->find($id) ?? throw TrlException::notFound('Resource', $id)) : $this->lockAndCheck($id, $expectedRevision);
			if ($dryRun && $expectedRevision !== null && $expectedRevision !== (int) $row['revision']) {
				throw $this->conflict($id, (int) $row['revision'], $expectedRevision);
			}
			$next = $change($row);
			if (!in_array($next['status'], self::STATUSES, true)) {
				throw TrlException::of('trl_validation_failed', 'Unknown status.', '/status', $id, 'enum', self::STATUSES);
			}
			if ($next['key'] !== null && (!is_string($next['key']) || preg_match(self::KEY_RE, $next['key']) !== 1)) {
				throw TrlException::of('trl_validation_failed', 'key must match ' . trim(self::KEY_RE, '/D') . '.', '/key', $id, 'pattern');
			}
			if ($next['external_id'] !== null && (!is_string($next['external_id']) || $next['external_id'] === '' || mb_strlen($next['external_id']) > 191)) {
				throw TrlException::of('trl_validation_failed', 'external_id must be a string of 1–191 characters.', '/external_id', $id, 'maxLength');
			}
			$this->assertPayload((string) $row['type'], $next['payload'], $id, (string) $row['project_id']);
			$this->assertUnique((string) $row['project_id'], (string) $row['type'], $next['key'], $next['external_id'], $id);
			$same = Json::equals($row['payload'], $next['payload']) && $row['key'] === $next['key'] && $row['external_id'] === $next['external_id'] && $row['status'] === $next['status'];
			if ($same) {
				return $this->record($row) + ['unchanged' => true];
			}
			if ($dryRun) {
				$would = array_merge($row, $next, ['revision' => (int) $row['revision'] + 1, 'updated_at' => gmdate('Y-m-d H:i:s')]);
				return $this->record($would);
			}
			$previous = (int) $row['revision'];
			$updated = $this->rows->update($id, $next, $previous, true) ?? throw $this->conflict($id, $previous);
			$this->rows->insertRevision($id, (int) $updated['revision'], $updated['payload'], $note);
			$record = $this->record($updated);
			$diff = self::prefixDiff(JsonDiff::diff($row['payload'], $updated['payload']), '/payload');
			foreach (['key', 'external_id', 'status'] as $f) {
				if ($row[$f] !== $updated[$f]) {
					$diff[] = ['op' => 'replace', 'path' => '/' . $f, 'old' => $row[$f], 'value' => $updated[$f]];
				}
			}
			Audit::record($action, 'resource', $id, $previous, (int) $updated['revision'], ucfirst(str_replace('resource.', '', $action)) . ' ' . $row['type'] . ' resource ' . self::label($updated) . " → revision {$updated['revision']}", $diff, $note);
			do_action(Hooks::RESOURCE_CHANGED, $record, $previous);
			return $record;
		};
		return $dryRun ? $run() : Tx::run($run);
	}

	/** @param callable(array): mixed $payloadOf */
	private function writeDraft(string $id, ?int $expectedRevision, bool $dryRun, callable $payloadOf, ?string $note): array
	{
		$run = function () use ($id, $expectedRevision, $dryRun, $payloadOf, $note): array {
			$row = $dryRun ? ($this->rows->find($id) ?? throw TrlException::notFound('Resource', $id)) : $this->lockAndCheck($id, $expectedRevision);
			if ($dryRun && $expectedRevision !== null && $expectedRevision !== (int) $row['revision']) {
				throw $this->conflict($id, (int) $row['revision'], $expectedRevision);
			}
			$payload = $payloadOf($row);
			$this->assertPayload((string) $row['type'], $payload, $id, (string) $row['project_id'], '/payload');
			$row2 = $row;
			$row2['draft_payload'] = $payload;
			$row2['draft_base_revision'] = (int) $row['revision'];
			if ($dryRun) {
				return $this->draftView($row2);
			}
			$updated = $this->rows->update($id, ['draft_payload' => $payload, 'draft_base_revision' => (int) $row['revision']], (int) $row['revision'], false)
				?? throw $this->conflict($id, (int) $row['revision']);
			Audit::record('resource.draft', 'resource', $id, (int) $row['revision'], (int) $row['revision'], 'Prepared changes of ' . self::label($row), self::prefixDiff(JsonDiff::diff($row['payload'], $payload), '/draft/payload'), $note);
			return $this->draftView($updated);
		};
		return $dryRun ? $run() : Tx::run($run);
	}

	private function draftView(array $row): array
	{
		return [
			'id' => (string) $row['id'],
			'title' => self::title($row),
			'resource_id' => (string) $row['id'],
			'revision' => (int) $row['revision'],
			'base_revision' => (int) $row['draft_base_revision'],
			'stale' => (int) $row['draft_base_revision'] !== (int) $row['revision'],
			'payload' => $row['draft_payload'],
			'changes' => JsonDiff::diff($row['payload'], $row['draft_payload']),
		];
	}

	/** @return array{0: array, 1: mixed} reference and payload at a point: revision number, "current" or "draft" */
	private function payloadAt(array $row, int|string $at, string $param): array
	{
		if ($at === 'draft') {
			if ($row['draft_payload'] === null) {
				throw TrlException::of('trl_data_no_draft', "Resource {$row['id']} has no prepared changes.", null, (string) $row['id'], 'no_draft');
			}
			return [['draft' => true, 'base_revision' => (int) $row['draft_base_revision']], $row['draft_payload']];
		}
		if ($at === 'current') {
			return [['revision' => (int) $row['revision']], $row['payload']];
		}
		if (is_string($at) && !ctype_digit($at)) {
			throw TrlException::of('trl_validation_failed', "{$param} must be a revision number, \"current\" or \"draft\".", null, (string) $row['id'], 'invalid_revision', ['current', 'draft']);
		}
		$n = (int) $at;
		if ($n === (int) $row['revision']) {
			return [['revision' => $n], $row['payload']];
		}
		$rev = $this->rows->revision((string) $row['id'], $n) ?? throw new TrlException('trl_not_found', "Resource {$row['id']} has no revision {$n}.", [Errors::item('trl_not_found', "No revision {$n}.", null, (string) $row['id'], 'revision_not_found')]);
		return [['revision' => $n], $rev['payload']];
	}

	private function lockAndCheck(string $id, ?int $expectedRevision): array
	{
		$row = $this->rows->lock($id) ?? throw TrlException::notFound('Resource', $id);
		if ($expectedRevision !== null && $expectedRevision !== (int) $row['revision']) {
			throw $this->conflict($id, (int) $row['revision'], $expectedRevision);
		}
		return $row;
	}

	private function conflict(string $id, int $current, ?int $expected = null): TrlException
	{
		$msg = "Resource {$id} was changed by another request" . ($expected !== null ? ": expected revision {$expected}, current {$current}." : '.');
		return new TrlException('trl_revision_conflict', $msg, [Errors::item('trl_revision_conflict', $msg, '/revision', $id, 'stale_revision', [$current])], null, ['current_revision' => $current]);
	}

	private function staleDraft(array $row): TrlException
	{
		$msg = "The prepared changes of {$row['id']} were made on revision {$row['draft_base_revision']}, the resource is now at revision {$row['revision']}. Review the diff and prepare the changes again (PUT /resources/{id}/draft), or discard them.";
		return new TrlException('trl_revision_conflict', $msg, [
			Errors::item('trl_revision_conflict', $msg, '/draft/base_revision', (string) $row['id'], 'draft_stale', [(int) $row['revision']]),
		], null, ['current_revision' => (int) $row['revision'], 'draft_base_revision' => (int) $row['draft_base_revision']]);
	}

	/** Pin (or unpin with null) a resource revision in a working copy through the landing store. */
	private function pinLanding(string $landingId, string $resourceId, ?int $revision, string $summary): void
	{
		if ($this->c === null || !$this->c->has(LandingStoreInterface::class)) {
			throw new TrlException('trl_internal', 'Pinning needs the landing store (Data module).');
		}
		$store = $this->c->get(LandingStoreInterface::class);
		$landing = $store->get($landingId);
		$doc = $landing['document'] ?? [];
		$uses = is_array($doc['uses'] ?? null) ? $doc['uses'] : [];
		$resources = is_array($uses['resources'] ?? null) ? $uses['resources'] : [];
		$entry = is_array($resources[$resourceId] ?? null) ? $resources[$resourceId] : [];
		if ($revision === null) {
			unset($entry['revision']);
		} else {
			$entry['revision'] = $revision;
		}
		$resources[$resourceId] = $entry === [] ? new \stdClass() : $entry;
		$uses['resources'] = $resources;
		$doc['uses'] = $uses;
		$store->saveDocument($landingId, $doc, (int) $landing['revision'], 'landing.pin', $summary);
	}

	private function projectExists(string $projectId): bool
	{
		if ($this->c !== null && $this->c->has(ProjectStoreInterface::class)) {
			return $this->c->get(ProjectStoreInterface::class)->exists($projectId);
		}
		return $this->landings->project($projectId) !== null;
	}

	/** First free key: key, key-copy, key-copy-2, … (null stays null). */
	private function freeKey(string $projectId, string $type, ?string $key): ?string
	{
		if ($key === null || $key === '') {
			return null;
		}
		if ($this->rows->findByKey($projectId, $type, $key) === null) {
			return $key;
		}
		$base = mb_substr($key, 0, 170) . '-copy';
		$candidate = $base;
		for ($i = 2; $this->rows->findByKey($projectId, $type, $candidate) !== null; $i++) {
			$candidate = $base . '-' . $i;
		}
		return $candidate;
	}

	private function assertShape(array $input, string $schema): void
	{
		$errors = $this->schemas->validate($schema, $input);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}

	private function assertType(string $type): void
	{
		if (!isset($this->types[$type])) {
			throw TrlException::of('trl_data_unknown_resource_type', "Unknown resource type: {$type}.", '/type', null, 'unknown_type', array_keys($this->types()));
		}
	}

	/**
	 * Payload against the schema of its type, then the integrity checks of the owner module (filter
	 * Hooks::VALIDATE_RESOURCE → Errors::item list; a path inside the payload, e.g. "/members/0", is prefixed with $base).
	 */
	private function assertPayload(string $type, mixed $payload, ?string $id, ?string $projectId, string $base = '/payload'): void
	{
		$this->assertType($type);
		$errors = $this->schemas->validate(self::schemaName($type), $payload, $base, $id);
		if ($errors !== []) {
			throw TrlException::validation($errors, "The payload does not match the schema of type {$type} (GET /schema/" . self::schemaName($type) . ').');
		}
		$more = apply_filters(Hooks::VALIDATE_RESOURCE, [], $type, $payload, $projectId, $id);
		foreach (is_array($more) ? $more : [] as $e) {
			if (!is_array($e) || !isset($e['code']) || !is_string($e['code'])) {
				continue;
			}
			$path = $e['path'] ?? null;
			if (!is_string($path) || $path === '') {
				$e['path'] = $base;
			} elseif (!str_starts_with($path, $base . '/') && $path !== $base) {
				$e['path'] = $base . $path;
			}
			$e['entity_id'] ??= $id;
			$errors[] = $e;
		}
		if ($errors !== []) {
			throw TrlException::validation($errors, "The payload of type {$type} is invalid: " . count($errors) . ' problem(s).');
		}
	}

	private function assertUnique(string $projectId, string $type, ?string $key, ?string $external, ?string $selfId): void
	{
		$errors = [];
		if ($key !== null) {
			$other = $this->rows->findByKey($projectId, $type, $key);
			if ($other !== null && $other['id'] !== $selfId) {
				$errors[] = Errors::item('trl_conflict', "Key \"{$key}\" is already used by {$other['id']} ({$type}, this project).", '/key', $other['id'], 'duplicate');
			}
		}
		if ($external !== null) {
			$other = $this->rows->findByExternal($external);
			if ($other !== null && $other['id'] !== $selfId) {
				$errors[] = Errors::item('trl_conflict', "external_id \"{$external}\" is already used by {$other['id']}.", '/external_id', $other['id'], 'duplicate');
			}
		}
		if ($errors !== []) {
			throw new TrlException('trl_conflict', 'Duplicate identifier.', $errors);
		}
	}

	/** @param list<array> $diff */
	private static function prefixDiff(array $diff, string $prefix): array
	{
		foreach ($diff as &$d) {
			$d['path'] = $prefix . $d['path'];
		}
		return $diff;
	}

	public static function iso(?string $date): ?string
	{
		if ($date === null || $date === '') {
			return null;
		}
		return str_replace(' ', 'T', substr($date, 0, 19)) . 'Z';
	}
}
