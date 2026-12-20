<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Repository;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/** Module table with signed integers (the core tables have only unsigned ones): Schema with t_signed defined. */
final class SignedRepository extends Repository
{
    protected const TABLE = 't_signed';
    protected const ENTITY = 'Signed';

    public static function schema(): Schema
    {
        $schema = new Schema();
        $schema->define('t_signed', [
            'columns' => [
                'id' => 'bigint NOT NULL',
                'delta' => 'int NOT NULL DEFAULT 0',
                'small' => 'tinyint NOT NULL DEFAULT 0',
                'big' => 'bigint DEFAULT NULL',
            ],
            'primary' => ['id'],
        ]);
        return $schema;
    }
}
