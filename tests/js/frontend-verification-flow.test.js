// Sprint E coverage for `assets/js/ffc-frontend.js` — covers paths that
// `frontend-form-submission.test.js` left out:
//
//   - handleMagicLinkVerification (load-time AJAX driven by token in
//     data attribute / hash / query string / no-token bail).
//   - displayVerificationResult legacy fallback (no `html` field).
//   - showVerificationError (rendered after a magic-link failure).
//   - .ffc-verification-form submit — empty / valid / refresh_captcha /
//     network error.
//   - .ffc-manual-verify-btn click — reloads the page, carrying the typed
//     code in sessionStorage, never firing the PDF handler (#1893).
//   - prefillAuthCode — the reloaded form receives that code.
//   - PDF download button — happy path + missing generator branch +
//     JSON parse error.
//   - textarea auto-resize on input.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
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

// Poll until `fn()` is truthy or the timeout elapses. The magic-link handler
// is wrapped in setTimeout(100) and then runs an async AJAX chain, so a fixed
// sleep races under CI load (it lost the race intermittently). Polling resolves
// as soon as the expected DOM/call appears and only waits the full window when
// it genuinely never happens.
async function waitFor(fn, { timeout = 1500, interval = 10 } = {}) {
	const start = Date.now();
	while (Date.now() - start < timeout) {
		if (fn()) return;
		await new Promise((r) => setTimeout(r, interval));
	}
}


beforeAll(async () => {
	window.ffcAjax = {
		ajax_url: '/wp-admin/admin-ajax.php',
		nonce: 'test-nonce',
		strings: {
			fillRequired: 'Please fill all required fields',
			processing: 'Processing…',
			error: 'Error',
			connectionError: 'Connection error',
			certificateValid: 'Document Valid!',
			certificateInvalid: 'Document Invalid',
			formTitle: 'Form',
			authCode: 'Auth Code',
			issueDate: 'Issue Date',
			downloadPDF: 'Download PDF',
			tryManually: 'Or try manual verification',
			enterAuthCode: 'Enter auth code',
			verify: 'Verify',
			enterCode: 'Please enter the code',
			pdfLibrariesFailed: 'PDF generation not available',
		},
	};
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-field-behaviours.js');
	loadScript('assets/js/ffc-frontend-helpers.js');
	loadScript('assets/js/ffc-frontend.js');
	await new Promise((r) => setTimeout(r, 0));
});

beforeEach(() => {
	document.body.innerHTML = '';
	window.history.replaceState({}, '', '/');
	window.location.hash = '';
});

afterEach(async () => {
	// Every loadScript() of ffc-frontend.js queues the magic-link check
	// behind setTimeout(100). A test that resolves sooner leaves it pending:
	// it then fires inside the next test, against that test's spies, or after
	// the file's jsdom is torn down ("window is not defined"). Let it fire
	// here, while this test's window and mocks still stand.
	await new Promise((r) => setTimeout(r, 150));
	vi.restoreAllMocks();
});

// ----------------------------------------------------------------------
// handleMagicLinkVerification — load-time AJAX
// ----------------------------------------------------------------------

