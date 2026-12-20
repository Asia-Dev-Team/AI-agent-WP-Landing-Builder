<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Support\Url;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Types\MapLinks;
use AsiaDevTeam\LandingBuilder\Actions\Types\Messengers;
use AsiaDevTeam\LandingBuilder\Schema\FormatRegistry;

/**
 * Builds one action for one place of use: the server link (plain <a href>, works without the client
 * script and analytics), link attributes, the client part (events, forwarding rules, URL template for visit
 * values, app deep link, consent) and issues.
 *
 * Result: { type, href: ?string, target: ?string, rel: list<string>, attrs: array, behaviors: list<string>,
 *   client: array, link: ?{landing_id}, issues: list<{level, code, message, field}> } (+ vis_target: {node, el, persist}
 *   for show / hide / toggle). Client steps: client.vis {op, node, el, persist?}, client.set {name, value, persist?}.
 */
final class ActionBuilder
{
	public const REL = ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc', 'external', 'author', 'help', 'prev', 'next', 'bookmark', 'me', 'alternate'];

	public function __construct(
		private readonly ActionTypes $types,
		private readonly Messengers $messengers,
		private readonly MapLinks $maps,
	) {
	}

	public function build(array $a, BuildContext $bc): array
	{
		$type = is_string($a['type'] ?? null) ? $a['type'] : '';
		$r = ['type' => $type, 'href' => null, 'target' => null, 'rel' => [], 'attrs' => [], 'behaviors' => [], 'client' => ['type' => $type], 'link' => null, 'issues' => []];
		$t = $this->types->get($type);
		if ($t === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_unknown_type', "Unknown action type \"{$type}\" (GET /registry/actions).", 'type');
			return $r;
		}
		$missing = $this->types->missing($a);
		if ($missing !== []) {
			$r['issues'][] = self::issue('error', 'trl_actions_incomplete', "Action of type {$type} needs: " . implode(', ', $missing) . '.', $missing[0]);
			return $r;
		}
		$a = self::placeValues($a, $bc->place);
		if (is_string($a['name'] ?? null) && $a['name'] !== '') {
			$r['client']['name'] = $a['name'];
		}
		if (!$this->types->isBuiltin($type)) {
			$out = ($t['build'])($a, $bc);
			$r['href'] = is_array($out) && is_string($out['href'] ?? null) && self::safeLink($out['href']) ? $out['href'] : null;
			$r['attrs'] = is_array($out) && is_array($out['attrs'] ?? null) ? $out['attrs'] : [];
			foreach (is_array($out) && is_array($out['issues'] ?? null) ? $out['issues'] : [] as $i) {
				if (is_array($i) && is_string($i['code'] ?? null) && in_array($i['level'] ?? null, ['error', 'warning', 'info'], true)) {
					$r['issues'][] = self::issue($i['level'], $i['code'], (string) ($i['message'] ?? $i['code']), is_string($i['field'] ?? null) ? $i['field'] : null);
				}
			}
		} else {
			match ($type) {
				'internal' => $this->internal($a, $bc, $r),
				'external' => $this->external($a, $bc, $r),
				'anchor' => $this->anchor($a, $bc, $r),
				'messenger' => $this->messenger($a, $bc, $r),
				'phone' => $this->tel($a, $r),
				'email' => $this->email($a, $bc, $r),
				'map' => $this->map($a, $bc, $r),
				'modal' => $this->modal($a, $bc, $r),
				'copy' => $this->copy($a, $bc, $r),
				'consent' => $this->consent($a, $r),
				'show', 'hide', 'toggle' => $this->visibility($type, $a, $bc, $r),
				'set_var' => $this->setVar($a, $r),
			};
		}
		if ($r['href'] === null && $t['link'] && is_string($a['fallback'] ?? null) && $a['fallback'] !== '' && empty($r['client']['no_fallback'])) {
			$fb = Url::normalize(Url::substitute($a['fallback'], [], []));
			if (self::safeLink($fb)) {
				$r['href'] = $fb;
			} else {
				$r['issues'][] = self::issue('error', 'trl_actions_bad_url', 'fallback must be an absolute http(s) URL, tel:, mailto: or a site path.', 'fallback');
			}
		}
		unset($r['client']['no_fallback']);
		$this->linkAttrs($a, $t, $bc, $r);
		if (is_array($a['events'] ?? null) && $a['events'] !== []) {
			$r['client']['events'] = array_values(array_filter($a['events'], 'is_string'));
		}
		return $r;
	}

