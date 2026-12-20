<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Module work that must happen when a landing version is published or a landing is taken down:
 * write the web app manifest file, update the landings sitemap, recompute the link graph, notify
 * Recrawler… Registered in Registry::PUBLISH_HOOKS; called by the Lifecycle module inside the
 * publish transaction — external effects (files, pings, purges) go through Tx::afterCommit().
 * A rollback publishes an older version, so onPublish() is called for it too; batch publishing calls
 * the hooks once per landing in phase (b).
 */
interface PublishHookInterface
{
	/**
	 * @param array $landing landing record after publishing
	 * @param array $version { id, number, snapshot, deps }
	 * @param string $publicUrl absolute public URL
	 */
	public function onPublish(array $landing, array $version, string $publicUrl): void;

	/**
	 * @param string $behavior "404" | "410" | "redirect"
	 * @param string|null $target redirect target (absolute URL) when $behavior is "redirect"
	 */
	public function onUnpublish(array $landing, string $behavior, ?string $publicUrl, ?string $target = null): void;
}
