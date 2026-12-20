<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Routing\PathNormalizer;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

/** Every source of conflicts, and that a check changes nothing. */
final class ConflictCheckerTest extends RoutingTestCase
{
	/** Any URL structure the agent chooses is free on an empty site. */
	#[DataProvider('freePaths')]
	public function testFree(string $path): void
	{
		$res = $this->routes()->check($path);
		self::assertTrue($res['available'], json_encode($res['conflicts']));
		self::assertSame([], $res['conflicts']);
	}

	public static function freePaths(): array
	{
		return [
			['/spring-sale/'], ['/offer/en/'], ['/offer-en/'], ['/en/offer/'], ['/tours/city/'], ['/tours/city/ru/'],
			['/туры/город/'], ['/2026-promo/'], ['/page/'], ['/a/b/c/feed-me/'], ['/a/b/c/feed/'], ['/en/'], ['/x.json/'],
		];
	}

	#[DataProvider('nginxPaths')]
	public function testNginx(string $path, string $detail, string $policy = 'always'): void
	{
		self::assertContains('nginx', $this->reasons($path, null, $policy));
		self::assertContains($detail, $this->details($path, null, $policy));
	}

	public static function nginxPaths(): array
	{
		return [
			['/a/purge/b/', 'purge_location'], ['/Purge/', 'purge_location'],
			['/x/.htaccess/', 'hidden_files'], ['/.git/', 'hidden_files'],
			['/promo.json', 'static_extension', 'never'], ['/feed.XML', 'static_extension', 'never'], ['/img.webp', 'static_extension', 'never'],
		];
	}

	#[DataProvider('systemPaths')]
	public function testSystem(string $path, string $detail, string $policy = 'always'): void
	{
		self::assertContains('system', $this->reasons($path, null, $policy), $path);
		self::assertContains($detail, $this->details($path, null, $policy), $path);
	}

	public static function systemPaths(): array
	{
		return [
			['/wp-admin', 'system_prefix'], ['/wp-content/promo/', 'system_prefix'], ['/WP-JSON/x/', 'system_prefix'], ['/wp-includes/', 'system_prefix'],
			['/index.php/promo/', 'system_prefix'], ['/.well-known/x/', 'system_prefix'],
			['/wp-login.php', 'php_file', 'never'], ['/xmlrpc.php/', 'php_file'], ['/a/b.php/c/', 'php_file'],
			['/robots.txt', 'system_path', 'never'], ['/robots.txt/', 'system_path'], ['/llms.txt', 'system_path', 'never'], ['/login/', 'system_path'], ['/admin/', 'system_path'],
			['/sitemap.xml/foo/', 'sitemap'], ['/landings-sitemap.xml/', 'sitemap'], ['/wp-sitemap-posts-post-1.xml/', 'sitemap'],
			['/category/news/', 'wp_namespace'], ['/tag/', 'wp_namespace'], ['/type/aside/', 'wp_namespace'], ['/author/admin/', 'wp_namespace'],
			['/search/visa/', 'wp_namespace'], ['/random/', 'wp_namespace'], ['/comments/feed/', 'wp_namespace'],
			['/feed/', 'wp_feed'], ['/rss2/', 'wp_feed'], ['/feed/atom/', 'wp_feed'], ['/embed/', 'wp_embed'],
			['/page/2/', 'wp_paged'], ['/page3/', 'wp_paged'], ['/comment-page-2/', 'wp_comment_page'],
			['/2026/', 'wp_date_archive'], ['/2026/12/', 'wp_date_archive'], ['/2026/12/19/feed/', 'wp_date_archive'],
			// WordPress rules with no object behind: feeds after any one or two segments answer 200
			['/landing-xyz/feed/', 'wp_feed'], ['/a/b/feed/', 'wp_feed'], ['/landing/embed/', 'wp_embed'], ['/landing/trackback/', 'wp_trackback'],
			['/landing/page/2/', 'wp_paged'], ['/landing/comment-page-3/', 'wp_comment_page'],
		];
	}

	public function testFile(): void
	{
		$this->probe->files['/questions.html'] = ['type' => 'file', 'id' => '/questions.html'];
		$this->probe->files['/wp-content'] = ['type' => 'directory', 'id' => '/wp-content/'];
		self::assertContains('file', $this->reasons('/questions.html', null, 'never'));
		self::assertContains('file', $this->reasons('/Questions.html/'));
		self::assertContains('file', $this->reasons('/wp-content/x/'));
	}

