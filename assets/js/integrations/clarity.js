/*! AI-agent WP Landing Builder — adapter Microsoft Clarity (module F): tag/<id>; events — clarity("set", key, value) for parameters, clarity("event", name). */
(function () {
	'use strict';
	var w = window, TRL = w.TRL = w.TRL || {};
	TRL.adapters = TRL.adapters || {};
	if (TRL.adapters.clarity) { return; }
	TRL.adapters.clarity = {
		init: function (c, api) {
			if (!w.clarity) { w.clarity = function () { (w.clarity.q = w.clarity.q || []).push(arguments); }; }
			api.load('https://www.clarity.ms/tag/' + encodeURIComponent(c.public_id));
		},
		send: function (c, name, params) {
			Object.keys(params || {}).forEach(function (k) { if (params[k] !== null && params[k] !== undefined) { w.clarity('set', k, String(params[k])); } });
			w.clarity('event', name);
		},
		consent: function (c, granted) { w.clarity('consent', !!granted); }
	};
}());
