/*! AI-agent WP Landing Builder — adapter Google Tag Manager (module F): gtm.js; events — <dataLayer>.push({params, event: name}), once per layer. */
(function () {
	'use strict';
	var w = window, TRL = w.TRL = w.TRL || {};
	TRL.adapters = TRL.adapters || {};
	if (TRL.adapters.gtm) { return; }
	var RESERVED = /^(TRL|window|document|location|top|parent|self|frames|history|navigator|eval|Function|Object|Array|constructor|prototype|__proto__|ym|gtag|fbq|clarity)$/;
	var pushed = {};
	function layer(c) { var l = (c.init && c.init.data_layer) || 'dataLayer'; return RESERVED.test(l) ? 'dataLayer' : l; }
	TRL.adapters.gtm = {
		init: function (c, api) {
			var l = layer(c);
			w[l] = w[l] || [];
			w[l].push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
			api.load('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(c.public_id) + (l !== 'dataLayer' ? '&l=' + encodeURIComponent(l) : ''));
		},
		send: function (c, name, params, item) {
			var l = layer(c), key = l + '|' + name + '|' + (item ? item.event + '|' + item.t + '|' + (item.node || '') : '');
			// containers on one data layer share it: one push per event
			if (item && pushed[key]) { return; }
			pushed[key] = true;
			var o = {};
			Object.keys(params || {}).forEach(function (k) { o[k] = params[k]; });
			o.event = name;
			w[l].push(o);
		},
		consent: function (c, granted) { w[layer(c)].push({ event: 'trl_consent', granted: !!granted }); }
	};
}());
