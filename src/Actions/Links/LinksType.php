<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Links;

use AsiaDevTeam\LandingBuilder\Actions\ActionBuilder;
use AsiaDevTeam\LandingBuilder\Actions\ActionsSchemas;
use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\Support\Url;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;
use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResolveResult;

/**
 * Component type "links", registered through Hooks::COMPONENT_TYPES: a list of internal links as plain
 * <a href> in the server HTML — parent, children, siblings, related pages, a thematic group, a collection (catalog,
 * navigation list), results of the automatic linking rules, breadcrumbs. The element of the node is built by the
 * components toolkit like every built-in type (classes, role, anchor, attributes, data-trl-node / data-trl-events,
 * style and visibility of the node). Lists that depend on other pages come from the version snapshot when a version
 * is rendered (fixed at publication), live for a working copy; URLs of landings are always current.
 * A member that is not published: no item (if_unpublished "hide", default) or its text ("text"); the page itself —
 * its text with aria-current="page".
 */
final class LinksType implements ComponentTypeInterface
{
	public const TYPE = 'links';
	public const SOURCES = ['parent', 'children', 'siblings', 'related', 'group', 'collection', 'auto', 'breadcrumbs'];
	private const TAGS = ['nav', 'div', 'aside', 'section'];

	/** @param object $kit the components toolkit (element(), tag()) given by Hooks::COMPONENT_TYPES */
	public function __construct(
		private readonly LinkSources $sources,
		private readonly PageActions $actions,
		private readonly SharedResources $resources,
		private readonly LandingInfo $landings,
		private readonly object $kit,
	) {
	}

	public function id(): string
	{
		return self::TYPE;
	}

	public function category(): string
	{
		return 'base';
	}

	public function describe(): array
	{
		return [
			'id' => self::TYPE,
			'category' => 'base',
			'title' => 'Internal links',
			'description' => 'List of internal links (module actions): props.source parent | children | siblings | related | group (props.group) | collection (props.collection) | auto (linking rules) | breadcrumbs (seo.breadcrumbs, else the chain of links.parent). Plain <a href>; URLs of landings are current, lists that depend on other pages are fixed in the version at publication.',
			'tags' => self::TAGS,
			'default_tag' => 'nav',
			'children' => 'none',
			'content' => $this->schema()['properties']['content'],
			'props' => $this->schema()['properties']['props'],
			'behavior' => null,
			'a11y' => ['content.label becomes aria-label of the list (several navigation lists on a page need different labels).', 'Breadcrumbs: ordered list, the current page marked aria-current="page".'],
			'example' => ['type' => self::TYPE, 'tag' => 'nav', 'content' => ['label' => 'Other stations'], 'props' => ['source' => 'group', 'group' => 'res_01jfz0000000000000000000g1', 'limit' => 6]],
		];
	}

