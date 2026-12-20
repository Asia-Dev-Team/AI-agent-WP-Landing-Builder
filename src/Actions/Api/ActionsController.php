<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Api;

use AsiaDevTeam\LandingBuilder\Actions\Links\LinksType;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Actions\Types\MapLinks;
use AsiaDevTeam\LandingBuilder\Actions\Types\Messengers;
use AsiaDevTeam\LandingBuilder\Actions\UrlParams;
use AsiaDevTeam\LandingBuilder\Api\Controller;

/** GET /registry/actions — action types, messengers, map providers, URL parameter rules, placeholders, chains and client storage. */
final class ActionsController extends Controller
{
	public function register(): void
	{
		$this->route('/registry/actions', 'GET', [$this, 'registry'], ['response' => 'action-registry', 'summary' => 'Action types (required fields, link or not, default open mode), messengers, map providers, URL parameter rules (base, locked denied names), placeholders, link list sources, chains of actions and client storage of show / hide / toggle / set_var.', 'tags' => ['describe']]);
	}

	public function registry(): array
	{
		$params = $this->c->get(UrlParams::class);
		return [
			'types' => $this->c->get(ActionTypes::class)->describe(),
			'messengers' => $this->c->get(Messengers::class)->describe(),
			'map_providers' => $this->c->get(MapLinks::class)->ids(),
			'url_params' => [
				'base' => UrlParams::BASE,
				'locked_deny' => $params->locked(),
				'setting' => UrlParams::SETTING . ' (inheritable: project data.settings → landing settings); fields of an action url_params override it; resource type url_params — shared rules ({"ref": "res_…"})',
			],
			'placeholders' => [
				'{{visit.<name>|<default>}}' => 'value of an allowed visit parameter, inserted in the browser (URL, params, message)',
				'{{node.id}}, {{node.name}}, {{node.type}}, {{node.role}}' => 'the node the action is bound to',
				'{{action.id}}, {{action.name}}, {{action.type}}, {{placement}}' => 'the action and the place of use ("<node>:<action>")',
				'{{var.*}}, {{page.*}}, {{project.*}}' => 'variables and system values (resolver)',
			],
			'place_of_use' => 'Every element with an action is a separate place "<node id>:<action id>" (data-trl-node + data-trl-actions) — events and diagnostics name it.',
			'link_sources' => LinksType::SOURCES,
			'chains' => 'One click runs the actions of node.actions in their order (consent + hide, show + set_var…). With show / hide / toggle / set_var in the list a navigation action (produces_link) may be only one and must be the last (trl_actions_chain).',
			'client_steps' => ActionTypes::CLIENT_STEPS,
			'client_storage' => [
				'visibility' => 'trl_vis:<project_id> — {"<node id>": true|false}, states remembered by show / hide / toggle with persist; applied before the first paint to nodes with visibility.when and to the nodes persist actions of the page target (a remembered state wins over visibility.when)',
				'variables' => 'trl_var:<project_id> — {"<name>": value}, variables of set_var with persist (without persist — until the page is left)',
				'consent' => 'trl_consent:<project_id> — {"<category>": true|false, "*": true|false}, decisions of the consent mechanism per project of the page (TRL.consent, actions of type consent; "all" — every category of this project only), read as is by visibility.when; the old site-wide key trl_consent is not read',
				'unavailable' => 'localStorage blocked or damaged data: states, variables and consent decisions live only on the page',
			],
		];
	}
}
