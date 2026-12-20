<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * JSON for the module: objects are decoded to associative arrays, encoding keeps Unicode,
 * slashes and "1.0" as they are.
 *
 * PHP arrays cannot tell `[]` from `{}`: an empty array is both an empty list and an empty
 * object (isList([]) is true, isAssoc([]) is false). Where an empty object must come out as
 * `{}`, use \stdClass (Schema\SchemaRegistry::normalize() does that by the schema). Likewise an
 * object whose keys are exactly "0", "1", … decodes to a list.
 */
final class Json
{
	public const ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
	public const MAX_DEPTH = 512;

	/**
	 * Decode JSON; objects become associative arrays.
	 *
	 * @throws TrlException trl_invalid_json: message with line, column and byte offset of the error;
	 *                      extra.position = { offset, line, column }; item reason — syntax, depth,
	 *                      control_character, invalid_utf8, invalid_utf16.
	 */
	public static function decode(string $json): mixed
	{
		try {
			return json_decode($json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw self::decodeError($json, $e);
		}
	}

	/**
	 * Encode with ENCODE_FLAGS (+ pretty print).
	 *
	 * @throws \JsonException value that cannot be encoded (invalid UTF-8, INF/NAN, resources)
	 */
	public static function encode(mixed $value, bool $pretty = false): string
	{
		return json_encode($value, self::ENCODE_FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0), self::MAX_DEPTH);
	}

	/** A JSON array: a PHP list, including []. */
	public static function isList(mixed $value): bool
	{
		return is_array($value) && array_is_list($value);
	}

	/** A non-empty array with keys that are not 0..n-1 (a JSON object for sure). */
	public static function isAssoc(mixed $value): bool
	{
		return is_array($value) && !array_is_list($value);
	}

	/** Can be a JSON object: an associative array, [] or \stdClass. */
	public static function isObject(mixed $value): bool
	{
		return $value instanceof \stdClass || (is_array($value) && ($value === [] || !array_is_list($value)));
	}

