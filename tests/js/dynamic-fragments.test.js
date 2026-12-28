// Tests for `assets/js/ffc-dynamic-fragments.js`.
//
// The script is a pure IIFE that:
//   1. Bails early if the page has none of the FFC interactive elements
//      (`.ffc-security-container`, `.ffc-verification-form`, etc.).
//   2. Bails if it can't find an ajax URL via `ffcDynamic` / `ffcAjax`
//      / `ffcCalendar`.
//   3. Otherwise fires an XHR to `ffc_get_dynamic_fragments` and patches
//      the DOM with a fresh honeypot stamp, nonces, user data and geofence
//      config. The ALTCHA widget fetches its own challenge (#3304).
//
// Sprint F of #170.
import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

// Stash the original XMLHttpRequest so tests can restore it.
const RealXHR = window.XMLHttpRequest;

class MockXHR {
	constructor() {
		MockXHR.lastInstance = this;
		this.status = 200;
		this.responseText = '{}';
		this.requestHeaders = {};
		this.payload = '';
	}
	open(method, url) { this.method = method; this.url = url; }
	setRequestHeader(k, v) { this.requestHeaders[k] = v; }
	send(payload) { this.payload = payload; MockXHR.sendCount++; }
	// Test helper — triggers the onload handler with the canned response.
	deliver(responseObj, status = 200) {
		this.status = status;
		this.responseText = JSON.stringify(responseObj);
		if (typeof this.onload === 'function') this.onload();
	}
}
MockXHR.sendCount = 0;
MockXHR.lastInstance = null;

function installXHRMock() {
	MockXHR.sendCount = 0;
	MockXHR.lastInstance = null;
	window.XMLHttpRequest = MockXHR;
}

beforeEach(() => {
	document.body.innerHTML = '';
	window.XMLHttpRequest = RealXHR;
	window.ffcDynamic = undefined;
	window.ffcAjax = undefined;
	window.ffcCalendar = undefined;
	window.ffcGeofenceConfig = undefined;
});

describe('ffc-dynamic-fragments — early returns', () => {
	it('does nothing when no FFC element is on the page', () => {
		installXHRMock();
		document.body.innerHTML = '<div>nothing here</div>';
		window.ffcDynamic = { ajaxUrl: '/ajax' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.sendCount).toBe(0);
	});

	it('does nothing when no ajaxUrl source is configured', () => {
		installXHRMock();
		document.body.innerHTML = '<div class="ffc-security-container"></div>';
		// ffcDynamic / ffcAjax / ffcCalendar all undefined.
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.sendCount).toBe(0);
	});

	it('fires XHR when there is a security block + an ajaxUrl', () => {
		installXHRMock();
		document.body.innerHTML = '<div class="ffc-security-container"></div>';
		window.ffcDynamic = { ajaxUrl: '/wp-admin/admin-ajax.php' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.sendCount).toBe(1);
		expect(MockXHR.lastInstance.method).toBe('POST');
		expect(MockXHR.lastInstance.url).toBe('/wp-admin/admin-ajax.php');
		expect(MockXHR.lastInstance.payload).toContain('action=ffc_get_dynamic_fragments');
	});

	it('falls back to ffcAjax when ffcDynamic is missing', () => {
		installXHRMock();
		document.body.innerHTML = '<div class="ffc-form-container"></div>';
		window.ffcAjax = { ajax_url: '/fallback' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.lastInstance.url).toBe('/fallback');
	});

	it('posts one context per security block, which is not one per form', () => {
		// #1063. The server cannot derive this: the block rendered by
		// [ffc_self_scheduling] belongs to no form, so the page below is one
		// form id and two blocks. Each block names its own context (#2339),
		// in DOM order, so each challenge is bound to the form it sits in.
		installXHRMock();
		document.body.innerHTML = `
			<div class="ffc-form-wrapper" id="ffc-form-42">
				<div class="ffc-security-container" data-ffc-captcha-context="form:42"><altcha-widget></altcha-widget></div>
			</div>
			<div class="ffc-booking-form">
				<div class="ffc-security-container" data-ffc-captcha-context="booking"><altcha-widget></altcha-widget></div>
			</div>
		`;
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.lastInstance.payload).toContain('form_ids%5B%5D=42');
		expect(MockXHR.lastInstance.payload).toContain('contexts%5B%5D=form%3A42&contexts%5B%5D=booking');
		expect(MockXHR.lastInstance.payload).not.toContain('blocks=');
	});

	it('collects form_ids from ffc-form-* wrappers into the payload', () => {
		installXHRMock();
		document.body.innerHTML = `
			<div class="ffc-form-wrapper" id="ffc-form-42">
				<div class="ffc-security-container"></div>
			</div>
			<div class="ffc-form-wrapper" id="ffc-form-99"></div>
		`;
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.lastInstance.payload).toContain('form_ids%5B%5D=42');
		expect(MockXHR.lastInstance.payload).toContain('form_ids%5B%5D=99');
	});
});

