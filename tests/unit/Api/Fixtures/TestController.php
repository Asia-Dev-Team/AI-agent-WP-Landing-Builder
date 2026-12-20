<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api\Fixtures;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Контроллер для тестов базового Controller и POST /batch: открывает защищённые помощники и
 * регистрирует маршруты «элементов» (таблица wp_trl_items в TrlCoreTestDb) и служебные маршруты.
 *
 *   POST   /items              создать, 201 + ETag + Location + лишний заголовок X-Debug; afterCommit → $effects;
 *                               тело {"status": 4xx|5xx, "code": …} — запись сделана, ответ-ошибка (откат — дело ядра);
 *                               {"throw": "код"} — запись сделана, затем TrlException
 *   GET    /items/{id}         прочитать
 *   PATCH  /items/{id}         изменить с If-Match (requireRevision), тело {n}
 *   DELETE /items/{id}         удалить (X-Agent-Confirm проверяет ядро; обработчик сам не проверяет)
 *   DELETE /things/{thing_id}  meta confirm = thing_id
 *   GET|POST|PUT|PATCH|DELETE /echo (confirm = false), GET /echo/{a}/{b}  вернуть метод, маршрут, параметры, заголовки, тело
 *   POST   /fail               422 trl_validation_failed;  POST /boom — \RuntimeException (500)
 *   POST   /nobatch            маршрут с batch = false (tx = false, без dry_run)
 *   POST   /files              не-tx маршрут (batch = false), пишет запись без транзакции; dry_run = true — сам
 *   GET    /list               respondList
 */
final class TestController extends Controller
{
    /** @var array<string, int> сколько раз вызван обработчик */
    public array $calls = [];

    /** @var list<string> выполненные afterCommit-эффекты */
    public array $effects = [];

    public function __construct(Container $c)
    {
        parent::__construct($c);
    }

