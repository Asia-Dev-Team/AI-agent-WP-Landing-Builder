<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/** Base repository over trl_resources (reads, inserts, list). Used by DbResourceRows. */
final class ResourceRepository extends Repository
{
	protected const TABLE = 'resources';
	protected const JSON = ['payload', 'draft_payload'];
	protected const ID_PREFIX = 'res';
	protected const ENTITY = 'Resource';
	protected const SEARCH = ['res_key', 'external_id'];
	protected const SORTABLE = ['res_key', 'type', 'created_at', 'updated_at'];
	protected const DEFAULT_ORDERBY = 'updated_at';
}
