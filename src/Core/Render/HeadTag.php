<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

use AsiaDevTeam\LandingBuilder\Core\Html;

/**
 * One element of the landing <head>. Contributors return HeadTag objects; the page template
 * de-duplicates them by key (no duplicate meta tags), sorts by order and serializes safely.
 *
 * Safety (HeadTag is the boundary for everything modules put into <head>):
 * - tags: title, meta, link, script, style (no base: it would redirect every relative URL of the page);
 * - attribute names are case-insensitive and normalized; on* handlers, style, srcdoc, formaction are dropped;
 * - href/src/imagesrcset: http(s), protocol-relative, site-relative, #fragment, data: raster images only;
 *   no backslashes (browsers read "\" as "/": "/\evil.com" is another host), no user:pass@ in the authority;
 * - resources that load code, styles or pages (script src, link rel=stylesheet|modulepreload|prefetch|
 *   prerender, preload except as=image|font|fetch) only from the site itself (same scheme, host, port)
 *   or over https from hosts allowed with allowHost() by module code;
 * - inline <script> only for JSON; meta http-equiv only content-language, x-ua-compatible.
 */
final class HeadTag
{
	private const VOID = ['meta', 'link'];

	private const DROP_ATTRS = ['style', 'srcdoc', 'formaction'];

	private const HTTP_EQUIV = ['content-language', 'x-ua-compatible'];

	/** rel values of which a page has at most one */
	private const SINGLE_REL = ['canonical', 'prev', 'next', 'manifest', 'license', 'shortlink', 'search', 'author'];

	/** @var array<string, true> */
	private static array $hosts = [];

	public readonly array $attrs;

	public function __construct(
		public readonly string $tag,
		array $attrs = [],
		public readonly ?string $content = null,
		public readonly ?string $key = null,
		public readonly int $order = 50,
	) {
		if (!in_array($tag, ['title', 'meta', 'link', 'script', 'style'], true)) {
			throw new \InvalidArgumentException("Tag not allowed in <head>: {$tag}");
		}
		$this->attrs = self::lower($attrs);
		if ($tag === 'script') {
			$type = strtolower((string) ($this->attrs['type'] ?? ''));
			$external = isset($this->attrs['src']) && (string) $content === '';
			if (!$external && !in_array($type, ['application/ld+json', 'application/json'], true)) {
				throw new \InvalidArgumentException('Inline <script> in <head> is allowed only for JSON (application/ld+json, application/json); scripts are loaded by URL.');
			}
		}
	}

	/**
	 * Allow scripts and stylesheets from a host (exact host name, e.g. "www.googletagmanager.com").
	 * For module code only (an analytics adapter), never for values from the agent.
	 */
	public static function allowHost(string $host): void
	{
		$host = strtolower(trim($host));
		if ($host !== '' && preg_match('/^[a-z0-9.-]+$/D', $host)) {
			self::$hosts[$host] = true;
		}
	}

	public static function title(string $text): self
	{
		return new self('title', [], $text, 'title', 10);
	}

	/**
	 * <meta name|property|http-equiv=… content=…>; key "meta:<attr>=<value>" — one tag per name.
	 * Several tags with the same name (og:image, article:tag) need their own $key.
	 */
	public static function meta(string $name, string $content, string $attr = 'name', int $order = 30, ?string $key = null): self
	{
		$attr = strtolower($attr);
		return new self('meta', [$attr => $name, 'content' => $content], null, $key ?? ('meta:' . $attr . '=' . strtolower($name)), $order);
	}

	/**
	 * <link>. Key: one per rel for canonical, prev, next, manifest…; one per hreflang for alternate
	 * links with hreflang; otherwise one per rel + href. rel and href of the arguments always win over
	 * $attrs (also over "REL"/"HREF" spelled in another case).
	 */
	public static function link(string $rel, string $href, array $attrs = [], ?string $key = null, int $order = 40): self
	{
		$attrs = self::lower($attrs);
		unset($attrs['rel'], $attrs['href']);
		$relKey = strtolower(trim($rel));
		if ($key === null) {
			if (in_array($relKey, self::SINGLE_REL, true)) {
				$key = 'link:' . $relKey;
			} elseif ($relKey === 'alternate' && isset($attrs['hreflang']) && is_string($attrs['hreflang'])) {
				$key = 'link:alternate:' . strtolower($attrs['hreflang']);
			} else {
				$key = 'link:' . $relKey . ':' . $href;
			}
		}
		return new self('link', ['rel' => $rel, 'href' => $href] + $attrs, null, $key, $order);
	}

	/** JSON-LD block; the JSON is encoded so that it cannot close the script element. */
	public static function jsonld(array $data, string $key = 'jsonld', int $order = 90): self
	{
		$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
		return new self('script', ['type' => 'application/ld+json'], $json, $key, $order);
	}

