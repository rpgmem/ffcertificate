// Sprint C — deep coverage for `assets/js/ffc-csv-download.js` (668 LOC).
//
// The existing `csv-and-rereg-frontend.test.js` covers only the
// load-side smoke + a single submit-intercept test. This file drives
// the IIFE's private handlers through their full AJAX flow:
//
//   - onSubmitInfo: success → renderInfoScreen, response-not-success,
//     network error.
//   - Section builders via renderInfoScreen output (restrictions,
//     datetime with/without end date, geo, quiz, csv section).
//   - onDownloadClick: start → batch → done → iframe download +
//     overlay cleanup. Plus start-fails / batch-fails / batch-error.
//   - onCertPreviewClick: success → modal + close handlers (esc / X /
//     backdrop), failure path.
//   - buildSampleData / replacePlaceholders (covered indirectly via
//     showCertPreviewModal).
//   - goBack triggers location.reload.
//
// The IIFE doesn't expose any globals, so each test mounts the
// fixture, reloads the script, awaits ready(), then drives events.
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


function mountContainer({ cpfField = false } = {}) {
	document.body.innerHTML = `
		<div class="ffc-public-csv-download">
			<div class="ffc-verification-header">header</div>
			<form>
				<input type="text" name="form_id" value="42" />
				<input type="text" name="hash" value="abc" />
				${cpfField ? '<input type="text" name="cpf" id="ffc-pcd-cpf" />' : ''}
				<button type="submit" class="ffc-submit-btn">Info</button>
			</form>
		</div>
	`;
}

function defaultInfo(overrides = {}) {
	return {
		form_title: 'My Form',
		submission_count: 7,
		restrictions: {
			password: true,
			allowlist: true,
			denylist: false,
			ticket: true,
		},
		datetime: {
			has_dates: true,
			has_times: true,
			date_start: '2026-01-01',
			date_end: '2026-12-31',
			time_start: '08:00',
			time_end: '18:00',
		},
		geolocation: { enabled: false },
		quiz: null,
		csv: { count: 0, limit: 100 },
		status: {
			has_end_date: true,
			can_preview_cert: true,
			can_download: true,
		},
		...overrides,
	};
}

async function loadAndReady() {
	// FFC.request — the migration target — lives on window.FFC, which is
	// initialised from window.ffcAjax. Seed it from ffcCsvDownload
	// so the helper's ajaxUrl matches what the test expects, then load
	// ffc-core before the subject script.
	if (! window.FFC || ! window.FFC.request) {
		window.ffcAjax = window.ffcAjax || {
			ajax_url: window.ffcCsvDownload.ajax_url,
			nonce: '',
			strings: window.ffcCsvDownload.strings || {},
		};
		loadScript('assets/js/ffc-core.js');
	}
	// Core (window.FFC.Csv) first, then the flow modules that extend it.
	loadScript('assets/js/ffc-batched-export.js');
	loadScript('assets/js/ffc-csv-download.js');
	loadScript('assets/js/ffc-csv-info-screen.js');
	loadScript('assets/js/ffc-csv-cert-preview.js');
	loadScript('assets/js/ffc-csv-download-flow.js');
	loadScript('assets/js/ffc-csv-open-early.js');
	loadScript('assets/js/ffc-csv-extend-end.js');
	loadScript('assets/js/ffc-csv-schedule-exception.js');
	await new Promise((r) => setTimeout(r, 0));
}

beforeEach(() => {
	window.ffcCsvDownload = {
		ajax_url: '/wp-admin/admin-ajax.php',
		// The IIFE reads min_display_ms via `|| 1500` so 0 falls back to
		// the default. Use 1 to keep the wait essentially instant.
		min_display_ms: 1,
		strings: {
			validating: 'Validating…',
			generating: 'Generating CSV — %d records…',
			exporting: 'Exporting %1$d / %2$d…',
			complete: 'Download complete!',
			downloading: 'Downloading…',
			connError: 'Connection error.',
			error: 'Error',
			loadingPreview: 'Loading preview…',
			previewCertificate: 'Preview Certificate',
			downloadCsv: 'Download CSV',
			backToForm: 'Back',
			formDetails: 'Form Details',
			accessRestrictions: 'Access Restrictions',
			availability: 'Availability Period',
			passwordRequired: 'Password required',
			approvedUsersOnly: 'Approved users only',
			accessCodeRequired: 'Access code required',
			noEndDateAlert: 'No end date configured.',
		},
	};
	window.$.fx.off = true;
});

afterEach(() => {
	vi.restoreAllMocks();
	document.body.innerHTML = '';
});

// ----------------------------------------------------------------------
// onSubmitInfo AJAX result branches
// ----------------------------------------------------------------------

describe('csv-download — onSubmitInfo', () => {
	it('renders the info screen on AJAX success', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: defaultInfo() } }));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		// Info screen rendered.
		expect(window.$('.ffc-info-screen').length).toBe(1);
		expect(window.$('.ffc-info-screen').text()).toContain('My Form');
		expect(window.$('.ffc-info-screen').text()).toContain('7');
		// Restrictions section rendered with active items.
		expect(window.$('.ffc-info-list-restrictions li').length).toBe(3);
		// Download + preview buttons present.
		expect(window.$('.ffc-btn-download-csv').length).toBe(1);
		expect(window.$('.ffc-btn-cert-preview').length).toBe(1);
	});

	it('shows a flash error when response.success=false', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Bad hash' } } }));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		expect(window.$('.ffc-pcd-message').text()).toContain('Bad hash');
		// Info screen not rendered.
		expect(window.$('.ffc-info-screen').length).toBe(0);
	});

	it('shows the connection error on AJAX network failure', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		expect(window.$('.ffc-pcd-message').text()).toContain('Connection error');
	});

	it('disables the submit button while validating', async () => {
		mountContainer();
		await loadAndReady();
		// Never call success/error so the spinner stays.
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		expect(window.$('.ffc-submit-btn').prop('disabled')).toBe(true);
		expect(window.$('.ffc-submit-btn').hasClass('ffc-btn-loading')).toBe(true);
	});

	it('renders the no-end-date alert when status.has_end_date is false', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: defaultInfo({
					status: { has_end_date: false, can_preview_cert: false, can_download: false },
				}),
			} }));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		expect(window.$('.ffc-notice.ffc-notice-warning').text()).toContain('No end date');
	});

	it('renders the disabled download button when status.can_download is false', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: defaultInfo({
					status: { has_end_date: true, can_preview_cert: false, can_download: false },
				}),
			} }));

		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		expect(window.$('.ffc-btn-download-csv').prop('disabled')).toBe(true);
		expect(window.$('.ffc-btn-cert-preview').length).toBe(0);
	});
});

// ----------------------------------------------------------------------
// Download flow
// ----------------------------------------------------------------------

