<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\ScriptBundle;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Один отложенный файл клиентских модулей: assets/js/<module>.js в порядке имён склеиваются в
 * uploads/trl/js/<sha1 содержимого, 20 знаков>.js (содержимое можно заменить фильтром trl_script_bundle_code —
 * минификация; имя — хэш результата); файл пишется один раз, под flock (.lock) и атомарно (временный + rename),
 * повтор его не переписывает; повторы имён и неверные имена, отсутствующие файлы пропускаются; с $write = false
 * (рендер API) — только адрес уже записанной сборки; без uploads (или запись не удалась) — null, и шаблон
 * подключает файлы по одному.
 */
#[CoversClass(ScriptBundle::class)]
final class ScriptBundleTest extends CoreTestCase
{
    private const URL = 'http://example.test/wp-content/uploads';

    /** @var list<string> */
    private array $created = [];

    private string $uploads = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploads = sys_get_temp_dir() . '/trl-bundle-' . bin2hex(random_bytes(6));
        mkdir($this->uploads, 0755, true);
        $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $this->uploads, 'baseurl' => self::URL];
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        $this->created = [];
        self::rmTree($this->uploads);
        parent::tearDown();
    }

    private static function expectedJs(array $modules): string
    {
        $parts = [];
        foreach ($modules as $name => $code) {
            $parts[] = "/* trl:{$name} */\n" . rtrim($code) . "\n;";
        }
        return implode("\n", $parts) . "\n";
    }

    public function testBundleIsWrittenUnderContentHashInModuleNameOrder(): void
    {
        $p = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($p . '-b', "(function(){window.TRL=window.TRL||{};TRL.b=1})()\n\n");
        $this->module($p . '-a', "(function(){TRL.a=1})()");
        $url = ScriptBundle::url([$p . '-b', $p . '-a']);

        $js = self::expectedJs([$p . '-a' => '(function(){TRL.a=1})()', $p . '-b' => "(function(){window.TRL=window.TRL||{};TRL.b=1})()"]);
        $name = substr(sha1($js), 0, 20) . '.js';
        self::assertSame(self::URL . '/trl/js/' . $name, $url, 'имя — хэш содержимого');
        self::assertSame($js, file_get_contents($this->uploads . '/trl/js/' . $name), 'по имени модуля, каждый — с «;» на случай файла без точки с запятой');
        self::assertSame([$name], self::files($this->uploads . '/trl/js'), 'временных файлов не осталось');
        self::assertSame($url, ScriptBundle::url([$p . '-a', $p . '-b']), 'порядок запроса не важен');
    }

    public function testCodeFilterReplacesContentAndNameFollowsTheResult(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, "var  long   = 1 ;\n");
        $seen = [];
        add_filter(Hooks::SCRIPT_BUNDLE_CODE, static function (string $js, array $modules) use (&$seen): string {
            $seen = [$js, $modules];
            return 'var long=1;';
        }, 10, 2);
        $url = (string) ScriptBundle::url([$m]);
        self::assertSame([self::expectedJs([$m => 'var  long   = 1 ;']), [$m]], $seen, 'фильтр получает склеенный код и список модулей');
        self::assertSame(self::URL . '/trl/js/' . substr(sha1('var long=1;'), 0, 20) . '.js', $url, 'имя — хэш результата фильтра');
        self::assertSame('var long=1;', file_get_contents($this->uploads . '/trl/js/' . basename($url)));
        self::assertFileExists($this->uploads . '/trl/js/.lock', 'запись — под flock');
    }

    public function testEmptyOrNonStringFilterResultIsIgnored(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'keep();');
        $expected = self::URL . '/trl/js/' . substr(sha1(self::expectedJs([$m => 'keep();'])), 0, 20) . '.js';
        add_filter(Hooks::SCRIPT_BUNDLE_CODE, static fn (): string => '');
        self::assertSame($expected, ScriptBundle::url([$m]), 'пустой результат — исходный код');
        unset($GLOBALS['trl_test_wp']['filters'][Hooks::SCRIPT_BUNDLE_CODE]);
        add_filter(Hooks::SCRIPT_BUNDLE_CODE, static fn (): array => ['x']);
        self::assertSame($expected, ScriptBundle::url([$m]), 'не строка — исходный код');
    }

    public function testDuplicateModuleNamesAreBundledOnce(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'once();');
        $url = (string) ScriptBundle::url([$m, $m, $m]);
        self::assertSame(self::expectedJs([$m => 'once();']), file_get_contents($this->uploads . '/trl/js/' . basename($url)));
        self::assertSame($url, ScriptBundle::url([$m]));
    }

    public function testWithoutWriteOnlyAnExistingBundleIsReturned(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'w();');
        self::assertNull(ScriptBundle::url([$m], false), 'сборки ещё нет — null');
        self::assertDirectoryDoesNotExist($this->uploads . '/trl', 'и ничего не создано');
        $url = ScriptBundle::url([$m]);
        self::assertIsString($url);
        self::assertSame($url, ScriptBundle::url([$m], false), 'есть — её адрес');
    }

    public function testNameChangesWithContent(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $file = $this->module($m, 'var v=1;');
        $first = ScriptBundle::url([$m]);
        file_put_contents($file, 'var v=2;');
        clearstatcache();
        $second = ScriptBundle::url([$m]);
        self::assertNotSame($first, $second, 'новое содержимое — новый адрес: кэши не отдают старую сборку');
        self::assertCount(2, self::files($this->uploads . '/trl/js'), 'старая сборка остаётся для опубликованных снимков');
    }

    public function testExistingBundleIsNotRewritten(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'var v=1;');
        $name = substr(sha1(self::expectedJs([$m => 'var v=1;'])), 0, 20) . '.js';
        mkdir($this->uploads . '/trl/js', 0755, true);
        file_put_contents($this->uploads . '/trl/js/' . $name, 'already there');
        touch($this->uploads . '/trl/js/' . $name, time() - 3600);
        clearstatcache();
        $mtime = filemtime($this->uploads . '/trl/js/' . $name);

        self::assertSame(self::URL . '/trl/js/' . $name, ScriptBundle::url([$m]));
        clearstatcache();
        self::assertSame('already there', file_get_contents($this->uploads . '/trl/js/' . $name), 'файл с этим именем уже есть — не переписывается');
        self::assertSame($mtime, filemtime($this->uploads . '/trl/js/' . $name));
    }

    public function testBadNamesAndMissingFilesAreSkipped(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'ok();');
        $url = ScriptBundle::url(['../../../wp-config', 'Upper', 'a/b', '', 'trl-no-such-module', $m, '1x']);
        self::assertSame(self::URL . '/trl/js/' . substr(sha1(self::expectedJs([$m => 'ok();'])), 0, 20) . '.js', $url);
        self::assertNull(ScriptBundle::url(['trl-no-such-module', '../x']), 'нечего собирать — null');
        self::assertNull(ScriptBundle::url([]));
    }

    public function testWithoutUploadsOrUnwritableDirectoryIsNull(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'ok();');

        unset($GLOBALS['trl_test_wp']['uploads']);
        self::assertNull(ScriptBundle::url([$m]), 'wp_upload_dir() с ошибкой — шаблон подключит файлы по одному');

        $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $this->uploads, 'baseurl' => ''];
        self::assertNull(ScriptBundle::url([$m]), 'без baseurl');

        file_put_contents($this->uploads . '/blocker', 'x');
        $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $this->uploads . '/blocker', 'baseurl' => self::URL];
        self::assertNull(ScriptBundle::url([$m]), 'папку не создать (на её месте файл)');
        self::assertSame(['blocker'], self::files($this->uploads));
    }

    public function testTrailingSlashesOfUploadsAreTrimmed(): void
    {
        $m = 'trl-ub-' . bin2hex(random_bytes(3));
        $this->module($m, 'ok();');
        $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $this->uploads . '/', 'baseurl' => self::URL . '/'];
        $url = (string) ScriptBundle::url([$m]);
        self::assertStringStartsWith(self::URL . '/trl/js/', $url);
        self::assertFileExists($this->uploads . '/trl/js/' . basename($url));
    }

    private function module(string $name, string $code): string
    {
        $dir = '';
        foreach (['assets', 'js'] as $part) {
            $dir .= ($dir === '' ? '' : '/') . $part;
            $abs = TRL_DIR . $dir;
            if (!is_dir($abs)) {
                mkdir($abs);
                $this->created[] = $abs;
            }
        }
        $file = TRL_DIR . 'assets/js/' . $name . '.js';
        file_put_contents($file, $code);
        $this->created[] = $file;
        return $file;
    }

    /** @return list<string> файлы папки, кроме служебного .lock */
    private static function files(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..', '.lock']));
    }

    private static function rmTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (self::files($dir) as $name) {
            $p = $dir . '/' . $name;
            is_dir($p) ? self::rmTree($p) : unlink($p);
        }
        if (is_file($dir . '/.lock')) {
            unlink($dir . '/.lock');
        }
        rmdir($dir);
    }
}
