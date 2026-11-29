// Tests for `assets/js/ffc-user-dashboard-cal-export.js`.
//
// The file exposes `FFC.Dashboard.calExport.buildButton(event)` and binds
// the dropdown click handlers (toggle, ICS download, click-outside). It
// depends on a minimal `FFC.Dashboard.helpers.pad2` shim + global
// `ffcDashboard` localized strings, both of which we install before
// loading the script.
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

function installDeps() {
	window.FFC = window.FFC || {};
	window.FFC.Dashboard = {
		helpers: {
			pad2(n) {
				return n < 10 ? '0' + n : '' + n;
			},
		},
	};
	window.ffcDashboard = {
		siteName: 'Test Site',
		wpTimezone: 'America/Sao_Paulo',
		icsZone: {
			tzid: 'America/Sao_Paulo',
			vtimezone: 'BEGIN:VTIMEZONE\r\nTZID:America/Sao_Paulo\r\nEND:VTIMEZONE\r\n',
			offset: 0,
		},
		strings: {
			exportToCalendar: 'Export to Calendar',
			otherIcs: 'Other (.ics)',
		},
	};
}

function makeEvent(overrides = {}) {
	return {
		uid: 'evt-1',
		date: '2026-05-20',
		startTime: '09:00',
		endTime: '10:30',
		summary: 'Appointment',
		description: 'Bring docs',
		location: 'Room 4',
		...overrides,
	};
}

