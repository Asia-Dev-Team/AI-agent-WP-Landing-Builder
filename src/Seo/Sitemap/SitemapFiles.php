<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Sitemap;

/**
 * Physical files of the landings sitemap in the site root (nginx serves .xml as static files):
 * landings-sitemap.xml — a <urlset>, or a <sitemapindex> of landings-sitemap-1.xml … when one file
 * would exceed the limits (50 000 URLs or 50 MB). Every part is streamed into a temporary file and renamed into
 * place under an exclusive flock(): readers never see half a file, two writers never mix, memory stays small.
 * A rebuild that finds the lock taken marks the sitemap dirty and returns: the holder builds once more at its end.
 * Stale parts are removed. robots.txt and other sitemaps are never touched. Temporary portions of a long rebuild
 * live in chunks/<job id> next to the lock file.
 */
final class SitemapFiles
{
	public const NAME = 'landings-sitemap';

	private const NS = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';

	private const HEAD_BYTES = 512;

	/** @var resource|null the lock this process holds */
	private $lock = null;

	/**
	 * @param string $root site root folder (ABSPATH)
	 * @param string $work folder for the lock file, the dirty flag and temporary portions (uploads/trl/sitemap)
	 * @param string $baseUrl public URL of the site root, with a trailing slash
	 */
	public function __construct(private readonly string $root, private readonly string $work, private readonly string $baseUrl)
	{
	}

	public static function fromWordPress(): self
	{
		$up = function_exists('wp_upload_dir') ? wp_upload_dir(null, false) : [];
		$base = is_array($up) && !empty($up['basedir']) ? rtrim((string) $up['basedir'], '/') : rtrim(ABSPATH, '/') . '/wp-content/uploads';
		return new self(rtrim(ABSPATH, '/'), $base . '/trl/sitemap', rtrim((string) home_url('/'), '/') . '/');
	}

	public function url(?int $part = null): string
	{
		return $this->baseUrl . self::fileName($part);
	}

	public static function fileName(?int $part = null): string
	{
		return self::NAME . ($part !== null ? '-' . $part : '') . '.xml';
	}

	/** One <url> element (one line). @param list<string> $images @param list<array{hreflang: string, url: string}> $alternates */
	public static function urlXml(string $loc, ?string $lastmod, array $alternates, array $images): string
	{
		$x = '<url><loc>' . self::esc($loc) . '</loc>';
		if ($lastmod !== null) {
			$x .= '<lastmod>' . self::esc($lastmod) . '</lastmod>';
		}
		foreach ($alternates as $a) {
			$x .= '<xhtml:link rel="alternate" hreflang="' . self::esc($a['hreflang']) . '" href="' . self::esc($a['url']) . '"/>';
		}
		foreach (array_slice($images, 0, 1000) as $img) {
			$x .= '<image:image><image:loc>' . self::esc($img) . '</image:loc></image:image>';
		}
		return $x . '</url>';
	}

	/**
	 * Rebuild from what $produce yields, unless another process is writing: then the sitemap is marked dirty and
	 * null is returned — the writer builds again at its end, so the latest publication is never lost.
	 *
	 * @param callable(): iterable<string> $produce
	 * @return array{urls: int, parts: int, files: list<string>, url: string}|null
	 */
	public function rebuild(callable $produce, int $maxUrls, int $maxBytes): ?array
	{
		$this->ensureWork();
		$dirty = $this->work . '/.dirty';
		if (!$this->acquire(false)) {
			@touch($dirty);
			return null;
		}
		try {
			$result = null;
			for ($round = 0; $round < 5; $round++) {
				@unlink($dirty);
				$result = $this->writeLocked($produce(), $maxUrls, $maxBytes);
				clearstatcache(true, $dirty);
				if (!is_file($dirty)) {
					break;
				}
			}
			return $result;
		} finally {
			$this->release();
		}
	}

