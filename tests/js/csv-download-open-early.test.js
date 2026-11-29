// Sprint 8 — coverage for the "Start Form Now" (early-open) flow in
// `assets/js/ffc-csv-download.js`.
//
// Walks: button render gating → confirmation modal opens → Cancel /
// Esc / backdrop close paths → confirm → AJAX success (alert + reload)
// → AJAX failure (alert + button restore).
//
// Mirrors the fixture style of `csv-download.test.js`.

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

// FFC.request (the migration target) wraps jQuery.post() in a Promise.
// Mock $.post and return a chain whose .done / .fail callback the
// FFC.request internals invoke.
function postChain(spec) {
	const chain = { done: () => chain, fail: () => chain };
	if (spec && 'done' in spec) chain.done = (cb) => { cb(spec.done); return chain; };
	if (spec && spec.fail) chain.fail = (cb) => { cb(); return chain; };
	return chain;
}

// Microtask flush so .then/.catch reactions run before assertions.
function flush() { return Promise.resolve().then(() => Promise.resolve()); }


function mountContainer() {
	document.body.innerHTML = `
		<div class="ffc-public-csv-download">
			<div class="ffc-verification-header">header</div>
			<form>
				<input type="text" name="form_id" value="42" />
				<input type="text" name="hash" value="abc" />
				<input type="hidden" name="_ffc_pcd_nonce" value="n" />
				<button type="submit" class="ffc-submit-btn">Info</button>
			</form>
		</div>
	`;
}

function infoWithEarlyOpen(overrides = {}) {
	return {
		form_title: 'My Form',
		submission_count: 0,
		restrictions: {},
		datetime: { has_dates: false, has_times: false },
		geolocation: { enabled: false },
		quiz: null,
		csv: { count: 0, limit: 100 },
		status: {
			has_end_date: true,
			can_preview_cert: true,
			can_download: false,
			can_open_early: true,
			start_date_formatted: '2026-12-31 23:00',
			...(overrides.status || {}),
		},
		...overrides,
	};
}

async function loadAndReady() {
	// ffc-csv-download.js was migrated to FFC.request — load ffc-core.js
	// so window.FFC is defined when the subject IIFE evaluates.
	if (! window.FFC || ! window.FFC.request) {
		window.ffcAjax = window.ffcAjax || {
			ajax_url: window.ffcCsvDownload && window.ffcCsvDownload.ajax_url,
			nonce: '',
			strings: (window.ffcCsvDownload && window.ffcCsvDownload.strings) || {},
		};
		loadScript('assets/js/ffc-core.js');
	}
	// Core (window.FFC.Csv) first, then the flow modules that extend it.
	loadScript('assets/js/ffc-csv-download.js');
	loadScript('assets/js/ffc-csv-info-screen.js');
	loadScript('assets/js/ffc-csv-cert-preview.js');
	loadScript('assets/js/ffc-csv-download-flow.js');
	loadScript('assets/js/ffc-csv-open-early.js');
	loadScript('assets/js/ffc-csv-extend-end.js');
	loadScript('assets/js/ffc-csv-schedule-exception.js');
	await new Promise((r) => setTimeout(r, 0));
}

async function reachInfoScreen(infoOverride) {
	mountContainer();
	await loadAndReady();
	const postSpy = vi.spyOn(window.$, 'post');
	postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: infoOverride || infoWithEarlyOpen() } }));
	window.$('.ffc-public-csv-download form').trigger('submit');
	await flush();
	return postSpy;
}

beforeEach(() => {
	window.ffcCsvDownload = {
		ajax_url: '/wp-admin/admin-ajax.php',
		min_display_ms: 1,
		strings: {
			validating: 'Validating…',
			generating: 'Generating CSV — %d records…',
			exporting: 'Exporting %1$d / %2$d…',
			complete: 'Done!',
			downloading: 'Downloading…',
			connError: 'Connection error.',
			error: 'Error',
			loadingPreview: 'Loading…',
			previewCertificate: 'Preview Certificate',
			downloadCsv: 'Download CSV',
			backToForm: 'Back',
			formDetails: 'Form Details',
			accessRestrictions: 'Access Restrictions',
			availability: 'Availability',
			passwordRequired: 'Password',
			approvedUsersOnly: 'Approved',
			accessCodeRequired: 'Code',
			noEndDateAlert: 'No end date',
			startFormNow: 'Start Form Now',
			openEarlyTooltip: 'Override schedule.',
			openEarlyTitle: 'Start form now?',
			openEarlyBody1: 'Override warning body.',
			openEarlyOrigLabel: 'Scheduled start:',
			openEarlyNewLabel: 'New start will be:',
			openEarlyNewNow: 'now',
			openEarlyIrreversible: 'Cannot undo.',
			openEarlyCacheWarn: 'Cache warning.',
			cancel: 'Cancel',
			openEarlyConfirm: 'Confirm and start form',
			starting: 'Starting…',
			openEarlySuccess: 'Form is now open.',
		},
	};
	window.$.fx.off = true;
});