describe('csv-download — download flow', () => {
	async function reachInfoScreen() {
		mountContainer();
		await loadAndReady();
		const postSpy = vi.spyOn(window.$, 'ajax');
		// First call: info
		postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: defaultInfo() } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
		return postSpy;
	}

	it('walks start → batch (in progress) → batch (done) and shows complete', async () => {
		const postSpy = await reachInfoScreen();

		// Subsequent calls: start, batch1, batch2 (done).
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 100 } },
			{ success: true, data: { processed: 50, total: 100, done: false } },
			{ success: true, data: { processed: 100, total: 100, done: true } },
		];
		postSpy.mockImplementation(() => postChain({ done: responses.shift() }));

		// Fake timers, like the cleanup-timer sibling below. Under real timers
		// this test drained only onExportComplete's outer MIN_DISPLAY timer and
		// left its nested 2000ms cleanup pending: when the file finished first,
		// that callback fired against a torn-down jsdom and surfaced as an
		// unhandled `window is not defined` that failed the run while all 1731
		// tests passed. Reproduced in CI, not locally — it is a race with
		// environment teardown, so it depends on run speed.
		vi.useFakeTimers();
		try {
			window.$('.ffc-btn-download-csv').trigger('click');
			// Past MIN_DISPLAY so the completion status lands, but short of the
			// 2000ms cleanup so the iframe is still there to assert on.
			await vi.advanceTimersByTimeAsync(50);

			// All 3 AJAX calls fired synchronously.
			expect(postSpy.mock.calls.length).toBeGreaterThanOrEqual(4);
			expect(window.$('.ffc-csv-progress-status').text()).toContain('Download complete!');
			// Iframe injected.
			expect(window.$('iframe[src*="ffc_export_download"]').length).toBe(1);
			// #1881 — busy is a state of the family button, not a second look.
			const $dl = window.$('.ffc-btn-download-csv');
			expect($dl.hasClass('ffc-btn')).toBe(true);
			expect($dl.hasClass('ffc-btn-loading')).toBe(true);
			expect($dl.prop('disabled')).toBe(true);

			// Drain the cleanup timer so nothing outlives this test.
			await vi.advanceTimersByTimeAsync(2200);
			expect($dl.hasClass('ffc-btn-loading')).toBe(false);
			expect($dl.prop('disabled')).toBe(false);
		} finally {
			vi.useRealTimers();
		}
	});

	it('start request preserves the page nonce + type from the serialized form (regression: $.extend string-spread)', async () => {
		// Mount a form carrying the page nonce, exactly like the real public
		// download markup. api.formData becomes $form.serialize() (a STRING);
		// the batched driver used to $.extend({type}, string) which spread the
		// string into character-index keys and dropped _ffc_pcd_nonce — the
		// server then failed the page-nonce check ("security check failed").
		document.body.innerHTML = `
			<div class="ffc-public-csv-download">
				<div class="ffc-verification-header">header</div>
				<form>
					<input type="hidden" name="action" value="ffc_public_csv_download" />
					<input type="hidden" name="_ffc_pcd_nonce" value="PAGENONCE" />
					<input type="text" name="form_id" value="42" />
					<input type="text" name="hash" value="abc" />
					<button type="submit" class="ffc-submit-btn">Info</button>
				</form>
			</div>
		`;
		await loadAndReady();
		const postSpy = vi.spyOn(window.$, 'ajax');
		postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: defaultInfo() } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		// start, then a done batch so the loop stops immediately.
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 1 } },
			{ success: true, data: { processed: 1, total: 1, done: true } },
		];
		postSpy.mockImplementation(() => postChain({
			done: responses.shift() || { success: true, data: { processed: 1, total: 1, done: true } },
		}));

		// Fake timers: the done batch reaches onExportComplete, whose nested
		// 2000ms cleanup otherwise outlives the file and fires against a
		// torn-down jsdom (`window is not defined`), the same race the
		// start → batch → done test above records.
		vi.useFakeTimers();
		try {
			window.$('.ffc-btn-download-csv').trigger('click');
			await vi.advanceTimersByTimeAsync(2200);
		} finally {
			vi.useRealTimers();
		}

		// Locate the ffc_export_start request (its payload is the serialized
		// string with &action=ffc_export_start appended by FFC.request).
		const startCall = postSpy.mock.calls.find((c) => {
			const d = c[0] && c[0].data;
			return typeof d === 'string' && d.indexOf('action=ffc_export_start') !== -1;
		});
		expect(startCall).toBeTruthy();
		const payload = startCall[0].data;
		expect(payload).toContain('_ffc_pcd_nonce=PAGENONCE');
		expect(payload).toContain('form_id=42');
		expect(payload).toContain('type=public_forms');
		// The old char-spread bug produced 0=a&1=c… index keys; assert none leaked.
		expect(payload).not.toMatch(/(?:^|&)\d+=/);
	});

	// #2341 — "Download complete" waits for the file: its response sets a
	// cookie naming the job; an error page loads into the frame instead.
	describe('waiting for the file (#2341)', () => {
		const JOB = 'abcd-1234';
		const COOKIE = 'ffc_csv_delivered_' + JOB;

		async function startDownload(postSpy, total) {
			const responses = [
				{ success: true, data: { job_id: JOB, nonce_batch: 'nb', total: total } },
				{ success: true, data: { processed: total, total: total, done: true } },
			];
			postSpy.mockImplementation(() => postChain({ done: responses.shift() }));
			window.$('.ffc-btn-download-csv').trigger('click');
			await vi.advanceTimersByTimeAsync(10);
		}

		afterEach(() => {
			document.cookie = COOKIE + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
		});

		it('keeps the overlay until the cookie arrives, then reports and counts the download', async () => {
			const postSpy = await reachInfoScreen();
			vi.useFakeTimers();
			try {
				await startDownload(postSpy, 3);
				const iframe = document.querySelector('iframe[src*="ffc_export_download"]');
				expect(iframe).not.toBeNull();
				expect(iframe.hidden).toBe(true);
				expect(iframe.getAttribute('style')).toBeNull();

				await vi.advanceTimersByTimeAsync(5000);
				// No cookie yet: still starting, nothing reported.
				expect(window.$('.ffc-csv-progress-status').text()).not.toContain('Download complete!');
				expect(window.$('.ffc-action-result').length).toBe(0);

				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(500);
				expect(window.$('.ffc-csv-progress-status').text()).toContain('Download complete!');
				await vi.advanceTimersByTimeAsync(2000);

				expect(document.querySelector('iframe[src*="ffc_export_download"]')).toBeNull();
				const result = document.querySelector('.ffc-action-result');
				expect(result).not.toBeNull();
				expect(result.textContent).toContain('Download complete!');
				expect(document.activeElement).toBe(result);
				// The count shows the download the server just spent, without
				// a second read (which the spent challenge would refuse).
				expect(window.$('.ffc-info-summary').text()).toContain('1 of 100 used');
				expect(document.cookie).not.toContain(COOKIE);
			} finally {
				vi.useRealTimers();
			}
		});

		it('disables the download with the quota reason once the last one is spent', async () => {
			const postSpy = await reachInfoScreen();
			window.$('.ffc-public-csv-download').data('ffc-last-info').csv.limit = 1;
			vi.useFakeTimers();
			try {
				await startDownload(postSpy, 3);
				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(4000);
				const $btn = window.$('.ffc-btn-download-csv');
				expect($btn.prop('disabled')).toBe(true);
				expect($btn.closest('.ffc-action-with-reason').length).toBe(1);
			} finally {
				vi.useRealTimers();
			}
		});

		it('shows the refusal page\'s text when the frame loads instead of a file', async () => {
			const postSpy = await reachInfoScreen();
			vi.useFakeTimers();
			try {
				await startDownload(postSpy, 3);
				const iframe = document.querySelector('iframe[src*="ffc_export_download"]');
				// jsdom loads nothing into the frame: stand in the page wp_die() prints.
				Object.defineProperty(iframe, 'contentDocument', { value: { body: { textContent: ' Session mismatch. ' } } });
				window.$(iframe).trigger('load');
				await vi.advanceTimersByTimeAsync(10);
				expect(window.$('.ffc-csv-progress-error').text()).toBe('Session mismatch.');
				expect(window.$('.ffc-btn-download-csv').prop('disabled')).toBe(false);
				expect(window.$('.ffc-action-result').length).toBe(0);
			} finally {
				vi.useRealTimers();
			}
		});

		it('a second download solves the fresh challenge the first start sent (#2341)', async () => {
			document.body.innerHTML = `
				<div class="ffc-public-csv-download">
					<div class="ffc-verification-header">header</div>
					<form>
						<input type="text" name="form_id" value="42" />
						<input type="text" name="hash" value="abc" />
						<div class="ffc-security-container"><input name="ffc_captcha_ans" value="3" /><input name="ffc_captcha_hash" value="SPENT" /></div>
						<button type="submit" class="ffc-submit-btn">Info</button>
					</form>
				</div>
			`;
			await loadAndReady();
			const postSpy = vi.spyOn(window.$, 'ajax');
			postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: defaultInfo() } }));
			window.$('.ffc-public-csv-download form').trigger('submit');
			await flush();
			expect(document.querySelector('.ffc-csv-download-security')).toBeNull();

			const fresh = '<div class="ffc-security-container"><input name="ffc_captcha_ans" value="" /><input name="ffc_captcha_hash" value="FRESH" /></div>';
			const responses = [
				{ success: true, data: { job_id: JOB, nonce_batch: 'nb', total: 3, download_security: fresh } },
				{ success: true, data: { processed: 3, total: 3, done: true } },
				{ success: true, data: { job_id: JOB, nonce_batch: 'nb', total: 3, download_security: fresh } },
				{ success: true, data: { processed: 3, total: 3, done: true } },
			];
			postSpy.mockImplementation(() => postChain({ done: responses.shift() }));
			vi.useFakeTimers();
			try {
				window.$('.ffc-btn-download-csv').trigger('click');
				await vi.advanceTimersByTimeAsync(10);
				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(4000);

				// The screen shows the fresh challenge above the actions.
				const block = document.querySelector('.ffc-csv-download-security');
				expect(block).not.toBeNull();
				expect(block.nextElementSibling.classList.contains('ffc-info-actions')).toBe(true);
				block.querySelector('input[name="ffc_captcha_ans"]').value = '9';

				postSpy.mockClear();
				window.$('.ffc-btn-download-csv').trigger('click');
				await vi.advanceTimersByTimeAsync(10);
				const start = postSpy.mock.calls.find((c) => String(c[0].data).indexOf('action=ffc_export_start') !== -1);
				expect(start).toBeTruthy();
				const payload = String(start[0].data);
				expect(payload).toContain('ffc_captcha_hash=FRESH');
				expect(payload).toContain('ffc_captcha_ans=9');
				expect(payload).not.toContain('SPENT');
				expect(payload).toContain('form_id=42');
				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(4000);
			} finally {
				vi.useRealTimers();
			}
		});

		// The fresh challenge comes before the next download (#2539): an
		// unanswered one used to be sent, refused, and shown as an export
		// error, counting a failed captcha against the address.
		async function reachFreshChallenge(fresh) {
			document.body.innerHTML = `
				<div class="ffc-public-csv-download">
					<div class="ffc-verification-header">header</div>
					<form>
						<input type="text" name="form_id" value="42" />
						<input type="text" name="hash" value="abc" />
						<div class="ffc-security-container"><input name="ffc_captcha_ans" value="3" /><input name="ffc_captcha_hash" value="SPENT" /></div>
						<button type="submit" class="ffc-submit-btn">Info</button>
					</form>
				</div>
			`;
			await loadAndReady();
			const postSpy = vi.spyOn(window.$, 'ajax');
			postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: defaultInfo() } }));
			window.$('.ffc-public-csv-download form').trigger('submit');
			await flush();
			vi.useFakeTimers();
			// Two downloads' worth: the first, then the one the test answers for.
			const responses = [
				{ success: true, data: { job_id: JOB, nonce_batch: 'nb', total: 3, download_security: fresh } },
				{ success: true, data: { processed: 3, total: 3, done: true } },
				{ success: true, data: { job_id: JOB, nonce_batch: 'nb', total: 3, download_security: fresh } },
				{ success: true, data: { processed: 3, total: 3, done: true } },
			];
			postSpy.mockImplementation(() => postChain({ done: responses.shift() }));
			window.$('.ffc-btn-download-csv').trigger('click');
			await vi.advanceTimersByTimeAsync(10);
			document.cookie = COOKIE + '=1; path=/';
			await vi.advanceTimersByTimeAsync(4000);
			postSpy.mockClear();
			return postSpy;
		}

		const starts = (spy) => spy.mock.calls.filter((c) => String(c[0].data).indexOf('action=ffc_export_start') !== -1);

		it('sends nothing while the fresh math challenge is unanswered, and says so beside it (#2539)', async () => {
			try {
				const postSpy = await reachFreshChallenge('<div class="ffc-security-container"><div class="ffc-honeypot-field" aria-hidden="true"><input type="text" name="ffc_hp_x7" value="" tabindex="-1" /></div><input type="hidden" name="ffc_hp_ts" value="t" /><label for="ffc_captcha_ans_x">2 + 2?</label><input id="ffc_captcha_ans_x" type="text" name="ffc_captcha_ans" value="" /><input type="hidden" name="ffc_captcha_hash" value="FRESH" /></div>');
				const $btn = window.$('.ffc-btn-download-csv');
				expect($btn.prop('disabled')).toBe(false);

				$btn.trigger('click');
				await vi.advanceTimersByTimeAsync(10);

				expect(starts(postSpy)).toHaveLength(0);
				expect(window.$('.ffc-csv-progress-error').length ? window.$('.ffc-csv-progress-error').text() : '').toBe('');
				const line = document.querySelector('.ffc-csv-download-security .ffc-csv-verify-first');
				expect(line).not.toBeNull();
				expect(line.getAttribute('role')).toBe('alert');
				expect(line.textContent).toContain('verification');
				const answer = document.querySelector('.ffc-csv-download-security input[name="ffc_captcha_ans"]');
				expect(document.activeElement).toBe(answer);

				// A second unanswered click keeps one line, not two.
				$btn.trigger('click');
				expect(document.querySelectorAll('.ffc-csv-verify-first')).toHaveLength(1);

				// Answering removes the line; the next click starts the export.
				answer.value = '4';
				window.$(answer).trigger('input');
				await vi.advanceTimersByTimeAsync(1);
				expect(document.querySelector('.ffc-csv-verify-first')).toBeNull();
				$btn.trigger('click');
				await vi.advanceTimersByTimeAsync(10);
				expect(starts(postSpy)).toHaveLength(1);
				expect(String(starts(postSpy)[0][0].data)).toContain('ffc_captcha_ans=4');
				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(4000);
			} finally {
				vi.useRealTimers();
			}
		});

		it('waits for the fresh ALTCHA proof the same way (#2539)', async () => {
			try {
				const postSpy = await reachFreshChallenge('<div class="ffc-security-container"><altcha-widget name="altcha"><input type="hidden" name="altcha" value="" /></altcha-widget></div>');
				const $btn = window.$('.ffc-btn-download-csv');

				$btn.trigger('click');
				await vi.advanceTimersByTimeAsync(10);
				expect(starts(postSpy)).toHaveLength(0);
				expect(document.querySelector('.ffc-csv-verify-first')).not.toBeNull();

				// The widget writes its proof and announces the new state.
				const block = document.querySelector('.ffc-csv-download-security');
				// The widget announces the state first and writes the proof right
				// after, so the line is checked on the next tick.
				// The widget's event does not bubble (ffc-captcha.js listens on capture).
				block.querySelector('altcha-widget').dispatchEvent(new CustomEvent('statechange', { bubbles: false, detail: { state: 'verified' } }));
				block.querySelector('input[name="altcha"]').value = 'PROOF';
				await vi.advanceTimersByTimeAsync(1);
				expect(document.querySelector('.ffc-csv-verify-first')).toBeNull();

				$btn.trigger('click');
				await vi.advanceTimersByTimeAsync(10);
				expect(starts(postSpy)).toHaveLength(1);
				expect(String(starts(postSpy)[0][0].data)).toContain('altcha=PROOF');
				document.cookie = COOKIE + '=1; path=/';
				await vi.advanceTimersByTimeAsync(4000);
			} finally {
				vi.useRealTimers();
			}
		});

		it('says the file did not arrive when nothing comes back in time', async () => {
			const postSpy = await reachInfoScreen();
			vi.useFakeTimers();
			try {
				await startDownload(postSpy, 3);
				await vi.advanceTimersByTimeAsync(121000);
				expect(window.$('.ffc-csv-progress-error').text()).toContain('did not arrive');
			} finally {
				vi.useRealTimers();
			}
		});
	});

	it('after completion, the cleanup timer hides the overlay, re-enables the button, and removes the iframe', async () => {
		const postSpy = await reachInfoScreen();
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 10 } },
			{ success: true, data: { processed: 10, total: 10, done: true } },
		];
		postSpy.mockImplementation(() => postChain({ done: responses.shift() }));

		vi.useFakeTimers();
		try {
			window.$('.ffc-btn-download-csv').trigger('click');
			// The AJAX chain resolves via microtasks; the *async* advance flushes
			// them between timer runs so onExportComplete actually schedules — and
			// then fires — the MIN_DISPLAY (1ms) outer timer + the 2000ms cleanup.
			// (A plain advanceTimersByTime never lets the promise chain resolve, so
			// the iframe is never created and the assertion passes vacuously.)
			await vi.advanceTimersByTimeAsync(2200);
			// The cleanup callback removed the hidden download iframe and
			// re-enabled the button.
			expect(window.$('iframe[src*="ffc_export_download"]').length).toBe(0);
			expect(window.$('.ffc-btn-download-csv').prop('disabled')).toBe(false);
		} finally {
			vi.useRealTimers();
		}
	});

	it('shows the error overlay when start returns success=false', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: { success: false, data: { message: 'Quota' } } }));

		window.$('.ffc-btn-download-csv').trigger('click');
		await flush();

		expect(window.$('.ffc-csv-progress-error').text()).toContain('Quota');
	});

	it('shows the error overlay on start network failure', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-btn-download-csv').trigger('click');
		await flush();

		expect(window.$('.ffc-csv-progress-error').text()).toContain('Connection error');
	});

	it('shows the error overlay when a batch returns success=false (string data)', async () => {
		const postSpy = await reachInfoScreen();
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 10 } },
			{ success: false, data: 'Batch failed' },
		];
		postSpy.mockImplementation(() => postChain({ done: responses.shift() }));

		window.$('.ffc-btn-download-csv').trigger('click');
		await flush();

		expect(window.$('.ffc-csv-progress-error').text()).toBe('Batch failed');
	});

	it('shows the error overlay when a batch returns success=false (object data)', async () => {
		const postSpy = await reachInfoScreen();
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 10 } },
			{ success: false, data: { message: 'Batch object failure' } },
		];
		postSpy.mockImplementation(() => postChain({ done: responses.shift() }));

		window.$('.ffc-btn-download-csv').trigger('click');
		await flush();

		expect(window.$('.ffc-csv-progress-error').text()).toBe('Batch object failure');
	});

	it('shows the error overlay on batch network failure', async () => {
		const postSpy = await reachInfoScreen();
		const responses = [
			{ success: true, data: { job_id: 'j-1', nonce_batch: 'nb', total: 10 } },
		];
		postSpy.mockImplementation((opts) => {
			if (responses.length) {
				opts.success(responses.shift());
			} else {
				opts.error();
			}
		});

		window.$('.ffc-btn-download-csv').trigger('click');
		await flush();

		expect(window.$('.ffc-csv-progress-error').text()).toContain('Connection error');
	});

	it('fires the safety-timeout error when the export never reports back', async () => {
		const postSpy = await reachInfoScreen();
		// The start call never resolves (no .done/.fail), so the only thing
		// that can surface is the 5-minute safety timer.
		postSpy.mockImplementation(() => ({ done: () => ({ fail: () => {} }) }));

		vi.useFakeTimers();
		try {
			window.$('.ffc-btn-download-csv').trigger('click');
			// Advance past SAFETY_MS (300000) so the safety timer's callback runs.
			vi.advanceTimersByTime(300001);
			expect(window.$('.ffc-csv-progress-error').text().length).toBeGreaterThan(0);
		} finally {
			vi.useRealTimers();
		}
	});
});

