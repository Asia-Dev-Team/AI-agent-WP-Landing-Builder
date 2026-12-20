<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Tabs (WAI-ARIA tabs pattern): tablist of tab buttons and as many panels. The server renders the
 * final ARIA state (first tab selected, other panels hidden="until-found" — found by in-page search
 * and anchors, content stays in the HTML); the tabs behavior adds arrow keys, Home/End, roving
 * tabindex, hash deep links and trl:open/trl:close events.
 */
final class TabsComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'tabs';
	}

	protected function title(): string
	{
		return 'Tabs';
	}

	protected function description(): string
	{
		return 'Tabs: a tablist (role tablist) of buttons (role tab) and panels (role panel), the i-th tab controls the i-th panel. props.initial — index of the open tab, activation auto|manual, orientation horizontal|vertical.';
	}

	public function tags(): array
	{
		return ['div', 'section'];
	}

	public function roles(): array
	{
		return [
			'tablist' => ['within' => 'root', 'min' => 1, 'max' => 1],
			'tab' => ['within' => 'tablist', 'min' => 1, 'types' => ['button']],
			'panel' => ['within' => 'root', 'min' => 1],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'initial' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of the initially selected tab (default 0).'],
			'activation' => ['enum' => ['auto', 'manual'], 'description' => 'auto — arrow keys select; manual — arrows move focus, Enter/Space selects.'],
			'orientation' => ['enum' => ['horizontal', 'vertical']],
		]);
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['tabs'],
			'additionalProperties' => false,
			'properties' => [
				'label' => self::str(500, 'Accessible name of the tab list.'),
				'tabs' => self::list(['type' => 'object', 'required' => ['title'], 'additionalProperties' => false, 'properties' => [
					'title' => self::str(500), 'content' => self::str(20000), 'content_html' => self::str(100000),
				]], 1, 50),
				'initial' => ['type' => 'integer', 'minimum' => 0],
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$tabs = [];
		$panels = [];
		foreach ((array) ($params['tabs'] ?? []) as $t) {
			$tabs[] = self::n('button', 'tab', ['content' => ['text' => (string) ($t['title'] ?? '')]]);
			$panels[] = self::n('group', 'panel', ['tag' => 'div'], [self::body($t, 'content', 'content_html', 'panel_text')]);
		}
		$root = ['props' => ['initial' => is_int($params['initial'] ?? null) ? $params['initial'] : 0]];
		if (is_string($params['label'] ?? null) && $params['label'] !== '') {
			$root['content'] = ['label' => $params['label']];
		}
		return ['root' => $root, 'children' => [self::n('group', 'tablist', ['tag' => 'div'], $tabs), ...$panels]];
	}

	public function behaviorRoles(): array
	{
		return ['tab'];
	}

	public function behavior(): ?string
	{
		return 'tabs';
	}

	protected function features(): array
	{
		return ['tabs'];
	}

	public function a11y(): array
	{
		return ['role=tablist/tab/tabpanel, aria-selected, aria-controls, aria-labelledby; arrow keys, Home, End; inactive panels hidden="until-found".'];
	}

	public function example(): array
	{
		return ['type' => 'tabs', 'params' => ['label' => 'Prices', 'tabs' => [['title' => 'City bike', 'content' => 'From 12 USD a day'], ['title' => 'E-bike', 'content' => 'From 25 USD a day']]]];
	}

	protected function extraStructure(array $nodes, string $rootId, array $byRole): array
	{
		$tabs = count($byRole['tab'] ?? []);
		$panels = count($byRole['panel'] ?? []);
		if ($tabs !== $panels) {
			return [Errors::item('trl_components_structure', "Tabs {$rootId}: {$tabs} tab(s) but {$panels} panel(s); each tab controls the panel with the same index.", '/tree/nodes/' . Kit::esc($rootId) . '/children', $rootId, 'tabs_panels_mismatch')];
		}
		return [];
	}

	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		$p = self::props($node);
		return ['data-trl-activation' => ($p['activation'] ?? 'auto') === 'manual' ? 'manual' : 'auto'];
	}

	protected function wire(array $node, RenderContext $ctx): void
	{
		$m = $this->members($node, $ctx);
		$p = self::props($node);
		$tabs = $m['tab'] ?? [];
		$panels = $m['panel'] ?? [];
		$initial = is_int($p['initial'] ?? null) && $p['initial'] < count($tabs) ? $p['initial'] : 0;
		$label = self::content($node)['label'] ?? null;
		foreach ($m['tablist'] ?? [] as $list) {
			$this->kit->overlay($ctx, (string) $list['id'], ['role' => 'tablist', 'aria-orientation' => ($p['orientation'] ?? '') === 'vertical' ? 'vertical' : null], ['aria-label' => is_string($label) && $label !== '' ? $label : $this->kit->t($ctx, 'tabs')]);
		}
		foreach ($tabs as $i => $tab) {
			$panel = $panels[$i] ?? null;
			$tabId = (string) $this->kit->elementId($tab, $ctx, true);
			$panelId = $panel !== null ? (string) $this->kit->elementId($panel, $ctx, true) : null;
			$this->kit->overlay($ctx, (string) $tab['id'], [
				'role' => 'tab',
				'aria-selected' => $i === $initial ? 'true' : 'false',
				'aria-controls' => $panelId,
				'tabindex' => $i === $initial ? '0' : '-1',
			]);
			if ($panel !== null) {
				$this->kit->overlay($ctx, (string) $panel['id'], [
					'role' => 'tabpanel',
					'aria-labelledby' => $tabId,
					'tabindex' => '0',
					'hidden' => $i === $initial ? null : 'until-found',
				]);
			}
		}
	}
}
