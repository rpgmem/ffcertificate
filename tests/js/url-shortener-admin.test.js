// Sprint F1 — deep coverage for ffc-url-shortener-admin.js (247 LOC,
// previously 33.19%). `admin-movesubmissions-recruitment-urlshortener.test.js` covers the basic copy
// flow. This file drives the QR download / regenerate / modal / create
// flows + the toast lifecycle.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

// FFC.request — the migration target — wraps jQuery.post() in a Promise.
// Mock $.post and return a chain whose .done / .fail callback the
// FFC.request internals invoke.
function postChain(spec) {
	const chain = { done: () => chain, fail: () => chain };
	if (spec && 'done' in spec) chain.done = (cb) => { cb(spec.done); return chain; };
	if (spec && spec.fail) chain.fail = (cb) => { cb(spec.fail === true ? undefined : spec.fail); return chain; };
	return chain;
}

// Microtask flush so .then/.catch reactions run before assertions.
function flush() { return Promise.resolve().then(() => Promise.resolve()); }


beforeAll(() => {
	window.$.fx.off = true;
});

beforeEach(() => {
	document.body.innerHTML = '';
	window.ffcUrlShortener = {
		ajaxUrl: '/wp-admin/admin-ajax.php',
		nonce: 'url-nonce',
		downloads: ['pdf', 'zip', 'xlsx'],
		i18n: {
			download: 'Ends in %s.',
			copied: 'Copied!',
			copyFailed: 'Copy failed',
			error: 'Error',
		},
	};
	// Stub navigator.clipboard which jsdom doesn't ship.
	Object.defineProperty(navigator, 'clipboard', {
		value: { writeText: vi.fn(() => Promise.resolve()) },
		configurable: true,
	});
	document.execCommand = vi.fn(() => true);
	// Stub URL.createObjectURL / revokeObjectURL for the QR download path.
	window.URL.createObjectURL = vi.fn(() => 'blob:fake');
	window.URL.revokeObjectURL = vi.fn();
});

afterEach(() => {
	vi.restoreAllMocks();
});

async function loadAdmin() {
	if (!window.FFC || !window.FFC.request) { loadScript('assets/js/ffc-core.js'); }
	loadScript('assets/js/ffc-qr-raster.js');
	// The admin's one toast (#1843); ffc-admin.js provides it on the page.
	window.FFC.Admin = window.FFC.Admin || {};
	window.FFC.Admin.notify = vi.fn();
	loadScript('assets/js/ffc-url-shortener-admin.js');
	await new Promise((r) => setTimeout(r, 0));
}

// ----------------------------------------------------------------------
// Toast — exercised via the copy handler that calls showToast
// ----------------------------------------------------------------------

describe('url-shortener — toast', () => {
	it('reports a copy through FFC.Admin.notify(), the one toast system (#1843)', async () => {
		document.body.innerHTML = `<button class="ffc-copy-shorturl" data-url="https://x/abc">Copy</button>`;
		await loadAdmin();

		window.$('.ffc-copy-shorturl').trigger('click');
		await flush();
		await Promise.resolve();
		await Promise.resolve();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Copied!', 'success', 2000);
		// The bespoke toast, which had no live region, is gone.
		expect(document.querySelector('.ffc-shorturl-toast')).toBeNull();
	});
});

// ----------------------------------------------------------------------
// Copy: fallback path
// ----------------------------------------------------------------------

