<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Routing\Probe\WordPressProbe;

/**
 * Runs a path through the WordPress rewrite rules exactly as WP::parse_request() does (first matching
 * rule wins; a verbose page rule matches only if the page exists and its status is not hidden) and
 * tells whether WordPress answers on that address now: an existing post, page, attachment, term, author,
 * or a service address (feed, embed, trackback, pages N, date archive, search, sitemap, REST…).
 *
 * "/%postname%/" alone is not a conflict: a one-segment path is a conflict only if a post with that slug
 * exists. Paths WordPress does not parse (three segments of nothing) are free.
 *
 * Result items: conflicts { reason: wp_content|system, detail, message, object } and warnings
 * (drafts with the slug, attachments reachable through a canonical redirect).
 */
final class RewriteSimulator
{
	/** Query variables that make the address a WordPress service URL whatever the object. */
	private const SERVICE_VARS = [
		'rest_route' => ['wp_rest', 'WordPress REST API'],
		'sitemap' => ['wp_sitemap', 'WordPress sitemap'],
		'robots' => ['wp_robots', 'robots.txt'],
		'favicon' => ['wp_favicon', 'favicon'],
		'feed' => ['wp_feed', 'a feed (WordPress answers 200 RSS)'],
		'withcomments' => ['wp_feed', 'comments feed'],
		'embed' => ['wp_embed', 'oEmbed view'],
		'tb' => ['wp_trackback', 'trackback endpoint'],
		'paged' => ['wp_paged', 'page N of an archive'],
		'cpage' => ['wp_comment_page', 'comment page'],
		'year' => ['wp_date_archive', 'date archive'],
		'monthnum' => ['wp_date_archive', 'date archive'],
		'day' => ['wp_date_archive', 'date archive'],
		's' => ['wp_search', 'search results'],
		'random' => ['wp_random', 'random post (WordPress 7.2)'],
		'error' => ['wp_error', 'blocked legacy endpoint'],
		'register' => ['wp_register', 'registration redirect'],
	];

	/** Taxonomy query variables of WordPress core. */
	private const CORE_TAXONOMY_VARS = ['category_name' => 'category', 'tag' => 'post_tag', 'post_format' => 'post_format'];

	public function __construct(private readonly WordPressProbe $probe)
	{
	}

	/**
	 * @param string $path decoded path without leading and trailing slashes ("a/b"); "" is the front page (not checked here)
	 * @return array{conflicts: list<array>, warnings: list<array>}
	 */
	public function check(string $path): array
	{
		$out = ['conflicts' => [], 'warnings' => []];
		if ($path === '') {
			return $out;
		}
		$match = $this->match($path);
		if ($match === null) {
			return $out;
		}
		[$rule, $vars, $page] = $match;
		$this->classify($path, $rule, $vars, $page, $out);
		return $out;
	}

	/**
	 * @return array{0: string, 1: array<string, string>, 2: ?array}|null matched rule, query vars, verified page
	 */
	public function match(string $path): ?array
	{
		$verbose = $this->probe->useVerbosePageRules();
		foreach ($this->probe->rewriteRules() as $regex => $query) {
			$regex = (string) $regex;
			$query = (string) $query;
			$m = [];
			if (@preg_match('#^' . $regex . '#', $path, $m) !== 1) {
				continue;
			}
			$page = null;
			if ($verbose && preg_match('/pagename=\$matches\[([0-9]+)\]/', $query, $vm) === 1) {
				$page = $this->probe->pageByPath((string) ($m[(int) $vm[1]] ?? ''));
				if ($page === null || empty($page['verbose_match'])) {
					continue;
				}
			}
			return [$regex, self::queryVars($query, $m), $page];
		}
		return null;
	}

