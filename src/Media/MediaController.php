<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * REST routes of the media module. The existing wp/v2/media stays
 * available to the agent; attachments uploaded there are used by the builder but never deleted by it.
 */
final class MediaController extends Controller
{
	private const ID = '\d+';

	private const PROJECT = '[A-Za-z0-9_-]{1,64}';

	public function register(): void
	{
		$id = ['id' => self::ID];
		$this->route('/media', 'GET', [$this, 'list'], [
			'summary' => 'Search and filter the media library.',
			'tags' => ['media'],
			'response' => 'media',
			'query' => [
				'search' => 'substring of the title, file name, alt, original name or caption',
				'mime' => 'MIME type (image/jpeg) or its top level (image)',
				'kind' => 'image|svg|icon|video|document',
				'project' => 'project ID, or "none" — bound to no project',
				'used' => '1 — used by landings or versions, 0 — not used',
				'owned' => '1 — uploaded through the builder, 0 — other attachments',
				'orderby' => 'date|title|id', 'order' => 'asc|desc', 'page' => 'page', 'per_page' => 'up to 100',
			],
		]);
		$this->route('/media/formats', 'GET', [$this, 'formats'], ['response' => 'media-formats', 'summary' => 'Server support of AVIF/WebP derivatives, allowed upload types and limits.', 'tags' => ['media']]);
		$this->route('/media/upload', 'POST', [$this, 'upload'], [
			'dry_run' => true,
			'summary' => 'Upload a file: multipart (field "file" + fields), raw body (Content-Type of the file, Content-Disposition filename, fields in the query) or JSON {content_base64, filename, …}.',
			'description' => 'Type is detected from the content; SVG is sanitized before it is written; file name as given (Cyrillic kept). Fields: filename, project_id, alt, title, caption, description, focal {x,y}, external_id, dedupe, note.',
			'tags' => ['media'], 'request' => 'media-upload-fields', 'response' => 'media', 'batch' => false,
		]);
		$this->route('/media/usage-scan', 'POST', [$this, 'usageScan'], ['response' => 'job', 'summary' => 'Long operation: full scan of post contents for attachments {attachments: [ids]} (needed before deleting or replacing when many posts changed after the upload).', 'tags' => ['media'], 'request' => 'media-usage-scan']);
		$this->route('/media/derivatives/run', 'POST', [$this, 'derivativesJob'], ['response' => 'media-derivatives-run', 'request' => 'no-body', 'summary' => 'Long operation that makes queued derivatives (returns the active one or creates it).', 'tags' => ['media']]);
		$this->route('/media/derivatives/cleanup', 'POST', [$this, 'cleanup'], ['response' => 'job', 'request' => 'media-derivatives-cleanup', 'summary' => 'Long operation: remove derivative files of attachments no landing or version uses ({"report_only": true} — only list them).', 'tags' => ['media']]);
		$this->route('/media/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['summary' => 'Attachment by external_id of the agent.', 'tags' => ['media'], 'params' => ['external_id' => '[^/]{1,191}'], 'response' => 'media']);
		$this->route('/media/{id}', 'GET', [$this, 'get'], ['summary' => 'Attachment: metadata, public URL, sizes, derivatives, projects, usage counts.', 'tags' => ['media'], 'params' => $id, 'response' => 'media']);
		$this->route('/media/{id}', 'PATCH', [$this, 'patch'], [
			'summary' => 'Change alt, title, caption, description (only attachments uploaded through the builder and not used elsewhere on the site), focal point and external_id (any attachment). JSON Merge Patch or JSON Patch; If-Match: revision.',
			'tags' => ['media'], 'params' => $id, 'request' => 'media-patch', 'response' => 'media',
		]);
		$this->route('/media/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete an attachment uploaded through the builder and used nowhere (?id=<id> and X-Agent-Confirm: <id>).', 'tags' => ['media'], 'params' => $id, 'batch' => false, 'dry_run' => true]);
		$this->route('/media/{id}/usage', 'GET', [$this, 'usage'], ['response' => 'media-usage', 'query' => ['deep' => '1 — also start a full scan of post contents'], 'summary' => 'Who uses the attachment: working copies, published and old versions, the site (posts, meta, options). ?deep=1 — also start a full scan of post contents.', 'tags' => ['media'], 'params' => $id]);
		$this->route('/media/{id}/check', 'GET', [$this, 'check'], ['response' => 'media-check', 'query' => ['http' => '0 — without the HTTP request to the URL'], 'summary' => 'File on disk and readable, content unchanged, URL answers, sizes and derivatives exist. ?http=0 — without the HTTP request.', 'tags' => ['media'], 'params' => $id, 'batch' => false]);
		$this->route('/media/{id}/derivatives', 'GET', [$this, 'derivatives'], ['response' => 'media-derivatives', 'summary' => 'Derivatives of the attachment.', 'tags' => ['media'], 'params' => $id]);
		$this->route('/media/{id}/derivatives', 'POST', [$this, 'makeDerivatives'], [
			'response' => 'media-derivatives-result', 'summary' => 'Make derivatives now: {variants: [{width, height, aspect, crop, focal, format, quality}], for_ref: <media reference>, budget_seconds}; what does not fit in the budget is queued.',
			'tags' => ['media'], 'params' => $id, 'request' => 'media-derivatives-request', 'batch' => false, 'dry_run' => true,
		]);
		$this->route('/media/{id}/url', 'GET', [$this, 'url'], ['response' => 'media-url', 'query' => ['width' => 'pixels', 'height' => 'pixels', 'aspect' => 'e.g. 1.91:1', 'format' => 'jpeg|png|webp|avif|original', 'quality' => '1–100'], 'summary' => 'Absolute URL of an image variant for social networks and structured data: ?width=&height=&aspect=&format=jpeg|png|webp|avif|original&quality=.', 'tags' => ['media'], 'params' => $id, 'batch' => false]);
		$this->route('/media/{id}/replace', 'POST', [$this, 'replace'], [
			'response' => 'media', 'summary' => 'Replace the file (only attachments uploaded through the builder and not used elsewhere on the site); the answer lists affected landings and versions. Same input forms as upload; fields: filename, delete_old, note.',
			'tags' => ['media'], 'params' => $id, 'request' => 'media-upload-fields', 'batch' => false, 'dry_run' => true,
		]);
		$this->route('/media/{id}/projects', 'GET', [$this, 'projects'], ['response' => 'media-projects', 'summary' => 'Projects the attachment is bound to.', 'tags' => ['media'], 'params' => $id]);
		$this->route('/media/{id}/projects', 'POST', [$this, 'bind'], ['response' => 'media-binding', 'request' => 'media-project-bind', 'summary' => 'Bind the attachment to a project: {project_id}.', 'tags' => ['media'], 'params' => $id]);
		$this->route('/media/{attachment}/projects/{id}', 'DELETE', [$this, 'unbind'], ['response' => 'media-binding', 'summary' => 'Unbind the attachment from a project (?id=<project> and X-Agent-Confirm: <project>).', 'tags' => ['media'], 'params' => ['attachment' => self::ID, 'id' => self::PROJECT]]);
	}