describe('ffc-dynamic-fragments — applyFragments via XHR onload', () => {
	beforeEach(() => {
		installXHRMock();
	});

	function setupAndDeliver(html, response) {
		document.body.innerHTML = html;
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		MockXHR.lastInstance.deliver(response);
	}

	// The markup below mirrors what `SecurityService::render_security_fields()`
	// emits since #3304: the honeypot's stamp and the ALTCHA row inside the
	// provider-independent `.ffc-security-container`. The widget fetches its
	// own challenge, so the row carries no value of the server's to patch.
	function securityBlock(stamp) {
		return `<div class="ffc-security-container" data-ffc-captcha-context="form:7">
			<input type="hidden" name="ffc_hp_ts" value="${stamp}" />
			<div class="ffc-security-row ffc-altcha-row"><altcha-widget name="altcha"></altcha-widget></div>
		</div>`;
	}

	/** The block's markup, to compare before and after a delivery. */
	function blockHtml() {
		return document.querySelector('.ffc-altcha-row').outerHTML;
	}

	it('refreshes the honeypot stamp, adding it to a block cached without one', () => {
		// #2339: a cached page carries the render time of whenever it was
		// cached; every block takes the fresh stamp, and a block cached
		// before the stamp existed gets the field.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">
				${securityBlock('old')}
				<div class="ffc-security-container"></div>
			</div>`,
			{ success: true, data: { honeypot: '123.abc' } }
		);
		const stamps = document.querySelectorAll('.ffc-security-container input[name="ffc_hp_ts"]');
		expect(stamps.length).toBe(2);
		expect(stamps[0].value).toBe('123.abc');
		expect(stamps[1].value).toBe('123.abc');
	});

	it('leaves the widget alone: it fetches its own challenge (#3304)', () => {
		// Nothing in the cached HTML is stale, so there is nothing to patch,
		// whether the payload comes as the list or as the default.
		setupAndDeliver(`<div class="ffc-form-container">${securityBlock('old')}</div>`, { success: true, data: {} });
		const before = blockHtml();
		setupAndDeliver(
			`<div class="ffc-form-container">${securityBlock('old')}</div>`,
			{
				success: true,
				data: { captchas: [{ provider: 'altcha' }], captcha: { provider: 'altcha' } },
			}
		);
		expect(blockHtml()).toBe(before);
	});

	it('ignores a payload from an unrecognised provider', () => {
		// A provider the cached script does not know about must be left
		// alone: half-applying it would blank a challenge the visitor may
		// already have solved, which is worse than not refreshing at all.
		setupAndDeliver(`<div class="ffc-form-container">${securityBlock('old')}</div>`, { success: true, data: {} });
		const before = blockHtml();
		setupAndDeliver(
			`<div class="ffc-form-container">${securityBlock('old')}</div>`,
			{
				success: true,
				data: { captchas: [{ provider: 'some-future-thing', label: 'x', token: 'y' }] },
			}
		);
		expect(blockHtml()).toBe(before);
	});

	it('refreshes ffcGeofenceConfig and triggers FFC.Geofence.recheck()', () => {
		// Pre-existing geofence config + recheck spy.
		window.ffcGeofenceConfig = { 7: { datetime: { enabled: false } } };
		window.FFC = window.FFC || {};
		window.FFC.Geofence = { recheck: vi.fn() };

		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7"><div class="ffc-security-container"></div></div>`,
			{
				success: true,
				data: { geofence: { 7: { datetime: { enabled: true, dateStart: '2026-01-01' } } } },
			}
		);
		expect(window.ffcGeofenceConfig[7].datetime.enabled).toBe(true);
		expect(window.FFC.Geofence.recheck).toHaveBeenCalledOnce();
	});

	it('keeps a config the page pinned to an event place (#3233)', () => {
		window.ffcGeofenceConfig = { 7: { pinned: true, geo: { enabled: true } } };
		window.FFC = window.FFC || {};
		window.FFC.Geofence = { recheck: vi.fn() };

		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7"><div class="ffc-security-container"></div></div>`,
			{ success: true, data: { geofence: { 7: { geo: { enabled: false } } } } }
		);
		expect(window.ffcGeofenceConfig[7].pinned).toBe(true);
		expect(window.ffcGeofenceConfig[7].geo.enabled).toBe(true);
	});

	it('does nothing when response.success is false', () => {
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-9">${securityBlock('stale')}</div>`,
			{ success: false, data: { honeypot: 'fresh' } }
		);
		expect(document.querySelector('input[name="ffc_hp_ts"]').value).toBe('stale');
	});

	it('does nothing when xhr.status !== 200', () => {
		document.body.innerHTML = `<div class="ffc-form-wrapper" id="ffc-form-1">${securityBlock('stale')}</div>`;
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		MockXHR.lastInstance.deliver({ success: true, data: { honeypot: 'fresh' } }, 500);
		expect(document.querySelector('input[name="ffc_hp_ts"]').value).toBe('stale');
	});

	it('silently swallows JSON parse errors', () => {
		document.body.innerHTML = '<div class="ffc-form-container"><div class="ffc-security-container"></div></div>';
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		const xhr = MockXHR.lastInstance;
		xhr.responseText = 'not-json{';
		// Should not throw.
		expect(() => { if (typeof xhr.onload === 'function') xhr.onload(); }).not.toThrow();
	});

	describe('a request that fails (#2344)', () => {
		function boot() {
			window.FFC = window.FFC || {};
			window.FFC.Preflight = { ready: vi.fn() };
			document.body.innerHTML = `<div class="ffc-form-wrapper" id="ffc-form-1">${securityBlock('server')}</div>`;
			window.ffcDynamic = { ajaxUrl: '/x' };
			vi.useFakeTimers();
			installXHRMock();
			loadScript('assets/js/ffc-dynamic-fragments.js');
			return window.FFC.Preflight.ready;
		}
		afterEach(() => {
			vi.useRealTimers();
			if (window.FFC) { delete window.FFC.Preflight; }
		});

		it('sets a 5 s timeout on the request', () => {
			boot();
			expect(MockXHR.lastInstance.timeout).toBe(5000);
		});

		it('is retried once after 2 s, and a retry that works applies the values', () => {
			const ready = boot();
			MockXHR.lastInstance.deliver({}, 500);
			expect(MockXHR.sendCount).toBe(1);
			vi.advanceTimersByTime(1999);
			expect(MockXHR.sendCount).toBe(1);
			vi.advanceTimersByTime(1);
			expect(MockXHR.sendCount).toBe(2);
			expect(ready).not.toHaveBeenCalled();
			MockXHR.lastInstance.deliver({ success: true, data: { honeypot: 'fresh' } });
			expect(document.querySelector('input[name="ffc_hp_ts"]').value).toBe('fresh');
			expect(ready).toHaveBeenCalledWith('fragments');
		});

		it('after a second failure keeps the server-rendered values and lets the form go on', () => {
			const ready = boot();
			MockXHR.lastInstance.ontimeout();
			vi.advanceTimersByTime(2000);
			MockXHR.lastInstance.onerror();
			vi.advanceTimersByTime(10000);
			// Never a third request, and the watchdog is told to stand down.
			expect(MockXHR.sendCount).toBe(2);
			expect(ready).toHaveBeenCalledTimes(1);
			expect(ready).toHaveBeenCalledWith('fragments');
			expect(document.querySelector('input[name="ffc_hp_ts"]').value).toBe('server');
		});

		it('counts an unsuccessful answer and a broken body as failures too', () => {
			boot();
			MockXHR.lastInstance.deliver({ success: false });
			vi.advanceTimersByTime(2000);
			expect(MockXHR.sendCount).toBe(2);
			MockXHR.lastInstance.responseText = 'not-json{';
			MockXHR.lastInstance.onload();
			expect(window.FFC.Preflight.ready).toHaveBeenCalledTimes(1);
		});
	});

	it('refreshes the ffcAjax / ffcCalendar / ffcAudience nonces and hidden nonce fields', () => {
		window.ffcAjax = { ajax_url: '/x', nonce: 'frontend-stale' };
		window.ffcCalendar = { ajaxurl: '/x', nonce: 'ss-stale' };
		window.ffcAudience = { nonce: 'rest-stale', searchUsersNonce: 'su-stale' };

		setupAndDeliver(
			`<div class="ffc-form-container"><div class="ffc-security-container"></div></div>
			 <form id="ffc-self-scheduling-form"><input name="nonce" value="ss-field-stale" /></form>
			 <div class="ffc-public-csv-download"><input name="_ffc_pcd_nonce" value="pcd-stale" /></div>`,
			{
				success: true,
				data: {
					nonces: {
						ffc_frontend_nonce: 'frontend-fresh',
						ffc_self_scheduling_nonce: 'ss-fresh',
						ffc_public_csv_download: 'pcd-fresh',
						wp_rest: 'rest-fresh',
						ffc_search_users: 'su-fresh',
					},
				},
			}
		);

		expect(window.ffcAjax.nonce).toBe('frontend-fresh');
		expect(window.ffcCalendar.nonce).toBe('ss-fresh');
		expect(window.ffcAudience.nonce).toBe('rest-fresh');
		expect(window.ffcAudience.searchUsersNonce).toBe('su-fresh');
		expect(document.querySelector('#ffc-self-scheduling-form input[name="nonce"]').value).toBe('ss-fresh');
		expect(document.querySelector('.ffc-public-csv-download input[name="_ffc_pcd_nonce"]').value).toBe('pcd-fresh');

		delete window.ffcAudience;
	});

	it('pre-fills and locks the booking name/email fields', () => {
		setupAndDeliver(
			`<div class="ffc-booking-form"><div class="ffc-security-container"></div></div>
			 <input id="ffc-booking-name" />
			 <input id="ffc-booking-email" />`,
			{
				success: true,
				data: { user: { name: 'Maria', email: 'maria@example.com' } },
			}
		);

		const name = document.getElementById('ffc-booking-name');
		const email = document.getElementById('ffc-booking-email');
		expect(name.value).toBe('Maria');
		expect(name.getAttribute('readonly')).toBe('readonly');
		expect(email.value).toBe('maria@example.com');
		expect(email.getAttribute('readonly')).toBe('readonly');
	});
});

