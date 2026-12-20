<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\StyleResult;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssError;
use AsiaDevTeam\LandingBuilder\Style\Css\CssParser;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\CustomCss;
use AsiaDevTeam\LandingBuilder\Style\Css\PropertyCatalog;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;

/**
 * Style compiler of the page.
 *
 * Output order (later wins at equal specificity):
 *   @font-face (fonts in uses.resources) → base CSS (assets/css/base.css) → tokens as custom properties
 *   on the landing scope (constructor style.tokens → design sets → computed landing tokens, + font
 *   variables --trl-font-<key>) → node token overrides → @keyframes (names bound to the landing) →
 *   rules of design sets and styles.rules → node styles (base, states, pseudo-elements) →
 *   breakpoint blocks, mobile-first, ascending → custom media blocks → visibility by breakpoint →
 *   prefers-reduced-motion → custom CSS of design sets and styles.custom_css.
 *
 * Selectors: ".trl-l-<landing> .trl-n-<node>" (classes set by the page template and the body renderer);
 * only nodes that are on the page (RenderContext "rendered_nodes" from the body renderer, else the tree
 * walked from the root without hidden nodes). Every value is re-validated (values substituted from
 * variables included) and re-serialized; invalid ones are left out with an error issue at their
 * JSON Pointer. CSS up to style.inline_css_max_bytes goes inline; larger — a content-addressed file
 * uploads/trl/css/<hash>.css with a <link>.
 */
final class StyleCompiler implements StyleCompilerInterface
{
	public const STATES = [
		'hover' => [':hover'],
		'focus' => [':focus'],
		'focus-visible' => [':focus-visible'],
		'focus-within' => [':focus-within'],
		'active' => [':active'],
		'disabled' => [':disabled', '[aria-disabled="true"]'],
		'visited' => [':visited'],
		'checked' => [':checked', '[aria-checked="true"]'],
		'expanded' => ['[aria-expanded="true"]'],
		'current' => ['[aria-current]:not([aria-current="false"])'],
		'selected' => ['[aria-selected="true"]'],
		'pressed' => ['[aria-pressed="true"]'],
		'open' => ['[open]'],
		'invalid' => [':user-invalid'],
		'placeholder-shown' => [':placeholder-shown'],
		'first-child' => [':first-child'],
		'last-child' => [':last-child'],
		'odd' => [':nth-child(odd)'],
		'even' => [':nth-child(even)'],
		'empty' => [':empty'],
		'target' => [':target'],
	];

	public const PSEUDO = ['before', 'after', 'placeholder', 'marker', 'selection', 'first-line', 'first-letter', 'backdrop', 'file-selector-button'];

	/** Bag key the body renderer may set: list of node ids actually rendered. */
	public const RENDERED_NODES = 'rendered_nodes';

	private ?ComputedState $state = null;

	private ?RenderContext $ctx = null;

	private string $scope = '';

	private string $keyframePrefix = '';

	/** @var array<string, string> */
	private array $keyframes = [];

	/** @var array<string, string> name => min width */
	private array $bps = [];

	/** @var array<string, list<string>> bucket => rules */
	private array $buckets = [];

	/** @var list<array> */
	private array $issues = [];

	/** @var array<string, string> */
	private static array $baseCache = [];

	public function __construct(private readonly Container $c)
	{
	}

