<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Admin\AdminModule;
use AsiaDevTeam\LandingBuilder\Admin\AgentAccess;
use AsiaDevTeam\LandingBuilder\Admin\DashboardData;
use AsiaDevTeam\LandingBuilder\Admin\DashboardPage;
use AsiaDevTeam\LandingBuilder\Admin\PreviewAction;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Tests\Admin\Support\AdminTestCase;

#[CoversClass(AdminModule::class)]
#[CoversClass(DashboardData::class)]
#[CoversClass(DashboardPage::class)]
#[CoversClass(PreviewAction::class)]
#[CoversClass(AgentAccess::class)]
final class DashboardTest extends AdminTestCase
{
	public function testOverviewCountsLastPublicationIndexingAndApiState(): void
	{
		$p1 = $this->project('Example');
		$this->project('Other');
		$live = $this->published($p1['id'], 'Bike rental', '/bike-rental/');
		$this->landing($p1['id'], [], ['name' => 'Draft one']);
		$down = $this->landing($p1['id'], [], ['name' => 'Old']);
		$this->landings()->updateRecord($down['id'], ['status' => 'unpublished'], null, 'unpublish', 'Taken down.');
		Tx::run(static fn () => Audit::record(Notifier::ACTION, 'landing', $live['id'], null, null, 'Search engines notified: sent.', [['op' => 'add', 'path' => '/status', 'value' => 'sent']]));
		update_option('trl_db_version', 1);

		$o = $this->data()->overview();

		self::assertSame(['draft' => 1, 'published' => 1, 'unpublished' => 1, 'archived' => 0], $o['statuses']);
		self::assertSame(3, $o['total']);
		self::assertSame(2, $o['projects']);
		self::assertSame($live['id'], $o['last_published']['id']);
		self::assertSame('Bike rental', $o['last_published']['name']);
		self::assertSame('http://example.test/bike-rental/', $o['last_published']['url']);
		self::assertSame('2026-12-20T10:00:00Z', $o['last_published']['published_at']);
		self::assertSame('simulate', $o['indexing']['mode']);
		self::assertSame('sent', $o['indexing']['last']['status']);
		self::assertSame($live['id'], $o['indexing']['last']['landing_id']);
		self::assertSame(['version' => TRL_VERSION, 'db_version' => 1, 'db_expected' => TRL_DB_VERSION, 'migration_error' => null, 'modules' => count(\AsiaDevTeam\LandingBuilder\Core\Plugin::loadedModules())], $o['api']);
		self::assertSame(rest_url('ai-landing/v1'), $o['agent_base_url']);

		$html = $this->page(self::agent([]))->html([]);
		self::assertStringContainsString('class="trl-cards"', $html);
		self::assertStringContainsString('http://example.test/bike-rental/', $html);
	}

	public function testLandingRowsFiltersSearchAndPaging(): void
	{
		$p1 = $this->project('Example');
		$p2 = $this->project('Other');
		$live = $this->published($p1['id'], 'Bike rental', '/bike-rental/');
		$draft = $this->landing($p2['id'], [], ['name' => 'Boat tour']);
		$this->routes->set($draft['id'], null, '/boat-tour/');

		$res = $this->data()->landings([], 1);
		self::assertSame(2, $res['total']);
		$rows = array_column($res['items'], null, 'id');
		self::assertSame('Example', $rows[$live['id']]['project']);
		self::assertSame('http://example.test/bike-rental/', $rows[$live['id']]['url']);
		self::assertSame('/bike-rental/', $rows[$live['id']]['path']);
		self::assertSame(1, $rows[$live['id']]['version']['number']);
		self::assertSame('published', $rows[$live['id']]['status']);
		self::assertNull($rows[$draft['id']]['url'], 'a draft has no public link');
		self::assertSame('/boat-tour/', $rows[$draft['id']]['path']);
		self::assertNull($rows[$draft['id']]['version']);
		self::assertSame('Owner', $rows[$draft['id']]['updated_by']);

		self::assertSame([$draft['id']], array_column($this->data()->landings(['project' => $p2['id']], 1)['items'], 'id'));
		self::assertSame([$live['id']], array_column($this->data()->landings(['status' => 'published'], 1)['items'], 'id'));
		self::assertSame([$draft['id']], array_column($this->data()->landings(['search' => 'Boat'], 1)['items'], 'id'), 'by name');
		self::assertSame([$live['id']], array_column($this->data()->landings(['search' => 'http://example.test/bike-rental'], 1)['items'], 'id'), 'by address');
		self::assertSame(['type' => ['live', 'working'], 'active' => true], end($this->routeStore->calls)['filters']);
		self::assertSame([], $this->data()->landings(['search' => 'nothing-like-this'], 1)['items']);

		for ($i = 0; $i < DashboardData::PER_PAGE; $i++) {
			$this->landing($p1['id'], [], ['name' => "Bulk {$i}"]);
		}
		$page1 = $this->data()->landings([], 1);
		$page2 = $this->data()->landings([], 2);
		self::assertSame(52, $page1['total']);
		self::assertSame(2, $page1['pages']);
		self::assertCount(50, $page1['items']);
		self::assertCount(2, $page2['items']);
		self::assertSame([], array_intersect(array_column($page1['items'], 'id'), array_column($page2['items'], 'id')));

		$html = $this->page(self::agent([]))->html(['view' => 'landings', 'paged' => '2']);
		self::assertStringContainsString('class="widefat striped"', $html);
		self::assertStringContainsString('paged=1', $html, 'link to the previous page');
	}

