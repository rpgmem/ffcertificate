// The attendance screen and the projected QR (#1947): both poll one action;
// the screen marks who arrived, the projection swaps the code at the
// boundary the server names and stops when check-in closes.
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

function respond(data) {
	return Promise.resolve({ json: () => Promise.resolve({ success: true, data: data }) });
}

async function flush() {
	for (let i = 0; i < 5; i++) {
		await Promise.resolve();
	}
}

describe('ffc-audience-attendance.js', () => {
	beforeEach(() => {
		vi.useFakeTimers();
	});

	afterEach(() => {
		vi.useRealTimers();
		delete window.fetch;
	});

	it('marks a participant who checked in since the page loaded', async () => {
		document.body.innerHTML =
			'<div class="ffc-attendance-participants"><strong class="ffc-attendance-present">0</strong>' +
			'<table><tr data-user-id="7"><td class="ffc-attendance-cell">—</td><td><button class="ffc-attendance-mark">Mark</button></td></tr></table></div>';
		window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: false, strings: { byHand: 'by hand', qr: 'QR' } };
		window.fetch = vi.fn(() => respond({ present: 1, total: 1, open: true, rows: [{ user_id: 7, time: '09:30', method: 'qr' }] }));
		loadScript('assets/js/ffc-audience-attendance.js');

		vi.advanceTimersByTime(10000);
		await flush();

		const body = window.fetch.mock.calls[0][1].body;
		expect(body.get('booking_id')).toBe('5');
		expect(body.has('qr')).toBe(false);
		expect(document.querySelector('.ffc-attendance-present').textContent).toBe('1');
		expect(document.querySelector('.ffc-attendance-cell').textContent).toBe('09:30 QR');
		expect(document.querySelector('.ffc-attendance-mark').disabled).toBe(true);
	});

	it('swaps the projected code at the boundary and stops when check-in closes', async () => {
		document.body.innerHTML =
			'<main class="ffc-attendance-stage"><div class="ffc-attendance-qr"><svg id="first"></svg></div>' +
			'<strong class="ffc-attendance-present">0</strong><progress class="ffc-attendance-timer" max="60" value="3"></progress></main>';
		window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: { closed: 'Closed.' } };
		window.fetch = vi
			.fn()
			.mockImplementationOnce(() => respond({ present: 2, total: 9, open: true, qr: '<svg id="second"></svg>', seconds_remaining: 60, rotation: 60 }))
			.mockImplementation(() => respond({ present: 2, total: 9, open: false }));
		loadScript('assets/js/ffc-audience-attendance.js');

		vi.advanceTimersByTime(3000);
		await flush();

		expect(window.fetch.mock.calls[0][1].body.get('qr')).toBe('1');
		expect(document.getElementById('second')).not.toBeNull();
		expect(document.querySelector('.ffc-attendance-present').textContent).toBe('2');
		expect(document.querySelector('.ffc-attendance-timer').value).toBe(60);
		expect(document.querySelector('.ffc-attendance-timer').hidden).toBe(false);

		vi.advanceTimersByTime(60000);
		await flush();

		expect(document.querySelector('.ffc-attendance-qr').textContent).toBe('Closed.');
		expect(document.querySelector('.ffc-attendance-timer').hidden).toBe(true);
	});

	it('hides the countdown of a fixed code and shows it again when the code rotates (#3372)', async () => {
		document.body.innerHTML =
			'<main class="ffc-attendance-stage"><div class="ffc-attendance-qr"><svg></svg></div>' +
			'<strong class="ffc-attendance-present">0</strong><progress class="ffc-attendance-timer" max="60" value="1"></progress></main>';
		window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: {} };
		window.fetch = vi
			.fn()
			.mockImplementationOnce(() => respond({ present: 0, total: 9, open: true, qr: '<svg></svg>', seconds_remaining: 600, rotation: 600, fixed: true }))
			.mockImplementation(() => respond({ present: 0, total: 9, open: true, qr: '<svg></svg>', seconds_remaining: 60, rotation: 60, fixed: false }));
		loadScript('assets/js/ffc-audience-attendance.js');

		vi.advanceTimersByTime(1000);
		await flush();
		expect(document.querySelector('.ffc-attendance-timer').hidden).toBe(true);

		vi.advanceTimersByTime(600000);
		await flush();
		expect(document.querySelector('.ffc-attendance-timer').hidden).toBe(false);
	});

	describe('screen awake and full screen on the projection, through Site PWA (#3171, #3173)', () => {
		const STAGE =
			'<main class="ffc-attendance-stage"><div class="ffc-attendance-qr"><svg></svg></div>' +
			'<strong class="ffc-attendance-present">0</strong><progress class="ffc-attendance-timer" max="60" value="30"></progress>' +
			'<button type="button" class="ffc-btn ffc-attendance-fullscreen" hidden>Full screen</button></main>';

		function project(open) {
			document.body.innerHTML = STAGE;
			window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: { closed: 'Closed.' } };
			window.fetch = vi.fn(() => respond({ present: 1, total: 9, open: open, qr: '<svg></svg>', seconds_remaining: 60, rotation: 60 }));
			loadScript('assets/js/ffc-audience-attendance.js');
		}

		/** Site PWA's device helpers as the projection sees them; `kiosk` remembers its exit callback. */
		function sitePwa(can) {
			const lent = {
				onExit: null,
				supports: vi.fn((name) => can.includes(name)),
				keepAwake: vi.fn(() => true),
				kiosk: vi.fn((options) => {
					lent.onExit = options.onExit;
					return Promise.resolve({ ok: true, value: { exit: vi.fn() } });
				}),
			};
			window.SitePwa = lent;
			return lent;
		}

		afterEach(() => {
			delete window.SitePwa;
		});

		it('holds the screen awake through Site PWA while check-in is open', async () => {
			const lent = sitePwa(['keepAwake', 'kiosk']);
			project(true);
			await flush();

			expect(lent.keepAwake).toHaveBeenCalledWith('ffc-checkin-projection');
			expect(lent.keepAwake).not.toHaveBeenCalledWith('ffc-checkin-projection', false);
		});

		it('lets the screen sleep once check-in closes', async () => {
			const lent = sitePwa(['keepAwake']);
			project(false);
			await flush();
			expect(lent.keepAwake).toHaveBeenCalledWith('ffc-checkin-projection');

			vi.advanceTimersByTime(30000);
			await flush();

			expect(lent.keepAwake).toHaveBeenLastCalledWith('ffc-checkin-projection', false);
		});

		it('does not ask for the lock on a projection that opened closed', async () => {
			const lent = sitePwa(['keepAwake']);
			document.body.innerHTML = STAGE.replace('<div class="ffc-attendance-qr">', '<p class="ffc-attendance-stage-closed">Closed.</p><div class="ffc-attendance-qr">');
			window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: {} };
			window.fetch = vi.fn(() => respond({ present: 0, total: 9, open: false }));
			loadScript('assets/js/ffc-audience-attendance.js');
			await flush();

			expect(lent.keepAwake).not.toHaveBeenCalledWith('ffc-checkin-projection');
		});

		it('works as before without Site PWA: no lock and no Full screen', async () => {
			const request = vi.fn();
			Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request } });
			try {
				project(true);
				await flush();
				expect(document.querySelector('.ffc-attendance-qr svg')).not.toBeNull();
				expect(request).not.toHaveBeenCalled();
				expect(document.querySelector('.ffc-attendance-fullscreen').hidden).toBe(true);
			} finally {
				delete navigator.wakeLock;
			}
		});

		it('shows Full screen where Site PWA can do it, hides it in full screen and brings it back on exit', async () => {
			const lent = sitePwa(['keepAwake', 'kiosk']);
			project(true);
			const button = document.querySelector('.ffc-attendance-fullscreen');

			expect(button.hidden).toBe(false);
			button.click();
			expect(lent.kiosk).toHaveBeenCalledTimes(1);
			await flush();
			expect(button.hidden).toBe(true);

			lent.onExit();
			expect(button.hidden).toBe(false);
		});

		it('keeps Full screen hidden where Site PWA cannot do it', () => {
			sitePwa(['keepAwake']);
			project(true);
			expect(document.querySelector('.ffc-attendance-fullscreen').hidden).toBe(true);
		});
	});
});
