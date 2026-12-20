<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Media module (G). WordPress media library + per-usage data.
 * Container id: MediaServiceInterface::class. (Signatures follow Media\MediaService.)
 */
interface MediaServiceInterface
{
	/** Attachment data: id, url, mime, width, height, alt, title, caption, description, sizes, focal point. Null if missing. */
	public function attachment(int $id): ?array;

	/**
	 * <img> or <picture> for a media reference of a node: srcset/sizes, per-device sources,
	 * formats (AVIF/WebP), per-usage alt, loading/fetchpriority, width/height (no layout shift).
	 *
	 * @param array $ref media reference from the document (attachment id, derivative, per-device variants, alt override…)
	 */
	public function imageHtml(array $ref, array $options, RenderContext $ctx): string;

	/**
	 * Absolute URL of one variant of an image — for og:image, twitter:image, JSON-LD, icons, the manifest.
	 *
	 * @param array|int $ref media reference or attachment ID
	 * @param array{width?: int, height?: int, aspect?: string, format?: string, quality?: int} $variant
	 *        width/height — output size (both — exact box, cropped around the focal point); aspect "W:H";
	 *        format jpeg|png|webp|avif|original
	 * @return array{attachment: int, url: string, width: ?int, height: ?int, mime: string, alt: string, derivative: bool, pending: bool}|null
	 */
	public function imageUrl(array|int $ref, array $variant = []): ?array;

	/** An attachment uploaded through the module with this content (SHA-256 of the file, lower-case hex), or null. Import reuses it. */
	public function findBySha256(string $sha256): ?int;

	/**
	 * Store a file as an attachment through the module's upload rules (type sniffing, SVG sanitizing, file name),
	 * reusing an attachment with the same content (SHA-256). $fields: project_id, alt, title, caption, description,
	 * focal. Returns the attachment id. Writes WordPress objects: call it outside a transaction (or in Tx::afterCommit).
	 *
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException
	 */
	public function importFile(string $bytes, string $filename, array $fields): int;

	/** Bind an attachment to a project (nothing if it is bound already). */
	public function bindProject(int $id, string $projectId): void;
}
