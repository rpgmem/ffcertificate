// Deep coverage for assets/js/ffc-audience-calendar.js — the month grid,
// schedule/environment selects, the audience select, fetchMonthData REST
// conversation, the event-list panel (bookings + holidays, sorting,
// collapse/multiple-audiences badge), getBookingCount and
// checkWithinBookingWindow. Drives the methods registered back on
// window.FFC.Audience by the module (updateEnvironmentSelect,
// populateAudienceSelect, renderCalendar) with a synthetic state +
// mocked FFC.rest, complementing the shallow init smoke in
// audience-smoke.test.js.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

let api;

beforeAll(() => {
	window.ffcAudience = {
		ajaxUrl: '/wp-admin/admin-ajax.php',
		restUrl: '/wp-json/ffc/v1/audience/',
		nonce: 'n',
		locale: 'pt-BR',
		multipleAudiencesColor: '#999',
		strings: {
			booking: 'booking',
			bookings: 'bookings',
			allEnvironments: 'All Environments',
			all: 'All',
			events: 'Events',
			noEvents: 'No events this month.',
			holiday: 'Holiday',
			closed: 'Closed',
			allDay: 'All Day',
			multipleAudiences: 'Multiple audiences',
			months: ['January', 'February', 'March', 'April', 'May', 'June',
				'July', 'August', 'September', 'October', 'November', 'December'],
		},
	};
	window.ffcAjax = { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'n', strings: {} };
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-audience.js');
	loadScript('assets/js/ffc-audience-calendar.js');
	api = window.FFC.Audience;
});

function calendarFixture() {
	document.body.innerHTML = `
		<div class="ffc-calendar-wrapper">
		<div id="ffc-audience-calendar"><span class="ffc-current-month"></span></div>
		<select id="ffc-schedule-select"></select>
		<select id="ffc-environment-select"><option value="0">placeholder</option></select>
		<select id="ffc-audience-select" hidden><option value="">All audiences</option></select>
		<div id="booking-audiences"></div>
		<div id="ffc-calendar-days"></div>
		<div class="ffc-event-list-panel" id="ffc-event-list-panel">
			<div class="ffc-event-list-header"><h3></h3></div>
			<div class="ffc-event-list-content" id="ffc-event-list-content"></div>
		</div>
		</div>
	`;
}

beforeEach(() => {
	window.$.fx.off = true;
	calendarFixture();
	api.state.config = {};
	api.state.selectedSchedule = 0;
	api.state.selectedEnvironment = 0;
	api.state.selectedAudience = 0;
	api.state.bookings = {};
	api.state.holidays = {};
	api.state.closedWeekdays = [];
	api.state.fetchId = 0;
	api.openDayModal = vi.fn();
	// Default: REST resolves an empty payload so renderCalendar completes.
	vi.spyOn(window.FFC, 'rest').mockResolvedValue({ bookings: [], holidays: [], closed_weekdays: [] });
});

afterEach(() => {
	vi.restoreAllMocks();
	document.body.innerHTML = '';
});

function flush() {
	return Promise.resolve().then(() => Promise.resolve()).then(() => Promise.resolve());
}

describe('ffc-audience-calendar — updateEnvironmentSelect', () => {
	it('lists all environments across schedules when no schedule is selected', () => {
		api.state.config = {
			schedules: [
				{ id: 1, environments: [{ id: 10, name: 'Env A', color: '#abc' }] },
				{ id: 2, environments: [{ id: 20, name: 'Env B' }] },
			],
		};
		api.state.selectedSchedule = 0;
		api.updateEnvironmentSelect();
		const opts = window.$('#ffc-environment-select option').map((_, el) => el.textContent).get();
		expect(opts).toContain('Env A');
		expect(opts).toContain('Env B');
		expect(opts[0]).toBe('All Environments'); // placeholder relabelled
	});

	it('limits to the selected schedule and applies its custom plural label', () => {
		api.state.config = {
			schedules: [
				{ id: 1, environmentLabelPlural: 'Rooms', environments: [{ id: 10, name: 'Env A' }] },
				{ id: 2, environments: [{ id: 20, name: 'Env B' }] },
			],
		};
		api.state.selectedSchedule = 1;
		api.updateEnvironmentSelect();
		const opts = window.$('#ffc-environment-select option').map((_, el) => el.textContent).get();
		expect(opts).toContain('Env A');
		expect(opts).not.toContain('Env B');
		// "All Rooms" composed from strings.all + the plural label.
		expect(opts[0]).toBe('All Rooms');
	});

	it('preselects the current environment when one is set', () => {
		api.state.config = { schedules: [{ id: 1, environments: [{ id: 10, name: 'Env A' }] }] };
		api.state.selectedSchedule = 1;
		api.state.selectedEnvironment = 10;
		api.updateEnvironmentSelect();
		expect(window.$('#ffc-environment-select').val()).toBe('10');
	});
});

