<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Operations of the media API (MediaController is the HTTP layer): search, entity, metadata changes,
 * focal point, project binding, usage, checks, derivatives, replacement and safe deletion.
 *
 * Rules: WordPress fields (alt, title, caption, description) and the file are
 * changed only for attachments uploaded through the module (owned) that the rest of the site does not
 * use; other attachments get per-use overrides in the media reference, or are edited through
 * wp/v2/media. Module data (focal point, external_id, project binding) can be set on any attachment.
 * Deletion — only owned attachments used nowhere: no working copy, no current published version
 * (old versions — a warning), nothing on the site.
 */
final class MediaManager
{
	public const WP_FIELDS = ['alt', 'title', 'caption', 'description'];

	/**
	 * @param \Closure(): ?DependencyServiceInterface $deps
	 * @param \Closure(string, array): array $createJob type, params → job
	 * @param \Closure(): ?array $activeDerivativesJob
	 * @param \Closure(string): bool $projectExists
	 * @param \Closure(): array $settings
	 */
	public function __construct(
		private readonly LibraryInterface $library,
		private readonly MetaStore $store,
		private readonly MediaService $service,
		private readonly Derivatives $derivatives,
		private readonly ImageRenderer $renderer,
		private readonly Uploader $uploader,
		private readonly UsageFinder $usage,
		private readonly Checker $checker,
		private readonly SchemaRegistry $schemas,
		private readonly \Closure $deps,
		private readonly \Closure $createJob,
		private readonly \Closure $activeDerivativesJob,
		private readonly \Closure $projectExists,
		private readonly \Closure $settings,
	) {
	}

	/** @throws TrlException trl_media_not_found */
	public function requireAttachment(int $id): array
	{
		$att = $this->service->att($id);
		if ($att === null) {
			throw new TrlException('trl_media_not_found', "Attachment {$id} not found in the media library.", [Errors::item('trl_media_not_found', null, null, (string) $id)]);
		}
		return $att;
	}

	public function entity(int $id, bool $full = true): array
	{
		$att = $this->requireAttachment($id);
		$counts = $this->store->dependentCounts([$id])[$id] ?? ['landings' => 0, 'versions' => 0];
		return $this->service->present($att, $this->service->row($id), $this->store->projects($id), $counts, $full);
	}

	public function revision(int $id): int
	{
		return (int) ($this->service->row($id)['revision'] ?? 0);
	}

