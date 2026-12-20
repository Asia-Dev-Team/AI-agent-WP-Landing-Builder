<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\OutputFormat;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Selector;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Selector\Combinator;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Selector\CompoundSelector;

/**
 * Selectors of agent rules (styles.rules, custom CSS): parsing against an allow-list and binding to
 * the landing scope.
 *
 * Allowed: type and universal selectors, classes, ids, attribute selectors, combinators (descendant,
 * >, +, ~), allow-listed pseudo-classes (states, structural, :not/:is/:where/:has, :nth-*(), :lang(),
 * :dir()) and pseudo-elements (::before, ::after, ::placeholder, ::marker, ::selection…).
 * Not allowed: nesting (&), namespaces (|), unknown pseudo-classes and -elements, ::part/::slotted.
 *
 * Parsing is the library's (selector lists, complex selectors as compound selectors and combinators);
 * a compound selector is a string there — its simple selectors are checked here against the allow-list
 * and serialized canonically, the complex selector is rendered by the library.
 *
 * Scoping: every complex selector gets the landing scope ".trl-l-<id> " in front. A leading html,
 * body, :root or :scope means the landing root itself (the <body> carries the scope class):
 * "body" → ".trl-l-x", ":root{--brand:…}" → ".trl-l-x{--brand:…}", "body > main" → ".trl-l-x > main".
 */
final class Selectors
{
	public const PSEUDO_CLASSES = ['hover', 'focus', 'focus-visible', 'focus-within', 'active', 'visited', 'link', 'any-link', 'disabled', 'enabled', 'checked', 'indeterminate', 'default',
		'required', 'optional', 'valid', 'invalid', 'user-valid', 'user-invalid', 'in-range', 'out-of-range', 'placeholder-shown', 'autofill', '-webkit-autofill', 'read-only', 'read-write',
		'empty', 'first-child', 'last-child', 'only-child', 'first-of-type', 'last-of-type', 'only-of-type', 'target', 'open', 'closed', 'modal', 'popover-open', 'fullscreen',
		'defined', 'playing', 'paused', 'root', 'scope'];

	public const FUNCTIONAL_PSEUDO_CLASSES = ['not', 'is', 'where', 'has', 'nth-child', 'nth-last-child', 'nth-of-type', 'nth-last-of-type', 'lang', 'dir'];

	public const PSEUDO_ELEMENTS = ['before', 'after', 'placeholder', 'marker', 'selection', 'first-line', 'first-letter', 'backdrop', 'file-selector-button',
		'-webkit-scrollbar', '-webkit-scrollbar-thumb', '-webkit-scrollbar-track', '-webkit-scrollbar-corner', '-webkit-details-marker',
		'-webkit-inner-spin-button', '-webkit-outer-spin-button', '-webkit-search-cancel-button'];

	private const LEGACY_ELEMENTS = ['before', 'after', 'first-line', 'first-letter'];

	private const MAX_DEPTH = 6;

	/** Identifier as written (escapes kept: the browser decodes them the same way). */
	private const ESC = '\\\\(?:[0-9a-fA-F]{1,6}[ \t\n]?|[^\n0-9a-fA-F])';

	private const IDENT = '(?:--|-?(?:[a-zA-Z_]|[^\x00-\x7F]|' . self::ESC . '))(?:[a-zA-Z0-9_-]|[^\x00-\x7F]|' . self::ESC . ')*';

	/** Balanced parentheses (arguments of a functional pseudo-class). */
	private const GROUP = '(?<g>\((?:[^()"\'\\\\]++|\\\\.|' . CssParser::STRING . '|(?&g))*+\))';

	/**
	 * Validate selectors parsed by the library and bind them to the scope.
	 *
	 * @param list<Selector> $selectors
	 * @param string|null $scope ".trl-l-<id>"; null — validate and serialize without scoping
	 * @return list<string> serialized selectors (one per complex selector)
	 * @throws CssError
	 */
	public function scope(array $selectors, ?string $scope): array
	{
		if (count($selectors) > 200) {
			throw new CssError('too_many_selectors', 'Too many selectors in one rule (maximum 200).');
		}
		$out = [];
		foreach ($selectors as $selector) {
			$complex = $this->complex($selector->getComponents(), 0);
			$out[] = $scope === null ? self::render($complex) : self::bind($complex, $scope);
		}
		return $out;
	}

