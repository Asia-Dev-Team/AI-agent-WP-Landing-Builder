<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\CSSList\AtRuleBlockList;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\CSSList\Document;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\CSSList\KeyFrame;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\OutputFormat;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\AtRule;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Charset;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Declaration;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\RuleSet\DeclarationBlock;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Size;

/**
 * The agent's own CSS (styles.custom_css, design sets): extra CSS rules through the API, validated and limited
 * in scope to the one landing.
 *
 * Parsed by sabberworm/php-css-parser (CssParser), checked on the library's tree, written minified:
 * - qualified rules: selectors from the allow-list, each bound to the landing scope; declarations of
 *   allowed properties (or custom properties) with checked values; no nesting;
 * - at-rules: @media, @supports, @container, @starting-style (with nested rules), @keyframes (names
 *   bound to the landing); everything else is rejected — @import, @charset, @namespace, @font-face
 *   (fonts go through /fonts), @page, @property, @layer, @scope, @counter-style, @font-feature-values…;
 * - escapes are decoded and comments removed by the library before any check; "<!--", "-->" are
 *   rejected; the output never contains "</" (strings escape "<").
 *
 * A syntax error is reported with its line (the library stops at the first one, in strict mode); the
 * rules the library recovers in lenient mode are still checked and written. Errors carry the position
 * (offset, line, column) in the source. Invalid parts are left out of the output; the caller decides
 * whether any error blocks saving (it does on save).
 */
final class CustomCss
{
	private const NESTED_AT_RULES = ['media', 'supports', 'container', 'starting-style'];

	private const FORBIDDEN_AT_RULES = [
		'import' => 'external stylesheets are not allowed',
		'charset' => 'the page is always UTF-8',
		'namespace' => 'namespaces are not allowed',
		'font-face' => 'upload fonts through POST /fonts and add them to uses.resources',
		'page' => 'print page rules are not allowed',
		'property' => '@property registers globally; use plain custom properties',
		'layer' => 'cascade layers are not allowed (the module orders the CSS)',
		'scope' => 'the module scopes the CSS to the landing itself',
		'counter-style' => 'custom counter styles are not allowed',
		'font-feature-values' => 'not allowed',
		'font-palette-values' => 'not allowed',
		'view-transition' => 'not allowed',
		'position-try' => 'not allowed',
		'document' => 'not allowed',
		'-moz-document' => 'not allowed',
		'viewport' => 'not allowed',
	];

	/** @var list<array{reason:string, message:string, offset:int, line:int, column:int}> */
	private array $errors = [];

	private string $source = '';

	/** The source as given to the library (CssParser::protectColorFunctions) and its insertions. */
	private string $parsed = '';

	/** @var list<int> */
	private array $inserted = [];

	/** Byte offset of the last located item (positions of the library are lines). */
	private int $cursor = 0;

	private ?string $scope = null;

	/** @var array<string, string> */
	private array $keyframes = [];

	private string $keyframePrefix = '';

	private int $rules = 0;

	public function __construct(
		private readonly CssValueValidator $values,
		private readonly Selectors $selectors,
		private readonly Conditions $conditions,
	) {
	}

