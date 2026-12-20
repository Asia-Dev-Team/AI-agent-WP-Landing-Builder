<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Validate;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Seo\Issue;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;

/**
 * Page-level SEO checks, separately by kind: meta (presence, length as a recommendation —
 * nothing is cut), canonical, hreflang (reciprocity, language), indexing (page settings), sitemap (would the
 * page be in the landings sitemap, and is the published page there). The heading structure is checked by the
 * Components module (trl_components_*). Nothing is changed.
 */
final class PageChecks
{
	public const TITLE_MAX = 60;
	public const DESCRIPTION_MIN = 50;
	public const DESCRIPTION_MAX = 160;

	public function __construct(private readonly ?SitemapFiles $sitemap = null, private readonly ?LandingStoreInterface $landings = null)
	{
	}

	/** @return list<array> */
	public function check(array $page, RenderContext $ctx): array
	{
		if ($ctx->isPreview()) {
			return [];
		}
		$issues = [];
		$len = mb_strlen($page['title']);
		if ($len > self::TITLE_MAX) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_title_length', "The title has {$len} characters; search engines usually show about " . self::TITLE_MAX . ' (it is not cut).', '/seo/title', 'meta');
		}
		if ($page['description'] === null) {
			$issues[] = Issue::make(Issues::WARNING, 'trl_seo_description_missing', 'The page has no meta description: set /seo/description.', '/seo/description', 'meta');
		} else {
			$d = mb_strlen($page['description']);
			if ($d < self::DESCRIPTION_MIN || $d > self::DESCRIPTION_MAX) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_description_length', "The description has {$d} characters; about " . self::DESCRIPTION_MIN . '–' . self::DESCRIPTION_MAX . ' is recommended (it is not cut).', '/seo/description', 'meta');
			}
		}
		if ($page['og']['image'] === null) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_og_image_missing', 'No Open Graph image: social networks pick an image themselves. Set /seo/og/image.', '/seo/og/image', 'meta');
		}

		// canonical
		if ($page['canonical'] !== null && !$page['canonical_self']) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_canonical_other', "Canonical points to another URL ({$page['canonical']}): search engines index that URL; the page is not in the sitemap and has no hreflang.", '/seo/canonical', 'canonical');
			if (!Urls::sameSite($page['canonical'])) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_canonical_external', 'Canonical points to another site.', '/seo/canonical', 'canonical');
			}
		}

		// indexing
		if (!$page['index']) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_noindex', 'The page is closed from indexing (noindex): it is not in the sitemap and search engines are not notified.', '/indexing/index', 'indexing');
		}
		if (!$page['follow']) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_nofollow', 'Links of the page are not followed (nofollow).', '/indexing/follow', 'indexing');
		}

		// hreflang: every alternate must list this page back; its language is the page language
		$self = $ctx->options->landingId;
		foreach ($page['alternates'] as $i => $a) {
			if (strtolower($a['hreflang']) === 'x-default') {
				continue;
			}
			if ($a['current']) {
				if (strtolower(explode('-', $a['hreflang'])[0]) !== strtolower(explode('-', $page['lang'])[0])) {
					$issues[] = Issue::make(Issues::WARNING, 'trl_seo_hreflang_lang', "The language group lists this page as \"{$a['hreflang']}\", the page language is \"{$page['lang']}\" (meta.lang).", '/meta/lang', 'hreflang');
				}
				continue;
			}
			if ($self === null || !is_string($a['landing_id'])) {
				continue;
			}
			$back = apply_filters(Hooks::LANG_ALTERNATES, [], $a['landing_id'], ['indexable_only' => true]);
			$found = false;
			foreach (is_array($back) ? $back : [] as $b) {
				if (is_array($b) && ($b['landing_id'] ?? null) === $self) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_hreflang_not_reciprocal', "hreflang \"{$a['hreflang']}\" ({$a['url']}) does not link back to this page.", '/meta/lang_group', 'hreflang');
			}
		}
		if ($page['alternates'] !== [] && !in_array('x-default', array_map('strtolower', array_column($page['alternates'], 'hreflang')), true)) {
			$issues[] = Issue::make(Issues::INFO, 'trl_seo_hreflang_x_default', 'The language group has no x-default version.', '/meta/lang_group', 'hreflang');
		}

		// sitemap
		$expected = $page['index'] && $page['sitemap'] && $page['canonical_self'];
		$url = $page['canonical'];
		if ($url !== null && $this->sitemap !== null && $this->isLive($ctx)) {
			$present = $this->sitemap->contains($url);
			if ($expected && !$present) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_sitemap_missing', "{$url} is not in the landings sitemap yet: it is rebuilt after publishing (or POST /sitemap).", '/indexing/sitemap', 'sitemap');
			} elseif (!$expected && $present) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_sitemap_stale', "{$url} is in the landings sitemap but must not be (noindex, excluded or canonical elsewhere): rebuild it (POST /sitemap).", '/indexing/sitemap', 'sitemap');
			}
		} elseif ($url !== null) {
			$issues[] = $expected
				? Issue::make(Issues::INFO, 'trl_seo_sitemap_included', 'When published, the page is included in the landings sitemap.', '/indexing/sitemap', 'sitemap')
				: Issue::make(Issues::INFO, 'trl_seo_sitemap_excluded', 'When published, the page is not in the landings sitemap (' . (!$page['index'] ? 'noindex' : (!$page['sitemap'] ? 'indexing.sitemap is false' : 'canonical points elsewhere')) . ').', '/indexing/sitemap', 'sitemap');
		}
		return $issues;
	}

	/**
	 * The rendered version is the one the site serves now: only then is the sitemap file expected to have it
	 * (while a version is being published — the first time or again — the file is rebuilt after the answer).
	 */
	private function isLive(RenderContext $ctx): bool
	{
		$o = $ctx->options;
		if ($o->resolveMode !== ResolveContext::VERSION || $o->versionId === null || $o->landingId === null || $this->landings === null) {
			return false;
		}
		try {
			return ($this->landings->get($o->landingId)['published_version_id'] ?? null) === $o->versionId;
		} catch (\Throwable) {
			return false;
		}
	}
}
