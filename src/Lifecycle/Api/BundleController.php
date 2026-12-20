<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\Exporter;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\Importer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\ImportStore;

/**
 * Export and import of landings and projects:
 * a bundle up to the size of one request goes with POST /landings/import or /projects/import; a larger one
 * in parts: POST /imports → PUT /imports/{id}/parts/{n} → POST /imports/{id}/run. Options and conflicts are
 * checked before anything is stored; the import is a long operation (202 + job); ?dry_run=1 answers the plan
 * at once (compatibility, conflicts, what is created, reused or overwritten).
 */
final class BundleController extends Controller
{
	private const ID = '[^/]+';
	private const MAX_PARTS = 100;
	private const PART_MAX_BYTES = 14680064;
	private const SESSION_TTL = 172800;

	public function register(): void
	{
		$t = ['bundle'];
		$opts = 'project_id (target), overwrite (replace the working copy of landings with the same external_id in the target project, add a revision to such resources), landings (source ids), overrides {<source landing id>: {name, external_id, document (JSON Merge Patch)}}, note';
		$this->route('/landings/{id}/export', 'GET', [$this, 'exportLanding'], ['response' => 'bundle', 'summary' => 'Portable bundle of a landing (bundle_format 1): document, resources it uses (current content and pinned revisions), language group, dependencies, media and font manifest; ?inline_media=1 — files inside (base64) up to export.inline_max_bytes.', 'tags' => $t, 'params' => ['id' => self::ID], 'query' => ['inline_media' => '1 | 0']]);
		$this->route('/projects/{id}/export', 'GET', [$this, 'exportProject'], ['response' => 'bundle', 'summary' => 'Bundle of a project: all its landings, resources, templates; ?inline_media=1.', 'tags' => $t, 'params' => ['id' => self::ID], 'query' => ['inline_media' => '1 | 0']]);
		$this->route('/landings/import', 'POST', [$this, 'importLandings'], ['response' => 'import-result', 'request' => 'bundle-import', 'summary' => "Import a bundle as drafts (long operation): {bundle, {$opts}}. ?dry_run=1 — the plan.", 'tags' => $t, 'batch' => false, 'dry_run' => true]);
		$this->route('/projects/import', 'POST', [$this, 'importProject'], ['response' => 'import-result', 'request' => 'bundle-import', 'summary' => 'Import a project bundle: as above; without project_id a new project is created from the bundle.', 'tags' => $t, 'batch' => false, 'dry_run' => true]);
		$this->route('/imports', 'POST', [$this, 'createImport'], ['response' => 'import-session', 'request' => 'import-start', 'summary' => 'Start receiving a large bundle in parts: {parts (1…100), sha256? (of the whole bundle JSON), scope?: landing|project, note?}.', 'tags' => $t, 'batch' => false]);
		$this->route('/imports/{id}', 'GET', [$this, 'getImport'], ['response' => 'import-session', 'summary' => 'State of an import: parts received, status, job, map of created objects.', 'tags' => $t, 'params' => ['id' => self::ID]]);
		$this->route('/imports/{id}/parts/{n}', 'PUT', [$this, 'putPart'], ['response' => 'import-session', 'request' => 'import-part', 'summary' => 'One part of the bundle JSON: {data: base64 of the bytes}; parts numbered from 1, a repeated part replaces the earlier one.', 'tags' => $t, 'params' => ['id' => self::ID, 'n' => '\d{1,4}'], 'batch' => false]);
		$this->route('/imports/{id}/run', 'POST', [$this, 'runImport'], ['response' => 'import-result', 'request' => 'import-options', 'summary' => "Assemble the parts and import (long operation): {{$opts}}. ?dry_run=1 — the plan.", 'tags' => $t, 'params' => ['id' => self::ID], 'batch' => false, 'dry_run' => true]);
	}

	public function exportLanding(\WP_REST_Request $r): array
	{
		return $this->c->get(Exporter::class)->landing($this->urlParam($r, 'id'), $this->flag($r, 'inline_media'));
	}

	public function exportProject(\WP_REST_Request $r): array
	{
		return $this->c->get(Exporter::class)->project($this->urlParam($r, 'id'), $this->flag($r, 'inline_media'));
	}

	public function importLandings(\WP_REST_Request $r): \WP_REST_Response|array
	{
		return $this->importBody($r, 'landing');
	}

	public function importProject(\WP_REST_Request $r): \WP_REST_Response|array
	{
		return $this->importBody($r, 'project');
	}

	public function createImport(\WP_REST_Request $r): \WP_REST_Response
	{
		$b = $this->body($r);
		$parts = $b['parts'] ?? null;
		if (!is_int($parts) || $parts < 1 || $parts > self::MAX_PARTS) {
			throw TrlException::of('trl_validation_failed', 'parts must be 1 to ' . self::MAX_PARTS . '.', '/parts', null, 'range', [1, self::MAX_PARTS]);
		}
		$sha = $b['sha256'] ?? null;
		if ($sha !== null && (!is_string($sha) || preg_match('/^[0-9a-fA-F]{64}$/D', $sha) !== 1)) {
			throw TrlException::of('trl_validation_failed', 'sha256 must be 64 hex characters.', '/sha256', null, 'format');
		}
		$this->cleanup();
		$imp = $this->store()->open($this->scope($b['scope'] ?? 'landing'), $parts, $sha, self::SESSION_TTL, isset($b['note']) && is_string($b['note']) ? $b['note'] : null, time());
		return $this->respond($imp, 201);
	}

