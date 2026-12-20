<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Tree;

use AsiaDevTeam\LandingBuilder\Core\Ids;

/**
 * New node ids unique in a landing: readable ids derived from a hint ("faq-item-2-question"), with
 * "-2", "-3"… on collision; generated n_<ulid> when the readable form does not fit 64 characters or
 * the original was a generated one.
 */
final class IdFactory
{
	/** @var array<string, true> */
	private array $used;

	/** @param iterable<string> $used ids already taken */
	public function __construct(iterable $used = [])
	{
		$this->used = [];
		foreach ($used as $id) {
			$this->used[(string) $id] = true;
		}
	}

	public function isUsed(string $id): bool
	{
		return isset($this->used[$id]);
	}

	/** Take an explicit id; false if it is taken or invalid. */
	public function claim(string $id): bool
	{
		if (isset($this->used[$id]) || !Ids::isNodeId($id)) {
			return false;
		}
		$this->used[$id] = true;
		return true;
	}

	public function make(string $hint): string
	{
		if (preg_match('/^n_[0-7][0-9a-hjkmnp-tv-z]{25}$/', $hint) === 1) {
			return $this->generated();
		}
		$base = strtolower($hint);
		$base = (string) preg_replace('/[^a-z0-9_-]+/', '-', $base);
		$base = trim((string) preg_replace('/-{2,}/', '-', $base), '-_');
		if ($base === '' || !preg_match('/^[a-z]/', $base)) {
			$base = 'n-' . $base;
		}
		if (strlen($base) > 56) {
			return $this->generated();
		}
		$id = rtrim($base, '-_');
		if ($this->claim($id)) {
			return $id;
		}
		$stem = (string) preg_replace('/-\d+$/', '', $id);
		for ($i = 2; $i < 10000; $i++) {
			if ($this->claim($stem . '-' . $i)) {
				return $stem . '-' . $i;
			}
		}
		return $this->generated();
	}

	public function generated(): string
	{
		do {
			$id = Ids::newNode();
		} while (isset($this->used[$id]));
		$this->used[$id] = true;
		return $id;
	}
}
