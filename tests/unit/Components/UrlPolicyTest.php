<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Components\UrlPolicy;

#[CoversClass(UrlPolicy::class)]
final class UrlPolicyTest extends TestCase
{
	public function testLinks(): void
	{
		$p = new UrlPolicy(['http', 'https', 'mailto', 'tel', 'javascript'], [], 'example.test');
		self::assertSame(['http', 'https', 'mailto', 'tel'], $p->protocols(), 'forbidden schemes are never allowed');
		foreach (['https://example.test/a?b=1#c', 'mailto:a@b.test', 'tel:+15550100', '/path/', '#anchor', '?q=1', 'page/', '//cdn.example.test/x', '/велопрокат/'] as $ok) {
			self::assertTrue($p->check($ok)['ok'], $ok);
		}
		foreach (['javascript:alert(1)', ' JAVASCRIPT:alert(1)', "java\tscript:alert(1)", 'data:text/html,x', 'vbscript:x', 'file:///etc/passwd', 'ftp://x', "https://a\x01b", 'a:b/c'] as $bad) {
			self::assertFalse($p->check($bad)['ok'], $bad);
		}
		self::assertTrue($p->check("java\tscript:alert(1)")['dangerous']);
	}

	public function testImages(): void
	{
		$p = new UrlPolicy(['https'], ['cdn.example.test'], 'example.test');
		self::assertTrue($p->check('https://example.test/a.png', 'image')['ok']);
		self::assertTrue($p->check('https://cdn.example.test/a.png', 'image')['ok']);
		self::assertTrue($p->check('/wp-content/uploads/a.png', 'image')['ok']);
		self::assertFalse($p->check('https://tracker.test/p.gif', 'image')['ok']);
		self::assertFalse($p->check('//tracker.test/p.gif', 'image')['ok']);
		self::assertFalse($p->check('mailto:a@b.test', 'image')['ok']);
		self::assertSame('external_image', $p->check('\\/tracker.test/p.gif', 'image')['reason'], 'browsers read \\ as /');
		self::assertSame('external_image', $p->check('https://tracker.test\\@example.test/p.gif', 'image')['reason']);
		self::assertSame('userinfo', $p->check('https://u@example.test/p.gif', 'image')['reason']);
		self::assertSame('userinfo', $p->check('https://example.test@tracker.test/', 'link')['reason']);
		self::assertSame('https://example.test/a/b.png?q=a\\b', $p->check('https://example.test/a\\b.png?q=a\\b', 'image')['url'], 'the query keeps its backslashes');
	}
}
