<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontStore;

/**
 * /fonts — upload and management of project fonts.
 * Fonts are resources of type "font"; a landing uses a font by listing it in uses.resources and
 * referring to var(--trl-font-<key>) (or the family name) in styles and tokens.
 */
final class FontController extends Controller
{
	private const ID = 'res_[0-9a-z]{26}';

	public function register(): void
	{
		$id = ['id' => self::ID];
		$this->route('/fonts', 'GET', [$this, 'list'], ['response' => 'font-entry', 'summary' => 'Fonts: ?project=, search (key, external_id), orderby key|created_at|updated_at, order, page, per_page.', 'tags' => ['fonts'], 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'project' => 'project id', 'search' => 'text', 'orderby' => 'key|created_at|updated_at', 'order' => 'asc|desc']]);
		$this->route('/fonts', 'POST', [$this, 'create'], ['response' => 'font-entry', 'summary' => 'Upload a font family: JSON {project_id, family, faces: [{data: base64 WOFF/WOFF2, filename, weight, style, unicode_range, preload}], fallback, display, fallback_metrics, key, external_id} or multipart (fields + one file "file").', 'tags' => ['fonts'], 'request' => 'font-create', 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['response' => 'font-entry', 'summary' => 'Font by external_id.', 'tags' => ['fonts'], 'params' => ['external_id' => '[^/]{1,191}']]);
		$this->route('/fonts/import', 'POST', [$this, 'import'], ['response' => 'font-entry', 'request' => 'font-import', 'summary' => 'Import a font exported by GET /fonts/{id}/export with inline=1: {project_id, bundle, key?, external_id?}.', 'tags' => ['fonts'], 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/{id}', 'GET', [$this, 'get'], ['response' => 'font-entry', 'summary' => 'A font: payload, faces with file URLs, @font-face CSS preview, CSS variable.', 'tags' => ['fonts'], 'params' => $id]);
		$this->route('/fonts/{id}', 'PUT', [$this, 'replace'], ['response' => 'font-entry', 'summary' => 'Replace the font payload (faces by "file" sha256 or new "data"). If-Match.', 'tags' => ['fonts'], 'params' => $id, 'request' => 'font-payload-input', 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/{id}', 'PATCH', [$this, 'patch'], ['response' => 'font-entry', 'request' => 'font-patch', 'summary' => 'Change the font payload: JSON Merge Patch, or JSON Patch with Content-Type application/json-patch+json. If-Match.', 'tags' => ['fonts'], 'params' => $id, 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete a font not used by working copies or published versions (?id=<id>, X-Agent-Confirm: <id>, If-Match). Files are removed after commit.', 'tags' => ['fonts'], 'params' => $id]);
		$this->route('/fonts/{id}/faces', 'POST', [$this, 'addFace'], ['response' => 'font-entry', 'request' => 'font-face-input', 'summary' => 'Add a face (one WOFF/WOFF2 file): JSON {data, filename, weight, style, …} or multipart. If-Match.', 'tags' => ['fonts'], 'params' => $id, 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/{id}/usage', 'GET', [$this, 'usage'], ['response' => 'font-usage', 'summary' => 'Landings and versions that use the font.', 'tags' => ['fonts'], 'params' => $id]);
		$this->route('/fonts/{id}/duplicate', 'POST', [$this, 'duplicate'], ['response' => 'font-entry', 'request' => 'font-duplicate', 'summary' => 'Copy the font (to the same or another project): {project_id?, key?, family?, external_id?}.', 'tags' => ['fonts'], 'params' => $id, 'batch' => false, 'dry_run' => true]);
		$this->route('/fonts/{id}/export', 'GET', [$this, 'export'], ['response' => 'font-export', 'summary' => 'Export: payload and file manifest (sha256, size, URL); ?inline=1 — files in base64.', 'tags' => ['fonts'], 'params' => $id, 'query' => ['inline' => '1 — include files']]);
	}

	private function fonts(): FontStore
	{
		return $this->c->get(FontStore::class);
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = $this->fonts()->list($this->queryString($r, 'project'), $this->queryString($r, 'search'), $this->queryString($r, 'orderby'), $this->queryString($r, 'order'), $p['per_page'], $p['offset']);
		return $this->respondList(array_map([$this->fonts(), 'present'], $res['items']), $res['total'], $p['page'], $p['per_page']);
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->fonts()->present($this->fonts()->get($this->urlParam($r, 'id'))));
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->fonts()->present($this->fonts()->byExternal($this->urlParam($r, 'external_id'))));
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->input($r);
		$projectId = $body['project_id'] ?? null;
		if (!is_string($projectId) || $projectId === '') {
			throw TrlException::of('trl_validation_failed', 'project_id is required.', '/project_id', null, 'required');
		}
		$key = self::optString($body, 'key');
		$external = self::optString($body, 'external_id');
		$note = self::note($body);
		$payload = array_diff_key($body, array_flip(['project_id', 'key', 'external_id', 'note']));
		$prep = $this->fonts()->prepare($projectId, $payload, null);
		$row = $this->fonts()->create($projectId, $prep['payload'], $key, $external, $note, $prep['files'], $this->isDryRun($r));
		return $this->respondEntity($this->fonts()->present($row), $this->isDryRun($r) ? 200 : 201);
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		$this->requireRevision($r, (int) $row['revision'], (string) $row['id']);
		$body = $this->body($r);
		$note = self::note($body);
		$hasExternal = array_key_exists('external_id', $body);
		$external = self::optString($body, 'external_id');
		$payload = array_diff_key($body, array_flip(['note', 'external_id', 'project_id', 'key', 'id', 'revision']));
		$prep = $this->fonts()->prepare((string) $row['project_id'], $payload, $row['payload']);
		$saved = $this->fonts()->update($row, $prep['payload'], (int) $row['revision'], $note, $prep['files'], $this->isDryRun($r), $external, $hasExternal);
		return $this->respondEntity($this->fonts()->present($saved));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		$this->requireRevision($r, (int) $row['revision'], (string) $row['id']);
		$body = $this->body($r);
		$current = is_array($row['payload']) ? $row['payload'] : [];
		$note = null;
		$ct = $r->get_content_type();
		$type = is_array($ct) ? strtolower((string) ($ct['value'] ?? '')) : '';
		if (str_contains($type, 'json-patch')) {
			$patched = JsonPatch::apply($current, $body);
		} else {
			$note = self::note($body);
			unset($body['note']);
			$patched = JsonPatch::merge($current, $body);
		}
		$note ??= $this->queryString($r, 'note');
		$prep = $this->fonts()->prepare((string) $row['project_id'], $patched, $current);
		$saved = $this->fonts()->update($row, $prep['payload'], (int) $row['revision'], $note, $prep['files'], $this->isDryRun($r));
		return $this->respondEntity($this->fonts()->present($saved));
	}

	public function addFace(\WP_REST_Request $r): \WP_REST_Response
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		$this->requireRevision($r, (int) $row['revision'], (string) $row['id']);
		$body = $this->input($r);
		$note = self::note($body);
		$face = $body['faces'][0] ?? array_diff_key($body, ['note' => true]);
		$payload = is_array($row['payload']) ? $row['payload'] : [];
		$payload['faces'] = [...(array) ($payload['faces'] ?? []), $face];
		$prep = $this->fonts()->prepare((string) $row['project_id'], $payload, $row['payload']);
		$saved = $this->fonts()->update($row, $prep['payload'], (int) $row['revision'], $note, $prep['files'], $this->isDryRun($r));
		return $this->respondEntity($this->fonts()->present($saved), $this->isDryRun($r) ? 200 : 201);
	}

	public function delete(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$row = $this->fonts()->get($id);
		$this->requireRevision($r, (int) $row['revision'], $id);
		$report = $this->fonts()->delete($row, (int) $row['revision'], $this->isDryRun($r));
		return $this->respond(['id' => $id, 'title' => ($row['payload']['family'] ?? 'Font') . ' · ' . $id] + $report);
	}

	public function usage(\WP_REST_Request $r): array
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		return ['id' => (string) $row['id'], 'title' => ($row['payload']['family'] ?? 'Font') . ' · ' . $row['id']] + $this->fonts()->dependents((string) $row['id']);
	}

