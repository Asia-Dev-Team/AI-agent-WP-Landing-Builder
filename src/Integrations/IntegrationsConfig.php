<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResolveResult;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;

/**
 * Final analytics configuration of a page: effective connections, events with their recipients, issues;
 * the client part modules.events of the page config (assets/js/events.js) and the <noscript> fallbacks of the
 * adapters (public pages only). Every render but the public page (preview, API) — test mode: nothing reaches the
 * counters (also ?trl_debug=1 on any page, decided in the browser). No connections — the events module is not
 * requested for analytics (no analytics on the page).
 */
final class IntegrationsConfig
{
	public function __construct(
		private readonly Connections $connections,
		private readonly Events $events,
		private readonly Providers $providers,
		private readonly SharedResources $resources,
		private readonly ?LandingStoreInterface $landings,
		private readonly ?Defaults $defaults,
	) {
	}

	/**
	 * @param list<array{id:string, payload:mixed}> $inherited
	 * @param callable(string): mixed $resource payload of an integration resource
	 * @return array{connections: list<array>, events: list<array>, nodes: array, issues: list<array>, off: bool}
	 */
	public function build(array $doc, array $inherited, callable $resource): array
	{
		$c = $this->connections->effective($doc, $inherited, $resource);
		$byId = [];
		foreach ($c['connections'] as $conn) {
			$byId[$conn['id']] = $conn;
		}
		$e = $this->events->client($doc, $byId, (int) $this->setting('events.repeat_interval_ms', 1000));
		return ['connections' => $c['connections'], 'events' => $e['events'], 'nodes' => $e['nodes'], 'issues' => [...$c['issues'], ...$e['issues']], 'off' => $c['off']];
	}

	/** modules.events part of the page config; $write — adapter files may be written (not for API renders). */
	public function client(array $built, bool $test, bool $write = true): array
	{
		$conns = [];
		foreach ($built['connections'] as $c) {
			$conns[] = [
				'id' => $c['id'],
				'provider' => $c['provider'],
				'public_id' => $c['public_id'],
				'init' => $c['init'],
				'trigger' => $c['trigger'],
				'delay_ms' => $c['delay_ms'],
				'consent' => $c['consent'],
				'script' => $this->providers->get($c['provider'])?->script($write),
			];
		}
		$out = ['connections' => $conns, 'events' => $built['events'], 'nodes' => $built['nodes'], 'idle_ms' => (int) $this->setting('integrations.idle_ms', 2000)];
		if ($test) {
			$out['test'] = true;
		}
		return $out;
	}

	public function forContext(RenderContext $ctx): array
	{
		return $this->build($ctx->state->doc, $this->inherited($ctx), fn (string $rid): mixed => $this->resources->payload($ctx, $rid, Connections::TYPE));
	}

	public function scripts(ComputedState $state, RenderContext $ctx): void
	{
		$built = $this->forContext($ctx);
		foreach ($built['issues'] as $i) {
			$ctx->addIssue($i);
		}
		if ($built['connections'] === []) {
			return;
		}
		$public = $ctx->mode() === RenderContext::PUBLIC;
		$ctx->useScript('events', $this->client($built, !$public, $ctx->mode() !== RenderContext::API));
		if (!$public) {
			return;
		}
		foreach ($built['connections'] as $c) {
			// a browser with scripts never loads <noscript> content, so the loading trigger and delay do not matter;
			// a connection waiting for consent has no fallback (without scripts consent cannot be given)
			if ($c['consent']['required']) {
				continue;
			}
			$html = $this->providers->get($c['provider'])?->noscript($c);
			if ($html !== null) {
				$ctx->bodyStart($html, 20, 'trl-int-' . $c['id']);
			}
		}
	}

	/** Inherited project connections: fixed in a version, live for a working copy. @return list<array{id:string, payload:mixed}> */
	public function inherited(RenderContext $ctx): array
	{
		if ($ctx->options->snapshot !== null) {
			$fixed = ResolveResult::fixed($ctx->state, 'integrations');
			return is_array($fixed['inherited'] ?? null) ? $fixed['inherited'] : [];
		}
		$projectId = $ctx->options->projectId;
		return $projectId === null ? [] : Connections::inherited($this->resources->ofProject($projectId, Connections::TYPE));
	}

	/** Hooks::SNAPSHOT_FIXED, key "integrations": the project connections the version inherits. */
	public function fixed(string $landingId): array
	{
		$projectId = $this->landings?->get($landingId)['project_id'] ?? null;
		return ['inherited' => is_string($projectId) ? Connections::inherited($this->resources->ofProject($projectId, Connections::TYPE)) : []];
	}

	private function setting(string $key, mixed $fallback): mixed
	{
		return $this->defaults !== null && $this->defaults->has($key) ? $this->defaults->get($key) : $fallback;
	}
}
