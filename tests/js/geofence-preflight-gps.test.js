// 6.6.4 Sprint 3 — GPS Permissions API pre-check.
//
// Wraps the existing validateGeolocation getCurrentPosition call with
// a `navigator.permissions.query({name: 'geolocation'})` that handles
// granted / prompt / denied states BEFORE the native prompt fires.
// iOS Safari <16 falls through to the existing native flow.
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
	Object.defineProperty(navigator, 'userAgent', {
		configurable: true,
		value: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
	});
	Object.defineProperty(navigator, 'cookieEnabled', { configurable: true, value: true });
	// HTTPS expected for validateGeolocation.
	delete window.location;
	window.location = { protocol: 'https:', hostname: 'example.org' };
	// Default: geolocation API present (we never reach it in pre-check tests).
	Object.defineProperty(navigator, 'geolocation', {
		configurable: true,
		value: { getCurrentPosition: vi.fn() },
	});
});

afterEach(() => {
	vi.restoreAllMocks();
	// Don't leak permissions stub.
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
			geo: { enabled: true, gpsEnabled: true, ...geoConfig },
		},
		_global: {
			debug: false,
			strings: {
				gpsDeniedTitle: 'Location blocked',
				gpsDeniedBody: 'Browser blocked location.',
				gpsDeniedHowIos: 'iOS instructions',
				gpsDeniedHowAndroid: 'Android instructions',
				gpsDeniedHowDesktop: 'Desktop instructions',
				gpsDeniedHowAndroidApp: 'Android app instructions',
				gpsTryAnyway: 'Try anyway',
				gpsPromptTitle: 'We need your location',
				gpsPromptBody: 'After you tap Continue, the browser will ask.',
				gpsPromptContinue: 'Continue',
			},
		},
	};
}

// The read that confirms a "denied" (#2048) asks for any cached position.
const isConfirmRead = (options) => Boolean(options) && options.maximumAge === Infinity;

/**
 * A device whose block is real: the confirming read is refused at once, as
 * a browser does for a site it blocks. Every other read is left pending.
 */
function stubRealBlock() {
	Object.defineProperty(navigator, 'geolocation', {
		configurable: true,
		value: {
			getCurrentPosition: vi.fn((success, error, options) => {
				if (isConfirmRead(options)) {
					error({ code: 1 });
				}
			}),
		},
	});
}

const settle = async () => {
	for (let i = 0; i < 6; i++) {
		await Promise.resolve();
	}
};

/** Calls of getCurrentPosition other than the confirming read. */
const nativeReads = () => navigator.geolocation.getCurrentPosition.mock.calls.filter((call) => !isConfirmRead(call[2]));

function stubPermissions(state, { rejects = false } = {}) {
	if ('denied' === state) {
		stubRealBlock();
	}
	const status = { state, onchange: null };
	Object.defineProperty(navigator, 'permissions', {
		configurable: true,
		value: {
			query: vi.fn(() => rejects
				? Promise.reject(new TypeError('Unknown'))
				: Promise.resolve(status)),
		},
	});
	return status;
}

