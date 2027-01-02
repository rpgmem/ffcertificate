// Deep coverage for assets/js/ffc-audience-booking-form.js — the booking
// modal: open/reset + environment-select population, user search, the
// selected-users chips, form validation, form-data extraction, the
// conflict check (hard / soft-audience / soft-user / none / error) and
// the create-booking flow. Drives the methods registered on
// window.FFC.Audience by the module.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';
import { bookingModalHtml, audienceRow } from './booking-modal-fixture.js';

let api;

beforeAll(() => {
	window.ffcAudience = {
		ajaxUrl: '/wp-admin/admin-ajax.php',
		restUrl: '/wp-json/ffc/v1/audience/',
		nonce: 'n',
		searchUsersNonce: 'su-nonce',
		locale: 'pt-BR',
		strings: {
			createBooking: 'Create booking',
			checkConflicts: 'Check Conflicts',
			loading: 'Loading…',
			error: 'Error',
			invalidTime: 'End must be after start.',
			fillTimeFields: 'Please fill in the time fields.',
			descriptionRequired: 'Description must be 15–300 chars.',
			selectAudience: 'Select an audience.',
			selectUser: 'Select a user.',
			hardConflict: 'Already booked for this environment.',
			audienceSameDayWarning: 'This audience already has a booking today:',
			memberOverlapping: '%d member overlaps.',
			membersOverlapping: '%d members overlap.',
			bookingCreated: 'Booking created.',
			saveChanges: 'Save changes',
			bookingChanged: 'Booking changed.',
			editMoveNote: 'Change the date, hours, space or description.',
			editStartedNote: 'This booking has started.',
			timeout: 'Timed out.',
			wholeDayNote: 'Whole day.',
			wholeDaysNote: 'Whole days.',
		},
	};
	window.ffcAjax = { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'n', strings: {} };
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-audience.js');
	// The form reads the space rules the calendar module registers (#1859).
	loadScript('assets/js/ffc-audience-calendar.js');
	loadScript('assets/js/ffc-audience-booking-form.js');
	api = window.FFC.Audience;
});

// What a result says, where an alert() used to (#2534): the message of each
// api.announce() call, in order. The host and tone are checked apart.
function announcedMessages() {
	const spy = vi.fn();
	vi.spyOn(api, 'announce').mockImplementation((host, tone, message) => spy(message));
	return spy;
}

function modalFixture() {
	document.body.innerHTML = bookingModalHtml({
		audiences: audienceRow(1, 'Group') + audienceRow(11, 'Sub', { parent: 1, depth: 1 }),
	});
}

function setValidAudienceForm() {
	window.$('#booking-all-day').prop('checked', false);
	window.$('#booking-start-time').val('09:00');
	window.$('#booking-end-time').val('10:00');
	window.$('#booking-description').val('A valid description here');
	window.$('input[name="booking_type"][value="audience"]').prop('checked', true);
	window.$('#booking-audiences input[value="11"]').prop('checked', true);
	window.$('#booking-environment-id').html('<option value="10">A</option>').val('10');
	window.$('#booking-date').val('2026-06-10');
}

/**
 * Choose several days, a last day and how the hours read.
 */
function setRange(endDate, mode) {
	window.$('input[name="booking_span"][value="range"]').prop('checked', true);
	window.$('#booking-end-date').val(endDate);
	window.$('input[name="time_mode"][value="' + mode + '"]').prop('checked', true);
}

/**
 * Choose the individual-users booking type.
 */
function chooseUsers() {
	window.$('input[name="booking_type"][value="individual"]').prop('checked', true);
}

beforeEach(() => {
	window.$.fx.off = true;
	modalFixture();
	api.state.config = {
		selectedSchedule: 0,
		audiences: [{ id: 1, name: 'Group', children: [{ id: 11, name: 'Sub' }] }],
		schedules: [
			{ id: 1, name: 'Sched A', environmentLabel: 'Room', environments: [
				{ id: 10, name: 'Env A' }, { id: 20, name: 'Env B' },
			] },
		],
	};
	api.state.selectedSchedule = 0;
	api.state.selectedEnvironment = 0;
	api.state.selectedUsers = {};
	api.closeModals = vi.fn();
	api.renderCalendar = vi.fn();
});

afterEach(() => {
	vi.restoreAllMocks();
	document.body.innerHTML = '';
});

describe('ffc-audience-booking-form — openBookingModal', () => {
	// A future date: a past one lists no space to a caller without the
	// bypass (#1859).
	it('populates the environment select, sets the date display and shows the modal', () => {
		api.openBookingModal('2099-06-10');
		const $opts = window.$('#booking-environment-id option');
		expect($opts.length).toBe(2);
		expect(window.$('.ffc-booking-date-display').text().length).toBeGreaterThan(0);
		expect(window.$('#ffc-booking-modal').css('display')).not.toBe('none');
		expect(window.$('#booking-date').val()).toBe('2099-06-10');
		expect(window.$('#booking-spaces-legend').html()).toContain('Room');
	});

	it('pre-selects the passed environment id', () => {
		api.openBookingModal('2099-06-10', '20');
		expect(window.$('#booking-environment-id').val()).toBe('20');
	});

	it('groups options by schedule name when multiple schedules exist', () => {
		api.state.config.schedules = [
			{ id: 1, name: 'Sched A', environments: [{ id: 10, name: 'Env A' }] },
			{ id: 2, name: 'Sched B', environments: [{ id: 20, name: 'Env B' }] },
		];
		api.openBookingModal('2099-06-10');
		const labels = window.$('#booking-environment-id option').map((_, el) => el.textContent).get();
		expect(labels).toContain('Sched A - Env A');
		expect(labels).toContain('Sched B - Env B');
	});

	it('renders a single bare option when only one environment exists', () => {
		api.state.config.schedules = [
			{ id: 1, name: 'Sched A', environments: [{ id: 10, name: 'Only Env' }] },
		];
		api.openBookingModal('2099-06-10');
		const $opts = window.$('#booking-environment-id option');
		expect($opts.length).toBe(1);
		expect($opts.eq(0).text()).toBe('Only Env');
	});

	it('resolves the environment label from the selected schedule', () => {
		api.state.config.schedules = [
			{ id: 1, name: 'Sched A', environmentLabel: 'Sala 1', environments: [{ id: 10, name: 'Env A' }] },
			{ id: 2, name: 'Sched B', environmentLabel: 'Sala 2', environments: [{ id: 20, name: 'Env B' }] },
		];
		api.state.selectedSchedule = 2;
		api.openBookingModal('2099-06-10');
		expect(window.$('#booking-spaces-legend').html()).toContain('Sala 2');
	});
});