	public function compile(ComputedState $state, RenderContext $ctx): StyleResult
	{
		$this->state = $state;
		$this->ctx = $ctx;
		$this->issues = [];
		$this->buckets = ['main' => []];
		$cssId = PageTemplate::cssId((string) ($ctx->options->landingId ?? 'draft'));
		$this->scope = '.trl-l-' . $cssId;
		$this->keyframePrefix = 'trl-' . $cssId . '-';
		$doc = $state->doc;
		$styles = is_array($doc['styles'] ?? null) ? $doc['styles'] : [];

		$res = $this->c->get(ResourceSource::class)->used($state, $ctx, ['font', 'design']);
		foreach ($res['issues'] as $i) {
			$this->issue(Issues::warning('trl_style_resource_missing', $i['message'], $i['path']));
		}
		$designs = array_values(array_filter($res['items'], static fn (array $r): bool => $r['type'] === 'design'));
		$fonts = array_values(array_filter($res['items'], static fn (array $r): bool => $r['type'] === 'font'));
		foreach ($designs as $r) {
			$ctx->addDependency('resource', $r['id'], $r['revision'], '/uses/resources/' . JsonPointer::escape($r['id']));
		}

		$this->bps = $this->breakpoints($styles, $designs);

		// keyframe names: design sets, styles.keyframes, then those defined in custom CSS
		foreach ($designs as $d) {
			foreach (array_keys((array) ($d['payload']['keyframes'] ?? [])) as $name) {
				$this->registerKeyframe((string) $name);
			}
		}
		foreach (array_keys((array) ($styles['keyframes'] ?? [])) as $name) {
			$this->registerKeyframe((string) $name);
		}
		$custom = '';
		$customSources = [];
		foreach ($designs as $d) {
			if (is_string($d['payload']['custom_css'] ?? null) && $d['payload']['custom_css'] !== '') {
				$customSources[] = [$d['payload']['custom_css'], '/uses/resources/' . JsonPointer::escape($d['id']), 'design set ' . ($d['key'] ?? $d['id']) . ': '];
			}
		}
		if (is_string($styles['custom_css'] ?? null) && $styles['custom_css'] !== '') {
			$customSources[] = [$styles['custom_css'], '/styles/custom_css', ''];
		}
		foreach ($customSources as [$src, $path, $label]) {
			$r = $this->customCss()->compile($src, ['scope' => $this->scope, 'keyframes' => $this->keyframes, 'keyframe_prefix' => $this->keyframePrefix, 'max_bytes' => (int) $this->setting('style.custom_css_max_bytes')]);
			foreach ($r['errors'] as $e) {
				$this->issue(Issues::make(Issues::ERROR, 'trl_style_custom_css', $label . $e['message'], $path, null, true, ['position' => ['offset' => $e['offset'], 'line' => $e['line'], 'column' => $e['column']]]));
			}
			$this->keyframes = $r['keyframes'];
			$custom .= $r['css'];
		}

		// fonts
		$fontCss = '';
		$fontVars = [];
		$fontInfo = [];
		$faces = $this->c->get(FontFaces::class);
		$fontOpts = is_array($styles['fonts'] ?? null) ? $styles['fonts'] : [];
		foreach ($fonts as $f) {
			$key = (string) ($f['key'] ?? '');
			if ($key === '' || !preg_match('/^[a-z][a-z0-9-]{0,62}$/D', $key)) {
				$key = \AsiaDevTeam\LandingBuilder\Style\Fonts\FontStore::keyFor((string) ($f['payload']['family'] ?? 'font'));
			}
			$project = (string) ($f['project_id'] ?? $ctx->options->projectId ?? '');
			$opt = is_array($fontOpts[$f['id']] ?? null) ? $fontOpts[$f['id']] : [];
			$out = $faces->compile($key, $project, $f['payload'], $opt, ['display' => $this->setting('style.font_display'), 'fallback' => $this->setting('style.fallback_fonts')]);
			foreach ($out['issues'] as $i) {
				$this->issue(Issues::error($i['code'], $i['message'], '/uses/resources/' . JsonPointer::escape($f['id']), $f['id']));
			}
			$fontCss .= $out['css'];
			$fontVars[$out['var']] = $out['value'];
			$fontInfo[] = $out + ['id' => $f['id']];
			$ctx->addDependency('font', $f['id'], $f['revision'], '/uses/resources/' . JsonPointer::escape($f['id']));
		}

		$baseTokens = $this->mergedTokens($doc, $designs);
		$tokensCss = $this->tokens($baseTokens, $fontVars);
		$keyframesCss = $this->keyframesCss($styles, $designs);

		// rules: design sets, then the landing's own
		foreach ($designs as $d) {
			foreach ((array) ($d['payload']['rules'] ?? []) as $k => $rule) {
				$this->ruleItem($rule, '/uses/resources/' . JsonPointer::escape($d['id']) . '/rules/' . $k);
			}
		}
		foreach ((array) ($styles['rules'] ?? []) as $k => $rule) {
			$this->ruleItem($rule, '/styles/rules/' . $k);
		}

		// nodes
		$visibility = [];
		$nodeTokens = '';
		foreach ($this->pageNodes($state, $ctx, $baseTokens) as [$id, $node, $parentTokens]) {
			$sel = $this->scope . ' .trl-n-' . PageTemplate::cssId($id);
			$path = '/tree/nodes/' . JsonPointer::escape($id);
			$nodeTokens .= $this->nodeTokens($node, $parentTokens, $sel, $path);
			if (is_array($node['style'] ?? null)) {
				$this->styleBlock($node['style'], [$sel], $path . '/style', true);
			}
			if (is_array($node['visibility']['bp'] ?? null)) {
				foreach ($this->visibility($node['visibility']['bp'], $path . '/visibility/bp') as $query) {
					$visibility[$query][] = $sel;
				}
			}
		}

		$css = $fontCss . $this->baseCss() . $tokensCss . $nodeTokens . $keyframesCss . implode('', $this->buckets['main']);
		foreach (array_keys($this->bps) as $bp) {
			if (!empty($this->buckets['bp:' . $bp])) {
				$css .= '@media (min-width:' . $this->bps[$bp] . '){' . implode('', $this->buckets['bp:' . $bp]) . '}';
			}
		}
		foreach ($this->buckets as $bucket => $rules) {
			if (str_starts_with($bucket, 'media:') && $rules !== []) {
				$css .= '@media ' . substr($bucket, 6) . '{' . implode('', $rules) . '}';
			}
		}
		foreach ($visibility as $query => $sels) {
			$rule = implode(',', $sels) . '{display:none!important}';
			$css .= $query === '' ? $rule : '@media ' . $query . '{' . $rule . '}';
		}
		if ($this->setting('style.reduced_motion', $styles['reduced_motion'] ?? null) === 'reduce') {
			$s = $this->scope;
			$css .= "@media (prefers-reduced-motion:reduce){{$s},{$s} *,{$s} *::before,{$s} *::after{animation-duration:.01ms!important;animation-iteration-count:1!important;animation-delay:0s!important;transition-duration:.01ms!important;transition-delay:0s!important;scroll-behavior:auto!important}}";
		}
		$css .= $custom;

		// preloads only for fonts the page refers to
		$headTags = [];
		$preloadCount = 0;
		foreach ($fontInfo as $fi) {
			$quoted = CssParser::string($fi['family']);
			$used = str_contains($css, 'var(' . $fi['var'])
				|| substr_count($css, $quoted) > substr_count($fi['css'], $quoted) + substr_count($fi['value'], $quoted);
			if (!$used) {
				$this->issue(Issues::warning('trl_font_unused', "Font \"{$fi['family']}\" is in uses.resources but no style refers to var({$fi['var']}): it is not preloaded.", '/uses/resources/' . JsonPointer::escape($fi['id']), $fi['id']));
				continue;
			}
			foreach ($fi['preloads'] as $tag) {
				$headTags[] = $tag;
				$preloadCount++;
			}
		}
		if ($preloadCount > 3) {
			$this->issue(Issues::warning('trl_font_preload_many', "{$preloadCount} font files are preloaded: preload only the fonts of the first screen (1–2 files), others compete with the main image."));
		}

		$max = (int) $this->setting('style.inline_css_max_bytes');
		if ($css !== '' && strlen($css) > $max) {
			try {
				$store = $this->c->get(AssetStore::class);
				$name = substr(hash('sha256', $css), 0, 20) . '.css';
				$store->put('trl/css', $name, $css);
				$headTags[] = new HeadTag('link', ['rel' => 'stylesheet', 'href' => $store->relativeUrl('trl/css', $name)], null, 'link:trl-css', 46);
				$this->issue(Issues::info('trl_style_external_css', 'Page CSS is ' . strlen($css) . " bytes (more than style.inline_css_max_bytes = {$max}): served as a file."));
				$css = '';
			} catch (TrlException $e) {
				$this->issue(Issues::warning('trl_style_asset_write', 'Could not write the CSS file, CSS is inlined: ' . $e->getMessage()));
			}
		}
		$result = new StyleResult($css, $headTags, $this->issues);
		$this->state = null;
		$this->ctx = null;
		return $result;
	}

