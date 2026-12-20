<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\CalcRuleValueList;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Color;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\CSSFunction;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\CSSString;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\LineName;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Size;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\URL;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Value;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\ValueList;

/**
 * Checks one CSS declaration value of an allowed property (PropertyCatalog) and serializes it
 * canonically.
 *
 * Every value goes through: UTF-8 and length check → sabberworm/php-css-parser (CssParser: comments
 * removed, escapes decoded, brackets balanced, ";", "{", "}" refused) → safety walk over the library's
 * value tree (allow-listed functions, url() only to site media, strings only where the property takes
 * strings, known units, identifiers without escaped characters) → property kind check (lengths,
 * colors, numbers, keywords, times, images, font families, generated content) → rendering by the
 * library (CssParser::render).
 *
 * Values in the document may also be: a number (unitless numbers, 0), {"attachment": id, "size"?}
 * and lists of strings/attachments for image properties, and — before the Resolver substitutes
 * variables — strings with {{var.x}} or {"$var": "x"} (accepted unchecked only with
 * placeholders => true; the Resolver re-validates the substituted value through validate()).
 *
 * Extension point for the Resolver (A2): validate($property, $value) → null | error item (path null),
 * also as the WordPress filter "trl_style_value_error".
 */
final class CssValueValidator
{
	public const MAX_VALUE_BYTES = 4000;

	public const FUNCTIONS = [
		'calc', 'min', 'max', 'clamp', 'round', 'mod', 'rem', 'abs', 'sign', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'pow', 'sqrt', 'hypot', 'log', 'exp', 'calc-size',
		'var', 'env', 'attr',
		'rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix', 'light-dark', 'contrast-color',
		'linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient', '-webkit-linear-gradient', '-webkit-radial-gradient',
		'url', 'image-set', '-webkit-image-set', 'type',
		'matrix', 'matrix3d', 'translate', 'translatex', 'translatey', 'translatez', 'translate3d', 'scale', 'scalex', 'scaley', 'scalez', 'scale3d', 'rotate', 'rotatex', 'rotatey', 'rotatez', 'rotate3d', 'skew', 'skewx', 'skewy', 'perspective',
		'cubic-bezier', 'steps', 'linear',
		'blur', 'brightness', 'contrast', 'drop-shadow', 'grayscale', 'hue-rotate', 'invert', 'opacity', 'saturate', 'sepia',
		'repeat', 'minmax', 'fit-content',
		'counter', 'counters',
		'inset', 'circle', 'ellipse', 'polygon', 'path', 'rect', 'xywh',
		'scroll', 'view',
	];

	public const MATH = ['calc', 'min', 'max', 'clamp', 'round', 'mod', 'rem', 'abs', 'sign', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'pow', 'sqrt', 'hypot', 'log', 'exp', 'calc-size'];

	public const COLOR_FUNCTIONS = ['rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix', 'light-dark', 'contrast-color'];

	public const GRADIENTS = ['linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient', '-webkit-linear-gradient', '-webkit-radial-gradient'];

	public const ENV = ['safe-area-inset-top', 'safe-area-inset-right', 'safe-area-inset-bottom', 'safe-area-inset-left',
		'safe-area-max-inset-top', 'safe-area-max-inset-right', 'safe-area-max-inset-bottom', 'safe-area-max-inset-left',
		'keyboard-inset-top', 'keyboard-inset-right', 'keyboard-inset-bottom', 'keyboard-inset-left', 'keyboard-inset-width', 'keyboard-inset-height',
		'titlebar-area-x', 'titlebar-area-y', 'titlebar-area-width', 'titlebar-area-height'];

	/** Functions whose arguments may contain strings regardless of the property. */
	private const STRING_FUNCTIONS = ['attr', 'counter', 'counters', 'path', 'image-set', '-webkit-image-set', 'type'];

	public const NAMED_COLORS = ['aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond', 'blue', 'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate', 'coral', 'cornflowerblue', 'cornsilk', 'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen', 'darkgrey', 'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon', 'darkseagreen', 'darkslateblue', 'darkslategray', 'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey', 'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite', 'gold', 'goldenrod', 'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo', 'ivory', 'khaki', 'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue', 'lightcoral', 'lightcyan', 'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey', 'lightpink', 'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray', 'lightslategrey', 'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen', 'magenta', 'maroon', 'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple', 'mediumseagreen', 'mediumslateblue', 'mediumspringgreen', 'mediumturquoise', 'mediumvioletred', 'midnightblue', 'mintcream', 'mistyrose', 'moccasin', 'navajowhite', 'navy', 'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod', 'palegreen', 'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue', 'purple', 'rebeccapurple', 'red', 'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell', 'sienna', 'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen', 'steelblue', 'tan', 'teal', 'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke', 'yellow', 'yellowgreen'];

