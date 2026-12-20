<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Actions\ActionsModule;
use AsiaDevTeam\LandingBuilder\Actions\ActionsSnapshot;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkGraph;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkSources;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkStore;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinksType;
use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\UrlParams;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Tests\Actions\Support\ActionsTestCase;
use AsiaDevTeam\LandingBuilder\Tests\Actions\Support\FakeKit;

/** Internal linking: groups, collections, children, rules, breadcrumbs; the "links" component; graph edges; fixed lists. */
#[CoversClass(LinkSources::class)]
#[CoversClass(LinksType::class)]
#[CoversClass(LinkGraph::class)]
#[CoversClass(ActionsSnapshot::class)]
final class LinksTest extends ActionsTestCase
{
	private const GROUP = 'res_00000000000000000000000010';
	private const CATALOG = 'res_00000000000000000000000011';
	private const RULE = 'res_00000000000000000000000012';

	protected function setUp(): void
	{
		parent::setUp();
		$this->landing(self::A, 'Bravo bike', 'published', ['parent' => self::SELF, 'groups' => [self::GROUP]]);
		$this->landing(self::B, 'Alpha tour', 'published', ['parent' => self::SELF, 'groups' => [self::GROUP]]);
		$this->landing(self::C, 'Charlie draft', 'draft', ['parent' => self::SELF, 'groups' => [self::GROUP]]);
		$this->resources->add(self::GROUP, 'collection', ['name' => 'Transfers', 'kind' => 'group']);
		$this->resources->add(self::CATALOG, 'collection', ['name' => 'Top', 'kind' => 'catalog', 'items' => [['url' => 'https://example.test/hotels/', 'anchor' => 'Отели'], ['landing' => self::A, 'anchor' => 'Велопрокат']], 'filter' => ['groups' => [self::GROUP]], 'order' => 'name']);
	}

	private function source(string $key, array $doc = []): array
	{
		$res = fn (string $rid, string $type): mixed => ($this->resources->items[$rid]['type'] ?? null) === $type ? $this->resources->items[$rid]['payload'] : null;
		return $this->c->get(LinkSources::class)->source($key, 'prj_1', self::SELF, $doc + ['meta' => ['name' => 'Self', 'lang' => 'ru']], $res);
	}

	public function testSources(): void
	{
		self::assertSame([['landing' => self::B], ['landing' => self::A]], $this->source('children'), 'published children by name');
		self::assertSame([['landing' => self::B], ['landing' => self::A]], $this->source('group:' . self::GROUP));
		self::assertSame([['url' => 'https://example.test/hotels/', 'anchor' => 'Отели'], ['landing' => self::A, 'anchor' => 'Велопрокат'], ['landing' => self::B]], $this->source('collection:' . self::CATALOG), 'manual items first, then the filter without repeats');
		self::assertSame([['landing' => self::A]], $this->c->get(LinkSources::class)->source('siblings', 'prj_1', self::B, ['links' => ['parent' => self::SELF]], static fn (): mixed => null));
		self::assertSame([['landing' => self::SELF], ['landing' => self::A, 'anchor' => 'Bravo']], $this->c->get(LinkSources::class)->chain('prj_1', self::A, ['parent' => self::SELF], 'Bravo'));
	}

	public function testRules(): void
	{
		$this->resources->add(self::RULE, 'link_rule', ['name' => 'Same group', 'applies_to' => ['groups' => [self::GROUP]], 'target' => 'same_group', 'limit' => 1, 'order' => 'name', 'attrs' => ['rel' => ['bookmark']]]);
		$doc = ['links' => ['groups' => [self::GROUP]]];
		self::assertSame([['landing' => self::B, 'attrs' => ['rel' => ['bookmark']], 'rule' => self::RULE]], $this->source('auto', $doc));
		self::assertSame([], $this->source('auto', ['links' => ['groups' => [self::GROUP], 'rules' => 'none']]), 'rules off for the landing');
		self::assertSame([], $this->source('auto', ['links' => []]), 'not in the group — the rule does not apply');
	}

	public function testMembershipComesFromPublishedVersions(): void
	{
		// B changed its groups in the working copy only: the published version still counts
		$this->versions->snapshots['ver_' . self::B] = ['document' => $this->landings->items[self::B]['document']];
		$this->landings->items[self::B]['document']['links']['groups'] = [];
		$this->landings->items[self::A]['document']['links']['groups'] = [];
		$this->versions->snapshots['ver_' . self::A] = ['document' => ['links' => ['groups' => []]]];
		self::assertSame([['landing' => self::B]], $this->source('group:' . self::GROUP), 'B: published with the group; A: published version without it');
		$this->resources->add(self::RULE, 'link_rule', ['name' => 'Thai', 'applies_to' => ['lang' => 'TH'], 'target' => 'children']);
		$this->landings->items[self::SELF] = ['id' => self::SELF, 'name' => 'Self record', 'status' => 'draft', 'project_id' => 'prj_1', 'lang' => 'th', 'published_version_id' => null, 'document' => []];
		self::assertSame([self::B], array_column($this->source('auto', ['meta' => ['lang' => 'ru']]), 'landing'), 'language of the landing record, case-insensitive; A has no parent in its published version');
		self::assertSame('Self record', $this->c->get(LinkSources::class)->source('breadcrumbs', 'prj_1', self::SELF, [], static fn (): mixed => null)[0]['anchor']);
	}

