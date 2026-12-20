<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe\Fixture;

use AsiaDevTeam\LandingBuilder\Api\Controller;

/**
 * Маршруты-образцы для генератора OpenAPI: все виды метаданных route() (параметры пути с шаблонами,
 * подсказки query строкой и схемой, список с пагинацией, схемы запроса и ответа, PATCH, DELETE с
 * подтверждением по другому параметру, маршрут без dry_run и вне /batch, загрузка multipart / файлом, маршрут без
 * идемпотентности, ссылка на незарегистрированную схему, маршрут без схем).
 */
final class SampleController extends Controller
{
	/** Включить маршрут со ссылкой на незарегистрированную схему запроса. */
	public bool $withMissingSchema = false;

	/** Повторить маршрут GET /widgets/{id} под другим именем параметра. */
	public bool $withDuplicate = false;

	public function register(): void
	{
		$id = ['id' => 'wdg_[0-9a-z]{4}'];
		$this->route('/widgets', 'GET', [$this, 'ok'], [
			'summary' => 'List widgets.',
			'tags' => ['widgets'],
			'response' => 'widget',
			'query' => ['search' => 'substring of the name', 'color' => ['enum' => ['red', 'blue']], 'page' => 'page', 'per_page' => 'size'],
		]);
		$this->route('/widgets', 'POST', [$this, 'ok'], ['summary' => 'Create a widget.', 'tags' => ['widgets'], 'request' => 'widget-create', 'response' => 'widget']);
		$this->route('/widgets/{id}', 'GET', [$this, 'ok'], ['summary' => 'A widget.', 'tags' => ['widgets'], 'response' => 'widget', 'params' => $id, 'description' => 'Longer text.']);
		$this->route('/widgets/{id}', 'PATCH', [$this, 'ok'], ['summary' => 'Change a widget. If-Match.', 'tags' => ['widgets'], 'request' => 'widget-patch', 'response' => 'widget', 'params' => $id]);
		$this->route('/widgets/{id}', 'DELETE', [$this, 'ok'], ['summary' => 'Delete a widget (If-Match).', 'tags' => ['widgets'], 'response' => 'widget', 'params' => $id]);
		$this->route('/boxes/{box}/widgets/{wid}', 'DELETE', [$this, 'ok'], ['summary' => 'Remove from a box.', 'tags' => ['boxes'], 'response' => 'widget', 'params' => ['box' => 'box_[0-9]+', 'wid' => '[a-z]+'], 'confirm' => 'wid']);
		$this->route('/boxes/{box}/upload', 'POST', [$this, 'ok'], ['summary' => 'Upload a file into a box. If-Match: box revision.', 'tags' => ['boxes'], 'request' => 'box-upload', 'response' => 'widget', 'params' => ['box' => 'box_[0-9]+'], 'batch' => false]);
		$this->route('/boxes/{box}/scan', 'POST', [$this, 'ok'], ['summary' => 'Scan with own dry run.', 'tags' => ['boxes'], 'request' => 'no-body', 'response' => 'widget', 'params' => ['box' => 'box_[0-9]+'], 'batch' => false, 'dry_run' => true, 'idempotent' => false]);
		if ($this->withMissingSchema) {
			$this->route('/broken', 'POST', [$this, 'ok'], ['summary' => 'Broken.', 'tags' => ['boxes'], 'request' => 'no-such-schema', 'response' => 'widget']);
			$this->route('/bare', 'POST', [$this, 'ok'], ['summary' => 'No schemas at all.', 'tags' => ['boxes']]);
		}
		if ($this->withDuplicate) {
			$this->route('/widgets/{wid}', 'GET', [$this, 'ok'], ['summary' => 'Same path, other name.', 'tags' => ['widgets'], 'response' => 'widget']);
			$this->route('/widgets/{wid}', 'PUT', [$this, 'ok'], ['summary' => 'Other method, other name.', 'tags' => ['widgets'], 'response' => 'widget']);
		}
	}

	public function ok(): array
	{
		return ['ok' => true];
	}
}
