<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Admin;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\LandingStore;
use AsiaDevTeam\LandingBuilder\Data\ProjectStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;

/**
 * Read-only data of the admin dashboard "Landings": everything comes from the services of the container
 * (stores of landings and projects, routes, versions, journal, indexing status, defaults). Changes nothing.
 */
final class DashboardData
{
	public const PER_PAGE = 50;
	public const JOURNAL = 100;
	public const HISTORY = 50;
	public const VERSIONS = 100;
	/** Landings matched by a search before paging (name / external ID, plus addresses). */
	private const SEARCH_MAX = 1000;

	/** @var array<int, string> */
	private array $users = [];

	/** @var array<string, string>|null */
	private ?array $projectNames = null;

	public function __construct(private readonly Container $c)
	{
	}

	/** Overview cards. */
	public function overview(): array
	{
		$landings = $this->landingStore();
		$statuses = [];
		foreach (LandingStore::STATUSES as $s) {
			$statuses[$s] = $landings->list(['status' => $s], null, null, null, 1, 0)['total'];
		}
		$last = $landings->list(['status' => 'published'], null, 'published_at', 'desc', 1, 0)['items'][0] ?? null;
		$indexing = null;
		if ($this->c->has(Notifier::class)) {
			$row = Audit::query('landing', null, 0, 1, Notifier::ACTION)['items'][0] ?? null;
			$indexing = [
				'mode' => $this->c->get(Notifier::class)->mode(),
				'last' => $row === null ? null : [
					'at' => (string) $row['at'],
					'landing_id' => (string) $row['entity_id'],
					'status' => self::diffValue($row, '/status'),
					'summary' => (string) $row['summary'],
				],
			];
		}
		$error = (string) get_option(Plugin::MIGRATE_ERROR_OPTION, '');
		return [
			'statuses' => $statuses,
			'total' => array_sum($statuses),
			'projects' => $this->projectStore()->list([], null, null, null, 1, 0)['total'],
			'last_published' => $last === null ? null : [
				'id' => $last['id'],
				'name' => $last['name'],
				'published_at' => $last['published_at'],
				'url' => $this->routes()?->publicUrl($last['id']),
			],
			'indexing' => $indexing,
			'api' => [
				'version' => TRL_VERSION,
				'db_version' => (int) get_option('trl_db_version', 0),
				'db_expected' => TRL_DB_VERSION,
				'migration_error' => $error === '' ? null : $error,
				'modules' => count(Plugin::loadedModules()),
			],
			'agent_base_url' => Controller::agentUrl($this->c->get(Defaults::class)),
		];
	}

	/** @return array<string, string> project id => name */
	public function projects(): array
	{
		if ($this->projectNames === null) {
			$this->projectNames = [];
			foreach ($this->projectStore()->list([], null, 'name', 'asc', 1000, 0)['items'] as $p) {
				$this->projectNames[$p['id']] = $p['name'];
			}
		}
		return $this->projectNames;
	}

	/**
	 * Page of the landings table, last changed first.
	 *
	 * @param array{project?: ?string, status?: ?string, search?: ?string} $filters already checked
	 * @return array{items: list<array>, total: int, page: int, pages: int}
	 */
	public function landings(array $filters, int $page): array
	{
		$where = [];
		if (($filters['project'] ?? null) !== null) {
			$where['project_id'] = $filters['project'];
		}
		if (($filters['status'] ?? null) !== null) {
			$where['status'] = $filters['status'];
		}
		$search = (string) ($filters['search'] ?? '');
		if ($search !== '') {
			$where['id'] = $this->searchIds($where, $search);
		}
		$page = max(1, $page);
		$res = $this->landingStore()->list($where, null, 'updated_at', 'desc', self::PER_PAGE, ($page - 1) * self::PER_PAGE);
		return [
			'items' => array_map([$this, 'row'], $res['items']),
			'total' => $res['total'],
			'page' => $page,
			'pages' => max(1, (int) ceil($res['total'] / self::PER_PAGE)),
		];
	}

	/**
	 * Card of a landing.
	 *
	 * @throws TrlException trl_not_found
	 */
	public function landing(string $id): array
	{
		$l = $this->landingStore()->get($id);
		$routes = $this->routes()?->routesOf($id);
		$versions = ['items' => [], 'total' => 0];
		if ($this->c->has(VersionStore::class)) {
			$versions = $this->c->get(VersionStore::class)->versions($id, self::VERSIONS, 0);
		}
		$history = array_map([$this, 'entry'], Audit::query('landing', $id, 0, self::HISTORY)['items']);
		return [
			'id' => $l['id'],
			'external_id' => $l['external_id'],
			'name' => $l['name'],
			'project_id' => $l['project_id'],
			'project' => $this->projects()[$l['project_id']] ?? $l['project_id'],
			'status' => $l['status'],
			'revision' => $l['revision'],
			'updated_at' => $l['updated_at'],
			'updated_by' => $this->user($l['updated_by']),
			'url' => $l['status'] === 'published' ? ($routes['live']['url'] ?? null) : null,
			'routes' => ['live' => $routes['live'] ?? null, 'working' => $routes['working'] ?? null],
			'versions' => array_map(static fn (array $v): array => [
				'id' => $v['id'],
				'number' => $v['number'],
				'created_at' => $v['created_at'],
				'note' => $v['note'],
				'published' => $v['id'] === $l['published_version_id'],
			], $versions['items']),
			'versions_total' => $versions['total'],
			'history' => $history,
			'indexing' => $this->c->has(Notifier::class) ? $this->c->get(Notifier::class)->status($id, 20) : null,
		];
	}