describe('url-shortener — copy fallback', () => {
	it('uses execCommand("copy") when navigator.clipboard is missing', async () => {
		Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
		document.body.innerHTML = `<button class="ffc-copy-shorturl" data-url="https://x/abc">Copy</button>`;
		await loadAdmin();

		window.$('.ffc-copy-shorturl').trigger('click');
		await flush();

		expect(document.execCommand).toHaveBeenCalledWith('copy');
	});

	it('uses execCommand fallback when navigator.clipboard rejects', async () => {
		Object.defineProperty(navigator, 'clipboard', {
			value: { writeText: vi.fn(() => Promise.reject(new Error('denied'))) },
			configurable: true,
		});
		document.body.innerHTML = `<button class="ffc-copy-shorturl" data-url="https://x/abc">Copy</button>`;
		await loadAdmin();

		window.$('.ffc-copy-shorturl').trigger('click');
		await flush();
		await Promise.resolve();
		await Promise.resolve();

		expect(document.execCommand).toHaveBeenCalledWith('copy');
	});

	it('shows "Copy failed" toast when execCommand throws', async () => {
		Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
		document.execCommand = vi.fn(() => {
			throw new Error('boom');
		});
		document.body.innerHTML = `<button class="ffc-copy-shorturl" data-url="https://x/abc">Copy</button>`;
		await loadAdmin();

		window.$('.ffc-copy-shorturl').trigger('click');
		await flush();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Copy failed', 'error', 8000);
	});
});

// ----------------------------------------------------------------------
// Copy from the admin table cell (.ffc-shorturl-code)
// ----------------------------------------------------------------------

describe('url-shortener — table-cell copy', () => {
	it('copies the data-url on .ffc-shorturl-code click', async () => {
		// jsdom (like browsers) hoists a bare <td> out of <body>; wrap it
		// in a valid <table> so the cell stays in the DOM.
		document.body.innerHTML = `
			<table><tbody><tr>
				<td class="ffc-shorturl-code" data-url="https://x/table">x/table</td>
			</tr></tbody></table>
		`;
		await loadAdmin();

		window.$('.ffc-shorturl-code').trigger('click');
		await flush();
		await Promise.resolve();

		expect(navigator.clipboard.writeText).toHaveBeenCalledWith('https://x/table');
	});
});

// ----------------------------------------------------------------------
// QR download (PNG / SVG)
// ----------------------------------------------------------------------

describe('url-shortener — QR download', () => {
	function mountQrButton(format, attrs = {}) {
		const dataAttrs = Object.entries(attrs)
			.map(([k, v]) => `data-${k}="${v}"`)
			.join(' ');
		document.body.innerHTML = `
			<button class="ffc-download-qr" data-format="${format}" ${dataAttrs}>QR</button>
		`;
	}

	it('PNG: POSTs ffc_download_qr_png with the post_id and triggers a blob download', async () => {
		mountQrButton('png', { 'post-id': '42' });
		await loadAdmin();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { data: 'YWJj', filename: 'qr.png', mime: 'image/png' } } }));

		window.$('.ffc-download-qr').trigger('click');
		await flush();

		expect(postSpy).toHaveBeenCalled();
		const payload = postSpy.mock.calls[0][1];
		// jQuery's .data('post-id') coerces "42" → 42; assert numeric.
		expect(payload).toMatchObject({ action: 'ffc_download_qr_png', nonce: 'url-nonce', post_id: 42 });
		expect(window.URL.createObjectURL).toHaveBeenCalled();
		expect(window.URL.revokeObjectURL).toHaveBeenCalledWith('blob:fake');
	});

	it('SVG: POSTs ffc_download_qr_svg with the code (no post_id)', async () => {
		mountQrButton('svg', { code: 'abc123' });
		await loadAdmin();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { data: 'PHN2Zy8+', filename: 'qr.svg', mime: 'image/svg+xml' } } }));

		window.$('.ffc-download-qr').trigger('click');
		await flush();

		expect(postSpy.mock.calls[0][1]).toMatchObject({
			action: 'ffc_download_qr_svg',
			nonce: 'url-nonce',
			code: 'abc123',
		});
	});

	it('shows an error toast when response.success=false', async () => {
		mountQrButton('png', { code: 'abc' });
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'No such code' } } }));

		window.$('.ffc-download-qr').trigger('click');
		await flush();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('No such code', 'error', 8000);
		// Button re-enabled.
		expect(window.$('.ffc-download-qr').prop('disabled')).toBe(false);
	});

	it('shows the localised error toast on network failure', async () => {
		mountQrButton('png', { code: 'abc' });
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-download-qr').trigger('click');
		await flush();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Error', 'error', 8000);
	});
});

