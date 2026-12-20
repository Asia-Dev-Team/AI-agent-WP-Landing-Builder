<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Project-level rows around a project: copies of its shared resources (through the resource store) and of
 * its media bindings for POST /projects/{id}/duplicate, counts and samples for GET /projects/{id} and the
 * "not empty" check of DELETE, removal of media bindings. Runs inside the caller's transaction (only module
 * tables are written).
 */
final class ResourceCopier
{
	public function __construct(private readonly Container $c)
	{
	}

	/**
	 * Copies of all resources of a project in another project (ResourceStoreInterface::copyToProject:
	 * new IDs, revision 1, references between the copies redirected). Without a resource store there are no
	 * resources to copy.
	 *
	 * @return array<string, string> old resource id => new resource id
	 */
	public function copyResources(string $fromProject, string $toProject, ?string $note = null): array
	{
		if (!$this->c->has(ResourceStoreInterface::class)) {
			return [];
		}
		return array_map('strval', $this->c->get(ResourceStoreInterface::class)->copyToProject($fromProject, $toProject, $note));
	}

	/** Number of resources of a project. */
	public function countResources(string $projectId): int
	{
		global $wpdb;
		$table = $this->schema()->table('resources');
		$n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `project_id` = %s", $projectId));
		$this->failOnError();
		return $n;
	}

	/**
	 * A few resources of a project (for dependency messages).
	 *
	 * @return list<array{type: string, id: string, name: string}>
	 */
	public function sampleResources(string $projectId, int $limit = 20): array
	{
		global $wpdb;
		$table = $this->schema()->table('resources');
		$rows = $wpdb->get_results($wpdb->prepare("SELECT `id`, `type`, `res_key` FROM `{$table}` WHERE `project_id` = %s ORDER BY `id` ASC LIMIT %d", $projectId, $limit), ARRAY_A);
		$this->failOnError();
		return array_map(static fn (array $r): array => ['type' => 'resource', 'id' => (string) $r['id'], 'name' => trim((string) $r['type'] . ' ' . (string) ($r['res_key'] ?? ''))], is_array($rows) ? $rows : []);
	}

	/** Media attachments bound to a project. */
	public function countMedia(string $projectId): int
	{
		global $wpdb;
		$table = $this->schema()->table('media_projects');
		$n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `project_id` = %s", $projectId));
		$this->failOnError();
		return $n;
	}

	/** Bind the media of one project to another as well. @return int attachments bound */
	public function copyMedia(string $fromProject, string $toProject): int
	{
		global $wpdb;
		$table = $this->schema()->table('media_projects');
		$ids = $wpdb->get_col($wpdb->prepare("SELECT `attachment_id` FROM `{$table}` WHERE `project_id` = %s", $fromProject));
		$this->failOnError();
		$now = gmdate('Y-m-d H:i:s');
		$n = 0;
		foreach (is_array($ids) ? $ids : [] as $attachmentId) {
			$r = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$table}` (`attachment_id`, `project_id`, `created_at`) VALUES (%d, %s, %s)", (int) $attachmentId, $toProject, $now));
			if ($r === false) {
				throw $this->failure();
			}
			$n += (int) $r;
		}
		return $n;
	}

	/** Remove the media bindings of a project (the attachments stay). */
	public function unbindMedia(string $projectId): void
	{
		global $wpdb;
		$table = $this->schema()->table('media_projects');
		if ($wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE `project_id` = %s", $projectId)) === false) {
			throw $this->failure();
		}
	}

	private function schema(): Schema
	{
		return $this->c->has(Schema::class) ? $this->c->get(Schema::class) : new Schema();
	}

	private function failOnError(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			throw $this->failure();
		}
	}

	private function failure(): TrlException
	{
		global $wpdb;
		error_log('[ai-agent-wp-landing-builder] database error (data): ' . (string) $wpdb->last_error);
		return new TrlException('trl_internal', 'Database error.');
	}
}
