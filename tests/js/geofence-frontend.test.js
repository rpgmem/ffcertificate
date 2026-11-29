// Unit tests for the pure helpers on `window.FFC.Geofence` defined in
// `assets/js/ffc-geofence-frontend.js`:
//   - validateDateTime(config) → { valid, message, phase? }
//   - pickHideMode(datetimeConfig, phase) → 'hide' | 'message' | 'title_message'
//
// Added as part of #161 S2 to cover the phase-aware datetime logic shipped
// in #160. Loaded once via beforeAll — the IIFE registers the global.
import { describe, it, expect, beforeAll, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

beforeAll(() => {
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-preflight.js');
	loadScript('assets/js/ffc-geofence-frontend.js');
	loadScript('assets/js/ffc-geofence-datetime.js');
	loadScript('assets/js/ffc-geofence-gps.js');
	loadScript('assets/js/ffc-geofence-permission.js');
});

// 6.7.3 — Always restore the real clock after any test that opts into
// fake timers, so a subsequent test doesn't inherit a frozen `Date.now()`.
afterEach(() => {
	vi.useRealTimers();
});

// ----------------------------------------------------------------------
// pickHideMode — phase → hideMode<Phase> mapping
// ----------------------------------------------------------------------

describe('FFC.Geofence.pickHideMode', () => {
	const config = {
		hideModeBefore: 'hide',
		hideModeDuring: 'message',
		hideModeAfter: 'title_message',
	};

	it('returns the "before" mode for phase=before', () => {
		expect(window.FFC.Geofence.pickHideMode(config, 'before')).toBe('hide');
	});

	it('returns the "during" mode for phase=during', () => {
		expect(window.FFC.Geofence.pickHideMode(config, 'during')).toBe('message');
	});

	it('returns the "after" mode for phase=after', () => {
		expect(window.FFC.Geofence.pickHideMode(config, 'after')).toBe('title_message');
	});

	it('falls back to hideModeBefore when phase is unknown', () => {
		expect(window.FFC.Geofence.pickHideMode(config, 'sideways')).toBe('hide');
		expect(window.FFC.Geofence.pickHideMode(config, undefined)).toBe('hide');
	});

	it("defaults to 'message' when the requested phase mode is missing", () => {
		expect(window.FFC.Geofence.pickHideMode({}, 'after')).toBe('message');
	});
});

// ----------------------------------------------------------------------
// validateDateTime — phase-tagged failure branches
// ----------------------------------------------------------------------

describe('FFC.Geofence.validateDateTime', () => {
	it('returns valid when no restrictions are configured', () => {
		const result = window.FFC.Geofence.validateDateTime({});
		expect(result.valid).toBe(true);
		expect(result.phase).toBeUndefined();
	});

	it('returns valid when the current moment falls inside the daily window', () => {
		// dateStart = epoch start, dateEnd = far future; time window covers all
		// reasonable execution time. Using a very wide range avoids flakiness
		// from the CI clock.
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2000-01-01',
			dateEnd: '2999-12-31',
			timeMode: 'daily',
		});
		expect(result.valid).toBe(true);
	});

	it('flags phase=before when the current date is before dateStart (daily)', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2999-01-01',
			timeMode: 'daily',
		});
		expect(result.valid).toBe(false);
		expect(result.phase).toBe('before');
	});

	it('flags phase=after when the current date is after dateEnd (daily)', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateEnd: '2000-12-31',
			timeMode: 'daily',
		});
		expect(result.valid).toBe(false);
		expect(result.phase).toBe('after');
	});

	it('flags phase=during when inside dates but outside the daily slot', () => {
		// 6.7.3 — Lock the clock at midday UTC. Pre-6.7.3 the test depended
		// on the real wall-clock landing OUTSIDE the 00:00–00:01 window;
		// the <0.07%/run window where a CI runner started inside the first
		// minute of the day caused a real flake (#382 hit it on 2026-05-23
		// at 00:00:44 UTC). Fake timers eliminate the window entirely with
		// no production-code change.
		vi.useFakeTimers();
		vi.setSystemTime(new Date('2026-05-23T12:00:00Z'));

		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2000-01-01',
			dateEnd: '2999-12-31',
			timeStart: '00:00',
			timeEnd: '00:01',
			timeMode: 'daily',
		});
		expect(result.valid).toBe(false);
		expect(result.phase).toBe('during');
	});

	it('flags phase=before for span mode when before the composed datetime', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2999-01-01',
			dateEnd: '2999-01-02',
			timeStart: '22:00',
			timeEnd: '06:00',
			timeMode: 'span',
		});
		expect(result.valid).toBe(false);
		expect(result.phase).toBe('before');
	});

	it('flags phase=after for span mode when past the composed datetime', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2000-01-01',
			dateEnd: '2000-01-02',
			timeStart: '22:00',
			timeEnd: '06:00',
			timeMode: 'span',
		});
		expect(result.valid).toBe(false);
		expect(result.phase).toBe('after');
	});

	it('returns valid when currently within the composed span', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2000-01-01',
			dateEnd: '2999-01-02',
			timeStart: '00:00',
			timeEnd: '23:59',
			timeMode: 'span',
		});
		expect(result.valid).toBe(true);
		expect(result.message).toBe('');
	});

	it('uses the custom message when provided on a failed validation', () => {
		const result = window.FFC.Geofence.validateDateTime({
			dateStart: '2999-01-01',
			message: 'Custom not-yet message',
			timeMode: 'daily',
		});
		expect(result.message).toBe('Custom not-yet message');
	});
});

// ----------------------------------------------------------------------
// #2241 — one message per moment
// ----------------------------------------------------------------------

describe('FFC.Geofence.validateDateTime — per-moment messages', () => {
	const messages = {
		before: 'Opens on 1 June.',
		after: 'Registration has closed.',
		during: 'Open daily from 8 to 17.',
	};
	const window2026 = {
		dateStart: '2026-06-01',
		dateEnd: '2026-06-30',
		timeStart: '08:00',
		timeEnd: '17:00',
		timeMode: 'daily',
		messages,
	};

	it('shows the before-it-opens message before the start date', () => {
		vi.useFakeTimers();
		vi.setSystemTime(new Date(2026, 4, 1, 12, 0));
		const result = window.FFC.Geofence.validateDateTime(window2026);
		expect(result.phase).toBe('before');
		expect(result.message).toBe(messages.before);
	});

	it('shows the after-it-closes message after the end date', () => {
		vi.useFakeTimers();
		vi.setSystemTime(new Date(2026, 6, 1, 12, 0));
		const result = window.FFC.Geofence.validateDateTime(window2026);
		expect(result.phase).toBe('after');
		expect(result.message).toBe(messages.after);
	});

	it('shows the outside-the-hours message outside the daily slot', () => {
		vi.useFakeTimers();
		vi.setSystemTime(new Date(2026, 5, 15, 20, 0));
		const result = window.FFC.Geofence.validateDateTime(window2026);
		expect(result.phase).toBe('during');
		expect(result.message).toBe(messages.during);
	});

	it('falls back to the single message, then the default', () => {
		const single = window.FFC.Geofence.phaseMessage({ message: 'Not available now.' }, 'after', 'formNoLongerAvailable', 'Default.');
		const none = window.FFC.Geofence.phaseMessage({}, 'after', 'formNoLongerAvailable', 'Default.');
		expect(single).toBe('Not available now.');
		expect(none).toBe('Default.');
	});
});
