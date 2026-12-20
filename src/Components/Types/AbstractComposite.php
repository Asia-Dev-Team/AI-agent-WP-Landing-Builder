<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Tree\Tree;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Composite component: created from parameters, it is expanded into a
 * subtree of base nodes (stable readable ids), so all inner content and styling stay editable.
 * The root keeps the composite type (behavior, ARIA, JSON-LD sources); required inner nodes carry
 * a "role" (slot). The structure rules (roles()) are checked on save and by /validate.
 *
 * Role rule: { within: role|"root", min, max, tags: [rendered tags], types: [node types], first: bool }
 * — min/max count the role inside each instance of "within" (at any depth inside the composite,
 * nested composites excluded); tags/types constrain every node with the role; first — the node is
 * the first child of its parent.
 */
abstract class AbstractComposite extends AbstractType
{
	public function category(): string
	{
		return 'composite';
	}

	/** @return array<string, array{within?:string, min?:int, max?:int, tags?:list<string>, types?:list<string>, first?:bool, description?:string}> */
	abstract public function roles(): array;

	/** JSON Schema of the creation parameters (POST …/components with type + params). */
	abstract public function paramsSchema(): array;

	/**
	 * Subtree for parameters. $env: { t: callable(string $key, string|int ...$args): string, lang: string }.
	 *
	 * @return array{root?: array, children: list<array>} root — fields merged into the root node
	 *         (content, props, tag); children — nested node specs (Blueprint format)
	 */
	abstract public function blueprint(array $params, array $env): array;

	/** ARIA wiring and other per-render preparation of inner nodes (Kit::overlay). */
	protected function wire(array $node, RenderContext $ctx): void
	{
	}

