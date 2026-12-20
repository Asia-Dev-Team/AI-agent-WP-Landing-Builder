<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Admin;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;

/**
 * Module "admin": the dashboard "Landings" in the WordPress admin for the owner — read only (landings are managed by
 * the AI agent through the API), plus a preview link of the working copy and the warning when the agent door is
 * missing or closed for the builder. Hooks only in the admin (and the translations of the plugin): no effect on
 * public pages and REST.
 */
final class AdminModule implements ModuleInterface
{
	public const ID = 'admin';
	public const TEXT_DOMAIN = 'ai-agent-wp-landing-builder';

	public function id(): string
	{
		return self::ID;
	}

	public function register(Container $c): void
	{
		$c->set(DashboardData::class, static fn (Container $c): DashboardData => new DashboardData($c));
		$c->set(AgentAccess::class, static fn (): AgentAccess => new AgentAccess());
		$c->set(DashboardPage::class, static fn (Container $c): DashboardPage => new DashboardPage($c->get(DashboardData::class), $c->get(AgentAccess::class)));
		$c->set(PreviewAction::class, static fn (Container $c): PreviewAction => new PreviewAction($c));
	}

	public function boot(Container $c): void
	{
		// also outside the admin: the module's own status pages are translated too (Core\Http\StatusPages)
		add_action('init', [self::class, 'loadTextDomain']);
		if (!is_admin()) {
			return;
		}
		add_action('admin_menu', static function () use ($c): void {
			$c->get(DashboardPage::class)->menu();
		});
		add_action('admin_notices', static function () use ($c): void {
			$c->get(DashboardPage::class)->notice();
		});
		add_action('admin_post_' . PreviewAction::ACTION, static function () use ($c): void {
			$c->get(PreviewAction::class)->handle();
		});
	}

	/** Translations of the plugin strings (languages/ai-agent-wp-landing-builder-ru_RU.l10n.php, WordPress 6.5+). */
	public static function loadTextDomain(): void
	{
		load_plugin_textdomain(self::TEXT_DOMAIN, false, dirname(plugin_basename(TRL_FILE)) . '/languages');
	}
}
