<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Icons;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Language switcher: links to the published language versions of the
 * landing's language group, taken at render time from the routing module (filter
 * Hooks::LANG_ALTERNATES with indexable_only = false — the group's current published set, not frozen in
 * the snapshot); without a group — the manual list content.items. No automatic redirect by browser language or location.
 */
final class LangSwitcherComposite extends AbstractComposite
{
	private const NAMES = [
		'ru' => 'Русский', 'en' => 'English', 'th' => 'ไทย', 'zh' => '中文', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español',
		'it' => 'Italiano', 'uk' => 'Українська', 'kk' => 'Қазақша', 'be' => 'Беларуская', 'uz' => 'Oʻzbekcha', 'ko' => '한국어',
		'ja' => '日本語', 'ar' => 'العربية', 'he' => 'עברית', 'hi' => 'हिन्दी', 'pt' => 'Português', 'tr' => 'Türkçe', 'pl' => 'Polski',
		'nl' => 'Nederlands', 'sv' => 'Svenska', 'fi' => 'Suomi', 'cs' => 'Čeština', 'id' => 'Bahasa Indonesia', 'vi' => 'Tiếng Việt',
		'ms' => 'Bahasa Melayu', 'fa' => 'فارسی', 'hy' => 'Հայերեն', 'ka' => 'ქართული', 'az' => 'Azərbaycan',
	];

	public function id(): string
	{
		return 'lang_switcher';
	}

	protected function title(): string
	{
		return 'Language switcher';
	}

	protected function description(): string
	{
		return 'Links to the published language versions of the landing (its language group, current at render time). props.display list|dropdown (details/summary, no JavaScript), show_current; content.labels — names per language; content.items — manual list [{lang, href, label}] used when the landing has no language group.';
	}

	public function tags(): array
	{
		return ['nav', 'div'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function roles(): array
	{
		return [];
	}

	public function contentSchema(): array
	{
		return self::obj([
			'label' => self::text('Accessible name (default "Язык"/"Language").', 200),
			'labels' => ['type' => 'object', 'propertyNames' => ['pattern' => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$'], 'additionalProperties' => ['type' => 'string', 'maxLength' => 100]],
			'items' => ['type' => 'array', 'maxItems' => 50, 'items' => self::obj([
				'lang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$'],
				'href' => self::url(),
				'label' => ['type' => 'string', 'maxLength' => 100],
			], ['lang', 'href'])],
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'display' => ['enum' => ['list', 'dropdown']],
			'show_current' => ['type' => 'boolean', 'description' => 'Include the current language (marked aria-current), default true.'],
		]);
	}

	public function paramsSchema(): array
	{
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'label' => self::str(200), 'display' => ['enum' => ['list', 'dropdown']], 'labels' => ['type' => 'object'],
			'items' => ['type' => 'array'], 'show_current' => ['type' => 'boolean'],
		]];
	}

	public function blueprint(array $params, array $env): array
	{
		$content = array_filter(['label' => $params['label'] ?? null, 'labels' => $params['labels'] ?? null, 'items' => $params['items'] ?? null], static fn ($v): bool => $v !== null);
		$props = array_filter(['display' => $params['display'] ?? null, 'show_current' => $params['show_current'] ?? null], static fn ($v): bool => $v !== null);
		return ['root' => array_filter(['content' => $content, 'props' => $props]), 'children' => []];
	}

	public function example(): array
	{
		return ['type' => 'lang_switcher', 'params' => ['display' => 'list', 'items' => [['lang' => 'ru', 'href' => '/offer/'], ['lang' => 'en', 'href' => '/en/offer/']]]];
	}

	/** @return list<array{lang:string, url:string, label:string, current:bool}> */
	public function items(array $node, RenderContext $ctx): array
	{
		$doc = $ctx->state->doc;
		$c = self::content($node);
		$currentLang = strtolower((string) ($doc['meta']['lang'] ?? ''));
		$raw = null;
		if (function_exists('apply_filters') && $ctx->options->landingId !== null) {
			$raw = apply_filters(Hooks::LANG_ALTERNATES, [], $ctx->options->landingId, ['indexable_only' => false]);
		}
		if (!is_array($raw) || $raw === []) {
			$raw = is_array($c['items'] ?? null) ? $c['items'] : [];
		}
		$labels = is_array($c['labels'] ?? null) ? $c['labels'] : [];
		$out = [];
		foreach ($raw as $it) {
			if (!is_array($it) || !is_string($it['lang'] ?? null) || ($it['hreflang'] ?? null) === 'x-default') {
				continue;
			}
			$url = $this->kit->urls->clean($it['url'] ?? $it['href'] ?? null);
			if ($url === null) {
				continue;
			}
			$lang = (string) $it['lang'];
			$tag = is_string($it['hreflang'] ?? null) && $it['hreflang'] !== '' ? $it['hreflang'] : $lang . (is_string($it['region'] ?? null) && $it['region'] !== '' ? '-' . $it['region'] : '');
			$primary = strtolower(explode('-', $lang)[0]);
			$label = $labels[$tag] ?? $labels[$lang] ?? (is_string($it['label'] ?? null) && $it['label'] !== '' ? $it['label'] : (self::NAMES[$primary] ?? strtoupper($lang)));
			$out[] = ['lang' => $tag, 'url' => $url, 'label' => (string) $label, 'current' => ($it['current'] ?? null) === true || ($currentLang !== '' && strtolower($lang) === $currentLang && !isset($it['current']))];
		}
		return $out;
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		if (count($this->items($node, $ctx)) < 2) {
			return [Issues::warning('trl_components_lang_switcher_empty', 'Language switcher has fewer than two languages to show (no published language group members and no content.items).', $path, self::nodeId($node))];
		}
		return [];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$items = $this->items($node, $ctx);
		$p = self::props($node);
		$showCurrent = ($p['show_current'] ?? true) !== false;
		$li = '';
		$current = null;
		foreach ($items as $it) {
			if ($it['current']) {
				$current = $it;
				if (!$showCurrent) {
					continue;
				}
			}
			$a = ['href' => $it['url'], 'hreflang' => $it['lang'], 'lang' => $it['lang'], 'aria-current' => $it['current'] ? 'page' : null];
			$li .= '<li>' . Html::el('a', $a, Html::text($it['label'])) . '</li>';
		}
		if ($li === '') {
			return '';
		}
		$label = self::content($node)['label'] ?? null;
		$attrs = ['aria-label' => is_string($label) && $label !== '' ? $label : $this->kit->t($ctx, 'language')];
		$list = '<ul class="trl-lang__list">' . $li . '</ul>';
		if (($p['display'] ?? 'list') === 'dropdown') {
			$this->kit->useFeature($ctx, 'details', 'icon');
			$summary = Html::text($current['label'] ?? $this->kit->t($ctx, 'language')) . ' ' . Icons::svg('chevron-down');
			$list = '<details class="trl-lang__dropdown"><summary>' . $summary . '</summary>' . $list . '</details>';
		}
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), $list, $attrs);
	}
}
