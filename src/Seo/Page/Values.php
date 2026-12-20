<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

/**
 * Value helpers: prices and numbers in visible text, ISO dates. Only what the text states is taken — an
 * ambiguous currency sign or word ("$", "¥", "dollar") gives no currency, a text with several numbers or a range
 * ("от 3 900", "1 000–2 000") gives no price (no invented values).
 */
final class Values
{
	/** Unambiguous currency signs and words → ISO 4217. */
	private const SIGNS = ['฿' => 'THB', '₽' => 'RUB', '€' => 'EUR', '£' => 'GBP', '₹' => 'INR', '₺' => 'TRY', '₫' => 'VND', '₩' => 'KRW', '₴' => 'UAH', '₸' => 'KZT', 'US$' => 'USD'];

	/** Currency words: whole words only ("евро", not "европейский"). */
	private const WORDS = ['руб' => 'RUB', 'руб.' => 'RUB', 'рублей' => 'RUB', 'рубля' => 'RUB', 'рубль' => 'RUB', 'бат' => 'THB', 'батов' => 'THB', 'бата' => 'THB', 'baht' => 'THB', 'евро' => 'EUR', 'euro' => 'EUR', 'euros' => 'EUR'];

	/** Words and signs of a range or an approximate price: "от", "from", "до", "to", "–", "-". */
	private const RANGE_RE = '/(?<![\p{L}])(от|from|до|to|up to|starting|около|approx)(?![\p{L}])|\d\s*[–—-]\s*\d|[–—]/iu';

	private const ISO = ['THB', 'USD', 'EUR', 'RUB', 'GBP', 'CNY', 'JPY', 'INR', 'AUD', 'SGD', 'MYR', 'IDR', 'VND', 'KRW', 'HKD', 'AED', 'TRY', 'CHF', 'CAD', 'NZD', 'KZT', 'UAH', 'BYN', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'ILS', 'PHP', 'LAK', 'KHR', 'MMK'];

	private const NUMBER_RE = '/(?<![\d.,])(\d{1,3}(?:[ \x{00A0}\x{2009}\x{202F},.]\d{3})+|\d+)(?:([.,])(\d{1,2}))?(?![\d])/u';

	/**
	 * The price a text states: exactly one number, no range or "from/to" words, and the currency if the text
	 * states it unambiguously. Anything else — null (not marked up).
	 *
	 * @return array{amount: int|float, currency: ?string}|null
	 */
	public static function price(string $text): ?array
	{
		$nums = self::numbers($text, 2);
		if (count($nums) !== 1 || preg_match(self::RANGE_RE, $text) === 1) {
			return null;
		}
		return ['amount' => $nums[0], 'currency' => self::currency($text)];
	}

	public static function currency(string $text): ?string
	{
		if (preg_match_all('/(?<![A-Z])([A-Z]{3})(?![A-Z])/', $text, $m) > 0) {
			foreach ($m[1] as $code) {
				if (in_array($code, self::ISO, true)) {
					return $code;
				}
			}
		}
		$lower = mb_strtolower($text);
		foreach (self::SIGNS as $sign => $code) {
			if (str_contains($lower, mb_strtolower($sign))) {
				return $code;
			}
		}
		foreach (self::WORDS as $word => $code) {
			if (preg_match('/(?<![\p{L}])' . preg_quote($word, '/') . '(?![\p{L}])/u', $lower) === 1) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * Numbers written in a text ("3 900", "3,900", "1 250.50", "12,5") as int|float, in order.
	 *
	 * @return list<int|float>
	 */
	public static function numbers(string $text, int $limit = 1000): array
	{
		if (preg_match_all(self::NUMBER_RE, $text, $mm, PREG_SET_ORDER) === 0) {
			return [];
		}
		$out = [];
		foreach ($mm as $m) {
			$int = (string) preg_replace('/[ \x{00A0}\x{2009}\x{202F},.]/u', '', $m[1]);
			$dec = $m[3] ?? '';
			$out[] = $dec !== '' ? (float) ($int . '.' . $dec) : (int) $int;
			if (count($out) >= $limit) {
				break;
			}
		}
		return $out;
	}

	/** A number of a JSON-LD value (3900, "3900", "3900.00", "3 900 ฿") or null. */
	public static function toNumber(mixed $v): int|float|null
	{
		if (is_int($v) || is_float($v)) {
			return $v;
		}
		if (is_string($v)) {
			if (is_numeric(trim($v))) {
				return trim($v) + 0;
			}
			$n = self::numbers($v, 1);
			return $n[0] ?? null;
		}
		return null;
	}

	/** Same number (cents tolerance). */
	public static function sameNumber(int|float $a, int|float $b): bool
	{
		return abs((float) $a - (float) $b) < 0.005;
	}

	/** RFC 3339 date-time → ISO 8601 with offset (no offset — UTC); a valid date stays a date; anything else — null. */
	public static function isoDate(mixed $v): ?string
	{
		if (!is_string($v) || trim($v) === '') {
			return null;
		}
		$v = trim($v);
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1) {
			return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
		}
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/iD', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			return null;
		}
		try {
			return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->format(DATE_ATOM);
		} catch (\Throwable) {
			return null;
		}
	}

	/** Timestamp of an ISO date / date-time (a bare date — its start in UTC, or its end with $endOfDay), or null. */
	public static function timestamp(mixed $v, bool $endOfDay = false): ?int
	{
		$iso = self::isoDate($v);
		if ($iso === null) {
			return null;
		}
		$t = (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))->getTimestamp();
		return $endOfDay && strlen($iso) === 10 ? $t + 86400 : $t;
	}
}
