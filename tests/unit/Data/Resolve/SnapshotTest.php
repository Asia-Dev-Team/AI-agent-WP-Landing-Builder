<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Data\Resolve\DependencyService;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Schemas;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Snapshots;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Sources\SnapshotSources;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\MemoryLandingReader;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\MemoryResourceRows;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Self-contained snapshots: VERSION reads only the snapshot; later changes do not leak in. */
#[CoversClass(Snapshots::class)]
#[CoversClass(SnapshotSources::class)]
#[CoversClass(DependencyService::class)]
final class SnapshotTest extends ResolveTestCase
{
	private string $design;
	private string $vars;
	private string $card;
	private string $font;

	protected function setUp(): void
	{
		parent::setUp();
		$this->landings->addProject(self::PRJ, 'Пример', ['ui.radius' => 8]);
		$this->design = self::rid(1);
		$this->vars = self::rid(2);
		$this->card = self::rid(3);
		$this->font = self::rid(4);
		$this->rows->seed($this->design, self::PRJ, 'design', ['tokens' => ['brand' => '#0a0'], 'settings' => ['ui.theme' => 'dark']], 'main', 2);
		$this->rows->seed($this->vars, self::PRJ, 'variables', ['variables' => ['price' => ['type' => 'number', 'value' => 3900], 'hero' => ['type' => 'image', 'value' => ['attachment' => 5]]]], 'prices');
		$this->rows->seed($this->card, self::PRJ, 'component', ['root' => 'c', 'nodes' => ['c' => ['id' => 'c', 'type' => 'group', 'children' => ['t']], 't' => ['id' => 't', 'type' => 'text', 'children' => [], 'content' => ['text' => '{{var.price}} €', 'font' => $this->font]]]], 'card');
		$this->rows->seed($this->font, self::PRJ, 'font', ['family' => 'Inter']);
		$this->landings->addLanding(self::LND, self::PRJ, $this->landingDoc());
	}

