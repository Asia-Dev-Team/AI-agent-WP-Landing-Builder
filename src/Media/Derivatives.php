<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Media\Engine\EngineInterface;

/**
 * Derivative images (sizes, crop, focal point, quality, optimized derivatives; WebP/AVIF where
 * the server supports them). Originals are never changed and no global WordPress image sizes are added.
 *
 * Files: uploads/trl/derivatives/<attachment>/<key>.<ext>, key — hash of the parameters and of the
 * source file fingerprint (path, size, mtime): the same request always maps to the same file, a changed
 * source gets new names (a site's service worker may cache static images without a query forever).
 * Written to a temporary file and renamed, under a lock file of the attachment folder.
 *
 * Generation is expensive (AVIF ~1–2 s per large image), so by default it never runs for site visitors:
 * agent requests (REST, WP-CLI, cron) generate within a time budget per request
 * (media.render_generate_seconds); the rest is queued (status "pending" in the index of trl_media_meta)
 * and made by the long operation "media.derivatives" (POST /jobs/{id}/run; cron on production). Until a
 * derivative exists, pages use what is there (other derivatives, WordPress sizes, the original).
 */
final class Derivatives
{
	public const DIR = 'trl/derivatives';

	/** Version of the key format: raise it to regenerate everything. */
	private const KEY_VERSION = 1;

