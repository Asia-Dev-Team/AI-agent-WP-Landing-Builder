<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Sticky panel with target actions: fixed to the bottom or top, padded by the safe area
 * (env(safe-area-inset-*)); the page reserves its height (padding and scroll-padding), so content,
 * anchors and focused elements are never hidden under it. The sticky behavior measures the real
 * height, shows the bar after a scroll offset, hides it while the on-screen keyboard is open.
 */
final class StickyBarComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'sticky_bar';
	}

	protected function title(): string
	{
		return 'Sticky bar';
	}

	protected function description(): string
	{
		return 'Fixed panel (bottom or top) with buttons (role button) in an actions group (role actions). props: position bottom|top, reserve — space kept for it before JS measures (CSS length, default 4.5rem), show_after — show after scrolling N px, hide_on_scroll — hide while scrolling down. Visibility per breakpoint — node visibility (e.g. mobile only). Default look: background — token --surface (else the page Canvas color), text — --on-surface, separating line — --border; override with the node style.';
	}

	public function tags(): array
	{
		return ['div', 'aside', 'nav', 'section'];
	}

	public function roles(): array
	{
		return [
			'actions' => ['within' => 'root', 'max' => 1],
			'button' => ['within' => 'root', 'min' => 1],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'position' => ['enum' => ['bottom', 'top']],
			'reserve' => ['type' => 'string', 'pattern' => '^\d{1,4}(\.\d{1,3})?(px|rem|em|vh|dvh|svh)$', 'description' => 'Space reserved for the bar (default 4.5rem).'],
			'show_after' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'description' => 'Show after scrolling this many px (0 — always).'],
			'hide_on_scroll' => ['type' => 'boolean', 'description' => 'Hide while scrolling down, show on scrolling up.'],
		]);
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['buttons'],
			'additionalProperties' => false,
			'properties' => [
				'label' => self::str(200, 'Accessible name of the panel, e.g. "Quick actions".'),
				'position' => ['enum' => ['bottom', 'top']],
				'buttons' => self::list(self::linkParam(), 1, 5),
				'show_after' => ['type' => 'integer', 'minimum' => 0],
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$buttons = array_map(static fn ($b): ?array => self::action($b, 'button'), (array) ($params['buttons'] ?? []));
		$root = ['props' => array_filter(['position' => $params['position'] ?? 'bottom', 'show_after' => $params['show_after'] ?? null], static fn ($v): bool => $v !== null)];
		if (is_string($params['label'] ?? null) && $params['label'] !== '') {
			$root['content'] = ['label' => $params['label']];
		}
		return ['root' => $root, 'children' => [self::n('group', 'actions', ['tag' => 'div'], $buttons)]];
	}

	public function behavior(): ?string
	{
		return 'sticky';
	}

	protected function features(): array
	{
		return ['sticky'];
	}

	public function a11y(): array
	{
		return ['Reserves its height: no overlap of content, anchors and focus (scroll-padding).', 'Safe areas of notched screens.', 'Named region when content.label is set.'];
	}

	public function example(): array
	{
		return ['type' => 'sticky_bar', 'params' => ['label' => 'Quick actions', 'buttons' => [['text' => 'WhatsApp', 'action' => 'act_whatsapp']]], 'visibility' => ['bp' => ['md' => false]]];
	}

	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		$p = self::props($node);
		$pos = ($p['position'] ?? 'bottom') === 'top' ? 'top' : 'bottom';
		$reserve = is_string($p['reserve'] ?? null) && preg_match('/^\d{1,4}(\.\d{1,3})?(px|rem|em|vh|dvh|svh)$/', $p['reserve']) === 1 ? $p['reserve'] : '4.5rem';
		$var = '--trl-sticky-' . $pos;
		$side = $pos === 'top' ? 'top' : 'bottom';
		$this->kit->nodeCss($ctx, 'sticky:' . $pos, ":where(.trl-page){padding-{$side}:var({$var},{$reserve})}:where(html){scroll-padding-{$side}:var({$var},{$reserve})}");
		$label = self::content($node)['label'] ?? null;
		$tag = $this->kit->tag($node, $this);
		return [
			'data-trl-sticky' => $pos,
			'data-trl-show-after' => is_int($p['show_after'] ?? null) && $p['show_after'] > 0 ? (string) $p['show_after'] : null,
			'data-trl-hide-on-scroll' => ($p['hide_on_scroll'] ?? false) === true ? 'true' : null,
			'role' => $tag === 'div' && is_string($label) && $label !== '' ? 'region' : null,
		];
	}
}