	/**
	 * Validate and scope a selector string (styles.rules[].selector).
	 *
	 * @return list<string>
	 * @throws CssError
	 */
	public function scopeString(string $selector, ?string $scope): array
	{
		if (!mb_check_encoding($selector, 'UTF-8')) {
			throw new CssError('bad_encoding', 'Selector is not valid UTF-8.');
		}
		if (strlen($selector) > 2000) {
			throw new CssError('too_long', 'Selector is longer than 2000 bytes.');
		}
		$selector = CssParser::preprocess($selector);
		$plain = (string) preg_replace('/' . CssParser::STRING . '/', '""', $selector);
		if (str_contains($plain, '/*')) {
			// the library drops comments and glues the parts: ".a/**/div" would become ".adiv"
			throw new CssError('bad_selector', 'Comments are not allowed in a selector.');
		}
		if (str_contains($plain, '&')) {
			throw new CssError('nesting_not_supported', 'Nesting (&) is not supported: write full selectors.');
		}
		return $this->scope(CssParser::selectors($selector), $scope);
	}

	/** Validate a selector string (format css-selector); null if valid, else the error message. */
	public function check(string $selector): ?string
	{
		try {
			$this->scopeString($selector, null);
			return null;
		} catch (CssError $e) {
			return $e->getMessage();
		}
	}

	/**
	 * A complex selector from the library's components: list of ['c' => combinator] and
	 * ['s' => list of simple selectors (each ['k' => kind, 'n' => name, 'css' => serialized])] items.
	 *
	 * @param list<Combinator|CompoundSelector> $components
	 * @return list<array>
	 */
	private function complex(array $components, int $depth): array
	{
		if ($depth > self::MAX_DEPTH) {
			throw new CssError('too_deep', 'Selector is nested too deeply.');
		}
		$items = [];
		foreach ($components as $c) {
			$prev = $items[count($items) - 1] ?? null;
			$prev2 = $items[count($items) - 2] ?? null;
			// the library takes the space that ends an escape (".\31 0col") for a descendant combinator
			if ($c instanceof CompoundSelector && ($prev['c'] ?? null) === ' ' && isset($prev2['v']) && self::endsWithHexEscape($prev2['v'])) {
				array_pop($items);
				$items[count($items) - 1]['v'] .= ' ' . $c->getValue();
				continue;
			}
			$items[] = $c instanceof Combinator ? ['c' => $c->getValue()] : ['v' => $c->getValue()];
		}
		if ($items === []) {
			throw new CssError('empty_selector', 'Empty selector.');
		}
		$last = count($items) - 1;
		foreach ($items as $k => $item) {
			if (!isset($item['v'])) {
				continue;
			}
			$items[$k] = ['s' => $this->compound($item['v'], $depth)];
			if ($k < $last && in_array('pseudo-element', array_column($items[$k]['s'], 'k'), true)) {
				throw new CssError('bad_selector', 'A pseudo-element must be the last part of a selector.');
			}
		}
		return $items;
	}

	private static function endsWithHexEscape(string $v): bool
	{
		return preg_match('/(\\\\+)[0-9a-fA-F]{1,6}$/D', $v, $m) === 1 && strlen($m[1]) % 2 === 1;
	}

