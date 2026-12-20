<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media\Engine;

/**
 * Makes derivative images: crop, resize, format, quality. The source is read once per call, the
 * outputs are written to the given temporary files (the caller renames them into place).
 */
interface EngineInterface
{
	public function name(): string;

	/** Can write this MIME type (image/avif, image/webp, image/jpeg, image/png). */
	public function supports(string $mime): bool;

	/**
	 * @param string $src absolute path of the source image
	 * @param list<array{key: string, crop: array{0:int,1:int,2:int,3:int}, w: int, h: int, mime: string, q: int, tmp: string}> $outputs
	 * @param float $deadline microtime(true) after which no new output is started
	 * @return array<string, array{ok: bool, w?: int, h?: int, bytes?: int, error?: string, skipped?: bool}> by key
	 */
	public function render(string $src, array $outputs, float $deadline): array;
}
