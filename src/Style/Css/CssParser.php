<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Css;

use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\CSSList\Document;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\OutputFormat;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Parser;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Parsing\SourceException;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Parsing\UnexpectedEOFException;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Property\Selector;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\RuleSet\DeclarationBlock;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Settings;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\CSSString;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Size;
use AsiaDevTeam\LandingBuilder\Vendor\Sabberworm\CSS\Value\Value;

/**
 * CSS parsing and serialization by sabberworm/php-css-parser (vendor-prefixed). The module's policy
 * (CssValueValidator, Selectors, Conditions, CustomCss) is applied to the library's tree.
 *
 * Done here, because the library does not do it:
 * - preprocessing (CSS Syntax §3.3): CR LF, CR, FF → LF, NUL → U+FFFD. The library keeps a raw CR
 *   inside a string, the browser ends the string there — the output would be read differently;
 * - units: the library knows a short list ("100dvw" would become "100 dvw", "100svw" — "100s vw");
 *   the units of PropertyCatalog are added to its table;
 * - strings: the library escapes only "\", the quote and LF (as "\A", glued to the next character);
 *   string() writes LF so that the next character cannot extend the escape, "<" as \3c (no output
 *   can close <style>) and other control characters as U+FFFD.
 */
final class CssParser
{
	/** A quoted string (no raw line breaks). */
	public const STRING = '"(?:[^"\\\\\n]|\\\\[^\n])*+"|\'(?:[^\'\\\\\n]|\\\\[^\n])*+\'';

	public static function preprocess(string $css): string
	{
		return str_replace(["\r\n", "\r", "\f", "\0"], ["\n", "\n", "\n", "\u{FFFD}"], $css);
	}

	/** @throws \Throwable the library's exception (strict mode: SourceException on the first syntax error) */
	public static function document(string $css, bool $strict): Document
	{
		self::units();
		$settings = Settings::create();
		if ($strict) {
			$settings->beStrict();
		}
		return (new Parser($css, $settings))->parse();
	}

	/**
	 * One declaration value (preprocessed) → [value tree, !important].
	 *
	 * @return array{0:Value|string, 1:bool}
	 * @throws CssError
	 */
	public static function value(string $value): array
	{
		try {
			$doc = self::document('a{x:' . self::protectColorFunctions($value)[0] . '}', true);
		} catch (\Throwable $e) {
			$err = self::syntaxError($e, $value, 'bad_token');
			if ($err->reason === 'bad_color') {
				throw $err;
			}
			if (substr_count($value, '(') !== substr_count($value, ')')) {
				throw new CssError('unbalanced', 'Unclosed bracket or function.');
			}
			throw new CssError('bad_token', 'Not a valid value — ";", "{", "}", "@", "<" and unclosed strings, comments, url() are not allowed. ' . $err->getMessage());
		}
		$items = $doc->getContents();
		$decls = count($items) === 1 && $items[0] instanceof DeclarationBlock ? $items[0]->getDeclarations() : [];
		if (count($decls) !== 1 || $decls[0]->getPropertyName() !== 'x' || $decls[0]->getValue() === null) {
			throw new CssError('bad_token', 'A value cannot contain ";", "{" or "}".');
		}
		return [$decls[0]->getValue(), $decls[0]->getIsImportant()];
	}

	/**
	 * rgb()/hsl() before the library: it rewrites them to the comma form, wrong with var() and "/"
	 * alpha ("rgb(var(--x) / .5)" → "rgb(var(--x),.5)"). With the first letter escaped ("\72gb(") the
	 * library reads them as plain functions and keeps the author's separators; the escape decodes to
	 * the same letter (inside strings too).
	 *
	 * @return array{0:string, 1:list<int>} the text and the byte offsets (in it) where 2 bytes were inserted
	 */
	public static function protectColorFunctions(string $css): array
	{
		$out = '';
		$inserted = [];
		$last = 0;
		if (preg_match_all('/(?<![A-Za-z0-9_\x80-\xFF\\\\-])(?:[rR](?=[gG][bB][aA]?\()|[hH](?=[sS][lL][aA]?\())/', $css, $m, PREG_OFFSET_CAPTURE)) {
			foreach ($m[0] as [$letter, $offset]) {
				$out .= substr($css, $last, $offset - $last);
				$inserted[] = strlen($out);
				$out .= '\\' . dechex(ord($letter));
				$last = $offset + 1;
			}
		}
		return [$out . substr($css, $last), $inserted];
	}

	/**
	 * A selector list (preprocessed) → the library's selectors.
	 *
	 * @return list<Selector>
	 * @throws CssError
	 */
	public static function selectors(string $text): array
	{
		try {
			$block = new DeclarationBlock();
			$block->setSelectors($text);
			return array_values($block->getSelectors());
		} catch (\Throwable) {
			if (str_contains((string) preg_replace('/' . self::STRING . '/', '""', $text), '&')) {
				throw new CssError('nesting_not_supported', 'Nesting (&) is not supported: write full selectors.');
			}
			throw new CssError('bad_selector', 'Not a valid selector: ' . self::short($text) . '.');
		}
	}

