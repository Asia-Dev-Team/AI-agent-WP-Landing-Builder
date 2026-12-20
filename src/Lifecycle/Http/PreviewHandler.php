<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Http;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;
use AsiaDevTeam\LandingBuilder\Core\Http\StatusPages;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Protected preview: filter do_parse_request at priority 0 —
 * before the Routing handler. `<home>/?trl_preview=<token>` (on any path): token checked by its SHA-256,
 * expiry and revocation → the same pipeline as the public page in RenderContext::PREVIEW mode (noindex,
 * analytics in test mode — the integrations module reads the mode) of the working copy or of the linked
 * version. Headers: Cache-Control: private, no-store; X-Accel-Expires: 0; X-Robots-Tag: noindex, nofollow;
 * Referrer-Policy: no-referrer (the token never leaves in a Referer); <meta name="referrer"> is the first
 * tag of <head> (PreviewHead). An unknown token — 404, an expired or revoked link, a deleted landing or
 * version — 410, any failure — 503: always the module's own page with the same protective headers, never
 * WordPress (it would show something else under the link).
 */
final class PreviewHandler
{
	private const TEXTS = [
		'404' => ['title' => 'Preview link not found', 'text' => 'Check the link or ask for a new one.'],
		'410' => ['title' => 'Preview link is no longer valid', 'text' => 'The link has expired, was revoked or the page was deleted. Ask for a new link.'],
		'503' => ['title' => 'Preview is temporarily unavailable', 'text' => 'Try opening the link later.'],
	];

	/** @var \Closure(): int */
	private \Closure $clock;

	public function __construct(
		private readonly Container $c,
		private readonly PreviewTokenStore $tokens,
		private readonly VersionStore $versions,
		private readonly PageRenderer $renderer,
		private readonly Emitter $emitter,
		?\Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/** @param mixed $continue value of do_parse_request (false — someone already answered) */
	public function handle(mixed $continue = true): mixed
	{
		if ($continue === false) {
			return $continue;
		}
		$token = $_GET[PreviewTokenStore::PARAM] ?? null;
		if (!is_string($token) || $token === '') {
			return $continue;
		}
		$token = function_exists('wp_unslash') ? (string) wp_unslash($token) : $token;
		$uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
		$restPrefix = '/' . trim((string) (function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json'), '/') . '/';
		if (stripos($uri, $restPrefix) === 0 || isset($_GET['rest_route'])) {
			return $continue;
		}
		$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
		$head = $method === 'HEAD';
		if ($method !== 'GET' && !$head) {
			$this->emitter->emit(405, ['Allow' => 'GET, HEAD'] + self::protective(), '', true);
		}
		try {
			$html = $this->page($token);
		} catch (\Throwable $e) {
			if ($e instanceof TrlException && $e->errorCode === 'trl_not_found') {
				$this->status(410, $head);
			}
			error_log('[ai-agent-wp-landing-builder] preview failed: ' . $e::class . ': ' . $e->getMessage());
			$this->status(503, $head);
		}
		if (is_int($html)) {
			$this->status($html, $head);
		}
		[$body, $headers] = $html;
		$this->emitter->emit(200, $headers, $body, $head);
	}

	/** @return int|array{0: string, 1: array<string, string>} a status for the link, or the page and its headers */
	private function page(string $token): int|array
	{
		$t0 = microtime(true);
		$now = ($this->clock)();
		$rec = $this->tokens->findByToken($token, $now);
		if ($rec === null) {
			return 404;
		}
		if ($rec['status'] !== 'active') {
			return 410;
		}
		$landing = $this->c->get(LandingStoreInterface::class)->get($rec['landing_id']);
		$at = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('UTC'));
		$result = $rec['version_id'] !== null
			? $this->renderer->renderVersion($landing, $this->versions->ofLanding($rec['landing_id'], $rec['version_id']), RenderContext::PREVIEW, null, $at)
			: $this->renderer->renderWorking($landing, RenderContext::PREVIEW, null, $at);
		$headers = ['Content-Type' => 'text/html; charset=UTF-8'] + Headers::fromRender($result->headers);
		return [$result->html, array_merge($headers, self::protective(), [
			'X-TRL-Preview' => $rec['version_id'] ?? 'working',
			'Server-Timing' => sprintf('trl-preview;dur=%.1f', (microtime(true) - $t0) * 1000),
		])];
	}

	private function status(int $code, bool $head): never
	{
		$body = StatusPages::render($code, null, (string) home_url('/'), self::TEXTS);
		$this->emitter->emit($code, ['Content-Type' => 'text/html; charset=UTF-8'] + self::protective(), $body, $head);
	}

	/** @return array<string, string> */
	private static function protective(): array
	{
		return ['Cache-Control' => 'private, no-store, max-age=0', 'X-Accel-Expires' => '0', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer'];
	}
}