	/** Attributes of the root element (behavior hooks, ARIA). */
	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		return [];
	}

	/**
	 * Roles of inner buttons whose behavior the composite provides itself (tab, prev/next, close,
	 * menu toggle): /validate does not ask them for href or actions.
	 *
	 * @return list<string>
	 */
	public function behaviorRoles(): array
	{
		return [];
	}

	/** Base CSS features the composite needs. @return list<string> */
	protected function features(): array
	{
		return [];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_FLOW;
	}

	public function contentSchema(): array
	{
		return self::obj(['label' => self::text('Accessible name of the component (aria-label).', 500)]);
	}

	protected function buildDescription(): array
	{
		$d = parent::buildDescription();
		$d['roles'] = $this->roles();
		$d['params'] = $this->paramsSchema();
		$d['expands_to'] = 'Created with {"type": "' . $this->id() . '", "params": {…}} the component is expanded into base nodes with roles; send "children" instead of params to build the structure yourself.';
		return $d;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$this->wire($node, $ctx);
		$attrs = $this->rootAttrs($node, $ctx);
		$behavior = $this->behavior();
		if ($behavior !== null && !isset($attrs['data-trl-behavior'])) {
			$attrs['data-trl-behavior'] = $behavior;
		}
		if (isset($attrs['data-trl-behavior']) && is_string($attrs['data-trl-behavior'])) {
			foreach (explode(' ', $attrs['data-trl-behavior']) as $b) {
				$this->kit->useBehavior($ctx, $b);
			}
		}
		$this->kit->useFeature($ctx, ...$this->features());
		$label = self::content($node)['label'] ?? null;
		if (is_string($label) && $label !== '' && !isset($attrs['aria-label'])) {
			$attrs['aria-label'] = $label;
		}
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), $ctx->renderChildren(self::nodeId($node)), $attrs);
	}

	/**
	 * Inner nodes by role, in document order (nested composites excluded).
	 *
	 * @return array<string, list<array>>
	 */
	protected function members(array $node, RenderContext $ctx): array
	{
		$nodes = (array) ($ctx->state->doc['tree']['nodes'] ?? []);
		$out = [];
		foreach (Tree::members($nodes, self::nodeId($node), fn (string $t): bool => $this->kit->registry->isComposite($t)) as $m) {
			if (isset($nodes[$m['id']]['visibility']['hidden']) && $nodes[$m['id']]['visibility']['hidden'] === true) {
				continue;
			}
			$out[$m['role']][] = $nodes[$m['id']];
		}
		return $out;
	}

	/**
	 * Structure check of one composite instance (save filter and /validate).
	 *
	 * @return list<array> Errors::item()
	 */
	public function checkStructure(array $nodes, string $rootId, string $path): array
	{
		$members = Tree::members($nodes, $rootId, fn (string $t): bool => $this->kit->registry->isComposite($t));
		$errors = [];
		$byRole = [];
		foreach ($members as $m) {
			$byRole[$m['role']][] = $m;
		}
		$parentMap = Tree::parentMap($nodes);
		foreach ($this->roles() as $role => $rule) {
			$within = $rule['within'] ?? 'root';
			$instances = $within === 'root' ? [$rootId] : array_column($byRole[$within] ?? [], 'id');
			foreach ($instances as $inst) {
				$count = 0;
				foreach ($byRole[$role] ?? [] as $m) {
					if ($inst === $rootId || in_array($inst, Tree::ancestors($nodes, $m['id'], $parentMap), true)) {
						$count++;
					}
				}
				$min = $rule['min'] ?? 0;
				$max = $rule['max'] ?? null;
				if ($count < $min || ($max !== null && $count > $max)) {
					$where = $inst === $rootId ? "component {$rootId}" : "\"{$within}\" {$inst}";
					$expect = $max === null ? "at least {$min}" : ($min === $max ? "exactly {$min}" : "{$min}–{$max}");
					$errors[] = Errors::item('trl_components_structure', "Composite {$this->id()}: {$where} needs {$expect} node(s) with role \"{$role}\", found {$count}.", '/tree/nodes/' . Kit::esc($inst) . '/children', $inst, 'role_count', [$role]);
				}
			}
			foreach ($byRole[$role] ?? [] as $m) {
				$n = $nodes[$m['id']];
				$type = $this->kit->registry->get((string) ($n['type'] ?? ''));
				if (isset($rule['types']) && !in_array($n['type'] ?? null, $rule['types'], true)) {
					$errors[] = Errors::item('trl_components_structure', "Role \"{$role}\" of {$this->id()} must be a node of type " . implode('|', $rule['types']) . '.', '/tree/nodes/' . Kit::esc($m['id']) . '/type', $m['id'], 'role_type', $rule['types']);
				}
				if (isset($rule['tags']) && $type instanceof AbstractType && !in_array($type->renderedTag($n), $rule['tags'], true)) {
					$errors[] = Errors::item('trl_components_structure', "Role \"{$role}\" of {$this->id()} must have tag " . implode('|', $rule['tags']) . '.', '/tree/nodes/' . Kit::esc($m['id']) . '/tag', $m['id'], 'role_tag', $rule['tags']);
				}
				if (($rule['first'] ?? false) === true && isset($parentMap[$m['id']]) && (Tree::childIds($nodes, $parentMap[$m['id']])[0] ?? null) !== $m['id']) {
					$errors[] = Errors::item('trl_components_structure', "Role \"{$role}\" of {$this->id()} must be the first child of its parent.", '/tree/nodes/' . Kit::esc($parentMap[$m['id']]) . '/children', $m['id'], 'role_first');
				}
			}
		}
		return array_merge($errors, $this->extraStructure($nodes, $rootId, $byRole));
	}

	/** Additional structure rules of a composite (e.g. tabs: as many panels as tabs). */
	protected function extraStructure(array $nodes, string $rootId, array $byRole): array
	{
		return [];
	}

	// ---------------------------------------------------------------- blueprint helpers

	/** Node spec of the Blueprint format. */
	protected static function n(string $type, ?string $role = null, array $fields = [], array $children = []): array
	{
		$n = ['type' => $type] + $fields;
		if ($role !== null) {
			$n['role'] = $role;
		}
		if ($children !== []) {
			$n['children'] = array_values(array_filter($children));
		}
		return $n;
	}

	protected static function heading(mixed $text, int $level, string $role): ?array
	{
		return is_string($text) && $text !== '' ? self::n('heading', $role, ['props' => ['level' => max(1, min(6, $level))], 'content' => ['text' => $text]]) : null;
	}

	protected static function para(mixed $text, string $role, string $tag = 'p'): ?array
	{
		return is_string($text) && $text !== '' ? self::n('text', $role, ['tag' => $tag, 'content' => ['text' => $text]]) : null;
	}

	/** Rich text from an html param, else a paragraph from a text param. */
	protected static function body(array $p, string $textKey, string $htmlKey, string $role): ?array
	{
		if (is_string($p[$htmlKey] ?? null) && $p[$htmlKey] !== '') {
			return self::n('rich_text', $role, ['content' => ['html' => $p[$htmlKey]]]);
		}
		return self::para($p[$textKey] ?? null, $role);
	}

	/** Button/link from a link param {text, href, action, label, target, icon}. */
	protected static function action(mixed $p, string $role, string $type = 'button'): ?array
	{
		if (!is_array($p)) {
			return null;
		}
		$content = [];
		foreach (['text', 'href', 'label'] as $k) {
			if (is_string($p[$k] ?? null) && $p[$k] !== '') {
				$content[$k] = $p[$k];
			}
		}
		if ($content === []) {
			return null;
		}
		$fields = ['content' => $content];
		if (is_string($p['action'] ?? null)) {
			$fields['actions'] = [$p['action']];
		}
		if (in_array($p['target'] ?? null, ['_self', '_blank'], true)) {
			$fields['props'] = ['target' => $p['target']];
		}
		$children = [];
		if (is_string($p['icon'] ?? null)) {
			$children[] = self::n('icon', 'icon', ['content' => ['name' => $p['icon']]]);
		}
		return self::n($type, $role, $fields, $children);
	}

	protected static function image(mixed $ref, string $role, array $props = []): ?array
	{
		if (!is_array($ref) || !isset($ref['attachment'])) {
			return null;
		}
		$fields = ['content' => ['media' => $ref]];
		if ($props !== []) {
			$fields['props'] = $props;
		}
		return self::n('image', $role, $fields);
	}

	// ---------------------------------------------------------------- params schema helpers

	protected static function linkParam(string $description = 'Button or link: {text, href?, action? (id of an action), label?, target?, icon?}.'): array
	{
		return [
			'type' => 'object',
			'description' => $description,
			'properties' => [
				'text' => ['type' => 'string', 'maxLength' => 500],
				'href' => ['type' => 'string', 'maxLength' => 4096, 'format' => 'safe-url'],
				'action' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$'],
				'label' => ['type' => 'string', 'maxLength' => 500],
				'target' => ['enum' => ['_self', '_blank']],
				'icon' => ['enum' => \AsiaDevTeam\LandingBuilder\Components\Icons::names()],
			],
			'additionalProperties' => false,
		];
	}

	protected static function str(int $max = 5000, string $description = ''): array
	{
		$s = ['type' => 'string', 'maxLength' => $max];
		if ($description !== '') {
			$s['description'] = $description;
		}
		return $s;
	}

	protected static function list(array $items, int $min = 1, int $max = 200): array
	{
		return ['type' => 'array', 'minItems' => $min, 'maxItems' => $max, 'items' => $items];
	}

	protected static function level(int $default): array
	{
		return ['type' => 'integer', 'minimum' => 1, 'maximum' => 6, 'description' => "Heading level (default {$default})."];
	}

	/** Translate through the blueprint environment. */
	protected static function tr(array $env, string $key, string|int ...$args): string
	{
		$t = $env['t'] ?? null;
		return is_callable($t) ? (string) $t($key, ...$args) : $key;
	}

	protected function kit(): Kit
	{
		return $this->kit;
	}
}