	/**
	 * A compound selector as the library leaves it (a string) → simple selectors against the allow-list.
	 *
	 * @return list<array{k:string, n:string, css:string}>
	 */
	private function compound(string $v, int $depth): array
	{
		if (str_contains($v, '<')) {
			throw new CssError('bad_selector', '"<" is not allowed in a selector.');
		}
		$parts = [];
		$element = false;
		$i = 0;
		$n = strlen($v);
		while ($i < $n) {
			$c = $v[$i];
			if ($element && $c !== ':') {
				throw new CssError('bad_selector', 'A pseudo-element must be the last part of a selector.');
			}
			if ($i === 0 && preg_match('/\G(?:\*|[a-zA-Z][a-zA-Z0-9-]*)/', $v, $m, 0, $i)) {
				$parts[] = $m[0] === '*' ? ['k' => 'universal', 'n' => '*', 'css' => '*'] : ['k' => 'type', 'n' => strtolower($m[0]), 'css' => strtolower($m[0])];
			} elseif (preg_match('/\G\.(' . self::IDENT . ')/u', $v, $m, 0, $i)) {
				$parts[] = ['k' => 'class', 'n' => $m[1], 'css' => $m[0]];
			} elseif (preg_match('/\G#(' . self::IDENT . ')/u', $v, $m, 0, $i)) {
				$parts[] = ['k' => 'id', 'n' => $m[1], 'css' => $m[0]];
			} elseif ($c === '[') {
				if (!preg_match('/\G\[\s*([a-zA-Z_][a-zA-Z0-9_.-]*)\s*(?:([~|^$*]?=)\s*(?:(' . self::IDENT . ')|(' . CssParser::STRING . '))\s*(?:([iIsS])\s*)?)?\]/u', $v, $m, 0, $i)) {
					throw new CssError('bad_selector', 'Attribute selector: [name] or [name="value"], operators = ~= |= ^= $= *=, flag i or s.');
				}
				$css = '[' . strtolower($m[1]);
				if (($m[2] ?? '') !== '') {
					$css .= $m[2] . (($m[3] ?? '') !== '' ? '"' . $m[3] . '"' : $m[4]) . (($m[5] ?? '') !== '' ? ' ' . strtolower($m[5]) : '');
				}
				$parts[] = ['k' => 'attr', 'n' => $m[1], 'css' => $css . ']'];
			} elseif ($c === ':') {
				if (!preg_match('/\G(::?)(' . self::IDENT . ')' . self::GROUP . '?/u', $v, $m, 0, $i)) {
					throw new CssError('bad_selector', 'A pseudo-class or pseudo-element name must follow ":".');
				}
				$part = $this->pseudo($m[1] === '::', $m[2], $m['g'] ?? '', $depth);
				$element = $part['k'] === 'pseudo-element';
				$parts[] = $part;
			} elseif ($c === '&') {
				throw new CssError('nesting_not_supported', 'Nesting (&) is not supported: write full selectors.');
			} elseif ($c === '|') {
				throw new CssError('bad_selector', 'Namespace selectors (|) are not allowed.');
			} elseif ($c === '*' || ctype_alpha($c)) {
				throw new CssError('bad_selector', 'An element name or "*" must come first in a compound selector.');
			} elseif ($c === '#') {
				throw new CssError('bad_selector', 'Not a valid id selector: "' . substr($v, $i) . '".');
			} else {
				throw new CssError('bad_selector', 'Not allowed in a selector: "' . substr($v, $i) . '".');
			}
			$i += strlen($m[0]);
		}
		return $parts;
	}

	/** @return array{k:string, n:string, css:string} */
	private function pseudo(bool $element, string $raw, string $group, int $depth): array
	{
		$name = strtolower($raw);
		if ($group !== '') {
			if ($element || !in_array($name, self::FUNCTIONAL_PSEUDO_CLASSES, true)) {
				throw new CssError('forbidden_pseudo', '"' . ($element ? '::' : ':') . "{$raw}()\" is not allowed.", self::FUNCTIONAL_PSEUDO_CLASSES);
			}
			return ['k' => 'pseudo-class', 'n' => $name, 'css' => ':' . $name . '(' . $this->pseudoArgs($name, substr($group, 1, -1), $depth) . ')'];
		}
		if ($element || in_array($name, self::LEGACY_ELEMENTS, true)) {
			if (!in_array($name, self::PSEUDO_ELEMENTS, true)) {
				throw new CssError('forbidden_pseudo', "Pseudo-element \"::{$raw}\" is not allowed.", self::PSEUDO_ELEMENTS);
			}
			return ['k' => 'pseudo-element', 'n' => $name, 'css' => '::' . $name];
		}
		if (!in_array($name, self::PSEUDO_CLASSES, true)) {
			throw new CssError('forbidden_pseudo', "Pseudo-class \":{$raw}\" is not allowed.", [...self::PSEUDO_CLASSES, ...self::FUNCTIONAL_PSEUDO_CLASSES]);
		}
		return ['k' => 'pseudo-class', 'n' => $name, 'css' => ':' . $name];
	}

