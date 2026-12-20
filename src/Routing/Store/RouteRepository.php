<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Store;

use AsiaDevTeam\LandingBuilder\Db\Repository;

/** trl_routes on the core repository (column whitelist, encoding, errors). */
final class RouteRepository extends Repository
{
	protected const TABLE = 'routes';
	protected const JSON = ['target'];
	protected const ID_PREFIX = 'rte';
	protected const ENTITY = 'Route';
	protected const SEARCH = ['path'];
	protected const SORTABLE = ['created_at', 'updated_at', 'path', 'type'];

	/**
	 * Rows by a WHERE condition with placeholders (columns of this table only — callers pass literals).
	 *
	 * @param list<string|int> $args
	 * @return list<array>
	 */
	public function select(string $where, array $args, string $suffix = ''): array
	{
		global $wpdb;
		$sql = 'SELECT * FROM `' . $this->tableName() . '` WHERE ' . $where . ($suffix !== '' ? ' ' . $suffix : '');
		$rows = $wpdb->get_results($args === [] ? $sql : $wpdb->prepare($sql, ...$args), ARRAY_A);
		if ((string) $wpdb->last_error !== '') {
			error_log('[ai-agent-wp-landing-builder] database error in ' . $this->tableName() . ': ' . $wpdb->last_error);
			throw new \AsiaDevTeam\LandingBuilder\Core\TrlException('trl_internal', 'Database error.');
		}
		return array_map(fn (array $r): array => $this->hydrate($r), is_array($rows) ? array_values($rows) : []);
	}
}
