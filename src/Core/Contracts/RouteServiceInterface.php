<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Routing module (D). Public paths of landings.
 * Container id: RouteServiceInterface::class. (Signatures follow the implementation Routing\RouteService;
 * whoever changes one changes both.) The write operations run in their own Tx::run() — inside the
 * caller's transaction they become savepoints — and purge the nginx cache only after the commit.
 */
interface RouteServiceInterface
{
	/** Canonical stored form of a path (encoding, Unicode NFC, slashes, trailing-slash policy). */
	public function normalize(string $path): string;

	/**
	 * Availability of a path for a landing: conflicts with WordPress content, files, system and nginx
	 * routes, reserved paths of other plugins, other landings, redirects, reservations. Changes nothing.
	 *
	 * @param string|null $trailingSlash "always" | "never"; null — the default routing.trailing_slash
	 * @return array{available:bool, input:string, path:string, display_path:string, url:string, trailing_slash:string,
	 *               conflicts:list<array>, warnings:list<array>, owned_route:?array, nginx_cache:bool}
	 *         conflict/warning: {code: trl_route_conflict, reason, detail, message, object}
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_route_invalid_path
	 */
	public function check(string $path, ?string $landingId = null, ?string $trailingSlash = null): array;

	/** Absolute public URL of a landing, or null if it has no route. */
	public function publicUrl(string $landingId): ?string;

	/**
	 * Routes of a landing: live, working, retired (left on unpublish), redirects from previous addresses.
	 *
	 * @return array{live: ?array, working: ?array, retired: ?array, previous: list<array>, final_url: ?string}
	 */
	public function routesOf(string $landingId): array;

	/**
	 * Reserve the path of the working copy (document section "route": {path, trailing_slash?}); no path —
	 * the reservation is released. @throws TrlException trl_route_conflict, trl_route_invalid_path
	 */
	public function reserve(string $landingId, array $route): ?array;

	/**
	 * Publishing: the landing's live route at the path of the published version; the previous public
	 * address becomes a redirect by route.redirect_from_previous (301 | 302 | "none").
	 *
	 * @param array $meta {indexable?: bool, expiry?: array, version_id?: string}
	 * @return array{route: array, previous: ?array, purge_urls: list<string>}
	 */
	public function activate(string $landingId, array $route, array $meta = []): array;

	/**
	 * Taking a landing down: its live route becomes 404 / 410 (optional replacement URL) / redirect.
	 *
	 * @param string $behavior "404" | "410" | "redirect"
	 * @return array{route: ?array, purge_urls: list<string>}
	 */
	public function retire(string $landingId, string $behavior, ?array $target = null, int $status = 301): array;

	/**
	 * The landing is deleted: the reservation is dropped; served addresses keep answering 410 (or their 404/410).
	 *
	 * @return array{purge_urls: list<string>, changed: list<string>}
	 */
	public function release(string $landingId): array;

	/**
	 * Switch the routes of many landings in one transaction (batch publish / rollback).
	 * Change: {landing_id, action: "publish", route, meta?} | {landing_id, action: "unpublish", behavior, target?, status?}.
	 *
	 * @return array{results: list<array>, purge_urls: list<string>}
	 */
	public function applyPublication(array $changes): array;

	/** Purge the nginx cache of URLs after the transaction commits (all registered purgers). */
	public function schedulePurge(array $urls): void;
}
