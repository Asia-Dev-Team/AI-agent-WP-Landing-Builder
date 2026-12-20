<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\CSSFunction;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Size;

/**
 * Conditions of conditional rules:
 * media query lists (node style "media", @media in custom CSS), container conditions (@container)
 * and feature queries (@supports). The library leaves a prelude as text: its structure (media types,
 * not/and/or, parentheses, features, ranges) is checked here against allow-lists; values are parsed by
 * the library (CssValueValidator, CssParser::value). Re-serialized canonically:
 * "screen and (min-width: 48em)" → "screen and (min-width:48em)", "(width >= 768px)" → "(width>=768px)".
 */
final class Conditions
{
	public const MEDIA_TYPES = ['all', 'screen', 'print'];

	/** feature => type: length | ratio | resolution | integer | list of keywords */
	public const MEDIA_FEATURES = [
		'width' => 'length', 'height' => 'length',
		'aspect-ratio' => 'ratio', 'resolution' => 'resolution',
		'color' => 'integer', 'color-index' => 'integer', 'monochrome' => 'integer', 'grid' => 'integer',
		'orientation' => ['portrait', 'landscape'],
		'prefers-reduced-motion' => ['no-preference', 'reduce'],
		'prefers-color-scheme' => ['light', 'dark'],
		'prefers-contrast' => ['no-preference', 'more', 'less', 'custom'],
		'prefers-reduced-transparency' => ['no-preference', 'reduce'],
		'prefers-reduced-data' => ['no-preference', 'reduce'],
		'forced-colors' => ['none', 'active'],
		'inverted-colors' => ['none', 'inverted'],
		'hover' => ['none', 'hover'], 'any-hover' => ['none', 'hover'],
		'pointer' => ['none', 'coarse', 'fine'], 'any-pointer' => ['none', 'coarse', 'fine'],
		'display-mode' => ['browser', 'minimal-ui', 'standalone', 'fullscreen', 'picture-in-picture', 'window-controls-overlay'],
		'color-gamut' => ['srgb', 'p3', 'rec2020'],
		'dynamic-range' => ['standard', 'high'], 'video-dynamic-range' => ['standard', 'high'],
		'update' => ['none', 'slow', 'fast'],
		'scripting' => ['none', 'initial-only', 'enabled'],
		'overflow-block' => ['none', 'scroll', 'paged'], 'overflow-inline' => ['none', 'scroll'],
	];

	public const CONTAINER_FEATURES = [
		'width' => 'length', 'height' => 'length', 'inline-size' => 'length', 'block-size' => 'length',
		'aspect-ratio' => 'ratio', 'orientation' => ['portrait', 'landscape'],
	];

	private const RANGE_TYPES = ['length', 'ratio', 'resolution', 'integer'];

	/** Balanced parentheses (a condition in parens, selector(…) of @supports). */
	private const GROUP = '(?<g>\((?:[^()"\'\\\\]++|\\\\.|' . CssParser::STRING . '|(?&g))*+\))';

	public function __construct(
		private readonly CssValueValidator $values,
		private readonly Selectors $selectors = new Selectors(),
	) {
	}

	/** Media query list from a string (node style "media[].query"). @throws CssError */
	public function mediaString(string $query): string
	{
		if (!mb_check_encoding($query, 'UTF-8') || strlen($query) > 1000) {
			throw new CssError('bad_media', 'Media query is not valid UTF-8 or longer than 1000 bytes.');
		}
		return $this->media($query);
	}

	/** Valid media query (format css-media-query)? */
	public function isMedia(string $query): bool
	{
		try {
			$this->mediaString($query);
			return true;
		} catch (CssError) {
			return false;
		}
	}

	/** Media query list: the text of a node style query or of the prelude of @media (as the library gives it). @throws CssError */
	public function media(string $text): string
	{
		$out = [];
		foreach (CssParser::splitList(self::prepare($text, false)) ?? throw new CssError('bad_media', 'Unbalanced parentheses.') as $part) {
			$part = trim($part);
			if ($part === '') {
				throw new CssError('bad_media', 'Empty media query (stray comma?).');
			}
			$out[] = $this->mediaQuery($part);
		}
		return implode(',', $out);
	}

