<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Targeted cache invalidation: nginx fastcgi cache entries of given absolute URLs (GET and
 * HEAD keys), the module render cache and object cache. Never a global purge.
 * Registered in Registry::PURGERS.
 */
interface CachePurgerInterface
{
	/**
	 * @param list<string> $urls absolute URLs
	 * @return array report: url => result
	 */
	public function purge(array $urls): array;
}
