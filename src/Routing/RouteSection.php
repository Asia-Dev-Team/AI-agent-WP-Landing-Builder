<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Document section "route" (owned by the Routing module):
 *   { "path": "/spring-sale/", "trailing_slash": "always"|"never", "redirect_from_previous": 301|302|"none" }
 * - on save (filter trl_validate_document): the path is normalized and, when the landing does not hold it
 *   yet, checked for conflicts — a conflict blocks the save (trl_route_conflict at /route/path); the
 *   reservation itself is made on trl_landing_saved (RouteService::reserve);
 * - on /validate and publish (ValidatorContributorInterface): the same, plus warnings; a missing path is a
 *   blocking error for publishing.
 */
final class RouteSection implements ValidatorContributorInterface
{
	public function __construct(private readonly RouteService $routes, private readonly ConflictChecker $checker)
	{
	}

	public static function schema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'path' => [
					'type' => 'string',
					'minLength' => 1,
					'maxLength' => PathNormalizer::MAX_LENGTH,
					'pattern' => '^/',
					'description' => 'Public path from the domain root, every segment chosen by the agent: "/spring-sale/", "/en/offer/", "/offer-en/", "/tours/city/ru/". Unicode or percent-encoded; no "?", "#", %2F, "." or ".." segments. Stored in canonical form (GET /routes/check shows it and the final URL).',
				],
				'trailing_slash' => [
					'enum' => PathNormalizer::POLICIES,
					'description' => 'Trailing slash of the canonical URL; other forms answer 301. Absent — the default routing.trailing_slash.',
				],
				'redirect_from_previous' => [
					'enum' => [301, 302, 'none'],
					'description' => 'When a published landing is published at another path: the previous public address redirects to the landing (301/302) or is freed ("none"). Absent — the default routing.redirect_from_previous.',
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Filter trl_validate_document: blocking errors of the section.
	 *
	 * @param list<array> $errors
	 * @return list<array>
	 */
	public function validateDocument(mixed $errors, mixed $document, mixed $landingId = null): array
	{
		$errors = is_array($errors) ? $errors : [];
		$route = is_array($document) && is_array($document['route'] ?? null) ? $document['route'] : [];
		$path = $route['path'] ?? null;
		if (!is_string($path) || $path === '') {
			return $errors;
		}
		try {
			$np = PathNormalizer::normalize($path, $this->routes->policy(is_string($route['trailing_slash'] ?? null) ? $route['trailing_slash'] : null), '/route/path');
		} catch (TrlException $e) {
			return array_merge($errors, $e->errors);
		}
		$res = $this->checker->check($np, is_string($landingId) ? $landingId : null, ['tolerate_owned' => true]);
		if ($res['owned'] !== null) {
			return $errors;   // the landing already holds this address
		}
		if ($res['conflicts'] !== []) {
			array_push($errors, ...RouteService::conflictException($res['conflicts'], '/route/path')->errors);
		}
		return $errors;
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$route = is_array($state->section('route')) ? $state->section('route') : [];
		$path = $route['path'] ?? null;
		if (!is_string($path) || $path === '') {
			return [Issues::error('trl_route_invalid_path', 'The landing has no public path: set /route/path before publishing.', '/route/path', $ctx->options->landingId)];
		}
		try {
			$np = PathNormalizer::normalize($path, $this->routes->policy(is_string($route['trailing_slash'] ?? null) ? $route['trailing_slash'] : null), '/route/path');
		} catch (TrlException $e) {
			return array_map(static fn (array $i): array => Issues::error($i['code'], $i['message'], $i['path'], $ctx->options->landingId), $e->errors);
		}
		$res = $this->checker->check($np, $ctx->options->landingId, ['tolerate_owned' => true]);
		$out = [];
		foreach ($res['conflicts'] as $c) {
			$out[] = Issues::make(Issues::ERROR, 'trl_route_conflict', $c['message'], '/route/path', $ctx->options->landingId, true, ['reason' => $c['reason'], 'detail' => $c['detail'], 'object' => $c['object']]);
		}
		foreach ($res['warnings'] as $w) {
			$out[] = Issues::make(Issues::WARNING, 'trl_route_warning', $w['message'], '/route/path', $ctx->options->landingId, false, ['reason' => $w['reason'], 'detail' => $w['detail'], 'object' => $w['object']]);
		}
		$out[] = Issues::info('trl_route_url', 'Public URL: ' . Site::url($np->canonical), '/route/path', $ctx->options->landingId);
		return $out;
	}
}
