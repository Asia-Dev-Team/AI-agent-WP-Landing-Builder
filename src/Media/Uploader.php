<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\Svg;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\SvgRejected;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Uploads and replacements through the module (upload, file name before upload, binding to a
 * project; safe handling of SVG and media).
 *
 * The type is detected from the content (FileSniffer) and must be allowed (media.upload_types); the
 * stored extension follows the content. SVG is sanitized before it is written. Raster images are
 * checked for consistency and size (media.max_pixels). The file goes into the uploads folder under the
 * agent's name (cyr2lat's filter of sanitize_file_name is suspended for this call only), then the
 * attachment is created by WordPress functions (its usual sizes and metadata). The module records the
 * attachment as its own (trl_media_meta.owned) — only such attachments can be replaced or deleted
 * through the API.
 */
final class Uploader
{
	/** Callbacks of sanitize_file_name suspended while the agent's file name is applied. */
	public const SUSPENDED_FILTER_CLASSES = ['CyrToLat\\'];

	/**
	 * @param \Closure(): array $settings
	 * @param \Closure(string): bool $projectExists
	 */
	public function __construct(
		private readonly LibraryInterface $library,
		private readonly MetaStore $store,
		private readonly Derivatives $derivatives,
		private readonly \Closure $settings,
		private readonly \Closure $projectExists,
	) {
	}

	/** Effective upload limit, bytes. */
	public function maxBytes(): int
	{
		$s = ($this->settings)();
		$server = $this->library->maxUploadSize();
		return $server > 0 ? min((int) $s['max_upload_bytes'], $server) : (int) $s['max_upload_bytes'];
	}

	/**
	 * Check an incoming file and bring it to the form that will be stored.
	 *
	 * @return array{kind: string, group: string, mime: string, bytes: string, width: ?int, height: ?int, sha256: string, removed: ?list<string>, name: string}
	 * @throws TrlException
	 */
	public function inspect(string $bytes, string $desiredName, string $namePath = '/filename'): array
	{
		$s = ($this->settings)();
		if ($bytes === '') {
			throw TrlException::of('trl_media_no_file', 'The file is empty.', '/file', null, 'empty');
		}
		$limit = $this->maxBytes();
		if (strlen($bytes) > $limit) {
			throw TrlException::of('trl_media_too_large', 'The file is larger than ' . $limit . ' bytes.', '/file', null, 'bytes', [$limit]);
		}
		$kind = FileSniffer::detect($bytes);
		$allowed = array_values(array_intersect(array_keys(FileSniffer::KINDS), (array) $s['upload_types']));
		if ($kind === null || !in_array($kind, $allowed, true)) {
			throw TrlException::of('trl_media_unsupported_type', $kind === null ? 'The file type is not recognised by its content.' : "Uploads of type {$kind} are disabled (media.upload_types).", '/file', null, $kind === null ? 'unknown_type' : 'type_disabled', $allowed);
		}
		$group = FileSniffer::group($kind);
		$w = null;
		$h = null;
		$removed = null;
		if ($group === 'raster' || $group === 'icon') {
			$dims = FileSniffer::dimensions($kind, $bytes);
			if ($dims === null) {
				throw TrlException::of('trl_media_invalid_file', "The file looks like {$kind} but cannot be read as one (damaged or forged).", '/file', null, 'unreadable');
			}
			[$w, $h] = $dims;
			if ($w * $h > (int) $s['max_pixels']) {
				throw TrlException::of('trl_media_too_large', "The image has {$w}×{$h} pixels, more than media.max_pixels.", '/file', null, 'pixels', [(int) $s['max_pixels']]);
			}
			if ($group === 'raster' && !FileSniffer::decodes($kind, $bytes, $w, $h)) {
				throw TrlException::of('trl_media_invalid_file', "The file has a {$kind} header but does not decode as an image (damaged or forged).", '/file', null, 'undecodable');
			}
		} elseif ($group === 'svg') {
			try {
				$clean = (new Svg((int) $s['svg_max_bytes']))->file($bytes);
			} catch (SvgRejected $e) {
				throw TrlException::of('trl_media_svg_rejected', $e->getMessage(), '/file', null, $e->reason);
			}
			$bytes = $clean['svg'];
			$w = $clean['width'];
			$h = $clean['height'];
			$removed = array_slice(array_column($clean['removed'], 'what'), 0, 100);
		}
		$name = FileName::prepare($desiredName !== '' ? $desiredName : 'file', $kind, $namePath);
		return [
			'kind' => $kind,
			'group' => $group,
			'mime' => FileSniffer::mime($kind),
			'bytes' => $bytes,
			'width' => $w,
			'height' => $h,
			'sha256' => hash('sha256', $bytes),
			'removed' => $removed,
			'name' => $name,
		];
	}

