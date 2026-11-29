// Render tests for the Appointments panel
// (assets/js/ffc-user-dashboard-appointments.js).
//
// The panel reads from #ffc-tabpanel-appointments and writes a filter bar + one
// table per section (upcoming / past / cancelled). Tests cover: empty
// state, sectioning by status, row counts, receipt-button visibility,
// and the ffc-row-cancelled CSS class.
//
// Part of S4 of #163.
import { describe, it, expect, beforeAll, beforeEach } from 'vitest';
import { installDashboardFixtures, loadDashboardCore, loadPanel } from './dashboard-fixtures.js';

beforeAll(() => {
	installDashboardFixtures();
	// Add a few i18n keys the appointments panel uses on top of the
	// default fixture set so the section headers come out readable.
	Object.assign(window.ffcDashboard.strings, {
		upcoming: 'Upcoming',
		past: 'Past',
		calendar: 'Calendar',
		time: 'Time',
		viewReceipt: 'View Receipt',
		cancelAppointment: 'Cancel',
	});
	loadDashboardCore();
	loadPanel('cal-export'); // dependency — appointments uses FFC.Dashboard.calExport.buildButton
	loadPanel('appointments');
});

beforeEach(() => {
	document.getElementById('ffc-tabpanel-appointments').innerHTML = '';
	window.localStorage.setItem('ffc_page_size', '25');
});

const panel = () => window.FFC.Dashboard.panels.appointments;

const FAR_PAST   = '2000-01-01';
const FAR_FUTURE = '2999-12-31';

function makeAppt(over = {}) {
	return Object.assign({
		calendar_title: 'My calendar',
		appointment_date: '01/01/2999',
		appointment_date_raw: FAR_FUTURE,
		start_time: '10:00',
		start_time_raw: '10:00',
		end_time: '11:00',
		end_time_raw: '11:00',
		status: 'confirmed',
		status_label: 'Confirmed',
		receipt_url: '',
		id: Math.random(),
	}, over);
}

