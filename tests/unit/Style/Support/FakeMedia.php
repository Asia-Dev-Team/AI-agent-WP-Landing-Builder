<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Медиатека для тестов: id => {url, mime, width, height, sizes}. */
final class FakeMedia implements MediaServiceInterface
{
	/** @var array<int, array> */
	public array $items = [];

	public function __construct()
	{
		$base = StyleTestCase::UPLOADS_URL . '/2026/12/';
		$this->items = [
			5 => ['url' => $base . 'hero.jpg', 'mime' => 'image/jpeg', 'width' => 2400, 'height' => 1200, 'sizes' => ['1536' => ['url' => $base . 'hero-1536x768.jpg']]],
			7 => ['url' => $base . 'favicon.ico', 'mime' => 'image/vnd.microsoft.icon', 'width' => 32, 'height' => 32],
			8 => ['url' => $base . 'icon-192.png', 'mime' => 'image/png', 'width' => 192, 'height' => 192],
			9 => ['url' => $base . 'apple.png', 'mime' => 'image/png', 'width' => 180, 'height' => 180],
			10 => ['url' => 'https://cdn.example.org/x.png', 'mime' => 'image/png', 'width' => 10, 'height' => 10],
		];
	}

	public function attachment(int $id): ?array
	{
		return $this->items[$id] ?? null;
	}

	public function imageHtml(array $ref, array $options, RenderContext $ctx): string
	{
		return '';
	}

	public function imageUrl(array|int $ref, array $variant = []): ?array
	{
		$id = is_int($ref) ? $ref : (int) ($ref['attachment'] ?? 0);
		$a = $this->items[$id] ?? null;
		return $a === null ? null : ['attachment' => $id, 'url' => $a['url'], 'width' => $a['width'], 'height' => $a['height'], 'mime' => $a['mime'], 'alt' => '', 'derivative' => false, 'pending' => false];
	}

	public function findBySha256(string $sha256): ?int
	{
		return null;
	}

	public function importFile(string $bytes, string $filename, array $fields): int
	{
		throw new \LogicException('not used');
	}

	public function bindProject(int $id, string $projectId): void
	{
	}
}
