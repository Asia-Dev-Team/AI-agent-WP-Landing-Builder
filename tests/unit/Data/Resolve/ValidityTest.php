<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Validity;

#[CoversClass(Validity::class)]
final class ValidityTest extends TestCase
{
	private static function now(string $t = '2026-12-19T12:00:00Z'): \DateTimeImmutable
	{
		return new \DateTimeImmutable($t);
	}

	/** @return iterable<array{string, bool}> */
	public static function moments(): iterable
	{
		yield ['2026-12-31T18:00:00+07:00', true];
		yield ['2026-12-31T18:00:00Z', true];
		yield ['2026-12-31T18:00', true];
		yield ['2026-12-31 18:00:00', true];
		yield ['2026-12-31', true];
		yield ['2026-02-30', false];
		yield ['31.12.2026', false];
		yield ['tomorrow', false];
		yield ['2026-12-31T25:00', true]; // shape only; moment() rejects it
	}

	#[DataProvider('moments')]
	public function testIsMoment(string $v, bool $ok): void
	{
		self::assertSame($ok, Validity::isMoment($v));
	}

	public function testLocalTimeIsInTheZoneAndDateEndIncludesTheDay(): void
	{
		self::assertSame('2026-12-31T11:00:00Z', Validity::iso(Validity::moment('2026-12-31T18:00', 'Asia/Jakarta', false)));
		self::assertSame('2026-12-31T11:00:00Z', Validity::iso(Validity::moment('2026-12-31T18:00:00+07:00', 'UTC', false)));
		self::assertSame('2026-12-30T17:00:00Z', Validity::iso(Validity::moment('2026-12-31', 'Asia/Jakarta', false)));
		self::assertSame('2026-12-31T17:00:00Z', Validity::iso(Validity::moment('2026-12-31', 'Asia/Jakarta', true)));
	}

	public function testStatusesAndNextBoundary(): void
	{
		$w = Validity::evaluate(['from' => '2026-12-01', 'to' => '2026-12-31', 'tz' => 'UTC'], self::now(), 'UTC');
		self::assertSame(Validity::ACTIVE, $w['status']);
		self::assertSame('2027-01-01T00:00:00Z', Validity::iso($w['next']));

		$w = Validity::evaluate(['from' => '2026-12-20T00:00:00Z'], self::now(), 'UTC');
		self::assertSame(Validity::PENDING, $w['status']);
		self::assertSame('2026-12-20T00:00:00Z', Validity::iso($w['next']));

		$w = Validity::evaluate(['to' => '2026-12-19T12:00:00Z', 'on_expire' => 'hide'], self::now(), 'UTC');
		self::assertSame(Validity::EXPIRED, $w['status'], 'the end is exclusive');
		self::assertNull($w['next']);
		self::assertSame('hide', $w['rule']);

		$w = Validity::evaluate(null, self::now(), 'UTC');
		self::assertSame(Validity::ACTIVE, $w['status']);
		self::assertSame(Validity::KEEP, $w['rule']);
	}

	public function testProblemsAreReportedAndIgnored(): void
	{
		$w = Validity::evaluate(['from' => 'soon', 'to' => '2026-12-01', 'tz' => 'Mars/Base'], self::now(), 'Asia/Jakarta');
		$paths = array_column($w['problems'], 'path');
		self::assertContains('/from', $paths);
		self::assertContains('/tz', $paths);
		self::assertSame('Asia/Jakarta', $w['tz']);
		self::assertSame(Validity::EXPIRED, $w['status']);

		$w = Validity::evaluate(['from' => '2026-12-10', 'to' => '2026-12-05'], self::now(), 'UTC');
		self::assertContains('/to', array_column($w['problems'], 'path'));
	}

	public function testFallbackPresence(): void
	{
		self::assertTrue(Validity::evaluate(['fallback' => 0], self::now(), 'UTC')['has_fallback']);
		self::assertFalse(Validity::evaluate(['fallback' => null], self::now(), 'UTC')['has_fallback']);
	}

	public function testTimezones(): void
	{
		self::assertTrue(Validity::isTimezone('Asia/Jakarta'));
		self::assertTrue(Validity::isTimezone('UTC'));
		self::assertFalse(Validity::isTimezone('+07:00'));
		self::assertFalse(Validity::isTimezone('Nowhere/City'));
	}
}
