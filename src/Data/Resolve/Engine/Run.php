<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Sources\ResolveSources;

/** State of one resolve: inputs, collected issues, sources, nearest validity boundary. */
final class Run
{
	/** Most bytes of one string after substitution. */
	public const MAX_STRING = 1 << 20;

	/** Most bytes substituted in one resolve: inserted text and typed values, every use counted. */
	public const MAX_SUBSTITUTED = 8 << 20;

	/** @var list<array> */
	public array $issues = [];

	/** @var array<string, array> JSON Pointer => source */
	public array $sources = [];

	/** @var array<string, int> resource id => pinned revision (working copy `uses.resources.<id>.revision`) */
	public array $pins = [];

	/** @var array<string, true> nodes to hide (validity, hidden values) */
	public array $hide = [];

	/** @var array<string, array> nodes hidden: id => {reason, path} */
	public array $hidden = [];

	/** @var array<string, string> every node removed from the tree with its subtree: id => id of the hidden node it went with */
	public array $removed = [];

	/** Issues are dropped while > 0 (evaluating values nobody uses, for the report). */
	public int $muted = 0;

	public ?\DateTimeImmutable $next = null;

	/** Bytes substituted so far (MAX_SUBSTITUTED). */
	public int $substituted = 0;

	/** Nodes of the tree with linked components expanded so far (maxNodes). */
	public int $expandedNodes = 0;

	/** @var array<string, true> */
	private array $seen = [];

	/** @var array<string, true> limit codes already reported */
	private array $exceeded = [];

	public function __construct(
		public readonly ResolveSources $input,
		public readonly \DateTimeImmutable $now,
		public readonly ?string $landingId,
		public readonly int $depthLimit = 32,
		public readonly int $libraryDepthLimit = 8,
		public readonly int $maxNodes = 5000,
	) {
	}

	/** Count substituted bytes; false — over MAX_SUBSTITUTED (reported once). */
	public function spend(int $bytes, ?string $path, ?string $entityId = null): bool
	{
		$this->substituted += $bytes;
		if ($this->substituted <= self::MAX_SUBSTITUTED) {
			return true;
		}
		$this->limit('trl_data_expansion_limit', 'Variables and parameters expand to more than ' . self::MAX_SUBSTITUTED . ' bytes in one page; nothing more is substituted.', $path, $entityId);
		return false;
	}

	/** A limit is exceeded: one error per code, reported also while issues are muted. */
	public function limit(string $code, string $message, ?string $path, ?string $entityId = null): void
	{
		if (isset($this->exceeded[$code])) {
			return;
		}
		$this->exceeded[$code] = true;
		$muted = $this->muted;
		$this->muted = 0;
		$this->error($code, $message, $path, $entityId);
		$this->muted = $muted;
	}

	public function issue(string $level, string $code, string $message, ?string $path = null, ?string $entityId = null, array $extra = []): void
	{
		if ($this->muted > 0) {
			return;
		}
		$k = $level . '|' . $code . '|' . $path . '|' . $message;
		if (isset($this->seen[$k])) {
			return;
		}
		$this->seen[$k] = true;
		$this->issues[] = Issues::make($level, $code, $message, $path, $entityId ?? $this->landingId, null, $extra);
	}

	public function error(string $code, string $message, ?string $path = null, ?string $entityId = null, array $extra = []): void
	{
		$this->issue(Issues::ERROR, $code, $message, $path, $entityId, $extra);
	}

	public function warning(string $code, string $message, ?string $path = null, ?string $entityId = null, array $extra = []): void
	{
		$this->issue(Issues::WARNING, $code, $message, $path, $entityId, $extra);
	}

	public function info(string $code, string $message, ?string $path = null, ?string $entityId = null, array $extra = []): void
	{
		$this->issue(Issues::INFO, $code, $message, $path, $entityId, $extra);
	}

	/** Take a validity boundary into account for the cache lifetime (only for values that are used). */
	public function boundary(?\DateTimeImmutable $t): void
	{
		if ($t !== null && $this->muted === 0) {
			$this->next = $this->next === null || $t < $this->next ? $t : $this->next;
		}
	}
}
