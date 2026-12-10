/**
 * Calendar screen of the installable app (#2781, #3221): the next booking,
 * the months, the statuses, the inline actions, the past by year, the empty
 * state and the Book view by kind.
 */
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const STRINGS = {
	loading: 'loading', failed: 'failed', next: 'Next booking', today: 'Today', tomorrow: 'Tomorrow', confirmed: 'Confirmed',
	enrolled: 'Enrolled', pending: 'Pending', presence: 'Presence QR', form: 'Form · until %s', receipt: 'Receipt',
	noBook: 'no book', onTheSpot: 'Certificate on the spot', issued: 'Certificate issued',
	showQr: 'Show my QR', ticket: 'bring your ticket', consent: 'Showing the QR accepts: %s', terms: 'Read the terms',
	howTo: 'show your QR at the entrance', toComplete: 'To complete', recorded: 'Attendance recorded, fill in the rest',
	completeIn: 'Complete in Certificates', viewIn: 'View in Certificates', toCalendar: 'Add to calendar',
	personal: 'Appointments', rooms: 'Rooms and spaces', nextFree: 'Next free: %s', todayAt: 'today, %s',
	noneFree: 'Nothing free in %d days', groups: 'You can book for groups',
};
const DATES = {
	monthsShort: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
	months: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
	weekdaysShort: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
};

const APPOINTMENTS = [
	{ id: 1, calendar_title: 'School supervision', session_name: '', appointment_date_raw: '2026-11-21', start_time: '16:30', end_time: '17:00', status: 'confirmed', is_past: false, receipt_url: 'https://example.org/r/1', calendar_url: 'https://example.org/ics/apt-1' },
	{ id: 2, calendar_title: 'Cancelled one', appointment_date_raw: '2026-11-22', status: 'cancelled', is_past: false },
];
const BOOKINGS = [
	{ id: 7, description: 'Teaching meeting', environment_name: 'Auditorium', booking_date_raw: '2026-11-25', last_date_raw: '2026-11-25', time_label: '14:00 – 17:00', status: 'active', is_past: false, attendance: null, post_event: null, calendar_url: 'https://example.org/ics/booking-7' },
	{ id: 6, description: 'Coordinators', environment_name: 'Hall', booking_date_raw: '2026-11-18', last_date_raw: '2026-11-18', time_label: '09:00', status: 'active', is_past: true, calendar_url: 'https://example.org/ics/booking-6', attendance: { met: true, detail: 'Present · terminal 13:41' }, post_event: { url: 'https://example.org/f', closes_label: '28/11' } },
];

beforeAll(() => {
	loadScript('assets/js/ffc-app-agenda.js');
});

function markup() {
	document.body.innerHTML = `
		<div data-ffc-app-agenda>
			<div role="tablist">
				<button role="tab" data-ffc-app-view="mine" aria-selected="true"></button>
				<button role="tab" data-ffc-app-view="book" aria-selected="false"><span data-ffc-app-part="book-count" hidden></span></button>
			</div>
			<p data-ffc-app-part="status"></p>
			<div data-ffc-app-panel="mine">
				<div data-ffc-app-part="empty" hidden><button data-ffc-app-open="book" data-ffc-app-part="empty-book" hidden></button></div>
				<section data-ffc-app-part="next" hidden></section>
				<div data-ffc-app-part="list"></div>
				<details data-ffc-app-part="past" hidden><summary><span data-ffc-app-part="past-count"></span></summary><div data-ffc-app-part="past-list"></div></details>
			</div>
			<div data-ffc-app-panel="book" hidden><div data-ffc-app-part="book"></div></div>
		</div>`;
	return document.querySelector('[data-ffc-app-agenda]');
}

const rows = (el, part) => Array.from(el.querySelectorAll('[data-ffc-app-part="' + part + '"] .site-pwa-row'));

const reply = (status, body) => Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
const settle = async () => { for (let i = 0; i < 10; i++) { await new Promise((r) => setTimeout(r, 0)); } };
const routes = { appointments: 'https://example.org/a', audience: 'https://example.org/b' };
const fetchBoth = () => vi.fn((url) => reply(200, url === routes.appointments ? { appointments: APPOINTMENTS } : { bookings: BOOKINGS }));