	/** Prelude of @container: "[name] <condition>". @throws CssError */
	public function container(string $text): string
	{
		$text = trim(self::prepare($text, false));
		$prefix = '';
		if (preg_match('/^([a-zA-Z_-][a-zA-Z0-9_-]*)\s+(\S.*)$/Ds', $text, $m) && !in_array(strtolower($m[1]), ['not', 'and', 'or', 'none'], true)) {
			$prefix = $m[1] . ' ';
			$text = $m[2];
		}
		if ($text === '') {
			throw new CssError('bad_container', '@container needs a condition: @container [name] (min-width: 30rem).');
		}
		return $prefix . $this->condition($text, 0, self::CONTAINER_FEATURES, false);
	}

	/** Prelude of @supports. @throws CssError */
	public function supports(string $text): string
	{
		$text = trim(self::prepare($text, true));
		if ($text === '') {
			throw new CssError('bad_supports', '@supports needs a condition.');
		}
		return $this->condition($text, 0, null, true);
	}

	/** Preprocessed; no comments (nor escapes, except in @supports values and selectors). */
	private static function prepare(string $text, bool $escapes): string
	{
		$text = CssParser::preprocess($text);
		if (str_contains($text, '/*')) {
			throw new CssError('bad_condition', 'Comments are not allowed in a condition.');
		}
		if (!$escapes && str_contains($text, '\\')) {
			throw new CssError('bad_condition', 'Escapes are not allowed in a media or container condition.');
		}
		return $text;
	}

	private function mediaQuery(string $q): string
	{
		if (preg_match('/^(?:(not|only)\s+)?([a-zA-Z][a-zA-Z0-9-]*)(?:\s+(.*))?$/Dis', $q, $m) && !in_array(strtolower($m[2]), ['not', 'only', 'and', 'or'], true)) {
			$type = strtolower($m[2]);
			if (!in_array($type, self::MEDIA_TYPES, true)) {
				throw new CssError('bad_media', "Unknown media type \"{$m[2]}\".", self::MEDIA_TYPES);
			}
			$out = ($m[1] !== '' ? strtolower($m[1]) . ' ' : '') . $type;
			$rest = trim($m[3] ?? '');
			if ($rest === '') {
				return $out;
			}
			if (!preg_match('/^and\s+(\S.*)$/Dis', $rest, $r)) {
				throw new CssError('bad_media', 'After a media type only "and (feature)" may follow.');
			}
			return $out . ' and ' . $this->condition($r[1], 0, self::MEDIA_FEATURES, false, true);
		}
		return $this->condition($q, 0, self::MEDIA_FEATURES, false);
	}

	/**
	 * <condition>: not <in-parens> | <in-parens> [and|or <in-parens>]* (no mixing without parentheses).
	 *
	 * @param array|null $features null — @supports declarations
	 * @param bool $afterType after "<media type> and": "or" needs parentheses
	 */
	private function condition(string $text, int $depth, ?array $features, bool $supports, bool $afterType = false): string
	{
		if ($depth > 8) {
			throw new CssError('too_deep', 'Condition is nested too deeply.');
		}
		$items = self::items($text, $supports);
		if ($items === []) {
			throw new CssError('bad_condition', 'Empty condition.');
		}
		if ($items[0] === 'not') {
			if (count($items) !== 2 || !is_array($items[1])) {
				throw new CssError('bad_condition', '"not" applies to one parenthesized condition.');
			}
			return 'not ' . $this->inParens($items[1], $depth, $features, $supports);
		}
		$op = null;
		$out = '';
		foreach ($items as $k => $item) {
			if ($k % 2 === 0) {
				if (!is_array($item)) {
					throw new CssError('bad_condition', 'Expected a condition in parentheses, e.g. (min-width: 768px).');
				}
				$out .= ($k > 0 ? ' ' . $op . ' ' : '') . $this->inParens($item, $depth, $features, $supports);
				continue;
			}
			if (!in_array($item, ['and', 'or'], true)) {
				throw new CssError('bad_condition', 'Conditions are joined with "and" or "or".');
			}
			if ($op !== null && $op !== $item) {
				throw new CssError('bad_condition', 'Do not mix "and" and "or" without parentheses.');
			}
			if ($afterType && $item === 'or') {
				throw new CssError('bad_media', '"or" after a media type needs parentheses: screen and ((a) or (b)).');
			}
			$op = $item;
		}
		if (count($items) % 2 === 0) {
			throw new CssError('bad_condition', "Missing condition after \"{$op}\".");
		}
		return $out;
	}

