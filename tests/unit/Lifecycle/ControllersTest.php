<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PageResponder;
use AsiaDevTeam\LandingBuilder\Lifecycle\LifecycleModule;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;

final class ControllersTest extends LifecycleTestCase
{
	private function twoVersions(): array
	{
		$this->resources->add(['id' => 'res_vars', 'type' => 'variables', 'payload' => ['variables' => []]]);
		$this->landings->add('lnd_a', self::doc('/promo/', ['uses' => ['resources' => ['res_vars' => []]], 'seo' => ['title' => 'One'], 'events' => [], 'expiry' => [], 'integrations' => [], 'variables' => []]));
		$v1 = $this->dispatch('POST', '/landings/lnd_a/publish', [], [], ['note' => 'v1'])->get_data()['version'];
		$doc = $this->landings->get('lnd_a')['document'];
		$doc['seo']['title'] = 'Two';
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'edit');
		$this->resources->rows['res_vars']['revision'] = 2;
		$v2 = $this->dispatch('POST', '/landings/lnd_a/publish', ['If-Match' => '"2"'], [], [])->get_data()['version'];
		return [$v1, $v2];
	}

	public function testVersionsDiffAndRestore(): void
	{
		// map sections of the modules (declared by them in a full installation)
		$sections = $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Document::class);
		foreach (['events', 'expiry', 'integrations', 'variables'] as $k) {
			if (!$sections->hasSection($k)) {
				$sections->section($k, ['type' => 'object'], [], 'test', 'Map section.');
			}
		}
		[$v1, $v2] = $this->twoVersions();
		$list = $this->dispatch('GET', '/landings/lnd_a/versions');
		self::assertSame('2', (string) $list->get_headers()['X-WP-Total']);
		self::assertSame([2, 1], array_column($list->get_data(), 'number'));
		self::assertSame([true, false], array_column($list->get_data(), 'published'));

		$one = $this->dispatch('GET', '/landings/lnd_a/versions/1')->get_data();
		self::assertSame($v1['id'], $one['id']);
		self::assertSame('One', $one['document']['seo']['title']);
		self::assertSame(['res_vars' => ['revision' => 1, 'type' => 'variables']], $one['resources']);
		$encoded = json_decode((string) json_encode($one['document']));
		foreach (['events', 'expiry', 'integrations', 'variables'] as $k) {
			self::assertInstanceOf(\stdClass::class, $encoded->{$k}, "document.{$k}: an empty map is {} as in the working copy");
		}
		self::assertArrayNotHasKey('snapshot', $one);
		self::assertArrayHasKey('snapshot', $this->dispatch('GET', '/landings/lnd_a/versions/' . $v1['id'], [], ['include' => 'snapshot'])->get_data());

		$diff = $this->dispatch('GET', '/landings/lnd_a/diff', [], ['from' => '1', 'to' => 'published'])->get_data();
		self::assertSame([['op' => 'replace', 'path' => '/seo/title', 'old' => 'One', 'value' => 'Two']], $diff['changes']);
		self::assertSame([['id' => 'res_vars', 'type' => 'variables', 'from_revision' => 1, 'to_revision' => 2]], $diff['resources']);

		self::assertSame('trl_precondition_required', self::code($this->dispatch('POST', '/landings/lnd_a/restore', [], [], ['version' => 1])));
		$res = $this->dispatch('POST', '/landings/lnd_a/restore', ['If-Match' => '2'], [], ['version' => 1]);
		self::assertSame(200, $res->get_status(), (string) json_encode($res->get_data()));
		self::assertSame(['res_vars' => 1], $res->get_data()['pinned']);
		$working = $this->landings->get('lnd_a')['document'];
		self::assertSame('One', $working['seo']['title']);
		self::assertSame(['revision' => 1], $working['uses']['resources']['res_vars'], 'the resource revision is pinned');
		self::assertSame($v2['id'], $this->landings->get('lnd_a')['published_version_id'], 'restore does not touch the public page');
	}

	public function testResultRoutes(): void
	{
		[, $v2] = $this->twoVersions();
		$html = $this->dispatch('GET', '/landings/lnd_a/html', [], ['version' => 'published', 'mode' => 'public'])->get_data();
		self::assertSame($v2['id'], $html['version']);
		self::assertStringStartsWith('{', (string) json_encode($html['headers']), 'headers are always an object');
		self::assertStringStartsWith('<!DOCTYPE html>', $html['html']);
		self::assertSame(hash('sha256', $html['html']), $html['sha256']);
		$head = $this->dispatch('GET', '/landings/lnd_a/head')->get_data();
		self::assertSame('meta', $head['tags'][0]['tag']);
		self::assertSame([], $this->dispatch('GET', '/landings/lnd_a/jsonld')->get_data()['jsonld']);
		self::assertSame('trl_validation_failed', self::code($this->dispatch('GET', '/landings/lnd_a/html', [], ['mode' => 'nope'])));
		$url = $this->dispatch('GET', '/landings/lnd_a/url')->get_data();
		self::assertSame('http://example.test/promo/', $url['url']);
		$valid = $this->dispatch('GET', '/landings/lnd_a/validate')->get_data();
		self::assertTrue($valid['valid']);
		self::assertSame([], $valid['changed_dependencies']);
		$history = $this->dispatch('GET', '/landings/lnd_a/history', [], ['action' => 'publish']);
		self::assertSame(2, count($history->get_data()));
		self::assertSame('v1', $history->get_data()[1]['note']);
	}

	public function testUnpublishAndRollbackRoutes(): void
	{
		[$v1] = $this->twoVersions();
		$dry = $this->dispatch('POST', '/landings/lnd_a/rollback', [], ['dry_run' => '1'], []);
		self::assertSame($v1['id'], $dry->get_data()['version']['id']);
		self::assertSame($v1['id'], $this->dispatch('POST', '/landings/lnd_a/rollback', [], [], [])->get_data()['version']['id']);
		$un = $this->dispatch('POST', '/landings/lnd_a/unpublish', [], [], ['behavior' => '410']);
		self::assertSame('unpublished', $un->get_data()['status']);
		self::assertSame('gone', $un->get_data()['route']['type']);
		self::assertSame('trl_lifecycle_not_published', self::code($this->dispatch('POST', '/landings/lnd_a/unpublish', [], [], ['behavior' => '404'])));
	}

	public function testMediaAndLanguageGroupChangesDropTheRenderCache(): void
	{
		(new LifecycleModule())->boot($this->c);
		$this->landings->add('lnd_a', self::doc());
		$v = $this->dispatch('POST', '/landings/lnd_a/publish', [], [], [])->get_data()['version']['id'];
		$this->c->get(PageResponder::class)->page('lnd_a', $v, 'http://example.test/promo/', time());
		self::assertCount(1, $this->table('render_cache'));
		$this->purger->calls = [];
		$this->deps->published['media:12'] = ['lnd_a'];
		do_action(Hooks::MEDIA_DERIVATIVES_READY, [12]);
		self::assertSame([], $this->table('render_cache'));
		self::assertSame(['http://example.test/promo/'], $this->purger->all());

		$this->c->get(PageResponder::class)->page('lnd_a', $v, 'http://example.test/promo/', time());
		do_action(Hooks::RESOURCE_CHANGED, ['id' => 'res_g', 'type' => 'lang_group', 'payload' => ['members' => [['landing_id' => 'lnd_a', 'lang' => 'ru']]]], null);
		self::assertSame([], $this->table('render_cache'));
	}
}
