<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;

/**
 * Registry of reusable JSON-LD entities of a project: resources of type "entity",
 * payload {jsonld: {"@type": …, "@id"?: …, …}, description?}. Referenced from a landing by resource id
 * ("res_…" in jsonld.entities or {"$entity": "res_…"}), so the Data module records the dependency and puts
 * the entity into the version snapshot. Stable identifier: jsonld["@id"] (absolute, or "#name" relative to
 * the site root), by default <site>/#<resource id>.
 * A working copy reads the revision the Resolver used (pinned or latest); a version reads its snapshot.
 */
final class Entities
{
	public const TYPE = 'entity';

	/** Resource id (JSON Schema pattern). */
	public const ID_PATTERN = '^res_[0-7][0-9a-hjkmnp-tv-z]{25}$';

	public const ID_RE = '/' . self::ID_PATTERN . '/D';

	public function __construct(private readonly ?ResourceStoreInterface $store = null)
	{
	}

	public static function payloadSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['jsonld'],
			'additionalProperties' => false,
			'properties' => [
				'jsonld' => [
					'type' => 'object',
					'required' => ['@type'],
					'description' => 'JSON-LD node (Schema.org): "@type" (string or list), optional "@id" (absolute IRI or "#name" relative to the site root; default <site>/#<resource id>), any properties, nested objects, arrays, language values {"@value", "@language"}; references to other entities: {"$entity": "res_…"}.',
					'properties' => [
						'@type' => ['anyOf' => [['type' => 'string', 'minLength' => 1, 'maxLength' => 200], ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]]],
						'@id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2048],
					],
					'additionalProperties' => true,
				],
				'description' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'What the entity is, for people.'],
			],
		];
	}

	/**
	 * The JSON-LD node of an entity, with its final @id.
	 *
	 * @return array{0: ?array, 1: ?string} [node, problem: not_found|not_entity|foreign_project]
	 */
	public function node(string $rid, ComputedState $state, SeoInput $in): array
	{
		$payload = null;
		if ($in->snapshot !== null) {
			$r = $in->snapshot['resources'][$rid] ?? null;
			if (!is_array($r)) {
				return [null, 'not_found'];
			}
			if (($r['type'] ?? null) !== self::TYPE) {
				return [null, 'not_entity'];
			}
			$payload = $r['payload'] ?? null;
		} else {
			if ($this->store === null) {
				return [null, 'not_found'];
			}
			$rev = $state->doc['$computed']['resources'][$rid]['revision'] ?? null;
			try {
				$r = $this->store->get($rid, is_int($rev) ? $rev : null);
			} catch (\Throwable) {
				return [null, 'not_found'];
			}
			if (($r['type'] ?? null) !== self::TYPE) {
				return [null, 'not_entity'];
			}
			if ($in->projectId !== null && ($r['project_id'] ?? null) !== $in->projectId) {
				return [null, 'foreign_project'];
			}
			$payload = $r['payload'] ?? null;
		}
		$node = is_array($payload) && is_array($payload['jsonld'] ?? null) ? $payload['jsonld'] : null;
		if ($node === null) {
			return [null, 'not_entity'];
		}
		$node['@id'] = self::idOf($node, $rid);
		return [$node, null];
	}

	public static function idOf(array $node, string $rid): string
	{
		$id = is_string($node['@id'] ?? null) ? trim($node['@id']) : '';
		$root = Urls::origin() . '/';
		if ($id === '') {
			return $root . '#' . $rid;
		}
		if (str_starts_with($id, '#')) {
			return $root . $id;
		}
		// "/#org", "/about/#team": relative to the site root
		return str_starts_with($id, '/') && !str_starts_with($id, '//') ? (Urls::absolute($id) ?? $id) : $id;
	}
}
