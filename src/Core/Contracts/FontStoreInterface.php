<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Style module (C). Fonts of a project (resources of type "font" with their files) for other modules —
 * export and import of bundles (Lifecycle). Container id: FontStoreInterface::class.
 * (Signatures follow Style\Fonts\FontStore.)
 */
interface FontStoreInterface
{
	/**
	 * New font resource with its files in the project's folder.
	 *
	 * @param array<string, string> $files sha256 => bytes of the face files
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException
	 */
	public function create(string $projectId, array $payload, ?string $key, ?string $externalId, ?string $note, array $files, bool $dryRun): array;

	/** Public URL of the file of a face ({file: sha256, format}) of a project. */
	public function fileUrl(string $projectId, array $face): string;
}
