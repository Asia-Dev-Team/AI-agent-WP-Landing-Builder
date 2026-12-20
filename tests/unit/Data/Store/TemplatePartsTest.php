<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store;

use AsiaDevTeam\LandingBuilder\Data\TemplateParts;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

final class TemplatePartsTest extends StoreTestCase
{
	public function testStructureAndContentKeepTreeWithoutStyles(): void
	{
		$dropped = [];
		$t = TemplateParts::extract(self::sampleDocument(), ['structure', 'content', 'media'], $dropped);

		self::assertSame(['format_version', 'meta', 'tree'], array_keys($t));
		self::assertSame(['lang' => 'en', 'region' => 'TH', 'dir' => 'ltr', 'locale' => 'en_US'], $t['meta']);
		$title = $t['tree']['nodes']['hero-title'];
		self::assertSame(['text' => 'Bike rental'], $title['content']);
		self::assertArrayNotHasKey('style', $title);
		self::assertArrayNotHasKey('classes', $title);
		self::assertArrayNotHasKey('actions', $title);
		self::assertArrayNotHasKey('events', $title);
		self::assertSame('heading', $title['type']);
		self::assertSame(['attachment' => 55, 'alt' => 'Car'], $t['tree']['nodes']['hero-img']['content']['image']);
		self::assertSame([], $dropped);
	}

	public function testNeverCarriedRouteCanonicalNameLinks(): void
	{
		$doc = self::sampleDocument();
		$doc['meta']['name'] = 'Internal';
		$doc['meta']['title_internal'] = 'X';
		$dropped = [];
		$t = TemplateParts::extract($doc, TemplateParts::PARTS, $dropped);

		self::assertArrayNotHasKey('route', $t);
		self::assertArrayNotHasKey('links', $t);
		self::assertArrayNotHasKey('canonical', $t['seo']);
		self::assertArrayNotHasKey('name', $t['meta']);
		self::assertArrayNotHasKey('title_internal', $t['meta']);
		self::assertSame('Bike rental', $t['seo']['title']);
		self::assertContains(['path' => '/seo/canonical', 'reason' => 'never_copied'], $dropped);
		foreach (['tokens', 'styles', 'variables', 'jsonld', 'actions', 'events', 'integrations', 'indexing'] as $section) {
			self::assertArrayHasKey($section, $t, $section);
		}
	}

	public function testWithoutMediaReferencesAreRemovedEverywhere(): void
	{
		$dropped = [];
		$t = TemplateParts::extract(self::sampleDocument(), ['structure', 'content', 'seo'], $dropped);

		self::assertArrayNotHasKey('image', $t['tree']['nodes']['hero-img']['content']);
		self::assertArrayNotHasKey('image', $t['seo']['og']);
		self::assertContains(['path' => '/tree/nodes/hero-img/content/image', 'reason' => 'part_excluded', 'part' => 'media'], $dropped);
		self::assertContains(['path' => '/seo/og/image', 'reason' => 'part_excluded', 'part' => 'media'], $dropped);
	}

	public function testMediaInListsIsRemovedAndListReindexed(): void
	{
		$dropped = [];
		$out = TemplateParts::stripMedia(['gallery' => [['attachment' => 1], 'keep', ['attachment' => 2, 'alt' => 'x']]], '', $dropped);
		self::assertSame(['gallery' => ['keep']], $out);
		self::assertSame(['/gallery/0', '/gallery/2'], array_column($dropped, 'path'));
	}

	public function testRestoreMediaPutsBackOnlyStrippedReferencesWithExistingParents(): void
	{
		$dropped = [];
		$t = TemplateParts::extract(self::sampleDocument(), ['structure', 'content', 'seo'], $dropped);
		$t = TemplateParts::restoreMedia($t, self::sampleDocument(), ['/tree/nodes/hero-img/content/image', '/tree/nodes/gone/content/image', '/seo/title'], $dropped);

		self::assertSame(['attachment' => 55, 'alt' => 'Car'], $t['tree']['nodes']['hero-img']['content']['image']);
		self::assertArrayNotHasKey('gone', $t['tree']['nodes']);
		self::assertSame('Bike rental', $t['seo']['title']);
		self::assertSame(['/seo/canonical', '/seo/og/image'], array_column($dropped, 'path'));
	}

	public function testRestoreMediaInAListGoesBackToItsSourcePosition(): void
	{
		$src = ['gallery' => [['attachment' => 1], 'keep', ['attachment' => 2], 'last']];
		$dropped = [];
		$out = TemplateParts::stripMedia($src, '', $dropped);
		$out = TemplateParts::restoreMedia($out, $src, ['/gallery/2'], $dropped);
		self::assertSame(['gallery' => ['keep', ['attachment' => 2], 'last']], $out);
		self::assertSame(['/gallery/0'], array_column($dropped, 'path'));
	}

	public function testNodePartsWithoutStructureAreReported(): void
	{
		$dropped = [];
		$t = TemplateParts::extract(self::sampleDocument(), ['content', 'styles', 'media'], $dropped);

		self::assertArrayNotHasKey('tree', $t);
		self::assertArrayHasKey('styles', $t);
		self::assertContains(['path' => '/tree', 'reason' => 'requires_structure', 'part' => 'content'], $dropped);
		self::assertContains(['path' => '/tree', 'reason' => 'requires_structure', 'part' => 'styles'], $dropped);
	}

	public function testUsesTravelsWithAnyPart(): void
	{
		$doc = self::sampleDocument() + ['uses' => ['resources' => ['res_1' => ['revision' => 2]]]];
		$t = TemplateParts::extract($doc, ['jsonld']);
		self::assertSame(['format_version', 'jsonld', 'uses'], array_keys($t));
	}

	public function testModulesCanMapTheirSections(): void
	{
		add_filter('trl_template_sections', static fn (array $map): array => $map + ['expiry' => 'variables']);
		$doc = self::sampleDocument() + ['expiry' => ['to' => '2027-01-01T00:00:00Z']];
		$t = TemplateParts::extract($doc, ['variables']);
		self::assertSame(['to' => '2027-01-01T00:00:00Z'], $t['expiry']);
	}

	public function testApplyMergesMetaAndSkipsUnknownSections(): void
	{
		$base = ['format_version' => 1, 'meta' => ['name' => '', 'lang' => 'ru', 'dir' => 'ltr'], 'seo' => []];
		$dropped = [];
		$doc = TemplateParts::apply($base, ['format_version' => 1, 'meta' => ['lang' => 'en'], 'seo' => ['title' => 'T'], 'alien' => []], static fn (string $s): bool => $s !== 'alien', $dropped);

		self::assertSame(['name' => '', 'lang' => 'en', 'dir' => 'ltr'], $doc['meta']);
		self::assertSame(['title' => 'T'], $doc['seo']);
		self::assertArrayNotHasKey('alien', $doc);
		self::assertSame([['path' => '/alien', 'reason' => 'unknown_section']], $dropped);
	}

	public function testIsMediaRef(): void
	{
		self::assertTrue(TemplateParts::isMediaRef(['attachment' => 5]));
		self::assertFalse(TemplateParts::isMediaRef(['attachment' => '5']));
		self::assertFalse(TemplateParts::isMediaRef([5]));
		self::assertFalse(TemplateParts::isMediaRef([]));
	}
}
