<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** What the SEO computations need besides the computed state: render mode, ids, public URL, snapshot, time. */
final class SeoInput
{
	/**
	 * @param string $mode RenderContext::PUBLIC | PREVIEW | API
	 * @param string $publicUrl absolute public URL of the landing ('' — not known)
	 * @param array|null $snapshot self-contained snapshot of a version (entities are read from it)
	 */
	public function __construct(
		public readonly string $mode = RenderContext::API,
		public readonly ?string $landingId = null,
		public readonly ?string $projectId = null,
		public readonly ?string $versionId = null,
		public readonly string $publicUrl = '',
		public readonly ?array $snapshot = null,
		public readonly ?\DateTimeImmutable $now = null,
	) {
	}

	public static function fromContext(RenderContext $ctx): self
	{
		$o = $ctx->options;
		return new self($o->mode, $o->landingId, $o->projectId, $o->versionId, $o->publicUrl, $o->snapshot, $o->now ?? self::computedNow($ctx->state));
	}

	public function isPreview(): bool
	{
		return $this->mode === RenderContext::PREVIEW;
	}

	public function now(): \DateTimeImmutable
	{
		return $this->now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** "now" the Resolver used (GET …/computed?at=…), else null. */
	public static function computedNow(ComputedState $state): ?\DateTimeImmutable
	{
		$n = $state->doc['$computed']['now'] ?? null;
		if (!is_string($n) || $n === '') {
			return null;
		}
		try {
			return new \DateTimeImmutable($n, new \DateTimeZone('UTC'));
		} catch (\Throwable) {
			return null;
		}
	}
}
