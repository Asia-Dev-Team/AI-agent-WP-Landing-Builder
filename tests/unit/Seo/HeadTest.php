<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Seo\Page\PageSeoBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\SeoHead;
use AsiaDevTeam\LandingBuilder\Seo\SeoPage;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** The SEO model of a page and its <head>: title, canonical, robots, OG/Twitter, hreflang, extra meta, headers. */
#[CoversClass(PageSeoBuilder::class)]
#[CoversClass(SeoHead::class)]
#[CoversClass(Urls::class)]
final class HeadTest extends SeoTestCase
{
	/** @return array{0: array<string, HeadTag>, 1: RenderContext} */
	private function head(array $doc, string $mode = RenderContext::API): array
	{
		$ctx = $this->ctx($doc, $mode);
		$tags = [];
		foreach ((new SeoHead($this->c->get(SeoPage::class)))->head($ctx->state, $ctx) as $t) {
			self::assertArrayNotHasKey((string) $t->key, $tags, 'one tag per key');
			$tags[(string) $t->key] = $t;
		}
		return [$tags, $ctx];
	}

	public function testTitleIsExactCanonicalIsOwnCleanUrl(): void
	{
		[$tags, $ctx] = $this->head(self::doc(['seo' => ['title' => '  Велопрокат   в центре Примера — очень длинный заголовок, который никто не обрезает ', 'description' => 'Описание']]));
		self::assertSame('Велопрокат в центре Примера — очень длинный заголовок, который никто не обрезает', $tags['title']->content, 'no site name, nothing cut');
		self::assertSame(self::URL, $tags['link:canonical']->attrs['href']);
		self::assertSame('index, follow', $tags['meta:name=robots']->attrs['content']);
		self::assertSame([], $ctx->headers(), 'no X-Robots-Tag for an ordinary indexable page');
		self::assertSame(self::URL, $tags['meta:property=og:url']->attrs['content']);
		self::assertSame('website', $tags['meta:property=og:type']->attrs['content']);
		self::assertSame('ru_RU', $tags['meta:property=og:locale']->attrs['content']);
		self::assertSame('Example Travel', $tags['meta:property=og:site_name']->attrs['content']);
		self::assertSame('summary', $tags['meta:name=twitter:card']->attrs['content']);
		self::assertSame('Описание', $tags['meta:name=twitter:description']->attrs['content']);

		$m = $this->model(self::doc(['seo' => ['title' => 'T']], [], ['seo.title_suffix' => ' — Example Travel']));
		self::assertSame('T — Example Travel', $m['page']['title'], 'the suffix only by the setting');
	}

	public function testCanonicalOverrideStripsMarketingParameters(): void
	{
		$m = $this->model(self::doc(['seo' => ['canonical' => '/other?utm_source=a&id=5&gclid=x&trl_preview=1#top']]));
		self::assertSame('http://example.test/other/?id=5', $m['page']['canonical']);
		self::assertFalse($m['page']['canonical_self']);
		self::assertContains('trl_seo_canonical_params', self::codes($m['page']['issues']));

		$this->routes->urls['lnd_00000000000000000000000002'] = 'http://example.test/main/';
		$m = $this->model(self::doc(['seo' => ['canonical' => ['landing_id' => 'lnd_00000000000000000000000002']]]));
		self::assertSame('http://example.test/main/', $m['page']['canonical']);

		$m = $this->model(self::doc(['seo' => ['canonical' => 'ftp://x']]));
		self::assertSame(self::URL, $m['page']['canonical']);
		self::assertContains('trl_seo_canonical_invalid', self::codes($m['page']['issues']));

		$own = $this->c->get(PageSeoBuilder::class)->ownUrl([], new \AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput(RenderContext::PUBLIC, null, null, null, 'http://example.test/bike-rental/?utm_source=x'));
		self::assertSame(self::URL, $own, 'the default canonical has no parameters at all');
	}

	public function testRobotsHeadersAndPreview(): void
	{
		[$tags, $ctx] = $this->head(self::doc(['seo' => ['robots' => ['max-image-preview:large', 'noindex', 'bogus', 'unavailable_after: 2027-01-01, index', 'unavailable_after: 2027-01-01T00:00:00+07:00']]], [], ['seo.index' => false]));
		self::assertSame('noindex, follow, max-image-preview:large, unavailable_after: 2027-01-01t00:00:00+07:00', $tags['meta:name=robots']->attrs['content']);
		self::assertSame(['x-robots-tag' => 'noindex, follow, max-image-preview:large, unavailable_after: 2027-01-01t00:00:00+07:00'], $ctx->headers());
		self::assertSame(3, count(array_filter(self::codes($ctx->issues()), static fn (string $c): bool => $c === 'trl_seo_robots_directive')), 'index, an unknown directive, a date with an injected ", index"');

		[, $ctx] = $this->head(self::doc(['indexing' => ['headers' => ['x_robots_tag' => 'always']]]));
		self::assertSame('index, follow', $ctx->headers()['x-robots-tag']);

		[$tags, $ctx] = $this->head(self::doc(['seo' => ['meta' => [['name' => 'robots', 'content' => 'index']]]]), RenderContext::PREVIEW);
		self::assertArrayNotHasKey('meta:name=robots', $tags, 'a preview: robots belongs to Lifecycle\'s PreviewHead');
		self::assertArrayNotHasKey('x-robots-tag', $ctx->headers());
		self::assertContains('trl_seo_meta_duplicate', self::codes($ctx->issues()), 'nor can the agent add one');
	}