    public function register(): void
    {
        $this->route('/items', 'POST', [$this, 'createItem'], ['summary' => 'Create item.', 'tags' => ['test']]);
        $this->route('/items/{id}', 'GET', [$this, 'getItem'], ['params' => ['id' => 'it_[0-9]+']]);
        $this->route('/items/{id}', ['patch'], [$this, 'patchItem'], ['params' => ['id' => 'it_[0-9]+']]);
        $this->route('/items/{id}', 'DELETE', [$this, 'deleteItem'], ['params' => ['id' => 'it_[0-9]+']]);
        $this->route('/things/{thing_id}', 'DELETE', [$this, 'echo'], ['confirm' => 'thing_id']);
        $this->route('/echo', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], [$this, 'echo'], ['confirm' => false]);
        $this->route('/echo/{a}/{b}', 'GET', [$this, 'echo']);
        $this->route('/fail', 'POST', [$this, 'fail']);
        $this->route('/boom', 'POST', [$this, 'boom']);
        $this->route('/nobatch', 'POST', [$this, 'echo'], ['batch' => false]);
        $this->route('/files', 'POST', [$this, 'files'], ['batch' => false, 'dry_run' => true]);
        $this->route('/list', 'GET', [$this, 'list']);
    }

    /** Открытый route() для тестов регистрации. */
    public function addRoute(string $template, string|array $methods, callable $handler, array $meta = []): void
    {
        $this->route($template, $methods, $handler, $meta);
    }

    public function createItem(\WP_REST_Request $r): \WP_REST_Response
    {
        global $wpdb;
        $this->calls['create'] = ($this->calls['create'] ?? 0) + 1;
        $body = $this->body($r);
        $n = count($wpdb->rows('wp_trl_items')) + 1;
        $item = ['id' => 'it_' . $n, 'revision' => 1, 'n' => $body['n'] ?? 0, 'tags' => $body['tags'] ?? []];
        $wpdb->insert('wp_trl_items', ['id' => $item['id'], 'revision' => 1, 'n' => (int) $item['n']]);
        Tx::afterCommit(function () use ($item): void {
            $this->effects[] = 'created ' . $item['id'];
        });
        if (isset($body['throw'])) {
            throw new TrlException((string) $body['throw']);
        }
        if (isset($body['status'])) {
            return new \WP_REST_Response(['code' => $body['code'] ?? 'trl_conflict', 'message' => 'Failed.', 'data' => ['status' => (int) $body['status']]], (int) $body['status']);
        }
        $resp = $this->respondEntity($item, 201);
        $resp->header('Location', rest_url(self::NS . '/items/' . $item['id']));
        $resp->header('X-Debug', 'dropped');
        return $resp;
    }

    /** Не-tx маршрут: запись без транзакции (как загрузка файла), ?dry_run=1 — сам ничего не пишет. */
    public function files(\WP_REST_Request $r): \WP_REST_Response
    {
        global $wpdb;
        $this->calls['files'] = ($this->calls['files'] ?? 0) + 1;
        $body = $this->body($r);
        $dry = $this->isDryRun($r);
        $id = 'f_' . (count($wpdb->rows('wp_trl_items')) + 1);
        if (!$dry) {
            $wpdb->insert('wp_trl_items', ['id' => $id, 'revision' => 1, 'n' => (int) ($body['n'] ?? 0)]);
        }
        if (isset($body['status'])) {
            return new \WP_REST_Response(['code' => 'trl_conflict', 'message' => 'Failed.', 'data' => ['status' => (int) $body['status']]], (int) $body['status']);
        }
        return $this->respond(['id' => $id, 'in_tx' => Tx::active(), 'dry_run' => $dry], 201);
    }

    public function getItem(\WP_REST_Request $r): \WP_REST_Response
    {
        return $this->respondEntity($this->load((string) $r->get_url_params()['id']));
    }

    public function patchItem(\WP_REST_Request $r): \WP_REST_Response
    {
        global $wpdb;
        $id = (string) $r->get_url_params()['id'];
        $item = $this->load($id);
        $this->requireRevision($r, $item['revision'], $id);
        $body = $this->body($r);
        $item['n'] = (int) ($body['n'] ?? $item['n']);
        $item['revision']++;
        $wpdb->update('wp_trl_items', ['n' => $item['n'], 'revision' => $item['revision']], ['id' => $id]);
        return $this->respondEntity($item);
    }

    public function deleteItem(\WP_REST_Request $r): array
    {
        global $wpdb;
        $id = (string) $r->get_url_params()['id'];
        $this->load($id);
        $wpdb->delete('wp_trl_items', ['id' => $id]);
        return ['deleted' => true, 'id' => $id];
    }

    public function echo(\WP_REST_Request $r): array
    {
        $this->calls['echo'] = ($this->calls['echo'] ?? 0) + 1;
        $headers = [];
        foreach ($r->get_headers() as $k => $v) {
            $headers[$k] = implode(',', $v);
        }
        return [
            'method' => $r->get_method(),
            'route' => $r->get_route(),
            'url' => $r->get_url_params(),
            'query' => $r->get_query_params(),
            'headers' => $headers,
            'raw' => $r->get_body(),
            'body' => $this->body($r),
            'dry_run' => $this->isDryRun($r),
            'in_tx' => Tx::active(),
        ];
    }

    public function fail(\WP_REST_Request $r): never
    {
        throw TrlException::of('trl_validation_failed', 'Bad n.', '/n', null, 'minimum', [1]);
    }

    public function boom(\WP_REST_Request $r): never
    {
        throw new \RuntimeException('secret path /srv/app/db-password-here');
    }

    public function list(\WP_REST_Request $r): \WP_REST_Response
    {
        $p = $this->paging($r);
        $all = range(1, 45);
        return $this->respondList(array_slice($all, $p['offset'], $p['per_page']), count($all), $p['page'], $p['per_page']);
    }

    // ---------------------------------------------------------------- открытые помощники базового класса

    public function callBody(\WP_REST_Request $r): array
    {
        return $this->body($r);
    }

    public function callIsDryRun(\WP_REST_Request $r): bool
    {
        return $this->isDryRun($r);
    }

    public function callQueryString(\WP_REST_Request $r, string $name): ?string
    {
        return $this->queryString($r, $name);
    }

    public function callIfMatch(\WP_REST_Request $r): ?int
    {
        return $this->ifMatch($r);
    }

    public function callRequireRevision(\WP_REST_Request $r, int $current, string $id): void
    {
        $this->requireRevision($r, $current, $id);
    }

    public function callConfirmDelete(\WP_REST_Request $r, string $id): void
    {
        $this->confirmDelete($r, $id);
    }

    /** @return array{page:int, per_page:int, offset:int} */
    public function callPaging(\WP_REST_Request $r): array
    {
        return $this->paging($r);
    }

    public function callRespond(mixed $data, int $status = 200, array $headers = []): \WP_REST_Response
    {
        return $this->respond($data, $status, $headers);
    }

    public function callRespondEntity(array $entity, int $status = 200): \WP_REST_Response
    {
        return $this->respondEntity($entity, $status);
    }

    public function callRespondList(array $items, int $total, int $page, int $perPage): \WP_REST_Response
    {
        return $this->respondList($items, $total, $page, $perPage);
    }

    /** @return array{id:string, revision:int, n:int} */
    private function load(string $id): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM wp_trl_items WHERE id = %s', $id), ARRAY_A);
        if (!$row) {
            throw TrlException::notFound('Item', $id);
        }
        return ['id' => $row['id'], 'revision' => (int) $row['revision'], 'n' => (int) $row['n']];
    }
}