describe('ffc-audience-booking-form — an event in several spaces (#3348)', () => {
	const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

	beforeEach(() => {
		api.state.config.schedules = [
			{ id: 1, name: 'Sched A', environmentLabel: 'Room', environments: [
				{ id: 10, name: 'Env A' }, { id: 20, name: 'Env B' }, { id: 30, name: 'Env C' },
			] },
			{ id: 2, name: 'Sched B', environments: [{ id: 40, name: 'Env D' }] },
		];
	});

	function tick(id, on = true) {
		const input = window.$('#booking-spaces-list input[value="' + id + '"]');
		input.prop('checked', on);
		api.pickSpace(input[0]);
	}

	function listed() {
		return window.$('#booking-spaces-list input').map((i, el) => el.value).get();
	}

	function checked() {
		return window.$('#booking-spaces-list input:checked').map((i, el) => el.value).get();
	}

	it('lists every space in one list, the first one ticked (#3376)', () => {
		api.openBookingModal('2099-06-10', '10');
		expect(listed()).toEqual(['10', '20', '30', '40']);
		expect(checked()).toEqual(['10']);
		expect(window.$('#booking-spaces-list input').first().attr('type')).toBe('checkbox');
		expect(window.$('#booking-spaces-hint').prop('hidden')).toBe(false);
		expect(window.$('#booking-space-search-group').prop('hidden')).toBe(true);
		expect(window.$('#booking-spaces-notice').prop('hidden')).toBe(true);
		expect(api.otherSpaceIds()).toEqual([]);
	});

	it('shows the caution with the count once a second space is ticked, and sends the spaces', () => {
		api.openBookingModal('2099-06-10', '10');
		tick(30);
		const notice = document.querySelector('#booking-spaces-notice [data-ffc-notice="spaces-notice"]');
		expect(notice).not.toBeNull();
		expect(window.$('#booking-spaces-notice').prop('hidden')).toBe(false);
		expect(window.$('#booking-attendance-scope-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-environment-id').val()).toBe('10');
		expect(api.otherSpaceIds()).toEqual([30]);
	});

	it('makes the first ticked, in list order, the event\'s first space', () => {
		api.openBookingModal('2099-06-10', '20');
		tick(10);
		expect(window.$('#booking-environment-id').val()).toBe('10');
		expect(checked()).toEqual(['10', '20']);
		expect(api.otherSpaceIds()).toEqual([20]);

		tick(10, false);
		expect(window.$('#booking-environment-id').val()).toBe('20');
		expect(api.otherSpaceIds()).toEqual([]);
	});

	it('never leaves the booking without a space', () => {
		api.openBookingModal('2099-06-10', '10');
		tick(10, false);
		expect(checked()).toEqual(['10']);
		expect(window.$('#booking-environment-id').val()).toBe('10');
	});

	it('starts a new selection with a space of another calendar', () => {
		api.openBookingModal('2099-06-10', '10');
		tick(20);
		tick(40);
		expect(checked()).toEqual(['40']);
		expect(window.$('#booking-environment-id').val()).toBe('40');
		expect(api.otherSpaceIds()).toEqual([]);
	});

	it('keeps one space while editing, picked from the same list', () => {
		api.openBookingModal('2099-06-10', '10');
		tick(20);
		api.openEditModal({ id: 5, booking_date: '2099-06-10', environment_id: 10, start_time: '09:00', end_time: '10:00', description: 'A valid description here', is_all_day: 0 });
		expect(window.$('#booking-spaces-list input').first().attr('type')).toBe('radio');
		expect(checked()).toEqual(['10']);
		expect(window.$('#booking-spaces-hint').prop('hidden')).toBe(true);
		expect(api.otherSpaceIds()).toEqual([]);
		expect(window.$('#booking-spaces-notice').prop('hidden')).toBe(true);

		tick(30);
		expect(checked()).toEqual(['30']);
		expect(window.$('#booking-environment-id').val()).toBe('30');
		expect(api.otherSpaceIds()).toEqual([]);
	});

	it('locks the list of a booking that has started', () => {
		api.state.config.today = '2099-06-10';
		api.openEditModal({ id: 5, booking_date: '2099-06-10', environment_id: 10, start_time: '09:00', end_time: '10:00', description: 'A valid description here', is_all_day: 0 });
		const inputs = window.$('#booking-spaces-list input');
		expect(inputs.length).toBeGreaterThan(0);
		expect(inputs.filter(':disabled').length).toBe(inputs.length);
		delete api.state.config.today;
	});

	it('says nothing about several spaces when there is one', () => {
		api.state.config.schedules = [{ id: 1, name: 'Sched A', environments: [{ id: 10, name: 'Env A' }] }];
		api.openBookingModal('2099-06-10', '10');
		expect(listed()).toEqual(['10']);
		expect(window.$('#booking-spaces-hint').prop('hidden')).toBe(true);
	});

	it('offers a search once the list is long, and leaves out what does not match', () => {
		api.state.config.schedules[0].environments = ['Alpha', 'Beta', 'Gamma', 'Delta', 'Épsilon', 'Zeta', 'Eta']
			.map((name, i) => ({ id: 10 + i, name }));
		api.openBookingModal('2099-06-10', '10');
		expect(window.$('#booking-space-search-group').prop('hidden')).toBe(false);
		api.filterSpaces('eps');
		const shown = window.$('#booking-spaces-list .ffc-audience-picker-option').filter((i, el) => !el.hidden).text();
		expect(shown).toBe('Sched A - Épsilon');
	});

	it('checks every space and names the one that is taken', async () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-start-time').val('09:00');
		window.$('#booking-end-time').val('10:00');
		window.$('#booking-description').val('A valid description here');
		window.$('#booking-audiences input[value="11"]').prop('checked', true);
		tick(20);
		const restSpy = vi.spyOn(window.FFC, 'rest').mockImplementation((url, opts) => Promise.resolve(
			opts.data.environment_id === 20
				? { success: true, conflicts: { type: 'environment', bookings: [{ start_time: '09:00', end_time: '10:00' }] } }
				: { success: true, conflicts: {} }
		));
		api.checkConflicts();
		await flush();
		expect(restSpy.mock.calls.map((c) => c[1].data.environment_id)).toEqual([10, 20]);
		const notice = document.querySelector('#ffc-conflict-error [data-ffc-notice="conflict-error"]');
		expect(notice.querySelector('.ffc-notice-text').textContent).toBe('Env B: 09:00–10:00');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
	});

	it('asks how attendance counts only once a second space is ticked', () => {
		api.openBookingModal('2099-06-10', '10');
		expect(window.$('#booking-attendance-scope-group').prop('hidden')).toBe(true);
		tick(20);
		expect(window.$('#booking-attendance-scope-group').prop('hidden')).toBe(false);
		expect(api.attendanceScope()).toBe('space');
	});

	it('says how the event counts attendance, and follows the choice', () => {
		window.ffcAudience.strings.spacesNoticeAttendance = 'Per space note';
		window.ffcAudience.strings.spacesNoticeEvent = 'One list note';
		api.openBookingModal('2099-06-10', '10');
		tick(20);
		const lines = () => window.$('#booking-spaces-notice .ffc-notice-text').map((i, el) => el.textContent).get();
		expect(lines()).toContain('Per space note');
		window.$('input[name="attendance_scope"][value="event"]').prop('checked', true);
		api.updateSpacesNotice();
		expect(api.attendanceScope()).toBe('event');
		expect(lines()).toContain('One list note');
		expect(lines()).not.toContain('Per space note');
	});

	it('sends the attendance choice with the spaces', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-start-time').val('09:00');
		window.$('#booking-end-time').val('10:00');
		window.$('#booking-description').val('A valid description here');
		window.$('#booking-audiences input[value="11"]').prop('checked', true);
		tick(20);
		window.$('input[name="attendance_scope"][value="event"]').prop('checked', true);
		const restSpy = vi.spyOn(window.FFC, 'rest').mockImplementation(() => new Promise(() => {}));
		api.createBooking();
		const sent = restSpy.mock.calls.map((c) => c[1].data).find((d) => d && d.environment_ids);
		expect(sent.environment_ids).toEqual([20]);
		expect(sent.attendance_scope).toBe('event');
	});

	it('offers the override only when every taken space may be overridden', () => {
		const taken = (override) => ({ success: true, conflicts: { type: 'environment', can_override: override, bookings: [] } });
		expect(api.mergeConflictChecks([10, 20], [taken(true), taken(false)]).conflicts.can_override).toBe(false);
		expect(api.mergeConflictChecks([10, 20], [taken(true), { success: true, conflicts: {} }]).conflicts.can_override).toBe(true);
		expect(api.mergeConflictChecks([10, 20], [{ success: true, conflicts: {} }, { success: false, message: 'No' }]).message).toBe('No');
	});
});