	/**
	 * JSON equality (RFC 6902 "test"): numbers by value (1 == 1.0), objects regardless of key
	 * order, arrays element by element; \stdClass equals the same associative array; [] == {}.
	 */
	public static function equals(mixed $a, mixed $b): bool
	{
		if ($a instanceof \stdClass) {
			$a = get_object_vars($a);
		}
		if ($b instanceof \stdClass) {
			$b = get_object_vars($b);
		}
		if (is_array($a) || is_array($b)) {
			if (!is_array($a) || !is_array($b) || count($a) !== count($b)) {
				return false;
			}
			$list = array_is_list($a);
			if ($list !== array_is_list($b)) {
				return false;
			}
			foreach ($a as $k => $v) {
				if (!array_key_exists($k, $b) || !self::equals($v, $b[$k])) {
					return false;
				}
			}
			return true;
		}
		if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
			return $a == $b;
		}
		return $a === $b;
	}

	private static function decodeError(string $json, \JsonException $e): TrlException
	{
		$reason = match ($e->getCode()) {
			JSON_ERROR_DEPTH => 'depth',
			JSON_ERROR_CTRL_CHAR => 'control_character',
			JSON_ERROR_UTF8 => 'invalid_utf8',
			JSON_ERROR_UTF16 => 'invalid_utf16',
			default => 'syntax',
		};
		$message = 'Invalid JSON: ' . $e->getMessage();
		$extra = [];
		$found = self::locate($json);
		if ($found !== null) {
			[$offset, $detail] = $found;
			// The scanner is more precise than json_last_error() (an unterminated string is a "control character error" there).
			$reason = match (true) {
				str_starts_with($detail, 'nesting deeper') => 'depth',
				str_starts_with($detail, 'control character') => 'control_character',
				str_starts_with($detail, 'invalid UTF-8') => 'invalid_utf8',
				str_starts_with($detail, 'unpaired UTF-16') => 'invalid_utf16',
				default => 'syntax',
			};
			$before = substr($json, 0, $offset);
			$line = substr_count($before, "\n") + 1;
			$nl = strrpos($before, "\n");
			$column = mb_strlen($nl === false ? $before : substr($before, $nl + 1), 'UTF-8') + 1;
			$message .= " at line {$line}, column {$column} (byte {$offset}): {$detail}";
			$extra['position'] = ['offset' => $offset, 'line' => $line, 'column' => $column];
		}
		return new TrlException('trl_invalid_json', $message, [Errors::item('trl_invalid_json', $message, null, null, $reason)], null, $extra);
	}

	/**
	 * Where the JSON breaks: [byte offset, what is wrong], null if the scanner finds no error.
	 * Runs only after json_decode() has failed.
	 *
	 * @return array{0:int, 1:string}|null
	 */
	private static function locate(string $s): ?array
	{
		$p = 0;
		$n = strlen($s);
		try {
			self::ws($s, $p, $n);
			self::value($s, $p, $n, 0);
			self::ws($s, $p, $n);
			if ($p < $n) {
				throw new \UnexpectedValueException('unexpected ' . self::describe($s, $p) . ' after the JSON value', $p);
			}
		} catch (\UnexpectedValueException $e) {
			return [$e->getCode(), $e->getMessage()];
		}
		return null;
	}

	private static function ws(string $s, int &$p, int $n): void
	{
		while ($p < $n && ($s[$p] === ' ' || $s[$p] === "\t" || $s[$p] === "\n" || $s[$p] === "\r")) {
			$p++;
		}
	}

	/** $depth — containers already open around this value. */
	private static function value(string $s, int &$p, int $n, int $depth): void
	{
		if ($p >= $n) {
			throw new \UnexpectedValueException('unexpected end of input, expected a value', $p);
		}
		$c = $s[$p];
		if ($c === '{' || $c === '[') {
			// json_decode($s, depth: 512) allows 511 nested containers (the innermost values count as one more level).
			if ($depth + 1 >= self::MAX_DEPTH) {
				throw new \UnexpectedValueException('nesting deeper than ' . (self::MAX_DEPTH - 1) . ' levels', $p);
			}
			$close = $c === '{' ? '}' : ']';
			$p++;
			self::ws($s, $p, $n);
			if ($p < $n && $s[$p] === $close) {
				$p++;
				return;
			}
			while (true) {
				self::ws($s, $p, $n);
				if ($c === '{') {
					if ($p >= $n || $s[$p] !== '"') {
						throw new \UnexpectedValueException('expected a property name in double quotes, got ' . self::describe($s, $p), $p);
					}
					self::string($s, $p, $n);
					self::ws($s, $p, $n);
					if ($p >= $n || $s[$p] !== ':') {
						throw new \UnexpectedValueException("expected ':' after the property name, got " . self::describe($s, $p), $p);
					}
					$p++;
					self::ws($s, $p, $n);
				}
				self::value($s, $p, $n, $depth + 1);
				self::ws($s, $p, $n);
				if ($p < $n && $s[$p] === ',') {
					$p++;
					continue;
				}
				if ($p < $n && $s[$p] === $close) {
					$p++;
					return;
				}
				throw new \UnexpectedValueException("expected ',' or '{$close}', got " . self::describe($s, $p), $p);
			}
		}
		if ($c === '"') {
			self::string($s, $p, $n);
			return;
		}
		if ($c === '-' || ($c >= '0' && $c <= '9')) {
			self::number($s, $p, $n);
			return;
		}
		foreach (['true', 'false', 'null'] as $literal) {
			if ($c === $literal[0]) {
				if (substr($s, $p, strlen($literal)) !== $literal) {
					throw new \UnexpectedValueException("invalid literal, expected '{$literal}'", $p);
				}
				$p += strlen($literal);
				return;
			}
		}
		throw new \UnexpectedValueException('unexpected ' . self::describe($s, $p) . ', expected a value', $p);
	}

	private static function string(string $s, int &$p, int $n): void
	{
		$start = $p;
		$p++;
		while (true) {
			if ($p >= $n) {
				throw new \UnexpectedValueException('unterminated string', $start);
			}
			$o = ord($s[$p]);
			if ($o === 0x22) {
				$p++;
				return;
			}
			if ($o === 0x5C) {
				$e = $s[$p + 1] ?? '';
				if ($e === 'u') {
					$cp = self::hex4($s, $p + 2);
					if ($cp === null) {
						throw new \UnexpectedValueException('invalid \\u escape: expected 4 hex digits', $p);
					}
					if ($cp >= 0xDC00 && $cp <= 0xDFFF) {
						throw new \UnexpectedValueException('unpaired UTF-16 low surrogate', $p);
					}
					if ($cp >= 0xD800 && $cp <= 0xDBFF) {
						$low = substr($s, $p + 6, 2) === '\\u' ? self::hex4($s, $p + 8) : null;
						if ($low === null || $low < 0xDC00 || $low > 0xDFFF) {
							throw new \UnexpectedValueException('unpaired UTF-16 high surrogate', $p);
						}
						$p += 12;
						continue;
					}
					$p += 6;
					continue;
				}
				if ($e === '' || !str_contains('"\\/bfnrt', $e)) {
					throw new \UnexpectedValueException('invalid escape sequence', $p);
				}
				$p += 2;
				continue;
			}
			if ($o < 0x20) {
				throw new \UnexpectedValueException('control character in a string (must be escaped)', $p);
			}
			if ($o >= 0x80) {
				$len = self::utf8Length($s, $p, $n);
				if ($len === 0) {
					throw new \UnexpectedValueException('invalid UTF-8 byte sequence', $p);
				}
				$p += $len;
				continue;
			}
			$p++;
		}
	}

	private static function number(string $s, int &$p, int $n): void
	{
		$start = $p;
		if ($s[$p] === '-') {
			$p++;
		}
		if ($p >= $n || $s[$p] < '0' || $s[$p] > '9') {
			throw new \UnexpectedValueException('invalid number', $start);
		}
		if ($s[$p] === '0') {
			$p++;
			if ($p < $n && $s[$p] >= '0' && $s[$p] <= '9') {
				throw new \UnexpectedValueException('invalid number: leading zeros are not allowed', $start);
			}
		} else {
			while ($p < $n && $s[$p] >= '0' && $s[$p] <= '9') {
				$p++;
			}
		}
		if ($p < $n && $s[$p] === '.') {
			$p++;
			if ($p >= $n || $s[$p] < '0' || $s[$p] > '9') {
				throw new \UnexpectedValueException('invalid number: digits expected after the decimal point', $start);
			}
			while ($p < $n && $s[$p] >= '0' && $s[$p] <= '9') {
				$p++;
			}
		}
		if ($p < $n && ($s[$p] === 'e' || $s[$p] === 'E')) {
			$p++;
			if ($p < $n && ($s[$p] === '+' || $s[$p] === '-')) {
				$p++;
			}
			if ($p >= $n || $s[$p] < '0' || $s[$p] > '9') {
				throw new \UnexpectedValueException('invalid number: digits expected in the exponent', $start);
			}
			while ($p < $n && $s[$p] >= '0' && $s[$p] <= '9') {
				$p++;
			}
		}
	}

	private static function hex4(string $s, int $at): ?int
	{
		$h = substr($s, $at, 4);
		return strlen($h) === 4 && ctype_xdigit($h) ? (int) hexdec($h) : null;
	}

	/** Length of a valid UTF-8 sequence at $p (1–4), 0 if invalid. */
	private static function utf8Length(string $s, int $p, int $n): int
	{
		$b = ord($s[$p]);
		[$len, $min2, $max2] = match (true) {
			$b >= 0xC2 && $b <= 0xDF => [2, 0x80, 0xBF],
			$b === 0xE0 => [3, 0xA0, 0xBF],
			$b >= 0xE1 && $b <= 0xEC, $b === 0xEE, $b === 0xEF => [3, 0x80, 0xBF],
			$b === 0xED => [3, 0x80, 0x9F],
			$b === 0xF0 => [4, 0x90, 0xBF],
			$b >= 0xF1 && $b <= 0xF3 => [4, 0x80, 0xBF],
			$b === 0xF4 => [4, 0x80, 0x8F],
			default => [0, 0, 0],
		};
		if ($len === 0 || $p + $len > $n) {
			return 0;
		}
		$b2 = ord($s[$p + 1]);
		if ($b2 < $min2 || $b2 > $max2) {
			return 0;
		}
		for ($i = 2; $i < $len; $i++) {
			$bi = ord($s[$p + $i]);
			if ($bi < 0x80 || $bi > 0xBF) {
				return 0;
			}
		}
		return $len;
	}

	private static function describe(string $s, int $p): string
	{
		if ($p >= strlen($s)) {
			return 'end of input';
		}
		$c = $s[$p];
		$o = ord($c);
		if ($o < 0x20 || $o >= 0x7F) {
			return sprintf('byte 0x%02X', $o);
		}
		return "'{$c}'";
	}
}
