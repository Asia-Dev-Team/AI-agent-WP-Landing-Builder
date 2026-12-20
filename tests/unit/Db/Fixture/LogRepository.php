<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/** trl_log: a datetime(6) column (at), no created_at. */
final class LogRepository extends Repository
{
    protected const TABLE = 'log';
    protected const ID_PREFIX = 'log';
    protected const ENTITY = 'Log entry';
    protected const SORTABLE = ['at'];
}
