<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Http;

/**
 * Response from do_parse_request: WordPress does not run the main query, the theme, redirect_canonical
 * or the slug guessing. Headers other code may have set on init (e.g. a PHP session another plugin
 * starts for visitors with PHPSESSID: Pragma, Expires, Cache-Control: no-store, Set-Cookie) are removed first, so
 * the module's own caching headers decide.
 */
final class PhpEmitter implements Emitter
{
	private const FOREIGN = ['Pragma', 'Expires', 'Cache-Control', 'Set-Cookie', 'Last-Modified', 'X-Pingback', 'Link'];

	public function emit(int $status, array $headers, string $body, bool $headOnly): never
	{
		if (!headers_sent()) {
			foreach (self::FOREIGN as $h) {
				header_remove($h);
			}
			http_response_code($status);
			foreach ($headers as $name => $value) {
				header($name . ': ' . $value, true);
			}
		}
		if (!$headOnly) {
			echo $body;
		}
		exit;
	}
}