describe('ffc-audience-booking-form — updateSelectedUsers', () => {
	it('renders a chip per selected user and fills the hidden ids field', () => {
		api.state.selectedUsers = { 5: 'Alice', 7: 'Bob' };
		api.updateSelectedUsers();
		expect(window.$('#booking-selected-users .ffc-selected-user').length).toBe(2);
		expect(window.$('#booking-user-ids').val()).toBe('5,7');
	});
});

describe('ffc-audience-booking-form — searchUsers', () => {
	it('renders matching users, skipping already-selected ones', async () => {
		api.state.selectedUsers = { 7: 'Bob' };
		vi.spyOn(window.FFC, 'request').mockResolvedValue([
			{ id: 5, name: 'Alice', email: 'a@x.test' },
			{ id: 7, name: 'Bob', email: 'b@x.test' },
		]);
		api.searchUsers('al');
		await Promise.resolve().then(() => Promise.resolve());
		const $results = window.$('#booking-user-results .ffc-user-result');
		expect($results.length).toBe(1);
		expect($results.attr('data-id')).toBe('5');
		expect(window.$('#booking-user-results').hasClass('is-active')).toBe(true);
	});

	it('clears the results when the search returns nothing', async () => {
		vi.spyOn(window.FFC, 'request').mockResolvedValue([]);
		window.$('#booking-user-results').addClass('is-active').html('<div>old</div>');
		api.searchUsers('zzz');
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#booking-user-results').hasClass('is-active')).toBe(false);
		expect(window.$('#booking-user-results').html()).toBe('');
	});

	it('clears the results on a request rejection', async () => {
		vi.spyOn(window.FFC, 'request').mockRejectedValue(new Error('net'));
		window.$('#booking-user-results').addClass('is-active').html('<div>old</div>');
		api.searchUsers('x');
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#booking-user-results').hasClass('is-active')).toBe(false);
	});
});

describe('ffc-audience-booking-form — validation guards (via checkConflicts)', () => {
	// Each problem is said under its field in the field-message standard,
	// never in an alert() (#1844).
	function messageFor(selector) {
		const id = window.$(selector).attr('data-ffc-message-id');
		return id ? window.$('#' + id) : window.$();
	}

	it('blocks when time fields are empty, under the empty field', () => {
		setValidAudienceForm();
		window.$('#booking-start-time').val('');
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		const restSpy = vi.spyOn(window.FFC, 'rest');
		api.checkConflicts();
		expect(alertSpy).not.toHaveBeenCalled();
		expect(restSpy).not.toHaveBeenCalled();
		const $start = window.$('#booking-start-time');
		expect($start.hasClass('is-invalid')).toBe(true);
		expect($start.attr('aria-invalid')).toBe('true');
		expect(messageFor('#booking-start-time').text()).toBe('Please fill in the time fields.');
		expect(messageFor('#booking-start-time').attr('role')).toBe('alert');
		expect(window.$('#booking-end-time').hasClass('is-invalid')).toBe(false);
	});

	it('blocks when start >= end, under the end time', () => {
		setValidAudienceForm();
		// The modal is open when the visitor validates; a hidden control
		// cannot take the focus (jsdom 30.1.2 enforces it, as browsers do).
		window.$('#ffc-booking-modal').show();
		window.$('#booking-end-time').val('09:00');
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		api.checkConflicts();
		expect(alertSpy).not.toHaveBeenCalled();
		expect(messageFor('#booking-end-time').text()).toBe('End must be after start.');
		expect(document.activeElement).toBe(window.$('#booking-end-time')[0]);
	});

	it('lets a span end earlier in the day than it starts and sends the range to the check (#1946)', () => {
		setValidAudienceForm();
		setRange('2026-06-12', 'span');
		window.$('#booking-skip-blocked').prop('checked', true);
		window.$('#booking-start-time').val('14:00');
		window.$('#booking-end-time').val('10:00');
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });

		api.checkConflicts();

		expect(messageFor('#booking-end-time').length).toBe(0);
		expect(restSpy).toHaveBeenCalled();
		const data = restSpy.mock.calls[0][1].data;
		expect(data.end_date).toBe('2026-06-12');
		expect(data.time_mode).toBe('span');
		expect(data.skip_blocked).toBe(1);
	});

	it('still refuses an end before the start on a daily range', () => {
		setValidAudienceForm();
		window.$('#ffc-booking-modal').show();
		setRange('2026-06-12', 'daily');
		window.$('#booking-end-time').val('08:00');
		const restSpy = vi.spyOn(window.FFC, 'rest');

		api.checkConflicts();

		expect(restSpy).not.toHaveBeenCalled();
		expect(messageFor('#booking-end-time').text()).toBe('End must be after start.');
	});

	it('blocks when the description is too short', () => {
		setValidAudienceForm();
		window.$('#booking-description').val('too short');
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		api.checkConflicts();
		expect(alertSpy).not.toHaveBeenCalled();
		expect(messageFor('#booking-description').text()).toBe('Description must be 15–300 chars.');
	});

	it('blocks an audience booking with no audience selected', () => {
		setValidAudienceForm();
		window.$('#booking-audiences input').prop('checked', false);
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		api.checkConflicts();
		expect(alertSpy).not.toHaveBeenCalled();
		// Said under the list, where the choice is made.
		const $msg = messageFor('#booking-audience-search');
		expect($msg.text()).toBe('Select an audience.');
		expect(window.$('#booking-audiences').next()[0]).toBe($msg[0]);
	});

	it('blocks a user booking with no users selected, after the chosen list', () => {
		setValidAudienceForm();
		chooseUsers();
		window.$('#booking-user-ids').val('');
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		api.checkConflicts();
		expect(alertSpy).not.toHaveBeenCalled();
		const $msg = messageFor('#booking-user-search');
		expect($msg.text()).toBe('Select a user.');
		if (window.$('#booking-selected-users').length) {
			expect(window.$('#booking-selected-users').next()[0]).toBe($msg[0]);
		}
	});

	it('shows every problem at once and clears them once fixed', () => {
		setValidAudienceForm();
		window.$('#booking-start-time').val('');
		window.$('#booking-description').val('short');
		api.checkConflicts();
		expect(window.$('.ffc-field-message').length).toBe(2);

		setValidAudienceForm();
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });
		api.checkConflicts();
		expect(window.$('.ffc-field-message').length).toBe(0);
		expect(window.$('#ffc-booking-form .is-invalid').length).toBe(0);
	});

	it('skips time validation for an all-day booking', () => {
		setValidAudienceForm();
		window.$('#booking-all-day').prop('checked', true);
		window.$('#booking-start-time').val('');
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });
		api.checkConflicts();
		expect(restSpy).toHaveBeenCalled();
		expect(restSpy.mock.calls[0][1].data.start_time).toBe('00:00');
		expect(restSpy.mock.calls[0][1].data.end_time).toBe('23:59');
	});
});

