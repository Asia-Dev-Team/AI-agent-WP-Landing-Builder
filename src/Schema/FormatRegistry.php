<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Schema;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Helper;

/**
 * Checks for the JSON Schema "format" keyword (applied to strings only); Validator hands them to opis.
 *
 * Built in: date-time, date, time (RFC 3339; time needs an offset), uri, uri-reference
 * (RFC 3986, ASCII only), email, uuid, regex (a pattern opis can compile), hostname
 * (RFC 1123), ipv4, ipv6, json-pointer, safe-url (a link safe to render: see isSafeUrl()).
 * Modules add their own: register('css-length', fn, 'description'). describe() — name →
 * description of every format, for the self-description of the API.
 *
 * "uri" accepts any scheme (javascript:alert(1) is a valid URI): a link that is rendered needs
 * "safe-url".
 *
 * defaults() is the shared registry of the process: Validator without an explicit registry
 * uses it, so formats registered there are seen everywhere. new FormatRegistry() — a separate registry with the built-in formats.
 * reset() drops the shared registry (tests). An unknown format passes (check() returns true):
 * format names are annotations then.
 */
final class FormatRegistry
{
	private static ?self $shared = null;

	/** @var array<string, callable(string): bool> */
	private array $checks = [];

	/** @var array<string, string> */
	private array $descriptions = [];