	/**
	 * Search and filter the media library.
	 *
	 * @param array{search?: string, mime?: string, kind?: string, project?: string, used?: string, owned?: string, orderby?: string, order?: string} $q
	 * @return array{items: list<array>, total: int}
	 */
	public function list(array $q, int $limit, int $offset): array
	{
		global $wpdb;
		$meta = $this->store->table();
		$mp = $this->store->table('media_projects');
		$join = '';
		$where = ["p.post_type = 'attachment'", "p.post_status = 'inherit'"];
		$args = [];
		$search = trim((string) ($q['search'] ?? ''));
		if ($search !== '') {
			$join .= " LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'"
				. " LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_wp_attachment_image_alt'"
				. " LEFT JOIN `{$meta}` m ON m.attachment_id = p.ID";
			$where[] = '(p.post_title LIKE %s OR f.meta_value LIKE %s OR a.meta_value LIKE %s OR m.original_name LIKE %s OR p.post_excerpt LIKE %s)';
			$like = '%' . $wpdb->esc_like($search) . '%';
			array_push($args, $like, $like, $like, $like, $like);
		}
		$mime = trim((string) ($q['mime'] ?? ''));
		if ($mime !== '') {
			if (preg_match('/^[a-z]+\/[a-z0-9.+-]+$/', $mime) === 1) {
				$where[] = 'p.post_mime_type = %s';
				$args[] = $mime;
			} elseif (preg_match('/^[a-z]+$/', $mime) === 1) {
				$where[] = 'p.post_mime_type LIKE %s';
				$args[] = $mime . '/%';
			} else {
				throw TrlException::of('trl_validation_failed', 'mime must be a MIME type (image/jpeg) or its top level (image).', '/mime', null, 'invalid_mime');
			}
		}
		$kind = (string) ($q['kind'] ?? '');
		if ($kind !== '') {
			$mimes = match ($kind) {
				'image' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'],
				'svg' => ['image/svg+xml'],
				'icon' => ['image/x-icon', 'image/vnd.microsoft.icon'],
				'video' => ['video/mp4', 'video/webm'],
				'document' => ['application/pdf'],
				default => throw TrlException::of('trl_validation_failed', 'Unknown kind.', '/kind', null, 'invalid_kind', ['image', 'svg', 'icon', 'video', 'document']),
			};
			$where[] = 'p.post_mime_type IN (' . implode(', ', array_fill(0, count($mimes), '%s')) . ')';
			array_push($args, ...$mimes);
		}
		$project = (string) ($q['project'] ?? '');
		if ($project === 'none') {
			$where[] = "NOT EXISTS (SELECT 1 FROM `{$mp}` mp WHERE mp.attachment_id = p.ID)";
		} elseif ($project !== '') {
			$where[] = "EXISTS (SELECT 1 FROM `{$mp}` mp WHERE mp.attachment_id = p.ID AND mp.project_id = %s)";
			$args[] = $project;
		}
		$owned = self::flag($q['owned'] ?? null, '/owned');
		if ($owned !== null) {
			$where[] = ($owned ? '' : 'NOT ') . "EXISTS (SELECT 1 FROM `{$meta}` mo WHERE mo.attachment_id = p.ID AND mo.owned = 1)";
		}
		$used = self::flag($q['used'] ?? null, '/used');
		if ($used !== null) {
			$ids = $this->store->usedIds();
			if ($ids === []) {
				$where[] = $used ? '0 = 1' : '1 = 1';
			} else {
				$where[] = 'p.ID ' . ($used ? 'IN' : 'NOT IN') . ' (' . implode(', ', array_fill(0, count($ids), '%d')) . ')';
				array_push($args, ...$ids);
			}
		}
		$orderby = match ((string) ($q['orderby'] ?? 'date')) {
			'date' => 'p.post_date_gmt',
			'title' => 'p.post_title',
			'id' => 'p.ID',
			default => throw TrlException::of('trl_validation_failed', 'Cannot sort by this field.', '/orderby', null, 'not_sortable', ['date', 'title', 'id']),
		};
		$order = strtolower((string) ($q['order'] ?? 'desc'));
		if (!in_array($order, ['asc', 'desc'], true)) {
			throw TrlException::of('trl_validation_failed', 'order must be asc or desc.', '/order', null, 'invalid_order', ['asc', 'desc']);
		}
		$from = "FROM {$wpdb->posts} p{$join} WHERE " . implode(' AND ', $where);
		$total = (int) $wpdb->get_var($args === [] ? "SELECT COUNT(DISTINCT p.ID) {$from}" : $wpdb->prepare("SELECT COUNT(DISTINCT p.ID) {$from}", ...$args));
		$ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID, {$orderby} {$from} ORDER BY {$orderby} " . strtoupper($order) . ', p.ID ' . strtoupper($order) . ' LIMIT %d OFFSET %d', ...[...$args, $limit, $offset])));
		$this->service->prime($ids);
		$projects = $this->store->projectsMany($ids);
		$counts = $this->store->dependentCounts($ids);
		$items = [];
		foreach ($ids as $id) {
			$att = $this->service->att($id);
			if ($att !== null) {
				$items[] = $this->service->present($att, $this->service->row($id), $projects[$id] ?? [], $counts[$id] ?? ['landings' => 0, 'versions' => 0], false);
			}
		}
		return ['items' => $items, 'total' => $total];
	}

	public function byExternal(string $externalId): array
	{
		$id = $this->store->findByExternal($externalId);
		if ($id === null) {
			throw TrlException::notFound('Media', $externalId);
		}
		return $this->entity($id);
	}