	public function testRowActionsOpenOnlyForPublished(): void
	{
		$p = $this->project('Example');
		$live = $this->published($p['id'], 'Bike rental', '/bike-rental/');
		$draft = $this->landing($p['id'], [], ['name' => 'Draft']);
		$html = $this->page(self::agent([]))->html(['view' => 'landings']);
		self::assertSame(1, substr_count($html, '>Open</a>'));
		self::assertSame(2, substr_count($html, '>Preview</a>'));
		self::assertStringContainsString(esc_url(PreviewAction::url($draft['id'])), $html);
		self::assertStringContainsString('landing=' . $live['id'], $html);
	}

	public function testLandingCard(): void
	{
		$p = $this->project('Example', ['external_id' => 'ext-p']);
		$l = $this->published($p['id'], 'Bike rental', '/bike-rental/');
		$this->routes->set($l['id'], '/bike-rental/', '/bike-rental-new/');
		Tx::run(static fn () => Audit::record(Notifier::ACTION, 'landing', $l['id'], null, null, 'Simulated.', [['op' => 'add', 'path' => '/status', 'value' => 'simulated']]));

		$d = $this->data()->landing($l['id']);
		self::assertSame($l['id'], $d['id']);
		self::assertSame('Example', $d['project']);
		self::assertSame('published', $d['status']);
		self::assertSame('/bike-rental/', $d['routes']['live']['path']);
		self::assertSame('/bike-rental-new/', $d['routes']['working']['path']);
		self::assertSame('http://example.test/bike-rental/', $d['url']);
		self::assertCount(1, $d['versions']);
		self::assertSame(1, $d['versions'][0]['number']);
		self::assertTrue($d['versions'][0]['published']);
		self::assertSame('first', $d['versions'][0]['note']);
		$actions = array_column($d['history'], 'action');
		self::assertContains('publish', $actions);
		self::assertContains('create', $actions);
		self::assertSame('owner', $d['history'][0]['who']);
		self::assertSame('simulated', $d['indexing']['last']['status']);

		$html = $this->page(self::agent([]))->html(['view' => 'details', 'landing' => $l['id']]);
		self::assertStringContainsString('/bike-rental-new/', $html);
		self::assertStringContainsString('#1', $html);

		self::assertStringContainsString('Invalid landing ID.', $this->page(self::agent([]))->html(['view' => 'details', 'landing' => '../etc']));
		self::assertStringContainsString('Landing not found.', $this->page(self::agent([]))->html(['view' => 'details', 'landing' => 'lnd_01jf0000000000000000000000']));
	}

	public function testJournalLinksLandings(): void
	{
		$p = $this->project('Example');
		$l = $this->landing($p['id'], [], ['name' => 'Bike rental']);
		$entries = $this->data()->journal();
		self::assertNotEmpty($entries);
		self::assertContains('project', array_column($entries, 'entity_type'));
		self::assertContains($l['id'], array_column($entries, 'entity_id'));
		$html = $this->page(self::agent([]))->html(['view' => 'journal']);
		self::assertMatchesRegularExpression('~href="[^"]*view=details[^"]*landing=' . $l['id'] . '"~', $html);
	}

	public function testPagesNeedManageOptions(): void
	{
		$GLOBALS['trl_test_wp']['caps']['manage_options'] = false;
		try {
			$this->page(self::agent([]))->html([]);
			self::fail('wp_die expected');
		} catch (\TrlTestsWpDie $e) {
			self::assertSame(403, $e->getCode());
		}
		self::assertSame('', $this->page(self::agent([]))->noticeHtml([]), 'no notice for users without manage_options');
	}