// ----------------------------------------------------------------------
// Cert preview flow
// ----------------------------------------------------------------------

describe('csv-download — cert preview', () => {
	async function reachInfoScreen() {
		mountContainer();
		await loadAndReady();
		const postSpy = vi.spyOn(window.$, 'ajax');
		postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: defaultInfo() } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
		return postSpy;
	}

	// The server renders the page; FFC.LayoutPreview captures it. The script only
	// asks for the page and shows the image that comes back.
	beforeEach(() => {
		window.FFC = window.FFC || {};
		window.FFC.LayoutPreview = {
			capture: vi.fn(() => Promise.resolve('data:image/png;base64,AAAA')),
		};
	});

	afterEach(() => {
		if (window.FFC) { delete window.FFC.LayoutPreview; }
	});

	it('captures the server page and shows the image in the modal', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: {
				success: true,
				data: { html: '<div>John Doe</div>', width: 1123, height: 794 },
			} }));

		window.$('.ffc-btn-cert-preview').trigger('click');
		await flush();

		expect(window.FFC.LayoutPreview.capture).toHaveBeenCalledWith('<div>John Doe</div>', 1123, 794);
		expect(window.$('#ffc-preview-modal').length).toBe(1);
		// #2341: a dialog by role, named by its title, in the Public Design host,
		// with the focus on its close button.
		const previewModal = document.getElementById('ffc-preview-modal');
		expect(previewModal.getAttribute('role')).toBe('dialog');
		expect(previewModal.getAttribute('aria-modal')).toBe('true');
		expect(document.getElementById(previewModal.getAttribute('aria-labelledby')).textContent.length).toBeGreaterThan(0);
		expect(previewModal.parentElement.classList.contains('ffc-shortcode')).toBe(true);
		expect(document.activeElement).toBe(previewModal.querySelector('.ffc-preview-close'));
		// #1881 — the handler rewrites the label while loading and back; the
		// icon is a class on the button, so it survives both rewrites.
		const $preview = window.$('.ffc-btn-cert-preview');
		expect($preview.text()).toBe('Preview Certificate');
		expect($preview.hasClass('ffc-icon-eye')).toBe(true);
		expect($preview.hasClass('ffc-btn-neutral')).toBe(true);
		expect(document.querySelector('#ffc-preview-modal .ffc-preview-page').getAttribute('src')).toBe('data:image/png;base64,AAAA');
		expect(document.querySelector('#ffc-preview-iframe')).toBeNull();
	});

	it('reports on the page and keeps the modal closed when the page cannot be captured', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: {
				success: true,
				data: { html: '<div>page</div>', width: 1123, height: 794 },
			} }));
		window.FFC.LayoutPreview.capture = vi.fn(() => Promise.reject(new Error('tainted')));
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		window.$('.ffc-btn-cert-preview').trigger('click');
		// A rejected capture walks a longer promise chain than flush() covers.
		await new Promise((resolve) => setTimeout(resolve, 0));

		// #2341: on the page, not an alert.
		expect(alertSpy).not.toHaveBeenCalled();
		expect(document.querySelector('.ffc-action-result')).not.toBeNull();
		expect(window.$('#ffc-preview-modal').length).toBe(0);
		expect(window.$('.ffc-btn-cert-preview').prop('disabled')).toBe(false);
	});

	it('shows the preview failure on the page', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: { success: false, data: { message: 'No template' } } }));
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		window.$('.ffc-btn-cert-preview').trigger('click');
		await flush();

		expect(alertSpy).not.toHaveBeenCalled();
		expect(document.querySelector('.ffc-action-result').textContent).toContain('No template');
		// Modal not opened.
		expect(window.$('#ffc-preview-modal').length).toBe(0);
	});

	it('shows a preview network error on the page', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ fail: true }));
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		window.$('.ffc-btn-cert-preview').trigger('click');
		await flush();

		expect(alertSpy).not.toHaveBeenCalled();
		expect(document.querySelector('.ffc-action-result').textContent).toContain('Connection error.');
	});

	it('closes the modal on the close button click', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: { success: true, data: { html: '<p>hi</p>', fields: [] } } }));

		window.$('.ffc-btn-cert-preview').trigger('click');
		await flush();
		expect(window.$('#ffc-preview-modal').length).toBe(1);

		window.$('.ffc-preview-close').trigger('click');
		await flush();
		// Animation-out finishes synchronously since fx.off=true; the
		// setTimeout(200) still runs but the visible-class drop is enough
		// for our assertion.
		expect(window.$('#ffc-preview-modal').hasClass('ffc-preview-visible')).toBe(false);
	});

	it('closes the modal when Escape is pressed', async () => {
		const postSpy = await reachInfoScreen();
		postSpy.mockImplementation(() => postChain({ done: { success: true, data: { html: '<p>hi</p>', fields: [] } } }));

		window.$('.ffc-btn-cert-preview').trigger('click');
		await flush();
		expect(window.$('#ffc-preview-modal').length).toBe(1);

		const ev = window.$.Event('keydown', { key: 'Escape' });
		window.$(document).trigger(ev);
		await flush();

		expect(window.$('#ffc-preview-modal').hasClass('ffc-preview-visible')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// goBack — back button triggers location reload
// ----------------------------------------------------------------------

describe('csv-download — back button', () => {
	it('calls location.reload() when clicked', async () => {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: defaultInfo() } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();

		// Replace location with a stub before clicking.
		const original = window.location;
		const stub = { reload: vi.fn(), href: '/', pathname: '/', hostname: '' };
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: stub,
		});

		window.$('.ffc-info-back').trigger('click');
		await flush();

		expect(stub.reload).toHaveBeenCalled();

		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: original,
		});
	});
});