	/**
	 * @param array{scope?:?string, keyframes?:array<string,string>, keyframe_prefix?:string, max_bytes?:int, max_rules?:int} $opt
	 *        scope — ".trl-l-<id>" (null — no binding, for the module's own base CSS); keyframes — names already
	 *        known (styles.keyframes, design) → scoped names; keyframe_prefix — prefix of scoped names
	 * @return array{css:string, errors:list<array{reason:string, message:string, offset:int, line:int, column:int}>, keyframes:array<string,string>}
	 */
	public function compile(string $css, array $opt = []): array
	{
		$this->errors = [];
		$this->scope = $opt['scope'] ?? null;
		$this->keyframes = $opt['keyframes'] ?? [];
		$this->keyframePrefix = (string) ($opt['keyframe_prefix'] ?? '');
		$this->rules = 0;
		$this->cursor = 0;
		$max = (int) ($opt['max_bytes'] ?? 200000);
		$this->source = '';
		if (!mb_check_encoding($css, 'UTF-8')) {
			$this->error('bad_encoding', 'Custom CSS is not valid UTF-8.', 0);
			return $this->result('');
		}
		if (strlen($css) > $max) {
			$this->error('too_long', "Custom CSS is longer than {$max} bytes.", 0);
			return $this->result('');
		}
		$this->source = CssParser::preprocess($css);
		if (preg_match_all('/<!--|-->/', $this->source, $m, PREG_OFFSET_CAPTURE)) {
			foreach ($m[0] as [, $offset]) {
				$this->error('html_comment', '"<!--" and "-->" are not allowed in CSS.', $offset);
			}
			// left out (same length: positions stay)
			$this->source = (string) preg_replace_callback('/<!--|-->/', static fn (array $x): string => str_repeat(' ', strlen($x[0])), $this->source);
		}
		[$this->parsed, $this->inserted] = CssParser::protectColorFunctions($this->source);
		$doc = $this->parse();
		if ($doc === null) {
			return $this->result('');
		}
		foreach ($doc->getContents() as $item) {
			if ($item instanceof Charset) {
				// the library re-reads the rest of the text in that charset: nothing of it is used
				$this->error('forbidden_at_rule', '@charset is not allowed: ' . self::FORBIDDEN_AT_RULES['charset'] . '.', $this->locate($item->getLineNumber(), '@'));
				return $this->result('');
			}
		}
		$this->collectKeyframes($doc->getContents(), 0);
		$out = $this->emit($doc->getContents(), 0, (int) ($opt['max_rules'] ?? 10000));
		return $this->result($out);
	}

	/** Strict parse; on a syntax error — reported, then the rules the lenient parse recovers. */
	private function parse(): ?Document
	{
		try {
			return CssParser::document($this->parsed, true);
		} catch (\Throwable $e) {
			$err = CssParser::syntaxError($e, $this->source, 'bad_syntax');
			$this->error($err->reason, $err->getMessage(), $this->locate(CssParser::errorLine($e)));
		}
		try {
			return CssParser::document($this->parsed, false);
		} catch (\Throwable) {
			return null;
		}
	}

	/** @return array{css:string, errors:list<array>, keyframes:array<string,string>} */
	private function result(string $css): array
	{
		return ['css' => $css, 'errors' => $this->errors, 'keyframes' => $this->keyframes];
	}

	private function error(string $reason, string $message, int $offset): void
	{
		$pos = CssParser::position($this->source, $offset);
		$this->errors[] = ['reason' => $reason, 'message' => "Line {$pos['line']}, column {$pos['column']}: {$message}", 'offset' => $pos['offset'], 'line' => $pos['line'], 'column' => $pos['column']];
	}

	/**
	 * Byte offset of an item the library knows only by line: $needle on that line from the last located
	 * position on, else the first non-blank character of the line.
	 */
	private function locate(?int $line, string $needle = ''): int
	{
		if ($line === null) {
			return $this->cursor;
		}
		$start = CssParser::lineStart($this->source, $line);
		$end = strpos($this->source, "\n", $start);
		$end = $end === false ? strlen($this->source) : $end;
		$from = $this->cursor >= $start && $this->cursor <= $end ? $this->cursor : $start;
		$found = $needle === '' ? false : strpos($this->source, $needle, $from);
		$this->cursor = $found !== false && $found <= $end ? $found : $from + strspn($this->source, " \t", $from);
		return $this->cursor;
	}

	/** Byte offset of a declaration (the library gives the character index after its name). */
	private function declarationOffset(Declaration $d): int
	{
		$after = $d->getColumnNumber();
		if ($after === null) {
			return $this->locate($d->getLineNumber());
		}
		$offset = CssParser::byteOffset($this->parsed, $after - mb_strlen($d->getPropertyName()));
		$this->cursor = $offset - 2 * count(array_filter($this->inserted, static fn (int $p): bool => $p < $offset));
		return $this->cursor;
	}

