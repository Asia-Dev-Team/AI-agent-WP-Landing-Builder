<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Components\Api\ComponentsController;
use AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService;
use AsiaDevTeam\LandingBuilder\Components\Ops\ComponentService;
use AsiaDevTeam\LandingBuilder\Components\Ops\TreeOps;
use AsiaDevTeam\LandingBuilder\Components\Render\BodyRenderer;
use AsiaDevTeam\LandingBuilder\Components\Render\ComponentsHead;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeSchema;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator;
use AsiaDevTeam\LandingBuilder\Components\Types\Base;
use AsiaDevTeam\LandingBuilder\Components\Types\Composite;
use AsiaDevTeam\LandingBuilder\Components\Validate\ComponentsValidator;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\Svg;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Components module (B): component types (base and composite), the "tree" section of the landing
 * document and its integrity, the body renderer (BodyRendererInterface), safe HTML / SVG / embeds,
 * client behaviors (assets/js/components.js), the component API and the "component" resource type
 * (library).
 */
final class ComponentsModule implements ModuleInterface
{
	public function id(): string
	{
		return 'components';
	}

	public function register(Container $c): void
	{
		$this->defaults($c->get(Defaults::class));
		$this->errors();

		$c->set(Kit::class, static fn (Container $c): Kit => self::kit($c));
		$c->set(ComponentRegistry::class, static fn (Container $c): ComponentRegistry => $c->get(Kit::class)->registry);
		$c->set(EmbedService::class, static fn (Container $c): EmbedService => $c->get(Kit::class)->embed);
		$c->set(TreeSchema::class, static fn (Container $c): TreeSchema => new TreeSchema($c->get(ComponentRegistry::class), $c->get(Kit::class), (int) $c->get(Defaults::class)->get('components.max_nodes')));
		$c->set(TreeValidator::class, static fn (Container $c): TreeValidator => new TreeValidator($c->get(ComponentRegistry::class), (int) $c->get(Defaults::class)->get('components.max_nodes'), (int) $c->get(Defaults::class)->get('components.max_depth')));
		$c->set(TreeOps::class, static fn (Container $c): TreeOps => new TreeOps($c->get(ComponentRegistry::class), $c->get(SchemaRegistry::class), $c->get(Kit::class)->settings));
		$c->set(ComponentService::class, static fn (Container $c): ComponentService => new ComponentService($c, $c->get(TreeOps::class), $c->get(TreeValidator::class), $c->get(SchemaRegistry::class)));
		$c->set(BodyRendererInterface::class, static fn (Container $c): BodyRenderer => new BodyRenderer($c->get(ComponentRegistry::class), $c->get(Kit::class)));

		$schemas = $c->get(SchemaRegistry::class);
		ApiSchemas::register($schemas);
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_components_action_attr_rejected' => 'An attribute produced for the actions of a node was rejected.',
			'trl_components_action_target_shared' => 'Copied nodes use a show / hide / toggle action shared with the original: it still targets the original node, not its copy (bind the copy to its own action).',
			'trl_components_broken_anchor' => 'Anchor link to an element that is not on the page.',
			'trl_components_button_without_action' => 'Button does nothing: no href, opens, copy or actions.',
			'trl_components_cycle' => 'Cycle in the component tree.',
			'trl_components_empty_name' => 'Link has no text, no children and no aria-label: screen readers announce only the address.',
			'trl_components_heading_skipped' => 'Heading levels jump (for example from H2 to H4).',
			'trl_components_html_removed' => 'Something was removed from agent HTML on output.',
			'trl_components_lang_switcher_empty' => 'Language switcher has fewer than two languages to show.',
			'trl_components_link_without_target' => 'Link has neither content.href nor actions: it is not focusable and leads nowhere.',
			'trl_components_media_missing' => 'The attachment of a component does not exist.',
			'trl_components_missing_alt' => 'Image has no alt text for this usage (content.alt, or props.decorative for a decorative image).',
			'trl_components_missing_h1' => 'The page has no H1 (one main heading is expected).',
			'trl_components_missing_reference' => 'A node refers to an object that is not defined.',
			'trl_components_missing_title' => 'A map or frame has no content.title: it is announced without a name.',
			'trl_components_multiple_h1' => 'The page has more than one H1.',
			'trl_components_multiple_main' => 'More than one visible <main> on the page.',
			'trl_components_no_main' => 'No visible node with tag "main": add a main landmark (the skip link targets it).',
			'trl_components_node_missing' => 'A node is referenced but does not exist.',
			'trl_components_param_missing' => 'A required parameter of a library component has no value.',
			'trl_components_svg_removed' => 'Something was removed from an SVG on output.',
			'trl_components_too_deep' => 'The component tree is deeper than allowed.',
			'trl_components_unknown_action' => 'A node refers to an action that is not defined in the section actions.',
			'trl_components_unknown_event' => 'A node refers to an event that is not defined in the section events.',
			'trl_components_unknown_param' => 'A component instance sets a parameter the component does not have.',
			'trl_components_visibility_script' => 'The client visibility script (assets/js/visibility.js) has no address on this site: visibility conditions, show / hide / toggle and remembered states would not work.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'components');
		}
		$schemas->add('tree', static fn (): array => $c->get(TreeSchema::class)->tree());
		$schemas->add('node', static fn (): array => $c->get(TreeSchema::class)->node());
		$schemas->add('component-resource', static fn (): array => $c->get(TreeSchema::class)->componentResource());
		foreach (RequestSchemas::all() as $name => $schema) {
			$schemas->add($name, $schema);
		}

