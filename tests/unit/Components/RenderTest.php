<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Render\BodyRenderer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

#[CoversClass(BodyRenderer::class)]
#[CoversClass(Kit::class)]
final class RenderTest extends ComponentsTestCase
{
	private function one(array $node, string $mode = RenderContext::API, string $publicUrl = ''): array
	{
		$node += ['id' => 'n'];
		[$html, $ctx] = $this->renderBody($this->doc([$node], [$node['id']]), $mode, $publicUrl);
		self::assertSame(1, preg_match('#^<div class="trl-n-root trl-c-page"[^>]*>(.*)</div>$#s', $html, $m), $html);
		return [$m[1], $ctx];
	}

	public function testHeadingLevelIsIndependentAndTextIsEscaped(): void
	{
		[$h] = $this->one(['type' => 'heading', 'props' => ['level' => 1], 'tag' => 'h3', 'content' => ['text' => 'Цена < 5 & "акция" &amp;']]);
		self::assertSame('<h1 class="trl-n-n trl-c-heading">Цена &lt; 5 &amp; &quot;акция&quot; &amp;amp;</h1>', $h);
		[$h] = $this->one(['type' => 'heading', 'tag' => 'h4', 'content' => ['html' => '<em>A</em><script>x</script>']]);
		self::assertSame('<h4 class="trl-n-n trl-c-heading"><em>A</em></h4>', $h);
	}

	public function testTextKeepsLineBreaksAndNeverTruncates(): void
	{
		$long = str_repeat('слово ', 3000);
		[$h] = $this->one(['type' => 'text', 'content' => ['text' => "a\nb " . $long]]);
		self::assertStringContainsString('a<br>b ', $h);
		self::assertStringContainsString(trim($long), $h);
		[$h] = $this->one(['type' => 'text', 'tag' => 'time', 'content' => ['text' => '2 ноября', 'datetime' => '2026-11-02']]);
		self::assertSame('<time class="trl-n-n trl-c-text" datetime="2026-11-02">2 ноября</time>', $h);
	}

	public function testAttributesClassesAnchorAndClientCore(): void
	{
		[$h] = $this->one([
			'type' => 'section', 'anchor' => 'prices', 'role' => 'x', 'classes' => ['promo', 'trl-hack'],
			'attrs' => ['aria-label' => 'Цены', 'data-x' => 1, 'onclick' => 'evil()', 'style' => 'color:red', 'data-trl-actions' => 'x', 'tabindex' => 0, 'hidden' => false],
			'actions' => ['act_call', 'bad id'], 'events' => ['evt_view'],
		]);
		self::assertSame('<section id="prices" class="trl-n-n trl-c-section trl-r-x promo" data-trl-node="n" data-trl-actions="act_call" data-trl-events="evt_view" aria-label="Цены" data-x="1" tabindex="0"></section>', $h);
	}

	public function testHiddenNodesAreNotRendered(): void
	{
		[$h] = $this->one(['type' => 'section', 'visibility' => ['hidden' => true]]);
		self::assertSame('', $h);
		[$h] = $this->one(['type' => 'section', 'visibility' => ['bp' => ['md' => false]]]);
		self::assertSame('<section class="trl-n-n trl-c-section"></section>', $h, 'breakpoint visibility is compiled by the style module');
	}

	public function testActionAttributesFromTheActionsModule(): void
	{
		add_filter(Kit::ACTION_FILTER, static function (array $a, array $node): array {
			return $a + ['href' => 'https://wa.me/15550100?text=Hi', 'target' => '_blank', 'data-trl-action' => 'act_wa', 'onclick' => 'x', 'command' => 'evil'];
		}, 10, 2);
		[$h] = $this->one(['type' => 'link', 'content' => ['text' => 'WhatsApp'], 'actions' => ['act_wa']]);
		self::assertSame('<a class="trl-n-n trl-c-link" data-trl-node="n" data-trl-actions="act_wa" href="https://wa.me/15550100?text=Hi" target="_blank" rel="noopener" data-trl-action="act_wa">WhatsApp <span class="trl-sr-only">(откроется в новой вкладке)</span></a>', $h);
	}

