/**
 * Certificates screen of the installable app (#2781, #3222): the numbers,
 * the year groups, the newest card, the New label, the search and the links.
 */
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const NOW = 1800000000; // 2027-01-15
const DAY = 86400;

const STRINGS = {
	loading: 'loading',
	failed: 'failed',
	noMatch: 'no match',
	new: 'New',
	issued: 'Issued %s',
	code: 'Code %s',
	open: 'Open PDF',
	noAccess: 'no access',
};

// NOW is 2027-01-15; the two newest are from 2027, the others from 2026.
const CERTS = [
	{ id: 2, form_title: 'Literacy Seminar', submission_date: '03/10/2026', submission_day: '2026-10-03', submission_date_raw: NOW - 104 * DAY, auth_code: 'B-1111-2222-3333', pdf_url: 'https://example.org/v/2', workload: '8 hours' },
	{ id: 3, form_title: 'Inclusive Education', submission_date: '12/01/2027', submission_day: '2027-01-12', submission_date_raw: NOW - 3 * DAY, auth_code: 'A-FDVS-UJA0-BAMQ', pdf_url: 'https://example.org/v/3', workload: '20 hours' },
	{ id: 4, form_title: 'Reading Workshop', submission_date: '02/01/2027', submission_day: '2027-01-02', submission_date_raw: NOW - 13 * DAY, auth_code: '', pdf_url: 'https://example.org/v/4', workload: '' },
	{ id: 1, form_title: 'Coordinators Meeting', submission_date: '12/08/2026', submission_day: '2026-08-12', submission_date_raw: NOW - 156 * DAY, auth_code: '', pdf_url: '', workload: '4 hours' },
];

beforeAll(() => {
	loadScript('assets/js/ffc-app-certificates.js');
});

function markup() {
	document.body.innerHTML = `
		<div data-ffc-app-certificates>
			<div data-ffc-app-part="stats" hidden><span data-ffc-app-part="total"></span><span data-ffc-app-part="year"></span></div>
			<label data-ffc-app-part="search-box" hidden><input type="search" data-ffc-app-part="search"></label>
			<p data-ffc-app-part="status"></p>
			<div data-ffc-app-part="empty" hidden></div>
			<div data-ffc-app-part="list"></div>
		</div>`;
	return document.querySelector('[data-ffc-app-certificates]');
}

const part = (el, name) => el.querySelector(`[data-ffc-app-part="${name}"]`);
const titles = (el) => Array.from(el.querySelectorAll('.site-pwa-row-title')).map((n) => n.textContent);
const years = (el) => Array.from(el.querySelectorAll('.site-pwa-label')).map((n) => n.textContent);

const reply = (status, body) => Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
const settle = async () => { for (let i = 0; i < 10; i++) { await new Promise((r) => setTimeout(r, 0)); } };

