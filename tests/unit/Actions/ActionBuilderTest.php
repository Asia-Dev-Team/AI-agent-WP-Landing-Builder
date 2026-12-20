<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Actions\ActionBuilder;
use AsiaDevTeam\LandingBuilder\Actions\BuildContext;
use AsiaDevTeam\LandingBuilder\Actions\Support\Url;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Types\MapLinks;
use AsiaDevTeam\LandingBuilder\Actions\Types\Messengers;

/** Every action type gives a correct link: encoding, UTM, parameters, messengers, fallbacks, place values. */
#[CoversClass(ActionBuilder::class)]
#[CoversClass(BuildContext::class)]
#[CoversClass(Url::class)]
#[CoversClass(ActionTypes::class)]
#[CoversClass(Messengers::class)]
#[CoversClass(MapLinks::class)]
final class ActionBuilderTest extends TestCase
{
	private const TARGET = 'lnd_00000000000000000000000002';

	private function build(array $action, array $nodes = [], array $place = [], ?callable $landing = null): array
	{
		$b = new ActionBuilder(new ActionTypes(), new Messengers(), new MapLinks());
		$landing ??= static fn (string $id): ?array => $id === self::TARGET ? ['url' => 'https://example.test/bike-rental/', 'status' => 'published', 'project_id' => 'prj_1', 'name' => 'Bike rental'] : null;
		$bc = new BuildContext($nodes, $landing, 'prj_1', null, $place + ['node.id' => 'n_btn', 'action.id' => 'act'], ['home' => 'https://example.test']);
		return $b->build($action, $bc);
	}

	/** @return iterable<string, array{array, ?string}> */
	public static function links(): iterable
	{
		yield 'internal by landing + utm + anchor' => [['type' => 'internal', 'landing' => self::TARGET, 'anchor' => 'prices', 'utm' => ['source' => 'landing', 'campaign' => 'лето 2026']], 'https://example.test/bike-rental/?utm_source=landing&utm_campaign=%D0%BB%D0%B5%D1%82%D0%BE%202026#prices'];
		yield 'internal by path' => [['type' => 'internal', 'path' => '/о нас/'], 'https://example.test/%D0%BE%20%D0%BD%D0%B0%D1%81/'];
		yield 'external params replace and remove' => [['type' => 'external', 'url' => 'https://partner.example/book?ref=old&x=1&drop=2', 'params' => ['ref' => 'exampletravel', 'q' => 'a&b'], 'params_remove' => ['drop']], 'https://partner.example/book?x=1&ref=exampletravel&q=a%26b'];
		yield 'external IDN host' => [['type' => 'external', 'url' => 'https://пример.рф/путь'], 'https://xn--e1afmkfd.xn--p1ai/%D0%BF%D1%83%D1%82%D1%8C'];
		yield 'anchor' => [['type' => 'anchor', 'anchor' => 'faq'], '#faq'];
		yield 'whatsapp with message' => [['type' => 'messenger', 'messenger' => 'whatsapp', 'to' => '+1 (555) 01-00', 'message' => "Здравствуйте!\nВелопрокат & отель"], 'https://wa.me/15550100?text=%D0%97%D0%B4%D1%80%D0%B0%D0%B2%D1%81%D1%82%D0%B2%D1%83%D0%B9%D1%82%D0%B5%21%0A%D0%92%D0%B5%D0%BB%D0%BE%D0%BF%D1%80%D0%BE%D0%BA%D0%B0%D1%82%20%26%20%D0%BE%D1%82%D0%B5%D0%BB%D1%8C'];
		yield 'telegram username' => [['type' => 'messenger', 'messenger' => 'telegram', 'to' => '@exampletravel_bot'], 'https://t.me/exampletravel_bot'];
		yield 'telegram phone' => [['type' => 'messenger', 'messenger' => 'telegram', 'to' => '+15550100'], 'https://t.me/+15550100'];
		yield 'max' => [['type' => 'messenger', 'messenger' => 'max', 'to' => 'exampletravel'], 'https://max.ru/exampletravel'];
		yield 'viber → fallback, app link in the client part' => [['type' => 'messenger', 'messenger' => 'viber', 'to' => '+15550100', 'fallback' => 'https://example.test/contacts/'], 'https://example.test/contacts/'];
		yield 'phone' => [['type' => 'phone', 'to' => '+1 555 0100'], 'tel:+15550100'];
		yield 'email RFC 6068' => [['type' => 'email', 'to' => 'info@example.test, sales@example.test', 'cc' => 'boss@example.test', 'subject' => 'Заказ & вопрос', 'message' => "Строка 1\nСтрока 2"], 'mailto:info@example.test,sales@example.test?cc=boss@example.test&subject=%D0%97%D0%B0%D0%BA%D0%B0%D0%B7%20%26%20%D0%B2%D0%BE%D0%BF%D1%80%D0%BE%D1%81&body=%D0%A1%D1%82%D1%80%D0%BE%D0%BA%D0%B0%201%0D%0A%D0%A1%D1%82%D1%80%D0%BE%D0%BA%D0%B0%202'];
		yield 'map google query' => [['type' => 'map', 'map' => ['provider' => 'google', 'query' => 'Main Street, Springfield']], 'https://www.google.com/maps/search/?api=1&query=Main%20Street%2C%20Springfield'];
		yield 'map yandex coords' => [['type' => 'map', 'map' => ['provider' => 'yandex', 'lat' => 7.8961, 'lng' => 98.2966, 'zoom' => 15]], 'https://yandex.ru/maps/?pt=98.2966%2C7.8961&z=15&l=map'];
		yield 'map directions' => [['type' => 'map', 'map' => ['provider' => 'google', 'query' => 'Louvre', 'mode' => 'directions']], 'https://www.google.com/maps/dir/?api=1&destination=Louvre'];
	}

