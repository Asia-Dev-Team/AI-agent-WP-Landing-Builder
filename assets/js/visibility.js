/*!
 * AI-agent WP Landing Builder — client visibility of components: initial visibility before the first paint, show / hide /
 * toggle of a node, client variables.
 * Config: <script type="application/json" id="trl-visibility"> = {project, nodes: {"<node id>": {el, when?, remember?}}}
 * (in <head>, before this file). The file is loaded in <head>: blocking when "nodes" is not empty — it watches the
 * parser and sets or removes the hidden attribute of those elements as they appear (no flash, no layout shift) —
 * deferred otherwise. The server HTML holds the initial state for visitors without JavaScript.
 * Decision for a node: a state remembered by a show / hide / toggle action with persist (remember: true) → its
 * conditions "when" (all must hold to show it) → the server state.
 * Storage (localStorage; blocked or damaged — everything lives on the page only):
 *   trl_vis:<project> {"<node id>": true|false} — remembered states; trl_var:<project> {"<name>": value} — kept
 *   variables; trl_consent:<project> — decisions of the consent mechanism of the project (events.js), read as is.
 * API: TRL.visibility.show(el), .hide(el), .toggle(el), .run(step, source) — step {op, node, el, persist?},
 *   .set(name, value, persist), .get(name), .consent(category); diagnostics — TRL.visibility.debug.
 */
