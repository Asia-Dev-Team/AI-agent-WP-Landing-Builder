/*!
 * AI-agent WP Landing Builder — client core of actions, URL parameters, analytics and events (module F).
 * Config: <script type="application/json" id="trl-config"> → project (ID of the page project) and modules.events =
 *   {test?, params?, actions?: {"<node>:<action>": place}, connections?, events?, nodes?, idle_ms?}.
 * The server HTML works without this file: links are plain <a href>. The script adds visit parameters to links,
 * fills URL templates, loads analytics adapters (their URLs come in the config) by their triggers and consent and
 * initializes them strictly in the configured order, sends events once per rule. Test mode — every render but the
 * public page (test: true) or ?trl_debug=1: providers are not loaded, nothing is sent, every call is logged.
 * Chains: a click runs the places of an element in the order of its actions; in a chain (place.chain — the node
 * has show / hide / toggle / set_var actions; place.vis — show / hide / toggle, place.set — client variable, executed
 * by TRL.visibility, assets/js/visibility.js) the consent of every place runs in that order too.
 * Consent: localStorage trl_consent:<project> {"<category>": true|false, "*": true|false} — per project of the page
 *   (config "project"); storage blocked or damaged — the decision lives on the page only.
 * Diagnostics: window.TRL.debug {test, visit, log, sent, errors, connections}.
 * API: TRL.events.track(eventId, params), TRL.consent(category, granted).
 */
