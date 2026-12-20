<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Actions\ActionsSchemas;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * JSON Schemas of analytics connections and events: connection (resource integration,
 * inline in the landing), the sections integrations and events. Provider-specific "init" is checked against the
 * adapter's schema (GET /registry/integrations) by the validator, so a new provider needs no change here.
 */
final class IntegrationsSchemas
{
	private const ITEM_ID = ActionsSchemas::ITEM_ID;
	private const RES_ID = ActionsSchemas::RES_ID;
	private const P = SchemaRegistry::ID_PREFIX;
	private const KEY = '^[A-Za-z_][A-Za-z0-9_.-]{0,63}$';

	public static function register(SchemaRegistry $s): void
	{
		$s->add('connection', static fn (): array => self::connection(false));
		$s->add('integrations-section', static fn (): array => self::section());
		$s->add('event', static fn (): array => self::event());
		$s->add('events-section', static fn (): array => [
			'type' => 'object',
			'description' => 'Managed events: id => event. Nodes bind events by id (node.events), actions by action.events; "targets" picks components without touching them.',
			'propertyNames' => ['pattern' => self::ITEM_ID],
			'maxProperties' => 300,
			'additionalProperties' => self::ref('event'),
		]);
	}

	public static function ref(string $name): array
	{
		return ['$ref' => self::P . $name];
	}

