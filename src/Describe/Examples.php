<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe;

use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Checked example objects by entity, served by
 * GET /registry/examples. Every example is validated on each request against the schema installed now —
 * "valid": true means the body passes the request schema of its route in this installation (for a landing
 * also the full document: sections filled with their defaults, schema landing-document). An example whose
 * schema or route is not installed (the module is absent) is listed with "available": false. GET /openapi
 * puts the valid ones into the request bodies of their routes.
 *
 * Examples: project; full landing in one request; JSON Patch / Merge Patch of a landing; component operations
 * and a library component; batches (project and landing, two counters of one analytics provider); resources
 * (variables, shared action, design set); events with several recipients; own JSON-LD graph; font and media
 * uploads; template; redirect; language group; publish, unpublish, preview link; defaults override; visibility of
 * components (consent banner with chains, a "show and remember" button). Component types carry their own
 * example nodes in GET /registry/components (not repeated here).
 *
 * IDs in examples are syntactically valid placeholders: replace them with real IDs.
 */
final class Examples
{
	public const PROJECT_ID = 'prj_01jgx7v9c4qz8m3n5k2w6r0t1y';
	public const LANDING_ID = 'lnd_01jgx7vb2p8d4f6h9k1m3q5s7v';
	public const LANDING_ID_DE = 'lnd_01jgx7vc6r8t0w2y4a6c8e0g2j';
	public const COUNTER_ID = 'res_01jgx7ve4m6p8r0t2v4x6z8b0d';
	public const COUNTER2_ID = 'res_01jgx7vf6q8s0u2w4y6a8c0e2g';
	public const LIBRARY_ID = 'res_01jgx7vg8t0v2x4z6b8d0f2h4j';

	public function __construct(private readonly Container $c)
	{
	}

	/**
	 * @return list<array<string, mixed>> {id, entity, title, description, route, schema, content_type?, value,
	 *   source, available, valid, errors}
	 */
	public function all(?string $entity = null, ?string $id = null): array
	{
		$out = [];
		foreach ($this->curated() as $ex) {
			if (($entity !== null && $ex['entity'] !== $entity) || ($id !== null && $ex['id'] !== $id)) {
				continue;
			}
			$out[] = $this->check($ex);
		}
		return $out;
	}

	// ---------------------------------------------------------------- checking

