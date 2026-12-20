<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Api\ActionsController;
use AsiaDevTeam\LandingBuilder\Actions\Api\LinksController;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkGraph;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkSources;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinkStore;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinksType;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Types\MapLinks;
use AsiaDevTeam\LandingBuilder\Actions\Types\Messengers;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PublishHookInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Module F (part 1) — target actions and links, URL parameters, internal linking:
 * document sections actions and links; resource types action, url_params, collection, link_rule; the
 * inheritable setting actions.url_params; attributes of nodes' elements for their actions
 * (Hooks::COMPONENT_ACTION_ATTRS); the component type "links"; the link graph trl_links (publish hook);
 * fixed lists in versions (Hooks::SNAPSHOT_FIXED); /registry/actions, /links/*, /landings/{id}/links, /published;
 * visibility of nodes and client variables (show, hide, toggle, set_var; chains of actions on one click).
 * Analytics, events and the client script config — module Integrations.
 */
final class ActionsModule implements ModuleInterface
{
	public function id(): string
	{
		return 'actions';
	}

	public function register(Container $c): void
	{
		Errors::register('trl_actions_invalid', 422, 'An action, a link or a linking resource refers to a missing, foreign or wrong object, or misses a required field.', false, 'actions');
		self::defaults($c->get(Defaults::class));
		ActionsSchemas::register($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_actions_anchor_missing' => 'The anchor node of an action is not on the page or has no anchor.',
			'trl_actions_bad_map' => 'A map action needs a known provider and a query or coordinates.',
			'trl_actions_bad_modal' => '"modal" must be the id of a node of type modal on this page.',
			'trl_actions_bad_recipient' => 'The recipient of a messenger or phone action must be an international phone number or a username.',
			'trl_actions_bad_url' => 'fallback must be an absolute http(s) URL, tel:, mailto: or a site path.',
			'trl_actions_chain' => 'A node with show / hide / toggle / set_var actions has more than one navigation action, or the navigation action is not the last in node.actions.',
			'trl_actions_duplicate_handler' => 'Two actions of a node both give a link; only the first one is used.',
			'trl_actions_foreign_landing' => 'The target landing belongs to another project (use type external).',
			'trl_actions_incomplete' => 'An action misses a required field of its type (GET /registry/actions).',
			'trl_actions_link_target' => 'The target of a link list or a linking rule is missing or not a landing of the project.',
			'trl_actions_links_not_fixed' => 'The version does not hold a link list used by the page: the list is empty until the page is published again.',
			'trl_actions_links_source' => 'A node of type links needs props.source (and props.group / props.collection for those sources).',
			'trl_actions_message_unsupported' => 'The messenger has no prefilled message by link; the message is left out.',
			'trl_actions_missing_resource' => 'The shared action does not exist, is not an action or belongs to another project.',
			'trl_actions_no_fallback' => 'The messenger has no web link: without "fallback" visitors without the app get no link.',
			'trl_actions_target_hidden' => 'The target node of a show / hide / toggle action is not rendered (visibility.hidden, validity window): the action does nothing.',
			'trl_actions_target_missing' => 'The target landing does not exist.',
			'trl_actions_target_node' => 'The target node of a show / hide / toggle action is not on the page (inside a linked library component: the id of a node of the component, or the full id "<instance>__<id>").',
			'trl_actions_target_unpublished' => 'The target landing of an action is not published.',
			'trl_actions_unknown_event' => 'An action names an event that is not defined in the section events.',
			'trl_actions_unknown_messenger' => 'Unknown messenger (GET /registry/actions).',
			'trl_actions_unknown_type' => 'Unknown action type (GET /registry/actions).',
			'trl_actions_unused' => 'An action is not bound to any node.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'actions');
		}
		$doc = $c->get(Document::class);
		$doc->section('actions', ActionsSchemas::ref('actions-section'), [], 'actions', 'Target actions: id => {type, …} or {ref: res_… shared action}. Nodes bind them by id; each element is a separate place "<node>:<action>". Types — GET /registry/actions.');
		$doc->section('links', ActionsSchemas::ref('links-section'), [], 'actions', 'Internal linking: parent, thematic groups, related pages, automatic rules on/off. Shown by nodes of type links.');

		add_action(Hooks::INHERITABLE_PARAMS, static function (mixed $params): void {
			if (is_object($params) && method_exists($params, 'declare')) {
				$params->declare(UrlParams::SETTING, UrlParams::BASE, ActionsSchemas::ref('url-params-setting'), 'URL parameter rules: kept visit parameters, denied ones, passing to internal / external links and domains, merge or replace. A level replaces the whole value of the level above; {"ref": "res_…"} — a shared url_params resource as the base.', 'actions', ['project', 'landing']);
			}
		});

		$opt = static fn (Container $c, string $id): ?object => $c->has($id) ? $c->get($id) : null;
		if ($c->has(ResourceStoreInterface::class)) {
			$store = $c->get(ResourceStoreInterface::class);
			$store->defineType('action', ActionsSchemas::ref('action'), 'actions', 'Shared target action of the project: landings use it as {"ref": "res_…"} in their actions section.');
			$store->defineType('url_params', ActionsSchemas::ref('url-params'), 'actions', 'Shared URL parameter rules of the project: named by actions.url_params {"ref": "res_…"} or by an action\'s url_params.');
			$store->defineType(LinkSources::COLLECTION, ActionsSchemas::ref('collection'), 'actions', 'Thematic group, catalog or navigation list; shown by nodes of type links, fixed in versions.');
			$store->defineType(LinkSources::RULE, ActionsSchemas::ref('link-rule'), 'actions', 'Automatic internal linking rule of the project.');
		}

		$c->set(ActionTypes::class, static fn (): ActionTypes => new ActionTypes());
		$c->set(Messengers::class, static fn (): Messengers => new Messengers());
		$c->set(MapLinks::class, static fn (): MapLinks => new MapLinks());
		$c->set(ActionBuilder::class, static fn (Container $c): ActionBuilder => new ActionBuilder($c->get(ActionTypes::class), $c->get(Messengers::class), $c->get(MapLinks::class)));
		$c->set(UrlParams::class, static fn (Container $c): UrlParams => new UrlParams($c->get(Defaults::class)));
		$c->set(SharedResources::class, static fn (Container $c): SharedResources => new SharedResources($opt($c, ResourceStoreInterface::class)));
		$c->set(LandingInfo::class, static fn (Container $c): LandingInfo => new LandingInfo($opt($c, LandingStoreInterface::class), $opt($c, RouteServiceInterface::class)));
		$c->set(PageActions::class, static fn (Container $c): PageActions => new PageActions($c->get(ActionBuilder::class), $c->get(UrlParams::class), $c->get(SharedResources::class), $c->get(LandingInfo::class), $c->get(Defaults::class), $c->get(ActionTypes::class)));
		$c->set(LinkSources::class, static fn (Container $c): LinkSources => new LinkSources($opt($c, LandingStoreInterface::class), $opt($c, VersionReaderInterface::class), $c->get(SharedResources::class), $c->get(LandingInfo::class)));
		$c->set(LinkStore::class, static fn (Container $c): LinkStore => new LinkStore($c->has(Schema::class) ? $c->get(Schema::class) : null));
		$c->set(ActionsSnapshot::class, static fn (Container $c): ActionsSnapshot => new ActionsSnapshot($c->get(LinkSources::class), $c->get(SharedResources::class), $c->get(UrlParams::class), $c->get(LandingInfo::class), $opt($c, ResolverInterface::class)));
		$c->set(LinkGraph::class, static fn (Container $c): LinkGraph => new LinkGraph($c->get(LinkStore::class), $c->get(LinkSources::class), $c->get(LandingInfo::class), $c->get(ActionsSnapshot::class), $opt($c, LandingStoreInterface::class), $opt($c, VersionReaderInterface::class)));
		$c->set(ActionsValidator::class, static fn (Container $c): ActionsValidator => new ActionsValidator($c->get(ActionTypes::class), $c->get(Messengers::class), $opt($c, ResourceStoreInterface::class), $opt($c, LandingStoreInterface::class), $c->get(SharedResources::class)));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new ActionsController($c));
		$registry->add(Registry::CONTROLLERS, new LinksController($c));
		$registry->add(Registry::PUBLISH_HOOKS, new class ($c) implements PublishHookInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function onPublish(array $landing, array $version, string $publicUrl): void
			{
				ActionsModule::resetCaches($this->c);
				$this->c->get(LinkGraph::class)->onPublish($landing, $version);
			}

			public function onUnpublish(array $landing, string $behavior, ?string $publicUrl, ?string $target = null): void
			{
				ActionsModule::resetCaches($this->c);
				$this->c->get(LinkGraph::class)->forget((string) $landing['id']);
			}
		});
		$registry->add(Registry::VALIDATORS, new class ($c) implements ValidatorContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function validate(ComputedState $state, RenderContext $ctx): array
			{
				return $this->c->get(ActionsValidator::class)->validate($state, $ctx);
			}
		});
	}

	public function boot(Container $c): void
	{
		add_action(Hooks::COMPONENT_TYPES, static function (mixed $registry = null, mixed $kit = null) use ($c): void {
			if (is_object($registry) && is_object($kit) && method_exists($registry, 'add')) {
				$c->get(PageActions::class)->useKit($kit);
				$registry->add(new LinksType($c->get(LinkSources::class), $c->get(PageActions::class), $c->get(SharedResources::class), $c->get(LandingInfo::class), $kit));
			}
		}, 10, 2);
		add_filter(Hooks::COMPONENT_ACTION_ATTRS, static function (mixed $attrs, mixed $node = null, mixed $ctx = null) use ($c): mixed {
			return is_array($attrs) && is_array($node) && $ctx instanceof RenderContext ? $c->get(PageActions::class)->attrs($attrs, $node, $ctx) : $attrs;
		}, 10, 3);
		add_filter(Hooks::VALIDATE_DOCUMENT, static function (mixed $errors, mixed $document = [], mixed $landingId = null, mixed $projectId = null) use ($c): mixed {
			return is_array($errors) && is_array($document)
				? [...$errors, ...$c->get(ActionsValidator::class)->document($document, is_string($projectId) ? $projectId : null, is_string($landingId) ? $landingId : null)]
				: $errors;
		}, 10, 4);
		add_filter(Hooks::VALIDATE_RESOURCE, static function (mixed $errors, mixed $type = null, mixed $payload = null, mixed $projectId = null) use ($c): mixed {
			return is_array($errors) && is_string($type) ? [...$errors, ...$c->get(ActionsValidator::class)->resourcePayload($type, $payload, is_string($projectId) ? $projectId : null)] : $errors;
		}, 10, 4);
		add_filter(Hooks::SNAPSHOT_FIXED, static function (mixed $fixed, mixed $landingId = null, mixed $document = [], mixed $resources = []) use ($c): mixed {
			if (!is_array($fixed) || !is_string($landingId) || !is_array($document)) {
				return $fixed;
			}
			$fixed['actions'] = $c->get(ActionsSnapshot::class)->fixed($landingId, $document, is_array($resources) ? $resources : []);
			return $fixed;
		}, 10, 4);
		add_filter(Hooks::REFERRING_LANDINGS, static function (mixed $ids, mixed $landingId = null) use ($c): mixed {
			return is_array($ids) && is_string($landingId) ? [...$ids, ...$c->get(LinkGraph::class)->referring($landingId)] : $ids;
		}, 10, 2);
		add_action(Hooks::LANDING_DELETED, static function (mixed $landingId = null) use ($c): void {
			self::resetCaches($c);
			if (is_string($landingId)) {
				$c->get(LinkGraph::class)->forget($landingId);
			}
		}, 10, 1);
		foreach ([Hooks::CACHE_RESET, Hooks::LANDING_SAVED, Hooks::RESOURCE_CHANGED, Hooks::RESOURCE_DELETED] as $hook) {
			add_action($hook, static function () use ($c): void {
				self::resetCaches($c);
			}, 10, 0);
		}
	}

	/** Forget what this request remembered about landings and resources (they changed, or the work was rolled back). */
	public static function resetCaches(Container $c): void
	{
		$c->get(LandingInfo::class)->reset();
		$c->get(LinkSources::class)->reset();
		$c->get(ActionsValidator::class)->reset();
	}

	private static function defaults(Defaults $d): void
	{
		$m = 'actions';
		$d->define('actions.open', new \stdClass(), ['type' => 'object', 'propertyNames' => ['pattern' => '^[a-z][a-z0-9_]{1,31}$'], 'additionalProperties' => ['enum' => ['same', 'new']]], 'Open mode per action type when the action does not set "open" (e.g. {"internal": "same", "external": "new"}); missing types use the type default (GET /registry/actions).', $m);
		$d->define('actions.map_provider', 'google', ['enum' => MapLinks::PROVIDERS], 'Map service of map actions without map.provider: google | yandex.', $m);
		$d->define('actions.if_unpublished', 'fallback', ['enum' => ['fallback', 'text']], 'Internal action to a landing that is not published: the fallback link (no fallback — no link), or text only.', $m);
		$d->define(UrlParams::DENY, UrlParams::LOCKED_DENY, ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100]], 'URL parameters never kept or passed to links: personal and service data, parameters reserved by the builder (trl_*). Config only: TRL_DEFAULTS.', $m, true);
	}
}