describe('frontend.handleMagicLinkVerification', () => {
	// The load-time handler is wrapped in setTimeout(100ms). The
	// $(document).ready() block also fires once during the test file's
	// beforeAll. We invoke the same flow by triggering displayVerification
	// indirectly via a reloaded script — but the cleanest path is to
	// simulate the manual route: the IIFE registers a submit handler on
	// .ffc-verification-form which goes through the same code paths.
	// Here we cover the documented branches by exercising the handler
	// directly via reloading inside a token-bearing fixture.

	function mountContainer({ withToken = false, tokenInHash = false, tokenInQuery = false } = {}) {
		const dataAttr = withToken ? 'data-token="magic-token"' : '';
		document.body.innerHTML = `
			<div class="ffc-magic-link-container" ${dataAttr}>
				<div class="ffc-verification-manual">manual form</div>
				<div class="ffc-verify-loading" style="display:none">loading</div>
			</div>
		`;
		if (tokenInHash) {
			window.location.hash = 'token=hash-token';
		}
		if (tokenInQuery) {
			window.history.replaceState({}, '', '/?token=query-token');
		}
	}

	it('bails when no container is present (no AJAX fired)', async () => {
		// No fixture mounted — the load-time handler bails. Just re-load
		// to trigger another pass and assert nothing throws.
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		loadScript('assets/js/ffc-frontend.js');
		// The ready() callback fires next microtask; let it run.
		return new Promise((r) => setTimeout(r, 0)).then(() => {
			// Magic link verification uses setTimeout(100) before checking —
			// but with no container it bails immediately. Some AJAX may
			// still fire for the form-submission path. Assert that the
			// magic-link action specifically wasn't called.
			const magicCalls = postSpy.mock.calls.filter(
				(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
			);
			expect(magicCalls).toEqual([]);
		});
	});

	it('reads token from data-token attribute and POSTs ffc_verify_magic_token', async () => {
		mountContainer({ withToken: true });
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		loadScript('assets/js/ffc-frontend.js');
		// The handler is wrapped in setTimeout(100); poll until it fires.
		await waitFor(() => postSpy.mock.calls.some(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		));

		const calls = postSpy.mock.calls.filter(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		);
		expect(calls.length).toBeGreaterThan(0);
		expect(calls[0][1].token).toBe('magic-token');
	});

	it('falls back to the hash token when no data-token is set', async () => {
		mountContainer({ tokenInHash: true });
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => postSpy.mock.calls.some(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		));

		const calls = postSpy.mock.calls.filter(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		);
		expect(calls[0][1].token).toBe('hash-token');
	});

	it('falls back to the query-string token when no data-token or hash', async () => {
		mountContainer({ tokenInQuery: true });
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => postSpy.mock.calls.some(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		));

		const calls = postSpy.mock.calls.filter(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		);
		expect(calls[0][1].token).toBe('query-token');
	});

	it('returns without calling AJAX when there is no token anywhere', async () => {
		mountContainer({});
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		loadScript('assets/js/ffc-frontend.js');
		await new Promise((r) => setTimeout(r, 120));

		const calls = postSpy.mock.calls.filter(
			(c) => c[1] && c[1].action === 'ffc_verify_magic_token',
		);
		expect(calls).toEqual([]);
	});

	it('on AJAX error: shows the connection-error message via showVerificationError', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-verification-error').length === 1);

		// showVerificationError replaces container HTML with .ffc-verification-error.
		expect(window.$('.ffc-verification-error').length).toBe(1);

		// The manual Verify button is a family button (#1880): primary, the
		// check icon, and the verify handler's hook. Never the PDF handler's
		// `ffc-download-btn` hook, or one click runs both (#1893).
		const $verify = window.$('.ffc-verification-error button');
		expect($verify.length).toBe(1);
		['ffc-btn', 'ffc-btn-primary', 'ffc-icon-checkmark', 'ffc-manual-verify-btn']
			.forEach((cls) => expect($verify.hasClass(cls)).toBe(true));
		expect($verify.hasClass('ffc-download-btn')).toBe(false);
		expect($verify.hasClass('ffc-download-pdf-btn')).toBe(false);
		expect($verify.text()).toBe('Verify');
	});

	it('on success=false: surfaces the server message', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Token expired' } } }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-verification-error').length === 1);

		expect(window.$('.ffc-verification-error').text()).toContain('Token expired');
	});

	it('on success=true with html: writes server HTML directly into the container', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: { html: '<div class="result">Valid!</div>' },
			} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-magic-link-container .result').length === 1);

		expect(window.$('.ffc-magic-link-container .result').text()).toBe('Valid!');
	});

	it('on success=true with html + pdf_data: writes data-pdf-data on download buttons', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: '<button class="ffc-download-pdf-btn">PDF</button>',
					pdf_data: { template: 'A', form_title: 'T' },
				},
			} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-download-pdf-btn').length === 1);

		const $btn = window.$('.ffc-download-pdf-btn');
		expect($btn.length).toBe(1);
		expect(JSON.parse($btn.attr('data-pdf-data'))).toEqual({ template: 'A', form_title: 'T' });
	});

	it('on success=true legacy (no html): renders the success block from fields', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					form_title: 'My Form',
					auth_code: 'AAAA-1111',
					submission_date: '2026-05-01',
					template: 'tpl',
				},
			} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-magic-link-container .ffc-verification-success').length === 1);

		const $container = window.$('.ffc-magic-link-container');
		expect($container.find('.ffc-verification-success').length).toBe(1);
		expect($container.text()).toContain('My Form');
		expect($container.text()).toContain('AAAA-1111');
		// Download button gets the pdf_data shape composed from legacy fields.
		const $btn = $container.find('.ffc-download-pdf-btn');
		expect($btn.length).toBe(1);
		// A family button (#1880): primary with the download icon, the hook kept.
		['ffc-btn', 'ffc-btn-primary', 'ffc-icon-download'].forEach((cls) => expect($btn.hasClass(cls)).toBe(true));
		expect(JSON.parse($btn.attr('data-pdf-data'))).toMatchObject({ template: 'tpl', form_title: 'My Form' });
	});

	it('legacy block renders the certificate preview when html_preview is present', async () => {
		mountContainer({ withToken: true });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					form_title: 'My Form',
					html_preview: '<span class="preview-content">PREVIEW</span>',
				},
			} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-certificate-preview').length === 1);

		expect(window.$('.ffc-certificate-preview .preview-content').text()).toBe('PREVIEW');
	});
});

