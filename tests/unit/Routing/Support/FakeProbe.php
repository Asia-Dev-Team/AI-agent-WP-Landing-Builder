<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use AsiaDevTeam\LandingBuilder\Routing\Probe\WordPressProbe;

/**
 * WordPressProbe from arrays: plain WordPress rewrite rules by default, objects added by the test.
 * Slugs are compared in lower case (MySQL *_ci collation of wp_posts.post_name).
 */
final class FakeProbe implements WordPressProbe
{
	public array $rules;
	public bool $verbose = true;
	/** @var array<string, array> page path (lower case) => object (+ verbose_match) */
	public array $pages = [];
	/** @var array<string, array<string, array>> post type => slug => object */
	public array $posts = [];
	/** @var array<string, array> slug => object with "path" */
	public array $attachments = [];
	/** @var array<int, array> */
	public array $byId = [];
	/** @var array<string, array<string, array>> taxonomy => slug => term */
	public array $terms = [];
	/** @var array<string, array> */
	public array $users = [];
	/** @var array<string, array{kind:string, name:string}> */
	public array $queryVars = [];
	/** @var array<string, list<array>> */
	public array $oldSlugs = [];
	/** @var array<string, list<array>> */
	public array $drafts = [];
	/** @var array<string, array> decoded path => object */
	public array $files = [];
	public ?string $indexNow = null;
	public int $calls = 0;

	public function __construct()
	{
		$this->rules = require dirname(__DIR__) . '/Fixture/wordpress-rewrite-rules.php';
	}

	public function rewriteRules(): array
	{
		return $this->rules;
	}

	public function useVerbosePageRules(): bool
	{
		return $this->verbose;
	}

	public function pageByPath(string $path): ?array
	{
		$this->calls++;
		$p = $this->pages[mb_strtolower(trim(rawurldecode($path), '/'), 'UTF-8')] ?? null;
		return $p === null ? null : $p + ['verbose_match' => !in_array($p['status'] ?? 'publish', ['trash', 'auto-draft'], true)];
	}

	public function postByName(string $slug, string $postType): ?array
	{
		$this->calls++;
		return $this->posts[$postType][mb_strtolower($slug, 'UTF-8')] ?? null;
	}

	public function attachmentByName(string $slug): ?array
	{
		return $this->attachments[mb_strtolower($slug, 'UTF-8')] ?? null;
	}

	public function postById(int $id): ?array
	{
		return $this->byId[$id] ?? null;
	}

	public function termBySlug(string $taxonomy, string $slug): ?array
	{
		return $this->terms[$taxonomy][mb_strtolower($slug, 'UTF-8')] ?? null;
	}

	public function userByNicename(string $nicename): ?array
	{
		return $this->users[mb_strtolower($nicename, 'UTF-8')] ?? null;
	}

	public function queryVarOwner(string $var): ?array
	{
		return $this->queryVars[$var] ?? null;
	}

	public function oldSlugOwners(string $slug): array
	{
		return $this->oldSlugs[mb_strtolower($slug, 'UTF-8')] ?? [];
	}

	public function draftsWithSlug(string $slug): array
	{
		return $this->drafts[mb_strtolower($slug, 'UTF-8')] ?? [];
	}

	public function fileAt(string $decodedPath): ?array
	{
		foreach ($this->files as $path => $obj) {
			$path = rtrim($path, '/');
			if (mb_strtolower($decodedPath) === mb_strtolower($path) || str_starts_with(mb_strtolower($decodedPath) . '/', mb_strtolower($path) . '/')) {
				return $obj;
			}
		}
		return null;
	}

	public function indexNowKey(): ?string
	{
		return $this->indexNow;
	}

	public function permalinkPath(int $postId): ?string
	{
		return null;
	}

	/** Helper: a published post of type "post". */
	public function addPost(string $slug, int $id, string $status = 'publish', string $type = 'post'): void
	{
		$this->posts[$type][$slug] = ['type' => $type, 'id' => $id, 'status' => $status, 'title' => ucfirst($slug), 'url' => 'http://example.test/' . $slug . '/'];
	}
}
