<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Db\DbModule;
use AsiaDevTeam\LandingBuilder\Db\Migrator;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Media\LcpHead;
use AsiaDevTeam\LandingBuilder\Media\MediaController;
use AsiaDevTeam\LandingBuilder\Media\MediaModule;
use AsiaDevTeam\LandingBuilder\Media\MediaService;
use AsiaDevTeam\LandingBuilder\Media\MetaStore;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeLibrary;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaRequest;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Подключение модуля: сервисы в контейнере, схемы, значения по умолчанию, коды ошибок, таблица и
 * миграция модуля, маршруты REST (метаданные для /batch и dry_run), разбор входа загрузки.
 */
#[CoversClass(MediaModule::class)]
#[CoversClass(MediaController::class)]
#[CoversClass(MetaStore::class)]
final class MediaModuleTest extends MediaTestCase
{
    private function container(): Container
    {
        $c = new Container();
        $c->instance(Container::class, $c);
        $c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
        $c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
        $c->set(Document::class, static fn (): Document => new Document());
        $c->set(Registry::class, static fn (): Registry => new Registry());
        $c->set(Routes::class, static fn (): Routes => new Routes());
        $c->set(Idempotency::class, static fn (Container $c): Idempotency => new Idempotency($c->get(Defaults::class)));
        $c->set(Batch::class, static fn (Container $c): Batch => new Batch($c->get(Routes::class), $c->get(Defaults::class)));
        $c->set(Jobs::class, static fn (Container $c): Jobs => new Jobs((float) $c->get(Defaults::class)->get('api.job_step_seconds')));
        $c->set(Pipeline::class, static fn (Container $c): Pipeline => new Pipeline($c));
        (new CoreModule())->register($c);
        (new DbModule())->register($c);
        (new MediaModule())->register($c);
        return $c;
    }

    public function testRegistration(): void
    {
        $c = $this->container();
        self::assertInstanceOf(MediaService::class, $c->get(MediaServiceInterface::class));
        self::assertSame($c->get(MediaService::class), $c->get(MediaServiceInterface::class));
        $schemas = $c->get(SchemaRegistry::class);
        foreach (['media-ref', 'media', 'media-patch', 'media-upload-fields', 'media-derivatives-request', 'media-usage-scan'] as $name) {
            self::assertTrue($schemas->has($name), $name);
        }
        self::assertSame([], $schemas->validate('media-derivatives-request', ['variants' => [['width' => 10, 'crop' => ['aspect' => '1:1'], 'focal' => ['x' => 0, 'y' => 1]]]]));
        self::assertNotSame([], $schemas->validate('media-derivatives-request', ['variants' => [['crop' => ['aspect' => 'x']]]]));
        $d = $c->get(Defaults::class);
        self::assertSame(['avif', 'webp'], $d->get('media.formats'));
        self::assertTrue($d->describe()['items']['media.max_pixels']['locked']);
        self::assertSame(415, Errors::status('trl_media_unsupported_type'));
        self::assertSame('media', Errors::catalog()['trl_media_not_owned']['module']);
        $registry = $c->get(Registry::class);
        self::assertInstanceOf(MediaController::class, $registry->all(Registry::CONTROLLERS)[1]);
        self::assertInstanceOf(LcpHead::class, $registry->all(Registry::HEAD)[0]);
        self::assertCount(1, $registry->all(Registry::VALIDATORS));
        self::assertContains('media.derivatives', $c->get(Jobs::class)->types());
        self::assertContains('media.usage-scan', $c->get(Jobs::class)->types());
        self::assertContains('media.derivatives-cleanup', $c->get(Jobs::class)->types());
    }

    public function testTableAndMigration(): void
    {
        $c = $this->container();
        $schema = $c->get(Schema::class);
        $sql = $schema->createStatement('media_meta');
        foreach (['attachment_id bigint unsigned NOT NULL', 'owned tinyint(1) NOT NULL DEFAULT 0', 'derivatives longtext DEFAULT NULL', 'PRIMARY KEY  (attachment_id)', 'UNIQUE KEY external_id (external_id)', 'KEY pending (pending)'] as $part) {
            self::assertStringContainsString($part, $sql);
        }
        self::assertSame(['media' => 1], $c->get(Migrator::class)->pendingModules());
    }