	public function testUnknownParametersFallBack(): void
	{
		$p = $this->project('Example');
		$this->landing($p['id'], [], ['name' => 'Bike rental']);
		$html = $this->page(self::agent([]))->html(['view' => 'nope', 'status' => 'bogus']);
		self::assertStringContainsString('class="trl-cards"', $html, 'unknown view — overview');
		$html = $this->page(self::agent([]))->html(['view' => 'landings', 'status' => 'bogus', 'project' => "x' OR 1=1", 'paged' => '-3', 's' => ['array']]);
		self::assertStringContainsString('Bike rental', $html, 'invalid filters are ignored');
	}

	public function testPreviewRefusedWithoutRightOrNonce(): void
	{
		$p = $this->project('Example');
		$l = $this->landing($p['id'], [], ['name' => 'Bike rental']);
		$good = ['landing' => $l['id'], '_wpnonce' => wp_create_nonce(PreviewAction::nonceAction($l['id']))];

		foreach ([
			'no nonce' => [['landing' => $l['id']], true, 403],
			'nonce of another landing' => [['landing' => $l['id'], '_wpnonce' => wp_create_nonce(PreviewAction::nonceAction('lnd_01jf0000000000000000000000'))], true, 403],
			'bad id' => [['landing' => 'x', '_wpnonce' => 'y'], true, 400],
			'no right' => [$good, false, 403],
		] as $case => [$query, $right, $status]) {
			$GLOBALS['trl_test_wp']['caps']['manage_options'] = $right;
			try {
				$this->preview()->run($query);
				self::fail("{$case}: wp_die expected");
			} catch (\TrlTestsWpDie $e) {
				self::assertSame($status, $e->getCode(), $case);
			}
		}
		self::assertSame([], $this->db->tables['wp_trl_preview_tokens'] ?? [], 'no link created');
	}

	public function testPreviewCreatesOneDayLinkOfTheWorkingCopy(): void
	{
		$p = $this->project('Example');
		$l = $this->landing($p['id'], [], ['name' => 'Bike rental']);
		$before = time();
		$url = $this->preview()->run(['landing' => $l['id'], '_wpnonce' => wp_create_nonce(PreviewAction::nonceAction($l['id']))]);

		self::assertMatchesRegularExpression('~^http://example\.test/\?' . PreviewTokenStore::PARAM . '=[A-Za-z0-9_-]{43}$~', $url);
		$token = substr($url, strpos($url, '=') + 1);
		$rec = $this->c->get(PreviewTokenStore::class)->findByToken($token, time());
		self::assertNotNull($rec);
		self::assertSame($l['id'], $rec['landing_id']);
		self::assertNull($rec['version_id'], 'the working copy');
		self::assertSame('admin preview', $rec['note']);
		self::assertSame('active', $rec['status']);
		$expires = strtotime($rec['expires_at']);
		self::assertGreaterThanOrEqual($before + 86400, $expires);
		self::assertLessThanOrEqual(time() + 86400, $expires);
		$journal = $this->audit('preview.create');
		self::assertCount(1, $journal);
		self::assertSame('admin preview', $journal[0]['note']);
	}

	public function testLandingNameWithHtmlIsEscaped(): void
	{
		$p = $this->project('<b>Proj</b>');
		$evil = '<script>alert(1)</script> & "q"';
		$l = $this->published($p['id'], $evil, '/evil/');
		$page = $this->page(self::agent([]));
		foreach (['overview' => [], 'landings' => ['view' => 'landings'], 'details' => ['view' => 'details', 'landing' => $l['id']]] as $view => $q) {
			$html = $page->html($q);
			self::assertStringNotContainsString('<script>', $html, $view);
			self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;q&quot;', $html, $view);
			self::assertStringNotContainsString('<b>Proj</b>', $html, $view);
		}
		$search = $page->html(['view' => 'landings', 's' => '"><img src=x onerror=alert(1)>']);
		self::assertStringNotContainsString('<img', $search);
	}

	public function testAgentAccessWithoutTheDoor(): void
	{
		$agent = self::agent([]);
		$s = $agent->state();
		self::assertFalse($s['loaded']);
		self::assertFalse($s['ok']);
		self::assertNull($s['screen_url']);
		$page = $this->page($agent);
		$notice = $page->noticeHtml(['page' => 'plugins']);
		self::assertStringContainsString('notice-error', $notice);
		self::assertStringContainsString('The AI-agent WP Access plugin is not active.', $notice);
		self::assertStringNotContainsString('tools.php?page=ai-agent-access', $notice, 'no door screen to link to');
		self::assertSame('', $page->noticeHtml(['page' => DashboardPage::SLUG]), 'the dashboard shows its own block');
		$html = $page->html([]);
		self::assertStringContainsString('Agent access', $html);
		self::assertStringContainsString('notice-error inline', $html);
	}

