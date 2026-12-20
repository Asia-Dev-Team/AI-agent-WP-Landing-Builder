<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Style\Css\PropertyCatalog;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;

/**
 * JSON Schemas of the style module (served by GET /schema/{name}): structure, allowed property names,
 * value types. Values themselves (units, colors, functions, url()) are checked by CssValueValidator
 * on save (filter trl_validate_document), on /validate and at render.
 */
final class StyleSchemas
{
	public const REF = SchemaRegistry::ID_PREFIX;

	public static function register(SchemaRegistry $s): void
	{
		$ref = static fn (string $name): array => ['$ref' => self::REF . $name];

		$s->add('css-value', [
			'title' => 'CSS value',
			'description' => 'A CSS value of the property: string ("1.5rem", "clamp(1rem, 2vw, 2rem)", "var(--brand)"), a number (unitless: 0, 1.5, 600), or a variable {"$var": "name"} / "{{var.name}}" substituted by the resolver and re-validated. See GET /registry/styles.',
			'anyOf' => [
				['type' => 'string', 'maxLength' => 4000],
				['type' => 'number'],
				$ref('var-ref'),
			],
		]);
		$s->add('var-ref', [
			'title' => 'Variable reference',
			'type' => 'object',
			'required' => ['$var'],
			'properties' => ['$var' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]],
		]);
		$s->add('css-image-ref', [
			'title' => 'Site media image in CSS',
			'description' => 'An attachment of the media library: {"attachment": 123, "size": "1536"} → url("/wp-content/uploads/…").',
			'type' => 'object',
			'required' => ['attachment'],
			'properties' => [
				'attachment' => ['type' => 'integer', 'minimum' => 1],
				'size' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'description' => 'Image size name (e.g. "768", "1536", "2048", "full").'],
			],
			'additionalProperties' => false,
		]);
		$s->add('css-image-value', [
			'title' => 'CSS image value',
			'anyOf' => [
				$ref('css-value'),
				$ref('css-image-ref'),
				['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['anyOf' => [['type' => 'string', 'maxLength' => 4000], $ref('css-image-ref'), $ref('var-ref')]], 'description' => 'Several layers, the first on top: ["linear-gradient(#0008, #0000)", {"attachment": 123}].'],
			],
		]);

		$props = [];
		foreach (PropertyCatalog::all() as $name => [$group, $kind, $o]) {
			$props[$name] = ($kind === 'image' ? $ref('css-image-value') : $ref('css-value')) + ['description' => '[' . $group . '] ' . ($o['d'] ?? '')];
		}
		$s->add('style-declarations', [
			'title' => 'CSS declarations',
			'description' => 'property => value. Allowed properties — GET /registry/styles; custom properties start with "--" (e.g. "--gap": "1rem"). Values may end with " !important".',
			'type' => 'object',
			'properties' => $props,
			'patternProperties' => ['^--[A-Za-z0-9_-]{1,100}$' => $ref('css-value')],
			'additionalProperties' => false,
			'maxProperties' => 300,
		]);

		$states = ['type' => 'object', 'description' => 'State → declarations. ' . implode(', ', array_map(static fn (string $k, array $v): string => $k . ' = ' . implode(' / ', $v), array_keys(StyleCompiler::STATES), StyleCompiler::STATES)) . '.', 'propertyNames' => ['enum' => array_keys(StyleCompiler::STATES)], 'additionalProperties' => $ref('style-declarations')];
		$pseudo = ['type' => 'object', 'description' => 'Pseudo-element → declarations (::before/::after need "content", e.g. "\\"\\"").', 'propertyNames' => ['enum' => StyleCompiler::PSEUDO], 'additionalProperties' => $ref('style-declarations')];
		$block = [
			'base' => $ref('style-declarations'),
			'states' => $states,
			'pseudo' => $pseudo,
		];
		$s->add('style-block', [
			'title' => 'Style block (base, states, pseudo-elements)',
			'type' => 'object',
			'properties' => $block,
			'additionalProperties' => false,
		]);
		$full = $block + [
			'bp' => [
				'type' => 'object',
				'description' => 'Breakpoint name → style block applied from that width up (mobile-first; names — styles.breakpoints / style.breakpoints).',
				'propertyNames' => ['pattern' => '^[a-z][a-z0-9_-]{0,31}$'],
				'additionalProperties' => $ref('style-block'),
			],
			'media' => [
				'type' => 'array',
				'maxItems' => 50,
				'description' => 'Arbitrary media queries: [{"query": "(orientation: landscape)", "base": {…}}]; also prefers-color-scheme, prefers-reduced-motion, hover, pointer…',
				'items' => [
					'type' => 'object',
					'required' => ['query'],
					'properties' => ['query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'format' => 'css-media-query']] + $block,
					'additionalProperties' => false,
				],
			],
		];
		$s->add('node-style', [
			'title' => 'Node style',
			'description' => 'Style of a component: base, states (hover, focus…), pseudo-elements, breakpoints (bp), media queries. Compiled to ".trl-l-<landing> .trl-n-<node>".',
			'type' => 'object',
			'properties' => $full,
			'additionalProperties' => false,
		]);
		$s->add('style-rule', [
			'title' => 'Landing style rule',
			'description' => 'A rule for any selector inside the landing (bound to the landing automatically): {"selector": ".card h3", "base": {…}, "states": {…}, "bp": {…}}. body / :root mean the landing root. Nodes have classes trl-n-<id>.',
			'type' => 'object',
			'required' => ['selector'],
			'properties' => ['selector' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'format' => 'css-selector'], 'name' => ['type' => 'string', 'maxLength' => 200]] + $full,
			'additionalProperties' => false,
		]);
		$s->add('style-keyframes', [
			'title' => 'Keyframes',
			'description' => 'name → {stop → declarations}; stops: from, to, "50%", "0%, 100%". Names are bound to the landing (animation-name: fade-in works only on this landing).',
			'type' => 'object',
			'propertyNames' => ['pattern' => '^[A-Za-z_][A-Za-z0-9_-]{0,63}$'],
			'additionalProperties' => [
				'type' => 'object',
				'minProperties' => 1,
				'propertyNames' => ['pattern' => '^\s*(from|to|\d{1,3}(\.\d+)?%)\s*(,\s*(from|to|\d{1,3}(\.\d+)?%)\s*)*$'],
				'additionalProperties' => $ref('style-declarations'),
			],
		]);
		$s->add('style-breakpoints', [
			'title' => 'Breakpoints',
			'description' => 'name → minimum viewport width ("768px", "48em", number = px); {"$off": true} removes an inherited breakpoint.',
			'type' => 'object',
			'propertyNames' => ['pattern' => '^[a-z][a-z0-9_-]{0,31}$', 'not' => ['const' => 'base']],
			'additionalProperties' => ['anyOf' => [['type' => 'string', 'format' => 'css-breakpoint'], ['type' => 'number', 'minimum' => 1, 'maximum' => 10000], $ref('off-ref')]],
		]);
		$s->add('off-ref', [
			'title' => 'Explicitly disabled',
			'type' => 'object',
			'required' => ['$off'],
			'properties' => ['$off' => ['const' => true]],
			'additionalProperties' => false,
		]);
		$s->add('styles', [
			'title' => 'Landing styles',
			'type' => 'object',
			'properties' => [
				'breakpoints' => $ref('style-breakpoints'),
				'rules' => ['type' => 'array', 'maxItems' => 2000, 'items' => $ref('style-rule'), 'description' => 'Landing rules in order.'],
				'keyframes' => $ref('style-keyframes'),
				'custom_css' => ['type' => 'string', 'maxLength' => 1000000, 'description' => 'Your own CSS, validated and bound to the landing (limit — style.custom_css_max_bytes). Allowed: rules, @media, @supports, @container, @starting-style, @keyframes. Not allowed: @import, @font-face, @charset, @namespace, @page, @property, @layer, external url(), nesting.'],
				'reduced_motion' => ['enum' => ['reduce', 'none'], 'description' => 'prefers-reduced-motion: "reduce" — the module turns animations and transitions off for users who asked for reduced motion (default style.reduced_motion); "none" — you handle it yourself with media queries.'],
				'fonts' => [
					'type' => 'object',
					'description' => 'Per-landing options of fonts listed in uses.resources: {"res_…": {"preload": ["400-normal"] | true | false, "display": "swap"}}. preload true — the first face.',
					'propertyNames' => ['pattern' => '^res_[0-9a-z]{26}$'],
					'additionalProperties' => [
						'type' => 'object',
						'properties' => [
							'preload' => ['anyOf' => [['type' => 'boolean'], ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$']]]],
							'display' => ['enum' => FontFaces::DISPLAY],
						],
						'additionalProperties' => false,
					],
				],
			],
			'additionalProperties' => false,
		]);
		$s->add('token-value', [
			'title' => 'Design token value',
			'description' => 'A CSS value of a token (becomes the custom property --<name> on the landing): "#0a7cff", "clamp(1rem, 2vw, 1.5rem)", "\"Inter\", sans-serif", 8; {"$var": …}; {"$off": true} — explicitly unset.',
			'anyOf' => [['type' => 'string', 'maxLength' => 4000], ['type' => 'number'], $ref('var-ref'), $ref('off-ref')],
		]);
		if (!$s->has('tokens-map')) {
			$s->add('tokens-map', [
				'title' => 'Design tokens',
				'description' => 'name → value or a group of tokens ({"color": {"primary": "#06f"}} → --color-primary). Names: letters, digits, "-", "_".',
				'type' => 'object',
				'propertyNames' => ['pattern' => '^[A-Za-z0-9_-]{1,100}$'],
				'additionalProperties' => ['anyOf' => [$ref('token-value'), $ref('tokens-map')]],
			]);
		}

		$media = [
			'type' => 'object',
			'required' => ['attachment'],
			'properties' => [
				'attachment' => ['type' => 'integer', 'minimum' => 1],
				'alt' => ['type' => 'string', 'maxLength' => 500],
				'width' => ['type' => 'integer', 'minimum' => 1],
				'height' => ['type' => 'integer', 'minimum' => 1],
			],
			'additionalProperties' => false,
		];
		$color = ['type' => 'string', 'maxLength' => 200, 'format' => 'css-color'];
		$s->add('identity', [
			'title' => 'Visual identity of the landing',
			'description' => 'Logo, favicon, Apple touch icon, icons, theme color, web app manifest — own for every landing, nothing from the site theme. Images are media library attachments.',
			'type' => 'object',
			'properties' => [
				'logo' => $media + ['description' => 'Logo (used by header components and structured data).'],
				'favicon' => $media + ['description' => 'Favicon: .ico, .png or .svg attachment.'],
				'apple_touch_icon' => $media + ['description' => 'Apple touch icon, 180×180 PNG.'],
				'icons' => [
					'type' => 'array',
					'maxItems' => 20,
					'description' => 'Icons of other sizes: in <head> and in the manifest.',
					'items' => [
						'type' => 'object',
						'required' => ['attachment'],
						'properties' => [
							'attachment' => ['type' => 'integer', 'minimum' => 1],
							'sizes' => ['type' => 'string', 'pattern' => '^(any|\d{1,4}x\d{1,4}( \d{1,4}x\d{1,4})*)$', 'description' => '"192x192", "any" for SVG.'],
							'type' => ['type' => 'string', 'pattern' => '^image/[a-z0-9.+-]{1,50}$', 'description' => 'MIME type; by default — of the attachment.'],
							'purpose' => ['type' => 'string', 'pattern' => '^(any|maskable|monochrome)( (any|maskable|monochrome)){0,2}$', 'description' => 'Manifest purpose.'],
							'rel' => ['enum' => ['icon', 'apple-touch-icon'], 'description' => 'Default "icon".'],
							'in_head' => ['type' => 'boolean', 'description' => 'Output a <link> in <head> (default true).'],
							'in_manifest' => ['type' => 'boolean', 'description' => 'Include in the manifest (default true for rel "icon").'],
						],
						'additionalProperties' => false,
					],
				],
				'theme_color' => [
					'description' => 'theme-color: one color or variants by media: [{"color": "#fff", "media": "(prefers-color-scheme: light)"}, …].',
					'anyOf' => [
						$color,
						['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => ['type' => 'object', 'required' => ['color'], 'properties' => ['color' => $color, 'media' => ['type' => 'string', 'maxLength' => 300, 'format' => 'css-media-query']], 'additionalProperties' => false]],
					],
				],
				'color_scheme' => ['enum' => ['normal', 'light', 'dark', 'light dark', 'dark light', 'only light', 'only dark'], 'description' => '<meta name="color-scheme">.'],
				'manifest' => [
					'type' => 'object',
					'description' => 'Web App Manifest of the landing (file uploads/trl/manifests/<landing>-<hash>.webmanifest, written on publication; preview — data: URL). Not set or enabled=false — no manifest.',
					'properties' => [
						'enabled' => ['type' => 'boolean'],
						'name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Default — the landing name.'],
						'short_name' => ['type' => 'string', 'maxLength' => 50],
						'description' => ['type' => 'string', 'maxLength' => 1000],
						'start_url' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Default — the landing path. A path of this site ("/spring-sale/?utm_source=pwa").'],
						'scope' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Default — the landing path.'],
						'id' => ['type' => 'string', 'maxLength' => 2000],
						'display' => ['enum' => ['fullscreen', 'standalone', 'minimal-ui', 'browser'], 'description' => 'Default "standalone".'],
						'orientation' => ['enum' => ['any', 'natural', 'landscape', 'portrait', 'portrait-primary', 'portrait-secondary', 'landscape-primary', 'landscape-secondary']],
						'background_color' => $color,
						'theme_color' => $color + ['description' => 'Default — identity.theme_color.'],
						'categories' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9 _-]{0,40}$']],
					],
					'additionalProperties' => false,
				],
			],
			'additionalProperties' => false,
		]);

		$designProps = [
			'name' => ['type' => 'string', 'maxLength' => 200],
			'description' => ['type' => 'string', 'maxLength' => 2000],
			'settings' => ($s->has('settings-map') ? $ref('settings-map') : ['type' => 'object']) + ['description' => 'Project-level settings of landings using the set (inheritance level "project", read by the resolver).'],
			'tokens' => $ref('tokens-map'),
			'breakpoints' => $ref('style-breakpoints'),
			'rules' => ['type' => 'array', 'maxItems' => 2000, 'items' => $ref('style-rule')],
			'keyframes' => $ref('style-keyframes'),
			'custom_css' => ['type' => 'string', 'maxLength' => 1000000],
		];
		$s->add('design', [
			'title' => 'Design set (resource type "design")',
			'description' => 'Project-level look shared by landings that list it in uses.resources: settings and tokens (project level of inheritance), breakpoints, rules, keyframes, custom CSS — all bound to each landing when compiled.',
			'type' => 'object',
			'properties' => $designProps,
			'additionalProperties' => false,
		]);

		$descriptor = ['anyOf' => [['type' => 'string', 'maxLength' => 40], ['type' => 'number']]];
		$facePayload = [
			'type' => 'object',
			'required' => ['id', 'file', 'format'],
			'properties' => [
				'id' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$'],
				'file' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$', 'description' => 'SHA-256 of the file (uploads/trl-fonts/<project>/<sha256>.<format>).'],
				'format' => ['enum' => ['woff', 'woff2']],
				'weight' => $descriptor + ['description' => '400, "100 900" (variable font range), normal, bold.'],
				'style' => ['type' => 'string', 'maxLength' => 40, 'description' => 'normal, italic, oblique, "oblique 0deg 12deg".'],
				'stretch' => ['type' => 'string', 'maxLength' => 40],
				'unicode_range' => ['type' => 'string', 'maxLength' => 2000, 'format' => 'css-unicode-range'],
				'display' => ['enum' => FontFaces::DISPLAY],
				'preload' => ['type' => 'boolean', 'description' => 'Preload this face on pages that use the font (fonts of the first screen only).'],
				'bytes' => ['type' => 'integer', 'minimum' => 0, 'readOnly' => true],
				'variable' => ['type' => 'boolean', 'readOnly' => true],
				'axes' => ['type' => 'array', 'readOnly' => true],
				'original_name' => ['type' => 'string', 'maxLength' => 190, 'readOnly' => true],
			],
			'additionalProperties' => false,
		];
		$fontCommon = [
			'family' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'CSS family name.'],
			'fallback' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Fallback families, e.g. ["system-ui", "sans-serif"] (default style.fallback_fonts).'],
			'display' => ['enum' => FontFaces::DISPLAY, 'description' => 'font-display (default style.font_display).'],
			'fallback_metrics' => [
				'type' => 'object',
				'description' => 'Metric-adjusted local fallback against layout shift: {"local": "Arial", "size_adjust": "107%", "ascent_override": "90%", "descent_override": "22%", "line_gap_override": "0%"} → @font-face "<family> Fallback".',
				'properties' => [
					'local' => ['anyOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5]]],
					'size_adjust' => ['type' => 'string'],
					'ascent_override' => ['type' => 'string'],
					'descent_override' => ['type' => 'string'],
					'line_gap_override' => ['type' => 'string'],
				],
				'additionalProperties' => false,
			],
			'description' => ['type' => 'string', 'maxLength' => 500],
		];
		$s->add('font', [
			'title' => 'Font (resource type "font")',
			'description' => 'A font family with its faces (files). Upload and change through /fonts.',
			'type' => 'object',
			'required' => ['family', 'faces'],
			'properties' => $fontCommon + ['faces' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => $facePayload]],
			'additionalProperties' => false,
		]);
		$faceInput = [
			'type' => 'object',
			'properties' => [
				'data' => ['type' => 'string', 'contentEncoding' => 'base64', 'description' => 'The WOFF/WOFF2 file in base64 (a new file).'],
				'filename' => ['type' => 'string', 'maxLength' => 190],
				'file' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$', 'description' => 'Or: SHA-256 of a file already uploaded to the project.'],
			] + array_diff_key($facePayload['properties'], ['bytes' => 1, 'variable' => 1, 'axes' => 1, 'original_name' => 1, 'format' => 1]) + ['id' => $facePayload['properties']['id']],
			'additionalProperties' => false,
		];
		$s->add('font-face-input', $faceInput + ['title' => 'Font face in a request', 'x-trl-content-types' => ['application/json', 'multipart/form-data']]);
		$s->add('font-payload-input', [
			'title' => 'Font payload in a request (PUT /fonts/{id})',
			'type' => 'object',
			'required' => ['family', 'faces'],
			'properties' => $fontCommon + ['faces' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => $ref('font-face-input')], 'note' => ['type' => 'string'], 'external_id' => ['type' => ['string', 'null']]],
			'additionalProperties' => false,
		]);
		$s->add('font-create', [
			'title' => 'Font upload (POST /fonts)',
			'x-trl-content-types' => ['application/json', 'multipart/form-data'],
			'type' => 'object',
			'required' => ['project_id', 'family', 'faces'],
			'properties' => [
				'project_id' => ['type' => 'string'],
				'key' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9-]{0,62}$', 'description' => 'CSS variable part: --trl-font-<key>; default — from the family ("Open Sans" → open-sans). Unchangeable.'],
				'external_id' => ['type' => 'string', 'maxLength' => 191],
				'note' => ['type' => 'string'],
			] + $fontCommon + ['faces' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => $ref('font-face-input')]],
			'additionalProperties' => false,
		]);
	}
}
