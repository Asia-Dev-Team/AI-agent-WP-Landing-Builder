<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Expiry\ExpiryRunner;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Versions, publication, preview links and validity windows.
 */
final class LifecycleController extends Controller
{
	private const ID = '[^/]+';
	private const MAX_BATCH = 500;
	/** Synchronous dry run of a batch stops checking after this many seconds (door: 120 s). */
	private const DRY_RUN_SECONDS = 80;

	public function register(): void
	{
		$t = ['lifecycle'];
		$p = ['id' => self::ID];
		$pl = ['landing' => self::ID, 'id' => self::ID];
		$this->route('/landings/{id}/versions', 'GET', [$this, 'versions'], ['response' => 'version', 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max'], 'summary' => 'Versions of a landing, newest first (no snapshots); published — the one served now.', 'tags' => $t, 'params' => $p]);
		$this->route('/landings/{landing}/versions/{id}', 'GET', [$this, 'version'], ['response' => 'version-detail', 'query' => ['include' => 'snapshot — the whole self-contained snapshot'], 'summary' => 'One version: document, pinned resources (id → revision, type), dependency manifest; ?include=snapshot — the whole self-contained snapshot.', 'tags' => $t, 'params' => ['landing' => self::ID, 'id' => '[^/]+']]);
		$this->route('/landings/{landing}/diff', 'GET', [$this, 'diff'], ['response' => 'landing-diff', 'summary' => 'Field diff of two states: ?from=&to= — a version id or number, "working" (working copy), "published" (default from=published, to=working); also the resource revisions that differ.', 'tags' => $t, 'params' => ['landing' => self::ID], 'query' => ['from' => 'version id | number | working | published', 'to' => 'version id | number | working | published']]);
		$this->route('/landings/{id}/publish', 'POST', [$this, 'publish'], ['response' => 'publish-result', 'request' => 'publish-input', 'summary' => 'Publish the working copy or a version: {version?: "working"|ver_…|number, note?}; optional If-Match (revision of the working copy). Blocking errors → trl_publish_blocked. ?dry_run=1 — checks, URL, changed dependencies.', 'tags' => $t, 'params' => $p, 'batch' => false, 'dry_run' => true]);
		$this->route('/landings/{id}/unpublish', 'POST', [$this, 'unpublish'], ['response' => 'unpublish-result', 'request' => 'unpublish-input', 'summary' => 'Take down: {behavior: 404|410|redirect, target? ({landing_id}|{path}|{url}: redirect target or replacement link of 404/410), status?: 301|302, note?}; optional If-Match.', 'tags' => $t, 'params' => $p, 'batch' => false, 'dry_run' => true]);
		$this->route('/landings/{id}/rollback', 'POST', [$this, 'rollback'], ['response' => 'publish-result', 'request' => 'rollback-input', 'summary' => 'Publish an earlier version: {version? (default — the one before the published), note?}.', 'tags' => $t, 'params' => $p, 'batch' => false, 'dry_run' => true]);
		$this->route('/landings/{id}/restore', 'POST', [$this, 'restore'], ['response' => 'landing', 'request' => 'restore-input', 'summary' => 'Copy a version into the working copy with its resource revisions pinned: {version (id, number or "published"), note?}, If-Match. The public page does not change.', 'tags' => $t, 'params' => $p]);
		$this->route('/publish/batch', 'POST', [$this, 'publishBatch'], ['response' => 'batch-accepted', 'request' => 'publish-batch-input', 'summary' => 'Batch publish (long operation, 202 + job; batch_id = job id): {items: [{landing_id, version?}], note?}. ?dry_run=1 — checks every item now.', 'tags' => $t, 'batch' => false, 'dry_run' => true]);
		$this->route('/rollback/batch', 'POST', [$this, 'rollbackBatch'], ['response' => 'batch-accepted', 'request' => 'rollback-batch-input', 'summary' => 'Batch rollback (long operation): {batch_id, behavior?, target?, status?} — return every landing of a batch to its state before it (landings not published before it are taken down with behavior, default 404), or {items: [{landing_id, version?}]} (no version — the one before the published).', 'tags' => $t, 'batch' => false, 'dry_run' => true]);
		$this->route('/landings/{landing}/preview-links', 'POST', [$this, 'createPreview'], ['response' => 'preview-link', 'request' => 'preview-link-create', 'summary' => 'New preview link: {version? ("working" — default, "published", id or number), ttl? seconds, note?}. The token is shown only in this answer (Idempotency-Key is not applied: a repeat makes a new link).', 'tags' => $t, 'params' => ['landing' => self::ID], 'idempotent' => false, 'batch' => false]);
		$this->route('/landings/{landing}/preview-links', 'GET', [$this, 'previews'], ['response' => 'preview-link', 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max'], 'summary' => 'Preview links of a landing (never with tokens): status active|expired|revoked.', 'tags' => $t, 'params' => ['landing' => self::ID]]);
		$this->route('/landings/{landing}/preview-links/{id}', 'DELETE', [$this, 'revokePreview'], ['response' => 'preview-link', 'summary' => 'Revoke a preview link (?id=<id>, X-Agent-Confirm: <id>).', 'tags' => $t, 'params' => $pl]);
		$this->route('/expiry/run', 'POST', [$this, 'expiryRun'], ['response' => 'expiry-run-result', 'request' => 'expiry-run-input', 'summary' => 'Apply the validity rules of published landings now (expiry.on_expire: 404 | 410 | redirect | version): {now? ISO 8601}. Journal and targeted purge for every action. ?dry_run=1 — list only.', 'tags' => ['expiry'], 'batch' => false, 'dry_run' => true]);
	}

	public function versions(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$landing = $this->landings()->get($id);
		$pg = $this->paging($r);
		$res = $this->versionStore()->versions($id, $pg['per_page'], $pg['offset']);
		$items = array_map(static fn (array $v): array => $v + ['published' => $v['id'] === ($landing['published_version_id'] ?? null)], $res['items']);
		return $this->respondList($items, $res['total'], $pg['page'], $pg['per_page']);
	}

	public function version(\WP_REST_Request $r): array
	{
		$landingId = $this->urlParam($r, 'landing');
		$landing = $this->landings()->get($landingId);
		$v = $this->versionStore()->ofLanding($landingId, $this->urlParam($r, 'id'), true, '/id');
		$snap = $v['snapshot'];
		$out = Publisher::versionView($v) + [
			'landing_id' => $landingId,
			'published' => $v['id'] === ($landing['published_version_id'] ?? null),
			// as the working copy (GET /landings/{id}): empty maps of the document are {} by its schema
			'document' => $this->c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class)->normalize(\AsiaDevTeam\LandingBuilder\Core\Document::SCHEMA_NAME, $snap['document'] ?? []),
			'resources' => array_map(static fn (array $x): array => ['revision' => $x['revision'] ?? null, 'type' => $x['type'] ?? null], (array) ($snap['resources'] ?? [])) ?: new \stdClass(),
			'deps' => $v['deps'],
		];
		if ($this->queryString($r, 'include') === 'snapshot') {
			$out['snapshot'] = $snap;
		}
		return $out;
	}

	public function diff(\WP_REST_Request $r): array
	{
		$landingId = $this->urlParam($r, 'landing');
		$landing = $this->landings()->get($landingId);
		$from = $this->state($landing, $this->queryString($r, 'from') ?? 'published', '/from');
		$to = $this->state($landing, $this->queryString($r, 'to') ?? 'working', '/to');
		$resources = [];
		foreach ($from['resources'] + $to['resources'] as $rid => $x) {
			$a = $from['resources'][$rid]['revision'] ?? null;
			$b = $to['resources'][$rid]['revision'] ?? null;
			if ($a !== $b) {
				$resources[] = ['id' => (string) $rid, 'type' => $x['type'] ?? null, 'from_revision' => $a, 'to_revision' => $b];
			}
		}
		return ['landing_id' => $landingId, 'from' => $from['ref'], 'to' => $to['ref'], 'changes' => JsonDiff::diff($from['document'], $to['document']), 'resources' => $resources];
	}

	public function publish(\WP_REST_Request $r): array
	{
		$b = $this->body($r);
		return $this->publisher()->publish($this->urlParam($r, 'id'), [
			'version' => self::versionRef($b['version'] ?? null),
			'note' => self::note($b),
			'expected_revision' => $this->ifMatch($r),
			'dry_run' => $this->isDryRun($r),
		]);
	}

	public function unpublish(\WP_REST_Request $r): array
	{
		$b = $this->body($r);
		return $this->publisher()->unpublish($this->urlParam($r, 'id'), ['behavior' => $b['behavior'] ?? null, 'target' => $b['target'] ?? null, 'status' => $b['status'] ?? 301, 'note' => self::note($b), 'expected_revision' => $this->ifMatch($r), 'dry_run' => $this->isDryRun($r)]);
	}

	public function rollback(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$b = $this->body($r);
		$version = self::versionRef($b['version'] ?? null) ?? $this->publisher()->previousVersion($id)['id'];
		return $this->publisher()->publish($id, ['version' => $version, 'note' => self::note($b), 'action' => 'rollback', 'dry_run' => $this->isDryRun($r)]);
	}

	public function restore(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$b = $this->body($r);
		$ref = self::versionRef($b['version'] ?? null);
		if ($ref === null) {
			throw TrlException::of('trl_validation_failed', 'version is required.', '/version', $id, 'required');
		}
		$landing = $this->landings()->get($id);
		$this->requireRevision($r, (int) $landing['revision'], $id);
		$v = $this->versionStore()->ofLanding($id, $this->published($landing, $ref));
		$restored = $this->c->get(SnapshotServiceInterface::class)->restoreDocument($v['snapshot']);
		$rec = $this->landings()->saveDocument($id, $restored['document'], (int) $landing['revision'], 'restore', "Working copy restored from version {$v['number']} ({$v['id']}) with " . count($restored['pinned']) . ' pinned resource revision(s).', $this->isDryRun($r), self::note($b));
		return $this->respondEntity($rec + ['restored_from' => Publisher::versionView($v), 'pinned' => $restored['pinned'], 'missing' => $restored['missing']]);
	}

	public function publishBatch(\WP_REST_Request $r): \WP_REST_Response|array
	{
		$b = $this->body($r);
		$items = [];
		foreach (self::items($b) as $i => $it) {
			$items[] = ['landing_id' => self::landingId($it, $i), 'action' => 'publish', 'version' => self::versionRef($it['version'] ?? null) ?? 'working'];
		}
		return $this->startBatch('publish.batch', $items, self::note($b), $this->isDryRun($r));
	}

	public function rollbackBatch(\WP_REST_Request $r): \WP_REST_Response|array
	{
		$b = $this->body($r);
		$items = [];
		if (array_key_exists('batch_id', $b)) {
			if (!is_string($b['batch_id']) || $b['batch_id'] === '') {
				throw TrlException::of('trl_validation_failed', 'batch_id must be the id of a batch job.', '/batch_id', null, 'type');
			}
			$job = $this->c->get(Jobs::class)->get($b['batch_id']);
			if (!in_array($job['type'], ['publish.batch', 'rollback.batch'], true) || $job['status'] !== 'done' || (array) ($job['result']['items'] ?? []) === []) {
				throw TrlException::of('trl_validation_failed', 'batch_id must be a finished publish.batch or rollback.batch.', '/batch_id', $b['batch_id'], 'not_finished_batch');
			}
			[$behavior, $target, $status] = Publisher::unpublishInput(['behavior' => $b['behavior'] ?? '404', 'target' => $b['target'] ?? null, 'status' => $b['status'] ?? 301], $b['batch_id']);
			foreach ((array) $job['result']['items'] as $p) {
				$items[] = ($p['previous_status'] ?? null) === 'published' && is_string($p['previous_version_id'] ?? null)
					? ['landing_id' => $p['landing_id'], 'action' => 'publish', 'version' => $p['previous_version_id']]
					: ['landing_id' => $p['landing_id'], 'action' => 'unpublish', 'behavior' => $behavior, 'target' => $target, 'status' => $status];
			}
		} else {
			foreach (self::items($b) as $i => $it) {
				$items[] = ['landing_id' => self::landingId($it, $i), 'action' => 'publish', 'version' => self::versionRef($it['version'] ?? null)];
			}
		}
		return $this->startBatch('rollback.batch', $items, self::note($b), $this->isDryRun($r));
	}

	public function createPreview(\WP_REST_Request $r): \WP_REST_Response
	{
		$landingId = $this->urlParam($r, 'landing');
		$b = $this->body($r);
		$landing = $this->landings()->get($landingId);
		$ref = self::versionRef($b['version'] ?? null);
		$versionId = $ref === null || $ref === 'working' ? null : $this->versionStore()->ofLanding($landingId, $this->published($landing, $ref), false)['id'];
		$d = $this->c->get(Defaults::class);
		$ttl = $b['ttl'] ?? $d->get('lifecycle.preview_ttl');
		$max = (int) $d->get('lifecycle.preview_ttl_max');
		if (!is_int($ttl) || $ttl < 60 || $ttl > $max) {
			throw TrlException::of('trl_validation_failed', "ttl must be seconds from 60 to {$max}.", '/ttl', $landingId, 'range', [60, $max]);
		}
		$made = $this->tokens()->create($landingId, $versionId, $ttl, self::note($b), time());
		$rec = $made['record'];
		Audit::record('preview.create', 'landing', $landingId, null, null, "Preview link {$rec['id']} of " . ($versionId ?? 'the working copy') . " until {$rec['expires_at']}.", null, self::note($b));
		$url = rtrim((string) home_url('/'), '/') . '/?' . PreviewTokenStore::PARAM . '=' . $made['token'];
		return $this->respond(['id' => $rec['id'], 'title' => 'Preview link · ' . $rec['id'], 'url' => $url, 'token' => $made['token'], 'token_shown_once' => true] + $rec, 201);
	}

	public function previews(\WP_REST_Request $r): \WP_REST_Response
	{
		$landingId = $this->urlParam($r, 'landing');
		$this->landings()->get($landingId);
		$pg = $this->paging($r);
		$res = $this->tokens()->links($landingId, $pg['per_page'], $pg['offset'], time());
		return $this->respondList($res['items'], $res['total'], $pg['page'], $pg['per_page']);
	}

	public function revokePreview(\WP_REST_Request $r): array
	{
		$landingId = $this->urlParam($r, 'landing');
		$id = $this->urlParam($r, 'id');
		$rec = $this->tokens()->revoke($id, $landingId, time());
		Audit::record('preview.revoke', 'landing', $landingId, null, null, "Preview link {$id} revoked.");
		return ['id' => $id, 'title' => 'Preview link · ' . $id] + $rec;
	}

	public function expiryRun(\WP_REST_Request $r): array
	{
		$b = $this->body($r);
		$now = time();
		if (isset($b['now'])) {
			$ok = is_string($b['now']) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/D', $b['now']) === 1;
			$t = $ok ? strtotime($b['now']) : false;
			if ($t === false) {
				throw TrlException::of('trl_validation_failed', 'now must be an ISO 8601 date-time with a zone, e.g. 2026-12-20T10:00:00Z.', '/now', null, 'format');
			}
			$now = $t;
		}
		return $this->c->get(ExpiryRunner::class)->run($now, $this->isDryRun($r));
	}

	// ------------------------------------------------------------------ helpers

	/** @param list<array> $items */
	private function startBatch(string $type, array $items, ?string $note, bool $dryRun): \WP_REST_Response|array
	{
		if (count($items) > self::MAX_BATCH) {
			throw TrlException::of('trl_validation_failed', 'At most ' . self::MAX_BATCH . ' items in one batch.', '/items', null, 'too_many', [self::MAX_BATCH]);
		}
		$seen = [];
		foreach ($items as $i => $it) {
			if (isset($seen[$it['landing_id']])) {
				throw TrlException::of('trl_validation_failed', "Landing {$it['landing_id']} is in the batch twice.", "/items/{$i}/landing_id", $it['landing_id'], 'duplicate');
			}
			$seen[$it['landing_id']] = true;
		}
		if ($dryRun) {
			return ['dry_run' => true, 'type' => $type, 'items' => $this->checkItems($items, $type)];
		}
		$job = $this->c->get(Jobs::class)->create($type, ['items' => $items, 'note' => $note]);
		Audit::record($type, 'job', $job['id'], null, null, ucfirst(str_replace('.', ' ', $type)) . ' of ' . count($items) . ' landing(s) started.', null, $note);
		return $this->respond(['id' => $job['id'], 'title' => $type . ' · ' . $job['id'], 'batch_id' => $job['id'], 'job' => $job], 202);
	}

	/** Dry run of a batch: phase (a) checks of every item, without versions. */
	private function checkItems(array $items, string $type): array
	{
		$out = [];
		$stop = microtime(true) + self::DRY_RUN_SECONDS;
		foreach ($items as $it) {
			if (microtime(true) > $stop) {
				$out[] = ['landing_id' => $it['landing_id'], 'checked' => false];
				continue;
			}
			if ($it['action'] === 'unpublish') {
				$out[] = ['landing_id' => $it['landing_id'], 'checked' => true, 'action' => 'unpublish', 'behavior' => $it['behavior']];
				continue;
			}
			try {
				$ref = $it['version'] ?? null;
				$ref = $ref === null && $type === 'rollback.batch' ? $this->publisher()->previousVersion($it['landing_id'])['id'] : $ref;
				$out[] = ['checked' => true] + $this->publisher()->planView($this->publisher()->prepare($it['landing_id'], $ref));
			} catch (TrlException $e) {
				$out[] = ['landing_id' => $it['landing_id'], 'checked' => true, 'publishable' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'errors' => $e->errors]];
			}
		}
		return $out;
	}

	/** A state for the diff: document and resource revisions. */
	private function state(array $landing, string $ref, string $path): array
	{
		$id = (string) $landing['id'];
		if ($ref === 'working') {
			$doc = is_array($landing['document'] ?? null) ? $landing['document'] : [];
			$snap = $this->c->get(SnapshotServiceInterface::class)->snapshot($id, $doc);
			return ['ref' => ['ref' => 'working', 'revision' => (int) $landing['revision']], 'document' => $doc, 'resources' => (array) ($snap['resources'] ?? [])];
		}
		if ($ref === 'published') {
			$ref = $landing['published_version_id'] ?? null;
			if (!is_string($ref) || $ref === '') {
				throw TrlException::of('trl_lifecycle_not_published', 'The landing has no published version.', $path, $id, 'not_published', ['working']);
			}
		}
		$v = $this->versionStore()->ofLanding($id, $ref, true, $path);
		return ['ref' => ['ref' => $v['id'], 'number' => $v['number']], 'document' => (array) ($v['snapshot']['document'] ?? []), 'resources' => (array) ($v['snapshot']['resources'] ?? [])];
	}

	/** "published" → the published version id of the landing. */
	private function published(array $landing, string|int $ref): string|int
	{
		if ($ref !== 'published') {
			return $ref;
		}
		$id = $landing['published_version_id'] ?? null;
		return is_string($id) && $id !== '' ? $id : throw TrlException::of('trl_lifecycle_not_published', 'The landing has no published version.', '/version', (string) $landing['id'], 'not_published', ['working']);
	}

	private static function versionRef(mixed $v): string|int|null
	{
		if ($v === null || $v === '') {
			return null;
		}
		if (is_int($v) || is_string($v)) {
			return $v;
		}
		throw TrlException::of('trl_validation_failed', 'version must be "working", a version id or a number.', '/version', null, 'type');
	}

	/** @return list<array> */
	private static function items(array $b): array
	{
		$items = $b['items'] ?? null;
		if (!is_array($items) || $items === [] || !array_is_list($items)) {
			throw TrlException::of('trl_validation_failed', 'items must be a non-empty list of {landing_id, version?}.', '/items', null, 'required');
		}
		return $items;
	}

	private static function landingId(mixed $it, int $i): string
	{
		if (!is_array($it) || !is_string($it['landing_id'] ?? null) || $it['landing_id'] === '') {
			throw TrlException::of('trl_validation_failed', 'landing_id is required.', "/items/{$i}/landing_id", null, 'required');
		}
		return $it['landing_id'];
	}

	private static function note(array $b): ?string
	{
		return isset($b['note']) && is_string($b['note']) ? mb_substr($b['note'], 0, 2000) : null;
	}

	private function landings(): LandingStoreInterface
	{
		return $this->c->get(LandingStoreInterface::class);
	}

	private function versionStore(): VersionStore
	{
		return $this->c->get(VersionStore::class);
	}

	private function tokens(): PreviewTokenStore
	{
		return $this->c->get(PreviewTokenStore::class);
	}

	private function publisher(): Publisher
	{
		return $this->c->get(Publisher::class);
	}
}