	/**
	 * Keywords not/and/or (lower case) and parenthesized parts: ['(', inner] or ['selector', inner].
	 *
	 * @return list<string|array{0:string, 1:string}>
	 */
	private static function items(string $text, bool $supports): array
	{
		$items = [];
		$i = 0;
		$n = strlen($text);
		while ($i < $n) {
			if (preg_match('/\G\s+/', $text, $m, 0, $i)) {
				$i += strlen($m[0]);
				continue;
			}
			if (preg_match('/\G(not|and|or)(?=\s)/i', $text, $m, 0, $i)) {
				$items[] = strtolower($m[1]);
			} elseif (preg_match('/\G(selector)?' . self::GROUP . '/i', $text, $m, 0, $i) && ($m[1] === '' || $supports)) {
				$items[] = [$m[1] === '' ? '(' : 'selector', substr($m['g'], 1, -1)];
			} else {
				throw new CssError('bad_condition', 'Expected a condition in parentheses, e.g. (min-width: 768px).');
			}
			$i += strlen($m[0]);
		}
		return $items;
	}

	/** @param array{0:string, 1:string} $part */
	private function inParens(array $part, int $depth, ?array $features, bool $supports): string
	{
		[$kind, $inner] = $part;
		if ($kind === 'selector') {
			return 'selector(' . implode(',', $this->selectors->scopeString($inner, null)) . ')';
		}
		$inner = trim($inner);
		if ($inner === '') {
			throw new CssError('bad_condition', 'Empty parentheses.');
		}
		if ($inner[0] === '(' || preg_match('/^not\s/i', $inner) || ($supports && preg_match('/^selector\(/i', $inner))) {
			return '(' . $this->condition($inner, $depth + 1, $features, $supports) . ')';
		}
		if ($supports) {
			return '(' . $this->declaration($inner) . ')';
		}
		return '(' . $this->feature($inner, $features ?? []) . ')';
	}

	/** @supports (property: value) */
	private function declaration(string $text): string
	{
		if (!preg_match('/^(--[A-Za-z0-9_-]+|-?[a-zA-Z][a-zA-Z0-9-]*)\s*:(.*)$/Ds', $text, $m)) {
			throw new CssError('bad_supports', '@supports takes (property: value), selector(…), not/and/or.');
		}
		$prop = PropertyCatalog::isCustomProperty($m[1]) ? $m[1] : strtolower($m[1]);
		$r = $this->values->compile($prop, $m[2]);
		if (!$r['ok']) {
			throw new CssError($r['reason'], $r['message'], $r['allowed'] ?? null);
		}
		return $prop . ':' . $r['css'];
	}

