/**
 * FFC Dynamic Fragments
 * Refreshes captcha and nonces on page load for full-page cache compatibility.
 *
 * When a page cache (LiteSpeed, Varnish, etc.) serves a cached copy, the
 * server-rendered captcha and WordPress nonces may be stale.  This script
 * fires a lightweight AJAX request on DOMContentLoaded to fetch fresh values
 * and patches the DOM before the user can interact with the form.
 *
 * @since 4.12.0
 */
(function () {
	'use strict';

	/** How long one request may take, and the wait before the one retry. */
	var TIMEOUT_MS = 5000;
	var RETRY_MS = 2000;

	/**
	 * Tell the boot watchdog the refresh is done (#2030).
	 *
	 * A refresh that failed twice reports too (#2344): the form then keeps
	 * the values the server rendered, which are valid unless the page came
	 * from a cache. Nothing is bypassed by that, because the server still
	 * checks the nonce, the captcha and every guard on submit, and refuses a
	 * stale nonce with a "page expired" message. Not reporting removed the
	 * form for good on one lost request, even when its values were fine.
	 */
	function reportReady() {
		if (window.FFC && window.FFC.Preflight) {
			window.FFC.Preflight.ready('fragments');
		}
	}

	function refreshFragments() {
		// Only run if the page contains FFC elements that need refreshing.
		// `.ffc-security-container` is the provider-independent wrapper: it
		// carries the honeypot, which every provider renders. `.ffc-captcha-row`
		// is math-specific and disappears under a provider that renders no
		// arithmetic row — on a page whose only FFC marker was that row (the
		// [ffc_csv_download] shortcode), nonce refresh would silently stop and
		// surface later as a random "security check failed" on cached pages.
		var needsRefresh =
			document.querySelector('.ffc-security-container') ||
			document.querySelector('.ffc-captcha-row') ||
			document.querySelector('.ffc-verification-form') ||
			document.querySelector('.ffc-form-container') ||
			document.querySelector('.ffc-booking-form');

		if (!needsRefresh) {
			reportReady();
			return;
		}

		var ajaxUrl =
			(typeof ffcDynamic !== 'undefined' && ffcDynamic.ajaxUrl) ||
			(typeof ffcAjax !== 'undefined' && ffcAjax.ajax_url) ||
			(typeof ffcCalendar !== 'undefined' && ffcCalendar.ajaxurl) ||
			null;

		if (!ajaxUrl) {
			reportReady();
			return;
		}

		// Collect form IDs from the page so the backend can return fresh
		// geofence configs for each form (cached pages may have stale data).
		var formIds = [];
		var formWrappers = document.querySelectorAll('.ffc-form-wrapper[id^="ffc-form-"]');
		for (var f = 0; f < formWrappers.length; f++) {
			var wId = formWrappers[f].id.replace('ffc-form-', '');
			if (wId) {
				formIds.push(wId);
			}
		}

		var payload = 'action=ffc_get_dynamic_fragments';
		for (var fi = 0; fi < formIds.length; fi++) {
			payload += '&form_ids%5B%5D=' + encodeURIComponent(formIds[fi]);
		}

		// One challenge per security block, each bound to what its block names
		// (#2339). The server cannot work this out: it only ever sees form ids,
		// and the security blocks rendered by [ffc_self_scheduling] and
		// [ffc_csv_download] belong to no form. Counting forms there is what
		// let two blocks share one token (#1063).
		var blocks = securityBlocks();
		for (var bi = 0; bi < blocks.length; bi++) {
			payload += '&contexts%5B%5D=' + encodeURIComponent(blocks[bi].getAttribute('data-ffc-captcha-context') || '');
		}

		send(ajaxUrl, payload, 0);
	}

	/**
	 * One request, with a timeout, retried once after a pause.
	 *
	 * @param {string} ajaxUrl
	 * @param {string} payload
	 * @param {number} attempt 0 for the first request, 1 for the retry.
	 */
	function send(ajaxUrl, payload, attempt) {
		var settled = false;
		function failed() {
			if (settled) {
				return;
			}
			settled = true;
			if (attempt === 0) {
				setTimeout(function () {
					send(ajaxUrl, payload, 1);
				}, RETRY_MS);
				return;
			}
			// Twice: keep the server-rendered values and let the form go on.
			reportReady();
		}

		var xhr = new XMLHttpRequest();
		xhr.open('POST', ajaxUrl, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		xhr.timeout = TIMEOUT_MS;

		xhr.onload = function () {
			if (settled) {
				return;
			}
			if (xhr.status !== 200) {
				failed();
				return;
			}
			var response;
			try {
				response = JSON.parse(xhr.responseText);
			} catch (e) {
				failed();
				return;
			}
			if (!response || !response.success || !response.data) {
				failed();
				return;
			}
			settled = true;
			applyFragments(response.data);
			reportReady();
		};
		xhr.onerror = failed;
		xhr.ontimeout = failed;
		xhr.onabort = failed;

		xhr.send(payload);
	}

	/**
	 * Every security block on the page, in DOM order.
	 *
	 * `.ffc-security-container` is the provider-independent wrapper each
	 * render site emits. A bare `.ffc-captcha-row` outside one is markup from
	 * before that wrapper existed — and cached HTML is exactly this
	 * endpoint's audience, so it is collected too rather than skipped.
	 *
	 * @returns {Element[]} Roots to patch, one per rendered challenge.
	 */
	function securityBlocks() {
		var blocks = [];
		var i;

		var containers = document.querySelectorAll('.ffc-security-container');
		for (i = 0; i < containers.length; i++) {
			blocks.push(containers[i]);
		}

		var rows = document.querySelectorAll('.ffc-captcha-row');
		for (i = 0; i < rows.length; i++) {
			if (!rows[i].closest('.ffc-security-container')) {
				blocks.push(rows[i]);
			}
		}

		return blocks;
	}

	/**
	 * Apply a challenge payload inside one security block.
	 *
	 * The payload is whatever the configured captcha strategy issued, and it
	 * names itself in `provider`. Dispatching on that — rather than assuming
	 * the math shape — is what keeps this honest once a strategy with
	 * different fields exists: an unrecognised provider is left alone instead
	 * of being half-applied, which would blank a challenge the visitor may
	 * already have solved.
	 *
	 * @param {Element} root    Security block to patch within.
	 * @param {Object}  payload Challenge payload from the server.
	 * @returns {void}
	 */
	function applyChallenge(root, payload) {
		if (!payload) {
			return;
		}

		// A proof-of-work widget fetches its own challenge from an endpoint
		// whenever it needs one, which is why that endpoint exists — there is
		// nothing in the cached HTML to go stale, so nothing here to patch.
		// Named rather than left to the fallback below, because "no work to
		// do" and "provider I do not recognise" are different answers.
		if (payload.provider === 'altcha') {
			return;
		}

		if (payload.provider !== 'math') {
			return;
		}

		var label = root.querySelector('.ffc-captcha-label-text');
		var hash  = root.querySelector('input[name="ffc_captcha_hash"]');
		var ans   = root.querySelector('input[name="ffc_captcha_ans"]');

		if (label) { label.textContent = payload.new_label; }
		if (hash)  { hash.value = payload.new_hash; }
		// Clearing the answer matters as much as the token: a stale answer
		// beside a fresh challenge submits a pair that cannot verify.
		if (ans)   { ans.value = ''; }
	}

	/**
	 * Patch the DOM with fresh captcha, nonce, and user values.
	 */
	function applyFragments(data) {
		var i;

		// --- Captchas ---
		// One challenge per security block, taken from the list the server
		// minted for the count sent above — position i for block i, in the
		// order `securityBlocks()` returns, each issued for the context its
		// block named (#2339), so no two blocks read the same entry: since #1054 the
		// token is single-use, and a shared one means whoever submits first
		// spends the other's (#1056, #1063).
		//
		// `data.captcha` remains the fallback — for the single-block page,
		// where the server sends no list, and for any block past the end of
		// one, which a page that grew a block after the request would hit.
		// The honeypot's render-time stamp (#2339): every block takes the
		// fresh one, and a block cached before the stamp existed gets the
		// field, so its submission is not refused for lacking it.
		if (typeof data.honeypot === 'string' && data.honeypot) {
			var stampBlocks = document.querySelectorAll('.ffc-security-container');
			for (i = 0; i < stampBlocks.length; i++) {
				var stamp = stampBlocks[i].querySelector('input[name="ffc_hp_ts"]');
				if (!stamp) {
					stamp = document.createElement('input');
					stamp.type = 'hidden';
					stamp.name = 'ffc_hp_ts';
					stampBlocks[i].appendChild(stamp);
				}
				stamp.value = data.honeypot;
			}
		}

		if (data.captcha || data.captchas) {
			var blocks = securityBlocks();
			var minted = Array.isArray(data.captchas) ? data.captchas : null;
			for (i = 0; i < blocks.length; i++) {
				applyChallenge(blocks[i], (minted && minted[i]) || data.captcha);
			}
		}

		// --- Nonces ---
		if (data.nonces) {
			// ffcAjax object (form submission & verification)
			if (typeof ffcAjax !== 'undefined' && data.nonces.ffc_frontend_nonce) {
				ffcAjax.nonce = data.nonces.ffc_frontend_nonce;
			}

			// ffcCalendar object (self-scheduling)
			if (typeof ffcCalendar !== 'undefined' && data.nonces.ffc_self_scheduling_nonce) {
				ffcCalendar.nonce = data.nonces.ffc_self_scheduling_nonce;
			}

			// Hidden nonce fields inside self-scheduling booking form
			if (data.nonces.ffc_self_scheduling_nonce) {
				var nonceFields = document.querySelectorAll(
					'#ffc-self-scheduling-form input[name="nonce"]'
				);
				for (i = 0; i < nonceFields.length; i++) {
					nonceFields[i].value = data.nonces.ffc_self_scheduling_nonce;
				}
			}

			// Public CSV download: refresh the hidden _ffc_pcd_nonce field
			// generated by wp_nonce_field() in the [ffc_csv_download]
			// shortcode. Cached HTML would otherwise carry a stale value.
			if (data.nonces.ffc_public_csv_download) {
				var pcdFields = document.querySelectorAll(
					'.ffc-public-csv-download input[name="_ffc_pcd_nonce"]'
				);
				for (i = 0; i < pcdFields.length; i++) {
					pcdFields[i].value = data.nonces.ffc_public_csv_download;
				}
			}

			// ffc_audience shortcode: patch the two nonces localised on the
			// `ffcAudience` global. Each REST/AJAX call in ffc-audience.js
			// reads the current value of the global, so updating it here
			// in-place is enough — no per-call patching needed.
			if (typeof ffcAudience !== 'undefined') {
				if (data.nonces.wp_rest) {
					ffcAudience.nonce = data.nonces.wp_rest;
				}
				if (data.nonces.ffc_search_users) {
					ffcAudience.searchUsersNonce = data.nonces.ffc_search_users;
				}
			}
		}

		// --- User pre-fill (booking form) ---
		if (data.user) {
			var nameField  = document.getElementById('ffc-booking-name');
			var emailField = document.getElementById('ffc-booking-email');

			if (nameField && data.user.name) {
				nameField.value = data.user.name;
				nameField.setAttribute('readonly', 'readonly');
			}
			if (emailField && data.user.email) {
				emailField.value = data.user.email;
				emailField.setAttribute('readonly', 'readonly');
			}
		}

		// --- Geofence configs (refresh stale cached data) ---
		if (data.geofence && typeof ffcGeofenceConfig !== 'undefined') {
			for (var formId in data.geofence) {
				// A config the page pinned (an event's place, #3233) is
				// not the form's own rule, which the fragments carry.
				var current = ffcGeofenceConfig[formId];
				if (data.geofence.hasOwnProperty(formId) && !(current && current.pinned)) {
					ffcGeofenceConfig[formId] = data.geofence[formId];
				}
			}

			if (window.FFC && typeof window.FFC.Geofence !== 'undefined' && typeof window.FFC.Geofence.recheck === 'function') {
				window.FFC.Geofence.recheck();
			}
		}
	}

	// Run as soon as the DOM is ready
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', refreshFragments);
	} else {
		refreshFragments();
	}
})();
