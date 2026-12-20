<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * The single capability of the module: opens only the builder's own routes (no extra
 * WordPress admin rights for the agent).
 *
 * Granted at runtime by the user_has_cap filter — to the AI agent (the agent user of the AI-agent WP Access
 * plugin: login ai-agent with role "ai-agent" / capability "ai_agent_access") and to users with
 * manage_options — and never written into roles:
 * AI-agent WP Access re-creates its role when its version changes, which would drop a stored capability.
 */
final class Capabilities
{
	public const MANAGE = 'trl_manage';

	public const AGENT_ROLE = 'ai-agent';

	/** Capability of the agent role (set by AI-agent WP Access). */
	public const AGENT_CAP = 'ai_agent_access';

	public static function boot(): void
	{
		add_filter('user_has_cap', [self::class, 'filter'], 10, 4);
	}

	/**
	 * @param array<string,bool> $allcaps
	 * @param list<string> $caps
	 */
	public static function filter(array $allcaps, array $caps, array $args, \WP_User $user): array
	{
		if (!in_array(self::MANAGE, $caps, true)) {
			return $allcaps;
		}
		if (!empty($allcaps['manage_options']) || self::isAgent($allcaps, $user)) {
			$allcaps[self::MANAGE] = true;
		}
		return $allcaps;
	}

	/**
	 * The AI agent: exactly the agent user of AI-agent WP Access (login ai-agent with its role), the one that
	 * passes the door and the rate limit. Another user who merely has the role gets nothing, and without
	 * AI-agent WP Access nobody gets in as the agent (fail closed).
	 *
	 * @param array<string,bool> $allcaps
	 */
	private static function isAgent(array $allcaps, \WP_User $user): bool
	{
		if (empty($allcaps[self::AGENT_CAP]) && !in_array(self::AGENT_ROLE, (array) $user->roles, true)) {
			return false;
		}
		// without AI-agent WP Access there is no door, no route allowlist and no rate limit: no access for the role
		return function_exists('ai_agent_access_is_agent_user') && (bool) ai_agent_access_is_agent_user($user);
	}

	public static function current(): bool
	{
		return current_user_can(self::MANAGE);
	}
}
