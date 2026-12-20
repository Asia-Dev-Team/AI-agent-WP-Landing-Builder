<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontStore;
use AsiaDevTeam\LandingBuilder\Tests\Style\Support\StyleTestCase;

/** /fonts: загрузка, проверка, хранение, изменение, удаление с зависимостями. */
final class FontApiTest extends StyleTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->routes();
	}

	private function create(array $extra = []): \WP_REST_Response
	{
		return $this->dispatch('POST', '/fonts', [], [], $extra + [
			'project_id' => 'prj_test',
			'family' => 'Inter',
			'faces' => [
				['data' => base64_encode(self::woff(true)), 'filename' => 'Inter-Var.woff', 'unicode_range' => 'U+0000-00FF', 'preload' => true],
				['data' => base64_encode(self::woff2()), 'filename' => 'Inter-Italic.woff2', 'weight' => 400, 'style' => 'italic'],
			],
		]);
	}

	public function testCreateStoresFilesAndResource(): void
	{
		$r = $this->create(['external_id' => 'ext-font-1', 'note' => 'brand font']);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		$d = $r->get_data();
		self::assertSame('inter', $d['key']);
		self::assertSame('--trl-font-inter', $d['css_variable']);
		self::assertSame('Inter · ' . $d['id'], $d['title']);
		self::assertSame('"1"', $r->get_headers()['ETag']);
		[$var, $italic] = $d['payload']['faces'];
		// variable font: weight range from the wght axis, facts from the file
		self::assertSame('100 900', $var['weight']);
		self::assertTrue($var['variable']);
		self::assertSame('woff', $var['format']);
		self::assertSame('Inter-Var.woff', $var['original_name']);
		self::assertSame('100-900-normal', $var['id']);
		self::assertSame('400-italic', $italic['id']);
		self::assertSame(['system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'Arial', 'sans-serif'], $d['payload']['fallback']);
		self::assertSame('swap', $d['payload']['display']);
		foreach ($d['faces'] as $f) {
			self::assertTrue($f['file_exists']);
			self::assertFileExists($this->uploads . substr($f['url'], strlen('/wp-content/uploads')));
		}
		self::assertStringContainsString('@font-face{font-family:"Inter";src:url("/wp-content/uploads/trl-fonts/prj_test/', $d['css']);
		// through the resource store, with the note
		$call = $this->resources->calls[0];
		self::assertSame(['create', 'font', 'ext-font-1', 'brand font'], [$call[0], $call[1]['type'], $call[1]['external_id'], $call[3]]);
		// by-external and get
		self::assertSame($d['id'], $this->dispatch('GET', '/fonts/by-external/ext-font-1')->get_data()['id']);
		self::assertSame($d['id'], $this->dispatch('GET', '/fonts/' . $d['id'])->get_data()['id']);
		$list = $this->dispatch('GET', '/fonts', [], ['project' => 'prj_test', 'search' => 'inter']);
		self::assertSame('1', (string) $list->get_headers()['X-WP-Total']);
	}

	public function testDryRunWritesNothing(): void
	{
		$r = $this->dispatch('POST', '/fonts', [], ['dry_run' => '1'], ['project_id' => 'prj_test', 'family' => 'Lora', 'faces' => [['data' => base64_encode(self::woff())]]]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertSame([], $this->resources->items);
		self::assertDirectoryDoesNotExist($this->uploads . '/trl-fonts');
	}

	public function testInvalidUploads(): void
	{
		$cases = [
			'not a font' => [['data' => base64_encode('<svg onload=alert(1)>')], 'trl_font_invalid', '/faces/0/data'],
			'ttf' => [['data' => base64_encode("\x00\x01\x00\x00" . str_repeat("\0", 64))], 'trl_font_invalid', '/faces/0/data'],
			'bad base64' => [['data' => '***'], 'trl_validation_failed', '/faces/0/data'],
			'unknown file' => [['file' => str_repeat('b', 64)], 'trl_font_file_missing', '/faces/0/file'],
			'bad weight' => [['data' => base64_encode(self::woff()), 'weight' => 'heavy'], 'trl_validation_failed', '/faces/0/weight'],
			'bad range' => [['data' => base64_encode(self::woff()), 'unicode_range' => 'U+00;}'], 'trl_validation_failed', '/faces/0/unicode_range'],
			'unknown field' => [['data' => base64_encode(self::woff()), 'src' => 'https://evil.example/x.woff2'], 'trl_validation_failed', '/faces/0/src'],
		];
		foreach ($cases as $name => [$face, $code, $path]) {
			$r = $this->dispatch('POST', '/fonts', [], [], ['project_id' => 'prj_test', 'family' => 'Lora', 'faces' => [$face]]);
			self::assertSame(422, $r->get_status(), $name);
			$errors = $r->get_data()['data']['errors'];
			self::assertSame($code, $errors[0]['code'], $name . ' ' . json_encode($errors));
			self::assertSame($path, $errors[0]['path'], $name);
		}
		$bad = $this->dispatch('POST', '/fonts', [], [], ['project_id' => 'prj_test', 'family' => 'serif', 'faces' => [['data' => base64_encode(self::woff())]]]);
		self::assertSame('/family', $bad->get_data()['data']['errors'][0]['path']);
		$this->c->get(Defaults::class)->apply(['style.font_max_bytes' => 1024]);
		$big = $this->dispatch('POST', '/fonts', [], [], ['project_id' => 'prj_test', 'family' => 'Big', 'faces' => [['data' => base64_encode(self::woff2(false, str_repeat('x', 2000)))]]]);
		self::assertSame(413, $big->get_status());
		self::assertSame('trl_font_too_large', $big->get_data()['data']['errors'][0]['code']);
		self::assertSame([], $this->resources->items);
	}

	public function testDuplicateKeyIsAConflict(): void
	{
		$this->create();
		$r = $this->create();
		self::assertSame(409, $r->get_status());
		self::assertSame('trl_conflict', $r->get_data()['code']);
	}

	public function testPatchAndAddFace(): void
	{
		$d = $this->create()->get_data();
		$r = $this->dispatch('PATCH', '/fonts/' . $d['id'], ['If-Match' => '"1"'], [], ['display' => 'optional', 'fallback_metrics' => ['local' => 'Arial', 'size_adjust' => '107%']]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertSame(2, $r->get_data()['revision']);
		self::assertSame('optional', $r->get_data()['payload']['display']);
		self::assertStringContainsString('"Inter Fallback"', $r->get_data()['css']);
		// JSON Patch: remove the italic face
		$r = $this->dispatch('PATCH', '/fonts/' . $d['id'], ['If-Match' => '"2"', 'Content-Type' => 'application/json-patch+json'], [], [['op' => 'remove', 'path' => '/faces/1']]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertCount(1, $r->get_data()['payload']['faces']);
		// add a face
		$r = $this->dispatch('POST', '/fonts/' . $d['id'] . '/faces', ['If-Match' => '"3"'], [], ['data' => base64_encode(self::woff2(false, 'bold')), 'weight' => 'bold']);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		self::assertSame(['100-900-normal', 'bold-normal'], array_column($r->get_data()['payload']['faces'], 'id'));
		// stale revision
		$r = $this->dispatch('PATCH', '/fonts/' . $d['id'], ['If-Match' => '"1"'], [], ['display' => 'swap']);
		self::assertSame(409, $r->get_status());
		$r = $this->dispatch('PATCH', '/fonts/' . $d['id'], [], [], ['display' => 'swap']);
		self::assertSame(428, $r->get_status());
	}

	public function testDeleteRefusedWhileUsedThenRemovesFiles(): void
	{
		$d = $this->create()->get_data();
		$id = $d['id'];
		$this->resources->deps[$id] = ['working' => [['landing_id' => 'lnd_a']], 'versions' => [], 'resources' => []];
		$r = $this->dispatch('DELETE', '/fonts/' . $id, ['If-Match' => '"1"', 'X-Agent-Confirm' => $id], ['id' => $id]);
		self::assertSame(409, $r->get_status());
		self::assertSame('trl_dependency_conflict', $r->get_data()['code']);

		unset($this->resources->deps[$id]);
		self::assertSame(400, $this->dispatch('DELETE', '/fonts/' . $id, ['If-Match' => '"1"'], ['id' => $id])->get_status());
		// one file is still referenced by an old version: kept
		$this->versionShas = [$d['payload']['faces'][1]['file']];
		add_action('trl_resource_deleted', fn (array $record) => $this->c->get(FontStore::class)->onDeleted($record));
		$r = $this->dispatch('DELETE', '/fonts/' . $id, ['If-Match' => '"1"', 'X-Agent-Confirm' => $id], ['id' => $id]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertTrue($r->get_data()['deleted']);
		self::assertFileDoesNotExist($this->uploads . substr($d['faces'][0]['url'], strlen('/wp-content/uploads')));
		self::assertFileExists($this->uploads . substr($d['faces'][1]['url'], strlen('/wp-content/uploads')));
	}

	public function testFilesRemovedOnlyAfterCommit(): void
	{
		$d = $this->create()->get_data();
		$record = $this->resources->get($d['id']);
		$file = $this->uploads . substr($d['faces'][0]['url'], strlen('/wp-content/uploads'));
		try {
			Tx::run(function () use ($record): void {
				$this->c->get(FontStore::class)->onDeleted($record);
				throw new \RuntimeException('rollback');
			});
		} catch (\RuntimeException) {
		}
		self::assertFileExists($file);
		Tx::run(fn () => $this->c->get(FontStore::class)->onDeleted($record));
		self::assertFileDoesNotExist($file);
	}

	public function testExportImportAndDuplicate(): void
	{
		$d = $this->create()->get_data();
		$export = $this->dispatch('GET', '/fonts/' . $d['id'] . '/export', [], ['inline' => '1'])->get_data();
		self::assertSame(1, $export['font_format']);
		self::assertCount(2, $export['files']);
		$imp = $this->dispatch('POST', '/fonts/import', [], [], ['project_id' => 'prj_two', 'bundle' => $export]);
		self::assertSame(201, $imp->get_status(), json_encode($imp->get_data()));
		self::assertSame('prj_two', $imp->get_data()['project_id']);
		self::assertFileExists($this->uploads . '/trl-fonts/prj_two/' . $d['payload']['faces'][0]['file'] . '.woff');
		$dup = $this->dispatch('POST', '/fonts/' . $d['id'] . '/duplicate', [], [], []);
		self::assertSame(201, $dup->get_status(), json_encode($dup->get_data()));
		self::assertSame('inter-copy', $dup->get_data()['key']);
	}

	public function testMultipartUpload(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'trl-font-');
		file_put_contents($tmp, self::woff2());
		$req = new class ('POST', '/ai-landing/v1/fonts') extends \WP_REST_Request {
			public array $files = [];

			public function get_file_params()
			{
				return $this->files;
			}
		};
		$req->files = ['file' => ['tmp_name' => $tmp, 'name' => 'Manrope.woff2', 'size' => filesize($tmp), 'error' => 0]];
		$req->set_body_params(['project_id' => 'prj_test', 'family' => 'Manrope', 'weight' => '200 800', 'preload' => '1', 'fallback' => 'system-ui, sans-serif']);
		$r = $this->dispatch('POST', '/fonts', [], [], null, $req);
		unlink($tmp);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		$face = $r->get_data()['payload']['faces'][0];
		self::assertSame(['200 800', true, 'Manrope.woff2'], [$face['weight'], $face['preload'], $face['original_name']]);
		self::assertSame(['system-ui', 'sans-serif'], $r->get_data()['payload']['fallback']);
	}

	public function testListAcrossProjects(): void
	{
		$this->create();
		$this->create(['project_id' => 'prj_two']);
		self::assertSame('2', (string) $this->dispatch('GET', '/fonts')->get_headers()['X-WP-Total']);
		self::assertSame('1', (string) $this->dispatch('GET', '/fonts', [], ['project' => 'prj_two'])->get_headers()['X-WP-Total']);
		self::assertSame(['search', ['type' => 'font', 'project_id' => 'prj_two'], null, 'created_at', 'desc'], end($this->resources->calls));
	}

	public function testUsage(): void
	{
		$d = $this->create()->get_data();
		$u = $this->dispatch('GET', '/fonts/' . $d['id'] . '/usage')->get_data();
		self::assertSame(['working' => [], 'versions' => [], 'resources' => []], ['working' => $u['working'], 'versions' => $u['versions'], 'resources' => $u['resources']]);
	}
}
