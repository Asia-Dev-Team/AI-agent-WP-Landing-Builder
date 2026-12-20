<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Indexing;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobCancellableInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;

/**
 * Long operation "seo.indexing": notifications of the given landings (one Recrawler call per portion — it takes
 * seconds — made after the portion's transaction commits), then the sitemap rebuilt in portions. Everything happens inside step(), before the state is saved:
 * the <url> elements of a portion go to a temporary file (a repeated portion overwrites its file), the last
 * portion checks that every portion is there and writes the sitemap; a failure of a write fails the operation
 * (nothing is reported done that was not). Params: {landing_ids: list<string>, sitemap: bool}.
 */
final class IndexingJob implements JobHandlerInterface, JobCancellableInterface
{
	public const TYPE = 'seo.indexing';

	public function __construct(private readonly Container $c)
	{
	}

	private function notifier(): Notifier
	{
		return $this->c->get(Notifier::class);
	}

	private function builder(): SitemapBuilder
	{
		return $this->c->get(SitemapBuilder::class);
	}

	private function files(): SitemapFiles
	{
		return $this->c->get(SitemapFiles::class);
	}

	public function type(): string
	{
		return self::TYPE;
	}

	public function start(array $params, string $jobId): array
	{
		$ids = $params['landing_ids'] ?? [];
		if (!is_array($ids) || !array_is_list($ids) || count($ids) > 10000 || array_filter($ids, static fn ($x): bool => !is_string($x)) !== []) {
			throw TrlException::of('trl_validation_failed', 'landing_ids must be a list of landing ids.', '/params/landing_ids');
		}
		if (!is_bool($params['sitemap'] ?? true)) {
			throw TrlException::of('trl_validation_failed', 'sitemap must be true or false.', '/params/sitemap');
		}
		$sitemap = ($params['sitemap'] ?? true) === true;
		$total = count($ids) + ($sitemap ? (int) ceil($this->builder()->publishedCount() / SitemapBuilder::PORTION) + 1 : 0);
		return ['total' => max(1, $total), 'done' => 0, 'i' => 0, 'offset' => 0, 'urls' => 0, 'portions' => 0];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$ids = array_values((array) ($params['landing_ids'] ?? []));
		$sitemap = ($params['sitemap'] ?? true) === true;
		$recrawler = $this->notifier()->mode() === 'recrawler';
		while (microtime(true) < $deadline) {
			if ($state['i'] < count($ids)) {
				// after the portion's state is committed: a slow Recrawler answer never holds the transaction
				// (lock timeout → the portion repeated → a second notification, its journal rolled back)
				$id = (string) $ids[$state['i']];
				Tx::afterCommit(fn () => $this->notifier()->notify($id));
				$state['i']++;
				$state['done']++;
				if ($recrawler) {
					return $state;   // one synchronous Recrawler call per portion
				}
				continue;
			}
			if (!$sitemap) {
				return $this->finish($state, null);
			}
			$p = $this->builder()->portion((int) $state['offset']);
			try {
				$this->files()->writeChunk($jobId, (int) $state['offset'], $p['urls']);
			} catch (\RuntimeException $e) {
				return $this->fail($state, $jobId, $e);
			}
			$state['offset'] += $p['count'];
			$state['urls'] += count($p['urls']);
			$state['portions']++;
			$state['done']++;
			if ($p['count'] < SitemapBuilder::PORTION) {
				$files = $this->files();
				if ($files->chunkCount($jobId) !== $state['portions']) {
					return $this->fail($state, $jobId, new \RuntimeException('portions of the sitemap are missing: ' . $files->chunkCount($jobId) . ' of ' . $state['portions']));
				}
				$indexing = $this->c->get(Indexing::class);
				try {
					$r = $files->assemble($jobId, $indexing->maxUrls(), $indexing->maxBytes());
				} catch (\RuntimeException $e) {
					return $this->fail($state, $jobId, $e);
				}
				return $this->finish($state, ['urls' => $r['urls'], 'parts' => $r['parts'], 'url' => $r['url']]);
			}
		}
		return $state;
	}

	public function cancel(array $params, array $state, string $jobId): void
	{
		$this->files()->dropChunks($jobId);
	}

	private function finish(array $state, ?array $sitemap): array
	{
		return ['finished' => true, 'failed' => false, 'errors' => [], 'total' => $state['done'], 'result' => ['notified' => $state['i'], 'sitemap' => $sitemap]] + $state;
	}

	private function fail(array $state, string $jobId, \Throwable $e): array
	{
		error_log('[ai-agent-wp-landing-builder] seo.indexing ' . $jobId . ': ' . $e->getMessage());
		$this->files()->dropChunks($jobId);
		return ['finished' => true, 'failed' => true, 'result' => null, 'errors' => [\AsiaDevTeam\LandingBuilder\Core\Errors::item('trl_seo_sitemap_write', null, null, null, 'write_failed')]] + $state;
	}
}
