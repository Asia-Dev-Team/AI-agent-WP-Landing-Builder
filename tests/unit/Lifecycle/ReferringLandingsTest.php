<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Invalidator;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;

/** Pages linking to a landing through dynamic targets (Hooks::REFERRING_LANDINGS) are part of the purge of its publication. */
#[CoversClass(Invalidator::class)]
final class ReferringLandingsTest extends LifecycleTestCase
{
	public function testReferringLandingsJoinTheAffectedPages(): void
	{
		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/b/'));
		$this->c->get(Publisher::class)->publish('lnd_b');
		$inv = $this->c->get(Invalidator::class);
		self::assertSame([], $inv->affectedBy('lnd_a')['landings']);
		add_filter(Hooks::REFERRING_LANDINGS, static fn (array $ids, string $id): array => $id === 'lnd_a' ? [...$ids, 'lnd_b', 'lnd_a', 'lnd_missing'] : $ids, 10, 2);
		self::assertSame(['lnd_b'], $inv->affectedBy('lnd_a')['landings'], 'published referrers only, never the landing itself');
	}
}
