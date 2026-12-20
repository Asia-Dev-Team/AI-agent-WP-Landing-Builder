<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Profiles;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Vocabulary;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Seo\Validate\GraphChecks;
use AsiaDevTeam\LandingBuilder\Seo\Validate\PageChecks;
use AsiaDevTeam\LandingBuilder\Seo\Validate\SeoValidator;
use AsiaDevTeam\LandingBuilder\Seo\Validate\VisibleChecks;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** Checks, separately by kind: json, jsonld, vocabulary, integrity, ids, profiles, validity, visible, meta, canonical, hreflang, indexing, sitemap. */
#[CoversClass(SeoValidator::class)]
#[CoversClass(GraphChecks::class)]
#[CoversClass(VisibleChecks::class)]
#[CoversClass(PageChecks::class)]
#[CoversClass(Vocabulary::class)]
#[CoversClass(Profiles::class)]
final class ValidatorTest extends SeoTestCase
{
	/** @return array<string, list<array>> check => issues */
	private function validate(array $doc, string $mode = RenderContext::API, ?array $snapshot = null): array
	{
		$ctx = $this->ctx($doc, $mode, $snapshot);
		$out = [];
		foreach ($this->c->get(SeoValidator::class)->validate($ctx->state, $ctx) as $i) {
			self::assertSame('seo', $i['module']);
			$out[$i['check']][] = $i;
		}
		return $out;
	}

	private static function manual(array $graph, array $nodes = [], array $extra = []): array
	{
		return self::doc(['seo' => ['title' => 'Велопрокат', 'description' => str_repeat('Велопрокат без залога. ', 4)], 'jsonld' => ['mode' => 'manual', 'graph' => $graph] + $extra], $nodes, ['seo.jsonld_mode' => 'manual']);
	}

	public function testVocabularyAvailable(): void
	{
		$v = Vocabulary::default();
		self::assertTrue($v->available());
		self::assertNotSame('', $v->version());
		self::assertTrue($v->isSubtype('TravelAgency', 'LocalBusiness'));
		self::assertContains('ItemAvailability', $v->enumTypes('InStock'));
		self::assertTrue($v->appliesTo('priceCurrency', ['Offer']));
	}

	public function testGraphChecksByKind(): void
	{
		$r = $this->validate(self::manual([
			['@type' => 'Product', '@id' => '#p', 'name' => 'Велопрокат', 'colour' => 'red', 'offers' => ['@type' => 'Offer', 'price' => 3900, 'priceCurrency' => 'EUR', 'availability' => 'in stock', 'priceValidUntil' => '2026-01-01'], 'brand' => ['@type' => 'Place', 'name' => 'x']],
			['@type' => 'Spaceship', '@id' => 'not an iri', 'isRelatedTo' => ['@id' => self::URL . '#nothing'], 'url' => ['@id' => 'https://other.example/x']],
			['@type' => 'FAQPage', 'mainEntity' => [['@type' => 'Question', 'name' => 'Вопрос?']]],
			['name' => 'no type', 'alternateName' => ['@value' => 'x', '@language' => 'русский']],
		], ['n_t' => ['type' => 'text', 'content' => ['text' => 'Цена 3 900 €. Вопрос?']]]));
		$codes = static fn (string $check): array => self::codes($r[$check] ?? []);
		self::assertContains('trl_seo_vocab_property', $codes('vocabulary'), 'colour is not Schema.org');
		self::assertContains('trl_seo_vocab_type', $codes('vocabulary'), 'Spaceship');
		self::assertContains('trl_seo_vocab_range', $codes('vocabulary'), '"in stock" is not an ItemAvailability; Place is not a Brand/Organization');
		self::assertContains('trl_seo_jsonld_id_invalid', $codes('jsonld'));
		self::assertContains('trl_seo_jsonld_type_missing', $codes('jsonld'));
		self::assertContains('trl_seo_jsonld_language', $codes('jsonld'));
		self::assertSame(['trl_seo_jsonld_ref_missing'], $codes('integrity'), 'a reference to this site that nothing defines; another site is fine');
		self::assertTrue($r['integrity'][0]['blocking']);
		self::assertContains('trl_seo_profile_required', $codes('profiles'), 'Question without acceptedAnswer');
		self::assertContains('trl_seo_profile_recommended', $codes('profiles'));
		self::assertContains('trl_seo_jsonld_expired', $codes('validity'), 'priceValidUntil in the past');
		self::assertArrayNotHasKey('visible', $r, '3900 and the question are on the page');
		foreach (['vocabulary', 'profiles', 'validity'] as $check) {
			foreach ($r[$check] as $i) {
				self::assertFalse($i['blocking'], 'recommendations never block');
			}
		}
	}