(function () {
	'use strict';
	var w = window, d = document;
	var TRL = w.TRL = w.TRL || {};
	if (TRL.visibility) { return; }

	var cfg = {};
	try {
		var cfgEl = d.getElementById('trl-visibility');
		cfg = JSON.parse(cfgEl ? cfgEl.textContent : '{}') || {};
	} catch (e) { cfg = {}; }
	function isMap(v) { return !!v && typeof v === 'object' && Object.prototype.toString.call(v) === '[object Object]'; }
	function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
	function dict() { return Object.create(null); }
	var nodes = isMap(cfg.nodes) ? cfg.nodes : {};
	var project = typeof cfg.project === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(cfg.project) ? cfg.project : 'none';
	var KEY_VIS = 'trl_vis:' + project, KEY_VAR = 'trl_var:' + project, KEY_CONSENT = 'trl_consent:' + project, MAX = 200;
	var NAME = /^[A-Za-z][A-Za-z0-9_-]{0,63}$/, NODE = /^[a-z][a-z0-9_-]{0,199}$/;
	var D = { project: project, keys: { visibility: KEY_VIS, variables: KEY_VAR, consent: KEY_CONSENT }, decided: {}, log: [], storage: true };

	function scalar(v) { return typeof v === 'boolean' || (typeof v === 'number' && isFinite(v)) || (typeof v === 'string' && v.length <= 500); }
	function store() { try { return w.localStorage; } catch (e) { return null; } }
	/** A map from storage: names by the rule ($kind.name), values of its kind ($kind.value); anything damaged is ignored. */
	function read(key, kind) {
		var out = dict(), s = store();
		if (!s) { D.storage = false; return out; }
		try {
			var v = JSON.parse(s.getItem(key) || '{}');
			if (isMap(v)) {
				Object.keys(v).slice(0, MAX).forEach(function (k) { if (kind.name.test(k) && kind.value(v[k])) { out[k] = v[k]; } });
			}
		} catch (e) { out = dict(); }
		return out;
	}
	/** Write one entry: re-read first (other tabs and landings of the project), the newest entries kept. */
	function write(key, name, value, kind) {
		var s = store();
		if (!s) { D.storage = false; return; }
		try {
			var map = read(key, kind), out = {};
			delete map[name];
			var names = Object.keys(map);
			names.slice(Math.max(0, names.length - (MAX - 1))).forEach(function (k) { out[k] = map[k]; });
			out[name] = value;
			s.setItem(key, JSON.stringify(out));
		} catch (e) { D.storage = false; }
	}
	var VIS = { name: NODE, value: function (v) { return typeof v === 'boolean'; } }, VAR = { name: NAME, value: scalar };
	var remembered = read(KEY_VIS, VIS), kept = read(KEY_VAR, VAR), page = dict();

	// ------------------------------------------------------------ conditions
	function consentState(cat) {
		var c = dict();
		try {
			var s = store(), v = JSON.parse((s && s.getItem(KEY_CONSENT)) || '{}');
			if (isMap(v)) { Object.keys(v).forEach(function (k) { c[k] = v[k] === true; }); }
		} catch (e) { c = dict(); }
		if (cat === 'all') { return own(c, '*') ? (c['*'] ? 'granted' : 'denied') : 'pending'; }
		if (own(c, cat)) { return c[cat] ? 'granted' : 'denied'; }
		if (own(c, '*')) { return c['*'] ? 'granted' : 'denied'; }
		return 'pending';
	}
	function variable(name) { return own(page, name) ? { has: true, v: page[name] } : (own(kept, name) ? { has: true, v: kept[name] } : { has: false }); }
	function holds(c) {
		if (!isMap(c)) { return false; }
		if (typeof c.consent === 'string') {
			var s = consentState(typeof c.category === 'string' && c.category ? c.category : 'analytics');
			if (c.consent === 'saved') { return s !== 'pending'; }
			if (c.consent === 'not_saved') { return s === 'pending'; }
			return s === c.consent;
		}
		if (typeof c['var'] === 'string') {
			var x = variable(c['var']);
			if (c.op === 'exists') { return x.has; }
			if (c.op === 'absent') { return !x.has; }
			var same = x.has && String(x.v) === String(c.value);
			return c.op === 'ne' ? !same : (c.op === 'eq' ? same : false);
		}
		return false;
	}
	/** true — show, false — hide, null — leave the server state. */
	function decide(id) {
		var n = nodes[id];
		if (!isMap(n)) { return null; }
		if (n.remember === true && own(remembered, id)) { return remembered[id]; }
		if (Object.prototype.toString.call(n.when) === '[object Array]' && n.when.length) { return n.when.every(holds); }
		return null;
	}

	// ------------------------------------------------------------ elements
	function byId(id) { return typeof id === 'string' && id ? d.getElementById(id) : null; }
	function apply(el, show) { if (show) { el.removeAttribute('hidden'); } else if (!el.hasAttribute('hidden')) { el.setAttribute('hidden', ''); } }
	/** aria-expanded of the buttons that control the element (toggle). */
	function sync(el) {
		if (!el || !el.id || !d.querySelectorAll) { return; }
		var vis = !el.hasAttribute('hidden');
		Array.prototype.forEach.call(d.querySelectorAll('[aria-controls][aria-expanded]'), function (b) {
			if (String(b.getAttribute('aria-controls')).split(/\s+/).indexOf(el.id) >= 0) { b.setAttribute('aria-expanded', vis ? 'true' : 'false'); }
		});
	}

	// ------------------------------------------------------------ before the first paint
	var pending = dict(), left = 0, mo = null;
	Object.keys(nodes).forEach(function (id) {
		var show = decide(id), el = isMap(nodes[id]) ? nodes[id].el : null;
		if (show !== null && typeof el === 'string' && el) { pending[id] = show; D.decided[id] = show; left++; }
	});
	function sweep() {
		Object.keys(pending).forEach(function (id) {
			var el = byId(nodes[id].el);
			if (el) { apply(el, pending[id]); delete pending[id]; left--; }
		});
		if (!left && mo) { mo.disconnect(); mo = null; }
	}
	if (left) {
		sweep();
		// mutation callbacks run before the browser paints what the parser added
		if (left && w.MutationObserver) {
			mo = new w.MutationObserver(sweep);
			mo.observe(d.documentElement, { childList: true, subtree: true });
		}
	}
	function ready() {
		sweep();
		if (mo) { mo.disconnect(); mo = null; }
		Object.keys(nodes).forEach(function (id) { sync(byId(isMap(nodes[id]) ? nodes[id].el : null)); });
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', ready); } else { ready(); }

	// ------------------------------------------------------------ actions
	function change(el, op) {
		el = typeof el === 'string' ? byId(el) : el;
		if (!el) { return null; }
		var show = op === 'show' ? true : (op === 'hide' ? false : el.hasAttribute('hidden'));
		apply(el, show);
		sync(el);
		return show;
	}
	function run(step, source) {
		if (!isMap(step) || ['show', 'hide', 'toggle'].indexOf(step.op) < 0) { return; }
		var show = change(step.el, step.op);
		D.log.push({ t: new Date().getTime(), op: step.op, node: step.node, el: step.el, shown: show, source: source && source.id ? source.id : null });
		if (show !== null && step.persist === true && typeof step.node === 'string' && NODE.test(step.node)) {
			remembered[step.node] = show;
			write(KEY_VIS, step.node, show, VIS);
		}
	}
	function set(name, value, persist) {
		if (typeof name !== 'string' || !NAME.test(name) || !scalar(value)) { return false; }
		page[name] = value;
		D.log.push({ t: new Date().getTime(), set: name, persist: !!persist });
		if (persist) {
			kept[name] = value;
			write(KEY_VAR, name, value, VAR);
		}
		return true;
	}

	TRL.visibility = {
		show: function (el) { return change(el, 'show'); },
		hide: function (el) { return change(el, 'hide'); },
		toggle: function (el) { return change(el, 'toggle'); },
		run: run,
		set: set,
		get: function (name) { var x = variable(name); return x.has ? x.v : undefined; },
		consent: consentState,
		debug: D,
		version: 1
	};
}());
