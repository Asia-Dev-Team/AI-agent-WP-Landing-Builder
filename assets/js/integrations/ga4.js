/*! AI-agent WP Landing Builder — adapter Google Analytics 4 (module F): gtag("config", id, init); events — gtag("event", name, {params, send_to: id}). */
(function () {
	'use strict';
	var w = window, TRL = w.TRL = w.TRL || {};
	TRL.adapters = TRL.adapters || {};
	if (TRL.adapters.ga4) { return; }
	var loaded = false;
	TRL.adapters.ga4 = {
		init: function (c, api) {
			w.dataLayer = w.dataLayer || [];
			if (!w.gtag) {
				w.gtag = function () { w.dataLayer.push(arguments); };
				w.gtag('js', new Date());
			}
			if (!loaded) { loaded = true; api.load('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(c.public_id)); }
			var opts = {};
			Object.keys(c.init || {}).forEach(function (k) { opts[k] = c.init[k]; });
			w.gtag('config', c.public_id, opts);
		},
		send: function (c, name, params) {
			var p = {};
			Object.keys(params || {}).forEach(function (k) { p[k] = params[k]; });
			p.send_to = c.public_id;
			w.gtag('event', name, p);
		},
		consent: function (c, granted) {
			var v = granted ? 'granted' : 'denied';
			w.gtag('consent', 'update', { analytics_storage: v, ad_storage: v, ad_user_data: v, ad_personalization: v });
		}
	};
}());