// ----------------------------------------------------------------------
// Regenerate
// ----------------------------------------------------------------------

describe('url-shortener — regenerate', () => {
	function mountRegenBtn(confirmMsg = 'Generate a new short code?') {
		document.body.innerHTML = `
			<button class="ffc-regenerate-shorturl" data-post-id="55" data-ffc-confirm="${confirmMsg}">Regen</button>
		`;
	}

	it('posts without asking when the button carries no confirmation (Generate, Reactivate)', async () => {
		mountRegenBtn('');
		await loadAdmin();
		const confirmSpy = vi.spyOn(window.FFC, 'confirmDialog');
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-regenerate-shorturl').trigger('click');
		await flush();
		await flush();

		expect(confirmSpy).not.toHaveBeenCalled();
		expect(postSpy).toHaveBeenCalled();
	});

	it('bails when the user declines the plugin dialog', async () => {
		mountRegenBtn();
		await loadAdmin();
		const confirmSpy = vi.spyOn(window.FFC, 'confirmDialog').mockReturnValue(Promise.resolve(false));
		const postSpy = vi.spyOn(window.$, 'post');

		window.$('.ffc-regenerate-shorturl').trigger('click');
		await flush();
		await flush();

		expect(confirmSpy.mock.calls[0][0]).toMatchObject({ message: 'Generate a new short code?', category: 'caution' });
		expect(postSpy).not.toHaveBeenCalled();
	});

	it('POSTs ffc_regenerate_short_url and reloads the page on success', async () => {
		mountRegenBtn();
		await loadAdmin();
		vi.spyOn(window.FFC, 'confirmDialog').mockReturnValue(Promise.resolve(true));

		// Replace location with a stub before triggering reload.
		const originalLocation = window.location;
		const stubLocation = { reload: vi.fn(), href: '/', pathname: '/' };
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: stubLocation,
		});

		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { message: 'Short URL regenerated. The old code is retired.' } } }));

		window.$('.ffc-regenerate-shorturl').trigger('click');
		await flush();
		await flush();

		expect(stubLocation.reload).toHaveBeenCalled();
		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Short URL regenerated. The old code is retired.', 'success', 2000);

		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: originalLocation,
		});
	});

	it('shows the server error toast when response.success=false', async () => {
		mountRegenBtn();
		await loadAdmin();
		vi.spyOn(window.FFC, 'confirmDialog').mockReturnValue(Promise.resolve(true));
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Quota exceeded' } } }));

		window.$('.ffc-regenerate-shorturl').trigger('click');
		await flush();
		await flush();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Quota exceeded', 'error', 8000);
	});

	it('shows the localised error on network failure', async () => {
		mountRegenBtn();
		await loadAdmin();
		vi.spyOn(window.FFC, 'confirmDialog').mockReturnValue(Promise.resolve(true));
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-regenerate-shorturl').trigger('click');
		await flush();
		await flush();

		expect(window.FFC.Admin.notify).toHaveBeenCalledWith('Error', 'error', 8000);
	});
});

// ----------------------------------------------------------------------
// QR modal (.ffc-show-qr-modal)
// ----------------------------------------------------------------------

