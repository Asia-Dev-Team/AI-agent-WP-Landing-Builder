<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle;

use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Work that must not delay the answer (sitemap and Recrawler after the publish answer):
 * callbacks run on `shutdown` (late priority, after WordPress flushed its output buffers) once
 * fastcgi_finish_request() has sent the response to the client (under PHP-FPM); in CLI (wp eval-file) — at
 * the end of the script. Work deferred inside a transaction is queued only when it commits. A failing
 * callback is logged and does not stop the others.
 */
final class AfterResponse
{
	/** @var list<callable(): void> */
	private array $queue = [];

	private bool $hooked = false;

	/** @param callable(): void $fn */
	public function defer(callable $fn): void
	{
		if (Tx::active()) {
			Tx::afterCommit(fn () => $this->defer($fn));
			return;
		}
		$this->queue[] = $fn;
		if (!$this->hooked && function_exists('add_action')) {
			add_action('shutdown', [$this, 'flush'], 1000);
			$this->hooked = true;
		}
	}

	public function flush(): void
	{
		if ($this->queue === []) {
			return;
		}
		if (function_exists('ignore_user_abort')) {
			ignore_user_abort(true);
		}
		if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
		while ($this->queue !== []) {
			$fn = array_shift($this->queue);
			try {
				$fn();
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] after-response work failed: ' . $e::class . ': ' . $e->getMessage());
			}
		}
	}
}