// ----------------------------------------------------------------------
// .ffc-verification-form submit
// ----------------------------------------------------------------------

describe('frontend.verificationForm submit', () => {
	function mountForm() {
		document.body.innerHTML = `
			<div class="ffc-verification-container">
				<form class="ffc-verification-form">
					<div class="ffc-form-field">
						<input type="text" name="ffc_auth_code" value="" />
					</div>
					<input type="text" name="ffc_captcha_ans" value="abc" />
					<input type="hidden" name="ffc_captcha_hash" value="hash-1" />
					<input type="hidden" name="ffc_honeypot_trap" value="" />
					<span class="ffc-captcha-label-text">Original</span>
					<button type="submit">Verify</button>
				</form>
			</div>
		`;
	}

	it('shows an accessible alert when authCode is empty', async () => {
		mountForm();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		expect(postSpy).not.toHaveBeenCalled();
		expect(window.$('[data-ffc-notice="accessible-alert"]').length).toBe(1);
	});

	it('POSTs ffc_verify_certificate with the serialized form when authCode is set', async () => {
		mountForm();
		window.$('input[name="ffc_auth_code"]').val('AAAA-1111');
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		// Previous tests have re-loaded ffc-frontend.js several times, each
		// installing its own delegate on $(document). The submit fires all
		// of them; each call carries the same payload. Assert on the first
		// captured call rather than the call count.
		expect(postSpy).toHaveBeenCalled();
		const sent = postSpy.mock.calls[0][1];
		expect(typeof sent).toBe('string');
		expect(sent).toContain('action=ffc_verify_certificate');
		expect(sent).toContain('ffc_auth_code=AAAA-1111');
		expect(sent).toContain('ffc_captcha_ans=abc');
		expect(sent).toContain('ffc_captcha_hash=hash-1');
	});

	/**
	 * The defect this replaces (#1305).
	 *
	 * The handler used to build its payload from four named inputs, two of them
	 * the math captcha's. ALTCHA posts a single field named `altcha`, which
	 * appeared in no list — so a visitor who had just watched the widget turn
	 * green was told "Please complete the verification", every time, on every
	 * browser, because the proof was never sent.
	 *
	 * The field is reachable by `serialize()` because the widget is registered
	 * without a shadow root, so its hidden input sits in the light DOM inside
	 * the form. That is asserted here with a plain input of the same name: what
	 * this test pins is that the handler sends WHATEVER the form carries, which
	 * is the property that stops the next provider from being forgotten too.
	 */
	it('sends a provider field the old hand-written list never knew about', async () => {
		mountForm();
		window.$('.ffc-verification-form').append('<input type="hidden" name="altcha" value="eyJhbGciOiJ9" />');
		window.$('input[name="ffc_auth_code"]').val('AAAA-1111');
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		expect(postSpy.mock.calls[0][1]).toContain('altcha=eyJhbGciOiJ9');
	});

	it('trims the code in place, so what is submitted is what the visitor sees', async () => {
		mountForm();
		window.$('input[name="ffc_auth_code"]').val('  AAAA-1111  ');
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		expect(window.$('input[name="ffc_auth_code"]').val()).toBe('AAAA-1111');
		expect(postSpy.mock.calls[0][1]).toContain('ffc_auth_code=AAAA-1111');
	});

	/**
	 * The public CSV download's form carries the same class and is a NATIVE
	 * post to admin-post.php — the no-JavaScript path #1053 documents. Both
	 * shortcodes can share a page, and then this delegated handler sees it.
	 *
	 * Before the guard it called `preventDefault()` and then threw on
	 * `undefined.trim()`, leaving the form dead; with the serialized payload it
	 * would have been worse, posting that form's fields to
	 * `ffc_verify_certificate`.
	 */
	it('lets a verification-class form without an auth code submit natively', async () => {
		document.body.innerHTML = `
			<form class="ffc-verification-form" method="post" action="/wp-admin/admin-post.php">
				<input type="hidden" name="action" value="ffc_public_csv_download" />
				<input type="number" name="form_id" value="7" />
			</form>
		`;
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		const submitEvent = window.$.Event('submit');

		window.$('.ffc-verification-form').trigger(submitEvent);
		await flush();

		expect(postSpy).not.toHaveBeenCalled();
		expect(submitEvent.isDefaultPrevented()).toBe(false);
	});

	it('refreshes the captcha when response.data.refresh_captcha is set', async () => {
		mountForm();
		window.$('input[name="ffc_auth_code"]').val('CODE');
		// `provider` is what the server actually sends — `with_fresh_challenge()`
		// merges the strategy's own `challenge_payload()`, and the client
		// dispatches on it (#1305).
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: false,
				data: {
					refresh_captcha: true,
					provider: 'math',
					new_label: 'New Question',
					new_hash: 'new-hash',
					message: 'Wrong captcha',
				},
			} }));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		expect(window.$('.ffc-captcha-label-text').text()).toBe('New Question');
		expect(window.$('input[name="ffc_captcha_hash"]').val()).toBe('new-hash');
		expect(window.$('[data-ffc-notice="verify-error"]').text()).toContain('Wrong captcha');
	});

	it('on network error: shows the connection-error alert', async () => {
		mountForm();
		window.$('input[name="ffc_auth_code"]').val('CODE');
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		expect(window.$('[data-ffc-notice="accessible-alert"]').text()).toContain('Connection error');
	});

	it('on success: routes the resolved data into displayVerificationResult', async () => {
		mountForm();
		window.$('input[name="ffc_auth_code"]').val('CODE');
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: { html: '<div class="verify-ok">Valid certificate</div>' },
			} }));

		window.$('.ffc-verification-form').trigger('submit');
		await flush();

		// displayVerificationResult wrote the server html into the container.
		expect(window.$('.ffc-verification-container .verify-ok').text()).toBe('Valid certificate');
	});
});