describe('ffc-audience-booking-form — getBookingFormData (via createBooking payload)', () => {
	it('maps comma-separated user ids to an int array for a user booking', async () => {
		setValidAudienceForm();
		chooseUsers();
		window.$('#booking-user-ids').val('5, 7, ');
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true });
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(restSpy.mock.calls[0][1].data.user_ids).toEqual([5, 7]);
		expect(restSpy.mock.calls[0][1].data.booking_type).toBe('individual');
	});

	it('maps selected audience ids to an int array for an audience booking', async () => {
		setValidAudienceForm();
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true });
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(restSpy.mock.calls[0][1].data.audience_ids).toEqual([11]);
	});
});

describe('ffc-audience-booking-form — checkConflicts outcomes', () => {
	beforeEach(setValidAudienceForm);

	it('shows the hard-conflict error and keeps the button a check', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { type: 'environment', bookings: [{ start_time: '09:00', end_time: '10:00' }] },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#ffc-conflict-error').prop('hidden')).toBe(false);
		const notice = document.querySelector('#ffc-conflict-error [data-ffc-notice="conflict-error"]');
		expect(notice.className).toBe('ffc-notice ffc-notice-danger');
		expect(notice.getAttribute('role')).toBe('alert');
		expect(notice.querySelector('.ffc-icon-error')).not.toBeNull();
		expect(notice.querySelector('.ffc-notice-title').textContent).toBe('Already booked for this environment.');
		expect(notice.querySelector('.ffc-notice-text').textContent).toBe('09:00–10:00');
		// No booking here: the one button stays a check (#2008).
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
		expect(window.$('#ffc-booking-submit').prop('disabled')).toBe(false);
	});

	it('shows a soft audience-same-day warning and a disabled create button', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { audience_same_day: [{ audience_name: 'Sub', start_time: '11:00', end_time: '12:00' }] },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#ffc-conflict-warning').prop('hidden')).toBe(false);
		const notice = document.querySelector('#ffc-conflict-warning [data-ffc-notice="conflict-warning"]');
		expect(notice.className).toBe('ffc-notice ffc-notice-warning');
		expect(notice.querySelector('.ffc-icon-warning')).not.toBeNull();
		const lines = Array.from(notice.querySelectorAll('.ffc-notice-text')).map((p) => p.textContent);
		expect(lines).toEqual(['This audience already has a booking today:', 'Sub: 11:00–12:00']);
		// The acknowledgement moved into the notice, once, still the same node.
		expect(notice.querySelectorAll('#ffc-conflict-acknowledge').length).toBe(1);
		expect(document.querySelectorAll('#ffc-conflict-acknowledge').length).toBe(1);
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');
		expect(window.$('#ffc-booking-submit').prop('disabled')).toBe(true);
	});

	it('shows a soft user-overlap warning', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { type: 'user', bookings: [{}], affected_users: [1, 2] },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#ffc-conflict-warning').prop('hidden')).toBe(false);
		expect(window.$('#ffc-conflict-warning .ffc-notice-text').text()).toContain('2 members overlap.');
	});

	it('reports how many clash when only the count is sent (#2691)', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { type: 'user', bookings: [{}], affected_users: [], affected_count: 3 },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(window.$('#ffc-conflict-warning .ffc-notice-text').text()).toContain('3 members overlap.');
	});

	it('names the people who clash, and how many more (#2243)', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { type: 'user', bookings: [{}], affected_users: [1, 2, 3], affected_names: ['Ana', '<b>Bia</b>'], affected_more: 1 },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		const lines = Array.from(document.querySelectorAll('#ffc-conflict-warning .ffc-notice-text')).map((p) => p.textContent);
		expect(lines).toContain('Ana, <b>Bia</b> and 1 more');
		expect(document.querySelector('#ffc-conflict-warning b')).toBeNull();
	});

	it('reports the people and the audiences with a room clash, in one round (#2243)', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: {
				type: 'environment',
				can_override: true,
				bookings: [{ start_time: '09:00', end_time: '10:00' }],
				user_bookings: [{}],
				affected_users: [4],
				affected_names: ['Caio'],
				affected_more: 0,
				audience_same_day: [{ audience_name: 'Sub', start_time: '11:00', end_time: '12:00' }],
			},
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		const lines = Array.from(document.querySelectorAll('#ffc-conflict-error .ffc-notice-text')).map((p) => p.textContent);
		expect(lines[0]).toBe('09:00–10:00');
		expect(lines).toContain('Sub: 11:00–12:00');
		expect(lines).toContain('1 member overlaps.');
		expect(lines).toContain('Caio');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');
	});

	it('prints audience names and times as text, never as markup, on a re-check too', async () => {
		const rest = vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { audience_same_day: [{ audience_name: '<img src=x>', start_time: '11:00', end_time: '12:00' }] },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		const $warning = window.$('#ffc-conflict-warning');
		expect($warning.find('img').length).toBe(0);
		expect($warning.find('.ffc-notice').length).toBe(1);
		expect($warning.text()).toContain('<img src=x>: 11:00–12:00');
		expect($warning.find('#ffc-conflict-acknowledge').length).toBe(1);
		expect($warning.html()).not.toContain('style=');
		rest.mockRestore();
	});

	it('enables create directly when there is no conflict', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		const $btn = window.$('#ffc-booking-submit');
		expect($btn.attr('data-step')).toBe('create');
		expect($btn.prop('disabled')).toBe(false);
		expect($btn.hasClass('ffc-btn-create')).toBe(true);
		expect($btn.hasClass('ffc-icon-plus')).toBe(true);
		expect($btn.hasClass('ffc-btn-primary')).toBe(false);
		expect($btn.text()).toBe('Create booking');
	});

	it('alerts when the server reports failure', async () => {
		const alertSpy = announcedMessages();
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: false, message: 'Bad' });
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Bad');
	});

	it('alerts on a rejected conflict request (generic error)', async () => {
		const alertSpy = announcedMessages();
		vi.spyOn(window.FFC, 'rest').mockRejectedValue({ message: 'boom', xhr: null });
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Error');
	});

	it('shows a refusal the server explains where the conflicts are, not in an alert', async () => {
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
		vi.spyOn(window.FFC, 'rest').mockRejectedValue({
			message: 'http 400',
			xhr: { responseJSON: { code: 'range_too_long', message: 'A booking can cover at most 30 consecutive days.' } },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).not.toHaveBeenCalled();
		const notice = document.querySelector('#ffc-conflict-error [data-ffc-notice="conflict-error"]');
		expect(notice.className).toBe('ffc-notice ffc-notice-danger');
		expect(notice.querySelector('.ffc-notice-text').textContent).toBe('A booking can cover at most 30 consecutive days.');
		// Nothing to book: the button stays a check (#2243).
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
	});

	it('surfaces the timeout string when the xhr reports a timeout', async () => {
		const alertSpy = announcedMessages();
		vi.spyOn(window.FFC, 'rest').mockRejectedValue({
			message: 'timeout',
			xhr: { statusText: 'timeout', responseJSON: null },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Timed out.');
	});

	it('alerts the generic error if the response handler throws', async () => {
		const alertSpy = announcedMessages();
		// A truthy success with audience_same_day entries whose shape makes
		// the grouping logic run; force a throw by passing a non-iterable
		// bookings value with type user.
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({
			success: true,
			conflicts: { type: 'environment', bookings: null },
		});
		api.checkConflicts();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Error');
	});
});

describe('ffc-audience-booking-form — createBooking', () => {
	beforeEach(setValidAudienceForm);

	it('POSTs the booking and closes the modal on success', async () => {
		const alertSpy = announcedMessages();
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true });
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(restSpy.mock.calls[0][0]).toContain('/bookings');
		expect(restSpy.mock.calls[0][1].method).toBe('POST');
		expect(alertSpy).toHaveBeenCalledWith('Booking created.');
		expect(api.closeModals).toHaveBeenCalled();
		expect(api.renderCalendar).toHaveBeenCalled();
	});

	it('blocks the POST when validation fails', () => {
		setValidAudienceForm();
		window.$('#booking-description').val('short');
		const restSpy = vi.spyOn(window.FFC, 'rest');
		vi.spyOn(window, 'alert').mockImplementation(() => {});
		api.createBooking();
		expect(restSpy).not.toHaveBeenCalled();
	});

	it('re-enables the button and alerts on a server failure', async () => {
		const alertSpy = announcedMessages();
		vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: false, message: 'Nope' });
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Nope');
		expect(window.$('#ffc-booking-submit').prop('disabled')).toBe(false);
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');
	});

	it('alerts on a rejected create request', async () => {
		const alertSpy = announcedMessages();
		vi.spyOn(window.FFC, 'rest').mockRejectedValue(new Error('net'));
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(alertSpy).toHaveBeenCalledWith('Error');
	});
});

