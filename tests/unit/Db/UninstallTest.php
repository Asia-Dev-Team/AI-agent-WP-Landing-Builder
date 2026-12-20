<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * uninstall.php: removes data only with define('TRL_UNINSTALL_DROP', true). Each test in its own
 * process: the constants cannot be undefined.
 *
 * Posts go through wp_delete_post() of the stubs (tests/stubs/data-store-wp.php: posts in
 * $GLOBALS['trl_test_wp']['posts'], a missing post → null). Whichever stub file defines it — or none —
 * the test works: without one it defines a fake with the same contract.
 */
#[CoversNothing]
final class UninstallTest extends TestCase
{
    private const FILE = TRL_TESTS_PLUGIN_DIR . '/uninstall.php';

    private function prepare(): \TrlTestWpdb
    {
        trl_tests_reset_wp_state();
        $db = trl_tests_wpdb();
        define('WP_UNINSTALL_PLUGIN', 'ai-agent-wp-landing-builder/ai-agent-wp-landing-builder.php');
        update_option('trl_db_version', 1);
        update_option('trl_db_version_media', 2);
        if (!function_exists('wp_delete_post')) {
            eval('function wp_delete_post($postid = 0, $force_delete = false) { $id = (int) $postid; if (!isset($GLOBALS["trl_test_wp"]["posts"][$id])) { return null; } unset($GLOBALS["trl_test_wp"]["posts"][$id]); return (object) ["ID" => $id]; }');
        }
        if (!function_exists('wp_clear_scheduled_hook')) {   // tests/stubs/core-wp.php has one working on the same cron state
            eval('function wp_clear_scheduled_hook($hook) { $GLOBALS["trl_test_wp"]["cron"] = array_values(array_filter($GLOBALS["trl_test_wp"]["cron"] ?? [], static fn (array $e): bool => $e["hook"] !== $hook)); return 0; }');
        }
        // Landing posts 11 and 12 exist; 13 is listed by the query but cannot be deleted (gone meanwhile).
        $GLOBALS['trl_test_wp']['posts'] = [
            11 => ['ID' => 11, 'post_type' => 'trl_landing'],
            12 => ['ID' => 12, 'post_type' => 'trl_landing'],
            50 => ['ID' => 50, 'post_type' => 'post'],
        ];
        $GLOBALS['trl_test_wp']['cron'] = [
            ['hook' => 'trl_jobs_tick', 'timestamp' => 1, 'args' => []],
            ['hook' => 'other_hook', 'timestamp' => 1, 'args' => []],
        ];
        return $db;
    }

    /** The answers of a database with landing posts 11, 12, 13, a core and a module table, trl_* options. */
    private function answers(\TrlTestWpdb $db): void
    {
        $db->on("/^SELECT ID FROM wp_posts WHERE post_type = 'trl_landing' LIMIT 200$/", [['ID' => '11'], ['ID' => '12'], ['ID' => '13']], '', 1);
        $db->on("/^SELECT ID FROM wp_posts WHERE post_type = 'trl_landing' AND ID NOT IN \\(13\\) LIMIT 200$/", []);
        $db->on("/^SHOW TABLES LIKE 'wp\\\\\\\\_trl\\\\\\\\_%'$/", ['wp_trl_projects', 'wp_trl_media_meta']);
        $db->on('/^SELECT option_name FROM wp_options WHERE option_name LIKE /', ['trl_db_version', 'trl_db_version_media']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingIsRemovedWithoutTheConstant(): void
    {
        $db = $this->prepare();
        require self::FILE;
        self::assertSame([], $db->queries);
        self::assertSame(1, get_option('trl_db_version'));
        self::assertCount(3, $GLOBALS['trl_test_wp']['posts']);
        self::assertCount(2, $GLOBALS['trl_test_wp']['cron']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyTrueCounts(): void
    {
        $db = $this->prepare();
        define('TRL_UNINSTALL_DROP', 1);
        require self::FILE;
        self::assertSame([], $db->queries);
        self::assertCount(3, $GLOBALS['trl_test_wp']['posts']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEverythingIsRemovedWithTheConstant(): void
    {
        $db = $this->prepare();
        define('TRL_UNINSTALL_DROP', true);
        $this->answers($db);
        $log = (string) tempnam(sys_get_temp_dir(), 'trl-log');
        ini_set('error_log', $log);

        require self::FILE;

        self::assertSame([50], array_keys($GLOBALS['trl_test_wp']['posts']), 'landing posts deleted, other posts stay');
        self::assertStringContainsString('uninstall: posts not deleted: 13', (string) file_get_contents($log));
        @unlink($log);
        // For good, not to the trash: the stubs do not record the flag, the call is checked in the file.
        self::assertStringContainsString('wp_delete_post($id, true)', (string) file_get_contents(self::FILE));

        $drops = $db->queriesMatching('/^DROP TABLE/');
        self::assertCount(16, $drops, '15 core tables + a module table found by the prefix');
        self::assertContains('DROP TABLE IF EXISTS `wp_trl_landings`', $drops);
        self::assertContains('DROP TABLE IF EXISTS `wp_trl_media_meta`', $drops);
        self::assertContains('DROP TABLE IF EXISTS `wp_trl_media_projects`', $drops);

        self::assertStringContainsString(
            "option_name LIKE 'trl\\\\_%' OR option_name LIKE '\\\\_transient\\\\_trl\\\\_%'",
            $db->queriesMatching('/^SELECT option_name/')[0],
        );
        self::assertFalse(get_option('trl_db_version'));
        self::assertFalse(get_option('trl_db_version_media'));
        self::assertSame('Example Travel Test', get_option('blogname'), 'other options stay');
        self::assertSame(['other_hook'], array_column($GLOBALS['trl_test_wp']['cron'], 'hook'), 'trl_jobs_tick cleared');
    }

    /**
     * WordPress does not load the plugin for uninstall.php: the file registers the plugin autoloader
     * itself, so Db\Schema and the Core classes it may use load without the tests' autoloader.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLoadsThePluginClassesWithItsOwnAutoloader(): void
    {
        $schemaClass = 'AsiaDevTeam\\LandingBuilder\\Db\\Schema';
        $coreClass = 'AsiaDevTeam\\LandingBuilder\\Core\\TrlException';
        self::assertFalse(class_exists($schemaClass, false), 'not loaded yet: otherwise the test proves nothing');
        foreach (spl_autoload_functions() as $loader) {
            if ($loader instanceof \Closure && (new \ReflectionFunction($loader))->getFileName() === TRL_TESTS_ROOT . '/tests/bootstrap.php') {
                spl_autoload_unregister($loader);   // the tests' autoloader of the plugin classes
            }
        }
        self::assertFalse(class_exists($coreClass), 'no autoloader of the plugin left');

        $db = $this->prepare();
        define('TRL_UNINSTALL_DROP', true);
        $this->answers($db);
        ini_set('error_log', '/dev/null');

        require self::FILE;

        self::assertCount(16, $db->queriesMatching('/^DROP TABLE/'));
        self::assertSame(TRL_TESTS_PLUGIN_DIR . '/src/Db/Schema.php', (new \ReflectionClass($schemaClass))->getFileName());
        self::assertTrue(class_exists($coreClass), 'Core classes load through the same autoloader');
        self::assertFalse(class_exists('AsiaDevTeam\\LandingBuilder\\..\\ai-agent-wp-landing-builder'), 'only identifier characters reach the file path');
    }
}
