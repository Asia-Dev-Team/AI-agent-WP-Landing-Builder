<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Admin;

use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\LandingStore;

/**
 * Admin page "Landings" (?page=trl-landings&view=overview|landings|details|journal): read only — landings are
 * managed by the AI agent through the API; the only action is a preview link (PreviewAction). Also the admin
 * notice when the agent door is missing or closed for the builder.
 */
final class DashboardPage
{
	public const SLUG = 'trl-landings';
	public const CAPABILITY = 'manage_options';
	private const VIEWS = ['overview', 'landings', 'details', 'journal'];

	public function __construct(private readonly DashboardData $data, private readonly AgentAccess $agent)
	{
	}

	/** Hook admin_menu. */
	public function menu(): void
	{
		add_menu_page(__('Landings', 'ai-agent-wp-landing-builder'), __('Landings', 'ai-agent-wp-landing-builder'), self::CAPABILITY, self::SLUG, [$this, 'render'], 'dashicons-layout');
	}

	/** Callback of the menu page. */
	public function render(): void
	{
		echo $this->html(wp_unslash($_GET));   // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped in html()
	}

	/** Hook admin_notices: the warning about agent access on every admin screen but the dashboard (it shows its own). */
	public function notice(): void
	{
		echo $this->noticeHtml(wp_unslash($_GET));   // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in noticeHtml()
	}

	public function noticeHtml(array $query): string
	{
		if (!current_user_can(self::CAPABILITY) || ($query['page'] ?? null) === self::SLUG) {
			return '';
		}
		return $this->agentWarning($this->agent->state(0), false);
	}

