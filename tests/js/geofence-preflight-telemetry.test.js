// 6.6.4 follow-up (#361 Sprint 2) — pre-flight bail telemetry.
//
// When the cookie / GPS-denied / GPS-prompt banner renders, the
// client fires a fire-and-forget AJAX ping (ffc_log_preflight_bail)
// so an ActivityLog row gets written server-side. Admin visibility
// into the volume of UX walls is the goal.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

beforeAll(() => {
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-preflight.js');
	loadScript('assets/js/ffc-geofence-frontend.js');
	loadScript('assets/js/ffc-geofence-datetime.js');
	loadScript('assets/js/ffc-geofence-gps.js');
	loadScript('assets/js/ffc-geofence-permission.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
	window.ffcGeofenceConfig = undefined;
	window.$.fx.off = true;
	window.ffcAjax = {
		ajax_url: '/wp-admin/admin-ajax.php',
		nonce: 'test-nonce',
		strings: {},
	};
	Object.defineProperty(navigator, 'userAgent', {
		configurable: true,
		value: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
	});
	Object.defineProperty(navigator, 'cookieEnabled', { configurable: true, value: true });
	delete window.location;
	window.location = { protocol: 'https:', hostname: 'example.org' };
});

afterEach(() => {
	vi.restoreAllMocks();
	Object.defineProperty(navigator, 'permissions', { configurable: true, value: undefined });
});

function setupForm(formId, geoConfig) {
	document.body.innerHTML =
		'<div id="ffc-form-' + formId + '" class="ffc-form-wrapper">' +
		'<form class="ffc-submission-form"></form>' +
		'</div>';
	window.ffcGeofenceConfig = {
		[formId]: {
			adminBypass: false,
			datetime: { enabled: false },
			geo: geoConfig || { enabled: false },
		},
		_global: {
			debug: false,
			strings: {
				cookieBlockedTitle: 'Cookies blocked',
				cookieBlockedBody: 'body',
				cookieBlockedHowDesktop: 'how',
				cookieTryAnyway: 'Try',
				gpsDeniedTitle: 'GPS denied',
				gpsDeniedBody: 'body',
				gpsDeniedHowDesktop: 'how',
				gpsTryAnyway: 'Try',
				gpsPromptTitle: 'GPS prompt',
				gpsPromptBody: 'body',
				gpsPromptContinue: 'Continue',
			},
		},
	};
}

function spyOnFFCRequest() {
	const spy = vi.fn(() => Promise.resolve({}));
	window.FFC.request = spy;
	return spy;
}

describe('telemetry ping on banner render (#361)', () => {
	it('cookie banner fires ffc_log_preflight_bail with reason=cookies', () => {
		Object.defineProperty(navigator, 'cookieEnabled', { configurable: true, value: false });
		setupForm(42);
		const spy = spyOnFFCRequest();

		window.FFC.Geofence.init();

		expect(spy).toHaveBeenCalledWith('ffc_log_preflight_bail', {
			type: 'form',
			id: 42,
			reason: 'cookies',
		});
	});

	it('GPS denied banner fires ffc_log_preflight_bail with reason=gps_denied', async () => {
		Object.defineProperty(navigator, 'permissions', {
			configurable: true,
			value: { query: () => Promise.resolve({ state: 'denied' }) },
		});
		// A real block: the read that confirms a "denied" (#2048) is refused.
		Object.defineProperty(navigator, 'geolocation', {
			configurable: true,
			value: { getCurrentPosition: vi.fn((success, error) => error({ code: 1 })) },
		});
		setupForm(42, { enabled: true, gpsEnabled: true });
		const spy = spyOnFFCRequest();

		window.FFC.Geofence.init();
		for (let i = 0; i < 6; i++) {
			await Promise.resolve();
		}

		const denied = spy.mock.calls.find(c => c[1] && c[1].reason === 'gps_denied');
		expect(denied).toBeDefined();
		expect(denied[1].type).toBe('form');
		expect(denied[1].id).toBe(42);
	});

	it('GPS prompt banner fires ffc_log_preflight_bail with reason=gps_prompt', async () => {
		Object.defineProperty(navigator, 'permissions', {
			configurable: true,
			value: { query: () => Promise.resolve({ state: 'prompt' }) },
		});
		Object.defineProperty(navigator, 'geolocation', {
			configurable: true,
			value: { getCurrentPosition: vi.fn() },
		});
		setupForm(42, { enabled: true, gpsEnabled: true });
		const spy = spyOnFFCRequest();

		window.FFC.Geofence.init();
		await Promise.resolve();
		await Promise.resolve();

		const prompt = spy.mock.calls.find(c => c[1] && c[1].reason === 'gps_prompt');
		expect(prompt).toBeDefined();
	});

	it('happy path (no banner) does NOT fire any telemetry ping', async () => {
		// All gates pass: cookies OK, no datetime gate, no geo gate.
		setupForm(42);
		const spy = spyOnFFCRequest();

		window.FFC.Geofence.init();
		await Promise.resolve();

		const calls = spy.mock.calls.filter(c => c[0] === 'ffc_log_preflight_bail');
		expect(calls).toHaveLength(0);
	});

	it('swallows errors when FFC.request rejects (fire-and-forget contract)', () => {
		Object.defineProperty(navigator, 'cookieEnabled', { configurable: true, value: false });
		setupForm(42);
		// FFC.request rejects.
		window.FFC.request = vi.fn(() => Promise.reject(new Error('network')));

		// Should not throw.
		expect(() => window.FFC.Geofence.init()).not.toThrow();
	});

	it('does not ping when the wrapper id has no parseable form id', () => {
		const spy = spyOnFFCRequest();
		// Wrapper whose id strips to an empty/NaN form id → early return.
		document.body.innerHTML = '<div id="ffc-form-" class="ffc-form-wrapper"></div>';
		const $wrap = window.$('#ffc-form-');

		window.FFC.Preflight.log($wrap, 'cookies');

		expect(spy).not.toHaveBeenCalled();
	});
});

describe('telemetry names what the visitor was reaching (#2040)', () => {
	it('sends the context\'s own type and id', () => {
		const spy = spyOnFFCRequest();
		window.FFC.Preflight.log({ wrapper: window.$('<div>'), telemetry: { type: 'csv_download', id: '15' } }, 'browser_inapp');

		expect(spy).toHaveBeenCalledWith('ffc_log_preflight_bail', { type: 'csv_download', id: 15, reason: 'browser_inapp' });
	});

	it('reads a certificate form from the context\'s wrapper', () => {
		setupForm(9);
		const spy = spyOnFFCRequest();
		window.FFC.Preflight.log({ wrapper: window.$('#ffc-form-9') }, 'secure');

		expect(spy).toHaveBeenCalledWith('ffc_log_preflight_bail', { type: 'form', id: 9, reason: 'secure' });
	});

	it('sends nothing when it cannot tell what the visitor was reaching', () => {
		const spy = spyOnFFCRequest();
		window.FFC.Preflight.log({ wrapper: window.$('<div id="x">') }, 'secure');
		window.FFC.Preflight.log({ wrapper: window.$('<div>'), telemetry: { type: 'booking', id: 0 } }, 'secure');

		expect(spy).not.toHaveBeenCalled();
	});
});
