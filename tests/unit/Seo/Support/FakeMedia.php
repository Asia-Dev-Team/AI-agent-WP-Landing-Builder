<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Attachments 1–999 exist: imageUrl gives http://example.test/uploads/<id>-<width>.jpg. */
final class FakeMedia implements MediaServiceInterface
{
	/** @var list<array> */
	public array $calls = [];

	public function attachment(int $id): ?array
	{
		return $id > 0 && $id < 1000 ? ['id' => $id, 'url' => "http://example.test/uploads/{$id}.jpg", 'alt' => "Alt {$id}"] : null;
	}

	public function imageHtml(array $ref, array $options, RenderContext $ctx): string
	{
		return '';
	}

	public function imageUrl(array|int $ref, array $variant = []): ?array
	{
		$id = is_int($ref) ? $ref : (int) ($ref['attachment'] ?? 0);
		$this->calls[] = [$id, $variant];
		if ($id <= 0 || $id >= 1000) {
			return null;
		}
		$w = $variant['width'] ?? 2000;
		return ['attachment' => $id, 'url' => "http://example.test/uploads/{$id}-{$w}.jpg", 'width' => $w, 'height' => (int) ($w / 2), 'mime' => 'image/jpeg', 'alt' => "Alt {$id}", 'derivative' => isset($variant['width']), 'pending' => false];
	}

	public function findBySha256(string $sha256): ?int
	{
		return null;
	}

	public function importFile(string $bytes, string $filename, array $fields): int
	{
		return 0;
	}

	public function bindProject(int $id, string $projectId): void
	{
	}
}
