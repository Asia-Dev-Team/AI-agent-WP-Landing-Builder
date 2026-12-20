<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

/**
 * Allow-list of CSS properties the agent can use in node styles, rules, keyframes and custom CSS
 * (palettes, CSS variables, typography, sizes and min/max sizes, content width, paddings and
 * margins, alignment, positioning, Grid, Flexbox, order, layers, backgrounds and background images,
 * gradients, opacity, borders, radii, shadows, pseudo-elements, states, animations, transitions,
 * display rules) with value kinds for CssValueValidator and the reference for GET /registry/styles.
 *
 * Spec of a property: [group, kind, options]. Kinds:
 *   length  — <length-percentage> or keywords; options: kw, neg (negative allowed), max (number of
 *             values), slash (a "/" between value groups), funcs (extra functions), pct (false — no %)
 *   color   — a color
 *   number  — options: min, max, int, pct, kw
 *   enum    — keywords; options: kw, multi (max keywords)
 *   time    — comma-separated times
 *   image   — comma-separated images: url() of site media, gradients, image-set(), none
 *   family  — font family list
 *   content — generated content (strings, counters, attr(), quotes)
 *   generic — any safe value (validated token by token); options: strings (strings allowed), kw (doc)
 * Every property also accepts the CSS-wide keywords and var().
 */
final class PropertyCatalog
{
	public const GLOBAL_KEYWORDS = ['inherit', 'initial', 'unset', 'revert', 'revert-layer'];

	public const LENGTH_UNITS = ['px', 'em', 'rem', 'ex', 'rex', 'ch', 'rch', 'cap', 'rcap', 'ic', 'ric', 'lh', 'rlh', 'vw', 'vh', 'vi', 'vb', 'vmin', 'vmax',
		'svw', 'svh', 'svi', 'svb', 'svmin', 'svmax', 'lvw', 'lvh', 'lvi', 'lvb', 'lvmin', 'lvmax', 'dvw', 'dvh', 'dvi', 'dvb', 'dvmin', 'dvmax',
		'cqw', 'cqh', 'cqi', 'cqb', 'cqmin', 'cqmax', 'cm', 'mm', 'q', 'in', 'pt', 'pc'];

	public const ANGLE_UNITS = ['deg', 'grad', 'rad', 'turn'];

	public const TIME_UNITS = ['s', 'ms'];

	public const RESOLUTION_UNITS = ['dpi', 'dpcm', 'dppx', 'x'];

	public const FLEX_UNITS = ['fr'];

	public const GROUPS = [
		'color' => 'Colors, palettes and opacity.',
		'background' => 'Backgrounds, background images and gradients.',
		'typography' => 'Fonts and typography.',
		'text' => 'Text layout and decoration.',
		'size' => 'Sizes, minimum and maximum sizes, content width, aspect ratio.',
		'spacing' => 'Margins (outer) and paddings (inner spacing).',
		'layout' => 'Display, positioning, layers (z-index), overflow, visibility.',
		'flex' => 'Flexbox and alignment.',
		'grid' => 'CSS Grid.',
		'columns' => 'Multi-column layout.',
		'border' => 'Borders, outlines and corner radii.',
		'effects' => 'Shadows, filters, blending, clipping, masks.',
		'transform' => 'Transforms and 3D.',
		'animation' => 'Animations (keyframes) and transitions.',
		'interaction' => 'Cursor, pointer and touch behaviour, user selection.',
		'scroll' => 'Scrolling and scroll snapping.',
		'list' => 'Lists, counters and generated content.',
		'table' => 'Tables.',
		'container' => 'Container queries and containment.',
	];

	private const SIZE = ['auto', 'min-content', 'max-content', 'fit-content', 'stretch', '-webkit-fill-available'];
	private const MAXSIZE = ['none', 'min-content', 'max-content', 'fit-content', 'stretch', '-webkit-fill-available'];
	private const BSTYLE = ['none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset'];
	private const BWIDTH = ['thin', 'medium', 'thick'];
	private const ALIGN = ['normal', 'stretch', 'center', 'start', 'end', 'flex-start', 'flex-end', 'self-start', 'self-end', 'baseline', 'first', 'last', 'left', 'right', 'space-between', 'space-around', 'space-evenly', 'safe', 'unsafe', 'auto', 'legacy', 'anchor-center'];
	private const BLEND = ['normal', 'multiply', 'screen', 'overlay', 'darken', 'lighten', 'color-dodge', 'color-burn', 'hard-light', 'soft-light', 'difference', 'exclusion', 'hue', 'saturation', 'color', 'luminosity', 'plus-darker', 'plus-lighter'];
	private const BOX = ['border-box', 'padding-box', 'content-box'];
	private const DISPLAY = ['block', 'inline', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'flow', 'flow-root', 'contents', 'none', 'list-item',
		'table', 'inline-table', 'table-row', 'table-cell', 'table-caption', 'table-column', 'table-column-group', 'table-header-group', 'table-footer-group', 'table-row-group', 'ruby'];
	private const OVERFLOW = ['visible', 'hidden', 'clip', 'scroll', 'auto'];
	private const CURSOR = ['auto', 'default', 'none', 'context-menu', 'help', 'pointer', 'progress', 'wait', 'cell', 'crosshair', 'text', 'vertical-text', 'alias', 'copy', 'move', 'no-drop', 'not-allowed', 'grab', 'grabbing', 'all-scroll', 'col-resize', 'row-resize', 'n-resize', 'e-resize', 's-resize', 'w-resize', 'ne-resize', 'nw-resize', 'se-resize', 'sw-resize', 'ew-resize', 'ns-resize', 'nesw-resize', 'nwse-resize', 'zoom-in', 'zoom-out'];
	private const FONT_SIZE = ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large', 'smaller', 'larger', 'math'];

	/** @var array<string, array{0:string, 1:string, 2:array}>|null */
	private static ?array $specs = null;

	/** @return array<string, array{0:string, 1:string, 2:array}> */
	public static function all(): array
	{
		return self::$specs ??= self::build();
	}

	public static function has(string $property): bool
	{
		return isset(self::all()[strtolower($property)]);
	}

	/** @return array{group:string, kind:string, options:array}|null */
	public static function get(string $property): ?array
	{
		$s = self::all()[strtolower($property)] ?? null;
		return $s === null ? null : ['group' => $s[0], 'kind' => $s[1], 'options' => $s[2]];
	}

