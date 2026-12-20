<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\DependencyService;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ExpiryReport;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Snapshots;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Validity;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Computed state, dependency map, validity report, inheritable settings:
 * GET /landings/{id}/computed, GET /landings/{id}/dependencies, GET /expiry/report, GET /settings/inheritable.
 */
final class ComputedController extends Controller
{
	private const LND = 'lnd_[0-9a-z]{26}';

	public function register(): void
	{
		$id = ['id' => self::LND];
		$this->route('/landings/{id}/computed', 'GET', [$this, 'computed'], ['response' => 'landing-computed', 'summary' => 'Computed state of the working copy (or ?version=ver_…): inheritance, variables, linked components, validity; explain=1 — the source of every value; node=<id> — the full set of settings, tokens and variables at a node; at=<date-time> — as at that moment.', 'tags' => ['landings'], 'params' => $id, 'query' => ['explain' => '1', 'node' => 'node id', 'at' => 'date-time', 'version' => 'ver_…']]);
		$this->route('/landings/{id}/dependencies', 'GET', [$this, 'dependencies'], ['response' => 'landing-dependencies', 'summary' => 'Dependency map: resources (revision used, latest, pinned), media, fonts, linked landings; the published version and what changed since it; who depends on this landing.', 'tags' => ['landings'], 'params' => $id]);
		$this->route('/expiry/report', 'GET', [$this, 'expiry'], ['response' => 'expiry-report', 'summary' => 'Expired data, data ending within ?days= (default data.expiry_upcoming_days), not started yet; dependent components and pages; conflicts between visible data and structured data.', 'tags' => ['expiry'], 'query' => ['days' => 'N', 'project' => 'prj_…', 'landing' => 'lnd_…', 'scope' => 'all|working|published|resources', 'at' => 'date-time']]);
		$this->route('/settings/inheritable', 'GET', [$this, 'inheritable'], ['response' => 'inheritable-settings', 'summary' => 'Inheritable settings: key, levels, constructor value, schema, owner module; constructor tokens and variables.', 'tags' => ['describe']]);
	}

	public function computed(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$landing = $this->landing($id);
		$now = $this->at($r);
		$versionId = $this->queryString($r, 'version');
		$doc = $landing['document'];
		if ($versionId !== null) {
			$v = $this->c->get(LandingReaderInterface::class)->version($versionId);
			if ($v === null || $v['landing_id'] !== $id) {
				throw new TrlException('trl_not_found', "Version {$versionId} of landing {$id} not found.", [Errors::item('trl_not_found', 'Version not found.', null, $versionId, 'version_not_found')]);
			}
			$doc = is_array($v['snapshot']['document'] ?? null) ? $v['snapshot']['document'] : [];
			$ctx = new ResolveContext($id, $landing['project_id'], ResolveContext::VERSION, [], $now, $v['snapshot']);
		} else {
			$ctx = new ResolveContext($id, $landing['project_id'], ResolveContext::WORKING, [], $now);
		}
		$doc = $this->c->get(Document::class)->upgrade($doc);
		$resolver = $this->c->get(Resolver::class);
		$node = $this->queryString($r, 'node');
		$nodeInfo = null;
		if ($node !== null) {
			$x = $resolver->explainNode($doc, $ctx, $node);
			$state = $x['state'];
			$nodeInfo = $x['node'];
			if ($nodeInfo === null) {
				throw new TrlException('trl_not_found', "Node {$node} is not in the computed tree.", [Errors::item('trl_not_found', 'Node not found (or hidden).', '/tree/nodes/' . $node, $id, 'node_not_found')]);
			}
		} else {
			$state = $resolver->resolve($doc, $ctx);
		}
		$computed = $state->doc;
		$meta = $computed['$computed'] ?? [];
		unset($computed['$computed']);
		$out = [
			'id' => $id,
			'title' => ($landing['name'] !== '' ? $landing['name'] : $id) . ' · ' . $id,
			'landing_id' => $id,
			'revision' => $landing['revision'],
			'version_id' => $versionId,
			'mode' => $ctx->mode,
			'computed' => $this->normalize($computed),
			'resolve' => $meta,
			'next_boundary' => $meta['next_boundary'] ?? null,
			'dependencies' => $state->dependencies,
			'issues' => Issues::group($state->issues),
			'blocking' => Issues::hasBlocking($state->issues),
		];
		if ($this->flag($r, 'explain')) {
			$out['sources'] = $state->sources === [] ? new \stdClass() : $state->sources;
		}
		if ($nodeInfo !== null) {
			$out['node'] = ['id' => $node] + $nodeInfo;
		}
		return $out;
	}

