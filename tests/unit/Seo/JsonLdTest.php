<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\AutoGraph;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Entities;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\GraphBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** JSON-LD graph: four modes, project entities, single source of values ($node), automatic nodes without invented values. */
#[CoversClass(GraphBuilder::class)]
#[CoversClass(AutoGraph::class)]
#[CoversClass(Entities::class)]
#[CoversClass(TreeReader::class)]
#[CoversClass(Values::class)]
final class JsonLdTest extends SeoTestCase
{
	private const ORG = 'res_00000000000000000000000001';
	private const CITY = 'res_00000000000000000000000002';

	/** A page with FAQ, pricing, reviews, a video and a gallery as the components module builds them. */
	private static function richNodes(): array
	{
		return [
			'n_h1' => ['type' => 'heading', 'props' => ['level' => 1], 'content' => ['text' => 'Велопрокат']],
			'n_faq' => ['type' => 'faq', 'children' => ['n_i1', 'n_i2']],
			'n_i1' => ['type' => 'group', 'role' => 'item', 'parent' => 'n_faq', 'children' => ['n_q1', 'n_a1']],
			'n_q1' => ['type' => 'heading', 'role' => 'question', 'parent' => 'n_i1', 'content' => ['text' => 'Сколько ждёт водитель?']],
			'n_a1' => ['type' => 'group', 'role' => 'answer', 'parent' => 'n_i1', 'children' => ['n_a1t']],
			'n_a1t' => ['type' => 'text', 'parent' => 'n_a1', 'content' => ['text' => '60 минут бесплатно.']],
			'n_i2' => ['type' => 'group', 'role' => 'item', 'parent' => 'n_faq', 'children' => ['n_q2']],
			'n_q2' => ['type' => 'heading', 'role' => 'question', 'parent' => 'n_i2', 'content' => ['text' => 'Без ответа?']],
			'n_pr' => ['type' => 'pricing', 'children' => ['n_pl1', 'n_pl2', 'n_pl3', 'n_pl4']],
			'n_pl1' => ['type' => 'group', 'role' => 'plan', 'parent' => 'n_pr', 'children' => ['n_nm1', 'n_p1']],
			'n_nm1' => ['type' => 'heading', 'role' => 'name', 'parent' => 'n_pl1', 'content' => ['text' => 'Седан']],
			'n_p1' => ['type' => 'text', 'role' => 'price', 'parent' => 'n_pl1', 'content' => ['text' => '3 900 €']],
			'n_pl2' => ['type' => 'group', 'role' => 'plan', 'parent' => 'n_pr', 'children' => ['n_p2']],
			'n_p2' => ['type' => 'text', 'role' => 'price', 'parent' => 'n_pl2', 'content' => ['text' => '5 500 EUR']],
			'n_pl3' => ['type' => 'group', 'role' => 'plan', 'parent' => 'n_pr', 'children' => ['n_p3']],
			'n_p3' => ['type' => 'text', 'role' => 'price', 'parent' => 'n_pl3', 'content' => ['text' => 'по запросу']],
			'n_pl4' => ['type' => 'group', 'role' => 'plan', 'parent' => 'n_pr', 'children' => ['n_p4']],
			'n_p4' => ['type' => 'text', 'role' => 'price', 'parent' => 'n_pl4', 'content' => ['text' => 'от 7 000 EUR']],
			'n_rv' => ['type' => 'reviews', 'children' => ['n_r1']],
			'n_r1' => ['type' => 'group', 'role' => 'review', 'parent' => 'n_rv', 'children' => ['n_rq', 'n_ra', 'n_rr']],
			'n_rq' => ['type' => 'quote', 'role' => 'quote', 'parent' => 'n_r1', 'content' => ['text' => 'Отлично!']],
			'n_ra' => ['type' => 'text', 'role' => 'author', 'parent' => 'n_r1', 'content' => ['text' => 'Анна, Google']],
			'n_rr' => ['type' => 'text', 'role' => 'rating', 'parent' => 'n_r1', 'content' => ['text' => '★★★★★', 'value' => '5'], 'attrs' => ['data-max' => '5']],
			'n_vid' => ['type' => 'video', 'content' => ['url' => 'https://www.youtube.com/watch?v=x', 'title' => 'Как найти водителя', 'poster' => ['attachment' => 5]]],
			'n_hidden' => ['type' => 'text', 'content' => ['text' => '9 999 €'], 'visibility' => ['hidden' => true]],
		];
	}