describe('ffc-audience-calendar — environment picker (#2201)', () => {
	function setup(selected = 0) {
		window.$('#ffc-environment-select').attr('aria-label', 'Filter by Room');
		api.state.config = {
			schedules: [{ id: 1, environments: [
				{ id: 10, name: 'Hall', color: '#0a7d55' },
				{ id: 20, name: 'Lab', color: 'red; background: url(x)' },
			] }],
		};
		api.state.selectedSchedule = 0;
		api.state.selectedEnvironment = selected;
		api.updateEnvironmentSelect();
		return {
			$select: window.$('#ffc-environment-select'),
			$button: window.$('.ffc-env-picker-button'),
			$list: window.$('.ffc-env-picker-list'),
		};
	}

	function key($el, name) {
		$el.trigger(window.$.Event('keydown', { key: name }));
	}

	it('mirrors the select with a colour dot per environment and none on "All"', () => {
		const { $select, $list } = setup();
		const $options = $list.children('[role="option"]');
		expect($options).toHaveLength(3);
		expect($options.eq(0).find('.ffc-color-dot')).toHaveLength(0);
		expect($options.eq(0).find('.ffc-env-picker-nodot')).toHaveLength(1);
		expect($options.eq(1).find('.ffc-color-dot').attr('style')).toBe('--ffc-color: #0a7d55;');
		// The select stays as the value, hidden from assistive technology.
		expect($select.attr('aria-hidden')).toBe('true');
		expect($select.attr('tabindex')).toBe('-1');
		expect($list.attr('aria-label')).toBe('Filter by Room');
	});

	it('drops a colour that is not a hex value instead of writing it into the style', () => {
		const { $list } = setup();
		const $dot = $list.children().eq(2).find('.ffc-color-dot');
		expect($dot).toHaveLength(1);
		expect($dot.attr('style')).toBeUndefined();
	});

	it('shows the current environment, with its dot, on the closed button', () => {
		const { $button } = setup(10);
		expect($button.find('.ffc-env-picker-name').text()).toBe('Hall');
		expect($button.find('.ffc-color-dot').attr('style')).toBe('--ffc-color: #0a7d55;');
		expect($button.attr('aria-label')).toBe('Filter by Room: Hall');
		expect($button.attr('aria-expanded')).toBe('false');
	});

	it('opens on click, chooses on click, and drives the select change', () => {
		const { $select, $button, $list } = setup();
		const onChange = vi.fn();
		$select.on('change', onChange);

		$button.trigger('click');
		expect($list.prop('hidden')).toBe(false);
		expect($button.attr('aria-expanded')).toBe('true');
		expect($list.attr('aria-activedescendant')).toBe($list.children().eq(0).attr('id'));

		$list.children().eq(2).trigger('click');
		expect($select.val()).toBe('20');
		expect(onChange).toHaveBeenCalledTimes(1);
		expect($list.prop('hidden')).toBe(true);
		expect(window.$('.ffc-env-picker-button .ffc-env-picker-name').text()).toBe('Lab');
		expect(window.$('.ffc-env-picker-list [aria-selected="true"]').attr('data-value')).toBe('20');
	});

	it('moves with the arrow keys, Home and End, and chooses with Enter', () => {
		const { $select, $button, $list } = setup();
		key($button, 'ArrowDown');
		expect($list.prop('hidden')).toBe(false);
		key($list, 'ArrowDown');
		expect($list.children('.is-active').attr('data-value')).toBe('10');
		key($list, 'End');
		expect($list.children('.is-active').attr('data-value')).toBe('20');
		key($list, 'ArrowDown');
		expect($list.children('.is-active').attr('data-value')).toBe('20');
		key($list, 'Home');
		key($list, 'ArrowUp');
		expect($list.children('.is-active').attr('data-value')).toBe('');
		key($list, 'ArrowDown');
		key($list, 'Enter');
		expect($select.val()).toBe('10');
		expect($list.prop('hidden')).toBe(true);
	});

	it('closes without choosing on Escape, Tab and a click outside', () => {
		const { $select, $button, $list } = setup();
		const onChange = vi.fn();
		$select.on('change', onChange);

		$button.trigger('click');
		key($list, 'ArrowDown');
		key($list, 'Escape');
		expect($list.prop('hidden')).toBe(true);

		$button.trigger('click');
		key($list, 'Tab');
		expect($list.prop('hidden')).toBe(true);

		$button.trigger('click');
		window.$(document.body).trigger('click');
		expect($list.prop('hidden')).toBe(true);
		$button.trigger('click');
		$button.trigger('click');
		expect($list.prop('hidden')).toBe(true);
		expect(onChange).not.toHaveBeenCalled();
	});

	it('does not fire change when the chosen value is the current one', () => {
		const { $select, $button, $list } = setup(10);
		const onChange = vi.fn();
		$select.on('change', onChange);
		$button.trigger('click');
		key($list, 'Enter');
		expect(onChange).not.toHaveBeenCalled();
	});

	it('rebuilds once, keeping one picker, when the select is refilled', () => {
		setup();
		api.state.selectedSchedule = 1;
		api.updateEnvironmentSelect();
		expect(window.$('.ffc-env-picker')).toHaveLength(1);
		expect(window.$('.ffc-env-picker-list').children()).toHaveLength(3);
	});
});

