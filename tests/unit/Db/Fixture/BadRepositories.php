<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/** Misconfigured repositories (one file: loaded explicitly by RepositoryTest). */
final class CompositeKeyRepository extends Repository
{
    protected const TABLE = 'resource_revisions';
}

final class UnknownJsonColumnRepository extends Repository
{
    protected const TABLE = 'projects';
    protected const JSON = ['nope'];
}

final class JsonOnNonTextRepository extends Repository
{
    protected const TABLE = 'projects';
    protected const JSON = ['revision'];
}
