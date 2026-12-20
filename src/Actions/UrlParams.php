<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Core\Defaults;

/**
 * URL parameter rules: the built-in base (default actions.url_params) ⊕ the url_params
 * resource named by "ref" ⊕ the fields of the inheritable setting actions.url_params (constructor → project →
 * landing; a more specific level replaces the whole value; the Resolver gives the computed value) ⊕ the url_params of an
 * action (no ref). "deny" lists add up;
 * the locked list actions.url_params_deny (personal and service parameters, the site's reserved ones) always
 * applies. The browser applies the result over the cached HTML (assets/js/events.js).
 *
 * Rules: {allow: list, deny: list, internal: bool, external: bool, hosts: list, mode: merge|replace}.
 */
final class UrlParams
{
	public const SETTING = 'actions.url_params';
	public const DENY = 'actions.url_params_deny';

	public const BASE = [
		'allow' => ['utm_*', 'gclid', 'gbraid', 'wbraid', 'yclid', 'ysclid', 'fbclid', 'msclkid', 'ttclid'],
		'deny' => [],
		'internal' => true,
		'external' => false,
		'hosts' => [],
		'mode' => 'merge',
	];

	/** Personal and service names, by masks ("*" — any characters); case does not matter. */
	public const LOCKED_DENY = [
		'trl_*', '_wpnonce', 'nonce', 'phpsessid', 'sid', 'code', 'key', 'api_key', 'apikey', 'signature',
		'*email*', '*e-mail*', 'mail', '*phone*', 'tel', '*token*', '*pass*', 'pwd', '*secret*', '*session*', '*auth*', '*login*',
		'name', '*_name', 'fio', 'address', 'birthday', 'user[*', 'user', 'username',
	];

	public function __construct(private readonly ?Defaults $defaults = null)
	{
	}

	/**
	 * @param mixed $setting computed value of actions.url_params (object or null)
	 * @param callable(string): mixed $resource payload of a url_params resource by id (null — not available)
	 */
	public function page(mixed $setting, callable $resource): array
	{
		$setting = is_array($setting) ? $setting : [];
		$base = self::BASE;
		if (is_string($setting['ref'] ?? null)) {
			$payload = $resource($setting['ref']);
			if (is_array($payload)) {
				$base = self::over($base, $payload);
			}
		}
		return $this->finish(self::over($base, $setting));
	}

	/** Rules of one action: the page rules with the action's url_params over them. */
	public function action(array $page, mixed $own): array
	{
		return is_array($own) && $own !== [] ? $this->finish(self::over($page, $own)) : $page;
	}

	/** Every denied name: locked + rules. @return list<string> */
	public function locked(): array
	{
		$d = $this->defaults !== null && $this->defaults->has(self::DENY) ? $this->defaults->get(self::DENY) : self::LOCKED_DENY;
		return array_values(array_filter(is_array($d) ? $d : self::LOCKED_DENY, 'is_string'));
	}

	private static function over(array $base, array $over): array
	{
		foreach (['allow', 'internal', 'external', 'hosts', 'mode'] as $k) {
			if (array_key_exists($k, $over)) {
				$base[$k] = $over[$k];
			}
		}
		if (is_array($over['deny'] ?? null)) {
			$base['deny'] = [...(array) ($base['deny'] ?? []), ...$over['deny']];
		}
		return $base;
	}

	private function finish(array $r): array
	{
		$list = static fn (mixed $v): array => array_values(array_unique(array_filter(is_array($v) ? $v : [], 'is_string')));
		return [
			'allow' => array_values(array_filter($list($r['allow'] ?? []), static fn (string $n): bool => trim($n, '*') !== '')),
			'deny' => $list([...$this->locked(), ...(array) ($r['deny'] ?? [])]),
			'internal' => (bool) ($r['internal'] ?? true),
			'external' => (bool) ($r['external'] ?? false),
			'hosts' => array_values(array_filter(array_map('strtolower', $list($r['hosts'] ?? [])))),
			'mode' => ($r['mode'] ?? 'merge') === 'replace' ? 'replace' : 'merge',
		];
	}
}