	/**
	 * Upload a new file.
	 *
	 * @param array{bytes: string, name: string} $file
	 * @param array{filename?: string, project_id?: string, alt?: string, title?: string, caption?: string, description?: string, focal?: array, external_id?: string, dedupe?: bool, note?: string} $fields
	 * @return array{id: ?int, status: string, info: array}
	 */
	public function upload(array $file, array $fields, bool $dryRun): array
	{
		$info = $this->inspect($file['bytes'], (string) ($fields['filename'] ?? $file['name']));
		$project = isset($fields['project_id']) && $fields['project_id'] !== '' ? (string) $fields['project_id'] : null;
		if ($project !== null && !($this->projectExists)($project)) {
			throw TrlException::of('trl_validation_failed', "Project {$project} does not exist.", '/project_id', $project, 'project_not_found');
		}
		$external = isset($fields['external_id']) && $fields['external_id'] !== '' ? (string) $fields['external_id'] : null;
		\AsiaDevTeam\LandingBuilder\Db\Repository::assertExternalId($external);
		if ($external !== null && ($taken = $this->store->findByExternal($external)) !== null) {
			throw TrlException::of('trl_conflict', "external_id is already used by attachment {$taken}.", '/external_id', (string) $taken, 'duplicate');
		}
		$focal = isset($fields['focal']) ? MediaRef::focal($fields['focal']) : null;
		$public = ['kind' => $info['kind'], 'mime' => $info['mime'], 'bytes' => strlen($info['bytes']), 'width' => $info['width'], 'height' => $info['height'], 'sha256' => $info['sha256'], 'requested_filename' => $info['name'], 'sanitized' => $info['removed']];

		if (!empty($fields['dedupe'])) {
			foreach ($this->store->findBySha($info['sha256']) as $existing) {
				if ($this->library->get($existing) !== null) {
					if (!$dryRun && $project !== null) {
						Tx::run(function () use ($existing, $project): void {
							if ($this->store->bind($existing, $project)) {
								Audit::record('media.bind', 'media', (string) $existing, null, null, "Attachment {$existing} bound to project {$project} (upload deduplicated).");
							}
						});
					}
					return ['id' => $existing, 'status' => 'deduplicated', 'info' => $public];
				}
			}
		}
		if ($dryRun) {
			return ['id' => null, 'status' => 'dry_run', 'info' => $public];
		}

		$uploads = $this->library->uploads();
		$stored = $this->write($info['bytes'], $info['name'], $info['kind'], (string) $uploads['path']);
		$id = null;
		try {
			$title = isset($fields['title']) && $fields['title'] !== '' ? (string) $fields['title'] : (string) preg_replace('/\.[^.]+$/', '', $info['name']);
			$id = $this->library->insert($stored['path'], ['mime' => $info['mime'], 'title' => $title, 'caption' => (string) ($fields['caption'] ?? ''), 'description' => (string) ($fields['description'] ?? '')]);
			$this->library->generateMeta($id, $stored['path'], self::extraMeta($info, $stored), self::wpSizes($info['group']));
			if (isset($fields['alt'])) {
				$this->library->updateFields($id, ['alt' => (string) $fields['alt']]);
			}
			$newId = $id;
			$originalName = (string) ($file['name'] !== '' ? $file['name'] : $info['name']);
			Tx::run(function () use ($newId, $info, $external, $focal, $project, $stored, $fields, $originalName): void {
				$this->store->insertOwned($newId, ['original_name' => $originalName, 'sha256' => $info['sha256'], 'external_id' => $external, 'focal' => $focal]);
				if ($project !== null) {
					$this->store->bind($newId, $project);
				}
				Audit::record('media.upload', 'media', (string) $newId, null, 1, "Uploaded {$stored['name']} ({$info['mime']}, " . strlen($info['bytes']) . ' bytes)' . ($project !== null ? ", project {$project}" : '') . '.', null, isset($fields['note']) ? (string) $fields['note'] : null);
			});
		} catch (\Throwable $e) {
			if ($id !== null) {
				$this->library->delete($id);
			} elseif (is_file($stored['path'])) {
				@unlink($stored['path']);
			}
			throw $e;
		}
		return ['id' => $id, 'status' => 'created', 'info' => $public + ['filename' => $stored['name'], 'suspended_filters' => $stored['suspended']]];
	}