	private function type(FakeKit $kit): LinksType
	{
		return new LinksType($this->c->get(LinkSources::class), $this->c->get(PageActions::class), $this->c->get(SharedResources::class), $this->c->get(LandingInfo::class), $kit);
	}

	public function testComponentRendersPlainLinksThroughTheToolkit(): void
	{
		$kit = new FakeKit();
		$type = $this->type($kit);
		$node = ['id' => 'n_more', 'type' => 'links', 'tag' => 'nav', 'role' => 'more', 'events' => ['evt_more'], 'content' => ['label' => 'Ещё'], 'props' => ['source' => 'group', 'group' => self::GROUP, 'if_unpublished' => 'text']];
		$doc = self::doc([], ['n_more' => $node]);
		$html = $type->render($node, $this->ctx($doc));
		self::assertSame('<nav class="trl-n-n_more trl-c-links trl-r-more" data-trl-node="n_more" data-trl-events="evt_more" aria-label="Ещё"><ul class="trl-links__list"><li class="trl-links__item"><a href="http://example.test/alpha-tour/">Alpha tour</a></li><li class="trl-links__item"><a href="http://example.test/bravo-bike/">Bravo bike</a></li></ul></nav>', $html, 'role and events of the node come from the toolkit');
		self::assertSame([['node' => 'n_more', 'tag' => 'nav']], $kit->calls);
		// a version shows what it fixed; URLs stay current; a member taken down since then → text; the page itself → aria-current
		$snapshot = ['document' => $doc, 'resources' => [], 'fixed' => ['actions' => ['lists' => ['group:' . self::GROUP => [['landing' => self::C], ['landing' => self::SELF, 'anchor' => 'Мы'], ['landing' => self::A]]]]]];
		$doc['$computed'] = ['fixed' => $snapshot['fixed']];
		$ctx = $this->ctx($doc, RenderContext::PUBLIC, $snapshot);
		$html = $type->render($node, $ctx);
		self::assertStringContainsString('<li class="trl-links__item"><span>Charlie draft</span></li><li class="trl-links__item"><span aria-current="page">Мы</span></li><li class="trl-links__item"><a href="http://example.test/bravo-bike/">Bravo bike</a></li>', $html);
		self::assertContains('trl_actions_link_target', self::codes($ctx->issues()));
		// a version without the list: an issue, not a silent empty list
		$old = $this->ctx(self::doc([], ['n_more' => $node]) + ['$computed' => ['fixed' => []]], RenderContext::PUBLIC, ['document' => [], 'resources' => [], 'fixed' => []]);
		self::assertSame('', $type->render($node, $old), 'no items — no empty landmark');
		self::assertContains('trl_actions_links_not_fixed', self::codes($old->issues()));
		$crumbs = $type->render(['id' => 'n_bc', 'type' => 'links', 'props' => ['source' => 'breadcrumbs', 'limit' => 2]], $this->ctx(self::doc(['seo' => ['breadcrumbs' => [['name' => 'Главная', 'path' => '/'], ['name' => 'Туры', 'path' => '/tours/'], ['name' => 'Велопрокат']]]])));
		self::assertSame('<nav class="trl-n-n_bc trl-c-links"><ol class="trl-links__list"><li class="trl-links__item"><a href="http://example.test/tours/">Туры</a></li><li class="trl-links__item"><span aria-current="page">Велопрокат</span></li></ol></nav>', $crumbs, 'limit keeps the page itself and the nearest ancestor');
		$c = $this->ctx(self::doc());
		self::assertSame('', $type->render(['id' => 'n_x', 'type' => 'links', 'props' => ['source' => 'group']], $c));
		self::assertContains('trl_actions_links_source', self::codes($c->issues()));
	}

	public function testRegisteredThroughTheComponentTypesHook(): void
	{
		(new ActionsModule())->boot($this->c);
		$registry = new class () {
			/** @var array<string, object> */
			public array $types = [];

			public function add(object $t): void
			{
				$this->types[$t->id()] = $t;
			}
		};
		do_action(Hooks::COMPONENT_TYPES, $registry, new FakeKit());
		self::assertInstanceOf(LinksType::class, $registry->types['links'] ?? null);
	}

