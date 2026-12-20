<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use AsiaDevTeam\LandingBuilder\Actions\ActionsModule;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Contracts\FontStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\BundleData;
use AsiaDevTeam\LandingBuilder\Lifecycle\Bundle\Exporter;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\FakeMedia;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\FakeResources;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;

final class BundleTest extends LifecycleTestCase
{
	private FakeMedia $media;

	private string $file = '';

	protected function setUp(): void
	{
		parent::setUp();
		$this->media = new FakeMedia();
		// as MediaService::attachment(): the top-level title is "<name> · <id>", the attachment's own fields are in "fields"
		$this->media->items[12] = ['id' => 12, 'title' => 'hero.jpg · 12', 'url' => 'http://example.test/wp-content/uploads/hero.jpg', 'mime' => 'image/jpeg', 'width' => 800, 'height' => 600,
			'fields' => ['alt' => 'Hero', 'title' => 'Hero title', 'caption' => 'Hero caption', 'description' => '']];
		$this->file = (string) tempnam(sys_get_temp_dir(), 'trl-media-');
		file_put_contents($this->file, 'jpeg bytes of the hero');
		$GLOBALS['trl_test_attached_files'] = [12 => $this->file];
		$this->c->instance(MediaServiceInterface::class, $this->media);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['trl_test_attached_files'], $GLOBALS['trl_test_remote'], $GLOBALS['trl_test_remote_log']);
		if ($this->file !== '' && is_file($this->file)) {
			unlink($this->file);
		}
		parent::tearDown();
	}

	public function testRedactAndRemap(): void
	{
		$removed = [];
		$in = ['public_id' => 'G-1', 'api_secret' => 'x', 'nested' => ['access_token' => 'y', 'tokens' => ['a'], 'stripe_secret_key' => 'z', 'apiSecret' => 'z', 'clientSecret' => 'z', 'credentials' => ['u' => 1], 'webhook-token' => 'w']];
		$out = BundleData::redact($in, '/p', $removed);
		self::assertSame(['public_id' => 'G-1', 'nested' => ['tokens' => ['a']]], $out);
		self::assertCount(7, $removed);

		$doc = ['uses' => ['resources' => ['res_old' => ['revision' => 2]]], 'links' => ['parent' => 'lnd_old'], 'tree' => ['nodes' => ['img' => ['content' => ['image' => ['attachment' => 12, 'sources' => [['attachment' => '13']]]]]]]];
		$mapped = BundleData::remap($doc, ['res_old' => 'res_new', 'lnd_old' => 'lnd_new'], ['12' => 99, '13' => 98]);
		self::assertArrayHasKey('res_new', $mapped['uses']['resources']);
		self::assertSame('lnd_new', $mapped['links']['parent']);
		self::assertSame(99, $mapped['tree']['nodes']['img']['content']['image']['attachment']);
		self::assertSame(98, $mapped['tree']['nodes']['img']['content']['image']['sources'][0]['attachment']);
		self::assertSame([12, 13], BundleData::attachments($doc));

		$dropped = [];
		$partial = BundleData::remap($doc, [], ['12' => 99], $dropped);
		self::assertSame([], $partial['tree']['nodes']['img']['content']['image']['sources'], 'the unmapped reference is removed');
		self::assertSame(['/tree/nodes/img/content/image/sources/0'], $dropped);
	}

	private function source(): void
	{
		$this->resources->add(['id' => 'res_design', 'type' => 'design', 'key' => 'brand', 'revision' => 3, 'payload' => ['tokens' => ['color' => '#f00']]]);
		$this->resources->add(['id' => 'res_ga', 'type' => 'integration', 'key' => 'ga', 'external_id' => 'ext-ga', 'payload' => ['public_id' => 'G-1', 'api_secret' => 'never']]);
		$this->landings->add('lnd_src', self::doc('/promo/', [
			'uses' => ['resources' => ['res_design' => [], 'res_ga' => []]],
			'tree' => ['root' => 'root', 'nodes' => ['root' => ['id' => 'root', 'type' => 'section', 'content' => ['image' => ['attachment' => 12]]]]],
			'integrations' => ['connections' => [['id' => 'c1', 'client_secret' => 'nope']]],
		]), ['external_id' => 'ext-landing', 'name' => 'Promo']);
		$this->resources->add(['id' => 'res_lang', 'type' => 'lang_group', 'key' => 'promo', 'payload' => ['members' => [['landing_id' => 'lnd_src', 'lang' => 'ru'], ['landing_id' => 'lnd_elsewhere', 'lang' => 'en']]]]);
	}

	public function testExportOfALanding(): void
	{
		$this->source();
		$b = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		self::assertSame(1, $b['bundle_format']);
		self::assertSame('landing', $b['scope']);
		self::assertSame('lnd_src', $b['landings'][0]['id']);
		self::assertEqualsCanonicalizing(['res_design', 'res_ga', 'res_lang'], array_column($b['resources'], 'id'));
		$json = (string) json_encode($b);
		self::assertStringNotContainsString('never', $json);
		self::assertStringNotContainsString('nope', $json);
		self::assertContains('/resources/1/payload/api_secret', $b['redacted']);
		self::assertSame(12, $b['media'][0]['id']);
		self::assertSame(hash('sha256', 'jpeg bytes of the hero'), $b['media'][0]['sha256']);
		self::assertArrayNotHasKey('_path', $b['media'][0]);
		self::assertContains(['from_type' => 'landing', 'from_id' => 'lnd_src', 'to_type' => 'resource', 'to_id' => 'res_design', 'to_revision' => 3, 'context' => '/uses/resources'], $b['dependencies']);
	}

	public function testRootRelativeFontUrlBecomesAbsoluteAndLocal(): void
	{
		// font files are addressed root-relative ("/wp-content/uploads/trl-fonts/…"): the bundle gets an absolute URL
		// another site can download, and inline_media finds the local file to embed
		$dir = sys_get_temp_dir() . '/trl-uploads-' . bin2hex(random_bytes(4));
		mkdir($dir . '/trl-fonts/prj_x', 0777, true);
		file_put_contents($dir . '/trl-fonts/prj_x/f.woff2', 'wOF2 font bytes');
		$saved = $GLOBALS['trl_test_wp']['uploads'] ?? null;
		$GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $dir, 'baseurl' => 'https://example.test:8081/wp-content/uploads'];
		try {
			$abs = Exporter::absoluteUrl('/wp-content/uploads/trl-fonts/prj_x/f.woff2');
			self::assertSame('https://example.test:8081/wp-content/uploads/trl-fonts/prj_x/f.woff2', $abs);
			self::assertSame(realpath($dir . '/trl-fonts/prj_x/f.woff2'), Exporter::localPath($abs));
			self::assertNull(Exporter::localPath('/wp-content/uploads/trl-fonts/prj_x/f.woff2'));
			self::assertSame('https://cdn.test/f.woff2', Exporter::absoluteUrl('https://cdn.test/f.woff2'));
			self::assertSame('//cdn.test/f.woff2', Exporter::absoluteUrl('//cdn.test/f.woff2'));
		} finally {
			$GLOBALS['trl_test_wp']['uploads'] = $saved;
			unlink($dir . '/trl-fonts/prj_x/f.woff2');
			rmdir($dir . '/trl-fonts/prj_x');
			rmdir($dir . '/trl-fonts');
			rmdir($dir);
		}
	}

	private function finish(string $jobId, bool $retries = false): array
	{
		$total = $this->c->get(Jobs::class)->get($jobId)['progress']['total'];
		for ($i = 0; $i < 40; $i++) {
			$job = $this->c->get(Jobs::class)->step($jobId);
			// progress counts every step the job runs: done never passes total, the planned total holds when
			// nothing is retried, a finished import is complete
			self::assertLessThanOrEqual($job['progress']['total'], $job['progress']['done'], (string) json_encode($job['progress']));
			if (!$retries) {
				self::assertSame($total, $job['progress']['total']);
			}
			if (!in_array($job['status'], ['queued', 'running'], true)) {
				if ($job['status'] === 'done') {
					self::assertSame($job['progress']['total'], $job['progress']['done']);
				}
				return $job;
			}
		}
		self::fail('job did not finish');
	}

	public function testImportIntoAnotherProjectAsDraftsWithNewIds(): void
	{
		$this->source();
		$bundle = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$this->routes->live['lnd_src'] = '/promo/';
		$this->routes->taken = ['/promo/'];

		$plan = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bundle, 'project_id' => 'prj_copy'])->get_data();
		self::assertSame('external_id_exists', $plan['conflicts'][0]['reason']);
		self::assertSame(['action' => 'reuse', 'target_id' => 12], array_intersect_key($plan['media'][0], ['action' => 1, 'target_id' => 1]), 'same site, same SHA-256');

		$refused = $this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_copy']);
		self::assertSame('trl_lifecycle_import_conflict', self::code($refused));
		self::assertSame([], $this->table('imports'), 'a conflict stores no session');

		$res = $this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_copy', 'overrides' => ['lnd_src' => ['external_id' => null, 'name' => 'Copy']]]);
		self::assertSame(202, $res->get_status(), (string) json_encode($res->get_data()));
		$job = $this->finish($res->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		$newId = $job['result']['map']['landing']['lnd_src'];
		$new = $this->landings->get($newId);
		self::assertSame('prj_copy', $new['project_id']);
		self::assertSame('Copy', $new['name']);
		self::assertSame('draft', $new['status']);
		self::assertNull($new['external_id']);
		self::assertArrayNotHasKey('path', $new['document']['route'], 'the taken path is dropped');
		$designCopy = $job['result']['map']['resource']['res_design'];
		self::assertNotSame('res_design', $designCopy);
		self::assertArrayHasKey($designCopy, $new['document']['uses']['resources']);
		self::assertSame('prj_copy', $this->resources->get($designCopy)['project_id']);
		self::assertSame(12, $new['document']['tree']['nodes']['root']['content']['image']['attachment']);
		self::assertSame([[12, 'prj_copy']], $this->media->bound, 'the reused attachment is bound to the target project');
		$group = $this->resources->get($job['result']['map']['resource']['res_lang']);
		self::assertSame([['landing_id' => $newId, 'lang' => 'ru']], $group['payload']['members']);
		self::assertNull($this->resources->get($job['result']['map']['resource']['res_ga'])['external_id']);
		$session = $this->dispatch('GET', '/imports/' . $job['params']['import_id'])->get_data();
		self::assertSame('done', $session['status']);
		self::assertSame($newId, $session['map']['landing']['lnd_src']);
		self::assertSame([], array_filter($this->table('import_items'), static fn (array $r): bool => $r['kind'] !== 'map'), 'parts are removed after done');
	}

	public function testMediaOfAnotherSiteIsReusedBySha256OrDroppedWithAWarning(): void
	{
		$this->source();
		$bundle = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$bundle['generator']['site'] = 'https://other.example/';
		$bundle['landings'][0]['external_id'] = null;
		$this->media->bySha[hash('sha256', 'jpeg bytes of the hero')] = 77;
		$plan = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bundle, 'project_id' => 'prj_copy'])->get_data();
		self::assertSame(77, $plan['media'][0]['target_id'], 'another site: found by SHA-256, not by id');

		$this->media->bySha = [];
		$bundle['media'][0]['url'] = null;
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		$new = $this->landings->get($job['result']['map']['landing']['lnd_src']);
		self::assertArrayNotHasKey('image', $new['document']['tree']['nodes']['root']['content'], 'the reference to a media file that was not imported is removed');
		self::assertContains('media_ref_dropped', array_column($job['result']['warnings'], 'reason'));
	}

	public function testPinnedRevisionsAreRecreatedAndRepinned(): void
	{
		$this->source();
		$doc = $this->landings->get('lnd_src')['document'];
		$doc['uses']['resources']['res_design'] = ['revision' => 2];
		$this->landings->rows['lnd_src']['document'] = $doc;
		$this->landings->rows['lnd_src']['external_id'] = null;
		$bundle = $this->dispatch('GET', '/projects/prj_test/export')->get_data();
		$bundle['resource_revisions'][] = ['id' => 'res_design', 'revision' => 2, 'payload' => ['tokens' => ['color' => '#0f0']]];
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		$copy = $job['result']['map']['resource']['res_design'];
		$new = $this->landings->get($job['result']['map']['landing']['lnd_src']);
		self::assertSame(['revision' => (int) $job['result']['map']['revision']['res_design@2']], $new['document']['uses']['resources'][$copy]);
		self::assertSame(['tokens' => ['color' => '#f00']], $this->resources->get($copy)['payload'], 'the current content is the latest revision');
		self::assertSame(2, $this->resources->get($copy)['revision']);
	}

	public function testOverwriteOnlyInTheTargetProject(): void
	{
		$this->source();
		$bundle = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$bundle['landings'][0]['document']['meta']['name'] = 'Restored';
		$other = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bundle, 'project_id' => 'prj_other', 'overwrite' => true])->get_data();
		self::assertSame('external_id_exists', $other['conflicts'][0]['reason'], 'a landing of another project is never overwritten');

		$res = $this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_test', 'overwrite' => true]);
		$job = $this->finish($res->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertSame('lnd_src', $job['result']['map']['landing']['lnd_src']);
		self::assertSame('Restored', $this->landings->get('lnd_src')['document']['meta']['name']);
		self::assertSame('res_design', $job['result']['map']['resource']['res_design'], 'the same resource in the same project is reused');
	}

	public function testBundleInPartsAndCompatibility(): void
	{
		$this->source();
		$json = (string) json_encode($this->dispatch('GET', '/landings/lnd_src/export')->get_data());
		$half = intdiv(strlen($json), 2);
		$imp = $this->dispatch('POST', '/imports', [], [], ['parts' => 2, 'sha256' => strtoupper(hash('sha256', $json))])->get_data();
		$this->dispatch('PUT', "/imports/{$imp['id']}/parts/1", [], [], ['data' => base64_encode(substr($json, 0, $half))]);
		$again = $this->dispatch('PUT', "/imports/{$imp['id']}/parts/1", [], [], ['data' => base64_encode(substr($json, 0, $half))])->get_data();
		self::assertSame($half, $again['bytes'], 'a repeated part is counted once');
		self::assertSame('trl_validation_failed', self::code($this->dispatch('PUT', "/imports/{$imp['id']}/parts/3", [], [], ['data' => base64_encode('x')])));
		$early = $this->dispatch('POST', "/imports/{$imp['id']}/run", [], [], ['project_id' => 'prj_copy']);
		self::assertSame('trl_lifecycle_import_incomplete', self::code($early));
		self::assertSame([2], $early->get_data()['data']['errors'][0]['allowed']);
		$this->dispatch('PUT', "/imports/{$imp['id']}/parts/2", [], [], ['data' => base64_encode(substr($json, $half))]);
		self::assertSame([1, 2], $this->dispatch('GET', "/imports/{$imp['id']}")->get_data()['parts_received']);
		$plan = $this->dispatch('POST', "/imports/{$imp['id']}/run", [], ['dry_run' => '1'], ['project_id' => 'prj_copy', 'overrides' => ['lnd_src' => ['external_id' => null]]])->get_data();
		self::assertSame([], $plan['conflicts']);
		self::assertSame('trl_validation_failed', self::code($this->dispatch('POST', "/imports/{$imp['id']}/run", [], [], ['project_id' => 'prj_copy', 'overrides' => ['lnd_src' => ['name' => 5]]])), 'options are checked before the job');
		$run = $this->dispatch('POST', "/imports/{$imp['id']}/run", [], [], ['project_id' => 'prj_copy', 'overrides' => ['lnd_src' => ['external_id' => null]]]);
		self::assertSame(202, $run->get_status());
		self::assertSame('trl_conflict', self::code($this->dispatch('POST', "/imports/{$imp['id']}/run", [], [], ['project_id' => 'prj_copy'])), 'a second run of the same import is refused');
		self::assertSame('trl_conflict', self::code($this->dispatch('PUT', "/imports/{$imp['id']}/parts/1", [], [], ['data' => base64_encode('x')])));

		$bad = json_decode($json, true);
		$bad['bundle_format'] = 2;
		self::assertSame('trl_lifecycle_import_incompatible', self::code($this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bad, 'project_id' => 'prj_copy'])));
		$bad['bundle_format'] = 1;
		$bad['generator']['document_format'] = 99;
		self::assertSame('trl_lifecycle_import_incompatible', self::code($this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bad, 'project_id' => 'prj_copy'])));
		$bad['generator'] = 'x';
		self::assertSame('trl_lifecycle_import_incompatible', self::code($this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $bad, 'project_id' => 'prj_copy'])));
	}

	public function testAFailedImportIsNotStuckRunning(): void
	{
		$this->source();
		$bundle = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$bundle['landings'][0]['external_id'] = null;
		$res = $this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => 'prj_copy'])->get_data();
		$this->c->get(Jobs::class)->cancel($res['id']);
		$GLOBALS['wpdb']->query("UPDATE `wp_trl_jobs` SET `status` = 'failed' WHERE `id` = '" . $res['id'] . "'");
		$this->db->tables['wp_trl_imports'][0]['status'] = 'running';
		self::assertSame('failed', $this->dispatch('GET', '/imports/' . $res['import_id'])->get_data()['status']);
	}

	/** The checks on save of the actions and SEO modules, wired as the plugin wires them (Hooks::VALIDATE_DOCUMENT, VALIDATE_RESOURCE). */
	private function checksOnSave(): void
	{
		$modules = [new ActionsModule(), new SeoModule()];
		foreach ($modules as $m) {
			$m->register($this->c);
		}
		foreach ($modules as $m) {
			$m->boot($this->c);
		}
	}

	/** A hub and its child linked every way the checks look at, a collection and a link rule naming both, two entities naming each other. */
	private function linkedProject(): void
	{
		$this->resources->add(['id' => 'res_org', 'type' => 'entity', 'key' => 'org', 'payload' => ['jsonld' => ['@type' => 'Organization', 'name' => 'Example Travel', 'founder' => ['$entity' => 'res_person']]]]);
		$this->resources->add(['id' => 'res_person', 'type' => 'entity', 'key' => 'person', 'payload' => ['jsonld' => ['@type' => 'Person', 'name' => 'Mike', 'worksFor' => ['$entity' => 'res_org']]]]);
		$this->resources->add(['id' => 'res_col', 'type' => 'collection', 'key' => 'all', 'payload' => ['name' => 'All', 'items' => [['landing' => 'lnd_hub'], ['landing' => 'lnd_child']]]]);
		$this->resources->add(['id' => 'res_rule', 'type' => 'link_rule', 'key' => 'rule', 'payload' => ['name' => 'Rule', 'applies_to' => ['landings' => ['lnd_hub', 'lnd_child']], 'target' => 'collection', 'collection' => 'res_col']]);
		$this->landings->add('lnd_hub', self::doc('/hub/', [
			'actions' => ['to_child' => ['type' => 'internal', 'landing' => 'lnd_child']],
			'links' => ['groups' => ['res_col']],
			'jsonld' => ['entities' => ['res_org']],
		]), ['name' => 'Hub']);
		$this->landings->add('lnd_child', self::doc('/hub/child/', [
			'actions' => ['back' => ['type' => 'internal', 'landing' => 'lnd_hub']],
			'links' => ['parent' => 'lnd_hub'],
			'seo' => ['breadcrumbs' => [['name' => 'Hub', 'landing_id' => 'lnd_hub'], ['name' => 'Child']], 'author' => ['$entity' => 'res_person']],
		]), ['name' => 'Child']);
	}

	public function testLinkedObjectsImportIntoAnotherProjectAndAnotherSite(): void
	{
		$this->checksOnSave();
		$this->linkedProject();
		$bundle = $this->dispatch('GET', '/projects/prj_test/export')->get_data();
		// the same site, another project: the source objects exist, in their own project
		$this->assertLinkedCopy($bundle, 'prj_copy');
		// another site: nothing of the bundle exists here
		$bundle['generator']['site'] = 'https://other.example/';
		$this->landings->rows = [];
		$this->resources->rows = [];
		$this->assertLinkedCopy($bundle, 'prj_other');
	}

	private function assertLinkedCopy(array $bundle, string $project): void
	{
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $bundle, 'project_id' => $project])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		$m = $job['result']['map'];
		[$hub, $child] = [$m['landing']['lnd_hub'], $m['landing']['lnd_child']];
		[$col, $rule, $org, $person] = [$m['resource']['res_col'], $m['resource']['res_rule'], $m['resource']['res_org'], $m['resource']['res_person']];
		$h = $this->landings->get($hub)['document'];
		$c = $this->landings->get($child)['document'];
		self::assertSame($child, $h['actions']['to_child']['landing']);
		self::assertSame([$col], $h['links']['groups']);
		self::assertSame([$org], $h['jsonld']['entities']);
		self::assertSame($hub, $c['links']['parent']);
		self::assertSame($hub, $c['actions']['back']['landing']);
		self::assertSame($hub, $c['seo']['breadcrumbs'][0]['landing_id']);
		self::assertSame($person, $c['seo']['author']['$entity']);
		self::assertSame([['landing' => $hub], ['landing' => $child]], $this->resources->get($col)['payload']['items']);
		self::assertSame([$hub, $child], $this->resources->get($rule)['payload']['applies_to']['landings']);
		self::assertSame($col, $this->resources->get($rule)['payload']['collection']);
		self::assertSame($person, $this->resources->get($org)['payload']['jsonld']['founder']['$entity']);
		self::assertSame($org, $this->resources->get($person)['payload']['jsonld']['worksFor']['$entity']);
		$sources = array_fill_keys(['lnd_hub', 'lnd_child', 'res_org', 'res_person', 'res_col', 'res_rule'], true);
		foreach ([$hub, $child] as $id) {
			self::assertSame($project, $this->landings->get($id)['project_id']);
			self::assertSame([], BundleData::mentions($this->landings->get($id)['document'], $sources), 'no source id is left');
		}
		foreach ([$col, $rule, $org, $person] as $id) {
			self::assertSame($project, $this->resources->get($id)['project_id']);
			self::assertSame([], BundleData::mentions($this->resources->get($id)['payload'], $sources), 'no source id is left');
		}
	}

	public function testRedactionKeepsIdsOfNodesActionsAndVariables(): void
	{
		$this->source();
		$doc = $this->landings->get('lnd_src')['document'];
		$doc['tree']['nodes']['root']['children'] = ['wifi-password'];
		$doc['tree']['nodes']['wifi-password'] = ['id' => 'wifi-password', 'type' => 'text', 'actions' => ['show-secret']];
		$doc['actions']['show-secret'] = ['type' => 'anchor', 'node' => 'wifi-password'];
		$doc['variables']['wifi_password'] = ['type' => 'string', 'value' => 'guest'];
		$this->landings->rows['lnd_src']['document'] = $doc;
		$b = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$out = $b['landings'][0]['document'];
		self::assertSame(['wifi-password'], $out['tree']['nodes']['root']['children']);
		self::assertArrayHasKey('wifi-password', $out['tree']['nodes'], 'the node the tree refers to stays');
		self::assertArrayHasKey('show-secret', $out['actions']);
		self::assertArrayHasKey('wifi_password', $out['variables']);
		self::assertContains('/resources/1/payload/api_secret', $b['redacted'], 'the secret of the connection is still removed');
		self::assertContains('/landings/0/document/integrations/connections/0/client_secret', $b['redacted'], 'values under an id dictionary are still checked');
		self::assertSame([], array_filter($b['redacted'], static fn (string $p): bool => str_contains($p, 'wifi') || str_contains($p, 'show-secret')));
	}

	public function testMediaFieldsTravelWithTheBundle(): void
	{
		$this->source();
		$b = $this->dispatch('GET', '/landings/lnd_src/export', [], ['inline_media' => '1'])->get_data();
		self::assertSame(['Hero', 'Hero title', 'Hero caption', ''], [$b['media'][0]['alt'], $b['media'][0]['title'], $b['media'][0]['caption'], $b['media'][0]['description']]);
		$b['generator']['site'] = 'https://other.example/';
		$b['landings'][0]['external_id'] = null;
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertCount(1, $this->media->imported);
		[$bytes, $name, $fields] = $this->media->imported[0];
		self::assertSame('jpeg bytes of the hero', $bytes);
		self::assertSame(['project_id' => 'prj_copy', 'alt' => 'Hero', 'title' => 'Hero title', 'caption' => 'Hero caption'], $fields);
		$new = $this->landings->get($job['result']['map']['landing']['lnd_src']);
		self::assertSame(501, $new['document']['tree']['nodes']['root']['content']['image']['attachment']);
	}

	public function testMediaByUrlOnlyWithAMatchingSha256(): void
	{
		$this->source();
		$b = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$b['generator']['site'] = 'https://other.example/';
		$b['landings'][0]['external_id'] = null;
		$url = 'https://other.example/wp-content/uploads/hero.jpg';
		$b['media'][0]['url'] = $url;
		$GLOBALS['trl_test_remote'][$url] = 'jpeg bytes of the hero';

		$unverified = $b;
		$unverified['media'][0]['sha256'] = null;
		$plan = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $unverified, 'project_id' => 'prj_copy'])->get_data();
		self::assertSame('missing', $plan['media'][0]['action']);
		self::assertContains('media_unverified', array_column($plan['warnings'], 'reason'));
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $unverified, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertSame([], $this->media->imported, 'a file by URL without SHA-256 is never taken');
		self::assertArrayNotHasKey('trl_test_remote_log', $GLOBALS, 'nor downloaded');
		self::assertArrayNotHasKey('image', $this->landings->get($job['result']['map']['landing']['lnd_src'])['document']['tree']['nodes']['root']['content']);

		$b['media'][0]['sha256'] = hash('sha256', 'other bytes');
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data()['id'], true);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertSame([], $this->media->imported, 'a downloaded file with another SHA-256 is not taken');
		self::assertContains('media_not_stored', array_column($job['result']['warnings'], 'reason'));

		$b['media'][0]['sha256'] = hash('sha256', 'jpeg bytes of the hero');
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertSame('jpeg bytes of the hero', $this->media->imported[0][0] ?? null, 'with the bundle\'s SHA-256 matching the file is taken');
	}

	public function testFontFilesOfABundleAreLimited(): void
	{
		$this->source();
		$this->c->get(Defaults::class)->define('style.font_max_bytes', 2048, ['type' => 'integer'], 'Test: size limit of a font file.', 'style');
		$fonts = new FakeFontStore($this->resources);
		$this->c->instance(FontStoreInterface::class, $fonts);
		$this->media->bySha[hash('sha256', 'jpeg bytes of the hero')] = 12;   // the image is reused, nothing else is downloaded
		$b = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$b['generator']['site'] = 'https://other.example/';
		$b['landings'][0]['external_id'] = null;
		$files = [];
		for ($k = 0; $k < 52; $k++) {
			$bytes = "wOF2 face {$k}";
			$files[] = ['sha256' => hash('sha256', $bytes), 'format' => 'woff2', 'url' => "https://other.example/fonts/{$k}.woff2", 'size' => strlen($bytes)];
			$GLOBALS['trl_test_remote'][$files[$k]['url']] = $bytes;
		}
		$files[1]['size'] = 4096;                        // over style.font_max_bytes by the bundle: not downloaded
		$big = str_repeat('x', 3000);                    // over it when downloaded: not taken
		$GLOBALS['trl_test_remote'][$files[2]['url']] = $big;
		$files[2]['sha256'] = hash('sha256', $big);
		$b['resources'][] = ['id' => 'res_font', 'type' => 'font', 'key' => 'inter', 'revision' => 1, 'payload' => ['family' => 'Inter', 'faces' => array_map(static fn (array $f): array => ['file' => $f['sha256'], 'format' => 'woff2'], $files)]];
		$b['fonts'][] = ['resource_id' => 'res_font', 'files' => $files];

		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		$requested = array_column($GLOBALS['trl_test_remote_log'] ?? [], 'url');
		self::assertSame(array_merge([$files[0]['url']], array_column(array_slice($files, 2, 48), 'url')), $requested, 'the first 50 files only, the one too large by the bundle skipped');
		self::assertSame([2049], array_values(array_unique(array_map(static fn (array $r): int => $r['args']['limit_response_size'], $GLOBALS['trl_test_remote_log']))));
		self::assertCount(1, $fonts->created);
		$expected = array_map(static fn (array $f): string => $f['sha256'], array_merge([$files[0]], array_slice($files, 3, 47)));
		self::assertSame($expected, array_keys($fonts->created[0]), 'the file larger than the limit when downloaded is not taken');
		$warnings = array_column($job['result']['warnings'], 'path', 'reason');
		self::assertSame('/fonts/0/files', $warnings['font_files_limit'] ?? null);
		self::assertSame('/fonts/0/files/1', $warnings['font_file_too_large'] ?? null);
	}

	public function testInlineExportChecksTheSizeBeforeReading(): void
	{
		stream_wrapper_register('trlsized', SizedFile::class);
		try {
			SizedFile::$size = 20 * 1024 * 1024;   // over export.inline_max_bytes; the content itself is a few bytes
			SizedFile::$opened = 0;
			$GLOBALS['trl_test_attached_files'][12] = 'trlsized://hero.jpg';
			$this->source();
			$res = $this->dispatch('GET', '/landings/lnd_src/export', [], ['inline_media' => '1']);
			self::assertSame('trl_lifecycle_export_too_large', self::code($res));
			self::assertSame(1, SizedFile::$opened, 'the file is hashed for the manifest and never read whole into the bundle');
		} finally {
			stream_wrapper_unregister('trlsized');
		}
	}

	public function testAddressesOfTheSourceSiteAreListedNotRewritten(): void
	{
		$this->source();
		$doc = $this->landings->get('lnd_src')['document'];
		$doc['seo']['og'] = ['image' => 'https://site.example/wp-content/uploads/og.jpg'];
		$doc['actions']['buy'] = ['type' => 'external', 'url' => 'http://site.example/booking/?from=promo'];
		$doc['meta']['note'] = 'https://site.example.org/x';   // another host that begins the same
		$this->landings->rows['lnd_src']['document'] = $doc;
		$this->resources->rows['res_ga']['payload']['page'] = 'https://Site.Example';
		$b = $this->dispatch('GET', '/landings/lnd_src/export')->get_data();
		$b['landings'][0]['external_id'] = null;
		$this->media->bySha[hash('sha256', 'jpeg bytes of the hero')] = 12;

		$same = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data();
		self::assertNotContains('source_site_urls', array_column($same['warnings'], 'reason'), 'a bundle of this site');

		$b['generator']['site'] = 'https://site.example/';
		$expected = ['/landings/0/document/seo/og/image', '/landings/0/document/actions/buy/url', '/resources/1/payload/page'];
		$plan = $this->dispatch('POST', '/landings/import', [], ['dry_run' => '1'], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data();
		$w = array_values(array_filter($plan['warnings'], static fn (array $w): bool => $w['reason'] === 'source_site_urls'));
		self::assertCount(1, $w);
		self::assertSame('/generator/site', $w[0]['path']);
		self::assertEqualsCanonicalizing($expected, $w[0]['paths']);
		$job = $this->finish($this->dispatch('POST', '/landings/import', [], [], ['bundle' => $b, 'project_id' => 'prj_copy'])->get_data()['id']);
		self::assertSame('done', $job['status'], (string) json_encode($job));
		self::assertContains('source_site_urls', array_column($job['result']['warnings'], 'reason'));
		$new = $this->landings->get($job['result']['map']['landing']['lnd_src'])['document'];
		self::assertSame('https://site.example/wp-content/uploads/og.jpg', $new['seo']['og']['image'], 'nothing is rewritten');
		self::assertSame('http://site.example/booking/?from=promo', $new['actions']['buy']['url']);
	}
}

