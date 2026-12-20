<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\Builder;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\DescribeTestCase;

/**
 * Real shapes of GET answers (as the handlers build them, with the values that were declared "null" before)
 * pass the response schemas of the installation; required query parameters are required in OpenAPI.
 */
#[CoversNothing]
final class ResponseSchemasTest extends DescribeTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadModules(self::allModules());
		$this->registerControllers();
	}

	private static function route(array $over = []): array
	{
		return $over + ['id' => 'rte_01', 'type' => 'live', 'path' => '/bike-rental/', 'display_path' => '/bike-rental/', 'url' => 'https://site.example/bike-rental/',
			'landing_id' => 'lnd_01', 'status_code' => 200, 'active' => true, 'origin' => null,
			'meta' => ['indexable' => true, 'expiry' => ['from' => null, 'to' => 1900000000, 'on_expire' => '410', 'replacement' => null, 'status' => 302], 'version_id' => 'ver_01'],
			'nginx_cache' => true, 'created_at' => '2026-12-20T00:00:00Z', 'updated_at' => '2026-12-20T00:00:00Z'];
	}

	private static function routes(): array
	{
		return ['live' => self::route(), 'working' => null, 'retired' => null,
			'previous' => [self::route(['id' => 'rte_02', 'type' => 'redirect', 'landing_id' => 'lnd_01', 'origin' => 'publish', 'target' => ['landing_id' => 'lnd_01'], 'target_url' => 'https://site.example/bike-rental/', 'revision' => 1, 'note' => null, 'meta' => null])],
			'final_url' => 'https://site.example/bike-rental/'];
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function answers(): iterable
	{
		$issue = ['level' => 'warning', 'code' => 'trl_x', 'message' => 'm', 'path' => null, 'entity_id' => null, 'blocking' => false];
		yield 'dependencies, published' => ['landing-dependencies', ['id' => 'lnd_01', 'title' => 'T · lnd_01', 'landing_id' => 'lnd_01', 'revision' => 3,
			'working' => ['resources' => [], 'fonts' => [], 'media' => [], 'landings' => []],
			'published' => ['version_id' => 'ver_01', 'dependencies' => [['type' => 'resource', 'id' => 'res_01', 'revision' => 2, 'context' => '/uses']]],
			'changed_since_published' => [], 'dependents' => ['working' => [], 'published' => []], 'issues' => ['errors' => [], 'warnings' => [], 'info' => []]]];
		yield 'diagnostics, published' => ['landing-diagnostics', ['landing_id' => 'lnd_01',
			'stored' => ['revision' => 3, 'status' => 'published', 'published_version_id' => 'ver_01', 'updated_at' => '2026-12-20T00:00:00Z', 'document_sha256' => 'abc'],
			'computed' => ['next_boundary' => '2027-01-01T00:00:00Z', 'dependencies' => 2, 'client_modules' => ['events'], 'head_tags' => 9, 'jsonld_blocks' => 1, 'css_bytes' => 100, 'validation' => ['errors' => 0, 'warnings' => 0, 'info' => 0, 'items' => ['errors' => [], 'warnings' => [], 'info' => []]], 'blocking' => false],
			'server_html' => ['working' => ['sha256' => 'a', 'bytes' => 1], 'published' => ['version_id' => 'ver_01', 'render_cache' => 'stored', 'variants' => [['variant' => 'v', 'hash' => 'h', 'envelope' => [], 'created_at' => '2026-12-20T00:00:00Z']], 'same_as_fresh_render' => true, 'sha256' => 'a', 'bytes' => 1]],
			'routes' => self::routes(),
			'public_html' => ['url' => 'https://site.example/bike-rental/', 'fetched' => 'http://127.0.0.1/bike-rental/', 'status' => 200, 'headers' => ['x-fastcgi-cache' => 'HIT'], 'same_as_server' => true, 'diff' => [], 'sha256' => 'a', 'bytes' => 1],
			'browser' => ['url' => 'https://site.example/bike-rental/', 'debug_url' => 'https://site.example/bike-rental/?trl_debug=1', 'expect' => ['title' => 'T', 'html_lang' => 'ru', 'body' => 'body.trl-page', 'top_nodes' => ['.trl-n-a'], 'client_modules' => ['events'], 'config' => 'script#trl-config[type="application/json"]', 'events' => [], 'debug_log' => 'x', 'console_errors' => 0]]]];
		yield 'diagnostics, draft' => ['landing-diagnostics', ['landing_id' => 'lnd_01', 'stored' => ['revision' => 1, 'status' => 'draft', 'published_version_id' => null, 'updated_at' => null, 'document_sha256' => 'a'],
			'computed' => ['next_boundary' => null, 'dependencies' => 0, 'client_modules' => [], 'head_tags' => 3, 'jsonld_blocks' => 0, 'css_bytes' => 0, 'validation' => ['errors' => 0, 'warnings' => 0, 'info' => 0, 'items' => new \stdClass()], 'blocking' => false],
			'server_html' => ['working' => ['sha256' => 'a', 'bytes' => 1]], 'routes' => ['live' => null, 'working' => self::route(['type' => 'working', 'status_code' => 404, 'meta' => null]), 'retired' => null, 'previous' => [], 'final_url' => null],
			'public_html' => null,
			'browser' => ['url' => null, 'debug_url' => null, 'expect' => ['title' => null, 'html_lang' => 'ru', 'body' => 'b', 'top_nodes' => [], 'client_modules' => [], 'config' => null, 'events' => [], 'debug_log' => 'x', 'console_errors' => 0], 'note' => 'Not published']]];
		foreach (['[]' => [], 'number' => 3, 'object' => ['a' => 1], 'null' => null, 'truncated' => ['$truncated' => true, 'bytes' => 9]] as $k => $old) {
			yield "log diff old {$k}" => ['log-entry', ['id' => '1', 'at' => '2026-12-20T00:00:00Z', 'actor' => 1, 'actor_login' => 'agent', 'actor_ext' => 'ext', 'action' => 'update', 'entity_type' => 'landing', 'entity_id' => 'lnd_01',
				'revision_before' => 1, 'revision_after' => 2, 'summary' => 's', 'note' => null, 'diff' => [['op' => 'replace', 'path' => '/x', 'old' => $old, 'value' => ['b']]], 'request_id' => null]];
		}
		yield 'html' => ['landing-html', ['landing_id' => 'lnd_01', 'version' => 'working', 'mode' => 'api', 'bytes' => 1, 'sha256' => 'a', 'headers' => ['X-Robots-Tag' => 'noindex'], 'issues' => [$issue], 'html' => '<!DOCTYPE html>']];
		yield 'url' => ['landing-url', ['landing_id' => 'lnd_01', 'status' => 'published', 'url' => 'https://site.example/bike-rental/', 'final_url' => 'https://site.example/bike-rental/', 'routes' => self::routes()]];
		yield 'component root' => ['component-node', ['id' => 'root', 'type' => 'page', 'parent' => null, 'order' => null, 'depth' => 0, 'path' => [], 'subtree' => [['id' => 'a']], 'title' => 'root · lnd_01', 'landing_id' => 'lnd_01', 'revision' => 2]];
		yield 'media check, http' => ['media-check', ['id' => 7, 'ok' => true, 'served' => true, 'problems' => [], 'file' => ['path' => '2026/12/a.png', 'exists' => true, 'readable' => true, 'bytes' => 10, 'sha256_matches' => null],
			'url' => ['url' => 'https://site.example/a.png', 'checked' => true, 'ok' => true, 'status' => 200, 'content_type' => 'image/png', 'elapsed_ms' => 12, 'error' => null],
			'sizes' => ['total' => 1, 'missing' => []], 'original_image' => ['exists' => true], 'derivatives' => ['total' => 0, 'ready' => 0, 'missing' => 0, 'pending' => 0, 'failed' => 0, 'stale' => 0], 'checked_at' => '2026-12-20T00:00:00Z']];
		yield 'media check, ?http=0' => ['media-check', ['id' => 7, 'ok' => true, 'served' => null, 'problems' => [], 'file' => ['path' => 'a', 'exists' => false, 'readable' => false, 'bytes' => null, 'sha256_matches' => null],
			'url' => ['url' => 'u', 'checked' => false, 'ok' => null, 'status' => null, 'content_type' => null, 'elapsed_ms' => null, 'error' => null],
			'sizes' => ['total' => 0, 'missing' => []], 'original_image' => null, 'derivatives' => ['total' => 0, 'ready' => 0, 'missing' => 0, 'pending' => 0, 'failed' => 0, 'stale' => 0], 'checked_at' => '2026-12-20T00:00:00Z']];
		yield 'published' => ['published-item', ['landing_id' => 'lnd_01', 'project_id' => 'prj_01', 'url' => 'https://site.example/bike-rental/', 'title' => 'T', 'description' => null, 'lang' => 'ru', 'groups' => ['g'], 'lastmod' => '2026-12-20T00:00:00Z', 'image' => 'https://site.example/wp-content/uploads/a.jpg']];
		yield 'route with owner' => ['route', self::route()];
		yield 'route without owner' => ['route', self::route(['type' => 'gone', 'landing_id' => null, 'origin' => 'release', 'status_code' => 410, 'replacement' => ['path' => '/x/'], 'replacement_url' => 'https://site.example/x/', 'revision' => 2, 'note' => 'Landing deleted.', 'meta' => null])];
		yield 'route conflicts' => ['route-conflicts', ['conflicts' => [['route' => self::route(), 'reason' => 'post']], 'detected' => []]];
		$warning = ['code' => 'trl_lifecycle_import_invalid', 'message' => 'm', 'entity_id' => null, 'path' => '/generator/site', 'reason' => 'source_site_urls', 'allowed' => null, 'retryable' => false, 'paths' => ['/landings/0/document/seo/canonical']];
		yield 'import plan' => ['import-plan', ['dry_run' => true, 'compatible' => true, 'scope' => 'landing', 'project_id' => 'prj_01', 'create_project' => false, 'source_project_id' => 'prj_02', 'overwrite' => false,
			'landings' => [['source_id' => 'lnd_01', 'name' => 'T', 'external_id' => null, 'action' => 'overwrite', 'target_id' => 'lnd_05', 'drop_route' => false]], 'resources' => [], 'templates' => 0, 'media' => [],
			'conflicts' => [], 'warnings' => [$warning]]];
		yield 'import started' => ['import-accepted', ['id' => 'job_01', 'title' => 'Import · job_01', 'import_id' => 'imp_01', 'job' => ['id' => 'job_01', 'type' => 'lifecycle.import', 'status' => 'done', 'result' => ['import_id' => 'imp_01', 'project_id' => 'prj_01', 'map' => ['landing' => ['lnd_01' => 'lnd_05']], 'landings' => ['lnd_05'], 'warnings' => [$warning]]]]];
	}

	/** @return iterable<string, array{string, mixed}> answers whose fields were declared "null" (C5): the non-empty forms */
	public static function moreAnswers(): iterable
	{
		$job = ['id' => 'job_01', 'type' => 'media.usage-scan', 'status' => 'queued', 'progress' => ['done' => 0, 'total' => 1]];
		yield 'preview link' => ['preview-link', ['id' => 'tok_01', 'landing_id' => 'lnd_01', 'version_id' => 'ver_01', 'status' => 'active', 'expires_at' => '2026-12-21T00:00:00Z', 'revoked_at' => null, 'created_at' => '2026-12-20T00:00:00Z', 'created_by' => 1, 'note' => 'for the owner', 'title' => 't']];
		yield 'publish' => ['publish-result', ['id' => 'lnd_01', 'title' => 'T', 'landing_id' => 'lnd_01', 'action' => 'publish', 'status' => 'published', 'revision' => 3,
			'version' => ['id' => 'ver_02', 'number' => 2, 'checksum' => 'c', 'note' => 'n', 'created_at' => '2026-12-20T00:00:00Z', 'created' => true],
			'previous_version_id' => 'ver_01', 'url' => 'https://site.example/bike-rental/', 'route' => self::route(),
			'previous_route' => self::route(['id' => 'rte_02', 'type' => 'redirect', 'origin' => 'publish', 'target' => ['landing_id' => 'lnd_01'], 'target_url' => 'https://site.example/bike-rental/', 'revision' => 1, 'note' => 'moved', 'meta' => null]),
			'published_version_id' => 'ver_01']];
		yield 'publish dry run' => ['publish-result', ['id' => 'lnd_01', 'title' => 'T', 'landing_id' => 'lnd_01', 'publishable' => true, 'source' => 'working', 'revision' => 3, 'version' => ['id' => null, 'created' => true, 'checksum' => 'c'], 'url' => null, 'published_version_id' => 'ver_01', 'dry_run' => true]];
		yield 'unpublish' => ['unpublish-result', ['id' => 'lnd_01', 'title' => 'T', 'landing_id' => 'lnd_01', 'action' => 'unpublish', 'status' => 'unpublished', 'behavior' => 'redirect', 'target' => ['path' => '/visa/'], 'previous_version_id' => 'ver_01', 'url' => 'https://site.example/bike-rental/',
			'route' => self::route(['type' => 'redirect', 'origin' => 'unpublish', 'status_code' => 301, 'target' => ['path' => '/visa/'], 'target_url' => 'https://site.example/visa/', 'revision' => 1, 'note' => 'n', 'meta' => null])]];
		yield 'deleted route' => ['deleted', ['id' => 'rte_01', 'title' => '/x/ · rte_01', 'deleted' => true, 'route' => self::route(['type' => 'gone', 'landing_id' => 'lnd_01', 'origin' => 'release', 'replacement' => ['landing_id' => 'lnd_02'], 'replacement_url' => 'https://site.example/y/', 'revision' => 2, 'note' => 'n', 'meta' => null])]];
		yield 'import session' => ['import-session', ['id' => 'imp_01', 'title' => 't', 'status' => 'receiving', 'scope' => 'landing', 'parts_expected' => 2, 'parts_received' => [1], 'bytes' => 10, 'sha256' => str_repeat('a', 64), 'job_id' => null, 'note' => null]];
		yield 'media usage' => ['media-usage', ['id' => 7, 'title' => 't', 'owned' => true, 'builder' => ['working' => [], 'published' => [], 'old_versions' => []],
			'site' => ['featured_image' => [], 'postmeta' => [], 'termmeta' => [], 'options' => [], 'posts_content' => ['checked' => true, 'scope' => 'modified_since_upload', 'found' => [], 'scanned_at' => '2026-12-20T00:00:00Z', 'reason' => '3 posts were modified after the upload', 'posts_checked' => 3], 'attached_to' => 42, 'in_use' => false, 'complete' => false],
			'in_use' => false, 'deletable' => false, 'replaceable' => false, 'scan_job' => $job]];
		yield 'media derivatives' => ['media-derivatives-result', ['id' => 7, 'title' => 't', 'derivatives' => [], 'ready' => 0, 'pending' => 2, 'job' => $job, 'dry_run' => false]];
		yield 'lang group' => ['lang-group', ['id' => 'lgr_01', 'title' => 't', 'project_id' => 'prj_01', 'external_id' => null, 'key' => 'visa', 'name' => 'Visa']];
		yield 'lang alternates' => ['lang-alternates', ['landing_id' => 'lnd_01', 'indexable_only' => true, 'alternates' => [['landing_id' => 'lnd_01', 'lang' => 'en', 'region' => 'TH', 'hreflang' => 'en-TH', 'url' => 'https://site.example/en/', 'x_default' => false, 'current' => true, 'indexable' => true]]]];
		yield 'link map' => ['link-map', ['project_id' => 'prj_01', 'landings' => [], 'edges' => [], 'truncated' => false]];
		yield 'link report' => ['link-report', ['project_id' => 'prj_01', 'scope' => 'broken', 'total' => 0, 'items' => [], 'truncated' => false]];
		yield 'landing links' => ['landing-links', ['landing_id' => 'lnd_01', 'incoming' => [], 'outgoing' => [], 'working' => [], 'parent' => 'lnd_00', 'groups' => [], 'breadcrumbs' => [['name' => 'Home', 'landing_id' => 'lnd_00']]]];
		yield 'api index' => ['api-index', ['db' => ['version' => 0, 'expected' => 1, 'migration_error' => '2026-12-20 00:00:00 UTC: database migration failed (trl_internal)']]];
		yield 'computed version' => ['landing-computed', ['id' => 'lnd_01', 'title' => 't', 'landing_id' => 'lnd_01', 'revision' => 3, 'version_id' => 'ver_01', 'mode' => 'version',
			'resolve' => ['mode' => 'version', 'now' => '2026-12-20T00:00:00Z', 'next_boundary' => '2027-01-01T00:00:00Z', 'expiry' => ['state' => 'active'], 'validity' => [], 'hidden_nodes' => ['n1' => ['reason' => 'hidden_value', 'path' => '/x']], 'pins' => ['res_01' => 2], 'resources' => ['res_01' => ['type' => 'variables', 'revision' => 2]], 'fixed' => []],
			'next_boundary' => '2027-01-01T00:00:00Z', 'dependencies' => [], 'blocking' => false]];
		yield 'indexing status' => ['indexing-status', ['last' => ['id' => '5', 'at' => '2026-12-20 00:00:00', 'action' => 'seo.notify', 'status' => 'ok', 'reason' => null, 'hook' => 'post_added', 'url' => 'https://site.example/bike-rental/', 'engines' => [], 'summary' => 's'],
			'items' => [['id' => '5', 'at' => '2026-12-20 00:00:00', 'action' => 'seo.notify', 'status' => 'ok', 'reason' => null, 'hook' => 'post_updated', 'url' => 'https://site.example/bike-rental/', 'engines' => [], 'summary' => 's']]]];
		yield 'indexing status, nothing yet' => ['indexing-status', ['last' => null, 'items' => []]];
		yield 'integrations' => ['landing-integrations', ['landing_id' => 'lnd_01', 'analytics' => true, 'inherit' => true, 'disabled' => [], 'connections' => [], 'events' => [], 'issues' => [],
			'client' => ['connections' => [['id' => 'ga', 'provider' => 'ga4']], 'events' => [], 'nodes' => ['n1' => 'Hero'], 'idle_ms' => 2000]]];
	}

	#[DataProvider('moreAnswers')]
	public function testOtherAnswersPassTheirSchemas(string $schema, array $answer): void
	{
		$this->testAnswerPassesItsSchema($schema, $answer);
	}

	public function testNoResponseSchemaDeclaresAFieldAsOnlyNull(): void
	{
		$reg = $this->c->get(SchemaRegistry::class);
		$bad = [];
		$walk = static function (mixed $node, string $at) use (&$walk, &$bad): void {
			if (!is_array($node)) {
				return;
			}
			if (($node['type'] ?? null) === 'null' && !preg_match('#/(oneOf|anyOf)/\d+$#', $at)) {
				$bad[] = $at;
			}
			foreach ($node as $k => $v) {
				$walk($v, $at . '/' . $k);
			}
		};
		foreach ($reg->names() as $name) {
			$walk($reg->get($name), $name);
		}
		self::assertSame([], $bad, 'a type taken from an empty example: give the real type ("string|null"…)');
	}

	#[DataProvider('answers')]
	public function testAnswerPassesItsSchema(string $schema, array $answer): void
	{
		$data = json_decode((string) json_encode($answer), false);
		$errors = $this->c->get(SchemaRegistry::class)->validate($schema, $data);
		self::assertSame([], $errors, json_encode($errors, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	public function testOpenApiOperationsDeclareTheRealShapes(): void
	{
		$doc = self::json($this->c->get(Builder::class)->build());
		$conflicts = $doc['paths']['/routes/conflicts']['get'];
		self::assertSame(['$ref' => '#/components/schemas/route-conflicts'], $conflicts['responses']['200']['content']['application/json']['schema'], 'one object {conflicts, detected}, not a list');
		self::assertContains('page', array_column($conflicts['parameters'], 'name'));
		$required = [];
		foreach (['/indexing/status' => 'landing', '/lang-groups/alternates' => 'landing_id', '/routes/check' => 'path', '/sitemap/check' => 'url'] as $path => $name) {
			foreach ($doc['paths'][$path]['get']['parameters'] as $p) {
				if (($p['name'] ?? null) === $name && ($p['in'] ?? null) === 'query') {
					$required[$path] = $p['required'];
					self::assertArrayNotHasKey('required', $p['schema'], "{$path}: no \"required\" left inside the schema");
				}
			}
		}
		self::assertSame(['/indexing/status' => true, '/lang-groups/alternates' => true, '/routes/check' => true, '/sitemap/check' => true], $required);
	}
}