	public const EXT = ['image/avif' => 'avif', 'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

	/** @var array<int, array|false> source info per attachment */
	private array $sources = [];

	private ?float $requestDeadline = null;

	/** @var array<int, array<string, array>> queued in this request, flushed after commit */
	private array $queue = [];

	private bool $flushScheduled = false;

	/** @var array<int, true> attachments whose derivatives were made in this request */
	private array $made = [];

	/**
	 * @param list<EngineInterface> $engines in order of preference
	 * @param \Closure(): array{render_generate_seconds: float|int, public_generate_seconds: float|int} $settings
	 * @param \Closure(): void $ensureJob makes sure a "media.derivatives" job exists
	 */
	public function __construct(
		private readonly LibraryInterface $library,
		private readonly MetaStore $store,
		private readonly array $engines,
		private readonly \Closure $settings,
		private readonly \Closure $ensureJob,
	) {
	}

	/** @return list<string> output MIME types some engine can write */
	public function supportedFormats(): array
	{
		return array_values(array_filter(array_keys(self::EXT), fn (string $m): bool => $this->engineFor($m) !== null));
	}

	public function supports(string $mime): bool
	{
		return $this->engineFor($mime) !== null;
	}

	/** @return array<string, string> MIME type => engine name */
	public function engines(): array
	{
		$out = [];
		foreach (array_keys(self::EXT) as $mime) {
			$e = $this->engineFor($mime);
			$out[$mime] = $e?->name() ?? 'none';
		}
		return $out;
	}

	/**
	 * The local source of an attachment for derivatives: the attached file (the "-scaled" one when
	 * WordPress made it) — or false when it is not a raster image or not on this server's disk.
	 *
	 * @return array{path: string, fp: string, width: int, height: int, mime: string}|false
	 */
	public function source(array $att): array|false
	{
		$id = (int) $att['id'];
		if (isset($this->sources[$id])) {
			return $this->sources[$id];
		}
		$mime = (string) $att['mime'];
		$path = (string) $att['path'];
		$w = (int) ($att['meta']['width'] ?? 0);
		$h = (int) ($att['meta']['height'] ?? 0);
		if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true) || $path === '' || $w < 1 || $h < 1 || !is_file($path)) {
			return $this->sources[$id] = false;
		}
		$size = (int) @filesize($path);
		$mtime = (int) @filemtime($path);
		return $this->sources[$id] = [
			'path' => $path,
			'fp' => substr(sha1((string) $att['file'] . '|' . $size . '|' . $mtime), 0, 12),
			'width' => $w,
			'height' => $h,
			'mime' => $mime,
		];
	}

	/** Forget cached source info (after a file replacement). */
	public function forget(int $id): void
	{
		unset($this->sources[$id]);
	}

	/**
	 * Specification of one derivative.
	 *
	 * @param array{0:int,1:int,2:int,3:int} $crop rectangle in source pixels
	 * @return array{attachment: int, key: string, fp: string, crop: array{0:int,1:int,2:int,3:int}, w: int, h: int, mime: string, q: int, file: string, path: string, url: string}
	 */
	public function spec(int $attachment, string $fp, array $crop, int $w, int $h, string $mime, int $q): array
	{
		if (!isset(self::EXT[$mime])) {
			throw new \InvalidArgumentException("Unsupported derivative format: {$mime}");
		}
		$crop = array_map('intval', array_values($crop));
		$q = $mime === 'image/png' ? 0 : max(1, min(100, $q));
		$key = substr(hash('sha256', (string) json_encode([self::KEY_VERSION, $fp, $crop, $w, $h, $mime, $q])), 0, 20);
		$file = self::DIR . '/' . $attachment . '/' . $key . '.' . self::EXT[$mime];
		$u = $this->library->uploads();
		return [
			'attachment' => $attachment,
			'key' => $key,
			'fp' => $fp,
			'crop' => $crop,
			'w' => $w,
			'h' => $h,
			'mime' => $mime,
			'q' => $q,
			'file' => $file,
			'path' => rtrim($u['basedir'], '/') . '/' . $file,
			'url' => rtrim($u['baseurl'], '/') . '/' . $file,
		];
	}

	/** Deadline of synchronous generation in this request; null — no generation here (queue only). */
	public function requestDeadline(): ?float
	{
		$s = ($this->settings)();
		$seconds = $this->library->isAgentContext() ? (float) $s['render_generate_seconds'] : (float) $s['public_generate_seconds'];
		if ($seconds <= 0) {
			return null;
		}
		return $this->requestDeadline ??= microtime(true) + $seconds;
	}

	/**
	 * Make sure derivatives exist: present ones are kept, missing ones are generated until $deadline
	 * (null — none is generated), the rest is queued for the long operation.
	 *
	 * @param list<array> $specs from spec()
	 * @return array<string, bool> key => the file exists now
	 */
	public function ensure(array $specs, ?float $deadline, bool $queueMissing = true): array
	{
		$have = [];
		$missing = [];
		foreach ($specs as $s) {
			if (isset($have[$s['key']])) {
				continue;
			}
			$have[$s['key']] = is_file($s['path']);
			if (!$have[$s['key']]) {
				$missing[$s['key']] = $s;
			}
		}
		if ($missing !== [] && $deadline !== null && microtime(true) < $deadline) {
			foreach ($this->generate(array_values($missing), $deadline) as $key => $r) {
				if ($r['ok']) {
					$have[$key] = true;
					unset($missing[$key]);
				} elseif (empty($r['skipped'])) {
					unset($missing[$key]);   // failed (recorded in the index): not queued again
				}
			}
		}
		if ($queueMissing && $missing !== []) {
			$this->queue(array_values($missing));
		}
		return $have;
	}

	/**
	 * Generate derivatives now (grouped by attachment, one decode per group).
	 *
	 * @param list<array> $specs
	 * @return array<string, array{ok: bool, w?: int, h?: int, bytes?: int, error?: string, skipped?: bool}>
	 */
	public function generate(array $specs, float $deadline): array
	{
		$results = [];
		$groups = [];
		foreach ($specs as $s) {
			$groups[(int) $s['attachment']][] = $s;
		}
		foreach ($groups as $id => $group) {
			$att = $this->library->get($id);
			$src = $att !== null ? $this->source($att) : false;
			if ($src === false) {
				foreach ($group as $s) {
					$results[$s['key']] = ['ok' => false, 'error' => 'the source file is not available on this server'];
				}
				continue;
			}
			$results += $this->generateGroup($id, $src, $group, $deadline);
		}
		return $results;
	}

	/** @param list<array> $group @return array<string, array> */
	private function generateGroup(int $id, array $src, array $group, float $deadline): array
	{
		$results = [];
		$dir = dirname($group[0]['path']);
		if (!is_dir($dir) && !self::mkdir($dir)) {
			foreach ($group as $s) {
				$results[$s['key']] = ['ok' => false, 'error' => 'cannot create the derivatives folder'];
			}
			$this->record($id, $group, $results);
			return $results;
		}
		$lock = @fopen($dir . '/.lock', 'c');
		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
			// another process is generating this attachment right now: its files will appear
			if ($lock !== false) {
				fclose($lock);
			}
			foreach ($group as $s) {
				$results[$s['key']] = ['ok' => false, 'skipped' => true];
			}
			return $results;
		}
		try {
			$byEngine = [];
			foreach ($group as $s) {
				if (is_file($s['path'])) {
					$results[$s['key']] = ['ok' => true, 'w' => $s['w'], 'h' => $s['h'], 'bytes' => (int) filesize($s['path'])];
					continue;
				}
				if ($s['fp'] !== $src['fp']) {
					$results[$s['key']] = ['ok' => false, 'error' => 'the source file has changed'];
					continue;
				}
				$engine = $this->engineFor($s['mime']);
				if ($engine === null) {
					$results[$s['key']] = ['ok' => false, 'error' => 'format not supported by the server: ' . $s['mime']];
					continue;
				}
				$byEngine[$engine->name()]['engine'] = $engine;
				$byEngine[$engine->name()]['outputs'][] = $s + ['tmp' => $dir . '/.' . $s['key'] . '.' . bin2hex(random_bytes(4)) . '.tmp.' . self::EXT[$s['mime']]];
			}
			foreach ($byEngine as $job) {
				$out = $job['engine']->render($src['path'], $job['outputs'], $deadline);
				foreach ($job['outputs'] as $o) {
					$r = $out[$o['key']] ?? ['ok' => false, 'error' => 'no result'];
					if ($r['ok']) {
						if (@rename($o['tmp'], $o['path'])) {
							self::chmodLike($o['path']);
							$this->made[$id] = true;
						} else {
							$r = ['ok' => false, 'error' => 'cannot move the derivative into place'];
						}
					}
					if (is_file($o['tmp'])) {
						@unlink($o['tmp']);
					}
					$results[$o['key']] = $r;
				}
			}
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
		$this->record($id, $group, $results);
		return $results;
	}

	/** Write results to the index after the surrounding transaction commits. */
	private function record(int $id, array $group, array $results): void
	{
		$entries = [];
		foreach ($group as $s) {
			$r = $results[$s['key']] ?? null;
			if ($r === null || !empty($r['skipped'])) {
				continue;
			}
			$entries[$s['key']] = self::entry($s, $r['ok'] ? 'ready' : 'failed')
				+ ($r['ok'] ? ['bytes' => (int) ($r['bytes'] ?? 0)] : ['error' => mb_substr((string) ($r['error'] ?? ''), 0, 300)]);
		}
		if ($entries === []) {
			return;
		}
		Tx::afterCommit(function () use ($id, $entries): void {
			try {
				$this->store->updateIndex($id, static fn (array $index): array => array_replace($index, $entries));
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] media: derivative index of ' . $id . ': ' . $e->getMessage());
			}
		});
	}

	/** Queue derivatives for the long operation (written after the surrounding transaction commits). @param list<array> $specs */
	public function queue(array $specs): void
	{
		foreach ($specs as $s) {
			$this->queue[(int) $s['attachment']][$s['key']] = $s;
		}
		if ($this->flushScheduled || $this->queue === []) {
			return;
		}
		$this->flushScheduled = true;
		Tx::afterCommit(function (): void {
			$this->flushScheduled = false;
			$queue = $this->queue;
			$this->queue = [];
			try {
				$added = false;
				foreach ($queue as $id => $specs) {
					// already known (pending, ready, failed): nothing to write — keeps visitor requests read-only
					$known = $this->store->get((int) $id)['derivatives'] ?? [];
					foreach (array_intersect_key($known, $specs) as $e) {
						$added = $added || (($e['status'] ?? '') === 'pending');
					}
					$specs = array_diff_key($specs, $known);
					if ($specs === []) {
						continue;
					}
					$this->store->updateIndex((int) $id, static function (array $index) use ($specs): array {
						foreach ($specs as $key => $s) {
							if (($index[$key]['status'] ?? '') !== 'ready') {
								$index[$key] = self::entry($s, 'pending');
							}
						}
						return $index;
					});
					$added = true;
				}
				if ($added) {
					($this->ensureJob)();
				}
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] media: derivative queue: ' . $e->getMessage());
			}
		});
	}

	/**
	 * One portion of the queue (long operation "media.derivatives"): generate pending derivatives
	 * until the deadline.
	 *
	 * @return array{done: int, failed: int, attachments: list<int>, left: int}
	 */
	public function processQueue(float $deadline): array
	{
		$done = 0;
		$failed = 0;
		$touched = [];
		foreach ($this->store->withPending(20) as $row) {
			if (microtime(true) >= $deadline) {
				break;
			}
			$id = $row['attachment_id'];
			$att = $this->library->get($id);
			$src = $att !== null ? $this->source($att) : false;
			$specs = [];
			$drop = [];
			foreach ($row['derivatives'] as $key => $e) {
				if (($e['status'] ?? '') !== 'pending') {
					continue;
				}
				if ($src === false || ($e['src'] ?? '') !== $src['fp'] || !isset(self::EXT[$e['mime'] ?? ''])) {
					$drop[] = (string) $key;   // source gone or changed: the request is stale
					continue;
				}
				$specs[] = $this->spec($id, $src['fp'], (array) $e['crop'], (int) $e['w'], (int) $e['h'], (string) $e['mime'], (int) $e['q']);
			}
			if ($drop !== []) {
				$this->store->updateIndex($id, static function (array $index) use ($drop): array {
					foreach ($drop as $k) {
						unset($index[$k]);
					}
					return $index;
				});
			}
			if ($specs === [] || $src === false) {
				continue;
			}
			foreach ($this->generateGroup($id, $src, $specs, $deadline) as $r) {
				if ($r['ok']) {
					$done++;
				} elseif (empty($r['skipped'])) {
					$failed++;
				}
			}
			$touched[] = $id;
		}
		return ['done' => $done, 'failed' => $failed, 'attachments' => $touched, 'left' => $this->store->pendingTotal()];
	}

	/**
	 * Derivatives of an attachment for the API: index entries with URL, whether the file exists and
	 * whether it was made from the current source file.
	 *
	 * @return list<array>
	 */
	public function listFor(array $att, array $index): array
	{
		$src = $this->source($att);
		$u = $this->library->uploads();
		$out = [];
		foreach ($index as $key => $e) {
			$file = (string) ($e['file'] ?? '');
			$out[] = [
				'key' => (string) $key,
				'url' => $file !== '' ? rtrim($u['baseurl'], '/') . '/' . $file : null,
				'width' => (int) ($e['w'] ?? 0),
				'height' => (int) ($e['h'] ?? 0),
				'mime' => (string) ($e['mime'] ?? ''),
				'quality' => (int) ($e['q'] ?? 0),
				'crop' => $e['crop'] ?? null,
				'bytes' => isset($e['bytes']) ? (int) $e['bytes'] : null,
				'status' => (string) ($e['status'] ?? 'ready'),
				'error' => $e['error'] ?? null,
				'exists' => $file !== '' && is_file(rtrim($u['basedir'], '/') . '/' . $file),
				'stale' => $src === false || ($e['src'] ?? '') !== $src['fp'],
				'created_at' => $e['at'] ?? null,
			];
		}
		usort($out, static fn (array $a, array $b): int => [$a['mime'], $a['width'], $a['height']] <=> [$b['mime'], $b['width'], $b['height']]);
		return $out;
	}

	/** Remove every derivative file of an attachment (its folder). @return int derivative files removed */
	public function deleteAll(int $id): int
	{
		$u = $this->library->uploads();
		$dir = rtrim($u['basedir'], '/') . '/' . self::DIR . '/' . $id;
		if (!is_dir($dir) || is_link($dir)) {
			return 0;
		}
		$n = 0;
		foreach ((array) scandir($dir) as $f) {
			$f = (string) $f;
			if ($f === '.' || $f === '..') {
				continue;
			}
			$p = $dir . '/' . $f;
			if (is_file($p) && !is_link($p) && @unlink($p) && !str_starts_with($f, '.')) {
				$n++;
			}
		}
		@rmdir($dir);
		return $n;
	}

	/** Attachments whose derivatives were generated during this request. @return list<int> */
	public function made(): array
	{
		return array_keys($this->made);
	}

	private function engineFor(string $mime): ?EngineInterface
	{
		foreach ($this->engines as $e) {
			if ($e->supports($mime)) {
				return $e;
			}
		}
		return null;
	}

	private static function entry(array $s, string $status): array
	{
		return [
			'file' => $s['file'],
			'w' => $s['w'],
			'h' => $s['h'],
			'mime' => $s['mime'],
			'q' => $s['q'],
			'crop' => $s['crop'],
			'src' => $s['fp'],
			'status' => $status,
			'at' => gmdate('Y-m-d\TH:i:s\Z'),
		];
	}

	private static function mkdir(string $dir): bool
	{
		if (function_exists('wp_mkdir_p')) {
			return wp_mkdir_p($dir);
		}
		return is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir);
	}

	/** Permissions of uploaded files: those of the folder without execute bits (as WordPress). */
	private static function chmodLike(string $file): void
	{
		$stat = @stat(dirname($file));
		if (is_array($stat)) {
			@chmod($file, $stat['mode'] & 0000666);
		}
	}
}
