<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

/**
 * Compact Schema.org dictionary (data/schemaorg/vocabulary.json, built by tools/schemaorg-build.py from the
 * official schemaorg-current-https.jsonld; release in "version"). Loaded on demand by the checks only —
 * never by the page output.
 */
final class Vocabulary
{
	private ?array $data = null;

	/** @var array<string, list<string>> type => all ancestors (with itself) */
	private array $ancestors = [];

	public function __construct(private readonly string $file)
	{
	}

	public static function default(): self
	{
		return new self(dirname(__DIR__, 3) . '/data/schemaorg/vocabulary.json');
	}

	public function version(): string
	{
		return (string) ($this->data()['version'] ?? '');
	}

	public function available(): bool
	{
		return $this->data() !== [];
	}

	public function hasType(string $type): bool
	{
		return isset($this->data()['types'][$type]);
	}

	public function hasProperty(string $property): bool
	{
		return isset($this->data()['properties'][$property]);
	}

	public function isDataType(string $type): bool
	{
		return isset($this->index('datatypes')[$type]);
	}

	/** Enumeration types of a member ("InStock" → ["ItemAvailability"]), [] if not a member. @return list<string> */
	public function enumTypes(string $member): array
	{
		return $this->data()['enums'][$member] ?? [];
	}

	public function supersededBy(string $term): ?string
	{
		return $this->data()['superseded'][$term] ?? null;
	}

	public function isPending(string $term): bool
	{
		return isset($this->index('pending')[$term]);
	}

	/** @var array<string, array<string, int>> */
	private array $flipped = [];

	/** @return array<string, int> a list of the dictionary as a set */
	private function index(string $list): array
	{
		return $this->flipped[$list] ??= array_flip((array) ($this->data()[$list] ?? []));
	}

	/** @return list<string> the type and all its ancestors */
	public function ancestors(string $type): array
	{
		if (!isset($this->ancestors[$type])) {
			$seen = [];
			$queue = [$type];
			while ($queue !== []) {
				$t = array_shift($queue);
				if (isset($seen[$t])) {
					continue;
				}
				$seen[$t] = true;
				foreach ($this->data()['types'][$t] ?? [] as $p) {
					$queue[] = $p;
				}
			}
			$this->ancestors[$type] = array_keys($seen);
		}
		return $this->ancestors[$type];
	}

	public function isSubtype(string $type, string $of): bool
	{
		return in_array($of, $this->ancestors($type), true);
	}

	/** Domain types of a property. @return list<string> */
	public function domains(string $property): array
	{
		return $this->data()['properties'][$property][0] ?? [];
	}

	/** Expected types of a property's values. @return list<string> */
	public function ranges(string $property): array
	{
		return $this->data()['properties'][$property][1] ?? [];
	}

	/** The property applies to one of the types (or their ancestors). @param list<string> $types */
	public function appliesTo(string $property, array $types): bool
	{
		$domains = $this->domains($property);
		foreach ($types as $t) {
			if (array_intersect($this->ancestors($t), $domains) !== []) {
				return true;
			}
		}
		return false;
	}

	private function data(): array
	{
		if ($this->data === null) {
			$raw = is_file($this->file) ? file_get_contents($this->file) : false;
			$d = is_string($raw) ? json_decode($raw, true) : null;
			$this->data = is_array($d) ? $d : [];
		}
		return $this->data;
	}
}
