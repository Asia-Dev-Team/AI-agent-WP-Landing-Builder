<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Media\Checker;
use AsiaDevTeam\LandingBuilder\Media\MediaValidator;
use AsiaDevTeam\LandingBuilder\Media\UsageFinder;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Проверки ссылок на медиа: при сохранении — существование вложения и изоляция
 * проектов (блокирующие ошибки); при валидации — доступность файлов, alt, основное изображение.
 */
#[CoversClass(MediaValidator::class)]
final class MediaValidatorTest extends MediaTestCase
{
    private function validator(): MediaValidator
    {
        $d = $this->derivatives();
        return new MediaValidator($this->service($d), $this->store, new Checker($this->lib, $d, fn (): array => $this->settings()), fn (): array => $this->settings(), static fn () => null);
    }

    public function testSaveChecksExistenceAndProjects(): void
    {
        $this->lib->addImage(10, '2026/12/a.jpg', 100, 100);
        $this->lib->addImage(11, '2026/12/b.jpg', 100, 100);
        $this->store->bindings[11] = ['prj_b'];
        $this->store->landingProjects['lnd_1'] = 'prj_a';
        $doc = ['tree' => ['nodes' => ['hero' => ['content' => ['image' => ['attachment' => 10, 'sources' => [['attachment' => 99, 'max_viewport' => 600]]]]]]], 'seo' => ['og' => ['image' => ['attachment' => 11]]]];
        $errors = $this->validator()->onSave([['code' => 'other']], $doc, 'lnd_1');
        self::assertSame('other', $errors[0]['code']);
        self::assertSame(['trl_media_not_found', '/tree/nodes/hero/content/image/sources/0/attachment', '99'], [$errors[1]['code'], $errors[1]['path'], $errors[1]['entity_id']]);
        self::assertSame(['trl_media_foreign_project', '/seo/og/image/attachment', ['prj_b']], [$errors[2]['code'], $errors[2]['path'], $errors[2]['allowed']]);
        self::assertCount(3, $errors);
        // on creation there is no landing id yet: the project comes with the filter
        $created = $this->validator()->onSave([], $doc, null, 'prj_a');
        self::assertSame(['trl_media_not_found', 'trl_media_foreign_project'], array_column($created, 'code'));
        self::assertCount(1, $this->validator()->onSave([], $doc, null, 'prj_b'), 'bound to its own project');
        self::assertCount(1, $this->validator()->onSave([], $doc, null), 'no project known: isolation not checked');
        $this->overrides['project_isolation'] = false;
        self::assertCount(1, $this->validator()->onSave([], $doc, 'lnd_1'));
        self::assertSame([], $this->validator()->onSave([], ['tree' => ['nodes' => ['x' => ['content' => ['image' => ['$var' => 'hero']]]]]], 'lnd_1'));
    }

    public function testValidateAvailabilityAltAndPriority(): void
    {
        $a = $this->lib->addImage(10, '2026/12/a.jpg', 100, 100);
        $b = $this->lib->addImage(11, '2026/12/remote.jpg', 100, 100, 'image/jpeg', false);
        $c = $this->lib->addImage(12, '2026/12/gone.jpg', 100, 100, 'image/jpeg', false);
        $this->lib->atts[10]['alt'] = '';
        $this->lib->heads[$c['url']] = ['status' => 404, 'content_type' => 'text/html', 'length' => null, 'error' => null, 'elapsed_ms' => 1];
        $doc = ['tree' => ['nodes' => [
            'a' => ['content' => ['image' => ['attachment' => 10]]],
            'b' => ['content' => ['image' => ['attachment' => 11, 'alt' => 'ok']]],
            'c' => ['content' => ['image' => ['attachment' => 12, 'decorative' => true]]],
        ]], 'seo' => ['og' => ['image' => ['attachment' => 404]]]];
        $state = new ComputedState($doc);
        $issues = $this->validator()->validate($state, new RenderContext($state, new RenderOptions(), new Container()));
        $by = [];
        foreach ($issues as $i) {
            $by[$i['code']][] = $i;
        }
        self::assertSame('/tree/nodes/a/content/image/alt', $by['trl_media_alt_missing'][0]['path']);
        self::assertCount(1, $by['trl_media_alt_missing']);
        self::assertSame('11', $by['trl_media_not_local'][0]['entity_id']);
        self::assertTrue($by['trl_media_unavailable'][0]['blocking']);
        self::assertSame('12', $by['trl_media_unavailable'][0]['entity_id']);
        self::assertSame(['/seo/og/image/attachment', true], [$by['trl_media_missing'][0]['path'], $by['trl_media_missing'][0]['blocking']]);
        self::assertSame('info', $by['trl_media_priority_none'][0]['level']);
        self::assertCount(3, $this->lib->headCalls);
    }

    public function testSeveralPriorityImagesWarn(): void
    {
        $this->lib->addImage(10, '2026/12/a.jpg', 100, 100);
        $doc = ['tree' => ['nodes' => ['a' => ['content' => ['image' => ['attachment' => 10, 'priority' => true]]], 'b' => ['content' => ['image' => ['attachment' => 10, 'priority' => true]]]]]];
        $this->overrides['validate_http'] = false;
        $state = new ComputedState($doc);
        $codes = array_column($this->validator()->validate($state, new RenderContext($state, new RenderOptions(), new Container())), 'code');
        self::assertContains('trl_media_priority_multiple', $codes);
        self::assertSame([], $this->lib->headCalls);
    }

    public function testUsagePatterns(): void
    {
        [[$like, $re]] = UsageFinder::patterns(['file' => '2026/12/photo-452-scaled.jpg']);
        self::assertSame('%2026/12/photo-452%', $like);
        foreach (['x 2026/12/photo-452.jpg y', '/uploads/2026/12/photo-452-768x512.webp', '2026/12/photo-452-scaled.jpg', '2026/12/photo-452-e1700000000.png'] as $hit) {
            self::assertMatchesRegularExpression('~' . $re . '~', $hit);
        }
        foreach (['2026/12/photo-452-1.jpg', '2026/12/photo-4521.jpg', '2026/11/photo-452.jpg'] as $miss) {
            self::assertDoesNotMatchRegularExpression('~' . $re . '~', $miss);
        }
        $p = UsageFinder::patterns(['file' => '2026/12/пляж_1.jpg']);
        self::assertSame(['%2026/12/пляж\_1%', '%2026/12/\%D0\%BF\%D0\%BB\%D1\%8F\%D0\%B6\_1%'], array_column($p, 0), 'the % of the encoding is literal in LIKE');
        self::assertMatchesRegularExpression('~' . $p[1][1] . '~', '/2026/12/%D0%BF%D0%BB%D1%8F%D0%B6_1-300x200.jpg');
        self::assertSame([], UsageFinder::patterns(['file' => '']));
    }
}