	/** Editable state: WordPress fields and module data. */
	public function editable(int $id): array
	{
		$att = $this->requireAttachment($id);
		$row = $this->service->row($id);
		return [
			'alt' => (string) $att['alt'],
			'title' => (string) $att['title'],
			'caption' => (string) $att['caption'],
			'description' => (string) $att['description'],
			'focal' => isset($row['focal']) ? ['x' => $row['focal'][0], 'y' => $row['focal'][1]] : null,
			'external_id' => $row['external_id'] ?? null,
		];
	}

	/**
	 * PATCH /media/{id}: JSON Merge Patch (or JSON Patch) of {alt, title, caption, description, focal, external_id}.
	 * The caller checked If-Match.
	 */
	public function patch(int $id, array $body, bool $jsonPatch, int $expectedRevision, bool $dryRun, ?string $note): array
	{
		$att = $this->requireAttachment($id);
		$before = $this->editable($id);
		$after = $jsonPatch ? JsonPatch::apply($before, $body) : JsonPatch::merge($before, $body);
		foreach (self::WP_FIELDS as $f) {
			$after[$f] ??= '';
		}
		$this->schemas->assert('media-patch', $after);
		$wp = [];
		foreach (self::WP_FIELDS as $f) {
			if ((string) $after[$f] !== (string) $before[$f]) {
				$wp[$f] = (string) $after[$f];
			}
		}
		$module = [];
		if (($after['focal'] ?? null) != $before['focal']) {
			$module['focal'] = isset($after['focal']) ? [(float) $after['focal']['x'], (float) $after['focal']['y']] : null;
		}
		if (($after['external_id'] ?? null) !== $before['external_id']) {
			$ext = $after['external_id'] ?? null;
			\AsiaDevTeam\LandingBuilder\Db\Repository::assertExternalId($ext);
			if (is_string($ext) && $ext !== '' && ($taken = $this->store->findByExternal($ext)) !== null && $taken !== $id) {
				throw TrlException::of('trl_conflict', "external_id is already used by attachment {$taken}.", '/external_id', (string) $taken, 'duplicate');
			}
			$module['external_id'] = $ext;
		}
		if ($wp !== []) {
			$row = $this->service->row($id);
			if (!($row['owned'] ?? false)) {
				throw new TrlException('trl_media_not_owned', "Attachment {$id} was not uploaded through the builder: its alt, title, caption and description are shared with the site. Set alt/title per use in the media reference, or edit it through wp/v2/media.", [
					Errors::item('trl_media_not_owned', null, '/' . array_key_first($wp), (string) $id, 'not_owned', ['focal', 'external_id']),
				]);
			}
			$this->usage->assertNotUsedBySite($att, $row, 'changing its fields');
		}
		$changed = $wp !== [] || $module !== [];
		if ($dryRun || !$changed) {
			$entity = $this->entity($id);
			$entity['fields'] = array_intersect_key($after, array_flip(self::WP_FIELDS));
			$entity['focal'] = $after['focal'] ?? null;
			$entity['external_id'] = $after['external_id'] ?? null;
			return $entity + ['changed' => $changed, 'dry_run' => $dryRun];
		}
		$wpResult = null;
		Tx::run(function () use ($id, $wp, $module, $expectedRevision, $before, $after, $note, &$wpResult): void {
			$row = $this->store->update($id, $module, $expectedRevision);
			Audit::record('media.update', 'media', (string) $id, $expectedRevision, (int) ($row['revision'] ?? 0), 'Attachment ' . $id . ': ' . implode(', ', array_keys($wp + $module)) . ' changed.', JsonDiff::diff($before, $after), $note);
			if ($wp !== []) {
				Tx::afterCommit(function () use ($id, $wp, &$wpResult): void {
					try {
						$this->library->updateFields($id, $wp);
						$wpResult = true;
					} catch (\Throwable $e) {
						$wpResult = $e->getMessage();
					}
				});
			}
		});
		$this->service->forget($id);
		if (is_string($wpResult)) {
			throw new TrlException('trl_internal', 'Module data saved, but WordPress fields were not: ' . $wpResult);
		}
		$entity = $this->entity($id);
		// inside an outer transaction (batch, Idempotency-Key) WordPress fields are written after its commit
		$entity['fields'] = array_map('strval', array_intersect_key($after, array_flip(self::WP_FIELDS)));
		return $entity + ['changed' => true];
	}

