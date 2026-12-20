/*! AI-agent WP Landing Builder — adapter Yandex Metrika (module F): ym(id, "init", init); events — ym(id, "reachGoal", name, params). Metrika has no consent call: after withdrawn consent the core sends nothing more. */
(function () {
	'use strict';
	var w = window, TRL = w.TRL = w.TRL || {};
	TRL.adapters = TRL.adapters || {};
	if (TRL.adapters.yandex_metrika) { return; }
	TRL.adapters.yandex_metrika = {
		init: function (c, api) {
			if (!w.ym) {
				w.ym = function () { (w.ym.a = w.ym.a || []).push(arguments); };
				w.ym.l = new Date().getTime();
			}
			api.load('https://mc.yandex.ru/metrika/tag.js');
			var opts = { clickmap: true, trackLinks: true, accurateTrackBounce: true };
			Object.keys(c.init || {}).forEach(function (k) { opts[k] = c.init[k]; });
			w.ym(Number(c.public_id), 'init', opts);
		},
		send: function (c, name, params) { w.ym(Number(c.public_id), 'reachGoal', name, params); }
	};
}());
