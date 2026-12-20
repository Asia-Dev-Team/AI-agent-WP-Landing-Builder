<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Types;

/**
 * Registry of action types: internal, external, anchor, messenger, phone, email, map, modal, copy,
 * consent — and types added by code through the filter FILTER: (array $types): array — id => {
 *   title, description, required_any: list<list<string>> (alternative sets of required fields), link: bool (produces a URL),
 *   build: callable(array $action, \AsiaDevTeam\LandingBuilder\Actions\BuildContext $ctx): array{href?: ?string,
 *          attrs?: array, issues?: list<array>} }.
 * The data model does not change when a type is added: an action is {type, …fields}; a type added by code reads
 * the common fields it needs and its own ones from "options".
 */
final class ActionTypes
{
	public const FILTER = 'trl_actions_types';

	public const BUILTIN = [
		'internal' => [
			'title' => 'Internal page',
			'description' => 'Link to another landing of the project ("landing": lnd_…, URL taken at output from its current public address; unpublished target → "if_unpublished") or to a path of the site ("path": "/…"). Optional "anchor" (fragment), "params", "utm".',
			'required_any' => [['landing'], ['path']],
			'link' => true,
			'open' => 'same',
		],
		'external' => [
			'title' => 'External page',
			'description' => 'Link to an absolute http(s) "url". Optional "params", "params_remove", "utm"; visit parameters are forwarded by the url_params rules.',
			'required_any' => [['url']],
			'link' => true,
			'open' => 'new',
		],
		'anchor' => [
			'title' => 'Anchor on the page',
			'description' => 'Jump to an element of this page: "anchor" (element id / node anchor) or "node" (node id; its anchor or attrs.id is used).',
			'required_any' => [['anchor'], ['node']],
			'link' => true,
			'open' => 'same',
		],
		'messenger' => [
			'title' => 'Messenger',
			'description' => 'Chat in a messenger from the registry ("messenger", see messengers): "to" — number or username, "message" — prefilled text (where supported). "fallback" — link for messengers without a web link (Viber).',
			'required_any' => [['messenger', 'to']],
			'link' => true,
			'open' => 'new',
		],
		'phone' => [
			'title' => 'Phone call',
			'description' => 'tel: link; "to" — international number (+1 …); spaces, dashes, dots and brackets are removed.',
			'required_any' => [['to']],
			'link' => true,
			'open' => 'same',
		],
		'email' => [
			'title' => 'E-mail',
			'description' => 'mailto: link; "to" — address(es, comma separated), "subject", "message" (body), "cc", "bcc" — encoded by RFC 6068.',
			'required_any' => [['to']],
			'link' => true,
			'open' => 'same',
		],
		'map' => [
			'title' => 'Open a map',
			'description' => 'Place or route in a map service: "map": {provider: google|yandex, query | lat+lng, zoom (Yandex place), mode: place|directions}.',
			'required_any' => [['map']],
			'link' => true,
			'open' => 'new',
		],
		'modal' => [
			'title' => 'Open a modal window',
			'description' => '"modal" — id of a node of type modal on this page. A button opens it (native invoker + the modal behavior); a link gets href="#<dialog id>".',
			'required_any' => [['modal']],
			'link' => false,
			'open' => 'same',
		],
		'copy' => [
			'title' => 'Copy a value',
			'description' => '"value" is copied to the clipboard on click (the copy behavior of the components module; announced to screen readers). Use on a button.',
			'required_any' => [['value']],
			'link' => false,
			'open' => 'same',
		],
		'consent' => [
			'title' => 'Analytics consent',
			'description' => '"consent": {grant: [categories] | deny: [categories]} — the visitor gives or withdraws consent; connections waiting for it load at once. Categories: analytics, marketing, or your own; "all" — every category.',
			'required_any' => [['consent']],
			'link' => false,
			'open' => 'same',
		],
	];

	/** @var array<string, array>|null */
	private ?array $all = null;

	/** @return array<string, array> */
	public function all(): array
	{
		if ($this->all === null) {
			$list = function_exists('apply_filters') ? apply_filters(self::FILTER, self::BUILTIN) : self::BUILTIN;
			$out = [];
			foreach (is_array($list) ? $list : self::BUILTIN as $id => $t) {
				if (!is_string($id) || preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $id) !== 1 || !is_array($t)) {
					continue;
				}
				if ((!isset(self::BUILTIN[$id]) && !is_callable($t['build'] ?? null)) || !is_array($t['required_any'] ?? []) || array_filter((array) ($t['required_any'] ?? []), static fn (mixed $set): bool => !is_array($set)) !== []) {
					continue; // a custom type must build itself
				}
				$out[$id] = $t + ['title' => $id, 'description' => '', 'required_any' => [], 'link' => false, 'open' => 'same'];
			}
			$this->all = $out;
		}
		return $this->all;
	}

	public function has(string $id): bool
	{
		return isset($this->all()[$id]);
	}

	public function get(string $id): ?array
	{
		return $this->all()[$id] ?? null;
	}

	/** @return list<string> */
	public function ids(): array
	{
		return array_keys($this->all());
	}

	public function isBuiltin(string $id): bool
	{
		return isset(self::BUILTIN[$id]);
	}

	/** Missing required fields of an action of a type ([] — complete). @return list<string> */
	public function missing(array $action): array
	{
		$t = $this->get((string) ($action['type'] ?? ''));
		if ($t === null || $t['required_any'] === []) {
			return [];
		}
		$best = null;
		foreach ($t['required_any'] as $set) {
			$miss = array_values(array_filter($set, static fn (string $f): bool => !array_key_exists($f, $action) || $action[$f] === null || $action[$f] === '' || $action[$f] === []));
			if ($miss === []) {
				return [];
			}
			$best ??= $miss;
		}
		return $best ?? [];
	}

	public function describe(): array
	{
		$out = [];
		foreach ($this->all() as $id => $t) {
			$req = array_map(static fn (array $set): string => implode(' + ', $set), $t['required_any']);
			$out[] = [
				'id' => $id,
				'title' => $t['title'],
				'description' => $t['description'],
				'required' => $req === [] ? [] : [implode(' | ', $req)],
				'produces_link' => (bool) $t['link'],
				'default_open' => $t['open'],
				'builtin' => $this->isBuiltin($id),
			];
		}
		return $out;
	}
}