	public const SPECIAL_COLORS = ['transparent', 'currentcolor', 'canvas', 'canvastext', 'linktext', 'visitedtext', 'activetext', 'buttonface', 'buttontext', 'buttonborder', 'field', 'fieldtext', 'highlight', 'highlighttext', 'selecteditem', 'selecteditemtext', 'mark', 'marktext', 'graytext', 'accentcolor', 'accentcolortext'];

	public const MATH_IDENTS = ['e', 'pi', 'infinity', '-infinity', 'nan', 'nearest', 'up', 'down', 'to-zero', 'size', 'auto', 'min-content', 'max-content', 'fit-content', 'content'];

	/** An identifier as the library leaves it: escapes decoded, a non-name character would stay "\"-escaped. */
	private const IDENT = '/^(?:--|-?[A-Za-z_\x{80}-\x{10FFFF}])[A-Za-z0-9_\x{80}-\x{10FFFF}-]*$/uD';

	private readonly UrlPolicy $urls;

	/** @var array<string, string> */
	private array $keyframes = [];

	/** @var list<int> */
	private array $mediaIds = [];

	/** @var list<string> */
	private array $families = [];

	private string $property = '';

	/** Depth of image-set() around the node being walked: var() inside is refused at any depth. */
	private int $imageSet = 0;

	public function __construct(?UrlPolicy $urls = null)
	{
		$this->urls = $urls ?? new UrlPolicy();
	}

	public function urls(): UrlPolicy
	{
		return $this->urls;
	}

	/**
	 * Extension point for the Resolver: re-check a value after variable substitution.
	 * Null — valid; otherwise an error item (Errors::item, path null — the caller sets it).
	 * Media objects are checked structurally (their URLs are resolved at render).
	 */
	public function validate(string $property, mixed $value): ?array
	{
		$r = $this->compile($property, $value, ['placeholders' => false]);
		if ($r['ok']) {
			return null;
		}
		return $this->errorItem($r, null);
	}

	/** Error item from a failed compile() result. */
	public function errorItem(array $r, ?string $path, ?string $entityId = null): array
	{
		$item = Errors::item('trl_style_invalid_value', $r['message'], $path, $entityId, $r['reason'], $r['allowed'] ?? null);
		if (isset($r['offset'])) {
			$item['position'] = ['offset' => $r['offset']];
		}
		return $item;
	}

	/**
	 * @param array{placeholders?:bool, media?:?callable, keyframes?:array<string,string>} $opt
	 *        placeholders — accept {{…}}/$var values unchecked (save time); media — fn(int $id, ?string $size): ?string URL,
	 *        absent — attachments are checked only structurally; keyframes — agent name → scoped name
	 * @return array{ok:true, css:?string, important:bool, placeholder:bool, media:list<int>, families:list<string>}
	 *       | array{ok:false, reason:string, message:string, allowed:?array, offset?:int}
	 */
	public function compile(string $property, mixed $value, array $opt = []): array
	{
		$custom = PropertyCatalog::isCustomProperty($property);
		$spec = $custom ? null : PropertyCatalog::get($property);
		if (!$custom && $spec === null) {
			return self::fail('unknown_property', "Property \"{$property}\" is not in the allowed list (see GET /registry/styles); custom properties start with \"--\".");
		}
		$this->property = $custom ? $property : strtolower($property);
		$this->keyframes = $opt['keyframes'] ?? [];
		$this->mediaIds = [];
		$this->families = [];
		$placeholders = (bool) ($opt['placeholders'] ?? false);
		$media = $opt['media'] ?? null;

		if (is_array($value) && array_key_exists('$var', $value)) {
			return $placeholders ? self::placeholder() : self::fail('unresolved_variable', 'A {"$var": …} reference was not substituted.');
		}
		if (is_array($value)) {
			if ($spec === null || $spec['kind'] !== 'image') {
				return self::fail('bad_type', 'Value must be a string or a number' . ($spec === null ? '.' : '; media objects are allowed only for image properties (background-image, mask-image, list-style-image, border-image-source).'));
			}
			$built = $this->imageFromStructure($value, $media, $placeholders);
			if (!$built['ok']) {
				return $built;
			}
			if ($built['css'] === null) {
				return ['media' => $this->mediaIds] + self::placeholder();
			}
			$value = $built['css'];
		}
		if (is_bool($value) || $value === null) {
			return self::fail('bad_type', 'Value must be a string or a number.');
		}
		if (is_int($value) || is_float($value)) {
			if (is_float($value) && !is_finite($value)) {
				return self::fail('bad_number', 'Not a finite number.');
			}
			$value = self::numberString($value);
		}
		if (!is_string($value)) {
			return self::fail('bad_type', 'Value must be a string or a number.');
		}
		if (str_contains($value, '{{')) {
			return $placeholders ? self::placeholder() : self::fail('unresolved_variable', 'A {{…}} placeholder was not substituted.');
		}
		if (!mb_check_encoding($value, 'UTF-8')) {
			return self::fail('bad_encoding', 'Value is not valid UTF-8.');
		}
		if (strlen($value) > self::MAX_VALUE_BYTES) {
			return self::fail('too_long', 'Value is longer than ' . self::MAX_VALUE_BYTES . ' bytes.');
		}
		if (trim($value) === '') {
			return self::fail('empty', 'Empty value.');
		}
		$mediaIds = $this->mediaIds;
		$value = CssParser::preprocess($value);
		try {
			[$tree, $important] = CssParser::value($value);
		} catch (CssError $e) {
			return self::fail($e->reason, $e->getMessage(), $e->allowed);
		}
		if (self::rawLineBreakInString($value, $tree)) {
			return self::fail('bad_string', 'A line break inside a string: close the string or write the line break as \\A.');
		}
		$r = $this->compileTree($tree, $important, $spec, $custom);
		if ($r['ok']) {
			$r['media'] = $mediaIds;
		}
		return $r;
	}