// ----------------------------------------------------------------------
// .ffc-download-pdf-btn click
// ----------------------------------------------------------------------

describe('frontend.downloadPdfBtn', () => {
	it('calls window.FFC.PdfGenerator.generatePDF with parsed data + filename', async () => {
		document.body.innerHTML = `
			<div>
				<button class="ffc-download-pdf-btn"
					data-pdf-data='{"filename":"my.pdf","template":"x"}'>PDF</button>
			</div>
		`;
		window.FFC = window.FFC || {};
		window.FFC.PdfGenerator = Object.assign({}, window.FFC.PdfGenerator, { generatePDF: vi.fn() });

		window.$('.ffc-download-pdf-btn').trigger('click');
		await flush();

		expect(window.FFC.PdfGenerator.generatePDF).toHaveBeenCalledWith(
			{ filename: 'my.pdf', template: 'x' },
			'my.pdf',
		);
	});

	it('shows an alert when window.FFC.PdfGenerator.generatePDF is not a function', async () => {
		document.body.innerHTML = `
			<div>
				<button class="ffc-download-pdf-btn"
					data-pdf-data='{"template":"x"}'>PDF</button>
			</div>
		`;
		if (window.FFC) { delete window.FFC.PdfGenerator; }

		window.$('.ffc-download-pdf-btn').trigger('click');
		await flush();

		expect(window.$('[data-ffc-notice="accessible-alert"]').text()).toContain('PDF generation not available');
	});

	it('catches malformed JSON and surfaces an alert', async () => {
		document.body.innerHTML = `
			<div>
				<button class="ffc-download-pdf-btn" data-pdf-data='{invalid json}'>PDF</button>
			</div>
		`;

		// Silence the console.error noise from the catch.
		vi.spyOn(console, 'error').mockImplementation(() => {});
		window.$('.ffc-download-pdf-btn').trigger('click');
		await flush();

		expect(window.$('[data-ffc-notice="accessible-alert"]').length).toBe(1);
	});
});

