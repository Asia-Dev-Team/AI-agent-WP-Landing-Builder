<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Seo\Issue;
use AsiaDevTeam\LandingBuilder\Seo\Page\Images;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoSettings;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;

/**
 * The JSON-LD graph of a landing: {"@context", "@graph"} in one of four modes (setting
 * seo.jsonld_mode, landing field /jsonld/mode):
 *   auto — formed from the page data (AutoGraph) + listed project entities;
 *   manual — only the agent's graph (/jsonld/graph) + listed and referenced entities;
 *   combined — both; nodes with the same @id are merged, the agent's properties win;
 *   off — no structured data at all.
 * Single source of values: in the agent's graph {"$var": "price"} is substituted by the Resolver (as on the
 * page), {"$node": "<node id>", "field": "/content/text", "as": "text|number|url|image|image_url|raw"} takes the
 * value of a visible node (hidden node — the property goes, the page does not show it either),
 * {"$entity": "res_…"} — a reference {"@id"} to a project entity, which joins the graph. Relative "@id"
 * ("#offer") is made absolute against the page URL, values {"$value", "$validity"} are resolved by the Resolver.
 */
final class GraphBuilder
{
	public const DEFAULT_CONTEXT = 'https://schema.org';

	private static ?\stdClass $remove = null;

	public function __construct(
		private readonly SeoSettings $settings,
		private readonly Entities $entities,
		private readonly AutoGraph $auto,
		private readonly Images $images,
	) {
	}

	/**
	 * @param array $page PageSeoBuilder::build() result
	 * @return array{mode: string, data: ?array, nodes: list<array{node: array, path: ?string, source: string, entity_id: ?string}>, issues: list<array>,
	 *   linked: array<string, array{node: string, value: mixed}>}
	 */
	public function build(ComputedState $state, SeoInput $in, array $page): array
	{
		$mode = $this->settings->jsonldMode($state->doc);
		if ($mode === 'off') {
			return ['mode' => $mode, 'data' => null, 'nodes' => [], 'issues' => [], 'linked' => []];
		}
		$jsonld = is_array($state->doc['jsonld'] ?? null) ? $state->doc['jsonld'] : [];
		$base = $page['url'] !== '' ? $page['url'] : ($page['canonical'] ?? (Urls::origin() . '/'));
		$run = new GraphRun($state, $in, $base);

		$items = [];
		$auto = ['offers' => [], 'reviews' => [], 'webpage' => null, 'kinds' => []];
		if ($mode === 'auto' || $mode === 'combined') {
			$auto = $this->auto->nodes($state, $page, $base);
			array_push($run->issues, ...$auto['issues']);
			foreach ($auto['nodes'] as $n) {
				$items[] = ['node' => $this->value($n['node'], $n['path'] ?? '/jsonld', $run), 'path' => $n['path'], 'source' => 'auto', 'entity_id' => null];
			}
		}
		if ($mode === 'manual' || $mode === 'combined') {
			foreach (is_array($jsonld['graph'] ?? null) ? $jsonld['graph'] : [] as $i => $g) {
				$path = '/jsonld/graph/' . $i;
				$v = $this->value($g, $path, $run);
				if (is_array($v) && $v !== []) {
					$items[] = ['node' => $v, 'path' => $path, 'source' => 'manual', 'entity_id' => null];
				}
			}
		}
		foreach (is_array($jsonld['entities'] ?? null) ? $jsonld['entities'] : [] as $i => $rid) {
			if (is_string($rid)) {
				$run->want($rid, '/jsonld/entities/' . $i);
			}
		}
		$main = null;
		if (isset($jsonld['main_entity'])) {
			$main = $this->value(is_string($jsonld['main_entity']) ? ['@id' => $jsonld['main_entity']] : $jsonld['main_entity'], '/jsonld/main_entity', $run);
		}
		// entities: listed ones and every entity referenced on the way (transitively)
		while (($next = $run->nextEntity()) !== null) {
			[$rid, $path] = $next;
			[$node, $problem] = $run->entity($rid, $this->entities);
			if ($node === null) {
				$run->issues[] = Issue::make('error', 'trl_seo_jsonld_entity_missing', match ($problem) {
					'not_entity' => "Resource {$rid} is not a JSON-LD entity (type \"entity\").",
					'foreign_project' => "Entity {$rid} belongs to another project.",
					default => "Entity {$rid} does not exist.",
				}, $path, 'integrity');
				continue;
			}
			$items[] = ['node' => $this->value($node, $path, $run, true), 'path' => $path, 'source' => 'entity', 'entity_id' => $rid];
		}

		$nodes = $this->merge($items, $run);

		// page links: main entity of the WebPage; automatic offers and reviews belong to the main entity — without
		// it (or when it sets them itself) they are left out: no orphan Offer / Review in the graph
		$mainId = is_array($main) && is_string($main['@id'] ?? null) ? $main['@id'] : null;
		if ($mainId !== null) {
			$this->link($nodes, $auto['webpage'], 'mainEntity', [['@id' => $mainId]]);
		}
		foreach (['offers' => 'offers', 'reviews' => 'review'] as $kind => $property) {
			if ($auto[$kind] === []) {
				continue;
			}
			if ($mainId !== null && $this->link($nodes, $mainId, $property, array_map(static fn (string $id): array => ['@id' => $id], $auto[$kind]))) {
				continue;
			}
			$run->issues[] = Issue::make('info', 'trl_seo_jsonld_' . $kind . '_unattached', ucfirst($kind) . ' of the page are not marked up: they need the item they belong to — set /jsonld/main_entity (a Product, Service, LocalBusiness… node or entity) that does not set "' . $property . '" itself.', '/jsonld/main_entity', 'jsonld');
			$drop = array_flip($auto['kinds'][$kind] ?? []);
			$nodes = array_values(array_filter($nodes, static fn (array $n): bool => !isset($drop[$n['node']['@id'] ?? ''])));
		}

		if ($nodes === []) {
			return ['mode' => $mode, 'data' => null, 'nodes' => [], 'issues' => $run->issues, 'linked' => $run->linked];
		}
		$context = $jsonld['context'] ?? null;
		if ($context === null || $context === '' || $context === []) {
			$context = self::DEFAULT_CONTEXT;
		}
		return [
			'mode' => $mode,
			'data' => ['@context' => $context, '@graph' => array_map(static fn (array $n): array => $n['node'], $nodes)],
			'nodes' => $nodes,
			'issues' => $run->issues,
			'linked' => $run->linked,
			'page_url' => $base,
		];
	}