	/** Serialized element; '' when the element is not allowed in this form (it is then left out). */
	public function html(): string
	{
		if ($this->tag === 'meta' && isset($this->attrs['http-equiv']) && !in_array(strtolower((string) $this->attrs['http-equiv']), self::HTTP_EQUIV, true)) {
			return '';
		}
		$resource = $this->tag === 'script' || ($this->tag === 'link' && self::isResourceLink($this->attrs));
		$attrs = '';
		foreach ($this->attrs as $name => $value) {
			if ($value === null || $value === false) {
				continue;
			}
			$name = (string) $name;
			if (!preg_match('/^[a-z_:][a-z0-9_.:-]*$/D', $name) || str_starts_with($name, 'on') || in_array($name, self::DROP_ATTRS, true)) {
				continue; // no event handlers, no inline styles: no inline JS/CSS through attributes
			}
			if (!is_scalar($value)) {
				continue;
			}
			if ($name === 'imagesrcset') {
				$value = self::srcset((string) $value);
				if ($value === '') {
					continue;
				}
			}
			if (in_array($name, ['href', 'src'], true)) {
				$value = self::url((string) $value);
				if ($value === '' || ($resource && !self::trustedResource($value))) {
					if ($this->tag === 'script' || $resource) {
						return ''; // a script or stylesheet from an unknown place is left out entirely
					}
					continue;
				}
			}
			$attrs .= $value === true ? ' ' . $name : ' ' . $name . '="' . Html::esc((string) $value) . '"';
		}
		if (in_array($this->tag, self::VOID, true)) {
			return '<' . $this->tag . $attrs . '>';
		}
		$content = (string) $this->content;
		$inner = match ($this->tag) {
			// JSON: "<" cannot appear outside strings, inside strings \u003c is the same character
			'script' => str_replace('<', '\\u003c', $content),
			'style' => self::css($content),
			default => Html::esc($content),
		};
		return '<' . $this->tag . $attrs . '>' . $inner . '</' . $this->tag . '>';
	}

	/**
	 * CSS safe inside <style>: "</" is replaced by the escape "\3c /" — no sequence can close the element
	 * (single-pass removal of "</style" can be bypassed by "</st</styleyle>"), and the replacement adds no "<".
	 */
	public static function css(string $css): string
	{
		// only "</" can close <style>; in valid CSS it never appears outside strings (where \3c is "<"),
		// while "<" alone is valid in media range queries: @media (width < 768px)
		return str_replace('</', '\\3c /', $css);
	}

	/** href/src: http(s), protocol-relative, site-relative, fragment, or data: for images/manifests only. */
	public static function url(string $url): string
	{
		$u = trim($url);
		// control characters and spaces never belong in a URL (they are %-encoded): "java\tscript:" is refused;
		// a backslash is read as "/" by browsers: "/\evil.com/x.js" would be another host
		if ($u === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $u)) {
			return '';
		}
		if (preg_match('#^(https?:)?//#i', $u)) {
			$parts = parse_url(str_starts_with($u, '//') ? 'https:' . $u : $u);
			// no user:pass@ in the authority: parsers disagree on where the host is
			if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
				return '';
			}
			return $u;
		}
		if (str_starts_with($u, '/') || str_starts_with($u, '#')) {
			return $u;
		}
		// raster images only: an SVG may carry scripts
		if (preg_match('#^data:(image/(png|jpeg|gif|webp|avif|x-icon|vnd\.microsoft\.icon)|application/manifest\+json)[;,]#i', $u)) {
			return $u;
		}
		return '';
	}

	/** imagesrcset of <link rel=preload as=image>: every candidate URL passes url(); else the attribute is dropped. */
	private static function srcset(string $value): string
	{
		$out = [];
		foreach (explode(',', $value) as $candidate) {
			$candidate = trim($candidate);
			if ($candidate === '') {
				continue;
			}
			$bits = preg_split('/\s+/', $candidate) ?: [];
			$url = self::url((string) array_shift($bits));
			$descriptor = implode(' ', $bits);
			if ($url === '' || str_starts_with($url, 'data:') || ($descriptor !== '' && !preg_match('/^\d+(\.\d+)?[wx]$/D', $descriptor))) {
				return '';
			}
			$out[] = $descriptor === '' ? $url : $url . ' ' . $descriptor;
		}
		return implode(', ', $out);
	}

	/** A <link> that loads code, styles or pages into the page. */
	private static function isResourceLink(array $attrs): bool
	{
		$rels = preg_split('/\s+/', strtolower(trim((string) ($attrs['rel'] ?? '')))) ?: [];
		if (array_intersect($rels, ['stylesheet', 'modulepreload', 'import', 'prefetch', 'prerender']) !== []) {
			return true;
		}
		// preload of anything but an image, a font or data is a resource (script, style, worker, document, iframe…)
		$as = strtolower(trim((string) ($attrs['as'] ?? '')));
		return in_array('preload', $rels, true) && !in_array($as, ['image', 'font', 'fetch'], true);
	}

	/** Same site (site-relative, or the site's own scheme, host and port) or https from a host allowed by allowHost(). */
	private static function trustedResource(string $url): bool
	{
		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return true;
		}
		if (str_starts_with($url, '#') || str_starts_with(strtolower($url), 'data:')) {
			return false;
		}
		$site = function_exists('home_url') ? parse_url((string) home_url('/')) : false;
		$siteScheme = is_array($site) ? strtolower((string) ($site['scheme'] ?? 'https')) : 'https';
		$parts = parse_url(str_starts_with($url, '//') ? $siteScheme . ':' . $url : $url);
		if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? $siteScheme));
		$host = strtolower((string) $parts['host']);
		$port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
		if (is_array($site) && !empty($site['host'])) {
			$sitePort = (int) ($site['port'] ?? ($siteScheme === 'https' ? 443 : 80));
			if ($host === strtolower((string) $site['host']) && $scheme === $siteScheme && $port === $sitePort) {
				return true;
			}
		}
		return isset(self::$hosts[$host]) && $scheme === 'https' && $port === 443;
	}

	/** Attribute names are case-insensitive in HTML: normalize, so "Type" cannot shadow "type". */
	private static function lower(array $attrs): array
	{
		$norm = [];
		foreach ($attrs as $name => $value) {
			$norm[strtolower((string) $name)] = $value;
		}
		return $norm;
	}
}
