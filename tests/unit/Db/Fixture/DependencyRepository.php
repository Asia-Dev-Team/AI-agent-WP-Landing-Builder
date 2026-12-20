<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/** AUTO_INCREMENT key, no revision, no dates, no search. */
final class DependencyRepository extends Repository
{
    protected const TABLE = 'dependencies';
    protected const ENTITY = 'Dependency';
}