	public function duplicate(\WP_REST_Request $r): \WP_REST_Response
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		$body = $this->body($r);
		$target = self::optString($body, 'project_id') ?? (string) $row['project_id'];
		$payload = is_array($row['payload']) ? $row['payload'] : [];
		if (isset($body['family'])) {
			$payload['family'] = $body['family'];
		}
		$payload['faces'] = $this->facesWithData($row, $payload['faces'] ?? [], $target !== (string) $row['project_id']);
		$prep = $this->fonts()->prepare($target, $payload, $row['payload']);
		$key = self::optString($body, 'key') ?? ($target === (string) $row['project_id'] ? $row['key'] . '-copy' : (string) $row['key']);
		$saved = $this->fonts()->create($target, $prep['payload'], $key, self::optString($body, 'external_id'), self::note($body), $prep['files'], $this->isDryRun($r));
		return $this->respondEntity($this->fonts()->present($saved), $this->isDryRun($r) ? 200 : 201);
	}

	public function export(\WP_REST_Request $r): array
	{
		$row = $this->fonts()->get($this->urlParam($r, 'id'));
		$inline = in_array((string) $this->queryParam($r, 'inline'), ['1', 'true'], true);
		$store = $this->c->get(\AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore::class);
		$files = [];
		foreach ((array) ($row['payload']['faces'] ?? []) as $f) {
			$name = FontFaces::fileName((string) $f['file'], (string) ($f['format'] ?? 'woff2'));
			$entry = ['format' => $f['format'] ?? 'woff2', 'bytes' => $f['bytes'] ?? null, 'sha256' => $f['file'], 'url' => $store->url(FontFaces::folder((string) $row['project_id']), $name)];
			if ($inline) {
				$data = $store->read(FontFaces::folder((string) $row['project_id']), $name);
				$entry['data'] = $data === null ? null : base64_encode($data);
			}
			$files[(string) $f['file']] = $entry;
		}
		return [
			'id' => (string) $row['id'],
			'title' => ($row['payload']['family'] ?? 'Font') . ' · ' . $row['id'],
			'font_format' => 1,
			'key' => (string) $row['key'],
			'external_id' => $row['external_id'] ?? null,
			'payload' => $row['payload'],
			'files' => $files,
		];
	}

	public function import(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$projectId = self::optString($body, 'project_id');
		$bundle = $body['bundle'] ?? null;
		if ($projectId === null) {
			throw TrlException::of('trl_validation_failed', 'project_id is required.', '/project_id', null, 'required');
		}
		if (!is_array($bundle) || ($bundle['font_format'] ?? null) !== 1 || !is_array($bundle['payload'] ?? null)) {
			throw TrlException::of('trl_validation_failed', 'bundle: the object returned by GET /fonts/{id}/export (font_format 1).', '/bundle', null, 'bad_bundle');
		}
		$payload = $bundle['payload'];
		$faces = [];
		foreach ((array) ($payload['faces'] ?? []) as $k => $f) {
			$sha = (string) ($f['file'] ?? '');
			$file = $bundle['files'][$sha] ?? null;
			unset($f['bytes'], $f['variable'], $f['axes']);
			if (is_array($file) && is_string($file['data'] ?? null)) {
				$faces[] = ['data' => $file['data'], 'filename' => $f['original_name'] ?? null] + array_diff_key($f, ['file' => true, 'format' => true, 'original_name' => true]);
			} else {
				$faces[] = $f; // must already exist in the target project
			}
		}
		$payload['faces'] = $faces;
		$prep = $this->fonts()->prepare($projectId, $payload, null, '/bundle/payload');
		$saved = $this->fonts()->create($projectId, $prep['payload'], self::optString($body, 'key') ?? (is_string($bundle['key'] ?? null) ? $bundle['key'] : null), self::optString($body, 'external_id'), self::note($body), $prep['files'], $this->isDryRun($r));
		return $this->respondEntity($this->fonts()->present($saved), $this->isDryRun($r) ? 200 : 201);
	}

	/** Faces of a stored font with file bytes attached (to copy files into another project). */
	private function facesWithData(array $row, array $faces, bool $otherProject): array
	{
		if (!$otherProject) {
			return $faces;
		}
		$store = $this->c->get(\AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore::class);
		$out = [];
		foreach ($faces as $f) {
			$data = $store->read(FontFaces::folder((string) $row['project_id']), FontFaces::fileName((string) $f['file'], (string) ($f['format'] ?? 'woff2')));
			if ($data === null) {
				throw TrlException::of('trl_font_file_missing', 'A font file is missing on the server; re-upload the font.', null, (string) $row['id'], 'file_missing');
			}
			$out[] = ['raw' => $data, 'filename' => $f['original_name'] ?? null] + array_diff_key($f, ['file' => true, 'format' => true, 'bytes' => true, 'variable' => true, 'axes' => true, 'original_name' => true]);
		}
		return $out;
	}

	/**
	 * JSON body, or multipart fields + one uploaded file "file" (becomes faces[0] with raw bytes).
	 */
	private function input(\WP_REST_Request $r): array
	{
		$files = method_exists($r, 'get_file_params') ? $r->get_file_params() : [];
		if (!is_array($files) || !isset($files['file'])) {
			return $this->body($r);
		}
		$fields = (array) $r->get_body_params();
		$file = $files['file'];
		if (!is_array($file) || (int) ($file['error'] ?? 1) !== 0 || !is_string($file['tmp_name'] ?? null)) {
			throw TrlException::of('trl_validation_failed', 'The uploaded file "file" was not received.', '/file', null, 'upload_failed');
		}
		if (!(defined('TRL_TESTING') && TRL_TESTING) && !is_uploaded_file($file['tmp_name'])) {
			throw TrlException::of('trl_validation_failed', 'Not an uploaded file.', '/file', null, 'upload_failed');
		}
		$max = (int) $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class)->get('style.font_max_bytes');
		if ((int) ($file['size'] ?? 0) > $max) {
			throw new TrlException('trl_validation_failed', 'The font is not valid.', [Errors::item('trl_font_too_large', "The font file is larger than {$max} bytes.", '/file', null, 'too_large')], 413);
		}
		$raw = (string) file_get_contents($file['tmp_name']);
		$face = ['raw' => $raw, 'filename' => (string) ($file['name'] ?? '')];
		foreach (['id', 'weight', 'style', 'stretch', 'unicode_range', 'display'] as $k) {
			if (isset($fields[$k]) && $fields[$k] !== '') {
				$face[$k] = (string) $fields[$k];
			}
		}
		if (isset($fields['preload'])) {
			$face['preload'] = in_array((string) $fields['preload'], ['1', 'true', 'yes'], true);
		}
		$out = ['faces' => [$face]];
		foreach (['project_id', 'family', 'key', 'external_id', 'display', 'note', 'description'] as $k) {
			if (isset($fields[$k]) && $fields[$k] !== '') {
				$out[$k] = (string) $fields[$k];
			}
		}
		if (isset($fields['fallback']) && $fields['fallback'] !== '') {
			$fb = json_decode((string) $fields['fallback'], true);
			$out['fallback'] = is_array($fb) ? $fb : array_map('trim', explode(',', (string) $fields['fallback']));
		}
		if (isset($fields['fallback_metrics']) && $fields['fallback_metrics'] !== '') {
			$out['fallback_metrics'] = json_decode((string) $fields['fallback_metrics'], true);
		}
		return $out;
	}

	private static function optString(array $body, string $key): ?string
	{
		$v = $body[$key] ?? null;
		return is_string($v) && $v !== '' ? $v : null;
	}

	private static function note(array $body): ?string
	{
		$v = $body['note'] ?? null;
		return is_string($v) && $v !== '' ? mb_substr($v, 0, 2000) : null;
	}
}
