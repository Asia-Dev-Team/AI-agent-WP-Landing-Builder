<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * Access of the media module to WordPress: the media library (attachments, their files and fields),
 * the uploads folder, outgoing checks and the filters touched during an upload. One place for every
 * WordPress call of the module — WpLibrary in production, an in-memory fake in unit tests.
 */
interface LibraryInterface
{
	/**
	 * Attachment or null (no such post or not an attachment):
	 * { id, mime, title, caption, description, alt, file (relative to uploads, _wp_attached_file),
	 *   path (absolute path of the attached file; may be missing on disk), url, meta (attachment
	 *   metadata), original_path (absolute path of the pre-"scaled" original or null), date_gmt,
	 *   modified_gmt, parent }
	 */
	public function get(int $id): ?array;

	/** Load posts and meta of several attachments in a few queries (before get() in a loop). @param list<int> $ids */
	public function prime(array $ids): void;

	/** Uploads folder: { basedir, baseurl, path (current month folder), url, subdir }. */
	public function uploads(): array;

	/** WordPress sanitize_file_name() (the caller decides about the transliteration filter, see withoutFilters()). */
	public function sanitizeFileName(string $name): string;

	/** wp_unique_filename() in a folder. */
	public function uniqueFileName(string $dir, string $name): string;

	/**
	 * Run $fn with the callbacks of $hook whose object class starts with one of $classPrefixes removed,
	 * restored afterwards (also on exceptions). Only for the duration of the call — never globally.
	 *
	 * @param list<string> $classPrefixes
	 * @return array{0: mixed, 1: list<string>} result of $fn and the callbacks that were suspended
	 */
	public function withoutFilters(string $hook, array $classPrefixes, callable $fn): array;

	/**
	 * Create the attachment post for a file already in the uploads folder.
	 *
	 * @param array{mime: string, title: string, caption?: string, description?: string} $data
	 * @throws \RuntimeException on failure
	 */
	public function insert(string $absPath, array $data): int;

	/**
	 * Attachment metadata: wp_generate_attachment_metadata() (with the WordPress sizes) when $wpSizes,
	 * then $extra merged in, saved with wp_update_attachment_metadata().
	 */
	public function generateMeta(int $id, string $absPath, array $extra = [], bool $wpSizes = true): array;

	/**
	 * Change title, caption, description (post fields) and alt (meta) — WordPress functions.
	 *
	 * @param array{title?: string, caption?: string, description?: string, alt?: string} $fields
	 * @throws \RuntimeException on failure
	 */
	public function updateFields(int $id, array $fields): void;

	/** Point the attachment to another file (update_attached_file) with its MIME type. */
	public function setFile(int $id, string $absPath, string $mime): void;

	/** Delete the attachment and its files (wp_delete_attachment, force). */
	public function delete(int $id): bool;

	/** Delete the files of an attachment state (original, sizes, backups) — wp_delete_attachment_files(). */
	public function deleteFiles(int $id, array $meta, string $absFile): void;

	/**
	 * HEAD request to a URL of the site (wp_safe_remote_head, no redirects).
	 *
	 * @return array{status: int, content_type: string, length: ?int, error: ?string, elapsed_ms: int}
	 */
	public function head(string $url, int $timeout): array;

	/** Effective upload limit of the server, bytes (wp_max_upload_size()). */
	public function maxUploadSize(): int;

	/** wp_image_editor_supports() for an output MIME type. */
	public function editorSupports(string $mime): bool;

	/** The request is served for the agent or the system (REST, WP-CLI, cron) — not for a site visitor. */
	public function isAgentContext(): bool;

	/** Run a WordPress action (do_action). */
	public function action(string $hook, mixed ...$args): void;
}
