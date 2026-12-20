<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Admin;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;

/**
 * admin-post.php?action=trl_preview&landing=<id>&_wpnonce=…: a preview link of the working copy for one day
 * (the same store and journal entry as POST /landings/{id}/preview-links, note "admin preview"), then a redirect
 * to it. The only thing the dashboard creates.
 */
final class PreviewAction
{
	public const ACTION = 'trl_preview';
	public const NOTE = 'admin preview';

	public function __construct(private readonly Container $c)
	{
	}

	/** Nonce action of a landing. */
	public static function nonceAction(string $landingId): string
	{
		return self::ACTION . '_' . $landingId;
	}

	/** Link of the "Preview" row action. */
	public static function url(string $landingId): string
	{
		return admin_url('admin-post.php') . '?' . http_build_query(['action' => self::ACTION, 'landing' => $landingId, '_wpnonce' => wp_create_nonce(self::nonceAction($landingId))]);
	}

	/** Hook admin_post_trl_preview. */
	public function handle(): void
	{
		wp_safe_redirect($this->run(wp_unslash($_GET)));
		exit;
	}

	/** Check the right and the nonce, create the link; returns its URL (wp_die on refusal). */
	public function run(array $query): string
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'ai-agent-wp-landing-builder'), '', ['response' => 403]);
		}
		$id = is_string($query['landing'] ?? null) ? $query['landing'] : '';
		if (!Ids::isValid($id, 'lnd')) {
			wp_die(esc_html__('Invalid landing ID.', 'ai-agent-wp-landing-builder'), '', ['response' => 400]);
		}
		$nonce = is_string($query['_wpnonce'] ?? null) ? $query['_wpnonce'] : '';
		if (!wp_verify_nonce($nonce, self::nonceAction($id))) {
			wp_die(esc_html__('The link has expired. Reload the page and try again.', 'ai-agent-wp-landing-builder'), '', ['response' => 403]);
		}
		if (!$this->c->has(PreviewTokenStore::class)) {
			wp_die(esc_html__('Preview links are not available: the lifecycle module is not loaded.', 'ai-agent-wp-landing-builder'), '', ['response' => 500]);
		}
		try {
			$this->c->get(LandingStoreInterface::class)->get($id);
		} catch (TrlException) {
			wp_die(esc_html__('Landing not found.', 'ai-agent-wp-landing-builder'), '', ['response' => 404]);
		}
		$ttl = DAY_IN_SECONDS;
		$d = $this->c->get(Defaults::class);
		if ($d->has('lifecycle.preview_ttl_max')) {
			$ttl = min($ttl, (int) $d->get('lifecycle.preview_ttl_max'));
		}
		$tokens = $this->c->get(PreviewTokenStore::class);
		$made = Tx::run(static function () use ($tokens, $id, $ttl): array {
			$made = $tokens->create($id, null, $ttl, self::NOTE, time());
			$rec = $made['record'];
			Audit::record('preview.create', 'landing', $id, null, null, "Preview link {$rec['id']} of the working copy until {$rec['expires_at']}.", null, self::NOTE);
			return $made;
		});
		return rtrim((string) home_url('/'), '/') . '/?' . PreviewTokenStore::PARAM . '=' . $made['token'];
	}
}