	public function testOpenGraphImagesDatesAuthorAndExtraMeta(): void
	{
		[$tags, $ctx] = $this->head(self::doc(['seo' => [
			'title' => 'T', 'description' => 'D', 'og' => ['type' => 'article', 'image' => ['attachment' => 7]],
			'twitter' => ['image_alt' => 'Минивэн'], 'published_at' => '2026-12-01T10:00:00+07:00', 'author' => ['name' => 'Mike', 'url' => '/team/mike/'],
			'meta' => [['name' => 'yandex-verification', 'content' => 'abc'], ['name' => 'description', 'content' => 'dup'], ['http_equiv' => 'x-ua-compatible', 'content' => 'IE=edge'],
				['name' => 'og:title', 'content' => 'dup through name'], ['property' => 'og:video', 'content' => '/media/v.mp4'], ['name' => 'yandex-verification', 'content' => 'again']],
		]]));
		self::assertSame('http://example.test/uploads/7-1200.jpg', $tags['meta:property=og:image']->attrs['content']);
		self::assertSame('600', $tags['meta:property=og:image:height']->attrs['content']);
		self::assertSame('Alt 7', $tags['meta:property=og:image:alt']->attrs['content']);
		self::assertSame([7, ['width' => 1200]], $this->media->calls[0], 'a variant of the media module');
		self::assertSame('summary_large_image', $tags['meta:name=twitter:card']->attrs['content']);
		self::assertSame('http://example.test/uploads/7-1200.jpg', $tags['meta:name=twitter:image']->attrs['content']);
		self::assertSame('Минивэн', $tags['meta:name=twitter:image:alt']->attrs['content'], 'image_alt also with the og:image fallback');
		self::assertSame('T', $tags['meta:property=og:title']->attrs['content']);
		self::assertArrayNotHasKey('meta:name=og:title', $tags, 'the same tag through name is a duplicate');
		self::assertSame('http://example.test/media/v.mp4', $tags['meta:property=og:video']->attrs['content'], 'absolute URLs in metadata');
		self::assertSame('abc', $tags['meta:name=yandex-verification']->attrs['content'], 'the first of two additional copies');
		self::assertSame('2026-12-01T10:00:00+07:00', $tags['meta:property=article:published_time']->attrs['content']);
		self::assertSame('http://example.test/team/mike/', $tags['meta:property=article:author']->attrs['content'], 'absolute URLs in metadata');
		self::assertSame('Mike', $tags['meta:name=author']->attrs['content']);
		self::assertSame('abc', $tags['meta:name=yandex-verification']->attrs['content']);
		self::assertArrayHasKey('meta:http-equiv=x-ua-compatible', $tags);
		self::assertSame('D', $tags['meta:name=description']->attrs['content'], 'the field wins, the extra copy is left out');
		self::assertSame(3, count(array_filter(self::codes($ctx->issues()), static fn (string $c): bool => $c === 'trl_seo_meta_duplicate')));
		self::assertArrayHasKey('jsonld', $tags);
	}

	public function testHreflangFromTheLanguageGroup(): void
	{
		add_filter(Hooks::LANG_ALTERNATES, static fn (array $v, string $id, array $o): array => $o['indexable_only'] ? [
			['landing_id' => self::LANDING, 'hreflang' => 'ru-TH', 'url' => self::URL, 'current' => true],
			['landing_id' => 'lnd_00000000000000000000000002', 'hreflang' => 'en', 'url' => 'http://example.test/en/bike-rental/', 'current' => false],
			['landing_id' => self::LANDING, 'hreflang' => 'x-default', 'url' => self::URL, 'current' => true],
		] : [], 10, 3);
		[$tags] = $this->head(self::doc());
		self::assertSame('http://example.test/en/bike-rental/', $tags['link:alternate:en']->attrs['href']);
		self::assertSame(self::URL, $tags['link:alternate:x-default']->attrs['href']);
		self::assertSame('ru-TH', $tags['link:alternate:ru-th']->attrs['hreflang']);

		[$tags] = $this->head(self::doc(['seo' => ['canonical' => '/other/']]));
		self::assertArrayNotHasKey('link:alternate:en', $tags, 'no hreflang for a page canonical to another URL');
		[$tags] = $this->head(self::doc([], [], ['seo.index' => false]));
		self::assertArrayNotHasKey('link:alternate:en', $tags, 'no hreflang for a noindex page');
	}

	public function testMissingTitleAndPublicUrl(): void
	{
		[$tags] = $this->head(self::doc(['route' => []]));
		self::assertArrayNotHasKey('title', $tags, 'the internal name (meta.name "Bike rental") is never shown');
		$m = $this->model(self::doc(['route' => []]));
		self::assertContains('trl_seo_title_missing', self::codes($m['page']['issues']));
		$ctx = new RenderContext(new \AsiaDevTeam\LandingBuilder\Core\Render\ComputedState(self::doc(['route' => []])), new \AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions(RenderContext::API, 'lnd_00000000000000000000000009'), $this->c);
		$m = $this->c->get(SeoPage::class)->forContext($ctx);
		self::assertNull($m['page']['canonical']);
		self::assertContains('trl_seo_no_public_url', self::codes($m['page']['issues']));
	}
}
