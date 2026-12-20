<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Style\Breakpoints;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\PropertyCatalog;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;
use AsiaDevTeam\LandingBuilder\Style\StyleCompiler;

/**
 * GET /registry/styles — reference of visual properties for the agent: every allowed
 * property with group, description, value kind, keywords, units, initial value; states,
 * pseudo-elements, breakpoints, media features, functions, url() policy, custom CSS rules, defaults.
 */
final class StyleRegistryController extends Controller
{
	public function register(): void
	{
		$this->route('/registry/styles', 'GET', [$this, 'index'], [
			'response' => 'style-registry', 'summary' => 'Visual properties reference: allowed CSS properties (description, allowed values, units, initial values), states, pseudo-elements, breakpoints, media features, functions, custom CSS rules.',
			'tags' => ['describe'],
			'query' => ['group' => 'only properties of a group', 'property' => 'one property'],
		]);
	}

	public function index(\WP_REST_Request $r): array
	{
		$group = $this->queryString($r, 'group');
		$only = $this->queryString($r, 'property');
		$props = [];
		foreach (array_keys(PropertyCatalog::all()) as $name) {
			if ($only !== null && $name !== strtolower($only)) {
				continue;
			}
			$d = PropertyCatalog::describe($name);
			if ($d === null || ($group !== null && $d['group'] !== $group)) {
				continue;
			}
			$props[$name] = $d;
		}
		$defaults = $this->c->get(Defaults::class);
		$styleDefaults = [];
		foreach ($defaults->values() as $k => $v) {
			if (str_starts_with($k, 'style.')) {
				$styleDefaults[$k] = $v;
			}
		}
		$urls = $this->c->has(UrlPolicy::class) ? $this->c->get(UrlPolicy::class) : new UrlPolicy();
		return [
			'properties' => $props,
			'groups' => PropertyCatalog::GROUPS,
			'custom_properties' => 'Any "--name" (letters, digits, "-", "_"): design tokens and your own variables, used with var(--name, fallback).',
			'global_keywords' => PropertyCatalog::GLOBAL_KEYWORDS,
			'units' => [
				'length' => PropertyCatalog::LENGTH_UNITS,
				'percentage' => ['%'],
				'angle' => PropertyCatalog::ANGLE_UNITS,
				'time' => PropertyCatalog::TIME_UNITS,
				'resolution' => PropertyCatalog::RESOLUTION_UNITS,
				'flex' => PropertyCatalog::FLEX_UNITS,
				'note' => 'Only 0 may be written without a unit (except unitless properties: line-height, opacity, z-index, flex-grow, order, font-weight…). Adaptive sizes: %, vw/vh, svh/dvh/lvh, cqw/cqi, clamp(), min(), max().',
			],
			'functions' => [
				'allowed' => CssValueValidator::FUNCTIONS,
				'math' => CssValueValidator::MATH,
				'color' => CssValueValidator::COLOR_FUNCTIONS,
				'gradients' => CssValueValidator::GRADIENTS,
				'env' => CssValueValidator::ENV,
				'note' => 'Not allowed: expression(), element(), paint(), src(), cross-fade() and any other function; attr() only in "content".',
			],
			'colors' => [
				'named' => CssValueValidator::NAMED_COLORS,
				'special' => CssValueValidator::SPECIAL_COLORS,
				'formats' => ['#rgb', '#rgba', '#rrggbb', '#rrggbbaa', 'rgb()', 'hsl()', 'hwb()', 'lab()', 'lch()', 'oklab()', 'oklch()', 'color()', 'color-mix()', 'light-dark()', 'var()'],
			],
			'url' => [
				'policy' => 'url() and image-set() may point only to files of this site\'s media library (' . $urls->uploadsPath() . '/…) or to "#id" of an inline SVG element. Prefer {"attachment": <id>, "size": "<name>"} in image properties: the URL is taken from the media library and the dependency is tracked.',
				'uploads_path' => $urls->uploadsPath(),
			],
			'node_style' => [
				'shape' => ['base' => 'declarations', 'states' => '{state: declarations}', 'pseudo' => '{pseudo-element: declarations}', 'bp' => '{breakpoint: {base, states, pseudo}}', 'media' => '[{query, base, states, pseudo}]'],
				'selector' => '.trl-l-<landing id> .trl-n-<node id>',
				'states' => StyleCompiler::STATES,
				'pseudo_elements' => StyleCompiler::PSEUDO,
				'mobile_first' => 'base applies to all widths; bp.<name> from that breakpoint up; later (wider) breakpoints win.',
				'visibility' => 'node visibility.bp {"base": false, "md": true} — hidden below md, shown from md (display:none!important in the hidden ranges); visibility.hidden — the node is not rendered.',
				'example' => [
					'base' => ['display' => 'grid', 'gap' => '1rem', 'grid-template-columns' => '1fr', 'padding' => 'clamp(1rem, 4vw, 3rem)'],
					'states' => ['hover' => ['box-shadow' => '0 10px 30px -10px #0004']],
					'bp' => ['md' => ['base' => ['grid-template-columns' => 'repeat(3, 1fr)']]],
					'media' => [['query' => '(prefers-color-scheme: dark)', 'base' => ['background-color' => '#111', 'color' => '#eee']]],
				],
			],
			'breakpoints' => [
				'default' => $defaults->get('style.breakpoints'),
				'built_in' => Breakpoints::DEFAULT,
				'override' => 'Constructor: PATCH /defaults {"style.breakpoints": {…}}; design set: payload.breakpoints; landing: styles.breakpoints. Values: px, em, rem.',
			],
			'media_features' => Conditions::MEDIA_FEATURES,
			'media_types' => Conditions::MEDIA_TYPES,
			'container_features' => Conditions::CONTAINER_FEATURES,
			'selectors' => [
				'pseudo_classes' => Selectors::PSEUDO_CLASSES,
				'functional_pseudo_classes' => Selectors::FUNCTIONAL_PSEUDO_CLASSES,
				'pseudo_elements' => Selectors::PSEUDO_ELEMENTS,
				'scope' => 'Every selector of styles.rules and custom CSS is prefixed with ".trl-l-<landing>"; body, html, :root, :scope at the start mean the landing root.',
			],
			'custom_css' => [
				'allowed_at_rules' => ['@media', '@supports', '@container', '@starting-style', '@keyframes'],
				'forbidden_at_rules' => ['@import', '@charset', '@namespace', '@font-face', '@page', '@property', '@layer', '@scope', '@counter-style', '@font-feature-values', '@font-palette-values', '@view-transition', '@position-try', '@document'],
				'rules' => 'Properties from the allowed list (or --custom); escapes are decoded and comments removed before checks; no nesting; no "<!--"/"-->"; errors carry line and column.',
				'max_bytes' => $defaults->get('style.custom_css_max_bytes'),
			],
			'keyframes' => 'styles.keyframes {"name": {"from": {…}, "50%": {…}, "to": {…}}}; animation/animation-name refer to the name, it is bound to the landing (trl-<landing>-<name>).',
			'reduced_motion' => 'style.reduced_motion = "reduce" (default): for users with prefers-reduced-motion the module turns animations, transitions and smooth scrolling off; styles.reduced_motion "none" — handle it yourself.',
			'safe_areas' => 'env(safe-area-inset-top|right|bottom|left, fallback) or var(--trl-safe-top|right|bottom|left); the viewport has viewport-fit=cover.',
			'fonts' => 'Upload with POST /fonts, list the font in uses.resources, use font-family: var(--trl-font-<key>) — family with fallbacks. Per-landing preload/display: styles.fonts.',
			'tokens' => 'tokens (landing), node tokens, design set tokens, style.tokens (constructor) → custom properties --<name> on the landing (nested groups joined with "-").',
			'defaults' => $styleDefaults,
		];
	}
}