/** Font store of the style module: records the files a font is created with. */
final class FakeFontStore implements FontStoreInterface
{
	/** @var list<array<string, string>> sha256 => bytes, per created font */
	public array $created = [];

	public function __construct(private readonly FakeResources $resources)
	{
	}

	public function create(string $projectId, array $payload, ?string $key, ?string $externalId, ?string $note, array $files, bool $dryRun): array
	{
		$this->created[] = $files;
		return $this->resources->add(['type' => 'font', 'project_id' => $projectId, 'key' => $key, 'payload' => $payload]);
	}

	public function fileUrl(string $projectId, array $face): string
	{
		return '/wp-content/uploads/trl-fonts/' . $projectId . '/' . $face['file'] . '.woff2';
	}
}

/** Stream "trlsized://…": a file that reports $size bytes and holds a few; counts how often it is opened. */
final class SizedFile
{
	public static int $size = 0;

	public static int $opened = 0;

	/** @var resource|null */
	public $context;

	private bool $read = false;

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
	{
		self::$opened++;
		return true;
	}

	public function stream_read(int $count): string|false
	{
		if ($this->read) {
			return '';
		}
		$this->read = true;
		return 'jpeg';
	}

	public function stream_eof(): bool
	{
		return $this->read;
	}

	public function stream_stat(): array|false
	{
		return ['size' => self::$size, 'mode' => 0100644];
	}

	public function url_stat(string $path, int $flags): array|false
	{
		return ['size' => self::$size, 'mode' => 0100644];
	}

	public function stream_close(): void
	{
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
	{
		return false;
	}
}