	/**
	 * Same as compile() for a value already parsed by the library (custom CSS declarations).
	 *
	 * @param Value|string $value the library's value tree
	 */
	public function compileParsed(string $property, Value|string $value, bool $important = false, array $opt = []): array
	{
		$custom = PropertyCatalog::isCustomProperty($property);
		$spec = $custom ? null : PropertyCatalog::get($property);
		if (!$custom && $spec === null) {
			return self::fail('unknown_property', "Property \"{$property}\" is not in the allowed list (see GET /registry/styles).");
		}
		$this->property = $custom ? $property : strtolower($property);
		$this->keyframes = $opt['keyframes'] ?? [];
		$this->mediaIds = [];
		$this->families = [];
		return $this->compileTree($value, $important, $spec, $custom);
	}

	private function compileTree(Value|string $tree, bool $important, ?array $spec, bool $custom): array
	{
		try {
			$tree = $this->walk($tree, $custom || $this->stringsAllowed($spec), 0, null);
			$items = self::items($tree);
			$isGlobal = count($items) === 1 && self::isKeyword($items[0], ...PropertyCatalog::GLOBAL_KEYWORDS);
			if (!$custom && !$isGlobal && $spec !== null) {
				$this->checkKind($items, $spec);
			}
			if (in_array($this->property, ['animation', 'animation-name'], true) && $this->keyframes !== []) {
				$tree = $this->renameKeyframes($tree);
			}
			self::prepareStrings($tree);
			return [
				'ok' => true,
				'css' => CssParser::render($tree),
				'important' => $important,
				'placeholder' => false,
				'media' => $this->mediaIds,
				'families' => $this->families,
			];
		} catch (CssError $e) {
			return self::fail($e->reason, $e->getMessage(), $e->allowed, $e->offset);
		}
	}

	// ------------------------------------------------------------------ safety walk

