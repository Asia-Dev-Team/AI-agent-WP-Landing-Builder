<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

/**
 * Conflicts that need no database: nginx locations, service paths of WordPress and the server, URL
 * namespaces of WordPress.
 *
 * Checked over the fully decoded path in lower case: the module matches paths case-insensitively,
 * so "/Purge/x/" would also answer for "/purge/x/", which nginx sends to the cache purge location.
 * The precise WordPress rewrite rules (with existence of objects) are checked by RewriteSimulator;
 * this list is the safety net that works without them.
 *
 * A conflict: { reason: nginx|system, detail, message, object: {type, id} }.
 */
final class StaticRules
{
	/** nginx `location ~* \.(…)$` — only physical files, never PHP (case-insensitive). */
	public const STATIC_EXTENSIONS = ['js', 'css', 'png', 'jpg', 'jpeg', 'gif', 'ico', 'woff', 'woff2', 'ttf', 'svg', 'eot', 'otf', 'webp', 'avif', 'json', 'xml', 'mp4', 'ogg', 'webm', 'ttc', 'csv'];

	/** First segments owned by WordPress core and the server. */
	private const SYSTEM_PREFIXES = [
		'wp-admin' => 'WordPress admin',
		'wp-content' => 'WordPress content directory',
		'wp-includes' => 'WordPress core files',
		'wp-json' => 'WordPress REST API',
		'index.php' => 'WordPress front controller (PATH_INFO permalinks)',
		'.well-known' => 'well-known URIs (RFC 8615)',
	];

	/** Exact paths (trailing slash ignored). */
	private const SYSTEM_EXACT = [
		'/robots.txt' => 'robots.txt (physical file and WordPress rule)',
		'/favicon.ico' => 'favicon (WordPress rule)',
		'/llms.txt' => 'llms.txt',
		'/admin' => 'WordPress redirects /admin to the dashboard',
		'/dashboard' => 'WordPress redirects /dashboard to the dashboard',
		'/login' => 'WordPress redirects /login to wp-login.php',
	];

	/** WordPress URL namespaces (first segment): the whole namespace belongs to WordPress. */
	private const WP_NAMESPACES = [
		'category' => 'category archives',
		'tag' => 'tag archives',
		'type' => 'post format archives',
		'author' => 'author archives',
		'search' => 'search results',
		'random' => 'random post (WordPress 7.2)',
		'comments' => 'comment feeds',
	];

	private const FEEDS = ['feed', 'rdf', 'rss', 'rss2', 'atom'];

	/**
	 * @return list<array{reason:string, detail:string, message:string, object:array{type:string, id:string}}>
	 */
	public static function check(NormalizedPath $p): array
	{
		$out = [];
		$seg = $p->lowerSegments();
		$n = count($seg);
		$key = $p->key;
		$first = $seg[0] ?? '';
		$last = $seg[$n - 1] ?? '';
		$add = static function (string $reason, string $detail, string $message, string $id) use (&$out): void {
			$out[] = ['reason' => $reason, 'detail' => $detail, 'message' => $message, 'object' => ['type' => $reason === 'nginx' ? 'nginx_location' : 'system_path', 'id' => $id]];
		};

		// ---- nginx
		foreach ($seg as $s) {
			if ($s === 'purge') {
				$add('nginx', 'purge_location', 'A segment "purge" anywhere in the path is the nginx cache purge location (`location ~ /purge(/.*)`).', '/purge/');
				break;
			}
		}
		foreach ($seg as $s) {
			if (str_starts_with($s, '.ht') || str_starts_with($s, '.git')) {
				$add('nginx', 'hidden_files', 'Segments starting with ".ht" or ".git" are denied by nginx (403).', '/.ht');
				break;
			}
		}
		if (!$p->trailingSlash && $n > 0) {
			$ext = self::extension($last);
			if ($ext !== null && in_array($ext, self::STATIC_EXTENSIONS, true)) {
				$add('nginx', 'static_extension', "Paths ending in .{$ext} are served by nginx as static files only (404 if there is no file); they never reach WordPress.", '.' . $ext);
			}
		}

		// ---- system
		if (isset(self::SYSTEM_PREFIXES[$first])) {
			$add('system', 'system_prefix', 'The path is inside "/' . $first . '/": ' . self::SYSTEM_PREFIXES[$first] . '.', '/' . $first . '/');
		}
		if (isset(self::SYSTEM_EXACT[$key])) {
			$add('system', 'system_path', 'Reserved: ' . self::SYSTEM_EXACT[$key] . '.', $key);
		}
		foreach ($seg as $s) {
			if (str_ends_with($s, '.php')) {
				$add('system', 'php_file', 'Segments ending in ".php" are PHP entry points (nginx `location ~ \.php$`, wp-login.php, xmlrpc.php…).', '*.php');
				break;
			}
		}
		if ($first !== '' && (str_starts_with($first, 'sitemap.xml') || preg_match('/^(wp-sitemap|landings-sitemap)[^\/]*\.(xml|xsl)$/D', $first) === 1)) {
			$add('system', 'sitemap', 'Sitemap file names (WordPress and the builder) are reserved.', '/' . $first);
		}

		// ---- WordPress namespaces
		if (isset(self::WP_NAMESPACES[$first])) {
			$add('system', 'wp_namespace', 'WordPress URL namespace "/' . $first . '/": ' . self::WP_NAMESPACES[$first] . '.', '/' . $first . '/');
		}
		if ($n >= 1 && $n <= 2 && in_array($first, self::FEEDS, true) && ($n === 1 || ($first === 'feed' && in_array($seg[1], self::FEEDS, true)))) {
			$add('system', 'wp_feed', 'Site feed (WordPress).', $key);
		}
		if ($key === '/embed') {
			$add('system', 'wp_embed', 'Site embed endpoint (WordPress).', $key);
		}
		if (($n === 2 && $first === 'page' && ctype_digit($seg[1])) || ($n === 1 && preg_match('/^page\d+$/D', $first) === 1)) {
			$add('system', 'wp_paged', 'Pages of the blog home (/page/N/).', $key);
		}
		if ($n === 1 && preg_match('/^comment-page-\d+$/D', $first) === 1) {
			$add('system', 'wp_comment_page', 'Comment pages of the front page.', $key);
		}
		if (preg_match('#^/\d{4}(/\d{1,2}(/\d{1,2})?)?(/(feed(/(feed|rdf|rss|rss2|atom))?|rdf|rss|rss2|atom|embed|page/?\d+))?$#D', $key) === 1) {
			$add('system', 'wp_date_archive', 'Date archive (/YYYY/MM/DD/).', $key);
		}

		return $out;
	}

	/** Extension of the last segment in lower case, or null. */
	public static function extension(string $segment): ?string
	{
		$dot = strrpos($segment, '.');
		if ($dot === false || $dot === strlen($segment) - 1) {
			return null;
		}
		return strtolower(substr($segment, $dot + 1));
	}
}
