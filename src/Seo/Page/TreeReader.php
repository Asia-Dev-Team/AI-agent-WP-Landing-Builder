<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;

/**
 * Read-only view of the computed component tree for SEO: visible nodes in document order, members of a
 * composite by role, plain text of a subtree, the visible text of the page. Works on the
 * document format (nodes with type, role, tag, content, props, children) — the public contract of the
 * Components module — without calling its classes.
 */
final class TreeReader
{
	/** Base component types; any other type is a composite (its inner roles belong to it). */
	public const BASE_TYPES = ['page', 'section', 'container', 'row', 'column', 'group', 'grid', 'divider', 'heading', 'text', 'rich_text',
		'list', 'table', 'quote', 'caption', 'link', 'button', 'image', 'icon', 'svg', 'video', 'map', 'html', 'embed'];

	/** content keys whose strings are not visible text (addresses, media, settings) */
	private const SKIP_KEYS = ['href', 'url', 'src', 'media', 'poster', 'tracks', 'attachment', 'icon', 'svg', 'provider', 'embed', 'alt',
		'datetime', 'action', 'target', 'rel', 'lat', 'lng', 'zoom', 'query', 'aspect', 'kind', 'srclang', 'scope', 'header', 'colspan', 'rowspan', 'abbr',
		'width', 'height', 'level', 'start', 'order', 'columns', 'rows', 'max', 'min', 'step'];

	/** @var array<string, array> */
	private array $nodes;

	private ?string $root;

	/** @var list<string>|null */
	private ?array $order = null;

	public function __construct(array $doc)
	{
		$nodes = $doc['tree']['nodes'] ?? [];
		$this->nodes = is_array($nodes) ? $nodes : [];
		$root = $doc['tree']['root'] ?? null;
		$this->root = is_string($root) ? $root : null;
	}

	public static function of(ComputedState $state): self
	{
		return new self($state->doc);
	}

	public function node(string $id): ?array
	{
		$n = $this->nodes[$id] ?? null;
		return is_array($n) ? $n : null;
	}

	/** @return list<string> */
	public function children(string $id): array
	{
		$c = $this->node($id)['children'] ?? [];
		$out = [];
		foreach (is_array($c) ? $c : [] as $child) {
			if (is_string($child) && $this->node($child) !== null) {
				$out[] = $child;
			}
		}
		return $out;
	}

	/** Visible node ids in document order (subtrees with visibility.hidden = true are skipped). @return list<string> */
	public function order(): array
	{
		if ($this->order !== null) {
			return $this->order;
		}
		$out = [];
		$seen = [];
		$walk = function (string $id) use (&$walk, &$out, &$seen): void {
			if (isset($seen[$id]) || count($out) > 20000) {
				return;
			}
			$seen[$id] = true;
			$n = $this->node($id);
			if ($n === null || (($n['visibility']['hidden'] ?? false) === true)) {
				return;
			}
			$out[] = $id;
			foreach ($this->children($id) as $c) {
				$walk($c);
			}
		};
		if ($this->root !== null) {
			$walk($this->root);
		}
		return $this->order = $out;
	}

	/** @var array<string, int>|null */
	private ?array $visibleSet = null;

	public function isVisible(string $id): bool
	{
		return isset(($this->visibleSet ??= array_flip($this->order()))[$id]);
	}

	/** Visible nodes of a type, in document order. @return list<array> */
	public function ofType(string ...$types): array
	{
		$out = [];
		foreach ($this->order() as $id) {
			$n = $this->nodes[$id];
			if (in_array((string) ($n['type'] ?? ''), $types, true)) {
				$out[] = $n + ['id' => $id];
			}
		}
		return $out;
	}

	public static function isComposite(array $node): bool
	{
		$t = (string) ($node['type'] ?? '');
		return ($t !== '' && !in_array($t, self::BASE_TYPES, true)) || (is_array($node['library'] ?? null) && ($node['library']['mode'] ?? '') === 'linked');
	}

