<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Db\migrations;

use AsiaDevTeam\LandingBuilder\Db\MigrationInterface;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/** v1: all tables of the module (Schema::TABLES), created or completed by dbDelta(). */
final class Migration001 implements MigrationInterface
{
	public function description(): string
	{
		return 'Create the tables of the module (format v1).';
	}

	public function up(Schema $schema): void
	{
		$schema->install();
	}
}