afterEach(() => {
	vi.restoreAllMocks();
	document.body.innerHTML = '';
	// Strip any leftover modal nodes.
	document.querySelectorAll('.ffc-open-early-modal').forEach((n) => n.remove());
});

// ----------------------------------------------------------------------
// Button render gating
// ----------------------------------------------------------------------

describe('csv-download — Start Form Now button render', () => {
	it('renders the button when status.can_open_early is true', async () => {
		await reachInfoScreen();
		expect(window.$('.ffc-btn-open-early').length).toBe(1);
		expect(window.$('.ffc-btn-open-early').text()).toContain('Start Form Now');
		expect(window.$('.ffc-btn-open-early').attr('title')).toContain('Override schedule.');
		// #1881 — caution, because it moves the start the participants see.
		expect(window.$('.ffc-btn-open-early').hasClass('ffc-btn')).toBe(true);
		expect(window.$('.ffc-btn-open-early').hasClass('ffc-btn-caution')).toBe(true);
		expect(window.$('.ffc-btn-open-early').hasClass('ffc-icon-clock')).toBe(true);
	});

	it('omits the button when status.can_open_early is false', async () => {
		await reachInfoScreen(
			infoWithEarlyOpen({ status: { can_open_early: false } })
		);
		expect(window.$('.ffc-btn-open-early').length).toBe(0);
	});
});

// ----------------------------------------------------------------------
// Modal — open + close paths
// ----------------------------------------------------------------------

describe('csv-download — open-early modal', () => {
	it('opens the confirmation modal with the original start time', async () => {
		await reachInfoScreen();

		window.$('.ffc-btn-open-early').trigger('click');
		await flush();

		expect(window.$('.ffc-open-early-modal').length).toBe(1);
		expect(window.$('.ffc-open-early-modal').text()).toContain('Start form now?');
		expect(window.$('.ffc-open-early-modal').text()).toContain('2026-12-31 23:00');
		expect(window.$('.ffc-open-early-cancel').length).toBe(1);
		expect(window.$('.ffc-open-early-confirm').length).toBe(1);
		// #1881 — Cancel is neutral with `cross` and takes the focus; the
		// confirm is caution with the trigger's own icon.
		const $cancel = window.$('.ffc-open-early-cancel');
		expect($cancel.hasClass('ffc-btn')).toBe(true);
		expect($cancel.hasClass('ffc-btn-neutral')).toBe(true);
		expect($cancel.hasClass('ffc-icon-cross')).toBe(true);
		expect($cancel.is('[autofocus]')).toBe(true);
		const $confirm = window.$('.ffc-open-early-confirm');
		expect($confirm.hasClass('ffc-btn')).toBe(true);
		expect($confirm.hasClass('ffc-btn-caution')).toBe(true);
		expect($confirm.hasClass('ffc-icon-clock')).toBe(true);
		expect(window.$('.ffc-open-early-modal [class*="ffc-info-btn"]').length).toBe(0);
	});

	it('closes the modal when Cancel is clicked', async () => {
		await reachInfoScreen();
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		expect(window.$('.ffc-open-early-modal').length).toBe(1);

		window.$('.ffc-open-early-cancel').trigger('click');
		await flush();

		expect(window.$('.ffc-open-early-modal').length).toBe(0);
	});

	it('closes the modal when the backdrop is clicked', async () => {
		await reachInfoScreen();
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();

		window.$('.ffc-open-early-backdrop').trigger('click');
		await flush();

		expect(window.$('.ffc-open-early-modal').length).toBe(0);
	});

	it('closes the modal when the header close button is clicked', async () => {
		await reachInfoScreen();
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		expect(window.$('.ffc-open-early-modal').length).toBe(1);
		expect(window.$('.ffc-open-early-close').length).toBe(1);
		// #1879 — the family's icon-only close, named by its label.
		expect(window.$('.ffc-open-early-close').hasClass('ffc-btn-icon')).toBe(true);
		expect(window.$('.ffc-open-early-close').attr('aria-label')).toBeTruthy();
		expect(window.$('.ffc-open-early-close').text()).toBe('');

		window.$('.ffc-open-early-close').trigger('click');
		await flush();

		expect(window.$('.ffc-open-early-modal').length).toBe(0);
	});

	it('closes the modal on Escape key', async () => {
		await reachInfoScreen();
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		expect(window.$('.ffc-open-early-modal').length).toBe(1);

		const ev = window.$.Event('keydown', { key: 'Escape' });
		window.$(document).trigger(ev);
		await flush();

		expect(window.$('.ffc-open-early-modal').length).toBe(0);
	});
});