	public static function isCustomProperty(string $name): bool
	{
		return preg_match('/^--[A-Za-z0-9_-]{1,100}$/D', $name) === 1;
	}

	/** Reference entry for GET /registry/styles. */
	public static function describe(string $property): ?array
	{
		$s = self::get($property);
		if ($s === null) {
			return null;
		}
		$o = $s['options'];
		$units = match ($s['kind']) {
			'length' => ($o['pct'] ?? true) ? [...self::LENGTH_UNITS, '%'] : self::LENGTH_UNITS,
			'time' => self::TIME_UNITS,
			'number' => !empty($o['pct']) ? ['%'] : [],
			default => [],
		};
		$values = match ($s['kind']) {
			'length' => 'length-percentage' . (($o['max'] ?? 1) > 1 ? ' (1–' . $o['max'] . ' values' . (!empty($o['slash']) ? ', groups separated by "/"' : '') . ')' : '') . (!empty($o['neg']) ? ', negative allowed' : ', not negative') . ', calc()/min()/max()/clamp(), var(), env(safe-area-inset-*)',
			'color' => 'color: #rgb, #rrggbb(aa), named, rgb()/hsl()/hwb()/lab()/lch()/oklab()/oklch()/color()/color-mix()/light-dark(), currentcolor, transparent, var()',
			'number' => (!empty($o['int']) ? 'integer' : 'number') . (isset($o['min']) ? ' ≥ ' . $o['min'] : '') . (isset($o['max']) ? ' ≤ ' . $o['max'] : '') . (!empty($o['pct']) ? ' or percentage' : ''),
			'enum' => 'keyword' . (($o['multi'] ?? 1) > 1 ? 's (up to ' . $o['multi'] . ')' : ''),
			'time' => 'time(s): 200ms, .3s; comma-separated list',
			'image' => 'none | url() of site media (/wp-content/uploads/…) | {"attachment": <id>} | gradients | image-set(); comma-separated list or JSON array',
			'family' => 'font family list: "Family Name", generic families (serif, sans-serif, system-ui, monospace…), var(--trl-font-<key>)',
			'content' => 'strings, counter(), counters(), attr(), open-quote, close-quote, none, normal',
			default => 'CSS value' . (!empty($o['strings']) ? ' (strings allowed)' : ''),
		};
		return [
			'group' => $s['group'],
			'description' => $o['d'] ?? '',
			'kind' => $s['kind'],
			'values' => $values,
			'keywords' => array_values($o['kw'] ?? []),
			'units' => $units,
			'initial' => $o['initial'] ?? null,
			'inherited' => (bool) ($o['inh'] ?? false),
			'example' => $o['ex'] ?? null,
		];
	}

