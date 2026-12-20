<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService;
use AsiaDevTeam\LandingBuilder\Components\Render\RenderState;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\Svg;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Shared toolkit of component types: the element builder (classes, allowed attributes, anchors,
 * visibility classes, client-core attributes, ARIA wiring of composites), text and safe HTML,
 * media, interface strings. One instance per module.
 *
 * Element of a node: <tag id class="trl-n-<id> trl-c-<type> [trl-r-<role>] <agent classes>"
 *   data-trl-node data-trl-actions data-trl-events …> — the style module (C) targets .trl-n-<id> (styles
 *   and visibility per breakpoint); the client core (F) reads the data-trl-* attributes.
 */
final class Kit
{
	/**
	 * Filter of the actions module (F): attributes of an element for the node's actions (asked for every node when
	 * the page has actions: a node may be the target of a show / hide / toggle action of another one).
	 * apply_filters(ACTION_FILTER, array $attrs, array $node, RenderContext $ctx): array
	 * Allowed result keys: href, target, rel, download, hreflang, type, referrerpolicy, command,
	 * commandfor, popovertarget, popovertargetaction, title, aria-*, data-* (data-trl-* included).
	 */
	public const ACTION_FILTER = 'trl_component_action_attrs';

	private const ACTION_ATTRS = ['href', 'target', 'rel', 'download', 'hreflang', 'type', 'referrerpolicy', 'command', 'commandfor', 'popovertarget', 'popovertargetaction', 'title'];

	public function __construct(
		public readonly ComponentRegistry $registry,
		public readonly UrlPolicy $urls,
		public readonly HtmlSanitizer $html,
		public readonly Svg $svg,
		public readonly EmbedService $embed,
		public readonly Settings $settings,
		public readonly ?SchemaRegistry $schemas = null,
	) {
	}

	/**
	 * {"$ref": "urn:trl:schema:<name>"} when a neighbour module registered that schema, else the
	 * fallback (the reference is picked up automatically once the module is present: schemas are
	 * assembled lazily, after every module registered).
	 */
	public function ref(string $name, array $fallback): array
	{
		return $this->schemas !== null && $this->schemas->has($name) ? ['$ref' => SchemaRegistry::ID_PREFIX . $name] : $fallback;
	}

	public function state(RenderContext $ctx): RenderState
	{
		return RenderState::of($ctx);
	}

	public function t(RenderContext $ctx, string $key, string|int ...$args): string
	{
		return $this->settings->t($ctx->state->doc, $key, ...$args);
	}

	public function setting(RenderContext $ctx, string $key, mixed $fallback = null): mixed
	{
		return $this->settings->get($ctx->state->doc, $key, $fallback);
	}

	/** Inheritable setting at a node: its computed "settings" (the resolver applies inheritance), else the landing. */
	public function nodeSetting(array $node, RenderContext $ctx, string $key, mixed $fallback = null): mixed
	{
		$own = $node['settings'][$key] ?? null;
		if (is_array($own) && ($own['$off'] ?? false) === true) {
			return null;
		}
		return $own ?? $this->setting($ctx, $key, $fallback);
	}

	/** Tag of a node: its own if the type allows it, else the type default. */
	public function tag(array $node, ComponentTypeInterface $type): string
	{
		if ($type instanceof Types\AbstractType) {
			return $type->renderedTag($node);
		}
		$d = $type->describe();
		$tag = is_string($node['tag'] ?? null) ? strtolower($node['tag']) : '';
		return in_array($tag, $d['tags'] ?? [], true) ? $tag : (string) ($d['default_tag'] ?? 'div');
	}

