<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Probe;

/**
 * Read-only questions the route checker asks WordPress and the server. The real implementation
 * (WpProbe) uses direct indexed queries (~190 000 posts: no WP_Query) and the filesystem; tests use a fake.
 *
 * Objects are returned as { type, id, status?, title?, url? } — "type" is the post type, "term:<taxonomy>",
 * "user", "file" or "directory".
 */
interface WordPressProbe
{
	/** Rewrite rules in WordPress order: regex => query ("index.php?name=$matches[1]…"). */
	public function rewriteRules(): array;

	/** $wp_rewrite->use_verbose_page_rules (true for /%postname%/). */
	public function useVerbosePageRules(): bool;

	/** get_page_by_path(): a page or an attachment by its hierarchical path ("a/b"), any status. */
	public function pageByPath(string $path): ?array;

	/** A post of the type by slug (statuses publish, future, private, draft, pending). */
	public function postByName(string $slug, string $postType): ?array;

	/** An attachment by slug, with "path" — the path of its permalink. */
	public function attachmentByName(string $slug): ?array;

	public function postById(int $id): ?array;

	public function termBySlug(string $taxonomy, string $slug): ?array;

	public function userByNicename(string $nicename): ?array;

	/**
	 * Who owns a query variable: {kind: taxonomy|post_type, name}, or null.
	 * E.g. "product_tag" → taxonomy product_tag, "product" → post type product.
	 */
	public function queryVarOwner(string $var): ?array;

	/** Published posts whose old slug (_wp_old_slug) is $slug: WordPress redirects /$slug/ to them. */
	public function oldSlugOwners(string $slug): array;

	/** Drafts and pending posts/pages with this slug (they become conflicts when published). */
	public function draftsWithSlug(string $slug): array;

	/** A file or directory of the document root at the decoded path (or an ancestor directory), or null. */
	public function fileAt(string $decodedPath): ?array;

	/** The IndexNow key of Recrawler (its key file /<key>.txt is answered on parse_request), or null. */
	public function indexNowKey(): ?string;

	/** Permalink path of a post (for WordPress posts published later on a landing path). */
	public function permalinkPath(int $postId): ?string;
}
