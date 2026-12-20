/*!
 * AI-agent WP Landing Builder — interactive components (progressive enhancement).
 * Config: <script type="application/json" id="trl-config"> → modules.components = {behaviors: [...], i18n: {...}}.
 * Behaviors: accordion, tabs, slider, modal, nav, sticky, copy, embed. The server HTML works without this file;
 * the script adds keyboard support, ARIA state, focus management. Respects prefers-reduced-motion.
 * Events for the events module: trl:open, trl:close, trl:slide, trl:copy, trl:play (bubbling CustomEvent, detail.node).
 * Public API: window.TRL.components.open(id, opener), .close(id), .init(root).
 */
(function () {
	'use strict';
	var w = window, d = document;
	var TRL = w.TRL = w.TRL || {};
	if (TRL.components) { return; }

	var cfg = {};
	try {
		var cfgEl = d.getElementById('trl-config');
		cfg = ((JSON.parse(cfgEl ? cfgEl.textContent : '{}') || {}).modules || {}).components || {};
	} catch (e) { cfg = {}; }
	var i18n = cfg.i18n || {};
	var FOCUSABLE = 'a[href],area[href],button:not([disabled]),input:not([disabled]):not([type=hidden]),select:not([disabled]),textarea:not([disabled]),iframe,[tabindex]:not([tabindex="-1"]),[contenteditable="true"],summary';

	function t(key, a, b) {
		var s = String(i18n[key] || key);
		return s.split('%1$s').join(a === undefined ? '' : String(a)).split('%2$s').join(b === undefined ? '' : String(b)).replace('%s', a === undefined ? '' : String(a));
	}
	function reduced() { return !!(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches); }
	function byId(id) { return id ? d.getElementById(id) : null; }
	function nodeOf(el) { var n = el && el.closest ? el.closest('[data-trl-node]') : null; return n ? n.getAttribute('data-trl-node') : (el && el.id) || null; }
	function emit(el, name, detail) {
		var det = detail || {};
		det.node = det.node || nodeOf(el);
		try { el.dispatchEvent(new CustomEvent('trl:' + name, { bubbles: true, detail: det })); } catch (e) { /* old browsers */ }
	}
	function own(root, el, behavior) { return el.closest('[data-trl-behavior~="' + behavior + '"]') === root; }
	function all(root, sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); }
	var live = null;
	function announce(msg) {
		if (!live) {
			live = d.createElement('div');
			live.className = 'trl-sr-only';
			live.setAttribute('role', 'status');
			live.setAttribute('aria-live', 'polite');
			d.body.appendChild(live);
		}
		live.textContent = '';
		setTimeout(function () { live.textContent = msg; }, 60);
	}
	function hashTarget() {
		if (!location.hash || location.hash.length < 2) { return null; }
		try { return byId(decodeURIComponent(location.hash.slice(1))); } catch (e) { return null; }
	}
	function icon(name) {
		var paths = { 'chevron-down': 'M6 9l6 6 6-6', pause: 'M9 5v14M15 5v14', play: 'M8 5l11 7-11 7z' };
		return '<svg class="trl-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' + paths[name] + '"/></svg>';
	}

	var B = {};

	// ------------------------------------------------------------ accordion / faq (<details>)
	B.accordion = function (root) {
		var items = all(root, 'details').filter(function (el) { return own(root, el, 'accordion'); });
		var nativeName = 'name' in d.createElement('details');
		items.forEach(function (item) {
			item.addEventListener('toggle', function () {
				if (item.open && !nativeName && item.getAttribute('name')) {
					items.forEach(function (other) { if (other !== item && other.open && other.getAttribute('name') === item.getAttribute('name')) { other.open = false; } });
				}
				emit(item, item.open ? 'open' : 'close');
			});
		});
		function fromHash() {
			var target = hashTarget();
			if (target && root.contains(target)) {
				for (var el = target; el && el !== root; el = el.parentElement) { if (el.tagName === 'DETAILS') { el.open = true; } }
			}
		}
		fromHash();
		w.addEventListener('hashchange', fromHash);
	};

	// ------------------------------------------------------------ tabs (WAI-ARIA tabs)
	B.tabs = function (root) {
		var list = all(root, '[role=tablist]').filter(function (el) { return own(root, el, 'tabs'); })[0];
		if (!list) { return; }
		var tabs = all(list, '[role=tab]');
		var manual = root.getAttribute('data-trl-activation') === 'manual';
		var vertical = list.getAttribute('aria-orientation') === 'vertical';
		function panelOf(tab) { return byId(tab.getAttribute('aria-controls')); }
		function current() { for (var i = 0; i < tabs.length; i++) { if (tabs[i].getAttribute('aria-selected') === 'true') { return i; } } return 0; }
		function select(i, focus) {
			var prev = current();
			tabs.forEach(function (tab, j) {
				var on = j === i, panel = panelOf(tab);
				tab.setAttribute('aria-selected', on ? 'true' : 'false');
				tab.tabIndex = on ? 0 : -1;
				if (panel) { if (on) { panel.removeAttribute('hidden'); } else { panel.setAttribute('hidden', 'until-found'); } }
			});
			if (focus) { tabs[i].focus(); }
			if (prev !== i) { emit(tabs[prev], 'close'); emit(tabs[i], 'open'); }
		}
		tabs.forEach(function (tab, i) {
			tab.addEventListener('click', function (e) { e.preventDefault(); select(i, false); });
			var panel = panelOf(tab);
			if (panel) { panel.addEventListener('beforematch', function () { select(i, false); }); }
		});
		list.addEventListener('keydown', function (e) {
			var i = tabs.indexOf(d.activeElement);
			if (i < 0) { return; }
			var next = null, k = e.key;
			if (k === (vertical ? 'ArrowDown' : 'ArrowRight')) { next = (i + 1) % tabs.length; }
			else if (k === (vertical ? 'ArrowUp' : 'ArrowLeft')) { next = (i - 1 + tabs.length) % tabs.length; }
			else if (k === 'Home') { next = 0; }
			else if (k === 'End') { next = tabs.length - 1; }
			else if (manual && (k === 'Enter' || k === ' ')) { e.preventDefault(); select(i, true); return; }
			if (next === null) { return; }
			e.preventDefault();
			if (manual) { tabs[next].focus(); } else { select(next, true); }
		});
		function fromHash() {
			var target = hashTarget();
			if (!target || !root.contains(target)) { return; }
			tabs.forEach(function (tab, i) { var p = panelOf(tab); if (tab === target || (p && p.contains(target))) { select(i, false); } });
		}
		fromHash();
		w.addEventListener('hashchange', fromHash);
	};

	// ------------------------------------------------------------ slider (WAI-ARIA carousel)
	B.slider = function (root) {
		var track = root.querySelector('[data-trl-track]');
		if (!track) { return; }
		var slides = all(track, '[data-trl-slide]').filter(function (el) { return el.parentElement === track; });
		if (slides.length < 2) { return; }
		var controls = root.querySelector('[data-trl-controls]');
		var prev = root.querySelector('[data-trl-prev]'), next = root.querySelector('[data-trl-next]');
		var loop = root.getAttribute('data-trl-loop') === 'true';
		var interval = parseInt(root.getAttribute('data-trl-autoplay') || '0', 10);
		var dots = [], timer = null, paused = false, userPaused = false, cur = 0;
		if (controls) { controls.hidden = false; }
		track.setAttribute('aria-live', 'polite');
		function offset(slide) {
			var r = slide.getBoundingClientRect(), tr = track.getBoundingClientRect();
			return getComputedStyle(track).direction === 'rtl' ? r.right - tr.right : r.left - tr.left;
		}
		function nearest() {
			var best = 0, dist = Infinity;
			slides.forEach(function (s, i) { var o = Math.abs(offset(s)); if (o < dist) { dist = o; best = i; } });
			return best;
		}
		function update() {
			cur = nearest();
			dots.forEach(function (b, i) { if (i === cur) { b.setAttribute('aria-current', 'true'); } else { b.removeAttribute('aria-current'); } });
			if (!loop) {
				if (prev) { prev.disabled = cur === 0; }
				if (next) { next.disabled = cur === slides.length - 1; }
			}
		}
		function go(i, auto) {
			if (loop) { i = (i + slides.length) % slides.length; } else { i = Math.max(0, Math.min(slides.length - 1, i)); }
			track.setAttribute('aria-live', auto ? 'off' : 'polite');
			track.scrollTo({ left: track.scrollLeft + offset(slides[i]), behavior: reduced() ? 'auto' : 'smooth' });
			if (i !== cur) { emit(slides[i], 'slide', { index: i }); }
			cur = i;
		}
		if (prev) { prev.addEventListener('click', function () { go(cur - 1); }); }
		if (next) { next.addEventListener('click', function () { go(cur + 1); }); }
		if (root.getAttribute('data-trl-dots') !== 'false') {
			var box = d.createElement('div');
			box.className = 'trl-slider__dots';
			slides.forEach(function (s, i) {
				var b = d.createElement('button');
				b.type = 'button';
				b.className = 'trl-slider__dot';
				b.setAttribute('aria-label', t('go_to_slide', i + 1));
				if (s.id) { b.setAttribute('aria-controls', s.id); }
				b.addEventListener('click', function () { go(i); });
				box.appendChild(b);
				dots.push(b);
			});
			(controls && controls.parentNode === root ? controls : track).insertAdjacentElement('afterend', box);
		}
		var pending = null;
		track.addEventListener('scroll', function () { if (pending) { clearTimeout(pending); } pending = setTimeout(update, 80); }, { passive: true });
		root.addEventListener('keydown', function (e) {
			if (!track.contains(d.activeElement) && d.activeElement !== track) { return; }
			var rtl = getComputedStyle(track).direction === 'rtl';
			if (e.key === 'ArrowRight') { e.preventDefault(); go(cur + (rtl ? -1 : 1)); }
			else if (e.key === 'ArrowLeft') { e.preventDefault(); go(cur + (rtl ? 1 : -1)); }
		});
		if (interval > 0 && !reduced()) {
			var pause = d.createElement('button');
			pause.type = 'button';
			pause.className = 'trl-slider__pause';
			function label() { pause.setAttribute('aria-label', userPaused ? t('play') : t('pause')); pause.innerHTML = icon(userPaused ? 'play' : 'pause'); }
			label();
			(controls || root).insertBefore(pause, (controls || root).firstChild);
			function tick() { if (!paused && !userPaused && !d.hidden) { go(cur + 1 >= slides.length ? 0 : cur + 1, true); } }
			timer = setInterval(tick, interval);
			pause.addEventListener('click', function () { userPaused = !userPaused; label(); });
			root.addEventListener('mouseenter', function () { paused = true; });
			root.addEventListener('mouseleave', function () { paused = false; });
			root.addEventListener('focusin', function () { paused = true; });
			root.addEventListener('focusout', function (e) { if (!root.contains(e.relatedTarget)) { paused = false; } });
		}
		update();
	};

	// ------------------------------------------------------------ modal (<dialog>)
	var openers = new WeakMap();
	function openModal(dialog, opener) {
		if (typeof dialog === 'string') { dialog = byId(dialog); }
		if (!dialog || dialog.tagName !== 'DIALOG') { return; }
		if (opener) { openers.set(dialog, opener); }
		if (!dialog.open) {
			if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
		}
		if (dialog.getAttribute('data-trl-opened') === '1') { return; }
		dialog.setAttribute('data-trl-opened', '1');
		d.documentElement.classList.add('trl-modal-open');
		var first = dialog.querySelector('[autofocus]') || all(dialog, FOCUSABLE).filter(function (el) { return !el.closest('[data-trl-modal-close]') && el.getClientRects().length; })[0];
		if (!first) { dialog.tabIndex = -1; first = dialog; }
		try { first.focus(); } catch (e) { /* not focusable */ }
		emit(dialog, 'open');
	}
	function closeModal(dialog) {
		if (typeof dialog === 'string') { dialog = byId(dialog); }
		if (dialog && dialog.open) { if (typeof dialog.close === 'function') { dialog.close(); } else { dialog.removeAttribute('open'); onClose(dialog); } }
	}
	function onClose(dialog) {
		if (dialog.getAttribute('data-trl-opened') !== '1') { return; }
		dialog.removeAttribute('data-trl-opened');
		if (!d.querySelector('dialog[data-trl-opened="1"]')) { d.documentElement.classList.remove('trl-modal-open'); }
		var opener = openers.get(dialog);
		if (opener && d.contains(opener)) { try { opener.focus(); } catch (e) { /* gone */ } }
		emit(dialog, 'close');
	}
	B.modal = function (dialog) {
		if (dialog.tagName !== 'DIALOG' || dialog.getAttribute('data-trl-modal-ready')) { return; }
		dialog.setAttribute('data-trl-modal-ready', '1');
		dialog.addEventListener('close', function () { onClose(dialog); });
		dialog.addEventListener('click', function (e) {
			if (e.target !== dialog || dialog.getAttribute('data-trl-close-backdrop') === 'false') { return; }
			var r = dialog.getBoundingClientRect();
			if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) { closeModal(dialog); }
		});
		dialog.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab') { return; }
			var f = all(dialog, FOCUSABLE).filter(function (el) { return el.getClientRects().length; });
			if (!f.length) { e.preventDefault(); return; }
			if (e.shiftKey && (d.activeElement === f[0] || d.activeElement === dialog)) { e.preventDefault(); f[f.length - 1].focus(); }
			else if (!e.shiftKey && d.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
		});
		var delay = dialog.getAttribute('data-trl-auto-open');
		if (delay !== null) {
			var key = 'trl-modal-' + (dialog.id || nodeOf(dialog));
			var once = dialog.getAttribute('data-trl-auto-once') !== 'false', seen = false;
			try { seen = once && w.sessionStorage.getItem(key) === '1'; } catch (e) { seen = false; }
			if (!seen) {
				setTimeout(function () {
					if (d.querySelector('dialog[open]')) { return; }
					openModal(dialog, d.activeElement);
					try { if (once) { w.sessionStorage.setItem(key, '1'); } } catch (e) { /* private mode */ }
				}, parseInt(delay, 10) || 0);
			}
		}
		function fromHash() { if (dialog.id && location.hash === '#' + dialog.id) { openModal(dialog, null); } }
		fromHash();
		w.addEventListener('hashchange', fromHash);
	};
	function modalClicks() {
		d.addEventListener('click', function (e) {
			var opener = e.target.closest ? e.target.closest('[data-trl-modal-open]') : null;
			if (opener) {
				var dialog = byId(opener.getAttribute('data-trl-modal-open'));
				if (dialog) {
					if (opener.tagName === 'A') { e.preventDefault(); }
					openers.set(dialog, opener);
					// native invokers (command="show-modal") open it in the default action; otherwise we do
					setTimeout(function () { openModal(dialog, opener); }, 0);
				}
				return;
			}
			var closer = e.target.closest ? e.target.closest('[data-trl-modal-close]') : null;
			if (closer) {
				var dlg = closer.closest('dialog');
				setTimeout(function () { closeModal(dlg); }, 0);
			}
		});
	}

	// ------------------------------------------------------------ nav (mobile menu, submenus)
	B.nav = function (root) {
		var toggle = root.querySelector('[data-trl-nav-toggle]');
		var panel = root.querySelector('[data-trl-nav-panel]');
		var popover = panel && typeof panel.showPopover === 'function';
		if (toggle && panel) {
			if (popover) {
				panel.addEventListener('toggle', function (e) {
					var open = e.newState === 'open';
					toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
					if (open) { var f = panel.querySelector('a[href],button'); if (f) { f.focus(); } emit(panel, 'open'); }
					else { if (panel.contains(d.activeElement)) { toggle.focus(); } emit(panel, 'close'); }
				});
				panel.addEventListener('click', function (e) { if (e.target.closest('a[href]') && panel.matches(':popover-open')) { panel.hidePopover(); } });
				w.addEventListener('resize', function () { if (!toggle.getClientRects().length && panel.matches(':popover-open')) { panel.hidePopover(); } });
			} else {
				panel.removeAttribute('popover');
				var sync = function () { var mobile = toggle.getClientRects().length > 0; panel.hidden = mobile && toggle.getAttribute('aria-expanded') !== 'true'; };
				toggle.addEventListener('click', function (e) {
					e.preventDefault();
					toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
					sync();
				});
				w.addEventListener('resize', sync);
				sync();
			}
		}
		all(root, '.trl-r-submenu').forEach(function (sub, i) {
			var item = sub.parentElement;
			if (!item || item.querySelector(':scope > .trl-nav__sub-toggle')) { return; }
			var link = item.querySelector('a');
			if (!sub.id) { sub.id = (root.id || 'trl-nav') + '-sub-' + i; }
			var b = d.createElement('button');
			b.type = 'button';
			b.className = 'trl-nav__sub-toggle';
			b.setAttribute('aria-expanded', 'false');
			b.setAttribute('aria-controls', sub.id);
			b.setAttribute('aria-label', t('submenu', link ? link.textContent.trim() : ''));
			b.innerHTML = icon('chevron-down');
			sub.parentNode.insertBefore(b, sub);
			sub.hidden = true;
			b.addEventListener('click', function () { var open = b.getAttribute('aria-expanded') !== 'true'; b.setAttribute('aria-expanded', open ? 'true' : 'false'); sub.hidden = !open; });
			item.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !sub.hidden) { sub.hidden = true; b.setAttribute('aria-expanded', 'false'); b.focus(); } });
		});
	};

	// ------------------------------------------------------------ sticky (bars and headers)
	var stickies = [];
	function stickyVars() {
		var top = 0, bottom = 0;
		stickies.forEach(function (el) {
			if (getComputedStyle(el).display === 'none') { return; }
			var h = el.getBoundingClientRect().height;
			if (el.getAttribute('data-trl-sticky') === 'top') { top = Math.max(top, h); } else { bottom = Math.max(bottom, h); }
		});
		d.documentElement.style.setProperty('--trl-sticky-top', top + 'px');
		d.documentElement.style.setProperty('--trl-sticky-bottom', bottom + 'px');
	}
	B.sticky = function (el) {
		if (stickies.indexOf(el) >= 0) { return; }
		stickies.push(el);
		if (w.ResizeObserver) { new ResizeObserver(stickyVars).observe(el); }
		w.addEventListener('resize', stickyVars);
		stickyVars();
		var after = parseInt(el.getAttribute('data-trl-show-after') || '0', 10);
		var hideOnScroll = el.getAttribute('data-trl-hide-on-scroll') === 'true';
		var bottomBar = el.getAttribute('data-trl-sticky') !== 'top';
		var lastY = w.scrollY, ticking = false, keyboard = false;
		function setHidden(h) {
			el.classList.toggle('trl-is-hidden', h);
			if (h) { el.setAttribute('inert', ''); } else { el.removeAttribute('inert'); }
		}
		function check() {
			ticking = false;
			var y = w.scrollY, hide = keyboard;
			if (after > 0 && y < after) { hide = true; }
			if (hideOnScroll && y > lastY + 4 && y > 80) { hide = true; }
			lastY = y;
			setHidden(hide);
		}
		if (after > 0 || hideOnScroll) {
			w.addEventListener('scroll', function () { if (!ticking) { ticking = true; w.requestAnimationFrame(check); } }, { passive: true });
		}
		if (bottomBar && w.visualViewport) {
			w.visualViewport.addEventListener('resize', function () { keyboard = w.innerHeight - w.visualViewport.height > 150; check(); });
		}
		check();
	};

	// ------------------------------------------------------------ copy to clipboard
	function copyText(text) {
		if (navigator.clipboard && w.isSecureContext) { return navigator.clipboard.writeText(text); }
		return new Promise(function (resolve, reject) {
			var ta = d.createElement('textarea');
			ta.value = text;
			ta.setAttribute('readonly', '');
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			d.body.appendChild(ta);
			ta.select();
			var ok = false;
			try { ok = d.execCommand('copy'); } catch (e) { ok = false; }
			d.body.removeChild(ta);
			if (ok) { resolve(); } else { reject(new Error('copy')); }
		});
	}
	function copyClicks() {
		d.addEventListener('click', function (e) {
			var el = e.target.closest ? e.target.closest('[data-trl-copy]') : null;
			if (!el) { return; }
			e.preventDefault();
			var value = el.getAttribute('data-trl-copy') || '';
			copyText(value).then(function () {
				announce(t('copied'));
				el.classList.add('trl-copied');
				setTimeout(function () { el.classList.remove('trl-copied'); }, 2000);
				emit(el, 'copy', { value: value });
			}, function () { announce(t('copy_failed')); });
		});
	}

	// ------------------------------------------------------------ embed facade (player on click)
	function embedClicks() {
		d.addEventListener('click', function (e) {
			var a = e.target.closest ? e.target.closest('a.trl-embed__facade[data-trl-embed-src]') : null;
			if (!a || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
			var src = a.getAttribute('data-trl-embed-src') || '';
			if (!/^https:\/\//.test(src)) { return; }
			e.preventDefault();
			var f = d.createElement('iframe');
			f.src = src;
			f.title = a.getAttribute('data-trl-embed-title') || '';
			var allow = a.getAttribute('data-trl-embed-allow'), sandbox = a.getAttribute('data-trl-embed-sandbox'), ref = a.getAttribute('data-trl-embed-referrerpolicy');
			if (allow) { f.setAttribute('allow', allow); }
			if (sandbox !== null) { f.setAttribute('sandbox', sandbox); }
			if (ref) { f.setAttribute('referrerpolicy', ref); }
			f.setAttribute('allowfullscreen', '');
			var box = a.parentNode;
			box.replaceChild(f, a);
			try { f.focus(); } catch (err) { /* cross-origin */ }
			emit(box, 'play', { src: src });
		});
	}

	// ------------------------------------------------------------ init
	var GLOBAL = { modal: modalClicks, copy: copyClicks, embed: embedClicks };
	var started = {};
	function enabled(name) { return !cfg.behaviors || cfg.behaviors.indexOf(name) >= 0; }
	function init(scope) {
		d.documentElement.classList.add('trl-js');
		Object.keys(GLOBAL).forEach(function (name) { if (enabled(name) && !started[name]) { started[name] = true; GLOBAL[name](); } });
		all(scope || d, '[data-trl-behavior]').forEach(function (el) {
			String(el.getAttribute('data-trl-behavior')).split(/\s+/).forEach(function (name) {
				if (!B[name] || !enabled(name)) { return; }
				var mark = 'trlInit' + name;
				if (el.dataset[mark]) { return; }
				el.dataset[mark] = '1';
				try { B[name](el); } catch (err) { if (w.console) { w.console.error('[trl] ' + name, err); } }
			});
		});
	}

	TRL.components = { init: init, open: openModal, close: closeModal, behaviors: B };
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', function () { init(); }); } else { init(); }
}());
