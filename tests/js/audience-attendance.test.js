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

		vi.advanceTimersByTime(60000);
		await flush();

		expect(document.querySelector('.ffc-attendance-qr').textContent).toBe('Closed.');
		expect(document.querySelector('.ffc-attendance-timer').hidden).toBe(true);
	});

	describe('screen awake and full screen on the projection (#3171)', () => {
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

		function sentinel() {
			return { released: false, release: vi.fn(function () { this.released = true; return Promise.resolve(); }) };
		}

		let visibility;
		let added;
		const addListener = document.addEventListener;

		beforeEach(() => {
			visibility = 'visible';
			// Each load adds its listeners to the one document; remove them after,
			// so an earlier test's projection does not ask for the lock again.
			added = [];
			document.addEventListener = function (type, fn, opts) {
				added.push([type, fn, opts]);
				return addListener.call(document, type, fn, opts);
			};
			Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
		});

		afterEach(() => {
			document.addEventListener = addListener;
			added.forEach(([type, fn, opts]) => document.removeEventListener(type, fn, opts));
			delete navigator.wakeLock;
			delete document.visibilityState;
			delete document.fullscreenEnabled;
			delete document.fullscreenElement;
			delete document.documentElement.requestFullscreen;
		});

		it('holds the screen awake while check-in is open and asks again on return', async () => {
			const held = sentinel();
			Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request: vi.fn(() => Promise.resolve(held)) } });
			project(true);
			await flush();

			expect(navigator.wakeLock.request).toHaveBeenCalledWith('screen');
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(1);

			held.released = true; // The browser drops the lock when the page hides.
			visibility = 'hidden';
			document.dispatchEvent(new Event('visibilitychange'));
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(1);

			visibility = 'visible';
			document.dispatchEvent(new Event('visibilitychange'));
			await flush();
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(2);
		});

		it('lets the screen sleep once check-in closes', async () => {
			const held = sentinel();
			Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request: vi.fn(() => Promise.resolve(held)) } });
			project(false);
			await flush();
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(1);

			vi.advanceTimersByTime(30000);
			await flush();

			expect(held.release).toHaveBeenCalled();
			visibility = 'visible';
			document.dispatchEvent(new Event('visibilitychange'));
			await flush();
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(1);
		});

		it('does not ask for the lock on a projection that opened closed', async () => {
			Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request: vi.fn(() => Promise.resolve(sentinel())) } });
			document.body.innerHTML = STAGE.replace('<div class="ffc-attendance-qr">', '<p class="ffc-attendance-stage-closed">Closed.</p><div class="ffc-attendance-qr">');
			window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: {} };
			window.fetch = vi.fn(() => respond({ present: 0, total: 9, open: false }));
			loadScript('assets/js/ffc-audience-attendance.js');
			await flush();

			expect(navigator.wakeLock.request).not.toHaveBeenCalled();
		});

		it('keeps working where the browser has no wake lock and a refusal is quiet', async () => {
			project(true);
			await flush();
			expect(document.querySelector('.ffc-attendance-qr svg')).not.toBeNull();

			Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request: vi.fn(() => Promise.reject(new Error('NotAllowedError'))) } });
			visibility = 'visible';
			document.dispatchEvent(new Event('visibilitychange'));
			await flush();
			expect(navigator.wakeLock.request).toHaveBeenCalledTimes(1);
		});

		it('shows Full screen where the browser can do it and hides it in full screen', async () => {
			Object.defineProperty(document, 'fullscreenEnabled', { configurable: true, value: true });
			let full = null;
			Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => full });
			document.documentElement.requestFullscreen = vi.fn(() => Promise.resolve());
			project(true);
			const button = document.querySelector('.ffc-attendance-fullscreen');

			expect(button.hidden).toBe(false);
			button.click();
			expect(document.documentElement.requestFullscreen).toHaveBeenCalled();

			full = document.documentElement;
			document.dispatchEvent(new Event('fullscreenchange'));
			expect(button.hidden).toBe(true);

			full = null;
			document.dispatchEvent(new Event('fullscreenchange'));
			expect(button.hidden).toBe(false);
		});

		it('keeps Full screen hidden where the browser cannot do it', () => {
			project(true);
			expect(document.querySelector('.ffc-attendance-fullscreen').hidden).toBe(true);
		});
	});
});
