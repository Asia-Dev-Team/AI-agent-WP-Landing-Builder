<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Indexing;

use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;

/**
 * Indexing work after publications: rebuild of the landings sitemap and notifications.
 * Lifecycle fires Hooks::INDEXING_FLUSH after the publish answer (and in phase (c) of batch publishing); small
 * work runs right there, large work — a long operation of type seo.indexing (/jobs): more published landings
 * than sitemap.sync_limit, or more than NOTIFY_SYNC published landings to announce through Recrawler (each
 * ~4 s; taken-down landings are not announced). A rebuild that meets another one in progress only marks the
 * sitemap dirty: the running one builds again (SitemapFiles::rebuild). Files and pings inside a transaction wait
 * for its commit.
 */
final class Indexing
{
	public const NOTIFY_SYNC = 3;

	public function __construct(
		private readonly Notifier $notifier,
		private readonly SitemapBuilder $builder,
		private readonly SitemapFiles $files,
		private readonly Defaults $defaults,
		private readonly LandingStoreInterface $landings,
		private readonly ?Jobs $jobs = null,
	) {
	}

	/** @param list<string> $landingIds landings published or taken down */
	public function flush(array $landingIds): ?array
	{
		$ids = array_values(array_unique(array_filter($landingIds, 'is_string')));
		$announced = $this->notifier->mode() === 'recrawler' ? count(array_filter($ids, fn (string $id): bool => $this->isPublished($id))) : 0;
		if ($this->jobs !== null && ($announced > self::NOTIFY_SYNC || $this->large())) {
			return $this->jobs->create(IndexingJob::TYPE, ['landing_ids' => $ids, 'sitemap' => true]);
		}
		Tx::afterCommit(function () use ($ids): void {
			$this->guard(fn () => $this->rebuildNow());
			foreach ($ids as $id) {
				$this->guard(fn () => $this->notifier->notify($id));
			}
		});
		return null;
	}

	/**
	 * Rebuild the sitemap: right now, or as a long operation when it is large.
	 *
	 * @return array{job: ?array, result: ?array} result null with job null — another rebuild is running and builds again
	 */
	public function rebuild(): array
	{
		if ($this->jobs !== null && $this->large()) {
			return ['job' => $this->jobs->create(IndexingJob::TYPE, ['landing_ids' => [], 'sitemap' => true]), 'result' => null];
		}
		return ['job' => null, 'result' => $this->rebuildNow()];
	}

	/** @return array|null null — another process holds the sitemap and will build it again */
	public function rebuildNow(): ?array
	{
		return $this->files->rebuild(fn (): iterable => $this->builder->all(), $this->maxUrls(), $this->maxBytes());
	}

	public function maxUrls(): int
	{
		return (int) $this->defaults->get('sitemap.max_urls');
	}

	public function maxBytes(): int
	{
		return (int) $this->defaults->get('sitemap.max_bytes');
	}

	private function large(): bool
	{
		return $this->builder->publishedCount() > (int) $this->defaults->get('sitemap.sync_limit');
	}

	private function isPublished(string $id): bool
	{
		try {
			return ($this->landings->get($id)['status'] ?? null) === 'published';
		} catch (\Throwable) {
			return false;
		}
	}

	private function guard(callable $fn): void
	{
		try {
			$fn();
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] seo indexing: ' . $e::class . ': ' . $e->getMessage());
		}
	}
}
