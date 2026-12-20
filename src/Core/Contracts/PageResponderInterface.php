<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Lifecycle module (H). Sends the public page of a published landing for a matched route: HTML from
 * the render cache or rendered from the version snapshot, with caching and indexing headers. Ends the
 * request (exit). Called by the Routing module's request handler.
 * Container id: PageResponderInterface::class.
 */
interface PageResponderInterface
{
	/**
	 * @param array $match the matched live route (Routing\Http\RequestHandler): { route_id, path, url, query,
	 *        type: "live", landing_id, version_id, status_code, expired: bool, expires_at: ?string (UTC),
	 *        nginx_cache: bool (false — send X-Accel-Expires: 0, e.g. paths with %XX), indexable: bool }.
	 *        Never let nginx cache past expires_at. When the landing's validity ended with on_expire = "version",
	 *        version_id is the version to render.
	 * @param bool $headOnly HEAD request — headers only
	 */
	public function respond(array $match, bool $headOnly): never;
}
