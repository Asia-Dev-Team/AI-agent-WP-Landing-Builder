<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ExpiryReport;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** GET /expiry/report: expired, ending soon, not started; dependents; conflicts hook. */
#[CoversClass(ExpiryReport::class)]
final class ExpiryReportTest extends ResolveTestCase
{
	private function report(array $o = []): array
	{
		return $this->c->get(ExpiryReport::class)->report($o + ['now' => new \DateTimeImmutable('2026-12-19T12:00:00Z')]);
	}

	public function testClassifiesWorkingPublishedAndResources(): void
	{
		$vres = self::rid(1);
		$this->rows->seed($vres, self::PRJ, 'variables', ['variables' => ['season' => ['type' => 'string', 'value' => 'зима', 'validity' => ['to' => '2026-12-22T00:00:00Z']]]], 'shared');
		$this->deps->replace('landing', self::LND, [['to_type' => 'resource', 'to_id' => $vres, 'to_revision' => null, 'context' => '/uses']]);
		$doc = self::doc([
			'variables' => [
				'price' => ['type' => 'number', 'value' => 1, 'validity' => ['to' => '2026-12-10T00:00:00Z', 'on_expire' => 'fallback', 'fallback' => 2]],
				'promo' => ['type' => 'string', 'value' => 'x', 'validity' => ['from' => '2027-01-01T00:00:00Z']],
				'far' => ['type' => 'string', 'value' => 'x', 'validity' => ['to' => '2027-06-01T00:00:00Z']],
			],
			'expiry' => ['to' => '2026-12-24T00:00:00Z', 'on_expire' => 'unpublish_410'],
			'jsonld' => ['offer' => ['price' => ['$value' => 1, '$validity' => ['to' => '2026-12-01T00:00:00Z']]]],
		], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['p', 'b']],
			'p' => ['id' => 'p', 'type' => 'text', 'children' => [], 'content' => ['t' => 'от {{var.price}}', 'n' => ['$var' => 'price']]],
			'b' => ['id' => 'b', 'type' => 'banner', 'children' => [], 'visibility' => ['validity' => ['to' => '2026-12-20T00:00:00Z']]],
		]);
		$this->landings->addLanding(self::LND, self::PRJ, $doc, 'Велопрокат', self::vid(1));
		$this->landings->addVersion(self::vid(1), self::LND, 1, ['document' => $doc, 'resources' => [$vres => ['revision' => 1, 'type' => 'variables', 'payload' => $this->rows->rows[$vres]['payload']]], 'resolved_context' => ['timezone' => 'UTC']]);

		$r = $this->report(['days' => 7]);
		$pick = static fn (string $group, string $scope): array => array_values(array_filter($r[$group], static fn (array $i): bool => $i['scope'] === $scope));

		$expired = $pick('expired', 'working');
		self::assertEqualsCanonicalizing(['variable', 'value'], array_column($expired, 'kind'));
		$price = array_values(array_filter($expired, static fn (array $i): bool => $i['name'] === 'price'))[0];
		self::assertSame(['nodes' => ['p'], 'sections' => []], $price['used_by']);
		self::assertSame('fallback', $price['on_expire']);
		self::assertTrue($price['has_fallback']);

		$upcoming = $pick('upcoming', 'working');
		self::assertEqualsCanonicalizing(['landing', 'node'], array_column($upcoming, 'kind'));
		$landing = array_values(array_filter($upcoming, static fn (array $i): bool => $i['kind'] === 'landing'))[0];
		self::assertSame('unpublish_410', $landing['on_expire']);
		self::assertSame(4.5, $landing['days_left']);

		self::assertSame(['promo'], array_column($pick('pending', 'working'), 'name'));
		self::assertNotEmpty($pick('expired', 'published'), 'published snapshot is reported too');
		$res = $pick('upcoming', 'resource');
		self::assertSame('season', $res[0]['name']);
		self::assertSame([self::LND], $res[0]['landings']);
		$pubRes = array_values(array_filter($pick('upcoming', 'published'), static fn (array $i): bool => ($i['resource_id'] ?? null) === $vres));
		self::assertCount(1, $pubRes);
		self::assertFalse($r['conflicts_checked']);
		self::assertSame(['expired' => count($r['expired']), 'upcoming' => count($r['upcoming']), 'pending' => count($r['pending']), 'conflicts' => 0], $r['counts']);

		self::assertSame([], array_values(array_filter($this->report(['days' => 0])['upcoming'], static fn (array $i): bool => $i['scope'] === 'working')));
	}

	public function testConflictsHook(): void
	{
		$this->landings->addLanding(self::LND, self::PRJ, self::doc());
		add_filter(ExpiryReport::CONFLICTS_FILTER, static function (array $c, array $landing, $state): array {
			$c[] = ['code' => 'trl_seo_price_mismatch', 'message' => 'Visible price differs from JSON-LD.', 'path' => '/jsonld'];
			return $c;
		}, 10, 3);
		$r = $this->report(['scope' => 'working']);
		self::assertTrue($r['conflicts_checked']);
		self::assertSame(self::LND, $r['conflicts'][0]['landing_id']);
	}
}