	/**
	 * Element id of a node: anchor, else attrs.id, else (when required for ARIA wiring or already
	 * required earlier) "trl-<id>"; null — no id attribute.
	 */
	public function elementId(array $node, RenderContext $ctx, bool $require = false): ?string
	{
		$anchor = $node['anchor'] ?? null;
		if (is_string($anchor) && preg_match('/' . AttrPolicy::ID_PATTERN . '/D', $anchor) === 1) {
			return $anchor;
		}
		$own = $node['attrs']['id'] ?? null;
		if (is_string($own) && preg_match('/' . AttrPolicy::ID_PATTERN . '/D', $own) === 1) {
			return $own;
		}
		$id = (string) ($node['id'] ?? '');
		$state = $this->state($ctx);
		if ($require) {
			$state->forcedIds[$id] = true;
		}
		return isset($state->forcedIds[$id]) ? 'trl-' . Html::cssId($id) : null;
	}

	/**
	 * ARIA wiring of a composite on one of its inner nodes: $force overrides the agent's attributes,
	 * $soft applies only where the agent set nothing.
	 */
	public function overlay(RenderContext $ctx, string $nodeId, array $force = [], array $soft = [], array $classes = []): void
	{
		$s = $this->state($ctx);
		$cur = $s->overlay[$nodeId] ?? ['force' => [], 'soft' => [], 'classes' => []];
		$cur['force'] = $force + $cur['force'];
		$cur['soft'] = $soft + $cur['soft'];
		$cur['classes'] = array_values(array_unique([...$cur['classes'], ...$classes]));
		$s->overlay[$nodeId] = $cur;
	}

	public function useBehavior(RenderContext $ctx, string $behavior): void
	{
		$this->state($ctx)->behaviors[$behavior] = true;
	}

	public function useFeature(RenderContext $ctx, string ...$features): void
	{
		foreach ($features as $f) {
			$this->state($ctx)->features[$f] = true;
		}
	}

	/**
	 * Client visibility of the page (assets/js/visibility.js, loaded in <head>): a node whose visibility is decided
	 * in the browser before the first paint — $entry {when?: conditions, remember?: true (a state remembered by a
	 * show / hide / toggle action with persist applies)} for element $elementId; without a node — only the runtime
	 * (show / hide / toggle / set_var actions of the page). Entries of one node merge.
	 */
	public function clientVisibility(RenderContext $ctx, ?string $nodeId = null, ?string $elementId = null, array $entry = []): void
	{
		$s = $this->state($ctx);
		$s->clientVisibility = true;
		if ($nodeId === null || $nodeId === '' || $elementId === null || $elementId === '' || $entry === []) {
			return;
		}
		$s->visibility[$nodeId] = array_replace($s->visibility[$nodeId] ?? [], ['el' => $elementId], $entry);
	}

	public function nodeCss(RenderContext $ctx, string $key, string $css): void
	{
		$this->state($ctx)->nodeCss[$key] = $css;
	}

	public function issue(RenderContext $ctx, array $issue): void
	{
		$ctx->addIssue($issue);
	}