describe('url-shortener — QR modal', () => {
	function mountQrModalTrigger() {
		document.body.innerHTML = `
			<button class="ffc-show-qr-modal"
				data-code="C1"
				data-url="https://x/C1"
				data-title="Short C1">QR</button>
			<div id="ffc-qr-modal" style="display:none">
				<h3 class="ffc-qr-modal__title"></h3>
				<p class="ffc-qr-modal__url"></p>
				<button class="ffc-copy-shorturl">Copy</button>
				<button class="ffc-download-qr" data-format="png">DL</button>
				<div class="ffc-qr-modal__preview">
					<div class="ffc-qr-modal__spinner"></div>
					<img class="ffc-qr-modal__img" />
					<p class="ffc-qr-modal__error" hidden></p>
				</div>
				<button class="ffc-btn ffc-btn-neutral ffc-btn-icon ffc-icon-cross ffc-qr-modal__close" aria-label="Close"></button>
				<div class="ffc-qr-modal__backdrop"></div>
			</div>
		`;
	}

	it('populates title + url + copy/download data attrs and fetches the QR PNG', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { data: 'PG5n', filename: 'qr.png', mime: 'image/png' } } }));

		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		expect(window.$('#ffc-qr-modal .ffc-qr-modal__title').text()).toBe('Short C1');
		expect(window.$('#ffc-qr-modal .ffc-qr-modal__url').text()).toBe('https://x/C1');
		expect(window.$('#ffc-qr-modal .ffc-copy-shorturl').data('url')).toBe('https://x/C1');
		expect(window.$('#ffc-qr-modal .ffc-download-qr').data('code')).toBe('C1');
		// AJAX fetch for the QR.
		expect(postSpy.mock.calls[0][1].action).toBe('ffc_download_qr_png');
		// Image src set with the base64 payload.
		expect(window.$('#ffc-qr-modal .ffc-qr-modal__img').attr('src')).toBe('data:image/png;base64,PG5n');
	});

	it('renders the server error in the preview pane when success=false', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Not allowed' } } }));

		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		expect(window.$('#ffc-qr-modal .ffc-qr-modal__error').text()).toBe('Not allowed');
		expect(window.$('#ffc-qr-modal .ffc-qr-modal__error').prop('hidden')).toBe(false);
	});

	it('keeps the preview markup after an error, so the next opening works (#2337)', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		const post = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Not allowed' } } }));
		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		post.mockImplementation(() => postChain({ done: { success: true, data: { data: 'PG5n', mime: 'image/png' } } }));
		window.$('.ffc-qr-modal__close').trigger('click');
		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		expect(window.$('#ffc-qr-modal .ffc-qr-modal__img').attr('src')).toBe('data:image/png;base64,PG5n');
		expect(window.$('#ffc-qr-modal .ffc-qr-modal__error').prop('hidden')).toBe(true);
	});

	it('takes the focus in and gives it back to the opener on close (#2337)', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		const opener = window.$('.ffc-show-qr-modal')[0];
		opener.focus();
		window.$(opener).trigger('click');
		await flush();
		expect(document.activeElement).toBe(window.$('.ffc-qr-modal__close')[0]);

		window.$('.ffc-qr-modal__close').trigger('click');
		await flush();
		expect(document.activeElement).toBe(opener);
	});

	it('renders the network error in the preview pane', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		expect(window.$('#ffc-qr-modal .ffc-qr-modal__error').text()).toBe('Failed to load QR Code');
	});

	it('close button hides the modal', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();
		expect(window.$('#ffc-qr-modal').css('display')).not.toBe('none');

		window.$('.ffc-qr-modal__close').trigger('click');
		await flush();
		expect(window.$('#ffc-qr-modal').css('display')).toBe('none');
	});

	it('Escape closes the modal', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		const ev = window.$.Event('keydown', { key: 'Escape' });
		window.$(document).trigger(ev);
		await flush();

		expect(window.$('#ffc-qr-modal').css('display')).toBe('none');
	});

	it('backdrop click closes the modal', async () => {
		mountQrModalTrigger();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		window.$('.ffc-qr-modal__backdrop').trigger('click');
		await flush();
		expect(window.$('#ffc-qr-modal').css('display')).toBe('none');
	});
});

// ----------------------------------------------------------------------
// Create short URL form
// ----------------------------------------------------------------------