	/** @return array<string, array{0:string, 1:string, 2:array}> */
	private static function build(): array
	{
		$p = [];
		$len = static fn (string $g, string $d, array $o = []): array => [$g, 'length', $o + ['d' => $d]];
		$enum = static fn (string $g, string $d, array $kw, array $o = []): array => [$g, 'enum', $o + ['kw' => $kw, 'd' => $d]];
		$gen = static fn (string $g, string $d, array $o = []): array => [$g, 'generic', $o + ['d' => $d]];
		$color = static fn (string $g, string $d, array $o = []): array => [$g, 'color', $o + ['d' => $d]];

		// colors
		$p['color'] = $color('color', 'Text (foreground) color.', ['inh' => true, 'initial' => 'canvastext', 'ex' => '#1a1a1a']);
		$p['opacity'] = ['color', 'number', ['min' => 0, 'max' => 1, 'pct' => true, 'initial' => '1', 'd' => 'Opacity of the element: 0 (transparent) … 1 (opaque).', 'ex' => '0.8']];
		$p['accent-color'] = $color('color', 'Accent color of form controls (checkboxes, radio buttons, range).', ['kw' => ['auto'], 'inh' => true, 'initial' => 'auto']);
		$p['caret-color'] = $color('color', 'Color of the text input caret.', ['kw' => ['auto'], 'inh' => true, 'initial' => 'auto']);
		$p['color-scheme'] = $enum('color', 'Color schemes the element supports (affects form controls and scrollbars).', ['normal', 'light', 'dark', 'only'], ['multi' => 3, 'inh' => true, 'initial' => 'normal']);

		// background
		$p['background'] = $gen('background', 'Background shorthand: color, image (site media or gradient), position / size, repeat, attachment, origin, clip.', ['ex' => 'linear-gradient(180deg, #0000 0%, #0008 100%), center / cover no-repeat #222']);
		$p['background-color'] = $color('background', 'Background color.', ['initial' => 'transparent', 'ex' => 'var(--brand)']);
		$p['background-image'] = ['background', 'image', ['initial' => 'none', 'd' => 'Background images: site media ({"attachment": id} or url("/wp-content/uploads/…")), gradients; several — comma-separated or a JSON array (first is on top).', 'ex' => 'linear-gradient(90deg, #f06, #48f)']];
		$p['background-position'] = $gen('background', 'Position of background images (keywords left/center/right/top/bottom, lengths, percentages).', ['initial' => '0% 0%', 'ex' => 'center top']);
		$p['background-position-x'] = $gen('background', 'Horizontal position of background images.');
		$p['background-position-y'] = $gen('background', 'Vertical position of background images.');
		$p['background-size'] = $gen('background', 'Size of background images: cover, contain, auto, lengths.', ['kw' => ['cover', 'contain', 'auto'], 'initial' => 'auto', 'ex' => 'cover']);
		$p['background-repeat'] = $enum('background', 'Repetition of background images.', ['repeat', 'repeat-x', 'repeat-y', 'no-repeat', 'space', 'round'], ['multi' => 2, 'list' => true, 'initial' => 'repeat']);
		$p['background-attachment'] = $enum('background', 'Whether background images scroll with the content.', ['scroll', 'fixed', 'local'], ['list' => true, 'initial' => 'scroll']);
		$p['background-origin'] = $enum('background', 'Positioning area of background images.', self::BOX, ['list' => true, 'initial' => 'padding-box']);
		$p['background-clip'] = $enum('background', 'Painting area of the background; "text" clips it to the text (gradient text).', [...self::BOX, 'text', 'border-area'], ['list' => true, 'initial' => 'border-box']);
		$p['-webkit-background-clip'] = $enum('background', 'Prefixed background-clip (for gradient text in Safari).', [...self::BOX, 'text'], ['list' => true]);
		$p['background-blend-mode'] = $enum('background', 'Blending of background layers.', self::BLEND, ['list' => true, 'initial' => 'normal']);

		// typography
		$p['font'] = $gen('typography', 'Font shorthand: style, weight, size / line-height, family.', ['strings' => true, 'inh' => true, 'ex' => '600 1.25rem/1.3 var(--trl-font-inter)']);
		$p['font-family'] = ['typography', 'family', ['inh' => true, 'd' => 'Font family list with fallbacks. Fonts uploaded via /fonts: use var(--trl-font-<key>) (family + fallbacks) or the family name.', 'ex' => 'var(--trl-font-inter)']];
		$p['font-size'] = $len('typography', 'Font size; clamp() for fluid typography.', ['kw' => self::FONT_SIZE, 'inh' => true, 'initial' => 'medium', 'ex' => 'clamp(1rem, 0.9rem + 0.5vw, 1.25rem)']);
		$p['font-weight'] = ['typography', 'number', ['min' => 1, 'max' => 1000, 'kw' => ['normal', 'bold', 'bolder', 'lighter'], 'inh' => true, 'initial' => 'normal', 'd' => 'Font weight 1–1000 (variable fonts: any value in the axis range).', 'ex' => '600']];
		$p['font-style'] = $gen('typography', 'normal | italic | oblique [angle].', ['kw' => ['normal', 'italic', 'oblique'], 'inh' => true, 'initial' => 'normal']);
		$p['font-stretch'] = $gen('typography', 'Font width: percentage or keyword (condensed … expanded).', ['kw' => ['normal', 'ultra-condensed', 'extra-condensed', 'condensed', 'semi-condensed', 'semi-expanded', 'expanded', 'extra-expanded', 'ultra-expanded'], 'inh' => true]);
		$p['font-variant'] = $gen('typography', 'Font variants shorthand (small-caps, numeric, ligatures…).', ['inh' => true]);
		$p['font-variant-numeric'] = $enum('typography', 'Numeric glyphs: lining-nums, tabular-nums, slashed-zero…', ['normal', 'lining-nums', 'oldstyle-nums', 'proportional-nums', 'tabular-nums', 'diagonal-fractions', 'stacked-fractions', 'ordinal', 'slashed-zero'], ['multi' => 6, 'inh' => true]);
		$p['font-variant-caps'] = $enum('typography', 'Capital letter glyphs.', ['normal', 'small-caps', 'all-small-caps', 'petite-caps', 'all-petite-caps', 'unicase', 'titling-caps'], ['inh' => true]);
		$p['font-variant-ligatures'] = $enum('typography', 'Ligatures.', ['normal', 'none', 'common-ligatures', 'no-common-ligatures', 'discretionary-ligatures', 'no-discretionary-ligatures', 'historical-ligatures', 'no-historical-ligatures', 'contextual', 'no-contextual'], ['multi' => 4, 'inh' => true]);
		$p['font-feature-settings'] = $gen('typography', 'OpenType features: "liga" 1, "tnum".', ['strings' => true, 'inh' => true]);
		$p['font-variation-settings'] = $gen('typography', 'Variable font axes: "wght" 650, "wdth" 90.', ['strings' => true, 'inh' => true]);
		$p['font-kerning'] = $enum('typography', 'Kerning.', ['auto', 'normal', 'none'], ['inh' => true]);
		$p['font-optical-sizing'] = $enum('typography', 'Optical sizing of variable fonts.', ['auto', 'none'], ['inh' => true]);
		$p['font-synthesis'] = $enum('typography', 'Whether the browser may synthesize bold/italic/small-caps.', ['none', 'weight', 'style', 'small-caps', 'position'], ['multi' => 4, 'inh' => true]);
		$p['font-size-adjust'] = $gen('typography', 'Keeps x-height when the fallback font is used (prevents layout shift).', ['inh' => true]);
		$p['line-height'] = $len('typography', 'Line height: unitless number (recommended), length or percentage.', ['kw' => ['normal'], 'num' => true, 'inh' => true, 'initial' => 'normal', 'ex' => '1.5']);
		$p['letter-spacing'] = $len('typography', 'Spacing between letters.', ['kw' => ['normal'], 'neg' => true, 'inh' => true, 'initial' => 'normal', 'ex' => '0.02em']);
		$p['word-spacing'] = $len('typography', 'Spacing between words.', ['kw' => ['normal'], 'neg' => true, 'inh' => true]);

		// text
		$p['text-align'] = $enum('text', 'Horizontal alignment of inline content.', ['start', 'end', 'left', 'right', 'center', 'justify', 'match-parent'], ['inh' => true, 'initial' => 'start']);
		$p['text-align-last'] = $enum('text', 'Alignment of the last line.', ['auto', 'start', 'end', 'left', 'right', 'center', 'justify'], ['inh' => true]);
		$p['text-decoration'] = $gen('text', 'Text decoration shorthand: line, style, color, thickness.', ['ex' => 'underline 2px var(--brand)']);
		$p['text-decoration-line'] = $enum('text', 'Decoration lines.', ['none', 'underline', 'overline', 'line-through'], ['multi' => 3]);
		$p['text-decoration-color'] = $color('text', 'Decoration color.');
		$p['text-decoration-style'] = $enum('text', 'Decoration style.', ['solid', 'double', 'dotted', 'dashed', 'wavy']);
		$p['text-decoration-thickness'] = $len('text', 'Decoration thickness.', ['kw' => ['auto', 'from-font']]);
		$p['text-decoration-skip-ink'] = $enum('text', 'Whether underlines skip glyph descenders.', ['auto', 'none', 'all'], ['inh' => true]);
		$p['text-underline-offset'] = $len('text', 'Offset of the underline.', ['kw' => ['auto'], 'neg' => true, 'inh' => true]);
		$p['text-underline-position'] = $enum('text', 'Position of the underline.', ['auto', 'from-font', 'under', 'left', 'right'], ['multi' => 2, 'inh' => true]);
		$p['text-transform'] = $enum('text', 'Case transformation.', ['none', 'capitalize', 'uppercase', 'lowercase', 'full-width', 'full-size-kana'], ['multi' => 2, 'inh' => true]);
		$p['text-indent'] = $len('text', 'First line indent.', ['neg' => true, 'kw' => ['hanging', 'each-line'], 'inh' => true]);
		$p['text-shadow'] = $gen('text', 'Text shadows: offset-x offset-y blur color, comma-separated.', ['kw' => ['none'], 'inh' => true, 'ex' => '0 1px 2px #0006']);
		$p['text-overflow'] = $gen('text', 'Overflowing inline text: clip | ellipsis | "string".', ['strings' => true, 'kw' => ['clip', 'ellipsis']]);
		$p['text-wrap'] = $enum('text', 'Line wrapping: wrap, nowrap, balance (headings), pretty.', ['wrap', 'nowrap', 'balance', 'pretty', 'stable', 'auto'], ['multi' => 2, 'inh' => true]);
		$p['text-wrap-mode'] = $enum('text', 'Whether lines wrap.', ['wrap', 'nowrap'], ['inh' => true]);
		$p['text-wrap-style'] = $enum('text', 'How lines wrap.', ['auto', 'balance', 'pretty', 'stable'], ['inh' => true]);
		$p['text-rendering'] = $enum('text', 'Text rendering hint.', ['auto', 'optimizespeed', 'optimizelegibility', 'geometricprecision'], ['inh' => true]);
		$p['text-emphasis'] = $gen('text', 'Emphasis marks.', ['strings' => true, 'inh' => true]);
		$p['-webkit-text-fill-color'] = $color('text', 'Text fill color (gradient text: transparent with background-clip: text).');
		$p['-webkit-text-stroke'] = $gen('text', 'Text outline: width color.');
		$p['-webkit-text-stroke-width'] = $len('text', 'Text outline width.', ['kw' => self::BWIDTH, 'pct' => false]);
		$p['-webkit-text-stroke-color'] = $color('text', 'Text outline color.');
		$p['white-space'] = $enum('text', 'White space handling.', ['normal', 'nowrap', 'pre', 'pre-wrap', 'pre-line', 'break-spaces', 'collapse', 'preserve', 'wrap'], ['multi' => 2, 'inh' => true]);
		$p['white-space-collapse'] = $enum('text', 'Collapsing of white space.', ['collapse', 'preserve', 'preserve-breaks', 'preserve-spaces', 'break-spaces'], ['inh' => true]);
		$p['word-break'] = $enum('text', 'Line breaks inside words.', ['normal', 'break-all', 'keep-all', 'break-word', 'auto-phrase'], ['inh' => true]);
		$p['overflow-wrap'] = $enum('text', 'Breaking of long words to avoid horizontal overflow.', ['normal', 'break-word', 'anywhere'], ['inh' => true, 'ex' => 'anywhere']);
		$p['word-wrap'] = $enum('text', 'Legacy name of overflow-wrap.', ['normal', 'break-word', 'anywhere'], ['inh' => true]);
		$p['hyphens'] = $enum('text', 'Hyphenation (uses the page language).', ['none', 'manual', 'auto'], ['inh' => true]);
		$p['hyphenate-character'] = $gen('text', 'Hyphenation character.', ['strings' => true, 'kw' => ['auto'], 'inh' => true]);
		$p['vertical-align'] = $len('text', 'Vertical alignment of inline and table-cell boxes.', ['kw' => ['baseline', 'sub', 'super', 'text-top', 'text-bottom', 'middle', 'top', 'bottom'], 'neg' => true]);
		$p['direction'] = $enum('text', 'Text direction (prefer the dir attribute).', ['ltr', 'rtl'], ['inh' => true]);
		$p['writing-mode'] = $enum('text', 'Block flow direction.', ['horizontal-tb', 'vertical-rl', 'vertical-lr', 'sideways-rl', 'sideways-lr'], ['inh' => true]);
		$p['text-orientation'] = $enum('text', 'Glyph orientation in vertical text.', ['mixed', 'upright', 'sideways'], ['inh' => true]);
		$p['tab-size'] = $len('text', 'Width of tab characters.', ['num' => true, 'pct' => false, 'inh' => true]);
		$p['quotes'] = $gen('list', 'Quotation marks for open-quote/close-quote.', ['strings' => true, 'kw' => ['none', 'auto'], 'inh' => true, 'ex' => '"«" "»"']);
		$p['line-clamp'] = ['text', 'number', ['min' => 1, 'int' => true, 'kw' => ['none'], 'd' => 'Limit text to N lines.']];
		$p['-webkit-line-clamp'] = ['text', 'number', ['min' => 1, 'int' => true, 'kw' => ['none'], 'd' => 'Limit text to N lines (with display: -webkit-box; -webkit-box-orient: vertical).']];
		$p['-webkit-box-orient'] = $enum('text', 'Needed for -webkit-line-clamp.', ['vertical', 'horizontal']);
		$p['text-size-adjust'] = $gen('text', 'Text inflation on mobile browsers: none | auto | percentage.', ['kw' => ['none', 'auto'], 'inh' => true]);
		$p['-webkit-text-size-adjust'] = $gen('text', 'Prefixed text-size-adjust (Safari).', ['kw' => ['none', 'auto'], 'inh' => true]);

		// size
		foreach (['width' => 'Width.', 'height' => 'Height.', 'inline-size' => 'Logical width.', 'block-size' => 'Logical height.'] as $k => $d) {
			$p[$k] = $len('size', $d, ['kw' => self::SIZE, 'funcs' => ['fit-content'], 'initial' => 'auto', 'ex' => $k === 'width' ? 'min(100%, 72rem)' : null]);
		}
		foreach (['min-width' => 'Minimum width.', 'min-height' => 'Minimum height (100svh for full-screen sections).', 'min-inline-size' => 'Minimum logical width.', 'min-block-size' => 'Minimum logical height.'] as $k => $d) {
			$p[$k] = $len('size', $d, ['kw' => self::SIZE, 'funcs' => ['fit-content'], 'initial' => 'auto']);
		}
		foreach (['max-width' => 'Maximum width (content width).', 'max-height' => 'Maximum height.', 'max-inline-size' => 'Maximum logical width.', 'max-block-size' => 'Maximum logical height.'] as $k => $d) {
			$p[$k] = $len('size', $d, ['kw' => self::MAXSIZE, 'funcs' => ['fit-content'], 'initial' => 'none', 'ex' => $k === 'max-width' ? '72rem' : null]);
		}
		$p['aspect-ratio'] = $gen('size', 'Preferred aspect ratio (prevents layout shift of media boxes): 16 / 9, 1, auto.', ['kw' => ['auto'], 'initial' => 'auto', 'ex' => '16 / 9']);
		$p['box-sizing'] = $enum('size', 'Box model for width/height.', ['content-box', 'border-box'], ['initial' => 'content-box']);
		$p['object-fit'] = $enum('size', 'Fitting of images and video into their box.', ['fill', 'contain', 'cover', 'none', 'scale-down'], ['initial' => 'fill', 'ex' => 'cover']);
		$p['object-position'] = $gen('size', 'Position of an image or video inside its box (focal point).', ['initial' => '50% 50%']);
		$p['contain-intrinsic-size'] = $gen('size', 'Placeholder size for content-visibility: auto.');

		// spacing
		foreach (['margin', 'padding'] as $k) {
			$neg = $k === 'margin';
			$kw = $neg ? ['auto'] : [];
			$label = $neg ? 'Outer spacing' : 'Inner spacing';
			$p[$k] = $len('spacing', "{$label}: 1–4 values (top right bottom left).", ['max' => 4, 'neg' => $neg, 'kw' => $kw, 'initial' => '0', 'ex' => $neg ? '0 auto' : 'clamp(1rem, 4vw, 3rem) 1rem']);
			foreach (['top', 'right', 'bottom', 'left'] as $side) {
				$p["{$k}-{$side}"] = $len('spacing', "{$label}, {$side}.", ['neg' => $neg, 'kw' => $kw, 'initial' => '0']);
			}
			foreach (['inline', 'block'] as $axis) {
				$p["{$k}-{$axis}"] = $len('spacing', "{$label}, logical {$axis} axis (1–2 values).", ['max' => 2, 'neg' => $neg, 'kw' => $kw]);
				$p["{$k}-{$axis}-start"] = $len('spacing', "{$label}, logical {$axis} start.", ['neg' => $neg, 'kw' => $kw]);
				$p["{$k}-{$axis}-end"] = $len('spacing', "{$label}, logical {$axis} end.", ['neg' => $neg, 'kw' => $kw]);
			}
		}

		// layout
		$p['display'] = $enum('layout', 'Display type (flex, grid, block, none…); "none" hides the element.', self::DISPLAY, ['multi' => 3, 'initial' => 'inline', 'extra' => ['-webkit-box'], 'ex' => 'grid']);
		$p['position'] = $enum('layout', 'Positioning scheme (sticky for pinned elements).', ['static', 'relative', 'absolute', 'fixed', 'sticky'], ['initial' => 'static']);
		foreach (['top', 'right', 'bottom', 'left'] as $side) {
			$p[$side] = $len('layout', "Offset of a positioned element, {$side} (safe areas: max(1rem, env(safe-area-inset-{$side}))).", ['neg' => true, 'kw' => ['auto'], 'initial' => 'auto']);
		}
		$p['inset'] = $len('layout', 'Offsets shorthand: 1–4 values.', ['max' => 4, 'neg' => true, 'kw' => ['auto']]);
		foreach (['inset-inline', 'inset-block'] as $k) {
			$p[$k] = $len('layout', 'Logical offsets (1–2 values).', ['max' => 2, 'neg' => true, 'kw' => ['auto']]);
		}
		foreach (['inset-inline-start', 'inset-inline-end', 'inset-block-start', 'inset-block-end'] as $k) {
			$p[$k] = $len('layout', 'Logical offset.', ['neg' => true, 'kw' => ['auto']]);
		}
		$p['z-index'] = ['layout', 'number', ['int' => true, 'kw' => ['auto'], 'initial' => 'auto', 'd' => 'Layer (stacking order) of a positioned element.', 'ex' => '10']];
		$p['isolation'] = $enum('layout', 'Creates a new stacking context.', ['auto', 'isolate']);
		$p['float'] = $enum('layout', 'Float.', ['none', 'left', 'right', 'inline-start', 'inline-end']);
		$p['clear'] = $enum('layout', 'Clear floats.', ['none', 'left', 'right', 'both', 'inline-start', 'inline-end']);
		$p['visibility'] = $enum('layout', 'Visibility (hidden keeps the space).', ['visible', 'hidden', 'collapse'], ['inh' => true]);
		$p['overflow'] = $enum('layout', 'Overflow handling (1–2 values: x y).', self::OVERFLOW, ['multi' => 2, 'initial' => 'visible']);
		$p['overflow-x'] = $enum('layout', 'Horizontal overflow (clip avoids horizontal scrolling without breaking sticky).', self::OVERFLOW);
		$p['overflow-y'] = $enum('layout', 'Vertical overflow.', self::OVERFLOW);
		$p['overflow-clip-margin'] = $len('layout', 'How far clipped content may paint outside.', ['pct' => false, 'kw' => self::BOX, 'max' => 2]);
		$p['content-visibility'] = $enum('layout', 'Skip rendering of off-screen content (auto) for speed.', ['visible', 'auto', 'hidden']);
		$p['contain'] = $enum('container', 'Containment.', ['none', 'strict', 'content', 'size', 'inline-size', 'layout', 'style', 'paint'], ['multi' => 4]);
		$p['container'] = $gen('container', 'Container shorthand: name / type.');
		$p['container-type'] = $enum('container', 'Makes the element a query container.', ['normal', 'size', 'inline-size', 'scroll-state'], ['multi' => 2]);
		$p['container-name'] = $gen('container', 'Container names for @container rules.');

		// flex and alignment
		$p['flex'] = $gen('flex', 'Flex shorthand: grow shrink basis.', ['kw' => ['none', 'auto'], 'ex' => '1 1 18rem']);
		$p['flex-direction'] = $enum('flex', 'Main axis direction.', ['row', 'row-reverse', 'column', 'column-reverse'], ['initial' => 'row']);
		$p['flex-wrap'] = $enum('flex', 'Wrapping of flex items.', ['nowrap', 'wrap', 'wrap-reverse'], ['initial' => 'nowrap']);
		$p['flex-flow'] = $enum('flex', 'Direction and wrapping.', ['row', 'row-reverse', 'column', 'column-reverse', 'nowrap', 'wrap', 'wrap-reverse'], ['multi' => 2]);
		$p['flex-grow'] = ['flex', 'number', ['min' => 0, 'initial' => '0', 'd' => 'Growth factor.']];
		$p['flex-shrink'] = ['flex', 'number', ['min' => 0, 'initial' => '1', 'd' => 'Shrink factor.']];
		$p['flex-basis'] = $len('flex', 'Initial main size.', ['kw' => ['auto', 'content', 'min-content', 'max-content', 'fit-content'], 'initial' => 'auto']);
		$p['order'] = ['flex', 'number', ['int' => true, 'initial' => '0', 'd' => 'Order of the element among flex/grid siblings (visual order; keep DOM order logical for keyboard users).']];
		foreach (['justify-content' => 'Distribution along the main/inline axis.', 'justify-items' => 'Default inline alignment of items.', 'justify-self' => 'Inline alignment of this item.', 'align-content' => 'Distribution of lines along the cross/block axis.', 'align-items' => 'Cross-axis alignment of items.', 'align-self' => 'Cross-axis alignment of this item.', 'place-content' => 'align-content and justify-content.', 'place-items' => 'align-items and justify-items.', 'place-self' => 'align-self and justify-self.'] as $k => $d) {
			$p[$k] = $enum('flex', $d, self::ALIGN, ['multi' => str_starts_with($k, 'place') ? 4 : 3]);
		}
		$p['gap'] = $len('flex', 'Gap between flex/grid items: row-gap column-gap.', ['max' => 2, 'kw' => ['normal'], 'initial' => 'normal', 'ex' => 'clamp(1rem, 3vw, 2rem)']);
		$p['row-gap'] = $len('flex', 'Gap between rows.', ['kw' => ['normal']]);
		$p['column-gap'] = $len('flex', 'Gap between columns.', ['kw' => ['normal']]);

		// grid
		$p['grid'] = $gen('grid', 'Grid shorthand.', ['strings' => true]);
		$p['grid-template'] = $gen('grid', 'Rows, columns and areas.', ['strings' => true]);
		$p['grid-template-columns'] = $gen('grid', 'Column tracks (number of columns): repeat(3, 1fr), repeat(auto-fit, minmax(16rem, 1fr)), [line names].', ['kw' => ['none', 'subgrid', 'masonry'], 'ex' => 'repeat(auto-fit, minmax(min(100%, 18rem), 1fr))']);
		$p['grid-template-rows'] = $gen('grid', 'Row tracks.', ['kw' => ['none', 'subgrid', 'masonry']]);
		$p['grid-template-areas'] = $gen('grid', 'Named areas: "head head" "side main".', ['strings' => true, 'kw' => ['none']]);
		$p['grid-auto-columns'] = $gen('grid', 'Size of implicit columns.');
		$p['grid-auto-rows'] = $gen('grid', 'Size of implicit rows.');
		$p['grid-auto-flow'] = $enum('grid', 'Auto-placement algorithm.', ['row', 'column', 'dense'], ['multi' => 2]);
		foreach (['grid-area' => 'Item placement: area name or row-start / column-start / row-end / column-end.', 'grid-column' => 'Column placement: start / end, span N.', 'grid-row' => 'Row placement: start / end, span N.', 'grid-column-start' => 'Column start line.', 'grid-column-end' => 'Column end line.', 'grid-row-start' => 'Row start line.', 'grid-row-end' => 'Row end line.'] as $k => $d) {
			$p[$k] = $gen('grid', $d, ['ex' => $k === 'grid-column' ? '1 / -1' : null]);
		}

		// columns
		$p['columns'] = $gen('columns', 'Multi-column shorthand: width count.');
		$p['column-count'] = ['columns', 'number', ['min' => 1, 'int' => true, 'kw' => ['auto'], 'd' => 'Number of text columns.']];
		$p['column-width'] = $len('columns', 'Ideal column width.', ['kw' => ['auto'], 'pct' => false]);
		$p['column-rule'] = $gen('columns', 'Rule between columns: width style color.');
		$p['column-span'] = $enum('columns', 'Spanning all columns.', ['none', 'all']);
		$p['column-fill'] = $enum('columns', 'Balancing of columns.', ['auto', 'balance', 'balance-all']);
		$p['break-inside'] = $enum('columns', 'Breaks inside the element (columns, print).', ['auto', 'avoid', 'avoid-page', 'avoid-column', 'avoid-region']);

		// borders
		$p['border'] = $gen('border', 'Border shorthand: width style color.', ['ex' => '1px solid var(--line)']);
		foreach (['top', 'right', 'bottom', 'left', 'inline', 'block', 'inline-start', 'inline-end', 'block-start', 'block-end'] as $side) {
			$p["border-{$side}"] = $gen('border', "Border shorthand, {$side}.");
			$p["border-{$side}-width"] = $len('border', "Border width, {$side}.", ['kw' => self::BWIDTH, 'pct' => false, 'max' => in_array($side, ['inline', 'block'], true) ? 2 : 1]);
			$p["border-{$side}-style"] = $enum('border', "Border style, {$side}.", self::BSTYLE, ['multi' => in_array($side, ['inline', 'block'], true) ? 2 : 1]);
			$p["border-{$side}-color"] = $color('border', "Border color, {$side}.", ['max' => in_array($side, ['inline', 'block'], true) ? 2 : 1]);
		}
		$p['border-width'] = $len('border', 'Border widths: 1–4 values.', ['max' => 4, 'kw' => self::BWIDTH, 'pct' => false, 'initial' => 'medium']);
		$p['border-style'] = $enum('border', 'Border styles: 1–4 values.', self::BSTYLE, ['multi' => 4, 'initial' => 'none']);
		$p['border-color'] = $color('border', 'Border colors: 1–4 values.', ['max' => 4, 'initial' => 'currentcolor']);
		$p['border-radius'] = $len('border', 'Corner radii: 1–4 values, elliptic radii after "/".', ['max' => 4, 'slash' => true, 'initial' => '0', 'ex' => 'clamp(8px, 2vw, 24px)']);
		foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left', 'start-start', 'start-end', 'end-start', 'end-end'] as $corner) {
			$p["border-{$corner}-radius"] = $len('border', "Corner radius, {$corner} (1–2 values).", ['max' => 2]);
		}
		$p['border-image'] = $gen('border', 'Border image (site media or gradient).');
		$p['border-image-source'] = ['border', 'image', ['d' => 'Border image source.']];
		$p['border-image-slice'] = $gen('border', 'Border image slicing.');
		$p['border-image-width'] = $gen('border', 'Border image width.');
		$p['border-image-outset'] = $gen('border', 'Border image outset.');
		$p['border-image-repeat'] = $enum('border', 'Border image repetition.', ['stretch', 'repeat', 'round', 'space'], ['multi' => 2]);
		$p['outline'] = $gen('border', 'Outline shorthand (focus indication): width style color.', ['ex' => '2px solid var(--focus)']);
		$p['outline-width'] = $len('border', 'Outline width.', ['kw' => self::BWIDTH, 'pct' => false]);
		$p['outline-style'] = $enum('border', 'Outline style.', [...self::BSTYLE, 'auto']);
		$p['outline-color'] = $color('border', 'Outline color.', ['kw' => ['auto']]);
		$p['outline-offset'] = $len('border', 'Outline offset.', ['neg' => true, 'pct' => false]);