	/**
	 * "index.php?name=$matches[1]&page=$matches[2]" + matches → ['name' => 'x', 'page' => ''].
	 *
	 * @param array<int|string, string> $m
	 * @return array<string, string>
	 */
	public static function queryVars(string $query, array $m): array
	{
		$query = (string) preg_replace('!^.+\?!', '', $query);
		$query = (string) preg_replace_callback('/\$matches\[([0-9]+)\]/', static fn (array $x): string => rawurlencode((string) ($m[(int) $x[1]] ?? '')), $query);
		$vars = [];
		foreach (explode('&', $query) as $pair) {
			if ($pair === '') {
				continue;
			}
			[$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
			if ($k !== '') {
				$vars[rawurldecode($k)] = rawurldecode($v);
			}
		}
		return $vars;
	}

	/**
	 * @param array<string, string> $vars
	 * @param array{conflicts: list<array>, warnings: list<array>} $out
	 */
	private function classify(string $path, string $rule, array $vars, ?array $page, array &$out): void
	{
		$vars = array_filter($vars, static fn (string $v): bool => $v !== '');
		$paged = isset($vars['page']);
		unset($vars['page']);
		$conflict = static function (string $reason, string $detail, string $message, array $object) use (&$out): void {
			$out['conflicts'][] = ['reason' => $reason, 'detail' => $detail, 'message' => $message, 'object' => $object];
		};
		$warning = static function (string $detail, string $message, array $object) use (&$out): void {
			$out['warnings'][] = ['reason' => 'wp_content', 'detail' => $detail, 'message' => $message, 'object' => $object];
		};
		$label = static fn (array $o): string => ($o['type'] ?? 'object') . ' #' . ($o['id'] ?? '?') . (isset($o['title']) && $o['title'] !== '' && $o['title'] !== null ? ' «' . $o['title'] . '»' : '');

		// ---- objects
		if (isset($vars['pagename'])) {
			if ($page !== null) {
				$this->objectResult($page, $paged, $label, $conflict, $warning);
			}
			unset($vars['pagename']);
		}
		if (isset($vars['name'])) {
			$type = $vars['post_type'] ?? 'post';
			$post = $this->probe->postByName(self::lastSegment($vars['name']), $type);
			if ($post !== null) {
				$this->objectResult($post, $paged, $label, $conflict, $warning);
			}
			unset($vars['name'], $vars['post_type']);
		}
		if (isset($vars['attachment'])) {
			$att = $this->probe->attachmentByName(self::lastSegment($vars['attachment']));
			if ($att !== null) {
				$attPath = isset($att['path']) && is_string($att['path']) ? trim(mb_strtolower(rawurldecode($att['path']), 'UTF-8'), '/') : null;
				if ($attPath === mb_strtolower($path, 'UTF-8')) {
					$this->objectResult($att, $paged, $label, $conflict, $warning);
				} else {
					$warning('wp_attachment_redirect', 'WordPress now redirects this address to the page of ' . $label($att) . ' (not its own address).', $att);
				}
			}
			unset($vars['attachment']);
		}
		foreach (['p', 'page_id', 'attachment_id'] as $idVar) {
			if (isset($vars[$idVar])) {
				$post = $this->probe->postById((int) $vars[$idVar]);
				if ($post !== null) {
					$this->objectResult($post, $paged, $label, $conflict, $warning);
				}
				unset($vars[$idVar]);
			}
		}
		if (isset($vars['author_name'])) {
			$user = $this->probe->userByNicename(self::lastSegment($vars['author_name']));
			if ($user !== null) {
				$conflict('wp_content', 'wp_author', 'Author archive of user #' . $user['id'] . '.', $user);
			} else {
				$conflict('system', 'wp_author_archive', 'WordPress author archive namespace.', ['type' => 'rewrite_rule', 'id' => $rule]);
			}
			unset($vars['author_name']);
		}
		foreach ($vars as $var => $value) {
			$taxonomy = self::CORE_TAXONOMY_VARS[$var] ?? null;
			$owner = $taxonomy !== null ? ['kind' => 'taxonomy', 'name' => $taxonomy] : ($var === 'post_type' ? null : $this->probe->queryVarOwner($var));
			if ($owner === null) {
				continue;
			}
			if ($owner['kind'] === 'taxonomy') {
				$term = $this->probe->termBySlug($owner['name'], self::lastSegment($value));
				if ($term !== null) {
					$conflict('wp_content', 'wp_term', 'Archive of ' . $label($term) . '.', $term);
				} else {
					$conflict('system', 'wp_taxonomy_namespace', 'URL namespace of the taxonomy ' . $owner['name'] . '.', ['type' => 'rewrite_rule', 'id' => $rule]);
				}
			} else {
				$post = $this->probe->postByName(self::lastSegment($value), $owner['name']);
				if ($post !== null) {
					$this->objectResult($post, $paged, $label, $conflict, $warning);
				}
			}
			unset($vars[$var]);
		}
		if (isset($vars['post_type'])) {
			$conflict('system', 'wp_post_type_archive', 'Archive of the post type ' . $vars['post_type'] . '.', ['type' => 'rewrite_rule', 'id' => $rule]);
			unset($vars['post_type']);
		}

		// ---- service addresses
		$seen = [];
		foreach ($vars as $var => $value) {
			if (isset(self::SERVICE_VARS[$var])) {
				[$detail, $what] = self::SERVICE_VARS[$var];
				if (!isset($seen[$detail])) {
					$seen[$detail] = true;
					$conflict('system', $detail, 'WordPress answers on this address: ' . $what . '.', ['type' => 'rewrite_rule', 'id' => $rule]);
				}
				unset($vars[$var]);
			}
		}
		// Variables of plugins this checker does not know: conservative.
		if ($vars !== []) {
			$conflict('system', 'wp_rewrite_rule', 'A WordPress rewrite rule handles this address (' . implode(', ', array_keys($vars)) . ').', ['type' => 'rewrite_rule', 'id' => $rule]);
		}
	}

	/**
	 * @param callable(string, string, string, array): void $conflict
	 * @param callable(string, string, array): void $warning
	 * @param callable(array): string $label
	 */
	private function objectResult(array $object, bool $paged, callable $label, callable $conflict, callable $warning): void
	{
		$status = (string) ($object['status'] ?? 'publish');
		if ($status === 'draft' || $status === 'pending') {
			$warning('wp_draft', 'A ' . $status . ' ' . $label($object) . ' has this address; it becomes a conflict when published.', $object);
			return;
		}
		if ($paged) {
			$conflict('wp_content', 'wp_paged_object', 'Page N of the existing ' . $label($object) . ' (numeric tail after an existing post).', $object);
			return;
		}
		$conflict('wp_content', 'wp_object', 'Existing ' . $label($object) . ' answers on this address.', $object);
	}

	private static function lastSegment(string $value): string
	{
		$value = trim($value, '/');
		$pos = strrpos($value, '/');
		return $pos === false ? $value : substr($value, $pos + 1);
	}
}