	public function testFixedListsFromTheComputedDocument(): void
	{
		$this->landings->add(self::SELF, 'Self', 'draft');
		// the "links" node lives in a linked library component: only the Resolver's document has it
		$raw = self::doc([], ['n_footer' => ['type' => 'section', 'library' => ['ref' => 'res_00000000000000000000000099', 'mode' => 'linked']]]);
		$computed = self::doc([], ['n_footer' => ['type' => 'section', 'children' => ['n_footer__more']], 'n_footer__more' => ['type' => 'links', 'props' => ['source' => 'children']]]);
		$computed['settings'][UrlParams::SETTING] = ['external' => true, 'hosts' => ['partner.example']];
		$this->c->instance(ResolverInterface::class, new class ($computed) implements ResolverInterface {
			public function __construct(private readonly array $doc)
			{
			}

			public function resolve(array $document, ResolveContext $ctx): ComputedState
			{
				return new ComputedState($this->doc);
			}
		});
		$fixed = $this->c->get(ActionsSnapshot::class)->fixed(self::SELF, $raw);
		self::assertSame(['children' => [['landing' => self::B], ['landing' => self::A]]], $fixed['lists']);
		self::assertTrue($fixed['url_params']['external'], 'rules from the computed (inherited) setting');
	}

	public function testEdgesAndReferring(): void
	{
		$this->landings->add(self::SELF, 'Self', 'draft');
		$nav = 'res_00000000000000000000000021';
		$doc = self::doc([
			'actions' => ['act' => ['ref' => 'res_00000000000000000000000020']],
			'links' => ['parent' => self::A, 'groups' => [self::GROUP], 'related' => [['landing' => self::B, 'anchor' => 'Тур']]],
			'seo' => ['breadcrumbs' => [['name' => 'Главная', 'landing_id' => self::A]]],
		], [
			'n_btn' => ['type' => 'button', 'content' => ['text' => 'Заказать'], 'actions' => ['act']],
			'n_rel' => ['type' => 'links', 'props' => ['source' => 'related']],
			'n_grp' => ['type' => 'links', 'props' => ['source' => 'group', 'group' => self::GROUP]],
			'n_nav' => ['type' => 'links', 'props' => ['source' => 'collection', 'collection' => $nav]],
			'n_box' => ['type' => 'section', 'visibility' => ['hidden' => true], 'children' => ['n_inner']],
			'n_inner' => ['type' => 'links', 'props' => ['source' => 'parent']],
		]);
		$doc['tree']['nodes']['n_root']['children'] = ['n_btn', 'n_rel', 'n_grp', 'n_nav', 'n_box'];
		$lists = ['group:' . self::GROUP => [['landing' => self::B], ['landing' => self::A]], 'collection:' . $nav => [['landing' => self::B]]];
		$held = ['res_00000000000000000000000020' => ['type' => 'action', 'payload' => ['type' => 'internal', 'landing' => self::C]], $nav => ['type' => 'collection', 'payload' => ['name' => 'Menu', 'kind' => 'nav']]];
		$edges = LinkGraph::edges($doc, $lists, static fn (string $rid, string $type): mixed => ($held[$rid]['type'] ?? null) === $type ? $held[$rid]['payload'] : null, self::SELF);
		$rows = array_map(static fn (array $e): string => $e['kind'] . ':' . $e['node'] . '→' . substr($e['to'], -1), $edges);
		self::assertSame(['manual:n_btn→4', 'manual:n_rel→3', 'catalog:n_grp→3', 'catalog:n_grp→2', 'nav:n_nav→3', 'breadcrumb:→2'], $rows, 'navigation collection → nav; hidden subtree skipped');
		self::assertSame('Заказать', $edges[0]['anchor']);
		self::assertSame([['to' => self::A, 'path' => '/links/parent'], ['to' => self::B, 'path' => '/links/related/0/landing'], ['to' => self::A, 'path' => '/seo/breadcrumbs/0/landing_id'], ['to' => self::C, 'path' => '/actions/act/ref']],
			LinkGraph::workingTargets($doc, static fn (string $rid): mixed => $held[$rid]['payload'] ?? null), 'shared actions expanded');

		$store = new class () extends LinkStore {
			public function __construct()
			{
			}

			public function rows(?array $landingIds = null, string $column = 'from_landing'): array
			{
				return ['rows' => [['from' => 'lnd_x', 'to' => 'lnd_a'], ['from' => 'lnd_y', 'to' => 'lnd_a'], ['from' => 'lnd_x', 'to' => 'lnd_a']], 'truncated' => false];
			}
		};
		$this->c->instance(LinkStore::class, $store);
		(new ActionsModule())->boot($this->c);
		self::assertSame(['lnd_z', 'lnd_x', 'lnd_y'], apply_filters(Hooks::REFERRING_LANDINGS, ['lnd_z'], 'lnd_a'), 'pages linking to the landing, for the purge');
	}
}