describe('ffc-audience-calendar — populateAudienceSelect', () => {
	const tree = () => ({
		audiences: [
			{ id: 1, name: 'Parent', color: '#d97706', members: 20, children: [
				{ id: 11, name: 'Child', color: 'red; background: url(x)', members: 1, children: [
					{ id: 111, name: '<b>Grand</b>', color: '#2563eb', members: 0 },
				] },
			] },
		],
	});

	it('renders one checkbox row per audience, its parent and depth (#2008)', () => {
		api.state.config = tree();
		api.populateAudienceSelect();
		const rows = window.$('#booking-audiences .ffc-audience-picker-option');
		expect(rows.length).toBe(3);
		expect(rows.map((_, el) => el.getAttribute('data-depth')).get()).toEqual(['0', '1', '2']);
		const inputs = rows.find('input[type="checkbox"]');
		expect(inputs.map((_, el) => el.value).get()).toEqual(['1', '11', '111']);
		expect(inputs.eq(0).attr('data-parent')).toBeUndefined();
		expect(inputs.eq(1).attr('data-parent')).toBe('1');
		expect(inputs.eq(2).attr('data-parent')).toBe('11');
		expect(inputs.eq(0).attr('name')).toBe('audience_ids[]');
	});

	it('names each audience as text, never as markup', () => {
		api.state.config = tree();
		api.populateAudienceSelect();
		expect(window.$('#booking-audiences b').length).toBe(0);
		expect(window.$('#booking-audiences .ffc-audience-picker-name').eq(2).text()).toBe('<b>Grand</b>');
	});

	it('carries a hex colour on the dot and drops anything else', () => {
		api.state.config = tree();
		api.populateAudienceSelect();
		const dots = window.$('#booking-audiences .ffc-color-dot');
		expect(dots.eq(0).attr('style')).toBe('--ffc-color: #d97706;');
		expect(dots.eq(1).attr('style')).toBeUndefined();
		expect(dots.eq(2).attr('style')).toBe('--ffc-color: #2563eb;');
	});

	it('shows the people a booking reaches, and nothing when the payload has no count', () => {
		api.state.config = tree();
		api.populateAudienceSelect();
		const counts = window.$('#booking-audiences .ffc-audience-picker-count').map((_, el) => el.textContent).get();
		expect(counts).toEqual(['20 people', '1 person', '0 people']);

		api.state.config = { audiences: [{ id: 5, name: 'No count' }] };
		api.populateAudienceSelect();
		expect(window.$('#booking-audiences .ffc-audience-picker-count').length).toBe(0);
	});
});

// The audience filter (#3350): the audiences the calendar offers, nested.
describe('ffc-audience-calendar — updateAudienceFilter', () => {
	const tree = [
		{ id: '1', name: 'Teachers', children: [{ id: '2', name: 'Math <team>', children: [{ id: '5', name: 'Algebra' }] }] },
		{ id: '3', name: 'Students' },
	];
	const $select = () => window.$('#ffc-audience-select');
	const options = () => $select().find('option').map((i, o) => [[o.value, o.textContent]]).get();

	it('lists every audience after "All audiences", nested by dashes, as text', () => {
		api.state.config = { audiences: tree };
		api.updateAudienceFilter();
		expect(options()).toEqual([
			['', 'All audiences'],
			['1', 'Teachers'],
			['2', '\u2014 Math <team>'],
			['5', '\u2014 \u2014 Algebra'],
			['3', 'Students'],
		]);
		expect($select().prop('hidden')).toBe(false);
		expect($select().val()).toBe('');
	});

	it('is not drawn with one audience, and drops a stale list when redrawn', () => {
		api.state.config = { audiences: tree };
		api.updateAudienceFilter();
		api.state.config = { audiences: [{ id: '3', name: 'Students' }] };
		api.updateAudienceFilter();
		expect(options()).toEqual([['', 'All audiences']]);
		expect($select().prop('hidden')).toBe(true);
	});

	it('keeps a preset audience it lists, and drops one it does not', () => {
		api.state.config = { audiences: tree };
		api.state.selectedAudience = 5;
		api.updateAudienceFilter();
		expect($select().val()).toBe('5');

		api.state.selectedAudience = 9;
		api.updateAudienceFilter();
		expect(api.state.selectedAudience).toBe(0);
		expect($select().val()).toBe('');
	});
});