		// effects
		$p['box-shadow'] = $gen('effects', 'Shadows: [inset] x y blur spread color, comma-separated.', ['kw' => ['none'], 'ex' => '0 10px 30px -10px #0004']);
		$p['filter'] = $gen('effects', 'Filters: blur(), brightness(), contrast(), drop-shadow(), grayscale(), hue-rotate(), invert(), opacity(), saturate(), sepia(); url(#id) of an inline SVG filter.', ['kw' => ['none']]);
		$p['backdrop-filter'] = $gen('effects', 'Filters applied behind the element (frosted glass).', ['kw' => ['none'], 'ex' => 'blur(12px) saturate(1.4)']);
		$p['-webkit-backdrop-filter'] = $gen('effects', 'Prefixed backdrop-filter (Safari).', ['kw' => ['none']]);
		$p['mix-blend-mode'] = $enum('effects', 'Blending of the element with what is behind it.', self::BLEND);
		$p['clip-path'] = $gen('effects', 'Clipping shape: inset(), circle(), ellipse(), polygon(), path(), url(#id).', ['strings' => true, 'kw' => ['none']]);
		$p['mask'] = $gen('effects', 'Mask shorthand (site media or gradient).');
		$p['mask-image'] = ['effects', 'image', ['d' => 'Mask image (site media or gradient).']];
		$p['-webkit-mask-image'] = ['effects', 'image', ['d' => 'Prefixed mask-image.']];
		foreach (['mask-size', 'mask-position', 'mask-repeat', 'mask-mode', 'mask-origin', 'mask-clip', 'mask-composite', '-webkit-mask-size', '-webkit-mask-position', '-webkit-mask-repeat'] as $k) {
			$p[$k] = $gen('effects', 'Mask layer setting.');
		}
		$p['will-change'] = $gen('effects', 'Hint of properties that will animate (use sparingly).', ['kw' => ['auto', 'transform', 'opacity', 'scroll-position', 'contents']]);