	/**
	 * Visible inner nodes of a composite by role, in document order; nested composites are not entered (a
	 * nested composite root with a role is a member). Each node carries "within": the id of the nearest member
	 * ancestor (the composite root id at the top).
	 *
	 * @return array<string, list<array>>
	 */
	public function members(string $rootId): array
	{
		$out = [];
		$walk = function (string $id, string $within, array $seen) use (&$walk, &$out): void {
			foreach ($this->children($id) as $c) {
				if (isset($seen[$c])) {
					continue;
				}
				$n = $this->nodes[$c];
				if (($n['visibility']['hidden'] ?? false) === true) {
					continue;
				}
				$role = is_string($n['role'] ?? null) && $n['role'] !== '' ? $n['role'] : null;
				if ($role !== null) {
					$out[$role][] = $n + ['id' => $c, 'within' => $within];
				}
				if (self::isComposite($n)) {
					continue;
				}
				$walk($c, $role !== null ? $c : $within, $seen + [$c => true]);
			}
		};
		$walk($rootId, $rootId, [$rootId => true]);
		return $out;
	}

	/** Members of a role inside one member node (e.g. the question of an FAQ item). @return list<array> */
	public function membersWithin(array $members, string $role, string $withinId): array
	{
		return array_values(array_filter($members[$role] ?? [], fn (array $m): bool => $m['within'] === $withinId || $this->isDescendant($m['id'], $withinId)));
	}

	public function isDescendant(string $id, string $ancestor): bool
	{
		$parents = $this->parents();
		$guard = 0;
		while (isset($parents[$id]) && $guard++ < 500) {
			$id = $parents[$id];
			if ($id === $ancestor) {
				return true;
			}
		}
		return false;
	}

	/** @var array<string, string>|null */
	private ?array $parentMap = null;

	/** @return array<string, string> child => parent */
	private function parents(): array
	{
		if ($this->parentMap === null) {
			$this->parentMap = [];
			foreach ($this->nodes as $id => $n) {
				foreach (is_array($n['children'] ?? null) ? $n['children'] : [] as $c) {
					if (is_string($c)) {
						$this->parentMap[$c] = (string) $id;
					}
				}
			}
		}
		return $this->parentMap;
	}

	/** Plain visible text of a node and its visible descendants. */
	public function text(string $id, int $limit = 20000): string
	{
		$parts = [];
		$walk = function (string $nid, array $seen) use (&$walk, &$parts): void {
			$n = $this->node($nid);
			if ($n === null || (($n['visibility']['hidden'] ?? false) === true)) {
				return;
			}
			$c = $n['content'] ?? null;
			if (is_array($c)) {
				self::collect($c, $parts);
			}
			foreach ($this->children($nid) as $child) {
				if (!isset($seen[$child])) {
					$walk($child, $seen + [$child => true]);
				}
			}
		};
		$walk($id, [$id => true]);
		$text = self::squash(implode(' ', $parts));
		return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) : $text;
	}

	/** All visible text of the page as written (single spaces): currency codes keep their case. */
	public function rootText(): string
	{
		return $this->root === null ? '' : $this->text($this->root, 1_000_000);
	}

	/** All visible text of the page, normalized for comparison (lower case, single spaces). */
	public function visibleText(): string
	{
		return $this->root === null ? '' : self::normalize($this->text($this->root, 1_000_000));
	}

	/** @param list<string> $parts */
	private static function collect(array $content, array &$parts): void
	{
		foreach ($content as $k => $v) {
			if (is_string($k) && in_array($k, self::SKIP_KEYS, true)) {
				continue;
			}
			if (is_string($v)) {
				$parts[] = (is_string($k) && str_contains($k, 'html')) ? self::stripHtml($v) : $v;
			} elseif (is_int($v) || is_float($v)) {
				$parts[] = (string) $v;
			} elseif (is_array($v)) {
				self::collect($v, $parts);
			}
		}
	}

	public static function stripHtml(string $html): string
	{
		$html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
		$html = (string) preg_replace('#<(br|/p|/li|/h[1-6]|/div|/tr|/td|/th|/dt|/dd)\b[^>]*>#i', ' ', $html);
		return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/** Collapse whitespace (including no-break and thin spaces). */
	public static function squash(string $s): string
	{
		return trim((string) preg_replace('/[\s\x{00A0}\x{2007}\x{2009}\x{202F}]+/u', ' ', $s));
	}

	/** Comparison form: squashed, lower case. */
	public static function normalize(string $s): string
	{
		return mb_strtolower(self::squash($s));
	}
}
