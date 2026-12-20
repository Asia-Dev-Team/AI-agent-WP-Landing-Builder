<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\PathNormalizer;

final class PathNormalizerTest extends TestCase
{
	private array $catalog = [];

	protected function setUp(): void
	{
		$this->catalog = (new \ReflectionProperty(\AsiaDevTeam\LandingBuilder\Core\Errors::class, 'catalog'))->getValue();
		\AsiaDevTeam\LandingBuilder\Routing\RoutingModule::registerErrors();
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(\AsiaDevTeam\LandingBuilder\Core\Errors::class, 'catalog'))->setValue(null, $this->catalog);
	}

	/** Example structures: all accepted as given, case kept, trailing slash by the policy. */
	#[DataProvider('structures')]
	public function testTzStructures(string $in, string $canonical): void
	{
		self::assertSame($canonical, PathNormalizer::normalize($in)->canonical);
	}

	public static function structures(): array
	{
		return [
			'root slug' => ['/spring-sale/', '/spring-sale/'],
			'slug/lang' => ['/visa/en/', '/visa/en/'],
			'slug-lang' => ['/visa-en', '/visa-en/'],
			'lang/slug' => ['/en/visa/', '/en/visa/'],
			'section/slug' => ['/tours/phi-phi/', '/tours/phi-phi/'],
			'section/slug/lang' => ['/tours/phi-phi/ru/', '/tours/phi-phi/ru/'],
			'case kept' => ['/Tours/Phi-Phi/', '/Tours/Phi-Phi/'],
			'unicode' => ['/туры/пхи-пхи/', '/%D1%82%D1%83%D1%80%D1%8B/%D0%BF%D1%85%D0%B8-%D0%BF%D1%85%D0%B8/'],
			'lower hex → upper' => ['/%d1%82%d1%83/', '/%D1%82%D1%83/'],
			'encoded unreserved decoded' => ['/pr%6Fmo%2D1/', '/promo-1/'],
			'double slashes' => ['//a///b//', '/a/b/'],
			'sub-delims literal' => ["/a,b;c=d:e@f!g\$h&i'j(k)l+m/", "/a,b;c=d:e@f!g\$h&i'j(k)l+m/"],
			'space and star encoded' => ['/a b*/', '/a%20b%2A/'],
			'literal percent' => ['/100%25/', '/100%25/'],
		];
	}

	public function testPolicyNever(): void
	{
		self::assertSame('/promo.html', PathNormalizer::normalize('/promo.html/', PathNormalizer::NEVER)->canonical);
		self::assertSame('/', PathNormalizer::normalize('/', PathNormalizer::NEVER)->canonical);
		self::assertSame('/', PathNormalizer::normalize('//', PathNormalizer::ALWAYS)->canonical);
	}

	public function testNfcAndKeyAreCaseAndFormInsensitive(): void
	{
		$nfd = "/cafe\u{0301}/";
		$nfc = "/caf\u{00E9}/";
		$a = PathNormalizer::normalize($nfd);
		$b = PathNormalizer::normalize($nfc);
		self::assertSame($b->canonical, $a->canonical);
		self::assertSame('/caf%C3%A9/', $a->canonical);
		self::assertSame(PathNormalizer::normalize('/CAFÉ')->key, $a->key);
		self::assertSame('/café', $a->key);
		self::assertSame($a->hash(), PathNormalizer::normalize('/Caf%C3%A9', PathNormalizer::NEVER)->hash(), 'trailing slash and case do not change the address');
		self::assertSame('/', PathNormalizer::normalize('/')->key);
	}

	public function testDisplayAndSegments(): void
	{
		$p = PathNormalizer::normalize('/Туры/%D0%BF%D1%85%D0%B8/');
		self::assertSame('/Туры/пхи/', $p->display);
		self::assertSame(['Туры', 'пхи'], $p->segments);
		self::assertSame(['туры', 'пхи'], $p->lowerSegments());
		self::assertTrue($p->hasEncoded());
		self::assertFalse(PathNormalizer::normalize('/promo/')->hasEncoded());
	}

	#[DataProvider('invalid')]
	public function testInvalid(string $in, string $reason): void
	{
		try {
			PathNormalizer::normalize($in, PathNormalizer::ALWAYS, '/route/path');
			self::fail('no exception');
		} catch (TrlException $e) {
			self::assertSame('trl_route_invalid_path', $e->errorCode);
			self::assertSame($reason, $e->errors[0]['reason']);
			self::assertSame('/route/path', $e->errors[0]['path']);
			self::assertSame(422, $e->status());
		}
	}

	public static function invalid(): array
	{
		return [
			'empty' => ['', 'empty'],
			'relative' => ['promo/', 'not_absolute'],
			'url' => ['https://site.example/promo/', 'not_absolute'],
			'query' => ['/promo/?a=1', 'query_not_allowed'],
			'fragment' => ['/promo/#x', 'fragment_not_allowed'],
			'encoded slash' => ['/a%2Fpurge%2Fb/', 'encoded_slash'],
			'encoded slash lower' => ['/a%2fb/', 'encoded_slash'],
			'encoded backslash' => ['/a%5Cb/', 'backslash'],
			'backslash' => ['/a\\b/', 'backslash'],
			'nul' => ['/a%00b/', 'control_character'],
			'newline' => ["/a\nb/", 'control_character'],
			'encoded newline' => ['/a%0Ab/', 'control_character'],
			'bidi override' => ["/a\u{202E}b/", 'control_character'],
			'dot' => ['/a/./b/', 'dot_segment'],
			'dotdot' => ['/a/../b/', 'dot_segment'],
			'encoded dotdot' => ['/a/%2E%2E/b/', 'dot_segment'],
			'broken percent' => ['/a%G1/', 'invalid_percent_encoding'],
			'truncated percent' => ['/a%4/', 'invalid_percent_encoding'],
			'bad utf8' => ['/%C3%28/', 'invalid_utf8'],
			'too long' => ['/' . str_repeat('я', 400) . '/', 'too_long'],
		];
	}

	public function testBadPolicy(): void
	{
		$this->expectException(TrlException::class);
		PathNormalizer::normalize('/a/', 'sometimes');
	}

	public function testParseRequestKeepsTrailingSlashAndRejectsQuietly(): void
	{
		self::assertSame('/Promo', PathNormalizer::parseRequest('/Promo')->canonical);
		self::assertSame('/promo/', PathNormalizer::parseRequest('/promo//')->canonical);
		self::assertNull(PathNormalizer::parseRequest('/a%2Fb/'));
		self::assertNull(PathNormalizer::parseRequest('/../etc/'));
		self::assertSame('/%D0%BF/', PathNormalizer::parseRequest("/\u{043F}/")->canonical, 'raw UTF-8 in REQUEST_URI is normalized to the encoded form');
	}

	public function testPurgeEncodeDoublesPercent(): void
	{
		self::assertSame('/%25D0%25BF/', PathNormalizer::purgeEncode('/%D0%BF/'));
		self::assertSame('/promo/', PathNormalizer::purgeEncode('/promo/'));
	}
}
