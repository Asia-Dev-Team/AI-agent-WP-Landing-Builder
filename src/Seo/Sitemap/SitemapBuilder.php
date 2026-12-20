<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Sitemap;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Seo\Page\Images;
use AsiaDevTeam\LandingBuilder\Seo\Page\PageSeoBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;
use AsiaDevTeam\LandingBuilder\Seo\SeoPage;

/**
 * Entries of the landings sitemap: only published landings with a live route, indexable, included
 * (indexing.sitemap), canonical to themselves and inside their validity window — decided from the published
 * version (its snapshot resolved as the public page is, through VersionReaderInterface), never from the working
 * copy. lastmod — the later of seo.modified_at and the publication time; images — og:image and the visible images
 * of the page (original files); language versions — the current published indexable members of the language group.
 * What a version gives is immutable: it is computed once per version and URL (object cache), only the language
 * group, the publication time and the validity window are read on every build.
 */
final class SitemapBuilder
{
	public const PORTION = 25;

	private const CACHE_GROUP = 'trl_seo';

	/** @var array<string, array> */
	private array $memo = [];

	public function __construct(
		private readonly LandingStoreInterface $landings,
		private readonly SeoPage $seo,
		private readonly PageSeoBuilder $pages,
		private readonly Images $images,
		private readonly ?VersionReaderInterface $versions = null,
		private readonly ?ResolverInterface $resolver = null,
		private readonly ?RouteServiceInterface $routes = null,
	) {
	}

	public function publishedCount(): int
	{
		return (int) $this->landings->query(['status' => 'published'], 1, 0, ['id'])['total'];
	}

	/**
	 * <url> elements of a portion of the published landings (ordered by creation).
	 *
	 * @return array{urls: list<string>, count: int}
	 */
	public function portion(int $offset, int $limit = self::PORTION): array
	{
		$page = $this->landings->query(['status' => 'published'], $limit, $offset, ['id', 'project_id', 'status', 'published_version_id', 'published_at', 'post_id']);
		$urls = [];
		foreach ($page['items'] as $l) {
			$e = $this->entry($l);
			if ($e['include']) {
				$urls[] = (string) $e['xml'];
			}
		}
		return ['urls' => $urls, 'count' => count($page['items'])];
	}

	/** @return \Generator<string> every <url> element */
	public function all(): \Generator
	{
		$offset = 0;
		do {
			$p = $this->portion($offset, 100);
			yield from $p['urls'];
			$offset += $p['count'];
		} while ($p['count'] === 100);
	}

	/**
	 * Is the landing in the sitemap, and why not.
	 *
	 * @return array{landing_id: string, include: bool, reason: string, url: ?string, lastmod: ?string, xml: ?string}
	 *   reason: included | not_published | no_route | no_version | noindex | excluded | canonical_elsewhere | expired | not_started
	 */
	public function entry(array $landing): array
	{
		$id = (string) $landing['id'];
		$out = static fn (string $reason, ?string $url = null): array => ['landing_id' => $id, 'include' => false, 'reason' => $reason, 'url' => $url, 'lastmod' => null, 'xml' => null];
		$versionId = $landing['published_version_id'] ?? null;
		if (($landing['status'] ?? null) !== 'published' || !is_string($versionId) || $versionId === '') {
			return $out('not_published');
		}
		try {
			$url = $this->routes?->publicUrl($id);
		} catch (\Throwable) {
			$url = null;
		}
		if (!is_string($url) || $url === '') {
			return $out('no_route');
		}
		$v = $this->versionEntry($landing, $versionId, $url);
		if ($v['reason'] !== 'included') {
			return $out($v['reason'], $url);
		}
		$now = time();
		$from = Values::timestamp($v['expiry']['from'] ?? null);
		$to = Values::timestamp($v['expiry']['to'] ?? null);
		if ($from !== null && $now < $from) {
			return $out('not_started', $url);
		}
		if ($to !== null && $now >= $to && !in_array($v['expiry']['on_expire'] ?? null, [null, 'keep'], true)) {
			return $out('expired', $url);
		}
		$lastmod = self::later($v['modified_at'], Values::isoDate(is_string($landing['published_at'] ?? null) ? $landing['published_at'] : null));
		$alts = array_map(static fn (array $a): array => ['hreflang' => $a['hreflang'], 'url' => $a['url']], $this->pages->alternates($id));
		return ['landing_id' => $id, 'include' => true, 'reason' => 'included', 'url' => $v['loc'], 'lastmod' => $lastmod,
			'xml' => SitemapFiles::urlXml($v['loc'], $lastmod, $alts, $v['images'])];
	}

