<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Data\TemplateParts;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

final class TemplateStoreTest extends StoreTestCase
{
	public function testTemplateFromLandingKeepsTheChosenParts(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'Hero layout', 'parts' => ['structure', 'content'], 'note' => 'reuse']);

		self::assertTrue(Ids::isValid($t['id'], 'tpl'));
		self::assertSame('Hero layout · ' . $t['id'], $t['title']);
		self::assertSame($p['id'], $t['project_id']);
		self::assertSame(['structure', 'content'], $t['parts']);
		self::assertSame(['landing_id' => $l['id'], 'project_id' => $p['id'], 'landing_revision' => 1], $t['source']);
		$doc = $t['payload']['document'];
		self::assertArrayNotHasKey('seo', $doc);
		self::assertArrayNotHasKey('route', $doc);
		self::assertSame('Bike rental', $doc['tree']['nodes']['hero-title']['content']['text']);
		self::assertArrayNotHasKey('style', $doc['tree']['nodes']['hero-title']);
		self::assertArrayNotHasKey('image', $doc['tree']['nodes']['hero-img']['content'], 'media not chosen');
		self::assertSame(['/tree/nodes/hero-img/content/image'], array_column($t['dropped'], 'path'));
		self::assertSame('reuse', $this->audit('create')[2]['note']);
	}

	public function testWithoutMediaPartRequiredMediaStaysAndTheTemplateStaysValid(): void
	{
		// like content.media of a real image: the node is invalid without its media reference
		add_filter(Hooks::VALIDATE_DOCUMENT, static function (mixed $errors, mixed $doc): array {
			$errors = is_array($errors) ? $errors : [];
			$img = is_array($doc) ? ($doc['tree']['nodes']['hero-img'] ?? null) : null;
			if (is_array($img) && !isset($img['content']['image'])) {
				$errors[] = Errors::item('trl_validation_failed', 'Missing required property "image".', '/tree/nodes/hero-img/content/image', null, 'required');
			}
			return $errors;
		}, 10, 2);
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());

		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'No media', 'parts' => ['structure', 'content', 'seo']]);
		self::assertSame(['attachment' => 55, 'alt' => 'Car'], $t['payload']['document']['tree']['nodes']['hero-img']['content']['image'], 'required: kept');
		self::assertArrayNotHasKey('image', $t['payload']['document']['seo']['og'], 'optional: removed');
		self::assertSame(['/seo/canonical', '/seo/og/image'], array_column($t['dropped'], 'path'));

		$t2 = $this->templates()->patch($t['id'], ['name' => 'No media 2'], false, 1);
		self::assertSame(2, $t2['revision']);
		self::assertSame(55, $t2['payload']['document']['tree']['nodes']['hero-img']['content']['image']['attachment']);

		$imported = $this->templates()->import(json_decode((string) json_encode($this->templates()->export($t['id'])), true));
		self::assertEquals($t2['payload'], $imported['payload']);

		$new = $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'From no-media']);
		self::assertSame(55, $new['document']['tree']['nodes']['hero-img']['content']['image']['attachment']);
		self::assertNotContains('/tree/nodes/hero-img/content/image', array_column($new['dropped'], 'path'));
	}

	public function testWithoutMediaPartAnIconKeepsItsMediaAndTheLandingIsCreated(): void
	{
		// like a real icon: content needs at least one property (name or media)
		add_filter(Hooks::VALIDATE_DOCUMENT, static function (mixed $errors, mixed $doc): array {
			$errors = is_array($errors) ? $errors : [];
			$badge = is_array($doc) ? ($doc['tree']['nodes']['badge'] ?? null) : null;
			if (is_array($badge) && ($badge['content'] ?? []) === []) {
				$errors[] = Errors::item('trl_validation_failed', 'Object must have at least 1 properties, 0 found', '/tree/nodes/badge/content', null, 'minProperties');
			}
			return $errors;
		}, 10, 2);
		$p = $this->project();
		$doc = self::sampleDocument();
		$doc['tree']['nodes']['root']['children'][] = 'badge';
		$doc['tree']['nodes']['badge'] = ['type' => 'icon', 'parent' => 'root', 'content' => ['media' => ['attachment' => 57]], 'children' => []];
		$l = $this->landing($p['id'], $doc);

		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'Icon', 'parts' => ['structure', 'content', 'styles', 'seo', 'actions']]);
		self::assertSame(['media' => ['attachment' => 57]], $t['payload']['document']['tree']['nodes']['badge']['content']);
		self::assertNotContains('/tree/nodes/badge/content/media', array_column($t['dropped'], 'path'));
		self::assertContains('/tree/nodes/hero-img/content/image', array_column($t['dropped'], 'path'), 'not needed: removed');

		$new = $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'From icon', 'overrides' => ['seo' => ['title' => 'X']]]);
		self::assertSame(57, $new['document']['tree']['nodes']['badge']['content']['media']['attachment']);
		$imported = $this->templates()->import(json_decode((string) json_encode($this->templates()->export($t['id'])), true));
		self::assertEquals($t['payload'], $imported['payload']);
	}

	public function testDefaultPartsAndSharedTemplate(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'All', 'project_id' => null]);
		self::assertNull($t['project_id']);
		self::assertSame(TemplateParts::PARTS, $t['parts']);
		self::assertArrayHasKey('integrations', $t['payload']['document']);

		$q = $this->project('Other');
		$e = $this->trl('trl_validation_failed', fn () => $this->templates()->create(['from_landing' => $l['id'], 'name' => 'X', 'project_id' => $q['id']]));
		self::assertSame('project_mismatch', $e->errors[0]['reason']);
		$e = $this->trl('trl_validation_failed', fn () => $this->templates()->create(['name' => 'X']));
		self::assertSame('source_required', $e->errors[0]['reason']);
		$e = $this->trl('trl_validation_failed', fn () => $this->templates()->create(['name' => 'X', 'from_landing' => Ids::new('lnd')]));
		self::assertSame('/from_landing', $e->errors[0]['path']);
	}

	public function testTemplateFromPayloadReportsAndChecks(): void
	{
		$t = $this->templates()->create(['name' => 'Partial', 'parts' => ['seo'], 'payload' => ['document' => ['seo' => ['title' => 'T', 'canonical' => 'https://x/'], 'styles' => ['custom_css' => ''], 'route' => ['path' => '/x/']]]]);
		self::assertNull($t['project_id']);
		self::assertSame(['format_version' => 1, 'seo' => ['title' => 'T']], $t['payload']['document']);
		$reasons = array_column($t['dropped'], 'reason', 'path');
		self::assertSame(['/styles' => 'part_excluded', '/route' => 'not_in_template', '/seo/canonical' => 'never_copied'], $reasons);

		$e = $this->trl('trl_validation_failed', fn () => $this->templates()->create(['name' => 'Bad', 'parts' => ['structure'], 'payload' => ['document' => ['meta' => ['lang' => '!!']]]]));
		self::assertSame('/payload/document/meta/lang', $e->errors[0]['path']);
	}

	public function testLandingFromTemplateWithSelectiveTransfer(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$res = $this->withResources();
		$res->add('res_01jf000000000000000000000a', $p['id']);
		$res->add('res_01jf000000000000000000000b', $q['id']);
		$doc = self::sampleDocument();
		$doc['uses'] = ['resources' => ['res_01jf000000000000000000000a' => ['revision' => 1]]];
		$l = $this->landing($p['id'], $doc);
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'Full', 'project_id' => null]);

		$new = $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $q['id'], 'name' => 'For B', 'parts' => ['structure', 'content', 'styles', 'events', 'integrations'], 'overrides' => ['meta' => ['lang' => 'th'], 'seo' => ['title' => 'From overrides']], 'note' => 'from tpl']);

		self::assertSame([$q['id'], 'draft', 'For B', 'th'], [$new['project_id'], $new['status'], $new['name'], $new['lang']]);
		self::assertSame($t['id'], $new['template_id']);
		$d = $new['document'];
		self::assertSame([], $d['route'], 'public path is never transferred');
		self::assertSame(['title' => 'From overrides'], $d['seo'], 'seo not transferred, overrides applied');
		self::assertSame(['root', 'hero-title', 'hero-img'], array_keys($d['tree']['nodes']), 'node IDs are kept');
		self::assertSame(['base' => ['color' => '#111']], $d['tree']['nodes']['hero-title']['style']);
		self::assertArrayNotHasKey('actions', $d['tree']['nodes']['hero-title'], 'actions part not chosen');
		self::assertSame([], $d['integrations']['connections'], 'connections of another project are dropped');
		self::assertSame([], $d['events']['evt_cta']['recipients']);
		self::assertSame([], $d['uses']['resources'], 'resource of project A dropped');
		$reasons = [];
		foreach ($new['dropped'] as $item) {
			$reasons[$item['path']] = $item['reason'];
		}
		self::assertSame('pin_removed', $reasons['/uses/resources/res_01jf000000000000000000000a/revision']);
		self::assertSame('foreign_resource', $reasons['/uses/resources/res_01jf000000000000000000000a']);
		self::assertSame('foreign_connections', $reasons['/integrations/connections']);
		self::assertSame('create_from_template', $this->audit('create_from_template')[0]['action']);
		self::assertSame('from tpl', $this->audit('create_from_template')[0]['note']);
	}

	public function testLandingFromTemplateOfTheSameProjectKeepsConnections(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'Own']);
		$new = $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'Sibling']);
		self::assertCount(2, $new['document']['integrations']['connections']);
		self::assertSame(55, $new['document']['tree']['nodes']['hero-img']['content']['image']['attachment']);
		self::assertSame(TemplateParts::PARTS, $new['parts']);
		self::assertArrayNotHasKey('canonical', $new['document']['seo']);
	}

	public function testPartsMustBeInTheTemplate(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'S', 'parts' => ['structure']]);
		$e = $this->trl('trl_data_part_not_in_template', fn () => $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'X', 'parts' => ['structure', 'seo']]));
		self::assertSame('/parts/1', $e->errors[0]['path']);
		self::assertSame(['structure'], $e->errors[0]['allowed']);
		$dry = $this->templates()->createLanding(['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'Dry'], true);
		self::assertTrue($dry['dry_run']);
		self::assertSame(1, $this->landings()->query([])['total']);
	}

	public function testExportImportRoundTrip(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'Portable', 'external_id' => 'tpl-1', 'parts' => ['structure', 'content', 'seo']]);
		$export = $this->templates()->export($t['id']);
		self::assertSame(1, $export['template_format']);
		self::assertSame($t['payload'], $export['template']['payload']);
		$bundle = json_decode((string) json_encode($export), true);

		$e = $this->trl('trl_conflict', fn () => $this->templates()->import($bundle));
		self::assertSame('/external_id', $e->errors[0]['path']);

		$imported = $this->templates()->import($bundle + ['external_id' => null, 'project_id' => $p['id']]);
		self::assertNotSame($t['id'], $imported['id']);
		self::assertNull($imported['external_id']);
		self::assertSame($p['id'], $imported['project_id']);
		self::assertEquals($t['payload'], $imported['payload']);
		self::assertSame($t['id'], $imported['source']['imported_from']);
		self::assertSame('import', $this->audit('import')[0]['action']);

		$this->trl('trl_data_template_format', fn () => $this->templates()->import(['template_format' => 2] + $bundle));
		$e = $this->trl('trl_validation_failed', fn () => $this->templates()->import(['template_format' => 1, 'template' => ['name' => 'X']]));
		self::assertNotSame([], array_filter(self::paths($e), static fn (?string $path): bool => str_starts_with((string) $path, '/template')));
	}

	public function testPatchPutDeleteDuplicate(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$t = $this->templates()->create(['from_landing' => $l['id'], 'name' => 'T', 'parts' => ['structure', 'content', 'seo']]);

		$t2 = $this->templates()->patch($t['id'], ['parts' => ['structure', 'content']], false, 1);
		self::assertSame([2, ['structure', 'content']], [$t2['revision'], $t2['parts']]);
		self::assertArrayNotHasKey('seo', $t2['payload']['document'], 'data of a removed part goes');
		self::assertSame(['/seo', '/indexing'], array_column($t2['dropped'], 'path'), 'seo part = seo + indexing');

		$t3 = $this->templates()->patch($t['id'], [['op' => 'replace', 'path' => '/payload/document/tree/nodes/hero-title/content/text', 'value' => 'New']], true, 2);
		self::assertSame('New', $t3['payload']['document']['tree']['nodes']['hero-title']['content']['text']);

		$this->trl('trl_revision_conflict', fn () => $this->templates()->patch($t['id'], ['name' => 'Z'], false, 2));

		$t4 = $this->templates()->replace($t['id'], ['name' => 'Replaced', 'parts' => ['jsonld'], 'payload' => ['document' => ['jsonld' => ['mode' => 'off']]], 'project_id' => null], 3);
		self::assertSame(['Replaced', ['jsonld'], null], [$t4['name'], $t4['parts'], $t4['project_id']]);
		self::assertSame(['format_version' => 1, 'jsonld' => ['mode' => 'off']], $t4['payload']['document']);

		$copy = $this->templates()->duplicate($t['id'], ['project_id' => $p['id']]);
		self::assertSame(['Replaced (copy)', $p['id'], $t['id']], [$copy['name'], $copy['project_id'], $copy['source_id']]);

		$this->trl('trl_revision_conflict', fn () => $this->templates()->delete($t['id'], 1));
		$del = $this->templates()->delete($t['id'], 4);
		self::assertTrue($del['deleted']);
		$this->trl('trl_not_found', fn () => $this->templates()->get($t['id']));
		self::assertSame(1, $this->templates()->list([], null, null, null, 20, 0)['total']);
		self::assertSame([$copy['id']], array_column($this->templates()->list(['project_id' => $p['id']], null, null, null, 20, 0)['items'], 'id'));
		self::assertArrayNotHasKey('payload', $this->templates()->list([], null, null, null, 20, 0)['items'][0]);
	}
}
