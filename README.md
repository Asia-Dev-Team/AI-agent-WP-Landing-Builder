# AI-agent WP Landing Builder

A WordPress plugin: a landing page builder fully managed by an AI agent through its REST API (`ai-landing/v1`).
The agent creates projects and landings, builds the component tree, sets styles and fonts, public addresses and
redirects, uploads media, writes SEO data and JSON-LD, adds target actions and analytics, previews, publishes and
rolls back versions. People see the landings in a read-only dashboard in the WordPress admin.

The builder is managed only by the AI agent, and the agent reaches it only through the
[AI-agent WP Access](https://github.com/Asia-Dev-Team/AI-agent-WP-Access) plugin: without it nobody can manage
landings.

## Requirements

- WordPress 7.0+
- PHP 8.5+
- The [AI-agent WP Access](https://github.com/Asia-Dev-Team/AI-agent-WP-Access) plugin, active

## Installation

1. Install and activate **AI-agent WP Access** (see its README): it creates the WordPress user `ai-agent`, the agent
   door and its settings screen (Tools → AI agent).
2. Copy this repository into `wp-content/plugins/ai-agent-wp-landing-builder/` and activate
   **AI-agent WP Landing Builder** in Plugins. Activation creates the plugin's database tables.
3. On the AI-agent WP Access screen turn agent access on and make sure the builder routes (`/ai-landing/v1`) are
   allowed. The dashboard **Landings** shows a red warning while the agent cannot reach the builder.

## Connecting the agent

The agent connects through AI-agent WP Access:

- authentication — the WordPress user `ai-agent` with an application password (HTTP Basic, `ai-agent:<password>`);
- the door header `X-AI-Agent-Door` with the door secret.

Both are issued by the site owner in AI-agent WP Access. Never put them into documents or data.

- API address: `https://<site>/wp-json/ai-landing/v1/`
- Self-description: `GET /` (versions, modules, limits, links) and `GET /openapi` (OpenAPI 3.1 of the installed
  modules with a quick guide for the agent, request schemas and checked examples). Registries:
  `GET /registry/components`, `/registry/styles`, `/registry/actions`, `/registry/integrations`,
  `/registry/events`, `/registry/errors`, `/registry/examples`.

If the agent reaches the site at another address than the site's own REST address, set it in
`describe.agent_base_url` (see [Defaults](#defaults)): it becomes the first server of `GET /openapi` and the base of
the links of `GET /`.

## What it can do

- **Structure** — projects, landings (records and working copies), templates, copies; JSON Patch and JSON Merge
  Patch; revisions with `If-Match`, dry runs, idempotency keys, atomic batches, long operations as jobs; a change log.
- **Components** — base and composite component types (hero, cards, pricing, FAQ, tabs, slider, gallery, reviews,
  contacts, header, footer, navigation, language switcher…), a library of reusable components, safe HTML and SVG,
  embeds from allowed sources; accessible markup.
- **Styles and fonts** — design tokens, adaptive styles per breakpoint, states and animations, design sets shared by
  a project, the agent's own CSS (validated and limited to the landing), uploaded fonts (WOFF/WOFF2), icons, theme
  color and web app manifest.
- **Addresses and redirects** — any public path the agent chooses, checked against WordPress content, its rewrite
  rules, files and the usual nginx locations; trailing slash policy, redirects, 404/410 for retired addresses,
  language groups with hreflang.
- **Media** — uploads into the WordPress media library, per-use alt, crop and focal point, AVIF/WebP derivatives,
  responsive images, usage checks before replacement or deletion.
- **SEO and JSON-LD** — titles, descriptions, canonical, Open Graph, robots, an automatic Schema.org graph and the
  agent's own nodes, checks, a landings sitemap.
- **Actions and analytics** — target actions (messengers, phone, email, maps, links), URL parameter rules, internal
  linking lists, analytics connections and managed events with several recipients, consent.
- **Component visibility** — show / hide / toggle any component by its ID, client variables, chains of actions on
  one click, initial visibility by the consent decision or a client variable, states remembered per project.
- **Publishing** — publish and unpublish (single and batch), validity windows, a render cache, targeted cache purge.
- **Versions** — every publication is a self-contained version; restore and rollback.
- **Preview** — preview links to the working copy or a version, with expiry and revocation.
- **Export and import** — bundles of projects and landings with their resources and media.

## Dashboard "Landings"

A read-only admin page (menu **Landings**, for users with `manage_options`): overview, landings with filters,
details of a landing, the change log, the state of agent access and the agent's latest requests to the builder
(from the AI-agent WP Access journal). The only action is a preview link of the working copy. Landings are changed
only by the agent through the API.

## Optional integrations

- **Recrawler** — if the Recrawler plugin is active, search engines are notified about published landings through
  its own hooks (`indexing.notify`: `recrawler`, `simulate` — journal only, or `off`; outside the `production`
  environment the default is `simulate`).
- **nginx cache purge** — targeted purge of the nginx page cache after publishing and address changes, only when a
  purge address is set: `define('TRL_CACHE_PURGE_BASE', 'http://127.0.0.1');` in `wp-config.php` (127.0.0.1 or the
  site's own host; requests go to `<base>/purge<path>`). `TRL_CACHE_PURGE_HOST` sets the `Host` header (default — the
  host of the site). Without `TRL_CACHE_PURGE_BASE` nothing is purged.

## Defaults

Every setting of the builder is a documented default: `GET /defaults` lists them with descriptions and JSON
Schemas, `PATCH /defaults` (with `If-Match`) overrides them. Locked keys (security and integrity limits) change
only in `wp-config.php`, with the constant `TRL_DEFAULTS` (key ⇒ value):

```php
define('TRL_DEFAULTS', [
    'describe.agent_base_url' => 'https://agent.example.com/wp-json/ai-landing/v1/',
    'indexing.notify'         => 'off',
]);
```

A value that does not match the key's schema is ignored and logged.

## Tests

```bash
tools/test.sh                  # all unit tests
tools/test.sh tests/unit/Core  # a file or folder
tools/test.sh SomeTest         # PHPUnit --filter
```

Runs PHPUnit 13.5 (downloaded once into `~/.cache/trl` and checked by its published SHA-256) on the local PHP 8.5+
in a temporary copy of the plugin, against the WordPress stubs of `tests/stubs/`; no WordPress installation is
needed.

## Bundled libraries

Third-party libraries live in `vendor-prefixed/` with namespaces prefixed by
[Strauss](https://github.com/BrianHenryIE/strauss) (`AsiaDevTeam\LandingBuilder\Vendor\`), so they never clash with
other plugins. `tools/vendor.sh install` rebuilds the folder from `composer.lock` (`update` — from `composer.json`).

| Library | Version | License |
|---|---|---|
| [opis/json-schema](https://opis.io/json-schema) | 2.6.3 | Apache-2.0 |
| [opis/string](https://opis.io/string) | 2.2.0 | Apache-2.0 |
| [opis/uri](https://opis.io) | 1.2.0 | Apache-2.0 |
| [swaggest/json-diff](https://github.com/swaggest/json-diff) | 3.12.1 | MIT |
| [enshrined/svg-sanitize](https://github.com/darylldoyle/svg-sanitizer) | 1.1.1 | GPL-2.0-or-later |
| [symfony/html-sanitizer](https://symfony.com) | 8.2.2 | MIT |
| [league/uri](https://uri.thephpleague.com) | 7.10.1 | MIT |
| [league/uri-interfaces](https://uri.thephpleague.com) | 7.10.1 | MIT |
| [psr/http-factory](https://github.com/php-fig/http-factory) | 1.1.0 | MIT |
| [psr/http-message](https://github.com/php-fig/http-message) | 2.0 | MIT |
| [sabberworm/php-css-parser](https://github.com/MyIntervals/PHP-CSS-Parser) | 9.5.0 | MIT |
| [matthiasmullie/minify](https://github.com/matthiasmullie/minify) | 1.3.76 | MIT |
| [matthiasmullie/path-converter](https://github.com/matthiasmullie/path-converter) | 1.1.3 | MIT |

The license texts of the libraries are in their folders in `vendor-prefixed/`.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
