<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;
use AsiaDevTeam\LandingBuilder\Seo\Issue;

/**
 * The SEO model of one computed landing: title (no site name added unless seo.title_suffix
 * says so), description, canonical (own clean URL by default; an override is made absolute and stripped
 * of marketing and technical parameters), robots and X-Robots-Tag, Open Graph, Twitter, dates, author,
 * publisher, breadcrumbs, extra meta, hreflang alternates (Routing's language group), html lang / og:locale.
 * Nothing is cut: lengths are only recommendations of the validator.
 *
 * The result is a plain array (see build()); "issues" are problems found while computing (they go to the
 * render issues once, by the head contributor).
 */
final class PageSeoBuilder
{
	/** og:image / twitter:image variant: 1200 px wide (the recommended size), the original crop. */
	public const OG_VARIANT = ['width' => 1200];

	/** Robots directives besides index/follow (Google, Yandex, Bing). */
	public const DIRECTIVE_RE = '/^(noarchive|nosnippet|noimageindex|notranslate|noodp|noyaca|indexifembedded|max-snippet:-?\d+|max-image-preview:(none|standard|large)|max-video-preview:-?\d+|unavailable_after:\s*\d{4}-\d{2}-\d{2}(t\d{2}:\d{2}(:\d{2})?(z|[+-]\d{2}:\d{2})?)?)$/iD';

	/** Additional meta whose content is a URL: made absolute. */
	private const URL_META_RE = '/^(og:(url|image|image:url|image:secure_url|video|video:url|audio)|twitter:(image|image:src|player)|article:author|article:publisher)$/iD';

	public function __construct(
		private readonly SeoSettings $settings,
		private readonly Images $images,
		private readonly ?RouteServiceInterface $routes = null,
	) {
	}

