<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Db\Migrator;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Media\Engine\EditorEngine;
use AsiaDevTeam\LandingBuilder\Media\Engine\ImagickEngine;
use AsiaDevTeam\LandingBuilder\Media\Jobs\CleanupJob;
use AsiaDevTeam\LandingBuilder\Media\Jobs\DerivativesJob;
use AsiaDevTeam\LandingBuilder\Media\Jobs\UsageScanJob;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Media module (G): the WordPress media library for landings (images, safe SVG and media).
 * Services: MediaServiceInterface (MediaService), MediaManager (API operations), Derivatives,
 * Uploader, UsageFinder, Checker; table trl_media_meta (own migration), trl_media_projects (core).
 */
final class MediaModule implements ModuleInterface
{
	public const ID = 'media';

	/** Container id of the closure (bool $create): ?array — the active "media.derivatives" job, created when work is pending. */
	public const JOB_ENSURER = 'media.job_ensurer';

	public const QUALITY_KEYS = ['jpeg', 'webp', 'avif'];

	public function id(): string
	{
		return self::ID;
	}

	public function register(Container $c): void
	{
		$this->defaults($c->get(Defaults::class));
		$this->errors();
		$this->schemas($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_media_alt_missing' => 'An image has no alternative text: set alt in the media reference (or decorative: true).',
			'trl_media_bad_ref' => 'A media reference is not valid.',
			'trl_media_bad_source' => 'The source of a media reference is not an attachment of the media library.',
			'trl_media_derivatives_pending' => 'Image variants are being made: the original file is used until they are ready.',
			'trl_media_missing' => 'The attachment of a media reference does not exist.',
			'trl_media_not_local' => 'The file of an attachment is not on this server: derivatives cannot be made, the original is used.',
			'trl_media_priority_multiple' => 'More than one image is marked priority (LCP): only the first one gets it.',
			'trl_media_priority_none' => 'No image is marked priority: if the first screen has a main image, set priority: true in its media reference.',
			'trl_media_unavailable' => 'The file of an attachment is missing or unreadable.',
			'trl_media_url_unavailable' => 'The URL of an attachment does not answer 200.',
			'trl_media_used_by_old_version' => 'The attachment is used by an old version of a landing.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'media');
		}

		if ($c->has(Schema::class)) {
			MetaStore::define($c->get(Schema::class));
			if ($c->has(Migrator::class)) {
				$c->get(Migrator::class)->register(self::ID, 1, static function (Schema $s): void {
					$s->install([MetaStore::TABLE]);
				}, 'Media module: table trl_media_meta');
			}
		}

		$settings = static fn (): array => self::settings($c->get(Defaults::class));
		$c->set(LibraryInterface::class, static fn (): LibraryInterface => new WpLibrary());
		$c->set(MetaStore::class, static fn (Container $c): MetaStore => new MetaStore($c->get(Schema::class)));
		$c->instance(self::JOB_ENSURER, static function (bool $create = true) use ($c): ?array {
			global $wpdb;
			$id = $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Jobs::table() . " WHERE type = %s AND status IN ('queued', 'running') ORDER BY created_at LIMIT 1", DerivativesJob::TYPE));
			$jobs = $c->get(Jobs::class);
			if (is_string($id) && $id !== '') {
				return $jobs->get($id);
			}
			if (!$create || $c->get(MetaStore::class)->pendingTotal() === 0) {
				return null;
			}
			return $jobs->create(DerivativesJob::TYPE, []);
		});
		$c->set(Derivatives::class, static function (Container $c) use ($settings): Derivatives {
			$library = $c->get(LibraryInterface::class);
			$engines = [];
			if (ImagickEngine::available()) {
				$engines[] = new ImagickEngine();
			}
			$engines[] = new EditorEngine($library);
			$ensurer = $c->get(self::JOB_ENSURER);
			return new Derivatives($library, $c->get(MetaStore::class), $engines, $settings, static function () use ($ensurer): void {
				$ensurer(true);
			});
		});
		$c->set(ImageRenderer::class, static fn (Container $c): ImageRenderer => new ImageRenderer($c->get(Derivatives::class), $settings));
		$c->set(MediaService::class, static fn (Container $c): MediaService => new MediaService($c->get(LibraryInterface::class), $c->get(MetaStore::class), $c->get(Derivatives::class), $c->get(ImageRenderer::class), $settings, static fn (): Uploader => $c->get(Uploader::class)));
		$c->set(MediaServiceInterface::class, static fn (Container $c): MediaServiceInterface => $c->get(MediaService::class));
		$deps = static fn (): ?DependencyServiceInterface => $c->has(DependencyServiceInterface::class) ? $c->get(DependencyServiceInterface::class) : null;
		$projectExists = static function (string $id) use ($c): bool {
			if ($c->has(ProjectStoreInterface::class)) {
				return $c->get(ProjectStoreInterface::class)->exists($id);
			}
			return $c->get(MetaStore::class)->projectExists($id);
		};
		$c->set(UsageFinder::class, static fn (Container $c): UsageFinder => new UsageFinder($c->get(MetaStore::class), $deps, $settings));
		$c->set(Checker::class, static fn (Container $c): Checker => new Checker($c->get(LibraryInterface::class), $c->get(Derivatives::class), $settings));
		$c->set(Uploader::class, static fn (Container $c): Uploader => new Uploader($c->get(LibraryInterface::class), $c->get(MetaStore::class), $c->get(Derivatives::class), $settings, $projectExists));
		$c->set(MediaManager::class, static fn (Container $c): MediaManager => new MediaManager(
			$c->get(LibraryInterface::class),
			$c->get(MetaStore::class),
			$c->get(MediaService::class),
			$c->get(Derivatives::class),
			$c->get(ImageRenderer::class),
			$c->get(Uploader::class),
			$c->get(UsageFinder::class),
			$c->get(Checker::class),
			$c->get(SchemaRegistry::class),
			$deps,
			static fn (string $type, array $params): array => $c->get(Jobs::class)->create($type, $params),
			static fn (): ?array => ($c->get(self::JOB_ENSURER))(false),
			$projectExists,
			$settings,
		));
		$c->set(MediaValidator::class, static fn (Container $c): MediaValidator => new MediaValidator(
			$c->get(MediaService::class),
			$c->get(MetaStore::class),
			$c->get(Checker::class),
			$settings,
			static fn (): ?LandingStoreInterface => $c->has(LandingStoreInterface::class) ? $c->get(LandingStoreInterface::class) : null,
		));

		$jobs = $c->get(Jobs::class);
		$jobs->register(new LazyJob(DerivativesJob::TYPE, static fn (): DerivativesJob => new DerivativesJob($c->get(Derivatives::class), $c->get(MetaStore::class), $c->get(LibraryInterface::class))));
		$jobs->register(new LazyJob(UsageScanJob::TYPE, static fn (): UsageScanJob => new UsageScanJob($c->get(UsageFinder::class), $c->get(MetaStore::class), $c->get(LibraryInterface::class))));
		$jobs->register(new LazyJob(CleanupJob::TYPE, static fn (): CleanupJob => new CleanupJob($c->get(Derivatives::class), $c->get(MetaStore::class), $c->get(LibraryInterface::class))));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new MediaController($c));
		$registry->add(Registry::HEAD, new LcpHead());
		$registry->add(Registry::VALIDATORS, new LazyValidator(static fn (): MediaValidator => $c->get(MediaValidator::class)));
	}

	public function boot(Container $c): void
	{
		add_filter(Hooks::VALIDATE_DOCUMENT, static fn (mixed $errors, mixed $document = null, mixed $landingId = null, mixed $projectId = null): array => $c->get(MediaValidator::class)->onSave($errors, $document, $landingId, $projectId), 10, 4);

		// An attachment deleted by any means: its derivatives and the module's rows go too (the module's own files only).
		add_action('delete_attachment', static function (mixed $postId) use ($c): void {
			$id = (int) $postId;
			if ($id < 1 || !$c->has(Schema::class)) {
				return;
			}
			try {
				$c->get(Derivatives::class)->deleteAll($id);
				$c->get(MetaStore::class)->delete($id);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] media: clean-up after attachment deletion ' . $id . ': ' . $e->getMessage());
			}
		}, 10, 1);
	}

	/** Effective settings of the module (values of /defaults). */
	public static function settings(Defaults $d): array
	{
		return [
			'formats' => (array) $d->get('media.formats'),
			'widths' => (array) $d->get('media.srcset_widths'),
			'max_width' => (int) $d->get('media.max_width'),
			'quality' => (array) $d->get('media.quality'),
			'sizes_default' => (string) $d->get('media.sizes_default'),
			'lazy_sizes_auto' => (bool) $d->get('media.lazy_sizes_auto'),
			'loading_default' => (string) $d->get('media.loading_default'),
			'decoding_default' => (string) $d->get('media.decoding_default'),
			'max_preloads' => (int) $d->get('media.max_preloads'),
			'render_generate_seconds' => (float) $d->get('media.render_generate_seconds'),
			'public_generate_seconds' => (float) $d->get('media.public_generate_seconds'),
			'upload_types' => (array) $d->get('media.upload_types'),
			'max_upload_bytes' => (int) $d->get('media.max_upload_bytes'),
			'max_pixels' => (int) $d->get('media.max_pixels'),
			'svg_max_bytes' => (int) $d->get('media.svg_max_bytes'),
			'preserve_filename' => (bool) $d->get('media.preserve_filename'),
			'check_timeout' => (int) $d->get('media.check_timeout'),
			'validate_http' => (bool) $d->get('media.validate_http'),
			'validate_http_max' => (int) $d->get('media.validate_http_max'),
			'usage_sync_posts_max' => (int) $d->get('media.usage_sync_posts_max'),
			'usage_scan_ttl' => (int) $d->get('media.usage_scan_ttl'),
			'project_isolation' => (bool) $d->get('media.project_isolation'),
		];
	}

	private function defaults(Defaults $d): void
	{
		$m = self::ID;
		$d->define('media.formats', ['avif', 'webp'], ['type' => 'array', 'uniqueItems' => true, 'maxItems' => 2, 'items' => ['enum' => ['avif', 'webp']]], 'Modern formats offered in <picture> for format "auto", in order of preference (only those the server can write — GET /media/formats). The original format is always the fallback.', $m);
		$d->define('media.srcset_widths', [480, 768, 1080, 1440, 1920], ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 16, 'maximum' => 4096]], 'Widths of srcset candidates, px (never wider than the cropped original). Each width × format is one derivative file.', $m);
		$d->define('media.max_width', 1920, ['type' => 'integer', 'minimum' => 64, 'maximum' => 4096], 'Largest candidate width, px (per use: max_width of the media reference).', $m);
		$d->define('media.quality', ['jpeg' => 82, 'webp' => 80, 'avif' => 60], [
			'type' => 'object',
			'required' => self::QUALITY_KEYS,
			'properties' => array_fill_keys(self::QUALITY_KEYS, ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]),
			'additionalProperties' => false,
		], 'Quality of lossy derivatives per format (AVIF reaches the visual quality of JPEG at lower numbers). Per use: quality of the media reference.', $m);
		$d->define('media.sizes_default', '100vw', ['type' => 'string', 'pattern' => MediaRef::SIZES_PATTERN], 'sizes attribute when the media reference has none.', $m);
		$d->define('media.lazy_sizes_auto', true, ['type' => 'boolean'], 'For lazy images without sizes, prepend "auto, " (the browser uses the laid-out width).', $m);
		$d->define('media.loading_default', 'lazy', ['enum' => ['lazy', 'eager']], 'loading of images that are not priority (lazy loading of secondary resources).', $m);
		$d->define('media.decoding_default', 'async', ['enum' => ['async', 'sync', 'auto']], 'decoding of images that are not priority.', $m);
		$d->define('media.max_preloads', 1, ['type' => 'integer', 'minimum' => 0, 'maximum' => 4], 'Priority images per page that get a <link rel=preload> in <head>.', $m);
		$d->define('media.render_generate_seconds', 20, ['type' => 'number', 'minimum' => 0, 'maximum' => 60], 'Time budget per agent request (REST, WP-CLI, cron) for making missing derivatives while rendering; the rest is queued (long operation media.derivatives). 0 — only queue.', $m);
		$d->define('media.public_generate_seconds', 0, ['type' => 'number', 'minimum' => 0, 'maximum' => 10], 'The same budget for requests of site visitors (by default 0: visitors never wait for image processing).', $m);
		$d->define('media.upload_types', array_keys(FileSniffer::KINDS), ['type' => 'array', 'uniqueItems' => true, 'items' => ['enum' => array_keys(FileSniffer::KINDS)]], 'File types accepted by POST /media/upload (detected from the content).', $m);
		$d->define('media.max_upload_bytes', 20 * 1024 * 1024, ['type' => 'integer', 'minimum' => 1024, 'maximum' => 20 * 1024 * 1024], 'Largest upload, bytes (the smaller of this and the server limit applies).', $m);
		$d->define('media.max_pixels', 60_000_000, ['type' => 'integer'], 'Largest raster image accepted, pixels (protection against decompression bombs).', $m, true);
		$d->define('media.svg_max_bytes', 2 * 1024 * 1024, ['type' => 'integer'], 'Largest SVG accepted, bytes.', $m, true);
		$d->define('media.preserve_filename', true, ['type' => 'boolean'], 'Keep the agent\'s file name (Cyrillic included): cyr2lat\'s transliteration of sanitize_file_name is suspended for the module\'s uploads only.', $m);
		$d->define('media.check_timeout', 5, ['type' => 'integer', 'minimum' => 1, 'maximum' => 15], 'Timeout of the HTTP check of a media URL, seconds.', $m);
		$d->define('media.validate_http', true, ['type' => 'boolean'], 'Validation of a landing checks media URLs over HTTP.', $m);
		$d->define('media.validate_http_max', 20, ['type' => 'integer', 'minimum' => 0, 'maximum' => 100], 'At most this many HTTP checks per validation.', $m);
		$d->define('media.usage_sync_posts_max', 5000, ['type' => 'integer', 'minimum' => 0, 'maximum' => 50000], 'Post contents are searched synchronously when at most this many posts were modified after the upload; otherwise a full scan (POST /media/usage-scan) is needed.', $m);
		$d->define('media.usage_scan_ttl', 86400, ['type' => 'integer', 'minimum' => 300, 'maximum' => 2592000], 'How long the result of a full scan of post contents counts for deletion and replacement checks, seconds.', $m);
		$d->define('media.project_isolation', true, ['type' => 'boolean'], 'An attachment bound to projects can be used only by landings of those projects (attachments bound to no project are shared).', $m);
	}

	private function errors(): void
	{
		$m = self::ID;
		Errors::register('trl_media_not_found', 404, 'Attachment not found in the media library.', false, $m);
		Errors::register('trl_media_not_owned', 403, 'Only attachments uploaded through the builder can be changed, replaced or deleted through it.', false, $m);
		Errors::register('trl_media_no_file', 400, 'No file in the request.', false, $m);
		Errors::register('trl_media_unsupported_type', 415, 'File type not accepted.', false, $m);
		Errors::register('trl_media_invalid_file', 422, 'The file content is damaged or does not match its type.', false, $m);
		Errors::register('trl_media_svg_rejected', 422, 'The SVG cannot be made safe.', false, $m);
		Errors::register('trl_media_too_large', 413, 'The file is too large.', false, $m);
		Errors::register('trl_media_bad_filename', 422, 'The file name cannot be used.', false, $m);
		Errors::register('trl_media_upload_failed', 500, 'The file could not be stored.', true, $m);
		Errors::register('trl_media_scan_required', 409, 'Use of the file in post contents is not checked yet: run POST /media/usage-scan and repeat.', true, $m);
		Errors::register('trl_media_format_unsupported', 422, 'The server cannot write this image format.', false, $m);
		Errors::register('trl_media_file_missing', 409, 'The file is not on this server\'s disk.', false, $m);
		Errors::register('trl_media_not_image', 422, 'The attachment is not a raster image.', false, $m);
		Errors::register('trl_media_foreign_project', 422, 'The attachment is bound to another project.', false, $m);
	}

	private function schemas(SchemaRegistry $s): void
	{
		MediaRef::register($s);
		$focal = ['type' => ['object', 'null'], 'required' => ['x', 'y'], 'properties' => ['x' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1], 'y' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1]], 'additionalProperties' => false, 'description' => 'Focal point (fractions 0..1); null — none (the centre).'];
		$external = ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191, 'pattern' => '^[^\s/]+$', 'description' => 'External ID of the agent (unique among attachments); null — none.'];
		$s->add('media-patch', [
			'title' => 'Media changes',
			'description' => 'PATCH /media/{id}: alt, title, caption, description change WordPress fields (only attachments uploaded through the builder and not used elsewhere on the site); focal and external_id — module data of any attachment.',
			'type' => 'object',
			'properties' => [
				'alt' => ['type' => 'string', 'maxLength' => 1000],
				'title' => ['type' => 'string', 'maxLength' => 300],
				'caption' => ['type' => 'string', 'maxLength' => 2000],
				'description' => ['type' => 'string', 'maxLength' => 10000],
				'focal' => $focal,
				'external_id' => $external,
			],
			'additionalProperties' => false,
		]);
		$s->add('media-upload-fields', [
			'title' => 'Upload fields',
			'x-trl-content-types' => ['multipart/form-data', 'application/octet-stream', 'application/json'],
			'description' => 'Fields of POST /media/upload (multipart fields, query parameters of a raw upload, or keys of the JSON form next to content_base64) and of POST /media/{id}/replace (filename, delete_old, note).',
			'type' => 'object',
			'properties' => [
				'filename' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'File name to store (extension optional; must match the content). Default — the uploaded name.'],
				'project_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'description' => 'Bind the attachment to this project.'],
				'alt' => ['type' => 'string', 'maxLength' => 1000],
				'title' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Attachment title; default — the file name without extension.'],
				'caption' => ['type' => 'string', 'maxLength' => 2000],
				'description' => ['type' => 'string', 'maxLength' => 10000],
				'focal' => $focal,
				'external_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'pattern' => '^[^\s/]+$'],
				'dedupe' => ['type' => 'boolean', 'description' => 'If an attachment uploaded through the builder has the same content (SHA-256), return it instead of a copy.'],
				'delete_old' => ['type' => 'boolean', 'description' => 'Replacement: delete the previous files (else they stay on disk — pages cached with old URLs keep working).'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Comment for the journal.'],
				'content_base64' => ['type' => 'string', 'description' => 'JSON form only: the file in base64.'],
			],
			'additionalProperties' => false,
		]);
		$variant = [
			'type' => 'object',
			'properties' => [
				'width' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4096],
				'height' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4096],
				'aspect' => ['type' => 'string', 'pattern' => MediaRef::ASPECT_PATTERN],
				'crop' => ['$ref' => 'urn:trl:schema:media-ref#/anyOf/0/properties/crop'],
				'focal' => ['$ref' => 'urn:trl:schema:media-ref#/anyOf/0/properties/focal'],
				'format' => ['enum' => ['auto', 'avif', 'webp', 'jpeg', 'png']],
				'quality' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
			],
			'additionalProperties' => false,
		];
		$s->add('media-derivatives-request', [
			'title' => 'Derivatives request',
			'type' => 'object',
			'properties' => [
				'variants' => ['type' => 'array', 'maxItems' => 50, 'items' => $variant, 'description' => 'Explicit derivatives: size (width and height together — exact box cropped around the focal point), crop, focal, format (auto — media.formats + the original format), quality.'],
				'for_ref' => ['type' => 'object', 'description' => 'A media reference (without "attachment"): make every derivative its <picture> uses (all widths and formats, art-direction sources of the same attachment).'],
				'budget_seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Time for synchronous generation (default 30); the rest is queued.'],
			],
			'additionalProperties' => false,
		]);
		$s->add('media-usage-scan', [
			'title' => 'Usage scan request',
			'type' => 'object',
			'required' => ['attachments'],
			'properties' => ['attachments' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => ['type' => 'integer', 'minimum' => 1]]],
			'additionalProperties' => false,
		]);
		$s->add('media', [
			'title' => 'Media library attachment',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'title' => ['type' => 'string', 'description' => '"<attachment title> · <id>" (for the agent journal).'],
				'revision' => ['type' => 'integer', 'description' => 'Revision of the module data (ETag / If-Match); 0 — the module keeps no data yet.'],
				'kind' => ['enum' => ['image', 'svg', 'icon', 'video', 'document', 'other']],
				'mime' => ['type' => 'string'],
				'url' => ['type' => 'string', 'description' => 'Public URL of the file.'],
				'file' => ['type' => 'string', 'description' => 'Path relative to the uploads folder.'],
				'filename' => ['type' => 'string'],
				'original_name' => ['type' => 'string', 'description' => 'Name of the uploaded file (uploads through the builder).'],
				'width' => ['type' => ['integer', 'null']],
				'height' => ['type' => ['integer', 'null']],
				'bytes' => ['type' => ['integer', 'null']],
				'fields' => ['type' => 'object', 'description' => 'WordPress fields: alt, title, caption, description.'],
				'focal' => $focal,
				'owned' => ['type' => 'boolean', 'description' => 'Uploaded through the builder: may be changed, replaced and deleted through it.'],
				'external_id' => ['type' => ['string', 'null']],
				'projects' => ['type' => 'array', 'items' => ['type' => 'string']],
				'sha256' => ['type' => ['string', 'null']],
				'sizes' => ['type' => 'array', 'description' => 'WordPress sizes of the image.'],
				'original_image' => ['type' => ['object', 'null'], 'description' => 'The original when WordPress made a "-scaled" copy.'],
				'derivatives_summary' => ['type' => 'object'],
				'derivatives' => ['type' => 'array', 'description' => 'GET /media/{id}: derivatives with URL, size, format, status (ready|pending|failed), exists, stale.'],
				'usage' => ['type' => 'object', 'description' => 'Landings (working copies) and versions using the attachment.'],
				'date' => ['type' => ['string', 'null']],
				'modified' => ['type' => ['string', 'null']],
			],
		]);
	}
}
