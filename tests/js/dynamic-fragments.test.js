// Tests for `assets/js/ffc-dynamic-fragments.js`.
//
// The script is a pure IIFE that:
//   1. Bails early if the page has none of the FFC interactive elements
//      (`.ffc-captcha-row`, `.ffc-verification-form`, etc.).
//   2. Bails if it can't find an ajax URL via `ffcDynamic` / `ffcAjax`
//      / `ffcCalendar`.
//   3. Otherwise fires an XHR to `ffc_get_dynamic_fragments` and patches
//      the DOM with fresh captcha, nonces, user data, and geofence config.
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
		document.body.innerHTML = '<div class="ffc-captcha-row"></div>';
		// ffcDynamic / ffcAjax / ffcCalendar all undefined.
		loadScript('assets/js/ffc-dynamic-fragments.js');
		expect(MockXHR.sendCount).toBe(0);
	});

	it('fires XHR when there is a captcha row + an ajaxUrl', () => {
		installXHRMock();
		document.body.innerHTML = '<div class="ffc-captcha-row"></div>';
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
				<div class="ffc-security-container" data-ffc-captcha-context="form:42"><div class="ffc-captcha-row"></div></div>
			</div>
			<div class="ffc-booking-form">
				<div class="ffc-security-container" data-ffc-captcha-context="booking"><div class="ffc-captcha-row"></div></div>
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
				<div class="ffc-captcha-row"></div>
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

	// The markup below mirrors `templates/captcha/math-fields.php`: the label
	// and BOTH inputs live inside `.ffc-captcha-row`, itself inside the
	// provider-independent `.ffc-security-container`. Earlier fixtures put the
	// inputs outside the row, which no real render site does — and the script
	// now scopes per security block, so an unfaithful fixture would test a
	// DOM the plugin never emits.
	// `answer` must be numeric: the real input is `type="number"`, and a
	// non-numeric value reads back as '' — which would make every
	// "blanks the answer" assertion below pass without proving anything.
	function securityBlock(label, hash, answer) {
		return `<div class="ffc-security-container">
			<div class="ffc-captcha-row">
				<span class="ffc-captcha-label-text">${label}</span>
				<input type="number" name="ffc_captcha_ans" value="${answer}" />
				<input type="hidden" name="ffc_captcha_hash" value="${hash}" />
			</div>
		</div>`;
	}

	it('updates the block from the minted list (label, hash, blanks the answer)', () => {
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">
				${securityBlock('old-label', 'old-hash', '123')}
			</div>`,
			{
				success: true,
				data: {
					captchas: [{ provider: 'math', new_label: 'new-label', new_hash: 'new-hash' }],
				},
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('new-label');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('new-hash');
		expect(document.querySelector('input[name="ffc_captcha_ans"]').value).toBe('');
	});

	it('refreshes the honeypot stamp, adding it to a block cached without one', () => {
		// #2339: a cached page carries the render time of whenever it was
		// cached; every block takes the fresh stamp, and a block cached
		// before the stamp existed gets the field.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">
				<div class="ffc-security-container"><input type="hidden" name="ffc_hp_ts" value="old" /></div>
				${securityBlock('l', 'h', '1')}
			</div>`,
			{ success: true, data: { honeypot: '123.abc' } }
		);
		const stamps = document.querySelectorAll('.ffc-security-container input[name="ffc_hp_ts"]');
		expect(stamps.length).toBe(2);
		expect(stamps[0].value).toBe('123.abc');
		expect(stamps[1].value).toBe('123.abc');
	});

	it('updates the default captcha when no per-form captchas matched', () => {
		setupAndDeliver(
			`<div class="ffc-form-container">${securityBlock('stale', 'stale-hash', '9')}</div>`,
			{
				success: true,
				data: {
					captcha: { provider: 'math', new_label: 'fresh', new_hash: 'fresh-hash' },
				},
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('fresh');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('fresh-hash');
		expect(document.querySelector('input[name="ffc_captcha_ans"]').value).toBe('');
	});

	it('leaves a legacy security block — no .ffc-security-container — patched', () => {
		// Cached HTML rendered before the wrapper existed. Cached pages are
		// this endpoint's whole reason to exist, so the bare row is collected
		// rather than skipped.
		setupAndDeliver(
			`<div class="ffc-form-container">
				<div class="ffc-captcha-row">
					<span class="ffc-captcha-label-text">stale</span>
					<input type="number" name="ffc_captcha_ans" value="7" />
					<input type="hidden" name="ffc_captcha_hash" value="stale-hash" />
				</div>
			</div>`,
			{
				success: true,
				data: { captcha: { provider: 'math', new_label: 'fresh', new_hash: 'fresh-hash' } },
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('fresh');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('fresh-hash');
		expect(document.querySelector('input[name="ffc_captcha_ans"]').value).toBe('');
	});

	it('leaves the block alone for a proof-of-work provider', () => {
		// The widget fetches its own challenge from an endpoint, so nothing in
		// the cached HTML is stale and there is nothing here to patch. This is
		// a different answer from "provider I do not recognise", and the
		// script says so explicitly rather than letting it fall through.
		setupAndDeliver(
			`<div class="ffc-form-container">${securityBlock('keep-me', 'keep-hash', '4')}</div>`,
			{
				success: true,
				data: { captcha: { provider: 'altcha' } },
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('keep-me');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('keep-hash');
	});

	it('ignores a payload from an unrecognised provider', () => {
		// A provider the cached script does not know about must be left
		// alone: half-applying it would blank a challenge the visitor may
		// already have solved, which is worse than not refreshing at all.
		setupAndDeliver(
			`<div class="ffc-form-container">${securityBlock('keep-me', 'keep-hash', '4')}</div>`,
			{
				success: true,
				data: { captcha: { provider: 'some-future-thing', token: 'x' } },
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('keep-me');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('keep-hash');
		expect(document.querySelector('input[name="ffc_captcha_ans"]').value).toBe('4');
	});

	it('gives each security block on the page its own challenge', () => {
		// The #1056 property, enforced at the fragment-refresh level: two
		// blocks must never end up sharing a token. Scoping per security
		// block is what makes this hold — a document-wide query would write
		// the same values into both.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">${securityBlock('a-old', 'a-old-hash', '1')}</div>
			 <div class="ffc-form-wrapper" id="ffc-form-8">${securityBlock('b-old', 'b-old-hash', '2')}</div>`,
			{
				success: true,
				data: {
					captchas: [
						{ provider: 'math', new_label: 'a-new', new_hash: 'a-new-hash' },
						{ provider: 'math', new_label: 'b-new', new_hash: 'b-new-hash' },
					],
				},
			}
		);
		const labels = document.querySelectorAll('.ffc-captcha-label-text');
		const hashes = document.querySelectorAll('input[name="ffc_captcha_hash"]');
		expect(labels[0].textContent).toBe('a-new');
		expect(labels[1].textContent).toBe('b-new');
		expect(hashes[0].value).toBe('a-new-hash');
		expect(hashes[1].value).toBe('b-new-hash');
	});

	it('gives a block outside a form wrapper its own challenge too', () => {
		// #1063. A page mixing [ffc_form] with [ffc_self_scheduling] or
		// [ffc_csv_download] has two security blocks and one form id — the
		// second block lives in no `.ffc-form-wrapper`. Keying challenges by
		// form id left it on the shared default payload, and since #1054 the
		// token is single-use: whoever submitted first spent the other's.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">${securityBlock('a-old', 'a-old-hash', '1')}</div>
			 <div class="ffc-booking-form">${securityBlock('b-old', 'b-old-hash', '2')}</div>`,
			{
				success: true,
				data: {
					captcha: { provider: 'math', new_label: 'shared', new_hash: 'shared-hash' },
					captchas: [
						{ provider: 'math', new_label: 'a-new', new_hash: 'a-new-hash' },
						{ provider: 'math', new_label: 'b-new', new_hash: 'b-new-hash' },
					],
				},
			}
		);
		const hashes = document.querySelectorAll('input[name="ffc_captcha_hash"]');
		expect(hashes[0].value).toBe('a-new-hash');
		expect(hashes[1].value).toBe('b-new-hash');
		expect(hashes[0].value).not.toBe(hashes[1].value);
	});

	it('falls back to the default payload for a block past the end of the list', () => {
		// The list is minted for the count sent at request time. A page that
		// grew a block in between still gets a challenge in every block —
		// a repeated one is no worse than the stale markup it replaces, and
		// leaving a block unpatched would keep a token the cache may have
		// served to someone else.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">${securityBlock('a-old', 'a-old-hash', '1')}</div>
			 <div class="ffc-booking-form">${securityBlock('b-old', 'b-old-hash', '2')}</div>`,
			{
				success: true,
				data: {
					captcha: { provider: 'math', new_label: 'default', new_hash: 'default-hash' },
					captchas: [{ provider: 'math', new_label: 'a-new', new_hash: 'a-new-hash' }],
				},
			}
		);
		const hashes = document.querySelectorAll('input[name="ffc_captcha_hash"]');
		expect(hashes[0].value).toBe('a-new-hash');
		expect(hashes[1].value).toBe('default-hash');
	});

	it('refreshes ffcGeofenceConfig and triggers FFC.Geofence.recheck()', () => {
		// Pre-existing geofence config + recheck spy.
		window.ffcGeofenceConfig = { 7: { datetime: { enabled: false } } };
		window.FFC = window.FFC || {};
		window.FFC.Geofence = { recheck: vi.fn() };

		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7"><div class="ffc-captcha-row"></div></div>`,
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
			`<div class="ffc-form-wrapper" id="ffc-form-7"><div class="ffc-captcha-row"></div></div>`,
			{ success: true, data: { geofence: { 7: { geo: { enabled: false } } } } }
		);
		expect(window.ffcGeofenceConfig[7].pinned).toBe(true);
		expect(window.ffcGeofenceConfig[7].geo.enabled).toBe(true);
	});

	it('does nothing when response.success is false', () => {
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-9">
				<div class="ffc-captcha-row"><span class="ffc-captcha-label-text">stale</span></div>
			</div>`,
			{ success: false, data: { captchas: { 9: { provider: 'math', new_label: 'x', new_hash: 'y' } } } }
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('stale');
	});

	it('does nothing when xhr.status !== 200', () => {
		document.body.innerHTML = '<div class="ffc-form-wrapper" id="ffc-form-1"><div class="ffc-captcha-row"><span class="ffc-captcha-label-text">stale</span></div></div>';
		window.ffcDynamic = { ajaxUrl: '/x' };
		loadScript('assets/js/ffc-dynamic-fragments.js');
		MockXHR.lastInstance.deliver({ success: true, data: { captcha: { provider: 'math', new_label: 'fresh', new_hash: 'h' } } }, 500);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('stale');
	});

	it('silently swallows JSON parse errors', () => {
		document.body.innerHTML = '<div class="ffc-form-container"><div class="ffc-captcha-row"></div></div>';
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
			document.body.innerHTML = '<div class="ffc-form-wrapper" id="ffc-form-1"><div class="ffc-captcha-row"><span class="ffc-captcha-label-text">server</span></div></div>';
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
			MockXHR.lastInstance.deliver({ success: true, data: { captcha: { provider: 'math', new_label: 'fresh', new_hash: 'h' } } });
			expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('fresh');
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
			expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('server');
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
			`<div class="ffc-form-container"><div class="ffc-captcha-row"></div></div>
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
			`<div class="ffc-booking-form"><div class="ffc-captcha-row"></div></div>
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

	it('prefers the minted list entry over the default payload', () => {
		// The default is the fallback, not the first choice: it is the one
		// payload every block would otherwise share.
		setupAndDeliver(
			`<div class="ffc-form-wrapper" id="ffc-form-7">${securityBlock('old', 'old-hash', '5')}</div>`,
			{
				success: true,
				data: {
					captchas: [{ provider: 'math', new_label: 'minted-label', new_hash: 'minted-hash' }],
					captcha: { provider: 'math', new_label: 'default-label', new_hash: 'default-hash' },
				},
			}
		);
		expect(document.querySelector('.ffc-captcha-label-text').textContent).toBe('minted-label');
		expect(document.querySelector('input[name="ffc_captcha_hash"]').value).toBe('minted-hash');
		expect(document.querySelector('input[name="ffc_captcha_ans"]').value).toBe('');
	});
});

describe('ffc-dynamic-fragments — DOMContentLoaded deferral', () => {
	beforeEach(() => {
		installXHRMock();
	});

	it('defers refreshFragments to DOMContentLoaded while the document is still loading', () => {
		document.body.innerHTML = '<div class="ffc-captcha-row"></div>';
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
