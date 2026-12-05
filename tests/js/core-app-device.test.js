// Inside the app, the device check and the copy buttons reach the phone
// through Site PWA's helpers (#3175); outside it, nothing changes. The app's
// helpers are faked here with the contract's shapes: an async helper
// resolves { ok, value } or { ok: false, error }.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const flush = () => new Promise((r) => setTimeout(r, 10));
const define = (target, name, value) => Object.defineProperty(target, name, { value, configurable: true });

function fakeApp(over = {}) {
	return Object.assign({
		api: 1,
		supports: vi.fn(() => true),
		copy: vi.fn(() => Promise.resolve({ ok: true, value: null })),
		locate: vi.fn(() => Promise.resolve({ ok: true, value: { latitude: 1, longitude: 2, accuracy: 12, at: 0 } })),
	}, over);
}

beforeAll(() => {
	loadScript('assets/js/ffc-core.js');
	if (window.FFC) { delete window.FFC.Preflight; }
	loadScript('assets/js/ffc-preflight.js');
});

afterEach(() => {
	delete window.SitePwa;
});

describe('FFC.appDevice()', () => {
	it('is null outside the app', () => {
		expect(window.FFC.appDevice()).toBeNull();
	});

	it('is the app\'s helpers when they speak the contract', () => {
		window.SitePwa = fakeApp();
		expect(window.FFC.appDevice()).toBe(window.SitePwa);
	});

	it('is null for a version below 1 or without supports()', () => {
		window.SitePwa = fakeApp({ api: 0 });
		expect(window.FFC.appDevice()).toBeNull();
		window.SitePwa = { api: 1 };
		expect(window.FFC.appDevice()).toBeNull();
	});
});

describe('FFC.copyText()', () => {
	it('copies through the app inside it, with no notice of its own', async () => {
		const writeText = vi.fn().mockResolvedValue();
		define(window.navigator, 'clipboard', { writeText });
		window.SitePwa = fakeApp();
		await expect(window.FFC.copyText('abc')).resolves.toBe(true);
		expect(window.SitePwa.copy).toHaveBeenCalledWith('abc', { notice: false });
		expect(writeText).not.toHaveBeenCalled();
	});

	it('answers false when the app could not copy, or threw', async () => {
		window.SitePwa = fakeApp({ copy: () => Promise.resolve({ ok: false, error: 'failed' }) });
		await expect(window.FFC.copyText('abc')).resolves.toBe(false);
		window.SitePwa = fakeApp({ copy: () => Promise.reject(new Error('x')) });
		await expect(window.FFC.copyText('abc')).resolves.toBe(false);
	});

	it('uses the browser\'s clipboard where the app cannot copy', async () => {
		const writeText = vi.fn().mockResolvedValue();
		define(window.navigator, 'clipboard', { writeText });
		window.SitePwa = fakeApp({ supports: (name) => name !== 'copy' });
		await expect(window.FFC.copyText(42)).resolves.toBe(true);
		expect(writeText).toHaveBeenCalledWith('42');
		expect(window.SitePwa.copy).not.toHaveBeenCalled();
	});

	it('falls back to a selection when the clipboard refuses, and removes it', async () => {
		define(window.navigator, 'clipboard', { writeText: () => Promise.reject(new Error('no')) });
		document.execCommand = vi.fn(() => true);
		await expect(window.FFC.copyText('abc')).resolves.toBe(true);
		expect(document.execCommand).toHaveBeenCalledWith('copy');
		expect(document.querySelector('textarea')).toBeNull();
	});
});

describe('the device check inside the app', () => {
	function page() {
		document.body.innerHTML =
			'<div class="ffc-shortcode ffc-device-check"><ul>' +
			['secure', 'browser', 'mode', 'cookies', 'location', 'pdf'].map((k) => '<li class="ffc-device-check-row is-info" data-ffc-check="' + k + '"><span class="ffc-device-check-label">' + k + '</span><span class="ffc-device-check-result">…</span></li>').join('') +
			'</ul><button class="ffc-btn ffc-device-check-locate"><span class="ffc-btn-label">Locate</span></button>' +
			'<button class="ffc-btn ffc-device-check-copy"><span class="ffc-btn-label">Copy</span></button></div>';
	}

	function row() {
		const el = document.querySelector('[data-ffc-check="location"]');
		return {
			state: ['ok', 'warn', 'fail', 'info'].find((s) => el.classList.contains('is-' + s)),
			text: el.querySelector('.ffc-device-check-result').textContent,
			todo: el.hasAttribute('data-ffc-todo'),
		};
	}

	async function open(app) {
		define(window.navigator, 'permissions', { query: () => Promise.resolve({ state: 'granted' }) });
		const getCurrentPosition = vi.fn();
		define(window.navigator, 'geolocation', { getCurrentPosition });
		window.SitePwa = app;
		page();
		loadScript('assets/js/ffc-device-check.js');
		await flush();
		document.querySelector('.ffc-device-check-locate').click();
		await flush();
		return getCurrentPosition;
	}

	beforeEach(() => {
		window.ffcDeviceCheck = { strings: { helpLocationAppSwitch: 'Turn on Location in Preferences.' }, geo: { reference: 50, weakShare: 0.5, tolerance: 1.5 } };
	});

	it('reads the location through the app, as precise and fresh as the browser branch', async () => {
		const app = fakeApp();
		const browser = await open(app);
		expect(app.locate).toHaveBeenCalledWith({ accuracy: 'high', timeout: 15000, maxAge: 0, notice: false });
		expect(browser).not.toHaveBeenCalled();
		expect(row().state).toBe('ok');
		expect(row().todo).toBe(false);
	});

	it('points at the app\'s Location switch on a refusal', async () => {
		await open(fakeApp({ locate: () => Promise.resolve({ ok: false, error: 'denied' }) }));
		expect(row().state).toBe('fail');
		expect(document.querySelector('[data-ffc-check="location"]').textContent).toContain('Turn on Location in Preferences.');
	});

	it('keeps the step owed when the person closes the app\'s explanation', async () => {
		await open(fakeApp({ locate: () => Promise.resolve({ ok: false, error: 'cancelled' }) }));
		expect(row().todo).toBe(true);
		expect(row().text).toContain('precision not tested yet');
	});

	it('says the reading failed on any other answer, a missing accuracy included', async () => {
		await open(fakeApp({ locate: () => Promise.resolve({ ok: false, error: 'failed' }) }));
		expect(row().state).toBe('fail');
		await open(fakeApp({ locate: () => Promise.resolve({ ok: true, value: { latitude: 1, longitude: 2, accuracy: null } }) }));
		expect(row().state).toBe('fail');
	});

	it('says the device cannot locate when the app cannot', async () => {
		await open(fakeApp({ supports: (name) => name !== 'locate' }));
		expect(row().state).toBe('fail');
		expect(row().todo).toBe(false);
	});

	it('copies the results through the app', async () => {
		const app = fakeApp();
		await open(app);
		document.querySelector('.ffc-device-check-copy').click();
		await flush();
		expect(app.copy).toHaveBeenCalledWith(expect.stringContaining('location: '), { notice: false });
		expect(document.querySelector('.ffc-device-check-copy .ffc-btn-label').textContent).toBe('Copied');
	});
});