// ----------------------------------------------------------------------
// .ffc-manual-verify-btn click — reloads via location.href assignment
// ----------------------------------------------------------------------

describe('frontend.manualVerifyBtn', () => {
	const PREFILL_KEY = 'ffc_verify_auth_code';
	let original;
	let stub;

	// jsdom's Location is a host object; replace it wholesale with a plain
	// stub so href assignments are observable and nothing navigates.
	function stubLocation() {
		original = window.location;
		stub = { pathname: '/some/path', href: '/initial', hash: '', search: '' };
		Object.defineProperty(window, 'location', { configurable: true, value: stub, writable: true });
	}

	function restoreLocation() {
		Object.defineProperty(window, 'location', { configurable: true, value: original, writable: true });
	}

	// The card as showVerificationError() renders it after a failed magic link.
	async function mountErrorCard() {
		document.body.innerHTML = `
			<div class="ffc-magic-link-container" data-token="magic-token">
				<div class="ffc-verification-manual">manual form</div>
				<div class="ffc-verify-loading" style="display:none">loading</div>
			</div>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));
		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-manual-verify-btn').length === 1);
	}

	beforeEach(() => {
		window.sessionStorage.clear();
	});

	afterEach(() => {
		window.sessionStorage.clear();
		if (window.FFC) { delete window.FFC.PdfGenerator; }
	});

	it('reassigns window.location.href on click', async () => {
		document.body.innerHTML = `<button class="ffc-manual-verify-btn">Manual</button>`;
		stubLocation();

		window.$('.ffc-manual-verify-btn').trigger('click');
		await flush();

		expect(stub.href).toBe('/some/path');
		restoreLocation();
	});

	it('never invokes the PDF handler (#1893)', async () => {
		await mountErrorCard();
		window.FFC = window.FFC || {};
		window.FFC.PdfGenerator = Object.assign({}, window.FFC.PdfGenerator, { generatePDF: vi.fn() });
		stubLocation();

		window.$('.ffc-manual-auth-code').val('C-ABCD-1234-EFGH');
		window.$('.ffc-manual-verify-btn').trigger('click');
		await flush();
		restoreLocation();

		expect(window.FFC.PdfGenerator.generatePDF).not.toHaveBeenCalled();
		expect(window.$('[data-ffc-notice="accessible-alert"]').length).toBe(0);
		expect(stub.href).toBe('/some/path');
	});

	it('carries the typed code across the reload in sessionStorage', async () => {
		await mountErrorCard();
		stubLocation();

		window.$('.ffc-manual-auth-code').val('  C-ABCD-1234-EFGH  ');
		window.$('.ffc-manual-verify-btn').trigger('click');
		await flush();
		restoreLocation();

		expect(window.sessionStorage.getItem(PREFILL_KEY)).toBe('C-ABCD-1234-EFGH');
		expect(stub.href).toBe('/some/path');
	});

	it('an empty input does a plain reload and stores nothing', async () => {
		await mountErrorCard();
		stubLocation();

		window.$('.ffc-manual-auth-code').val('   ');
		window.$('.ffc-manual-verify-btn').trigger('click');
		await flush();
		restoreLocation();

		expect(window.sessionStorage.getItem(PREFILL_KEY)).toBeNull();
		expect(stub.href).toBe('/some/path');
	});

	it('still reloads when sessionStorage throws', async () => {
		await mountErrorCard();
		vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
			throw new Error('blocked');
		});
		stubLocation();

		window.$('.ffc-manual-auth-code').val('C-ABCD-1234-EFGH');
		window.$('.ffc-manual-verify-btn').trigger('click');
		await flush();
		restoreLocation();

		expect(stub.href).toBe('/some/path');
	});
});

describe('frontend.prefillAuthCode', () => {
	const PREFILL_KEY = 'ffc_verify_auth_code';

	function mountForm(value = '') {
		document.body.innerHTML = `
			<form class="ffc-verification-form">
				<input type="text" name="ffc_auth_code" value="${value}">
				<button type="submit">Verify</button>
			</form>
		`;
	}

	async function boot() {
		loadScript('assets/js/ffc-frontend.js');
		await new Promise((r) => setTimeout(r, 0));
	}

	afterEach(() => {
		window.sessionStorage.clear();
	});

	it('fills the reloaded form with the carried code, once, without submitting', async () => {
		mountForm();
		window.sessionStorage.setItem(PREFILL_KEY, 'C-ABCD-1234-EFGH');
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		await boot();

		expect(window.$('input[name="ffc_auth_code"]').val()).toBe('C-ABCD-1234-EFGH');
		expect(window.sessionStorage.getItem(PREFILL_KEY)).toBeNull();
		expect(postSpy).not.toHaveBeenCalled();
	});

	it('sanitises and caps a tampered value', async () => {
		mountForm();
		window.sessionStorage.setItem(PREFILL_KEY, '"><script>alert(1)</script>C-ABCD-1234-EFGH-XYZ');

		await boot();

		const value = window.$('input[name="ffc_auth_code"]').val();
		expect(value).toMatch(/^[A-Za-z0-9-]{1,16}$/);
		expect(document.querySelector('script')).toBeNull();
	});

	it('leaves the form alone when nothing was carried', async () => {
		mountForm();

		await boot();

		expect(window.$('input[name="ffc_auth_code"]').val()).toBe('');
	});

	it('does not overwrite a value already in the field', async () => {
		mountForm('R-1111-2222-3333');
		window.sessionStorage.setItem(PREFILL_KEY, 'C-ABCD-1234-EFGH');

		await boot();

		expect(window.$('input[name="ffc_auth_code"]').val()).toBe('R-1111-2222-3333');
	});

	it('does nothing when sessionStorage throws', async () => {
		mountForm();
		vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
			throw new Error('blocked');
		});

		await boot();

		expect(window.$('input[name="ffc_auth_code"]').val()).toBe('');
	});
});

// ----------------------------------------------------------------------
// Textarea auto-resize (registered inside ready())
// ----------------------------------------------------------------------

describe('frontend.textareaAutoResize', () => {
	it('updates inline height to scrollHeight on input', async () => {
		document.body.innerHTML = `<textarea class="ffc-textarea"></textarea>`;
		// jsdom returns scrollHeight=0 by default — patch it so the
		// assertion has something to read.
		Object.defineProperty(window.HTMLTextAreaElement.prototype, 'scrollHeight', {
			configurable: true,
			get() {
				return 123;
			},
		});

		window.$('.ffc-textarea').trigger('input');
		await flush();

		expect(document.querySelector('.ffc-textarea').style.height).toBe('123px');
	});
});

// ----------------------------------------------------------------------
// Signed QR codes (#2639): checked in the browser, shown with or without
// an answer from the site.
// ----------------------------------------------------------------------

describe('frontend.handleMagicLinkVerification with a signed QR code', () => {
	let vector;

	beforeAll(async () => {
		const { readFileSync } = await import('node:fs');
		const { resolve } = await import('node:path');
		const { webcrypto } = await import('node:crypto');
		vector = JSON.parse(readFileSync(resolve(process.cwd(), 'tests/fixtures/signed-qr-vector.json'), 'utf8'));
		if (!window.crypto || !window.crypto.subtle) {
			Object.defineProperty(window, 'crypto', { value: webcrypto, configurable: true });
		}
		loadScript('assets/js/ffc-signed-qr.js');
	});

	beforeEach(() => {
		window.ffcSignedQr = {
			keys: { k1: vector.public },
			strings: {
				valid: 'Signed by the issuer', validText: 'v', superseded: 'Changed after issue', supersededText: 's',
				invalid: 'Signature not valid', invalidText: 'i', unknownKeyText: 'u', unsupported: 'n', unsupportedText: 'n',
				code: 'Code:', issued: 'Issued:', name: 'Name:', course: 'Course:', workload: 'Hours:',
			},
		};
		document.body.innerHTML = `
			<div class="ffc-magic-link-container">
				<div class="ffc-verification-manual">manual form</div>
				<div class="ffc-verify-loading" style="display:none">loading</div>
			</div>
		`;
	});

	afterEach(() => {
		delete window.ffcSignedQr;
	});

	const notice = () => window.$('[data-ffc-notice="signed-qr"]');

	it('shows what was signed above the site\'s result', async () => {
		window.location.hash = 'token=abc&s=' + vector.full.s;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="result">Valid!</div>', integrity_hash: vector.hash },
		} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => notice().length === 1);

		expect(notice().hasClass('ffc-notice-success')).toBe(true);
		expect(notice().text()).toContain('Name: José | Maria\\ Ação');
		expect(window.$('.ffc-magic-link-container .result').length).toBe(1);
	});

	it('still shows the signature when the site does not answer', async () => {
		window.location.hash = 'token=abc&s=' + vector.compact.s;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => notice().length === 1);

		expect(notice().hasClass('ffc-notice-success')).toBe(true);
		expect(window.$('.ffc-verification-error').length).toBe(1);
	});

	it('warns when the site holds a newer record than the QR code', async () => {
		window.location.hash = 'token=abc&s=' + vector.compact.s;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="result">Valid!</div>', integrity_hash: 'f'.repeat(64) },
		} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => notice().length === 1);

		expect(notice().hasClass('ffc-notice-warning')).toBe(true);
		expect(notice().text()).toContain('Changed after issue');
	});

	it('adds nothing for a link-only QR code', async () => {
		window.location.hash = 'token=abc';
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="result">Valid!</div>' },
		} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-magic-link-container .result').length === 1);
		await flush();

		expect(notice().length).toBe(0);
	});

	it('runs the signature check even when the address carries no payload (#3068)', async () => {
		window.location.hash = 'token=abc';
		const verify = vi.spyOn(window.FFC.SignedQr, 'verify');
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="result">Valid!</div>' },
		} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => window.$('.ffc-magic-link-container .result').length === 1);
		await flush();

		expect(verify).toHaveBeenCalledTimes(1);
		expect(verify.mock.calls[0][0]).toBe('');
		expect(notice().length).toBe(0);
		verify.mockRestore();
	});

	it('warns when the signature does not match the payload', async () => {
		// The payload changed after signing, as signed-qr.test.js tampers it.
		const [payload, signature] = vector.compact.s.split('.');
		const text = Buffer.from(payload, 'base64url').toString('utf8').replace('A1B2', 'A1B3');
		window.location.hash = 'token=abc&s=' + Buffer.from(text, 'utf8').toString('base64url') + '.' + signature;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="result">Valid!</div>', integrity_hash: vector.hash },
		} }));

		loadScript('assets/js/ffc-frontend.js');
		await waitFor(() => notice().length === 1);

		expect(notice().hasClass('ffc-notice-danger')).toBe(true);
		expect(notice().text()).toContain('Signature not valid');
	});
});
