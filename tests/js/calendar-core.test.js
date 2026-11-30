// Tests for `assets/js/ffc-calendar-core.js` — the shared monthly
// calendar component (window.FFC.CalendarCore constructor + prototype).
//
// Sprint 3 of the JS coverage roadmap. Wraps a real FullCalendar-like
// widget that the plugin reuses across scheduling features; tests
// drive the constructor + the navigation/selection methods.
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

beforeAll(() => {
	loadScript('assets/js/ffc-calendar-core.js');
});

beforeEach(() => {
	document.body.innerHTML = '<div id="cal"></div>';
});

function build(options = {}) {
	const $c = window.$('#cal');
	return new window.FFC.CalendarCore($c, options);
}

// Render the month that holds a Y-m-d date.
function showMonth(inst, ymd) {
	inst.currentDate = inst.parseDate(ymd);
	inst.renderDays();
}

// ----------------------------------------------------------------------
// Constructor + initial render
// ----------------------------------------------------------------------

describe('FFC.CalendarCore constructor', () => {
	it('renders the calendar root .ffc-calendar-core inside the container', () => {
		build();
		expect(document.querySelector('#cal .ffc-calendar-core')).not.toBeNull();
	});

	it('renders weekday headers from options.strings.weekdays', () => {
		build({ strings: { weekdays: ['D', 'S', 'T', 'Q', 'Q', 'S', 'S'] } });
		const headers = document.querySelectorAll('#cal .ffc-weekday-header, #cal .ffc-weekday');
		// Whatever the class is, there should be 7 weekday cells.
		expect(headers.length).toBeGreaterThanOrEqual(7);
	});

	it('logs an error and bails when container is empty', () => {
		const errSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
		const $empty = window.$('#nonexistent');
		const inst = new window.FFC.CalendarCore($empty, {});
		expect(errSpy).toHaveBeenCalled();
		// Instance should have no $container set (init bailed).
		expect(inst.$container).toBeUndefined();
		errSpy.mockRestore();
	});

	it('merges user options into the defaults (deep merge for strings)', () => {
		const inst = build({
			strings: { today: 'Hoje' },
			showLegend: false,
		});
		expect(inst.options.strings.today).toBe('Hoje');
		// Defaults preserved.
		expect(inst.options.strings.holiday).toBe('Holiday');
		expect(inst.options.showLegend).toBe(false);
	});
});

// ----------------------------------------------------------------------
// Navigation
// ----------------------------------------------------------------------

describe('FFC.CalendarCore navigation', () => {
	it('nextMonth advances the current date by 1 month', () => {
		const inst = build();
		inst.currentDate = new Date(2026, 0, 15); // Jan 2026
		inst.nextMonth();
		expect(inst.currentDate.getMonth()).toBe(1); // Feb
	});

	it('prevMonth retreats the current date by 1 month', () => {
		const inst = build();
		inst.currentDate = new Date(2026, 2, 15); // Mar
		inst.prevMonth();
		expect(inst.currentDate.getMonth()).toBe(1); // Feb
	});

	it('goToToday resets the current date to today', () => {
		const inst = build();
		inst.currentDate = new Date(2000, 0, 1);
		inst.goToToday();
		const today = new Date();
		expect(inst.currentDate.getFullYear()).toBe(today.getFullYear());
		expect(inst.currentDate.getMonth()).toBe(today.getMonth());
	});
});

// ----------------------------------------------------------------------
// Selection
// ----------------------------------------------------------------------

describe('FFC.CalendarCore selection', () => {
	it('selectDate stores the selectedDate and adds .ffc-selected to the matching day cell', () => {
		const inst = build();
		// Force a known month to be rendered so we can target a day.
		showMonth(inst, '2026-06-15');
		inst.selectDate('2026-06-15');
		expect(inst.selectedDate).toBe('2026-06-15');
		const selected = document.querySelectorAll('#cal .ffc-day.ffc-selected');
		expect(selected.length).toBeGreaterThanOrEqual(1);
	});
});

