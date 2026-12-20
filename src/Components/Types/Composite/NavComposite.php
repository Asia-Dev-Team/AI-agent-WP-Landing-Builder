<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Render\Breakpoints;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Navigation menu. Below props.collapse_below the list sits in a panel opened by
 * the toggle button through the native Popover API (works without JavaScript: light dismiss, Esc);
 * from that width up the toggle is hidden and the panel is laid out inline. The nav behavior syncs
 * aria-expanded, closes the panel on link click and on resize, adds disclosure buttons to submenus.
 * Links to the page itself get aria-current="page".
 */
final class NavComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'nav';
	}

	protected function title(): string
	{
		return 'Navigation';
	}

	protected function description(): string
	{
		return 'Menu <nav aria-label>: toggle button (role toggle), panel (role panel) with the list (role list, ul) of items (role item, li) with links (role link); nested lists — role submenu. props.collapse_below — breakpoint name (sm, md, lg… of the style module) or CSS length below which the menu collapses into the toggle; "never" — always expanded. Style the list (role list), not the panel.';
	}

	public function tags(): array
	{
		return ['nav'];
	}

	public function roles(): array
	{
		return [
			'toggle' => ['within' => 'root', 'max' => 1, 'types' => ['button']],
			'panel' => ['within' => 'root', 'max' => 1],
			'list' => ['within' => 'root', 'min' => 1, 'tags' => ['ul', 'ol']],
			'item' => ['within' => 'root', 'tags' => ['li']],
			'submenu' => ['within' => 'root', 'tags' => ['ul', 'ol']],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'collapse_below' => ['type' => 'string', 'pattern' => '^([a-z][a-z0-9_-]{0,31}|\d{1,5}(\.\d{1,3})?(px|em|rem)|never)$', 'description' => 'Breakpoint name, CSS length, or "never" (default "md").'],
		]);
	}

	public function paramsSchema(): array
	{
		$item = ['type' => 'object', 'additionalProperties' => false, 'required' => ['text'], 'properties' => [
			'text' => self::str(500), 'href' => self::str(4096) + ['format' => 'safe-url'], 'action' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$'],
			'children' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text'], 'properties' => [
				'text' => self::str(500), 'href' => self::str(4096) + ['format' => 'safe-url'], 'action' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$'],
			]]],
		]];
		return [
			'type' => 'object',
			'required' => ['items'],
			'additionalProperties' => false,
			'properties' => [
				'label' => self::str(500, 'Accessible name of the menu, e.g. "Main menu".'),
				'items' => self::list($item, 1, 100),
				'collapse_below' => ['type' => 'string'],
			],
		];
	}

	public static function items(array $items, string $role = 'list'): array
	{
		$lis = [];
		foreach ($items as $it) {
			if (!is_array($it)) {
				continue;
			}
			$link = self::action(['text' => $it['text'] ?? '', 'href' => $it['href'] ?? null, 'action' => $it['action'] ?? null], 'link', 'link');
			$sub = is_array($it['children'] ?? null) && $it['children'] !== [] ? self::items($it['children'], 'submenu') : null;
			$lis[] = self::n('group', 'item', ['tag' => 'li'], [$link, $sub]);
		}
		return self::n('group', $role, ['tag' => 'ul'], $lis);
	}

	public function blueprint(array $params, array $env): array
	{
		$root = ['props' => ['collapse_below' => is_string($params['collapse_below'] ?? null) ? $params['collapse_below'] : 'md']];
		if (is_string($params['label'] ?? null) && $params['label'] !== '') {
			$root['content'] = ['label' => $params['label']];
		}
		return ['root' => $root, 'children' => [
			self::n('button', 'toggle', [], [self::n('icon', null, ['content' => ['name' => 'menu']])]),
			self::n('group', 'panel', ['tag' => 'div'], [self::items((array) ($params['items'] ?? []))]),
		]];
	}

	public function behaviorRoles(): array
	{
		return ['toggle'];
	}

	public function behavior(): ?string
	{
		return 'nav';
	}

	protected function features(): array
	{
		return ['nav'];
	}

	public function a11y(): array
	{
		return ['<nav> with aria-label; toggle with aria-expanded and aria-controls; works without JavaScript (Popover API); aria-current on the current page link; submenus as disclosure buttons.'];
	}

	public function example(): array
	{
		return ['type' => 'nav', 'params' => ['label' => 'Menu', 'items' => [['text' => 'Prices', 'href' => '#prices'], ['text' => 'Reviews', 'href' => '#reviews']], 'collapse_below' => 'md']];
	}

	protected function wire(array $node, RenderContext $ctx): void
	{
		$m = $this->members($node, $ctx);
		$toggle = $m['toggle'][0] ?? null;
		$panel = $m['panel'][0] ?? null;
		$min = Breakpoints::minWidth($this->kit, $ctx, self::props($node)['collapse_below'] ?? 'md');
		if ($toggle === null || $panel === null || $min === null) {
			if ($toggle !== null) {
				$this->kit->overlay($ctx, (string) $toggle['id'], ['hidden' => true]);
			}
			return;
		}
		$panelId = (string) $this->kit->elementId($panel, $ctx, true);
		$this->kit->overlay($ctx, (string) $toggle['id'], ['popovertarget' => $panelId, 'aria-controls' => $panelId, 'aria-expanded' => 'false', 'data-trl-nav-toggle' => true], ['aria-label' => $this->kit->t($ctx, 'menu')]);
		$this->kit->overlay($ctx, (string) $panel['id'], ['popover' => 'auto', 'data-trl-nav-panel' => true]);
		$p = '.trl-n-' . Html::cssId((string) $panel['id']);
		$t = '.trl-n-' . Html::cssId((string) $toggle['id']);
		$this->kit->nodeCss($ctx, 'nav:' . $node['id'], "@media (min-width:{$min}){{$t}{display:none!important}{$p}[popover]{display:contents!important}}");
	}
}
