<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db;

/**
 * One step of the database migration: src/Db/migrations/MigrationNNN.php takes the database from
 * version NNN-1 to NNN (class AsiaDevTeam\LandingBuilder\Db\migrations\MigrationNNN, NNN — three digits).
 * New step: add the class, raise TRL_DB_VERSION in ai-agent-wp-landing-builder.php.
 */
interface MigrationInterface
{
	/** What the step does, one line (goes to the journal). */
	public function description(): string;

	/**
	 * Apply the step. Must be idempotent: after a partial failure the step runs again from the start.
	 *
	 * @throws \Throwable on failure; the stored DB version stays at the previous step
	 */
	public function up(Schema $schema): void;
}
