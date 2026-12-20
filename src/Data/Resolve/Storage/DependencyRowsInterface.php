<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

/**
 * Dependency graph (trl_dependencies): working copies (from_type = landing) and published snapshots
 * (from_type = version) → resources, fonts, media, landings.
 *
 * Row: { from_type, from_id, to_type, to_id, to_revision (null — follows the latest revision), context }.
 */
interface DependencyRowsInterface
{
	/** Replace all rows of one source. @param list<array{to_type:string, to_id:string, to_revision:?int, context:string}> $rows */
	public function replace(string $fromType, string $fromId, array $rows): void;

	/** @return list<array> rows of one source */
	public function from(string $fromType, string $fromId): array;

	/** @param list<string> $toTypes @return list<array> rows pointing at one target */
	public function to(array $toTypes, string $toId): array;

	public function deleteFrom(string $fromType, string $fromId): void;
}