	public function testActionReferrerPolicyIsDroppedInPreview(): void
	{
		add_filter(Kit::ACTION_FILTER, static function (array $a): array {
			return $a + ['href' => 'https://example.org/', 'referrerpolicy' => 'unsafe-url'];
		});
		$node = ['type' => 'link', 'content' => ['text' => 'Go'], 'actions' => ['act_go']];
		[$h] = $this->one($node);
		self::assertStringContainsString('referrerpolicy="unsafe-url"', $h);
		[$h] = $this->one($node, RenderContext::PREVIEW);
		self::assertStringNotContainsString('referrerpolicy', $h, 'the preview token must not leave in a Referer');
		self::assertStringContainsString('href="https://example.org/"', $h);
	}

	public function testLinkAndButton(): void
	{
		[$h] = $this->one(['type' => 'link', 'content' => ['text' => 'Цены', 'href' => '/landing/'], 'props' => ['rel' => ['nofollow']]], RenderContext::API, 'https://example.test/landing/');
		self::assertSame('<a class="trl-n-n trl-c-link" href="/landing/" rel="nofollow" aria-current="page">Цены</a>', $h);
		[$h] = $this->one(['type' => 'link', 'content' => ['text' => 'x', 'href' => 'javascript:alert(1)']]);
		self::assertStringNotContainsString('javascript', $h);
		[$h] = $this->one(['type' => 'button', 'content' => ['text' => 'Заказать', 'href' => 'tel:+15550100']]);
		self::assertSame('<a class="trl-n-n trl-c-button trl-button" href="tel:+15550100">Заказать</a>', $h);
		[$h] = $this->one(['type' => 'button', 'content' => ['label' => 'Скопировать'], 'props' => ['copy' => '+1 555 0100'], 'children' => []]);
		self::assertSame('<button class="trl-n-n trl-c-button trl-button" type="button" aria-label="Скопировать" data-trl-copy="+1 555 0100"></button>', $h);
	}

	public function testButtonOpensModal(): void
	{
		$doc = $this->doc([
			['id' => 'b', 'type' => 'button', 'content' => ['text' => 'Open'], 'props' => ['opens' => 'm']],
			['id' => 'm', 'type' => 'modal', 'children' => ['mt']],
			['id' => 'mt', 'type' => 'heading', 'role' => 'title', 'parent' => 'm', 'content' => ['text' => 'T']],
		], ['b', 'm']);
		[$h, $ctx] = $this->renderBody($doc);
		self::assertStringContainsString('<button class="trl-n-b trl-c-button trl-button" type="button" aria-haspopup="dialog" aria-controls="trl-m" commandfor="trl-m" command="show-modal" data-trl-modal-open="trl-m">Open</button>', $h);
		self::assertStringContainsString('<dialog id="trl-m" class="trl-n-m trl-c-modal" data-trl-node="m" data-trl-close-backdrop="true" data-trl-behavior="modal" aria-labelledby="trl-mt">', $h);
		self::assertStringContainsString('<h2 id="trl-mt" class="trl-n-mt trl-c-heading trl-r-title">T</h2>', $h);
		self::assertSame(['behaviors' => ['modal'], 'i18n' => $ctx->scripts()['components']['i18n']], $ctx->scripts()['components']);
	}

	public function testImageFallbackWithoutMediaModule(): void
	{
		[$h] = $this->one(['type' => 'image', 'content' => ['media' => ['attachment' => 101]]]);
		self::assertSame('<img class="trl-n-n trl-c-image" src="https://example.test/wp-content/uploads/a.jpg" alt="Library alt" width="1200" height="800" loading="lazy" decoding="async">', $h);
		[$h] = $this->one(['type' => 'image', 'content' => ['media' => ['attachment' => 102], 'alt' => 'Минивэн', 'caption' => 'Подпись'], 'props' => ['priority' => true]]);
		self::assertSame('<figure class="trl-n-n trl-c-image"><img class="trl-image__img" src="https://example.test/wp-content/uploads/b.jpg" alt="Минивэн" width="800" height="800" loading="eager" fetchpriority="high"><figcaption>Подпись</figcaption></figure>', $h);
		[$h, $ctx] = $this->one(['type' => 'image', 'content' => ['media' => ['attachment' => 999]]]);
		self::assertSame('', $h);
		self::assertSame('trl_components_media_missing', self::issues($ctx)[0]['code']);
	}

