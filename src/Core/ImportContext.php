<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Objects an import step has yet to create. Landings and resources of a bundle refer to each other by
 * their source ids; an object created before the one it names keeps that source id until the import re-points it
 * in its phase "links". While an import step runs, the blocking reference checks on save (Hooks::VALIDATE_DOCUMENT,
 * Hooks::VALIDATE_RESOURCE) accept a reference to one of these ids; outside an import step the set is empty.
 */
final class ImportContext
{
	/** @var array<string, true> */
	private static array $pending = [];

	/**
	 * Run $fn with $ids pending (source ids of the bundle's objects not created yet); the previous set is
	 * restored afterwards, also when $fn throws.
	 *
	 * @param list<string> $ids
	 */
	public static function run(array $ids, callable $fn): mixed
	{
		$saved = self::$pending;
		self::$pending = array_fill_keys($ids, true);
		try {
			return $fn();
		} finally {
			self::$pending = $saved;
		}
	}

	/** The id is a source id of an object the running import step has yet to create. */
	public static function pending(string $id): bool
	{
		return isset(self::$pending[$id]);
	}
}