	/** @param array<string, mixed> $ex */
	private function check(array $ex): array
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		$documentPath = $ex['document_path'] ?? null;
		$payloadChecks = $ex['payload_checks'] ?? [];
		unset($ex['document_path'], $ex['payload_checks']);
		$ex += ['source' => 'describe', 'content_type' => 'application/json'];
		$name = $ex['schema'];
		if (!$this->routeExists((string) $ex['route'])) {
			return $ex + ['available' => false, 'valid' => null, 'errors' => [['path' => null, 'message' => "Route {$ex['route']} is not installed (its module is absent).", 'reason' => 'route_missing']]];
		}
		if (!$schemas->has($name)) {
			return $ex + ['available' => false, 'valid' => null, 'errors' => [['path' => null, 'message' => "Schema \"{$name}\" is not installed (its module is absent).", 'reason' => 'schema_missing']]];
		}
		$errors = $this->validate($name, $ex['value']);
		if (is_array($documentPath)) {
			$doc = $ex['value'];
			foreach ($documentPath as $k) {
				$doc = is_array($doc) ? ($doc[$k] ?? null) : null;
			}
			if (is_array($doc)) {
				$prefix = '/' . implode('/', $documentPath);
				foreach ($this->validateDocument($doc) as $e) {
					$e['path'] = $prefix . ($e['path'] ?? '');
					$errors[] = $e;
				}
			}
		}
		foreach ($payloadChecks as [$payloadSchema, $pointer]) {
			if (!$schemas->has($payloadSchema)) {
				$errors[] = ['path' => $pointer, 'message' => "Schema \"{$payloadSchema}\" is not installed: the payload is not checked.", 'reason' => 'schema_missing'];
				continue;
			}
			$value = $ex['value'];
			foreach (explode('/', ltrim($pointer, '/')) as $k) {
				$value = is_array($value) ? ($value[$k] ?? null) : null;
			}
			foreach ($this->validate($payloadSchema, $value) as $e) {
				$e['path'] = $pointer . ($e['path'] ?? '');
				$errors[] = $e;
			}
		}
		return $ex + ['available' => true, 'valid' => $errors === [], 'errors' => $errors];
	}

	/** Is "METHOD /template" a route of the registry? */
	private function routeExists(string $route): bool
	{
		[$method, $template] = array_pad(explode(' ', $route, 2), 2, '');
		foreach ($this->c->get(Routes::class)->all() as $r) {
			if ($r['template'] === $template && in_array($method, (array) $r['methods'], true)) {
				return true;
			}
		}
		return false;
	}

	/** @return list<array{path:?string, message:string, reason:?string}> */
	private function validate(string $schema, mixed $value): array
	{
		try {
			$items = $this->c->get(SchemaRegistry::class)->validate($schema, $value);
		} catch (\LogicException | TrlException) {
			return [['path' => null, 'message' => "The schema \"{$schema}\" could not be applied.", 'reason' => 'schema_error']];
		}
		return array_map(static fn (array $i): array => ['path' => $i['path'], 'message' => $i['message'], 'reason' => $i['reason']], $items);
	}

	/** The document as the store would see it: upgraded, missing sections filled with defaults. */
	private function validateDocument(array $doc): array
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		if (!$schemas->has(Document::SCHEMA_NAME)) {
			return [];
		}
		try {
			$full = $this->c->get(Document::class)->upgrade($doc);
		} catch (TrlException) {
			return [['path' => null, 'message' => 'The document cannot be upgraded to the current format.', 'reason' => 'upgrade']];
		}
		return $this->validate(Document::SCHEMA_NAME, $full);
	}

	// ---------------------------------------------------------------- curated examples

	/** @return list<array<string, mixed>> */
	private function curated(): array
	{
		$list = [
			[
				'id' => 'project-create',
				'entity' => 'project',
				'title' => 'New project',
				'description' => 'A container of landings and shared resources. external_id — your ID (GET /projects/by-external/{external_id}).',
				'route' => 'POST /projects',
				'schema' => 'project-create',
				'value' => ['name' => 'Bike rental', 'external_id' => 'project-bike-rental', 'note' => 'Created by the agent'],
			],
			[
				'id' => 'landing-create-full',
				'entity' => 'landing',
				'title' => 'Full landing in one request',
				'description' => 'The whole document in one POST — meta, public path, variables, tokens, SEO, indexing, component tree with adaptive styles. Missing sections get their defaults. The landing is created as a draft. Upload media first (POST /media/upload) and reference them by attachment ID.',
				'route' => 'POST /landings',
				'schema' => 'landing-create',
				'value' => self::landingBody(),
				'document_path' => ['document'],
			],
			[
				'id' => 'landing-json-patch',
				'entity' => 'landing',
				'title' => 'Change one field by stable node id (JSON Patch)',
				'description' => 'PATCH /landings/{id} with Content-Type: application/json-patch+json and If-Match: "<revision>". Only the listed fields change.',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'json-patch',
				'content_type' => 'application/json-patch+json',
				'value' => [
					['op' => 'test', 'path' => '/tree/nodes/title/type', 'value' => 'heading'],
					['op' => 'replace', 'path' => '/tree/nodes/title/content/text', 'value' => 'City bike rental — open 24/7'],
					['op' => 'replace', 'path' => '/variables/price/value', 'value' => 1100],
				],
			],
			[
				'id' => 'landing-merge-patch',
				'entity' => 'landing',
				'title' => 'Change part of the document (JSON Merge Patch)',
				'description' => 'PATCH /landings/{id} with Content-Type: application/json (or application/merge-patch+json) and If-Match. Objects merge, null removes a key (resets an override to the inherited value).',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'landing-patch',
				'value' => ['tree' => ['nodes' => ['lead' => ['content' => ['text' => 'Pick up a bike at the station, return it anywhere in the city.']]]], 'variables' => ['price' => ['value' => 1100]]],
			],
			[
				'id' => 'component-create',
				'entity' => 'component',
				'title' => 'Add a component to the tree',
				'description' => 'POST /landings/{landing}/components with If-Match: "<landing revision>". The node gets the id you give (unique in the landing).',
				'route' => 'POST /landings/{landing}/components',
				'schema' => 'component-create',
				'value' => ['parent' => 'hero', 'index' => 2, 'node' => ['id' => 'note', 'type' => 'text', 'tag' => 'p', 'content' => ['text' => 'Open around the clock.']], 'note' => 'Add a note under the lead'],
			],
			[
				'id' => 'component-patch',
				'entity' => 'component',
				'title' => 'Change properties of one component',
				'description' => 'PATCH /landings/{landing}/components/{id} with Content-Type: application/json-patch+json and If-Match: "<landing revision>": paths are relative to the node.',
				'route' => 'PATCH /landings/{landing}/components/{id}',
				'schema' => 'json-patch',
				'content_type' => 'application/json-patch+json',
				'value' => [
					['op' => 'replace', 'path' => '/style/base/color', 'value' => '#fff'],
					['op' => 'replace', 'path' => '/content/text', 'value' => 'Message us on WhatsApp'],
				],
			],
			[
				'id' => 'component-batch',
				'entity' => 'component',
				'title' => 'Several component changes in one request',
				'description' => 'POST /landings/{landing}/components/batch with If-Match: applied in order, saved once (all or nothing).',
				'route' => 'POST /landings/{landing}/components/batch',
				'schema' => 'component-batch',
				'value' => ['operations' => [
					['op' => 'patch', 'id' => 'title', 'patch' => [['op' => 'replace', 'path' => '/content/text', 'value' => 'A bike in 5 minutes']]],
					['op' => 'patch', 'id' => 'lead', 'merge' => ['visibility' => ['bp' => ['md' => true]]]],
					['op' => 'move', 'id' => 'cta', 'parent' => 'hero', 'index' => 1],
				], 'note' => 'Hero copy update'],
			],
			[
				'id' => 'batch-project-and-landing',
				'entity' => 'batch',
				'title' => 'Project and landing in one atomic request',
				'description' => 'POST /batch: operations run in order in one transaction; "${project:/id}" is the id from the result of the operation "project". Counts as one request for the request limit of the agent door.',
				'route' => 'POST /batch',
				'schema' => 'batch',
				'value' => ['atomic' => true, 'operations' => [
					['id' => 'project', 'method' => 'POST', 'path' => '/projects', 'body' => ['name' => 'Spring sale (demo)', 'external_id' => 'project-spring-sale']],
					['id' => 'landing', 'method' => 'POST', 'path' => '/landings', 'body' => ['project_id' => '${project:/id}', 'name' => 'Spring sale — landing', 'document' => ['meta' => ['lang' => 'en'], 'route' => ['path' => '/spring-sale-demo/']]]],
					['method' => 'GET', 'path' => '/landings/${landing:/id}/computed'],
				]],
			],
			[
				'id' => 'resource-variables',
				'entity' => 'resource',
				'title' => 'Shared variables of a project',
				'description' => 'POST /resources, type "variables": landings that list the resource in uses.resources inherit these variables ({{var.phone}} in strings, {"$var": "phone"} as a value).',
				'route' => 'POST /resources',
				'schema' => 'resource-create',
				'value' => ['project_id' => self::PROJECT_ID, 'type' => 'variables', 'key' => 'contacts', 'payload' => ['description' => 'Contacts of the rental desk', 'variables' => [
					'phone' => ['type' => 'string', 'value' => '+1 555 0100'],
					'price_from' => ['type' => 'number', 'value' => 12, 'description' => 'Price from, USD'],
				]]],
				'payload_checks' => [['resource-variables', '/payload']],
			],
			[
				'id' => 'template-from-landing',
				'entity' => 'template',
				'title' => 'Template from a landing',
				'description' => 'POST /templates: you choose the parts; the public path, canonical, external IDs are never part of a template.',
				'route' => 'POST /templates',
				'schema' => 'template-create',
				'value' => ['name' => 'Rental landing', 'from_landing' => self::LANDING_ID, 'parts' => ['structure', 'content', 'styles']],
			],
			[
				'id' => 'landing-from-template',
				'entity' => 'landing',
				'title' => 'Landing from a template',
				'description' => 'POST /landings/from-template: selective transfer of parts; "dropped" in the answer lists what was not transferred.',
				'route' => 'POST /landings/from-template',
				'schema' => 'landing-from-template',
				'value' => ['template_id' => 'tpl_01jgx7vd8s0v2x4z6b8d0f2h4k', 'project_id' => self::PROJECT_ID, 'name' => 'Bike rental downtown', 'parts' => ['structure', 'content', 'styles'], 'overrides' => ['route' => ['path' => '/bike-rental-downtown/']]],
			],
			[
				'id' => 'redirect-create',
				'entity' => 'redirect',
				'title' => 'Redirect',
				'description' => 'POST /redirects: the source is checked like a landing path (it cannot take an existing address of the site).',
				'route' => 'POST /redirects',
				'schema' => 'redirect-input',
				'value' => ['source' => '/old-rental/', 'target' => ['landing_id' => self::LANDING_ID], 'status' => 301],
			],
			[
				'id' => 'lang-group-create',
				'entity' => 'lang-group',
				'title' => 'Language versions',
				'description' => 'POST /lang-groups: landings of one project in several languages (any URL structure); hreflang and x-default are built from the group.',
				'route' => 'POST /lang-groups',
				'schema' => 'lang-group-input',
				'value' => ['project_id' => self::PROJECT_ID, 'name' => 'Bike rental', 'members' => [
					['landing_id' => self::LANDING_ID, 'lang' => 'en', 'x_default' => true],
					['landing_id' => self::LANDING_ID_DE, 'lang' => 'de'],
				]],
			],
			[
				'id' => 'component-from-library',
				'entity' => 'component',
				'title' => 'Insert a library component',
				'description' => 'POST /landings/{landing}/components with If-Match: from_library.ref — a resource of type "component" of the same project (POST /landings/{landing}/components/{id}/save-to-library makes one); mode linked — the instance follows the resource, overrides — per node of the component.',
				'route' => 'POST /landings/{landing}/components',
				'schema' => 'component-create',
				'value' => ['parent' => 'hero', 'from_library' => ['ref' => self::LIBRARY_ID, 'mode' => 'linked'], 'note' => 'Shared WhatsApp button'],
			],
			[
				'id' => 'resource-action',
				'entity' => 'resource',
				'title' => 'Shared action of a project',
				'description' => 'POST /resources, type "action": landings use it in their actions section as {"ref": "res_…"} and bind it to nodes (node.actions). Types and fields — GET /registry/actions.',
				'route' => 'POST /resources',
				'schema' => 'resource-create',
				'value' => ['project_id' => self::PROJECT_ID, 'type' => 'action', 'key' => 'whatsapp', 'payload' => ['type' => 'messenger', 'name' => 'WhatsApp', 'messenger' => 'whatsapp', 'to' => '+15550100000', 'message' => 'Hello! I would like to rent a bike.', 'open' => 'new']],
				'payload_checks' => [['resource-action', '/payload']],
			],
			[
				'id' => 'resource-design',
				'entity' => 'resource',
				'title' => 'Design set of a project',
				'description' => 'POST /resources, type "design": tokens, breakpoints, rules and keyframes shared by the landings that list the resource in uses.resources. Properties — GET /registry/styles.',
				'route' => 'POST /resources',
				'schema' => 'resource-create',
				'value' => ['project_id' => self::PROJECT_ID, 'type' => 'design', 'key' => 'brand', 'payload' => [
					'tokens' => ['brand' => '#0a7cff', 'radius' => '12px'],
					'breakpoints' => ['tablet' => '600px'],
					'rules' => [['selector' => '.btn', 'base' => ['border-radius' => 'var(--radius)'], 'states' => ['hover' => ['filter' => 'brightness(1.1)']]]],
					'keyframes' => ['pop' => ['to' => ['transform' => 'scale(1.05)']]],
				]],
				'payload_checks' => [['resource-design', '/payload']],
			],
			[
				'id' => 'batch-two-counters',
				'entity' => 'batch',
				'title' => 'Two counters of one analytics provider',
				'description' => 'POST /batch with two resources of type "integration" of the same provider and different public ids: scope project — every landing of the project inherits both, both are initialized. Providers — GET /registry/integrations.',
				'route' => 'POST /batch',
				'schema' => 'batch',
				'value' => ['atomic' => true, 'operations' => [
					['id' => 'ym_main', 'method' => 'POST', 'path' => '/resources', 'body' => ['project_id' => self::PROJECT_ID, 'type' => 'integration', 'key' => 'ym-main', 'payload' => ['provider' => 'yandex_metrika', 'name' => 'Main counter', 'public_id' => '12345678', 'scope' => 'project', 'order' => 10, 'init' => ['webvisor' => true]]]],
					['id' => 'ym_ads', 'method' => 'POST', 'path' => '/resources', 'body' => ['project_id' => self::PROJECT_ID, 'type' => 'integration', 'key' => 'ym-ads', 'payload' => ['provider' => 'yandex_metrika', 'name' => 'Ads counter', 'public_id' => '87654321', 'scope' => 'project', 'order' => 20, 'load' => ['trigger' => 'interaction']]]],
				]],
			],
			[
				'id' => 'landing-events',
				'entity' => 'landing',
				'title' => 'Event with several recipients',
				'description' => 'PATCH /landings/{id} (JSON Merge Patch, If-Match): a click on the nodes with role "cta" goes to both counters under their own names, the second one without the parameter "campaign". Types, placeholders and repeat modes — GET /registry/events.',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'landing-patch',
				'value' => ['events' => ['evt_wa' => [
					'name' => 'whatsapp_click', 'type' => 'click',
					'targets' => ['roles' => ['cta']],
					'params' => ['place' => '{{node.id}}', 'lang' => '{{page.lang}}', 'campaign' => '{{visit.utm_campaign}}'],
					'repeat' => ['mode' => 'every', 'interval_ms' => 2000],
					'recipients' => [
						['connection' => self::COUNTER_ID, 'event_name' => 'wa_click'],
						['connection' => self::COUNTER2_ID, 'event_name' => 'wa_click_ads', 'params_map' => ['campaign' => false]],
					],
				]]],
			],
			[
				'id' => 'landing-consent-banner',
				'entity' => 'landing',
				'title' => 'Consent banner: allow / refuse, then hide',
				'description' => 'PATCH /landings/{id} (JSON Merge Patch, If-Match) over the full landing example: the banner is ordinary nodes (any design and text). In the HTML it is hidden (visibility.initial: hidden — also without JavaScript); before the first paint it is shown while the visitor has no decision (visibility.when: consent not_saved, category all). Each button runs its actions in order (chain): consent, then hide. The decision itself is kept by the consent mechanism per project (trl_consent:<project_id>): after a reload and on other landings of the project the banner stays hidden; a landing of another project asks again. Check: GET /landings/{id}/validate, GET /landings/{id}/html (hidden, <script id="trl-visibility"> in <head>).',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'landing-patch',
				'value' => ['actions' => [
					'consent_ok' => ['type' => 'consent', 'name' => 'Cookies: allow', 'consent' => ['grant' => ['all']]],
					'consent_no' => ['type' => 'consent', 'name' => 'Cookies: refuse', 'consent' => ['deny' => ['all']]],
					'consent_hide' => ['type' => 'hide', 'target' => 'consent_banner'],
				], 'tree' => ['nodes' => [
					'main' => ['children' => ['hero', 'consent_banner']],
					'consent_banner' => [
						'id' => 'consent_banner', 'type' => 'section', 'tag' => 'aside', 'parent' => 'main', 'children' => ['consent_text', 'consent_allow', 'consent_refuse'],
						'attrs' => ['aria-label' => 'Cookies'],
						'visibility' => ['initial' => 'hidden', 'when' => [['consent' => 'not_saved', 'category' => 'all']]],
					],
					'consent_text' => ['id' => 'consent_text', 'type' => 'text', 'tag' => 'p', 'parent' => 'consent_banner', 'content' => ['text' => 'We use cookies for analytics.']],
					'consent_allow' => ['id' => 'consent_allow', 'type' => 'button', 'parent' => 'consent_banner', 'content' => ['text' => 'Allow'], 'actions' => ['consent_ok', 'consent_hide']],
					'consent_refuse' => ['id' => 'consent_refuse', 'type' => 'button', 'parent' => 'consent_banner', 'content' => ['text' => 'Refuse'], 'actions' => ['consent_no', 'consent_hide']],
				]]],
				'payload_checks' => [['actions-section', '/actions'], ['node', '/tree/nodes/consent_banner'], ['node', '/tree/nodes/consent_text'], ['node', '/tree/nodes/consent_allow'], ['node', '/tree/nodes/consent_refuse']],
			],
			[
				'id' => 'landing-show-remember',
				'entity' => 'landing',
				'title' => 'Button "show a block" remembered between visits',
				'description' => 'PATCH /landings/{id} (JSON Merge Patch, If-Match) over the full landing example: the prices block is hidden in the HTML (visibility.initial); the button shows it and remembers that (show with persist → localStorage trl_vis:<project_id>) and sets the client variable prices_seen (set_var with persist → trl_var:<project_id>). On the next visit — and on other landings of the project with the same nodes and actions — the block is shown before the first paint and the button is hidden (visibility.when: prices_seen absent).',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'landing-patch',
				'value' => ['actions' => [
					'prices_show' => ['type' => 'show', 'target' => 'prices', 'persist' => true],
					'prices_seen' => ['type' => 'set_var', 'var' => ['name' => 'prices_seen', 'value' => true], 'persist' => true],
				], 'tree' => ['nodes' => [
					'hero' => ['children' => ['title', 'lead', 'cta', 'prices_btn', 'prices']],
					'prices_btn' => ['id' => 'prices_btn', 'type' => 'button', 'parent' => 'hero', 'content' => ['text' => 'Show prices'], 'actions' => ['prices_show', 'prices_seen'], 'visibility' => ['when' => [['var' => 'prices_seen', 'op' => 'absent']]]],
					'prices' => ['id' => 'prices', 'type' => 'text', 'tag' => 'p', 'parent' => 'hero', 'content' => ['text' => 'City bike — 12 USD a day, e-bike — 25 USD a day.'], 'visibility' => ['initial' => 'hidden']],
				]]],
				'payload_checks' => [['actions-section', '/actions'], ['node', '/tree/nodes/prices_btn'], ['node', '/tree/nodes/prices']],
			],
			[
				'id' => 'landing-jsonld-graph',
				'entity' => 'landing',
				'title' => 'Own JSON-LD graph',
				'description' => 'PATCH /landings/{id} (JSON Merge Patch, If-Match): mode combined — the automatic graph of the page plus the nodes of the agent; {"$node"} takes a value from a component, {"$var"} — from a variable. Result — GET /landings/{id}/jsonld.',
				'route' => 'PATCH /landings/{id}',
				'schema' => 'landing-patch',
				'value' => ['jsonld' => ['mode' => 'combined', 'main_entity' => '#rental', 'graph' => [[
					'@type' => 'Service', '@id' => '#rental',
					'name' => ['$node' => 'title'],
					'areaServed' => ['@type' => 'City', 'name' => 'Springfield'],
					'offers' => ['@type' => 'Offer', 'price' => ['$var' => 'price'], 'priceCurrency' => 'USD'],
				]]]],
			],
			[
				'id' => 'font-upload',
				'entity' => 'font',
				'title' => 'Upload a font',
				'description' => 'POST /fonts (JSON; multipart — fields and one file "file"): a WOFF/WOFF2 face in base64; the font is a resource of type "font", landings list it in uses.resources and use var(--trl-font-<key>).',
				'route' => 'POST /fonts',
				'schema' => 'font-create',
				'value' => ['project_id' => self::PROJECT_ID, 'family' => 'Onest', 'key' => 'onest', 'faces' => [['data' => 'd09GMgABAAAAA…', 'filename' => 'onest-latin.woff2', 'weight' => '400', 'style' => 'normal']], 'fallback' => ['system-ui', 'sans-serif'], 'display' => 'swap'],
			],
			[
				'id' => 'media-upload',
				'entity' => 'media',
				'title' => 'Upload an image (JSON form)',
				'description' => 'POST /media/upload: content_base64 — the file in base64 (also multipart with the field "file", or the raw file with Content-Disposition). Reference it in a document as {"attachment": <id>}.',
				'route' => 'POST /media/upload',
				'schema' => 'media-upload-fields',
				'value' => ['filename' => 'bike-station.jpg', 'content_base64' => '/9j/4AAQSkZJRgABAQ…', 'project_id' => self::PROJECT_ID, 'alt' => 'Bike station', 'focal' => ['x' => 0.5, 'y' => 0.4]],
			],
			[
				'id' => 'landing-publish',
				'entity' => 'landing',
				'title' => 'Publish the working copy',
				'description' => 'POST /landings/{id}/publish, optional If-Match (revision of the working copy); ?dry_run=1 — checks, URL and changed dependencies without publishing.',
				'route' => 'POST /landings/{id}/publish',
				'schema' => 'publish-input',
				'value' => ['version' => 'working', 'note' => 'First publication'],
			],
			[
				'id' => 'landing-unpublish',
				'entity' => 'landing',
				'title' => 'Take a landing down with a redirect',
				'description' => 'POST /landings/{id}/unpublish: the address redirects to another landing (behavior 404 or 410 — a status page, target — an optional replacement link).',
				'route' => 'POST /landings/{id}/unpublish',
				'schema' => 'unpublish-input',
				'value' => ['behavior' => 'redirect', 'target' => ['landing_id' => self::LANDING_ID_DE], 'status' => 301, 'note' => 'Season is over'],
			],
			[
				'id' => 'preview-link',
				'entity' => 'landing',
				'title' => 'Preview link',
				'description' => 'POST /landings/{landing}/preview-links: a link to the working copy for an hour; the token is shown only in this answer.',
				'route' => 'POST /landings/{landing}/preview-links',
				'schema' => 'preview-link-create',
				'value' => ['version' => 'working', 'ttl' => 3600, 'note' => 'For the review'],
			],
			[
				'id' => 'defaults-patch',
				'entity' => 'defaults',
				'title' => 'Override constructor defaults',
				'description' => 'PATCH /defaults with If-Match: "<defaults revision>": {key: value}; null resets the key to its built-in default. Locked keys (security limits) are refused.',
				'route' => 'PATCH /defaults',
				'schema' => 'defaults-patch',
				'value' => ['api.per_page_default' => 50],
			],
		];
		return $list;
	}

	/** Body of POST /landings: the full landing in one request. */
	private static function landingBody(): array
	{
		$doc = [
			'meta' => ['lang' => 'en', 'region' => 'US', 'locale' => 'en_US', 'dir' => 'ltr'],
			'route' => ['path' => '/city-bike-rental/'],
			'variables' => [
				'price' => ['type' => 'number', 'value' => 12, 'description' => 'Price from, USD'],
				'phone' => ['type' => 'string', 'value' => '+1 555 0100'],
			],
			'tokens' => ['brand' => '#0a7', 'radius' => '12px'],
			'seo' => ['title' => 'City bike rental — from 12 USD a day', 'description' => 'Pick up at any station, fixed price, open around the clock.'],
			'indexing' => ['index' => true, 'follow' => true, 'sitemap' => true],
			'tree' => [
				'root' => 'page',
				'nodes' => [
					'page' => ['id' => 'page', 'type' => 'page', 'children' => ['main']],
					'main' => ['id' => 'main', 'type' => 'section', 'tag' => 'main', 'parent' => 'page', 'children' => ['hero']],
					'hero' => [
						'id' => 'hero', 'type' => 'section', 'tag' => 'section', 'parent' => 'main', 'anchor' => 'top',
						'attrs' => ['aria-labelledby' => 'title'],
						'children' => ['title', 'lead', 'cta'],
						'style' => [
							'base' => ['padding' => '3rem 1rem', 'text-align' => 'center'],
							'bp' => ['md' => ['base' => ['padding' => '6rem 2rem']]],
						],
					],
					'title' => ['id' => 'title', 'type' => 'heading', 'tag' => 'h1', 'parent' => 'hero', 'props' => ['level' => 1], 'anchor' => 'title', 'content' => ['text' => 'City bike rental']],
					'lead' => ['id' => 'lead', 'type' => 'text', 'tag' => 'p', 'parent' => 'hero', 'content' => ['text' => 'Pick up a bike in minutes. From {{var.price}} USD a day.']],
					'cta' => [
						'id' => 'cta', 'type' => 'button', 'tag' => 'a', 'parent' => 'hero',
						'content' => ['text' => 'Message us on WhatsApp', 'href' => 'https://wa.me/15550100000'],
						'style' => ['base' => ['background' => 'var(--brand)', 'color' => '#fff', 'padding' => '0.75rem 1.5rem', 'border-radius' => 'var(--radius)'], 'states' => ['hover' => ['opacity' => '0.9']]],
					],
				],
			],
		];
		return [
			'project_id' => self::PROJECT_ID,
			'name' => 'City bike rental',
			'external_id' => 'landing-city-bike-rental-en',
			'document' => $doc,
			'note' => 'First version',
		];
	}
}