		// transform
		$p['transform'] = $gen('transform', 'Transforms: translate(), rotate(), scale(), skew(), matrix(), perspective().', ['kw' => ['none'], 'ex' => 'translateY(-4px) scale(1.02)']);
		$p['transform-origin'] = $gen('transform', 'Origin of transforms.');
		$p['transform-style'] = $enum('transform', '3D rendering of children.', ['flat', 'preserve-3d']);
		$p['transform-box'] = $enum('transform', 'Reference box of transforms.', ['content-box', 'border-box', 'fill-box', 'stroke-box', 'view-box']);
		$p['translate'] = $len('transform', 'Translation (1–3 values).', ['max' => 3, 'neg' => true, 'kw' => ['none']]);
		$p['rotate'] = $gen('transform', 'Rotation: angle or axis angle.', ['kw' => ['none']]);
		$p['scale'] = $gen('transform', 'Scaling (1–3 numbers or percentages).', ['kw' => ['none']]);
		$p['perspective'] = $len('transform', 'Perspective distance for 3D children.', ['kw' => ['none'], 'pct' => false]);
		$p['perspective-origin'] = $gen('transform', 'Vanishing point.');
		$p['backface-visibility'] = $enum('transform', 'Visibility of the back face.', ['visible', 'hidden']);
		$p['-webkit-backface-visibility'] = $enum('transform', 'Prefixed backface-visibility.', ['visible', 'hidden']);

