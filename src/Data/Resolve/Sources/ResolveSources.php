<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Sources;

/**
 * What the Resolver reads besides the document: constructor-level values, the project, shared resources.
 * WORKING — live tables (LiveSources); VERSION — only the self-contained snapshot (SnapshotSources).
 */
interface ResolveSources
{
	/** ResolveContext::WORKING | ResolveContext::VERSION */
	public function mode(): string;

	/** Constructor-level value of an inheritable key. */
	public function setting(string $key): mixed;

	/** Constructor-level design tokens: name => value. */
	public function constructorTokens(): array;

	/** Constructor-level variable definitions: name => definition. */
	public function constructorVariables(): array;

	/** Default time zone of validity windows. */
	public function timezone(): string;

	/** @return array{id:string, name:string, settings:array}|null */
	public function project(): ?array;

	/**
	 * A resource at the revision that applies: $pinned (a revision fixed by the working copy) or the latest
	 * one; in a snapshot — the copy it holds. Null — missing (or the pinned revision does not exist).
	 *
	 * @return array{id:string, type:string, revision:int, latest_revision:int, payload:mixed, project_id:?string}|null
	 */
	public function resource(string $id, ?int $pinned): ?array;

	/** Content other modules fixed in the snapshot (collections, link rules): module => data; [] when working. */
	public function fixed(): array;

	/** @return array<string, array{revision:int, type:string, payload:mixed}> every resource read so far */
	public function used(): array;
}
