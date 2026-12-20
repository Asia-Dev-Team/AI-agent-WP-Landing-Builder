<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * A functional module of the builder (data, components, style, routing, media, seo, actions,
 * integrations, lifecycle, describe). Each module owns its folder under src/, its document
 * sections, its JSON Schemas, its defaults and its REST controllers.
 */
interface ModuleInterface
{
	/** Stable module id, e.g. "components". */
	public function id(): string;

	/**
	 * Register services, schemas, document sections, defaults, error codes, registries.
	 * Called once on plugins_loaded, before any boot(). Must not add WordPress hooks
	 * that depend on other modules' services being booted.
	 */
	public function register(Container $c): void;

	/** Add WordPress hooks. REST controllers go to Registry::CONTROLLERS (registered on rest_api_init). */
	public function boot(Container $c): void;
}