describe('ffc-user-dashboard-cal-export — buildButton', () => {
	beforeEach(() => {
		document.body.innerHTML = '';
		installDeps();
		loadScript('assets/js/ffc-user-dashboard-cal-export.js');
	});

	it('exposes calExport.buildButton on FFC.Dashboard', () => {
		expect(typeof window.FFC.Dashboard.calExport.buildButton).toBe('function');
	});

	it('renders a wrapping div with .ffc-cal-export-wrap and a dropdown', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		const tmp = document.createElement('div');
		tmp.innerHTML = html;

		expect(tmp.querySelector('.ffc-cal-export-wrap')).not.toBeNull();
		expect(tmp.querySelector('.ffc-cal-export-btn')).not.toBeNull();
		expect(tmp.querySelector('.ffc-cal-export-dropdown')).not.toBeNull();
	});

	it('builds a Google Calendar URL with required params + ctz timezone', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		const tmp = document.createElement('div');
		tmp.innerHTML = html;

		const links = Array.from(tmp.querySelectorAll('a'));
		const google = links.find((a) =>
			a.getAttribute('href').startsWith('https://calendar.google.com/')
		);
		expect(google).toBeDefined();
		const href = google.getAttribute('href');
		expect(href).toContain('action=TEMPLATE');
		expect(href).toContain('text=Appointment');
		// 2026-05-20 09:00 → 20260520T090000, 2026-05-20 10:30 → 20260520T103000
		expect(href).toContain('20260520T090000');
		expect(href).toContain('20260520T103000');
		expect(href).toContain('location=Room%204');
		expect(href).toContain('ctz=America%2FSao_Paulo');
	});

	it('builds an Outlook URL with rru=addevent and ISO-like local time', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		const tmp = document.createElement('div');
		tmp.innerHTML = html;

		const outlook = Array.from(tmp.querySelectorAll('a')).find((a) =>
			a.getAttribute('href').startsWith('https://outlook.live.com/')
		);
		expect(outlook).toBeDefined();
		const href = outlook.getAttribute('href');
		expect(href).toContain('rru=addevent');
		expect(href).toContain('subject=Appointment');
		expect(href).toContain('startdt=2026-05-20T09%3A00%3A00');
		expect(href).toContain('enddt=2026-05-20T10%3A30%3A00');
	});

	it('escapes quotes in the embedded JSON so the data attribute parses safely', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(
			makeEvent({ summary: "Quoted 'title' & more" })
		);
		// JSON `"` quotes are entity-encoded so they don't break the host
		// data-event="..." attribute; the apostrophe receives the same
		// treatment for consistency.
		expect(html).toContain('&quot;summary&quot;');
		expect(html).toContain('&#39;title&#39;');

		// And parsing it back round-trips to a usable object — the encoded
		// form decodes cleanly when the browser reads the attribute.
		const tmp = document.createElement('div');
		tmp.innerHTML = html;
		const raw = tmp.querySelector('.ffc-cal-export-ics').getAttribute('data-event');
		expect(() => JSON.parse(raw)).not.toThrow();
		expect(JSON.parse(raw).summary).toBe("Quoted 'title' & more");
	});

	it('localizes the trigger button label from ffcDashboard.strings', () => {
		window.ffcDashboard.strings.exportToCalendar = 'Salvar no calendário';
		// Re-evaluating the script picks up the new strings via the closure.
		loadScript('assets/js/ffc-user-dashboard-cal-export.js');
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		expect(html).toContain('Salvar no calendário');
	});

	it('falls back to English labels when the localized strings are missing', () => {
		window.ffcDashboard.strings = {};
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		const tmp = document.createElement('div');
		tmp.innerHTML = html;
		expect(tmp.querySelector('.ffc-cal-export-btn').textContent).toBe('Export to Calendar');
		expect(tmp.querySelector('.ffc-cal-export-ics').textContent).toBe('Other (.ics)');
	});

	// #1826: every icon is a registry class drawn in currentColor; no inline
	// SVG, and no colour of its own to break the dark theme or a light accent.
	it('draws every icon from the registry classes, with no inline SVG or colour', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent());
		const tmp = document.createElement('div');
		tmp.innerHTML = html;

		expect(tmp.querySelector('svg')).toBeNull();
		expect(html).not.toMatch(/#[0-9a-fA-F]{3,6}\b/);

		// The calendar icon is the family button's own class (#1874); only
		// the caret after the label is a child.
		const btn = tmp.querySelector('.ffc-cal-export-btn');
		expect(btn.className).toBe('ffc-btn ffc-btn-neutral ffc-icon-calendar ffc-cal-export-btn');
		const btnIcons = Array.from(btn.querySelectorAll(':scope > span')).map((s) => s.className);
		expect(btnIcons).toEqual(['ffc-icon-chevron-down']);

		const linkIcons = Array.from(tmp.querySelectorAll('.ffc-cal-export-dropdown a > span')).map((s) => s.className);
		expect(linkIcons).toEqual(['ffc-icon-cal-google', 'ffc-icon-cal-outlook', 'ffc-icon-download']);
		tmp.querySelectorAll('span[class^="ffc-icon-"]').forEach((s) => {
			expect(s.getAttribute('aria-hidden')).toBe('true');
		});
	});
});

