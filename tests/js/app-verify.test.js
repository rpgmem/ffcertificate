/**
 * "Verify a certificate" screen of the installable app (#3156): which codes
 * are followed, where they open, and what the screen says when the phone
 * cannot read a code.
 */
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const VERIFY = { page: 'https://example.org/valid/', app: 'https://example.org/app/?p=9' };

const STRINGS = {
	scanning: 'scanning',
	opening: 'opening',
	foreign: 'foreign',
	unsupported: 'unsupported',
	denied: 'denied',
};

beforeAll(() => {
	window.ffcAppVerify = { verify: VERIFY, strings: STRINGS };
	document.body.innerHTML = '';
	loadScript('assets/js/ffc-app-verify.js');
});

function markup() {
	document.body.innerHTML = `
		<div data-ffc-app-verify>
			<p data-ffc-app-part="status"></p>
			<button type="button" data-ffc-app-part="retry" hidden>Scan again</button>
		</div>`;
	return document.querySelector('[data-ffc-app-verify]');
}

const settle = async () => { for (let i = 0; i < 10; i++) { await new Promise((r) => setTimeout(r, 0)); } };

describe('the address a scanned code opens', () => {
	const target = (text) => window.FFC.AppVerify.target(VERIFY, text);

	it('moves the token of this site\'s verification page onto the app address', () => {
		expect(target('https://example.org/valid/#token=abc')).toBe('https://example.org/app/?p=9#token=abc');
	});

	it('accepts the page without its trailing slash, over plain HTTP, and keeps a query and the signature', () => {
		expect(target('http://example.org/valid?token=abc')).toBe('https://example.org/app/?p=9&token=abc');
		expect(target(' https://example.org/valid/#token=abc&s=p.sig ')).toBe('https://example.org/app/?p=9#token=abc&s=p.sig');
	});

	it('refuses another site, another page, a script address and text that is not an address', () => {
		expect(target('https://evil.example/valid/#token=abc')).toBeNull();
		expect(target('https://example.org/other/#token=abc')).toBeNull();
		expect(target('javascript:alert(1)')).toBeNull();
		expect(target('A-FDVS-UJA0-BAMQ')).toBeNull();
		expect(window.FFC.AppVerify.target({}, 'https://example.org/valid/')).toBeNull();
	});

	it('opens the page itself when Site PWA gives no app address', () => {
		expect(window.FFC.AppVerify.target({ page: VERIFY.page, app: '' }, 'https://example.org/valid/#token=x')).toBe('https://example.org/valid/#token=x');
	});
});

describe('the app\'s camera dialog (#3163)', () => {
	beforeEach(() => {
		window.ffcAppVerify = { verify: VERIFY, strings: STRINGS };
	});

	const status = (el) => el.querySelector('[data-ffc-app-part="status"]').textContent;
	const retry = (el) => el.querySelector('[data-ffc-app-part="retry"]');

	it('reads through SitePwa.scan, with the screen\'s hint, and opens the code in the app', async () => {
		const el = markup();
		const scan = vi.fn(() => Promise.resolve({ ok: true, value: { text: 'https://example.org/valid/#token=abc', format: 'qr_code' } }));
		const navigate = vi.fn();
		window.FFC.AppVerify.boot({ scan, navigate });
		await settle();
		expect(scan).toHaveBeenCalledWith({ hint: 'scanning' });
		expect(navigate).toHaveBeenCalledWith('https://example.org/app/?p=9#token=abc');
		expect(status(el)).toBe('opening');
	});

	it('refuses a code of another site and scans again on request', async () => {
		const el = markup();
		const scan = vi.fn(() => Promise.resolve({ ok: true, value: { text: 'https://evil.example/valid/#token=abc' } }));
		const navigate = vi.fn();
		window.FFC.AppVerify.boot({ scan, navigate });
		await settle();
		expect(navigate).not.toHaveBeenCalled();
		expect(status(el)).toBe('foreign');
		expect(retry(el).hidden).toBe(false);
		retry(el).click();
		await settle();
		expect(scan).toHaveBeenCalledTimes(2);
	});

	it('says nothing when the person closes the dialog, and offers Scan again', async () => {
		const el = markup();
		window.FFC.AppVerify.boot({ scan: () => Promise.resolve({ ok: false, error: 'cancelled' }) });
		await settle();
		expect(status(el)).toBe('');
		expect(retry(el).hidden).toBe(false);
	});

	it('says the camera could not open when it is refused or the scan fails', async () => {
		const answers = [
			() => Promise.resolve({ ok: false, error: 'denied' }),
			() => Promise.resolve({ ok: false, error: 'failed' }),
			() => Promise.reject(new Error('x')),
		];
		for (const answer of answers) {
			const el = markup();
			window.FFC.AppVerify.boot({ scan: answer });
			await settle();
			expect(status(el)).toBe('denied');
			expect(retry(el).hidden).toBe(false);
		}
	});

	it('says the phone cannot read codes on a Site PWA without scan()', async () => {
		const el = markup();
		window.FFC.AppVerify.boot({ scan: null, navigate: vi.fn() });
		await settle();
		expect(status(el)).toBe('unsupported');
		expect(retry(el).hidden).toBe(true);
		expect(window.FFC.AppVerify.boot({ navigate: vi.fn() })).toHaveLength(1);
		await settle();
		expect(status(el)).toBe('unsupported');
	});

	it('says the phone cannot read codes when there is no camera', async () => {
		const el = markup();
		window.FFC.AppVerify.boot({ scan: () => Promise.resolve({ ok: false, error: 'unsupported' }) });
		await settle();
		expect(status(el)).toBe('unsupported');
		expect(retry(el).hidden).toBe(true);
	});

	it('takes SitePwa.scan from the page when the app offers it', async () => {
		markup();
		const scan = vi.fn(() => Promise.resolve({ ok: false, error: 'cancelled' }));
		window.SitePwa = { scan };
		try {
			window.FFC.AppVerify.boot({ navigate: vi.fn() });
			await settle();
			expect(scan).toHaveBeenCalledTimes(1);
		} finally {
			delete window.SitePwa;
		}
	});
});

describe('the screen without its configuration', () => {
	it('does nothing', () => {
		const saved = window.ffcAppVerify;
		delete window.ffcAppVerify;
		expect(window.FFC.AppVerify.boot()).toEqual([]);
		window.ffcAppVerify = saved;
	});
});
