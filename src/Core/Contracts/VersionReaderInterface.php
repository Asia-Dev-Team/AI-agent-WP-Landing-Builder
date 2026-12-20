<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Lifecycle module (H). Read-only access to immutable versions of landings (table trl_versions) for other
 * modules: the sitemap and the notifications decide from what the site shows (the published version), not from
 * the working copy. Container id: VersionReaderInterface::class. (Signatures follow Lifecycle\Store\VersionStore.)
 *
 * Version record: { id, landing_id, number, checksum, note, created_at (ISO), created_by, snapshot?, deps? }.
 * The published version of a landing: ofLanding($landingId, $landing['published_version_id']).
 */
interface VersionReaderInterface
{
	/** @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_not_found */
	public function version(string $id, bool $withSnapshot = true): array;

	/**
	 * A version of the landing by id or number; a version of another landing is "not found".
	 *
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_not_found
	 */
	public function ofLanding(string $landingId, string|int $ref, bool $withSnapshot = true, string $path = '/version'): array;
}