	/** GET /media/{id}/usage. */
	public function usageReport(int $id, bool $deep): array
	{
		$att = $this->requireAttachment($id);
		$row = $this->service->row($id);
		$builder = $this->usage->builder($id);
		$site = $this->usage->site($att, $row);
		$job = null;
		if ($deep) {
			$job = ($this->createJob)('media.usage-scan', ['attachments' => [$id]]);
		}
		$blocking = $builder['working'] !== [] || $builder['published'] !== [] || $site['in_use'];
		return [
			'id' => $id,
			'title' => $this->title($att),
			'owned' => (bool) ($row['owned'] ?? false),
			'builder' => $builder,
			'site' => $site,
			'in_use' => $blocking || $builder['old_versions'] !== [],
			'deletable' => !$blocking && (bool) ($row['owned'] ?? false) && $site['complete'],
			'replaceable' => !$site['in_use'] && (bool) ($row['owned'] ?? false) && $site['complete'],
			'scan_job' => $job,
		];
	}

	/** DELETE /media/{id} (the caller checked the confirmation). */
	public function delete(int $id, bool $dryRun, ?string $note): array
	{
		$att = $this->requireAttachment($id);
		$row = $this->service->row($id);
		if (!($row['owned'] ?? false)) {
			throw new TrlException('trl_media_not_owned', "Attachment {$id} was not uploaded through the builder and cannot be deleted through it.", [Errors::item('trl_media_not_owned', null, null, (string) $id, 'not_owned')]);
		}
		$warnings = $this->assertNotUsedByBuilder($id);
		$this->usage->assertNotUsedBySite($att, $row, 'deletion');
		$title = $this->title($att);
		if ($dryRun) {
			return ['id' => $id, 'title' => $title, 'deleted' => false, 'deletable' => true, 'dry_run' => true, 'warnings' => $warnings];
		}
		if (!$this->library->delete($id)) {
			throw new TrlException('trl_internal', "WordPress could not delete attachment {$id}.");
		}
		$files = $this->derivatives->deleteAll($id);
		Tx::run(function () use ($id, $att, $files, $note): void {
			$this->store->delete($id);
			Audit::record('media.delete', 'media', (string) $id, null, null, "Attachment {$id} ({$att['file']}) and its files deleted; {$files} derivative file(s) removed.", null, $note);
		});
		$this->service->forget($id);
		return ['id' => $id, 'title' => $title, 'deleted' => true, 'derivatives_deleted' => $files, 'warnings' => $warnings];
	}

	/** @return list<array> warnings (old versions) */
	private function assertNotUsedByBuilder(int $id): array
	{
		$service = ($this->deps)();
		if ($service instanceof DependencyServiceInterface) {
			return $service->assertDeletable('media', (string) $id);
		}
		$b = $this->usage->builder($id);
		$items = [];
		foreach ($b['working'] as $w) {
			foreach ($w['contexts'] ?: [''] as $ctx) {
				$items[] = Errors::item('trl_dependency_conflict', "Used by the working copy of landing {$w['landing_id']}.", $ctx !== '' ? $ctx : null, $w['landing_id'], 'working_copy');
			}
		}
		foreach ($b['published'] as $p) {
			$items[] = Errors::item('trl_dependency_conflict', "Used by the published version {$p['version_id']} of landing {$p['landing_id']}.", null, $p['landing_id'], 'published_version');
		}
		if ($items !== []) {
			throw new TrlException('trl_dependency_conflict', "Attachment {$id} is used by landings.", $items);
		}
		return array_map(static fn (array $o): array => ['level' => 'warning', 'code' => 'trl_media_used_by_old_version', 'message' => "Old version {$o['version_id']} of landing {$o['landing_id']} uses this attachment (its snapshot keeps the URL).", 'path' => null, 'entity_id' => $o['landing_id'], 'blocking' => false], $b['old_versions']);
	}