	#[DataProvider('links')]
	public function testLinks(array $action, ?string $href): void
	{
		$r = $this->build($action, ['n_faq' => ['id' => 'n_faq', 'anchor' => 'faq']]);
		self::assertSame([], array_filter($r['issues'], static fn (array $i): bool => $i['level'] === 'error'), json_encode($r['issues']) ?: '');
		self::assertSame($href, $r['href']);
	}

	public function testOpenModeTargetAndRel(): void
	{
		$r = $this->build(['type' => 'external', 'url' => 'https://partner.example/', 'attrs' => ['rel' => ['nofollow', 'sponsored', 'bogus'], 'title' => 'Партнёр']]);
		self::assertSame('_blank', $r['target']);
		self::assertSame(['nofollow', 'sponsored'], $r['rel']);
		self::assertSame('Партнёр', $r['attrs']['title']);
		self::assertNull($this->build(['type' => 'phone', 'to' => '+15550100', 'open' => 'new'])['target'], 'tel: never opens a tab');
		self::assertNull($this->build(['type' => 'internal', 'landing' => self::TARGET])['target']);
	}

	public function testVisitPlaceholdersBecomeClientTemplate(): void
	{
		$r = $this->build(['type' => 'external', 'url' => 'https://partner.example/?a=1', 'params' => ['src' => '{{visit.utm_source|direct}}', 'pos' => '{{node.id}}']]);
		self::assertSame('https://partner.example/?a=1&pos=n_btn&src=direct', $r['href'], 'server HTML: the default of the visit value, the place value');
		self::assertSame([['src', '{{visit.utm_source|direct}}']], $r['client']['tpl']['q']);
		self::assertSame('https://partner.example/?a=1&pos=n_btn', $r['client']['tpl']['base']);
	}

	public function testViberAppLinkAndMessageEncoding(): void
	{
		$r = $this->build(['type' => 'messenger', 'messenger' => 'viber', 'to' => '+15550100', 'message' => 'Привет']);
		self::assertSame('viber://chat?number=%2B15550100', $r['client']['app']['base']);
		self::assertSame([['draft', 'Привет']], $r['client']['app']['q']);
		self::assertSame('viber', $r['attrs']['data-trl-app']);
		self::assertNull($r['href'], 'no web link and no fallback — the client opens the app');
		self::assertSame('trl_actions_no_fallback', $r['issues'][0]['code'], 'no link for visitors without the app');
		self::assertSame([], $this->build(['type' => 'messenger', 'messenger' => 'viber', 'to' => '+15550100', 'fallback' => '/contacts/'])['issues']);
	}