describe('app agenda screen', () => {
	beforeEach(() => {
		window.ffcAppAgenda = { routes, nonce: 'n', today: '2026-11-21', dates: DATES, presence: true, nextDays: 14, book: [{ kind: 'appointment', title: 'Supervision', url: 'https://example.org/book', next: { date: '2026-11-21', time: '15:30' } }], strings: STRINGS };
	});

	it('highlights the soonest booking, lists the rest by month and leaves cancelled out', async () => {
		const el = markup();
		const fetch = fetchBoth();
		window.FFC.AppAgenda.boot({ fetch, presenceUrl: 'https://example.org/app/s/presence/' });
		await settle();
		expect(fetch).toHaveBeenCalledTimes(2);
		expect(fetch.mock.calls[0][1].headers['X-WP-Nonce']).toBe('n');

		const hero = el.querySelector('[data-ffc-app-part="next"]');
		expect(hero.hidden).toBe(false);
		expect(hero.querySelector('.site-pwa-hero-head').textContent).toBe('Next bookingToday');
		expect(hero.querySelector('.site-pwa-datebox-day').textContent).toBe('21');
		expect(hero.querySelector('.site-pwa-datebox-month').textContent).toBe('Nov');
		expect(hero.querySelector('.site-pwa-row-title').textContent).toBe('School supervision');
		expect(hero.querySelector('.site-pwa-row-line').textContent).toBe('16:30 – 17:00');
		const buttons = Array.from(hero.querySelectorAll('.site-pwa-actions a'));
		expect(buttons.map((b) => b.textContent)).toEqual(['Add to calendar', 'Receipt']);
		expect(buttons[0].className).toBe('site-pwa-button ffc-icon-calendar');
		expect(buttons[1].className).toBe('site-pwa-button site-pwa-button-neutral ffc-icon-file');
		expect(buttons[1].getAttribute('href')).toBe('https://example.org/r/1');

		const list = el.querySelector('[data-ffc-app-part="list"]');
		expect(Array.from(list.querySelectorAll('.site-pwa-label')).map((h) => h.textContent)).toEqual(['November']);
		const upcoming = rows(el, 'list');
		expect(upcoming).toHaveLength(1);
		expect(upcoming[0].querySelector('.site-pwa-row-title').textContent).toBe('Teaching meeting');
		expect(upcoming[0].querySelector('.site-pwa-status').className).toBe('site-pwa-status site-pwa-status-positive');
		expect(upcoming[0].querySelector('.site-pwa-status').textContent).toBe('Enrolled');
		expect(upcoming[0].querySelector('.ffc-icon-qr').getAttribute('href')).toBe('https://example.org/app/s/presence/');
		expect(upcoming[0].querySelector('.ffc-icon-calendar').getAttribute('href')).toBe('https://example.org/ics/booking-7');
		expect(el.querySelector('[data-ffc-app-part="empty"]').hidden).toBe(true);
	});

	it('names the year of a later year\'s month, and says Tomorrow on the highlight', async () => {
		const later = [
			{ id: 3, calendar_title: 'Tomorrow one', appointment_date_raw: '2026-11-22', start_time: '09:00', end_time: '09:30', status: 'pending', is_past: false },
			{ id: 4, calendar_title: 'December one', appointment_date_raw: '2026-12-02', start_time: '09:00', status: 'confirmed', is_past: false },
			{ id: 5, calendar_title: 'Next year', appointment_date_raw: '2027-01-10', start_time: '09:00', status: 'confirmed', is_past: false },
			{ id: 6, calendar_title: 'Same day later', appointment_date_raw: '2026-12-02', start_time: '14:00', status: 'pending', is_past: false },
		];
		window.ffcAppAgenda.routes = { appointments: routes.appointments };
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: () => reply(200, { appointments: later }), presenceUrl: 'x' });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="next"] .site-pwa-status').textContent).toBe('Tomorrow');
		expect(el.querySelector('[data-ffc-app-part="next"] .site-pwa-row-title').textContent).toBe('Tomorrow one');
		expect(Array.from(el.querySelectorAll('[data-ffc-app-part="list"] .site-pwa-label')).map((h) => h.textContent)).toEqual(['December', 'January 2027']);
		const titles = rows(el, 'list').map((r) => r.querySelector('.site-pwa-row-title').textContent);
		expect(titles).toEqual(['December one', 'Same day later', 'Next year']);
		expect(rows(el, 'list')[1].querySelector('.site-pwa-status').className).toBe('site-pwa-status site-pwa-status-warning');
	});

	it('folds the past by year, newest first, with its count, no state and the open form', async () => {
		const held = [
			{ id: 11, description: 'Old 2025', booking_date_raw: '2025-03-01', status: 'active', is_past: true },
			{ id: 12, description: 'Recent 2026', booking_date_raw: '2026-10-01', status: 'active', is_past: true, attendance: { met: true, detail: 'Present' }, post_event: { url: 'https://example.org/f', closes_label: '28/11' } },
			{ id: 13, description: 'Early 2026', booking_date_raw: '2026-02-01', status: 'active', is_past: true },
		];
		window.ffcAppAgenda.routes = { audience: routes.audience };
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: () => reply(200, { bookings: held }), presenceUrl: 'x' });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="past"]').hidden).toBe(false);
		expect(el.querySelector('[data-ffc-app-part="past-count"]').textContent).toBe('3');
		expect(Array.from(el.querySelectorAll('[data-ffc-app-part="past-list"] .site-pwa-label')).map((h) => h.textContent)).toEqual(['2026', '2025']);
		const past = rows(el, 'past-list');
		expect(past.map((r) => r.querySelector('.site-pwa-row-title').textContent)).toEqual(['Recent 2026', 'Early 2026', 'Old 2025']);
		expect(past[0].classList.contains('site-pwa-row-done')).toBe(true);
		expect(past[0].querySelector('.site-pwa-datebox-muted')).not.toBeNull();
		expect(past[0].querySelector('.site-pwa-status'), 'no attendance label').toBeNull();
		expect(past[0].querySelector('.ffc-icon-edit').textContent).toBe('Form · until 28/11');
		expect(past[0].querySelector('.ffc-icon-qr')).toBeNull();
		expect(past[0].querySelector('.ffc-icon-calendar'), 'a held booking has no calendar file').toBeNull();
	});

	it('shows the empty state with Book a time, which opens the Book tab', async () => {
		window.ffcAppAgenda.routes = { audience: routes.audience };
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: () => reply(200, { bookings: [] }), presenceUrl: 'x' });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="empty"]').hidden).toBe(false);
		expect(el.querySelector('[data-ffc-app-part="next"]').hidden).toBe(true);
		const book = el.querySelector('[data-ffc-app-part="empty-book"]');
		expect(book.hidden).toBe(false);
		book.click();
		expect(el.querySelector('[data-ffc-app-panel="book"]').hidden).toBe(false);
		expect(el.querySelector('[data-ffc-app-view="book"]').getAttribute('aria-selected')).toBe('true');
		expect(book.hasAttribute('aria-selected'), 'the button is not a tab').toBe(false);
	});

	it('lists the calendars by kind with the next free slot, and counts them on the tab', async () => {
		window.ffcAppAgenda.book = [
			{ kind: 'appointment', title: 'Office', url: 'https://example.org/office', next: { date: '2026-11-21', time: '15:30' } },
			{ kind: 'appointment', title: 'Coordination', url: 'https://example.org/coord', next: { date: '2026-12-11', time: '09:00' } },
			{ kind: 'appointment', title: 'Full', url: 'https://example.org/full', next: null },
			{ kind: 'audience', title: 'Auditorium', url: 'https://example.org/aud' },
		];
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: fetchBoth(), presenceUrl: 'x' });
		await settle();
		const count = el.querySelector('[data-ffc-app-part="book-count"]');
		expect(count.hidden).toBe(false);
		expect(count.textContent).toBe('4');
		el.querySelector('[data-ffc-app-view="book"]').click();
		expect(el.querySelector('[data-ffc-app-panel="book"]').hidden).toBe(false);
		expect(el.querySelector('[data-ffc-app-panel="mine"]').hidden).toBe(true);
		const book = el.querySelector('[data-ffc-app-part="book"]');
		expect(Array.from(book.querySelectorAll('.site-pwa-label')).map((h) => h.textContent)).toEqual(['Appointments', 'Rooms and spaces']);
		const links = Array.from(book.querySelectorAll('a.site-pwa-row'));
		expect(links.map((a) => a.getAttribute('href'))).toEqual(['https://example.org/office', 'https://example.org/coord', 'https://example.org/full', 'https://example.org/aud']);
		expect(links.map((a) => a.querySelector('.site-pwa-row-line').textContent)).toEqual([
			'Next free: today, 15:30', 'Next free: Fri 11 Dec, 09:00', 'Nothing free in 14 days', 'You can book for groups',
		]);
		expect(links[0].querySelector('.site-pwa-row-tile').className).toBe('site-pwa-row-tile ffc-icon-clock');
		expect(links[3].querySelector('.site-pwa-row-tile').className).toBe('site-pwa-row-tile ffc-icon-users');
		el.querySelector('[data-ffc-app-view="mine"]').click();
		expect(el.querySelector('[data-ffc-app-panel="mine"]').hidden).toBe(false);
	});

	it('reads only the routes it is given, says when no calendar is open and when the site fails', async () => {
		window.ffcAppAgenda.routes = { audience: routes.audience };
		window.ffcAppAgenda.presence = false;
		window.ffcAppAgenda.book = [];
		let el = markup();
		const fetch = vi.fn(() => reply(200, { bookings: [] }));
		window.FFC.AppAgenda.boot({ fetch, presenceUrl: 'x' });
		await settle();
		expect(fetch).toHaveBeenCalledTimes(1);
		expect(el.querySelector('[data-ffc-app-part="empty-book"]').hidden, 'nothing to book: no button').toBe(true);
		expect(el.querySelector('[data-ffc-app-part="book-count"]').hidden).toBe(true);
		expect(el.querySelector('[data-ffc-app-part="book"]').textContent).toBe('no book');

		el = markup();
		window.FFC.AppAgenda.boot({ fetch: () => reply(500, null), presenceUrl: 'x' });
		await settle();
		expect(el.querySelector('[data-ffc-app-part="status"]').textContent).toBe('failed');

		delete window.ffcAppAgenda;
		expect(window.FFC.AppAgenda.boot()).toEqual([]);
	});

	it('draws a certificate form with Show my QR, the ticket note and the consent before the button (#2893)', async () => {
		window.ffcAppAgenda.routes = {};
		window.ffcAppAgenda.forms = [
			{ date: '2026-11-21', title: 'Seminar', when: '09:00–12:00', issued: false, ticket: true, consent: 'I accept the LGPD terms', terms: 'https://example.org/privacy' },
			{ date: '2026-11-24', title: 'Workshop', when: '14:00–17:00', issued: true, ticket: false, consent: '', terms: '' },
		];
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: fetchBoth(), presenceUrl: 'https://example.org/app/s/presence/', certificatesUrl: 'https://example.org/app/s/certificates/' });
		await settle();
		const hero = el.querySelector('[data-ffc-app-part="next"]');
		expect(hero.querySelector('.site-pwa-row-title').textContent).toBe('Seminar');
		expect(hero.querySelector('.site-pwa-status').textContent).toBe('Today');
		const notes = Array.from(hero.querySelectorAll('.ffc-app-agenda-note')).map((n) => n.textContent);
		expect(notes).toEqual(['show your QR at the entrance', 'bring your ticket', 'Showing the QR accepts: I accept the LGPD terms Read the terms']);
		expect(hero.querySelector('.ffc-app-agenda-terms').getAttribute('href')).toBe('https://example.org/privacy');
		const show = hero.querySelector('.site-pwa-actions .ffc-icon-qr');
		expect(show.textContent).toBe('Show my QR');
		expect(show.getAttribute('href')).toBe('https://example.org/app/s/presence/');
		expect(hero.querySelector('.ffc-app-agenda-note').compareDocumentPosition(show) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

		const workshop = rows(el, 'list')[0];
		expect(workshop.querySelector('.site-pwa-status').textContent).toBe('Certificate issued');
		expect(workshop.querySelector('.ffc-icon-qr')).toBeNull();
		expect(workshop.querySelector('.ffc-app-agenda-note')).toBeNull();
		const view = workshop.querySelector('.ffc-app-agenda-action.ffc-icon-file');
		expect(view.textContent).toBe('View in Certificates');
		expect(view.getAttribute('href')).toBe('https://example.org/app/s/certificates/');
	});

	it('sends a reading that waits on profile data to Certificates instead of showing the QR again (#2893)', async () => {
		window.ffcAppAgenda.routes = {};
		window.ffcAppAgenda.forms = [
			{ date: '2026-11-20', title: 'Earlier', when: '08:00', issued: false, awaiting: false, ticket: false, consent: '', terms: '' },
			{ date: '2026-11-23', title: 'Reading workshop', when: '08:00–23:59', issued: false, awaiting: true, ticket: true, consent: 'I accept', terms: '' },
		];
		const el = markup();
		window.FFC.AppAgenda.boot({ fetch: fetchBoth(), presenceUrl: 'https://example.org/app/s/presence/', certificatesUrl: 'https://example.org/app/s/certificates/' });
		await settle();
		const card = rows(el, 'list').find((c) => 'Reading workshop' === c.querySelector('.site-pwa-row-title').textContent);
		expect(card.querySelector('.site-pwa-status-warning').textContent).toBe('To complete');
		expect(Array.from(card.querySelectorAll('.ffc-app-agenda-note')).map((n) => n.textContent)).toEqual(['Attendance recorded, fill in the rest']);
		expect(card.querySelector('.ffc-icon-qr')).toBeNull();
		const complete = card.querySelector('.ffc-app-agenda-action.ffc-icon-edit');
		expect(complete.textContent).toBe('Complete in Certificates');
		expect(complete.getAttribute('href')).toBe('https://example.org/app/s/certificates/');
		expect(el.querySelector('[data-ffc-app-part="next"] .site-pwa-status').textContent, 'an open form on another day keeps its own state').toBe('Certificate on the spot');
	});

	it('reads a wall-clock date without a timezone shift', () => {
		const d = window.FFC.AppAgenda.wallDate('2026-01-01');
		expect([d.getFullYear(), d.getMonth(), d.getDate()]).toEqual([2026, 0, 1]);
		expect(window.FFC.AppAgenda.wallDate('')).toBeNull();
	});
});