	public function testWordPressPostPageAttachmentTermAuthor(): void
	{
		$this->probe->addPost('visa-run', 101);
		$this->probe->pages['blog'] = ['type' => 'page', 'id' => 7, 'status' => 'publish', 'title' => 'Blog', 'url' => 'https://site.example/blog/'];
		$this->probe->pages['blog/archive'] = ['type' => 'page', 'id' => 8, 'status' => 'publish', 'title' => 'Archive', 'url' => null];
		$this->probe->pages['photo-12260'] = ['type' => 'attachment', 'id' => 9, 'status' => 'inherit', 'title' => 'Photo', 'url' => null];
		$this->probe->attachments['pic'] = ['type' => 'attachment', 'id' => 10, 'status' => 'inherit', 'path' => '/visa-run/pic/'];
		$this->probe->terms['category']['news'] = ['type' => 'term:category', 'id' => 3, 'title' => 'News', 'url' => null];
		$this->probe->users['admin'] = ['type' => 'user', 'id' => 1, 'title' => null, 'url' => null];

		self::assertSame(['wp_content'], $this->reasons('/visa-run/'));
		self::assertSame(['wp_content'], $this->reasons('/VISA-RUN/'), 'case-insensitive: the landing would also catch /visa-run/');
		self::assertSame(['wp_paged_object'], $this->details('/visa-run/2/'), 'numeric tail after an existing post');
		self::assertSame([], $this->reasons('/promo/2/'), 'numeric tail without an object is free');
		self::assertSame(['wp_content'], $this->reasons('/blog/'));
		self::assertSame(['wp_content'], $this->reasons('/blog/archive/'));
		self::assertSame(['wp_content'], $this->reasons('/photo-12260/'), 'unattached attachment answers on /<slug>/');
		self::assertSame(['wp_content'], $this->reasons('/visa-run/pic/'), 'canonical attachment address');
		$res = $this->routes()->check('/en/pic/');
		self::assertTrue($res['available'], 'a non-canonical attachment address only warns');
		self::assertContains('wp_attachment_redirect', array_column($res['warnings'], 'detail'));
		self::assertContains('wp_term', $this->details('/category/news/'));
		self::assertContains('wp_author', $this->details('/author/admin/'));
		self::assertContains('wp_content', $this->reasons('/'));
		self::assertContains('front_page', $this->details('/'));

		$res = $this->routes()->check('/visa-run/');
		self::assertSame(101, $res['conflicts'][0]['object']['id']);
		self::assertSame('trl_route_conflict', $res['conflicts'][0]['code']);
	}

	public function testPrivateAndFuturePostsConflictDraftsWarn(): void
	{
		$this->probe->addPost('soon', 201, 'future');
		$this->probe->addPost('hidden', 202, 'private');
		$this->probe->addPost('wip', 203, 'draft');
		$this->probe->drafts['wip'] = [['type' => 'post', 'id' => 203, 'status' => 'draft', 'title' => 'Wip', 'url' => null]];
		self::assertSame(['wp_content'], $this->reasons('/soon/'));
		self::assertSame(['wp_content'], $this->reasons('/hidden/'));
		$res = $this->routes()->check('/wip/');
		self::assertTrue($res['available']);
		self::assertContains('wp_draft', array_column($res['warnings'], 'detail'));
	}

	public function testWarnings(): void
	{
		$this->probe->oldSlugs['old-name'] = [['type' => 'post', 'id' => 5, 'status' => 'publish', 'title' => 'New', 'url' => null]];
		$res = $this->routes()->check('/old-name/');
		self::assertTrue($res['available']);
		self::assertContains('wp_old_slug', array_column($res['warnings'], 'detail'));
		$html = $this->routes()->check('/promo.html', null, 'never');
		self::assertTrue($html['available']);
		$json = $this->routes()->check('/x.json/');
		self::assertContains('static_extension_variant', array_column($json['warnings'], 'detail'));
	}

	public function testIndexNowKeyAndReserved(): void
	{
		$this->probe->indexNow = 'AbCdEf0123456789AbCdEf0123456789';
		self::assertSame(['system'], $this->reasons('/abcdef0123456789abcdef0123456789.txt', null, 'never'));
		$this->setDefaults(['routing.reserved_paths' => ['/future-section/']]);
		self::assertSame(['reserved'], $this->reasons('/future-section/'));
		self::assertSame(['reserved'], $this->reasons('/Future-Section/a/'));
		self::assertSame([], $this->reasons('/future-sectionx/'));
	}

	public function testRoutesOfOtherLandingsAndOwnRoutes(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->reserve($a, ['path' => '/promo/']);
		self::assertSame(['working'], $this->reasons('/promo/', $b));
		self::assertSame(['working'], $this->reasons('/PROMO', $b), 'same address in another form');
		$own = $this->routes()->check('/promo/', $a);
		self::assertTrue($own['available'], 'the landing\'s own reservation is not a conflict');
		self::assertNotNull($own['owned_route']);

		$this->routes()->activate($a, ['path' => '/promo/']);
		self::assertSame(['landing'], $this->reasons('/promo/', $b));

		$this->routes()->createRedirect(['source' => '/old/', 'target' => ['landing_id' => $a]]);
		self::assertSame(['redirect'], $this->reasons('/old/', $b));

		$this->routes()->retire($a, '410');
		self::assertSame(['gone'], $this->reasons('/promo/', $b));
		$this->routes()->activate($a, ['path' => '/promo/']);
		$this->routes()->retire($a, '404');
		self::assertSame(['notfound'], $this->reasons('/promo/', $b));
	}

	public function testCheckChangesNothing(): void
	{
		$this->probe->addPost('visa-run', 101);
		$this->routes()->check('/visa-run/');
		$this->routes()->check('/free-path/', self::landingId());
		self::assertSame([], $this->store->rows);
		self::assertSame([], $this->journal());
		self::assertSame([], $this->purges());
	}

	public function testWordPressChecksAreMemoizedPerRequest(): void
	{
		$p = PathNormalizer::normalize('/promo-x/');
		$this->checker()->check($p);
		$calls = $this->probe->calls;
		$this->checker()->check($p, self::landingId());
		self::assertSame($calls, $this->probe->calls);
	}

	public function testFrontPageAllowedOnlyByLockedDefault(): void
	{
		$res = $this->routes()->check('/');
		self::assertFalse($res['available']);
		$this->expectException(\AsiaDevTeam\LandingBuilder\Core\TrlException::class);
		$this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class)->apply(['routing.allow_front_page' => true]);
	}
}
