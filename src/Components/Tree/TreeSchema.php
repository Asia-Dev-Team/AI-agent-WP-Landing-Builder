<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Tree;

use AsiaDevTeam\LandingBuilder\Components\AttrPolicy;
use AsiaDevTeam\LandingBuilder\Components\ComponentRegistry;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;

/**
 * JSON Schemas of the tree section and of a node: common fields + the part of
 * each type (tag, content, props) through if/then on "type". Fields owned by other modules are
 * references to their schemas when they are registered: settings/tokens/variables → data module
 * (settings-map, tokens-map, variables-map), style → style module (node-style), media references →
 * media module (media-ref), validity → data module (validity); until then — plain objects.
 */
final class TreeSchema
{
	public const NODE_ID = '^[a-z][a-z0-9_-]{0,63}$';
	public const ROLE = '^[a-z][a-z0-9_-]{0,63}$';
	public const ITEM_ID = '^[A-Za-z][A-Za-z0-9_-]{0,63}$';
	public const RESOURCE_ID = '^res_[0-7][0-9a-hjkmnp-tv-z]{25}$';
	public const CLASS_PATTERN = '^(?![Tt][Rr][Ll]-)-?[_a-zA-Z][_a-zA-Z0-9-]{0,99}$';
	/** Client variables (visibility.when, action set_var): name and longest string value. */
	public const VAR_NAME = '^[A-Za-z][A-Za-z0-9_-]{0,63}$';
	public const VAR_VALUE_MAX = 500;

	public function __construct(private readonly ComponentRegistry $registry, private readonly Kit $kit, private readonly int $maxNodes = 5000)
	{
	}

	public function tree(): array
	{
		return [
			'title' => 'Component tree',
			'description' => 'Tree of components with stable unique ids. "root" — id of the root node; "nodes" — map id → node. The order of children is the "children" list of the parent; "parent" mirrors it.',
			'type' => 'object',
			'required' => ['root', 'nodes'],
			'additionalProperties' => false,
			'properties' => [
				'root' => ['type' => 'string', 'pattern' => self::NODE_ID],
				'nodes' => [
					'type' => 'object',
					'minProperties' => 1,
					'maxProperties' => $this->maxNodes,
					'propertyNames' => ['pattern' => self::NODE_ID],
					'additionalProperties' => ['$ref' => 'urn:trl:schema:node'],
				],
			],
		];
	}