describe('ffc-audience-booking-form — the dialog of #2008', () => {
	function messageFor(selector) {
		const id = window.$(selector).attr('data-ffc-message-id');
		return id ? window.$('#' + id) : window.$();
	}

	it('opens on one day, with the audience type, nothing chosen and the button a check', () => {
		window.$('input[name="booking_span"][value="range"]').prop('checked', true);
		window.$('input[name="booking_type"][value="individual"]').prop('checked', true);
		window.$('#booking-audiences input[value="11"]').prop('checked', true);
		api.setSubmitStep('create');
		window.$('#ffc-conflict-error').prop('hidden', false);
		window.$('.ffc-booking-dialog').addClass('is-picking-audiences');

		api.openBookingModal('2099-06-10');

		expect(window.$('input[name="booking_span"]:checked').val()).toBe('single');
		expect(window.$('#booking-end-date-group').prop('hidden')).toBe(true);
		expect(window.$('input[name="booking_type"]:checked').val()).toBe('audience');
		expect(window.$('#audience-select-group').prop('hidden')).toBe(false);
		expect(window.$('#user-select-group').prop('hidden')).toBe(true);
		expect(window.$('#booking-audiences input:checked').length).toBe(0);
		expect(window.$('#booking-audience-summary-value').text()).toBe('None selected');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
		expect(window.$('#ffc-conflict-error').prop('hidden')).toBe(true);
		expect(window.$('.ffc-booking-dialog').hasClass('is-picking-audiences')).toBe(false);
	});

	it('routes the one button to the check, then to the create', async () => {
		setValidAudienceForm();
		const rest = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });
		vi.spyOn(window, 'alert').mockImplementation(() => {});

		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(rest.mock.calls[0][0]).toContain('/conflicts');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');

		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());
		expect(rest.mock.calls[1][0]).toContain('/bookings');
	});

	it('keeps the label while busy, and comes back as a check after a failed check', async () => {
		setValidAudienceForm();
		let reject;
		vi.spyOn(window.FFC, 'rest').mockReturnValue(new Promise((_, r) => { reject = r; }));
		vi.spyOn(window, 'alert').mockImplementation(() => {});
		const $btn = window.$('#ffc-booking-submit');

		api.checkConflicts();
		expect($btn.hasClass('ffc-btn-loading')).toBe(true);
		expect($btn.prop('disabled')).toBe(true);
		expect($btn.text()).toBe('Check Conflicts');

		reject({ message: 'x', xhr: null });
		await Promise.resolve().then(() => Promise.resolve());
		expect($btn.hasClass('ffc-btn-loading')).toBe(false);
		expect($btn.attr('data-step')).toBe('check');
		expect($btn.prop('disabled')).toBe(false);
	});

	it('asks for a last day when several days are chosen, under the field', () => {
		setValidAudienceForm();
		setRange('', 'daily');
		const rest = vi.spyOn(window.FFC, 'rest');

		api.checkConflicts();

		expect(rest).not.toHaveBeenCalled();
		expect(messageFor('#booking-end-date').text()).toBe('Choose the last day.');
	});

	it('refuses a last day on or before the first', () => {
		setValidAudienceForm();
		setRange('2026-06-10', 'daily');
		const rest = vi.spyOn(window.FFC, 'rest');

		api.checkConflicts();

		expect(rest).not.toHaveBeenCalled();
		expect(messageFor('#booking-end-date').text()).toBe('The last day must come after the first.');
	});

	it('sends no last day for one day, even with one left in the field', () => {
		setValidAudienceForm();
		window.$('#booking-end-date').val('2026-06-12');
		const rest = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, conflicts: {} });

		api.checkConflicts();

		expect(rest.mock.calls[0][1].data.end_date).toBe('');
		expect(rest.mock.calls[0][1].data.time_mode).toBe('daily');
	});

	it('sums up the choice: two names, then how many more', () => {
		document.getElementById('booking-audiences').innerHTML =
			audienceRow(1, 'Kitchen') + audienceRow(2, 'Mathematics') + audienceRow(3, 'Coordinators') + audienceRow(4, 'Staff');
		window.$('#booking-audiences input').prop('checked', true);

		api.updateAudienceSummary();

		const $value = window.$('#booking-audience-summary-value');
		expect($value.find('.ffc-audience-picker-summary-item').map((_, el) => el.textContent).get()).toEqual(['Kitchen', 'Mathematics']);
		expect($value.find('.ffc-audience-picker-summary-more').text()).toBe('+2 more');
		const $chips = window.$('#booking-audience-chips');
		expect($chips.prop('hidden')).toBe(false);
		expect($chips.find('.ffc-audience-picker-chip').length).toBe(4);
		// Each chip carries its audience's dot and an icon-only remove button.
		const $remove = $chips.find('.ffc-audience-picker-chip-remove').first();
		expect($remove.attr('aria-label')).toBe('Remove Kitchen');
		expect($remove.hasClass('ffc-btn-icon')).toBe(true);
		expect($chips.find('.ffc-color-dot').length).toBe(4);
	});

	it('finds an audience whatever its accents or case', () => {
		document.getElementById('booking-audiences').innerHTML =
			audienceRow(1, 'Coordenação') + audienceRow(2, 'Cozinha');

		api.filterAudiences('COORDENACAO');

		const hidden = window.$('#booking-audiences .ffc-audience-picker-option').map((_, el) => el.hidden).get();
		expect(hidden).toEqual([false, true]);

		api.filterAudiences('');
		expect(window.$('#booking-audiences .ffc-audience-picker-option[hidden]').length).toBe(0);
	});

	it('leaves a check step alone when nothing was checked yet', () => {
		window.$('#ffc-conflict-error').prop('hidden', false);
		api.setSubmitStep('check');

		api.invalidateCheck();

		expect(window.$('#ffc-conflict-error').prop('hidden')).toBe(false);
	});
});