	/** @param array<int, mixed> $items */
	private function collectKeyframes(array $items, int $depth): void
	{
		foreach ($items as $item) {
			if ($item instanceof KeyFrame && in_array(strtolower($item->atRuleName()), ['keyframes', '-webkit-keyframes'], true)) {
				$name = self::keyframeName($item->getAnimationName());
				if ($name !== null) {
					$this->keyframes[$name] = $this->keyframePrefix . $name;
				}
			} elseif ($item instanceof AtRuleBlockList && $depth < 4 && in_array(strtolower($item->atRuleName()), self::NESTED_AT_RULES, true)) {
				// keyframes inside @media are valid CSS too
				$this->collectKeyframes($item->getContents(), $depth + 1);
			}
		}
	}

	private static function keyframeName(string $prelude): ?string
	{
		$name = trim($prelude);
		if (preg_match('/^"([^"]*)"$|^\'([^\']*)\'$/D', $name, $m)) {
			$name = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
		}
		return preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', $name) && !in_array(strtolower($name), ['none', 'initial', 'inherit', 'unset', 'default'], true) ? $name : null;
	}

	/** @param array<int, mixed> $items */
	private function emit(array $items, int $depth, int $maxRules): string
	{
		$out = '';
		foreach ($items as $item) {
			if (++$this->rules > $maxRules) {
				$this->error('too_many_rules', "More than {$maxRules} rules.", $this->locate($item->getLineNumber()));
				return $out;
			}
			$out .= match (true) {
				$item instanceof DeclarationBlock => $this->qualified($item),
				$item instanceof KeyFrame => $this->keyframesRule($item),
				$item instanceof AtRuleBlockList => $this->atRule($item, $depth, $maxRules),
				$item instanceof AtRule => $this->forbidden($item),
				default => '',
			};
		}
		return $out;
	}

	private function qualified(DeclarationBlock $block): string
	{
		$offset = $this->locate($block->getLineNumber());
		try {
			$selectors = $this->selectors->scope($block->getSelectors(), $this->scope);
		} catch (CssError $e) {
			$this->error($e->reason, $e->getMessage(), $offset);
			return '';
		}
		$decls = $this->declarations($block, false);
		return $decls === '' ? '' : implode(',', $selectors) . '{' . $decls . '}';
	}

	/** At-rules without a block of rules: @import, @charset, @namespace, @font-face, @page, @property, "@x …;". */
	private function forbidden(AtRule $rule): string
	{
		$name = strtolower($rule->atRuleName());
		$offset = $this->locate($rule->getLineNumber(), '@');
		if (isset(self::FORBIDDEN_AT_RULES[$name])) {
			$this->error('forbidden_at_rule', "@{$name} is not allowed: " . self::FORBIDDEN_AT_RULES[$name] . '.', $offset);
		} elseif (in_array($name, [...self::NESTED_AT_RULES, 'keyframes', '-webkit-keyframes'], true)) {
			$this->error('missing_block', "@{$name} needs a block { … }.", $offset);
		} else {
			$this->error('forbidden_at_rule', "@{$name} is not allowed (allowed: @media, @supports, @container, @starting-style, @keyframes).", $offset);
		}
		return '';
	}

	private function atRule(AtRuleBlockList $rule, int $depth, int $maxRules): string
	{
		$name = strtolower($rule->atRuleName());
		$offset = $this->locate($rule->getLineNumber(), '@');
		if (!in_array($name, self::NESTED_AT_RULES, true)) {
			return $this->forbidden($rule);
		}
		if ($depth >= 4) {
			$this->error('too_deep', 'Conditional rules are nested too deeply (maximum 4 levels).', $offset);
			return '';
		}
		$prelude = $rule->atRuleArgs();
		try {
			$cond = match ($name) {
				'media' => $this->conditions->media($prelude),
				'supports' => $this->conditions->supports($prelude),
				'container' => $this->conditions->container($prelude),
				default => trim($prelude) === '' ? '' : throw new CssError('bad_prelude', '@starting-style takes no condition.'),
			};
		} catch (CssError $e) {
			$this->error($e->reason, $e->getMessage(), $offset);
			return '';
		}
		$inner = $this->emit($rule->getContents(), $depth + 1, $maxRules);
		if ($inner === '') {
			return '';
		}
		return '@' . $name . ($cond === '' ? '' : ' ' . $cond) . '{' . $inner . '}';
	}

