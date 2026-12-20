<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Identity;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PublishHookInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;

/**
 * On publication (and rollback) writes the web app manifest file of the published version, after the
 * publish transaction commits (Tx::afterCommit). The page render writes the same file when it is
 * missing, so the link never points to nothing; files are content-addressed and never change.
 */
final class ManifestPublisher implements PublishHookInterface
{
	public function __construct(private readonly Container $c)
	{
	}

	public function onPublish(array $landing, array $version, string $publicUrl): void
	{
		Tx::afterCommit(function () use ($landing, $version, $publicUrl): void {
			try {
				$state = $this->state($landing, $version);
				$head = $this->c->get(IdentityHead::class);
				$manifest = Manifest::build($state, $publicUrl, static fn (int $id): ?array => $head->media($id));
				if ($manifest !== null) {
					Manifest::write($this->c->get(AssetStore::class), (string) $landing['id'], Manifest::json($manifest));
				}
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] manifest on publish: ' . $e->getMessage());
			}
		});
	}

	public function onUnpublish(array $landing, string $behavior, ?string $publicUrl, ?string $target = null): void
	{
		// nothing: manifest files are content-addressed and stay for cached copies of the page
	}

	private function state(array $landing, array $version): ComputedState
	{
		$snapshot = is_array($version['snapshot'] ?? null) ? $version['snapshot'] : [];
		$document = is_array($snapshot['document'] ?? null) ? $snapshot['document'] : $snapshot;
		if ($this->c->has(ResolverInterface::class)) {
			$ctx = new ResolveContext((string) $landing['id'], isset($landing['project_id']) ? (string) $landing['project_id'] : null, ResolveContext::VERSION, [], null, $snapshot);
			return $this->c->get(ResolverInterface::class)->resolve($document, $ctx);
		}
		return new ComputedState($document);
	}
}
