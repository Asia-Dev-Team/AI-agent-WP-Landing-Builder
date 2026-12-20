<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;

final class ProjectRepository extends Repository
{
    protected const TABLE = 'projects';
    protected const JSON = ['data'];
    protected const ID_PREFIX = 'prj';
    protected const ENTITY = 'Project';
    protected const SEARCH = ['name', 'external_id'];
    protected const SORTABLE = ['created_at', 'updated_at', 'name'];
}
