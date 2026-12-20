<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Api;

use AsiaDevTeam\LandingBuilder\Actions\Links\LinkGraph;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkSources;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Internal linking reports: map of links between published landings, landings without incoming links,
 * broken links (published graph or working copies), pages with stale fixed lists, links of one landing, and the
 * programmatic list of published materials for external use. Read-only.
 */
final class LinksController extends Controller
{
	public function register(): void
	{
		$t = ['links'];
		$project = ['project' => 'prj_… (optional): only this project'];
		$this->route('/links/map', 'GET', [$this, 'map'], ['response' => 'link-map', 'summary' => 'Map of internal links between published landings: landings (id, name, URL) and edges (from, to, node, anchor, attrs, kind manual|nav|catalog|auto|breadcrumb).', 'tags' => $t, 'query' => $project]);
		$this->route('/links/orphans', 'GET', [$this, 'orphans'], ['response' => 'link-report', 'summary' => 'Published landings without incoming links from other published landings of the builder.', 'tags' => $t, 'query' => $project]);
		$this->route('/links/broken', 'GET', [$this, 'broken'], ['response' => 'link-report', 'summary' => 'Links to landings that do not exist or are not published: scope=published (graph of published versions, default) | working (references in working copies: actions, links, seo breadcrumbs).', 'tags' => $t, 'query' => $project + ['scope' => 'published | working']]);
		$this->route('/links/stale', 'GET', [$this, 'stale'], ['response' => 'link-report', 'summary' => 'Published pages whose fixed lists (collections, groups, children, siblings, breadcrumbs, linking rules) differ from what they would show now — candidates for selective republishing.', 'tags' => $t, 'query' => $project]);
		$this->route('/landings/{id}/links', 'GET', [$this, 'landing'], ['response' => 'landing-links', 'summary' => 'Links of a landing: incoming and outgoing (published graph), targets of the working copy with problems, parent, groups, breadcrumbs from the parent chain (ready for seo.breadcrumbs).', 'tags' => $t, 'params' => ['id' => '[^/]+']]);
		$this->route('/published', 'GET', [$this, 'published'], ['response' => 'published-item', 'summary' => 'Published materials for external use (from the published versions): URL, title, description, language, groups, lastmod, image; filters project, lang, group (collection id); paging; X-TRL-Truncated: 1 — more landings than a report reads.', 'tags' => $t, 'query' => $project + ['lang' => 'language', 'group' => 'res_… thematic group', 'page' => '1…', 'per_page' => '1–100']]);
	}

	public function map(\WP_REST_Request $r): array
	{
		return ['project_id' => $this->project($r)] + $this->graph()->map($this->project($r));
	}

	public function orphans(\WP_REST_Request $r): array
	{
		$res = $this->graph()->orphans($this->project($r));
		return ['project_id' => $this->project($r), 'total' => count($res['items'])] + $res;
	}

	public function broken(\WP_REST_Request $r): array
	{
		$scope = $this->queryString($r, 'scope') ?? 'published';
		if (!in_array($scope, ['published', 'working'], true)) {
			throw TrlException::of('trl_validation_failed', 'scope must be published or working.', '/scope', null, 'enum', ['published', 'working']);
		}
		$res = $this->graph()->broken($scope, $this->project($r), $this->actionResource());
		return ['project_id' => $this->project($r), 'scope' => $scope, 'total' => count($res['items'])] + $res;
	}

	public function stale(\WP_REST_Request $r): array
	{
		$res = $this->graph()->stale($this->project($r));
		return ['project_id' => $this->project($r), 'total' => count($res['items'])] + $res;
	}

	public function landing(\WP_REST_Request $r): array
	{
		return $this->graph()->ofLanding($this->c->get(LandingStoreInterface::class)->get($this->urlParam($r, 'id')), $this->actionResource());
	}

	public function published(\WP_REST_Request $r): \WP_REST_Response
	{
		$project = $this->project($r);
		$lang = $this->queryString($r, 'lang');
		$group = $this->queryString($r, 'group');
		$pg = $this->paging($r);
		$sources = $this->c->get(LinkSources::class);
		$all = [];
		$cut = $this->graph()->eachLanding($project, 'published', false, static function (array $l) use (&$all, $lang, $group, $sources): void {
			if ($lang !== null && strtolower((string) ($l['lang'] ?? '')) !== strtolower($lang)) {
				return;
			}
			if ($group !== null && !in_array($group, $sources->published((string) $l['project_id'])[(string) $l['id']]['groups'] ?? [], true)) {
				return;
			}
			$all[] = $l;
		});
		$items = [];
		foreach (array_slice($all, $pg['offset'], $pg['per_page']) as $l) {
			$items[] = $this->material($l);
		}
		$resp = $this->respondList($items, count($all), $pg['page'], $pg['per_page']);
		if ($cut) {
			$resp->header('X-TRL-Truncated', '1');
		}
		return $resp;
	}

	/** One published material: the record and the document of its published version (as stored, no rendering). */
	private function material(array $l): array
	{
		$id = (string) $l['id'];
		$doc = [];
		if ($this->c->has(VersionReaderInterface::class) && is_string($l['published_version_id'] ?? null)) {
			$doc = $this->c->get(VersionReaderInterface::class)->version($l['published_version_id'])['snapshot']['document'] ?? [];
		}
		$seo = is_array($doc['seo'] ?? null) ? $doc['seo'] : [];
		$image = $seo['og']['image'] ?? null;
		if (is_array($image) && $this->c->has(MediaServiceInterface::class)) {
			try {
				$image = $this->c->get(MediaServiceInterface::class)->imageUrl($image)['url'] ?? null;
			} catch (\Throwable) {
				$image = null;
			}
		}
		return [
			'landing_id' => $id,
			'project_id' => (string) $l['project_id'],
			'url' => $this->c->get(LandingInfo::class)->get($id)['url'] ?? null,
			'title' => is_string($seo['title'] ?? null) && $seo['title'] !== '' ? $seo['title'] : (string) ($l['name'] ?? ''),
			'description' => is_string($seo['description'] ?? null) ? $seo['description'] : null,
			'lang' => (string) ($l['lang'] ?? ''),
			'groups' => array_values(array_filter((array) ($doc['links']['groups'] ?? []), 'is_string')),
			'lastmod' => $l['published_at'] ?? null,
			'image' => is_string($image) ? $image : null,
		];
	}

	/** @return callable(string): mixed payload of a shared action (live) */
	private function actionResource(): callable
	{
		$res = $this->c->get(SharedResources::class);
		return static function (string $rid) use ($res): mixed {
			$r = $res->get($rid);
			return $r !== null && $r['type'] === 'action' ? $r['payload'] : null;
		};
	}

	private function project(\WP_REST_Request $r): ?string
	{
		return $this->queryString($r, 'project');
	}

	private function graph(): LinkGraph
	{
		return $this->c->get(LinkGraph::class);
	}
}