	private function internal(array $a, BuildContext $bc, array &$r): void
	{
		$r['client']['kind'] = 'internal';
		if (is_string($a['landing'] ?? null) && $a['landing'] !== '') {
			$id = $a['landing'];
			$r['link'] = ['landing_id' => $id];
			$info = $bc->landing($id);
			if ($info === null) {
				$r['issues'][] = self::issue('error', 'trl_actions_target_missing', "The target landing {$id} does not exist.", 'landing');
				return;
			}
			if ($bc->projectId !== null && ($info['project_id'] ?? null) !== $bc->projectId) {
				$r['issues'][] = self::issue('error', 'trl_actions_foreign_landing', "The target landing {$id} belongs to another project (use type external).", 'landing');
				return;
			}
			if (($info['status'] ?? '') !== 'published' || !is_string($info['url'] ?? null) || $info['url'] === '') {
				$rule = is_string($a['if_unpublished'] ?? null) ? $a['if_unpublished'] : (string) ($bc->defaults['if_unpublished'] ?? 'fallback');
				$r['issues'][] = self::issue('warning', 'trl_actions_target_unpublished', "The target landing {$id} is not published: " . ($rule === 'text' || empty($a['fallback']) ? 'shown as text without a link.' : 'the fallback is used.'), 'landing');
				$r['client']['no_fallback'] = $rule === 'text';
				return;
			}
			$url = (string) $info['url'];
		} else {
			$path = Url::normalize((string) $a['path']);
			if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
				$r['issues'][] = self::issue('error', 'trl_actions_bad_url', 'path must start with "/" (other sites: type external).', 'path');
				return;
			}
			$url = $bc->home($path);
		}
		if (is_string($a['anchor'] ?? null)) {
			$frag = ltrim($a['anchor'], '#');
			if ($frag !== '') {
				$url = explode('#', $url, 2)[0] . '#' . Url::encodeFragment($frag);
			}
		}
		$this->http($url, $a, $bc, $r);
	}

	private function external(array $a, BuildContext $bc, array &$r): void
	{
		$r['client']['kind'] = 'external';
		$url = Url::normalize(Url::substitute((string) $a['url'], [], []));
		if (!Url::isHttp($url) || Url::hostOf($url) === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_url', 'url must be an absolute http(s) URL.', 'url');
			return;
		}
		$this->http($url, $a, $bc, $r);
	}

	/** params and utm into the URL (replace same names), params_remove removed; values with {{visit.…}} — client template. */
	private function http(string $url, array $a, BuildContext $bc, array &$r): void
	{
		$params = is_array($a['params'] ?? null) ? $a['params'] : [];
		foreach ((is_array($a['utm'] ?? null) ? $a['utm'] : []) as $k => $v) {
			$params['utm_' . $k] = $v;
		}
		$set = [];
		$dyn = [];
		foreach ($params as $k => $v) {
			if (!is_scalar($v)) {
				continue;
			}
			$v = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
			if (Url::hasVisitPlaceholder($v)) {
				$dyn[] = [(string) $k, $v];
			} else {
				$set[(string) $k] = $v;
			}
		}
		$remove = array_values(array_filter((array) ($a['params_remove'] ?? []), 'is_string'));
		foreach ($dyn as [$k]) {
			$remove[] = $k;
		}
		$parts = Url::split($url);
		$fragment = $parts['fragment'] !== null && $parts['fragment'] !== '' ? rawurldecode($parts['fragment']) : null;
		$parts['fragment'] = null;
		$base = Url::withParams(Url::join($parts), $set, $remove);
		$this->templated($base, $dyn, $bc, $r, $fragment);
	}

	private function anchor(array $a, BuildContext $bc, array &$r): void
	{
		if (is_string($a['node'] ?? null) && $a['node'] !== '') {
			$node = $bc->nodes[$a['node']] ?? null;
			$id = is_array($node) ? $bc->elementId($node, false) : null;
			if ($id === null) {
				$r['issues'][] = self::issue('warning', 'trl_actions_anchor_missing', "Node {$a['node']} is not on the page or has no \"anchor\".", 'node');
				return;
			}
		} else {
			$id = ltrim((string) $a['anchor'], '#');
			$found = $bc->nodes === [];
			foreach ($bc->nodes as $n) {
				$found = $found || (is_array($n) && (($n['anchor'] ?? null) === $id || ($n['attrs']['id'] ?? null) === $id));
			}
			if (!$found) {
				$r['issues'][] = self::issue('warning', 'trl_actions_anchor_missing', "No element with anchor \"{$id}\" on the page.", 'anchor');
			}
		}
		$r['href'] = '#' . Url::encodeFragment($id);
	}

	private function messenger(array $a, BuildContext $bc, array &$r): void
	{
		$id = (string) $a['messenger'];
		$m = $this->messengers->get($id);
		if ($m === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_unknown_messenger', "Unknown messenger \"{$id}\" (GET /registry/actions).", 'messenger');
			return;
		}
		$to = trim(Url::substitute((string) $a['to'], [], []));
		$phone = self::phone($to);
		$digits = '';
		$user = '';
		if ($m['to'] === 'phone' || ($m['to'] === 'phone_or_username' && $phone !== null)) {
			if ($phone === null) {
				$r['issues'][] = self::issue('error', 'trl_actions_bad_recipient', "{$m['title']}: \"to\" must be an international phone number.", 'to');
				return;
			}
			$digits = ltrim($phone, '+');
		} else {
			$user = ltrim($to, '@');
			if (@preg_match(is_string($m['username'] ?? null) ? $m['username'] : '/^[A-Za-z0-9._\-]{1,100}$/D', $user) !== 1) {
				$r['issues'][] = self::issue('error', 'trl_actions_bad_recipient', "{$m['title']}: \"{$to}\" is not a valid username.", 'to');
				return;
			}
		}
		$vars = ['{digits}' => $digits, '{user}' => (string) preg_replace_callback('/[^A-Za-z0-9._~\-\/]/', static fn (array $x): string => rawurlencode($x[0]), $user)];
		$message = is_string($a['message'] ?? null) ? $a['message'] : '';
		if ($message !== '' && $m['text'] === null && !isset($m['app_text'])) {
			$r['issues'][] = self::issue('info', 'trl_actions_message_unsupported', "{$m['title']} has no prefilled message by link; the message is left out.", 'message');
			$message = '';
		}
		$web = $digits !== '' && isset($m['web_phone']) ? $m['web_phone'] : $m['web'];
		if ($web !== null) {
			$this->templated(strtr($web, $vars), $message !== '' && $m['text'] !== null ? [[$m['text'], $message]] : [], $bc, $r);
		}
		if (isset($m['app'])) {
			$r['client']['app'] = ['base' => strtr($m['app'], $vars), 'q' => $message !== '' && isset($m['app_text']) ? [[$m['app_text'], $message]] : []];
			$r['attrs']['data-trl-app'] = $id;
		}
		if ($web === null && (!is_string($a['fallback'] ?? null) || $a['fallback'] === '')) {
			$r['issues'][] = self::issue('warning', 'trl_actions_no_fallback', "{$m['title']} has no web link: without \"fallback\" visitors without the app (and without scripts) get no link.", 'fallback');
		}
	}

	private function tel(array $a, array &$r): void
	{
		$phone = self::phone((string) $a['to']);
		if ($phone === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_recipient', '"to" must be a phone number: 3–15 digits, optionally with a leading "+".', 'to');
			return;
		}
		$r['href'] = 'tel:' . $phone;
	}

	private function email(array $a, BuildContext $bc, array &$r): void
	{
		$lists = [];
		foreach (['to', 'cc', 'bcc'] as $f) {
			$lists[$f] = [];
			foreach (explode(',', Url::substitute((string) ($a[$f] ?? ''), [], [])) as $addr) {
				$addr = trim($addr);
				if ($addr === '') {
					continue;
				}
				if (filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
					$r['issues'][] = self::issue('error', 'trl_actions_bad_recipient', "\"{$addr}\" is not an e-mail address.", $f);
					return;
				}
				$lists[$f][] = str_replace('%40', '@', rawurlencode($addr));
			}
		}
		if ($lists['to'] === []) {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_recipient', '"to" has no e-mail address.', 'to');
			return;
		}
		$base = 'mailto:' . implode(',', $lists['to']);
		foreach (['cc', 'bcc'] as $f) {
			if ($lists[$f] !== []) {
				$base .= (str_contains($base, '?') ? '&' : '?') . $f . '=' . implode(',', $lists[$f]);
			}
		}
		$pairs = [];
		foreach (['subject' => 'subject', 'message' => 'body'] as $f => $q) {
			if (is_string($a[$f] ?? null) && $a[$f] !== '') {
				$pairs[] = [$q, str_replace(["\r\n", "\r", "\n"], "\r\n", $a[$f])];
			}
		}
		$this->templated($base, $pairs, $bc, $r);
	}

	private function map(array $a, BuildContext $bc, array &$r): void
	{
		$map = is_array($a['map'] ?? null) ? $a['map'] : [];
		if (is_string($map['query'] ?? null)) {
			$map['query'] = Url::substitute($map['query'], [], []);
		}
		$provider = is_string($map['provider'] ?? null) ? $map['provider'] : (string) ($bc->defaults['map_provider'] ?? 'google');
		$r['href'] = $this->maps->build($provider, $map);
		if ($r['href'] === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_map', 'map needs a known provider (' . implode(', ', $this->maps->ids()) . ') and "query" or valid "lat"/"lng".', 'map');
		}
	}

	private function modal(array $a, BuildContext $bc, array &$r): void
	{
		$node = $bc->nodes[(string) $a['modal']] ?? null;
		if (!is_array($node) || ($node['type'] ?? null) !== 'modal') {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_modal', '"modal" must be the id of a node of type modal on this page.', 'modal');
			return;
		}
		$dialog = $bc->elementId($node, true);
		if ($dialog === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_bad_modal', 'The modal node has no element id.', 'modal');
			return;
		}
		$r['attrs'] += ['data-trl-modal-open' => $dialog, 'aria-haspopup' => 'dialog', 'aria-controls' => $dialog];
		if (self::linkNode($bc)) {
			$r['href'] = '#' . $dialog;
		} else {
			$r['attrs'] += ['command' => 'show-modal', 'commandfor' => $dialog];
		}
		$r['behaviors'][] = 'modal';
	}

	private function copy(array $a, BuildContext $bc, array &$r): void
	{
		$r['attrs']['data-trl-copy'] = Url::substitute((string) $a['value'], [], []);
		$r['behaviors'][] = 'copy';
	}

	private function consent(array $a, array &$r): void
	{
		$c = is_array($a['consent'] ?? null) ? $a['consent'] : [];
		$grant = array_values(array_filter((array) ($c['grant'] ?? []), 'is_string'));
		$deny = array_values(array_filter((array) ($c['deny'] ?? []), 'is_string'));
		if ($grant === [] && $deny === []) {
			$r['issues'][] = self::issue('error', 'trl_actions_incomplete', 'consent needs "grant" or "deny" categories.', 'consent');
			return;
		}
		$r['attrs']['data-trl-consent'] = $grant !== [] ? 'grant:' . implode(',', $grant) : 'deny:' . implode(',', $deny);
		$r['client']['consent'] = ['grant' => $grant, 'deny' => $deny];
	}

	/**
	 * show / hide / toggle: the client step {op, node, el, persist?} for the target node (resolved from the place:
	 * inside a linked library component — its instance), aria-controls + aria-expanded on the toggle button;
	 * $r['vis_target'] — the node for the page (remembered states).
	 */
	private function visibility(string $type, array $a, BuildContext $bc, array &$r): void
	{
		$ref = (string) $a['target'];
		$id = $bc->resolveNode($ref);
		if ($id !== null && array_key_exists($id, $bc->removed)) {
			$by = (string) $bc->removed[$id];
			$r['issues'][] = self::issue('warning', 'trl_actions_target_hidden', "Node {$id} is removed from the page" . ($by !== $id ? " with node {$by}" : '') . ' (validity window or hidden value): the action does nothing.', 'target');
			return;
		}
		if ($id === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_target_node', "\"target\": node \"{$ref}\" is not on this page (from inside a linked library component — the id of a node of the component; a node of another instance — its full id \"<instance>__<id>\").", 'target');
			return;
		}
		if (!$bc->rendered($id)) {
			$r['issues'][] = self::issue('warning', 'trl_actions_target_hidden', "Node {$id} is not rendered (visibility.hidden on it or an ancestor): the action does nothing.", 'target');
			return;
		}
		$node = $bc->nodes[$id];
		$el = $bc->elementId($node, true);
		if ($el === null) {
			$r['issues'][] = self::issue('error', 'trl_actions_target_node', "Node {$id} has no element id.", 'target');
			return;
		}
		$persist = ($a['persist'] ?? false) === true;
		$r['client']['vis'] = ['op' => $type, 'node' => $id, 'el' => $el] + ($persist ? ['persist' => true] : []);
		$r['vis_target'] = ['node' => $id, 'el' => $el, 'persist' => $persist];
		if ($type === 'toggle') {
			$r['attrs']['aria-controls'] = $el;
			$r['attrs']['aria-expanded'] = self::serverHidden($node) ? 'false' : 'true';
		}
	}

	/** set_var: the client step {name, value, persist?}. */
	private function setVar(array $a, array &$r): void
	{
		$v = is_array($a['var'] ?? null) ? $a['var'] : [];
		$name = $v['name'] ?? null;
		$value = $v['value'] ?? null;
		if (!is_string($name) || preg_match('/' . ActionsSchemas::VAR_NAME . '/D', $name) !== 1 || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value)) || (is_string($value) && mb_strlen($value) > ActionsSchemas::VAR_VALUE_MAX)) {
			$r['issues'][] = self::issue('error', 'trl_actions_incomplete', 'set_var needs "var": {name (' . ActionsSchemas::VAR_NAME . '), value: string (≤ ' . ActionsSchemas::VAR_VALUE_MAX . ' characters), number or boolean}.', 'var');
			return;
		}
		$r['client']['set'] = ['name' => $name, 'value' => $value] + (($a['persist'] ?? false) === true ? ['persist' => true] : []);
	}

	/** State of a node in the server HTML: visibility.initial, else its own hidden attribute. */
	private static function serverHidden(array $node): bool
	{
		$initial = $node['visibility']['initial'] ?? null;
		if ($initial === 'hidden' || $initial === 'visible') {
			return $initial === 'hidden';
		}
		$h = $node['attrs']['hidden'] ?? null;
		return $h === true || $h === 'hidden' || $h === 'until-found';
	}

	/** Base + ordered pairs; pairs with visit values also become the client template {base, q, h}. */
	private function templated(string $base, array $pairs, BuildContext $bc, array &$r, ?string $fragment = null): void
	{
		$dynamic = false;
		$server = [];
		foreach ($pairs as [$name, $value]) {
			$dynamic = $dynamic || Url::hasVisitPlaceholder($value);
			$server[] = [$name, Url::substitute($value, [], [])];
		}
		$r['href'] = Url::fromParts($base, $server, $fragment);
		if ($dynamic) {
			$r['client']['tpl'] = ['base' => $base, 'q' => $pairs, 'h' => $fragment];
		}
	}

	private function linkAttrs(array $a, array $t, BuildContext $bc, array &$r): void
	{
		if ($r['href'] !== null && $t['link']) {
			$open = is_string($a['open'] ?? null) ? $a['open'] : (string) ($bc->defaults['open'][$r['type']] ?? $t['open']);
			$scheme = Url::scheme($r['href']);
			if ($open === 'new' && $scheme !== 'tel' && $scheme !== 'mailto' && !str_starts_with($r['href'], '#')) {
				$r['target'] = '_blank';
			}
		}
		$attrs = is_array($a['attrs'] ?? null) ? $a['attrs'] : [];
		if (is_array($attrs['rel'] ?? null)) {
			$r['rel'] = array_values(array_intersect(array_filter($attrs['rel'], 'is_string'), self::REL));
		}
		foreach (['title' => 'title', 'hreflang' => 'hreflang', 'referrerpolicy' => 'referrerpolicy', 'aria_label' => 'aria-label'] as $k => $attr) {
			if (is_string($attrs[$k] ?? null) && $attrs[$k] !== '') {
				$r['attrs'][$attr] = $attrs[$k];
			}
		}
		if (($attrs['download'] ?? null) === true || (is_string($attrs['download'] ?? null) && $attrs['download'] !== '')) {
			$r['attrs']['download'] = $attrs['download'];
		}
	}

	private static function linkNode(BuildContext $bc): bool
	{
		return $bc->nodeType() === 'link' || ($bc->place['node.tag'] ?? '') === 'a';
	}

	/** Phone: digits with an optional leading "+" (3–15 digits), separators removed; null — invalid. */
	public static function phone(string $s): ?string
	{
		$s = trim($s);
		if (preg_match('/^\+?[\d\s().\-]+$/D', $s) !== 1) {
			return null;
		}
		$digits = (string) preg_replace('/\D/', '', $s);
		$n = strlen($digits);
		return $n >= 3 && $n <= 15 ? (str_starts_with($s, '+') ? '+' : '') . $digits : null;
	}

	/**
	 * A link an action may produce: the core "safe-url" check, then only absolute http(s) with a host, tel:, mailto:,
	 * a path from the site root (not "//host", not "/\host") or "#anchor".
	 */
	public static function safeLink(string $url): bool
	{
		if ($url === '' || !FormatRegistry::defaults()->check('safe-url', $url) || preg_match('/[\x00-\x20]/', $url) === 1) {
			return false;
		}
		$s = Url::scheme($url);
		if ($s === null) {
			return (str_starts_with($url, '/') && !str_starts_with($url, '//') && !str_starts_with($url, '/\\')) || str_starts_with($url, '#');
		}
		return $s === 'tel' || $s === 'mailto' || (in_array($s, ['http', 'https'], true) && Url::hostOf($url) !== null);
	}

	/** {{node.*}}, {{action.*}}, {{placement}} in every string; {{visit.*}} stays. */
	private static function placeValues(mixed $v, array $place): mixed
	{
		if (is_string($v)) {
			return !str_contains($v, '{{') ? $v : (string) preg_replace_callback(Url::PLACEHOLDER_RE, static function (array $m) use ($place): string {
				if (str_starts_with($m[1], 'visit.')) {
					return $m[0];
				}
				$val = $place[$m[1]] ?? null;
				return is_string($val) && $val !== '' ? $val : (isset($m[2]) ? trim($m[2]) : '');
			}, $v);
		}
		if (is_array($v)) {
			foreach ($v as $k => $item) {
				$v[$k] = self::placeValues($item, $place);
			}
		}
		return $v;
	}

	/** @return array{level:string, code:string, message:string, field:?string} */
	public static function issue(string $level, string $code, string $message, ?string $field = null): array
	{
		return ['level' => $level, 'code' => $code, 'message' => $message, 'field' => $field];
	}
}
