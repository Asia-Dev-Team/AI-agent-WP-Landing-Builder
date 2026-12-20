<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Links\LinksType;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\Support\Url;
use AsiaDevTeam\LandingBuilder\Actions\Types\Messengers;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ImportContext;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Checks of the actions module:
 * - on every save (Hooks::VALIDATE_DOCUMENT, blocking): action types, references to shared actions, url_params
 *   and collections (exist, right type, same project), target landings of internal actions and of links (exist,
 *   same project);
 * - resources action, collection, link_rule (Hooks::VALIDATE_RESOURCE): the same references;
 * - /validate and publishing (ValidatorContributorInterface): events an action names, actions nobody uses.
 *   Building every place of use (URLs, targets, anchors, modals, duplicate handlers) reports during the render.
 * During an import step a reference to an object of the bundle not created yet is accepted (ImportContext): the
 * import re-points it.
 */
final class ActionsValidator
{
	/** @var array<string, ?array> */
	private array $cache = [];

	public function __construct(
		private readonly ActionTypes $types,
		private readonly Messengers $messengers,
		private readonly ?ResourceStoreInterface $resources,
		private readonly ?LandingStoreInterface $landings,
		private readonly SharedResources $shared,
	) {
	}

	public function reset(): void
	{
		$this->cache = [];
	}

	/** @return list<array> Errors::item() */
	public function document(array $doc, ?string $projectId, ?string $landingId): array
	{
		$errors = [];
		foreach (is_array($doc['actions'] ?? null) ? $doc['actions'] : [] as $id => $a) {
			if (is_array($a)) {
				$this->action($a, '/actions/' . JsonPointer::escape((string) $id), $projectId, $landingId, $errors, true);
			}
		}
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		if (is_string($links['parent'] ?? null)) {
			$this->landing($links['parent'], '/links/parent', $projectId, $landingId, $errors);
		}
		foreach ((array) ($links['related'] ?? []) as $i => $r) {
			if (is_array($r) && is_string($r['landing'] ?? null)) {
				$this->landing($r['landing'], "/links/related/{$i}/landing", $projectId, $landingId, $errors);
			}
		}
		foreach ((array) ($links['groups'] ?? []) as $i => $g) {
			if (is_string($g)) {
				$this->resource($g, 'collection', "/links/groups/{$i}", $projectId, $errors);
			}
		}
		foreach (is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [] as $nid => $n) {
			if (!is_array($n) || ($n['type'] ?? null) !== LinksType::TYPE) {
				continue;
			}
			foreach (['group', 'collection'] as $f) {
				if (is_string($n['props'][$f] ?? null)) {
					$this->resource($n['props'][$f], 'collection', '/tree/nodes/' . JsonPointer::escape((string) $nid) . '/props/' . $f, $projectId, $errors);
				}
			}
		}
		$up = $doc['settings'][UrlParams::SETTING] ?? null;
		if (is_array($up) && is_string($up['ref'] ?? null)) {
			$this->resource($up['ref'], 'url_params', '/settings/' . JsonPointer::escape(UrlParams::SETTING) . '/ref', $projectId, $errors);
		}
		return $errors;
	}

	/** @return list<array> Errors::item() with paths inside the payload */
	public function resourcePayload(string $type, mixed $payload, ?string $projectId): array
	{
		$errors = [];
		if (!is_array($payload)) {
			return $errors;
		}
		if ($type === 'action') {
			$this->action($payload, '', $projectId, null, $errors, false);
		} elseif ($type === 'collection') {
			foreach ((array) ($payload['items'] ?? []) as $i => $it) {
				if (is_array($it) && is_string($it['landing'] ?? null)) {
					$this->landing($it['landing'], "/items/{$i}/landing", $projectId, null, $errors);
				}
			}
			foreach ((array) ($payload['filter']['groups'] ?? []) as $i => $g) {
				if (is_string($g)) {
					$this->resource($g, 'collection', "/filter/groups/{$i}", $projectId, $errors);
				}
			}
			if (is_string($payload['filter']['parent'] ?? null)) {
				$this->landing($payload['filter']['parent'], '/filter/parent', $projectId, null, $errors);
			}
		} elseif ($type === 'link_rule') {
			foreach ((array) ($payload['applies_to']['groups'] ?? []) as $i => $g) {
				if (is_string($g)) {
					$this->resource($g, 'collection', "/applies_to/groups/{$i}", $projectId, $errors);
				}
			}
			foreach ((array) ($payload['applies_to']['landings'] ?? []) as $i => $l) {
				if (is_string($l)) {
					$this->landing($l, "/applies_to/landings/{$i}", $projectId, null, $errors);
				}
			}
			if (($payload['target'] ?? null) === 'collection') {
				if (!is_string($payload['collection'] ?? null)) {
					$errors[] = Errors::item('trl_actions_invalid', 'A rule with target "collection" needs "collection".', '/collection', null, 'required');
				} else {
					$this->resource($payload['collection'], 'collection', '/collection', $projectId, $errors);
				}
			}
		}
		return $errors;
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$issues = [];
		$actions = is_array($state->doc['actions'] ?? null) ? $state->doc['actions'] : [];
		$events = is_array($state->doc['events'] ?? null) ? $state->doc['events'] : [];
		$used = [];
		foreach ((array) ($state->doc['tree']['nodes'] ?? []) as $n) {
			foreach (PageActions::ids(is_array($n) ? ($n['actions'] ?? []) : []) as $id) {
				$used[$id] = true;
			}
		}
		foreach ($actions as $id => $a) {
			$path = '/actions/' . JsonPointer::escape((string) $id);
			if (!isset($used[(string) $id])) {
				$issues[] = Issues::info('trl_actions_unused', "Action {$id} is not bound to any node.", $path);
			}
			$a = is_array($a) ? PageActions::expand($a, fn (string $rid): mixed => $this->shared->payload($ctx, $rid, 'action')) : null;
			foreach (is_array($a) ? PageActions::ids($a['events'] ?? []) : [] as $i => $e) {
				if (!array_key_exists($e, $events)) {
					$issues[] = Issues::warning('trl_actions_unknown_event', "Action {$id} names event \"{$e}\", which is not defined in the section events.", $path . '/events/' . $i);
				}
			}
		}
		return $issues;
	}

