<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * CPT trl_landing — one post per landing: anchor for media attachments, Recrawler and other
 * WordPress mechanisms keyed by posts. Not public, no rewrite rules, not in search, feeds,
 * archives, menus or the core REST API: the public URL is served by the builder's own router
 * (Routing module filters post_type_link to return it).
 */
final class PostType
{
	public const NAME = 'trl_landing';

	public static function register(): void
	{
		register_post_type(self::NAME, [
			'label' => 'Landings (builder)',
			'public' => false,
			'publicly_queryable' => false,
			'exclude_from_search' => true,
			'show_ui' => false,
			'show_in_menu' => false,
			'show_in_nav_menus' => false,
			'show_in_admin_bar' => false,
			'show_in_rest' => false,
			'rewrite' => false,
			'query_var' => false,
			'has_archive' => false,
			'can_export' => false,
			'hierarchical' => false,
			'supports' => ['title'],
			// own capabilities that no role has: nobody edits, publishes or deletes the anchors through the
			// admin, XML-RPC or the core REST API (a published post of another type would also make
			// nginx-helper purge the home page); the module writes them with wp_insert_post() directly
			'capability_type' => ['trl_landing', 'trl_landings'],
			'capabilities' => ['create_posts' => 'do_not_allow'],
			'map_meta_cap' => true,
			'delete_with_user' => false,
		]);
	}
}
