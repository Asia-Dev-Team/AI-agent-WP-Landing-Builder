<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;

final class RouteRepository extends Repository
{
    protected const TABLE = 'routes';
    protected const ID_PREFIX = 'rte';
    protected const ENTITY = 'Route';
}