	/** POST /media/{id}/replace. */
	public function replace(int $id, array $file, array $fields, bool $dryRun): array
	{
		$att = $this->requireAttachment($id);
		$row = $this->service->row($id);
		if (!($row['owned'] ?? false)) {
			throw new TrlException('trl_media_not_owned', "Attachment {$id} was not uploaded through the builder: its file is shared with the site and cannot be replaced through it. Upload a new file and change the media references.", [Errors::item('trl_media_not_owned', null, null, (string) $id, 'not_owned')]);
		}
		$this->usage->assertNotUsedBySite($att, $row, 'replacing its file');
		$affected = $this->usage->builder($id);
		$r = $this->uploader->replace($att, $file, $fields, $dryRun);
		if (!$dryRun) {
			$this->service->forget($id);
			$new = $this->requireAttachment($id);
			$this->library->action(Hooks::MEDIA_CHANGED, $id, ['reason' => 'replace', 'old_url' => (string) $att['url'], 'new_url' => (string) $new['url'], 'affected' => $affected]);
		}
		$entity = $dryRun ? $this->entity($id, false) : $this->entity($id);
		return $entity + ['replace' => $r['info'], 'status' => $r['status'], 'affected' => $affected, 'dry_run' => $dryRun];
	}

	/** POST /media/upload. */
	public function upload(array $file, array $fields, bool $dryRun): array
	{
		$r = $this->uploader->upload($file, $fields, $dryRun);
		if ($r['id'] === null) {
			return ['id' => null, 'title' => (string) $r['info']['requested_filename'], 'status' => $r['status'], 'upload' => $r['info'], 'dry_run' => true];
		}
		$this->service->forget($r['id']);
		return $this->entity($r['id']) + ['status' => $r['status'], 'upload' => $r['info']];
	}

	/** POST /media/{id}/projects. */
	public function bind(int $id, string $projectId, ?string $note): array
	{
		$att = $this->requireAttachment($id);
		if (!($this->projectExists)($projectId)) {
			throw TrlException::of('trl_validation_failed', "Project {$projectId} does not exist.", '/project_id', $projectId, 'project_not_found');
		}
		$added = Tx::run(function () use ($id, $projectId, $note): bool {
			$added = $this->store->bind($id, $projectId);
			if ($added) {
				Audit::record('media.bind', 'media', (string) $id, null, null, "Attachment {$id} bound to project {$projectId}.", null, $note);
			}
			return $added;
		});
		return ['id' => $id, 'title' => $this->title($att), 'project_id' => $projectId, 'bound' => true, 'changed' => $added, 'projects' => $this->store->projects($id)];
	}

	/** DELETE /media/{attachment}/projects/{id}. */
	public function unbind(int $id, string $projectId, ?string $note): array
	{
		$att = $this->requireAttachment($id);
		$removed = Tx::run(function () use ($id, $projectId, $note): bool {
			$removed = $this->store->unbind($id, $projectId);
			if ($removed) {
				Audit::record('media.unbind', 'media', (string) $id, null, null, "Attachment {$id} unbound from project {$projectId}.", null, $note);
			}
			return $removed;
		});
		if (!$removed) {
			throw TrlException::of('trl_not_found', "Attachment {$id} is not bound to project {$projectId}.", null, $projectId, 'not_bound');
		}
		return ['id' => $projectId, 'title' => $this->title($att) . ' — ' . $projectId, 'attachment' => $id, 'bound' => false, 'projects' => $this->store->projects($id)];
	}

	/** GET /media/{id}/check. */
	public function check(int $id, bool $http = true): array
	{
		$att = $this->requireAttachment($id);
		return $this->checker->check($att, $this->service->row($id), $http);
	}

