<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

/**
 * url() in agent CSS: only media of this site — files under the uploads
 * folder (/wp-content/uploads/…) of the site's own host — or a local fragment reference "#id"
 * (an inline SVG filter, mask or clip path). No other hosts, no data:, no javascript:, no paths
 * outside uploads, no ".." segments or encoded separators. The output form is the root-relative path
 * (works inline and from the CSS file, survives a change of the site address).
 */
final class UrlPolicy
{
	private string $host;

	private ?int $port;

	private string $path;

	/**
	 * @param string|null $uploadsBaseUrl absolute uploads URL, e.g. https://example.com/wp-content/uploads;
	 *        null — from wp_get_upload_dir()
	 */
	public function __construct(?string $uploadsBaseUrl = null)
	{
		if ($uploadsBaseUrl === null) {
			$dir = function_exists('wp_get_upload_dir') ? wp_get_upload_dir() : [];
			$uploadsBaseUrl = (string) ($dir['baseurl'] ?? '/wp-content/uploads');
		}
		$parts = parse_url($uploadsBaseUrl) ?: [];
		$this->host = strtolower((string) ($parts['host'] ?? ''));
		$this->port = isset($parts['port']) ? (int) $parts['port'] : null;
		$this->path = rtrim((string) ($parts['path'] ?? '/wp-content/uploads'), '/');
	}

	/** Root-relative uploads path, e.g. "/wp-content/uploads". */
	public function uploadsPath(): string
	{
		return $this->path;
	}

	/**
	 * @return array{ok:true, url:string}|array{ok:false, reason:string, message:string}
	 */
	public function check(string $url): array
	{
		$url = trim($url);
		if ($url === '') {
			return self::no('empty_url', 'Empty url().');
		}
		if (preg_match('/[\x00-\x20\x7F"\'\\\\<>`]/', $url)) {
			return self::no('bad_url_chars', 'The URL contains spaces, quotes, backslashes or control characters.');
		}
		if ($url[0] === '#') {
			return preg_match('/^#[A-Za-z_][A-Za-z0-9_.:-]{0,100}$/D', $url) === 1
				? ['ok' => true, 'url' => $url]
				: self::no('bad_fragment', 'A fragment reference must be "#id" of an element on the page.');
		}
		$lower = strtolower($url);
		if (preg_match('/%(2e|2f|5c|00)/i', $url)) {
			return self::no('encoded_separator', 'Encoded dots, slashes or backslashes are not allowed in media URLs.');
		}
		$parts = parse_url($url);
		if ($parts === false) {
			return self::no('bad_url', 'Malformed URL.');
		}
		if (isset($parts['scheme'])) {
			if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
				return self::no('forbidden_scheme', 'Only media files of this site can be used in url() (no data:, javascript: or other schemes).');
			}
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			return self::no('bad_url', 'Credentials in URLs are not allowed.');
		}
		if (isset($parts['host'])) {
			$port = isset($parts['port']) ? (int) $parts['port'] : null;
			if ($this->host === '' || strtolower($parts['host']) !== $this->host || $port !== $this->port) {
				return self::no('external_url', 'url() may point only to media of this site (/wp-content/uploads/…); external addresses are not allowed.');
			}
		} elseif (!str_starts_with($lower, '/') || str_starts_with($lower, '//')) {
			return self::no('relative_url', 'Use a root-relative path of a site media file: ' . $this->path . '/…');
		}
		if (isset($parts['query']) || isset($parts['fragment'])) {
			return self::no('query_not_allowed', 'Media URLs must not have a query string or a fragment.');
		}
		$path = (string) ($parts['path'] ?? '');
		if (!str_starts_with($path, $this->path . '/') || strlen($path) <= strlen($this->path) + 1) {
			return self::no('not_media', 'url() may point only to files in ' . $this->path . '/ (site media).');
		}
		foreach (explode('/', $path) as $seg) {
			if ($seg === '.' || $seg === '..') {
				return self::no('dot_segment', 'Path segments "." and ".." are not allowed.');
			}
		}
		return ['ok' => true, 'url' => $path];
	}

	/** @return array{ok:false, reason:string, message:string} */
	private static function no(string $reason, string $message): array
	{
		return ['ok' => false, 'reason' => $reason, 'message' => $message];
	}
}
