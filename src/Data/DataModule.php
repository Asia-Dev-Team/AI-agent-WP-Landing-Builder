<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\TemplateStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Module "data" (A): projects, landings (records and working copies), templates —
 * the "store" part, here; shared resources with revisions, inheritance, variables, validity — the
 * "resolve" part (src/Data/Resolve/, class ResolveModulePart: register()/boot() are called from here when
 * the class exists).
 *
 * Services: ProjectStoreInterface / ProjectStore, LandingStoreInterface / LandingStore, TemplateStore,
 * repositories. Document section: meta. Routes: /projects, /landings, /templates.
 *
 * Hooks (inside the transaction of the change, so listeners write atomically): Hooks::VALIDATE_DOCUMENT,
 * LANDING_CREATED, LANDING_SAVED, LANDING_DELETING, LANDING_DELETED (src/Core/Hooks.php);
 * ProjectStore::SAVED_ACTION, ProjectStore::DELETED_ACTION; filters TemplateParts::SECTIONS_FILTER,
 * TemplateParts::NODE_FIELDS_FILTER.
 */
final class DataModule implements ModuleInterface
{
	public const ID = 'data';

	private const RESOLVE_PART = 'AsiaDevTeam\\LandingBuilder\\Data\\Resolve\\ResolveModulePart';

	private ?object $resolve = null;

	public function id(): string
	{
		return self::ID;
	}

	public function register(Container $c): void
	{
		$schema = static fn (Container $c): ?Schema => $c->has(Schema::class) ? $c->get(Schema::class) : null;
		$c->set(ProjectRepository::class, static fn (Container $c): ProjectRepository => new ProjectRepository($schema($c)));
		$c->set(LandingRepository::class, static fn (Container $c): LandingRepository => new LandingRepository($schema($c)));
		$c->set(TemplateRepository::class, static fn (Container $c): TemplateRepository => new TemplateRepository($schema($c)));
		$c->set(ProjectStore::class, static fn (Container $c): ProjectStore => new ProjectStore($c));
		$c->set(ProjectStoreInterface::class, static fn (Container $c): ProjectStore => $c->get(ProjectStore::class));
		$c->set(LandingStore::class, static fn (Container $c): LandingStore => new LandingStore($c));
		$c->set(LandingStoreInterface::class, static fn (Container $c): LandingStore => $c->get(LandingStore::class));
		$c->set(TemplateStore::class, static fn (Container $c): TemplateStore => new TemplateStore($c));
		$c->set(TemplateStoreInterface::class, static fn (Container $c): TemplateStore => $c->get(TemplateStore::class));

		DataSchemas::register($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		$c->get(Document::class)->section('meta', DataSchemas::meta(), DataSchemas::META_DEFAULT, self::ID, 'Identity of the landing: internal name (= record name), content language, region, text direction, locale.');
		self::errors();
		self::defaults($c->get(Defaults::class));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new ProjectsController($c));
		$registry->add(Registry::CONTROLLERS, new LandingsController($c));
		$registry->add(Registry::CONTROLLERS, new TemplatesController($c));

		if (class_exists(self::RESOLVE_PART)) {
			$class = self::RESOLVE_PART;
			$this->resolve = new $class();
			$this->resolve->register($c);
		}
	}

	public function boot(Container $c): void
	{
		if ($this->resolve !== null) {
			$this->resolve->boot($c);
		}
	}

	private static function errors(): void
	{
		Errors::register('trl_data_resource_missing', 422, 'The document refers to a shared resource that does not exist.', false, self::ID);
		Errors::register('trl_data_foreign_resource', 422, 'The document refers to a shared resource of another project: landings use only resources of their own project.', false, self::ID);
		Errors::register('trl_data_template_format', 422, 'Unsupported template_format of an exported template.', false, self::ID);
		Errors::register('trl_data_part_not_in_template', 422, 'A requested part is not in the template.', false, self::ID);
	}

	private static function defaults(Defaults $d): void
	{
		$d->define('data.template_default_parts', TemplateParts::PARTS, [
			'type' => 'array',
			'items' => ['enum' => TemplateParts::PARTS],
			'uniqueItems' => true,
			'minItems' => 1,
		], 'Parts of a new template when the request does not list them (POST /templates).', self::ID);
		$d->define('data.copy_suffix', ' (copy)', ['type' => 'string', 'maxLength' => 50], 'Appended to the name of a copy (duplicate of a project, landing or template) when no name is given.', self::ID);
		$d->define('data.new_landing_meta', ['lang' => 'ru', 'dir' => 'ltr', 'locale' => 'ru_RU'], [
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'lang' => ['type' => 'string', 'maxLength' => 20, 'pattern' => DataSchemas::BCP47],
				'region' => ['type' => 'string', 'pattern' => DataSchemas::REGION],
				'dir' => ['enum' => ['ltr', 'rtl']],
				'locale' => ['type' => 'string', 'pattern' => DataSchemas::LOCALE],
			],
		], 'Document meta of a new landing for the keys the request does not give (language, region, direction, locale).', self::ID);
	}
}