// ----------------------------------------------------------------------
// CPF mask auto-binding via FFC.Frontend.Masks.applyCpfRf
// ----------------------------------------------------------------------

describe('csv-download — CPF mask helper integration', () => {
	it('calls FFC.Frontend.Masks.applyCpfRf on init when a cpf input is present', async () => {
		mountContainer({ cpfField: true });
		// Stub the global the IIFE checks for.
		window.FFC = window.FFC || {};
		window.FFC.Frontend = window.FFC.Frontend || {};
		window.FFC.Frontend.Masks = { applyCpfRf: vi.fn() };

		await loadAndReady();

		expect(window.FFC.Frontend.Masks.applyCpfRf).toHaveBeenCalled();
		// Argument is the jQuery wrapper of the cpf input(s).
		const arg = window.FFC.Frontend.Masks.applyCpfRf.mock.calls[0][0];
		expect(arg.length).toBe(1);
		expect(arg.attr('name')).toBe('cpf');
	});
});

// ----------------------------------------------------------------------
// Schedule exception modal (#366 Sprint 4)
// ----------------------------------------------------------------------

describe('csv-download — schedule exception modal', () => {
	function infoWithException(overrides = {}) {
		return defaultInfo({
			status: {
				has_end_date: true,
				can_preview_cert: true,
				can_download: true,
				can_schedule_exception: true,
				schedule_baseline_start: '08:00',
				schedule_baseline_end:   '18:00',
				schedule_window_start:   '08:00',
				schedule_window_end:     '18:00',
				schedule_default_mode:   'manual',
				...overrides,
			},
		});
	}

	async function renderInfoWith(info) {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: info } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
	}

	it('renders the schedule-exception button only when can_schedule_exception=true', async () => {
		await renderInfoWith(defaultInfo());
		expect(window.$('.ffc-btn-schedule-exception').length).toBe(0);

		document.body.innerHTML = '';
		await renderInfoWith(infoWithException());
		expect(window.$('.ffc-btn-schedule-exception').length).toBe(1);
	});

	it('opens the modal on button click with baseline values pre-filled', async () => {
		await renderInfoWith(infoWithException());

		window.$('.ffc-btn-schedule-exception').trigger('click');

		expect(window.$('.ffc-schedule-exception-modal').length).toBe(1);
		expect(window.$('.ffc-schedule-exception-start').val()).toBe('08:00');
		expect(window.$('.ffc-schedule-exception-end').val()).toBe('18:00');
		// #1881 — Cancel is neutral with `cross` and takes the focus; Create
		// is caution, because it moves one participant's window.
		const $cancel = window.$('.ffc-schedule-exception-cancel');
		expect($cancel.hasClass('ffc-btn')).toBe(true);
		expect($cancel.hasClass('ffc-btn-neutral')).toBe(true);
		expect($cancel.hasClass('ffc-icon-cross')).toBe(true);
		expect($cancel.is('[autofocus]')).toBe(true);
		const $confirm = window.$('.ffc-schedule-exception-confirm');
		expect($confirm.hasClass('ffc-btn')).toBe(true);
		expect($confirm.hasClass('ffc-btn-caution')).toBe(true);
		expect($confirm.hasClass('ffc-icon-user-clock')).toBe(true);
		expect(window.$('.ffc-schedule-exception-modal [class*="ffc-info-btn"]').length).toBe(0);
	});

	it('blocks submit and shows error when override matches the baseline', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		// Leave the inputs at their baseline values, click confirm.
		const postSpy = vi.spyOn(window.$, 'post');
		postSpy.mockClear();
		window.$('.ffc-schedule-exception-confirm').trigger('click');

		// No AJAX call fired.
		expect(postSpy).not.toHaveBeenCalled();
		// Error visible.
		const $err = window.$('.ffc-schedule-exception-error');
		expect($err.attr('hidden')).toBeFalsy();
		expect($err.text().length).toBeGreaterThan(0);
	});

	it('blocks submit when the range is inverted', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		window.$('.ffc-schedule-exception-start').val('17:00');
		window.$('.ffc-schedule-exception-end').val('09:00');

		const postSpy = vi.spyOn(window.$, 'post');
		postSpy.mockClear();
		window.$('.ffc-schedule-exception-confirm').trigger('click');

		expect(postSpy).not.toHaveBeenCalled();
		const $err = window.$('.ffc-schedule-exception-error');
		expect($err.attr('hidden')).toBeFalsy();
	});

	it('on AJAX success, swaps modal body to the "Open participant form" CTA pointing at form_url', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');

		// Type a valid override different from baseline.
		window.$('.ffc-schedule-exception-start').val('09:00');
		window.$('.ffc-schedule-exception-end').val('17:00');

		// Mock the AJAX call to succeed with a form_url.
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({
			done: { success: true, data: { token: 'abc.def', form_url: 'https://example.test/landing' } },
		}));

		window.$('.ffc-schedule-exception-confirm').trigger('click');
		await flush();

		const $cta = window.$('.ffc-schedule-exception-open');
		expect($cta.length).toBe(1);
		expect($cta.attr('href')).toBe('https://example.test/landing');
		expect($cta.attr('target')).toBe('_blank');
		expect($cta.attr('rel')).toBe('noopener');
		// #1881 — a primary link button; `external` says it opens a new tab.
		expect($cta.is('a')).toBe(true);
		expect($cta.hasClass('ffc-btn')).toBe(true);
		expect($cta.hasClass('ffc-btn-primary')).toBe(true);
		expect($cta.hasClass('ffc-icon-external')).toBe(true);
		expect($cta.text()).toBe('Open participant form');
	});

	it('on AJAX failure, restores the confirm button and surfaces the error', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		window.$('.ffc-schedule-exception-start').val('09:00');
		window.$('.ffc-schedule-exception-end').val('17:00');

		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({
			fail: true,
		}));

		window.$('.ffc-schedule-exception-confirm').trigger('click');
		await flush();

		// Modal still present, confirm button re-enabled.
		expect(window.$('.ffc-schedule-exception-modal').length).toBe(1);
		expect(window.$('.ffc-schedule-exception-confirm').prop('disabled')).toBe(false);
		const $err = window.$('.ffc-schedule-exception-error');
		expect($err.attr('hidden')).toBeFalsy();
	});

	it('closes the modal when Escape is pressed', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		expect(window.$('.ffc-schedule-exception-modal').length).toBe(1);

		const ev = new window.$.Event('keydown', { key: 'Escape' });
		window.$(document).trigger(ev);

		expect(window.$('.ffc-schedule-exception-modal').length).toBe(0);
	});

	it('in "now" default mode, disables the start input and pre-fills end with the current time', async () => {
		await renderInfoWith(infoWithException({ schedule_default_mode: 'now' }));
		window.$('.ffc-btn-schedule-exception').trigger('click');

		// Start locked to baseline, disabled; end auto-filled to a valid HH:MM.
		expect(window.$('.ffc-schedule-exception-start').prop('disabled')).toBe(true);
		expect(window.$('.ffc-schedule-exception-start').val()).toBe('08:00');
		expect(window.$('.ffc-schedule-exception-end').prop('disabled')).toBe(false);
		expect(window.$('.ffc-schedule-exception-end').val()).toMatch(/^([01]\d|2[0-3]):[0-5]\d$/);
	});

	it('switching the mode radio from manual to now re-applies the now-mode field state', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		// Start enabled in manual mode.
		expect(window.$('.ffc-schedule-exception-start').prop('disabled')).toBe(false);

		window.$('input[name="ffc-schedule-exception-mode"][value="now"]').prop('checked', true).trigger('change');
		expect(window.$('.ffc-schedule-exception-start').prop('disabled')).toBe(true);
	});

	it('blocks submit when the start falls before the allowed window', async () => {
		await renderInfoWith(infoWithException({ schedule_window_start: '09:00', schedule_window_end: '18:00' }));
		window.$('.ffc-btn-schedule-exception').trigger('click');
		window.$('.ffc-schedule-exception-start').val('08:30');
		window.$('.ffc-schedule-exception-end').val('17:00');

		const postSpy = vi.spyOn(window.$, 'post');
		postSpy.mockClear();
		window.$('.ffc-schedule-exception-confirm').trigger('click');

		expect(postSpy).not.toHaveBeenCalled();
		expect(window.$('.ffc-schedule-exception-error').attr('hidden')).toBeFalsy();
	});

	it('blocks submit when the end falls after the allowed window', async () => {
		await renderInfoWith(infoWithException({ schedule_window_start: '08:00', schedule_window_end: '17:00' }));
		window.$('.ffc-btn-schedule-exception').trigger('click');
		window.$('.ffc-schedule-exception-start').val('09:00');
		window.$('.ffc-schedule-exception-end').val('17:30');

		const postSpy = vi.spyOn(window.$, 'post');
		postSpy.mockClear();
		window.$('.ffc-schedule-exception-confirm').trigger('click');

		expect(postSpy).not.toHaveBeenCalled();
		expect(window.$('.ffc-schedule-exception-error').attr('hidden')).toBeFalsy();
	});

	it('on success, clicking "Open participant form" schedules the modal teardown', async () => {
		await renderInfoWith(infoWithException());
		window.$('.ffc-btn-schedule-exception').trigger('click');
		window.$('.ffc-schedule-exception-start').val('09:00');
		window.$('.ffc-schedule-exception-end').val('17:00');

		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({
			done: { success: true, data: { token: 'abc.def', form_url: 'https://example.test/landing' } },
		}));
		window.$('.ffc-schedule-exception-confirm').trigger('click');
		await flush();

		const $open = window.$('.ffc-schedule-exception-open');
		expect($open.length).toBe(1);
		vi.useFakeTimers();
		// triggerHandler runs the bound handler without jsdom following the
		// target="_blank" anchor.
		$open.triggerHandler('click');
		// Hand-off swaps to a spinner + notice and holds the modal for a
		// forced beat (1200ms) before teardown — gives the operator a clear
		// signal a new tab is launching.
		expect(window.$('.ffc-schedule-exception-spinner').length).toBe(1);
		expect(window.$('.ffc-schedule-exception-modal').length).toBe(1);
		vi.advanceTimersByTime(1200);
		expect(window.$('.ffc-schedule-exception-modal').length).toBe(0);
		vi.useRealTimers();
	});
});

