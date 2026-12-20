<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Bundle;

/**
 * Pure helpers of the bundle: removal of secrets and re-pointing of identifiers on import.
 */
final class BundleData
{
	public const FORMAT = 1;

	/** Normalized key names (lower case, without "-" and "_") that hold secrets: never exported. */
	private const SECRET_KEYS = ['secret', 'clientsecret', 'apisecret', 'secretkey', 'accesskey', 'accesstoken', 'refreshtoken', 'authtoken',
		'apitoken', 'bottoken', 'idtoken', 'webhooktoken', 'bearer', 'bearertoken', 'tokensecret', 'password', 'passwd', 'apikey', 'privatekey',
		'credentials', 'authorization'];

	/** Endings of normalized key names that hold secrets ("stripe_secret_key", "smtpPassword"…). */
	private const SECRET_ENDINGS = ['secret', 'secretkey', 'password', 'privatekey', 'apikey', 'apitoken', 'accesstoken', 'credentials'];

	/** Dictionaries keyed by identifiers (a node "wifi-password", a variable "wifi_password"): their own keys are ids, not secrets. */
	private const ID_MAPS = ['nodes', 'actions', 'events', 'variables', 'tokens', 'keyframes', 'breakpoints', 'resources', 'integrations'];

	public static function isSecretKey(string $key): bool
	{
		$k = str_replace(['-', '_'], '', strtolower($key));
		if (in_array($k, self::SECRET_KEYS, true)) {
			return true;
		}
		foreach (self::SECRET_ENDINGS as $end) {
			if (str_ends_with($k, $end)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove secret keys from a value; $removed collects their JSON Pointers. The keys of a dictionary of
	 * identifiers (ID_MAPS: tree nodes, actions, variables…) are not checked, the values under them are.
	 *
	 * @param list<string> $removed
	 * @param bool $idKeys $value is a dictionary of identifiers
	 */
	public static function redact(mixed $value, string $path, array &$removed, bool $idKeys = false): mixed
	{
		if (!is_array($value)) {
			return $value;
		}
		foreach ($value as $k => $v) {
			$p = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $k);
			if (!$idKeys && is_string($k) && self::isSecretKey($k)) {
				unset($value[$k]);
				$removed[] = $p;
				continue;
			}
			$value[$k] = self::redact($v, $p, $removed, !$idKeys && is_string($k) && in_array($k, self::ID_MAPS, true));
		}
		return $value;
	}

	/**
	 * Re-point identifiers: string values and object keys equal to a mapped id (resources, landings,
	 * templates), attachment ids of media references ({"attachment": 12, "sources": [{"attachment": 13}]}).
	 * With $dropped given, a media reference whose attachment is not mapped is removed (its path is added).
	 *
	 * @param array<string, string> $ids source id => target id
	 * @param array<string, int> $media source attachment id => target attachment id
	 * @param list<string>|null $dropped
	 */
	public static function remap(mixed $value, array $ids, array $media, ?array &$dropped = null, string $path = ''): mixed
	{
		if (is_string($value)) {
			return $ids[$value] ?? $value;
		}
		if (!is_array($value)) {
			return $value;
		}
		$att = $value['attachment'] ?? null;
		if (is_int($att) || (is_string($att) && ctype_digit($att))) {
			if (isset($media[(string) $att])) {
				$value['attachment'] = $media[(string) $att];
			} elseif ($dropped !== null) {
				$dropped[] = $path;
				return null;
			}
		}
		$list = array_is_list($value);
		$out = [];
		foreach ($value as $k => $v) {
			if ($k === 'attachment') {
				$out[$k] = $v;
				continue;
			}
			$p = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $k);
			$r = self::remap($v, $ids, $media, $dropped, $p);
			if ($r === null && $v !== null && $dropped !== null && end($dropped) === $p) {
				continue;   // a dropped media reference
			}
			$key = is_string($k) && isset($ids[$k]) ? $ids[$k] : $k;
			$out[$key] = $r;
		}
		return $list ? array_values($out) : $out;
	}

	/**
	 * Ids from a set that a value mentions (string values and object keys).
	 *
	 * @param array<string, mixed> $known
	 * @return list<string>
	 */
	public static function mentions(mixed $value, array $known): array
	{
		$found = [];
		$walk = static function (mixed $v) use (&$walk, &$found, $known): void {
			if (is_string($v)) {
				if (isset($known[$v])) {
					$found[$v] = true;
				}
				return;
			}
			if (is_array($v)) {
				foreach ($v as $k => $x) {
					if (is_string($k) && isset($known[$k])) {
						$found[$k] = true;
					}
					$walk($x);
				}
			}
		};
		$walk($value);
		return array_keys($found);
	}

	/** Attachment ids of media references in a value. @return list<int> */
	public static function attachments(mixed $value): array
	{
		$found = [];
		$walk = static function (mixed $v) use (&$walk, &$found): void {
			if (!is_array($v)) {
				return;
			}
			foreach ($v as $k => $x) {
				if ($k === 'attachment' && (is_int($x) || (is_string($x) && ctype_digit($x)))) {
					$found[(int) $x] = true;
				} else {
					$walk($x);
				}
			}
		};
		$walk($value);
		return array_keys($found);
	}
}
