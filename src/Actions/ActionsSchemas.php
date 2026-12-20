<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Types\MapLinks;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * JSON Schemas of the actions module: an action (document section `actions`, resource `action`),
 * URL parameter rules (resource `url_params`, inheritable setting actions.url_params, action field url_params),
 * the `links` section, the resources `collection` and `link_rule`. Registered lazily.
 */
final class ActionsSchemas
{
	public const ITEM_ID = '^[A-Za-z][A-Za-z0-9_-]{0,63}$';
	public const NODE_ID = '^[a-z][a-z0-9_-]{0,63}$';
	public const RES_ID = '^res_[0-7][0-9a-hjkmnp-tv-z]{25}$';
	public const LND_ID = '^lnd_[0-7][0-9a-hjkmnp-tv-z]{25}$';
	/**
	 * Target of show / hide / toggle: a node id or a full id of an expanded library instance "<instance>__<id>"
	 * (nested ones too) — node ids may hold "__" themselves, so only the characters and the length are fixed
	 * (TARGET_MAX — also the longest node key remembered by assets/js/visibility.js).
	 */
	public const TARGET = '^[a-z][a-z0-9_-]*$';
	public const TARGET_MAX = 200;
	/** Client variables (action set_var; the same rule as visibility.when of nodes). */
	public const VAR_NAME = '^[A-Za-z][A-Za-z0-9_-]{0,63}$';
	public const VAR_VALUE_MAX = 500;
	private const P = SchemaRegistry::ID_PREFIX;
	private const LINK = ['type' => 'string', 'format' => 'safe-url', 'maxLength' => 2048];
	private const NAMES = ['type' => 'array', 'maxItems' => 200, 'uniqueItems' => true, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'pattern' => '^(?!\\*+$)[A-Za-z0-9_.*\-\[\]]+$']];

	public static function register(SchemaRegistry $s): void
	{
		$s->add('action', static fn (): array => self::action(false));
		$s->add('action-entry', static fn (): array => self::action(true));
		$s->add('actions-section', static fn (): array => [
			'type' => 'object',
			'description' => 'Actions of the landing: id => action. Nodes bind them by id (node.actions); one action may be used by many nodes — every place is identified as "<node id>:<action id>". A click runs the actions of the node in their order (chains: consent + hide, show + set_var…); in a list with show / hide / toggle / set_var a navigation action (one that gives a link) may be only one and the last. {"ref": "res_…"} takes a shared action resource (other fields override it).',
			'propertyNames' => ['pattern' => self::ITEM_ID],
			'maxProperties' => 500,
			'additionalProperties' => ['$ref' => self::P . 'action-entry'],
		]);
		$s->add('url-params', static fn (): array => self::urlParams(false, false));
		$s->add('url-params-setting', static fn (): array => self::urlParams(false, true));
		$s->add('links-section', static fn (): array => self::links());
		$s->add('collection', static fn (): array => self::collection());
		$s->add('link-rule', static fn (): array => self::linkRule());
	}

	public static function ref(string $name): array
	{
		return ['$ref' => self::P . $name];
	}

	private static function action(bool $entry): array
	{
		$str = static fn (int $max, string $d): array => ['type' => 'string', 'maxLength' => $max, 'description' => $d];
		$props = [
			'type' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{1,31}$', 'description' => 'Action type: ' . implode(', ', array_keys(ActionTypes::BUILTIN)) . ' or a type added by code (GET /registry/actions).'],
			'name' => $str(200, 'Name of the action (analytics parameter action.name, not rendered).'),
			'url' => $str(2048, 'external: absolute http(s) URL. Visit values ({{visit.name|default}}) go in params / utm (in the browser); in url itself only the default is used.'),
			'path' => ['type' => 'string', 'maxLength' => 2048, 'pattern' => '^/(?!/)', 'description' => 'internal: path of the site ("/…").'],
			'landing' => ['type' => 'string', 'pattern' => self::LND_ID, 'description' => 'internal: id of a landing of the same project; its current public URL is taken when the page is rendered.'],
			'anchor' => $str(100, 'anchor: element id on this page; internal: fragment added to the target URL.'),
			'node' => ['type' => 'string', 'pattern' => self::NODE_ID, 'description' => 'anchor: node id of this page (its anchor or attrs.id).'],
			'messenger' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{1,31}$', 'description' => 'messenger: id from GET /registry/actions → messengers (whatsapp, telegram, viber, max…).'],
			'to' => $str(500, 'messenger: phone (+1…) or username; phone: number; email: address(es), comma separated.'),
			'cc' => $str(500, 'email: copy addresses.'),
			'bcc' => $str(500, 'email: blind copy addresses.'),
			'subject' => $str(500, 'email: subject.'),
			'message' => $str(4000, 'messenger: prefilled message (where the messenger supports it); email: body. Encoded in the link (RFC 3986 / RFC 6068).'),
			'map' => [
				'type' => 'object', 'additionalProperties' => false, 'description' => 'map: place or route.',
				'properties' => [
					'provider' => ['enum' => MapLinks::PROVIDERS, 'description' => 'google | yandex (default actions.map_provider).'],
					'query' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Address or place name.'],
					'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
					'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
					'zoom' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 21],
					'mode' => ['enum' => ['place', 'directions']],
				],
			],
			'modal' => ['type' => 'string', 'pattern' => self::NODE_ID, 'description' => 'modal: id of a node of type modal on this page.'],
			'value' => $str(2000, 'copy: value copied to the clipboard.'),
			'target' => ['type' => 'string', 'pattern' => self::TARGET, 'maxLength' => self::TARGET_MAX, 'description' => 'show / hide / toggle: id of the node of this page whose visibility changes (hidden attribute). From a node inside a linked library component: the id of a node of the component (its instance node is used: the root — the instance itself, others "<instance>__<id>"), a node of another instance — its full id "<instance>__<id>" (up to ' . self::TARGET_MAX . ' characters). No selectors.'],
			'persist' => ['type' => 'boolean', 'description' => 'show / hide / toggle: remember the state between visits; set_var: keep the variable. localStorage of the visitor, keys per project (trl_vis:<project_id>, trl_var:<project_id>); storage unavailable — for the page only.'],
			'var' => [
				'type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'value'], 'description' => 'set_var: client variable of the visitor (read by visibility.when of nodes).',
				'properties' => [
					'name' => ['type' => 'string', 'pattern' => self::VAR_NAME],
					'value' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => self::VAR_VALUE_MAX],
				],
			],
			'consent' => [
				'type' => 'object', 'additionalProperties' => false, 'minProperties' => 1, 'maxProperties' => 1, 'description' => 'consent: categories the visitor grants or withdraws ("all" — every category of the page project); grant or deny, not both.',
				'properties' => [
					'grant' => ['type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,31}$']],
					'deny' => ['type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,31}$']],
				],
			],
			'params' => [
				'type' => 'object', 'maxProperties' => 50, 'description' => 'Query parameters set on the URL (same name — replaced); a value with {{visit.name}} is filled in the browser.',
				'propertyNames' => ['minLength' => 1, 'maxLength' => 100],
				'additionalProperties' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => 2000],
			],
			'params_remove' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100], 'description' => 'Query parameters removed from the URL.'],
			'utm' => [
				'type' => 'object', 'additionalProperties' => false, 'description' => 'UTM tags of the link (utm_<key>), replace the same tags of the URL.',
				'properties' => array_fill_keys(['source', 'medium', 'campaign', 'term', 'content', 'id'], ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]),
			],
			'open' => ['enum' => ['same', 'new'], 'description' => 'Same tab or a new tab (target=_blank, rel=noopener); default per type — actions.open.'],
			'attrs' => [
				'type' => 'object', 'additionalProperties' => false, 'description' => 'Link attributes.',
				'properties' => [
					'rel' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['enum' => ActionBuilder::REL]],
					'title' => ['type' => 'string', 'maxLength' => 500],
					'hreflang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$'],
					'referrerpolicy' => ['enum' => ['no-referrer', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url']],
					'aria_label' => ['type' => 'string', 'maxLength' => 500],
					'download' => ['anyOf' => [['type' => 'boolean'], ['type' => 'string', 'pattern' => '^[^/\\\\<>:"|?*\\x00-\\x1f]{1,200}$']]],
				],
			],
			'fallback' => $str(2048, 'Reserve address: used when the main one cannot be built (messenger without a web link, unpublished target landing): absolute http(s), tel:, mailto: or a site path.'),
			'if_unpublished' => ['enum' => ['fallback', 'text'], 'description' => 'internal to a landing that is not published: the fallback link, or no link (text only). Default actions.if_unpublished.'],
			'events' => ['type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::ITEM_ID], 'description' => 'Ids of events (section events) sent when the action is used (click), in addition to the events of the node.'],
			'url_params' => self::urlParams(true, false),
			'options' => ['type' => 'object', 'maxProperties' => 50, 'description' => 'Fields of an action type added by code.'],
		];
		$schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => $props];
		if ($entry) {
			$schema['properties']['ref'] = ['type' => 'string', 'pattern' => self::RES_ID, 'description' => 'Shared action (resource of type action, same project); fields given here override it.'];
			$schema['anyOf'] = [['required' => ['type']], ['required' => ['ref']]];
			$schema['description'] = 'Action: {type, …} or {ref: res_…, …overrides}.';
		} else {
			$schema['required'] = ['type'];
			$schema['title'] = 'Action';
			$schema['description'] = 'Target action: type, destination, parameters, UTM, prefilled message, open mode, link attributes, fallback, events; visibility of a node (show / hide / toggle: target, persist) and client variables (set_var: var, persist). Server HTML is a plain <a href> (or a button) that works without scripts and analytics.';
		}
		return $schema;
	}

	/** Rules of URL parameters; $partial — of an action; $withRef — the inheritable setting may name a url_params resource. */
	private static function urlParams(bool $partial, bool $withRef): array
	{
		$s = [
			'type' => 'object',
			'additionalProperties' => false,
			'description' => $partial
				? 'URL parameter rules of this action over the landing rules (fields given here replace them).'
				: 'URL parameter rules: which incoming parameters of the visit are kept (allow), never kept (deny; personal and service parameters are always denied — actions.url_params_deny), where they are passed (internal links of the site, external links, other domains), how they meet parameters of the link (merge — the link\'s own values win; replace — visit values win). Applied in the browser over the cached HTML.',
			'properties' => [
				'allow' => self::NAMES + ['description' => 'Names kept ("*" — any characters): utm_*, gclid, yclid…'],
				'deny' => self::NAMES + ['description' => 'Names never kept or passed (added to the locked list).'],
				'internal' => ['type' => 'boolean', 'description' => 'Pass kept parameters to links of this site.'],
				'external' => ['type' => 'boolean', 'description' => 'Pass kept parameters to external links (only to hosts in "hosts").'],
				'hosts' => ['type' => 'array', 'maxItems' => 100, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => '^(\*\.)?[a-z0-9.-]{1,253}$'], 'description' => 'External hosts that receive parameters (cross-domain): exact or "*.example.com".'],
				'mode' => ['enum' => ['merge', 'replace'], 'description' => 'merge — a parameter already in the link stays; replace — the visit value replaces it.'],
			],
		];
		if ($withRef) {
			$s['properties']['ref'] = ['type' => 'string', 'pattern' => self::RES_ID, 'description' => 'Rules of a url_params resource (same project) as the base.'];
		}
		return $s;
	}

	private static function linkItem(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'description' => 'A link: to a landing (URL at output) or a URL; anchor text and attributes.',
			'oneOf' => [['required' => ['landing']], ['required' => ['url']]],
			'properties' => [
				'landing' => ['type' => 'string', 'pattern' => self::LND_ID],
				'url' => self::LINK,
				'anchor' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300, 'description' => 'Anchor text (default — name of the target landing).'],
				'attrs' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => [
						'rel' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['enum' => ActionBuilder::REL]],
						'title' => ['type' => 'string', 'maxLength' => 500],
						'target' => ['enum' => ['_self', '_blank']],
					],
				],
			],
		];
	}

	private static function links(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'description' => 'Internal linking of the landing. Links are shown by nodes of type "links" (sources parent, children, siblings, related, group, collection, auto, breadcrumbs) as plain <a href>; URLs of landings are taken at output.',
			'properties' => [
				'parent' => ['type' => 'string', 'pattern' => self::LND_ID, 'description' => 'Parent landing (children lists, breadcrumbs).'],
				'groups' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::RES_ID], 'description' => 'Thematic groups the landing belongs to (collection resources).'],
				'related' => ['type' => 'array', 'maxItems' => 100, 'items' => self::linkItem(), 'description' => 'Manually assigned related pages.'],
				'rules' => ['enum' => ['all', 'none'], 'description' => 'Automatic linking rules of the project: all (default) — active rules that match the landing; none — off for this landing.'],
			],
		];
	}

	private static function collection(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'title' => 'Collection',
			'description' => 'Thematic group, catalog or navigation list. Members: "items" (manual, in order) + landings that list the collection in links.groups + landings matching "filter"; only published landings get a link. The members a page shows are fixed in its version at publication (GET /links/stale — pages whose collections changed since).',
			'properties' => [
				'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
				'kind' => ['enum' => ['group', 'catalog', 'nav'], 'description' => 'group — thematic group; catalog — catalog/selection; nav — navigation list.'],
				'items' => ['type' => 'array', 'maxItems' => 500, 'items' => self::linkItem()],
				'filter' => [
					'type' => 'object', 'additionalProperties' => false, 'description' => 'Published landings of the project to add.',
					'properties' => [
						'groups' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::RES_ID]],
						'parent' => ['type' => 'string', 'pattern' => self::LND_ID],
						'lang' => ['type' => 'string', 'pattern' => '^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$'],
					],
				],
				'order' => ['enum' => ['manual', 'name', 'published_desc', 'published_asc'], 'description' => 'Order of members not listed in items (manual — as found).'],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
			],
			'required' => ['name'],
		];
	}

	private static function linkRule(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'title' => 'Linking rule',
			'description' => 'Automatic linking rule: landings matching "applies_to" link to "target" landings (published ones), up to "limit", with anchors and attributes. Results are fixed in the version at publication; a node of type links with source "auto" shows them. Existing content of the site (posts, pages, content of other plugins) is never touched.',
			'required' => ['name', 'target'],
			'properties' => [
				'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
				'status' => ['enum' => ['active', 'disabled']],
				'applies_to' => [
					'type' => 'object', 'additionalProperties' => false, 'description' => 'Which landings get the links: in any of these groups, these landings, or all (no field — all landings of the project).',
					'properties' => [
						'groups' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::RES_ID]],
						'landings' => ['type' => 'array', 'maxItems' => 500, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::LND_ID]],
						'lang' => ['type' => 'string', 'pattern' => '^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$'],
					],
				],
				'target' => ['enum' => ['same_group', 'children', 'parent', 'siblings', 'collection'], 'description' => 'same_group — other landings of the groups the landing is in; children / parent / siblings — by links.parent; collection — members of "collection".'],
				'collection' => ['type' => 'string', 'pattern' => self::RES_ID],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
				'order' => ['enum' => ['name', 'published_desc', 'published_asc']],
				'attrs' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => [
						'rel' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['enum' => ActionBuilder::REL]],
						'title' => ['type' => 'string', 'maxLength' => 500],
					],
				],
			],
		];
	}
}