describe('ffc-audience-booking-form — a weekly series (#2243)', () => {
	beforeEach(() => {
		setValidAudienceForm();
		window.$('input[name="booking_span"][value="weekly"]').prop('checked', true);
		window.$('#booking-repeat-until').val('2026-07-01');
		api.setRangeOptions(api.isRange());
	});

	const preview = {
		success: true,
		preview: true,
		bookable: 3,
		occurrences: [
			{ date: '2026-06-10', label: '10/06/2026', problems: [] },
			{ date: '2026-06-17', label: '17/06/2026', problems: [{ code: 'holiday', message: 'This date is a holiday.' }] },
			{ date: '2026-06-24', label: '24/06/2026', problems: [] },
			{ date: '2026-07-01', label: '01/07/2026', problems: [] },
		],
	};

	it('shows the last day of the series and hides the range fields', () => {
		expect(window.$('#booking-repeat-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-end-date-group').prop('hidden')).toBe(true);
		expect(api.isWeekly()).toBe(true);
	});

	it('checks every date, lists the ones left out and moves to create', async () => {
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue(preview);
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());

		const sent = restSpy.mock.calls[0][1].data;
		expect(restSpy.mock.calls[0][0]).toContain('/bookings');
		expect(sent.preview).toBe(1);
		expect(sent.repeat_until).toBe('2026-07-01');
		const notice = window.$('#ffc-conflict-error');
		expect(notice.prop('hidden')).toBe(false);
		expect(notice.text()).toContain('17/06/2026: This date is a holiday.');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');
	});

	it('creates the series leaving out the dates the check listed', async () => {
		const alertSpy = announcedMessages();
		const restSpy = vi.spyOn(window.FFC, 'rest')
			.mockResolvedValueOnce(preview)
			.mockResolvedValueOnce({ success: true, message: '3 weekly bookings created.' });
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());

		const sent = restSpy.mock.calls[1][1].data;
		expect(sent.preview).toBeUndefined();
		expect(sent.skip_dates).toEqual(['2026-06-17']);
		expect(alertSpy).toHaveBeenCalledWith('3 weekly bookings created.');
		expect(api.closeModals).toHaveBeenCalled();
	});

	it('asks for a new check when a date changed since the last one', async () => {
		vi.spyOn(window.FFC, 'rest')
			.mockResolvedValueOnce(preview)
			.mockRejectedValueOnce({ xhr: { responseJSON: Object.assign({}, preview, { success: false, code: 'series_changed', bookable: 2 }) } });
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve()).then(() => Promise.resolve());

		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
		expect(window.$('#ffc-conflict-error').text()).toContain('2 of 4');
	});

	it('refuses to move on when no date can be booked', async () => {
		vi.spyOn(window.FFC, 'rest').mockResolvedValue(Object.assign({}, preview, { bookable: 0 }));
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());

		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('check');
	});

	it('needs a last day at least a week after the first and within the cap', () => {
		const restSpy = vi.spyOn(window.FFC, 'rest');
		window.$('#booking-repeat-until').val('2026-06-12');
		api.submitBooking();
		window.$('#booking-repeat-until').val('2028-01-01');
		api.submitBooking();
		window.$('#booking-repeat-until').val('');
		api.submitBooking();

		expect(restSpy).not.toHaveBeenCalled();
	});
});