	/**
	 * POST /media/{id}/derivatives: make derivatives now (within the budget), the rest is queued.
	 *
	 * @param array{variants?: list<array>, for_ref?: array, budget_seconds?: int} $body
	 */
	public function makeDerivatives(int $id, array $body, bool $dryRun): array
	{
		$att = $this->requireAttachment($id);
		$this->schemas->assert('media-derivatives-request', $body);
		$kind = FileSniffer::kindOfMime((string) $att['mime']);
		if (FileSniffer::group($kind) !== 'raster' || $kind === 'gif') {
			throw TrlException::of('trl_media_not_image', "Derivatives are made for JPEG, PNG, WebP and AVIF images; attachment {$id} is {$att['mime']}.", null, (string) $id, 'not_raster');
		}
		$src = $this->derivatives->source($att);
		if ($src === false) {
			throw TrlException::of('trl_media_file_missing', "The file of attachment {$id} is not on this server's disk: derivatives cannot be made.", null, (string) $id, 'file_missing');
		}
		$specs = [];
		$s = ($this->settings)();
		foreach ((array) ($body['variants'] ?? []) as $i => $v) {
			array_push($specs, ...$this->variantSpecs($att, $src, (array) $v, $s, '/variants/' . $i));
		}
		if (isset($body['for_ref']) && is_array($body['for_ref'])) {
			$ref = ['attachment' => $id] + $body['for_ref'];
			$ref['attachment'] = $id;
			$focalOf = fn (int $aid): ?array => $this->service->row($aid)['focal'] ?? null;
			$parts = [['crop' => $ref['crop'] ?? null, 'focal' => $ref['focal'] ?? null, 'widths' => $ref['widths'] ?? null, 'max_width' => $ref['max_width'] ?? null, 'sizes' => null]];
			foreach ((array) ($ref['sources'] ?? []) as $source) {
				if (is_array($source) && (!isset($source['attachment']) || $source['attachment'] === $id)) {
					$parts[] = ['crop' => $source['crop'] ?? null, 'focal' => $source['focal'] ?? null, 'widths' => $source['widths'] ?? $ref['widths'] ?? null, 'max_width' => $source['max_width'] ?? $ref['max_width'] ?? null, 'sizes' => null];
				}
			}
			foreach ($parts as $part) {
				$plan = $this->renderer->plan($att, $part, $ref, $s, $focalOf);
				foreach ($plan['modern'] ?? [] as $m) {
					array_push($specs, ...$m['cands']);
				}
				array_push($specs, ...($plan['fallback']['cands'] ?? []));
			}
		}
		$unique = [];
		foreach ($specs as $sp) {
			$unique[$sp['key']] = $sp;
		}
		$specs = array_values($unique);
		if (count($specs) > 200) {
			throw TrlException::of('trl_payload_too_large', 'At most 200 derivatives per request.', '/variants', null, 'too_many', [200]);
		}
		$budget = (int) ($body['budget_seconds'] ?? 30);
		$have = $dryRun ? array_map(static fn (array $sp): bool => is_file($sp['path']), array_column($specs, null, 'key')) : $this->derivatives->ensure($specs, microtime(true) + $budget);
		$this->service->forget($id);
		$list = [];
		foreach ($specs as $sp) {
			$list[] = ['key' => $sp['key'], 'url' => $sp['url'], 'width' => $sp['w'], 'height' => $sp['h'], 'mime' => $sp['mime'], 'quality' => $sp['q'], 'crop' => $sp['crop'], 'exists' => !empty($have[$sp['key']])];
		}
		$pending = count(array_filter($list, static fn (array $d): bool => !$d['exists']));
		return [
			'id' => $id,
			'title' => $this->title($att),
			'derivatives' => $list,
			'ready' => count($list) - $pending,
			'pending' => $pending,
			'job' => (!$dryRun && $pending > 0) ? ($this->activeDerivativesJob)() : null,
			'dry_run' => $dryRun,
		];
	}

