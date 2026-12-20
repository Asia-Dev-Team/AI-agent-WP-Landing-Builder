<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/** Input of the Resolver besides the document. */
final class ResolveContext
{
	public const WORKING = 'working';
	public const VERSION = 'version';

	/**
	 * @param string $mode WORKING — current data: latest revisions of shared resources, except those the
	 *        document pins (uses with a revision); VERSION — only the snapshot, nothing else is read
	 * @param array<string, int> $pins WORKING mode: resource id => revision to read instead of the latest
	 *        (e.g. a preview of the working copy against the revisions of the published version); ignored in
	 *        VERSION mode, where the snapshot already carries the pinned copies
	 * @param array|null $snapshot VERSION mode: the self-contained snapshot of the version
	 *        { document, resources: {id: {revision, type, payload}}, resolved_context: {defaults, project}, deps } —
	 *        the Resolver reads only it (no resource tables, no /defaults, no project)
	 */
	public function __construct(
		public readonly ?string $landingId = null,
		public readonly ?string $projectId = null,
		public readonly string $mode = self::WORKING,
		public readonly array $pins = [],
		public readonly ?\DateTimeImmutable $now = null,
		public readonly ?array $snapshot = null,
	) {
	}

	public function now(): \DateTimeImmutable
	{
		return $this->now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