	public function testIconsAndSvg(): void
	{
		[$h, $ctx] = $this->one(['type' => 'icon', 'content' => ['name' => 'phone']]);
		self::assertStringStartsWith('<svg class="trl-icon trl-n-n trl-c-icon" viewBox="0 0 24 24"', $h);
		self::assertStringContainsString('aria-hidden="true" focusable="false"', $h);
		self::assertStringContainsString(':where(.trl-icon){', $this->headCss($ctx));
		[$h] = $this->one(['type' => 'svg', 'content' => ['svg' => '<svg viewBox="0 0 2 2"><defs><linearGradient id="g"/></defs><rect fill="url(#g)" onclick="x"/></svg>'], 'props' => ['label' => 'Знак']]);
		self::assertSame('<svg viewBox="0 0 2 2" class="trl-n-n trl-c-svg trl-svg" role="img" aria-label="Знак"><defs><linearGradient id="trl-n-g"/></defs><rect fill="url(#trl-n-g)"/></svg>', $h);
	}

	public function testVideoFacadeIframeAndFile(): void
	{
		[$h, $ctx] = $this->one(['type' => 'video', 'content' => ['url' => 'https://youtu.be/aqz-KE-bpKQ', 'title' => 'Как найти']]);
		self::assertStringStartsWith('<div class="trl-n-n trl-c-video trl-embed trl-ar-16-9 trl-video"><a class="trl-embed__facade" href="https://www.youtube.com/watch?v=aqz-KE-bpKQ" aria-label="Смотреть видео: Как найти"', $h);
		self::assertSame(['embed'], $ctx->scripts()['components']['behaviors']);
		[$h] = $this->one(['type' => 'video', 'content' => ['url' => 'https://vimeo.com/76979871', 'title' => 'V'], 'props' => ['facade' => false, 'aspect_ratio' => '4/3']]);
		self::assertStringContainsString('trl-ar-4-3', $h);
		self::assertStringContainsString('<iframe src="https://player.vimeo.com/video/76979871?dnt=1" title="V" loading="lazy"', $h);
		[$h] = $this->one(['type' => 'video', 'content' => ['media' => ['attachment' => 201], 'title' => 'Файл', 'tracks' => [['media' => ['attachment' => 202], 'srclang' => 'ru', 'label' => 'Русские', 'default' => true]]]]);
		self::assertStringContainsString('<video controls playsinline preload="metadata" aria-label="Файл" class="trl-video__file"><source src="https://example.test/wp-content/uploads/v.mp4" type="video/mp4"><track src="https://example.test/wp-content/uploads/v.vtt" kind="captions" srclang="ru" label="Русские" default>', $h);
	}

	public function testMapAndEmbed(): void
	{
		[$h] = $this->one(['type' => 'map', 'content' => ['provider' => 'yandex_maps', 'lat' => 8.11, 'lng' => 98.31, 'zoom' => 12, 'title' => 'Пункт проката']]);
		self::assertStringContainsString('<iframe src="https://yandex.ru/map-widget/v1/?ll=98.31%2C8.11&amp;z=12&amp;pt=98.31%2C8.11%2Cpm2rdm" title="Пункт проката" loading="lazy"', $h);
		self::assertStringContainsString('<a class="trl-map__open" href="https://yandex.ru/maps/?ll=98.31%2C8.11&amp;z=12&amp;pt=98.31%2C8.11%2Cpm2rdm" target="_blank" rel="noopener">Открыть карту', $h);
		[$h, $ctx] = $this->one(['type' => 'embed', 'content' => ['url' => 'https://evil.test/x', 'title' => 'x']]);
		self::assertSame('', $h);
		self::assertSame('trl_components_embed_not_allowed', self::issues($ctx)[0]['code']);
	}