		// animation and transitions
		$p['animation'] = $gen('animation', 'Animation shorthand: name (from styles.keyframes) duration timing delay count direction fill state.', ['ex' => 'fade-in .4s ease-out both']);
		$p['animation-name'] = $gen('animation', 'Keyframes names from styles.keyframes (bound to the landing).', ['kw' => ['none']]);
		$p['animation-duration'] = ['animation', 'time', ['kw' => ['auto'], 'd' => 'Duration(s).']];
		$p['animation-delay'] = ['animation', 'time', ['neg' => true, 'd' => 'Delay(s).']];
		$p['animation-timing-function'] = $gen('animation', 'Easing: ease, linear, ease-in-out, cubic-bezier(), steps(), linear().');
		$p['animation-iteration-count'] = $gen('animation', 'Number of repetitions or infinite.', ['kw' => ['infinite']]);
		$p['animation-direction'] = $enum('animation', 'Direction.', ['normal', 'reverse', 'alternate', 'alternate-reverse'], ['list' => true]);
		$p['animation-fill-mode'] = $enum('animation', 'Fill mode.', ['none', 'forwards', 'backwards', 'both'], ['list' => true]);
		$p['animation-play-state'] = $enum('animation', 'Running or paused.', ['running', 'paused'], ['list' => true]);
		$p['animation-composition'] = $enum('animation', 'Composition with the underlying value.', ['replace', 'add', 'accumulate'], ['list' => true]);
		$p['animation-timeline'] = $gen('animation', 'Scroll/view driven animation timeline: auto, scroll(), view().', ['kw' => ['auto', 'none']]);
		$p['animation-range'] = $gen('animation', 'Range of a scroll-driven animation.');
		$p['transition'] = $gen('animation', 'Transition shorthand: property duration timing delay.', ['ex' => 'transform .2s ease, box-shadow .2s ease']);
		$p['transition-property'] = $gen('animation', 'Transitioned properties.', ['kw' => ['all', 'none']]);
		$p['transition-duration'] = ['animation', 'time', ['d' => 'Transition duration(s).']];
		$p['transition-delay'] = ['animation', 'time', ['neg' => true, 'd' => 'Transition delay(s).']];
		$p['transition-timing-function'] = $gen('animation', 'Transition easing.');
		$p['transition-behavior'] = $enum('animation', 'Allow discrete transitions (display, content-visibility).', ['normal', 'allow-discrete'], ['list' => true]);