describe('url-shortener — edit modal', () => {
	function mountEditModal() {
		document.body.innerHTML = `
			<button class="ffc-edit-shorturl" data-id="7" data-target="https://example.com/old" data-title="Old title">Edit</button>
			<div id="ffc-edit-modal" class="ffc-qr-modal" style="display:none">
				<button class="ffc-btn ffc-btn-neutral ffc-btn-icon ffc-icon-cross ffc-qr-modal__close" aria-label="Close"></button>
				<form id="ffc-edit-short-url">
					<input type="hidden" name="id" value="" />
					<input id="ffc-edit-target" name="target_url" value="" />
					<p id="ffc-edit-destination-warning" hidden></p>
					<input id="ffc-edit-title" name="title" value="" />
					<input type="hidden" id="ffc_edit_short_url_nonce" value="edit-nonce" />
					<button type="submit">Save</button>
				</form>
				<div id="ffc-edit-short-url-result" style="display:none"></div>
			</div>
		`;
	}

	it('opens the modal populated from the row data attributes', async () => {
		mountEditModal();
		await loadAdmin();

		window.$('.ffc-edit-shorturl').trigger('click');
		await flush();

		expect(window.$('#ffc-edit-modal').css('display')).not.toBe('none');
		expect(window.$('#ffc-edit-modal input[name="id"]').val()).toBe('7');
		expect(window.$('#ffc-edit-target').val()).toBe('https://example.com/old');
		expect(window.$('#ffc-edit-title').val()).toBe('Old title');
	});

	it('warns while a destination that downloads a file is typed, and never blocks it (#2337)', async () => {
		mountEditModal();
		await loadAdmin();
		window.$('.ffc-edit-shorturl').trigger('click');
		await flush();
		expect(window.$('#ffc-edit-destination-warning').prop('hidden')).toBe(true);

		window.$('#ffc-edit-target').val('https://example.com/Edital.PDF?v=1').trigger('input');
		expect(window.$('#ffc-edit-destination-warning').prop('hidden')).toBe(false);
		expect(window.$('#ffc-edit-destination-warning').text()).toBe('Ends in .pdf.');

		window.$('#ffc-edit-target').val('https://example.com/get?file=a.pdf').trigger('input');
		expect(window.$('#ffc-edit-destination-warning').prop('hidden')).toBe(true);

		window.$('#ffc-edit-target').val('https://files.example.com').trigger('input');
		expect(window.$('#ffc-edit-destination-warning').prop('hidden')).toBe(true);
	});

	it('warns, softly, about a scheme a phone may not follow out of a redirect (#2337)', async () => {
		window.ffcUrlShortener.recommended = ['https', 'http'];
		window.ffcUrlShortener.i18n.scheme = 'Scheme %s.';
		mountEditModal();
		await loadAdmin();
		window.$('.ffc-edit-shorturl').trigger('click');
		await flush();

		window.$('#ffc-edit-target').val('mailto:contato@example.com').trigger('input');
		expect(window.$('#ffc-edit-destination-warning').prop('hidden')).toBe(false);
		expect(window.$('#ffc-edit-destination-warning').text()).toBe('Scheme mailto:.');

		window.$('#ffc-edit-target').val('ftp://files.example.com/a.zip').trigger('input');
		expect(window.$('#ffc-edit-destination-warning').text()).toBe('Scheme ftp:. Ends in .zip.');
	});

	it('POSTs ffc_edit_short_url with id+target+title and reloads on success', async () => {
		mountEditModal();
		await loadAdmin();

		const originalLocation = window.location;
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: { reload: vi.fn(), href: '/', pathname: '/' },
		});

		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { id: 7 } } }));

		window.$('.ffc-edit-shorturl').trigger('click');
		await flush();
		window.$('#ffc-edit-target').val('https://example.com/new');
		window.$('#ffc-edit-title').val('New');
		window.$('#ffc-edit-short-url').trigger('submit');
		await flush();

		expect(postSpy.mock.calls[0][1].action).toBe('ffc_edit_short_url');
		expect(postSpy.mock.calls[0][1].id).toBe('7');
		expect(postSpy.mock.calls[0][1].target_url).toBe('https://example.com/new');
		expect(window.location.reload).toHaveBeenCalled();

		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: originalLocation,
		});
	});

	it('renders the server error and does not close on failure', async () => {
		mountEditModal();
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Not editable' } } }));

		window.$('.ffc-edit-shorturl').trigger('click');
		await flush();
		window.$('#ffc-edit-short-url').trigger('submit');
		await flush();

		expect(window.$('#ffc-edit-short-url-result').text()).toBe('Not editable');
	});
});