// ----------------------------------------------------------------------
// info-screen section builders + status messages (ffc-csv-info-screen.js)
// ----------------------------------------------------------------------

describe('csv-info-screen — section builders', () => {
	async function renderInfoWith(info) {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: info } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
	}

	it('renders all restriction list items (password, allowlist, denylist, ticket)', async () => {
		await renderInfoWith(defaultInfo({
			restrictions: { password: true, allowlist: true, denylist: true, ticket: true },
		}));
		expect(window.$('.ffc-info-list-restrictions li').length).toBe(4);
	});

	it('omits the restrictions section entirely when none are active', async () => {
		await renderInfoWith(defaultInfo({
			restrictions: { password: false, allowlist: false, denylist: false, ticket: false },
		}));
		expect(window.$('.ffc-info-list-restrictions').length).toBe(0);
	});

	it('omits the restrictions section when restrictions is null', async () => {
		await renderInfoWith(defaultInfo({ restrictions: null }));
		expect(window.$('.ffc-info-list-restrictions').length).toBe(0);
	});

	it('omits the datetime section when there are no dates or times', async () => {
		await renderInfoWith(defaultInfo({
			datetime: { has_dates: false, has_times: false },
		}));
		expect(window.$('.ffc-info-screen').text()).not.toContain('Availability');
	});

	it('renders GPS locations as map links', async () => {
		await renderInfoWith(defaultInfo({
			geolocation: {
				enabled: true,
				gps_enabled: true,
				gps_locations: [
					{ name: 'HQ', maps_url: 'https://maps.example/hq' },
					{ name: 'Annex', maps_url: 'https://maps.example/annex' },
				],
			},
		}));
		const links = window.$('.ffc-info-list-locations a');
		expect(links.length).toBe(2);
		expect(links.eq(0).attr('href')).toBe('https://maps.example/hq');
		expect(links.eq(0).text()).toBe('HQ');
	});

	it('renders the generic "geolocation enabled" link when GPS is custom (no named locations)', async () => {
		await renderInfoWith(defaultInfo({
			geolocation: { enabled: true, gps_enabled: true, gps_locations: [], gps_custom: true },
		}));
		expect(window.$('.ffc-info-list-locations').length).toBe(0);
		expect(window.$('.ffc-info-value a[href="https://www.google.com/maps"]').length).toBe(1);
	});

	it('renders IP locations as map links', async () => {
		await renderInfoWith(defaultInfo({
			geolocation: {
				enabled: true,
				ip_enabled: true,
				ip_locations: [{ name: 'Office IP', maps_url: 'https://maps.example/ip' }],
			},
		}));
		const links = window.$('.ffc-info-list-locations a');
		expect(links.length).toBe(1);
		expect(links.eq(0).attr('href')).toBe('https://maps.example/ip');
	});

	it('renders the generic IP-enabled link when IP is custom (no named locations)', async () => {
		await renderInfoWith(defaultInfo({
			geolocation: { enabled: true, ip_enabled: true, ip_locations: [], ip_custom: true },
		}));
		expect(window.$('.ffc-info-value a[href="https://www.google.com/maps"]').length).toBe(1);
	});

	it('omits the geolocation section when geo is disabled', async () => {
		await renderInfoWith(defaultInfo({ geolocation: { enabled: false } }));
		expect(window.$('.ffc-info-list-locations').length).toBe(0);
	});

	it('renders the quiz section with passing score and a numeric max attempts', async () => {
		await renderInfoWith(defaultInfo({
			quiz: { enabled: true, passing_score: 70, max_attempts: 3 },
		}));
		const text = window.$('.ffc-info-screen').text();
		expect(text).toContain('70%');
		expect(text).toContain('3');
	});

	it('renders "Unlimited" for the quiz max attempts when max_attempts <= 0', async () => {
		await renderInfoWith(defaultInfo({
			quiz: { enabled: true, passing_score: 50, max_attempts: 0 },
		}));
		expect(window.$('.ffc-info-screen').text()).toContain('Unlimited');
	});
});