	public function testTableListQuoteDividerHtml(): void
	{
		[$h] = $this->one(['type' => 'table', 'content' => ['caption' => 'Тарифы', 'head' => [['Авто', 'Цена']], 'body' => [['Седан', ['text' => '900', 'colspan' => 2]]]], 'props' => ['row_headers' => true]]);
		self::assertSame('<div class="trl-n-n trl-c-table trl-scroll-x" role="region" tabindex="0" aria-label="Тарифы"><table class="trl-table"><caption>Тарифы</caption><thead><tr><th scope="col">Авто</th><th scope="col">Цена</th></tr></thead><tbody><tr><th scope="row">Седан</th><td colspan="2">900</td></tr></tbody></table></div>', $h);
		$doc = $this->doc([['id' => 'l', 'type' => 'list', 'tag' => 'ol', 'props' => ['start' => 3], 'content' => ['items' => ['a', ['html' => '<b>b</b>']]], 'children' => ['li']], ['id' => 'li', 'type' => 'text', 'parent' => 'l', 'content' => ['text' => 'c']]], ['l']);
		[$h] = $this->renderBody($doc);
		self::assertStringContainsString('<ol class="trl-n-l trl-c-list" start="3"><li>a</li><li><b>b</b></li><li><p class="trl-n-li trl-c-text">c</p></li></ol>', $h);
		[$h] = $this->one(['type' => 'quote', 'content' => ['text' => 'Отлично', 'author' => 'Анна', 'source' => 'Google', 'cite' => 'https://example.test/r']]);
		self::assertSame('<figure class="trl-n-n trl-c-quote"><blockquote cite="https://example.test/r"><p>Отлично</p></blockquote><figcaption>Анна, <cite>Google</cite></figcaption></figure>', $h);
		[$h] = $this->one(['type' => 'divider', 'props' => ['decorative' => true]]);
		self::assertSame('<hr class="trl-n-n trl-c-divider" aria-hidden="true">', $h);
		[$h] = $this->one(['type' => 'html', 'content' => ['html' => '<details><summary>S</summary><p>x</p></details><iframe></iframe>']]);
		self::assertSame('<div class="trl-n-n trl-c-html"><details><summary>S</summary><p>x</p></details></div>', $h);
	}

	public function testSkipLinkGoesToBodyStartAndTargetsMain(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		[$h, $ctx] = $this->renderBody($doc);
		self::assertStringContainsString('<main id="trl-main" class="trl-n-main trl-c-section"></main>', $h);
		self::assertSame('<a class="trl-skip-link" href="#trl-main">Перейти к содержимому</a>', $ctx->bodySlots()['start']);
		$doc['meta'] = ['lang' => 'en'];
		[, $ctx] = $this->renderBody($doc);
		self::assertStringContainsString('Skip to content', $ctx->bodySlots()['start']);
	}

	public function testI18nOverridesFromDefaultsAndLanding(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$doc['meta'] = ['lang' => 'th'];
		$doc['settings'] = ['components.i18n' => ['th' => ['skip_link' => 'ข้ามไปยังเนื้อหา']]];
		[, $ctx] = $this->renderBody($doc);
		self::assertStringContainsString('ข้ามไปยังเนื้อหา', $ctx->bodySlots()['start']);
	}

	public function testRenderGuardsUnknownTypeAndCycles(): void
	{
		$doc = $this->doc([['id' => 'a', 'type' => 'group', 'children' => ['b']], ['id' => 'b', 'type' => 'group', 'children' => ['a']], ['id' => 'u', 'type' => 'nope']], ['a', 'u']);
		[, $ctx] = $this->renderBody($doc);
		$codes = array_column(self::issues($ctx), 'code');
		self::assertNotSame([], array_intersect(['trl_components_cycle', 'trl_tree_cycle'], $codes), 'cycle reported');
		self::assertContains('trl_components_unknown_type', $codes);
	}