describe('ffc-dynamic-fragments — DOMContentLoaded deferral', () => {
	beforeEach(() => {
		installXHRMock();
	});

	it('defers refreshFragments to DOMContentLoaded while the document is still loading', () => {
		document.body.innerHTML = '<div class="ffc-security-container"></div>';
		window.ffcDynamic = { ajaxUrl: '/x' };

		// Force the "loading" branch: stub document.readyState and capture
		// the listener the IIFE registers instead of firing immediately.
		const readyDescriptor = Object.getOwnPropertyDescriptor(Document.prototype, 'readyState')
			|| Object.getOwnPropertyDescriptor(document, 'readyState');
		Object.defineProperty(document, 'readyState', { configurable: true, get: () => 'loading' });
		const addSpy = vi.spyOn(document, 'addEventListener');

		loadScript('assets/js/ffc-dynamic-fragments.js');

		// No XHR yet — refreshFragments was deferred, not run.
		expect(MockXHR.lastInstance).toBeNull();
		const domReady = addSpy.mock.calls.find((c) => c[0] === 'DOMContentLoaded');
		expect(domReady).toBeTruthy();

		// Firing the captured handler runs refreshFragments → XHR fires.
		domReady[1]();
		expect(MockXHR.lastInstance).not.toBeNull();

		addSpy.mockRestore();
		if (readyDescriptor) {
			Object.defineProperty(document, 'readyState', readyDescriptor);
		} else {
			delete document.readyState;
		}
	});
});