    public function testRoutes(): void
    {
        $c = $this->container();
        foreach ($c->get(Registry::class)->all(Registry::CONTROLLERS) as $ctl) {
            $ctl->register();
        }
        $routes = [];
        foreach ($c->get(Routes::class)->all() as $r) {
            foreach ($r['methods'] as $m) {
                $routes[$m . ' ' . $r['template']] = $r;
            }
        }
        foreach (['GET /media', 'GET /media/formats', 'POST /media/upload', 'POST /media/usage-scan', 'POST /media/derivatives/run', 'POST /media/derivatives/cleanup', 'GET /media/by-external/{external_id}', 'GET /media/{id}', 'PATCH /media/{id}', 'DELETE /media/{id}', 'GET /media/{id}/usage', 'GET /media/{id}/check', 'GET /media/{id}/derivatives', 'POST /media/{id}/derivatives', 'GET /media/{id}/url', 'POST /media/{id}/replace', 'GET /media/{id}/projects', 'POST /media/{id}/projects', 'DELETE /media/{attachment}/projects/{id}'] as $key) {
            self::assertArrayHasKey($key, $routes, $key);
            self::assertStringNotContainsString('.json', $key);
        }
        // routes with files or WordPress objects are outside POST /batch and implement dry_run themselves
        foreach (['POST /media/upload', 'POST /media/{id}/replace', 'DELETE /media/{id}', 'POST /media/{id}/derivatives'] as $key) {
            self::assertFalse($routes[$key]['batch'], $key);
            self::assertTrue($routes[$key]['dry_run'], $key);
        }
        foreach (['PATCH /media/{id}', 'POST /media/{id}/projects', 'DELETE /media/{attachment}/projects/{id}'] as $key) {
            self::assertTrue($routes[$key]['batch'], $key);
            self::assertTrue($routes[$key]['tx'], $key);
        }
        self::assertSame('id', $routes['DELETE /media/{attachment}/projects/{id}']['confirm']);
    }

    public function testIncomingUploadForms(): void
    {
        $c = $this->container();
        $ctl = new MediaController($c);
        $incoming = new \ReflectionMethod($ctl, 'incoming');

        $tmp = (string) tempnam(sys_get_temp_dir(), 'trl-up-');
        file_put_contents($tmp, 'BYTES');
        $multi = new MediaRequest('POST', '/ai-landing/v1/media/upload');
        $multi->files = ['file' => ['name' => 'Фото.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 5]];
        $multi->set_body_params(['filename' => 'x', 'focal' => '{"x":0.1,"y":0.2}', 'dedupe' => '1', 'unknown' => 'dropped']);
        [$file, $fields] = $incoming->invoke($ctl, $multi);
        unlink($tmp);
        self::assertSame(['bytes' => 'BYTES', 'name' => 'Фото.jpg'], $file);
        self::assertSame(['filename' => 'x', 'dedupe' => true, 'focal' => ['x' => 0.1, 'y' => 0.2]], $fields);

        $raw = new MediaRequest('POST', '/ai-landing/v1/media/upload');
        $raw->set_header('Content-Type', 'image/png');
        $raw->set_header('Content-Disposition', "attachment; filename*=UTF-8''%D0%9B%D0%BE%D0%B3%D0%BE.png");
        $raw->set_query_params(['project_id' => 'prj_a', 'dry_run' => '1']);
        $raw->set_body('PNGDATA');
        [$file, $fields] = $incoming->invoke($ctl, $raw);
        self::assertSame(['bytes' => 'PNGDATA', 'name' => 'Лого.png'], $file);
        self::assertSame(['project_id' => 'prj_a'], $fields);

        $json = new MediaRequest('POST', '/ai-landing/v1/media/upload');
        $json->set_header('Content-Type', 'application/json');
        $json->set_body((string) json_encode(['content_base64' => base64_encode(FakeLibrary::image(4, 4, 'image/png')), 'filename' => 'j.png', 'alt' => 'a']));
        [$file, $fields] = $incoming->invoke($ctl, $json);
        self::assertSame('j.png', $file['name']);
        self::assertStringStartsWith("\x89PNG", $file['bytes']);
        self::assertSame(['filename' => 'j.png', 'alt' => 'a'], $fields);

        $bad = new MediaRequest('POST', '/ai-landing/v1/media/upload');
        $bad->set_header('Content-Type', 'application/json');
        $bad->set_body('{"content_base64":"***"}');
        $this->expectException(\AsiaDevTeam\LandingBuilder\Core\TrlException::class);
        $incoming->invoke($ctl, $bad);
    }
}