	private static function connection(bool $inline): array
	{
		$props = [
			'provider' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{1,31}$', 'description' => 'Adapter: ' . implode(', ', Providers::BUILTIN_IDS) . ' or one added by code (GET /registry/integrations).'],
			'name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Name of the connection.'],
			'public_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Public id of the counter, pixel or container (format per provider). Never a secret.'],
			'init' => ['type' => 'object', 'maxProperties' => 30, 'description' => 'Initialization settings of the provider (schema per provider — GET /registry/integrations).'],
			'status' => ['enum' => ['active', 'disabled'], 'description' => 'disabled — not loaded anywhere.'],
			'scope' => ['enum' => ['project', 'landing'], 'description' => 'Resource only. project — inherited by every landing of the project (unless the landing turns it off); landing — only where a landing lists it.'],
			'order' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000, 'description' => 'Loading order (smaller first; default 100).'],
			'load' => [
				'type' => 'object', 'additionalProperties' => false, 'description' => 'Loading conditions.',
				'properties' => [
					'trigger' => ['enum' => ['immediate', 'interaction', 'idle', 'consent'], 'description' => 'immediate — at once; interaction — first scroll, click, key or touch; idle — when the browser is idle (integrations.idle_ms at most); consent — when the visitor gives consent for the category.'],
					'delay_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 60000, 'description' => 'Extra delay after the trigger.'],
					'consent' => [
						'type' => 'object', 'additionalProperties' => false,
						'properties' => [
							'required' => ['type' => 'boolean', 'description' => 'Load only after consent for "category" (whatever the trigger).'],
							'category' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,31}$', 'description' => 'analytics (default), marketing or your own.'],
						],
					],
				],
			],
		];
		if ($inline) {
			$props['id'] = ['type' => 'string', 'pattern' => '^(?!res_)[A-Za-z][A-Za-z0-9_-]{0,63}$', 'description' => 'Id of the connection in this landing (recipients of events name it); not starting with "res_".'];
			unset($props['scope']);
		}
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'required' => $inline ? ['id', 'provider', 'public_id'] : ['provider', 'public_id'],
			'title' => 'Analytics connection',
			'description' => 'Analytics connection: provider adapter, public id, init settings, status, scope, loading conditions, consent. Only through adapters: no custom scripts.',
			'properties' => $props,
		];
	}

	private static function section(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'description' => 'Analytics of the landing: inherited project connections (resources of type integration with scope project) unless inherit is false; disabled — inherited ones turned off here; connections — the landing\'s own (resource ids or inline). inherit false and no connections — no analytics at all.',
			'properties' => [
				'inherit' => ['type' => 'boolean', 'description' => 'Take the project connections (default true).'],
				'disabled' => ['type' => 'array', 'maxItems' => 100, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::RES_ID], 'description' => 'Inherited connections turned off on this landing.'],
				'connections' => [
					'type' => 'array', 'maxItems' => 50,
					'items' => ['anyOf' => [['type' => 'string', 'pattern' => self::RES_ID], self::connection(true)]],
					'description' => 'Own connections: "res_…" (integration resource of the project) or an inline connection with "id".',
				],
			],
		];
	}

	private static function event(): array
	{
		$names = ['type' => 'array', 'maxItems' => 100, 'uniqueItems' => true];
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'required' => ['type'],
			'title' => 'Event',
			'description' => 'Managed event: type, condition, target components, static and dynamic parameters, repeat rule, recipients with their own event names and parameter mapping.',
			'properties' => [
				'name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Name (default event name for recipients; default — the id).'],
				'type' => ['enum' => Events::TYPES, 'description' => 'page_view, click, visible (element enters the viewport), scroll (depth), open / close (modal, accordion, tabs, menu), play (media), custom (a DOM event or TRL.events.track()).'],
				'status' => ['enum' => ['active', 'disabled']],
				'condition' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => [
						'percent' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'scroll: depth of the page in percent.'],
						'threshold' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1, 'description' => 'visible: share of the element in the viewport (default 0.5).'],
						'min_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600000, 'description' => 'visible: time in the viewport before it counts.'],
						'delay_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600000, 'description' => 'page_view: send after this delay (engaged view).'],
						'dom_event' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9:._-]{0,63}$', 'description' => 'custom: name of a DOM event on the target or the document (e.g. trl:copy, trl:slide).'],
						'visit' => [
							'type' => 'object', 'maxProperties' => 20, 'propertyNames' => ['pattern' => self::KEY], 'description' => 'Only when allowed visit parameters have these values (name => value or list of values).',
							'additionalProperties' => ['anyOf' => [['type' => 'string', 'maxLength' => 200], ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 200]]]],
						],
					],
				],
				'targets' => [
					'type' => 'object', 'additionalProperties' => false,
					'description' => 'Components the event listens to, besides nodes that list it in node.events and actions that list it: node ids, roles, component types.',
					'properties' => [
						'nodes' => $names + ['items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$']],
						'roles' => $names + ['items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$']],
						'types' => $names + ['items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,63}$']],
					],
				],
				'params' => [
					'type' => 'object', 'maxProperties' => 50, 'propertyNames' => ['pattern' => self::KEY],
					'description' => 'Parameters: static values or placeholders {{node.id|name|type|role}}, {{action.id|name|type}}, {{event.id|name|type}}, {{visit.<allowed>}}, {{page.*}}, {{project.*}}, {{var.*}}.',
					'additionalProperties' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => 500],
				],
				'repeat' => [
					'type' => 'object', 'additionalProperties' => false,
					'properties' => [
						'mode' => ['enum' => ['once', 'once_per_target', 'every'], 'description' => 'once — once per page view; once_per_target — once per element (default; page_view and scroll — once); every — each time (with interval_ms between sends of one element).'],
						'interval_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 3600000, 'description' => 'every: minimum time between two sends for one element (default events.repeat_interval_ms).'],
					],
				],
				'recipients' => [
					'type' => 'array', 'maxItems' => 20,
					'description' => 'Where the event goes: connection (resource id or inline id), its own event name, parameter mapping (our name => provider name; false — not sent), extra parameters.',
					'items' => [
						'type' => 'object', 'additionalProperties' => false, 'required' => ['connection'],
						'properties' => [
							'connection' => ['type' => 'string', 'anyOf' => [['pattern' => self::RES_ID], ['pattern' => self::ITEM_ID]]],
							'event_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
							'params_map' => ['type' => 'object', 'maxProperties' => 50, 'propertyNames' => ['pattern' => self::KEY], 'additionalProperties' => ['anyOf' => [['type' => 'string', 'pattern' => self::KEY], ['const' => false]]]],
							'params' => ['type' => 'object', 'maxProperties' => 50, 'propertyNames' => ['pattern' => self::KEY], 'additionalProperties' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => 500]],
						],
					],
				],
			],
		];
	}
}