// ----------------------------------------------------------------------
// Setters
// ----------------------------------------------------------------------

describe('FFC.CalendarCore refresh', () => {

	it('refresh re-renders the days without changing the month', () => {
		const inst = build();
		showMonth(inst, '2026-06-15');
		const before = inst.$month.text();
		inst.refresh();
		expect(inst.$month.text()).toBe(before);
	});
});

// ----------------------------------------------------------------------
// Constructor edge cases
// ----------------------------------------------------------------------

describe('FFC.CalendarCore constructor edge cases', () => {
	it('replaces (not index-merges) legendItems when overridden', () => {
		const inst = build({ legendItems: [{ class: 'x', label: 'Custom' }] });
		expect(inst.options.legendItems).toEqual([{ class: 'x', label: 'Custom' }]);
		expect(document.querySelectorAll('#cal .ffc-legend-item').length).toBe(1);
	});

	it('renders a filters container when showFilters is enabled', () => {
		build({ showFilters: true });
		expect(document.querySelector('#cal .ffc-calendar-filters')).not.toBeNull();
	});
});

// ----------------------------------------------------------------------
// bindEvents — delegated click handlers
// ----------------------------------------------------------------------

describe('FFC.CalendarCore bindEvents', () => {
	it('prev / next nav buttons shift the rendered month', () => {
		const inst = build();
		showMonth(inst, '2026-06-15');
		window.$('#cal .ffc-next-month').trigger('click');
		expect(inst.currentDate.getMonth()).toBe(6); // July
		window.$('#cal .ffc-prev-month').trigger('click');
		window.$('#cal .ffc-prev-month').trigger('click');
		expect(inst.currentDate.getMonth()).toBe(4); // May
	});

	it('today button resets the current date', () => {
		const inst = build();
		showMonth(inst, '2000-01-15');
		window.$('#cal .ffc-today-btn').trigger('click');
		expect(inst.currentDate.getFullYear()).toBe(new Date().getFullYear());
	});

	it('clicking a current-month day selects it and fires onDayClick', () => {
		const onDayClick = vi.fn();
		const inst = build({ onDayClick });
		showMonth(inst, '2026-06-15');
		window.$('#cal .ffc-day[data-date="2026-06-15"]').trigger('click');
		expect(inst.selectedDate).toBe('2026-06-15');
		expect(onDayClick).toHaveBeenCalled();
		expect(onDayClick.mock.calls[0][0]).toBe('2026-06-15');
	});
});

// ----------------------------------------------------------------------
// renderDays — class + content callbacks, min/max gating, onMonthChange
// ----------------------------------------------------------------------