	private function action(array $a, string $path, ?string $projectId, ?string $landingId, array &$errors, bool $entry): void
	{
		if ($entry && is_string($a['ref'] ?? null)) {
			$this->resource($a['ref'], 'action', $path . '/ref', $projectId, $errors);
		}
		$type = $a['type'] ?? null;
		if (is_string($type) && !$this->types->has($type)) {
			$errors[] = Errors::item('trl_actions_invalid', "Unknown action type \"{$type}\" (GET /registry/actions).", $path . '/type', null, 'unknown_type', $this->types->ids());
		}
		if (!$entry || !is_string($a['ref'] ?? null)) {
			foreach (is_string($type) && $this->types->has($type) ? $this->types->missing($a) : [] as $f) {
				$errors[] = Errors::item('trl_actions_invalid', "Action of type {$type} needs \"{$f}\".", $path . '/' . $f, null, 'required');
			}
		}
		if (is_string($a['messenger'] ?? null) && $this->messengers->get($a['messenger']) === null) {
			$errors[] = Errors::item('trl_actions_invalid', "Unknown messenger \"{$a['messenger']}\".", $path . '/messenger', null, 'unknown_messenger', array_keys($this->messengers->all()));
		}
		if (is_string($a['landing'] ?? null)) {
			$this->landing($a['landing'], $path . '/landing', $projectId, $landingId, $errors);
		}
		foreach (['url' => true, 'fallback' => false] as $f => $absolute) {
			if (!is_string($a[$f] ?? null) || $a[$f] === '') {
				continue;
			}
			// placeholders are filled at output: checked with a neutral value in their place
			$v = Url::normalize((string) preg_replace('/\{\{[^}]*\}\}/', 'x', $a[$f]));
			if (!ActionBuilder::safeLink($v) || ($absolute && !Url::isHttp($v))) {
				$errors[] = Errors::item('trl_actions_invalid', $absolute ? '"url" must be an absolute http(s) URL.' : '"fallback" must be an absolute http(s) URL, tel:, mailto: or a path from the site root.', $path . '/' . $f, null, 'unsafe_url');
			}
		}
	}

	private function landing(string $id, string $path, ?string $projectId, ?string $selfId, array &$errors): void
	{
		if ($this->landings === null) {
			return;
		}
		if ($id === $selfId) {
			$errors[] = Errors::item('trl_actions_invalid', 'A landing cannot link to itself here.', $path, $id, 'self');
			return;
		}
		if (ImportContext::pending($id)) {
			return;
		}
		$p = $this->project('landing', $id);
		if ($p === null) {
			$errors[] = Errors::item('trl_actions_invalid', "Landing {$id} does not exist.", $path, $id, 'not_found');
		} elseif ($projectId !== null && $p['project_id'] !== $projectId) {
			$errors[] = Errors::item('trl_actions_invalid', "Landing {$id} belongs to another project (link to it with an action of type external).", $path, $id, 'foreign_project');
		}
	}

	private function resource(string $id, string $type, string $path, ?string $projectId, array &$errors): void
	{
		if ($this->resources === null || ImportContext::pending($id)) {
			return;
		}
		$r = $this->project('resource', $id);
		if ($r === null) {
			$errors[] = Errors::item('trl_actions_invalid', "Resource {$id} does not exist.", $path, $id, 'not_found');
		} elseif ($r['type'] !== $type) {
			$errors[] = Errors::item('trl_actions_invalid', "Resource {$id} is of type {$r['type']}, expected {$type}.", $path, $id, 'wrong_type', [$type]);
		} elseif ($projectId !== null && $r['project_id'] !== $projectId) {
			$errors[] = Errors::item('trl_actions_invalid', "Resource {$id} belongs to another project.", $path, $id, 'foreign_project');
		}
	}

	/** @return array{project_id:string, type:string}|null */
	private function project(string $kind, string $id): ?array
	{
		$k = $kind . ':' . $id;
		if (!isset($this->cache[$k])) {
			try {
				$r = $kind === 'landing' ? $this->landings?->get($id) : $this->resources?->get($id);
			} catch (TrlException $e) {
				if ($e->errorCode === 'trl_not_found') {
					return null; // not kept: it may be created later in the same request
				}
				throw $e;
			}
			if (!is_array($r)) {
				return null;
			}
			$this->cache[$k] = ['project_id' => (string) ($r['project_id'] ?? ''), 'type' => (string) ($r['type'] ?? '')];
		}
		return $this->cache[$k];
	}
}
