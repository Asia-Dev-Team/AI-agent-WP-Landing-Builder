<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Seo\Validate\References;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\FakeResources;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** Project isolation of entities and existence of referenced landings: blocking errors on every save. */
#[CoversClass(References::class)]
final class ReferencesTest extends SeoTestCase
{
	private const OWN = 'res_00000000000000000000000001';
	private const FOREIGN = 'res_00000000000000000000000002';
	private const VARS = 'res_00000000000000000000000003';
	private const MISSING = 'res_00000000000000000000000009';

	protected function setUp(): void
	{
		parent::setUp();
		$res = new FakeResources();
		$res->add(self::OWN, 'entity', 'prj_1', ['jsonld' => ['@type' => 'Organization']]);
		$res->add(self::FOREIGN, 'entity', 'prj_2', ['jsonld' => ['@type' => 'Organization']]);
		$res->add(self::VARS, 'variables', 'prj_1', []);
		$this->c->instance(ResourceStoreInterface::class, $res);
		$this->landings->add(['id' => self::LANDING]);
		(new SeoModule())->boot($this->c);
	}

	public function testDocumentReferences(): void
	{
		$doc = ['jsonld' => ['entities' => [self::OWN, self::FOREIGN], 'main_entity' => ['$entity' => self::VARS], 'graph' => [['@type' => 'Service', 'provider' => ['$entity' => self::MISSING]]]],
			'seo' => ['publisher' => ['$entity' => self::FOREIGN], 'canonical' => ['landing_id' => 'lnd_00000000000000000000000009'], 'breadcrumbs' => [['name' => 'x', 'landing_id' => self::LANDING]]]];
		$errors = apply_filters(Hooks::VALIDATE_DOCUMENT, [], $doc, self::LANDING, 'prj_1');
		self::assertSame([
			['/jsonld/entities/1', 'foreign_project'],
			['/jsonld/graph/0/provider/$entity', 'not_found'],
			['/jsonld/main_entity/$entity', 'not_entity'],
			['/seo/publisher/$entity', 'foreign_project'],
			['/seo/canonical/landing_id', 'not_found'],
		], array_map(static fn (array $e): array => [$e['path'], $e['reason']], $errors));
		self::assertSame('trl_seo_reference_invalid', $errors[0]['code']);
		self::assertSame([], apply_filters(Hooks::VALIDATE_DOCUMENT, [], ['jsonld' => ['entities' => [self::OWN]]], null, 'prj_1'));
	}

	public function testEntityReferencesInEntities(): void
	{
		$errors = apply_filters(Hooks::VALIDATE_RESOURCE, [], 'entity', ['jsonld' => ['@type' => 'Organization', 'parentOrganization' => ['$entity' => self::FOREIGN], 'department' => [['$entity' => self::OWN]]]], 'prj_1', null);
		self::assertSame([['/jsonld/parentOrganization/$entity', 'foreign_project']], array_map(static fn (array $e): array => [$e['path'], $e['reason']], $errors));
		self::assertSame([], apply_filters(Hooks::VALIDATE_RESOURCE, [], 'variables', ['jsonld' => ['$entity' => self::MISSING]], 'prj_1', null), 'other types are not ours');
	}
}
