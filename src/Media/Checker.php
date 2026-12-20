<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * Availability of an attachment (file availability check; presence and availability of
 * media): the file is on this server's disk and readable, its content still matches the recorded
 * SHA-256, its public URL answers (HEAD through wp_safe_remote_head with a timeout, no redirects),
 * the WordPress sizes and the module's derivatives exist.
 *
 * A file can answer by URL without being on this server's disk (for example, uploads served from another
 * server): file.exists = false, url.ok = true.
 */
final class Checker
{
	/** @param \Closure(): array $settings */
	public function __construct(
		private readonly LibraryInterface $library,
		private readonly Derivatives $derivatives,
		private readonly \Closure $settings,
	) {
	}

	public function check(array $att, ?array $metaRow, bool $http = true): array
	{
		$s = ($this->settings)();
		$path = (string) $att['path'];
		$exists = $path !== '' && is_file($path);
		$readable = $exists && is_readable($path);
		$bytes = $exists ? (int) @filesize($path) : null;
		$shaMatch = null;
		if ($readable && ($metaRow['sha256'] ?? '') !== '' && $bytes !== null && $bytes <= 64 * 1024 * 1024) {
			$shaMatch = hash_file('sha256', $path) === $metaRow['sha256'];
		}

		$url = ['url' => (string) $att['url'], 'checked' => false, 'ok' => null, 'status' => null, 'content_type' => null, 'elapsed_ms' => null, 'error' => null];
		if ($http && $att['url'] !== '') {
			$r = $this->library->head(ImageRenderer::url((string) $att['url']), (int) $s['check_timeout']);
			$url = ['url' => (string) $att['url'], 'checked' => true, 'ok' => $r['status'] >= 200 && $r['status'] < 300, 'status' => $r['status'], 'content_type' => $r['content_type'], 'elapsed_ms' => $r['elapsed_ms'], 'error' => $r['error']];
		}

		$missingSizes = [];
		$dir = $path !== '' ? dirname($path) : '';
		foreach ((array) ($att['meta']['sizes'] ?? []) as $name => $size) {
			if ($dir !== '' && !empty($size['file']) && !is_file($dir . '/' . $size['file'])) {
				$missingSizes[] = (string) $name;
			}
		}
		$original = null;
		if ($att['original_path'] !== null) {
			$original = ['exists' => is_file((string) $att['original_path'])];
		}

		$list = $this->derivatives->listFor($att, (array) ($metaRow['derivatives'] ?? []));
		$derivatives = [
			'total' => count($list),
			'ready' => count(array_filter($list, static fn (array $d): bool => $d['status'] === 'ready' && $d['exists'])),
			'missing' => count(array_filter($list, static fn (array $d): bool => $d['status'] === 'ready' && !$d['exists'])),
			'pending' => count(array_filter($list, static fn (array $d): bool => $d['status'] === 'pending')),
			'failed' => count(array_filter($list, static fn (array $d): bool => $d['status'] === 'failed')),
			'stale' => count(array_filter($list, static fn (array $d): bool => $d['stale'])),
		];

		$problems = [];
		if (!$exists) {
			$problems[] = 'file_missing';
		} elseif (!$readable) {
			$problems[] = 'file_unreadable';
		}
		if ($shaMatch === false) {
			$problems[] = 'content_changed';
		}
		if ($url['checked'] && !$url['ok']) {
			$problems[] = 'url_unavailable';
		}
		if ($missingSizes !== []) {
			$problems[] = 'sizes_missing';
		}
		if ($derivatives['missing'] > 0) {
			$problems[] = 'derivatives_missing';
		}
		return [
			'id' => (int) $att['id'],
			'ok' => $exists && $readable && ($url['ok'] ?? true) !== false && $shaMatch !== false,
			'served' => $url['ok'],
			'problems' => $problems,
			'file' => ['path' => (string) $att['file'], 'exists' => $exists, 'readable' => $readable, 'bytes' => $bytes, 'sha256_matches' => $shaMatch],
			'url' => $url,
			'sizes' => ['total' => count((array) ($att['meta']['sizes'] ?? [])), 'missing' => $missingSizes],
			'original_image' => $original,
			'derivatives' => $derivatives,
			'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
		];
	}
}
