<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

/**
 * URL checks for links, citations and images in component data and safe HTML.
 * The module's own list of link protocols (http, https, mailto, tel — the schema format "safe-url";
 * locked default components.link_protocols) — not kses_allowed_protocols, which other plugins may extend.
 * Messenger deep links are produced by the actions module. Images (safe HTML, SVG) — only the site itself
 * and hosts from components.html_image_hosts: no external trackers through agent HTML.
 *
 * Relative URLs (/path, #anchor, ?query, page/) are allowed. Tabs and line breaks are removed
 * (browsers ignore them inside URLs), other control characters make a URL invalid.
 */
final class UrlPolicy
{
	/** Schemes that can never be allowed (script execution, local data). */
	public const FORBIDDEN = ['javascript', 'vbscript', 'data', 'file', 'blob', 'filesystem', 'about', 'jar', 'view-source', 'chrome', 'resource', 'livescript', 'mocha'];

	public const MAX_LENGTH = 4096;

	/** @var list<string> */
	private array $protocols;

	/** @var list<string> */
	private array $imageHosts;

	/**
	 * @param list<string> $protocols allowed link schemes
	 * @param list<string> $imageHosts hosts allowed for images besides the site
	 */
	public function __construct(array $protocols, array $imageHosts = [], private readonly string $siteHost = '')
	{
		$this->protocols = array_values(array_diff(array_map('strtolower', $protocols), self::FORBIDDEN));
		$this->imageHosts = array_values(array_filter(array_map(static fn ($h): string => strtolower(trim((string) $h)), $imageHosts)));
	}

	/** @return list<string> */
	public function protocols(): array
	{
		return $this->protocols;
	}

	/**
	 * @param string $kind "link" (href, cite) | "image" (img src, SVG image href)
	 * @return array{ok:bool, url:string, reason:?string, dangerous:bool}
	 */
	public function check(string $url, string $kind = 'link'): array
	{
		$url = trim($url, " \t\n\r\f\v\0");
		$url = str_replace(["\t", "\n", "\r"], '', $url);
		if ($url === '') {
			return ['ok' => false, 'url' => '', 'reason' => 'empty', 'dangerous' => false];
		}
		if (strlen($url) > self::MAX_LENGTH) {
			return ['ok' => false, 'url' => '', 'reason' => 'too_long', 'dangerous' => false];
		}
		if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
			return ['ok' => false, 'url' => '', 'reason' => 'control_characters', 'dangerous' => true];
		}
		$scheme = null;
		if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $url, $m) === 1) {
			$scheme = strtolower($m[1]);
		}
		// Browsers read "\" as "/" before the query in http(s) and relative URLs: analyse what they will load.
		if ($scheme === null || $scheme === 'http' || $scheme === 'https') {
			$cut = strcspn($url, '?#');
			$url = str_replace('\\', '/', substr($url, 0, $cut)) . substr($url, $cut);
			// userinfo: parse_url and browsers disagree on the host (https://evil.test\@site/), never allowed
			if (preg_match('#^(?:https?:)?//([^/?\#]*)#i', $url, $am) === 1 && str_contains($am[1], '@')) {
				return ['ok' => false, 'url' => '', 'reason' => 'userinfo', 'dangerous' => false];
			}
		}
		if ($scheme !== null) {
			if (in_array($scheme, self::FORBIDDEN, true)) {
				return ['ok' => false, 'url' => '', 'reason' => 'forbidden_scheme', 'dangerous' => true];
			}
			if ($kind === 'image') {
				if (!in_array($scheme, ['http', 'https'], true)) {
					return ['ok' => false, 'url' => '', 'reason' => 'scheme_not_allowed', 'dangerous' => false];
				}
				return $this->hostAllowed($url) ? ['ok' => true, 'url' => $url, 'reason' => null, 'dangerous' => false]
					: ['ok' => false, 'url' => '', 'reason' => 'external_image', 'dangerous' => false];
			}
			if (!in_array($scheme, $this->protocols, true)) {
				return ['ok' => false, 'url' => '', 'reason' => 'scheme_not_allowed', 'dangerous' => false];
			}
			return ['ok' => true, 'url' => $url, 'reason' => null, 'dangerous' => false];
		}
		if (str_starts_with($url, '//') || str_starts_with($url, '\\\\') || str_starts_with($url, '/\\')) {
			if ($kind === 'image' && !$this->hostAllowed('https:' . str_replace('\\', '/', $url))) {
				return ['ok' => false, 'url' => '', 'reason' => 'external_image', 'dangerous' => false];
			}
			return ['ok' => true, 'url' => str_replace('\\', '/', $url), 'reason' => null, 'dangerous' => false];
		}
		// A colon before the first "/", "?" or "#" would be read as a scheme by some parsers.
		$head = strcspn($url, '/?#');
		if (str_contains(substr($url, 0, $head), ':')) {
			return ['ok' => false, 'url' => '', 'reason' => 'ambiguous_scheme', 'dangerous' => false];
		}
		return ['ok' => true, 'url' => $url, 'reason' => null, 'dangerous' => false];
	}

	/** Clean URL or null if not allowed. */
	public function clean(mixed $url, string $kind = 'link'): ?string
	{
		if (!is_string($url)) {
			return null;
		}
		$r = $this->check($url, $kind);
		return $r['ok'] ? $r['url'] : null;
	}

	private function hostAllowed(string $absolute): bool
	{
		$host = strtolower((string) parse_url($absolute, PHP_URL_HOST));
		if ($host === '') {
			return false;
		}
		if ($this->siteHost !== '' && $host === strtolower($this->siteHost)) {
			return true;
		}
		return in_array($host, $this->imageHosts, true);
	}
}