		$c->get(Document::class)->section(
			'tree',
			['$ref' => SchemaRegistry::ID_PREFIX . 'tree'],
			['root' => 'root', 'nodes' => ['root' => ['id' => 'root', 'type' => 'page']]],
			'components',
			'Component tree: {root, nodes: {id: node}} — stable node ids, children order, types from GET /registry/components.',
		);

		if ($c->has(ResourceStoreInterface::class)) {
			$c->get(ResourceStoreInterface::class)->defineType(
				'component',
				['$ref' => SchemaRegistry::ID_PREFIX . 'component-resource'],
				'components',
				'Library component or group of components: a subtree of nodes with parameters; inserted as an independent copy or as a linked instance (central management).',
			);
		}

		add_action(Hooks::INHERITABLE_PARAMS, static function (mixed $params): void {
			if (!is_object($params) || !method_exists($params, 'declare')) {
				return;
			}
			$params->declare('components.i18n', [], ['type' => 'object'], 'Interface strings of components by language (see the default components.i18n).', 'components', ['project', 'landing']);
			$params->declare('components.video_facade', true, ['type' => 'boolean'], 'Video of a source is shown as a facade (player on click).', 'components', ['project', 'landing', 'node']);
			$params->declare('components.heading_checks', [], ['type' => 'object'], 'Levels of heading structure findings in /validate.', 'components', ['project', 'landing']);
			$params->declare('components.base_css', true, ['type' => 'boolean'], 'Print the base CSS of the used components.', 'components', ['project', 'landing']);
		});

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new ComponentsController($c));
		$registry->add(Registry::HEAD, new class ($c) implements HeadContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function head(ComputedState $state, RenderContext $ctx): array
			{
				return (new ComponentsHead($this->c->get(Kit::class)))->head($state, $ctx);
			}
		});
		$registry->add(Registry::VALIDATORS, new ComponentsValidator($c));
	}

	public function boot(Container $c): void
	{
		add_filter(Hooks::VALIDATE_DOCUMENT, static fn (mixed $errors, mixed $document = null, mixed $landingId = null): array => $c->get(TreeValidator::class)->filter($errors, $document, $landingId), 10, 3);
		// Library components written through /resources directly: the same integrity rules as the tree.
		add_filter(Hooks::VALIDATE_RESOURCE, static function (mixed $errors, mixed $type = null, mixed $payload = null) use ($c): array {
			$errors = is_array($errors) ? $errors : [];
			if ($type !== 'component' || !is_array($payload) || !is_string($payload['root'] ?? null) || !is_array($payload['nodes'] ?? null)) {
				return $errors;
			}
			return array_merge($errors, $c->get(TreeValidator::class)->validate(['root' => $payload['root'], 'nodes' => $payload['nodes']], ['tree' => $payload], '/payload', true));
		}, 10, 3);
	}

	/** The toolkit with the registry and every built-in type. */
	public static function kit(Container $c): Kit
	{
		$d = $c->get(Defaults::class);
		$siteHost = function_exists('home_url') ? (string) parse_url((string) home_url('/'), PHP_URL_HOST) : '';
		$urls = new UrlPolicy((array) $d->get('components.link_protocols'), (array) $d->get('components.html_image_hosts'), $siteHost);
		$registry = new ComponentRegistry();
		$kit = new Kit(
			$registry,
			$urls,
			new HtmlSanitizer($urls, (int) $d->get('components.html_max_bytes')),
			new Svg((int) $d->get('components.svg_max_bytes')),
			new EmbedService((array) $d->get('components.embed_providers'), (array) $d->get('components.embed_providers_extra'), (bool) $d->get('components.youtube_nocookie')),
			new Settings($d),
			$c->get(SchemaRegistry::class),
		);
		self::registerTypes($kit);
		// types of other modules (e.g. the "links" component of Actions) join here, when the registry is first built
		if (function_exists('do_action')) {
			do_action(\AsiaDevTeam\LandingBuilder\Core\Hooks::COMPONENT_TYPES, $registry, $kit);
		}
		return $kit;
	}

	public static function registerTypes(Kit $kit): void
	{
		$r = $kit->registry;
		foreach (Base\LayoutType::ids() as $id) {
			$r->add(new Base\LayoutType($kit, $id));
		}
		foreach ([Base\DividerType::class, Base\HeadingType::class, Base\TextType::class, Base\RichTextType::class, Base\ListType::class, Base\TableType::class, Base\QuoteType::class, Base\CaptionType::class, Base\LinkType::class, Base\ButtonType::class, Base\ImageType::class, Base\IconType::class, Base\SvgType::class, Base\VideoType::class, Base\MapType::class, Base\HtmlType::class, Base\EmbedType::class] as $class) {
			$r->add(new $class($kit));
		}
		foreach ([Composite\HeaderComposite::class, Composite\NavComposite::class, Composite\HeroComposite::class, Composite\GalleryComposite::class, Composite\SliderComposite::class] as $class) {
			$r->add(new $class($kit));
		}
		foreach (Composite\ItemsComposite::ids() as $id) {
			$r->add(new Composite\ItemsComposite($kit, $id));
		}
		foreach ([Composite\ComparisonComposite::class, Composite\PricingComposite::class, Composite\StepsComposite::class, Composite\ReviewsComposite::class] as $class) {
			$r->add(new $class($kit));
		}
		$r->add(new Composite\DisclosureComposite($kit, true));
		$r->add(new Composite\DisclosureComposite($kit, false));
		foreach ([Composite\TabsComposite::class, Composite\ContactsComposite::class, Composite\CtaComposite::class, Composite\StickyBarComposite::class, Composite\ModalComposite::class, Composite\FooterComposite::class, Composite\LangSwitcherComposite::class] as $class) {
			$r->add(new $class($kit));
		}
	}

	private function defaults(Defaults $d): void
	{
		$m = 'components';
		$d->define('components.link_protocols', ['http', 'https', 'mailto', 'tel'], ['type' => 'array', 'items' => ['type' => 'string']], 'Link protocols allowed in component links and safe HTML (schema format safe-url). Messenger and other deep links come from actions (module F).', $m, true);
		$d->define('components.html_image_hosts', [], ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'format' => 'hostname']], 'Hosts allowed for images in safe HTML and inline SVG besides the site itself (no external trackers by default).', $m);
		$d->define('components.embed_providers', EmbedService::BUILTIN, ['type' => 'array', 'uniqueItems' => true, 'items' => ['enum' => EmbedService::BUILTIN]], 'Enabled built-in embed sources: YouTube, Vimeo, Rutube, VK Video, Google Maps, Yandex Maps, OpenStreetMap.', $m);
		$d->define('components.embed_providers_extra', [], [
			'type' => 'array',
			'maxItems' => 50,
			'items' => [
				'type' => 'object',
				'required' => ['id', 'hosts'],
				'additionalProperties' => false,
				'properties' => [
					'id' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{1,31}$'],
					'title' => ['type' => 'string', 'maxLength' => 100],
					'kind' => ['enum' => ['video', 'map', 'other']],
					'hosts' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'format' => 'hostname']],
					'path_prefixes' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^/[^\\s]*$']],
					'allow' => ['type' => 'string', 'maxLength' => 300],
					'sandbox' => ['type' => 'string', 'maxLength' => 300],
					'referrerpolicy' => ['enum' => ['no-referrer', 'origin', 'strict-origin', 'strict-origin-when-cross-origin', 'same-origin']],
					'aspect_ratio' => ['enum' => EmbedService::ASPECTS],
				],
			],
		], 'Extra embed sources: https only, exact hosts, path prefixes; sandbox tokens limited to ' . implode(', ', EmbedService::SANDBOX_TOKENS) . ' (no top navigation).', $m);
		$d->define('components.youtube_nocookie', true, ['type' => 'boolean'], 'YouTube players from youtube-nocookie.com.', $m);
		$d->define('components.video_facade', true, ['type' => 'boolean'], 'Video of a source is a facade (preview + play; the player loads on click) unless the node sets props.facade.', $m);
		$d->define('components.base_css', true, ['type' => 'boolean'], 'Print the base CSS of the used components (zero specificity — agent styles override it). Node-specific structural rules (menu collapse, sticky bar space) are printed anyway.', $m);
		$d->define('components.i18n', [], ['type' => 'object', 'propertyNames' => ['pattern' => '^[a-z]{2,3}$'], 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 300]]], 'Interface strings of components by language ({"th": {"menu": "เมนู"}}) over the built-in ru/en: keys ' . implode(', ', array_keys(Settings::BUILTIN_I18N['en'])) . '. A landing overrides them in settings["components.i18n"].', $m);
		$d->define('components.heading_checks', ['multiple_h1' => 'warning', 'missing_h1' => 'warning', 'skipped_level' => 'info'], ['type' => 'object', 'additionalProperties' => false, 'properties' => ['multiple_h1' => ['enum' => ['error', 'warning', 'info', 'off']], 'missing_h1' => ['enum' => ['error', 'warning', 'info', 'off']], 'skipped_level' => ['enum' => ['error', 'warning', 'info', 'off']]]], 'Level of heading structure findings in /validate (error blocks publishing).', $m);
		$d->define('components.max_nodes', 5000, ['type' => 'integer'], 'Maximum nodes in a landing tree.', $m, true);
		$d->define('components.max_depth', 48, ['type' => 'integer'], 'Maximum depth of a landing tree.', $m, true);
		$d->define('components.html_max_bytes', 200000, ['type' => 'integer'], 'Maximum size of one safe HTML field, bytes.', $m, true);
		$d->define('components.svg_max_bytes', 200000, ['type' => 'integer'], 'Maximum size of one inline SVG, bytes.', $m, true);
	}

	private function errors(): void
	{
		$m = 'components';
		foreach ([
			['trl_components_node_not_found', 404, 'Node not found in the landing tree.'],
			['trl_components_unknown_type', 422, 'Unknown component type (see GET /registry/components).'],
			['trl_components_invalid_tree', 422, 'The component tree is inconsistent (root, parent/children, cycles, orphans).'],
			['trl_components_content_model', 422, 'This element cannot be placed here (HTML content model).'],
			['trl_components_structure', 422, 'A composite component lost a required inner node (role).'],
			['trl_components_id_conflict', 409, 'The node id is already used in this landing.'],
			['trl_components_unsafe_content', 422, 'Unsafe HTML, SVG or URL: scripts, event handlers, javascript: URLs, frames and forms are not allowed.'],
			['trl_components_bad_url', 422, 'The URL is not allowed (allowed: http, https, mailto, tel, relative).'],
			['trl_components_embed_not_allowed', 422, 'Embedding from this address is not allowed.'],
			['trl_components_invalid_svg', 422, 'The SVG is not valid (well-formed XML with an <svg> root, no DTD).'],
			['trl_components_bad_reference', 422, 'The node refers to a node of the wrong kind.'],
			['trl_components_duplicate_html_id', 422, 'The anchor / element id is used twice on the page.'],
			['trl_components_library_invalid', 422, 'The library component has no valid subtree.'],
			['trl_components_library_not_found', 404, 'Library component not found.'],
			['trl_components_cross_project', 422, 'Components and library items are shared only inside one project.'],
			['trl_components_unavailable', 503, 'A required module of the builder is not available.'],
		] as [$code, $status, $message]) {
			Errors::register($code, $status, $message, $status === 503, $m);
		}
	}
}