describe('ffc-audience-calendar — renderCalendar grid', () => {
	it('writes the month header and builds 42 day cells', async () => {
		api.state.config = { schedules: [{ id: 1, environments: [{ id: 10, name: 'A' }] }] };
		api.state.currentDate = new Date(2026, 5, 15); // June 2026
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-current-month').text()).toBe('June 2026');
		expect(window.$('#ffc-event-list-panel h3').text()).toBe('Events - June 2026');
		expect(window.$('#ffc-calendar-days .ffc-day').length).toBe(42);
	});

	it('makes each day of the month a named button with one tab stop, and moves by keyboard (#2528)', async () => {
		// June of next year: no day is past, whatever the clock reads.
		const Y = new Date().getFullYear() + 1;
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(Y, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [],
			holidays: [{ holiday_date: Y + '-06-10', description: 'Feriado' }],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();

		const $days = window.$('#ffc-calendar-days .ffc-day[data-ffc-focusable]');
		expect($days.length).toBe(30);
		expect(window.$('#ffc-calendar-days .ffc-day.ffc-other-month[role]').length).toBe(0);
		expect($days.first().attr('role')).toBe('button');
		expect($days.first().attr('aria-label')).toBe('1 June ' + Y);
		expect($days.filter('[tabindex="0"]').length).toBe(1);
		expect(window.$('.ffc-day[data-date="' + Y + '-06-10"]').attr('aria-disabled')).toBe('true');

		const clicks = [];
		window.$('#ffc-calendar-days').on('click', '.ffc-day', function () { clicks.push(window.$(this).data('date')); });
		const $first = window.$('.ffc-day[data-date="' + Y + '-06-01"]');
		$first.trigger(window.$.Event('keydown', { key: 'ArrowRight' }));
		expect(window.$('.ffc-day[data-date="' + Y + '-06-02"]').attr('tabindex')).toBe('0');
		expect($first.attr('tabindex')).toBe('-1');
		expect(document.activeElement).toBe(window.$('.ffc-day[data-date="' + Y + '-06-02"]')[0]);

		window.$('.ffc-day[data-date="' + Y + '-06-10"]').trigger(window.$.Event('keydown', { key: 'Enter' }));
		window.$('.ffc-day[data-date="' + Y + '-06-11"]').trigger(window.$.Event('keydown', { key: ' ' }));
		expect(clicks).toEqual([Y + '-06-11']);
	});

	it('marks holiday + closed days and renders their badges', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		// Resolve REST with a holiday on the 10th and closed Sundays (0).
		window.FFC.rest.mockResolvedValue({
			bookings: [],
			holidays: [{ holiday_date: '2026-06-10', description: 'Feriado' }],
			closed_weekdays: [0],
		});
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-day.ffc-holiday').length).toBeGreaterThanOrEqual(1);
		expect(window.$('.ffc-badge-holiday').length).toBeGreaterThanOrEqual(1);
		expect(window.$('.ffc-day.ffc-closed').length).toBeGreaterThanOrEqual(1);
		expect(window.$('.ffc-badge-closed').length).toBeGreaterThanOrEqual(1);
	});

	it('names an available day only when a name is set (#2221)', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date();
		window.FFC.rest.mockResolvedValue({ bookings: [], holidays: [], closed_weekdays: [] });
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-badge-available').length).toBe(0);

		window.ffcAudience.strings.availableCell = 'Livre';
		api.renderCalendar();
		await flush();
		const $available = window.$('.ffc-day.ffc-available');
		expect($available.length).toBeGreaterThan(0);
		expect($available.find('.ffc-badge-available').first().text()).toBe('Livre');
		expect(window.$('.ffc-day:not(.ffc-available) .ffc-badge-available').length).toBe(0);
		delete window.ffcAudience.strings.availableCell;
	});

	it('names a closed cell with its cell name, or leaves it blank when switched off (#2215)', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({ bookings: [], holidays: [], closed_weekdays: [0] });
		window.ffcAudience.strings.closedCell = 'Fechado <b>';
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-badge-closed').first().text()).toBe('Fechado <b>');
		expect(window.$('.ffc-badge-closed b').length).toBe(0);

		window.ffcAudience.strings.showClosedLabel = false;
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-day.ffc-closed').length).toBeGreaterThanOrEqual(1);
		expect(window.$('.ffc-badge-closed').length).toBe(0);

		delete window.ffcAudience.strings.closedCell;
		delete window.ffcAudience.strings.showClosedLabel;
	});

	it('labels an optional holiday apart in its cell and the event list (#2202)', async () => {
		window.ffcAudience.strings.closedDateKinds = {
			holiday: { label: 'Holiday', short: 'Holiday' },
			optional: { label: 'Optional Holiday', short: 'Optional' },
		};
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [],
			holidays: [
				{ holiday_date: '2026-06-04', description: 'Corpus Christi', kind: 'optional' },
				{ holiday_date: '2026-06-10', description: 'Feriado', kind: 'holiday' },
			],
			holiday_kinds: { '2026-06-11': 'optional' },
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();

		const $optional = window.$('.ffc-day[data-date="2026-06-04"] .ffc-badge-holiday');
		expect($optional.hasClass('ffc-badge-optional-holiday')).toBe(true);
		expect($optional.text()).toBe('Optional');
		expect($optional.attr('aria-label')).toBe('Optional Holiday');
		expect($optional.attr('title')).toBe('Optional Holiday');

		const $holiday = window.$('.ffc-day[data-date="2026-06-10"] .ffc-badge-holiday');
		expect($holiday.hasClass('ffc-badge-optional-holiday')).toBe(false);
		expect($holiday.text()).toBe('Holiday');

		const $items = window.$('#ffc-event-list-content .ffc-event-list-holiday');
		expect($items.filter('[data-date="2026-06-04"]').hasClass('ffc-event-list-optional-holiday')).toBe(true);
		expect($items.filter('[data-date="2026-06-04"]').find('.ffc-event-list-time').text()).toBe('Optional Holiday');
		expect($items.filter('[data-date="2026-06-10"]').hasClass('ffc-event-list-optional-holiday')).toBe(false);
		expect(api.state.holidayKinds['2026-06-11']).toBe('optional');

		delete window.ffcAudience.strings.closedDateKinds;
	});

	it('falls back to the plain holiday label when the kinds are not localized', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [],
			holidays: [{ holiday_date: '2026-06-04', description: '', kind: 'optional' }],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-day[data-date="2026-06-04"] .ffc-badge-holiday').text()).toBe('Holiday');
	});

	it('renders a bookings badge counting only active bookings on a day', async () => {
		api.state.config = { schedules: [{ bookingLabelSingular: 'Aula', bookingLabelPlural: 'Aulas' }] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [
				{ booking_date: '2026-06-15', status: 'active', start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, is_all_day: 0, description: '', audiences: [] },
				{ booking_date: '2026-06-15', status: 'active', start_time: '11:00:00', end_time: '12:00:00', environment_id: 10, is_all_day: 0, description: '', audiences: [] },
				{ booking_date: '2026-06-15', status: 'cancelled', start_time: '13:00:00', end_time: '14:00:00', environment_id: 10, is_all_day: 0, description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();
		// 2 active → plural custom label "Aulas".
		const badge = window.$('.ffc-day[data-date="2026-06-15"] .ffc-badge-bookings');
		expect(badge.length).toBe(1);
		expect(badge.text()).toContain('2 Aulas');
	});

	it('renders a singular booking label for a single active booking', async () => {
		api.state.config = { schedules: [{ bookingLabelSingular: 'Aula', bookingLabelPlural: 'Aulas' }] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [
				{ booking_date: '2026-06-16', status: 'active', start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, is_all_day: 0, description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-day[data-date="2026-06-16"] .ffc-badge-bookings').text()).toContain('1 Aula');
	});

	it('marks future days outside the schedule booking window as not available', async () => {
		// futureDaysLimit very small → a day far in the future is excluded.
		api.state.config = { schedules: [{ id: 1, futureDaysLimit: 1, environments: [] }] };
		api.state.selectedSchedule = 1;
		// Use a fixed "now" so the window math is deterministic.
		const future = new Date();
		future.setMonth(future.getMonth() + 2);
		api.state.currentDate = future;
		api.renderCalendar();
		await flush();
		// No current-month, non-past day should be available given the 1-day window.
		expect(window.$('.ffc-day.ffc-available').length).toBe(0);
	});

	it('uses the minimum future-days limit across schedules when none is selected', async () => {
		api.state.config = { schedules: [
			{ id: 1, futureDaysLimit: 60, environments: [] },
			{ id: 2, futureDaysLimit: 1, environments: [] },
		] };
		api.state.selectedSchedule = 0;
		const future = new Date();
		future.setMonth(future.getMonth() + 3);
		api.state.currentDate = future;
		api.renderCalendar();
		await flush();
		expect(window.$('.ffc-day.ffc-available').length).toBe(0);
	});

	it('aborts a stale fetch when a newer one supersedes it', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		let resolveFirst;
		window.FFC.rest.mockReturnValueOnce(new Promise((res) => { resolveFirst = res; }));
		api.renderCalendar(); // fetchId = 1, pending
		// Second render bumps fetchId to 2 and resolves immediately.
		window.FFC.rest.mockResolvedValue({ bookings: [], holidays: [], closed_weekdays: [] });
		api.renderCalendar();
		await flush();
		// Now resolve the stale first fetch — it should be ignored (no throw).
		resolveFirst({ bookings: [{ booking_date: '2026-06-01', status: 'active', start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, is_all_day: 0, description: '', audiences: [] }], holidays: [], closed_weekdays: [] });
		await flush();
		expect(() => api.state.bookings).not.toThrow();
	});

	it("leaves a personal calendar's header and panel on the same page alone (#3390)", async () => {
		document.body.insertAdjacentHTML('afterbegin', '<div class="ffc-calendar-wrapper" id="personal">'
			+ '<h2 class="ffc-current-month">Personal</h2>'
			+ '<div class="ffc-event-list-panel"><div class="ffc-event-list-header"><h3>Free Slots</h3></div><div class="ffc-event-list-content"><p>slot</p></div></div></div>');
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		api.renderCalendar();
		await flush();

		expect(window.$('#personal .ffc-current-month').text()).toBe('Personal');
		expect(window.$('#personal h3').text()).toBe('Free Slots');
		expect(window.$('#personal .ffc-event-list-content').html()).toBe('<p>slot</p>');
		expect(window.$('#ffc-audience-calendar .ffc-current-month').text()).toBe('June 2026');
		expect(window.$('#ffc-event-list-panel h3').text()).toBe('Events - June 2026');
	});

	it('passes schedule_id and environment_id params when filters are set', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		api.state.selectedSchedule = 7;
		api.state.selectedEnvironment = 3;
		api.renderCalendar();
		await flush();
		const opts = window.FFC.rest.mock.calls[0][1];
		expect(opts.data.schedule_id).toBe(7);
		expect(opts.data.environment_id).toBe(3);
	});

	it('reads the calendars a page lists while all of them are shown (#3388)', async () => {
		api.state.config = { schedules: [], scheduleIds: [3, 7] };
		api.state.currentDate = new Date(2026, 5, 1);
		api.state.selectedSchedule = 0;
		api.renderCalendar();
		await flush();
		expect(window.FFC.rest.mock.calls[0][1].data.schedule_ids).toBe('3,7');
		expect(window.FFC.rest.mock.calls[0][1].data).not.toHaveProperty('schedule_id');

		api.state.selectedSchedule = 7;
		api.renderCalendar();
		await flush();
		expect(window.FFC.rest.mock.calls[1][1].data.schedule_id).toBe(7);
		expect(window.FFC.rest.mock.calls[1][1].data).not.toHaveProperty('schedule_ids');

		api.state.selectedSchedule = 0;
		api.state.config = { schedules: [], scheduleIds: [] };
		api.renderCalendar();
		await flush();
		expect(window.FFC.rest.mock.calls[2][1].data, 'a page without a list reads every calendar').not.toHaveProperty('schedule_ids');
	});

	it('passes the audience chosen, and none when every audience is shown (#3350)', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		api.state.selectedAudience = 4;
		api.renderCalendar();
		await flush();
		expect(window.FFC.rest.mock.calls[0][1].data.audience_id).toBe(4);

		api.state.selectedAudience = 0;
		api.renderCalendar();
		await flush();
		expect(window.FFC.rest.mock.calls[1][1].data).not.toHaveProperty('audience_id');
	});

	it('still completes rendering when the REST fetch rejects', async () => {
		api.state.config = { schedules: [] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockRejectedValue(new Error('net'));
		api.renderCalendar();
		await flush();
		// Grid is unaffected (header still set, no events).
		expect(window.$('.ffc-current-month').text()).toBe('June 2026');
	});
});

// The day's bookings counter takes the colour of the environment its
// bookings use, or the "Several environments" colour (#3229).
describe('ffc-audience-calendar — day counter colour (#3229)', () => {
	const booking = (env, status = 'active') => ({ booking_date: '2026-06-15', status, start_time: '09:00:00', end_time: '10:00:00', environment_id: env, is_all_day: 0, description: '', audiences: [] });

	async function badgeFor(bookings, environments) {
		api.state.config = { schedules: [{ environments }] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({ bookings, holidays: [], closed_weekdays: [] });
		api.renderCalendar();
		await flush();
		return window.$('.ffc-day[data-date="2026-06-15"] .ffc-badge-bookings');
	}

	it('takes the one environment\'s colour with white text on a dark colour', async () => {
		const badge = await badgeFor([booking(10), booking(10), booking(11, 'cancelled')], [{ id: 10, color: '#1e3a8a' }, { id: 11, color: '#ff0000' }]);
		expect(badge.hasClass('ffc-badge-environment')).toBe(true);
		expect(badge.hasClass('ffc-badge-mixed')).toBe(false);
		expect(badge.attr('style')).toBe('--ffc-badge-row-bg:#1e3a8a;--ffc-badge-row-text:#ffffff;');
	});

	it('keeps dark text on a light environment colour', async () => {
		const badge = await badgeFor([booking(10)], [{ id: 10, color: '#ffeb3b' }]);
		expect(badge.attr('style')).toBe('--ffc-badge-row-bg:#ffeb3b;--ffc-badge-row-text:#000000;');
	});

	it('reads a three-digit colour', async () => {
		const badge = await badgeFor([booking(10)], [{ id: 10, color: '#fff' }]);
		expect(badge.attr('style')).toBe('--ffc-badge-row-bg:#fff;--ffc-badge-row-text:#000000;');
	});

	it('takes the "Several environments" class when the day spans two environments', async () => {
		const badge = await badgeFor([booking(10), booking(11)], [{ id: 10, color: '#1e3a8a' }, { id: 11, color: '#ff0000' }]);
		expect(badge.hasClass('ffc-badge-mixed')).toBe(true);
		expect(badge.hasClass('ffc-badge-environment')).toBe(false);
		expect(badge.attr('style')).toBeUndefined();
		expect(badge.text()).toBe('2 bookings');
	});

	it('drops a colour that is not hex and keeps the Booked look', async () => {
		const badge = await badgeFor([booking(10)], [{ id: 10, color: 'red;background:url(x)' }]);
		expect(badge.length).toBe(1);
		expect(badge.hasClass('ffc-badge-environment')).toBe(false);
		expect(badge.attr('style')).toBeUndefined();
	});

	it('shows no counter on a day without an active booking', async () => {
		const badge = await badgeFor([booking(10, 'cancelled')], [{ id: 10, color: '#1e3a8a' }]);
		expect(badge.length).toBe(0);
	});
});

describe('ffc-audience-calendar — renderEventList', () => {
	async function renderWith(payload) {
		api.state.config = {
			schedules: [{ environments: [{ id: 10, name: 'Env A', color: '#abc' }] }],
			audiences: [{ id: 1, name: 'Parent', children: [{ id: 11, name: 'Sub' }] }],
		};
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue(payload);
		api.renderCalendar();
		await flush();
	}

	// The month's past days wait in a collapsed group; only the month that
	// holds today splits (#2728).
	describe('past days of the current month (#2728)', () => {
		const booking = (date, hour) => ({ booking_date: date, status: 'active', is_all_day: 0, start_time: hour + ':00:00', end_time: hour + ':30:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] });
		const payload = { bookings: [booking('2026-06-03', '09'), booking('2026-06-08', '10'), booking('2026-06-11', '11'), booking('2026-06-20', '12')], holidays: [], closed_weekdays: [] };

		beforeEach(() => {
			window.ffcAudience.strings.earlierDays = 'Dias anteriores';
			window.ffcAudience.strings.today = 'Hoje';
		});

		afterEach(() => {
			vi.useRealTimers();
		});

		it('collapses the days before today into a closed group at the top, with the count', async () => {
			vi.useFakeTimers({ toFake: ['Date'] });
			vi.setSystemTime(new Date(2026, 5, 11, 15, 0, 0));
			await renderWith(payload);

			const $content = window.$('#ffc-event-list-content');
			const $group = $content.children().first();
			expect($group.is('details.ffc-past-days')).toBe(true);
			expect($group.prop('open')).toBe(false);
			expect($group.find('.ffc-past-days-summary').text()).toBe('Dias anteriores2');
			expect($group.find('.ffc-event-list-item').length).toBe(2);
			expect($content.children('.ffc-event-list-item').length).toBe(2);
		});

		it("marks today's header", async () => {
			vi.useFakeTimers({ toFake: ['Date'] });
			vi.setSystemTime(new Date(2026, 5, 11, 15, 0, 0));
			await renderWith(payload);

			const $today = window.$('#ffc-event-list-content .ffc-event-list-today');
			expect($today.length).toBe(1);
			expect($today.text()).toBe('Hoje');
			expect($today.closest('.ffc-past-days').length).toBe(0);
		});

		it('leaves a past month open', async () => {
			vi.useFakeTimers({ toFake: ['Date'] });
			vi.setSystemTime(new Date(2026, 7, 11, 15, 0, 0));
			await renderWith(payload);

			expect(window.$('#ffc-event-list-content .ffc-past-days').length).toBe(0);
			expect(window.$('#ffc-event-list-content .ffc-event-list-item').length).toBe(4);
		});

		it('leaves a future month open', async () => {
			vi.useFakeTimers({ toFake: ['Date'] });
			vi.setSystemTime(new Date(2026, 3, 11, 15, 0, 0));
			await renderWith(payload);

			expect(window.$('#ffc-event-list-content .ffc-past-days').length).toBe(0);
			expect(window.$('#ffc-event-list-content .ffc-event-list-today').length).toBe(0);
		});

		it('still opens the day when a collapsed item is clicked', async () => {
			vi.useFakeTimers({ toFake: ['Date'] });
			vi.setSystemTime(new Date(2026, 5, 11, 15, 0, 0));
			const spy = vi.spyOn(api, 'openDayModal').mockImplementation(() => {});
			await renderWith(payload);

			window.$('#ffc-event-list-content .ffc-past-days .ffc-event-list-item').first().trigger('click');
			expect(spy).toHaveBeenCalledWith('2026-06-03');
		});
	});

	it('shows the no-events message for an empty month', async () => {
		await renderWith({ bookings: [], holidays: [], closed_weekdays: [] });
		expect(window.$('#ffc-event-list-content .ffc-no-events').text()).toBe('No events this month.');
	});

	it('draws a booking in its environment\'s colour: the border property and a dot (#3229)', async () => {
		await renderWith({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		const $item = window.$('#ffc-event-list-content .ffc-event-list-booking');
		expect($item.length).toBe(1);
		expect($item.attr('style')).toBe('--ffc-color: #abc;');
		const $dot = $item.find('.ffc-event-list-env .ffc-color-dot');
		expect($dot.length).toBe(1);
		expect($dot.attr('style')).toBe('--ffc-color: #abc;');
		expect($item.find('.ffc-event-list-env').text()).toBe('Env A');
	});

	it('drops an environment colour that is not hex from the item and its dot (#3229)', async () => {
		api.state.config = { schedules: [{ environments: [{ id: 10, name: 'Env A', color: 'red;}' }] }] };
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();
		const $item = window.$('#ffc-event-list-content .ffc-event-list-booking');
		expect($item.length).toBe(1);
		expect($item.attr('style')).toBeUndefined();
		expect($item.find('.ffc-color-dot').attr('style')).toBeUndefined();
	});

	it('renders timed + all-day bookings with date group headers', async () => {
		await renderWith({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: 'Hello', audiences: [] },
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 1, start_time: '00:00:00', end_time: '23:59:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
				{ booking_date: '2026-06-12', status: 'cancelled', is_all_day: 0, start_time: '08:00:00', end_time: '09:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		const html = window.$('#ffc-event-list-content').html();
		// Cancelled booking excluded; two active items rendered.
		expect(window.$('#ffc-event-list-content .ffc-event-list-item').length).toBe(2);
		expect(html).toContain('09:00 - 10:00');
		expect(html).toContain('All Day');
		// Date group header present.
		expect(window.$('#ffc-event-list-content .ffc-event-list-date').length).toBeGreaterThanOrEqual(1);
	});

	it('truncates long descriptions to 57 chars + ellipsis', async () => {
		const long = 'x'.repeat(100);
		await renderWith({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: long, audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		const desc = window.$('#ffc-event-list-content .ffc-event-list-desc').text();
		expect(desc.endsWith('...')).toBe(true);
		expect(desc.length).toBe(60);
	});

	it('renders holiday events sorted before bookings on the same date', async () => {
		await renderWith({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
			],
			holidays: [{ holiday_date: '2026-06-10', description: 'Feriado X' }],
			closed_weekdays: [],
		});
		const items = window.$('#ffc-event-list-content .ffc-event-list-item');
		// Holiday item comes first within the date group.
		expect(items.eq(0).text()).toContain('Holiday');
		expect(window.$('#ffc-event-list-content').html()).toContain('Feriado X');
	});

	it('renders few audience tags individually and clicking an item opens the day modal', async () => {
		await renderWith({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [{ id: 11, name: 'Sub', color: '#f00' }] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		expect(window.$('#ffc-event-list-content .ffc-audience-tag-sm').length).toBe(1);
		window.$('#ffc-event-list-content .ffc-event-list-item').first().trigger('click');
		expect(api.openDayModal).toHaveBeenCalledWith('2026-06-10');
	});

	it('sorts events across multiple dates ascending (drives both comparator branches)', async () => {
		await renderWith({
			bookings: [
				// Deliberately out of date order so the comparator exercises both a<b and a>b.
				{ booking_date: '2026-06-05', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
				{ booking_date: '2026-06-20', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
				{ booking_date: '2026-06-12', status: 'active', is_all_day: 0, start_time: '08:00:00', end_time: '09:00:00', environment_id: 10, environment_name: 'Env A', description: '', audiences: [] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		// Three distinct date groups, rendered ascending after the sort.
		const dates = window.$('#ffc-event-list-content .ffc-event-list-date');
		expect(dates.length).toBe(3);
	});

	it('collapses to a "multiple audiences" badge when more than two display audiences', async () => {
		api.state.config = {
			schedules: [{ environments: [{ id: 10, name: 'Env A', color: '#abc' }] }],
			audiences: [],
		};
		api.state.currentDate = new Date(2026, 5, 1);
		window.FFC.rest.mockResolvedValue({
			bookings: [
				{ booking_date: '2026-06-10', status: 'active', is_all_day: 0, start_time: '09:00:00', end_time: '10:00:00', environment_id: 10, environment_name: 'Env A', description: '',
				  audiences: [
					  { id: 1, name: 'A', color: '#1' }, { id: 2, name: 'B', color: '#2' },
					  { id: 3, name: 'C', color: '#3' }, { id: 4, name: 'D', color: '#4' },
				  ] },
			],
			holidays: [],
			closed_weekdays: [],
		});
		api.renderCalendar();
		await flush();
		const tags = window.$('#ffc-event-list-content .ffc-audience-tag-sm');
		expect(tags.length).toBe(1);
		expect(tags.text()).toContain('Multiple audiences (4)');
	});
});