describe('GPS Permissions API pre-check', () => {
	it('granted state: skips banner, falls through to native flow', async () => {
		stubPermissions('granted');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		// validateGeolocation continued — form is now in loading state.
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
	});

	it('denied state: paints the "Location blocked" banner with instructions, native flow NOT called', async () => {
		stubPermissions('denied');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		const banner = document.querySelector('[data-ffc-notice="preflight-gps"]');
		expect(banner).not.toBeNull();
		expect(banner.getAttribute('role')).toBe('alert');
		expect(banner.querySelector('.ffc-notice-title').textContent).toBe('Location blocked');
		expect(banner.querySelector('.ffc-notice-text + .ffc-notice-text').textContent).toBe('Desktop instructions');
		// Only the confirming read ran; the native flow did not.
		expect(nativeReads()).toHaveLength(0);
	});

	// The installed app has no address bar (#2954): its own how-to, and the
	// browser's where the app has none.
	it('denied in the installed app: names the app\'s settings, falling back to the browser\'s', async () => {
		Object.defineProperty(navigator, 'userAgent', { configurable: true, value: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/129 Mobile Safari/537.36' });
		const matchMedia = window.matchMedia;
		window.matchMedia = (query) => ({ matches: '(display-mode: standalone)' === query });
		try {
			stubPermissions('denied');
			setupForm(7);
			window.FFC.Geofence.init();
			await settle();
			const how = () => document.querySelector('[data-ffc-notice="preflight-gps"] .ffc-notice-text + .ffc-notice-text').textContent;
			expect(how()).toBe('Android app instructions');

			delete window.ffcGeofenceConfig._global.strings.gpsDeniedHowAndroidApp;
			window.FFC.Geofence.handleGpsDeniedBanner(window.$('#ffc-form-7'), {});
			expect(how()).toBe('Android instructions');
		} finally {
			window.matchMedia = matchMedia;
		}
	});

	it('denied → "Try anyway" re-enters the native flow (preflight skipped)', async () => {
		stubPermissions('denied');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).not.toBeNull();
		window.$('.ffc-preflight-try-anyway').trigger('click');

		// Banner gone and validateGeolocation re-entered → loading state.
		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		expect(
			document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')
		).toBe(true);
	});

	it('denied state on iOS UA: surfaces iOS-specific instructions', async () => {
		Object.defineProperty(navigator, 'userAgent', {
			configurable: true,
			value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
		});
		stubPermissions('denied');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('.ffc-notice-text + .ffc-notice-text').textContent).toBe('iOS instructions');
	});

	it('prompt state: paints the explainer banner with Continue button', async () => {
		stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		const banner = document.querySelector('[data-ffc-notice="preflight-gps"]');
		expect(banner).not.toBeNull();
		expect(banner.querySelector('.ffc-notice-title').textContent).toBe('We need your location');
		expect(banner.querySelector('.ffc-preflight-try-anyway').textContent).toBe('Continue');
		// Native prompt not yet fired.
		expect(navigator.geolocation.getCurrentPosition).not.toHaveBeenCalled();
	});

	it('prompt state: the explainer is a polite status, its button a neutral family button (#2339)', async () => {
		stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		const banner = document.querySelector('[data-ffc-notice="preflight-gps"]');
		expect(banner.getAttribute('role')).toBe('status');
		expect(banner.getAttribute('aria-live')).toBe('polite');
		const button = banner.querySelector('.ffc-preflight-try-anyway');
		expect(button.classList.contains('ffc-btn')).toBe(true);
		expect(button.classList.contains('ffc-btn-neutral')).toBe(true);
	});

	it('denied state: the warning still interrupts as an alert', async () => {
		stubPermissions('denied');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		const banner = document.querySelector('[data-ffc-notice="preflight-gps"]');
		expect(banner.getAttribute('role')).toBe('alert');
		expect(banner.getAttribute('aria-live')).toBe('assertive');
	});

	it('prompt → Continue: the focus does not fall to the page top, and the spinner is a status (#2339)', async () => {
		stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		document.querySelector('.ffc-preflight-try-anyway').focus();
		window.$('.ffc-preflight-try-anyway').trigger('click');

		expect(document.activeElement).not.toBe(document.body);
		expect(document.querySelector('.ffc-form-wrapper').contains(document.activeElement)).toBe(true);
		const loading = document.querySelector('.ffc-geofence-loading-msg');
		expect(loading.getAttribute('role')).toBe('status');
		expect(loading.querySelector('.ffc-spinner').getAttribute('aria-hidden')).toBe('true');
	});

	it('prompt → Continue button click triggers the native flow', async () => {
		stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		window.$('.ffc-preflight-try-anyway').trigger('click');

		// Banner removed.
		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		// validateGeolocation re-entered with preflightDone=true → flow advanced.
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
	});

	it('iOS Safari <16 (permissions.query rejects): falls through silently to native flow', async () => {
		stubPermissions('denied', { rejects: true });
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
	});

	it('no Permissions API at all: falls through silently to native flow', async () => {
		Object.defineProperty(navigator, 'permissions', { configurable: true, value: undefined });
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
	});

	it('PermissionStatus.onchange to granted: removes banner and continues', async () => {
		const status = stubPermissions('denied');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).not.toBeNull();
		expect(typeof status.onchange).toBe('function');

		// User goes to Settings, grants location, comes back.
		status.state = 'granted';
		status.onchange();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
	});

	it('PermissionStatus.onchange after "Continue" does not run the check twice', async () => {
		const status = stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		// The visitor clicks "Continue": the banner goes and the check runs.
		document.querySelector('[data-ffc-notice="preflight-gps"] .ffc-preflight-try-anyway').click();
		expect(nativeReads()).toHaveLength(1);

		// Allowing the browser prompt is the change that fires onchange.
		status.state = 'granted';
		status.onchange();

		expect(nativeReads()).toHaveLength(1);
	});

	it('a recheck while the prompt banner waits leaves one banner', async () => {
		stubPermissions('prompt');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();
		expect(document.querySelectorAll('[data-ffc-notice^="preflight"]')).toHaveLength(1);

		// The cached-page fragment refresh rechecks every form (#1668).
		window.FFC.Geofence.recheck();
		await settle();

		expect(document.querySelectorAll('[data-ffc-notice^="preflight"]')).toHaveLength(1);
	});

	it('a block shown twice leaves one message', () => {
		setupForm(7);
		const $w = window.$('#ffc-form-7');

		window.FFC.Geofence.handleBlocked($w, 'message', 'Outside the area.');
		window.FFC.Geofence.handleBlocked($w, 'message', 'Outside the area.');

		expect($w.find('[data-ffc-notice="geofence-blocked"]')).toHaveLength(1);
	});

	// A cached page refreshes its fragments and calls recheck() while the
	// first permission query is still pending; both queries answered and
	// each drew a banner, so the visitor saw "Location blocked" twice.
	it.each(['denied', 'prompt'])('a recheck while the query is pending draws one %s banner, not two', async (state) => {
		if ('denied' === state) {
			stubRealBlock();
		}
		const status = { state, onchange: null };
		let release;
		const pending = new Promise((resolve) => { release = resolve; });
		Object.defineProperty(navigator, 'permissions', {
			configurable: true,
			value: { query: vi.fn(() => pending) },
		});
		setupForm(7);
		window.FFC.Geofence.init();
		window.FFC.Geofence.recheck();
		release(status);
		await pending;
		await settle();

		expect(navigator.permissions.query).toHaveBeenCalledTimes(2);
		expect(document.querySelectorAll('[data-ffc-notice="preflight-gps"]').length).toBe(1);
	});
});