	/** @return array<string, array> @id => node */
	private static function byId(array $graph): array
	{
		$out = [];
		foreach ($graph['data']['@graph'] ?? [] as $n) {
			$out[$n['@id'] ?? ('#' . count($out))] = $n;
		}
		return $out;
	}

	public function testAutoModeFromPageDataWithoutInventions(): void
	{
		$snapshot = ['document' => [], 'resources' => [self::ORG => ['type' => 'entity', 'revision' => 1, 'payload' => ['jsonld' => ['@type' => 'TravelAgency', '@id' => '/#org', 'name' => 'Example Travel']]]]];
		$doc = self::doc(['seo' => ['title' => 'Велопрокат', 'description' => 'D', 'og' => ['image' => ['attachment' => 7]], 'author' => 'Mike', 'breadcrumbs' => [['name' => 'Главная', 'path' => '/'], ['name' => 'Велопрокат']]],
			'jsonld' => ['graph' => [], 'entities' => [], 'main_entity' => ['$entity' => self::ORG]]], self::richNodes());
		$g = $this->model($doc, RenderContext::PUBLIC, $snapshot)['graph'];
		self::assertSame('auto', $g['mode']);
		self::assertSame('https://schema.org', $g['data']['@context']);
		$n = self::byId($g);
		$u = self::URL;
		self::assertSame('WebSite', $n['http://example.test/#website']['@type']);
		self::assertSame('Example Travel', $n['http://example.test/#website']['name']);
		self::assertSame(['@id' => $u . '#breadcrumb'], $n[$u . '#webpage']['breadcrumb']);
		self::assertSame('ru-TH', $n[$u . '#webpage']['inLanguage']);
		self::assertSame(['name' => 'Mike'], $n[$u . '#webpage']['author'], 'no guessed @type');
		self::assertSame(['@id' => 'http://example.test/#org'], $n[$u . '#webpage']['mainEntity'], '"/#org" is relative to the site root');
		self::assertSame(['@id' => $u . '#offers-n_pr'], $n['http://example.test/#org']['offers'], 'automatic offers attach to the main entity');
		self::assertSame([['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => 'http://example.test/'], ['@type' => 'ListItem', 'position' => 2, 'name' => 'Велопрокат', 'item' => $u]], $n[$u . '#breadcrumb']['itemListElement']);
		self::assertSame('http://example.test/uploads/7-1200.jpg', $n[$u . '#primaryimage']['contentUrl']);
		self::assertSame([['@type' => 'Question', 'name' => 'Сколько ждёт водитель?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => '60 минут бесплатно.']]], $n[$u . '#faq']['mainEntity'], 'an item without an answer is not marked up');
		self::assertSame(['@type' => 'Offer', '@id' => $u . '#offer-n_pl1', 'price' => 3900, 'priceCurrency' => 'EUR', 'name' => 'Седан', 'url' => $u], $n[$u . '#offer-n_pl1']);
		self::assertSame(5500, $n[$u . '#offer-n_pl2']['price']);
		self::assertArrayNotHasKey($u . '#offer-n_pl3', $n, 'no visible price — no offer');
		self::assertArrayNotHasKey($u . '#offer-n_pl4', $n, 'a range ("от …") — no offer');
		self::assertSame(['lowPrice' => 3900, 'highPrice' => 5500, 'priceCurrency' => 'EUR', 'offerCount' => 2], array_intersect_key($n[$u . '#offers-n_pr'], array_flip(['lowPrice', 'highPrice', 'priceCurrency', 'offerCount'])));
		self::assertSame('Как найти водителя', $n[$u . '#video-n_vid']['name']);
		self::assertSame('http://example.test/uploads/5-2000.jpg', $n[$u . '#video-n_vid']['thumbnailUrl']);
		self::assertArrayNotHasKey('uploadDate', $n[$u . '#video-n_vid'], 'no invented dates');
		self::assertSame(['@type' => 'Person', 'name' => 'Анна'], $n[$u . '#review-n_r1']['author'], 'the source shown after the name is not a part of it');
		$g2 = $this->model(self::doc(['seo' => ['title' => 'T']], self::richNodes()))['graph'];
		$n2 = self::byId($g2);
		self::assertArrayNotHasKey($u . '#review-n_r1', $n2, 'a review needs the reviewed item (main_entity)');
		self::assertArrayNotHasKey($u . '#offers-n_pr', $n2, 'no orphan offers either');
		self::assertArrayNotHasKey($u . '#offer-n_pl1', $n2);
		self::assertContains('trl_seo_jsonld_reviews_unattached', self::codes($g2['issues']));
		self::assertContains('trl_seo_jsonld_offers_unattached', self::codes($g2['issues']));
		foreach ($g['data']['@graph'] as $node) {
			self::assertArrayNotHasKey('aggregateRating', $node, 'ratings are never computed');
		}
	}

	public function testManualCombinedOffAndEntities(): void
	{
		$snapshot = ['document' => [], 'resources' => [
			self::ORG => ['type' => 'entity', 'revision' => 3, 'payload' => ['jsonld' => ['@type' => 'TravelAgency', '@id' => '#org', 'name' => 'Example Travel', 'areaServed' => ['$entity' => self::CITY]]]],
			self::CITY => ['type' => 'entity', 'revision' => 1, 'payload' => ['jsonld' => ['@type' => 'City', 'name' => 'Springfield']]],
		]];
		$jsonld = ['mode' => 'manual', 'entities' => [self::ORG], 'main_entity' => '#svc', 'graph' => [
			['@type' => 'Service', '@id' => '#svc', 'name' => ['$node' => 'n_h1'], 'provider' => ['$entity' => self::ORG], 'offers' => ['@type' => 'Offer', 'price' => ['$node' => 'n_p1', 'as' => 'number'], 'priceCurrency' => 'EUR'],
				'description' => ['$node' => 'n_hidden'], 'image' => ['attachment' => 7], 'alternateName' => ['@value' => 'Bike rental', '@language' => 'en']],
		]];
		$g = $this->model(self::doc(['jsonld' => $jsonld], self::richNodes(), ['seo.jsonld_mode' => 'manual']), RenderContext::PUBLIC, $snapshot)['graph'];
		$n = self::byId($g);
		self::assertCount(3, $n, 'only the graph and the entities: no automatic nodes');
		$svc = $n[self::URL . '#svc'];
		self::assertSame('Велопрокат', $svc['name'], 'the value of the visible node');
		self::assertSame(3900, $svc['offers']['price']);
		self::assertSame(['@id' => 'http://example.test/#org'], $svc['provider']);
		self::assertArrayNotHasKey('description', $svc, 'a hidden node: the property goes too');
		self::assertSame('http://example.test/uploads/7-2000.jpg', $svc['image']);
		self::assertSame(['@value' => 'Bike rental', '@language' => 'en'], $svc['alternateName']);
		self::assertSame(['@id' => 'http://example.test/#' . self::CITY], $n['http://example.test/#org']['areaServed'], 'entities referenced by entities join the graph');
		self::assertSame('Springfield', $n['http://example.test/#' . self::CITY]['name']);
		self::assertArrayHasKey('/jsonld/graph/0/name', $g['linked']);
		self::assertContains('trl_seo_jsonld_node_hidden', self::codes($g['issues']));

		// combined: automatic nodes + the graph, same @id merged with the agent's properties winning
		$jsonld['mode'] = 'combined';
		$jsonld['graph'][] = ['@id' => self::URL . '#webpage', 'name' => 'Своё имя страницы'];
		$g = $this->model(self::doc(['jsonld' => $jsonld, 'seo' => ['title' => 'Велопрокат']], self::richNodes(), ['seo.jsonld_mode' => 'combined']), RenderContext::PUBLIC, $snapshot)['graph'];
		$n = self::byId($g);
		self::assertSame('Своё имя страницы', $n[self::URL . '#webpage']['name']);
		self::assertSame('WebPage', $n[self::URL . '#webpage']['@type']);
		self::assertSame(['@id' => self::URL . '#svc'], $n[self::URL . '#webpage']['mainEntity']);
		self::assertSame(['@id' => self::URL . '#review-n_r1'], $n[self::URL . '#svc']['review'], 'automatic reviews attach to the main entity');
		self::assertSame('Offer', $n[self::URL . '#svc']['offers']['@type'], 'the agent\'s own offers are kept, automatic ones are not forced in');

		$g = $this->model(self::doc(['jsonld' => ['mode' => 'off', 'graph' => [['@type' => 'Thing']]]], self::richNodes(), ['seo.jsonld_mode' => 'off']))['graph'];
		self::assertNull($g['data'], 'off — no structured data at all');
	}

	public function testIntegrityErrors(): void
	{
		$snapshot = ['document' => [], 'resources' => [self::CITY => ['type' => 'variables', 'revision' => 1, 'payload' => []]]];
		$jsonld = ['entities' => [self::ORG, self::CITY], 'graph' => [
			['@type' => 'Service', '@id' => '#a', 'name' => ['$node' => 'n_missing']],
			['@type' => 'Service', '@id' => '#a', 'name' => 'second'],
			['@type' => 'Thing', 'x' => ['$entity' => 'bad']],
		]];
		$g = $this->model(self::doc(['jsonld' => $jsonld], [], ['seo.jsonld_mode' => 'manual']), RenderContext::PUBLIC, $snapshot)['graph'];
		$codes = self::codes($g['issues']);
		self::assertContains('trl_seo_jsonld_node_missing', $codes);
		self::assertContains('trl_seo_jsonld_id_conflict', $codes);
		self::assertSame(3, count(array_filter($codes, static fn (string $c): bool => $c === 'trl_seo_jsonld_entity_missing')), 'missing, not an entity, bad id');
		foreach ($g['issues'] as $i) {
			if (in_array($i['code'], ['trl_seo_jsonld_node_missing', 'trl_seo_jsonld_entity_missing', 'trl_seo_jsonld_id_conflict'], true)) {
				self::assertTrue($i['blocking'], $i['code'] . ' blocks publishing');
			}
		}
	}

	public function testValues(): void
	{
		self::assertSame(['amount' => 3900, 'currency' => 'THB'], Values::price('3 900 ฿'));
		self::assertNull(Values::price('от 3 900 €'), 'a lower bound is not a price');
		self::assertNull(Values::price('1 000–2 000 EUR'), 'a range');
		self::assertNull(Values::price('за 2 ночи — 3 900 €'), 'two numbers');
		self::assertSame(['amount' => 12.5, 'currency' => 'EUR'], Values::price('12,50 EUR'));
		self::assertNull(Values::price('$10')['currency'], 'an ambiguous sign gives no currency');
		self::assertNull(Values::price('10 dollars')['currency']);
		self::assertNull(Values::currency('европейский уровень'), 'whole words only');
		self::assertSame('RUB', Values::currency('500 руб.'));
		self::assertSame('2026-12-01', Values::isoDate('2026-12-01'));
		self::assertNull(Values::isoDate('soon'));
		self::assertNull(Values::isoDate('2026-02-31'));
		self::assertSame('2026-12-10T08:00:00+00:00', Values::isoDate('2026-12-10 08:00:00'), 'no offset — UTC');
	}
}