	public function node(): array
	{
		$ids = $this->registry->ids();
		$defs = [];
		$allOf = [];
		foreach ($this->registry->all() as $id => $type) {
			$defs[$id] = $this->typePart($type);
			$allOf[] = ['if' => ['properties' => ['type' => ['const' => $id]], 'required' => ['type']], 'then' => ['$ref' => '#/$defs/' . $id]];
		}
		$obj = static fn (string $d): array => ['type' => 'object', 'description' => $d];
		return [
			'title' => 'Component node',
			'description' => 'One component: id, type, internal name, parent, order, semantic tag, content, styles and adaptive rules, visibility, allowed attributes, classes, anchor, actions, events, children. Type-specific tag/content/props — see GET /registry/components.',
			'type' => 'object',
			'required' => ['id', 'type'],
			'additionalProperties' => false,
			'properties' => [
				'id' => ['type' => 'string', 'pattern' => self::NODE_ID, 'description' => 'Stable id, unique in the landing (agent id like "hero" or generated n_<ulid>). Immutable.'],
				'type' => ['enum' => $ids, 'description' => 'Component type.'],
				'name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Internal name (not rendered).'],
				'parent' => ['type' => ['string', 'null'], 'pattern' => self::NODE_ID, 'description' => 'Parent id (mirror of the parent\'s children list; absent/null for the root).'],
				'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Position in the parent\'s children (read-only mirror; omit it or keep it consistent).'],
				'role' => ['type' => ['string', 'null'], 'pattern' => self::ROLE, 'description' => 'Slot of the node inside a composite component (question, answer, tab, panel…).'],
				'tag' => ['type' => 'string', 'description' => 'Semantic HTML tag (allowed tags depend on the type).'],
				'content' => ['type' => 'object', 'description' => 'Content (type-specific).'],
				'props' => ['type' => 'object', 'description' => 'Behavior options (type-specific).'],
				'settings' => $this->kit->ref('settings-map', $obj('Overrides of settings for this node and its subtree (inheritance).')),
				'tokens' => $this->kit->ref('tokens-map', $obj('Design tokens for this node and its subtree.')),
				'variables' => $this->kit->ref('variables-map', $obj('Variables for this node and its subtree.')),
				'style' => $this->kit->ref('node-style', $obj('Node style: base, states, pseudo, bp.<breakpoint>, media (style module).')),
				'visibility' => [
					'type' => 'object',
					'additionalProperties' => false,
					'properties' => [
						'hidden' => ['type' => 'boolean', 'description' => 'Not rendered at all (stays in the document).'],
						'bp' => [
							'type' => 'object',
							'description' => 'Per breakpoint ("base" — below the smallest), mobile-first: false — hidden from this breakpoint up, true — shown again (CSS by the style module).',
							'propertyNames' => ['pattern' => '^[a-z][a-z0-9_-]{0,31}$'],
							'additionalProperties' => ['type' => 'boolean'],
						],
						'validity' => $this->kit->ref('validity', $obj('Validity window of the node (data module): {from, to, tz, on_expire: keep|hide|fallback}.')),
						'initial' => ['enum' => ['visible', 'hidden'], 'description' => 'State in the server HTML, also without JavaScript: hidden — the element gets the hidden attribute (it stays in the HTML; show / toggle actions and "when" can show it). Default visible (an own attrs.hidden is kept).'],
						'when' => [
							'type' => 'array',
							'minItems' => 1,
							'maxItems' => 10,
							'items' => self::condition(),
							'description' => 'Initial visibility decided in the browser before the first paint (the cached HTML is the same for everyone): every condition holds — shown, otherwise hidden (hidden attribute). A state remembered for the node id by a show / hide / toggle action with "persist" (on any landing of the project) wins over the conditions. Inside a linked library component the node is its instance node ("<instance>__<id>").',
						],
					],
				],
				'attrs' => AttrPolicy::schema(),
				'classes' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::CLASS_PATTERN], 'description' => 'CSS classes (not starting with "trl-").'],
				'anchor' => ['type' => 'string', 'pattern' => AttrPolicy::ID_PATTERN, 'description' => 'Anchor (element id) for #links; unique on the page; not starting with "trl-".'],
				'actions' => ['type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::ITEM_ID], 'description' => 'Ids of actions (actions module) bound to this element.'],
				'events' => ['type' => 'array', 'maxItems' => 50, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::ITEM_ID], 'description' => 'Ids of events (events module) bound to this element.'],
				'children' => ['type' => 'array', 'maxItems' => 1000, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => self::NODE_ID], 'description' => 'Ids of child nodes in order.'],
				'library' => $this->kit->ref('library-link', self::library()),
			],
			'allOf' => $allOf,
			'$defs' => $defs,
		];
	}

	/** One condition of visibility.when: the consent decision or a client variable (no selectors, no code). */
	public static function condition(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'description' => '{"consent": granted|denied|pending|saved|not_saved, "category"?} — the decision of the consent mechanism (localStorage trl_consent:<project_id> of the page project, read as is; pending = not_saved: no decision for the category) | {"var": "<name>", "op": eq|ne|exists|absent, "value"?} — a client variable set by an action of type set_var (values compared as strings).',
			'oneOf' => [
				['required' => ['consent'], 'not' => ['anyOf' => [['required' => ['var']], ['required' => ['op']], ['required' => ['value']]]]],
				['required' => ['var', 'op'], 'not' => ['anyOf' => [['required' => ['consent']], ['required' => ['category']]]]],
			],
			'if' => ['required' => ['op'], 'properties' => ['op' => ['enum' => ['eq', 'ne']]]],
			'then' => ['required' => ['value']],
			'properties' => [
				'consent' => ['enum' => ['granted', 'denied', 'pending', 'saved', 'not_saved'], 'description' => 'granted / denied / pending — state of the category; saved — the visitor decided (granted or denied), not_saved — no decision yet.'],
				'category' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,31}$', 'description' => 'Consent category as in the consent mechanism (analytics, marketing or your own); default analytics; "all" — the decision given for every category of the project at once.'],
				'var' => ['type' => 'string', 'pattern' => self::VAR_NAME, 'description' => 'Name of a client variable (action set_var).'],
				'op' => ['enum' => ['eq', 'ne', 'exists', 'absent'], 'description' => 'eq / ne — equal / not equal to "value" (a missing variable is not equal); exists / absent — set or not.'],
				'value' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => self::VAR_VALUE_MAX, 'description' => 'Value for eq / ne.'],
			],
		];
	}

	public static function library(): array
	{
		return [
			'type' => 'object',
			'description' => 'Library link: "linked" — the subtree comes from the component resource (central management; expanded by the resolver at the revision pinned in uses.resources or the latest, with params and overrides; children of the instance are ignored), "copy" — provenance of an independent copy.',
			'required' => ['ref', 'mode'],
			'additionalProperties' => false,
			'properties' => [
				'ref' => ['type' => 'string', 'pattern' => self::RESOURCE_ID, 'description' => 'Id of the component resource (same project).'],
				'mode' => ['enum' => ['linked', 'copy']],
				'params' => ['type' => 'object', 'description' => 'linked: values of the component parameters ({{param.x}}, {"$param": "x"}).'],
				'overrides' => [
					'type' => 'object',
					'description' => 'linked: per inner node (id inside the resource) — merge patch of node fields.',
					'propertyNames' => ['pattern' => self::NODE_ID],
					'additionalProperties' => ['type' => 'object'],
				],
			],
		];
	}

	/** Payload of the "component" resource (library: component or group of components). */
	public function componentResource(): array
	{
		return [
			'title' => 'Library component',
			'description' => 'Reusable component or group: a subtree of nodes with a single root and parameters substituted into it ({{param.x}} in strings, {"$param": "x"} as a whole value). A linked instance takes the root\'s place (keeps its id; inner nodes get "<instance>__<id>").',
			'type' => 'object',
			'required' => ['root', 'nodes'],
			'additionalProperties' => false,
			'properties' => [
				'title' => ['type' => 'string', 'maxLength' => 200],
				'description' => ['type' => 'string', 'maxLength' => 5000],
				'root' => ['type' => 'string', 'pattern' => self::NODE_ID],
				'nodes' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => $this->maxNodes, 'propertyNames' => ['pattern' => self::NODE_ID], 'additionalProperties' => ['$ref' => 'urn:trl:schema:node']],
				'params' => [
					'type' => 'object',
					'propertyNames' => ['pattern' => '^[a-z][a-z0-9_]{0,63}$'],
					'additionalProperties' => [
						'type' => 'object',
						'additionalProperties' => false,
						'properties' => [
							'type' => ['enum' => ['string', 'number', 'integer', 'boolean', 'url', 'html', 'media', 'array', 'object']],
							'default' => [],
							'required' => ['type' => 'boolean'],
							'description' => ['type' => 'string', 'maxLength' => 1000],
							'enum' => ['type' => 'array'],
						],
					],
				],
				'source' => ['type' => 'object', 'description' => 'Where it was saved from: {landing_id, nodes, at}.'],
			],
		];
	}

	private function typePart(ComponentTypeInterface $type): array
	{
		return $type->schema();
	}
}
