<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Api;

use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;
use AsiaDevTeam\LandingBuilder\Integrations\Connections;
use AsiaDevTeam\LandingBuilder\Integrations\Events;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsConfig;

/**
 * GET /registry/integrations (adapters), GET /registry/events (event types, conditions, parameters, repeat rules),
 * GET /landings/{id}/integrations — final analytics configuration of a landing with inheritance: connections with their source, events with recipients, issues, the client
 * config the page gets.
 */
final class IntegrationsController extends Controller
{
	public function register(): void
	{
		$this->route('/registry/integrations', 'GET', [$this, 'providers'], ['response' => 'integration-registry', 'summary' => 'Analytics adapters: public id format, init schema, hosts, several per page or one, noscript, how events are sent; loading triggers and consent.', 'tags' => ['describe']]);
		$this->route('/registry/events', 'GET', [$this, 'events'], ['response' => 'event-registry', 'summary' => 'Event types with their conditions and targets, parameter placeholders, repeat modes, recipients, test mode and diagnostics (window.TRL.debug).', 'tags' => ['describe']]);
		$this->route('/landings/{id}/integrations', 'GET', [$this, 'landing'], [
			'response' => 'landing-integrations', 'summary' => 'Final analytics configuration of the working copy of a landing: effective connections (inherited, own, turned off), events with recipients, issues, client config.',
			'tags' => ['integrations'], 'params' => ['id' => '[^/]+'],
		]);
	}

	public function providers(): array
	{
		return [
			'providers' => array_values(array_map(static fn ($a): array => $a->describe(), $this->c->get(Providers::class)->all())),
			'triggers' => ['immediate', 'interaction', 'idle', 'consent'],
			'consent' => 'load.consent {required, category} (or trigger consent): the connection waits for window.TRL.consent("<category>", true) or an action of type consent; the choice is kept per project of the page in localStorage (trl_consent:<project_id>), "all" — every category of this project. Withdrawn consent: nothing more is sent to such connections and the adapters are told (GA4 consent update, Meta fbq consent revoke, Clarity consent).',
			'inheritance' => 'Resources of type integration with scope "project" go to every landing of the project; a landing turns them off (integrations.disabled) or all of them (integrations.inherit false) and adds its own (integrations.connections).',
		];
	}

	public function events(): array
	{
		$types = [];
		foreach (Events::REGISTRY as $id => $t) {
			$types[] = ['id' => $id] + $t;
		}
		return [
			'types' => $types,
			'placeholders' => ['{{node.id}}', '{{node.name}}', '{{node.type}}', '{{node.role}}', '{{action.id}}', '{{action.name}}', '{{action.type}}', '{{event.id}}', '{{event.name}}', '{{event.type}}', '{{visit.<allowed parameter>}}', '{{page.*}}', '{{project.*}}', '{{var.*}}'],
			'repeat' => ['once', 'once_per_target', 'every'],
			'recipients' => '{connection, event_name?, params_map? {our: theirs | false}, params?} — one event to several systems, each with its own name and parameters.',
			'binding' => 'node.events (element of the node), action.events (click on the place "<node>:<action>"), targets {nodes, roles, types}.',
			'test_mode' => 'Preview pages and any page opened with ?trl_debug=1: providers are not loaded and nothing is sent; every would-be call is logged.',
			'diagnostics' => 'window.TRL.debug: {test, log: [{t, type: init|load|call|send|skip|error, …}], sent: [...], errors: [...], connections: {id: state}}; window.TRL.events.track(eventId, params) fires a custom event.',
		];
	}

	public function landing(\WP_REST_Request $r): array
	{
		$landing = $this->c->get(LandingStoreInterface::class)->get($this->urlParam($r, 'id'));
		$id = (string) $landing['id'];
		$projectId = (string) $landing['project_id'];
		$config = $this->c->get(IntegrationsConfig::class);
		$resources = $this->c->get(SharedResources::class);
		$doc = $this->c->has(ResolverInterface::class) ? $this->c->get(ResolverInterface::class)->resolve(is_array($landing['document'] ?? null) ? $landing['document'] : [], new ResolveContext($id, $projectId))->doc : ($landing['document'] ?? []);
		$pins = is_array($doc['$computed']['pins'] ?? null) ? $doc['$computed']['pins'] : [];
		$inherited = Connections::inherited($resources->ofProject($projectId, Connections::TYPE));
		$built = $config->build($doc, $inherited, static function (string $rid) use ($resources, $pins, $projectId): mixed {
			$res = $resources->get($rid, null, $pins, $projectId);
			return $res !== null && $res['type'] === Connections::TYPE ? $res['payload'] : null;
		});
		$section = is_array($doc['integrations'] ?? null) ? $doc['integrations'] : [];
		return [
			'landing_id' => $id,
			'analytics' => !$built['off'],
			'inherit' => ($section['inherit'] ?? true) !== false,
			'disabled' => array_values((array) ($section['disabled'] ?? [])),
			'connections' => $built['connections'],
			'events' => $built['events'],
			'issues' => $built['issues'],
			'client' => $built['connections'] === [] ? null : $config->client($built, false, false),
		];
	}
}
