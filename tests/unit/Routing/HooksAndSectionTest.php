<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Routing\RoutingModule;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\FakeLandingStore;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

/** Document section "route", the validator contributor and the WordPress/module hooks. */
final class HooksAndSectionTest extends RoutingTestCase
{
	private FakeLandingStore $landings;

	protected function setUp(): void
	{
		parent::setUp();
		$this->landings = new FakeLandingStore();
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		(new RoutingModule())->boot($this->c);
	}

	public function testSectionIsDeclared(): void
	{
		$doc = $this->c->get(Document::class);
		self::assertTrue($doc->hasSection('route'));
		self::assertSame([], $doc->skeleton()['route']);
		self::assertSame('routing', $doc->sections()['route']['module']);
	}

	public function testValidateDocumentFilter(): void
	{
		$a = self::landingId('a');
		self::assertSame([], apply_filters('trl_validate_document', [], ['route' => ['path' => '/promo/']], $a));
		self::assertSame([], apply_filters('trl_validate_document', [], ['route' => []], $a));
		$bad = apply_filters('trl_validate_document', [], ['route' => ['path' => '/a/../b/']], $a);
		self::assertSame('trl_route_invalid_path', $bad[0]['code']);
		self::assertSame('/route/path', $bad[0]['path']);
		$conflict = apply_filters('trl_validate_document', [['code' => 'other']], ['route' => ['path' => '/feed/']], $a);
		self::assertSame('other', $conflict[0]['code'], 'errors of other modules are kept');
		self::assertSame('trl_route_conflict', $conflict[1]['code']);
		self::assertSame('system', $conflict[1]['reason']);

		// the landing already holds an address where a post appeared later: saving is not blocked
		$this->routes()->activate($a, ['path' => '/served/']);
		$this->probe->addPost('served', 9);
		$this->checker()->reset();
		self::assertSame([], apply_filters('trl_validate_document', [], ['route' => ['path' => '/served/']], $a));
		self::assertNotSame([], apply_filters('trl_validate_document', [], ['route' => ['path' => '/served/']], self::landingId('b')));
	}

	public function testSavedAndDeletedLandingHooks(): void
	{
		$a = self::landingId('a');
		$this->landings->add($a);
		do_action('trl_landing_saved', $a, ['route' => ['path' => '/draft/']], 1);
		$routes = $this->routes()->routesOf($a);
		self::assertSame('/draft/', $routes['working']['path']);
		self::assertSame($routes['working']['id'], $this->landings->landings[$a]['working_route_id']);
		do_action('trl_landing_saved', $a, ['route' => ['path' => '/draft-2/']], 2);
		self::assertSame('/draft-2/', $this->routes()->routesOf($a)['working']['path']);

		$this->routes()->activate($a, ['path' => '/draft-2/']);
		$this->routes()->retire($a, '410');
		$GLOBALS['trl_test_wp']['http'] = [];
		do_action('trl_landing_deleted', $a);
		self::assertSame([], $this->store->activeByLanding($a));
		self::assertSame('gone', array_values($this->store->rows)[0]['type'], 'the old address keeps 410');
	}

	public function testPostTypeLink(): void
	{
		$a = self::landingId('a');
		$this->landings->add($a, 'prj_1', 77);
		$post = new \WP_Post(['ID' => 77, 'post_type' => 'trl_landing']);
		self::assertSame('http://x/?p=77', apply_filters('post_type_link', 'http://x/?p=77', $post));
		$this->routes()->reserve($a, ['path' => '/soon/']);
		self::assertSame('https://site.example/soon/', apply_filters('post_type_link', 'http://x/?p=77', $post), 'before publishing: the reserved URL');
		$this->routes()->activate($a, ['path' => '/soon/']);
		self::assertSame('https://site.example/soon/', apply_filters('post_type_link', 'http://x/?p=77', $post));
		$this->routes()->retire($a, '410');
		self::assertSame('https://site.example/soon/', apply_filters('post_type_link', 'http://x/?p=77', $post), 'after unpublishing: the retired address (search engines see 410)');
		$other = new \WP_Post(['ID' => 5, 'post_type' => 'post']);
		self::assertSame('http://x/?p=5', apply_filters('post_type_link', 'http://x/?p=5', $other));
	}

	public function testWordPressPostPublishedOnALandingPathIsJournaled(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/promo/']);
		$GLOBALS['trl_test_wp']['permalinks'][12] = 'https://site.example/promo/';
		$GLOBALS['trl_test_wp']['permalinks'][13] = 'https://site.example/other/';
		do_action('transition_post_status', 'publish', 'draft', new \WP_Post(['ID' => 12, 'post_type' => 'post', 'post_title' => 'Promo']));
		do_action('transition_post_status', 'publish', 'draft', new \WP_Post(['ID' => 13, 'post_type' => 'post']));
		do_action('transition_post_status', 'publish', 'publish', new \WP_Post(['ID' => 12, 'post_type' => 'post']));
		$entries = array_values(array_filter($this->journal(), static fn (array $r): bool => $r['action'] === 'route.wp_conflict'));
		self::assertCount(1, $entries);
		self::assertStringContainsString('post #12', $entries[0]['summary']);
	}

	public function testDeactivationAndActivationPurgeLivePages(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/a/']);
		$this->routes()->activate(self::landingId('b'), ['path' => '/b/']);
		$this->routes()->createRedirect(['source' => '/r/', 'target' => ['path' => '/a/']]);
		$GLOBALS['trl_test_wp']['http'] = [];
		do_action(Plugin::DEACTIVATE_ACTION);
		self::assertEqualsCanonicalizing(['GET http://127.0.0.1/purge/a/', 'HEAD http://127.0.0.1/purge/a/', 'GET http://127.0.0.1/purge/b/', 'HEAD http://127.0.0.1/purge/b/'], $this->purges());
		$GLOBALS['trl_test_wp']['http'] = [];
		do_action('shutdown');
		self::assertEqualsCanonicalizing(['GET http://127.0.0.1/purge/a/', 'HEAD http://127.0.0.1/purge/a/', 'GET http://127.0.0.1/purge/b/', 'HEAD http://127.0.0.1/purge/b/'], $this->purges(), 'again at the end of the request: a page cached in between is gone');
		$GLOBALS['trl_test_wp']['http'] = [];
		do_action('activated_plugin', 'other/other.php');
		self::assertSame([], $this->purges());
		do_action('activated_plugin', plugin_basename(TRL_FILE));
		self::assertCount(4, $this->purges());
	}

	public function testValidatorContributor(): void
	{
		$a = self::landingId('a');
		$validators = $this->c->get(Registry::class)->all(Registry::VALIDATORS);
		self::assertCount(1, $validators);
		$ctx = fn (array $doc): RenderContext => new RenderContext(new ComputedState($doc), new RenderOptions(landingId: $a), $this->c);
		$noPath = $validators[0]->validate(new ComputedState([]), $ctx([]));
		self::assertTrue($noPath[0]['blocking']);
		$ok = $validators[0]->validate(new ComputedState(['route' => ['path' => '/promo.html', 'trailing_slash' => 'never']]), $ctx([]));
		self::assertSame(['info'], array_column($ok, 'level'));
		self::assertSame('Public URL: https://site.example/promo.html', $ok[0]['message']);
		$bad = $validators[0]->validate(new ComputedState(['route' => ['path' => '/wp-admin/']]), $ctx([]));
		self::assertSame('trl_route_conflict', $bad[0]['code']);
		self::assertTrue($bad[0]['blocking']);
	}
}
