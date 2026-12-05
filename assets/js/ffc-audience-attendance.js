/**
 * The attendance screen and the projected check-in QR (#1947).
 *
 * Both poll one read-only AJAX action. The projection swaps the QR at the
 * rotation boundary the server names, and shows how long the code has left;
 * the screen refreshes who is present. The QR is drawn on the server, so the
 * signing key never reaches the browser.
 *
 * The projection is left on a projector for the whole check-in, so it holds
 * the browser's own screen Wake Lock while check-in is open, and offers Full
 * screen where the browser can do it (#3171). It is its own document, with
 * no Site PWA frame, so it uses the browser's APIs directly, as the terminal
 * does.
 */
(function () {
	'use strict';

	var config = window.ffcAttendance || {};
	var LIST_INTERVAL = 10000;

	function poll(withQr) {
		var body = new URLSearchParams();
		body.append('action', config.action || '');
		body.append('nonce', config.nonce || '');
		body.append('booking_id', String(config.bookingId || 0));
		body.append('date', config.date || '');
		if (withQr) {
			body.append('qr', '1');
		}

		return fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				return json && json.success ? json.data : null;
			})
			.catch(function () {
				return null;
			});
	}

	// The count shows in the Participants tab and in the summary (#2360).
	function setCount(root, state) {
		document.querySelectorAll('.ffc-attendance-present').forEach(function (count) {
			count.textContent = String(state.present);
		});
	}

	function refreshList(root, state) {
		setCount(root, state);
		(state.rows || []).forEach(function (row) {
			var tr = root.querySelector('tr[data-user-id="' + row.user_id + '"]');
			if (!tr) {
				return;
			}
			var cell = tr.querySelector('.ffc-attendance-cell');
			if (cell && !cell.querySelector('.ffc-attendance-badge')) {
				cell.textContent = '';
				var badge = document.createElement('span');
				badge.className = 'ffc-attendance-badge ffc-attendance-badge-open';
				badge.textContent = row.time;
				var how = document.createElement('span');
				how.className = 'ffc-attendance-method';
				var strings = config.strings || {};
				how.textContent = 'manual' === row.method ? strings.byHand : ('terminal' === row.method ? strings.terminal : strings.qr);
				cell.appendChild(badge);
				cell.appendChild(document.createTextNode(' '));
				cell.appendChild(how);
			}
			var mark = tr.querySelector('.ffc-attendance-mark');
			if (mark) {
				mark.disabled = true;
			}
		});
	}

	function initScreen() {
		var root = document.querySelector('.ffc-attendance-participants');
		if (!root) {
			return;
		}
		window.setInterval(function () {
			poll(false).then(function (state) {
				if (state) {
					refreshList(root, state);
				}
			});
		}, LIST_INTERVAL);
	}

	function initProjection() {
		var stage = document.querySelector('.ffc-attendance-stage');
		if (!stage) {
			return;
		}
		var qr = stage.querySelector('.ffc-attendance-qr');
		var timer = stage.querySelector('.ffc-attendance-timer');
		var remaining = timer ? Number(timer.value) || 0 : 0;
		var open = !stage.querySelector('.ffc-attendance-stage-closed');
		// Site PWA's device helpers (#3173), lent to this page by the
		// projection's own request: the screen kept on while check-in is open
		// and the full screen. Without them the page is a plain page.
		var device = window.SitePwa && 'function' === typeof window.SitePwa.supports ? window.SitePwa : null;
		var AWAKE = 'ffc-checkin-projection';

		function keepAwake() {
			if (open && device) {
				device.keepAwake(AWAKE);
			}
		}

		function release() {
			if (device) {
				device.keepAwake(AWAKE, false);
			}
		}

		function initFullscreen() {
			var button = stage.querySelector('.ffc-attendance-fullscreen');
			if (!button || !device || !device.supports('kiosk')) {
				return;
			}
			button.hidden = false;
			button.addEventListener('click', function () {
				// Asked for inside the tap, which the browser requires.
				device.kiosk({
					onExit: function () {
						button.hidden = false;
					}
				}).then(function (result) {
					button.hidden = !!(result && result.ok);
				});
			});
		}

		function apply(state) {
			if (!state) {
				schedule(5);
				return;
			}
			setCount(stage, state);
			if (!state.open) {
				open = false;
				release();
				qr.textContent = '';
				var closed = document.createElement('p');
				closed.className = 'ffc-attendance-stage-closed';
				closed.setAttribute('role', 'status');
				closed.textContent = (config.strings || {}).closed || '';
				qr.appendChild(closed);
				if (timer) {
					timer.hidden = true;
				}
				return;
			}
			qr.innerHTML = state.qr;
			remaining = Number(state.seconds_remaining) || 1;
			if (timer) {
				timer.max = Number(state.rotation) || remaining;
				timer.value = remaining;
			}
			schedule(remaining);
		}

		function schedule(seconds) {
			window.setTimeout(function () {
				poll(true).then(apply);
			}, Math.max(1, seconds) * 1000);
		}

		if (timer) {
			window.setInterval(function () {
				remaining = Math.max(0, remaining - 1);
				timer.value = remaining;
			}, 1000);
		}

		window.setInterval(function () {
			poll(false).then(function (state) {
				if (state) {
					setCount(stage, state);
				}
			});
		}, LIST_INTERVAL);

		keepAwake();
		initFullscreen();
		schedule(remaining || 1);
	}

	function init() {
		if (config.projection) {
			initProjection();
		} else {
			initScreen();
		}
	}

	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
