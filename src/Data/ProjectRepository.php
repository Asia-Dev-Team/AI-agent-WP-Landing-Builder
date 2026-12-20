<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Table trl_projects: id, external_id, name, status (active|archived),
 * data (JSON: settings — project-level overrides read by the Resolver, publish — shared publishing
 * parameters), revision, dates, authors.
 */
class ProjectRepository extends Repository
{
	protected const TABLE = 'projects';
	protected const JSON = ['data'];
	protected const ID_PREFIX = 'prj';
	protected const ENTITY = 'Project';
	protected const SEARCH = ['name', 'external_id'];
	protected const SORTABLE = ['name', 'created_at', 'updated_at'];

	protected function defaults(): array
	{
		return ['data' => ['settings' => new \stdClass(), 'publish' => new \stdClass()]];
	}
}