	public function testEveryCompositeExpandsIntoAValidAccessibleTree(): void
	{
		$fix = static function (mixed $v) use (&$fix): mixed {
			if (is_array($v)) {
				foreach ($v as $k => $x) {
					$v[$k] = $k === 'attachment' ? 101 : $fix($x);
				}
			}
			return $v;
		};
		$count = 0;
		foreach ($this->kit()->registry->all() as $id => $type) {
			if (!$type instanceof AbstractComposite) {
				continue;
			}
			$count++;
			$spec = $fix($type->example());
			$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
			$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => $spec]);
			self::assertSame([], self::codes($this->validator()->validate($r['doc']['tree'], $r['doc'])), "{$id}: tree integrity");
			$schema = $this->c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class)->validate('tree', $r['doc']['tree'], '/tree');
			self::assertSame([], self::codes($schema), "{$id}: schema");
			[$html, $ctx] = $this->renderBody($r['doc'], RenderContext::API, 'https://example.test/');
			self::assertSame([], self::issues($ctx), "{$id}: render errors");
			self::assertStringContainsString('trl-c-' . str_replace('_', '-', $id), $html, $id);
		}
		self::assertSame(21, $count, 'all composite types + lang_switcher');
	}

	public function testTabsWiring(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'tabs', 'id' => 't', 'params' => ['label' => 'Тарифы', 'tabs' => [['title' => 'A', 'content' => 'a'], ['title' => 'B', 'content' => 'b']]]]]);
		[$h, $ctx] = $this->renderBody($r['doc']);
		self::assertStringContainsString('role="tablist" aria-label="Тарифы"', $h);
		self::assertStringContainsString('<button id="trl-t-tablist-tab" class="trl-n-t-tablist-tab trl-c-button trl-r-tab trl-button" type="button" role="tab" aria-selected="true" aria-controls="trl-t-panel" tabindex="0">A</button>', $h);
		self::assertStringContainsString('aria-selected="false" aria-controls="trl-t-panel-2" tabindex="-1"', $h);
		self::assertStringContainsString('<div id="trl-t-panel" class="trl-n-t-panel trl-c-group trl-r-panel" role="tabpanel" aria-labelledby="trl-t-tablist-tab" tabindex="0">', $h);
		self::assertStringContainsString('aria-labelledby="trl-t-tablist-tab-2" tabindex="0" hidden="until-found">', $h);
		self::assertStringContainsString('[role=tablist]', $this->headCss($ctx));
	}

	public function testFaqIsNativeDetails(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'faq', 'id' => 'faq', 'params' => ['exclusive' => true, 'items' => [['question' => 'Q?', 'answer' => 'A.'], ['question' => 'Q2?', 'answer_html' => '<p>A2</p>']]]]]);
		[$h] = $this->renderBody($r['doc']);
		self::assertStringContainsString('<details class="trl-n-faq-item trl-c-group trl-r-item" name="trl-faq"><summary class="trl-n-faq-item-summary trl-c-group trl-r-summary"><h3 class="trl-n-faq-item-summary-question trl-c-heading trl-r-question">Q?</h3></summary>', $h);
		self::assertStringContainsString('<div class="trl-n-faq-item-2-answer-answer_text trl-c-rich-text trl-r-answer-text"><p>A2</p></div>', $h);
	}

	public function testSliderNavStickyAttributes(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'slider', 'id' => 's', 'params' => ['label' => 'Авто', 'autoplay' => 5000, 'slides' => [['title' => '1'], ['title' => '2']]]]]);
		$r = $this->ops()->create($r['doc'], ['parent' => 'root', 'index' => 0, 'node' => ['type' => 'nav', 'id' => 'nv', 'params' => ['label' => 'Меню', 'items' => [['text' => 'Цены', 'href' => '#prices']], 'collapse_below' => 'lg']]]);
		$r = $this->ops()->create($r['doc'], ['parent' => 'root', 'node' => ['type' => 'sticky_bar', 'id' => 'sb', 'params' => ['label' => 'Быстро', 'buttons' => [['text' => 'WA', 'href' => 'https://wa.me/1']], 'show_after' => 300]]]);
		[$h, $ctx] = $this->renderBody($r['doc']);
		self::assertStringContainsString('aria-roledescription="карусель" data-trl-autoplay="5000" data-trl-dots="true" data-trl-behavior="slider" aria-label="Авто"', $h);
		// slides of the <ul> track stay list items (axe "list": a <ul> holds only list items)
		self::assertStringContainsString('<li class="trl-n-s-track-slide trl-c-group trl-r-slide" aria-roledescription="слайд" data-trl-slide aria-label="1 из 2">', $h);
		self::assertStringNotContainsString('role="group"', $h);
		self::assertStringContainsString('hidden data-trl-controls', $h);
		self::assertStringContainsString('aria-label="Меню" popovertarget="trl-nv-panel" aria-controls="trl-nv-panel" aria-expanded="false" data-trl-nav-toggle>', $h);
		self::assertStringContainsString('popover="auto" data-trl-nav-panel', $h);
		self::assertStringContainsString('data-trl-sticky="bottom" data-trl-show-after="300" role="region" data-trl-behavior="sticky" aria-label="Быстро"', $h);
		$css = $this->headCss($ctx);
		self::assertStringContainsString('@media (min-width:1024px){.trl-n-nv-toggle{display:none!important}.trl-n-nv-panel[popover]{display:contents!important}}', $css);
		self::assertStringContainsString(':where(.trl-page){padding-bottom:var(--trl-sticky-bottom,4.5rem)}', $css);
		self::assertSame(['nav', 'slider', 'sticky'], $ctx->scripts()['components']['behaviors']);
	}

	public function testSlidesOutsideAListAreGroups(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'slider', 'id' => 's', 'params' => ['slides' => [['title' => '1'], ['title' => '2']]]]]);
		$nodes = &$r['doc']['tree']['nodes'];
		$nodes['s-track']['tag'] = 'div';
		foreach ($nodes as $id => $n) {
			if (($n['role'] ?? null) === 'slide') {
				$nodes[$id]['tag'] = 'div';
				$nodes[$id]['attrs'] = ['role' => 'listitem'];
			}
		}
		unset($nodes);
		[$h] = $this->renderBody($r['doc']);
		self::assertStringContainsString('<div class="trl-n-s-track-slide trl-c-group trl-r-slide" role="group" aria-roledescription="слайд" data-trl-slide aria-label="1 из 2">', $h);
	}

	public function testHeadingsOfCompositesFollowTheContext(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['h1']], ['id' => 'h1', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 1], 'content' => ['text' => 'Велопрокат']]], ['main']);
		$items = [['icon' => 'clock', 'title' => 'Встреча 24/7'], ['icon' => 'car', 'title' => 'Новые авто']];
		// features without a title right after the H1: items are H2, not H3 (Lighthouse heading-order)
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'features', 'id' => 'f', 'params' => ['items' => $items]]]);
		// with its own H2 title: items are H3
		$r = $this->ops()->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'benefits', 'id' => 'b', 'params' => ['title' => 'Почему мы', 'items' => $items]]]);
		// a slider and a faq without a title after the benefits items (H3): stay H3
		$r = $this->ops()->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'slider', 'id' => 's', 'params' => ['slides' => [['title' => 'Седан']]]]]);
		// an explicit deeper level of the agent is limited too; a shallower one is kept
		$r = $this->ops()->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'steps', 'id' => 'st', 'params' => ['title' => 'Как заказать', 'title_level' => 2, 'step_level' => 5, 'steps' => [['title' => 'Напишите']]]]]);
		$r = $this->ops()->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'cards', 'id' => 'c', 'params' => ['title' => 'Направления', 'item_level' => 2, 'items' => [['title' => 'Центр']]]]]);
		[$h] = $this->renderBody($r['doc']);
		preg_match_all('#<h([1-6])[^>]*>([^<]*)</h\1>#u', $h, $m, PREG_SET_ORDER);
		$outline = array_map(static fn (array $x): string => 'h' . $x[1] . ' ' . $x[2], $m);
		self::assertSame(['h1 Велопрокат', 'h2 Встреча 24/7', 'h2 Новые авто', 'h2 Почему мы', 'h3 Встреча 24/7', 'h3 Новые авто', 'h3 Седан', 'h2 Как заказать', 'h3 Напишите', 'h2 Направления', 'h2 Центр'], $outline);
		// the stored data is unchanged
		self::assertSame(3, $r['doc']['tree']['nodes']['f-list-item-item_title']['props']['level'] ?? null);
	}

	public function testStickyBarHasASurfaceBackground(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'root', 'node' => ['type' => 'sticky_bar', 'id' => 'sb', 'params' => ['buttons' => [['text' => 'WA', 'href' => 'https://wa.me/1']]]]]);
		[, $ctx] = $this->renderBody($r['doc']);
		$css = $this->headCss($ctx);
		self::assertStringContainsString(':where(.trl-c-sticky-bar){position:fixed;left:0;right:0;z-index:50;padding-left:env(safe-area-inset-left);padding-right:env(safe-area-inset-right);background:var(--surface,Canvas);color:var(--on-surface,CanvasText);', $css);
		self::assertStringContainsString(':where(.trl-c-sticky-bar[data-trl-sticky=bottom]){bottom:0;padding-bottom:env(safe-area-inset-bottom);box-shadow:0 -1px 0 var(--border,rgb(0 0 0/.12))', $css);
	}

	public function testLangSwitcherFromRoutingAndManual(): void
	{
		add_filter(Hooks::LANG_ALTERNATES, static fn (array $a, string $landingId, array $o): array => $o['indexable_only'] === false ? [
			['landing_id' => 'a', 'lang' => 'ru', 'hreflang' => 'ru', 'url' => 'https://example.test/visa/', 'current' => true],
			['landing_id' => 'b', 'lang' => 'en', 'region' => 'TH', 'hreflang' => 'en-TH', 'url' => 'https://example.test/en/visa/', 'current' => false],
			['hreflang' => 'x-default', 'lang' => 'ru', 'url' => 'https://example.test/visa/'],
		] : [], 10, 3);
		[$h] = $this->one(['type' => 'lang_switcher']);
		self::assertSame('<nav class="trl-n-n trl-c-lang-switcher" aria-label="Язык"><ul class="trl-lang__list"><li><a href="https://example.test/visa/" hreflang="ru" lang="ru" aria-current="page">Русский</a></li><li><a href="https://example.test/en/visa/" hreflang="en-TH" lang="en-TH">English</a></li></ul></nav>', $h);
	}

	public function testLangSwitcherManualDropdown(): void
	{
		[$h] = $this->one(['type' => 'lang_switcher', 'props' => ['display' => 'dropdown'], 'content' => ['labels' => ['en' => 'EN'], 'items' => [['lang' => 'ru', 'href' => '/ru/'], ['lang' => 'en', 'href' => '/en/']]]]);
		self::assertStringContainsString('<details class="trl-lang__dropdown"><summary>Язык <svg', $h, 'no current language known: the label');
		self::assertStringContainsString('<a href="/en/" hreflang="en" lang="en">EN</a>', $h);
	}

	public function testPreviewMarksEveryNode(): void
	{
		[$h] = $this->one(['type' => 'section'], RenderContext::PREVIEW);
		self::assertSame('<section class="trl-n-n trl-c-section" data-trl-node="n"></section>', $h);
	}

	public function testRenderedNodesAndCoreCssForTheStyleModule(): void
	{
		$doc = $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['t', 'h']],
			['id' => 't', 'type' => 'text', 'parent' => 'main', 'content' => ['text' => 'x']],
			['id' => 'h', 'type' => 'text', 'parent' => 'main', 'visibility' => ['hidden' => true]],
		], ['main']);
		[, $ctx] = $this->renderBody($doc);
		$ids = $ctx->get(BodyRenderer::RENDERED_NODES);
		sort($ids);
		self::assertSame(['main', 'root', 't'], $ids);
		$css = $this->headCss($ctx);
		foreach (['.trl-sr-only{', '.trl-skip-link{', '.trl-page [hidden]:not([hidden=until-found]){display:none!important}', ':where(.trl-page) :where(img,video,iframe,svg){max-width:100%}'] as $rule) {
			self::assertStringContainsString($rule, $css);
		}
		self::assertStringNotContainsString('dialog', $css, 'parts of unused components are not printed');
	}
}