	/**
	 * Resolve $node / $entity references and relative @id inside a value. Inside an entity, "#name" is relative to
	 * the site root (entities are shared by pages) and $node has no meaning (an entity belongs to no page).
	 */
	private function value(mixed $v, string $path, GraphRun $run, bool $entity = false): mixed
	{
		if (!is_array($v)) {
			return $v;
		}
		if (array_key_exists('$node', $v)) {
			if ($entity) {
				$run->issues[] = Issue::make('warning', 'trl_seo_jsonld_entity_node', 'An entity of the project cannot take values of page nodes ($node): the property is left out. Use {"$var": …} or a literal value.', $path, 'integrity');
				return self::remove();
			}
			return $this->nodeValue($v, $path, $run);
		}
		if (array_key_exists('$entity', $v)) {
			$rid = $v['$entity'];
			if (!is_string($rid) || preg_match(Entities::ID_RE, $rid) !== 1) {
				$run->issues[] = Issue::make('error', 'trl_seo_jsonld_entity_missing', '"$entity" must be the id of an entity resource (res_…).', $path . '/$entity', 'integrity');
				return self::remove();
			}
			$run->want($rid, $path . '/$entity');
			return ['@id' => $run->entityId($rid, $this->entities)];
		}
		if (isset($v['attachment']) && !isset($v['@type'])) {
			$img = $this->images->resolve($v);
			if ($img === null) {
				$run->issues[] = Issue::make('warning', 'trl_seo_jsonld_image_missing', 'The image (attachment ' . (is_scalar($v['attachment']) ? (string) $v['attachment'] : '?') . ') is not available: the property is left out.', $path, 'integrity');
				return self::remove();
			}
			return $img['url'];
		}
		$list = array_is_list($v);
		$out = [];
		foreach ($v as $k => $item) {
			if ($k === '@id' && is_string($item)) {
				$out[$k] = $this->iri($item, $entity ? Urls::origin() . '/' : $run->base);
				continue;
			}
			$r = $this->value($item, $path . '/' . JsonPointer::escape((string) $k), $run, $entity);
			if ($r === self::remove() || ($r === [] && $item !== [])) {
				continue;   // nothing left of it
			}
			if ($list) {
				$out[] = $r;
			} else {
				$out[$k] = $r;
			}
		}
		return $out;
	}