	public function testModalCopyConsent(): void
	{
		$nodes = ['n_dlg' => ['id' => 'n_dlg', 'type' => 'modal', 'anchor' => 'order']];
		$m = $this->build(['type' => 'modal', 'modal' => 'n_dlg'], $nodes, ['node.type' => 'button']);
		self::assertSame(['data-trl-modal-open' => 'order', 'aria-haspopup' => 'dialog', 'aria-controls' => 'order', 'command' => 'show-modal', 'commandfor' => 'order'], $m['attrs']);
		self::assertSame(['modal'], $m['behaviors']);
		self::assertSame('#order', $this->build(['type' => 'modal', 'modal' => 'n_dlg'], $nodes, ['node.type' => 'link'])['href'], 'a link opens the dialog by its hash');
		self::assertSame('trl_actions_bad_modal', $this->build(['type' => 'modal', 'modal' => 'n_none'])['issues'][0]['code']);
		$c = $this->build(['type' => 'copy', 'value' => 'PROMO-{{node.id}}']);
		self::assertSame('PROMO-n_btn', $c['attrs']['data-trl-copy']);
		self::assertSame(['copy'], $c['behaviors']);
		$k = $this->build(['type' => 'consent', 'consent' => ['grant' => ['analytics', 'marketing']]]);
		self::assertSame('grant:analytics,marketing', $k['attrs']['data-trl-consent']);
	}

	public function testTargetsAndFallbacks(): void
	{
		$unpublished = static fn (string $id): ?array => ['url' => null, 'status' => 'draft', 'project_id' => 'prj_1', 'name' => 'X'];
		$r = $this->build(['type' => 'internal', 'landing' => self::TARGET, 'fallback' => '/catalog/'], [], [], $unpublished);
		self::assertSame('/catalog/', $r['href']);
		self::assertSame('trl_actions_target_unpublished', $r['issues'][0]['code']);
		self::assertNull($this->build(['type' => 'internal', 'landing' => self::TARGET, 'fallback' => '/catalog/', 'if_unpublished' => 'text'], [], [], $unpublished)['href'], 'text: no link at all');
		self::assertSame('trl_actions_target_missing', $this->build(['type' => 'internal', 'landing' => 'lnd_0000000000000000000000000z'])['issues'][0]['code']);
		$foreign = static fn (string $id): ?array => ['url' => 'https://example.test/x/', 'status' => 'published', 'project_id' => 'prj_2', 'name' => 'X'];
		self::assertSame('trl_actions_foreign_landing', $this->build(['type' => 'internal', 'landing' => self::TARGET], [], [], $foreign)['issues'][0]['code']);
		self::assertSame('trl_actions_bad_url', $this->build(['type' => 'external', 'url' => 'javascript:alert(1)'])['issues'][0]['code']);
		self::assertSame('trl_actions_bad_recipient', $this->build(['type' => 'phone', 'to' => 'call me'])['issues'][0]['code']);
		self::assertSame('trl_actions_bad_recipient', $this->build(['type' => 'email', 'to' => ' , '])['issues'][0]['code'], 'no recipient — no mailto:');
		self::assertFalse(ActionBuilder::safeLink('/\\evil.example/'), 'a backslash makes it protocol-relative in browsers');
		self::assertFalse(ActionBuilder::safeLink('//evil.example/'));
		self::assertSame('trl_actions_unknown_type', $this->build(['type' => 'teleport'])['issues'][0]['code']);
		self::assertSame('trl_actions_incomplete', $this->build(['type' => 'external'])['issues'][0]['code']);
		self::assertSame('trl_actions_anchor_missing', $this->build(['type' => 'anchor', 'anchor' => 'nowhere'], ['n_x' => ['id' => 'n_x']])['issues'][0]['code']);
	}

	public function testCustomTypeThroughTheRegistry(): void
	{
		add_filter(ActionTypes::FILTER, static fn (array $t): array => $t + ['sms' => ['title' => 'SMS', 'required_any' => [['to']], 'link' => true, 'build' => static fn (array $a): array => ['href' => 'tel:' . $a['to'], 'attrs' => ['data-trl-kind' => (string) ($a['options']['kind'] ?? '')]]]]);
		try {
			$r = $this->build(['type' => 'sms', 'to' => '+15550100', 'options' => ['kind' => 'promo']]);
			self::assertSame('tel:+15550100', $r['href']);
			self::assertSame('promo', $r['attrs']['data-trl-kind']);
		} finally {
			trl_tests_reset_wp_state();
		}
	}
}