describe('ffc-user-dashboard-cal-export — dropdown interactions', () => {
	beforeEach(() => {
		document.body.innerHTML = '';
		installDeps();
		loadScript('assets/js/ffc-user-dashboard-cal-export.js');
		document.body.innerHTML = window.FFC.Dashboard.calExport.buildButton(
			makeEvent()
		);
	});

	it('triggers an ICS download when the .ics link is clicked', () => {
		// Stub the download primitives that jsdom does not implement.
		const createObjectURL = vi.fn(() => 'blob:fake');
		const revokeObjectURL = vi.fn();
		window.URL.createObjectURL = createObjectURL;
		window.URL.revokeObjectURL = revokeObjectURL;

		// Spy on anchor click so we can verify the download was attempted.
		const clickSpy = vi
			.spyOn(window.HTMLAnchorElement.prototype, 'click')
			.mockImplementation(() => {});

		window.$('.ffc-cal-export-ics').trigger('click');

		expect(createObjectURL).toHaveBeenCalled();
		expect(clickSpy).toHaveBeenCalled();
		expect(revokeObjectURL).toHaveBeenCalledWith('blob:fake');
		clickSpy.mockRestore();
	});

	it('toggles the dropdown open on trigger-button click and closes other open dropdowns', () => {
		// Add a second, already-open dropdown so the "close siblings" path runs.
		document.body.insertAdjacentHTML(
			'beforeend',
			window.FFC.Dashboard.calExport.buildButton(makeEvent({ uid: 'evt-2' }))
		);
		const wraps = document.querySelectorAll('.ffc-cal-export-wrap');
		// Force the second one open.
		wraps[1].querySelector('.ffc-cal-export-dropdown').classList.add('is-open');

		// Click the first trigger button.
		window.$(wraps[0]).find('.ffc-cal-export-btn').trigger('click');

		expect(wraps[0].querySelector('.ffc-cal-export-dropdown').classList.contains('is-open')).toBe(true);
		// The previously-open sibling was closed.
		expect(wraps[1].querySelector('.ffc-cal-export-dropdown').classList.contains('is-open')).toBe(false);

		// A second click toggles it back closed.
		window.$(wraps[0]).find('.ffc-cal-export-btn').trigger('click');
		expect(wraps[0].querySelector('.ffc-cal-export-dropdown').classList.contains('is-open')).toBe(false);
	});

	it('places the open menu under its button, fixed, so no table clips it', () => {
		document.body.insertAdjacentHTML('beforeend', window.FFC.Dashboard.calExport.buildButton(makeEvent()));
		const btn = document.querySelector('.ffc-cal-export-btn');
		btn.getBoundingClientRect = () => ({ top: 100, bottom: 130, left: 300, right: 460 });
		const h = vi.spyOn(window.$.fn, 'outerHeight').mockReturnValue(120);
		const w = vi.spyOn(window.$.fn, 'outerWidth').mockReturnValue(200);
		window.innerHeight = 800;

		window.$(btn).trigger('click');
		const menu = document.querySelector('.ffc-cal-export-dropdown');

		expect(menu.style.top).toBe('134px');
		expect(menu.style.left).toBe('260px');
		h.mockRestore();
		w.mockRestore();
	});

	it('opens the menu above its button near the bottom of the screen', () => {
		document.body.insertAdjacentHTML('beforeend', window.FFC.Dashboard.calExport.buildButton(makeEvent()));
		const btn = document.querySelector('.ffc-cal-export-btn');
		btn.getBoundingClientRect = () => ({ top: 700, bottom: 730, left: 300, right: 460 });
		const h = vi.spyOn(window.$.fn, 'outerHeight').mockReturnValue(120);
		const w = vi.spyOn(window.$.fn, 'outerWidth').mockReturnValue(200);
		window.innerHeight = 800;

		window.$(btn).trigger('click');

		expect(document.querySelector('.ffc-cal-export-dropdown').style.top).toBe('576px');
		h.mockRestore();
		w.mockRestore();
	});

	it('closes an open menu when the page scrolls, since a fixed menu does not follow its button', () => {
		document.body.insertAdjacentHTML('beforeend', window.FFC.Dashboard.calExport.buildButton(makeEvent()));
		const menu = document.querySelector('.ffc-cal-export-dropdown');
		menu.classList.add('is-open');

		window.dispatchEvent(new Event('scroll'));

		expect(menu.classList.contains('is-open')).toBe(false);
	});

	it('handles an ICS download for an event with an empty summary (escapeIcsText empty-string guard)', () => {
		document.body.innerHTML = window.FFC.Dashboard.calExport.buildButton(
			makeEvent({ summary: '', description: '', location: '' })
		);
		window.URL.createObjectURL = vi.fn(() => 'blob:fake');
		window.URL.revokeObjectURL = vi.fn();
		const clickSpy = vi
			.spyOn(window.HTMLAnchorElement.prototype, 'click')
			.mockImplementation(() => {});

		window.$('.ffc-cal-export-ics').trigger('click');

		expect(window.URL.createObjectURL).toHaveBeenCalled();
		clickSpy.mockRestore();
	});
});