	/** @return list<array> the latest journal entries of every entity */
	public function journal(): array
	{
		return array_map([$this, 'entry'], Audit::query(null, null, 0, self::JOURNAL)['items']);
	}

	/** Display name of a WordPress user, "" for none. */
	public function user(int $id): string
	{
		if ($id <= 0) {
			return '';
		}
		if (!isset($this->users[$id])) {
			$u = get_userdata($id);
			$this->users[$id] = $u ? (string) ($u->display_name ?: $u->user_login) : '#' . $id;
		}
		return $this->users[$id];
	}

	// ------------------------------------------------------------------ helpers

	/** Row of the landings table. */
	private function row(array $l): array
	{
		$routes = $this->routes()?->routesOf($l['id']);
		$live = $routes['live'] ?? null;
		$route = $live ?? $routes['working'] ?? null;
		$version = null;
		if (is_string($l['published_version_id']) && $this->c->has(VersionReaderInterface::class)) {
			try {
				$v = $this->c->get(VersionReaderInterface::class)->ofLanding($l['id'], $l['published_version_id'], false);
				$version = ['number' => $v['number'], 'created_at' => $v['created_at']];
			} catch (TrlException) {
				$version = null;
			}
		}
		return [
			'id' => $l['id'],
			'name' => $l['name'],
			'project_id' => $l['project_id'],
			'project' => $this->projects()[$l['project_id']] ?? $l['project_id'],
			'status' => $l['status'],
			'path' => $route['display_path'] ?? null,
			'url' => $l['status'] === 'published' && $live !== null ? $live['url'] : null,
			'version' => $version,
			'updated_at' => $l['updated_at'],
			'updated_by' => $this->user($l['updated_by']),
		];
	}

	/** Journal row → view. */
	private function entry(array $r): array
	{
		$who = (string) ($r['actor_login'] ?? '');
		if (($r['actor_ext'] ?? null) !== null && $r['actor_ext'] !== '') {
			$who = trim($who . ' (' . $r['actor_ext'] . ')');
		}
		return [
			'id' => (string) $r['id'],
			'at' => (string) $r['at'],
			'who' => $who,
			'action' => (string) $r['action'],
			'entity_type' => (string) $r['entity_type'],
			'entity_id' => (string) $r['entity_id'],
			'summary' => (string) ($r['summary'] ?? ''),
			'note' => $r['note'] ?? null,
		];
	}

	/**
	 * Ids of landings whose name or external ID contains the text, or whose live or working address does.
	 *
	 * @return list<string>
	 */
	private function searchIds(array $where, string $search): array
	{
		$ids = array_column($this->landingStore()->list($where, $search, null, null, self::SEARCH_MAX, 0)['items'], 'id');
		if ($this->c->has(RouteStore::class)) {
			// a whole URL — its path (the route store compares decoded paths, case-insensitively)
			$path = str_contains($search, '://') ? (string) (wp_parse_url($search, PHP_URL_PATH) ?? '') : $search;
			if ($path !== '') {
				$rows = $this->c->get(RouteStore::class)->list(['type' => ['live', 'working'], 'active' => true], $path, null, null, self::SEARCH_MAX, 0)['items'];
				foreach ($rows as $r) {
					if (is_string($r['landing_id'] ?? null)) {
						$ids[] = $r['landing_id'];
					}
				}
			}
		}
		return array_values(array_unique($ids));
	}

	private static function diffValue(array $row, string $path): mixed
	{
		foreach (is_array($row['diff'] ?? null) ? $row['diff'] : [] as $d) {
			if (($d['path'] ?? null) === $path) {
				return $d['value'] ?? null;
			}
		}
		return null;
	}

	private function landingStore(): LandingStore
	{
		return $this->c->get(LandingStore::class);
	}

	private function projectStore(): ProjectStore
	{
		return $this->c->get(ProjectStore::class);
	}

	private function routes(): ?RouteServiceInterface
	{
		return $this->c->has(RouteServiceInterface::class) ? $this->c->get(RouteServiceInterface::class) : null;
	}
}
