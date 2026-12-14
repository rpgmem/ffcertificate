// The projection and the attendance screen poll only while someone can see
// them (#3266): a hidden page skips its turn and polls once when shown, the
// projection stops for good when check-in closes and asks for the count only.
// Each loaded copy of the script keeps its document listeners, so these
// tests live in a file of their own, apart from the other attendance tests.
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

let hiddenNow = false;

function setHidden(value) {
	hiddenNow = value;
	document.dispatchEvent(new Event('visibilitychange'));
}

describe('attendance polling', () => {
	beforeEach(() => {
		vi.useFakeTimers();
		hiddenNow = false;
		Object.defineProperty(document, 'hidden', { configurable: true, get: () => hiddenNow });
	});

	afterEach(() => {
		vi.useRealTimers();
		delete window.fetch;
	});

	it('runs the projection for the count only, pauses it while hidden and stops it when check-in closes', async () => {
		document.body.innerHTML =
			'<main class="ffc-attendance-stage"><div class="ffc-attendance-qr"><svg></svg></div>' +
			'<strong class="ffc-attendance-present">0</strong><progress class="ffc-attendance-timer" max="60" value="30"></progress></main>';
		window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: true, strings: { closed: 'Closed.' } };
		let open = true;
		window.fetch = vi.fn(() => respond({ present: 3, total: 9, open: open, qr: '<svg></svg>', seconds_remaining: 60, rotation: 60 }));
		loadScript('assets/js/ffc-audience-attendance.js');

		// The count poll, asked without the list.
		vi.advanceTimersByTime(10000);
		await flush();
		const counted = window.fetch.mock.calls.find((call) => !call[1].body.has('qr'));
		expect(counted[1].body.get('count')).toBe('1');
		expect(window.fetch.mock.calls.every((call) => '1' === call[1].body.get('count'))).toBe(true);

		// Hidden: no poll at all, the code's boundary included.
		window.fetch.mockClear();
		setHidden(true);
		vi.advanceTimersByTime(90000);
		await flush();
		expect(window.fetch).not.toHaveBeenCalled();

		// Shown again: one poll, for a fresh code, since the boundary passed.
		setHidden(false);
		await flush();
		expect(window.fetch).toHaveBeenCalledTimes(1);
		expect(window.fetch.mock.calls[0][1].body.get('qr')).toBe('1');

		// An answer says check-in closed: nothing polls after it.
		open = false;
		vi.advanceTimersByTime(10000);
		await flush();
		expect(document.querySelector('.ffc-attendance-qr').textContent).toBe('Closed.');
		window.fetch.mockClear();
		vi.advanceTimersByTime(300000);
		setHidden(true);
		setHidden(false);
		await flush();
		expect(window.fetch).not.toHaveBeenCalled();
	});
});

describe('attendance screen polling', () => {
	beforeEach(() => {
		vi.useFakeTimers();
	});

	afterEach(() => {
		vi.useRealTimers();
		delete window.fetch;
	});

	it('asks for the list, skips its turn while hidden and refreshes once when shown', async () => {
		// The projection's copy above stopped for good, so only this copy polls.
		hiddenNow = false;
		document.body.innerHTML = '<div class="ffc-attendance-participants"><strong class="ffc-attendance-present">0</strong><table></table></div>';
		window.ffcAttendance = { ajaxUrl: '/ajax', action: 'a', nonce: 'n', bookingId: 5, date: '2027-03-01', projection: false, strings: {} };
		window.fetch = vi.fn(() => respond({ present: 1, total: 1, open: true, rows: [] }));
		loadScript('assets/js/ffc-audience-attendance.js');

		vi.advanceTimersByTime(10000);
		await flush();
		expect(window.fetch).toHaveBeenCalledTimes(1);
		expect(window.fetch.mock.calls[0][1].body.has('count')).toBe(false);

		setHidden(true);
		vi.advanceTimersByTime(60000);
		await flush();
		expect(window.fetch).toHaveBeenCalledTimes(1);

		setHidden(false);
		await flush();
		expect(window.fetch).toHaveBeenCalledTimes(2);
		expect(document.querySelector('.ffc-attendance-present').textContent).toBe('1');
	});
});