// Opera for Android answers "denied" to the Permissions API while it hands
// the position to getCurrentPosition (#2048): the confirming read decides.
describe('a "denied" that the device contradicts (#2048)', () => {
	function stubDevice(answer) {
		Object.defineProperty(navigator, 'geolocation', {
			configurable: true,
			value: {
				getCurrentPosition: vi.fn((success, error, options) => {
					if (!isConfirmRead(options)) {
						return;
					}
					if ('position' === answer) {
						success({ coords: { latitude: -23.55, longitude: -46.63, accuracy: 20 } });
					} else {
						error({ code: 'timeout' === answer ? 3 : 2 });
					}
				}),
			},
		});
		Object.defineProperty(navigator, 'permissions', {
			configurable: true,
			value: { query: vi.fn(() => Promise.resolve({ state: 'denied', onchange: null })) },
		});
	}

	it('a position read means granted: no banner, the check goes on', async () => {
		stubDevice('position');
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		expect(document.querySelector('[data-ffc-notice="preflight-gps"]')).toBeNull();
		expect(document.querySelector('.ffc-form-wrapper').classList.contains('ffc-geofence-loading')).toBe(true);
		expect(nativeReads()).toHaveLength(1);
	});

	it.each(['timeout', 'unavailable'])('a %s says nothing about the permission: the explainer, not the block', async (answer) => {
		stubDevice(answer);
		setupForm(7);
		window.FFC.Geofence.init();
		await settle();

		const banner = document.querySelector('[data-ffc-notice="preflight-gps"]');
		expect(banner).not.toBeNull();
		expect(banner.querySelector('.ffc-notice-title').textContent).toBe('We need your location');
		expect(nativeReads()).toHaveLength(0);
	});
});