	private function nodeValue(array $ref, string $path, GraphRun $run): mixed
	{
		$id = $ref['$node'];
		if (!is_string($id) || $id === '') {
			$run->issues[] = Issue::make('error', 'trl_seo_jsonld_node_missing', '"$node" must be a node id of the component tree.', $path . '/$node', 'integrity');
			return self::remove();
		}
		$tree = $run->tree();
		$node = $tree->node($id);
		if ($node === null || !$tree->isVisible($id)) {
			$hidden = $node !== null || isset($run->state->doc['$computed']['hidden_nodes'][$id]);
			$run->issues[] = $hidden
				? Issue::make('info', 'trl_seo_jsonld_node_hidden', "Node {$id} is not shown (hidden or outside its validity window): the linked JSON-LD property is left out as well.", $path, 'visible')
				: Issue::make('error', 'trl_seo_jsonld_node_missing', "JSON-LD refers to node {$id}, which does not exist in the component tree.", $path . '/$node', 'integrity');
			return self::remove();
		}
		$field = is_string($ref['field'] ?? null) && $ref['field'] !== '' ? $ref['field'] : null;
		$c = is_array($node['content'] ?? null) ? $node['content'] : [];
		if ($field === null) {
			$value = match (true) {
				is_string($c['text'] ?? null) => $c['text'],
				is_string($c['html'] ?? null) => TreeReader::squash(TreeReader::stripHtml($c['html'])),
				is_array($c['media'] ?? null) => $c['media'],
				default => $tree->text($id),
			};
		} else {
			try {
				$value = JsonPointer::has($node, $field) ? JsonPointer::get($node, $field) : null;
			} catch (\Throwable) {
				$value = null;
			}
			if ($value === null) {
				$run->issues[] = Issue::make('warning', 'trl_seo_jsonld_node_field', "Node {$id} has no field {$field}: the JSON-LD property is left out.", $path . '/field', 'integrity');
				return self::remove();
			}
			if (is_string($value) && str_contains($field, 'html')) {
				$value = TreeReader::squash(TreeReader::stripHtml($value));
			}
		}
		$as = is_string($ref['as'] ?? null) ? $ref['as'] : (is_array($value) && isset($value['attachment']) ? 'image_url' : 'text');
		$out = match ($as) {
			'raw' => $value,
			'number' => Values::toNumber($value),
			'url' => is_string($value) ? Urls::absolute($value, $run->base) : null,
			'image', 'image_url' => $this->images->resolve($value),
			default => is_string($value) ? TreeReader::squash($value) : (is_scalar($value) ? (string) $value : null),
		};
		if (in_array($as, ['image', 'image_url'], true) && is_array($out)) {
			$out = $as === 'image_url' ? $out['url'] : array_filter(['@type' => 'ImageObject', 'contentUrl' => $out['url'], 'url' => $out['url'], 'width' => $out['width'], 'height' => $out['height']], static fn ($x): bool => $x !== null);
		}
		if ($out === null || $out === '') {
			$run->issues[] = Issue::make('warning', 'trl_seo_jsonld_node_field', "The value of node {$id} cannot be read as \"{$as}\": the JSON-LD property is left out.", $path, 'integrity');
			return self::remove();
		}
		$run->linked[$path] = ['node' => $id, 'value' => $out];
		return $out;
	}

	private function iri(string $id, string $base): string
	{
		$id = trim($id);
		if (str_starts_with($id, '#') || (str_starts_with($id, '/') && !str_starts_with($id, '//'))) {
			return (string) (Urls::absolute($id, $base) ?? $id);
		}
		return $id;
	}

	/**
	 * Merge nodes with the same @id: the agent's graph over automatic nodes and entities, an entity over an
	 * automatic node; two nodes of the agent's graph (or two entities) with one @id — a conflict.
	 *
	 * @param list<array{node: mixed, path: ?string, source: string, entity_id: ?string}> $items
	 * @return list<array{node: array, path: ?string, source: string, entity_id: ?string}>
	 */
	private function merge(array $items, GraphRun $run): array
	{
		$rank = ['auto' => 0, 'entity' => 1, 'manual' => 2];
		$out = [];
		$byId = [];
		$sources = [];   // index in $out => sources merged into it
		foreach ($items as $it) {
			if (!is_array($it['node']) || $it['node'] === [] || array_is_list($it['node'])) {
				if ($it['source'] === 'manual') {
					$run->issues[] = Issue::make('error', 'trl_seo_jsonld_node_invalid', 'A node of the JSON-LD graph must be an object.', $it['path'], 'jsonld');
				}
				continue;
			}
			$id = is_string($it['node']['@id'] ?? null) ? $it['node']['@id'] : null;
			if ($id === null || !isset($byId[$id])) {
				if ($id !== null) {
					$byId[$id] = count($out);
				}
				$sources[count($out)] = [$it['source'] => true];
				$out[] = $it;
				continue;
			}
			$k = $byId[$id];
			$prev = $out[$k];
			if (isset($sources[$k][$it['source']]) && $it['source'] !== 'auto') {
				$run->issues[] = Issue::make('error', 'trl_seo_jsonld_id_conflict', "Two " . ($it['source'] === 'entity' ? 'entities' : 'nodes of the graph') . " have the same @id {$id}: the second is left out.", $it['path'], 'ids');
				continue;
			}
			$sources[$k][$it['source']] = true;
			[$low, $high] = $rank[$it['source']] >= $rank[$prev['source']] ? [$prev, $it] : [$it, $prev];
			$out[$k] = ['node' => $high['node'] + $low['node'], 'path' => $high['path'], 'source' => $high['source'], 'entity_id' => $high['entity_id'] ?? $low['entity_id'], 'merged' => true];
		}
		return $out;
	}

	/** Add references to a property of a node; false — no such node, or it sets the property itself. */
	private function link(array &$nodes, ?string $id, string $property, array $refs): bool
	{
		if ($id === null) {
			return false;
		}
		foreach ($nodes as &$n) {
			if (($n['node']['@id'] ?? null) === $id) {
				if (array_key_exists($property, $n['node'])) {
					return false;
				}
				$n['node'][$property] = count($refs) === 1 ? $refs[0] : $refs;
				return true;
			}
		}
		return false;
	}

	private static function remove(): \stdClass
	{
		return self::$remove ??= new \stdClass();
	}
}
