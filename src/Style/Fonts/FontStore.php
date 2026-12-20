<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Fonts;

use AsiaDevTeam\LandingBuilder\Core\Contracts\FontStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;

/**
 * Fonts of a project: resources of type "font" (one family with its faces per resource; the
 * key becomes the CSS variable --trl-font-<key>), stored, versioned, journaled and checked for
 * dependents by the shared resource store (ResourceStoreInterface, data module); files are kept by this
 * module in uploads/trl-fonts/<project>/<sha256>.<ext>.
 *
 * Files are content-addressed and written before the resource is created or changed (an orphan file
 * after a failed write is harmless and reused on the next upload). When a font resource is deleted
 * (through /fonts or /resources) its files are removed after commit — only those no other font of the
 * project and no landing version snapshot refers to (old versions stay restorable).
 */
final class FontStore implements FontStoreInterface
{
	public const TYPE = 'font';

	/** @var \Closure(string $sha256): bool is a file referenced by a stored version snapshot */
	private \Closure $versionScan;

	public function __construct(
		private readonly ResourceStoreInterface $resources,
		private readonly FontFaces $faces,
		private readonly AssetStore $store,
		private readonly Defaults $defaults,
		?\Closure $versionScan = null,
	) {
		$this->versionScan = $versionScan ?? self::versionsReferring(...);
	}

	public function faces(): FontFaces
	{
		return $this->faces;
	}

	/** @throws TrlException trl_not_found */
	public function get(string $id): array
	{
		$row = $this->resources->get($id);
		if (($row['type'] ?? '') !== self::TYPE) {
			throw TrlException::notFound('Font', $id);
		}
		return $row;
	}

	/** @throws TrlException trl_not_found */
	public function byExternal(string $externalId): array
	{
		$row = $this->resources->byExternal($externalId);
		if (($row['type'] ?? '') !== self::TYPE) {
			throw TrlException::notFound('Font', $externalId);
		}
		return $row;
	}

	/** @return array{items:list<array>, total:int} */
	public function list(?string $projectId, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset): array
	{
		$filters = ['type' => self::TYPE];
		if ($projectId !== null && $projectId !== '') {
			$filters['project_id'] = $projectId;
		}
		$orderBy = match ($orderBy) {
			'key', 'family' => 'key',
			'updated_at', 'created_at' => $orderBy,
			default => 'created_at',
		};
		return $this->resources->search($filters, $search, $orderBy, $order ?? ($orderBy === 'key' ? 'asc' : 'desc'), $limit, $offset);
	}

