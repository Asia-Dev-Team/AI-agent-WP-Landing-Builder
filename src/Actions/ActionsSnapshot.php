<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Links\LinkSources;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;

/**
 * What a version fixes for the actions module at publication (Hooks::SNAPSHOT_FIXED, key "actions"):
 * the lists of the "links" nodes that depend on other pages (collections, groups, children,
 * siblings, breadcrumbs chain, linking rules) and the URL parameter rules of the page (the url_params resource
 * may be named only by project settings, which the snapshot does not scan). Read from the computed document (the
 * Resolver, working mode, the pins of the document: linked library components expanded, inherited settings
 * applied); resources — the copies the snapshot holds, else the store (same project). URLs are not fixed.
 *
 * Fixed: { lists: {source key: list<item>}, url_params: rules }.
 */
final class ActionsSnapshot
{
	public function __construct(
		private readonly LinkSources $sources,
		private readonly SharedResources $resources,
		private readonly UrlParams $params,
		private readonly LandingInfo $landings,
		private readonly ?ResolverInterface $resolver,
	) {
	}

	/** @param array<string, array{revision:int, type:string, payload:mixed}> $resources copies held by the snapshot */
	public function fixed(string $landingId, array $document, array $resources = []): array
	{
		$projectId = $this->landings->get($landingId)['project_id'] ?? null;
		if (!is_string($projectId) || $projectId === '') {
			return [];
		}
		$computed = $this->computed($document, $landingId, $projectId, null);
		$resource = $this->lookup($resources, $projectId);
		return [
			'lists' => $this->lists($landingId, $projectId, $computed, $resource),
			'url_params' => $this->params->page($computed['settings'][UrlParams::SETTING] ?? null, static fn (string $rid): mixed => $resource($rid, 'url_params')),
		];
	}

	/**
	 * Lists of the "links" nodes of a computed document as they are now.
	 *
	 * @param callable(string, string): mixed|null $resource
	 * @return array<string, list<array>>
	 */
	public function lists(string $landingId, string $projectId, array $computed, ?callable $resource = null): array
	{
		$resource ??= $this->lookup([], $projectId);
		$out = [];
		foreach (LinkSources::usedSources($computed) as $key) {
			$out[$key] = $this->sources->source($key, $projectId, $landingId, $computed, $resource);
		}
		return $out;
	}

	/**
	 * The document as the page uses it: Resolver output; a version snapshot ($snapshot) resolves in its own mode.
	 */
	public function computed(array $document, string $landingId, string $projectId, ?array $snapshot): array
	{
		if ($this->resolver === null) {
			return $document;
		}
		$ctx = $snapshot !== null
			? new ResolveContext($landingId, $projectId, ResolveContext::VERSION, [], null, $snapshot)
			: new ResolveContext($landingId, $projectId);
		return $this->resolver->resolve($document, $ctx)->doc;
	}

	/** @return callable(string, string): mixed */
	private function lookup(array $held, string $projectId): callable
	{
		return function (string $rid, string $type) use ($held, $projectId): mixed {
			if (isset($held[$rid])) {
				return ($held[$rid]['type'] ?? null) === $type ? ($held[$rid]['payload'] ?? null) : null;
			}
			$r = $this->resources->get($rid, null, [], $projectId);
			return $r !== null && $r['type'] === $type ? $r['payload'] : null;
		};
	}
}