	/**
	 * Parts of a list split by top-level commas (parentheses, brackets and quoted strings respected);
	 * null if parentheses, brackets or quotes are not balanced.
	 *
	 * @return list<string>|null
	 */
	public static function splitList(string $text): ?array
	{
		$atom = '(?<g>\((?:[^()\[\]"\'\\\\]++|\\\\.|' . self::STRING . '|(?&g)|(?&b))*+\))|(?<b>\[(?:[^()\[\]"\'\\\\]++|\\\\.|' . self::STRING . '|(?&g)|(?&b))*+\])|' . self::STRING . '|\\\\.|[^,()\[\]"\'\\\\]++';
		$parts = [];
		$cur = '';
		$i = 0;
		$n = strlen($text);
		while ($i < $n) {
			if ($text[$i] === ',') {
				$parts[] = $cur;
				$cur = '';
				$i++;
				continue;
			}
			if (preg_match('/\G(?:' . $atom . ')/su', $text, $m, 0, $i) !== 1 || $m[0] === '') {
				return null;
			}
			$cur .= $m[0];
			$i += strlen($m[0]);
		}
		$parts[] = $cur;
		return $parts;
	}

	/** A CSS string literal (font names, URLs of the module) — rendered by the library, see the class doc. */
	public static function string(string $s): string
	{
		return self::render(new CSSString(self::stringContent($s)));
	}

	/** String content prepared for the library's renderer (see the class doc). */
	public static function stringContent(string $s): string
	{
		$s = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', "\u{FFFD}", self::preprocess($s));
		return str_replace("\n", "\n ", $s);
	}

	/** Compact rendering by the library; "<" can only be inside strings there — written as \3c. */
	public static function render(Value|string $value): string
	{
		$css = is_string($value) ? $value : $value->render(OutputFormat::createCompact());
		return str_replace('<', '\\3c ', $css);
	}

	/** The library's exception → CssError with a reason (best effort: the library gives a message and a line). */
	public static function syntaxError(\Throwable $e, string $source, string $default): CssError
	{
		$m = $e->getMessage();
		$reason = match (true) {
			str_contains($m, 'Invalid hex color value') => 'bad_color',
			str_contains($m, 'Unopened {') => 'unexpected_brace',
			preg_match('/Selector component is not valid: `[^`]*&/', $m) === 1 => 'nesting_not_supported',
			$e instanceof UnexpectedEOFException, str_contains($m, 'Unexpected end of document') => preg_match('#/\*(?:(?!\*/).)*$#s', $source) === 1 ? 'unterminated_comment' : 'unexpected_end',
			default => $default,
		};
		$text = match ($reason) {
			'unterminated_comment' => 'Unterminated comment.',
			'unexpected_end' => 'Unexpected end: a string, a bracket or a block is not closed.',
			'unbalanced' => 'Unclosed bracket or function.',
			'nesting_not_supported' => 'Nesting (&) is not supported: write full selectors.',
			'unexpected_brace' => 'Unexpected "}".',
			default => 'CSS syntax error: ' . rtrim((string) preg_replace('/ \[line no: \d+\]$/', '', $m), '.') . '.',
		};
		return new CssError($reason, $text);
	}

	/** Line of the library's exception, if it has one. */
	public static function errorLine(\Throwable $e): ?int
	{
		return $e instanceof SourceException ? $e->getLineNumber() : null;
	}

	/** Line and column (1-based, column in characters) of a byte offset. */
	public static function position(string $source, int $offset): array
	{
		$offset = max(0, min($offset, strlen($source)));
		$before = substr($source, 0, $offset);
		$lastNl = strrpos($before, "\n");
		return [
			'line' => substr_count($before, "\n") + 1,
			'column' => mb_strlen($lastNl === false ? $before : substr($before, $lastNl + 1), 'UTF-8') + 1,
			'offset' => $offset,
		];
	}

	/** Byte offset of a character index (the library counts characters). */
	public static function byteOffset(string $source, int $chars): int
	{
		return strlen(mb_substr($source, 0, max(0, $chars), 'UTF-8'));
	}

	/** Byte offset where a 1-based line starts. */
	public static function lineStart(string $source, int $line): int
	{
		$offset = 0;
		for ($l = 1; $l < $line; $l++) {
			$nl = strpos($source, "\n", $offset);
			if ($nl === false) {
				return strlen($source);
			}
			$offset = $nl + 1;
		}
		return $offset;
	}

	private static function short(string $s): string
	{
		return '"' . (mb_strlen($s) > 60 ? mb_substr($s, 0, 60) . '…' : $s) . '"';
	}

	/** The units of PropertyCatalog in the library's unit table (once per request). */
	private static function units(): void
	{
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;
		$units = [...PropertyCatalog::LENGTH_UNITS, ...PropertyCatalog::ANGLE_UNITS, ...PropertyCatalog::TIME_UNITS, ...PropertyCatalog::RESOLUTION_UNITS, ...PropertyCatalog::FLEX_UNITS];
		\Closure::bind(static function () use ($units): void {
			$table = self::getSizeUnits();
			foreach ($units as $unit) {
				$table[strlen($unit)][$unit] = $unit;
			}
			krsort($table, SORT_NUMERIC);
			self::$SIZE_UNITS = $table;
		}, null, Size::class)();
	}
}
