/**
 * "Verify a certificate" screen of the installable app (#3156): which codes
 * are followed, where they open, and what the screen says when the phone
 * cannot read a code.
 */
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const VERIFY = { page: 'https://example.org/valid/', app: 'https://example.org/app/?p=9' };

const STRINGS = {
	starting: 'starting',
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
			<div data-ffc-app-part="camera" hidden><video data-ffc-app-part="video"></video></div>
			<p data-ffc-app-part="status"></p>
			<button type="button" data-ffc-app-part="retry" hidden>Scan again</button>
		</div>`;
	return document.querySelector('[data-ffc-app-verify]');
}

const settle = async () => { for (let i = 0; i < 10; i++) { await new Promise((r) => setTimeout(r, 0)); } };

function camera() {
	const track = { stop: vi.fn() };
	return { track, stream: { getTracks: () => [track] } };
}

/** A detector whose readings come from a list, one per frame. */
function detectorReading(readings) {
	return class {
		static getSupportedFormats() { return Promise.resolve(['qr_code', 'ean_13']); }
		detect() { return Promise.resolve(readings.length ? readings.shift() : []); }
	};
}

/** Timers run when the test says so, so a frame is read on demand. */
function timers() {
	const queue = [];
	return {
		queue,
		setTimeout: (fn) => { queue.push(fn); return queue.length; },
		clearTimeout: () => {},
		tick: async () => { const fn = queue.shift(); if (fn) { fn(); } await settle(); },
	};
}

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

describe('the scanner', () => {
	beforeEach(() => {
		window.ffcAppVerify = { verify: VERIFY, strings: STRINGS };
		HTMLMediaElement.prototype.play = vi.fn(() => Promise.resolve());
	});

	it('says the phone cannot read codes when the browser has no detector', async () => {
		const el = markup();
		const getUserMedia = vi.fn();
		window.FFC.AppVerify.boot({ BarcodeDetector: undefined, mediaDevices: { getUserMedia } });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('unsupported');
		expect(getUserMedia).not.toHaveBeenCalled();
		expect(el.querySelector('[data-ffc-app-part="retry"]').hidden).toBe(true);
	});

	it('says the same when the detector cannot read QR codes', async () => {
		const el = markup();
		const Detector = class { static getSupportedFormats() { return Promise.resolve(['ean_13']); } };
		window.FFC.AppVerify.boot({ BarcodeDetector: Detector, mediaDevices: { getUserMedia: vi.fn() } });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('unsupported');
	});

	it('offers to try again when the camera is refused', async () => {
		const el = markup();
		const getUserMedia = vi.fn(() => Promise.reject(new Error('NotAllowedError')));
		window.FFC.AppVerify.boot({ BarcodeDetector: detectorReading([]), mediaDevices: { getUserMedia } });
		await settle();
		expect(getUserMedia.mock.calls[0][0].video.facingMode).toBe('environment');
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('denied');
		expect(el.querySelector('[data-ffc-app-part="retry"]').hidden).toBe(false);
	});

	it('reads frames until a code appears, then frees the camera and opens it in the app', async () => {
		const el = markup();
		const { track, stream } = camera();
		const clock = timers();
		const navigate = vi.fn();
		window.FFC.AppVerify.boot({
			BarcodeDetector: detectorReading([[], [{ rawValue: 'https://example.org/valid/#token=abc' }]]),
			mediaDevices: { getUserMedia: () => Promise.resolve(stream) },
			navigate,
			setTimeout: clock.setTimeout,
			clearTimeout: clock.clearTimeout,
		});
		await settle();
		expect(el.querySelector('[data-ffc-app-part="camera"]').hidden).toBe(false);
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('scanning');

		await clock.tick();
		expect(navigate).not.toHaveBeenCalled();

		await clock.tick();
		expect(navigate).toHaveBeenCalledWith('https://example.org/app/?p=9#token=abc');
		expect(track.stop).toHaveBeenCalled();
		expect(el.querySelector('[data-ffc-app-part="camera"]').hidden).toBe(true);
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('opening');
	});

	it('refuses a code of another site and scans again on request', async () => {
		const el = markup();
		const { stream } = camera();
		const clock = timers();
		const navigate = vi.fn();
		const getUserMedia = vi.fn(() => Promise.resolve(stream));
		window.FFC.AppVerify.boot({
			BarcodeDetector: detectorReading([[{ rawValue: 'https://evil.example/valid/#token=abc' }]]),
			mediaDevices: { getUserMedia },
			navigate,
			setTimeout: clock.setTimeout,
			clearTimeout: clock.clearTimeout,
		});
		await settle();
		await clock.tick();
		expect(navigate).not.toHaveBeenCalled();
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('foreign');
		const retry = el.querySelector('[data-ffc-app-part="retry"]');
		expect(retry.hidden).toBe(false);

		retry.click();
		await settle();
		expect(getUserMedia).toHaveBeenCalledTimes(2);
		expect(retry.hidden).toBe(true);
	});

	it('keeps reading after a frame the detector could not take', async () => {
		markup();
		const { stream } = camera();
		const clock = timers();
		const Detector = class {
			static getSupportedFormats() { return Promise.resolve(['qr_code']); }
			detect() { return Promise.reject(new Error('InvalidStateError')); }
		};
		window.FFC.AppVerify.boot({
			BarcodeDetector: Detector,
			mediaDevices: { getUserMedia: () => Promise.resolve(stream) },
			setTimeout: clock.setTimeout,
			clearTimeout: clock.clearTimeout,
		});
		await settle();
		await clock.tick();
		expect(clock.queue.length).toBe(1);
	});

	it('frees the camera when the page goes away', async () => {
		markup();
		const { track, stream } = camera();
		const clock = timers();
		window.FFC.AppVerify.boot({
			BarcodeDetector: detectorReading([]),
			mediaDevices: { getUserMedia: () => Promise.resolve(stream) },
			setTimeout: clock.setTimeout,
			clearTimeout: clock.clearTimeout,
		});
		await settle();
		window.dispatchEvent(new Event('pagehide'));
		expect(track.stop).toHaveBeenCalled();
	});

	it('does nothing without its configuration', () => {
		const saved = window.ffcAppVerify;
		delete window.ffcAppVerify;
		expect(window.FFC.AppVerify.boot()).toEqual([]);
		window.ffcAppVerify = saved;
	});
});