	/**
	 * Check new face files (base64 or raw bytes) and existing references, and canonicalize the payload.
	 *
	 * @param array $payload font payload from the request; faces may carry "data" (base64) + "filename",
	 *        or "raw" (bytes, from multipart) + "filename", or "file" (sha256 of a file already uploaded to the project)
	 * @param array|null $previous stored payload (for update: keeps file facts of unchanged faces)
	 * @return array{payload:array, files:array<string, string>} files: sha256 => bytes to write
	 * @throws TrlException trl_validation_failed | trl_font_invalid | trl_font_too_large
	 */
	public function prepare(string $projectId, array $payload, ?array $previous, string $base = ''): array
	{
		$errors = [];
		$out = [];
		$family = $payload['family'] ?? null;
		if (!is_string($family) || !FontFaces::validFamily($family)) {
			$errors[] = Errors::item('trl_validation_failed', 'family: a font family name, 1–100 characters, no quotes, backslashes or control characters, not a generic family (serif, sans-serif…).', $base . '/family', null, 'bad_family');
		} else {
			$out['family'] = $family;
		}
		$fallback = $payload['fallback'] ?? $this->defaults->get('style.fallback_fonts');
		if (!is_array($fallback) || !array_is_list($fallback) || count($fallback) > 10) {
			$errors[] = Errors::item('trl_validation_failed', 'fallback: a list of up to 10 family names or generic families.', $base . '/fallback', null, 'bad_fallback');
		} else {
			foreach ($fallback as $k => $f) {
				if (!is_string($f) || (!in_array(strtolower($f), FontFaces::GENERIC, true) && !FontFaces::validFamily($f))) {
					$errors[] = Errors::item('trl_validation_failed', 'fallback: not a family name.', $base . "/fallback/{$k}", null, 'bad_fallback', FontFaces::GENERIC);
				}
			}
			$out['fallback'] = array_values($fallback);
		}
		$display = $payload['display'] ?? $this->defaults->get('style.font_display');
		if (!in_array($display, FontFaces::DISPLAY, true)) {
			$errors[] = Errors::item('trl_validation_failed', 'display: font-display value.', $base . '/display', null, 'bad_display', FontFaces::DISPLAY);
		} else {
			$out['display'] = $display;
		}
		$metrics = $payload['fallback_metrics'] ?? null;
		if ($metrics !== null) {
			$m = $this->metrics($metrics, $base . '/fallback_metrics', $errors);
			if ($m !== null) {
				$out['fallback_metrics'] = $m;
			}
		}
		if (isset($payload['description'])) {
			if (!is_string($payload['description']) || mb_strlen($payload['description']) > 500) {
				$errors[] = Errors::item('trl_validation_failed', 'description: up to 500 characters.', $base . '/description', null, 'too_long');
			} else {
				$out['description'] = $payload['description'];
			}
		}
		$unknown = array_diff(array_keys($payload), ['family', 'fallback', 'display', 'fallback_metrics', 'faces', 'description']);
		foreach ($unknown as $k) {
			$errors[] = Errors::item('trl_validation_failed', 'Unknown field.', $base . '/' . $k, null, 'unknown_field', ['family', 'fallback', 'display', 'fallback_metrics', 'faces', 'description']);
		}

		$faces = $payload['faces'] ?? null;
		$files = [];
		if (!is_array($faces) || !array_is_list($faces) || $faces === [] || count($faces) > 50) {
			$errors[] = Errors::item('trl_validation_failed', 'faces: 1–50 font faces (each a WOFF/WOFF2 file with weight and style).', $base . '/faces', null, 'bad_faces');
			$faces = [];
		}
		$known = [];
		foreach ((array) ($previous['faces'] ?? []) as $pf) {
			if (is_array($pf) && isset($pf['file'])) {
				$known[(string) $pf['file']] = $pf;
			}
		}
		$ids = [];
		$max = (int) $this->defaults->get('style.font_max_bytes');
		foreach ($faces as $k => $face) {
			$p = $base . "/faces/{$k}";
			if (!is_array($face)) {
				$errors[] = Errors::item('trl_validation_failed', 'A face is an object.', $p, null, 'bad_face');
				continue;
			}
			$f = [];
			$bytes = null;
			if (isset($face['data']) || isset($face['raw'])) {
				if (isset($face['raw'])) {
					$bytes = (string) $face['raw'];
				} else {
					$bytes = is_string($face['data']) ? base64_decode((string) preg_replace('/\s+/', '', $face['data']), true) : false;
					if ($bytes === false) {
						$errors[] = Errors::item('trl_validation_failed', 'data: the font file in base64.', $p . '/data', null, 'bad_base64');
						continue;
					}
				}
				$info = FontFile::inspect($bytes, $max);
				if (!$info['ok']) {
					$code = $info['reason'] === 'too_large' ? 'trl_font_too_large' : 'trl_font_invalid';
					$errors[] = Errors::item($code, $info['message'], $p . (isset($face['raw']) ? '' : '/data'), null, $info['reason']);
					continue;
				}
				$f['file'] = $info['sha256'];
				$f['format'] = $info['format'];
				$f['bytes'] = $info['bytes'];
				$f['variable'] = $info['variable'];
				$f['axes'] = $info['axes'];
				$name = isset($face['filename']) && is_string($face['filename']) ? mb_substr(basename(str_replace('\\', '/', $face['filename'])), 0, 190) : '';
				if ($name !== '') {
					$f['original_name'] = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
				}
				$files[$info['sha256']] = $bytes;
			} elseif (isset($face['file']) && is_string($face['file']) && preg_match('/^[0-9a-f]{64}$/D', $face['file'])) {
				$prev = $known[$face['file']] ?? null;
				$format = $prev['format'] ?? (($face['format'] ?? '') === 'woff' ? 'woff' : 'woff2');
				if (!$this->faces->exists($projectId, ['file' => $face['file'], 'format' => $format])) {
					$errors[] = Errors::item('trl_font_file_missing', 'No uploaded font file with this sha256 in the project: send the file itself in "data".', $p . '/file', null, 'file_missing');
					continue;
				}
				$f['file'] = $face['file'];
				$f['format'] = $format;
				foreach (['bytes', 'variable', 'axes', 'original_name'] as $fact) {
					if (isset($prev[$fact])) {
						$f[$fact] = $prev[$fact];
					}
				}
				if (!isset($f['bytes'])) {
					$size = @filesize($this->store->path(FontFaces::folder($projectId), FontFaces::fileName($face['file'], $format)));
					$f['bytes'] = is_int($size) ? $size : 0;
				}
			} else {
				$errors[] = Errors::item('trl_validation_failed', 'A face needs "data" (base64 of a WOFF/WOFF2 file) or "file" (sha256 of a file already uploaded to the project).', $p, null, 'no_file');
				continue;
			}
			foreach (['weight', 'style', 'stretch'] as $d) {
				if (!isset($face[$d])) {
					continue;
				}
				$v = FontFaces::descriptor($d, $face[$d]);
				if ($v === null) {
					$hint = ['weight' => '400, "100 900" (variable), normal, bold', 'style' => 'normal, italic, oblique, "oblique 0deg 12deg"', 'stretch' => 'normal, condensed…, "75% 125%"'][$d];
					$errors[] = Errors::item('trl_validation_failed', "{$d}: {$hint}.", "{$p}/{$d}", null, 'bad_descriptor');
					continue;
				}
				$f[$d] = $v;
			}
			if (!isset($f['weight'])) {
				$axis = null;
				foreach ((array) ($f['axes'] ?? []) as $a) {
					if (($a['tag'] ?? '') === 'wght') {
						$axis = $a;
					}
				}
				$f['weight'] = $axis !== null ? self::num($axis['min']) . ' ' . self::num($axis['max']) : '400';
			}
			$f['style'] ??= 'normal';
			if (isset($face['unicode_range']) && $face['unicode_range'] !== null && $face['unicode_range'] !== '') {
				$ur = is_string($face['unicode_range']) ? FontFaces::unicodeRange($face['unicode_range']) : null;
				if ($ur === null) {
					$errors[] = Errors::item('trl_validation_failed', 'unicode_range: "U+0000-00FF, U+0400-04FF".', "{$p}/unicode_range", null, 'bad_unicode_range');
				} else {
					$f['unicode_range'] = $ur;
				}
			}
			if (isset($face['display']) && $face['display'] !== null) {
				if (!in_array($face['display'], FontFaces::DISPLAY, true)) {
					$errors[] = Errors::item('trl_validation_failed', 'display: font-display value.', "{$p}/display", null, 'bad_display', FontFaces::DISPLAY);
				} else {
					$f['display'] = $face['display'];
				}
			}
			$f['preload'] = (bool) ($face['preload'] ?? false);
			$id = $face['id'] ?? null;
			if ($id !== null && (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $id))) {
				$errors[] = Errors::item('trl_validation_failed', 'id: lower-case letters, digits, "-", "_" (up to 64).', "{$p}/id", null, 'bad_id');
				continue;
			}
			if ($id === null) {
				$id = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($f['weight'] . '-' . $f['style'])), '-') ?: 'face';
				$base2 = $id;
				$n = 2;
				while (isset($ids[$id])) {
					$id = $base2 . '-' . $n++;
				}
			} elseif (isset($ids[$id])) {
				$errors[] = Errors::item('trl_validation_failed', "Duplicate face id \"{$id}\".", "{$p}/id", null, 'duplicate_id');
				continue;
			}
			$ids[$id] = true;
			$extra = array_diff(array_keys($face), ['id', 'data', 'raw', 'filename', 'file', 'format', 'weight', 'style', 'stretch', 'unicode_range', 'display', 'preload', 'bytes', 'variable', 'axes', 'original_name']);
			foreach ($extra as $x) {
				$errors[] = Errors::item('trl_validation_failed', 'Unknown face field.', "{$p}/{$x}", null, 'unknown_field');
			}
			$out['faces'][] = ['id' => $id] + $f;
		}
		if ($errors !== []) {
			$status = null;
			foreach ($errors as $e) {
				if ($e['code'] === 'trl_font_too_large') {
					$status = 413;
				}
			}
			throw new TrlException('trl_validation_failed', 'The font is not valid.', $errors, $status);
		}
		return ['payload' => $out, 'files' => $files];
	}

	/**
	 * @param array<string, string> $files sha256 => bytes
	 * @throws TrlException
	 */
	public function create(string $projectId, array $payload, ?string $key, ?string $externalId, ?string $note, array $files, bool $dryRun): array
	{
		$key ??= self::keyFor((string) $payload['family']);
		if (!preg_match('/^[a-z][a-z0-9-]{0,62}$/D', $key)) {
			throw TrlException::of('trl_validation_failed', 'key: lower-case letters, digits and "-", starting with a letter (it becomes the CSS variable --trl-font-<key>).', '/key', null, 'bad_key');
		}
		if ($this->resources->find($projectId, self::TYPE, $key) !== null) {
			throw TrlException::of('trl_conflict', "A font with key \"{$key}\" already exists in the project.", '/key', null, 'duplicate');
		}
		if (!$dryRun) {
			$this->writeFiles($projectId, $payload, $files);
		}
		$input = ['project_id' => $projectId, 'type' => self::TYPE, 'payload' => $payload, 'key' => $key];
		if ($externalId !== null) {
			$input['external_id'] = $externalId;
		}
		return $this->resources->create($input, $dryRun, $note);
	}

	/** FontStoreInterface: public URL of the file of a face of a project. */
	public function fileUrl(string $projectId, array $face): string
	{
		return $this->faces()->url($projectId, $face);
	}

	/** @throws TrlException */
	public function update(array $row, array $payload, int $expectedRevision, ?string $note, array $files, bool $dryRun, ?string $externalId = null, bool $setExternal = false): array
	{
		if (!$dryRun) {
			$this->writeFiles((string) $row['project_id'], $payload, $files);
		}
		$input = ['payload' => $payload];
		if ($setExternal) {
			$input['external_id'] = $externalId ?? '';
		}
		return $this->resources->replace((string) $row['id'], $input, $expectedRevision, $dryRun, $note);
	}

	/**
	 * Delete through the resource store (refused while a working copy or the current published version
	 * uses the font). Files are cleaned up by onDeleted() (action trl_resource_deleted) after commit.
	 *
	 * @return array{id:string, title:string, deleted:bool, warnings:list<array>}
	 */
	public function delete(array $row, int $expectedRevision, bool $dryRun): array
	{
		return $this->resources->delete((string) $row['id'], $expectedRevision, $dryRun);
	}

	/** @return array{resource_id:string, revision:int, working:list<array>, versions:list<array>, resources:list<array>} */
	public function dependents(string $id): array
	{
		return $this->resources->dependents($id);
	}

	/**
	 * A font resource was deleted (inside the transaction): remove its files after commit unless another
	 * font of the project or a stored version snapshot refers to them.
	 *
	 * @return list<string> names that will be removed
	 */
	public function onDeleted(array $record): array
	{
		if (($record['type'] ?? '') !== self::TYPE) {
			return [];
		}
		$projectId = (string) $record['project_id'];
		$used = [];
		foreach ($this->resources->listByProject($projectId, self::TYPE) as $font) {
			if ($font['id'] === $record['id']) {
				continue;
			}
			foreach ((array) ($font['payload']['faces'] ?? []) as $f) {
				if (isset($f['file'])) {
					$used[(string) $f['file']] = true;
				}
			}
		}
		$remove = [];
		foreach ((array) ($record['payload']['faces'] ?? []) as $face) {
			$sha = (string) ($face['file'] ?? '');
			if ($sha === '' || isset($used[$sha]) || ($this->versionScan)($sha)) {
				continue;
			}
			$remove[] = FontFaces::fileName($sha, (string) ($face['format'] ?? 'woff2'));
		}
		if ($remove !== []) {
			Tx::afterCommit(function () use ($projectId, $remove): void {
				foreach ($remove as $name) {
					$this->store->delete(FontFaces::folder($projectId), $name);
				}
			});
		}
		return $remove;
	}

	/** Is a font file referenced by any stored landing version (snapshots copy font payloads)? */
	private static function versionsReferring(string $sha256): bool
	{
		global $wpdb;
		$t = $wpdb->prefix . 'trl_versions';
		return $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$t}` WHERE snapshot LIKE %s LIMIT 1", '%' . $wpdb->esc_like($sha256) . '%')) !== null;
	}

	/** API representation. */
	public function present(array $row): array
	{
		$payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
		$projectId = (string) $row['project_id'];
		$key = (string) ($row['key'] ?? '');
		$faces = [];
		foreach ((array) ($payload['faces'] ?? []) as $f) {
			if (is_array($f) && isset($f['file'])) {
				$faces[] = $f + ['url' => $this->faces->url($projectId, $f), 'file_exists' => $this->faces->exists($projectId, $f)];
			}
		}
		$compiled = $this->faces->compile($key, $projectId, $payload, [], ['display' => $this->defaults->get('style.font_display'), 'fallback' => $this->defaults->get('style.fallback_fonts')]);
		return [
			'id' => (string) $row['id'],
			'title' => ($payload['family'] ?? 'Font') . ' · ' . $row['id'],
			'type' => self::TYPE,
			'project_id' => $projectId,
			'key' => $key,
			'external_id' => $row['external_id'] ?? null,
			'status' => $row['status'] ?? 'active',
			'revision' => (int) $row['revision'],
			'family' => $payload['family'] ?? null,
			'css_variable' => FontFaces::variableName($key),
			'usage' => 'Add the font to uses.resources of the landing, then use font-family: var(' . FontFaces::variableName($key) . ') (family with fallbacks).',
			'payload' => $payload,
			'faces' => $faces,
			'css' => $compiled['css'] . ':root{' . $compiled['var'] . ':' . $compiled['value'] . '}',
			'created_at' => $row['created_at'] ?? null,
			'updated_at' => $row['updated_at'] ?? null,
		];
	}

	/** Font key from a family name: "Open Sans" → "open-sans"; non-Latin names → "font-<hash>". */
	public static function keyFor(string $family): string
	{
		$k = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($family)), '-');
		if ($k === '' || !preg_match('/^[a-z]/', $k)) {
			$k = 'font-' . substr(hash('sha256', $family), 0, 8) . ($k !== '' ? '-' . $k : '');
		}
		return substr($k, 0, 63);
	}

	/** @param array<string, string> $files */
	private function writeFiles(string $projectId, array $payload, array $files): void
	{
		foreach ((array) ($payload['faces'] ?? []) as $face) {
			$sha = (string) ($face['file'] ?? '');
			if (isset($files[$sha])) {
				$this->store->put(FontFaces::folder($projectId), FontFaces::fileName($sha, (string) $face['format']), $files[$sha]);
			}
		}
	}

	private function metrics(mixed $m, string $path, array &$errors): ?array
	{
		if (!is_array($m)) {
			$errors[] = Errors::item('trl_validation_failed', 'fallback_metrics: {local, size_adjust, ascent_override, descent_override, line_gap_override} or null.', $path, null, 'bad_metrics');
			return null;
		}
		$out = [];
		$local = $m['local'] ?? null;
		$locals = is_string($local) ? [$local] : $local;
		if (!is_array($locals) || $locals === [] || count($locals) > 5) {
			$errors[] = Errors::item('trl_validation_failed', 'fallback_metrics.local: a locally installed font (or up to 5), e.g. "Arial".', $path . '/local', null, 'bad_local');
		} else {
			foreach ($locals as $k => $l) {
				if (!is_string($l) || !FontFaces::validFamily($l)) {
					$errors[] = Errors::item('trl_validation_failed', 'Not a font name.', $path . '/local' . (is_string($local) ? '' : "/{$k}"), null, 'bad_local');
				}
			}
			$out['local'] = $locals;
		}
		foreach (['size_adjust', 'ascent_override', 'descent_override', 'line_gap_override'] as $k) {
			if (!isset($m[$k])) {
				continue;
			}
			if (!is_string($m[$k]) || !preg_match('/^\d{1,4}(\.\d{1,4})?%$/D', $m[$k])) {
				$errors[] = Errors::item('trl_validation_failed', "{$k}: a percentage, e.g. \"105%\".", $path . '/' . $k, null, 'bad_percentage');
				continue;
			}
			$out[$k] = $m[$k];
		}
		foreach (array_diff(array_keys($m), ['local', 'size_adjust', 'ascent_override', 'descent_override', 'line_gap_override']) as $k) {
			$errors[] = Errors::item('trl_validation_failed', 'Unknown field.', $path . '/' . $k, null, 'unknown_field');
		}
		return $out;
	}

	private static function num(mixed $v): string
	{
		$f = (float) $v;
		return $f == (int) $f ? (string) (int) $f : rtrim(rtrim(number_format($f, 3, '.', ''), '0'), '.');
	}
}