	/** The page for a query (GET parameters, unslashed). */
	public function html(array $query): string
	{
		if (!current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'ai-agent-wp-landing-builder'), '', ['response' => 403]);
		}
		$view = self::param($query, 'view');
		$view = in_array($view, self::VIEWS, true) ? $view : 'overview';
		$out = '<div class="wrap trl-dashboard"><h1>' . esc_html__('Landings', 'ai-agent-wp-landing-builder') . '</h1>'
			. '<p class="description">' . esc_html__('Read only: landings are managed by the AI agent through the builder API (ai-landing/v1).', 'ai-agent-wp-landing-builder') . '</p>'
			. $this->tabs($view);
		try {
			$out .= match ($view) {
				'landings' => $this->landingsView($query),
				'details' => $this->detailsView($query),
				'journal' => $this->journalView(),
				default => $this->overviewView(),
			};
		} catch (TrlException $e) {
			error_log('[ai-agent-wp-landing-builder] admin dashboard: ' . $e->errorCode . ': ' . $e->getMessage());
			$out .= self::error(esc_html__('The data could not be read. Details are in the PHP error log.', 'ai-agent-wp-landing-builder'));
		}
		return $out . '</div>';
	}

	// ------------------------------------------------------------------ views

	private function overviewView(): string
	{
		$o = $this->data->overview();
		$css = '<style>.trl-cards{display:flex;flex-wrap:wrap;gap:16px;margin:16px 0}'
			. '.trl-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 16px;flex:1 1 240px;max-width:380px;box-sizing:border-box}'
			. '.trl-card h2{margin:0 0 8px;font-size:14px}.trl-card p{margin:4px 0}.trl-card .trl-num{font-size:28px;font-weight:600;line-height:1.2}'
			. '.trl-card-bad{border-left:4px solid #d63638}.trl-card-good{border-left:4px solid #00a32a}</style>';

		$statusLines = '';
		foreach ($o['statuses'] as $status => $n) {
			$statusLines .= '<p><a href="' . esc_url(self::pageUrl(['view' => 'landings', 'status' => $status])) . '">' . Html::esc(self::statusLabel($status)) . '</a>: ' . (int) $n . '</p>';
		}
		$cards = self::card(esc_html__('Landings', 'ai-agent-wp-landing-builder'), '<p class="trl-num">' . (int) $o['total'] . '</p>' . $statusLines);
		$cards .= self::card(esc_html__('Projects', 'ai-agent-wp-landing-builder'), '<p class="trl-num">' . (int) $o['projects'] . '</p>');

		$last = $o['last_published'];
		$cards .= self::card(esc_html__('Last publication', 'ai-agent-wp-landing-builder'), $last === null
			? '<p>' . esc_html__('Nothing is published yet.', 'ai-agent-wp-landing-builder') . '</p>'
			: '<p><a href="' . esc_url(self::pageUrl(['view' => 'details', 'landing' => $last['id']])) . '">' . Html::esc($last['name']) . '</a></p>'
				. '<p>' . Html::esc(self::time($last['published_at'])) . '</p>'
				. ($last['url'] !== null ? '<p>' . self::link($last['url'], $last['url']) . '</p>' : ''));

		$ix = $o['indexing'];
		if ($ix === null) {
			$body = '<p>' . esc_html__('The SEO module is not loaded.', 'ai-agent-wp-landing-builder') . '</p>';
		} else {
			$body = '<p>' . esc_html__('Mode', 'ai-agent-wp-landing-builder') . ': <code>' . Html::esc((string) $ix['mode']) . '</code> — ' . Html::esc(self::modeLabel((string) $ix['mode'])) . '</p>';
			$body .= $ix['last'] === null
				? '<p>' . esc_html__('No notifications yet.', 'ai-agent-wp-landing-builder') . '</p>'
				: '<p>' . esc_html__('Last', 'ai-agent-wp-landing-builder') . ': ' . Html::esc(self::time($ix['last']['at'])) . ', <strong>' . Html::esc((string) ($ix['last']['status'] ?? '—')) . '</strong>, '
					. '<a href="' . esc_url(self::pageUrl(['view' => 'details', 'landing' => $ix['last']['landing_id']])) . '">' . Html::esc($ix['last']['landing_id']) . '</a></p>'
					. '<p>' . Html::esc($ix['last']['summary']) . '</p>';
		}
		$cards .= self::card(esc_html__('Search engine notifications', 'ai-agent-wp-landing-builder'), $body);

		$api = $o['api'];
		$dbOk = $api['db_version'] >= $api['db_expected'] && $api['migration_error'] === null;
		$body = '<p>' . esc_html__('Plugin version', 'ai-agent-wp-landing-builder') . ': ' . Html::esc((string) $api['version']) . '</p>'
			. '<p>' . sprintf(esc_html__('Database version: %1$d (expected %2$d)', 'ai-agent-wp-landing-builder'), (int) $api['db_version'], (int) $api['db_expected']) . '</p>'
			. ($api['migration_error'] !== null ? '<p><strong>' . esc_html__('Migration error', 'ai-agent-wp-landing-builder') . ':</strong> ' . Html::esc($api['migration_error']) . '</p>' : '')
			. '<p>' . esc_html__('Modules loaded', 'ai-agent-wp-landing-builder') . ': ' . (int) $api['modules'] . '</p>';
		$cards .= self::card(esc_html__('API state', 'ai-agent-wp-landing-builder'), $body, $dbOk ? '' : 'trl-card-bad');

		$cards .= self::card(esc_html__('Agent API address', 'ai-agent-wp-landing-builder'), '<p><code>' . Html::esc($o['agent_base_url']) . '</code></p>'
			. '<p class="description">' . esc_html__('The address the AI agent uses for the builder (describe.agent_base_url).', 'ai-agent-wp-landing-builder') . '</p>');

		return $css . '<div class="trl-cards">' . $cards . '</div>' . $this->agentBlock();
	}

	/** Block "Agent access" of the overview. */
	private function agentBlock(): string
	{
		$s = $this->agent->state();
		$yes = esc_html__('yes', 'ai-agent-wp-landing-builder');
		$no = esc_html__('no', 'ai-agent-wp-landing-builder');
		$line = static fn (string $label, bool $v): string => '<tr><th scope="row">' . $label . '</th><td><strong style="color:' . ($v ? '#00a32a' : '#d63638') . '">' . ($v ? $yes : $no) . '</strong></td></tr>';
		$out = '<h2>' . esc_html__('Agent access', 'ai-agent-wp-landing-builder') . '</h2>' . $this->agentWarning($s, true)
			. '<table class="form-table" role="presentation"><tbody>'
			. $line(esc_html__('AI-agent WP Access plugin active', 'ai-agent-wp-landing-builder'), $s['loaded'])
			. $line(esc_html__('Access turned on', 'ai-agent-wp-landing-builder'), $s['enabled'])
			. $line(esc_html__('Builder routes allowed by the door', 'ai-agent-wp-landing-builder'), $s['routes'])
			. '</tbody></table>';
		if ($s['screen_url'] !== null) {
			$out .= '<p><a class="button" href="' . esc_url($s['screen_url']) . '">' . esc_html__('Open the AI-agent WP Access screen', 'ai-agent-wp-landing-builder') . '</a></p>';
		}
		if ($s['loaded']) {
			$out .= '<h3>' . esc_html__('Latest agent changes to the builder (AI-agent WP Access journal)', 'ai-agent-wp-landing-builder') . '</h3>';
			if ($s['requests'] === []) {
				$out .= '<p>' . esc_html__('None.', 'ai-agent-wp-landing-builder') . '</p>';
			} else {
				$rows = '';
				foreach ($s['requests'] as $r) {
					$rows .= '<tr><td>' . Html::esc(wp_date('Y-m-d H:i:s', $r['t'])) . '</td><td><code>' . Html::esc($r['what']) . '</code></td><td>' . (int) $r['status'] . '</td><td>' . Html::esc($r['title']) . '</td></tr>';
				}
				$out .= self::table([esc_html__('Time', 'ai-agent-wp-landing-builder'), esc_html__('Request', 'ai-agent-wp-landing-builder'), esc_html__('Answer', 'ai-agent-wp-landing-builder'), esc_html__('Object', 'ai-agent-wp-landing-builder')], $rows);
			}
		}
		return $out;
	}

	/** Red warning when the agent cannot reach the builder; "" when access works. */
	private function agentWarning(array $s, bool $inline): string
	{
		if ($s['ok']) {
			return '';
		}
		$reason = match (true) {
			!$s['loaded'] => esc_html__('The AI-agent WP Access plugin is not active.', 'ai-agent-wp-landing-builder'),
			!$s['enabled'] => esc_html__('Agent access is turned off on the AI-agent WP Access screen.', 'ai-agent-wp-landing-builder'),
			default => esc_html__('The agent door does not allow the routes ai-landing/v1.', 'ai-agent-wp-landing-builder'),
		};
		return '<div class="notice notice-error' . ($inline ? ' inline' : '') . '"><p><strong>' . esc_html__('AI-agent WP Landing Builder', 'ai-agent-wp-landing-builder') . ':</strong> '
			. esc_html__('without agent access landings cannot be managed: the AI agent cannot reach the builder API.', 'ai-agent-wp-landing-builder') . ' ' . $reason
			. ($s['screen_url'] !== null ? ' <a href="' . esc_url($s['screen_url']) . '">' . esc_html__('Open the AI-agent WP Access screen', 'ai-agent-wp-landing-builder') . '</a>' : '')
			. '</p></div>';
	}

	private function landingsView(array $query): string
	{
		$project = self::param($query, 'project');
		$project = $project !== null && Ids::isValid($project, 'prj') ? $project : null;
		$status = self::param($query, 'status');
		$status = in_array($status, LandingStore::STATUSES, true) ? $status : null;
		$search = mb_substr(trim(sanitize_text_field((string) self::param($query, 's'))), 0, 200);
		$page = self::param($query, 'paged');
		$page = $page !== null && preg_match('/^[1-9]\d{0,6}$/D', $page) === 1 ? (int) $page : 1;

		$projects = $this->data->projects();
		$opts = '<option value="">' . esc_html__('All projects', 'ai-agent-wp-landing-builder') . '</option>';
		foreach ($projects as $id => $name) {
			$opts .= '<option value="' . Html::esc($id) . '"' . ($id === $project ? ' selected' : '') . '>' . Html::esc($name) . '</option>';
		}
		$sopts = '<option value="">' . esc_html__('All statuses', 'ai-agent-wp-landing-builder') . '</option>';
		foreach (LandingStore::STATUSES as $s) {
			$sopts .= '<option value="' . Html::esc($s) . '"' . ($s === $status ? ' selected' : '') . '>' . Html::esc(self::statusLabel($s)) . '</option>';
		}
		$out = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="trl-filters" style="margin:12px 0">'
			. '<input type="hidden" name="page" value="' . self::SLUG . '"><input type="hidden" name="view" value="landings">'
			. '<label class="screen-reader-text" for="trl-project">' . esc_html__('Project', 'ai-agent-wp-landing-builder') . '</label><select id="trl-project" name="project">' . $opts . '</select> '
			. '<label class="screen-reader-text" for="trl-status">' . esc_html__('Status', 'ai-agent-wp-landing-builder') . '</label><select id="trl-status" name="status">' . $sopts . '</select> '
			. '<label class="screen-reader-text" for="trl-search">' . esc_html__('Search by name or address', 'ai-agent-wp-landing-builder') . '</label>'
			. '<input type="search" id="trl-search" name="s" value="' . Html::esc($search) . '" placeholder="' . esc_attr__('Name or address', 'ai-agent-wp-landing-builder') . '"> '
			. '<button type="submit" class="button">' . esc_html__('Filter', 'ai-agent-wp-landing-builder') . '</button></form>';

		$res = $this->data->landings(['project' => $project, 'status' => $status, 'search' => $search], $page);
		$rows = '';
		foreach ($res['items'] as $l) {
			$actions = [];
			if ($l['url'] !== null) {
				$actions[] = '<a href="' . esc_url($l['url']) . '" target="_blank" rel="noopener">' . esc_html__('Open', 'ai-agent-wp-landing-builder') . '</a>';
			}
			$actions[] = '<a href="' . esc_url(PreviewAction::url($l['id'])) . '" target="_blank" rel="noopener">' . esc_html__('Preview', 'ai-agent-wp-landing-builder') . '</a>';
			$actions[] = '<a href="' . esc_url(self::pageUrl(['view' => 'details', 'landing' => $l['id']])) . '">' . esc_html__('Details', 'ai-agent-wp-landing-builder') . '</a>';
			$address = $l['url'] !== null ? self::link($l['url'], (string) $l['path']) : ($l['path'] !== null ? '<code>' . Html::esc($l['path']) . '</code>' : '—');
			$version = $l['version'] === null ? '—' : Html::esc('#' . $l['version']['number'] . ', ' . self::time($l['version']['created_at']));
			$rows .= '<tr><td>' . Html::esc($l['project']) . '</td>'
				. '<td><strong><a href="' . esc_url(self::pageUrl(['view' => 'details', 'landing' => $l['id']])) . '">' . Html::esc($l['name']) . '</a></strong>'
				. '<div class="row-actions">' . implode(' | ', $actions) . '</div></td>'
				. '<td>' . $address . '</td><td>' . Html::esc(self::statusLabel($l['status'])) . '</td><td>' . $version . '</td>'
				. '<td>' . Html::esc(self::time($l['updated_at'])) . ($l['updated_by'] !== '' ? '<br>' . Html::esc($l['updated_by']) : '') . '</td></tr>';
		}
		if ($rows === '') {
			$rows = '<tr><td colspan="6">' . esc_html__('No landings found.', 'ai-agent-wp-landing-builder') . '</td></tr>';
		}
		$out .= self::table([
			esc_html__('Project', 'ai-agent-wp-landing-builder'), esc_html__('Name', 'ai-agent-wp-landing-builder'), esc_html__('Public address', 'ai-agent-wp-landing-builder'),
			esc_html__('Status', 'ai-agent-wp-landing-builder'), esc_html__('Published version', 'ai-agent-wp-landing-builder'), esc_html__('Changed', 'ai-agent-wp-landing-builder'),
		], $rows);
		return $out . $this->pagination($res, ['view' => 'landings', 'project' => $project, 'status' => $status, 's' => $search === '' ? null : $search]);
	}

	private function detailsView(array $query): string
	{
		$id = self::param($query, 'landing');
		if ($id === null || !Ids::isValid($id, 'lnd')) {
			return self::error(esc_html__('Invalid landing ID.', 'ai-agent-wp-landing-builder'));
		}
		try {
			$l = $this->data->landing($id);
		} catch (TrlException $e) {
			if ($e->errorCode !== 'trl_not_found') {
				throw $e;
			}
			return self::error(esc_html__('Landing not found.', 'ai-agent-wp-landing-builder'));
		}
		$route = static function (?array $r): string {
			if ($r === null) {
				return '—';
			}
			return self::link($r['url'], (string) $r['display_path']) . ' <span class="description">(' . (int) $r['status_code'] . ')</span>';
		};
		$field = static fn (string $label, string $value): string => '<tr><th scope="row">' . $label . '</th><td>' . $value . '</td></tr>';
		$actions = [];
		if ($l['url'] !== null) {
			$actions[] = '<a class="button" href="' . esc_url($l['url']) . '" target="_blank" rel="noopener">' . esc_html__('Open', 'ai-agent-wp-landing-builder') . '</a>';
		}
		$actions[] = '<a class="button" href="' . esc_url(PreviewAction::url($l['id'])) . '" target="_blank" rel="noopener">' . esc_html__('Preview', 'ai-agent-wp-landing-builder') . '</a>';
		$out = '<h2>' . Html::esc($l['name']) . '</h2><p>' . implode(' ', $actions) . '</p>'
			. '<table class="form-table" role="presentation"><tbody>'
			. $field('ID', '<code>' . Html::esc($l['id']) . '</code>')
			. $field(esc_html__('External ID', 'ai-agent-wp-landing-builder'), $l['external_id'] !== null ? '<code>' . Html::esc($l['external_id']) . '</code>' : '—')
			. $field(esc_html__('Project', 'ai-agent-wp-landing-builder'), '<a href="' . esc_url(self::pageUrl(['view' => 'landings', 'project' => $l['project_id']])) . '">' . Html::esc($l['project']) . '</a>')
			. $field(esc_html__('Live route', 'ai-agent-wp-landing-builder'), $route($l['routes']['live']))
			. $field(esc_html__('Working route', 'ai-agent-wp-landing-builder'), $route($l['routes']['working']))
			. $field(esc_html__('Status', 'ai-agent-wp-landing-builder'), Html::esc(self::statusLabel($l['status'])))
			. $field(esc_html__('Revision', 'ai-agent-wp-landing-builder'), (string) (int) $l['revision'])
			. $field(esc_html__('Changed', 'ai-agent-wp-landing-builder'), Html::esc(self::time($l['updated_at']) . ($l['updated_by'] !== '' ? ', ' . $l['updated_by'] : '')))
			. '</tbody></table>';

		$out .= '<h2>' . esc_html__('Versions', 'ai-agent-wp-landing-builder') . '</h2>';
		$rows = '';
		foreach ($l['versions'] as $v) {
			$rows .= '<tr><td>#' . (int) $v['number'] . '</td><td>' . Html::esc(self::time($v['created_at'])) . '</td><td>' . Html::esc((string) ($v['note'] ?? '')) . '</td><td>'
				. ($v['published'] ? '<strong>' . esc_html__('Published', 'ai-agent-wp-landing-builder') . '</strong>' : '') . '</td></tr>';
		}
		$out .= $rows === '' ? '<p>' . esc_html__('No versions yet.', 'ai-agent-wp-landing-builder') . '</p>'
			: self::table([esc_html__('Number', 'ai-agent-wp-landing-builder'), esc_html__('Date', 'ai-agent-wp-landing-builder'), esc_html__('Note', 'ai-agent-wp-landing-builder'), ''], $rows)
				. ($l['versions_total'] > count($l['versions']) ? '<p class="description">' . sprintf(esc_html__('The latest %1$d of %2$d versions.', 'ai-agent-wp-landing-builder'), count($l['versions']), (int) $l['versions_total']) . '</p>' : '');

		$out .= '<h2>' . esc_html__('History', 'ai-agent-wp-landing-builder') . '</h2>';
		$rows = '';
		foreach ($l['history'] as $h) {
			$rows .= '<tr><td>' . Html::esc(self::time($h['at'])) . '</td><td>' . Html::esc($h['who']) . '</td><td><code>' . Html::esc($h['action']) . '</code></td><td>'
				. Html::esc($h['summary']) . ($h['note'] !== null && $h['note'] !== '' ? '<br><em>' . Html::esc((string) $h['note']) . '</em>' : '') . '</td></tr>';
		}
		$out .= $rows === '' ? '<p>' . esc_html__('No entries.', 'ai-agent-wp-landing-builder') . '</p>'
			: self::table([esc_html__('Time', 'ai-agent-wp-landing-builder'), esc_html__('Who', 'ai-agent-wp-landing-builder'), esc_html__('Action', 'ai-agent-wp-landing-builder'), esc_html__('Summary / note', 'ai-agent-wp-landing-builder')], $rows);

		$out .= '<h2>' . esc_html__('Search engine notifications', 'ai-agent-wp-landing-builder') . '</h2>';
		$ix = $l['indexing'];
		if ($ix === null) {
			return $out . '<p>' . esc_html__('The SEO module is not loaded.', 'ai-agent-wp-landing-builder') . '</p>';
		}
		$out .= '<p>' . esc_html__('Mode', 'ai-agent-wp-landing-builder') . ': <code>' . Html::esc((string) $ix['mode']) . '</code> — ' . Html::esc(self::modeLabel((string) $ix['mode']))
			. '. ' . esc_html__('Recrawler listening', 'ai-agent-wp-landing-builder') . ': ' . (!empty($ix['recrawler']['listening']) ? esc_html__('yes', 'ai-agent-wp-landing-builder') : esc_html__('no', 'ai-agent-wp-landing-builder')) . '</p>';
		$rows = '';
		foreach ($ix['items'] as $n) {
			$rows .= '<tr><td>' . Html::esc(self::time((string) $n['at'])) . '</td><td>' . Html::esc((string) ($n['status'] ?? '—')) . ($n['reason'] !== null ? ' (' . Html::esc((string) $n['reason']) . ')' : '') . '</td>'
				. '<td>' . Html::esc((string) ($n['url'] ?? '')) . '</td><td>' . Html::esc((string) $n['summary']) . '</td></tr>';
		}
		return $out . ($rows === '' ? '<p>' . esc_html__('No notifications yet.', 'ai-agent-wp-landing-builder') . '</p>'
			: self::table([esc_html__('Time', 'ai-agent-wp-landing-builder'), esc_html__('Status', 'ai-agent-wp-landing-builder'), 'URL', esc_html__('Summary', 'ai-agent-wp-landing-builder')], $rows));
	}

	private function journalView(): string
	{
		$rows = '';
		foreach ($this->data->journal() as $e) {
			$entity = Html::esc($e['entity_type']) . ' <code>' . Html::esc($e['entity_id']) . '</code>';
			if ($e['entity_type'] === 'landing' && Ids::isValid($e['entity_id'], 'lnd')) {
				$entity = Html::esc($e['entity_type']) . ' <a href="' . esc_url(self::pageUrl(['view' => 'details', 'landing' => $e['entity_id']])) . '"><code>' . Html::esc($e['entity_id']) . '</code></a>';
			}
			$rows .= '<tr><td>' . Html::esc(self::time($e['at'])) . '</td><td>' . Html::esc($e['who']) . '</td><td><code>' . Html::esc($e['action']) . '</code></td><td>' . $entity . '</td><td>' . Html::esc($e['summary']) . '</td></tr>';
		}
		if ($rows === '') {
			return '<p>' . esc_html__('No entries.', 'ai-agent-wp-landing-builder') . '</p>';
		}
		return '<p class="description">' . sprintf(esc_html__('The latest %d journal entries.', 'ai-agent-wp-landing-builder'), DashboardData::JOURNAL) . '</p>'
			. self::table([esc_html__('Time', 'ai-agent-wp-landing-builder'), esc_html__('Who', 'ai-agent-wp-landing-builder'), esc_html__('Action', 'ai-agent-wp-landing-builder'), esc_html__('Entity', 'ai-agent-wp-landing-builder'), esc_html__('Summary', 'ai-agent-wp-landing-builder')], $rows);
	}

	// ------------------------------------------------------------------ helpers

	private function tabs(string $view): string
	{
		$tabs = ['overview' => esc_html__('Overview', 'ai-agent-wp-landing-builder'), 'landings' => esc_html__('Landings', 'ai-agent-wp-landing-builder'), 'journal' => esc_html__('Journal', 'ai-agent-wp-landing-builder')];
		$active = $view === 'details' ? 'landings' : $view;
		$out = '<nav class="nav-tab-wrapper">';
		foreach ($tabs as $v => $label) {
			$out .= '<a href="' . esc_url(self::pageUrl(['view' => $v])) . '" class="nav-tab' . ($v === $active ? ' nav-tab-active' : '') . '">' . $label . '</a>';
		}
		return $out . '</nav>';
	}

	private function pagination(array $res, array $args): string
	{
		$out = '<div class="tablenav bottom"><div class="tablenav-pages"><span class="displaying-num">' . sprintf(esc_html__('Landings found: %d', 'ai-agent-wp-landing-builder'), (int) $res['total']) . '</span>';
		if ($res['pages'] > 1) {
			$out .= ' ';
			if ($res['page'] > 1) {
				$out .= '<a class="button" href="' . esc_url(self::pageUrl($args + ['paged' => $res['page'] - 1])) . '">&lsaquo;</a> ';
			}
			$out .= '<span class="paging-input">' . sprintf(esc_html__('Page %1$d of %2$d', 'ai-agent-wp-landing-builder'), (int) $res['page'], (int) $res['pages']) . '</span>';
			if ($res['page'] < $res['pages']) {
				$out .= ' <a class="button" href="' . esc_url(self::pageUrl($args + ['paged' => $res['page'] + 1])) . '">&rsaquo;</a>';
			}
		}
		return $out . '</div></div>';
	}

	/** Address of a view of this page (null parameters dropped). */
	public static function pageUrl(array $args = []): string
	{
		return admin_url('admin.php') . '?' . http_build_query(['page' => self::SLUG] + array_filter($args, static fn ($v): bool => $v !== null));
	}

	/** A string GET parameter or null. */
	private static function param(array $query, string $name): ?string
	{
		$v = $query[$name] ?? null;
		return is_string($v) && $v !== '' ? $v : null;
	}

	/** @param list<string> $head already escaped */
	private static function table(array $head, string $rows): string
	{
		return '<table class="widefat striped"><thead><tr><th scope="col">' . implode('</th><th scope="col">', $head) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	private static function card(string $title, string $body, string $class = ''): string
	{
		return '<div class="trl-card' . ($class !== '' ? ' ' . $class : '') . '"><h2>' . $title . '</h2>' . $body . '</div>';
	}

	private static function error(string $message): string
	{
		return '<div class="notice notice-error inline"><p>' . $message . '</p></div>';
	}

	/** External link (new tab) with escaped text. */
	private static function link(string $url, string $text): string
	{
		return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . Html::esc($text) . '</a>';
	}

	/** Stored UTC time (ISO "…Z" or "Y-m-d H:i:s[.u]") in the site's time zone; "—" for none. */
	public static function time(?string $utc): string
	{
		if ($utc === null || $utc === '') {
			return '—';
		}
		try {
			$ts = (new \DateTimeImmutable(str_replace('T', ' ', rtrim($utc, 'Z')), new \DateTimeZone('UTC')))->getTimestamp();
		} catch (\Throwable) {
			return $utc;
		}
		return (string) wp_date('Y-m-d H:i', $ts);
	}

	public static function statusLabel(string $status): string
	{
		return match ($status) {
			'published' => __('Published', 'ai-agent-wp-landing-builder'),
			'draft' => __('Draft', 'ai-agent-wp-landing-builder'),
			'unpublished' => __('Taken down', 'ai-agent-wp-landing-builder'),
			'archived' => __('Archived', 'ai-agent-wp-landing-builder'),
			default => $status,
		};
	}

	private static function modeLabel(string $mode): string
	{
		return match ($mode) {
			'recrawler' => __('sent through Recrawler', 'ai-agent-wp-landing-builder'),
			'simulate' => __('simulated, only the journal', 'ai-agent-wp-landing-builder'),
			'off' => __('turned off', 'ai-agent-wp-landing-builder'),
			default => $mode,
		};
	}
}
