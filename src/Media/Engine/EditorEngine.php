<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Engine;

use AsiaDevTeam\LandingBuilder\Media\LibraryInterface;

/**
 * Derivatives through WP_Image_Editor (GD where Imagick is missing): one editor per output.
 * GD re-encodes without metadata, so camera data does not reach the derivatives either.
 */
final class EditorEngine implements EngineInterface
{
	public function __construct(private readonly LibraryInterface $library)
	{
	}

	public function name(): string
	{
		return 'wp_image_editor';
	}

	public function supports(string $mime): bool
	{
		return in_array($mime, ['image/avif', 'image/webp', 'image/jpeg', 'image/png'], true) && function_exists('wp_get_image_editor') && $this->library->editorSupports($mime);
	}

	public function render(string $src, array $outputs, float $deadline): array
	{
		$results = [];
		foreach ($outputs as $o) {
			if (microtime(true) >= $deadline) {
				$results[$o['key']] = ['ok' => false, 'skipped' => true];
				continue;
			}
			$ed = wp_get_image_editor($src, ['mime_type' => $o['mime']]);
			if ($ed instanceof \WP_Error) {
				$results[$o['key']] = ['ok' => false, 'error' => $ed->get_error_message()];
				continue;
			}
			$ed->set_quality($o['q']);
			[$x, $y, $w, $h] = $o['crop'];
			$r = $ed->crop($x, $y, $w, $h, $o['w'], $o['h']);
			if ($r instanceof \WP_Error) {
				$results[$o['key']] = ['ok' => false, 'error' => $r->get_error_message()];
				continue;
			}
			$saved = $ed->save($o['tmp'], $o['mime']);
			if ($saved instanceof \WP_Error || !is_array($saved) || ($saved['mime-type'] ?? '') !== $o['mime']) {
				$results[$o['key']] = ['ok' => false, 'error' => $saved instanceof \WP_Error ? $saved->get_error_message() : 'unexpected output format'];
				if (is_array($saved) && isset($saved['path']) && is_file((string) $saved['path'])) {
					@unlink((string) $saved['path']);
				}
				continue;
			}
			if ((string) $saved['path'] !== $o['tmp'] && !@rename((string) $saved['path'], $o['tmp'])) {
				$results[$o['key']] = ['ok' => false, 'error' => 'cannot move the derivative file'];
				continue;
			}
			$results[$o['key']] = ['ok' => true, 'w' => (int) $saved['width'], 'h' => (int) $saved['height'], 'bytes' => (int) filesize($o['tmp'])];
		}
		return $results;
	}
}
