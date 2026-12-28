/**
 * The PHP encoder's matrices, drawn again by an independent encoder (#3327).
 *
 * `tests/fixtures/qr-encoder-vectors.json` holds what `QrEncoder` draws for a
 * corpus of real payloads, and `QrEncoderTest` holds the PHP side to it. Here
 * Nayuki's qrcodegen, the library the terminals already ship, encodes the
 * same segments at the same version and level. A reader corrects errors, so a
 * read-back proves a code scans, not that it is right; an identical matrix
 * from a second implementation of ISO/IEC 18004 proves there is nothing to
 * correct. The mask is the one free choice the standard leaves the encoder,
 * so the matrix must equal qrcodegen's under exactly one of the eight.
 */
import { describe, it, expect, beforeAll } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { loadScript } from './helpers.js';

const vectors = JSON.parse(
	readFileSync(resolve(__dirname, '../fixtures/qr-encoder-vectors.json'), 'utf8')
);

beforeAll(() => {
	loadScript('libs/js/qrcodegen-1.8.0.min.js');
});

const rows = (code) => {
	const out = [];
	for (let y = 0; y < code.size; y++) {
		let row = '';
		for (let x = 0; x < code.size; x++) {
			row += code.getModule(x, y) ? '1' : '0';
		}
		out.push(row);
	}
	return out;
};

const segments = (list) => {
	const { QrSegment } = window.qrcodegen;
	return list.map((s) => {
		if ('numeric' === s.mode) {
			return QrSegment.makeNumeric(s.data);
		}
		if ('alphanumeric' === s.mode) {
			return QrSegment.makeAlphanumeric(s.data);
		}
		return QrSegment.makeBytes(Array.from(Buffer.from(s.data, 'utf8')));
	});
};

describe('QrEncoder parity with qrcodegen', () => {
	it('reads a corpus that covers every level and every mode', () => {
		expect(vectors.length).toBeGreaterThan(0);
		expect(new Set(vectors.map((v) => v.ecc))).toEqual(new Set(['L', 'M', 'Q', 'H']));
		const modes = new Set(vectors.flatMap((v) => v.segments.map((s) => s.mode)));
		expect(modes).toEqual(new Set(['numeric', 'alphanumeric', 'byte']));
	});

	it.each(vectors.map((v) => [`${v.ecc} ${JSON.stringify(v.text).slice(0, 40)}`, v]))(
		'%s is the same matrix under exactly one mask',
		(_name, v) => {
			const { QrCode } = window.qrcodegen;
			const ecc = { L: QrCode.Ecc.LOW, M: QrCode.Ecc.MEDIUM, Q: QrCode.Ecc.QUARTILE, H: QrCode.Ecc.HIGH }[v.ecc];
			const segs = segments(v.segments);
			const matching = [];
			for (let mask = 0; mask < 8; mask++) {
				if (JSON.stringify(rows(QrCode.encodeSegments(segs, ecc, v.version, v.version, mask, false))) === JSON.stringify(v.rows)) {
					matching.push(mask);
				}
			}
			expect(matching).toHaveLength(1);
		}
	);
});
