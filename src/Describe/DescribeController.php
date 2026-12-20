<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\Builder;

/**
 * Self-description routes of the Describe module: GET /openapi and GET /registry/examples.
 * The core serves GET /, /schema, /schema/{name}, /defaults, /registry/errors; modules — their registries
 * (components, styles, actions, integrations, events, resource types, inheritable settings).
 */
final class DescribeController extends Controller
{
	public function register(): void
	{
		$t = ['describe'];
		$this->route('/openapi', 'GET', [$this, 'openapi'], [
			'response' => 'openapi-document', 'summary' => 'OpenAPI 3.1 of the installed module: every route with parameters, request and response schemas, all JSON Schemas (components.schemas), common parameters, errors.',
			'tags' => $t,
		]);
		$this->route('/registry/examples', 'GET', [$this, 'examples'], [
			'response' => 'example-list', 'summary' => 'Checked example objects by entity: request bodies of the main operations (project, full landing in one request, patches, components, library component, batches, resources, events, JSON-LD graph, font and media uploads, template, redirect, language group, publish, unpublish, preview link, defaults), each validated against the installed schemas ("valid", "errors").',
			'tags' => $t,
			'query' => ['entity' => 'project | landing | component | batch | resource | font | media | template | redirect | lang-group | defaults', 'id' => 'one example by id'],
		]);
	}

	public function openapi(): \WP_REST_Response
	{
		return $this->respond($this->c->get(Builder::class)->build());
	}

	public function examples(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->queryString($r, 'id');
		$items = $this->c->get(Examples::class)->all($this->queryString($r, 'entity'), $id);
		if ($items === [] && $id !== null) {
			throw TrlException::notFound('Example', $id);
		}
		return $this->respond($items);
	}
}