describe('csv-info-screen — status messages + disabled button variants', () => {
	async function renderInfoWith(info) {
		mountContainer();
		await loadAndReady();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: info } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
	}

	function infoWithStatus(statusOverrides) {
		return defaultInfo({
			status: Object.assign({ has_end_date: true, can_preview_cert: false, can_download: false }, statusOverrides),
		});
	}

	it('shows the "form active until" message for reason=active', async () => {
		await renderInfoWith(infoWithStatus({
			download_blocked_reason: 'active',
			end_date_formatted: '31/12/2026',
		}));
		expect(window.$('.ffc-notice.ffc-notice-info').length).toBe(1);
		expect(window.$('.ffc-notice.ffc-notice-info').text().length).toBeGreaterThan(0);
	});

	it('renders the status as the shared notice: a note, its icon, text never markup, no inline style (#1842)', async () => {
		await renderInfoWith(infoWithStatus({
			download_blocked_reason: 'active',
			end_date_formatted: '<img src=x onerror=alert(1)>',
		}));
		const notice = document.querySelector('.ffc-notice.ffc-notice-info');
		expect(notice.getAttribute('role')).toBe('note');
		expect(notice.querySelector('.ffc-notice-icon.ffc-icon-clock')).not.toBeNull();
		expect(notice.querySelector('img')).toBeNull();
		expect(notice.textContent).toContain('<img src=x onerror=alert(1)>');
		expect(notice.outerHTML).not.toContain('style=');
	});

	it('shows the before-start message when reason=active and before_start is true', async () => {
		await renderInfoWith(infoWithStatus({
			download_blocked_reason: 'active',
			before_start: true,
			start_date_formatted: '01/01/2027',
		}));
		expect(window.$('.ffc-notice.ffc-notice-info').text()).toContain('01/01/2027');
	});

	it('shows the quota-exhausted warning for reason=quota_exhausted', async () => {
		await renderInfoWith(infoWithStatus({ download_blocked_reason: 'quota_exhausted' }));
		expect(window.$('.ffc-notice.ffc-notice-warning').length).toBeGreaterThanOrEqual(1);
	});

	it('shows the download-disabled info message for reason=download_disabled', async () => {
		await renderInfoWith(infoWithStatus({ download_blocked_reason: 'download_disabled' }));
		expect(window.$('.ffc-notice.ffc-notice-info').length).toBe(1);
	});

	it('shows the download-ready success message when no blocked reason', async () => {
		await renderInfoWith(infoWithStatus({ can_download: true }));
		expect(window.$('.ffc-notice.ffc-notice-success').length).toBe(1);
	});

	it('suppresses the status message (returns empty) for reason=no_end_date', async () => {
		await renderInfoWith(infoWithStatus({ has_end_date: false, download_blocked_reason: 'no_end_date' }));
		expect(window.$('.ffc-notice.ffc-notice-info').length).toBe(0);
		expect(window.$('.ffc-notice.ffc-notice-success').length).toBe(0);
	});

	it('renders the admin-disabled cert-preview button (disabled)', async () => {
		await renderInfoWith(infoWithStatus({ cert_preview_disabled_by_admin: true }));
		const $btn = window.$('.ffc-btn-cert-preview');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(true);
	});

	it('puts Preview Certificate right before Download CSV while the form is open (#2682)', async () => {
		await renderInfoWith(infoWithStatus({
			download_blocked_reason: 'active',
			can_preview_cert: true,
			can_extend_end: true,
			can_schedule_exception: true,
		}));
		const buttons = Array.from(document.querySelectorAll('.ffc-info-actions button'));
		const preview = buttons.findIndex((b) => b.classList.contains('ffc-btn-cert-preview'));
		const download = buttons.findIndex((b) => b.classList.contains('ffc-btn-download-csv'));
		expect(preview).toBeGreaterThan(-1);
		expect(buttons[preview].disabled).toBe(false);
		expect(buttons[download].disabled).toBe(true);
		expect(download).toBe(preview + 1);
	});

	it('leaves only Download CSV once the form has ended, even when the admin turned the preview off (#2682)', async () => {
		await renderInfoWith(infoWithStatus({ form_ended: true, can_download: true, cert_preview_disabled_by_admin: true }));
		expect(window.$('.ffc-btn-cert-preview').length).toBe(0);
		expect(window.$('.ffc-btn-download-csv').prop('disabled')).toBe(false);
	});

	it('renders the open-early button (enabled) when can_open_early', async () => {
		await renderInfoWith(infoWithStatus({ can_open_early: true }));
		const $btn = window.$('.ffc-btn-open-early');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(false);
	});

	it('renders the admin-disabled open-early button when start_early_disabled_by_admin', async () => {
		await renderInfoWith(infoWithStatus({ start_early_disabled_by_admin: true }));
		const $btn = window.$('.ffc-btn-open-early');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(true);
	});

	it('renders the extend-end button (enabled) when can_extend_end', async () => {
		await renderInfoWith(infoWithStatus({ can_extend_end: true }));
		const $btn = window.$('.ffc-btn-extend-end');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(false);
	});

	it('renders the admin-disabled extend-end button when extend_end_disabled_by_admin', async () => {
		await renderInfoWith(infoWithStatus({ extend_end_disabled_by_admin: true }));
		const $btn = window.$('.ffc-btn-extend-end');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(true);
	});

	it('renders postpone disabled with a focusable reason at the last minute of the day (#2341)', async () => {
		await renderInfoWith(infoWithStatus({ extend_end_last_minute: true }));
		const $btn = window.$('.ffc-btn-extend-end');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(true);
		expect($btn.attr('title')).toBeUndefined();

		const toggle = document.querySelector('.ffc-action-reason-toggle');
		expect(toggle).not.toBeNull();
		expect(toggle.disabled).toBe(false);
		expect(toggle.classList.contains('ffc-icon-info')).toBe(true);
		expect(toggle.getAttribute('aria-label')).toContain('Postpone close');
		const note = document.getElementById(toggle.getAttribute('aria-controls'));
		expect(note.getAttribute('role')).toBe('status');
		expect(note.hidden).toBe(true);
		expect(note.textContent).toContain('23:59');

		toggle.click();
		expect(note.hidden).toBe(false);
		expect(toggle.getAttribute('aria-expanded')).toBe('true');
		toggle.click();
		expect(note.hidden).toBe(true);
	});

	// #1881 — the screen's buttons are the `.ffc-btn` family: each carries
	// its category, its registry icon and the hook class its handler binds.
	const FAMILY = [
		['.ffc-btn-cert-preview', 'neutral', 'eye'],
		['.ffc-btn-open-early', 'caution', 'clock'],
		['.ffc-btn-extend-end', 'caution', 'calendar-check'],
		['.ffc-btn-schedule-exception', 'caution', 'user-clock'],
		['.ffc-btn-download-csv', 'primary', 'download'],
		['.ffc-info-back', 'neutral', 'chevron-left'],
	];

	function expectFamily($btn, category, icon) {
		expect($btn.length).toBe(1);
		expect($btn.is('button')).toBe(true);
		expect($btn.attr('type')).toBe('button');
		expect($btn.hasClass('ffc-btn')).toBe(true);
		expect($btn.hasClass('ffc-btn-' + category)).toBe(true);
		expect($btn.hasClass('ffc-icon-' + icon)).toBe(true);
		expect($btn.attr('class')).not.toMatch(/ffc-info-btn/);
		expect($btn.attr('style')).toBeUndefined();
	}

	it('draws every enabled action as a family button with its category, icon and hook', async () => {
		await renderInfoWith(infoWithStatus({
			can_preview_cert: true,
			can_open_early: true,
			can_extend_end: true,
			can_schedule_exception: true,
			can_download: true,
		}));
		FAMILY.forEach(([hook, category, icon]) => {
			const $btn = window.$(hook);
			expectFamily($btn, category, icon);
			if (hook !== '.ffc-info-back') {
				expect($btn.prop('disabled')).toBe(false);
				expect($btn.closest('.ffc-info-actions').length).toBe(1);
			}
		});
		// The tooltips travel as attributes, the label as text.
		expect(window.$('.ffc-btn-open-early').attr('title').length).toBeGreaterThan(0);
		expect(window.$('.ffc-btn-download-csv').text()).toBe('Download CSV');
		expect(window.$('.ffc-info-back').text()).toBe('Back');
		expect(window.$('.ffc-info-back-arrow').length).toBe(0);
	});

	it('keeps the category and icon on the admin-disabled variants', async () => {
		await renderInfoWith(infoWithStatus({
			cert_preview_disabled_by_admin: true,
			start_early_disabled_by_admin: true,
			extend_end_disabled_by_admin: true,
			csv_download_disabled_by_admin: true,
		}));
		FAMILY.filter(([hook]) => hook !== '.ffc-btn-schedule-exception' && hook !== '.ffc-info-back')
			.forEach(([hook, category, icon]) => {
				const $btn = window.$(hook);
				expectFamily($btn, category, icon);
				expect($btn.prop('disabled')).toBe(true);
				// #2341: the reason is behind the info button, never a title.
				expect($btn.attr('title')).toBeUndefined();
				const $pair = $btn.closest('.ffc-action-with-reason');
				expect($pair.length).toBe(1);
				const toggle = $pair.find('.ffc-action-reason-toggle')[0];
				const note = document.getElementById(toggle.getAttribute('aria-controls'));
				expect(note.textContent).toContain('administrator turned off');
			});
	});

	it('gives a blocked download the status notice\'s reason behind the info button (#2341)', async () => {
		await renderInfoWith(infoWithStatus({ download_blocked_reason: 'quota_exhausted' }));
		const $btn = window.$('.ffc-btn-download-csv');
		expect($btn.prop('disabled')).toBe(true);
		const toggle = $btn.closest('.ffc-action-with-reason').find('.ffc-action-reason-toggle')[0];
		const note = document.getElementById(toggle.getAttribute('aria-controls'));
		expect(note.textContent).toContain('quota');
	});

	it('moves the focus to the new screen\'s heading after it renders (#2341)', async () => {
		await renderInfoWith(infoWithStatus({ can_download: true }));
		const heading = document.querySelector('.ffc-info-header h2');
		expect(document.activeElement).toBe(heading);
		expect(heading.getAttribute('tabindex')).toBe('-1');
	});

	it('renders the admin-disabled download button when csv_download_disabled_by_admin', async () => {
		await renderInfoWith(infoWithStatus({ csv_download_disabled_by_admin: true }));
		const $btn = window.$('.ffc-btn-download-csv');
		expect($btn.length).toBe(1);
		expect($btn.prop('disabled')).toBe(true);
	});
});

