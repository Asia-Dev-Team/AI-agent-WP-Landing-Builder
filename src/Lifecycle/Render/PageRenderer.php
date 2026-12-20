<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Render;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderResult;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;

/**
 * One place where the Lifecycle module calls the page pipeline (the public page, the
 * preview and the API use the same pipeline, only the mode differs):
 * - a working copy — ResolveContext::WORKING (current shared resources, except pinned revisions);
 * - a version — ResolveContext::VERSION with the self-contained snapshot (nothing else is read).
 */
final class PageRenderer
{
	public function __construct(private readonly Container $c)
	{
	}

	/** Options for the working copy of a landing record. */
	public function workingOptions(array $landing, string $mode, ?string $publicUrl = null, ?\DateTimeImmutable $now = null): RenderOptions
	{
		return new RenderOptions(
			$mode,
			(string) $landing['id'],
			(string) ($landing['project_id'] ?? '') ?: null,
			null,
			$publicUrl ?? $this->urlOf($landing),
			ResolveContext::WORKING,
			[],
			$now,
			null,
		);
	}

	/** Options for a version (record with "snapshot") of the landing. */
	public function versionOptions(array $landing, array $version, string $mode, ?string $publicUrl = null, ?\DateTimeImmutable $now = null): RenderOptions
	{
		$snapshot = is_array($version['snapshot'] ?? null) ? $version['snapshot'] : [];
		$project = $snapshot['resolved_context']['project']['id'] ?? ($landing['project_id'] ?? null);
		return new RenderOptions(
			$mode,
			(string) $landing['id'],
			is_string($project) && $project !== '' ? $project : null,
			isset($version['id']) ? (string) $version['id'] : null,
			$publicUrl ?? $this->urlOf($landing, $snapshot['document'] ?? null),
			ResolveContext::VERSION,
			[],
			$now,
			$snapshot,
		);
	}

	public function renderWorking(array $landing, string $mode = RenderContext::API, ?string $publicUrl = null, ?\DateTimeImmutable $now = null): RenderResult
	{
		return $this->pipeline()->render(self::document($landing['document'] ?? []), $this->workingOptions($landing, $mode, $publicUrl, $now));
	}

	public function renderVersion(array $landing, array $version, string $mode = RenderContext::API, ?string $publicUrl = null, ?\DateTimeImmutable $now = null): RenderResult
	{
		return $this->pipeline()->render(self::document($version['snapshot']['document'] ?? []), $this->versionOptions($landing, $version, $mode, $publicUrl, $now));
	}

	/** @return array{issues: list<array>, grouped: array, blocking: bool, result: RenderResult} */
	public function validateWorking(array $landing, ?string $publicUrl = null): array
	{
		return $this->pipeline()->validate(self::document($landing['document'] ?? []), $this->workingOptions($landing, RenderContext::API, $publicUrl));
	}

	/** @return array{issues: list<array>, grouped: array, blocking: bool, result: RenderResult} */
	public function validateVersion(array $landing, array $version, string $mode = RenderContext::API, ?string $publicUrl = null): array
	{
		return $this->pipeline()->validate(self::document($version['snapshot']['document'] ?? []), $this->versionOptions($landing, $version, $mode, $publicUrl));
	}

	/**
	 * Public URL a rendered document will have: the address its route asks for (a working copy that moves
	 * shows its new address), else the landing's live address, else ''.
	 */
	public function urlOf(array $landing, mixed $document = null): string
	{
		$routes = $this->c->get(RouteServiceInterface::class);
		$doc = is_array($document) ? $document : ($landing['document'] ?? []);
		$path = is_array($doc) ? ($doc['route']['path'] ?? null) : null;
		if (is_string($path) && $path !== '') {
			try {
				return rtrim((string) home_url('/'), '/') . $routes->normalize($path);
			} catch (\Throwable) {
				// an invalid path: fall back to the live address
			}
		}
		return $routes->publicUrl((string) $landing['id']) ?? '';
	}

	/** Nearest future validity boundary of the values used by a render (Unix time), or null. */
	public static function nextBoundary(RenderResult $result): ?int
	{
		$b = $result->state->doc['$computed']['next_boundary'] ?? null;
		if (is_int($b)) {
			return $b;
		}
		if (!is_string($b) || $b === '') {
			return null;
		}
		$t = strtotime($b);
		return $t === false ? null : $t;
	}

	/** Ids of other landings a render points to (links, language switcher…). @return list<string> */
	public static function linkedLandings(RenderResult $result, ?string $self = null): array
	{
		$ids = [];
		foreach ($result->dependencies as $d) {
			if (($d['type'] ?? '') === 'landing' && is_string($d['id'] ?? null) && $d['id'] !== $self) {
				$ids[$d['id']] = true;
			}
		}
		return array_keys($ids);
	}

	private static function document(mixed $doc): array
	{
		return is_array($doc) ? $doc : [];
	}

	private function pipeline(): Pipeline
	{
		return $this->c->get(Pipeline::class);
	}
}
