<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

#[CoversClass(TreeValidator::class)]
final class TreeValidatorTest extends ComponentsTestCase
{
	private function errors(array $doc): array
	{
		return self::codes($this->validator()->validate($doc['tree'], $doc));
	}

	private function valid(): array
	{
		return $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'parent' => 'root', 'children' => ['h1', 'p']],
			['id' => 'h1', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 1], 'content' => ['text' => 'T']],
			['id' => 'p', 'type' => 'text', 'parent' => 'main', 'content' => ['text' => 'x'], 'children' => ['lnk']],
			['id' => 'lnk', 'type' => 'link', 'parent' => 'p', 'content' => ['text' => 'a', 'href' => '/a/']],
		], ['main']);
	}

	public function testValidTreePassesAndTheFilterIsHooked(): void
	{
		$doc = $this->valid();
		self::assertSame([], $this->errors($doc));
		self::assertSame([], apply_filters(Hooks::VALIDATE_DOCUMENT, [], $doc, self::LANDING, self::PROJECT));
		self::assertSame([['code' => 'x']], apply_filters(Hooks::VALIDATE_DOCUMENT, [['code' => 'x']], ['meta' => []], null, null), 'documents without tree are not touched');
	}

	public function testStructuralErrors(): void
	{
		$doc = $this->valid();
		$doc['tree']['nodes']['orphan'] = ['id' => 'orphan', 'type' => 'text'];
		$doc['tree']['nodes']['p']['parent'] = 'root';
		$doc['tree']['nodes']['h1']['order'] = 5;
		$doc['tree']['nodes']['root']['children'][] = 'lnk';
		$doc['tree']['nodes']['x'] = ['id' => 'y', 'type' => 'text'];
		$doc['tree']['nodes']['root']['children'][] = 'x';
		$doc['tree']['nodes']['root']['children'][] = 'ghost';
		$e = $this->errors($doc);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/orphan', $e);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/p/parent', $e);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/h1/order', $e);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/p/children/0', $e, 'multiple parents');
		self::assertContains('trl_components_invalid_tree@/tree/nodes/x/id', $e);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/root/children/3', $e, 'missing child');
	}

	public function testCycleAndRootRules(): void
	{
		$doc = $this->doc([
			['id' => 'a', 'type' => 'group', 'children' => ['b']],
			['id' => 'b', 'type' => 'group', 'children' => ['a']],
		], []);
		$e = $this->errors($doc);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/a', $e);
		$doc = $this->doc([['id' => 'g', 'type' => 'group', 'children' => ['root']]], ['g']);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/g/children/0', $this->errors($doc));
		$doc = $this->valid();
		$doc['tree']['root'] = 'nope';
		self::assertSame(['trl_components_invalid_tree@/tree/root'], $this->errors($doc));
	}

	public function testTypesAndContentModel(): void
	{
		$doc = $this->doc([
			['id' => 'u', 'type' => 'unknown_thing'],
			['id' => 'h', 'type' => 'heading', 'children' => ['sec']],
			['id' => 'sec', 'type' => 'section', 'parent' => 'h'],
			['id' => 'img', 'type' => 'image', 'content' => ['media' => ['attachment' => 101]], 'children' => ['t']],
			['id' => 't', 'type' => 'text', 'parent' => 'img'],
			['id' => 'li', 'type' => 'group', 'tag' => 'li'],
			['id' => 'ul', 'type' => 'group', 'tag' => 'ul', 'children' => ['div']],
			['id' => 'div', 'type' => 'group', 'parent' => 'ul'],
			['id' => 'det', 'type' => 'group', 'tag' => 'details', 'children' => ['p1', 'sum']],
			['id' => 'p1', 'type' => 'text', 'parent' => 'det'],
			['id' => 'sum', 'type' => 'group', 'tag' => 'summary', 'parent' => 'det'],
			['id' => 'a', 'type' => 'link', 'content' => ['href' => '/x'], 'children' => ['b']],
			['id' => 'b', 'type' => 'button', 'parent' => 'a', 'content' => ['text' => 'b']],
			['id' => 'pg', 'type' => 'page'],
		], ['u', 'h', 'img', 'li', 'ul', 'det', 'a', 'pg']);
		$e = $this->errors($doc);
		self::assertContains('trl_components_unknown_type@/tree/nodes/u/type', $e);
		self::assertContains('trl_components_content_model@/tree/nodes/sec', $e, 'block in phrasing');
		self::assertContains('trl_components_content_model@/tree/nodes/img/children', $e);
		self::assertContains('trl_components_content_model@/tree/nodes/li', $e);
		self::assertContains('trl_components_content_model@/tree/nodes/div', $e);
		self::assertContains('trl_components_content_model@/tree/nodes/sum', $e);
		self::assertContains('trl_components_content_model@/tree/nodes/b', $e, 'nested interactive');
		self::assertContains('trl_components_content_model@/tree/nodes/pg/type', $e);
	}

	public function testListComponentWrapsChildren(): void
	{
		$doc = $this->doc([['id' => 'l', 'type' => 'list', 'children' => ['x']], ['id' => 'x', 'type' => 'text', 'parent' => 'l', 'content' => ['text' => 'a']]], ['l']);
		self::assertSame([], $this->errors($doc));
	}

	public function testAnchorsUnique(): void
	{
		$doc = $this->doc([
			['id' => 'a', 'type' => 'section', 'anchor' => 'prices'],
			['id' => 'b', 'type' => 'section', 'attrs' => ['id' => 'prices']],
			['id' => 'c', 'type' => 'section', 'anchor' => 'x', 'attrs' => ['id' => 'y']],
		], ['a', 'b', 'c']);
		$e = $this->errors($doc);
		self::assertContains('trl_components_duplicate_html_id@/tree/nodes/b/attrs/id', $e);
		self::assertContains('trl_components_invalid_tree@/tree/nodes/c/attrs/id', $e);
	}

	public function testUnsafeContentBlocksSaving(): void
	{
		$doc = $this->doc([
			['id' => 'h', 'type' => 'html', 'content' => ['html' => '<p onclick="x()">x</p>']],
			['id' => 'r', 'type' => 'rich_text', 'content' => ['html' => '<p>ok <font>f</font></p>']],
			['id' => 's', 'type' => 'svg', 'content' => ['svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>x</script></svg>']],
			['id' => 'l', 'type' => 'link', 'content' => ['text' => 'x', 'href' => 'javascript:alert(1)']],
			['id' => 'e', 'type' => 'embed', 'content' => ['url' => 'https://evil.test/v', 'title' => 'x']],
			['id' => 'v', 'type' => 'video', 'content' => ['url' => 'https://www.google.com/maps/embed?pb=1', 'title' => 'x']],
			['id' => 'm', 'type' => 'map', 'content' => ['provider' => 'osm']],
			['id' => 'b', 'type' => 'button', 'content' => ['text' => 'x'], 'props' => ['opens' => 'h']],
		], ['h', 'r', 's', 'l', 'e', 'v', 'm', 'b']);
		$e = $this->errors($doc);
		self::assertContains('trl_components_unsafe_content@/tree/nodes/h/content/html', $e);
		self::assertNotContains('trl_components_unsafe_content@/tree/nodes/r/content/html', $e, 'harmless removals do not block');
		self::assertContains('trl_components_unsafe_content@/tree/nodes/s/content/svg', $e);
		self::assertContains('trl_components_unsafe_content@/tree/nodes/l/content/href', $e);
		self::assertContains('trl_components_embed_not_allowed@/tree/nodes/e/content/url', $e);
		self::assertContains('trl_components_embed_not_allowed@/tree/nodes/v/content/url', $e, 'a map is not a video');
		self::assertContains('trl_components_embed_not_allowed@/tree/nodes/m/content', $e);
		self::assertContains('trl_components_bad_reference@/tree/nodes/b/props/opens', $e);
	}

	public function testCompositeRoles(): void
	{
		$doc = $this->doc([
			['id' => 'faq', 'type' => 'faq', 'children' => ['i1']],
			['id' => 'i1', 'type' => 'group', 'tag' => 'details', 'role' => 'item', 'parent' => 'faq', 'children' => ['s1']],
			['id' => 's1', 'type' => 'group', 'tag' => 'summary', 'role' => 'summary', 'parent' => 'i1', 'children' => ['q1']],
			['id' => 'q1', 'type' => 'heading', 'role' => 'question', 'parent' => 's1', 'content' => ['text' => 'Q']],
			['id' => 'tabs', 'type' => 'tabs', 'children' => ['tl', 'p1', 'p2']],
			['id' => 'tl', 'type' => 'group', 'role' => 'tablist', 'parent' => 'tabs', 'children' => ['t1']],
			['id' => 't1', 'type' => 'button', 'role' => 'tab', 'parent' => 'tl', 'content' => ['text' => 'A']],
			['id' => 'p1', 'type' => 'group', 'role' => 'panel', 'parent' => 'tabs'],
			['id' => 'p2', 'type' => 'group', 'role' => 'panel', 'parent' => 'tabs'],
		], ['faq', 'tabs']);
		$e = $this->errors($doc);
		self::assertContains('trl_components_structure@/tree/nodes/i1/children', $e, 'faq item without answer');
		self::assertContains('trl_components_structure@/tree/nodes/tabs/children', $e, 'tabs and panels mismatch');
	}

	public function testLinkedInstanceSkipsStructureChecks(): void
	{
		$doc = $this->doc([['id' => 'f', 'type' => 'faq', 'library' => ['ref' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa', 'mode' => 'linked']]], ['f']);
		self::assertSame([], $this->errors($doc));
	}
}