describe('FFC.CalendarCore renderDays', () => {
	it('disables days before minDate and after maxDate', () => {
		const inst = build({
			minDate: new Date(2026, 5, 10),
			maxDate: new Date(2026, 5, 20),
		});
		showMonth(inst, '2026-06-15');
		// Day 5 is before min, day 25 is after max → both disabled.
		expect(window.$('#cal .ffc-day[data-date="2026-06-05"]').hasClass('ffc-disabled')).toBe(true);
		expect(window.$('#cal .ffc-day[data-date="2026-06-25"]').hasClass('ffc-disabled')).toBe(true);
	});

	it('custom mode: only enabledDates are bookable, others disabled (#941)', () => {
		const inst = build({
			minDate: new Date(2026, 5, 1),
			maxDate: new Date(2026, 5, 30),
			enabledDates: ['2026-06-15', '2026-06-20'],
		});
		showMonth(inst, '2026-06-15');
		expect(window.$('#cal .ffc-day[data-date="2026-06-15"]').hasClass('ffc-disabled')).toBe(false);
		expect(window.$('#cal .ffc-day[data-date="2026-06-20"]').hasClass('ffc-disabled')).toBe(false);
		// A date not in the allowlist is disabled/closed.
		expect(window.$('#cal .ffc-day[data-date="2026-06-16"]').hasClass('ffc-disabled')).toBe(true);
	});

	it('applies custom classes from getDayClasses and content from getDayContent', () => {
		const inst = build({
			getDayClasses: (dateStr) => (dateStr === '2026-06-15' ? ['ffc-mark'] : []),
			getDayContent: (dateStr) => (dateStr === '2026-06-15' ? '<span class="custom-content">!</span>' : ''),
		});
		showMonth(inst, '2026-06-15');
		expect(window.$('#cal .ffc-day[data-date="2026-06-15"]').hasClass('ffc-mark')).toBe(true);
		expect(window.$('#cal .ffc-day[data-date="2026-06-15"] .custom-content').length).toBe(1);
	});

	it('tells getDayContent which days are closed (#2218)', () => {
		const seen = {};
		const inst = build({
			disabledDays: [0, 6],
			getDayContent: (dateStr, date, isHoliday, isClosed) => {
				seen[dateStr] = isClosed;
				return '';
			},
		});
		showMonth(inst, '2026-06-15');
		expect(seen['2026-06-14']).toBe(true); // Sunday
		expect(seen['2026-06-15']).toBe(false); // Monday
	});

	it('re-applies the ffc-selected class to the selected date on re-render', () => {
		const inst = build();
		showMonth(inst, '2026-06-15');
		inst.selectDate('2026-06-15');
		inst.renderDays(); // re-render keeps the selection highlighted
		expect(window.$('#cal .ffc-day[data-date="2026-06-15"]').hasClass('ffc-selected')).toBe(true);
	});

	it('fires onMonthChange only when the rendered year/month actually changes', () => {
		const onMonthChange = vi.fn();
		const inst = build({ onMonthChange });
		showMonth(inst, '2026-06-15');
		const callsAfterJune = onMonthChange.mock.calls.length;
		expect(callsAfterJune).toBeGreaterThanOrEqual(1);
		// A bare re-render of the same month must NOT re-fire it.
		inst.renderDays();
		expect(onMonthChange.mock.calls.length).toBe(callsAfterJune);
		// Navigating to a new month DOES re-fire it.
		showMonth(inst, '2026-07-15');
		expect(onMonthChange.mock.calls.length).toBe(callsAfterJune + 1);
		expect(onMonthChange.mock.calls.at(-1)).toEqual([2026, 7]); // 1-indexed month
	});
});

// ----------------------------------------------------------------------
// Misc accessors + destroy
// ----------------------------------------------------------------------

describe('FFC.CalendarCore accessors + destroy', () => {
	it('parseDate parses a Y-m-d string into a local Date', () => {
		const inst = build();
		const d = inst.parseDate('2027-03-09');
		expect(d.getFullYear()).toBe(2027);
		expect(d.getMonth()).toBe(2);
		expect(d.getDate()).toBe(9);
	});

	it('destroy empties the container and removes handlers', () => {
		const inst = build();
		inst.destroy();
		expect(window.$('#cal').children().length).toBe(0);
	});

	it('destroy removes only its own handlers, not a page script\'s on the same container (#2344)', () => {
		const inst = build();
		const own = vi.fn();
		window.$('#cal').on('click', own);
		inst.destroy();
		window.$('#cal').trigger('click');
		expect(own).toHaveBeenCalledTimes(1);
		expect(window.$('#cal').data('ffcCalendarCore')).toBeUndefined();
	});

	it('a second calendar on the same container replaces the first, so a click is answered once (#2344)', () => {
		const first = vi.fn();
		const second = vi.fn();
		build({ onDayClick: first });
		build({ onDayClick: second });
		const $day = window.$('#cal .ffc-day:not(.ffc-disabled):not(.ffc-other-month)').first();
		expect($day.length).toBe(1);
		$day.trigger('click');
		expect(first).not.toHaveBeenCalled();
		expect(second).toHaveBeenCalledTimes(1);
		expect(window.$('#cal .ffc-calendar-core').length).toBe(1);
	});
});