		// interaction
		$p['cursor'] = $gen('interaction', 'Mouse cursor.', ['kw' => self::CURSOR, 'ex' => 'pointer']);
		$p['pointer-events'] = $enum('interaction', 'Whether the element receives pointer events.', ['auto', 'none', 'visiblepainted', 'visiblefill', 'visiblestroke', 'visible', 'painted', 'fill', 'stroke', 'all'], ['inh' => true]);
		$p['touch-action'] = $enum('interaction', 'Allowed touch gestures.', ['auto', 'none', 'pan-x', 'pan-y', 'pan-left', 'pan-right', 'pan-up', 'pan-down', 'pinch-zoom', 'manipulation'], ['multi' => 3]);
		$p['user-select'] = $enum('interaction', 'Text selection.', ['auto', 'text', 'none', 'contain', 'all']);
		$p['-webkit-user-select'] = $enum('interaction', 'Prefixed user-select (Safari).', ['auto', 'text', 'none', 'all']);
		$p['resize'] = $enum('interaction', 'User resizing.', ['none', 'both', 'horizontal', 'vertical', 'block', 'inline']);
		$p['appearance'] = $enum('interaction', 'Native appearance of form controls.', ['none', 'auto', 'menulist-button', 'textfield']);
		$p['-webkit-appearance'] = $enum('interaction', 'Prefixed appearance.', ['none', 'auto', 'menulist-button', 'textfield']);
		$p['-webkit-tap-highlight-color'] = $color('interaction', 'Tap highlight on mobile.');
		$p['field-sizing'] = $enum('interaction', 'Form fields sized by content.', ['fixed', 'content']);
		$p['interpolate-size'] = $enum('animation', 'Allow animating to auto sizes.', ['numeric-only', 'allow-keywords'], ['inh' => true]);