	// ------------------------------------------------------------------ settings

	/**
	 * A style setting: the landing's own value (if given), else the computed settings (project/landing
	 * level, either "style.x" or {style: {x}}), else the constructor default — from the version
	 * snapshot when rendering a published version (PATCH /defaults never changes published pages).
	 */
	private function setting(string $key, mixed $own = null): mixed
	{
		if ($own !== null) {
			return $own;
		}
		$settings = $this->state?->doc['settings'] ?? [];
		if (is_array($settings)) {
			if (array_key_exists($key, $settings) && $settings[$key] !== null && !self::isOff($settings[$key])) {
				return $settings[$key];
			}
			$sub = substr($key, strlen('style.'));
			if (str_starts_with($key, 'style.') && isset($settings['style'][$sub]) && !self::isOff($settings['style'][$sub])) {
				return $settings['style'][$sub];
			}
		}
		$snap = $this->ctx?->options->snapshot['resolved_context']['defaults'] ?? null;
		if (is_array($snap) && array_key_exists($key, $snap)) {
			return $snap[$key];
		}
		return $this->c->get(Defaults::class)->get($key);
	}

	private static function isOff(mixed $v): bool
	{
		return is_array($v) && ($v['$off'] ?? false) === true;
	}

	/** @return array<string, string> */
	private function breakpoints(array $styles, array $designs): array
	{
		$layers = [$this->setting('style.breakpoints')];
		foreach ($designs as $d) {
			$layers[] = $d['payload']['breakpoints'] ?? null;
		}
		$layers[] = $styles['breakpoints'] ?? null;
		return Breakpoints::merge($layers);
	}