	/**
	 * All attributes of a node element.
	 *
	 * @param array<string, mixed> $typeAttrs attributes set by the type (href, type, aria-level…)
	 * @param list<string> $extraClasses module classes (trl-…)
	 * @return array<string, mixed>
	 */
	public function attrs(array $node, RenderContext $ctx, array $typeAttrs = [], array $extraClasses = []): array
	{
		$nodeId = (string) ($node['id'] ?? '');
		$state = $this->state($ctx);
		$state->rendered[$nodeId] = true;
		$agent = AttrPolicy::clean($node['attrs'] ?? []);
		unset($agent['id']);
		$a = array_replace($typeAttrs, $agent);
		$a = array_replace($a, $this->actionAttrs($node, $ctx));
		$ov = $state->overlay[$nodeId] ?? null;
		if ($ov !== null) {
			$a = array_replace($a, $ov['force']);
			foreach ($ov['soft'] as $k => $v) {
				if (!isset($a[$k]) || $a[$k] === '') {
					$a[$k] = $v;
				}
			}
		}
		$initial = $node['visibility']['initial'] ?? null;
		if ($initial === 'hidden') {
			$a['hidden'] = true;
		} elseif ($initial === 'visible') {
			unset($a['hidden']);
		}
		$when = $node['visibility']['when'] ?? null;
		if (is_array($when) && $when !== []) {
			// a state remembered for this node id (show / hide / toggle with persist, on any landing of the project) wins
			$this->clientVisibility($ctx, $nodeId, (string) $this->elementId($node, $ctx, true), ['when' => array_values($when), 'remember' => true]);
		}
		$id = $this->elementId($node, $ctx);
		if ($id !== null) {
			if (isset($state->htmlIds[$id]) && $state->htmlIds[$id] !== $nodeId) {
				$ctx->addIssue(Issues::error('trl_components_duplicate_html_id', "Element id \"{$id}\" is used by nodes {$state->htmlIds[$id]} and {$nodeId}.", '/tree/nodes/' . self::esc($nodeId) . '/anchor', $nodeId));
			}
			$state->htmlIds[$id] = $nodeId;
		}
		$classes = ['trl-n-' . Html::cssId($nodeId), 'trl-c-' . str_replace('_', '-', (string) ($node['type'] ?? ''))];
		if (is_string($node['role'] ?? null) && preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $node['role']) === 1) {
			$classes[] = 'trl-r-' . str_replace('_', '-', $node['role']);
		}
		$classes = [...$classes, ...$extraClasses, ...($ov['classes'] ?? [])];
		foreach ((array) ($node['classes'] ?? []) as $c) {
			if (is_string($c) && Html::isAgentClass($c)) {
				$classes[] = $c;
			}
		}
		$out = ['id' => $id, 'class' => implode(' ', array_values(array_unique($classes)))];
		$actions = self::idList($node['actions'] ?? []);
		$events = self::idList($node['events'] ?? []);
		if ($ctx->isPreview() || $actions !== [] || $events !== [] || isset($typeAttrs['data-trl-behavior'])) {
			$out['data-trl-node'] = $nodeId;
		}
		if ($actions !== []) {
			$out['data-trl-actions'] = implode(' ', $actions);
		}
		if ($events !== []) {
			$out['data-trl-events'] = implode(' ', $events);
		}
		unset($a['id'], $a['class']);
		return $out + $a;
	}

	public function open(array $node, RenderContext $ctx, string $tag, array $typeAttrs = [], array $extraClasses = []): string
	{
		return Html::open($tag, $this->attrs($node, $ctx, $typeAttrs, $extraClasses));
	}

	public function element(array $node, RenderContext $ctx, string $tag, string $inner, array $typeAttrs = [], array $extraClasses = []): string
	{
		return Html::el($tag, $this->attrs($node, $ctx, $typeAttrs, $extraClasses), $inner);
	}

	/**
	 * Attributes for the node's actions from the actions module (F), checked: allowed names,
	 * href by the link policy.
	 *
	 * @return array<string, mixed>
	 */
	public function actionAttrs(array $node, RenderContext $ctx): array
	{
		// a node without actions of its own is asked too when the page has actions: it may be the target of one (show / hide / toggle)
		if ((self::idList($node['actions'] ?? []) === [] && empty($ctx->state->doc['actions'])) || !function_exists('apply_filters')) {
			return [];
		}
		$cacheKey = 'action:' . (string) ($node['id'] ?? '');
		$state = $this->state($ctx);
		if (array_key_exists($cacheKey, $state->vars)) {
			return $state->vars[$cacheKey];
		}
		$raw = apply_filters(self::ACTION_FILTER, [], $node, $ctx);
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $name => $value) {
			$name = strtolower((string) $name);
			if (!in_array($name, self::ACTION_ATTRS, true) && preg_match('/^(aria|data)-[a-z0-9][a-z0-9._-]*$/', $name) !== 1) {
				continue;
			}
			if (!is_scalar($value)) {
				continue;
			}
			// preview: an element policy beats the document's no-referrer — the token would leave in a Referer
			if ($name === 'referrerpolicy' && $ctx->isPreview()) {
				continue;
			}
			$v = is_bool($value) ? $value : (string) $value;
			$ok = match ($name) {
				'href' => ($v = $this->urls->clean((string) $v)) !== null,
				'target' => in_array($v, ['_blank', '_self', '_parent', '_top'], true),
				'command' => is_string($v) && preg_match('/^(show-modal|close|request-close|toggle-popover|show-popover|hide-popover|--[a-z0-9-]+)$/', $v) === 1,
				'commandfor', 'popovertarget' => is_string($v) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,99}$/D', $v) === 1,
				'referrerpolicy' => in_array($v, ['no-referrer', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url'], true),
				'download' => $v === true || (is_string($v) && preg_match('#^[^/\\\\<>:"|?*\x00-\x1F]{1,200}$#', $v) === 1),
				default => true,
			};
			if ($ok) {
				$out[$name] = $v;
			} else {
				$ctx->addIssue(Issues::warning('trl_components_action_attr_rejected', "Attribute {$name} produced for the node's actions was rejected.", '/tree/nodes/' . self::esc((string) ($node['id'] ?? '')) . '/actions', (string) ($node['id'] ?? '')));
			}
		}
		if (($out['target'] ?? null) === '_blank') {
			$rel = preg_split('/\s+/', (string) ($out['rel'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			if (!in_array('noopener', $rel, true) && !in_array('noreferrer', $rel, true)) {
				$rel[] = 'noopener';
			}
			$out['rel'] = implode(' ', $rel);
		}
		return $state->vars[$cacheKey] = $out;
	}

	/** The link points to the page itself (aria-current="page"). */
	public function isCurrentPage(?string $href, RenderContext $ctx): bool
	{
		$page = $ctx->options->publicUrl;
		if ($href === null || $href === '' || $page === '' || str_starts_with($href, '#')) {
			return false;
		}
		$norm = static function (string $u): array {
			$p = parse_url($u);
			return [strtolower((string) ($p['host'] ?? '')), rtrim((string) ($p['path'] ?? '/'), '/')];
		};
		[$ph, $pp] = $norm($page);
		[$hh, $hp] = $norm($href);
		return $hp === $pp && ($hh === '' || $hh === $ph);
	}

	/**
	 * Text content: "html" (safe HTML, $mode inline|flow) or "text" (plain, line breaks → <br>).
	 */
	public function content(array $content, RenderContext $ctx, string $mode = HtmlSanitizer::INLINE, bool $noInteractive = false, bool $breaks = true): string
	{
		if (is_string($content['html'] ?? null) && $content['html'] !== '') {
			return $this->html->clean($content['html'], $mode, $noInteractive);
		}
		if (is_string($content['text'] ?? null) || is_int($content['text'] ?? null) || is_float($content['text'] ?? null)) {
			return $breaks ? Html::textWithBreaks((string) $content['text']) : Html::text((string) $content['text']);
		}
		return '';
	}

	/** Plain text of a content object (for accessible names and checks). */
	public function plain(array $content): string
	{
		if (is_string($content['html'] ?? null) && $content['html'] !== '') {
			return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($this->html->clean($content['html'], HtmlSanitizer::FLOW)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
		}
		return trim((string) ($content['text'] ?? ''));
	}

	/**
	 * <img>/<picture> for a media reference: the media module (G) when present, else a plain <img>
	 * with alt and dimensions from WordPress.
	 *
	 * @param array<string, mixed> $options options of MediaServiceInterface::imageHtml: path (JSON Pointer of
	 *        the reference), class, attrs (id, data-*, aria-*), priority, loading, sizes
	 */
	public function media(array $ref, array $options, RenderContext $ctx): string
	{
		if ($ctx->hasService(MediaServiceInterface::class)) {
			return $ctx->service(MediaServiceInterface::class)->imageHtml($ref, $options, $ctx);
		}
		$id = is_int($ref['attachment'] ?? null) ? $ref['attachment'] : 0;
		if ($id <= 0 || !function_exists('wp_get_attachment_image_src')) {
			return '';
		}
		$src = wp_get_attachment_image_src($id, 'full');
		if (!is_array($src) || !is_string($src[0] ?? null)) {
			$ctx->addIssue(Issues::error('trl_components_media_missing', "Attachment {$id} not found.", isset($options['path']) ? (string) $options['path'] : null, (string) $id));
			return '';
		}
		$decorative = ($ref['decorative'] ?? false) === true;
		$alt = $decorative ? '' : (is_string($ref['alt'] ?? null) ? $ref['alt'] : (function_exists('get_post_meta') ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : ''));
		$priority = ($ref['priority'] ?? $options['priority'] ?? false) === true;
		$loading = $ref['loading'] ?? $options['loading'] ?? null;
		$sizes = $ref['sizes'] ?? $options['sizes'] ?? null;
		$a = [
			'class' => is_string($options['class'] ?? null) && $options['class'] !== '' ? $options['class'] : null,
			'src' => (string) $src[0],
			'alt' => $alt,
			'width' => isset($src[1]) && (int) $src[1] > 0 ? (string) (int) $src[1] : null,
			'height' => isset($src[2]) && (int) $src[2] > 0 ? (string) (int) $src[2] : null,
			'loading' => $priority ? 'eager' : (in_array($loading, ['lazy', 'eager'], true) ? $loading : 'lazy'),
			'decoding' => $priority ? null : 'async',
			'fetchpriority' => $priority ? 'high' : null,
			'sizes' => is_string($sizes) ? $sizes : null,
			'title' => is_string($ref['title'] ?? null) && $ref['title'] !== '' ? $ref['title'] : null,
		];
		foreach ((array) ($options['attrs'] ?? []) as $k => $v) {
			if (is_string($k) && preg_match('/^(id|data-[a-z0-9_.-]+|aria-[a-z]+)$/D', $k) === 1 && is_scalar($v) && !isset($a[$k])) {
				$a[$k] = is_bool($v) ? $v : (string) $v;
			}
		}
		return Html::el('img', $a);
	}

	/**
	 * Node attributes split for the media module: class string and the remaining attributes.
	 *
	 * @return array{class:string, attrs:array<string, mixed>}
	 */
	public function mediaAttrs(array $node, RenderContext $ctx, array $extraClasses = []): array
	{
		$a = array_filter($this->attrs($node, $ctx, [], $extraClasses), static fn ($v): bool => $v !== null && $v !== false);
		$class = (string) ($a['class'] ?? '');
		unset($a['class']);
		return ['class' => $class, 'attrs' => $a];
	}

	/**
	 * URL and MIME type of an attachment (video files, posters, captions): the media module when
	 * present, else WordPress.
	 *
	 * @return array{url:string, mime:string}|null
	 */
	public function attachment(int $id, RenderContext $ctx): ?array
	{
		if ($id <= 0) {
			return null;
		}
		if ($ctx->hasService(MediaServiceInterface::class)) {
			$a = $ctx->service(MediaServiceInterface::class)->attachment($id);
			return is_array($a) && is_string($a['url'] ?? null) ? ['url' => $a['url'], 'mime' => (string) ($a['mime'] ?? '')] : null;
		}
		if (!function_exists('wp_get_attachment_url')) {
			return null;
		}
		$url = wp_get_attachment_url($id);
		if (!is_string($url) || $url === '') {
			return null;
		}
		return ['url' => $url, 'mime' => function_exists('get_post_mime_type') ? (string) get_post_mime_type($id) : ''];
	}

	/** @return list<string> valid ids of actions/events */
	public static function idList(mixed $v): array
	{
		if (!is_array($v)) {
			return [];
		}
		return array_values(array_unique(array_filter($v, static fn ($x): bool => is_string($x) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $x) === 1)));
	}

	/** JSON Pointer token escape. */
	public static function esc(string $token): string
	{
		return str_replace(['~', '/'], ['~0', '~1'], $token);
	}

	public static function nodePath(string $nodeId, string $suffix = ''): string
	{
		return '/tree/nodes/' . self::esc($nodeId) . $suffix;
	}
}