	/**
	 * What the published version itself decides (computed once per version and URL).
	 *
	 * @return array{reason: string, loc: ?string, modified_at: ?string, images: list<string>, expiry: ?array}
	 */
	private function versionEntry(array $landing, string $versionId, string $url): array
	{
		$key = 'sitemap:' . $versionId . ':' . md5($url);
		if (isset($this->memo[$key])) {
			return $this->memo[$key];
		}
		if (count($this->memo) >= 1000) {
			$this->memo = [];
		}
		$found = false;
		$cached = function_exists('wp_cache_get') ? wp_cache_get($key, self::CACHE_GROUP, false, $found) : false;
		if ($found && is_array($cached)) {
			return $this->memo[$key] = $cached;
		}
		$id = (string) $landing['id'];
		$none = static fn (string $reason): array => ['reason' => $reason, 'loc' => null, 'modified_at' => null, 'images' => [], 'expiry' => null];
		try {
			$snapshot = $this->versions?->ofLanding($id, $versionId)['snapshot'] ?? null;
		} catch (\Throwable) {
			$snapshot = null;
		}
		$doc = is_array($snapshot) && is_array($snapshot['document'] ?? null) ? $snapshot['document'] : null;
		if ($doc === null) {
			return $none('no_version');   // not cached: may be a passing failure
		}
		$projectId = isset($landing['project_id']) ? (string) $landing['project_id'] : null;
		$state = $this->resolver !== null
			? $this->resolver->resolve($doc, new ResolveContext($id, $projectId, ResolveContext::VERSION, [], null, $snapshot))
			: new ComputedState($doc);
		$page = $this->seo->compute($state, new SeoInput(RenderContext::PUBLIC, $id, $projectId, $versionId, $url, $snapshot), false, false)['page'];
		$e = $state->doc['$computed']['expiry'] ?? null;
		$expiry = is_array($e) ? ['from' => $e['from'] ?? null, 'to' => $e['to'] ?? null, 'on_expire' => $e['on_expire'] ?? null] : null;
		$result = match (true) {
			!$page['index'] => $none('noindex'),
			!$page['sitemap'] => $none('excluded'),
			!$page['canonical_self'] || $page['canonical'] === null => $none('canonical_elsewhere'),
			default => ['reason' => 'included', 'loc' => $page['canonical'], 'modified_at' => $page['modified_at'], 'images' => $this->images($page, $state), 'expiry' => $expiry],
		};
		if (function_exists('wp_cache_set')) {
			wp_cache_set($key, $result, self::CACHE_GROUP, 86400);
		}
		return $this->memo[$key] = $result;
	}

	/** @return list<string> */
	private function images(array $page, ComputedState $state): array
	{
		$images = [];
		if (is_array($page['og']['image'])) {
			$images[] = $page['og']['image']['url'];
		}
		foreach (TreeReader::of($state)->ofType('image') as $n) {
			$img = $this->images->resolve($n['content']['media'] ?? null, ['format' => 'original']);
			if ($img !== null) {
				$images[] = $img['url'];
			}
		}
		return array_values(array_unique($images));
	}

	private static function later(?string $a, ?string $b): ?string
	{
		if ($a === null || $b === null) {
			return $a ?? $b;
		}
		return (Values::timestamp($a) ?? 0) >= (Values::timestamp($b) ?? 0) ? $a : $b;
	}
}