// ----------------------------------------------------------------------
// FFC.Csv overlay helpers (showOverlay / updateProgress / updateStatus /
// showError) — exercised directly via the published window.FFC.Csv API.
// ----------------------------------------------------------------------

describe('csv-download — overlay helpers', () => {
	async function api() {
		mountContainer();
		await loadAndReady();
		return window.FFC.Csv;
	}

	it('showOverlay removes a pre-existing overlay before re-mounting', async () => {
		const csv = await api();
		csv.showOverlay('First');
		expect(window.$('.ffc-csv-progress-overlay').length).toBe(1);
		// A second call must tear the first one down (the if(api.$overlay) branch).
		csv.showOverlay('Second');
		expect(window.$('.ffc-csv-progress-overlay').length).toBe(1);
		expect(window.$('.ffc-csv-progress-status').text()).toBe('Second');
		csv.hideOverlay();
	});

	it('updateProgress is a no-op when no overlay is mounted', async () => {
		const csv = await api();
		csv.hideOverlay();
		// Should not throw with no overlay present.
		expect(() => csv.updateProgress(5, 10)).not.toThrow();
		expect(window.$('.ffc-csv-progress-overlay').length).toBe(0);
	});

	it('updateProgress fills the bar to the computed percentage when an overlay exists', async () => {
		const csv = await api();
		csv.showOverlay('Working');
		csv.updateProgress(3, 12);
		expect(window.$('.ffc-csv-progress-percent').text()).toBe('25 %');
		csv.hideOverlay();
	});

	it('updateStatus is a no-op when no overlay is mounted', async () => {
		const csv = await api();
		csv.hideOverlay();
		expect(() => csv.updateStatus('hi')).not.toThrow();
	});

	it('updateStatus updates the overlay status text when an overlay exists', async () => {
		const csv = await api();
		csv.showOverlay('Working');
		csv.updateStatus('Almost there');
		expect(window.$('.ffc-csv-progress-status').text()).toBe('Almost there');
		csv.hideOverlay();
	});

	it('showError keeps the error on screen until it is closed, and gives the focus back', async () => {
		const csv = await api();
		const trigger = document.createElement('button');
		document.body.appendChild(trigger);
		trigger.focus();
		csv.showOverlay('Working');
		vi.useFakeTimers();
		try {
			csv.showError('Boom');
			expect(window.$('.ffc-csv-progress-error').text()).toBe('Boom');
			expect(window.$('.ffc-csv-progress-error').attr('role')).toBe('alert');
			expect(window.$('.ffc-csv-progress-bar-fill').hasClass('ffc-csv-error')).toBe(true);
			// A message that vanished after 4 s could go unread (#2344).
			vi.advanceTimersByTime(10000);
			expect(window.$('.ffc-csv-progress-overlay').length).toBe(1);
			expect(document.activeElement).toBe(window.$('.ffc-csv-progress-close')[0]);
			window.$('.ffc-csv-progress-close').trigger('click');
			vi.advanceTimersByTime(400);
			expect(window.$('.ffc-csv-progress-overlay').length).toBe(0);
			expect(document.activeElement).toBe(trigger);
		} finally {
			vi.useRealTimers();
			trigger.remove();
		}
	});

	it('showError is a no-op (beyond clearing the safety timer) when no overlay exists', async () => {
		const csv = await api();
		csv.hideOverlay();
		expect(() => csv.showError('nope')).not.toThrow();
		expect(window.$('.ffc-csv-progress-error').length).toBe(0);
	});
});

