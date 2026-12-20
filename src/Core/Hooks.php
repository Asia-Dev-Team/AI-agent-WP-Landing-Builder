<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * WordPress hooks between the modules of the builder — names and signatures in one place.
 * All "inside the transaction" hooks run within the caller's Tx: write only module tables there,
 * external effects through Tx::afterCommit().
 */
final class Hooks
{
	/**
	 * Filter, on every save of a landing document (Data calls it before writing): modules add blocking
	 * integrity errors of their own section (Errors::item, path = JSON Pointer in the document).
	 * apply_filters(VALIDATE_DOCUMENT, array $errors, array $document, ?string $landingId, ?string $projectId): array
	 * $landingId is null when the landing is being created; $projectId is always known.
	 * Deep checks (render, SEO, links) belong to ValidatorContributorInterface (/validate, publishing).
	 */
	public const VALIDATE_DOCUMENT = 'trl_validate_document';

	/** Action, after a new landing is stored (inside the transaction): (string $landingId, array $record). */
	public const LANDING_CREATED = 'trl_landing_created';

	/** Action, after the working copy is saved (inside the transaction): (string $landingId, array $document, int $revision). */
	public const LANDING_SAVED = 'trl_landing_saved';

	/** Action, right before a landing is deleted (inside the transaction): (string $landingId, array $record). */
	public const LANDING_DELETING = 'trl_landing_deleting';

	/** Action, after a landing is deleted (inside the transaction): (string $landingId). Routing releases its reservation. */
	public const LANDING_DELETED = 'trl_landing_deleted';

	/** Action, a shared resource got a new revision (inside the transaction): (array $resource, ?int $previousRevision). */
	public const RESOURCE_CHANGED = 'trl_resource_changed';

	/** Action, a shared resource was deleted (inside the transaction): (array $resource). */
	public const RESOURCE_DELETED = 'trl_resource_deleted';

	/** Action, a project was created or changed (inside the transaction): (string $projectId, int $revision). */
	public const PROJECT_SAVED = 'trl_project_saved';

	/** Action, a project was deleted (inside the transaction): (string $projectId). */
	public const PROJECT_DELETED = 'trl_project_deleted';

	/**
	 * Action, once per request when the Resolver builds its registry of inheritable parameters:
	 * (Data\Resolve\InheritableRegistry $registry) — modules declare their inheritable settings/tokens.
	 */
	public const INHERITABLE_PARAMS = 'trl_inheritable_params';

	/** Filter: JSON Pointer patterns of the computed document where variables are not substituted (custom CSS…): (list<string> $patterns). */
	public const RESOLVE_NO_SUBSTITUTION = 'trl_resolve_no_substitution';

	/**
	 * Filter: check a value after variable substitution (e.g. CSS values re-validated by Style); errors drop the value:
	 * (array $errors, string $path, mixed $value, mixed $original, ?string $landingId): array
	 */
	public const RESOLVE_VALUE_CHECK = 'trl_resolve_value_check';

	/**
	 * Filter: data other modules fix in a version snapshot at publication (collection members, link rule results):
	 * (array $fixed, string $landingId, array $document, array $resources): array — keyed by module.
	 */
	public const SNAPSHOT_FIXED = 'trl_snapshot_fixed';

	/** Filter: conflicts between validity windows and structured data for /expiry/report: (array $conflicts, array $landing, mixed $state): array. */
	public const EXPIRY_CONFLICTS = 'trl_expiry_conflicts';

	/**
	 * Filter, Routing: hreflang alternates of a landing from its language group:
	 * (array $alternates, string $landingId, array $options = ['indexable_only' => bool]): list<array{lang, url, landing_id}> (+ x-default).
	 * SEO uses indexable_only => true, a language switcher component — false.
	 */
	public const LANG_ALTERNATES = 'trl_lang_alternates';

	/**
	 * Filter, called by the resource store before writing a payload: integrity checks of the owner module of the type:
	 * (array $errors, string $type, mixed $payload, ?string $projectId, ?string $resourceId): array of Errors::item().
	 */
	public const VALIDATE_RESOURCE = 'trl_validate_resource';

	/** Action, Media: derivatives of attachments became ready (pages rendered before used fallbacks): (list<int> $attachmentIds). */
	public const MEDIA_DERIVATIVES_READY = 'trl_media_derivatives_ready';

	/** Action, Media: the file of an attachment was replaced: (int $attachmentId, array{reason:string, old_url:string, new_url:string, affected:array} $info). */
	public const MEDIA_CHANGED = 'trl_media_changed';

	/**
	 * Filter, PageTemplate: the code of the client bundle before it is written (minification by Style):
	 * (string $js, list<string> $modules): string. The file name is the hash of the result.
	 */
	public const SCRIPT_BUNDLE_CODE = 'trl_script_bundle_code';

	/**
	 * Filter, SEO: indexing status of a just published/unpublished landing for the publish answer:
	 * (array $indexing, string $landingId, string $publicUrl): array — default ['status' => 'queued'].
	 */
	public const INDEXING_PENDING = 'trl_seo_pending';

	/**
	 * Action, SEO: rebuild the sitemap and notify Recrawler for landings changed by a publication — fired after the
	 * answer is sent (Lifecycle AfterResponse) and in phase (c) of batch publishing: (list<string> $landingIds).
	 */
	public const INDEXING_FLUSH = 'trl_seo_flush';

	/**
	 * Filter, Components → Actions: attributes of an element for the node's actions (links, buttons, CTA):
	 * (array $attrs, array $node, RenderContext $ctx): array. Allowed keys: href, target, rel, download, hreflang,
	 * type, referrerpolicy, command, commandfor, popovertarget, popovertargetaction, title, aria-*, data-*.
	 * Components applies it (Kit::ACTION_FILTER).
	 */
	public const COMPONENT_ACTION_ATTRS = 'trl_component_action_attrs';

	/**
	 * Action, Components: the component type registry is being built (once, on first use): (object $registry,
	 * object $kit) — other modules add their types with $registry->add(ComponentTypeInterface $type) and build the
	 * element wrapper with the same toolkit ($kit) the built-in types use (attributes, classes, roles, events,
	 * ids), so their nodes are rendered, validated, styled and tracked like the built-in ones.
	 */
	public const COMPONENT_TYPES = 'trl_component_types';

	/**
	 * Filter, for cache invalidation: landings whose published pages link to a landing, also through dynamic targets
	 * (groups, collections, link rules) that are not in trl_dependencies: (list<string> $landingIds, string $landingId): list<string>.
	 * Actions fills it from the link graph; Lifecycle adds the result to the purge of a publication.
	 */
	public const REFERRING_LANDINGS = 'trl_referring_landings';

	/** Filter: template parts → document sections: (array $sections): array. */
	public const TEMPLATE_SECTIONS = 'trl_template_sections';

	/** Filter: node fields copied by template parts: (array $map): array. */
	public const TEMPLATE_NODE_FIELDS = 'trl_template_node_fields';

	/**
	 * Action, fired by Tx on every rollback (of a savepoint too): modules drop in-memory caches of this request
	 * (memoized lookups, "does not exist" answers) that may hold data of the rolled-back work. No arguments.
	 */
	public const CACHE_RESET = 'trl_cache_reset';

	/** Action, the stored DB version is behind (Plugin::maybeMigrate): (int $from, int $to). */
	public const MIGRATE = Plugin::MIGRATE_ACTION;

	/** Action, the plugin is being deactivated: purge live routes from the nginx cache, remove generated files. */
	public const DEACTIVATE = Plugin::DEACTIVATE_ACTION;
}