	public function __construct()
	{
		$builtIn = [
			'date-time' => [self::isDateTime(...), 'RFC 3339 date and time with an offset: 2026-12-31T18:00:00+07:00, 2026-12-31T11:00:00Z.'],
			'date' => [self::isDate(...), 'RFC 3339 full date: 2026-12-31.'],
			'time' => [self::isTime(...), 'RFC 3339 time with an offset: 18:00:00+07:00, 11:00:00Z.'],
			'uri' => [static fn (string $v): bool => self::isUri($v, true), 'Absolute URI (RFC 3986, ASCII), any scheme: not a safe link by itself — use safe-url for links.'],
			'uri-reference' => [static fn (string $v): bool => self::isUri($v, false), 'URI or relative reference (RFC 3986, ASCII), any scheme.'],
			'email' => [static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_EMAIL) !== false, 'E-mail address.'],
			'uuid' => [static fn (string $v): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $v) === 1, 'UUID: 8-4-4-4-12 hex digits.'],
			'regex' => [self::isRegex(...), 'Regular expression (as in "pattern").'],
			'hostname' => [self::isHostname(...), 'Host name (RFC 1123), ASCII: punycode for IDN.'],
			'ipv4' => [static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'IPv4 address.'],
			'ipv6' => [static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false, 'IPv6 address.'],
			'json-pointer' => [JsonPointer::isValid(...), 'JSON Pointer (RFC 6901): "" or "/a/b~1c".'],
			'safe-url' => [self::isSafeUrl(...), 'Link safe to render: absolute http(s) URL, mailto:, tel:, "//host/…" or a relative reference (/path, #anchor, ?query, path). Any other scheme (javascript:, data:, vbscript:, file:, …), control characters and a scheme hidden by spaces or HTML character references are rejected.'],
		];
		foreach ($builtIn as $name => [$check, $description]) {
			$this->checks[$name] = $check;
			$this->descriptions[$name] = $description;
		}
	}

	/** The shared registry (built-in formats + everything modules registered). */
	public static function defaults(): self
	{
		return self::$shared ??= new self();
	}

	/** Forget the shared registry: the next defaults() has the built-in formats only. For tests. */
	public static function reset(): void
	{
		self::$shared = null;
	}

	/** Add or replace a format. $check(string $value): bool; $description — for describe(). */
	public function register(string $name, callable $check, string $description = ''): void
	{
		if ($name === '') {
			throw new \InvalidArgumentException('Format name must not be empty');
		}
		$this->checks[$name] = $check;
		$this->descriptions[$name] = $description;
	}

	public function has(string $name): bool
	{
		return isset($this->checks[$name]);
	}

	/** True if the value is valid for the format; an unknown format → true. */
	public function check(string $name, string $value): bool
	{
		$check = $this->checks[$name] ?? null;
		return $check === null || (bool) $check($value);
	}

	/** @return list<string> */
	public function names(): array
	{
		$names = array_keys($this->checks);
		sort($names);
		return $names;
	}

	/** @return array<string, string> format name → description ("" — none given), by name */
	public function describe(): array
	{
		$out = [];
		foreach ($this->names() as $name) {
			$out[$name] = $this->descriptions[$name] ?? '';
		}
		return $out;
	}

	/** A pattern that does not compile is an invalid value, not a PCRE failure: the compile error is cleared. */
	private static function isRegex(string $v): bool
	{
		$ok = Helper::isValidPattern($v);
		preg_match('/^/', '');
		return $ok;
	}

	private static function isDate(string $v): bool
	{
		return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}

	private static function isTime(string $v): bool
	{
		return preg_match('/^(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:[Zz]|([+-])(\d{2}):(\d{2}))$/D', $v, $m) === 1
			&& self::validTime((int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? '', (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
	}

	private static function isDateTime(string $v): bool
	{
		return preg_match('/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:[Zz]|([+-])(\d{2}):(\d{2}))$/D', $v, $m) === 1
			&& checkdate((int) $m[2], (int) $m[3], (int) $m[1])
			&& self::validTime((int) $m[4], (int) $m[5], (int) $m[6], $m[7] ?? '', (int) ($m[8] ?? 0), (int) ($m[9] ?? 0));
	}

	/** Leap second (:60) only at 23:59 UTC. */
	private static function validTime(int $h, int $i, int $s, string $sign, int $oh, int $om): bool
	{
		if ($h > 23 || $i > 59 || $s > 60 || $oh > 23 || $om > 59) {
			return false;
		}
		if ($s === 60) {
			$offset = ($sign === '-' ? -1 : 1) * ($oh * 60 + $om);
			$utc = (($h * 60 + $i - $offset) % 1440 + 1440) % 1440;
			return $utc === 1439;
		}
		return true;
	}

	private static function isUri(string $v, bool $absolute): bool
	{
		if (preg_match('/[^\x21-\x7E]/', $v) === 1) {
			return false; // spaces, controls, non-ASCII (that is an IRI)
		}
		if (class_exists(\Uri\Rfc3986\Uri::class)) {
			$uri = \Uri\Rfc3986\Uri::parse($v);
			return $uri !== null && (!$absolute || $uri->getScheme() !== null);
		}
		// Without ext/uri: characters and percent-encoding of RFC 3986.
		if (preg_match('/%(?![0-9A-Fa-f]{2})/', $v) === 1 || preg_match('/^[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]*$/D', $v) !== 1) {
			return false;
		}
		return !$absolute || preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $v) === 1;
	}

	private static function isHostname(string $v): bool
	{
		if ($v === '' || strlen($v) > 253) {
			return false;
		}
		foreach (explode('.', $v) as $label) {
			if (strlen($label) > 63 || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/D', $label) !== 1) {
				return false;
			}
		}
		return true;
	}

	/**
	 * safe-url: a link that may go into href/src. Accepted: http:// and https:// with a host,
	 * mailto:…, tel:…, "//host/…" and relative references (/path, #anchor, ?query, path/page).
	 * Rejected: an empty value, invalid UTF-8, control characters (C0, DEL, C1), any other scheme,
	 * and any text before the first "/", "?" or "#" that has a ":" but is not a plain allowed
	 * scheme ("java script:", "java\nscript:"). Leading and trailing whitespace is ignored, as
	 * browsers do. The value is checked once more after decoding HTML character references
	 * (numeric with or without ";", named with ";", repeatedly): "&#106;avascript:…",
	 * "javascript&colon;…", "java&Tab;script:…" are rejected — in case it reaches HTML unescaped.
	 */
	private static function isSafeUrl(string $v): bool
	{
		if (!mb_check_encoding($v, 'UTF-8') || !self::safeUrlForm($v)) {
			return false;
		}
		for ($i = 0; $i < 3 && str_contains($v, '&'); $i++) {
			$decoded = self::decodeEntities($v);
			if ($decoded === $v) {
				break;
			}
			if (!mb_check_encoding($decoded, 'UTF-8') || !self::safeUrlForm($decoded)) {
				return false;
			}
			$v = $decoded;
		}
		return true;
	}

	private static function safeUrlForm(string $v): bool
	{
		$v = trim($v, " \t\n\r\f\v");
		if ($v === '' || preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $v) === 1) {
			return false;
		}
		$head = substr($v, 0, strcspn($v, '/?#'));
		$colon = strpos($head, ':');
		if ($colon === false) {
			return true; // relative reference or "//host/…"
		}
		$scheme = substr($head, 0, $colon);
		if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/D', $scheme) !== 1) {
			return false;
		}
		$scheme = strtolower($scheme);
		$rest = substr($v, $colon + 1);
		return match ($scheme) {
			'http', 'https' => preg_match('#^//[^/?\#\s]#', $rest) === 1,
			'mailto', 'tel' => $rest !== '',
			default => false,
		};
	}

	/** HTML character references as a browser decodes them in an attribute (roughly). */
	private static function decodeEntities(string $v): string
	{
		$v = (string) preg_replace_callback(
			'/&#(?:[xX]([0-9A-Fa-f]{1,8})|([0-9]{1,10}));?/',
			static function (array $m): string {
				$cp = ($m[1] ?? '') !== '' ? (int) hexdec($m[1]) : (int) $m[2];
				return $cp > 0 && $cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF) ? mb_chr($cp, 'UTF-8') : "\u{FFFD}";
			},
			$v,
		);
		return html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}