	/**
	 * Replace the file of an attachment (the caller checked ownership and use by the site).
	 *
	 * @param array{bytes: string, name: string} $file
	 * @param array{filename?: string, delete_old?: bool, note?: string} $fields
	 * @return array{status: string, info: array}
	 */
	public function replace(array $att, array $file, array $fields, bool $dryRun): array
	{
		$id = (int) $att['id'];
		$currentKind = FileSniffer::kindOfMime((string) $att['mime']);
		$currentName = (string) preg_replace('/-(scaled|rotated)(\.[^.]+)$/', '$2', basename((string) $att['file']));
		$desired = (string) ($fields['filename'] ?? '');
		if ($desired === '') {
			$desired = (string) preg_replace('/\.[^.]+$/', '', $currentName);   // same name, extension of the new content
		}
		$info = $this->inspect($file['bytes'], $desired);
		if (FileSniffer::group($info['kind']) !== FileSniffer::group($currentKind)) {
			throw TrlException::of('trl_validation_failed', "A {$currentKind} attachment can be replaced only by a file of the same group (" . FileSniffer::group($currentKind) . ").", '/file', (string) $id, 'kind_mismatch', [FileSniffer::group($currentKind)]);
		}
		$public = ['kind' => $info['kind'], 'mime' => $info['mime'], 'bytes' => strlen($info['bytes']), 'width' => $info['width'], 'height' => $info['height'], 'sha256' => $info['sha256'], 'requested_filename' => $info['name'], 'sanitized' => $info['removed'], 'old_url' => (string) $att['url']];
		if ($dryRun) {
			return ['status' => 'dry_run', 'info' => $public];
		}
		$uploads = $this->library->uploads();
		$dir = dirname((string) $att['path']);
		if ($att['path'] === '' || !str_starts_with($dir, rtrim((string) $uploads['basedir'], '/')) || !is_dir($dir)) {
			$dir = (string) $uploads['path'];
		}
		$stored = $this->write($info['bytes'], $info['name'], $info['kind'], $dir);
		$oldMeta = (array) $att['meta'];
		$oldPath = (string) $att['path'];
		try {
			$this->library->setFile($id, $stored['path'], $info['mime']);
			$this->library->generateMeta($id, $stored['path'], self::extraMeta($info, $stored), self::wpSizes($info['group']));
		} catch (\Throwable $e) {
			try {
				if ($oldPath !== '') {
					$this->library->setFile($id, $oldPath, (string) $att['mime']);
				}
				$this->library->generateMeta($id, $oldPath, $oldMeta, false);
			} catch (\Throwable) {
				// best effort; the original error is reported
			}
			@unlink($stored['path']);
			throw $e;
		}
		$this->derivatives->forget($id);
		Tx::run(function () use ($id, $info, $stored, $att, $fields, $file): void {
			$this->store->update($id, ['sha256' => $info['sha256'], 'original_name' => (string) ($file['name'] !== '' ? $file['name'] : $info['name'])], null);
			Audit::record('media.replace', 'media', (string) $id, null, null, "File of attachment {$id} replaced: {$att['file']} → {$stored['name']} ({$info['mime']}).", null, isset($fields['note']) ? (string) $fields['note'] : null);
		});
		$deleted = 0;
		if (!empty($fields['delete_old']) && $oldPath !== '' && $oldPath !== $stored['path']) {
			$this->library->deleteFiles($id, $oldMeta, $oldPath);
			$deleted = $this->derivatives->deleteAll($id);
		}
		return ['status' => 'replaced', 'info' => $public + ['filename' => $stored['name'], 'old_files_deleted' => !empty($fields['delete_old']), 'derivatives_deleted' => $deleted, 'suspended_filters' => $stored['suspended']]];
	}