	private function landingDoc(): array
	{
		return self::doc(['uses' => ['resources' => [$this->design => [], $this->vars => []]]], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['offer']],
			'offer' => ['id' => 'offer', 'type' => 'group', 'children' => [], 'library' => ['ref' => $this->card, 'mode' => 'linked']],
		]);
	}

	private function snapshots(): Snapshots
	{
		return $this->c->get(Snapshots::class);
	}

	/** A Resolver with no data at all except the snapshot: any table read fails the test. */
	private function isolatedResolver(MemoryResourceRows $rows): Resolver
	{
		$forbidden = new MemoryLandingReader();
		$forbidden->forbidden = true;
		return new Resolver($this->c->get(InheritableRegistry::class), $this->c->get(Defaults::class), $this->c->get(SchemaRegistry::class), $rows, $forbidden, null);
	}

	public function testSnapshotHoldsEverythingThePageReads(): void
	{
		$this->c->get(Defaults::class)->define('style.breakpoints', ['sm' => 480], ['type' => 'object'], 'Breakpoints.', 'style');
		$this->c->get(Defaults::class)->apply(['style.breakpoints' => ['md' => 768]]);
		add_filter(Snapshots::FIXED_FILTER, static fn (array $fixed, string $lid): array => $fixed + ['links' => ['related' => ['/a/'], 'for' => $lid]], 10, 2);
		$snap = $this->snapshots()->snapshot(self::LND, $this->landingDoc());
		self::assertSame(1, $snap['snapshot_format']);
		self::assertEqualsCanonicalizing([$this->design, $this->vars, $this->card, $this->font], array_keys($snap['resources']));
		self::assertSame(['revision' => 2, 'type' => 'design'], array_intersect_key($snap['resources'][$this->design], ['revision' => 1, 'type' => 1]));
		self::assertSame('light', $snap['resolved_context']['defaults']['ui.theme']);
		self::assertSame(['md' => 768], $snap['resolved_context']['defaults']['style.breakpoints'], 'style.* defaults are fixed in the snapshot');
		self::assertArrayNotHasKey('api.per_page_default', $snap['resolved_context']['defaults']);
		self::assertSame(['id' => self::PRJ, 'name' => 'Пример', 'settings' => ['ui.radius' => 8]], $snap['resolved_context']['project']);
		self::assertSame('UTC', $snap['resolved_context']['timezone']);
		self::assertSame(['links' => ['related' => ['/a/'], 'for' => self::LND]], $snap['fixed']);
		$types = array_values(array_unique(array_column($snap['deps'], 'type')));
		self::assertEqualsCanonicalizing(['resource', 'font', 'media'], $types);
	}

	public function testVersionResolvesFromTheSnapshotOnly(): void
	{
		$doc = $this->landingDoc();
		$working = $this->resolve($doc);
		$snap = $this->snapshots()->snapshot(self::LND, $doc);
		$empty = new MemoryResourceRows();
		$ctx = new ResolveContext(self::LND, self::PRJ, ResolveContext::VERSION, [], new \DateTimeImmutable('2026-12-19T12:00:00Z'), $snap);
		$version = $this->isolatedResolver($empty)->resolve($snap['document'], $ctx);
		self::assertSame(0, $empty->reads, 'no resource table reads');
		$a = $working->doc;
		$b = $version->doc;
		unset($a['$computed'], $b['$computed']);
		self::assertSame($a, $b);
		self::assertSame('version', $version->doc['$computed']['mode']);
		self::assertSame('3900 €', $version->doc['tree']['nodes']['offer__t']['content']['text']);
		self::assertSame(8, $version->doc['settings']['ui.radius']);
		self::assertSame('dark', $version->doc['settings']['ui.theme']);
	}

	public function testLaterChangesDoNotReachThePublishedVersion(): void
	{
		$doc = $this->landingDoc();
		$snap = $this->snapshots()->snapshot(self::LND, $doc);
		$this->c->get(Defaults::class)->apply(['ui.radius' => 20, 'data.timezone' => 'Europe/Berlin']);
		$this->landings->addProject(self::PRJ, 'Renamed', ['ui.radius' => 30]);
		$this->store()->replace($this->vars, ['payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 9999]]]], 1);
		$this->store()->replace($this->design, ['payload' => ['tokens' => ['brand' => '#f00']]], 2);
		$this->c->get(InheritableRegistry::class)->declare('ui.new', 'built-in', ['type' => 'string'], 'Declared after publication.', 'test');
		$this->c->get(Defaults::class)->apply(['ui.new' => 'override']);

		$ctx = new ResolveContext(self::LND, self::PRJ, ResolveContext::VERSION, [], new \DateTimeImmutable('2026-12-19T12:00:00Z'), $snap);
		$v = $this->isolatedResolver(new MemoryResourceRows())->resolve($snap['document'], $ctx);
		self::assertSame('3900 €', $v->doc['tree']['nodes']['offer__t']['content']['text']);
		self::assertSame('#0a0', $v->doc['tokens']['brand']);
		self::assertSame(8, $v->doc['settings']['ui.radius']);
		self::assertSame('Пример', $v->doc['seo']['title'] === 'Велопрокат · Пример' ? 'Пример' : $v->doc['seo']['title']);
		self::assertSame('built-in', $v->doc['settings']['ui.new'], 'a key declared later takes the built-in default, not a later override');

		$w = $this->resolve($doc);
		self::assertSame('9999 €', $w->doc['tree']['nodes']['offer__t']['content']['text']);
		self::assertSame(30, $w->doc['settings']['ui.radius']);
		self::assertSame('override', $w->doc['settings']['ui.new']);
	}

	public function testPipelineVersionMode(): void
	{
		$snap = $this->snapshots()->snapshot(self::LND, $this->landingDoc());
		$this->store()->replace($this->vars, ['payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 1]]]], 1);
		$this->c->set(\AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface::class, fn () => $this->c->get(Resolver::class));
		$result = (new Pipeline($this->c))->render($snap['document'], new RenderOptions(landingId: self::LND, projectId: self::PRJ, resolveMode: ResolveContext::VERSION, snapshot: $snap));
		self::assertSame('3900 €', $result->state->doc['tree']['nodes']['offer__t']['content']['text']);
	}

	public function testChangedSincePublishedAndVersionDependencies(): void
	{
		$snap = $this->snapshots()->snapshot(self::LND, $this->landingDoc());
		$this->landings->addVersion(self::vid(1), self::LND, 1, $snap);
		$this->landings->addLanding(self::LND, self::PRJ, $this->landingDoc(), 'L', self::vid(1));
		$this->snapshots()->writeVersionDependencies(self::vid(1), $snap['deps']);
		$rows = $this->deps->from('version', self::vid(1));
		$byId = [];
		foreach ($rows as $r) {
			$byId[$r['to_id']] ??= $r['to_revision'];
		}
		self::assertSame(2, $byId[$this->design], 'version rows hold the snapshot revision');
		self::assertSame([], $this->snapshots()->changedSincePublished(self::LND)['changes']);

		$this->store()->replace($this->vars, ['payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 1]]]], 1);
		$ch = $this->snapshots()->changedSincePublished(self::LND);
		self::assertSame(self::vid(1), $ch['published_version_id']);
		self::assertSame([['id' => $this->vars, 'type' => 'variables', 'published_revision' => 1, 'working_revision' => 2, 'change' => 'revision']], $ch['changes']);

		$dep = $this->c->get(DependencyService::class)->dependents('resource', $this->vars);
		self::assertSame([['landing_id' => self::LND, 'version_id' => self::vid(1), 'number' => 1, 'current' => true, 'revision' => 1]], array_map(static fn (array $p): array => array_diff_key($p, ['contexts' => 1]), $dep['published']));
		$e = null;
		try {
			$this->c->get(DependencyService::class)->assertDeletable('media', '5');
		} catch (\AsiaDevTeam\LandingBuilder\Core\TrlException $e) {
		}
		self::assertNotNull($e, 'media of the published version is protected');
	}

	public function testRestoreDocumentPinsTheSnapshotRevisions(): void
	{
		$snap = $this->snapshots()->snapshot(self::LND, $this->landingDoc());
		$this->store()->replace($this->vars, ['payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 1]]]], 1);
		$gone = self::rid(40);
		$snap['resources'][$gone] = ['revision' => 3, 'type' => 'collection', 'payload' => []];
		$r = $this->snapshots()->restoreDocument($snap);
		self::assertSame(1, $r['document']['uses']['resources'][$this->vars]['revision']);
		self::assertSame(2, $r['pinned'][$this->design]);
		self::assertArrayHasKey($this->card, $r['pinned'], 'linked components are pinned too');
		self::assertSame([$gone], $r['missing']);
		$s = $this->resolve($r['document']);
		self::assertSame('3900 €', $s->doc['tree']['nodes']['offer__t']['content']['text'], 'the working copy reproduces the version');
	}

	public function testWorkingCopyDependenciesAreWrittenOnSave(): void
	{
		$doc = $this->landingDoc();
		$doc['uses']['resources'][$this->vars] = ['revision' => 1];
		$this->landings->saveDocument(self::LND, $doc, 1, 'landing.update', 'save');
		$rows = $this->deps->from('landing', self::LND);
		$pins = [];
		foreach ($rows as $r) {
			$pins[$r['to_type'] . ':' . $r['to_id']] = $r['to_revision'];
		}
		self::assertArrayHasKey('resource:' . $this->card, $pins);
		self::assertNull($pins['resource:' . $this->card], 'follows the latest');
		self::assertSame(1, $pins['resource:' . $this->vars], 'pinned revision is kept');
		self::assertArrayHasKey('font:' . $this->font, $pins);
		self::assertArrayHasKey('media:5', $pins);

		$this->landings->addVersion(self::vid(3), self::LND, 3, []);
		$this->snapshots()->writeVersionDependencies(self::vid(3), [['type' => 'resource', 'id' => $this->card, 'revision' => 1, 'context' => '/x']]);
		do_action('trl_landing_deleting', self::LND, []);
		do_action('trl_landing_deleted', self::LND);
		self::assertSame([], $this->deps->from('landing', self::LND));
		self::assertSame([], $this->deps->from('version', self::vid(3)), 'rows of the deleted versions go too');
	}

	public function testSchemasAreRegistered(): void
	{
		$s = $this->c->get(SchemaRegistry::class);
		foreach (['settings-map', 'tokens-map', 'variables-map', 'variable', 'validity', 'timed-value', 'uses', 'expiry', 'library-link', 'resource-variables', 'resource-create'] as $name) {
			self::assertTrue($s->has($name), $name);
		}
		self::assertSame([], $s->validate('variables-map', ['price' => ['type' => 'number', 'value' => 1, 'validity' => ['to' => '2026-12-31', 'on_expire' => 'fallback', 'fallback' => 2]], 'x' => ['$off' => true]]));
		self::assertNotSame([], $s->validate('variables-map', ['page' => ['type' => 'string']]), 'reserved name');
		self::assertNotSame([], $s->validate('settings-map', ['nope.key' => 1]));
		self::assertSame([], $s->validate('settings-map', ['ui.theme' => ['$off' => true], 'ui.radius' => '{{var.r}}']));
		self::assertNotSame([], $s->validate('validity', ['from' => 'soon']));
		self::assertNotSame([], $s->validate('uses', ['resources' => ['bad' => []]]));
		self::assertSame(Schemas::P, SchemaRegistry::ID_PREFIX);
		$doc = $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Document::class);
		foreach (['settings', 'tokens', 'variables', 'expiry', 'uses'] as $section) {
			self::assertTrue($doc->hasSection($section), $section);
		}
	}
}