describe('csv-download — event schedule (reference) section', () => {
	async function reachInfoScreen(statusExtra) {
		mountContainer();
		await loadAndReady();
		const info = defaultInfo();
		info.status = { ...info.status, ...statusExtra };
		const postSpy = vi.spyOn(window.$, 'ajax');
		postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: info } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
		return postSpy;
	}

	it('renders a Reference column in the joint table when it differs from the access window', async () => {
		await reachInfoScreen({
			schedule_window_start:   '14:30',
			schedule_window_end:     '23:00',
			schedule_baseline_start: '00:00',
			schedule_baseline_end:   '23:59',
		});
		const $sec = window.$('.ffc-info-availability-schedule');
		expect($sec.length).toBe(1);
		// Two-column header (Access / Reference) present.
		expect($sec.find('table.ffc-info-table thead th').length).toBe(3);
		const text = $sec.text();
		// Reference baseline times shown alongside the access window.
		expect(text).toContain('00:00');
		expect(text).toContain('23:59');
		// The note clarifies the reference column is not the access window.
		expect($sec.find('.ffc-info-schedule-ref-note').length).toBe(1);
	});

	it('shows a single column (no Reference) when the schedule equals the access window', async () => {
		await reachInfoScreen({
			schedule_window_start:   '08:00',
			schedule_window_end:     '18:00',
			schedule_baseline_start: '08:00',
			schedule_baseline_end:   '18:00',
		});
		const $sec = window.$('.ffc-info-availability-schedule');
		expect($sec.length).toBe(1); // availability still rendered
		// No two-column header, no reference note.
		expect($sec.find('table.ffc-info-table thead').length).toBe(0);
		expect($sec.find('.ffc-info-schedule-ref-note').length).toBe(0);
	});

	it('shows a single column (no Reference) when no baseline is provided', async () => {
		await reachInfoScreen({});
		const $sec = window.$('.ffc-info-availability-schedule');
		expect($sec.length).toBe(1);
		expect($sec.find('.ffc-info-schedule-ref-note').length).toBe(0);
	});
});

describe('csv-download — summary consolidation + joint table', () => {
	async function reachInfoScreen(infoOverride) {
		mountContainer();
		await loadAndReady();
		const postSpy = vi.spyOn(window.$, 'ajax');
		postSpy.mockImplementationOnce(() => postChain({ done: { success: true, data: infoOverride || defaultInfo() } }));
		window.$('.ffc-public-csv-download form').trigger('submit');
		await flush();
		return postSpy;
	}

	it('renders the download quota inside the summary section (not a standalone card)', async () => {
		await reachInfoScreen(defaultInfo({ csv: { count: 3, limit: 10 } }));
		// Quota lives in the summary now.
		expect(window.$('.ffc-info-summary').text()).toContain('3 of 10 used');
		// No separate section heading just for the CSV download quota.
		const headings = window.$('.ffc-info-section h3').map(function () { return window.$(this).text(); }).get();
		expect(headings).not.toContain('CSV Download');
	});

	it('puts date rows in the Access column only (em-dash under Reference) in the joint table', async () => {
		await reachInfoScreen(defaultInfo({
			status: {
				has_end_date: true,
				schedule_window_start:   '14:30',
				schedule_window_end:     '23:00',
				schedule_baseline_start: '00:00',
				schedule_baseline_end:   '23:59',
			},
		}));
		const $tbl = window.$('.ffc-info-availability-schedule table.ffc-info-table');
		expect($tbl.length).toBe(1);
		// Date rows (2) contribute the only em-dash cells (Reference side).
		expect($tbl.find('.ffc-info-table-dash').length).toBe(2);
	});
});
