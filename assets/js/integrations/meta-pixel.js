/*! AI-agent WP Landing Builder — adapter Meta Pixel (module F): fbq("init", id); events — fbq("trackSingle" | "trackSingleCustom", id, name, params). */
(function () {
	'use strict';
	var w = window, TRL = w.TRL = w.TRL || {};
	TRL.adapters = TRL.adapters || {};
	if (TRL.adapters.meta_pixel) { return; }
	var STANDARD = ['AddPaymentInfo', 'AddToCart', 'AddToWishlist', 'CompleteRegistration', 'Contact', 'CustomizeProduct', 'Donate', 'FindLocation', 'InitiateCheckout', 'Lead', 'PageView', 'Purchase', 'Schedule', 'Search', 'StartTrial', 'SubmitApplication', 'Subscribe', 'ViewContent'];
	TRL.adapters.meta_pixel = {
		init: function (c, api) {
			if (!w.fbq) {
				var n = w.fbq = function () { if (n.callMethod) { n.callMethod.apply(n, arguments); } else { n.queue.push(arguments); } };
				if (!w._fbq) { w._fbq = n; }
				n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
				api.load('https://connect.facebook.net/en_US/fbevents.js');
			}
			if (c.init && c.init.autoconfig === false) { w.fbq('set', 'autoConfig', false, c.public_id); }
			w.fbq('init', c.public_id);
			if (!c.init || c.init.page_view !== false) { w.fbq('trackSingle', c.public_id, 'PageView'); }
		},
		send: function (c, name, params) { w.fbq(STANDARD.indexOf(name) >= 0 ? 'trackSingle' : 'trackSingleCustom', c.public_id, name, params || {}); },
		consent: function (c, granted) { w.fbq('consent', granted ? 'grant' : 'revoke'); }
	};
}());