	public function getImport(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$s = $this->store()->session($id);
		if (in_array($s['status'], ['queued', 'running'], true) && is_string($s['job_id'])) {
			$job = $this->c->get(Jobs::class)->get($s['job_id']);
			if (in_array($job['status'], ['failed', 'cancelled'], true)) {
				$this->store()->setStatus($id, 'failed');
				$s = $this->store()->session($id);
			}
		}
		return $s;
	}

	public function putPart(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$n = (int) $this->urlParam($r, 'n');
		$imp = $this->store()->session($id);
		if ($n < 1 || $n > (int) $imp['parts_expected']) {
			throw TrlException::of('trl_validation_failed', 'Part number out of range.', '/n', $id, 'range', [1, $imp['parts_expected']]);
		}
		$data = $this->body($r)['data'] ?? null;
		$bytes = is_string($data) ? base64_decode($data, true) : false;
		if ($bytes === false || $bytes === '') {
			throw TrlException::of('trl_validation_failed', 'data must be non-empty base64.', '/data', $id, 'format');
		}
		if (strlen($bytes) > self::PART_MAX_BYTES) {
			throw TrlException::of('trl_payload_too_large', 'A part may hold at most ' . self::PART_MAX_BYTES . ' bytes.', '/data', $id, 'too_large', [self::PART_MAX_BYTES]);
		}
		return $this->store()->putPart($id, $n, $bytes, Importer::MAX_BYTES);
	}

	public function runImport(\WP_REST_Request $r): \WP_REST_Response|array
	{
		$id = $this->urlParam($r, 'id');
		$imp = $this->store()->session($id);
		if (!in_array($imp['status'], ['receiving', 'ready'], true)) {
			throw TrlException::of('trl_conflict', "Import {$id} is already {$imp['status']}.", '/status', $id, 'already_run', ['receiving', 'ready']);
		}
		$options = $this->body($r);
		$plan = $this->c->get(Importer::class)->plan($this->store()->bundle($id), $options, $imp['scope']);
		if ($this->isDryRun($r)) {
			return ['dry_run' => true, 'import_id' => $id] + $plan;
		}
		self::assertNoConflicts($plan);
		$this->store()->setStatus($id, 'ready');
		return $this->startJob($id, $imp['scope'], $options);
	}

	private function importBody(\WP_REST_Request $r, string $scope): \WP_REST_Response|array
	{
		if (strlen((string) $r->get_body()) > Importer::MAX_BYTES) {
			throw TrlException::of('trl_payload_too_large', 'The bundle is larger than ' . Importer::MAX_BYTES . ' bytes.', '/bundle', null, 'too_large', [Importer::MAX_BYTES]);
		}
		$b = $this->body($r);
		$bundle = $b['bundle'] ?? null;
		if (!is_array($bundle)) {
			throw TrlException::of('trl_validation_failed', 'bundle (the exported JSON object) is required.', '/bundle', null, 'required');
		}
		unset($b['bundle']);
		$plan = $this->c->get(Importer::class)->plan($bundle, $b, $scope);
		if ($this->isDryRun($r)) {
			return ['dry_run' => true] + $plan;
		}
		self::assertNoConflicts($plan);
		$json = Json::encode($bundle);
		$imp = $this->store()->open($scope, 1, hash('sha256', $json), self::SESSION_TTL, isset($b['note']) && is_string($b['note']) ? $b['note'] : null, time());
		$this->store()->putPart($imp['id'], 1, $json, Importer::MAX_BYTES);
		$this->store()->setStatus($imp['id'], 'ready');
		return $this->startJob($imp['id'], $scope, $b);
	}

	/** Queue the session once (of two concurrent runs only one passes), then create the job. */
	private function startJob(string $importId, string $scope, array $options): \WP_REST_Response
	{
		$this->store()->queue($importId);
		try {
			$job = $this->c->get(Jobs::class)->create('import', ['import_id' => $importId, 'scope' => $scope, 'options' => $options]);
		} catch (\Throwable $e) {
			$this->store()->setStatus($importId, 'ready');
			throw $e;
		}
		Audit::record('import', 'job', $job['id'], null, null, "Import {$importId} ({$scope}) started.", null, isset($options['note']) && is_string($options['note']) ? $options['note'] : null);
		return $this->respond(['id' => $job['id'], 'title' => 'import · ' . $job['id'], 'import_id' => $importId, 'job' => $job], 202);
	}

	private static function assertNoConflicts(array $plan): void
	{
		if ($plan['conflicts'] !== []) {
			throw new TrlException('trl_lifecycle_import_conflict', 'The import conflicts with existing objects (see errors); nothing was imported. Use overwrite: true or overrides.', $plan['conflicts']);
		}
	}

	/** Expired sessions whose job is not queued or running. */
	private function cleanup(): void
	{
		$jobs = $this->c->get(Jobs::class);
		$this->store()->cleanup(time(), static function (?string $jobId) use ($jobs): bool {
			if ($jobId === null || $jobId === '') {
				return false;
			}
			try {
				return in_array($jobs->get($jobId)['status'], ['queued', 'running'], true);
			} catch (TrlException) {
				return false;
			}
		});
	}

	private function scope(mixed $s): string
	{
		if (!in_array($s, ['landing', 'project'], true)) {
			throw TrlException::of('trl_validation_failed', 'scope must be landing or project.', '/scope', null, 'enum', ['landing', 'project']);
		}
		return $s;
	}

	private function flag(\WP_REST_Request $r, string $name): bool
	{
		return in_array(strtolower((string) ($this->queryString($r, $name) ?? '0')), ['1', 'true', 'yes', 'on'], true);
	}

	private function store(): ImportStore
	{
		return $this->c->get(ImportStore::class);
	}
}
