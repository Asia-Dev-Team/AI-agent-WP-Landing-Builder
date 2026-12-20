<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService;

#[CoversClass(EmbedService::class)]
final class EmbedServiceTest extends TestCase
{
	/** @return array<string, array{string, string, string}> */
	public static function sources(): array
	{
		return [
			'youtube watch' => ['https://www.youtube.com/watch?v=aqz-KE-bpKQ&t=90s', 'youtube', 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?rel=0&start=90'],
			'youtu.be' => ['https://youtu.be/aqz-KE-bpKQ', 'youtube', 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?rel=0'],
			'youtube shorts' => ['https://youtube.com/shorts/aqz-KE-bpKQ', 'youtube', 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?rel=0'],
			'youtube embed' => ['https://www.youtube.com/embed/aqz-KE-bpKQ?list=PL1234567890abc', 'youtube', 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?rel=0&list=PL1234567890abc'],
			'vimeo' => ['https://vimeo.com/76979871', 'vimeo', 'https://player.vimeo.com/video/76979871?dnt=1'],
			'vimeo unlisted' => ['https://vimeo.com/76979871/abcdef1234', 'vimeo', 'https://player.vimeo.com/video/76979871?h=abcdef1234&dnt=1'],
			'vimeo player' => ['https://player.vimeo.com/video/76979871?h=abcdef1234', 'vimeo', 'https://player.vimeo.com/video/76979871?h=abcdef1234&dnt=1'],
			'rutube' => ['https://rutube.ru/video/0123456789abcdef0123456789abcdef/', 'rutube', 'https://rutube.ru/play/embed/0123456789abcdef0123456789abcdef'],
			'rutube private' => ['https://rutube.ru/video/private/0123456789abcdef0123456789abcdef/?p=Key_1', 'rutube', 'https://rutube.ru/play/embed/0123456789abcdef0123456789abcdef?p=Key_1'],
			'vk video' => ['https://vk.com/video-12345_67890', 'vk_video', 'https://vkvideo.ru/video_ext.php?oid=-12345&id=67890'],
			'vk wall z' => ['https://vk.com/wall-1_2?z=video-12345_67890%2Fpl', 'vk_video', 'https://vkvideo.ru/video_ext.php?oid=-12345&id=67890'],
			'vk ext' => ['https://vkvideo.ru/video_ext.php?oid=-12345&id=67890&hash=abc123def', 'vk_video', 'https://vkvideo.ru/video_ext.php?oid=-12345&id=67890&hash=abc123def'],
			'google maps embed' => ['https://www.google.com/maps/embed?pb=!1m18!1m12', 'google_maps', 'https://www.google.com/maps/embed?pb=!1m18!1m12'],
			'google maps output' => ['https://maps.google.com/maps?q=8.11,98.31&z=14&output=embed', 'google_maps', 'https://maps.google.com/maps?q=8.11,98.31&z=14&output=embed'],
			'yandex share' => ['https://yandex.ru/maps/?ll=98.31,8.11&z=14&pt=98.31,8.11', 'yandex_maps', 'https://yandex.ru/map-widget/v1/?ll=98.31%2C8.11&z=14&pt=98.31%2C8.11'],
			'yandex widget' => ['https://yandex.ru/map-widget/v1/?um=constructor%3Aabc', 'yandex_maps', 'https://yandex.ru/map-widget/v1/?um=constructor%3Aabc'],
			'osm hash' => ['https://www.openstreetmap.org/#map=15/8.11/98.31', 'osm', 'https://www.openstreetmap.org/export/embed.html?bbox=98.299014%2C8.104507%2C98.320986%2C8.115493&layer=mapnik&marker=8.11%2C98.31'],
		];
	}

	#[DataProvider('sources')]
	public function testRecognizedSources(string $url, string $provider, string $embed): void
	{
		$m = (new EmbedService())->match($url);
		self::assertNotNull($m, $url);
		self::assertSame($provider, $m['provider']);
		self::assertSame($embed, $m['embed']);
		self::assertStringStartsWith('https://', $m['open']);
	}

	/** @return array<string, array{string}> */
	public static function refused(): array
	{
		return [
			'other host' => ['https://evil.test/embed/x'],
			'lookalike host' => ['https://youtube.com.evil.test/watch?v=aqz-KE-bpKQ'],
			'javascript' => ['javascript:alert(1)'],
			'data' => ['data:text/html,<script>alert(1)</script>'],
			'bad youtube id' => ['https://www.youtube.com/watch?v=<script>'],
			'quote injection' => ['https://www.youtube.com/embed/aqz-KE-bpKQ"onload="x'],
			'credentials' => ['https://user:pass@www.youtube.com/watch?v=aqz-KE-bpKQ'],
			'yandex without params' => ['https://yandex.ru/maps/'],
			'google search' => ['https://www.google.com/search?q=x'],
		];
	}

	#[DataProvider('refused')]
	public function testOtherAddressesAreRefused(string $url): void
	{
		self::assertNull((new EmbedService())->match($url));
	}

	public function testDisabledProviderAndCoordinates(): void
	{
		$e = new EmbedService(['osm', 'google_maps']);
		self::assertNull($e->match('https://youtu.be/aqz-KE-bpKQ'));
		self::assertSame(['osm', 'google_maps'], $e->providerIds());
		$m = $e->mapFromCoordinates('google_maps', 8.1132, 98.3169, 15);
		self::assertSame('https://maps.google.com/maps?q=8.1132%2C98.3169&z=15&output=embed', $m['embed']);
		self::assertNull($e->mapFromCoordinates('yandex_maps', 1.0, 2.0));
		self::assertNull($e->mapFromCoordinates('osm', null, null, 10, 'Springfield'));
	}

	public function testIframeAttributes(): void
	{
		$e = new EmbedService();
		$html = $e->iframe($e->match('https://youtu.be/aqz-KE-bpKQ'), 'Видео "тест"');
		self::assertStringContainsString('loading="lazy"', $html);
		self::assertStringContainsString('referrerpolicy="strict-origin-when-cross-origin"', $html);
		self::assertStringContainsString('sandbox="allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox"', $html);
		self::assertStringContainsString('title="Видео &quot;тест&quot;"', $html);
		self::assertStringContainsString('allowfullscreen', $html);
		self::assertStringNotContainsString('allow-top-navigation', $html);
	}

	public function testFacadeIsALinkWithDeferredPlayer(): void
	{
		$e = new EmbedService(EmbedService::BUILTIN, [], false);
		$html = $e->facade($e->match('https://youtu.be/aqz-KE-bpKQ'), 'Тур', 'Смотреть видео: Тур', null);
		self::assertStringStartsWith('<a class="trl-embed__facade" href="https://www.youtube.com/watch?v=aqz-KE-bpKQ"', $html);
		self::assertStringContainsString('data-trl-embed-src="https://www.youtube.com/embed/aqz-KE-bpKQ?rel=0&amp;autoplay=1"', $html);
		self::assertStringContainsString('aria-label="Смотреть видео: Тур"', $html);
		self::assertStringContainsString('src="https://i.ytimg.com/vi/aqz-KE-bpKQ/hqdefault.jpg"', $html);
		self::assertStringNotContainsString('<iframe', $html);
	}

	public function testExtraProviders(): void
	{
		$e = new EmbedService(EmbedService::BUILTIN, [['id' => 'tour', 'title' => 'Tour', 'kind' => 'other', 'hosts' => ['tours.example.test'], 'path_prefixes' => ['/embed/'], 'sandbox' => 'allow-scripts allow-top-navigation', 'allow' => 'fullscreen; camera']]);
		$m = $e->match('https://tours.example.test/embed/42');
		self::assertSame('tour', $m['provider']);
		self::assertSame('allow-scripts', $m['sandbox']);
		self::assertSame('fullscreen', $m['allow']);
		self::assertNull($e->match('http://tours.example.test/embed/42'), 'https only');
		self::assertNull($e->match('https://tours.example.test/other/42'));
	}

	public function testEmptySandboxIsTheStrictestNotNone(): void
	{
		$e = new EmbedService(EmbedService::BUILTIN, [['id' => 'tour', 'title' => 'Tour', 'kind' => 'other', 'hosts' => ['tours.example.test'], 'sandbox' => 'allow-top-navigation']]);
		$m = $e->match('https://tours.example.test/embed/42');
		self::assertSame('', $m['sandbox']);
		self::assertStringContainsString(' sandbox=""', $e->iframe($m, 'Tour'));
		self::assertStringContainsString(' data-trl-embed-sandbox=""', $e->facade($m, 'Tour', 'Play', null));
	}
}