	/**
	 * Write the sitemap from <url> elements, waiting for the lock (the last portion of a long rebuild).
	 *
	 * @param iterable<string> $urls
	 * @return array{urls: int, parts: int, files: list<string>, url: string}
	 * @throws \RuntimeException the root is not writable or the lock cannot be taken
	 */
	public function write(iterable $urls, int $maxUrls, int $maxBytes): array
	{
		$this->ensureWork();
		if (!$this->acquire(true)) {
			throw new \RuntimeException('Cannot lock the sitemap');
		}
		try {
			return $this->writeLocked($urls, $maxUrls, $maxBytes);
		} finally {
			$this->release();
		}
	}

	/** Remove every landings-sitemap*.xml and the temporary files (plugin deactivation). @return list<string> removed file names */
	public function delete(): array
	{
		$this->ensureWork();
		$locked = $this->acquire(true);
		try {
			$removed = [];
			foreach ([$this->root . '/' . self::fileName(), ...array_values($this->partFiles())] as $file) {
				if (is_file($file) && @unlink($file)) {
					$removed[] = basename($file);
				}
			}
			foreach (glob($this->root . '/.' . self::NAME . '*.tmp') ?: [] as $tmp) {
				@unlink($tmp);
			}
			foreach (glob($this->work . '/chunks/*', GLOB_ONLYDIR) ?: [] as $dir) {
				self::removeDir($dir);
			}
			@unlink($this->work . '/.dirty');
			return $removed;
		} finally {
			if ($locked) {
				$this->release();
			}
		}
	}