	public function dependencies(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$landing = $this->landing($id);
		$doc = $this->c->get(Document::class)->upgrade($landing['document']);
		$resolver = $this->c->get(Resolver::class);
		$deps = $resolver->dependencies($doc, new ResolveContext($id, $landing['project_id'], ResolveContext::WORKING));
		$resources = [];
		$media = [];
		$fonts = [];
		$landings = [];
		foreach ($deps['dependencies'] as $d) {
			switch ($d['type']) {
				case 'resource':
				case 'font':
					$rid = $d['id'];
					$u = $deps['used'][$rid] ?? null;
					$entry = $resources[$rid] ?? [
						'id' => $rid,
						'type' => $u['type'] ?? ($d['resource_type'] ?? null),
						'revision_used' => $d['revision'],
						'pinned' => !empty($d['pinned']),
						'latest_revision' => null,
						'missing' => !empty($d['missing']),
						'contexts' => [],
					];
					$entry['contexts'][] = $d['context'];
					$resources[$rid] = $entry;
					if ($d['type'] === 'font') {
						$fonts[$rid] = $rid;
					}
					break;
				case 'media':
					$media[$d['id']]['id'] = $d['id'];
					$media[$d['id']]['contexts'][] = $d['context'];
					break;
				case 'landing':
					$landings[$d['id']]['id'] = $d['id'];
					$landings[$d['id']]['contexts'][] = $d['context'];
					break;
			}
		}
		$store = $this->c->get(\AsiaDevTeam\LandingBuilder\Data\Resolve\ResourceStore::class);
		foreach ($resources as $rid => &$e) {
			$row = $store->row($rid);
			if ($row !== null) {
				$e['latest_revision'] = (int) $row['revision'];
				$e['key'] = $row['key'];
				$e['outdated'] = $e['revision_used'] !== null && $e['revision_used'] < (int) $row['revision'];
				$e['draft'] = $row['draft_payload'] !== null;
			}
		}
		unset($e);
		$snap = $this->c->get(Snapshots::class)->changedSincePublished($id, $doc);
		$service = $this->c->get(DependencyService::class);
		$published = null;
		if ($snap['published_version_id'] !== null) {
			$published = ['version_id' => $snap['published_version_id'], 'dependencies' => $service->of('version', $snap['published_version_id'])];
		}
		return [
			'id' => $id,
			'title' => ($landing['name'] !== '' ? $landing['name'] : $id) . ' · ' . $id,
			'landing_id' => $id,
			'revision' => $landing['revision'],
			'working' => [
				'resources' => array_values($resources),
				'fonts' => array_values($fonts),
				'media' => array_values($media),
				'landings' => array_values($landings),
			],
			'published' => $published,
			'changed_since_published' => $snap['changes'],
			'dependents' => $service->dependents('landing', $id),
			'issues' => Issues::group($deps['issues']),
		];
	}

	public function expiry(\WP_REST_Request $r): array
	{
		$days = $this->queryParam($r, 'days');
		$scope = $this->queryString($r, 'scope') ?? 'all';
		if (!in_array($scope, ['all', 'working', 'published', 'resources'], true)) {
			throw TrlException::of('trl_validation_failed', 'scope must be all, working, published or resources.', null, null, 'enum', ['all', 'working', 'published', 'resources']);
		}
		return $this->c->get(ExpiryReport::class)->report([
			'days' => is_scalar($days) && is_numeric($days) ? (int) $days : null,
			'project' => $this->queryString($r, 'project'),
			'landing' => $this->queryString($r, 'landing'),
			'scope' => $scope,
			'now' => $this->at($r),
		]);
	}

	public function inheritable(): array
	{
		$d = $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class);
		return [
			'levels' => ['constructor', 'project', 'landing', 'node'],
			'settings' => $this->c->get(InheritableRegistry::class)->describe(),
			'tokens' => $d->has('data.tokens') ? $d->get('data.tokens') : [],
			'variables' => $d->has('data.variables') ? $d->get('data.variables') : [],
			'timezone' => $d->has('data.timezone') ? $d->get('data.timezone') : 'UTC',
		];
	}

	// ---------------------------------------------------------------- helpers

	/** @return array{id:string, project_id:?string, name:string, revision:int, published_version_id:?string, document:array} */
	private function landing(string $id): array
	{
		if ($this->c->has(LandingStoreInterface::class)) {
			$rec = $this->c->get(LandingStoreInterface::class)->get($id);
			return [
				'id' => $id,
				'project_id' => $rec['project_id'] ?? null,
				'name' => (string) ($rec['name'] ?? ''),
				'revision' => (int) ($rec['revision'] ?? 0),
				'published_version_id' => $rec['published_version_id'] ?? null,
				'document' => is_array($rec['document'] ?? null) ? $rec['document'] : [],
			];
		}
		$l = $this->c->get(LandingReaderInterface::class)->landing($id) ?? throw TrlException::notFound('Landing', $id);
		return ['id' => $id, 'project_id' => $l['project_id'], 'name' => $l['name'], 'revision' => $l['revision'], 'published_version_id' => $l['published_version_id'], 'document' => $l['document']];
	}

	private function at(\WP_REST_Request $r): ?\DateTimeImmutable
	{
		$at = $this->queryString($r, 'at');
		if ($at === null) {
			return null;
		}
		$t = Validity::moment($at, 'UTC', false);
		if ($t === null) {
			throw TrlException::of('trl_validation_failed', 'at must be a date-time (RFC 3339, e.g. 2026-12-31T18:00:00+07:00).', null, null, 'format');
		}
		return $t;
	}

	private function normalize(array $doc): mixed
	{
		try {
			return $this->c->get(SchemaRegistry::class)->normalize('landing-document', $doc);
		} catch (\Throwable) {
			return $doc;
		}
	}


	private function flag(\WP_REST_Request $r, string $name): bool
	{
		$v = $this->queryParam($r, $name);
		return $v !== null && $v !== '' && $v !== '0' && $v !== 'false';
	}
}
