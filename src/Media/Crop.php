<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * Crop geometry of a media reference, in pixels of the source image (pure functions).
 *
 * Order: the rectangle (fractions of the image) first, then the aspect ratio — the largest area of that
 * ratio inside the rectangle, centred on the focal point as far as the edges allow.
 */
final class Crop
{
	/**
	 * @param array|null $crop {aspect?: "W:H", rect?: {x, y, width, height}} (fractions)
	 * @param array{0: float, 1: float}|null $focal focal point in fractions of the whole image
	 * @return array{0: int, 1: int, 2: int, 3: int} x, y, width, height in source pixels
	 */
	public static function rect(int $width, int $height, ?array $crop, ?array $focal): array
	{
		$width = max(1, $width);
		$height = max(1, $height);
		$x = 0.0;
		$y = 0.0;
		$w = (float) $width;
		$h = (float) $height;

		$rect = is_array($crop['rect'] ?? null) ? $crop['rect'] : null;
		if ($rect !== null && isset($rect['x'], $rect['y'], $rect['width'], $rect['height'])) {
			$rx = self::clamp((float) $rect['x'], 0, 1);
			$ry = self::clamp((float) $rect['y'], 0, 1);
			$rw = self::clamp((float) $rect['width'], 0, 1 - $rx);
			$rh = self::clamp((float) $rect['height'], 0, 1 - $ry);
			if ($rw > 0 && $rh > 0) {
				$x = $rx * $width;
				$y = $ry * $height;
				$w = $rw * $width;
				$h = $rh * $height;
			}
		}

		$aspect = MediaRef::aspect($crop['aspect'] ?? null);
		if ($aspect !== null) {
			[$fx, $fy] = $focal ?? [0.5, 0.5];
			$cx = $fx * $width;
			$cy = $fy * $height;
			if ($w / $h > $aspect) {
				$nw = $h * $aspect;
				$x = self::clamp($cx - $nw / 2, $x, $x + $w - $nw);
				$w = $nw;
			} else {
				$nh = $w / $aspect;
				$y = self::clamp($cy - $nh / 2, $y, $y + $h - $nh);
				$h = $nh;
			}
		}

		$ix = (int) round($x);
		$iy = (int) round($y);
		$iw = max(1, min($width - $ix, (int) round($w)));
		$ih = max(1, min($height - $iy, (int) round($h)));
		return [$ix, $iy, $iw, $ih];
	}

	/** The rectangle covers the whole image. @param array{0:int,1:int,2:int,3:int} $rect */
	public static function isFull(array $rect, int $width, int $height): bool
	{
		return $rect[0] === 0 && $rect[1] === 0 && $rect[2] === $width && $rect[3] === $height;
	}

	/** Height for an output width with the aspect of the rectangle. */
	public static function heightFor(int $outWidth, array $rect): int
	{
		return max(1, (int) round($outWidth * $rect[3] / max(1, $rect[2])));
	}

	/**
	 * object-position (percentages) that shows the crop rectangle of the whole image best: its centre,
	 * so the CSS fallback (object-fit: cover on the original) keeps the same part in view.
	 *
	 * @return array{0: float, 1: float} x%, y%
	 */
	public static function objectPosition(array $rect, int $width, int $height): array
	{
		$free = static fn (int $size, int $part): int => max(0, $size - $part);
		$px = $free($width, $rect[2]) > 0 ? $rect[0] / $free($width, $rect[2]) * 100 : 50.0;
		$py = $free($height, $rect[3]) > 0 ? $rect[1] / $free($height, $rect[3]) * 100 : 50.0;
		return [round(self::clamp($px, 0, 100), 2), round(self::clamp($py, 0, 100), 2)];
	}

	private static function clamp(float $v, float $min, float $max): float
	{
		if ($max < $min) {
			return $min;
		}
		return max($min, min($max, $v));
	}
}
