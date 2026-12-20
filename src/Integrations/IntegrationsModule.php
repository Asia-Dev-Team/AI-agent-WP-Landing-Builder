<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ScriptContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;
use AsiaDevTeam\LandingBuilder\Integrations\Api\IntegrationsController;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Module F (part 2) — analytics connections and events: document sections integrations and
 * events; resource type integration; adapters of Yandex Metrika, GA4, GTM, Meta Pixel, Clarity (extensible); the
 * client core assets/js/events.js (actions, URL parameters, events, adapters, test mode, window.TRL.debug) requested
 * by the script contributor; inherited project connections fixed in versions; /registry/integrations,
 * /registry/events, /landings/{id}/integrations.
 */
final class IntegrationsModule implements ModuleInterface
{
	public function id(): string
	{
		return 'integrations';
	}

	public function register(Container $c): void
	{
		Errors::register('trl_integrations_invalid', 422, 'An analytics connection or an event recipient is invalid: unknown provider, bad public id or init, missing or foreign connection.', false, 'integrations');
		$d = $c->get(Defaults::class);
		$d->define('integrations.idle_ms', 2000, ['type' => 'integer', 'minimum' => 0, 'maximum' => 60000], 'Connections with trigger "idle" load when the browser is idle, at most after this many milliseconds.', 'integrations');
		$d->define('events.repeat_interval_ms', 1000, ['type' => 'integer', 'minimum' => 0, 'maximum' => 3600000], 'Events with repeat "every": minimum time between two sends for one element (protection from double clicks and double handlers).', 'integrations');
		IntegrationsSchemas::register($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_integrations_duplicate' => 'A connection repeats another one (same provider and id): it is initialized once.',
			'trl_integrations_duplicate_event' => 'A connection gets the same event name twice from one event.',
			'trl_integrations_duplicate_pageview' => 'A connection counts the page view itself and gets a page_view event too: turn its automatic hit off or drop the recipient.',
			'trl_integrations_missing' => 'A connection does not exist or is not an integration resource.',
			'trl_integrations_no_recipients' => 'An event has no recipients connected here: it is only logged (window.TRL.debug).',
			'trl_integrations_provider' => 'Unknown analytics provider (GET /registry/integrations).',
			'trl_integrations_public_id' => 'The public id does not match the format of the provider.',
			'trl_integrations_recipient_off' => 'A recipient connection is not connected on this landing: the event is not sent there.',
			'trl_integrations_single' => 'The provider supports one connection per page: the others are not loaded.',
			'trl_integrations_target_missing' => 'The target node of an event is not on the page.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'integrations');
		}
		$doc = $c->get(Document::class);
		$doc->section('integrations', IntegrationsSchemas::ref('integrations-section'), [], 'integrations', 'Analytics of the landing: inherit project connections, turn inherited ones off, own connections; no connections — no analytics.');
		$doc->section('events', IntegrationsSchemas::ref('events-section'), [], 'integrations', 'Managed events: id => {type, condition, targets, params, repeat, recipients}. Types — GET /registry/events.');
		if ($c->has(ResourceStoreInterface::class)) {
			$c->get(ResourceStoreInterface::class)->defineType(Connections::TYPE, IntegrationsSchemas::ref('connection'), 'integrations', 'Analytics connection of the project: provider, public id, init, status, scope (project — inherited by every landing), loading conditions, consent.');
		}

		$opt = static fn (Container $c, string $id): ?object => $c->has($id) ? $c->get($id) : null;
		$c->set(Providers::class, static fn (): Providers => new Providers());
		$c->set(Connections::class, static fn (Container $c): Connections => new Connections($c->get(Providers::class)));
		$c->set(Events::class, static fn (): Events => new Events());
		$c->set(IntegrationsConfig::class, static fn (Container $c): IntegrationsConfig => new IntegrationsConfig($c->get(Connections::class), $c->get(Events::class), $c->get(Providers::class),
			$c->get(SharedResources::class), $opt($c, LandingStoreInterface::class), $c->get(Defaults::class)));
		$c->set(IntegrationsValidator::class, static fn (Container $c): IntegrationsValidator => new IntegrationsValidator($c->get(Providers::class), $c->get(SchemaRegistry::class), $opt($c, ResourceStoreInterface::class)));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new IntegrationsController($c));
		$registry->add(Registry::SCRIPTS, new class ($c) implements ScriptContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function scripts(ComputedState $state, RenderContext $ctx): void
			{
				$this->c->get(IntegrationsConfig::class)->scripts($state, $ctx);
				// events use the allowed visit parameters ({{visit.*}}, condition.visit): the page rules go along
				if (isset($ctx->scripts()['events']) && $this->c->has(PageActions::class)) {
					$this->c->get(PageActions::class)->useParams($ctx);
				}
			}
		});
	}

	public function boot(Container $c): void
	{
		add_filter(Hooks::VALIDATE_DOCUMENT, static function (mixed $errors, mixed $document = [], mixed $landingId = null, mixed $projectId = null) use ($c): mixed {
			return is_array($errors) && is_array($document) ? [...$errors, ...$c->get(IntegrationsValidator::class)->document($document, is_string($projectId) ? $projectId : null)] : $errors;
		}, 10, 4);
		add_filter(Hooks::VALIDATE_RESOURCE, static function (mixed $errors, mixed $type = null, mixed $payload = null) use ($c): mixed {
			return is_array($errors) && $type === Connections::TYPE && is_array($payload) ? [...$errors, ...$c->get(IntegrationsValidator::class)->connection($payload)] : $errors;
		}, 10, 3);
		add_filter(Hooks::SNAPSHOT_FIXED, static function (mixed $fixed, mixed $landingId = null) use ($c): mixed {
			if (is_array($fixed) && is_string($landingId)) {
				$fixed['integrations'] = $c->get(IntegrationsConfig::class)->fixed($landingId);
			}
			return $fixed;
		}, 10, 2);
	}
}