	public function testAgentAccessDisabledOrRouteNotAllowed(): void
	{
		$door = ['ai_agent_access_admin_page' => static fn () => null, 'ai_agent_access_route_allowed' => static fn (string $r, string $m): bool => true];
		$off = $this->page(self::agent($door + ['ai_agent_access_enabled' => static fn (): bool => false]))->noticeHtml([]);
		self::assertStringContainsString('turned off', $off);
		self::assertStringContainsString(esc_url(admin_url(AgentAccess::SCREEN)), $off);

		$calls = [];
		$closed = self::agent(['ai_agent_access_enabled' => static fn (): bool => true, 'ai_agent_access_route_allowed' => static function (string $r, string $m) use (&$calls): bool {
			$calls[] = [$r, $m];
			return false;
		}]);
		self::assertStringContainsString('does not allow the routes ai-landing/v1', $this->page($closed)->noticeHtml([]));
		self::assertSame(['/ai-landing/v1', 'GET'], $calls[0]);
	}

	public function testAgentAccessWorkingShowsBuilderRequests(): void
	{
		update_option(AgentAccess::LOG_OPTION, [
			['t' => 1766225000, 'what' => 'POST /ai-landing/v1/landings/lnd_x/publish', 'status' => 200, 'id' => 0, 'title' => 'Bike rental · lnd_x'],
			['t' => 1766224000, 'what' => 'POST /wp/v2/posts', 'status' => 201, 'id' => 5, 'title' => 'Post'],
			['t' => 1766223000, 'what' => 'PATCH /ai-landing/v1', 'status' => 200, 'id' => 0, 'title' => ''],
			['t' => 1766222000, 'what' => 'POST /ai-landing/v10/x', 'status' => 200, 'id' => 0, 'title' => ''],
		]);
		$agent = self::agent(['ai_agent_access_enabled' => static fn (): bool => true, 'ai_agent_access_route_allowed' => static fn (string $r, string $m): bool => true, 'ai_agent_access_admin_page' => static fn () => null]);
		$s = $agent->state();
		self::assertTrue($s['ok']);
		self::assertSame(['POST /ai-landing/v1/landings/lnd_x/publish', 'PATCH /ai-landing/v1'], array_column($s['requests'], 'what'));
		$page = $this->page($agent);
		self::assertSame('', $page->noticeHtml([]), 'no warning while access works');
		$html = $page->html([]);
		self::assertStringNotContainsString('notice-error', $html);
		self::assertStringContainsString('/ai-landing/v1/landings/lnd_x/publish', $html);
		self::assertStringContainsString('tools.php?page=ai-agent-access', $html);
	}

	public function testModuleHooksOnlyInAdminMenuAndTranslations(): void
	{
		(new AdminModule())->boot($this->c);   // is_admin() is false in the tests
		foreach (['admin_menu', 'admin_notices', 'admin_post_' . PreviewAction::ACTION] as $hook) {
			self::assertFalse(has_action($hook), $hook);
		}
		self::assertNotFalse(has_action('init', [AdminModule::class, 'loadTextDomain']), 'translations also outside the admin: status pages');
		$this->page()->menu();
		self::assertSame(['page_title' => 'Landings', 'menu_title' => 'Landings', 'capability' => 'manage_options', 'icon_url' => 'dashicons-layout'], $GLOBALS['trl_test_wp']['menu'][DashboardPage::SLUG]);
		AdminModule::loadTextDomain();
		self::assertSame('ai-agent-wp-landing-builder/languages', $GLOBALS['trl_test_wp']['textdomains']['ai-agent-wp-landing-builder']);

		$file = TRL_TESTS_PLUGIN_DIR . '/languages/ai-agent-wp-landing-builder-ru_RU.l10n.php';
		$l10n = require $file;
		self::assertSame('ai-agent-wp-landing-builder', $l10n['domain']);
		$used = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TRL_TESTS_PLUGIN_DIR . '/src', \FilesystemIterator::SKIP_DOTS)) as $src) {
			preg_match_all("~(?:__|esc_html__|esc_attr__)\\('((?:[^'\\\\]|\\\\.)*)', 'ai-agent-wp-landing-builder'\\)~", (string) file_get_contents((string) $src), $m);
			array_push($used, ...array_map('stripslashes', $m[1]));
		}
		$used = array_values(array_unique($used));
		self::assertNotEmpty($used);
		self::assertSame([], array_values(array_diff($used, array_keys($l10n['messages']))), 'strings without a Russian translation');
		self::assertSame([], array_values(array_diff(array_keys($l10n['messages']), $used)), 'translations of strings the code does not use');
	}
}
