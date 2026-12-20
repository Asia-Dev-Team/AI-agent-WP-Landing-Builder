<?php
/**
 * "Delete" of the plugin in the plugins list (WordPress runs this file; the plugin itself is not loaded).
 *
 * Data is removed ONLY if wp-config.php has define('TRL_UNINSTALL_DROP', true). Otherwise nothing is
 * touched: tables, options and landing posts stay, and installing the plugin again picks them up.
 *
 * Removed with TRL_UNINSTALL_DROP = true: the tables {prefix}trl_* (core ones of Db\Schema::TABLES and
 * those modules added), options trl_* (trl_db_version, trl_db_version_<module>, … and transients
 * stored in the options table), posts of type trl_landing (with their meta, via wp_delete_post) and
 * the cron hook trl_jobs_tick. Files (uploads/trl-fonts/) are not removed.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

if (!defined('TRL_UNINSTALL_DROP') || constant('TRL_UNINSTALL_DROP') !== true) {
	return;
}

// The plugin is not loaded here: its autoloader (as in ai-agent-wp-landing-builder.php), so Db\Schema and the
// classes it uses (Core\*) load like in the plugin itself.
spl_autoload_register(static function (string $class): void {
	$prefix = 'AsiaDevTeam\\LandingBuilder\\';
	if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
		return;
	}
	$relative = substr($class, strlen($prefix));
	if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $relative) !== 1) {
		return;
	}
	$file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
	if (is_file($file)) {
		require_once $file;
	}
});

(static function (): void {
	global $wpdb;

	// 1. Landing posts (CPT trl_landing, any status, also in the trash), in portions.
	$failed = [];
	do {
		$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s";
		$args = ['trl_landing'];
		if ($failed !== []) {
			$sql .= ' AND ID NOT IN (' . implode(', ', array_fill(0, count($failed), '%d')) . ')';
			array_push($args, ...$failed);
		}
		$ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare($sql . ' LIMIT 200', ...$args)));
		foreach ($ids as $id) {
			if (!wp_delete_post($id, true)) {
				$failed[] = $id;
			}
		}
	} while ($ids !== []);
	if ($failed !== []) {
		error_log('[ai-agent-wp-landing-builder] uninstall: posts not deleted: ' . implode(', ', $failed));
	}

	// 2. Tables: the core ones and the ones modules added (all {prefix}trl_*; the plugin is not loaded,
	//    so module definitions are not known — they are found by the prefix).
	$schema = new \AsiaDevTeam\LandingBuilder\Db\Schema();
	$tables = array_values($schema->tables());
	foreach ((array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($schema->prefix()) . '%')) as $table) {
		$tables[] = (string) $table;
	}
	foreach (array_unique($tables) as $table) {
		$wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
	}

	// 3. Options trl_* and transients trl_* kept in the options table.
	$patterns = ['trl_', '_transient_trl_', '_transient_timeout_trl_', '_site_transient_trl_', '_site_transient_timeout_trl_'];
	$where = implode(' OR ', array_fill(0, count($patterns), 'option_name LIKE %s'));
	$likes = array_map(static fn (string $p): string => $wpdb->esc_like($p) . '%', $patterns);
	foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE {$where}", ...$likes)) as $name) {
		delete_option((string) $name);
	}

	// 4. Scheduled job runner.
	wp_clear_scheduled_hook('trl_jobs_tick');
})();