	/**
	 * @param bool $alternates read the language group (false — for sitemap entries, they read it at build time)
	 * @return array{
	 *   title: string, description: ?string, url: string, canonical: ?string, canonical_self: bool,
	 *   canonical_source: string, index: bool, follow: bool, robots: string, directives: list<string>, x_robots_tag: ?string,
	 *   sitemap: bool, lang: string, locale: ?string, og: array, twitter: array,
	 *   published_at: ?string, modified_at: ?string, author: ?array, publisher: ?array, breadcrumbs: list<array>,
	 *   meta: list<array{attr: string, name: string, content: string}>, alternates: list<array>, issues: list<array>
	 * }
	 */
	public function build(ComputedState $state, SeoInput $in, bool $alternates = true): array
	{
		$doc = $state->doc;
		$seo = is_array($doc['seo'] ?? null) ? $doc['seo'] : [];
		$indexing = is_array($doc['indexing'] ?? null) ? $doc['indexing'] : [];
		$meta = is_array($doc['meta'] ?? null) ? $doc['meta'] : [];
		$issues = [];

		// --- title (no automatic site name: only the explicit seo.title_suffix setting)
		$title = TreeReader::squash(is_string($seo['title'] ?? null) ? $seo['title'] : '');
		if ($title === '') {
			// the internal name (meta.name) is never shown to visitors
			$issues[] = Issue::make(Issues::WARNING, 'trl_seo_title_missing', 'The page has no title: set /seo/title.', '/seo/title', 'meta');
		}
		$suffix = $this->settings->string($doc, 'seo.title_suffix');
		if ($title !== '' && $suffix !== '') {
			$title .= $suffix;
		}
		$description = is_string($seo['description'] ?? null) && TreeReader::squash($seo['description']) !== '' ? TreeReader::squash($seo['description']) : null;

		// --- own URL and canonical
		$own = $this->ownUrl($doc, $in);
		[$canonical, $canonicalSource, $cIssues] = $this->canonical($seo['canonical'] ?? null, $own);
		array_push($issues, ...$cIssues);
		$canonicalSelf = $canonical !== null && $own !== '' && Urls::same($canonical, $own);

		// --- robots
		$preview = $in->isPreview();
		$index = !$preview && $this->settings->bool($doc, 'seo.index');
		$follow = !$preview && $this->settings->bool($doc, 'seo.follow');
		$directives = [];
		foreach (is_array($seo['robots'] ?? null) ? $seo['robots'] : [] as $i => $d) {
			$d = strtolower(trim((string) (is_scalar($d) ? $d : '')));
			if (in_array($d, ['index', 'noindex', 'follow', 'nofollow', 'all', 'none'], true)) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_robots_directive', "Robots directive \"{$d}\" is ignored in /seo/robots: index and follow are set by /indexing/index and /indexing/follow (settings seo.index, seo.follow).", '/seo/robots/' . $i, 'indexing');
				continue;
			}
			if (preg_match(self::DIRECTIVE_RE, $d) !== 1) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_robots_directive', "Unknown robots directive \"{$d}\" is left out.", '/seo/robots/' . $i, 'indexing');
				continue;
			}
			if (!in_array($d, $directives, true)) {
				$directives[] = $d;
			}
		}
		$robots = implode(', ', [$index ? 'index' : 'noindex', $follow ? 'follow' : 'nofollow', ...$directives]);
		$headers = is_array($indexing['headers'] ?? null) ? $indexing['headers'] : [];
		$xMode = is_string($headers['x_robots_tag'] ?? null) ? $headers['x_robots_tag'] : 'auto';
		$xRobots = match (true) {
			$preview => null,   // Lifecycle's PreviewHead sends it
			$xMode === 'always' => $robots,
			$xMode === 'never' => null,
			default => (!$index || !$follow || $directives !== []) ? $robots : null,
		};

		// --- Open Graph and Twitter
		$og = is_array($seo['og'] ?? null) ? $seo['og'] : [];
		$tw = is_array($seo['twitter'] ?? null) ? $seo['twitter'] : [];
		$ogImage = null;
		if (isset($og['image'])) {
			$ogImage = $this->images->resolve($og['image'], self::OG_VARIANT);
			if ($ogImage === null) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_image_missing', 'The Open Graph image is not available (attachment missing or not an absolute http(s) URL): og:image is left out.', '/seo/og/image', 'meta');
			} elseif ($ogImage['pending']) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_image_pending', 'The Open Graph image variant is being generated: the original file is used until it is ready.', '/seo/og/image', 'meta');
			}
			if ($ogImage !== null && is_string($og['image_alt'] ?? null) && $og['image_alt'] !== '') {
				$ogImage['alt'] = $og['image_alt'];
			}
		}
		$ogUrl = null;
		if (is_string($og['url'] ?? null) && $og['url'] !== '') {
			$ogUrl = Urls::absolute($og['url'], $own);
			if ($ogUrl === null) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_url_invalid', 'og:url must be an absolute http(s) URL or a path from the site root; the canonical URL is used.', '/seo/og/url', 'meta');
			}
		}
		$ogData = [
			'title' => self::text($og['title'] ?? null) ?? ($title !== '' ? $title : null),
			'description' => self::text($og['description'] ?? null) ?? $description,
			'url' => $ogUrl ?? $canonical ?? ($own !== '' ? $own : null),
			'type' => self::text($og['type'] ?? null) ?? 'website',
			'image' => $ogImage,
			'site_name' => self::text($og['site_name'] ?? null) ?? self::text($this->settings->string($doc, 'seo.site_name')),
			'locale' => self::text($og['locale'] ?? null) ?? self::text($meta['locale'] ?? null),
		];
		$twImage = $ogImage;
		if (isset($tw['image'])) {
			$twImage = $this->images->resolve($tw['image'], self::OG_VARIANT);
			if ($twImage === null) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_image_missing', 'The Twitter image is not available: twitter:image is left out.', '/seo/twitter/image', 'meta');
			}
		}
		if ($twImage !== null && is_string($tw['image_alt'] ?? null) && $tw['image_alt'] !== '') {
			$twImage['alt'] = $tw['image_alt'];
		}
		$twData = [
			'card' => self::text($tw['card'] ?? null) ?? ($twImage !== null ? 'summary_large_image' : 'summary'),
			'title' => self::text($tw['title'] ?? null) ?? $ogData['title'],
			'description' => self::text($tw['description'] ?? null) ?? $ogData['description'],
			'image' => $twImage,
		];

		// --- dates, author, publisher, breadcrumbs, extra meta
		$published = Values::isoDate($seo['published_at'] ?? null);
		$modified = Values::isoDate($seo['modified_at'] ?? null);
		$breadcrumbs = [];
		foreach (is_array($seo['breadcrumbs'] ?? null) ? $seo['breadcrumbs'] : [] as $i => $b) {
			if (!is_array($b) || self::text($b['name'] ?? null) === null) {
				continue;
			}
			$url = null;
			if (is_string($b['url'] ?? null) && $b['url'] !== '') {
				$url = Urls::absolute($b['url'], $own);
			} elseif (is_string($b['path'] ?? null) && $b['path'] !== '') {
				$url = Urls::absolute($this->normalizePath($b['path']));
			}
			if ($url === null && (isset($b['url']) || isset($b['path']))) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_breadcrumb_url', "Breadcrumb \"{$b['name']}\": the address is not an absolute http(s) URL or a path from the site root — the item is shown without a link.", '/seo/breadcrumbs/' . $i, 'canonical');
			} elseif (is_string($b['landing_id'] ?? null) && $this->routes !== null) {
				$url = $this->publicUrlOf($b['landing_id']);
				if ($url === null) {
					$issues[] = Issue::make(Issues::WARNING, 'trl_seo_breadcrumb_target', "Breadcrumb \"{$b['name']}\" points to landing {$b['landing_id']}, which has no public URL: the item is shown without a link.", '/seo/breadcrumbs/' . $i . '/landing_id', 'canonical');
				}
			}
			$breadcrumbs[] = ['name' => (string) self::text($b['name']), 'url' => $url];
		}
		$lastSeo = is_array($seo['breadcrumbs'] ?? null) && $seo['breadcrumbs'] !== [] ? end($seo['breadcrumbs']) : null;
		if ($breadcrumbs !== [] && $breadcrumbs[array_key_last($breadcrumbs)]['url'] === null && is_array($lastSeo) && !isset($lastSeo['url'], $lastSeo['path'], $lastSeo['landing_id'])) {
			$breadcrumbs[array_key_last($breadcrumbs)]['url'] = $canonical ?? ($own !== '' ? $own : null);
		}
		$extra = [];
		foreach (is_array($seo['meta'] ?? null) ? $seo['meta'] : [] as $i => $m) {
			if (!is_array($m) || !is_string($m['content'] ?? null)) {
				continue;
			}
			foreach (['name' => 'name', 'property' => 'property', 'http_equiv' => 'http-equiv'] as $field => $attr) {
				if (is_string($m[$field] ?? null) && $m[$field] !== '') {
					$content = $m['content'];
					// social URLs in metadata are absolute
					if (preg_match(self::URL_META_RE, $m[$field]) === 1 && str_starts_with(trim($content), '/')) {
						$content = Urls::absolute($content) ?? $content;
					}
					$extra[] = ['attr' => $attr, 'name' => $m[$field], 'content' => $content, 'path' => '/seo/meta/' . $i];
					break;
				}
			}
		}

		// --- language versions: mutual hreflang between published indexable versions (Routing)
		$alts = $alternates && !$preview && $index && $canonicalSelf && $in->landingId !== null ? $this->alternates($in->landingId) : [];

		return [
			'title' => $title,
			'description' => $description,
			'url' => $own,
			'canonical' => $canonical,
			'canonical_self' => $canonicalSelf,
			'canonical_source' => $canonicalSource,
			'index' => $index,
			'follow' => $follow,
			'robots' => $robots,
			'directives' => $directives,
			'x_robots_tag' => $xRobots,
			'sitemap' => $this->settings->bool($doc, 'seo.sitemap'),
			'lang' => PageTemplate::langAttr($meta),
			'locale' => self::text($meta['locale'] ?? null),
			'og' => $ogData,
			'twitter' => $twData,
			'published_at' => $published,
			'modified_at' => $modified,
			'author' => $this->party($seo['author'] ?? null),
			'publisher' => $this->party($seo['publisher'] ?? null),
			'breadcrumbs' => $breadcrumbs,
			'meta' => $extra,
			'alternates' => $alts,
			'issues' => $issues,
		];
	}

	/**
	 * hreflang alternates of a published indexable landing from its language group (Routing), absolute URLs, one per
	 * hreflang; [] when the group has a single version.
	 *
	 * @return list<array{hreflang: string, url: string, landing_id: ?string, current: bool}>
	 */
	public function alternates(string $landingId): array
	{
		$list = apply_filters(Hooks::LANG_ALTERNATES, [], $landingId, ['indexable_only' => true]);
		$alts = [];
		$seen = [];
		foreach (is_array($list) ? $list : [] as $a) {
			$url = is_array($a) && is_string($a['url'] ?? null) ? Urls::absolute($a['url']) : null;
			if ($url === null || !is_string($a['hreflang'] ?? null) || isset($seen[strtolower($a['hreflang'])])) {
				continue;
			}
			$seen[strtolower($a['hreflang'])] = true;
			$alts[] = ['hreflang' => $a['hreflang'], 'url' => $url, 'landing_id' => is_string($a['landing_id'] ?? null) ? $a['landing_id'] : null, 'current' => ($a['current'] ?? false) === true];
		}
		return count(array_filter($alts, static fn (array $a): bool => strtolower($a['hreflang']) !== 'x-default')) < 2 ? [] : $alts;
	}

	/** Absolute public URL of the landing: the render's public URL, its route, or its path ('' — none yet). */
	public function ownUrl(array $doc, SeoInput $in): string
	{
		if ($in->publicUrl !== '') {
			return Urls::withoutFragment((string) (Urls::stripParams($in->publicUrl, ['*'])['url']));
		}
		if ($in->landingId !== null && $this->routes !== null) {
			try {
				$u = $this->routes->publicUrl($in->landingId);
				if (is_string($u) && $u !== '') {
					return $u;
				}
			} catch (\Throwable) {
				// no route yet
			}
		}
		$path = $doc['route']['path'] ?? null;
		if (is_string($path) && $path !== '') {
			return (string) Urls::absolute($this->normalizePath($path));
		}
		return '';
	}

	/** Current public URL of another landing, or null (no route, no routing module, a failure of it). */
	private function publicUrlOf(string $landingId): ?string
	{
		try {
			$u = $this->routes?->publicUrl($landingId);
			return is_string($u) && $u !== '' ? $u : null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function normalizePath(string $path): string
	{
		if ($this->routes !== null) {
			try {
				return $this->routes->normalize($path);
			} catch (\Throwable) {
				// keep the path as given
			}
		}
		return $path;
	}

	/** @return array{0: ?string, 1: string, 2: list<array>} canonical, source (default|own|landing), issues */
	private function canonical(mixed $value, string $own): array
	{
		$ownOrNull = $own !== '' ? $own : null;
		if ($value === null || $value === '' || $value === []) {
			return [$ownOrNull, 'default', $ownOrNull === null ? [Issue::make(Issues::WARNING, 'trl_seo_no_public_url', 'The landing has no public URL yet (no /route/path): canonical, og:url and absolute URLs of the page cannot be formed.', '/route/path', 'canonical')] : []];
		}
		$patterns = $this->settings->option('seo.canonical_strip_params', []);
		$patterns = is_array($patterns) ? array_values(array_filter($patterns, 'is_string')) : [];
		if (is_array($value) && is_string($value['landing_id'] ?? null)) {
			$url = $this->publicUrlOf($value['landing_id']);
			if (!is_string($url) || $url === '') {
				return [$ownOrNull, 'default', [Issue::make(Issues::WARNING, 'trl_seo_canonical_target', "Canonical points to landing {$value['landing_id']}, which has no public URL: the page's own URL is used.", '/seo/canonical/landing_id', 'canonical')]];
			}
			return [$url, 'landing', []];
		}
		if (!is_string($value)) {
			return [$ownOrNull, 'default', [Issue::make(Issues::WARNING, 'trl_seo_canonical_invalid', 'Canonical must be an absolute http(s) URL, a path from the site root or {"landing_id": …}: the page\'s own URL is used.', '/seo/canonical', 'canonical')]];
		}
		$given = $value;
		if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
			$parts = explode('?', Urls::withoutFragment($value), 2);
			$value = $this->normalizePath($parts[0]) . (isset($parts[1]) ? '?' . $parts[1] : '');
		}
		$abs = Urls::absolute($value, $own);
		if ($abs === null || !Urls::isAbsoluteHttp($abs)) {
			return [$ownOrNull, 'default', [Issue::make(Issues::WARNING, 'trl_seo_canonical_invalid', 'Canonical "' . mb_substr($given, 0, 200) . '" is not an absolute http(s) URL or a path from the site root: the page\'s own URL is used.', '/seo/canonical', 'canonical')]];
		}
		$issues = [];
		$s = Urls::stripParams($abs, $patterns);
		if ($s['removed'] !== []) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_canonical_params', 'Marketing and technical parameters are removed from the canonical URL: ' . implode(', ', $s['removed']) . '.', '/seo/canonical', 'canonical');
		}
		return [$s['url'], 'own', $issues];
	}

	/** author / publisher: "Name" | {name, url, type} | {"$entity": "res_…"} → {name, url, type, entity}. */
	private function party(mixed $v): ?array
	{
		if (is_string($v) && TreeReader::squash($v) !== '') {
			return ['name' => TreeReader::squash($v), 'url' => null, 'type' => null, 'entity' => null];
		}
		if (!is_array($v)) {
			return null;
		}
		if (is_string($v['$entity'] ?? null)) {
			return ['name' => null, 'url' => null, 'type' => null, 'entity' => $v['$entity']];
		}
		$name = self::text($v['name'] ?? null);
		if ($name === null) {
			return null;
		}
		$url = is_string($v['url'] ?? null) ? Urls::absolute($v['url']) : null;
		$type = is_string($v['type'] ?? null) && in_array($v['type'], ['Person', 'Organization'], true) ? $v['type'] : null;
		return ['name' => $name, 'url' => $url, 'type' => $type, 'entity' => null];
	}

	private static function text(mixed $v): ?string
	{
		if (!is_string($v)) {
			return null;
		}
		$v = TreeReader::squash($v);
		return $v === '' ? null : $v;
	}
}