	public function testProfilesIdsAndReferences(): void
	{
		$r = $this->validate(self::manual([
			['@type' => 'AggregateOffer', '@id' => '#agg', 'lowPrice' => 3900, 'priceCurrency' => 'EUR'],
			['@type' => 'Thing', '@id' => '#a', 'name' => 'one', 'sameAs' => ['@id' => '_:b1'], 'subjectOf' => ['@id' => 'http://example.test/other/#x'], 'x' => ['y' => ['$foo' => 1]]],
			['@type' => 'Thing', 'about' => ['@id' => self::URL . '#a', 'name' => 'two']],
		], ['n' => ['type' => 'text', 'content' => ['text' => '3 900']]]));
		$profiles = array_map(static fn (array $i): string => $i['message'], $r['profiles'] ?? []);
		self::assertSame([], array_values(array_filter($profiles, static fn (string $m): bool => str_contains($m, 'price|priceSpecification'))), 'AggregateOffer is not checked as an Offer');
		self::assertContains('trl_seo_jsonld_id_conflict', self::codes($r['ids']), 'one @id with different properties, top level and nested alike');
		self::assertSame(['trl_seo_jsonld_ref_missing', 'trl_seo_jsonld_ref_external'], self::codes($r['integrity']), 'a dangling blank node; another page — a warning');
		self::assertContains('trl_seo_jsonld_unresolved', self::codes($r['jsonld']), '"$…" deep in a value');
	}

	public function testJsonAndContext(): void
	{
		$r = $this->validate(self::manual([['@type' => 'Thing', 'x' => NAN]]));
		self::assertSame(['trl_seo_json_invalid'], self::codes($r['json']));
		$r = $this->validate(self::manual([['@type' => 'Thing', 'name' => 'x']], [], ['context' => 'https://example.org/vocab']));
		self::assertSame(['trl_seo_jsonld_context'], self::codes($r['jsonld']));
		self::assertArrayNotHasKey('vocabulary', $r);
	}