	private function keyframesRule(KeyFrame $rule): string
	{
		$vendor = strtolower($rule->atRuleName());
		$offset = $this->locate($rule->getLineNumber(), '@');
		if (!in_array($vendor, ['keyframes', '-webkit-keyframes'], true)) {
			$this->error('forbidden_at_rule', "@{$vendor} is not allowed (allowed: @media, @supports, @container, @starting-style, @keyframes).", $offset);
			return '';
		}
		$name = self::keyframeName($rule->getAnimationName());
		if ($name === null) {
			$this->error('bad_keyframes_name', '@keyframes needs a name: letters, digits, "-", "_" (up to 64 characters).', $offset);
			return '';
		}
		$scoped = $this->keyframes[$name] ?? ($this->keyframePrefix . $name);
		$body = '';
		foreach ($rule->getContents() as $frame) {
			if (!$frame instanceof DeclarationBlock) {
				$this->error('bad_keyframe', 'Only keyframe selectors (from, to, 50%) are allowed inside @keyframes.', $this->locate($frame->getLineNumber()));
				continue;
			}
			try {
				$stops = array_map(static fn ($s): string => $s->render(OutputFormat::createCompact()), $frame->getSelectors());
				$sel = self::keyframeSelectors(implode(',', $stops));
			} catch (CssError $e) {
				$this->error($e->reason, $e->getMessage(), $this->locate($frame->getLineNumber()));
				continue;
			}
			$decls = $this->declarations($frame, true);
			if ($decls !== '') {
				$body .= $sel . '{' . $decls . '}';
			}
		}
		return '@keyframes ' . $scoped . '{' . $body . '}';
	}

	/** "from, 50%, to" → "0%,50%,100%" @throws CssError */
	public static function keyframeSelectors(string $prelude): string
	{
		$out = [];
		foreach (explode(',', $prelude) as $part) {
			$part = strtolower(trim($part));
			if ($part === 'from' || $part === 'to') {
				$out[] = $part === 'from' ? '0%' : '100%';
				continue;
			}
			if (!preg_match('/^(\d+(?:\.\d+)?|\.\d+)%$/D', $part, $m) || (float) $m[1] > 100) {
				throw new CssError('bad_keyframe', 'Keyframe selectors are from, to or percentages 0%–100%.', ['from', 'to', '0%…100%']);
			}
			$out[] = (new Size((float) $m[1], '%'))->render(OutputFormat::createCompact());
		}
		return implode(',', $out);
	}

	/** Declarations of a block → "prop:value;prop:value" (invalid ones reported and skipped). */
	private function declarations(DeclarationBlock $block, bool $keyframe): string
	{
		$out = [];
		foreach ($block->getDeclarations() as $d) {
			$name = $d->getPropertyName();
			$offset = $this->declarationOffset($d);
			$prop = PropertyCatalog::isCustomProperty($name) ? $name : strtolower($name);
			$r = $this->values->compileParsed($prop, $d->getValue(), $d->getIsImportant(), ['keyframes' => $this->keyframes]);
			if (!$r['ok']) {
				$this->error($r['reason'], "\"{$name}\": " . $r['message'], $offset);
				continue;
			}
			if ($keyframe && $r['important']) {
				$this->error('important_in_keyframes', '!important is ignored inside @keyframes — remove it.', $offset);
				continue;
			}
			$out[] = $prop . ':' . $r['css'] . ($r['important'] ? '!important' : '');
		}
		return implode(';', $out);
	}
}
