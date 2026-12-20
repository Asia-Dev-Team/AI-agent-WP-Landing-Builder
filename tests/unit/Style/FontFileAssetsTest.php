<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFile;
use AsiaDevTeam\LandingBuilder\Tests\Style\Support\StyleTestCase;

/** Проверка файлов шрифтов, запись файлов в uploads, сборка JS. */
final class FontFileAssetsTest extends TestCase
{
	private string $dir = '';

	protected function setUp(): void
	{
		$this->dir = StyleTestCase::tempDir();
	}

	protected function tearDown(): void
	{
		StyleTestCase::rmdir($this->dir);
	}

	public function testWoff(): void
	{
		$r = FontFile::inspect(StyleTestCase::woff(), 1 << 20);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertSame('woff', $r['format']);
		self::assertSame('truetype', $r['flavor']);
		self::assertFalse($r['variable']);
		self::assertSame(hash('sha256', StyleTestCase::woff()), $r['sha256']);
	}

	public function testVariableWoffAxes(): void
	{
		$r = FontFile::inspect(StyleTestCase::woff(true), 1 << 20);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertTrue($r['variable']);
		self::assertSame([['tag' => 'wght', 'min' => 100.0, 'default' => 400.0, 'max' => 900.0]], $r['axes']);
	}

	public function testHugeFvarIsNotUnpacked(): void
	{
		$r = FontFile::inspect(StyleTestCase::woff(true, "\x00\x01\x00\x00", 70000), 1 << 20);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertTrue($r['variable'], 'still a variable font');
		self::assertSame([], $r['axes'], 'an fvar over 64 KB is not unpacked');
	}

	public function testWoff2(): void
	{
		$r = FontFile::inspect(StyleTestCase::woff2(true), 1 << 20);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertSame('woff2', $r['format']);
		self::assertTrue($r['variable']);
		self::assertContains('fvar', $r['tables']);
		self::assertFalse(FontFile::inspect(StyleTestCase::woff2(), 1 << 20)['variable']);
	}

	public function testRejected(): void
	{
		$woff = StyleTestCase::woff();
		$cases = [
			'ttf' => "\x00\x01\x00\x00" . str_repeat("\0", 100),
			'svg' => '<svg onload=alert(1)>',
			'padded' => $woff . 'xx',
			'truncated' => substr($woff, 0, 40),
			'bad flavor' => StyleTestCase::woff(false, 'abcd'),
			'collection' => substr_replace(StyleTestCase::woff2(), 'ttcf', 4, 4),
			'empty' => '',
		];
		foreach ($cases as $name => $data) {
			self::assertFalse(FontFile::inspect($data, 1 << 20)['ok'], $name);
		}
		self::assertSame('too_large', FontFile::inspect($woff, 10)['reason']);
		self::assertSame('not_woff', FontFile::inspect('<?php echo 1;', 1000)['reason']);
		$outside = substr_replace($woff, pack('N', 100000), 44 + 4, 4);   // table offset beyond the file
		self::assertSame('bad_font', FontFile::inspect($outside, 1 << 20)['reason']);
	}

	public function testDescriptors(): void
	{
		self::assertSame('100 900', FontFaces::descriptor('weight', '100  900'));
		self::assertSame('400', FontFaces::descriptor('weight', 400));
		self::assertNull(FontFaces::descriptor('weight', '900 100'));
		self::assertNull(FontFaces::descriptor('weight', '1200'));
		self::assertSame('oblique 0deg 12deg', FontFaces::descriptor('style', 'oblique 0deg 12deg'));
		self::assertNull(FontFaces::descriptor('style', 'oblique 100deg'));
		self::assertSame('75% 125%', FontFaces::descriptor('stretch', '75% 125%'));
		self::assertSame('U+0000-00FF,U+0400-04FF,U+4??', FontFaces::unicodeRange('U+0000-00ff, u+0400-04FF, U+4??'));
		self::assertNull(FontFaces::unicodeRange('U+110000'));
		self::assertNull(FontFaces::unicodeRange('U+00FF-0000'));
		self::assertNull(FontFaces::unicodeRange('U+00;}body{'));
		self::assertTrue(FontFaces::validFamily('Open Sans'));
		self::assertTrue(FontFaces::validFamily('Манрооп'));
		self::assertFalse(FontFaces::validFamily('serif'));
		self::assertFalse(FontFaces::validFamily('a"b'));
		self::assertFalse(FontFaces::validFamily('a;}b{'));
	}

	public function testAssetStoreAtomicAndIdempotent(): void
	{
		$store = new AssetStore($this->dir, 'http://example.test/wp-content/uploads');
		$r = $store->put('trl/css', 'abc.css', 'a{}');
		self::assertTrue($r['written']);
		self::assertSame('a{}', file_get_contents($this->dir . '/trl/css/abc.css'));
		self::assertSame('http://example.test/wp-content/uploads/trl/css/abc.css', $r['url']);
		self::assertSame('/wp-content/uploads/trl/css/abc.css', $store->relativeUrl('trl/css', 'abc.css'));
		self::assertFalse($store->put('trl/css', 'abc.css', 'a{}')['written']);
		self::assertSame([], glob($this->dir . '/trl/css/.trl-*') ?: []);
		self::assertSame('0644', substr(sprintf('%o', fileperms($this->dir . '/trl/css/abc.css')), -4));
		foreach (['../x', 'a/../../x', '.htaccess'] as $bad) {
			try {
				$store->put('trl/css', $bad, 'x');
				self::fail("accepted {$bad}");
			} catch (\InvalidArgumentException) {
				self::assertFileDoesNotExist($this->dir . '/x');
			}
		}
		$this->expectException(\InvalidArgumentException::class);
		$store->put('plugins', 'x.php', '<?php');
	}

	public function testAssetStorePrune(): void
	{
		$store = new AssetStore($this->dir, '/u');
		$store->put('trl/js', 'old.js', 'x');
		$store->put('trl/js', 'keep.js', 'y');
		touch($this->dir . '/trl/js/old.js', time() - 3600);
		touch($this->dir . '/trl/js/keep.js', time() - 3600);
		self::assertSame(['old.js'], $store->prune('trl/js', ['keep.js'], 60));
		self::assertFileExists($this->dir . '/trl/js/keep.js');
	}

}