(function () {
	'use strict';
	var w = window, d = document;
	var TRL = w.TRL = w.TRL || {};
	if (TRL.events) { return; }

	var cfg = {}, root = {};
	try {
		var cfgEl = d.getElementById('trl-config');
		root = JSON.parse(cfgEl ? cfgEl.textContent : '{}') || {};
		cfg = (root.modules || {}).events || {};
	} catch (e) { cfg = {}; root = {}; }
	// project of the page (config "project", like trl-visibility): the consent decision is kept per project
	var project = typeof root.project === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(root.project) ? root.project : 'none';
	var KEY_CONSENT = 'trl_consent:' + project;

	function dict() { return Object.create(null); }
	function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
	function dec(s) { try { return decodeURIComponent(String(s).replace(/\+/g, ' ')); } catch (e) { return String(s); } }
	function query(q) {
		var out = dict();
		String(q || '').replace(/^\?/, '').split('&').forEach(function (pair) {
			if (!pair) { return; }
			var i = pair.indexOf('='), k = dec(i < 0 ? pair : pair.slice(0, i));
			if (!(k in out)) { out[k] = i < 0 ? '' : dec(pair.slice(i + 1)); }
		});
		return out;
	}
	var search = query(w.location.search);
	var test = cfg.test === true || search.trl_debug === '1';
	var D = TRL.debug = { test: test, log: [], sent: [], errors: [], connections: {}, config: cfg };
	function now() { return new Date().getTime(); }
	function log(type, data) {
		var e = { t: now(), type: type };
		Object.keys(data || {}).forEach(function (k) { e[k] = data[k]; });
		D.log.push(e);
		if (type === 'error') { D.errors.push(e); }
		if (test && w.console && w.console.info) { w.console.info('[trl] ' + type, data); }
		return e;
	}
	function each(list, fn) { Array.prototype.forEach.call(list || [], fn); }

	// ------------------------------------------------------------ visit parameters
	var rules = cfg.params || null;
	function nameMatch(name, patterns) {
		name = String(name).toLowerCase();
		return (patterns || []).some(function (p) {
			p = String(p).toLowerCase();
			if (p.indexOf('*') < 0) { return p === name; }
			return new RegExp('^' + p.replace(/[.+?^$|(){}[\]\\]/g, '\\$&').replace(/\*/g, '.*') + '$').test(name);
		});
	}
	// values that look like personal data never leave the page, whatever the rules say
	function personal(v) { return /@[^@\s]+\.[a-z]{2,}/i.test(v) || /^\+\d{7,15}$/.test(v) || /^\+?\d{1,4}[\s().-]+\d[\d\s().-]{5,}$/.test(v); }
	function visitBy(r) {
		var out = dict();
		if (!r) { return out; }
		Object.keys(search).forEach(function (k) {
			var v = search[k];
			if (v !== '' && nameMatch(k, r.allow) && !nameMatch(k, r.deny) && !personal(v)) { out[k] = v; }
		});
		return out;
	}
	var visit = visitBy(rules);
	D.visit = visit;

	function hostMatch(host, p) {
		host = host.toLowerCase(); p = String(p).toLowerCase();
		if (p.indexOf('*.') === 0) { p = p.slice(2); return host === p || host.slice(-(p.length + 1)) === '.' + p; }
		return host === p;
	}
	function enc(s) { return encodeURIComponent(s); }
	/** Add (or, mode replace, change) parameters in the query string as it is; other pairs keep their encoding. */
	function withParams(href, add, replace) {
		var hash = '', h = href.indexOf('#');
		if (h >= 0) { hash = href.slice(h); href = href.slice(0, h); }
		var q = href.indexOf('?'), base = q < 0 ? href : href.slice(0, q), pairs = q < 0 ? [] : href.slice(q + 1).split('&').filter(Boolean);
		var present = dict();
		pairs = pairs.map(function (pair) {
			var i = pair.indexOf('='), k = dec(i < 0 ? pair : pair.slice(0, i));
			present[k] = true;
			return own(add, k) && replace ? enc(k) + '=' + enc(add[k]) : pair;
		});
		Object.keys(add).forEach(function (k) { if (!present[k]) { pairs.push(enc(k) + '=' + enc(add[k])); } });
		return base + (pairs.length ? '?' + pairs.join('&') : '') + hash;
	}
	function forward(a, r) {
		if (a.getAttribute('data-trl-fwd')) { return; }
		if (r !== rules) { a.setAttribute('data-trl-fwd', '1'); } // rules of an action are final for its element
		var raw = a.getAttribute('href') || '';
		if (!r || raw.charAt(0) === '#' || !/^https?:$/.test(a.protocol || '')) { return; }
		var internal = a.host === w.location.host;
		if (internal ? !r.internal : !(r.external && (r.hosts || []).some(function (h) { return hostMatch(a.hostname, h); }))) { return; }
		var add = visitBy(r), names = Object.keys(add);
		if (!names.length) { return; }
		a.setAttribute('href', withParams(raw, add, r.mode === 'replace'));
		a.setAttribute('data-trl-fwd', '1');
		log('forward', { href: a.getAttribute('href'), params: names });
	}

	// ------------------------------------------------------------ places "<node>:<action>" and placeholders
	var places = cfg.actions || {};
	function cls(el) { return !el ? '' : (el.className && el.className.baseVal !== undefined ? el.className.baseVal : String(el.className || '')); }
	function nodeOf(el) {
		if (!el || !el.getAttribute) { return null; }
		var m = /(?:^|\s)trl-n-([a-z0-9_-]+)/.exec(cls(el));
		return el.getAttribute('data-trl-node') || (m ? m[1] : null);
	}
	function classPart(el, prefix) {
		var m = new RegExp('(?:^|\\s)' + prefix + '([a-z0-9_-]+)').exec(cls(el));
		return m ? m[1] : '';
	}
	function placesOf(el) {
		var node = nodeOf(el), out = [];
		String(el.getAttribute('data-trl-actions') || '').split(/\s+/).forEach(function (id) {
			if (id && own(places, node + ':' + id)) { out.push(places[node + ':' + id]); }
		});
		return out;
	}
	function pick(map, key) { return own(map, key) ? map[key] : undefined; }
	function fill(s, c) {
		return String(s).replace(/\{\{\s*([a-z]+)\.?([A-Za-z0-9_.\-]*)\s*(?:\|([^}]*))?\}\}/g, function (all, ns, key, def) {
			var v;
			if (ns === 'visit') { v = visit[key]; } else if (ns === 'placement') { v = c.node && c.action ? c.node + ':' + c.action.action : ''; } else if (ns === 'node') { v = pick({ id: c.node, name: c.nodeName, type: c.type, role: c.role }, key); } else if (ns === 'action') { v = c.action ? pick({ id: c.action.action, name: c.action.name, type: c.action.type }, key) : ''; } else if (ns === 'event') { v = c.event ? pick({ id: c.event.id, name: c.event.name, type: c.event.type }, key) : ''; } else { return all; }
			return v === undefined || v === null || v === '' ? (def === undefined ? '' : def.trim()) : String(v);
		});
	}
	// browsers drop control characters and spaces around a scheme (and tabs, line breaks inside): check without them
	function safe(url) { return !/^(javascript|data|vbscript|file):/i.test(String(url).replace(/[\u0000-\u0020]/g, '')); }
	function fromTemplate(t, c) {
		var q = [];
		(t.q || []).forEach(function (pair) {
			var v = fill(pair[1], c);
			if (v !== '') { q.push(pair[0] === null ? enc(v) : enc(pair[0]) + '=' + enc(v)); }
		});
		var base = String(t.base || ''), sep = base.indexOf('?') < 0 ? '?' : (/[?&]$/.test(base) ? '' : '&');
		var url = base + (q.length ? sep + q.join('&') : '');
		return t.h ? url + '#' + enc(t.h) : url;
	}
	function ctxOf(el, place, ev) {
		var node = nodeOf(el);
		return { el: el, node: node, nodeName: node ? pick(cfg.nodes || {}, node) || '' : '', type: classPart(el, 'trl-c-'), role: classPart(el, 'trl-r-'), action: place || null, event: ev || null };
	}
	function links(scope) {
		each((scope || d).querySelectorAll('[data-trl-actions]'), function (el) {
			placesOf(el).forEach(function (p) {
				if (p.tpl && el.tagName === 'A' && !el.getAttribute('data-trl-tpl')) {
					var href = fromTemplate(p.tpl, ctxOf(el, p));
					if (safe(href)) {
						el.setAttribute('href', href);
						el.setAttribute('data-trl-tpl', '1');
						log('template', { place: p.node + ':' + p.action, href: href });
					}
				}
				if (el.tagName === 'A' && p.fwd) { forward(el, p.fwd); }
			});
		});
		each((scope || d).querySelectorAll('a[href]'), function (a) { forward(a, rules); });
	}

	// ------------------------------------------------------------ consent
	// one decision per project of the site (trl_consent:<project>); "all" (*) acts inside this project only; the old
	// site-wide key trl_consent is neither read nor removed
	var consent = dict();
	try {
		var stored = JSON.parse(w.localStorage.getItem(KEY_CONSENT) || '{}') || {};
		Object.keys(stored).forEach(function (k) { consent[k] = stored[k] === true; });
	} catch (e) { consent = dict(); }
	function allowed(cat) { return consent[cat] === true || (consent['*'] === true && consent[cat] !== false); }
	function denied(cat) { return consent[cat] === false || (consent['*'] === false && consent[cat] !== true); }
	function needsConsent(c) { return c.trigger === 'consent' || !!(c.consent && c.consent.required); }
	function category(c) { return (c.consent && c.consent.category) || 'analytics'; }
	TRL.consent = function (cat, granted) {
		cat = String(cat).trim();
		if (cat === 'all') { consent = dict(); consent['*'] = !!granted; } else { consent[cat] = !!granted; }
		try { w.localStorage.setItem(KEY_CONSENT, JSON.stringify(consent)); } catch (e) { /* private mode */ }
		log('consent', { category: cat, granted: !!granted });
		conns.forEach(function (c) {
			if (!needsConsent(c) || (cat !== 'all' && category(c) !== cat)) { return; }
			var s = D.connections[c.id], adapter = TRL.adapters[c.provider];
			if (allowed(category(c))) {
				if (s === 'consent') { start(c); } else if (s === 'revoked') {
					state(c, 'ready', { consent: true });
					if (adapter && adapter.consent) { try { adapter.consent(c, true); } catch (e) { log('error', { where: 'consent', connection: c.id }); } }
				}
			} else if (s === 'ready' || s === 'loading' || s === 'waiting') {
				state(c, s === 'ready' ? 'revoked' : 'consent', { consent: false });
				queues[c.id] = [];
				if (s === 'ready' && adapter && adapter.consent) { try { adapter.consent(c, false); } catch (e) { log('error', { where: 'consent', connection: c.id }); } }
			} else {
				queues[c.id] = [];
			}
		});
	};

	// ------------------------------------------------------------ connections (initialized strictly in order)
	var conns = cfg.connections || [], byId = dict(), queues = dict(), scripts = dict(), loaded = dict();
	conns.forEach(function (c) { byId[c.id] = c; queues[c.id] = []; });
	var inited = TRL._inited = TRL._inited || {};
	TRL.adapters = TRL.adapters || {};
	function state(c, s, extra) { D.connections[c.id] = s; var e = { connection: c.id, provider: c.provider, state: s }; Object.keys(extra || {}).forEach(function (k) { e[k] = extra[k]; }); log('init', e); }
	function loadScript(src, done) {
		var rec = scripts[src];
		if (rec) {
			if (rec.status === 'ok') { if (done) { done(true); } } else if (rec.status === 'err') { if (done) { done(false); } } else if (done) { rec.cb.push(done); }
			return;
		}
		rec = scripts[src] = { status: 'loading', cb: done ? [done] : [] };
		var s = d.createElement('script');
		s.async = true;
		s.src = src;
		var finish = function (ok) { rec.status = ok ? 'ok' : 'err'; log(ok ? 'load' : 'error', ok ? { src: src } : { where: 'load', src: src }); rec.cb.forEach(function (f) { f(ok); }); rec.cb = []; };
		s.onload = function () { finish(true); };
		s.onerror = function () { finish(false); };
		(d.head || d.documentElement).appendChild(s);
	}
	var api = { load: function (src) { loadScript(src, null); }, log: log };
	/** Initialize loaded adapters in the order of the config: a connection still loading holds the ones after it. */
	function drain() {
		for (var i = 0; i < conns.length; i++) {
			var c = conns[i], s = D.connections[c.id];
			if (s !== 'loading') { continue; }
			if (!loaded[c.id]) { return; }
			var adapter = TRL.adapters[c.provider], key = c.provider + ':' + c.public_id;
			if (loaded[c.id] === 'err' || !adapter) { state(c, 'failed', { reason: 'adapter not loaded' }); queues[c.id] = []; continue; }
			if (inited[key]) { state(c, 'ready', { note: 'already initialized' }); } else {
				try { adapter.init(c, api); inited[key] = true; state(c, 'ready'); } catch (e) { state(c, 'failed', { reason: String(e && e.message) }); queues[c.id] = []; continue; }
			}
			(queues[c.id] || []).forEach(function (item) { send(c, item); });
			queues[c.id] = [];
		}
	}
	function go(c) {
		if (needsConsent(c) && !allowed(category(c))) { return; }   // consent withdrawn while waiting
		var s = D.connections[c.id];
		if (s === 'loading' || s === 'ready' || s === 'failed') { return; }
		state(c, 'loading');
		var run = function () {
			if (!c.script) { loaded[c.id] = 'err'; drain(); return; }
			loadScript(c.script, function (ok) { loaded[c.id] = ok ? 'ok' : 'err'; drain(); });
		};
		if (c.delay_ms > 0) { setTimeout(run, c.delay_ms); } else { run(); }
	}
	function start(c) {
		if (test) { state(c, 'test', { reason: 'test mode: not loaded, events are only logged' }); return; }
		if (needsConsent(c) && !allowed(category(c))) { state(c, 'consent', { category: category(c) }); return; }
		if (c.trigger === 'interaction') {
			state(c, 'waiting', { trigger: 'interaction' });
			var types = ['pointerdown', 'keydown', 'scroll', 'touchstart'];
			var once = function () { types.forEach(function (t) { w.removeEventListener(t, once, true); }); go(c); };
			types.forEach(function (t) { w.addEventListener(t, once, { capture: true, passive: true }); });
		} else if (c.trigger === 'idle') {
			state(c, 'waiting', { trigger: 'idle' });
			var idle = typeof cfg.idle_ms === 'number' ? cfg.idle_ms : 2000;
			if (idle === 0) { go(c); } else if (w.requestIdleCallback) { w.requestIdleCallback(function () { go(c); }, { timeout: idle }); } else { setTimeout(function () { go(c); }, Math.min(idle, 1000)); }
		} else {
			go(c);
		}
	}
	function send(c, item) {
		try { TRL.adapters[c.provider].send(c, item.name, item.params, item); D.sent.push(item); log('send', item); } catch (e) { log('error', { where: 'send', connection: c.id, message: String(e && e.message) }); }
	}

	// ------------------------------------------------------------ events
	var events = cfg.events || [], evById = dict(), fired = dict(), last = dict(), uid = 0;
	events.forEach(function (ev) { evById[ev.id] = ev; });
	function targetKey(el) {
		if (!el || !el.getAttribute) { return 'page'; }
		if (!el.__trlUid) { uid += 1; el.__trlUid = 'e' + uid; }
		return (nodeOf(el) || '') + '#' + el.__trlUid;
	}
	function visitOk(ev) {
		var v = (ev.cond || {}).visit;
		return !v || Object.keys(v).every(function (k) { var want = v[k], got = visit[k]; return Object.prototype.toString.call(want) === '[object Array]' ? want.indexOf(got) >= 0 : got === want; });
	}
	function params(obj, c) {
		var out = {};
		Object.keys(obj || {}).forEach(function (k) { var v = obj[k]; out[k] = typeof v === 'string' ? fill(v, c) : v; });
		return out;
	}
	function fire(ev, c, domEvent) {
		if (!ev) { return; }
		if (domEvent) {
			domEvent.__trl = domEvent.__trl || {};
			if (domEvent.__trl[ev.id]) { return; }
			domEvent.__trl[ev.id] = true;
		}
		var key = ev.id + '|' + targetKey(c.el), mode = (ev.repeat || {}).mode || 'once_per_target', t = now();
		if (!visitOk(ev)) { log('skip', { event: ev.id, reason: 'condition.visit' }); return; }
		if (mode === 'once' && fired[ev.id]) { return; }
		if (mode === 'once_per_target' && fired[key]) { return; }
		if (mode === 'every' && last[key] && t - last[key] < ((ev.repeat || {}).interval || 0)) { log('skip', { event: ev.id, reason: 'repeat interval', node: c.node }); return; }
		fired[ev.id] = fired[key] = true;
		last[key] = t;
		c.event = ev;
		var p = params(ev.params, c), extra = c.extra || {};
		Object.keys(extra).forEach(function (k) { p[k] = extra[k]; });
		log('call', { event: ev.id, event_type: ev.type, node: c.node, place: c.action ? c.node + ':' + c.action.action : null, params: p });
		(ev.to || []).forEach(function (r) {
			var conn = byId[r.c];
			var name = r.n || ev.name, out = {};
			Object.keys(p).forEach(function (k) {
				var to = r.map && own(r.map, k) ? r.map[k] : k;
				if (to !== false) { out[to] = p[k]; }
			});
			var more = params(r.params, c);
			Object.keys(more).forEach(function (k) { out[k] = more[k]; });
			var item = { event: ev.id, connection: r.c, provider: conn ? conn.provider : null, name: name, params: out, node: c.node, t: t };
			if (!conn) { log('error', { where: 'send', event: ev.id, connection: r.c, message: 'connection not configured' }); return; }
			var s = D.connections[conn.id];
			if (test || s === 'test') { item.test = true; D.sent.push(item); log('send', item); return; }
			if (s === 'ready') { send(conn, item); return; }
			if (s === 'failed' || s === 'revoked' || (s === 'consent' && denied(category(conn)))) { log('skip', { event: ev.id, connection: conn.id, reason: s === 'failed' ? 'connection failed' : 'no consent' }); return; }
			queues[conn.id].push(item);
			log('queue', { event: ev.id, connection: conn.id, state: s });
		});
	}
	/** One step of a chain: consent of the place, then its client step (visibility of a node, client variable). */
	function step(p, el) {
		if (p.consent) {
			(p.consent.grant || []).forEach(function (cat) { TRL.consent(cat, true); });
			(p.consent.deny || []).forEach(function (cat) { TRL.consent(cat, false); });
		}
		if ((p.vis || p.set) && !TRL.visibility) { log('error', { where: 'step', place: p.node + ':' + p.action, message: 'visibility runtime not loaded' }); return; }
		if (p.vis) { TRL.visibility.run(p.vis, el); log('visibility', { place: p.node + ':' + p.action, op: p.vis.op, node: p.vis.node }); }
		if (p.set) { TRL.visibility.set(p.set.name, p.set.value, !!p.set.persist); log('variable', { place: p.node + ':' + p.action, name: p.set.name }); }
	}
	function closest(el, sel) {
		if (el && el.nodeType === 3) { el = el.parentElement; }
		return sel && el && el.closest ? el.closest(sel) : null;
	}
	function bind() {
		var byType = {};
		events.forEach(function (ev) { (byType[ev.type] = byType[ev.type] || []).push(ev); });
		(byType.page_view || []).forEach(function (ev) { setTimeout(function () { fire(ev, ctxOf(null, null, ev), null); }, (ev.cond || {}).delay_ms || 0); });
		var scrolls = (byType.scroll || []).filter(function (ev) {
			if (visitOk(ev)) { return true; }
			log('skip', { event: ev.id, reason: 'condition.visit' });
			return false;
		});
		if (scrolls.length) {
			var onScroll = function () {
				var h = Math.max(d.documentElement.scrollHeight, d.body ? d.body.scrollHeight : 0), pos = (w.pageYOffset || 0) + w.innerHeight;
				scrolls = scrolls.filter(function (ev) {
					if (h > 0 && pos / h * 100 >= ((ev.cond || {}).percent || 50)) { fire(ev, ctxOf(null, null, ev), null); return false; }
					return true;
				});
				if (!scrolls.length) { w.removeEventListener('scroll', onScroll); }
			};
			w.addEventListener('scroll', onScroll, { passive: true });
			onScroll();
		}
		d.addEventListener('click', function (e) {
			var actionEl = closest(e.target, '[data-trl-actions]');
			var plain = e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey;
			var chain = false;
			if (actionEl) {
				var ps = placesOf(actionEl);
				chain = ps.some(function (p) { return p.chain || p.vis || p.set; });
				ps.forEach(function (p) {
					(p.events || []).forEach(function (id) { fire(evById[id], ctxOf(actionEl, p, evById[id]), e); });
					if (chain) { step(p, actionEl); }
					if (p.app && p.app.base && plain) {
						var app = fromTemplate({ base: p.app.base, q: p.app.q || [] }, ctxOf(actionEl, p));
						if (!safe(app)) { return; }
						e.preventDefault();
						var href = actionEl.getAttribute('href') || '';
						log('app', { place: p.node + ':' + p.action, href: app });
						w.location.href = app;
						// the app did not open (the page is still in front): the web or fallback address of the link
						if (href && href.charAt(0) !== '#' && safe(href)) {
							setTimeout(function () { if (d.visibilityState === 'visible') { log('app', { place: p.node + ':' + p.action, fallback: href }); w.location.href = href; } }, 1500);
						}
					}
				});
			}
			(byType.click || []).forEach(function (ev) {
				var el = closest(e.target, ev.sel);
				if (el) { fire(ev, ctxOf(el, actionEl === el ? placesOf(el)[0] : null, ev), e); }
			});
			var cons = closest(e.target, '[data-trl-consent]');
			if (cons && !(chain && cons === actionEl)) {
				var m = /^(grant|deny):(.+)$/.exec(String(cons.getAttribute('data-trl-consent')));
				if (m) { m[2].split(',').forEach(function (cat) { if (cat.trim()) { TRL.consent(cat.trim(), m[1] === 'grant'); } }); }
			}
		}, true);
		['open', 'close', 'play'].forEach(function (type) {
			(byType[type] || []).forEach(function (ev) {
				d.addEventListener('trl:' + type, function (e) { var el = closest(e.target, ev.sel); if (el) { fire(ev, ctxOf(el, null, ev), e); } }, true);
			});
		});
		(byType.play || []).forEach(function (ev) {
			d.addEventListener('play', function (e) { var el = closest(e.target, ev.sel); if (el) { fire(ev, ctxOf(el, null, ev), e); } }, true);
		});
		(byType.custom || []).forEach(function (ev) {
			var name = (ev.cond || {}).dom_event;
			if (!name) { return; }
			d.addEventListener(name, function (e) {
				var el = closest(e.target, ev.sel);
				if (!el && ev.scoped) { return; }
				var c = ctxOf(el, null, ev), det = e.detail;
				c.extra = det && typeof det === 'object' && det.value !== undefined && typeof det.value !== 'object' ? { value: String(det.value) } : {};
				fire(ev, c, e);
			}, true);
		});
		if (byType.visible && w.IntersectionObserver) {
			byType.visible.forEach(function (ev) {
				if (!ev.sel) { return; }
				var th = (ev.cond || {}).threshold === undefined ? 0.5 : ev.cond.threshold, wait = (ev.cond || {}).min_ms || 0, timers = dict();
				var mode = (ev.repeat || {}).mode || 'once_per_target';
				var io = new IntersectionObserver(function (entries) {
					entries.forEach(function (en) {
						var key = targetKey(en.target);
						if (en.isIntersecting && en.intersectionRatio >= th - 0.001) {
							if (!timers[key]) {
								timers[key] = setTimeout(function () {
									timers[key] = 0;
									fire(ev, ctxOf(en.target, null, ev), null);
									if (mode === 'once') { io.disconnect(); } else if (mode === 'once_per_target') { io.unobserve(en.target); }
								}, wait);
							}
						} else if (timers[key]) { clearTimeout(timers[key]); timers[key] = 0; }
					});
				}, { threshold: [Math.min(th, 1)] });
				each(d.querySelectorAll(ev.sel), function (el) { io.observe(el); });
			});
		}
	}

	TRL.events = {
		track: function (id, extra) {
			var ev = evById[id];
			if (!ev) { log('error', { where: 'track', event: id, message: 'unknown event' }); return; }
			var c = ctxOf(null, null, ev);
			c.extra = extra || {};
			fire(ev, c, null);
		},
		visit: visit,
		version: 2
	};

	function init() {
		log('init', { module: 'events', test: test, connections: conns.length, events: events.length, actions: Object.keys(places).length });
		links(d);
		conns.forEach(start);
		bind();
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', init); } else { init(); }
}());