// ----------------------------------------------------------------------
// Keyboard and screen readers (#2244)
// ----------------------------------------------------------------------

describe('FFC.CalendarCore keyboard', () => {
	function key(el, name) {
		el.dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true }));
	}

	function monthDays() {
		return Array.from(document.querySelectorAll('#cal .ffc-day[data-ffc-focusable]'));
	}

	it('names the month arrows and announces the month heading', () => {
		build({ strings: { prevMonth: 'Mês anterior', nextMonth: 'Próximo mês' } });
		expect(document.querySelector('#cal .ffc-prev-month').getAttribute('aria-label')).toBe('Mês anterior');
		expect(document.querySelector('#cal .ffc-next-month').getAttribute('aria-label')).toBe('Próximo mês');
		expect(document.querySelector('#cal .ffc-current-month').getAttribute('aria-live')).toBe('polite');
	});

	it('makes each day of the month a named button with one tab stop', () => {
		const inst = build();
		inst.currentDate = new Date(2999, 4, 1);
		inst.renderDays();

		const days = monthDays();
		expect(days).toHaveLength(31);
		expect(days[19].getAttribute('role')).toBe('button');
		expect(days[19].getAttribute('aria-label')).toBe('20 May 2999');
		expect(days.filter((d) => d.getAttribute('tabindex') === '0')).toHaveLength(1);
		expect(document.querySelector('#cal .ffc-other-month[data-ffc-focusable]')).toBeNull();
	});

	it('marks a day that cannot be picked instead of hiding it', () => {
		const inst = build({ disabledDays: [0] });
		inst.currentDate = new Date(2999, 4, 1);
		inst.renderDays();

		const sunday = document.querySelector('#cal .ffc-day[data-date="2999-05-05"]');
		expect(sunday.getAttribute('aria-disabled')).toBe('true');
		expect(document.querySelector('#cal .ffc-day[data-date="2999-05-06"]').hasAttribute('aria-disabled')).toBe(false);
	});

	it('moves the focus with the arrows, Home and End, keeping one tab stop', () => {
		const inst = build();
		inst.currentDate = new Date(2999, 4, 1);
		inst.renderDays();
		const days = monthDays();
		days.forEach((d) => d.setAttribute('tabindex', '-1'));
		days[9].setAttribute('tabindex', '0');

		key(days[9], 'ArrowRight');
		expect(document.activeElement).toBe(days[10]);
		key(days[10], 'ArrowDown');
		expect(document.activeElement).toBe(days[17]);
		key(days[17], 'ArrowUp');
		expect(document.activeElement).toBe(days[10]);
		key(days[10], 'Home');
		expect(document.activeElement).toBe(days[0]);
		key(days[0], 'ArrowLeft');
		expect(document.activeElement).toBe(days[0], 'The first day stops at the edge.');
		key(days[0], 'End');
		expect(document.activeElement).toBe(days[30]);
		expect(monthDays().filter((d) => d.getAttribute('tabindex') === '0')).toEqual([days[30]]);
	});

	it('picks the focused day with Enter or Space, and not a day that cannot be picked', () => {
		const onDayClick = vi.fn();
		const inst = build({ disabledDays: [0], onDayClick: onDayClick });
		inst.currentDate = new Date(2999, 4, 1);
		inst.renderDays();

		const monday = document.querySelector('#cal .ffc-day[data-date="2999-05-06"]');
		key(monday, 'Enter');
		expect(onDayClick).toHaveBeenCalledWith('2999-05-06', expect.anything());
		expect(monday.getAttribute('aria-pressed')).toBe('true');

		key(document.querySelector('#cal .ffc-day[data-date="2999-05-05"]'), ' ');
		expect(onDayClick).toHaveBeenCalledTimes(1);
	});
});