	private function pseudoArgs(string $name, string $args, int $depth): string
	{
		$args = trim($args);
		if ($args === '') {
			throw new CssError('bad_selector', ":{$name}() needs an argument.");
		}
		switch ($name) {
			case 'not':
			case 'is':
			case 'where':
			case 'has':
				return implode(',', $this->selectorList($args, $name === 'has', $depth, ":{$name}()"));
			case 'lang':
				$out = [];
				foreach (CssParser::splitList($args) ?? [''] as $part) {
					if (!preg_match('/^\s*(' . self::IDENT . '|' . CssParser::STRING . ')\s*$/Du', $part, $m)) {
						throw new CssError('bad_selector', ':lang() takes language codes.');
					}
					$out[] = $m[1];
				}
				return implode(',', $out);
			case 'dir':
				if (!in_array(strtolower($args), ['ltr', 'rtl'], true)) {
					throw new CssError('bad_selector', ':dir() takes ltr or rtl.', ['ltr', 'rtl']);
				}
				return strtolower($args);
			default: // nth-*
				$of = null;
				if (preg_match('/^(.*?)\s+of\s+(.*)$/Dis', $args, $m)) {
					[$args, $of] = [$m[1], $m[2]];
				}
				$text = strtolower((string) preg_replace('/\s+/', '', $args));
				if (!preg_match('/^(odd|even|[+-]?\d*n(?:[+-]\d+)?|[+-]?\d+)$/D', $text)) {
					throw new CssError('bad_selector', ":{$name}() takes an+b (odd, even, 2n+1, 3).");
				}
				return $of === null ? $text : $text . ' of ' . implode(',', $this->selectorList($of, false, $depth, "\"of\" in :{$name}()"));
		}
	}

	/**
	 * A selector list inside a pseudo-class, each item parsed by the library; :has() takes relative
	 * selectors ("> img"), which the library does not parse — the combinator is taken off first.
	 *
	 * @return list<string>
	 */
	private function selectorList(string $text, bool $relative, int $depth, string $where): array
	{
		$out = [];
		foreach (CssParser::splitList($text) ?? throw new CssError('unbalanced', "Unbalanced brackets or quotes in {$where}.") as $part) {
			$part = trim($part);
			$comb = null;
			if ($relative && preg_match('/^([>+~])\s*(.*)$/Ds', $part, $m)) {
				[$comb, $part] = [$m[1], $m[2]];
			}
			if ($part === '') {
				throw new CssError('empty_selector', "Empty selector in {$where}.");
			}
			$selectors = CssParser::selectors($part);
			if (count($selectors) !== 1) {
				throw new CssError('bad_selector', "Not a valid selector in {$where}.");
			}
			$complex = $this->complex($selectors[0]->getComponents(), $depth + 1);
			if ($comb !== null) {
				array_unshift($complex, ['c' => $comb]);
			}
			$out[] = self::render($complex);
		}
		return $out;
	}

	/** Serialized by the library (combinators without spaces, descendant — one space). @param list<array> $complex */
	private static function render(array $complex): string
	{
		try {
			$components = [];
			foreach ($complex as $item) {
				$components[] = isset($item['c']) ? new Combinator($item['c']) : new CompoundSelector(implode('', array_column($item['s'], 'css')));
			}
			return (new Selector($components))->render(OutputFormat::createCompact());
		} catch (\Throwable) {
			throw new CssError('bad_selector', 'Not a valid selector.');
		}
	}

	/** @param list<array> $complex */
	private static function bind(array $complex, string $scope): string
	{
		$first = $complex[0]['s'] ?? [];
		$head = $first[0] ?? null;
		// "html body …" / "html > body …": the landing root is the body
		if ($head !== null && $head['k'] === 'type' && $head['n'] === 'html' && count($first) === 1
			&& isset($complex[1]['c'], $complex[2]['s']) && in_array($complex[1]['c'], [' ', '>'], true)
			&& ($complex[2]['s'][0]['k'] ?? '') === 'type' && ($complex[2]['s'][0]['n'] ?? '') === 'body') {
			$complex = array_values(array_slice($complex, 2));
			$first = $complex[0]['s'];
			$head = $first[0];
		}
		$scopePart = ['k' => 'class', 'n' => '', 'css' => $scope];
		$isRoot = $head !== null && (($head['k'] === 'type' && in_array($head['n'], ['html', 'body'], true)) || ($head['k'] === 'pseudo-class' && in_array($head['n'], ['root', 'scope'], true)));
		if ($isRoot) {
			$complex[0]['s'] = [$scopePart, ...array_slice($first, 1)];
			return self::render($complex);
		}
		return self::render([['s' => [$scopePart]], ['c' => ' '], ...$complex]);
	}
}