describe('app certificates screen', () => {
	beforeEach(() => {
		window.ffcAppCertificates = { rest: 'https://example.org/wp-json/ffc/v1/user/certificates', nonce: 'n', newDays: 7, strings: STRINGS };
	});

	const boot = (certs, extra = {}) => {
		const el = markup();
		const fetch = vi.fn(() => reply(200, { certificates: certs }));
		window.FFC.AppCertificates.boot({ fetch, now: () => NOW * 1000, ...extra });
		return { el, fetch };
	};

	it('counts the certificates issued and those of this year', async () => {
		const { el, fetch } = boot(CERTS);
		await settle();
		expect(fetch.mock.calls[0][0]).toBe(window.ffcAppCertificates.rest);
		expect(fetch.mock.calls[0][1].headers['X-WP-Nonce']).toBe('n');
		expect(part(el, 'total').textContent).toBe('4');
		expect(part(el, 'year').textContent).toBe('2');
		expect(part(el, 'stats').hidden).toBe(false);
		expect(part(el, 'search-box').hidden).toBe(false);
		expect(part(el, 'empty').hidden).toBe(true);
		expect(part(el, 'status').textContent).toBe('');
	});

	it('groups by year, newest first, and draws the newest as a card', async () => {
		const { el } = boot(CERTS);
		await settle();
		expect(years(el)).toEqual(['2027', '2026']);
		expect(titles(el)).toEqual(['Inclusive Education', 'Reading Workshop', 'Literacy Seminar', 'Coordinators Meeting']);
		const card = el.querySelector('.ffc-app-certificate-card');
		expect(card.querySelector('.site-pwa-row-title').textContent).toBe('Inclusive Education');
		expect(card.querySelector('.site-pwa-row-line').textContent).toBe('20 hours · Issued 12/01/2027 · Code A-FDVS-UJA0-BAMQ');
		expect(card.querySelector('a.site-pwa-button.ffc-icon-download').getAttribute('href')).toBe('https://example.org/v/3');
		const rows = el.querySelectorAll('.site-pwa-row');
		expect(rows).toHaveLength(3);
		expect(rows[0].getAttribute('href')).toBe('https://example.org/v/4');
		expect(rows[0].querySelector('.site-pwa-row-line').textContent, 'no workload, no empty slot').toBe('Issued 02/01/2027');
		expect(rows[1].querySelector('.ffc-icon-chevron-right')).not.toBeNull();
		expect(rows[2].tagName, 'no download, no link').toBe('DIV');
		expect(rows[2].querySelector('.ffc-icon-chevron-right')).toBeNull();
	});

	it('marks a certificate of the last seven days as new', async () => {
		const { el } = boot(CERTS);
		await settle();
		const labels = el.querySelectorAll('.site-pwa-status-accent');
		expect(labels).toHaveLength(1);
		expect(labels[0].textContent).toBe('New');
		expect(labels[0].closest('.ffc-app-certificate-card')).not.toBeNull();
		expect(el.querySelector('.ffc-app-certificate-card .site-pwa-row-tile-muted')).toBeNull();
		expect(el.querySelectorAll('.site-pwa-row .site-pwa-row-tile-muted')).toHaveLength(3);
	});

	it('filters by course or by code without a request, and drops an empty year', async () => {
		const { el, fetch } = boot(CERTS);
		await settle();
		const search = part(el, 'search');
		search.value = 'b1111';
		search.dispatchEvent(new Event('input'));
		expect(titles(el)).toEqual(['Literacy Seminar']);
		expect(years(el)).toEqual(['2026']);
		expect(el.querySelector('.ffc-app-certificate-card .site-pwa-row-title').textContent, 'the newest match takes the card').toBe('Literacy Seminar');
		search.value = 'coordinators';
		search.dispatchEvent(new Event('input'));
		expect(el.querySelector('.ffc-app-certificate-note').textContent).toBe('no access');
		search.value = 'nothing here';
		search.dispatchEvent(new Event('input'));
		expect(el.querySelector('.ffc-app-certificate-card')).toBeNull();
		expect(years(el)).toEqual([]);
		expect(part(el, 'status').textContent).toBe('no match');
		expect(part(el, 'total').textContent, 'the numbers count everything').toBe('4');
		expect(fetch).toHaveBeenCalledTimes(1);
	});

	it('offers the PDF and no way to share its address', async () => {
		const { el } = boot(CERTS);
		await settle();
		expect(el.querySelector('.ffc-app-certificate-card a.ffc-icon-download')).not.toBeNull();
		expect(el.querySelector('.ffc-icon-share'), 'the certificate travels as the file').toBeNull();
	});

	it('opens a certificate inside the app when the verification page opens there', async () => {
		window.ffcAppCertificates.verify = { page: 'https://example.org/v/', app: 'https://example.org/app/?p=9' };
		const certs = [{ ...CERTS[1], pdf_url: 'https://example.org/v/#token=abc' }, { ...CERTS[0], pdf_url: 'https://example.org/v/#token=def' }];
		const { el } = boot(certs);
		await settle();
		const open = el.querySelector('.ffc-app-certificate-card a.site-pwa-button');
		expect(open.getAttribute('href')).toBe('https://example.org/app/?p=9#token=abc');
		expect(open.getAttribute('target'), 'the app keeps its frame').toBeNull();
		expect(el.querySelector('a.site-pwa-row').getAttribute('href')).toBe('https://example.org/app/?p=9#token=def');
	});

	it('keeps the site address when the app cannot draw the verification page', async () => {
		window.ffcAppCertificates.verify = { page: 'https://example.org/v/', app: 'https://example.org/v/' };
		const { el } = boot(CERTS);
		await settle();
		const open = el.querySelector('.ffc-app-certificate-card a.site-pwa-button');
		expect(open.getAttribute('href')).toBe('https://example.org/v/3');
		expect(open.getAttribute('target')).toBe('_blank');
	});

	it('shows the empty state when there is nothing, and says when the site does not answer', async () => {
		let { el } = boot([]);
		await settle();
		expect(part(el, 'empty').hidden).toBe(false);
		expect(part(el, 'stats').hidden).toBe(true);
		expect(part(el, 'search-box').hidden).toBe(true);
		expect(part(el, 'status').textContent).toBe('');

		el = markup();
		window.FFC.AppCertificates.boot({ fetch: () => reply(500, null), now: () => NOW * 1000 });
		await settle();
		expect(part(el, 'status').textContent).toBe('failed');
		expect(part(el, 'empty').hidden, 'a failure is not an empty list').toBe(true);

		delete window.ffcAppCertificates;
		expect(window.FFC.AppCertificates.boot()).toEqual([]);
	});
});