// ----------------------------------------------------------------------
// Designed QR (#1563): the PNG is rasterised from the SVG in the browser
// ----------------------------------------------------------------------

describe('url-shortener — designed QR rasterising', () => {
	// jsdom neither loads images nor paints canvases: stand in for both.
	function stubCanvas(fail, natural) {
		vi.spyOn(window, 'Image').mockImplementation(function () {
			const img = natural ? { naturalWidth: natural[0], naturalHeight: natural[1] } : {};
			Object.defineProperty(img, 'src', {
				set(v) { img._src = v; setTimeout(() => (fail ? img.onerror(new Error('x')) : img.onload()), 0); },
				get() { return img._src; },
			});
			return img;
		});
		const draw = vi.fn();
		vi.spyOn(window.HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage: draw });
		vi.spyOn(window.HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue('data:image/png;base64,UE5HUE5H');
		return draw;
	}

	it('PNG download with rasterize=true saves the rasterised PNG, not the SVG', async () => {
		document.body.innerHTML = '<button class="ffc-download-qr" data-format="png" data-code="abc">QR</button>';
		await loadAdmin();
		stubCanvas(false);
		const blobs = [];
		const RealBlob = window.Blob;
		vi.spyOn(window, 'Blob').mockImplementation(function (parts, opts) { blobs.push({ parts, opts }); return new RealBlob(parts, opts); });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { data: 'PHN2Zy8+', filename: 'qr-abc.png', mime: 'image/png', rasterize: true } } }));

		window.$('.ffc-download-qr').trigger('click');
		// Wait for the outcome rather than a fixed delay: the image stub
		// resolves on a timer, and a loaded CI runner can take longer than
		// any fixed sleep short enough to keep the suite fast.
		await vi.waitFor(() => {
			expect(blobs.length).toBeGreaterThan(0);
			expect(window.$('.ffc-download-qr').prop('disabled')).toBe(false);
		}, { timeout: 2000, interval: 5 });

		// Every earlier test re-loaded the script, so several delegated
		// handlers answer one click; each must have saved the PNG.
		expect(blobs.length).toBeGreaterThan(0);
		blobs.forEach((b) => {
			expect(b.opts.type).toBe('image/png');
			expect(new TextDecoder().decode(b.parts[0])).toBe('PNGPNG');
		});
		expect(window.$('.ffc-download-qr').prop('disabled')).toBe(false);
	});

	it('the modal previews a designed code as SVG', async () => {
		document.body.innerHTML = `
			<button class="ffc-show-qr-modal" data-code="C1" data-url="https://x/C1" data-title="T">QR</button>
			<div id="ffc-qr-modal" style="display:none">
				<h3 class="ffc-qr-modal__title"></h3><p class="ffc-qr-modal__url"></p>
				<button class="ffc-copy-shorturl">Copy</button><button class="ffc-download-qr" data-format="png">DL</button>
				<img class="ffc-qr-modal__img" /><div class="ffc-qr-modal__spinner"></div><div class="ffc-qr-modal__preview"></div>
			</div>`;
		await loadAdmin();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { data: 'PHN2Zy8+', mime: 'image/png', rasterize: true } } }));

		window.$('.ffc-show-qr-modal').trigger('click');
		await flush();

		expect(window.$('#ffc-qr-modal .ffc-qr-modal__img').attr('src')).toBe('data:image/svg+xml;base64,PHN2Zy8+');
	});
});