// Editing a booking (#2243): the dialog opens on the booking, keeps who it is
// for, saves in one step, and locks the slot of a booking that has started.
describe('ffc-audience-booking-form — editing a booking (#2243)', () => {
	const booking = {
		id: '42',
		environment_id: '10',
		booking_date: '2026-06-10',
		end_date: null,
		time_mode: null,
		start_time: '09:00:00',
		end_time: '10:00:00',
		is_all_day: 0,
		description: 'The weekly planning meeting',
	};

	beforeEach(() => {
		api.state.config.today = '2026-06-01';
	});

	it('opens on the booking, without who it is for, with one save step', () => {
		api.openEditModal(booking);

		expect(window.$('#ffc-booking-modal-title').text()).toBe('Edit Booking');
		expect(window.$('#ffc-booking-who').prop('hidden')).toBe(true);
		expect(window.$('input[name="booking_span"][value="weekly"]').closest('label').prop('hidden')).toBe(true);
		expect(window.$('#booking-move-date-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-move-date').val()).toBe('2026-06-10');
		expect(window.$('#booking-start-time').val()).toBe('09:00');
		expect(window.$('#booking-description').val()).toBe('The weekly planning meeting');
		expect(window.$('#ffc-booking-submit').attr('data-step')).toBe('create');
		expect(window.$('#ffc-booking-submit').text()).toBe('Save changes');
	});

	it('PUTs the moved slot to the booking, without its participants', async () => {
		const alertSpy = announcedMessages();
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true, message: 'Booking changed.' });
		api.openEditModal(booking);
		window.$('#booking-move-date').val('2026-06-17');
		api.moveToDate();
		window.$('#booking-start-time').val('14:00');
		window.$('#booking-end-time').val('15:00');

		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());

		const [url, opts] = restSpy.mock.calls[0];
		expect(url).toMatch(/bookings\/42$/);
		expect(opts.method).toBe('PUT');
		expect(opts.data.booking_date).toBe('2026-06-17');
		expect(opts.data.start_time).toBe('14:00');
		expect(opts.data).not.toHaveProperty('audience_ids');
		expect(opts.data).not.toHaveProperty('booking_type');
		expect(alertSpy).toHaveBeenCalledWith('Booking changed.');
	});

	it('locks the slot of a started booking and sends its text only', async () => {
		vi.spyOn(window, 'alert').mockImplementation(() => {});
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true });
		api.state.config.today = '2026-06-10';
		api.openEditModal(booking);

		expect(window.$('#booking-start-time').prop('disabled')).toBe(true);
		expect(window.$('#booking-environment-id').prop('disabled')).toBe(true);
		expect(window.$('#booking-edit-note').text()).toBe('This booking has started.');

		window.$('#booking-description').val('The weekly planning meeting, online');
		api.submitBooking();
		await Promise.resolve().then(() => Promise.resolve());

		expect(restSpy.mock.calls[0][1].data).toEqual({ booking_date: '', description: 'The weekly planning meeting, online' });
	});

	it('a new booking after an edit is a new booking again', () => {
		api.state.config.today = '2026-06-10';
		api.openEditModal(booking);
		api.openBookingModal('2026-06-20', 10);

		expect(window.$('#ffc-booking-modal-title').text()).toBe('New Booking');
		expect(window.$('#ffc-booking-who').prop('hidden')).toBe(false);
		expect(window.$('#booking-move-date-group').prop('hidden')).toBe(true);
		expect(window.$('#booking-start-time').prop('disabled')).toBe(false);
		expect(window.$('#ffc-booking-submit').text()).toBe('Check Conflicts');
	});
});

// The booking shape a calendar sets (#2404): several days and the choice of
// time can each be switched off, per calendar, and the form follows the
// calendar the chosen space belongs to.
describe('ffc-audience-booking-form — the booking shape of a calendar (#2404)', () => {
	const rangeLabel = () => window.$('input[name="booking_span"][value="range"]').closest('label');
	const weeklyLabel = () => window.$('input[name="booking_span"][value="weekly"]').closest('label');
	const note = () => window.$('#booking-whole-day-note');

	function shape(schedule) {
		api.state.config.schedules = [
			Object.assign({ id: 1, name: 'Sched A', environments: [{ id: 10, name: 'Env A' }] }, schedule),
			{ id: 2, name: 'Sched B', environments: [{ id: 20, name: 'Env B' }] },
		];
	}

	it('offers every shape when the calendar says nothing', () => {
		api.openBookingModal('2099-06-10', 10);

		expect(rangeLabel().prop('hidden')).toBe(false);
		expect(window.$('#booking-all-day-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-time-row').prop('hidden')).toBe(false);
		expect(note().prop('hidden')).toBe(true);
	});

	it('hides several days and keeps weekly when the calendar books one day only', () => {
		shape({ allowMultiDay: false });
		api.openBookingModal('2099-06-10', 10);

		expect(rangeLabel().prop('hidden')).toBe(true);
		expect(weeklyLabel().prop('hidden')).toBe(false);
	});

	it('falls back to one day when another space turns several days off', () => {
		shape({ allowMultiDay: false });
		api.openBookingModal('2099-06-10', 20);
		window.$('input[name="booking_span"][value="range"]').prop('checked', true);
		api.setRangeOptions(true);

		window.$('#booking-environment-id').val('10');
		api.applyBookingShape();

		expect(api.isRange()).toBe(false);
		expect(window.$('#booking-end-date-group').prop('hidden')).toBe(true);
	});

	it('books the whole day, with a note, when the calendar takes no time choice', () => {
		shape({ allowTimeSelection: false });
		api.openBookingModal('2099-06-10', 10);

		expect(window.$('#booking-all-day-group').prop('hidden')).toBe(true);
		expect(window.$('#booking-all-day').prop('checked')).toBe(true);
		expect(window.$('#booking-time-row').prop('hidden')).toBe(true);
		expect(note().prop('hidden')).toBe(false);
		expect(note().text()).toBe('Whole day.');
	});

	it('says whole days over a range, without a time mode', () => {
		shape({ allowTimeSelection: false });
		api.openBookingModal('2099-06-10', 10);
		window.$('input[name="booking_span"][value="range"]').prop('checked', true);
		api.setRangeOptions(true);

		expect(note().text()).toBe('Whole days.');
		expect(window.$('#booking-range-options .ffc-booking-choices').prop('hidden')).toBe(true);
	});

	it('gives the hours back when the space changes to a calendar that has them', () => {
		shape({ allowTimeSelection: false });
		api.openBookingModal('2099-06-10', 10);

		window.$('#booking-environment-id').val('20');
		api.applyBookingShape();

		expect(window.$('#booking-all-day').prop('checked')).toBe(false);
		expect(window.$('#booking-all-day-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-time-row').prop('hidden')).toBe(false);
		expect(note().prop('hidden')).toBe(true);
	});

	it('keeps the span of a booking being edited, whatever the shape', () => {
		shape({ allowMultiDay: false });
		api.state.config.today = '2026-06-01';
		api.openEditModal({
			id: '7', environment_id: '10', booking_date: '2026-06-10', end_date: '2026-06-12',
			time_mode: 'span', start_time: '09:00:00', end_time: '17:00:00', is_all_day: 0,
			description: 'A three-day workshop booked earlier',
		});

		expect(api.isRange()).toBe(true);
	});
});