describe('FFC.Dashboard.panels.appointments.render', () => {
	it('renders the empty state when there are no appointments', () => {
		panel().render([], 1);
		const container = document.getElementById('ffc-tabpanel-appointments');
		expect(container.querySelector('.ffc-empty-state')).not.toBeNull();
		expect(container.textContent).toContain('No appointments');
		expect(container.querySelector('table')).toBeNull();
	});

	it('renders three sections (upcoming + past + cancelled) when all three exist', () => {
		const items = [
			makeAppt({ status: 'confirmed', appointment_date_raw: FAR_FUTURE }),
			makeAppt({ status: 'completed', appointment_date_raw: FAR_PAST, is_past: true }),
			makeAppt({ status: 'cancelled', appointment_date_raw: FAR_FUTURE }),
		];
		panel().render(items, 1);
		const headers = document.querySelectorAll('#ffc-tabpanel-appointments h3');
		expect(headers.length).toBe(3);
		const labels = Array.from(headers).map((h) => h.textContent);
		// Each heading carries its section's total (#1836).
		expect(labels).toEqual(['Upcoming (1)', 'Past (1)', 'Cancelled (1)']);
	});

	it('omits sections that have no items', () => {
		// Only upcoming → only one section.
		panel().render([makeAppt(), makeAppt()], 1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments h3').length).toBe(1);
		expect(document.querySelector('#ffc-tabpanel-appointments h3').textContent).toBe('Upcoming (2)');
	});

	it('splits on the server is_past flag, not the browser date (#2246)', () => {
		panel().render([
			// Far past by date, but the server says the site's today has not passed it.
			makeAppt({ appointment_date_raw: FAR_PAST, is_past: false, calendar_title: 'tonight' }),
			makeAppt({ appointment_date_raw: FAR_FUTURE, is_past: true, calendar_title: 'done' }),
		], 1);
		const sections = document.querySelectorAll('#ffc-tabpanel-appointments .ffc-dashboard-section');
		expect(sections.length).toBe(2);
		expect(sections[0].textContent).toContain('tonight');
		expect(sections[1].textContent).toContain('done');
	});

	it('orders Upcoming by date, then start time, then id (#2246)', () => {
		panel().render([
			makeAppt({ id: 3, appointment_date_raw: '2999-01-02', start_time_raw: '09:00', calendar_title: 'C' }),
			makeAppt({ id: 2, appointment_date_raw: '2999-01-01', start_time_raw: '14:00', calendar_title: 'B' }),
			makeAppt({ id: 9, appointment_date_raw: '2999-01-01', start_time_raw: '09:00', calendar_title: 'A2' }),
			makeAppt({ id: 1, appointment_date_raw: '2999-01-01', start_time_raw: '09:00', calendar_title: 'A1' }),
		], 1);
		const titles = Array.from(document.querySelectorAll('#ffc-tabpanel-appointments tbody tr td:first-child'))
			.map((td) => td.textContent.trim());
		expect(titles).toEqual(['A1', 'A2', 'B', 'C']);
	});

	it("applies 'ffc-row-cancelled' / 'ffc-row-past' classes to the right rows", () => {
		panel().render([
			makeAppt({ status: 'completed', appointment_date_raw: FAR_PAST, is_past: true, calendar_title: 'past one' }),
			makeAppt({ status: 'cancelled', calendar_title: 'cancelled one' }),
		], 1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments tr.ffc-row-past').length).toBe(1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments tr.ffc-row-cancelled').length).toBe(1);
	});

	it('exports the appointment using the raw wall-clock end time, not the display-formatted end_time', () => {
		// Regression: end_time is display-formatted and, before the fix, was
		// TZ-shifted (e.g. 13:25 rendered as 10:25 in UTC-3). The calendar
		// export must use end_time_raw so the exported end matches the booking.
		panel().render([makeAppt({ start_time_raw: '13:00', end_time: '10:25', end_time_raw: '13:25' })], 1);
		const googleLink = document.querySelector('#ffc-tabpanel-appointments .ffc-cal-export-dropdown a[href*="calendar.google.com"]');
		expect(googleLink).not.toBeNull();
		const href = decodeURIComponent(googleLink.getAttribute('href'));
		expect(href).toContain('T130000/'); // raw start
		expect(href).toContain('T132500');  // raw end
		expect(href).not.toContain('T102500'); // the buggy shifted end must not appear
	});

	it('renders the receipt button when receipt_url is set, omits it otherwise', () => {
		panel().render([
			makeAppt({ receipt_url: 'https://x.test/receipt/1' }),
			makeAppt({ receipt_url: '' }),
		], 1);
		const buttons = document.querySelectorAll('#ffc-tabpanel-appointments .ffc-btn-receipt');
		expect(buttons.length).toBe(1);
		expect(buttons[0].getAttribute('href')).toBe('https://x.test/receipt/1');
		// The icon is the registry's document class (#1826), not a data: mask.
		expect(buttons[0].classList.contains('ffc-icon-file')).toBe(true);
	});

	it('escapes HTML in the calendar_title cell so injected markup cannot execute', () => {
		panel().render([makeAppt({ calendar_title: '<img src=x onerror=alert(1)>' })], 1);
		const container = document.getElementById('ffc-tabpanel-appointments');
		expect(container.querySelector('img')).toBeNull();
		expect(container.textContent).toContain('<img src=x onerror=alert(1)>');
	});

	it('names the session beside the calendar when the appointment has one (#2405)', () => {
		panel().render([makeAppt({ calendar_title: 'Clinic', session_name: 'Room B' }), makeAppt({ calendar_title: 'Lab' })], 1);
		const text = document.getElementById('ffc-tabpanel-appointments').textContent;
		expect(text).toContain('Clinic · Room B');
		expect(text).toContain('Lab');
		expect(text).not.toContain('Lab ·');
	});

	it('keeps a quote-breakout receipt_url inside the href and sets rel=noopener', () => {
		panel().render([makeAppt({ receipt_url: 'https://x.test/"><img src=x onerror=alert(1)>' })], 1);
		const buttons = document.querySelectorAll('#ffc-tabpanel-appointments .ffc-btn-receipt');
		// escAttr() neutralises the closing quote: one anchor, no smuggled <img>.
		expect(buttons.length).toBe(1);
		expect(document.querySelector('#ffc-tabpanel-appointments td img')).toBeNull();
	});

	it('adds rel="noopener noreferrer" to the target=_blank receipt link', () => {
		panel().render([makeAppt({ receipt_url: 'https://x.test/receipt/1' })], 1);
		const link = document.querySelector('#ffc-tabpanel-appointments .ffc-btn-receipt');
		expect(link.getAttribute('target')).toBe('_blank');
		expect(link.getAttribute('rel')).toBe('noopener noreferrer');
	});

	it('attaches the prefixed status class with the status value', () => {
		panel().render([
			makeAppt({ status: 'confirmed', status_label: 'Confirmed' }),
			makeAppt({ status: 'completed', status_label: 'Done', appointment_date_raw: FAR_PAST, is_past: true }),
		], 1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments .ffc-pill.ffc-dashboard-status-confirmed').length).toBe(1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments .ffc-pill.ffc-dashboard-status-completed').length).toBe(1);
	});

	// #1151: the badge was `appointment-status status-<state>` — the only
	// unprefixed name this plugin published to the frontend, on a sheet that
	// loads inside whatever theme the site runs. The unprefixed name must not
	// come back, and it is not enough to assert the new one is present: both
	// classes can coexist on one element.
	it('publishes no unprefixed status class', () => {
		panel().render([makeAppt({ status: 'confirmed', status_label: 'Confirmed' })], 1);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments .appointment-status').length).toBe(0);
		expect(document.querySelectorAll('#ffc-tabpanel-appointments .status-confirmed').length).toBe(0);
	});
});

describe('FFC.Dashboard.panels.appointments — escaping (#2246)', () => {
	it('prints every value as text and keeps the status class to class characters', () => {
		panel().render([makeAppt({
			appointment_date: '<i>d</i>',
			start_time: '<i>t</i>',
			status: 'confirmed" onclick="x',
			status_label: '<img src=x>',
		})], 1);
		const container = document.getElementById('ffc-tabpanel-appointments');
		expect(container.querySelector('tbody i, tbody img')).toBeNull();
		const pill = container.querySelector('.ffc-pill');
		expect(pill.getAttribute('onclick')).toBeNull();
		expect(pill.className).toContain('ffc-dashboard-status-confirmedonclickx');
	});

	it('says when a filter matches nothing', () => {
		const appts = [makeAppt()];
		panel().render(appts, 1);
		document.querySelector('#ffc-tabpanel-appointments .ffc-filter-search').value = 'no-such-thing';
		panel().render(appts, 1);
		expect(document.querySelector('#ffc-tabpanel-appointments .ffc-empty-filtered')).not.toBeNull();
	});
});