describe('ffc-user-dashboard-cal-export — booking ranges (#1946)', () => {
	beforeEach(() => {
		document.body.innerHTML = '';
		installDeps();
		loadScript('assets/js/ffc-user-dashboard-cal-export.js');
	});

	function icsOf(event) {
		let content = '';
		const RealBlob = window.Blob;
		window.Blob = function (parts) { content = parts.join(''); return new RealBlob(parts); };
		window.URL.createObjectURL = vi.fn(() => 'blob:fake');
		window.URL.revokeObjectURL = vi.fn();
		const clickSpy = vi.spyOn(window.HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
		document.body.innerHTML = window.FFC.Dashboard.calExport.buildButton(event);
		window.$('.ffc-cal-export-ics').trigger('click');
		clickSpy.mockRestore();
		window.Blob = RealBlob;
		return content;
	}

	it('repeats a daily range until its last day and leaves out its skipped days', () => {
		const ics = icsOf(makeEvent({
			date: '2026-05-20',
			endDate: '2026-05-20',
			rrule: 'FREQ=DAILY;UNTIL=20260523T235959',
			exdates: ['2026-05-21'],
		}));

		expect(ics).toContain('DTSTART;TZID=America/Sao_Paulo:20260520T090000\r\n');
		expect(ics).toContain('DTEND;TZID=America/Sao_Paulo:20260520T103000\r\n');
		// UNTIL in UTC once DTSTART names a zone: 23:59:59 at -03:00 (#2689).
		expect(ics).toContain('RRULE:FREQ=DAILY;UNTIL=20260524T025959Z\r\n');
		expect(ics).toContain('EXDATE;TZID=America/Sao_Paulo:20260521T090000\r\n');
	});

	it('ends a span on its last day', () => {
		const ics = icsOf(makeEvent({ date: '2026-05-20', endDate: '2026-05-22', startTime: '14:00', endTime: '10:00' }));

		expect(ics).toContain('DTSTART;TZID=America/Sao_Paulo:20260520T140000');
		expect(ics).toContain('DTEND;TZID=America/Sao_Paulo:20260522T100000');
		expect(ics).not.toContain('RRULE');
	});

	it('declares the site zone before the event that names it (#2689)', () => {
		const ics = icsOf(makeEvent({ date: '2026-05-20' }));

		expect(ics).toContain('METHOD:PUBLISH\r\nBEGIN:VTIMEZONE\r\nTZID:America/Sao_Paulo\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\n');
	});

	it('writes UTC for a site zone set as an offset (#2689)', () => {
		window.ffcDashboard.icsZone = { tzid: '', vtimezone: '', offset: -10800 };
		const ics = icsOf(makeEvent({
			date: '2026-05-20',
			rrule: 'FREQ=DAILY;UNTIL=20260523T235959',
			exdates: ['2026-05-21'],
		}));

		expect(ics).not.toContain('VTIMEZONE');
		expect(ics).toContain('DTSTART:20260520T120000Z\r\n');
		expect(ics).toContain('EXDATE:20260521T120000Z\r\n');
		expect(ics).toContain('UNTIL=20260524T025959Z');
	});

	it('carries the range to the Google and Outlook links', () => {
		const html = window.FFC.Dashboard.calExport.buildButton(makeEvent({
			date: '2026-05-20',
			endDate: '2026-05-22',
			rrule: 'FREQ=DAILY;UNTIL=20260522T235959',
		}));
		const urls = Array.from(new DOMParser().parseFromString(html, 'text/html').querySelectorAll('a[target]')).map((a) => decodeURIComponent(a.getAttribute('href')));

		expect(urls[0]).toContain('dates=20260520T090000/20260522T103000');
		expect(urls[0]).toContain('recur=RRULE:FREQ=DAILY;UNTIL=20260522T235959');
		expect(urls[1]).toContain('enddt=2026-05-22T10:30:00');
	});
});
