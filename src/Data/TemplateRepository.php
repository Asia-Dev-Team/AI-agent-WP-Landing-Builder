<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Table trl_templates: id, external_id, project_id (NULL — shared by all
 * projects), name, parts (JSON list of template parts), payload (JSON: {document, source}), revision,
 * dates, authors.
 */
class TemplateRepository extends Repository
{
	protected const TABLE = 'templates';
	protected const JSON = ['parts', 'payload'];
	protected const ID_PREFIX = 'tpl';
	protected const ENTITY = 'Template';
	protected const SEARCH = ['name', 'external_id'];
	protected const SORTABLE = ['name', 'created_at', 'updated_at'];

	/** Columns of a list item (without the payload). */
	public const LIST_COLUMNS = ['external_id', 'project_id', 'name', 'parts', 'revision', 'created_at', 'updated_at', 'created_by', 'updated_by'];

	public function countByProject(string $projectId): int
	{
		return $this->list(['project_id' => $projectId], null, null, null, 1, 0, ['id'])['total'];
	}
}