	public function testVisibleMismatchAndConflictsFilter(): void
	{
		$nodes = ['n_price' => ['type' => 'text', 'content' => ['text' => 'Цена: 3 900 €']]];
		$graph = [['@type' => 'Service', 'offers' => ['@type' => 'Offer', 'price' => 4200, 'priceCurrency' => 'EUR']], ['@type' => 'Service', 'offers' => ['@type' => 'Offer', 'price' => ['$node' => 'n_price', 'as' => 'number'], 'priceCurrency' => 'EUR']],
			['@type' => 'FAQPage', 'mainEntity' => ['@type' => 'Question', 'name' => 'Чего нет на странице?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => '3 900 €']]]];
		$graph[] = ['@type' => 'https://schema.org/Offer', 'price' => 3900, 'priceCurrency' => 'USD'];
		$graph[] = ['@type' => 'Question', 'name' => ['@value' => 'Нет и такого?', '@language' => 'ru']];
		$r = $this->validate(self::manual($graph, $nodes));
		self::assertSame(['/jsonld/graph/0/offers/price', '/jsonld/graph/2/mainEntity/name', '/jsonld/graph/3/priceCurrency', '/jsonld/graph/4/name'], array_column($r['visible'], 'path'), 'the linked price matches by construction; IRI types and language values are checked too');
		self::assertSame(4200, $r['visible'][0]['json_value']);

		(new SeoModule())->boot($this->c);
		$conflicts = apply_filters(Hooks::EXPIRY_CONFLICTS, [], ['id' => self::LANDING, 'project_id' => 'prj_1'], new ComputedState(self::manual($graph, $nodes)));
		self::assertCount(4, $conflicts);
		self::assertSame('jsonld_visible', $conflicts[0]['kind']);
	}

	public function testPageChecks(): void
	{
		$r = $this->validate(self::doc(['seo' => ['title' => str_repeat('Длинный заголовок ', 6)]], [], ['seo.index' => false, 'seo.jsonld_mode' => 'off']));
		self::assertContains('trl_seo_title_length', self::codes($r['meta']));
		self::assertContains('trl_seo_description_missing', self::codes($r['meta']));
		self::assertSame(['trl_seo_noindex'], self::codes($r['indexing']));
		self::assertSame(['trl_seo_sitemap_excluded'], self::codes($r['sitemap']));

		$r = $this->validate(self::doc(['seo' => ['title' => 'T', 'canonical' => 'https://other.example/x']], [], ['seo.jsonld_mode' => 'off']));
		self::assertSame(['trl_seo_canonical_other', 'trl_seo_canonical_external'], self::codes($r['canonical']));

		// hreflang: the English version does not list this page back; no x-default
		add_filter(Hooks::LANG_ALTERNATES, static fn (array $v, string $id): array => $id === self::LANDING ? [
			['landing_id' => self::LANDING, 'hreflang' => 'ru-TH', 'url' => self::URL, 'current' => true],
			['landing_id' => 'lnd_00000000000000000000000002', 'hreflang' => 'en', 'url' => 'http://example.test/en/', 'current' => false],
		] : [['landing_id' => 'lnd_00000000000000000000000002', 'hreflang' => 'en', 'url' => 'http://example.test/en/', 'current' => true]], 10, 2);
		$r = $this->validate(self::doc(['seo' => ['title' => 'T']], [], ['seo.jsonld_mode' => 'off']));
		self::assertSame(['trl_seo_hreflang_not_reciprocal', 'trl_seo_hreflang_x_default'], self::codes($r['hreflang']));

		// a version being published (the first time): the file is rebuilt after the answer — no warning
		$snapshot = ['document' => [], 'resources' => []];
		$r = $this->validate(self::doc(['seo' => ['title' => 'T']], [], ['seo.jsonld_mode' => 'off']), RenderContext::PUBLIC, $snapshot);
		self::assertSame(['trl_seo_sitemap_included'], self::codes($r['sitemap']));
		// the version the site serves: is it really in the sitemap file
		$this->landings->add(['id' => self::LANDING, 'status' => 'published', 'published_version_id' => 'ver_1']);
		$r = $this->validate(self::doc(['seo' => ['title' => 'T']], [], ['seo.jsonld_mode' => 'off']), RenderContext::PUBLIC, $snapshot);
		self::assertSame(['trl_seo_sitemap_missing'], self::codes($r['sitemap']));
		file_put_contents($this->root . '/landings-sitemap.xml', "<urlset>\n<url><loc>" . self::URL . "</loc></url>\n</urlset>\n");
		$r = $this->validate(self::doc(['seo' => ['title' => 'T']], [], ['seo.jsonld_mode' => 'off']), RenderContext::PUBLIC, $snapshot);
		self::assertArrayNotHasKey('sitemap', $r);

		self::assertSame([], $this->validate(self::doc(), RenderContext::PREVIEW)['meta'] ?? [], 'a preview is not checked for SEO');
	}
}