	private function manager(): MediaManager
	{
		return $this->c->get(MediaManager::class);
	}

	private function mediaId(\WP_REST_Request $r, string $param = 'id'): int
	{
		$v = $this->urlParam($r, $param);
		if (!ctype_digit($v) || (int) $v < 1) {
			throw TrlException::of('trl_bad_request', 'Attachment ID must be a positive integer.', null, $v, 'bad_id');
		}
		return (int) $v;
	}

	private function note(\WP_REST_Request $r, array $body = []): ?string
	{
		$n = $body['note'] ?? $this->queryParam($r, 'note');
		return is_string($n) && $n !== '' ? mb_substr($n, 0, 2000) : null;
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$q = [];
		foreach (['search', 'mime', 'kind', 'project', 'used', 'owned', 'orderby', 'order'] as $k) {
			$v = $this->queryString($r, $k);
			if ($v !== null) {
				$q[$k] = $v;
			}
		}
		$res = $this->manager()->list($q, $p['per_page'], $p['offset']);
		return $this->respondList($res['items'], $res['total'], $p['page'], $p['per_page']);
	}

	public function formats(): array
	{
		return $this->manager()->formats();
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->manager()->entity($this->mediaId($r)));
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->manager()->byExternal($this->urlParam($r, 'external_id')));
	}

	public function upload(\WP_REST_Request $r): \WP_REST_Response
	{
		[$file, $fields] = $this->incoming($r);
		$this->c->get(SchemaRegistry::class)->assert('media-upload-fields', $fields);
		unset($fields['delete_old']);
		$res = $this->manager()->upload($file, $fields, $this->isDryRun($r));
		$status = match ($res['status']) { 'created' => 201, default => 200 };
		return $this->respondEntity($res, $status);
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->mediaId($r);
		[$file, $fields] = $this->incoming($r);
		$this->c->get(SchemaRegistry::class)->assert('media-upload-fields', $fields);
		$fields = array_intersect_key($fields, array_flip(['filename', 'delete_old', 'note']));
		return $this->respondEntity($this->manager()->replace($id, $file, $fields, $this->isDryRun($r)));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->mediaId($r);
		$m = $this->manager();
		$m->requireAttachment($id);
		$this->requireRevision($r, $m->revision($id), (string) $id);
		$ct = strtolower((string) ($r->get_content_type()['value'] ?? ''));
		$body = $this->body($r);
		return $this->respondEntity($m->patch($id, $body, $ct === 'application/json-patch+json', $m->revision($id), $this->isDryRun($r), $this->note($r)));
	}

	public function delete(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respond($this->manager()->delete($this->mediaId($r), $this->isDryRun($r), $this->note($r)));
	}

	public function usage(\WP_REST_Request $r): array
	{
		$deep = in_array((string) $this->queryParam($r, 'deep'), ['1', 'true'], true);
		return $this->manager()->usageReport($this->mediaId($r), $deep);
	}

	public function check(\WP_REST_Request $r): array
	{
		$http = !in_array((string) $this->queryParam($r, 'http'), ['0', 'false'], true);
		return $this->manager()->check($this->mediaId($r), $http);
	}


	public function derivatives(\WP_REST_Request $r): array
	{
		$e = $this->manager()->entity($this->mediaId($r));
		return ['id' => $e['id'], 'title' => $e['title'], 'local_file' => $e['local_file'] ?? false, 'derivatives' => $e['derivatives'] ?? []];
	}

	public function makeDerivatives(\WP_REST_Request $r): \WP_REST_Response
	{
		$res = $this->manager()->makeDerivatives($this->mediaId($r), $this->body($r), $this->isDryRun($r));
		return $this->respond($res, $res['pending'] > 0 && !$res['dry_run'] ? 202 : 200);
	}

	public function url(\WP_REST_Request $r): array
	{
		$id = $this->mediaId($r);
		$this->manager()->requireAttachment($id);
		$variant = [];
		foreach (['width', 'height', 'quality'] as $k) {
			$v = $this->queryParam($r, $k);
			if ($v !== null && $v !== '') {
				if (!ctype_digit((string) $v) || (int) $v < 1 || (int) $v > ($k === 'quality' ? 100 : 4096)) {
					throw TrlException::of('trl_validation_failed', "{$k} must be a positive integer.", '/' . $k, null, 'invalid');
				}
				$variant[$k] = (int) $v;
			}
		}
		$aspect = $this->queryParam($r, 'aspect');
		if (is_string($aspect) && $aspect !== '') {
			if (MediaRef::aspect($aspect) === null) {
				throw TrlException::of('trl_validation_failed', 'aspect must be "W:H".', '/aspect', null, 'invalid');
			}
			$variant['aspect'] = $aspect;
		}
		$format = $this->queryParam($r, 'format');
		if (is_string($format) && $format !== '') {
			if (!in_array($format, ['jpeg', 'png', 'webp', 'avif', 'original'], true)) {
				throw TrlException::of('trl_validation_failed', 'Unknown format.', '/format', null, 'invalid', ['jpeg', 'png', 'webp', 'avif', 'original']);
			}
			$variant['format'] = $format;
		}
		return (array) $this->c->get(MediaService::class)->imageUrl($id, $variant);
	}

	public function projects(\WP_REST_Request $r): array
	{
		$e = $this->manager()->entity($this->mediaId($r), false);
		return ['id' => $e['id'], 'title' => $e['title'], 'projects' => $e['projects']];
	}

	public function bind(\WP_REST_Request $r): array
	{
		$body = $this->body($r);
		$project = $body['project_id'] ?? null;
		if (!is_string($project) || preg_match('/^' . self::PROJECT . '$/D', $project) !== 1) {
			throw TrlException::of('trl_validation_failed', 'project_id is required.', '/project_id', null, 'required');
		}
		return $this->manager()->bind($this->mediaId($r), $project, $this->note($r, $body));
	}

	public function unbind(\WP_REST_Request $r): array
	{
		$project = $this->urlParam($r, 'id');
		return $this->manager()->unbind($this->mediaId($r, 'attachment'), $project, $this->note($r));
	}

	public function usageScan(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$this->c->get(SchemaRegistry::class)->assert('media-usage-scan', $body);
		$job = $this->c->get(Jobs::class)->create('media.usage-scan', ['attachments' => array_values(array_unique($body['attachments']))]);
		return $this->respond($job + ['title' => 'media.usage-scan · ' . $job['id']], 202);
	}

	public function derivativesJob(): \WP_REST_Response
	{
		$job = ($this->c->get(MediaModule::JOB_ENSURER))(true);
		return $job === null ? $this->respond(['pending' => 0, 'job' => null]) : $this->respond($job + ['title' => 'media.derivatives · ' . $job['id']], 202);
	}

	public function cleanup(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$job = $this->c->get(Jobs::class)->create('media.derivatives-cleanup', ['report_only' => ($body['report_only'] ?? false) === true]);
		return $this->respond($job + ['title' => 'media.derivatives-cleanup · ' . $job['id']], 202);
	}

	/**
	 * File and fields of an upload or replacement, in any of the three forms.
	 *
	 * @return array{0: array{bytes: string, name: string}, 1: array}
	 */
	private function incoming(\WP_REST_Request $r): array
	{
		$files = $r->get_file_params();
		if (isset($files['file']) && is_array($files['file'])) {
			$f = $files['file'];
			$err = (int) ($f['error'] ?? UPLOAD_ERR_OK);
			if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
				throw TrlException::of('trl_media_too_large', 'The file is larger than the server accepts.', '/file', null, 'bytes');
			}
			if ($err === UPLOAD_ERR_NO_FILE) {
				throw TrlException::of('trl_media_no_file', 'No file in the field "file".', '/file', null, 'missing');
			}
			$tmp = (string) ($f['tmp_name'] ?? '');
			if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp) || (!defined('TRL_TESTING') && !is_uploaded_file($tmp))) {
				throw TrlException::of('trl_media_upload_failed', 'The upload did not arrive completely.', '/file', null, 'upload_error');
			}
			$fields = self::formFields((array) $r->get_body_params());
			return [['bytes' => (string) file_get_contents($tmp), 'name' => (string) ($f['name'] ?? '')], $fields];
		}
		$ct = strtolower(trim(explode(';', (string) $r->get_header('Content-Type'))[0]));
		if ($ct === 'application/json' || $ct === '') {
			$body = $this->body($r);
			$data = $body['content_base64'] ?? null;
			if (!is_string($data) || $data === '') {
				throw TrlException::of('trl_media_no_file', 'Send the file as multipart (field "file"), as the raw body, or as content_base64 in JSON.', '/content_base64', null, 'missing');
			}
			$bytes = base64_decode((string) preg_replace('/\s+/', '', $data), true);
			if ($bytes === false) {
				throw TrlException::of('trl_validation_failed', 'content_base64 is not valid base64.', '/content_base64', null, 'invalid_base64');
			}
			unset($body['content_base64']);
			return [['bytes' => $bytes, 'name' => (string) ($body['filename'] ?? '')], $body];
		}
		if (str_starts_with($ct, 'multipart/')) {
			throw TrlException::of('trl_media_no_file', 'The multipart request has no field "file".', '/file', null, 'missing');
		}
		$name = FileName::fromContentDisposition((string) $r->get_header('Content-Disposition'));
		$fields = self::formFields((array) $r->get_query_params());
		unset($fields['dry_run'], $fields['if_match']);
		return [['bytes' => (string) $r->get_body(), 'name' => $name], $fields];
	}

	/** String fields of a form or query → typed fields (focal, dedupe, delete_old). */
	private static function formFields(array $raw): array
	{
		$out = [];
		foreach (['filename', 'project_id', 'alt', 'title', 'caption', 'description', 'external_id', 'note'] as $k) {
			if (isset($raw[$k]) && is_string($raw[$k])) {
				$out[$k] = $raw[$k];
			}
		}
		foreach (['dedupe', 'delete_old'] as $k) {
			if (isset($raw[$k]) && is_string($raw[$k])) {
				$out[$k] = in_array(strtolower($raw[$k]), ['1', 'true', 'yes'], true);
			}
		}
		if (isset($raw['focal']) && is_string($raw['focal'])) {
			$d = json_decode($raw['focal'], true);
			$out['focal'] = is_array($d) ? $d : $raw['focal'];
		} elseif (isset($raw['focal_x'], $raw['focal_y']) && is_numeric($raw['focal_x']) && is_numeric($raw['focal_y'])) {
			$out['focal'] = ['x' => (float) $raw['focal_x'], 'y' => (float) $raw['focal_y']];
		}
		return $out;
	}
}