	/**
	 * Write the file into $dir under the prepared name (WordPress sanitizing without transliteration,
	 * unique name, exclusive create, then the content via a temporary file and rename).
	 *
	 * @return array{path: string, name: string, suspended: list<string>}
	 */
	private function write(string $bytes, string $name, string $kind, string $dir): array
	{
		$s = ($this->settings)();
		if ($dir === '' || (!is_dir($dir) && !(function_exists('wp_mkdir_p') ? wp_mkdir_p($dir) : @mkdir($dir, 0775, true)))) {
			throw TrlException::of('trl_media_upload_failed', 'The uploads folder is not writable.', null, null, 'uploads_dir');
		}
		$pick = function () use ($name, $dir): string {
			return $this->library->uniqueFileName($dir, $this->library->sanitizeFileName($name));
		};
		$suspended = [];
		for ($attempt = 0; $attempt < 5; $attempt++) {
			if ($s['preserve_filename']) {
				[$final, $suspended] = $this->library->withoutFilters('sanitize_file_name', self::SUSPENDED_FILTER_CLASSES, $pick);
			} else {
				$final = $pick();
			}
			$final = (string) $final;
			$ext = strtolower(pathinfo($final, PATHINFO_EXTENSION));
			if ($final === '' || !in_array($ext, FileSniffer::extensions($kind), true) || str_contains($final, '/')) {
				throw TrlException::of('trl_media_bad_filename', 'The file name is not usable after sanitizing.', '/filename', null, 'sanitized_away');
			}
			$path = rtrim($dir, '/') . '/' . $final;
			$fh = @fopen($path, 'x');   // reserve the name: no other upload can take it now
			if ($fh === false) {
				continue;
			}
			fclose($fh);
			$tmp = rtrim($dir, '/') . '/.trl-upload-' . bin2hex(random_bytes(6)) . '.tmp';
			if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $path)) {
				@unlink($tmp);
				@unlink($path);
				throw TrlException::of('trl_media_upload_failed', 'The file could not be written to the uploads folder.', null, null, 'write_failed');
			}
			$stat = @stat($dir);
			if (is_array($stat)) {
				@chmod($path, $stat['mode'] & 0000666);
			}
			return ['path' => $path, 'name' => $final, 'suspended' => $suspended];
		}
		throw TrlException::of('trl_media_upload_failed', 'No free file name could be reserved.', '/filename', null, 'name_taken');
	}

	/** Metadata WordPress does not compute for SVG and icons. */
	private static function extraMeta(array $info, array $stored): array
	{
		if ($info['group'] === 'svg' || $info['group'] === 'icon') {
			return array_filter(['width' => $info['width'], 'height' => $info['height'], 'filesize' => strlen($info['bytes'])], static fn (mixed $v): bool => $v !== null);
		}
		return [];
	}

	/** WordPress sizes are made for raster images, videos and documents (PDF previews), not for SVG and icons. */
	private static function wpSizes(string $group): bool
	{
		return !in_array($group, ['svg', 'icon'], true);
	}
}