// The certificate line (#3357): shown for a new booking on a calendar that
// issues a certificate, filled from that calendar, summarised in one line,
// and sent with the booking.
describe('ffc-audience-booking-form — the certificate line', () => {
	const certificate = { signers: { 1: 4, 2: 0, 3: 0 }, requireEvaluation: false, windowDays: 7, maxWindowDays: 90 };

	beforeEach(() => {
		window.ffcAudience.strings.certificateSignedBy = 'Signed by %s';
		window.ffcAudience.strings.certificateNoSigner = 'The calendar signers';
		window.ffcAudience.strings.certificateEvaluation = 'Evaluation required, %d days to answer';
		window.ffcAudience.strings.certificateFromProfile = 'Issued from the profile';
		window.ffcAudience.strings.certificateTemplate = 'Template %s';
		api.state.config.schedules = [
			{ id: 1, name: 'Courses', environments: [{ id: 10, name: 'Hall' }], certificate },
			{ id: 2, name: 'Rooms', environments: [{ id: 20, name: 'Lab' }], certificate: null },
		];
	});

	it('shows the calendar settings for a new booking', () => {
		api.openBookingModal('2099-06-10', '10');
		expect(window.$('#ffc-booking-certificate').prop('hidden')).toBe(false);
		expect(window.$('#booking-certificate-signer-1').val()).toBe('4');
		expect(window.$('#booking-certificate-signer-2').val()).toBe('0');
		expect(window.$('#booking-require-evaluation').prop('checked')).toBe(false);
		expect(window.$('#booking-evaluation-days-group').prop('hidden')).toBe(true);
		expect(window.$('#booking-evaluation-days').prop('required')).toBe(false);
		expect(window.$('#booking-certificate-summary').text()).toBe('Signed by Ana Souza · Issued from the profile');
	});

	it('hides the line on a calendar without a certificate and while editing', () => {
		api.openBookingModal('2099-06-10', '20');
		expect(window.$('#ffc-booking-certificate').prop('hidden')).toBe(true);
		expect(api.certificateData()).toEqual({});

		api.openBookingModal('2099-06-10', '10');
		api.state.editing = { id: 5, started: false };
		api.updateCertificate();
		expect(window.$('#ffc-booking-certificate').prop('hidden')).toBe(true);
		expect(api.certificateData()).toEqual({});
		api.state.editing = null;
	});

	it('keeps a change while the calendar stays, and starts again on another', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-certificate-signer-2').val('7');
		api.updateCertificate();
		expect(window.$('#booking-certificate-signer-2').val()).toBe('7');

		api.state.config.schedules[1].certificate = { signers: { 1: 0, 2: 0, 3: 99 }, requireEvaluation: true, windowDays: 3 };
		window.$('#booking-environment-id').val('20');
		api.updateCertificate();
		expect(window.$('#booking-certificate-signer-2').val()).toBe('0');
		expect(window.$('#booking-certificate-signer-3').val()).toBe('0', 'a signer the list lacks reads as none');
		expect(window.$('#booking-evaluation-days').val()).toBe('3');
		expect(window.$('#booking-certificate-summary').text()).toBe('The calendar signers · Evaluation required, 3 days to answer');
	});

	it('asks for the days only while an evaluation is required', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-require-evaluation').prop('checked', true);
		api.updateEvaluationDays();
		expect(window.$('#booking-evaluation-days-group').prop('hidden')).toBe(false);
		expect(window.$('#booking-evaluation-days').prop('required')).toBe(true);
	});

	it('starts from the calendar again on every opening', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-certificate-signer-1').val('7');
		api.openBookingModal('2099-06-10', '10');
		expect(window.$('#booking-certificate-signer-1').val()).toBe('4');
	});

	it('never requires the days of a line that is hidden', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-require-evaluation').prop('checked', true);
		api.updateEvaluationDays();
		window.$('#booking-environment-id').val('20');
		api.updateCertificate();
		expect(window.$('#booking-evaluation-days').prop('required')).toBe(false);
	});

	it('opens the certificate screen and closes it back to Change', () => {
		api.openBookingModal('2099-06-10', '10');
		api.openCertificatePanel();
		expect(window.$('.ffc-booking-dialog').hasClass('is-editing-certificate')).toBe(true);
		expect(window.$('#booking-certificate-panel').prop('hidden')).toBe(false);
		expect(window.$('#booking-certificate-change').attr('aria-expanded')).toBe('true');

		window.$('#booking-certificate-signer-2').val('7');
		expect(api.closeCertificatePanel(true)).toBe(true);
		expect(window.$('.ffc-booking-dialog').hasClass('is-editing-certificate')).toBe(false);
		expect(window.$('#booking-certificate-panel').prop('hidden')).toBe(true);
		expect(window.$('#booking-certificate-change').attr('aria-expanded')).toBe('false');
		expect(document.activeElement.id).toBe('booking-certificate-change');
		expect(window.$('#booking-certificate-summary').text()).toBe('Signed by Ana Souza, Bruno Lima · Issued from the profile');
	});

	it('stays open while the days required are empty', () => {
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-require-evaluation').prop('checked', true);
		api.updateEvaluationDays();
		api.openCertificatePanel();
		window.$('#booking-evaluation-days').val('');
		expect(api.closeCertificatePanel(true)).toBe(false);
		expect(window.$('#booking-certificate-panel').prop('hidden')).toBe(false);
	});

	it('sends the signers and the evaluation with a new booking', async () => {
		api.openBookingModal('2099-06-10', '10');
		setValidAudienceForm();
		window.$('#booking-certificate-signer-3').val('7');
		const restSpy = vi.spyOn(window.FFC, 'rest').mockResolvedValue({ success: true });
		api.createBooking();
		await Promise.resolve().then(() => Promise.resolve());
		const data = restSpy.mock.calls[0][1].data;
		expect(data.certificate_signers).toEqual({ 1: 4, 2: 0, 3: 7 });
		expect(data.require_evaluation).toBe(0);
		expect(data).not.toHaveProperty('evaluation_days');
		expect(data.certificate_template).toBe(0);

		window.$('#booking-require-evaluation').prop('checked', true);
		window.$('#booking-evaluation-days').val('12');
		expect(api.certificateData()).toMatchObject({ require_evaluation: 1, evaluation_days: 12 });
	});

	it('starts from the calendar\'s template and names another one in the summary', () => {
		api.state.config.schedules[0].certificate = Object.assign({}, certificate, { template: 12 });
		api.openBookingModal('2099-06-10', '10');
		expect(window.$('#booking-certificate-template').val()).toBe('12');
		expect(window.$('#booking-certificate-summary').text()).toBe('Template Modern · Signed by Ana Souza · Issued from the profile');
		window.$('#booking-certificate-template').val('11');
		api.updateCertificateSummary();
		expect(window.$('#booking-certificate-summary').text()).toBe('Template Classic · Signed by Ana Souza · Issued from the profile');
		expect(api.certificateData().certificate_template).toBe(11);
	});

	it('falls back to the calendar\'s template when the list lacks it', () => {
		api.state.config.schedules[0].certificate = Object.assign({}, certificate, { template: 99 });
		api.openBookingModal('2099-06-10', '10');
		window.$('#booking-certificate-template').val('11');
		api.state.certificateSchedule = null;
		api.updateCertificate();
		expect(window.$('#booking-certificate-template').val()).toBe('0');
		expect(window.$('#booking-certificate-summary').text()).toBe('Signed by Ana Souza · Issued from the profile');
	});
});
