<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Style\Identity\IdentityHead;
use AsiaDevTeam\LandingBuilder\Style\Identity\Manifest;
use AsiaDevTeam\LandingBuilder\Style\Identity\ManifestPublisher;
use AsiaDevTeam\LandingBuilder\Tests\Style\Support\StyleTestCase;

/** Визуальная самостоятельность: иконки, theme-color, манифест. */
final class IdentityTest extends StyleTestCase
{
	private function doc(array $identity): array
	{
		return ['format_version' => 1, 'meta' => ['name' => 'Велопрокат', 'lang' => 'ru', 'region' => 'TH'], 'identity' => $identity];
	}

	/** @return array<string, string> key => html */
	private function head(array $doc, string $mode = RenderContext::PREVIEW, string $url = 'http://example.test/spring-sale/', ?RenderContext &$ctx = null): array
	{
		$ctx = $this->ctx($doc, $mode, null, $url);
		$out = [];
		foreach ($this->c->get(IdentityHead::class)->head(new ComputedState($doc), $ctx) as $t) {
			self::assertInstanceOf(HeadTag::class, $t);
			$out[(string) $t->key] = $t->html();
		}
		return $out;
	}

	public function testIconsThemeColorAndScheme(): void
	{
		$h = $this->head($this->doc([
			'favicon' => ['attachment' => 7],
			'apple_touch_icon' => ['attachment' => 9],
			'icons' => [['attachment' => 8, 'sizes' => '192x192'], ['attachment' => 8, 'rel' => 'apple-touch-icon', 'sizes' => '152x152']],
			'theme_color' => [['color' => '#ffffff', 'media' => '(prefers-color-scheme: light)'], ['color' => '#111111', 'media' => '(prefers-color-scheme: dark)']],
			'color_scheme' => 'light dark',
		]), RenderContext::PREVIEW, '', $ctx);
		self::assertSame('<link rel="icon" href="http://example.test/wp-content/uploads/2026/12/favicon.ico" type="image/x-icon">', $h['link:icon:favicon']);
		self::assertSame('<link rel="apple-touch-icon" href="http://example.test/wp-content/uploads/2026/12/apple.png" sizes="180x180">', $h['link:apple-touch-icon:180x180']);
		self::assertSame('<link rel="icon" href="http://example.test/wp-content/uploads/2026/12/icon-192.png" sizes="192x192" type="image/png">', $h['link:icon:192x192']);
		self::assertArrayHasKey('link:apple-touch-icon:152x152', $h);
		self::assertSame('<meta name="theme-color" content="#111111" media="(prefers-color-scheme: dark)">', $h['meta:name=theme-color:(prefers-color-scheme: dark)']);
		self::assertSame('<meta name="color-scheme" content="light dark">', $h['meta:name=color-scheme']);
		self::assertArrayNotHasKey('link:manifest', $h);
		$deps = array_column($ctx->dependencies(), 'id');
		self::assertContains('7', $deps);
		self::assertContains('9', $deps);
	}

	public function testNoSiteFaviconByDefault(): void
	{
		$h = $this->head($this->doc([]));
		self::assertSame('<link rel="icon" href="data:image/x-icon;base64,">', $h['link:icon:favicon']);
		$this->c->get(Defaults::class)->apply(['style.favicon_fallback' => 'site']);
		self::assertSame([], $this->head($this->doc([])));
	}

	public function testMissingAttachmentIsAWarning(): void
	{
		$this->head($this->doc(['favicon' => ['attachment' => 404]]), RenderContext::PREVIEW, '', $ctx);
		self::assertSame('trl_identity_media_missing', $ctx->issues()[0]['code']);
	}

	public function testManifestPreviewIsDataUrl(): void
	{
		$doc = $this->doc(['theme_color' => '#0a7cff', 'icons' => [['attachment' => 8, 'purpose' => 'any maskable']], 'manifest' => ['short_name' => 'Велопрокат', 'background_color' => '#ffffff']]);
		$h = $this->head($doc);
		self::assertMatchesRegularExpression('#^<link rel="manifest" href="data:application/manifest\+json;base64,[A-Za-z0-9+/=]+">$#', $h['link:manifest']);
		preg_match('#base64,([^"]+)#', $h['link:manifest'], $m);
		$manifest = json_decode((string) base64_decode($m[1]), true);
		self::assertSame([
			'name' => 'Велопрокат',
			'short_name' => 'Велопрокат',
			'id' => '/spring-sale/',
			'start_url' => '/spring-sale/',
			'scope' => '/spring-sale/',
			'display' => 'standalone',
			'background_color' => '#ffffff',
			'theme_color' => '#0a7cff',
			'lang' => 'ru-TH',
			'icons' => [['src' => 'http://example.test/wp-content/uploads/2026/12/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable']],
		], $manifest);
		self::assertSame('<meta name="theme-color" content="#0a7cff">', $h['meta:name=theme-color']);
	}

	public function testManifestFileOnPublicPage(): void
	{
		$doc = $this->doc(['manifest' => ['enabled' => true, 'start_url' => 'http://example.test/spring-sale/?utm_source=pwa', 'display' => 'minimal-ui']]);
		$h = $this->head($doc, RenderContext::PUBLIC);
		self::assertMatchesRegularExpression('#href="/wp-content/uploads/trl/manifests/lnd_test-[0-9a-f]{16}\.webmanifest"#', $h['link:manifest']);
		preg_match('#href="([^"]+)"#', $h['link:manifest'], $m);
		$json = json_decode((string) file_get_contents($this->uploads . substr($m[1], strlen('/wp-content/uploads'))), true);
		self::assertSame('/spring-sale/?utm_source=pwa', $json['start_url']);
		self::assertSame('minimal-ui', $json['display']);
		// an external start_url is not taken
		$doc['identity']['manifest']['start_url'] = 'https://evil.example/';
		$h = $this->head($doc, RenderContext::PUBLIC);
		preg_match('#href="([^"]+)"#', $h['link:manifest'], $m);
		$json = json_decode((string) file_get_contents($this->uploads . substr($m[1], strlen('/wp-content/uploads'))), true);
		self::assertSame('/spring-sale/', $json['start_url']);
		// disabled
		self::assertArrayNotHasKey('link:manifest', $this->head($this->doc(['manifest' => ['enabled' => false]]), RenderContext::PUBLIC));
	}

	public function testPublishHookWritesTheSameFileAfterCommit(): void
	{
		$doc = $this->doc(['manifest' => ['name' => 'X']]);
		$hook = new ManifestPublisher($this->c);
		Tx::run(function () use ($hook, $doc): void {
			$hook->onPublish(['id' => 'lnd_test', 'project_id' => 'prj_test'], ['id' => 'ver_1', 'snapshot' => ['document' => $doc]], 'http://example.test/spring-sale/');
			self::assertDirectoryDoesNotExist($this->uploads . '/trl/manifests');
		});
		$h = $this->head($doc, RenderContext::PUBLIC);
		preg_match('#/trl/manifests/([^"]+)"#', $h['link:manifest'], $m);
		self::assertSame([$m[1]], array_values(array_diff(scandir($this->uploads . '/trl/manifests') ?: [], ['.', '..', '.trl.lock'])));
		self::assertSame(Manifest::fileName('lnd_test', Manifest::json(['name' => 'X', 'id' => '/spring-sale/', 'start_url' => '/spring-sale/', 'scope' => '/spring-sale/', 'display' => 'standalone', 'lang' => 'ru-TH'])), $m[1]);
		$hook->onUnpublish(['id' => 'lnd_test'], '410', null);
	}
}