	// ------------------------------------------------------------------ helpers

	private function values(): CssValueValidator
	{
		return $this->c->get(CssValueValidator::class);
	}

	private function customCss(): CustomCss
	{
		return $this->c->get(CustomCss::class);
	}

	private function issue(array $issue): void
	{
		$this->issues[] = $issue;
	}

	private function registerKeyframe(string $name): void
	{
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', $name)) {
			$this->keyframes[$name] = $this->keyframePrefix . $name;
		}
	}

	/** Attachment id (+ size name) → URL, through the media module or WordPress. */
	public function mediaUrl(int $id, ?string $size): ?string
	{
		if ($this->c->has(MediaServiceInterface::class)) {
			$a = $this->c->get(MediaServiceInterface::class)->attachment($id);
			if ($a === null) {
				return null;
			}
			if ($size !== null && isset($a['sizes'][$size]['url']) && is_string($a['sizes'][$size]['url'])) {
				return $a['sizes'][$size]['url'];
			}
			return isset($a['url']) && is_string($a['url']) ? $a['url'] : null;
		}
		if ($size !== null && function_exists('wp_get_attachment_image_src')) {
			$src = wp_get_attachment_image_src($id, $size);
			if (is_array($src) && is_string($src[0] ?? null)) {
				return $src[0];
			}
		}
		if (function_exists('wp_get_attachment_url')) {
			$u = wp_get_attachment_url($id);
			return is_string($u) && $u !== '' ? $u : null;
		}
		return null;
	}

	/** "prop:value;…" of a declaration map; invalid declarations → error issues. */
	private function declarations(mixed $map, string $path): string
	{
		if (!is_array($map) || $map === []) {
			return '';
		}
		$out = [];
		foreach ($map as $prop => $value) {
			$prop = (string) $prop;
			$p = $path . '/' . JsonPointer::escape($prop);
			$r = $this->values()->compile($prop, $value, ['media' => $this->mediaUrl(...), 'keyframes' => $this->keyframes]);
			if (!$r['ok']) {
				$this->issue(Issues::make(Issues::ERROR, 'trl_style_invalid_value', "\"{$prop}\": " . $r['message'], $p, null, true, ['reason' => $r['reason'], 'allowed' => $r['allowed'] ?? null]));
				continue;
			}
			if ($r['css'] === null) {
				$this->issue(Issues::error('trl_style_invalid_value', "\"{$prop}\": the value still contains an unresolved variable.", $p));
				continue;
			}
			foreach ($r['media'] as $mid) {
				$this->ctx?->addDependency('media', (string) $mid, null, $p);
			}
			$name = PropertyCatalog::isCustomProperty($prop) ? $prop : strtolower($prop);
			$out[] = $name . ':' . $r['css'] . ($r['important'] ? '!important' : '');
		}
		return implode(';', $out);
	}

	/** @param list<string> $selectors */
	private function rule(string $bucket, array $selectors, mixed $decls, string $path): void
	{
		$d = $this->declarations($decls, $path);
		if ($d !== '') {
			$this->buckets[$bucket][] = implode(',', $selectors) . '{' . $d . '}';
		}
	}

	/**
	 * base / states / pseudo (+ bp and media when $nested is allowed) of a node style or a rule.
	 *
	 * @param list<string> $selectors
	 */
	private function styleBlock(array $style, array $selectors, string $path, bool $nested, string $bucket = 'main'): void
	{
		$this->rule($bucket, $selectors, $style['base'] ?? null, $path . '/base');
		foreach ((array) ($style['states'] ?? []) as $state => $decls) {
			$suffixes = self::STATES[$state] ?? null;
			if ($suffixes === null) {
				$this->issue(Issues::error('trl_style_unknown_state', "Unknown state \"{$state}\".", $path . '/states/' . JsonPointer::escape((string) $state)) + ['allowed' => array_keys(self::STATES)]);
				continue;
			}
			$sels = [];
			foreach ($selectors as $s) {
				foreach ($suffixes as $suffix) {
					$sels[] = $s . $suffix;
				}
			}
			$this->rule($bucket, $sels, $decls, $path . '/states/' . JsonPointer::escape((string) $state));
		}
		foreach ((array) ($style['pseudo'] ?? []) as $pseudo => $decls) {
			if (!in_array($pseudo, self::PSEUDO, true)) {
				$this->issue(Issues::error('trl_style_unknown_pseudo', "Unknown pseudo-element \"{$pseudo}\".", $path . '/pseudo/' . JsonPointer::escape((string) $pseudo)) + ['allowed' => self::PSEUDO]);
				continue;
			}
			$this->rule($bucket, array_map(static fn (string $s): string => $s . '::' . $pseudo, $selectors), $decls, $path . '/pseudo/' . $pseudo);
		}
		if (!$nested) {
			return;
		}
		foreach ((array) ($style['bp'] ?? []) as $bp => $sub) {
			$bp = (string) $bp;
			if (!isset($this->bps[$bp])) {
				$this->issue(Issues::error('trl_style_unknown_breakpoint', "Unknown breakpoint \"{$bp}\".", $path . '/bp/' . JsonPointer::escape($bp)) + ['allowed' => array_keys($this->bps)]);
				continue;
			}
			if (is_array($sub)) {
				$this->styleBlock($sub, $selectors, $path . '/bp/' . JsonPointer::escape($bp), false, 'bp:' . $bp);
			}
		}
		foreach ((array) ($style['media'] ?? []) as $k => $m) {
			if (!is_array($m) || !is_string($m['query'] ?? null)) {
				$this->issue(Issues::error('trl_style_bad_media', 'A media entry needs "query".', $path . '/media/' . $k));
				continue;
			}
			try {
				$q = $this->c->get(Conditions::class)->mediaString($m['query']);
			} catch (CssError $e) {
				$this->issue(Issues::make(Issues::ERROR, 'trl_style_bad_media', $e->getMessage(), $path . '/media/' . $k . '/query', null, true, ['reason' => $e->reason]));
				continue;
			}
			$this->buckets['media:' . $q] ??= [];
			$this->styleBlock($m, $selectors, $path . '/media/' . $k, false, 'media:' . $q);
		}
	}

	private function ruleItem(mixed $rule, string $path): void
	{
		if (!is_array($rule) || !is_string($rule['selector'] ?? null)) {
			$this->issue(Issues::error('trl_style_bad_rule', 'A rule needs "selector".', $path));
			return;
		}
		try {
			$selectors = $this->c->get(Selectors::class)->scopeString($rule['selector'], $this->scope);
		} catch (CssError $e) {
			$this->issue(Issues::make(Issues::ERROR, 'trl_style_bad_selector', $e->getMessage(), $path . '/selector', null, true, ['reason' => $e->reason]));
			return;
		}
		$this->styleBlock($rule, $selectors, $path, true);
	}

	// ------------------------------------------------------------------ tokens

	/** Landing-level tokens: constructor style.tokens → design sets → computed landing tokens (flat names). */
	private function mergedTokens(array $doc, array $designs): array
	{
		$merged = self::flatten($this->setting('style.tokens'));
		foreach ($designs as $d) {
			$merged = array_replace($merged, self::flatten($d['payload']['tokens'] ?? []));
		}
		return array_replace($merged, self::flatten($doc['tokens'] ?? []));
	}

	/**
	 * @param array<string, mixed> $merged
	 * @param array<string, string> $fontVars
	 */
	private function tokens(array $merged, array $fontVars): string
	{
		$decls = [];
		foreach ($fontVars as $var => $value) {
			$decls[] = $var . ':' . $value;
		}
		foreach ($merged as $name => $value) {
			$css = $this->tokenValue($name, $value, '/tokens/' . JsonPointer::escape($name));
			if ($css !== null) {
				$decls[] = '--' . $name . ':' . $css;
			}
		}
		return $decls === [] ? '' : $this->scope . '{' . implode(';', $decls) . '}';
	}

	private function tokenValue(string $name, mixed $value, string $path): ?string
	{
		if (!PropertyCatalog::isCustomProperty('--' . $name)) {
			$this->issue(Issues::error('trl_style_bad_token', "Token name \"{$name}\": letters, digits, \"-\", \"_\" (up to 100).", $path));
			return null;
		}
		if (self::isOff($value)) {
			return 'initial';
		}
		$r = $this->values()->compile('--' . $name, $value);
		if (!$r['ok'] || $r['css'] === null) {
			$this->issue(Issues::make(Issues::ERROR, 'trl_style_invalid_value', "Token \"{$name}\": " . ($r['message'] ?? 'unresolved variable.'), $path, null, true, ['reason' => $r['reason'] ?? 'unresolved_variable']));
			return null;
		}
		return $r['css'];
	}

	/** Nested token groups → flat names: {color: {primary: x}} → color-primary. */
	public static function flatten(mixed $tokens, string $prefix = ''): array
	{
		if (!is_array($tokens)) {
			return [];
		}
		$out = [];
		foreach ($tokens as $k => $v) {
			$name = $prefix === '' ? (string) $k : $prefix . '-' . $k;
			if (is_array($v) && !array_key_exists('$var', $v) && !self::isOff($v) && !array_is_list($v)) {
				$out += self::flatten($v, $name);
				continue;
			}
			$out[$name] = $v;
		}
		return $out;
	}

	/** Custom properties of a node that differ from what it inherits. */
	private function nodeTokens(array $node, array $parentTokens, string $selector, string $path): string
	{
		$own = self::flatten($node['tokens'] ?? []);
		$decls = [];
		foreach ($own as $name => $value) {
			if (array_key_exists($name, $parentTokens) && $parentTokens[$name] === $value) {
				continue;
			}
			$css = $this->tokenValue($name, $value, $path . '/tokens/' . JsonPointer::escape($name));
			if ($css !== null) {
				$decls[] = '--' . $name . ':' . $css;
			}
		}
		return $decls === [] ? '' : $selector . '{' . implode(';', $decls) . '}';
	}

	// ------------------------------------------------------------------ keyframes

	private function keyframesCss(array $styles, array $designs): string
	{
		$sets = [];
		foreach ($designs as $d) {
			foreach ((array) ($d['payload']['keyframes'] ?? []) as $name => $frames) {
				$sets[(string) $name] = [$frames, '/uses/resources/' . JsonPointer::escape($d['id']) . '/keyframes/' . JsonPointer::escape((string) $name)];
			}
		}
		foreach ((array) ($styles['keyframes'] ?? []) as $name => $frames) {
			$sets[(string) $name] = [$frames, '/styles/keyframes/' . JsonPointer::escape((string) $name)];
		}
		$css = '';
		foreach ($sets as $name => [$frames, $path]) {
			if (!isset($this->keyframes[$name])) {
				$this->issue(Issues::error('trl_style_bad_keyframes', "Keyframes name \"{$name}\": letters, digits, \"-\", \"_\" (up to 64), starting with a letter.", $path));
				continue;
			}
			if (!is_array($frames) || $frames === []) {
				continue;
			}
			$body = '';
			foreach ($frames as $stop => $decls) {
				try {
					$sel = $this->keyframeStop((string) $stop);
				} catch (CssError $e) {
					$this->issue(Issues::error('trl_style_bad_keyframes', $e->getMessage(), $path . '/' . JsonPointer::escape((string) $stop)));
					continue;
				}
				$d = $this->declarations($decls, $path . '/' . JsonPointer::escape((string) $stop));
				if ($d !== '') {
					$body .= $sel . '{' . str_replace('!important', '', $d) . '}';
				}
			}
			$css .= '@keyframes ' . $this->keyframes[$name] . '{' . $body . '}';
		}
		return $css;
	}

	/** "from", "to", "50%", "0%, 100%" → canonical. @throws CssError */
	private function keyframeStop(string $stop): string
	{
		return CustomCss::keyframeSelectors($stop);
	}

	// ------------------------------------------------------------------ nodes and visibility

	/**
	 * Nodes on the page in tree order with the tokens they inherit.
	 *
	 * @return list<array{0:string, 1:array, 2:array}>
	 */
	private function pageNodes(ComputedState $state, RenderContext $ctx, array $baseTokens): array
	{
		$rendered = $ctx->get(self::RENDERED_NODES);
		$allowed = is_array($rendered) ? array_flip(array_map('strval', $rendered)) : null;
		$root = $state->rootId();
		if ($root === null || $state->node($root) === null) {
			return [];
		}
		$out = [];
		$seen = [];
		$stack = [[$root, $baseTokens]];
		while ($stack !== []) {
			[$id, $inherited] = array_pop($stack);
			if (isset($seen[$id]) || count($seen) > 20000) {
				continue;
			}
			$seen[$id] = true;
			$node = $state->node($id);
			if (!is_array($node) || (($node['visibility']['hidden'] ?? false) === true && $allowed === null)) {
				continue;
			}
			if ($allowed !== null && !isset($allowed[$id])) {
				continue;
			}
			$out[] = [$id, $node, $inherited];
			$tokens = array_replace($inherited, self::flatten($node['tokens'] ?? []));
			$children = array_reverse(array_values(array_filter((array) ($node['children'] ?? []), 'is_string')));
			foreach ($children as $child) {
				$stack[] = [$child, $tokens];
			}
		}
		return $out;
	}

	/**
	 * visibility.bp {base?: bool, <bp>: bool} (mobile-first: a value holds up to the next given one)
	 * → media queries of the hidden ranges ('' — hidden everywhere).
	 *
	 * @return list<string>
	 */
	private function visibility(array $map, string $path): array
	{
		$names = array_keys($this->bps);
		foreach (array_keys($map) as $k) {
			if ($k !== 'base' && !isset($this->bps[$k])) {
				$this->issue(Issues::error('trl_style_unknown_breakpoint', "Unknown breakpoint \"{$k}\" in visibility.", $path . '/' . JsonPointer::escape((string) $k)) + ['allowed' => ['base', ...$names]]);
			}
		}
		$ranges = ['base', ...$names];
		$visible = true;
		$hidden = [];
		foreach ($ranges as $i => $r) {
			if (array_key_exists($r, $map) && is_bool($map[$r])) {
				$visible = $map[$r];
			}
			$hidden[$i] = !$visible;
		}
		$queries = [];
		$n = count($ranges);
		for ($i = 0; $i < $n; $i++) {
			if (!$hidden[$i]) {
				continue;
			}
			$j = $i;
			while ($j + 1 < $n && $hidden[$j + 1]) {
				$j++;
			}
			$parts = [];
			if ($i > 0) {
				$parts[] = '(min-width:' . $this->bps[$ranges[$i]] . ')';
			}
			if ($j + 1 < $n) {
				$parts[] = '(max-width:' . Breakpoints::below($this->bps[$ranges[$j + 1]]) . ')';
			}
			$queries[] = implode(' and ', $parts);
			$i = $j;
		}
		return $queries;
	}

	// ------------------------------------------------------------------ base CSS

	private function baseCss(): string
	{
		$file = (defined('TRL_DIR') ? TRL_DIR : '') . 'assets/css/base.css';
		if (!is_file($file)) {
			return '';
		}
		$key = $file . '@' . (string) filemtime($file);
		if (!isset(self::$baseCache[$key])) {
			$r = $this->customCss()->compile((string) file_get_contents($file), ['scope' => null, 'max_bytes' => 100000]);
			foreach ($r['errors'] as $e) {
				error_log('[ai-agent-wp-landing-builder] base.css: ' . $e['message']);
			}
			self::$baseCache[$key] = $r['css'];
		}
		return self::$baseCache[$key];
	}
}
