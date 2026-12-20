<?php
/**
 * Plugin Name: AI-agent WP Landing Builder
 * Plugin URI: https://github.com/Asia-Dev-Team/AI-agent-WP-Landing-Builder
 * Description: Landing page builder fully managed by an AI agent through its REST API (ai-landing/v1): structure, design, SEO, analytics, publishing and versions. Requires the AI-agent WP Access plugin.
 * Version: 0.4.0
 * Requires at least: 7.0
 * Requires PHP: 8.5
 * Author: Asia Dev Team
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ai-agent-wp-landing-builder
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

const TRL_VERSION = '0.4.0';
const TRL_API_VERSION = '1';
const TRL_FORMAT_VERSION = 1;
const TRL_DB_VERSION = 1;
const TRL_FILE = __FILE__;
define('TRL_DIR', plugin_dir_path(__FILE__));
// the scheme of the site (siteurl), not of the current request (is_ssl()): fallback scripts are never http:// on an https site
define('TRL_URL', (static function (): string {
	$scheme = wp_parse_url((string) get_option('siteurl'), PHP_URL_SCHEME);
	return in_array($scheme, ['http', 'https'], true) ? set_url_scheme(plugin_dir_url(__FILE__), $scheme) : plugin_dir_url(__FILE__);
})());

spl_autoload_register(static function (string $class): void {
	$prefix = 'AsiaDevTeam\\LandingBuilder\\';
	if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
		return;
	}
	$relative = substr($class, strlen($prefix));
	// only identifier characters: class_exists() passes any string to autoloaders
	if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $relative)) {
		return;
	}
	$file = TRL_DIR . 'src/' . str_replace('\\', '/', $relative) . '.php';
	if (is_file($file)) {
		require $file;
	}
});

// third-party libraries (tools/vendor.sh), namespaces prefixed with AsiaDevTeam\LandingBuilder\Vendor\: no clash with other plugins
require_once TRL_DIR . 'vendor-prefixed/autoload.php';

register_activation_hook(__FILE__, [\AsiaDevTeam\LandingBuilder\Core\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\AsiaDevTeam\LandingBuilder\Core\Plugin::class, 'deactivate']);
add_action('plugins_loaded', [\AsiaDevTeam\LandingBuilder\Core\Plugin::class, 'boot'], 5);
