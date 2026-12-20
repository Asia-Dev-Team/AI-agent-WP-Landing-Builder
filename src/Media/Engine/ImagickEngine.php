<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Engine;

/**
 * Derivatives with Imagick (AVIF, WebP, JPEG, PNG): the source is decoded once and cloned per
 * output; EXIF/XMP (camera data, GPS) are stripped, the ICC colour profile is kept; JPEG is
 * progressive and flattened on white; resampling — Lanczos with light sharpening (as WordPress).
 */
final class ImagickEngine implements EngineInterface
{
	private const FORMATS = ['image/avif' => 'AVIF', 'image/webp' => 'WEBP', 'image/jpeg' => 'JPEG', 'image/png' => 'PNG'];

	/** @var array<string, bool> */
	private array $support = [];

	public static function available(): bool
	{
		return extension_loaded('imagick') && class_exists(\Imagick::class);
	}

	public function name(): string
	{
		return 'imagick';
	}

	public function supports(string $mime): bool
	{
		if (!isset(self::FORMATS[$mime]) || !self::available()) {
			return false;
		}
		return $this->support[$mime] ??= \Imagick::queryFormats(self::FORMATS[$mime]) !== [];
	}

	public function render(string $src, array $outputs, float $deadline): array
	{
		$results = [];
		try {
			$base = new \Imagick();
			$base->readImage($src);
			if ($base->getNumberImages() > 1) {
				$base->setIteratorIndex(0);
				$base = $base->getImage();
			}
			if (method_exists($base, 'autoOrient')) {
				$base->autoOrient();
			}
			$icc = null;
			try {
				$profiles = $base->getImageProfiles('icc', true);
				$icc = is_string($profiles['icc'] ?? null) ? $profiles['icc'] : null;
			} catch (\Throwable) {
				$icc = null;
			}
		} catch (\Throwable $e) {
			foreach ($outputs as $o) {
				$results[$o['key']] = ['ok' => false, 'error' => 'source: ' . $e->getMessage()];
			}
			return $results;
		}

		foreach ($outputs as $o) {
			if (microtime(true) >= $deadline) {
				$results[$o['key']] = ['ok' => false, 'skipped' => true];
				continue;
			}
			try {
				$results[$o['key']] = $this->one($base, $icc, $o);
			} catch (\Throwable $e) {
				$results[$o['key']] = ['ok' => false, 'error' => $e->getMessage()];
			}
		}
		$base->clear();
		return $results;
	}

	/** @param array{key: string, crop: array, w: int, h: int, mime: string, q: int, tmp: string} $o */
	private function one(\Imagick $base, ?string $icc, array $o): array
	{
		if (!$this->supports($o['mime'])) {
			return ['ok' => false, 'error' => 'format not supported: ' . $o['mime']];
		}
		$im = clone $base;
		[$x, $y, $w, $h] = $o['crop'];
		if ($x !== 0 || $y !== 0 || $w !== $im->getImageWidth() || $h !== $im->getImageHeight()) {
			$im->cropImage($w, $h, $x, $y);
			$im->setImagePage(0, 0, 0, 0);
		}
		if ($o['w'] !== $im->getImageWidth() || $o['h'] !== $im->getImageHeight()) {
			$im->resizeImage($o['w'], $o['h'], \Imagick::FILTER_LANCZOS, 1);
			if ($o['mime'] !== 'image/png') {
				$im->unsharpMaskImage(0.25, 0.25, 8, 0.065);
			}
		}
		$im->stripImage();
		if ($icc !== null) {
			try {
				$im->profileImage('icc', $icc);
			} catch (\Throwable) {
				// a broken profile is dropped
			}
		}
		if ($o['mime'] === 'image/jpeg' && $im->getImageAlphaChannel()) {
			$im->setImageBackgroundColor('white');
			$flat = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
			$im->clear();
			$im = $flat;
		}
		$im->setImageFormat(self::FORMATS[$o['mime']]);
		switch ($o['mime']) {
			case 'image/jpeg':
				$im->setImageCompressionQuality($o['q']);
				$im->setInterlaceScheme(\Imagick::INTERLACE_PLANE);
				break;
			case 'image/webp':
				$im->setImageCompressionQuality($o['q']);
				$im->setOption('webp:method', '4');
				break;
			case 'image/avif':
				$im->setImageCompressionQuality($o['q']);
				$im->setOption('heic:speed', '6');
				break;
			case 'image/png':
				$im->setOption('png:compression-level', '9');
				break;
		}
		$blob = $im->getImageBlob();
		$out = ['ok' => true, 'w' => $im->getImageWidth(), 'h' => $im->getImageHeight(), 'bytes' => strlen($blob)];
		$im->clear();
		if ($blob === '' || file_put_contents($o['tmp'], $blob) !== strlen($blob)) {
			return ['ok' => false, 'error' => 'cannot write the derivative file'];
		}
		return $out;
	}
}