	/** State of the files: address, existence, writability, URLs, parts, modification time. */
	public function state(): array
	{
		$main = $this->root . '/' . self::fileName();
		$files = [];
		$urls = 0;
		$exists = is_file($main);
		$index = $exists && $this->isIndex($main);
		if ($exists) {
			$list = $index ? $this->partFiles() : [0 => $main];
			foreach ($list as $n => $file) {
				$c = self::countUrls($file);
				$urls += $c;
				$files[] = ['name' => basename($file), 'url' => $this->url($n === 0 ? null : $n), 'urls' => $c, 'bytes' => (int) @filesize($file), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) @filemtime($file))];
			}
			if ($index) {
				array_unshift($files, ['name' => basename($main), 'url' => $this->url(), 'urls' => 0, 'bytes' => (int) @filesize($main), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) @filemtime($main))]);
			}
		}
		return [
			'url' => $this->url(),
			'exists' => $exists,
			'index' => $index,
			'writable' => is_dir($this->root) && is_writable($this->root),
			'urls' => $urls,
			'parts' => $index ? count($files) - 1 : ($exists ? 1 : 0),
			'updated_at' => $exists ? gmdate('Y-m-d\TH:i:s\Z', (int) @filemtime($main)) : null,
			'files' => $files,
		];
	}

	/** Is the URL a <loc> of the current sitemap? (files are read line by line) */
	public function contains(string $url): bool
	{
		$main = $this->root . '/' . self::fileName();
		if (!is_file($main)) {
			return false;
		}
		$needle = '<url><loc>' . self::esc($url) . '</loc>';
		foreach ($this->isIndex($main) ? $this->partFiles() : [0 => $main] as $file) {
			$h = @fopen($file, 'rb');
			if ($h === false) {
				continue;
			}
			try {
				while (($line = fgets($h)) !== false) {
					if (str_starts_with($line, $needle)) {
						return true;
					}
				}
			} finally {
				fclose($h);
			}
		}
		return false;
	}

	// ------------------------------------------------------------ portions of a long rebuild

	/** Store the <url> elements of one portion (a repeat of the portion overwrites it). @param list<string> $urls */
	public function writeChunk(string $jobId, int $offset, array $urls): void
	{
		$dir = $this->chunkDir($jobId);
		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			throw new \RuntimeException("Cannot create {$dir}");
		}
		$file = $dir . '/' . sprintf('%010d', $offset) . '.part';
		$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
		$data = $urls === [] ? '' : implode("\n", $urls) . "\n";
		if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $file)) {
			@unlink($tmp);
			throw new \RuntimeException("Cannot write {$file}");
		}
	}

	/** Number of stored portions of a job. */
	public function chunkCount(string $jobId): int
	{
		return count(glob($this->chunkDir($jobId) . '/*.part') ?: []);
	}

	/** Write the sitemap from the stored portions of a job and remove them. */
	public function assemble(string $jobId, int $maxUrls, int $maxBytes): array
	{
		$chunks = glob($this->chunkDir($jobId) . '/*.part') ?: [];
		sort($chunks);
		$lines = (static function () use ($chunks): \Generator {
			foreach ($chunks as $c) {
				$h = @fopen($c, 'rb');
				if ($h === false) {
					throw new \RuntimeException("Cannot read {$c}");
				}
				try {
					while (($line = fgets($h)) !== false) {
						$line = rtrim($line, "\n");
						if ($line !== '') {
							yield $line;
						}
					}
				} finally {
					fclose($h);
				}
			}
		})();
		try {
			return $this->write($lines, $maxUrls, $maxBytes);
		} finally {
			$this->dropChunks($jobId);
		}
	}

	public function dropChunks(string $jobId): void
	{
		self::removeDir($this->chunkDir($jobId));
	}

	// ------------------------------------------------------------ internals

	/** @param iterable<string> $urls */
	private function writeLocked(iterable $urls, int $maxUrls, int $maxBytes): array
	{
		$head = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset ' . self::NS . ">\n";
		$tail = "</urlset>\n";
		$budget = max(1024, $maxBytes - strlen($head) - strlen($tail));
		$maxUrls = max(1, $maxUrls);
		$parts = [];   // list of [tmp path, url count, bytes, max lastmod]
		$current = null;
		$seen = [];
		$total = 0;
		try {
			foreach ($urls as $u) {
				$loc = preg_match('#^<url><loc>([^<]*)</loc>#', $u, $m) === 1 ? $m[1] : $u;
				if (isset($seen[$loc])) {
					continue;   // a landing seen twice while the portions were read
				}
				$seen[$loc] = true;
				$line = $u . "\n";
				if ($current === null || ($current[1] > 0 && ($current[1] >= $maxUrls || $current[2] + strlen($line) > $budget))) {
					if ($current !== null) {
						$parts[] = $this->closePart($current, $tail);
					}
					$current = $this->openPart($head);
				}
				fwrite($current[4], $line);
				$current[1]++;
				$current[2] += strlen($line);
				if (preg_match('#<lastmod>([^<]+)</lastmod>#', $u, $lm) === 1 && ($current[3] === null || strtotime($lm[1]) > strtotime($current[3]))) {
					$current[3] = $lm[1];
				}
				$total++;
			}
			$parts[] = $this->closePart($current ?? $this->openPart($head), $tail);

			$written = [];
			if (count($parts) === 1) {
				$this->place($parts[0][0], self::fileName());
				$written[] = self::fileName();
			} else {
				$index = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
				foreach ($parts as $i => [$tmp, , , $lastmod]) {
					$this->place($tmp, self::fileName($i + 1));
					$written[] = self::fileName($i + 1);
					$index .= '<sitemap><loc>' . self::esc($this->url($i + 1)) . '</loc>' . ($lastmod !== null ? '<lastmod>' . self::esc($lastmod) . '</lastmod>' : '') . "</sitemap>\n";
				}
				$this->put(self::fileName(), $index . "</sitemapindex>\n");
				$written[] = self::fileName();
			}
			foreach ($this->partFiles() as $file) {
				if (!in_array(basename($file), $written, true)) {
					@unlink($file);
				}
			}
			return ['urls' => $total, 'parts' => count($parts), 'files' => $written, 'url' => $this->url()];
		} finally {
			foreach ($parts as $p) {
				if (is_file($p[0])) {
					@unlink($p[0]);
				}
			}
			if ($current !== null && is_resource($current[4])) {
				fclose($current[4]);
				@unlink($current[0]);
			}
		}
	}

	/** @return array{0: string, 1: int, 2: int, 3: ?string, 4: resource} */
	private function openPart(string $head): array
	{
		$tmp = $this->root . '/.' . self::NAME . '.' . bin2hex(random_bytes(4)) . '.tmp';
		$h = @fopen($tmp, 'wb');
		if ($h === false || fwrite($h, $head) !== strlen($head)) {
			throw new \RuntimeException("Cannot write {$tmp}");
		}
		return [$tmp, 0, 0, null, $h];
	}

	/** @return array{0: string, 1: int, 2: int, 3: ?string} */
	private function closePart(array $part, string $tail): array
	{
		$ok = fwrite($part[4], $tail) === strlen($tail);
		$ok = fclose($part[4]) && $ok;
		if (!$ok) {
			throw new \RuntimeException("Cannot write {$part[0]}");
		}
		return [$part[0], $part[1], $part[2], $part[3]];
	}

	private function place(string $tmp, string $name): void
	{
		$target = $this->root . '/' . $name;
		if (!@chmod($tmp, 0644) || !@rename($tmp, $target)) {
			throw new \RuntimeException("Cannot write {$target}");
		}
	}

	private function put(string $name, string $content): void
	{
		$tmp = $this->root . '/.' . self::NAME . '.' . bin2hex(random_bytes(4)) . '.tmp';
		if (@file_put_contents($tmp, $content) !== strlen($content)) {
			@unlink($tmp);
			throw new \RuntimeException("Cannot write {$this->root}/{$name}");
		}
		$this->place($tmp, $name);
	}

	private function isIndex(string $file): bool
	{
		$h = @fopen($file, 'rb');
		if ($h === false) {
			return false;
		}
		$head = (string) fread($h, self::HEAD_BYTES);
		fclose($h);
		return str_contains($head, '<sitemapindex');
	}

	private static function countUrls(string $file): int
	{
		$h = @fopen($file, 'rb');
		if ($h === false) {
			return 0;
		}
		$n = 0;
		while (($line = fgets($h)) !== false) {
			if (str_starts_with($line, '<url>')) {
				$n++;
			}
		}
		fclose($h);
		return $n;
	}

	private function chunkDir(string $jobId): string
	{
		$safe = (string) preg_replace('/[^a-z0-9_]/', '', strtolower($jobId));
		if ($safe === '') {
			throw new \InvalidArgumentException('Bad job id for sitemap portions');
		}
		return $this->work . '/chunks/' . $safe;
	}

	private static function removeDir(string $dir): void
	{
		foreach (glob($dir . '/*') ?: [] as $f) {
			@unlink($f);
		}
		@rmdir($dir);
	}

	/** @return array<int, string> part number => path, in order */
	private function partFiles(): array
	{
		$out = [];
		foreach (scandir($this->root) ?: [] as $name) {
			if (preg_match('/^' . self::NAME . '-([1-9]\d*)\.xml$/D', $name, $m) === 1) {
				$out[(int) $m[1]] = $this->root . '/' . $name;
			}
		}
		ksort($out);
		return $out;
	}

	private function ensureWork(): void
	{
		if (!is_dir($this->work) && !@mkdir($this->work, 0755, true) && !is_dir($this->work)) {
			throw new \RuntimeException("Cannot create {$this->work}");
		}
	}

	private function acquire(bool $wait): bool
	{
		$lock = @fopen($this->work . '/.lock', 'c');
		if ($lock === false) {
			return false;
		}
		if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
			fclose($lock);
			return false;
		}
		$this->lock = $lock;
		return true;
	}

	private function release(): void
	{
		if ($this->lock !== null) {
			flock($this->lock, LOCK_UN);
			fclose($this->lock);
			$this->lock = null;
		}
	}

	/** XML text: no characters XML 1.0 forbids, entities escaped. */
	private static function esc(string $s): string
	{
		$s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
		return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
