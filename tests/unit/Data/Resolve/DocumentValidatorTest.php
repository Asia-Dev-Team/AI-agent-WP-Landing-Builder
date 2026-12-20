<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Data\Resolve\DocumentValidator;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Save-time integrity checks of the Resolve sections (filter trl_validate_document). */
#[CoversClass(DocumentValidator::class)]
final class DocumentValidatorTest extends ResolveTestCase
{
	/** @return array<string, string> path => code */
	private function errors(array $doc, ?string $landing = self::LND): array
	{
		$out = [];
		foreach (apply_filters('trl_validate_document', [], $doc, $landing, self::PRJ) as $e) {
			$out[(string) $e['path']] = $e['code'];
		}
		return $out;
	}

	public function testValidDocumentHasNoErrors(): void
	{
		$this->landings->addLanding(self::LND, self::PRJ, self::doc());
		self::assertSame([], $this->errors(self::doc(['variables' => ['p' => ['type' => 'number', 'value' => ['$var' => 'x']]], 'settings' => ['ui.theme' => 'dark']])));
	}

	public function testLevelsTypesAndWindows(): void
	{
		$nodes = [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['a'], 'settings' => ['seo.index' => false]],
			'a' => ['id' => 'a', 'type' => 'text', 'children' => [], 'variables' => ['n' => ['type' => 'number', 'value' => 'x']], 'visibility' => ['validity' => ['to' => '2026-12-31', 'on_expire' => 'fallback', 'fallback' => 'ghost']]],
		];
		$doc = self::doc([
			'settings' => ['proj.only' => 'x'],
			'variables' => [
				'u' => ['type' => 'url', 'value' => 'javascript:x'],
				'f' => ['type' => 'number', 'value' => 1, 'validity' => ['from' => '2026-12-10', 'to' => '2026-12-01', 'on_expire' => 'fallback']],
			],
			'expiry' => ['to' => '2027-01-01', 'on_expire' => 'redirect'],
		], $nodes);
		$e = $this->errors($doc, null);
		self::assertSame('trl_data_setting_level', $e['/settings/proj.only']);
		self::assertSame('trl_data_setting_level', $e['/tree/nodes/root/settings/seo.index']);
		self::assertSame('trl_data_variable_type', $e['/tree/nodes/a/variables/n/value']);
		self::assertSame('trl_data_variable_type', $e['/variables/u/value']);
		self::assertSame('trl_data_validity_invalid', $e['/variables/f/validity/to']);
		self::assertSame('trl_data_fallback_missing', $e['/variables/f/validity/fallback']);
		self::assertSame('trl_data_fallback_missing', $e['/tree/nodes/a/visibility/validity/fallback']);
		self::assertSame('trl_validation_failed', $e['/expiry/replacement']);

		$doc['expiry'] = ['to' => '2027-01-01', 'on_expire' => 'publish_version', 'replacement' => 'nope'];
		self::assertSame('trl_validation_failed', $this->errors($doc, null)['/expiry/replacement']);
		$doc['expiry'] = ['to' => '2027-01-01', 'on_expire' => 'redirect', 'replacement' => 'javascript:alert(1)'];
		self::assertSame('trl_validation_failed', $this->errors($doc, null)['/expiry/replacement']);
	}

	public function testResourceReferences(): void
	{
		$this->landings->addLanding(self::LND, self::PRJ, self::doc());
		$own = self::rid(1);
		$foreign = self::rid(2);
		$vars = self::rid(3);
		$this->rows->seed($own, self::PRJ, 'component', ['root' => 'a', 'nodes' => []], 'c', 2, [1 => ['root' => 'a', 'nodes' => []]]);
		$this->rows->seed($foreign, self::PRJ2, 'design', []);
		$this->rows->seed($vars, self::PRJ, 'variables', ['variables' => []]);
		$doc = self::doc(['uses' => ['resources' => [$own => ['revision' => 1], $foreign => [], self::rid(9) => [], $vars => ['revision' => 5]]]], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['x', 'y']],
			'x' => ['id' => 'x', 'type' => 'group', 'children' => [], 'library' => ['ref' => $vars, 'mode' => 'linked']],
			'y' => ['id' => 'y', 'type' => 'group', 'children' => [], 'library' => ['ref' => $own, 'mode' => 'linked']],
		]);
		$e = $this->errors($doc);
		self::assertArrayNotHasKey('/uses/resources/' . $own, $e, 'existing pinned revision is fine');
		self::assertArrayNotHasKey('/uses/resources/' . $own . '/revision', $e);
		self::assertSame('trl_data_foreign_resource', $e['/uses/resources/' . $foreign]);
		self::assertSame('trl_data_resource_missing', $e['/uses/resources/' . self::rid(9)]);
		self::assertSame('trl_not_found', $e['/uses/resources/' . $vars . '/revision']);
		self::assertSame('trl_validation_failed', $e['/tree/nodes/x/library/ref'], 'not a component');
		self::assertArrayNotHasKey('/tree/nodes/y/library/ref', $e);

		// on creation: no landing id yet, the project id comes with the filter
		$created = [];
		foreach (apply_filters('trl_validate_document', [], $doc, null, self::PRJ2) as $item) {
			$created[(string) $item['path']] = [$item['code'], $item['reason']];
		}
		self::assertSame(['trl_data_foreign_resource', 'foreign_project'], $created['/uses/resources/' . $own]);
		self::assertSame(['trl_data_foreign_resource', 'foreign_project'], $created['/tree/nodes/y/library/ref']);
		self::assertArrayNotHasKey('/uses/resources/' . $foreign, $created, 'the resource of PRJ2 is fine for a PRJ2 landing');
	}
}