// ----------------------------------------------------------------------
// Confirm → submit POSTs to ffc_public_open_early
// ----------------------------------------------------------------------

describe('csv-download — open-early submit', () => {
	it('POSTs ffc_public_open_early, redraws the screen and reports on the page (#2341)', async () => {
		const postSpy = await reachInfoScreen();
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		const original = window.location;
		const stub = { reload: vi.fn(), href: '/', pathname: '/', hostname: '' };
		Object.defineProperty(window, 'location', { configurable: true, writable: true, value: stub });

		let calls = 0;
		postSpy.mockImplementation(() => {
			calls++;
			// First the action, then the fresh read of the form's state.
			return 1 === calls
				? postChain({ done: { success: true, data: { message: 'Form is now open.' } } })
				: postChain({ done: { success: true, data: infoWithEarlyOpen({ status: { can_open_early: false } }) } });
		});

		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		window.$('.ffc-open-early-confirm').trigger('click');
		await flush();
		await flush();

		const actionPayload = postSpy.mock.calls[1][1];
		expect(actionPayload).toContain('action=ffc_public_open_early');
		expect(actionPayload).toContain('form_id=42');
		expect(actionPayload).toContain('hash=abc');
		expect(actionPayload).not.toContain('action=ffc_public_csv_info');
		expect(postSpy.mock.calls[2][1]).toContain("form_id=42");

		expect(alertSpy).not.toHaveBeenCalled();
		expect(stub.reload).not.toHaveBeenCalled();
		const notice = document.querySelector('.ffc-action-result');
		expect(notice).not.toBeNull();
		expect(notice.getAttribute('role')).toBe('status');
		expect(notice.textContent).toContain('Form is now open.');
		expect(document.activeElement).toBe(notice);
		expect(window.$('.ffc-btn-open-early').length).toBe(0);

		Object.defineProperty(window, 'location', { configurable: true, writable: true, value: original });
	});

	it('shows the server refusal on the page and re-enables the button', async () => {
		const postSpy = await reachInfoScreen();
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		postSpy.mockImplementation(() => postChain({ done: {
				success: false,
				data: { message: 'Already started.' },
			} }));

		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		window.$('.ffc-open-early-confirm').trigger('click');
		await flush();

		expect(alertSpy).not.toHaveBeenCalled();
		const notice = document.querySelector('.ffc-action-result');
		expect(notice.getAttribute('role')).toBe('alert');
		expect(notice.textContent).toContain('Already started.');
		expect(window.$('.ffc-btn-open-early').prop('disabled')).toBe(false);
		expect(window.$('.ffc-btn-open-early').text()).toContain('Start Form Now');
	});

	it('reports a network error on the page and re-enables the button', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		window.$('.ffc-open-early-confirm').trigger('click');
		await flush();

		expect(document.querySelector('.ffc-action-result').textContent).toContain('Error');
		expect(window.$('.ffc-btn-open-early').prop('disabled')).toBe(false);
	});
});


// #2341 — the CSV screen's dialogs: inside the Public Design's host, focus kept
// inside, focus returned, busy as a state.
describe('csv-download — dialog behaviour', () => {
	it('renders the dialog inside a .ffc-shortcode host and returns the focus on close', async () => {
		await reachInfoScreen();
		const opener = document.querySelector('.ffc-btn-open-early');
		opener.focus();
		window.$(opener).trigger('click');
		await flush();

		const modal = document.querySelector('.ffc-open-early-modal');
		expect(modal.parentElement.classList.contains('ffc-shortcode')).toBe(true);
		expect(modal.parentElement.classList.contains('ffc-csv-dialog-host')).toBe(true);

		window.$('.ffc-open-early-cancel').trigger('click');
		expect(document.querySelector('.ffc-csv-dialog-host')).toBeNull();
		expect(document.activeElement).toBe(opener);
	});

	it('keeps Tab and Shift+Tab inside the dialog', async () => {
		await reachInfoScreen();
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();

		const modal = document.querySelector('.ffc-open-early-modal');
		const items = modal.querySelectorAll('button:not([disabled])');
		const first = items[0];
		const last = items[items.length - 1];

		last.focus();
		const tab = new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
		last.dispatchEvent(tab);
		expect(tab.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(first);

		const back = new window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
		first.dispatchEvent(back);
		expect(back.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(last);
	});

	it('marks the action busy without replacing its label', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => ({ done() { return this; }, fail() { return this; }, always() { return this; }, then() { return new Promise(() => {}); } }));
		window.$('.ffc-btn-open-early').trigger('click');
		await flush();
		window.$('.ffc-open-early-confirm').trigger('click');
		await flush();

		const $btn = window.$('.ffc-btn-open-early');
		expect($btn.hasClass('ffc-btn-loading')).toBe(true);
		expect($btn.attr('aria-busy')).toBe('true');
		expect($btn.text()).toContain('Start Form Now');
	});
});