	public function schema(): array
	{
		$res = ['type' => 'string', 'pattern' => ActionsSchemas::RES_ID];
		return [
			'properties' => [
				'tag' => ['enum' => self::TAGS, 'description' => 'Semantic tag; default "nav".'],
				'content' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => ['label' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Accessible name (aria-label).']],
				],
				'props' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => [
						'source' => ['enum' => self::SOURCES],
						'group' => $res + ['description' => 'source group: thematic group (collection resource).'],
						'collection' => $res + ['description' => 'source collection: collection resource.'],
						'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'At most this many items (breadcrumbs: the nearest ancestors and the page itself).'],
						'if_unpublished' => ['enum' => ['hide', 'text'], 'description' => 'A member that is not published: hidden (default) or its text without a link.'],
					],
				],
			],
		];
	}

	/** Key of the list a node shows (null — incomplete). */
	public static function sourceKey(array $props): ?string
	{
		$s = $props['source'] ?? null;
		return match ($s) {
			'group' => is_string($props['group'] ?? null) ? 'group:' . $props['group'] : null,
			'collection' => is_string($props['collection'] ?? null) ? 'collection:' . $props['collection'] : null,
			'parent', 'children', 'siblings', 'related', 'auto', 'breadcrumbs' => $s,
			default => null,
		};
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$id = (string) ($node['id'] ?? '');
		$props = is_array($node['props'] ?? null) ? $node['props'] : [];
		$key = self::sourceKey($props);
		$path = '/tree/nodes/' . JsonPointer::escape($id) . '/props';
		if ($key === null) {
			$ctx->addIssue(Issues::error('trl_actions_links_source', 'Node of type links needs props.source (and props.group / props.collection for those sources).', $path, $id));
			return '';
		}
		$crumbs = $key === 'breadcrumbs';
		$items = $this->items($key, $ctx, $path, $id);
		$this->landings->prefetch(array_values(array_filter(array_map(static fn (mixed $i): mixed => is_array($i) ? ($i['landing'] ?? null) : null, $items), 'is_string')));
		$text = ($props['if_unpublished'] ?? 'hide') === 'text';
		$out = [];
		$count = count($items);
		foreach ($items as $i => $it) {
			$link = $this->resolve($it, $ctx);
			if ($link['problem'] !== null) {
				$ctx->addIssue(Issues::warning('trl_actions_link_target', $link['problem'], $path, $id));
			}
			$anchor = Html::esc($link['anchor']);
			if ($link['self'] || ($crumbs && $i === $count - 1)) {
				$inner = '<span aria-current="page">' . $anchor . '</span>';
			} elseif ($link['href'] !== null) {
				$inner = '<a' . self::linkAttrs($link['href'], is_array($it['attrs'] ?? null) ? $it['attrs'] : []) . '>' . $anchor . '</a>';
			} elseif ($text && $link['anchor'] !== '') {
				$inner = '<span>' . $anchor . '</span>';
			} else {
				continue;
			}
			$out[] = '<li class="trl-links__item">' . $inner . '</li>';
		}
		if (isset($props['limit']) && is_int($props['limit'])) {
			// breadcrumbs keep the page itself and its nearest ancestors
			$out = $crumbs ? array_slice($out, -$props['limit']) : array_slice($out, 0, $props['limit']);
		}
		if ($out === []) {
			return '';
		}
		$li = implode('', $out);
		if (str_contains($li, '<a ') && $this->actions->forwards($ctx)) {
			$this->actions->useParams($ctx);
		}
		$label = $node['content']['label'] ?? null;
		$list = $crumbs ? 'ol' : 'ul';
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), '<' . $list . ' class="trl-links__list">' . $li . '</' . $list . '>', is_string($label) && $label !== '' ? ['aria-label' => $label] : []);
	}

	/** Items of a source for this render: from the document, the version snapshot or live. @return list<array> */
	public function items(string $key, RenderContext $ctx, string $path = '', ?string $nodeId = null): array
	{
		$doc = $ctx->state->doc;
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		if ($key === 'parent') {
			return is_string($links['parent'] ?? null) ? [['landing' => $links['parent']]] : [];
		}
		if ($key === 'related') {
			return array_values(array_filter((array) ($links['related'] ?? []), 'is_array'));
		}
		if ($key === 'breadcrumbs' && is_array($doc['seo']['breadcrumbs'] ?? null) && $doc['seo']['breadcrumbs'] !== []) {
			return array_map(static fn (array $b): array => array_filter(['landing' => $b['landing_id'] ?? null, 'url' => $b['url'] ?? ($b['path'] ?? null), 'anchor' => is_string($b['name'] ?? null) ? $b['name'] : null], static fn (mixed $v): bool => $v !== null), array_values(array_filter($doc['seo']['breadcrumbs'], 'is_array')));
		}
		if ($ctx->options->snapshot !== null) {
			$fixed = ResolveResult::fixed($ctx->state, 'actions');
			if (is_array($fixed['lists'][$key] ?? null)) {
				return $fixed['lists'][$key];
			}
			$ctx->addIssue(Issues::warning('trl_actions_links_not_fixed', "The version does not hold the list \"{$key}\" (published before it was used, or by an older plugin): the list is empty until the page is published again.", $path, $nodeId));
			return [];
		}
		$projectId = (string) ($ctx->options->projectId ?? '');
		if ($projectId === '') {
			return [];
		}
		return $this->sources->source($key, $projectId, (string) ($ctx->options->landingId ?? ''), $doc, fn (string $rid, string $type): mixed => $this->resources->payload($ctx, $rid, $type));
	}

	/** @return array{href: ?string, anchor: string, problem: ?string, self: bool} */
	private function resolve(array $it, RenderContext $ctx): array
	{
		$anchor = is_string($it['anchor'] ?? null) ? $it['anchor'] : '';
		if (is_string($it['landing'] ?? null)) {
			$info = $this->landings->get($it['landing']);
			if ($anchor === '') {
				$anchor = (string) ($info['name'] ?? '');
			}
			if ($it['landing'] === $ctx->options->landingId) {
				return ['href' => null, 'anchor' => $anchor, 'problem' => null, 'self' => true];
			}
			if ($info === null) {
				return ['href' => null, 'anchor' => $anchor, 'problem' => "Link to landing {$it['landing']}, which does not exist.", 'self' => false];
			}
			if ($ctx->options->projectId !== null && $info['project_id'] !== $ctx->options->projectId) {
				return ['href' => null, 'anchor' => $anchor, 'problem' => "Link to landing {$it['landing']} of another project.", 'self' => false];
			}
			if ($info['status'] !== 'published' || !is_string($info['url']) || $info['url'] === '') {
				return ['href' => null, 'anchor' => $anchor, 'problem' => "Link to landing {$it['landing']}, which is not published.", 'self' => false];
			}
			return ['href' => $info['url'], 'anchor' => $anchor, 'problem' => null, 'self' => false];
		}
		$url = is_string($it['url'] ?? null) ? Url::normalize($it['url']) : '';
		if ($url !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//') && function_exists('home_url')) {
			$url = (string) home_url($url);
		}
		return ActionBuilder::safeLink($url)
			? ['href' => $url, 'anchor' => $anchor !== '' ? $anchor : $url, 'problem' => null, 'self' => false]
			: ['href' => null, 'anchor' => $anchor, 'problem' => 'A link of the list has no valid address.', 'self' => false];
	}

	/** Attributes of an item link: href, rel (noopener for a new tab), target, title — escaped. */
	private static function linkAttrs(string $href, array $attrs): string
	{
		$a = ['href' => $href];
		$rel = array_values(array_intersect((array) ($attrs['rel'] ?? []), ActionBuilder::REL));
		if (($attrs['target'] ?? null) === '_blank') {
			$a['target'] = '_blank';
			$rel = array_values(array_unique([...$rel, 'noopener']));
		}
		if ($rel !== []) {
			$a['rel'] = implode(' ', $rel);
		}
		if (is_string($attrs['title'] ?? null) && $attrs['title'] !== '') {
			$a['title'] = $attrs['title'];
		}
		$s = '';
		foreach ($a as $k => $v) {
			$s .= ' ' . $k . '="' . Html::esc($v) . '"';
		}
		return $s;
	}
}