	/** @return list<array> */
	private function variantSpecs(array $att, array $src, array $v, array $s, string $path): array
	{
		$W = $src['width'];
		$H = $src['height'];
		$crop = is_array($v['crop'] ?? null) ? $v['crop'] : [];
		$vw = isset($v['width']) && is_int($v['width']) ? $v['width'] : null;
		$vh = isset($v['height']) && is_int($v['height']) ? $v['height'] : null;
		if ($vw !== null && $vh !== null) {
			$crop['aspect'] = $vw . ':' . $vh;
		} elseif (isset($v['aspect'])) {
			$crop['aspect'] = (string) $v['aspect'];
		}
		$focal = MediaRef::focal($v['focal'] ?? null) ?? ($this->service->row((int) $att['id'])['focal'] ?? null);
		$rect = Crop::rect($W, $H, $crop === [] ? null : $crop, $focal);
		$w = $vw ?? ($vh !== null ? (int) round($vh * $rect[2] / max(1, $rect[3])) : $rect[2]);
		$w = max(1, min($w, $rect[2]));
		$h = Crop::heightFor($w, $rect);
		$format = (string) ($v['format'] ?? 'auto');
		$map = ['avif' => 'image/avif', 'webp' => 'image/webp', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
		if ($format === 'auto') {
			$mimes = [];
			foreach ((array) $s['formats'] as $f) {
				if (isset($map[$f]) && $this->derivatives->supports($map[$f])) {
					$mimes[] = $map[$f];
				}
			}
			$fallback = $att['mime'] === 'image/avif' ? 'image/webp' : (string) $att['mime'];
			if ($this->derivatives->supports($fallback)) {
				$mimes[] = $fallback;
			}
			$mimes = array_values(array_unique($mimes));
		} else {
			$mime = $map[$format] ?? '';
			if ($mime === '' || !$this->derivatives->supports($mime)) {
				throw TrlException::of('trl_media_format_unsupported', "The server cannot write {$format}.", $path . '/format', (string) $att['id'], 'format_unsupported', array_keys(array_filter($map, fn (string $m): bool => $this->derivatives->supports($m))));
			}
			$mimes = [$mime];
		}
		$specs = [];
		foreach ($mimes as $mime) {
			$key = (string) array_search($mime, $map, true);
			$q = isset($v['quality']) && is_int($v['quality']) ? $v['quality'] : (int) ($s['quality'][$key] ?? 82);
			$specs[] = $this->derivatives->spec((int) $att['id'], $src['fp'], $rect, $w, $h, $mime, $q);
		}
		return $specs;
	}

	/** GET /media/formats: what the server supports and the limits of uploads and derivatives. */
	public function formats(): array
	{
		$s = ($this->settings)();
		$out = [];
		foreach (['avif' => 'image/avif', 'webp' => 'image/webp', 'jpeg' => 'image/jpeg', 'png' => 'image/png'] as $k => $m) {
			$out[$k] = $this->derivatives->supports($m);
		}
		$uploads = [];
		foreach (FileSniffer::KINDS as $kind => [$mime, $exts, $group]) {
			$uploads[] = ['kind' => $kind, 'mime' => $mime, 'extensions' => $exts, 'group' => $group, 'enabled' => in_array($kind, (array) $s['upload_types'], true)];
		}
		return [
			'derivative_formats' => $out,
			'engines' => $this->derivatives->engines(),
			'picture_formats' => array_values(array_filter((array) $s['formats'], static fn (string $f): bool => $out[$f] ?? false)),
			'uploads' => $uploads,
			'max_upload_bytes' => $this->uploader->maxBytes(),
			'max_pixels' => (int) $s['max_pixels'],
			'svg_max_bytes' => (int) $s['svg_max_bytes'],
			'srcset_widths' => array_values((array) $s['widths']),
			'max_width' => (int) $s['max_width'],
			'quality' => $s['quality'],
		];
	}

	private function title(array $att): string
	{
		return (string) ($att['title'] !== '' ? $att['title'] : basename((string) $att['file'])) . ' · ' . $att['id'];
	}

	private static function flag(mixed $v, string $path): ?bool
	{
		if ($v === null || $v === '') {
			return null;
		}
		return match ((string) $v) {
			'1', 'true', 'yes' => true,
			'0', 'false', 'no' => false,
			default => throw TrlException::of('trl_validation_failed', 'Expected 1 or 0.', $path, null, 'invalid_flag', ['1', '0']),
		};
	}
}