		// scroll
		$p['scroll-behavior'] = $enum('scroll', 'Smooth scrolling for anchors (disabled automatically for reduced motion).', ['auto', 'smooth']);
		foreach (['scroll-margin', 'scroll-padding'] as $k) {
			$p[$k] = $len('scroll', $k === 'scroll-margin' ? 'Space kept around the element when scrolled to (sticky headers).' : 'Inset of the snap/scroll area.', ['max' => 4, 'kw' => $k === 'scroll-padding' ? ['auto'] : [], 'pct' => $k === 'scroll-padding']);
			foreach (['top', 'right', 'bottom', 'left', 'inline', 'block', 'inline-start', 'inline-end', 'block-start', 'block-end'] as $side) {
				$p["{$k}-{$side}"] = $len('scroll', "{$k}, {$side}.", ['max' => in_array($side, ['inline', 'block'], true) ? 2 : 1, 'kw' => $k === 'scroll-padding' ? ['auto'] : [], 'pct' => $k === 'scroll-padding']);
			}
		}
		$p['scroll-snap-type'] = $enum('scroll', 'Scroll snapping of a container (sliders).', ['none', 'x', 'y', 'block', 'inline', 'both', 'mandatory', 'proximity'], ['multi' => 2]);
		$p['scroll-snap-align'] = $enum('scroll', 'Snap position of a child.', ['none', 'start', 'end', 'center'], ['multi' => 2]);
		$p['scroll-snap-stop'] = $enum('scroll', 'Whether snapping may skip the element.', ['normal', 'always']);
		$p['overscroll-behavior'] = $enum('scroll', 'Scroll chaining.', ['auto', 'contain', 'none'], ['multi' => 2]);
		$p['overscroll-behavior-x'] = $enum('scroll', 'Horizontal scroll chaining.', ['auto', 'contain', 'none']);
		$p['overscroll-behavior-y'] = $enum('scroll', 'Vertical scroll chaining.', ['auto', 'contain', 'none']);
		$p['scrollbar-width'] = $enum('scroll', 'Scrollbar width.', ['auto', 'thin', 'none']);
		$p['scrollbar-color'] = $gen('scroll', 'Scrollbar colors: thumb track.', ['kw' => ['auto']]);
		$p['scrollbar-gutter'] = $enum('scroll', 'Reserved scrollbar space.', ['auto', 'stable', 'both-edges'], ['multi' => 2]);

		// lists, counters, content
		$p['list-style'] = $gen('list', 'List marker shorthand.', ['strings' => true]);
		$p['list-style-type'] = $gen('list', 'Marker type: disc, decimal, none, "→ ".', ['strings' => true, 'kw' => ['disc', 'circle', 'square', 'decimal', 'decimal-leading-zero', 'lower-roman', 'upper-roman', 'lower-alpha', 'upper-alpha', 'lower-latin', 'upper-latin', 'cyrillic-lower', 'none'], 'inh' => true]);
		$p['list-style-position'] = $enum('list', 'Marker position.', ['inside', 'outside'], ['inh' => true]);
		$p['list-style-image'] = ['list', 'image', ['d' => 'Marker image (site media).', 'inh' => true]];
		$p['counter-reset'] = $gen('list', 'Reset counters: name [value].', ['kw' => ['none']]);
		$p['counter-increment'] = $gen('list', 'Increment counters: name [value].', ['kw' => ['none']]);
		$p['counter-set'] = $gen('list', 'Set counters: name [value].', ['kw' => ['none']]);
		$p['content'] = ['list', 'content', ['d' => 'Generated content of ::before/::after/::marker: strings, counter(), attr(); "" for decorative pseudo-elements.', 'ex' => '"→"']];

		// tables
		$p['border-collapse'] = $enum('table', 'Collapsing of table borders.', ['separate', 'collapse'], ['inh' => true]);
		$p['border-spacing'] = $len('table', 'Spacing between table cells (1–2 values).', ['max' => 2, 'pct' => false, 'inh' => true]);
		$p['table-layout'] = $enum('table', 'Table layout algorithm.', ['auto', 'fixed']);
		$p['caption-side'] = $enum('table', 'Caption position.', ['top', 'bottom'], ['inh' => true]);
		$p['empty-cells'] = $enum('table', 'Borders of empty cells.', ['show', 'hide'], ['inh' => true]);

		ksort($p);
		return $p;
	}
}
