<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Api\ComputedController;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Api\ResourcesController;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DbDependencyRows;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DbLandingReader;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DbResourceRows;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DependencyRowsInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * The "Resolve" part of the Data module: shared resources with revisions, the Resolver (inheritance,
 * variables, linked components, validity), dependencies, snapshots, validity report.
 * DataModule calls register() and boot() of this class (if it exists).
 */
final class ResolveModulePart
{
	public const MODULE = 'data';

	public function register(Container $c): void
	{
		$c->set(InheritableRegistry::class, static fn (Container $c): InheritableRegistry => new InheritableRegistry($c->get(Defaults::class)));
		$schema = static fn (Container $c): Schema => $c->has(Schema::class) ? $c->get(Schema::class) : new Schema();
		// Storage on MySQL unless already provided (tests put in-memory implementations first).
		if (!$c->has(ResourceRowsInterface::class)) {
			$c->set(ResourceRowsInterface::class, static fn (Container $c): ResourceRowsInterface => new DbResourceRows($schema($c)));
		}
		if (!$c->has(DependencyRowsInterface::class)) {
			$c->set(DependencyRowsInterface::class, static fn (Container $c): DependencyRowsInterface => new DbDependencyRows($schema($c)));
		}
		if (!$c->has(LandingReaderInterface::class)) {
			$c->set(LandingReaderInterface::class, static fn (Container $c): LandingReaderInterface => new DbLandingReader($schema($c), $c));
		}
		$c->set(DependencyService::class, static fn (Container $c): DependencyService => new DependencyService($c->get(DependencyRowsInterface::class), $c->get(LandingReaderInterface::class)));
		$c->set(DependencyServiceInterface::class, static fn (Container $c): DependencyServiceInterface => $c->get(DependencyService::class));
		$c->set(ResourceStore::class, static fn (Container $c): ResourceStore => new ResourceStore(
			$c->get(ResourceRowsInterface::class),
			$c->get(DependencyService::class),
			$c->get(LandingReaderInterface::class),
			$c->get(SchemaRegistry::class),
			$c,
		));
		$c->set(ResourceStoreInterface::class, static fn (Container $c): ResourceStoreInterface => $c->get(ResourceStore::class));
		$c->set(Resolver::class, static fn (Container $c): Resolver => new Resolver(
			$c->get(InheritableRegistry::class),
			$c->get(Defaults::class),
			$c->get(SchemaRegistry::class),
			$c->get(ResourceRowsInterface::class),
			$c->get(LandingReaderInterface::class),
			$c,
		));
		$c->set(ResolverInterface::class, static fn (Container $c): ResolverInterface => $c->get(Resolver::class));
		$c->set(Snapshots::class, static fn (Container $c): Snapshots => new Snapshots(
			$c->get(Resolver::class),
			$c->get(DependencyService::class),
			$c->get(LandingReaderInterface::class),
			$c->get(InheritableRegistry::class),
			$c->get(Defaults::class),
			$c,
		));
		$c->set(SnapshotServiceInterface::class, static fn (Container $c): SnapshotServiceInterface => $c->get(Snapshots::class));
		$c->set(ExpiryReport::class, static fn (Container $c): ExpiryReport => new ExpiryReport(
			$c->get(Resolver::class),
			$c->get(LandingReaderInterface::class),
			$c->get(ResourceStore::class),
			$c->get(DependencyService::class),
			$c->get(Defaults::class),
		));
		$c->set(DocumentValidator::class, static fn (Container $c): DocumentValidator => new DocumentValidator(
			$c->get(InheritableRegistry::class),
			$c->get(ResourceRowsInterface::class),
		));

		self::defaults($c->get(Defaults::class));
		self::errors();
		Schemas::register($c->get(SchemaRegistry::class), $c->get(Document::class), $c->get(InheritableRegistry::class));
		$c->get(ResourceStore::class)->defineType('variables', Schemas::variablesResource(), self::MODULE, 'Shared project variables: {variables: {name: {type, value, validity?}}}. Listed in uses.resources of a landing they form the project level of variables.');

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new ResourcesController($c));
		$registry->add(Registry::CONTROLLERS, new ComputedController($c));
	}

	public function boot(Container $c): void
	{
		do_action(InheritableRegistry::ACTION, $c->get(InheritableRegistry::class));

		add_filter(Hooks::VALIDATE_DOCUMENT, static fn (mixed $errors, mixed $document, mixed $landingId = null, mixed $projectId = null): array => $c->get(DocumentValidator::class)->filter($errors, $document, $landingId, $projectId), 10, 4);
		add_action(Hooks::LANDING_SAVED, static function (mixed $landingId, mixed $document, mixed $revision = null) use ($c): void {
			if (is_string($landingId) && is_array($document)) {
				$c->get(Snapshots::class)->onLandingSaved($landingId, $document);
			}
		}, 10, 3);
		// before the landing and its versions go: their snapshots' dependency rows go too
		add_action(Hooks::LANDING_DELETING, static function (mixed $landingId) use ($c): void {
			if (is_string($landingId)) {
				$c->get(Snapshots::class)->onLandingDeleting($landingId);
			}
		}, 10, 1);
		add_action(Hooks::LANDING_DELETED, static function (mixed $landingId) use ($c): void {
			if (is_string($landingId)) {
				$c->get(Snapshots::class)->onLandingDeleted($landingId);
			}
		}, 10, 1);
	}

	private static function defaults(Defaults $d): void
	{
		$p = SchemaRegistry::ID_PREFIX;
		$d->define('data.timezone', 'UTC', ['type' => 'string', 'format' => 'trl-timezone'], 'Default time zone of validity windows (variables, values, nodes, landings) when "tz" is not given.', self::MODULE);
		$d->define('data.tokens', [], ['$ref' => $p . 'tokens-map'], 'Constructor-level design tokens (name => CSS value), inherited by projects (design resources), landings and nodes.', self::MODULE);
		$d->define('data.variables', [], ['$ref' => $p . 'variables-map'], 'Constructor-level variables (name => {type, value, validity?}), visible on every landing unless overridden.', self::MODULE);
		$d->define('data.expiry_upcoming_days', 7, ['type' => 'integer', 'minimum' => 0, 'maximum' => 366], 'GET /expiry/report: "ending soon" means within this many days (unless ?days= is given).', self::MODULE);
		$d->define('data.variable_depth_limit', 32, ['type' => 'integer'], 'Maximum nesting of variables that use other variables (cycle and depth guard).', self::MODULE, true);
		$d->define('data.library_depth_limit', 8, ['type' => 'integer'], 'Maximum nesting of linked library components.', self::MODULE, true);
	}

	private static function errors(): void
	{
		$m = self::MODULE;
		foreach ([
			// API errors
			'trl_data_unknown_resource_type' => [422, 'Unknown resource type (see GET /resources/types).'],
			'trl_data_no_draft' => [409, 'The resource has no prepared changes.'],
			'trl_data_setting_level' => [422, 'This setting cannot be overridden at this level (see GET /settings/inheritable).'],
			'trl_data_variable_type' => [422, 'The value does not match the variable type.'],
			'trl_data_fallback_missing' => [422, 'Rule "fallback" needs a fallback value (a node id for nodes).'],
			'trl_data_validity_invalid' => [422, 'Invalid validity window (date-time, time zone, from < to).'],
			// Resolver issues (GET /landings/{id}/computed, /validate, publication)
			'trl_data_variable_missing' => [422, 'A variable is used but not defined at this node, its parents, the landing, the project or the constructor.'],
			'trl_data_variable_no_value' => [422, 'A variable has no value.'],
			'trl_data_variable_cycle' => [422, 'Variables refer to each other in a cycle.'],
			'trl_data_variable_depth' => [422, 'Variables nest deeper than the limit (32).'],
			'trl_data_variable_path' => [422, 'A variable has no such field.'],
			'trl_data_variable_invalid' => [422, 'A variable definition is not an object {type, value}.'],
			'trl_data_variable_disabled' => [422, 'A variable is explicitly disabled where it is used; nothing is inserted (warning).'],
			'trl_data_bad_reference' => [422, 'A reference object may only have "$var" (or "$param") and "$default".'],
			'trl_data_not_text' => [422, 'An array or object was inserted into a string as JSON (warning).'],
			'trl_data_media_url' => [422, 'An image variable was inserted into a string but its URL is not known (warning).'],
			'trl_data_param_missing' => [422, 'A parameter of a linked component has no value.'],
			'trl_data_param_unknown' => [422, 'The component has no such parameter (warning).'],
			'trl_data_param_not_text' => [422, 'A non-text parameter was inserted into a string as JSON (warning).'],
			'trl_data_param_outside_component' => [422, '{{param.…}} / {"$param": …} work only inside a linked library component.'],
			'trl_data_library_missing' => [422, 'The linked library component (or its pinned revision) is not available.'],
			'trl_data_library_type' => [422, 'library.ref is not a component resource.'],
			'trl_data_library_invalid' => [422, 'The component resource has no root node.'],
			'trl_data_library_cycle' => [422, 'A linked component includes itself.'],
			'trl_data_library_depth' => [422, 'Linked components are nested deeper than the limit.'],
			'trl_data_library_id_collision' => [422, 'An expanded node id is already used in the tree.'],
			'trl_data_library_node_limit' => [422, 'Linked components expand to more nodes than components.max_nodes.'],
			'trl_data_expansion_limit' => [422, 'Variables or parameters expand beyond the limits of one page (1 MiB per string, 8 MiB in all).'],
			'trl_data_library_children' => [422, 'Children of a linked component instance are ignored (warning).'],
			'trl_data_override_unknown' => [422, 'library.overrides names a node the component does not have (warning).'],
			'trl_data_unknown_setting' => [422, 'Unknown setting, ignored (warning).'],
			'trl_data_setting_invalid' => [422, 'A setting value does not match its schema; ignored at this level (warning).'],
			'trl_data_setting_twice' => [422, 'A setting is given both in /settings and in its section field (warning).'],
			'trl_data_value_expired' => [422, 'A value is past its validity and still shown by rule "keep" (warning).'],
			'trl_data_value_pending' => [422, 'A value has not started yet and is shown by rule "keep" (info).'],
			'trl_data_value_fallback' => [422, 'A value is outside its validity window; the fallback is used (info).'],
			'trl_data_value_hidden' => [422, 'A value is outside its validity window; the places that use it are hidden (info).'],
			'trl_data_value_invalid' => [422, 'A value is invalid after substitution (checked by the module that owns the place).'],
			'trl_data_node_expired' => [422, 'A node is past its validity and still shown by rule "keep" (warning).'],
			'trl_data_node_hidden' => [422, 'A node is outside its validity window and hidden (info).'],
			'trl_data_root_hidden' => [422, 'The root node is hidden by a validity rule (warning).'],
			'trl_data_landing_expired' => [422, 'The landing is past its end date (warning).'],
			'trl_data_landing_pending' => [422, 'The landing has not started yet (info).'],
			'trl_data_snapshot_missing' => [422, 'A version is resolved without its snapshot (warning).'],
			'trl_data_used_by_old_version' => [422, 'An old version uses the object; its snapshot keeps a copy (warning).'],
		] as $code => [$status, $message]) {
			Errors::register($code, $status, $message, false, $m);
		}
	}
}
