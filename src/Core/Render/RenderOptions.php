<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/** What to render and how. */
final class RenderOptions
{
	/**
	 * @param string $mode RenderContext::PUBLIC | PREVIEW | API
	 * @param string $publicUrl absolute public URL of the landing ('' if it has no route yet)
	 * @param array<string,int> $pins resource revisions fixed in the version (VERSION resolve mode)
	 */
	public function __construct(
		public readonly string $mode = RenderContext::API,
		public readonly ?string $landingId = null,
		public readonly ?string $projectId = null,
		public readonly ?string $versionId = null,
		public readonly string $publicUrl = '',
		public readonly string $resolveMode = ResolveContext::WORKING,
		public readonly array $pins = [],
		public readonly ?\DateTimeImmutable $now = null,
		public readonly ?array $snapshot = null,
	) {
	}

	public function resolveContext(): ResolveContext
	{
		return new ResolveContext($this->landingId, $this->projectId, $this->resolveMode, $this->pins, $this->now, $this->snapshot);
	}
}