	/** (name) | (name: value) | (min-/max-name: value) | range forms. */
	private function feature(string $text, array $features): string
	{
		// boolean
		if (preg_match('/^[a-zA-Z-]+$/D', $text)) {
			if (isset($features[strtolower($text)])) {
				return strtolower($text);
			}
			throw new CssError('bad_feature', 'Unknown media feature.', array_keys($features));
		}
		// plain
		if (preg_match('/^([a-zA-Z-]+)\s*:\s*(.*)$/Ds', $text, $m)) {
			$name = strtolower($m[1]);
			$base = (string) preg_replace('/^(min|max)-/', '', $name);
			if (!isset($features[$base])) {
				throw new CssError('bad_feature', "Unknown feature \"{$name}\".", array_keys($features));
			}
			$type = $features[$base];
			if ($base !== $name && (!is_string($type) || !in_array($type, self::RANGE_TYPES, true))) {
				throw new CssError('bad_feature', "\"{$name}\": min-/max- apply only to range features.");
			}
			return $name . ':' . $this->featureValue(trim($m[2]), $type);
		}
		// range: split by comparison operators
		$split = preg_split('/\s*(<=|>=|<|>|=)\s*/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
		$parts = [];
		$ops = [];
		foreach ($split as $k => $s) {
			if ($k % 2 === 1) {
				$ops[] = $s;
			} else {
				$parts[] = trim($s);
			}
		}
		if ($ops === [] || count($ops) > 2) {
			throw new CssError('bad_feature', 'Expected (feature), (feature: value) or a range like (width >= 768px).');
		}
		$nameIdx = null;
		foreach ($parts as $k => $p) {
			if (preg_match('/^[a-zA-Z-]+$/D', $p) && isset($features[strtolower($p)])) {
				$nameIdx = $k;
				break;
			}
		}
		if ($nameIdx === null || (count($ops) === 2 && $nameIdx !== 1)) {
			throw new CssError('bad_feature', 'A range needs a feature name: (width >= 768px) or (400px < width < 800px).', array_keys($features));
		}
		$name = strtolower($parts[$nameIdx]);
		$type = $features[$name];
		if (!is_string($type) || !in_array($type, self::RANGE_TYPES, true)) {
			throw new CssError('bad_feature', "\"{$name}\" is not a range feature.");
		}
		if (count($ops) === 2) {
			$dirLess = str_starts_with($ops[0], '<');
			if ($ops[0] === '=' || $ops[1] === '=' || $dirLess !== str_starts_with($ops[1], '<')) {
				throw new CssError('bad_feature', 'Both comparisons of a range must point the same way: (400px < width < 800px).');
			}
		}
		$out = '';
		foreach ($parts as $k => $p) {
			if ($k > 0) {
				$out .= $ops[$k - 1];
			}
			$out .= $k === $nameIdx ? $name : $this->featureValue($p, $type);
		}
		return $out;
	}

	private function featureValue(string $text, string|array $type): string
	{
		if ($text === '') {
			throw new CssError('bad_feature', 'Missing feature value.');
		}
		if (is_array($type)) {
			if (!preg_match('/^[a-zA-Z-]+$/D', $text) || !in_array(strtolower($text), $type, true)) {
				throw new CssError('bad_feature', 'Not an allowed value of this feature.', $type);
			}
			return strtolower($text);
		}
		if ($type === 'ratio') {
			if (!preg_match('/^(\d+(?:\.\d+)?)(?:\s*\/\s*(\d+(?:\.\d+)?))?$/D', $text, $m)) {
				throw new CssError('bad_feature', 'A ratio is "16/9" or a number.');
			}
			return $m[1] . (isset($m[2]) ? '/' . $m[2] : '');
		}
		if ($type === 'integer') {
			if (!preg_match('/^\d+$/D', $text)) {
				throw new CssError('bad_feature', 'Expected an integer.');
			}
			return $text;
		}
		try {
			[$value, $important] = CssParser::value($text);
		} catch (CssError) {
			$value = null;
			$important = true;
		}
		if ($type === 'resolution') {
			if ($important || !$value instanceof Size || !in_array(strtolower((string) $value->getUnit()), PropertyCatalog::RESOLUTION_UNITS, true)) {
				throw new CssError('bad_feature', 'Expected a resolution: 2dppx, 192dpi, 2x.');
			}
			return CssParser::render($value);
		}
		// length
		if (!$important && $value instanceof Size && (in_array(strtolower((string) $value->getUnit()), PropertyCatalog::LENGTH_UNITS, true) || ($value->getUnit() === null && $value->getSize() == 0.0))) {
			return CssParser::render($value);
		}
		if (!$important && $value instanceof CSSFunction && in_array(strtolower($value->getName()), ['calc', 'min', 'max', 'clamp'], true)) {
			$r = $this->values->compile('width', $text);
			if ($r['ok']) {
				return (string) $r['css'];
			}
		}
		throw new CssError('bad_feature', 'Expected a length (px, em, rem…).');
	}
}
