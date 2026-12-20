<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\PostType;

/**
 * The anchor post of a landing in the hidden post type trl_landing: one post per
 * landing, status always "draft" (never "publish": nginx-helper would purge the home page and feeds),
 * title = landing name, slug = landing ID (stable ASCII; post_type_link and Recrawler map it back).
 *
 * Posts live in the object cache, so they are written only after the transaction commits
 * (Tx::afterCommit): sync() is idempotent and works from the committed landing row, so several queued
 * calls (create, then rename in the same batch) end in the right state. A landing without a post is a
 * valid state; the next sync creates it.
 */
final class LandingPost
{
	public function __construct(private readonly LandingRepository $landings)
	{
	}

	/** Create the post of a landing or bring its title up to date. */
	public function sync(string $landingId): void
	{
		$row = $this->landings->find($landingId);
		if ($row === null) {
			return;   // deleted in the meantime (e.g. later in the same batch)
		}
		$title = (string) $row['name'];
		$postId = $row['post_id'] === null ? null : (int) $row['post_id'];
		if ($postId !== null && $postId > 0) {
			$post = get_post($postId);
			if ($post instanceof \WP_Post && $post->post_type === PostType::NAME) {
				if ((string) $post->post_title !== $title) {
					$result = wp_update_post(wp_slash(['ID' => $postId, 'post_title' => $title]), true);
					if ($result instanceof \WP_Error) {
						error_log('[ai-agent-wp-landing-builder] landing ' . $landingId . ': cannot rename post ' . $postId . ': ' . $result->get_error_message());
					}
				}
				return;
			}
		}
		$newId = wp_insert_post(wp_slash([
			'post_type' => PostType::NAME,
			'post_status' => 'draft',
			'post_title' => $title,
			'post_name' => $landingId,
			'comment_status' => 'closed',
			'ping_status' => 'closed',
		]), true);
		if ($newId instanceof \WP_Error || !is_int($newId) || $newId <= 0) {
			error_log('[ai-agent-wp-landing-builder] landing ' . $landingId . ': cannot create its post: ' . ($newId instanceof \WP_Error ? $newId->get_error_message() : 'no ID'));
			return;
		}
		if (!$this->landings->setPostId($landingId, $newId)) {
			wp_delete_post($newId, true);   // the landing is gone: no orphan post
		}
	}

	/** Delete the post of a deleted landing (attachments of the post are kept: WordPress re-parents them). */
	public function delete(?int $postId): void
	{
		if ($postId === null || $postId <= 0) {
			return;
		}
		$post = get_post($postId);
		if ($post instanceof \WP_Post && $post->post_type === PostType::NAME) {
			wp_delete_post($postId, true);
		}
	}
}