	/**
	 * Checks a node of the library's value tree; returns it with url() rewritten to canonical media paths.
	 *
	 * @param Value|string $node
	 * @return Value|string
	 */
	private function walk(mixed $node, bool $strings, int $depth, ?string $fn): mixed
	{
		if ($depth > 32) {
			throw new CssError('too_deep', 'Too deeply nested value.');
		}
		if (is_string($node)) {
			// identifiers, operators of math and slash-separated values, parentheses of calc()
			if (in_array($node, ['/', '+', '-', '*', '(', ')'], true) || preg_match(self::IDENT, $node) === 1) {
				return $node;
			}
			throw new CssError('bad_token', 'Not allowed in a value: "' . $node . '".');
		}
		if ($node instanceof CSSFunction) {
			return $this->walkFunction($node, $strings, $depth);
		}
		if ($node instanceof LineName) {
			foreach ($node->getListComponents() as $c) {
				if (!is_string($c) || preg_match(self::IDENT, $c) !== 1) {
					throw new CssError('bad_token', 'Grid line names are identifiers: [name other-name].');
				}
			}
			return $node;
		}
		if ($node instanceof ValueList) {
			if (!in_array($node->getListSeparator(), [' ', ',', '/'], true)) {
				throw new CssError('bad_token', 'Character "' . $node->getListSeparator() . '" is not allowed in a value.');
			}
			$node->setListComponents(array_map(fn ($c) => $this->walk($c, $strings, $depth + 1, $fn), array_values($node->getListComponents())));
			return $node;
		}
		if ($node instanceof Size) {
			$unit = $node->getUnit();
			if ($unit !== null && $unit !== '%' && !in_array(strtolower($unit), [...PropertyCatalog::LENGTH_UNITS, ...PropertyCatalog::ANGLE_UNITS, ...PropertyCatalog::TIME_UNITS, ...PropertyCatalog::RESOLUTION_UNITS, ...PropertyCatalog::FLEX_UNITS], true)) {
				throw new CssError('unknown_unit', "Unknown unit \"{$unit}\".");
			}
			if (!is_finite($node->getSize())) {
				throw new CssError('bad_number', 'Not a finite number.');
			}
			return $node;
		}
		if ($node instanceof URL) {
			return $this->url($node->getURL()->getString());
		}
		if ($node instanceof CSSString) {
			if (!$strings && ($fn === null || !in_array($fn, self::STRING_FUNCTIONS, true))) {
				throw new CssError('string_not_allowed', "Strings are not allowed in \"{$this->property}\".");
			}
			if ($fn === 'image-set' || $fn === '-webkit-image-set') {
				return $this->url($node->getString());
			}
			if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $node->getString())) {
				throw new CssError('bad_string', 'Control characters are not allowed in strings.');
			}
			return $node;
		}
		throw new CssError('bad_token', 'Not allowed in a value.');
	}

	private function walkFunction(CSSFunction $f, bool $strings, int $depth): CSSFunction
	{
		$name = strtolower($f->getName());
		if (!in_array($name, self::FUNCTIONS, true)) {
			throw new CssError('forbidden_function', "Function \"{$f->getName()}()\" is not allowed.", self::FUNCTIONS);
		}
		$args = self::args($f);
		if ($name === 'var' && $this->imageSet > 0) {
			// a string from a custom property would become an image URL without the media check
			throw new CssError('var_in_image_set', 'var() is not allowed inside image-set(): give url() of site media.');
		}
		if ($name === 'var') {
			if (count($args) < 1 || !is_string($args[0]) || !PropertyCatalog::isCustomProperty($args[0]) || (isset($args[1]) && $args[1] !== ',')) {
				throw new CssError('bad_var', 'var() needs a custom property name: var(--name[, fallback]).');
			}
		} elseif ($name === 'env') {
			if (count($args) < 1 || !self::isKeyword($args[0], ...self::ENV)) {
				throw new CssError('bad_env', 'env() supports only safe-area-inset-*, keyboard-inset-* and titlebar-area-* variables.', self::ENV);
			}
		} elseif ($name === 'attr' && $this->property !== 'content' && !PropertyCatalog::isCustomProperty($this->property)) {
			throw new CssError('forbidden_function', 'attr() is allowed only in "content".');
		} elseif (in_array($name, self::MATH, true)) {
			$this->checkMath($args);
		}
		if ($f instanceof Color) {
			// components keyed r, g, b, a: checked, not rebuilt (the library renders them by key)
			foreach ($f->getListComponents() as $c) {
				$this->walk($c, $strings, $depth + 1, $name);
			}
			return $f;
		}
		$set = $name === 'image-set' || $name === '-webkit-image-set';
		$this->imageSet += $set ? 1 : 0;
		try {
			$f->setListComponents(array_map(fn ($c) => $this->walk($c, $strings, $depth + 1, $name), array_values($f->getListComponents())));
		} finally {
			$this->imageSet -= $set ? 1 : 0;
		}
		return $f;
	}

	/** Inside math functions: numbers, dimensions, percentages, operators, parentheses, constants, nested functions. */
	private function checkMath(array $items): void
	{
		foreach ($items as $c) {
			if (is_string($c) && !in_array($c, ['/', '+', '-', '*', '(', ')', ','], true) && !self::isKeyword($c, ...self::MATH_IDENTS)) {
				throw new CssError('bad_math', "Identifier \"{$c}\" is not allowed inside a math function.", self::MATH_IDENTS);
			}
			if ($c instanceof CSSString || $c instanceof URL) {
				throw new CssError('bad_math', 'Strings are not allowed inside a math function.');
			}
		}
	}

	private function url(string $url): URL
	{
		$r = $this->urls->check($url);
		if (!$r['ok']) {
			throw new CssError($r['reason'], $r['message']);
		}
		return new URL(new CSSString($r['url']));
	}

	private function stringsAllowed(?array $spec): bool
	{
		if ($spec === null) {
			return true;
		}
		return in_array($spec['kind'], ['family', 'content'], true) || !empty($spec['options']['strings']);
	}

	/**
	 * Top-level items of a value in source order: the library groups a value into nested lists by
	 * separator ("a b, c d" → a, [b, c], d); here the lists are flattened back, "," and "/" kept as
	 * items, spaces dropped. Functions, strings, URLs, numbers stay single items.
	 *
	 * @return list<Value|string>
	 */
	private static function items(mixed $node): array
	{
		if (!$node instanceof ValueList || $node instanceof CSSFunction || $node instanceof LineName) {
			return [$node];
		}
		$sep = $node instanceof CalcRuleValueList ? ' ' : $node->getListSeparator();
		$out = [];
		foreach (array_values($node->getListComponents()) as $k => $c) {
			if ($k > 0 && ($sep === ',' || $sep === '/')) {
				$out[] = $sep;
			}
			array_push($out, ...self::items($c));
		}
		return $out;
	}

	/** Items of a function's arguments (see items()). @return list<Value|string> */
	private static function args(CSSFunction $f): array
	{
		$sep = $f->getListSeparator();
		$out = [];
		foreach (array_values($f->getListComponents()) as $k => $c) {
			if ($k > 0 && ($sep === ',' || $sep === '/')) {
				$out[] = $sep;
			}
			array_push($out, ...self::items($c));
		}
		return $out;
	}

	/** @param list<Value|string> $items @return list<list<Value|string>> */
	private static function splitCommas(array $items): array
	{
		$groups = [[]];
		foreach ($items as $c) {
			if ($c === ',') {
				$groups[] = [];
				continue;
			}
			$groups[count($groups) - 1][] = $c;
		}
		return $groups;
	}

	private static function isIdent(mixed $c): bool
	{
		return is_string($c) && preg_match(self::IDENT, $c) === 1;
	}

	/** An identifier that is one of $names (ASCII case-insensitive). */
	private static function isKeyword(mixed $c, string ...$names): bool
	{
		return self::isIdent($c) && in_array(strtolower($c), $names, true);
	}

	/** A function that is one of $names. */
	private static function isFunction(mixed $c, string ...$names): bool
	{
		return $c instanceof CSSFunction && in_array(strtolower($c->getName()), $names, true);
	}

	// ------------------------------------------------------------------ kinds

	/** @param list<Value|string> $items */
	private function checkKind(array $items, array $spec): void
	{
		$o = $spec['options'];
		match ($spec['kind']) {
			'length' => $this->checkLength($items, $o),
			'color' => $this->checkColorList($items, $o),
			'number' => $this->checkNumber($items, $o),
			'enum' => $this->checkEnum($items, $o),
			'time' => $this->checkTime($items, $o),
			'image' => $this->checkImage($items),
			'family' => $this->checkFamily($items),
			'content' => $this->checkContent($items),
			default => null,
		};
	}

	private function checkLength(array $items, array $o): void
	{
		$groups = [[]];
		foreach ($items as $c) {
			if ($c === '/') {
				if (empty($o['slash']) || count($groups) > 1) {
					throw new CssError('bad_value', "\"/\" is not allowed here in \"{$this->property}\".");
				}
				$groups[] = [];
				continue;
			}
			$groups[count($groups) - 1][] = $c;
		}
		$max = (int) ($o['max'] ?? 1);
		foreach ($groups as $g) {
			if ($g === []) {
				throw new CssError('empty', 'Missing value around "/".');
			}
			if (count($g) > $max) {
				throw new CssError('too_many_values', "\"{$this->property}\" takes " . ($max === 1 ? 'one value' : "1–{$max} values") . '.');
			}
			foreach ($g as $c) {
				$this->checkLengthItem($c, $o);
			}
		}
	}

	private function checkLengthItem(mixed $c, array $o): void
	{
		$kw = $o['kw'] ?? [];
		if ($c instanceof CSSFunction) {
			if (self::isFunction($c, ...self::MATH) || self::isFunction($c, 'var', 'env') || self::isFunction($c, ...($o['funcs'] ?? []))) {
				return;
			}
			throw new CssError('not_a_length', "Expected a length for \"{$this->property}\", got {$c->getName()}().", $kw === [] ? null : $kw);
		}
		if (self::isIdent($c)) {
			if (!self::isKeyword($c, ...$kw)) {
				throw new CssError('bad_keyword', "\"{$c}\" is not allowed in \"{$this->property}\".", $kw === [] ? null : $kw);
			}
			return;
		}
		if (!$c instanceof Size) {
			throw new CssError('not_a_length', "Expected a length for \"{$this->property}\".", $kw === [] ? null : $kw);
		}
		$unit = $c->getUnit();
		if ($unit === '%') {
			if (($o['pct'] ?? true) === false) {
				throw new CssError('not_a_length', "Percentages are not allowed in \"{$this->property}\".");
			}
		} elseif ($unit === null) {
			if ($c->getSize() != 0.0 && empty($o['num'])) {
				$n = CssParser::render($c);
				throw new CssError('unit_required', "Add a unit to {$n} (e.g. {$n}px or {$n}rem): only 0 may be written without a unit.");
			}
		} elseif (!in_array(strtolower($unit), PropertyCatalog::LENGTH_UNITS, true)) {
			throw new CssError('not_a_length', "\"{$unit}\" is not a length unit.", PropertyCatalog::LENGTH_UNITS);
		}
		if (empty($o['neg']) && $c->getSize() < 0) {
			throw new CssError('negative', "\"{$this->property}\" must not be negative.");
		}
	}

	private function checkColorList(array $items, array $o): void
	{
		$max = (int) ($o['max'] ?? 1);
		if (count($items) > $max) {
			throw new CssError('too_many_values', "\"{$this->property}\" takes " . ($max === 1 ? 'one color' : "1–{$max} colors") . '.');
		}
		foreach ($items as $c) {
			if (self::isKeyword($c, ...($o['kw'] ?? []))) {
				continue;
			}
			$this->checkColor($c);
		}
	}

	private function checkColor(mixed $c): void
	{
		if ($c instanceof CSSFunction) {
			if ($c instanceof Color || self::isFunction($c, ...self::COLOR_FUNCTIONS) || self::isFunction($c, 'var')) {
				return;
			}
			throw new CssError('bad_color', "Expected a color, got {$c->getName()}().");
		}
		if (self::isKeyword($c, ...self::NAMED_COLORS) || self::isKeyword($c, ...self::SPECIAL_COLORS)) {
			return;
		}
		throw new CssError('bad_color', 'Expected a color (#hex, named color, rgb()/hsl()/oklch()…, currentcolor, transparent, var()).');
	}

	/** True if a single value is a valid color (format css-color). */
	public function isColor(string $value): bool
	{
		$r = $this->compile('color', $value);
		return $r['ok'] && $r['css'] !== null;
	}

	private function checkNumber(array $items, array $o): void
	{
		if (count($items) !== 1) {
			throw new CssError('too_many_values', "\"{$this->property}\" takes one value.");
		}
		$c = $items[0];
		if ($c instanceof CSSFunction) {
			if (self::isFunction($c, ...self::MATH) || self::isFunction($c, 'var')) {
				return;
			}
			throw new CssError('not_a_number', "Expected a number for \"{$this->property}\".");
		}
		if (is_string($c)) {
			if (self::isKeyword($c, ...($o['kw'] ?? []))) {
				return;
			}
			throw new CssError('bad_keyword', "\"{$c}\" is not allowed in \"{$this->property}\".", ($o['kw'] ?? []) ?: null);
		}
		if (!$c instanceof Size || ($c->getUnit() !== null && ($c->getUnit() !== '%' || empty($o['pct'])))) {
			throw new CssError('not_a_number', "Expected a number for \"{$this->property}\"" . ($c instanceof Size ? ' (without a unit).' : '.'));
		}
		$v = $c->getSize();
		if ($c->getUnit() === '%') {
			$v /= 100;
		} elseif (!empty($o['int']) && floor($v) != $v) {
			throw new CssError('not_an_integer', "\"{$this->property}\" takes an integer.");
		}
		if (isset($o['min']) && $v < $o['min']) {
			throw new CssError('out_of_range', "\"{$this->property}\" must be ≥ {$o['min']}.");
		}
		if (isset($o['max']) && $v > $o['max']) {
			throw new CssError('out_of_range', "\"{$this->property}\" must be ≤ {$o['max']}.");
		}
	}

	private function checkEnum(array $items, array $o): void
	{
		$kw = [...($o['kw'] ?? []), ...($o['extra'] ?? [])];
		$groups = !empty($o['list']) ? self::splitCommas($items) : [$items];
		$multi = (int) ($o['multi'] ?? 1);
		foreach ($groups as $g) {
			if ($g === []) {
				throw new CssError('empty', 'Empty item in a list.');
			}
			if (count($g) > $multi) {
				throw new CssError('too_many_values', "\"{$this->property}\" takes " . ($multi === 1 ? 'one keyword' : "up to {$multi} keywords") . '.', $kw);
			}
			foreach ($g as $c) {
				if (self::isFunction($c, 'var')) {
					continue;
				}
				if (!self::isKeyword($c, ...$kw)) {
					throw new CssError('bad_keyword', "Not an allowed keyword for \"{$this->property}\".", $kw);
				}
			}
		}
	}

	private function checkTime(array $items, array $o): void
	{
		foreach (self::splitCommas($items) as $g) {
			if (count($g) !== 1) {
				throw new CssError('bad_time', "Expected a time like 200ms or .3s in \"{$this->property}\".");
			}
			$c = $g[0];
			if ($c instanceof CSSFunction) {
				if (self::isFunction($c, ...self::MATH) || self::isFunction($c, 'var')) {
					continue;
				}
				throw new CssError('bad_time', 'Expected a time.');
			}
			if (self::isKeyword($c, ...($o['kw'] ?? []))) {
				continue;
			}
			if (!$c instanceof Size || $c->getUnit() === null || !in_array(strtolower($c->getUnit()), PropertyCatalog::TIME_UNITS, true)) {
				throw new CssError('bad_time', "Expected a time with a unit (s or ms) in \"{$this->property}\".");
			}
			if (empty($o['neg']) && $c->getSize() < 0) {
				throw new CssError('negative', "\"{$this->property}\" must not be negative.");
			}
		}
	}

	private function checkImage(array $items): void
	{
		foreach (self::splitCommas($items) as $g) {
			if (count($g) !== 1) {
				throw new CssError('bad_image', 'Each image is one of: none, url() of site media, a gradient, image-set(), var().');
			}
			$c = $g[0];
			if ($c instanceof URL || self::isKeyword($c, 'none')) {
				continue;
			}
			if (self::isFunction($c, ...self::GRADIENTS) || self::isFunction($c, 'image-set', '-webkit-image-set', 'var')) {
				continue;
			}
			throw new CssError('bad_image', 'Expected an image: none, url() of site media, a gradient, image-set(), var().');
		}
	}

	private function checkFamily(array $items): void
	{
		foreach (self::splitCommas($items) as $g) {
			if ($g === []) {
				throw new CssError('empty', 'Empty font family in the list.');
			}
			if (count($g) === 1 && self::isFunction($g[0], 'var')) {
				continue;
			}
			if (count($g) === 1 && $g[0] instanceof CSSString) {
				$this->families[] = $g[0]->getString();
				continue;
			}
			$names = [];
			foreach ($g as $c) {
				if (!self::isIdent($c)) {
					throw new CssError('bad_family', 'A font family is a quoted name ("Open Sans") or unquoted words (Open Sans, sans-serif).');
				}
				$names[] = $c;
			}
			$this->families[] = implode(' ', $names);
		}
	}

	private function checkContent(array $items): void
	{
		$kw = ['none', 'normal', 'open-quote', 'close-quote', 'no-open-quote', 'no-close-quote'];
		foreach ($items as $c) {
			if ($c instanceof CSSString || $c === '/' || self::isKeyword($c, ...$kw) || self::isFunction($c, 'counter', 'counters', 'attr', 'var')) {
				continue;
			}
			throw new CssError('bad_content', 'content takes strings, counter(), counters(), attr(), quotes keywords, none or normal (no images or URLs).', $kw);
		}
	}

	/** Names from styles.keyframes → scoped names, in the top-level lists of the value (not inside functions). */
	private function renameKeyframes(mixed $node): mixed
	{
		if ((is_string($node) || $node instanceof CSSString) && isset($this->keyframes[$name = is_string($node) ? $node : $node->getString()])) {
			return $this->keyframes[$name];
		}
		if ($node instanceof ValueList && !$node instanceof CSSFunction && !$node instanceof LineName) {
			$node->setListComponents(array_map(fn ($c) => $this->renameKeyframes($c), array_values($node->getListComponents())));
		}
		return $node;
	}

	/** Strings of the tree prepared for the library's renderer (CssParser::stringContent). */
	private static function prepareStrings(mixed $node): void
	{
		if ($node instanceof CSSString) {
			$node->setString(CssParser::stringContent($node->getString()));
		} elseif ($node instanceof URL) {
			self::prepareStrings($node->getURL());
		} elseif ($node instanceof ValueList) {
			foreach ($node->getListComponents() as $c) {
				self::prepareStrings($c);
			}
		}
	}

	/**
	 * The library takes a raw line break inside a quoted string as part of the string (the browser
	 * ends the string there): more line breaks in the strings than "\A" escapes in the source.
	 */
	private static function rawLineBreakInString(string $source, mixed $tree): bool
	{
		$count = 0;
		$stack = [$tree];
		while ($stack !== []) {
			$n = array_pop($stack);
			if ($n instanceof CSSString) {
				$count += substr_count($n->getString(), "\n");
			} elseif ($n instanceof URL) {
				$stack[] = $n->getURL();
			} elseif ($n instanceof ValueList) {
				array_push($stack, ...array_values($n->getListComponents()));
			}
		}
		return $count > preg_match_all('/\\\\0*a(?![0-9a-f])/i', $source);
	}

	// ------------------------------------------------------------------ structured image values

	/**
	 * {"attachment": id, "size"?} or a list of strings/attachments → CSS text with url("…").
	 * css null — not resolvable now (no media resolver or a variable inside): checked structurally.
	 *
	 * @return array{ok:true, css:?string}|array{ok:false, reason:string, message:string, allowed:?array}
	 */
	private function imageFromStructure(array $value, ?callable $media, bool $placeholders): array
	{
		$items = array_is_list($value) ? $value : [$value];
		if ($items === []) {
			return self::fail('empty', 'Empty image list.');
		}
		$parts = [];
		$unresolved = false;
		$variable = false;
		foreach ($items as $k => $item) {
			if (is_string($item)) {
				if (str_contains($item, '{{')) {
					$variable = true;
					continue;
				}
				$parts[] = $item;
				continue;
			}
			if (is_array($item) && array_key_exists('$var', $item)) {
				$variable = true;
				continue;
			}
			if (!is_array($item) || !isset($item['attachment']) || !is_int($item['attachment']) || $item['attachment'] < 1) {
				return self::fail('bad_media_ref', "Item {$k}: an image is a CSS string or {\"attachment\": <attachment id>, \"size\"?: \"<size name>\"}.");
			}
			$extra = array_diff(array_keys($item), ['attachment', 'size']);
			if ($extra !== []) {
				return self::fail('bad_media_ref', "Item {$k}: unknown keys " . implode(', ', $extra) . ' (allowed: attachment, size).');
			}
			if (isset($item['size']) && (!is_string($item['size']) || !preg_match('/^[a-z0-9_-]{1,64}$/iD', $item['size']))) {
				return self::fail('bad_media_ref', "Item {$k}: size is an image size name (e.g. 1536, full).");
			}
			$this->mediaIds[] = $item['attachment'];
			if ($media === null) {
				$unresolved = true;
				continue;
			}
			$url = $media($item['attachment'], isset($item['size']) ? (string) $item['size'] : null);
			if (!is_string($url) || $url === '') {
				return self::fail('media_not_found', "Attachment {$item['attachment']} not found or has no file.");
			}
			$parts[] = 'url(' . CssParser::string($url) . ')';
		}
		if ($variable && !$placeholders) {
			return self::fail('unresolved_variable', 'A variable in the image list was not substituted.');
		}
		if ($variable || $unresolved) {
			// check the plain string parts now (compile() resets the collected ids — keep them)
			$ids = $this->mediaIds;
			foreach ($parts as $part) {
				$r = $this->compile($this->property, $part, ['placeholders' => false]);
				if (!$r['ok']) {
					return $r;
				}
			}
			$this->mediaIds = $ids;
			return ['ok' => true, 'css' => null];
		}
		return ['ok' => true, 'css' => implode(', ', $parts)];
	}

	// ------------------------------------------------------------------ helpers

	public static function numberString(int|float $v): string
	{
		if (is_int($v)) {
			return (string) $v;
		}
		$s = rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
		return ($s === '-0' || $s === '') ? '0' : $s;
	}

	/** @return array{ok:false, reason:string, message:string, allowed:?array, offset?:int} */
	private static function fail(string $reason, string $message, ?array $allowed = null, ?int $offset = null): array
	{
		$r = ['ok' => false, 'reason' => $reason, 'message' => $message, 'allowed' => $allowed];
		if ($offset !== null) {
			$r['offset'] = $offset;
		}
		return $r;
	}

	private static function placeholder(): array
	{
		return ['ok' => true, 'css' => null, 'important' => false, 'placeholder' => true, 'media' => [], 'families' => []];
	}
}
