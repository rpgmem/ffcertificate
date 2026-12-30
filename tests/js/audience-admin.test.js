// Sprint F2 — deep coverage for assets/js/ffc-audience-admin.js
// (466 LOC, previously 33.26%). Five handler groups all wired off the
// FFCAudienceAdmin singleton's init() at document.ready.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

// FFC.request (the centralised admin-ajax helper this file's subject is
// migrated to use) wraps jQuery.post() in a Promise. To drive that
// Promise from a test, mock $.post and return a chain whose .done /
// .fail callback the FFC.request internals invoke.
function postChain(spec) {
	const chain = { done: () => chain, fail: () => chain };
	if (spec && 'done' in spec) chain.done = (cb) => { cb(spec.done); return chain; };
	if (spec && spec.fail) chain.fail = (cb) => { cb(); return chain; };
	return chain;
}

// FFC.rest still spies on $.ajax (FFC.rest uses jQuery.ajax internally
// with opts.success / opts.error callbacks fired by the spy).

// Microtask flush — see dashboard-fixtures.flushPromises.
function flush() { return Promise.resolve().then(() => Promise.resolve()); }

beforeAll(() => {
	window.ffcAudienceAdmin = {
		searchUsersNonce: 'search-nonce',
		schedulePermissionsNonce: 'perm-nonce',
		adminNonce: 'admin-nonce',
		ajaxUrl: '/wp-admin/admin-ajax.php',
		exportNonce: 'export-nonce',
		strings: {
			exportPreparing: 'Preparing…',
			exportProgress: 'Exporting %1$d/%2$d…',
			exportDone: 'Done!',
			allEnvironments: 'All Environments',
			loading: 'Loading…',
			error: 'Error',
			bookingDetails: 'Booking Details',
			confirmCancel: 'Cancel booking?',
			cancelReason: 'Reason?',
			cancelReasonLabel: 'Cancel Reason',
			cancelled: 'Cancelled',
			active: 'Active',
			audience: 'Audience',
			customUsers: 'Custom Users',
			allDay: 'All Day',
			date: 'Date', time: 'Time', environmentLabel: 'Environment',
			description: 'Description', type: 'Type', status: 'Status',
			createdBy: 'By', audiences: 'Audiences', users: 'Users',
			alreadyAdded: 'already added',
			noUsersFound: 'No users',
			errorAddingUser: 'Error adding user',
			confirmRemoveUser: 'Remove?',
			noUsersYet: 'None yet',
		},
	};
	window.ajaxurl = '/wp-admin/admin-ajax.php';
	// ffc-audience-admin.js was migrated to FFC.request — load
	// ffc-core.js so window.FFC is defined when the audience-admin IIFE
	// evaluates inside each test's reload() call.
	window.ffcAjax = {
		ajax_url: window.ajaxurl,
		nonce: window.ffcAudienceAdmin.adminNonce,
		strings: window.ffcAudienceAdmin.strings,
	};
	loadScript('assets/js/ffc-core.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
	window.$.fx.off = true;
});

afterEach(() => {
	vi.restoreAllMocks();
	vi.useRealTimers();
	// Clean up any modal leftover from booking tests.
	document.querySelectorAll('#ffc-booking-modal').forEach((el) => el.remove());
});

async function reload() {
	loadScript('assets/js/ffc-audience-admin.js');
	await new Promise((r) => setTimeout(r, 0));
}

// ----------------------------------------------------------------------
// bindEvents — day-row time-input gate
// ----------------------------------------------------------------------

describe('audience-admin — day row time toggle', () => {
	it('checking the "closed" checkbox disables the time inputs in that row', async () => {
		document.body.innerHTML = `
			<div class="ffc-day-row">
				<input type="checkbox" class="ffc-day-closed">
				<input type="time" class="ffc-day-open">
				<input type="time" class="ffc-day-close">
			</div>
		`;
		await reload();

		window.$('.ffc-day-row input[type="checkbox"]').prop('checked', true).trigger('change');
		await flush();

		expect(window.$('input[type="time"]').first().prop('disabled')).toBe(true);
		expect(window.$('input[type="time"]').last().prop('disabled')).toBe(true);
	});

	it('unchecking enables them again', async () => {
		document.body.innerHTML = `
			<div class="ffc-day-row">
				<input type="checkbox" class="ffc-day-closed" checked>
				<input type="time" class="ffc-day-open" disabled>
			</div>
		`;
		await reload();

		window.$('.ffc-day-row input[type="checkbox"]').prop('checked', false).trigger('change');
		await flush();

		expect(window.$('input[type="time"]').prop('disabled')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// bindEvents — hex text beside a colour picker (#1771)
// ----------------------------------------------------------------------

describe('audience-admin — colour picker hex text', () => {
	it('updates the environment screen text while a colour is picked', async () => {
		document.body.innerHTML = `
			<div>
				<input type="color" name="environment_color" class="ffc-color-input" value="#3788d8">
				<span class="description ffc-color-input-value">#3788d8</span>
			</div>
		`;
		await reload();

		window.$('input[type="color"]').val('#ff0000').trigger('input');
		await flush();

		expect(window.$('.ffc-color-input-value').text()).toBe('#ff0000');
	});

	it('updates the "Multiple Audiences" badge colour text on change', async () => {
		document.body.innerHTML = `
			<div>
				<input type="color" name="ffc_aud_multiple_audiences_color" value="#666666">
				<span class="ffc-color-value">#666666</span>
			</div>
			<div>
				<span class="ffc-color-value">#000000</span>
			</div>
		`;
		await reload();

		window.$('input[type="color"]').val('#00ff00').trigger('change');
		await flush();

		const $values = window.$('.ffc-color-value');
		expect($values.eq(0).text()).toBe('#00ff00');
		// Only the picker's own sibling moves.
		expect($values.eq(1).text()).toBe('#000000');
	});
});

// ----------------------------------------------------------------------
// bindEvents — a new audience under a parent inherits self-join (#1901)
// ----------------------------------------------------------------------

describe('audience-admin — new audience inherits self-join from its parent', () => {
	function form(parent) {
		document.body.innerHTML = `
			<form>
				<select id="audience_parent">
					<option value="">None</option>
					<option value="3" ${'3' === parent ? 'selected' : ''}>Parent</option>
				</select>
				<p class="ffc-self-join-inherits" hidden>Inherits from the audience above.</p>
				<div class="ffc-self-join-own"><input type="checkbox" name="audience_self_join"></div>
			</form>
		`;
	}

	it('shows the switch while no parent is picked', async () => {
		form('');
		await reload();

		expect(window.$('.ffc-self-join-inherits').prop('hidden')).toBe(true);
		expect(window.$('.ffc-self-join-own').prop('hidden')).toBe(false);
	});

	it('swaps the switch for the inherit line when a parent is picked, and back', async () => {
		form('');
		await reload();

		window.$('#audience_parent').val('3').trigger('change');
		expect(window.$('.ffc-self-join-inherits').prop('hidden')).toBe(false);
		expect(window.$('.ffc-self-join-own').prop('hidden')).toBe(true);

		window.$('#audience_parent').val('').trigger('change');
		expect(window.$('.ffc-self-join-inherits').prop('hidden')).toBe(true);
		expect(window.$('.ffc-self-join-own').prop('hidden')).toBe(false);
	});

	it('starts on the inherit line when the form opens with a parent picked', async () => {
		form('3');
		await reload();

		expect(window.$('.ffc-self-join-inherits').prop('hidden')).toBe(false);
		expect(window.$('.ffc-self-join-own').prop('hidden')).toBe(true);
	});

	it('leaves an edit form without the inherit line alone', async () => {
		document.body.innerHTML = `
			<form>
				<select id="audience_parent"><option value="3" selected>Parent</option></select>
				<div class="ffc-self-join-own"></div>
			</form>
		`;
		await reload();

		expect(window.$('.ffc-self-join-own').prop('hidden')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// initUserSearch — autocomplete for audience-group member management
// ----------------------------------------------------------------------

describe('audience-admin — user search autocomplete', () => {
	function mountSearch() {
		document.body.innerHTML = `
			<input id="user_search">
			<div id="user_results"></div>
			<div id="selected_users"></div>
			<input type="hidden" id="selected_user_ids">
		`;
	}

	it('bails when query length < 2 (no AJAX)', async () => {
		mountSearch();
		await reload();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('#user_search').val('a').trigger('input');
		await flush();
		// Debounce window for AJAX is 300 ms; if it fired it'd land later.
		vi.useFakeTimers();
		vi.advanceTimersByTime(400);
		expect(postSpy).not.toHaveBeenCalled();
	});

	it('debounces 300 ms then POSTs ffc_search_users with the query', async () => {
		mountSearch();
		await reload();
		vi.useFakeTimers();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [{ id: 1, name: 'Alice', email: 'a@x' }] } }));

		window.$('#user_search').val('alice').trigger('input');
		vi.advanceTimersByTime(299);
		expect(postSpy).not.toHaveBeenCalled();
		vi.advanceTimersByTime(1);
		await flush();
		expect(postSpy).toHaveBeenCalled();
		expect(postSpy.mock.calls[0][1]).toMatchObject({
			action: 'ffc_search_users',
			query: 'alice',
			nonce: 'search-nonce',
		});

		// Results dropdown populated.
		expect(window.$('#user_results').hasClass('is-active')).toBe(true);
		expect(window.$('#user_results .ffc-user-result').length).toBe(1);
	});

	it('selecting a result adds the user and clears the search input', async () => {
		mountSearch();
		await reload();
		// Bypass the debounce: render a result row directly so the
		// document-level click delegate can pick it up.
		window.$('#user_results').html('<div class="ffc-user-result" data-id="9" data-name="Alice"></div>').addClass('is-active');

		window.$('.ffc-user-result').trigger('click');
		await flush();

		expect(window.$('#selected_user_ids').val()).toBe('9');
		expect(window.$('#selected_users').text()).toContain('Alice');
		expect(window.$('#user_search').val()).toBe('');
		expect(window.$('#user_results').hasClass('is-active')).toBe(false);
	});

	it('removing a selected user updates the hidden ids list', async () => {
		mountSearch();
		await reload();
		// Pre-populate selection.
		window.$('#user_results').html('<div class="ffc-user-result" data-id="3" data-name="Bob"></div>');
		window.$('.ffc-user-result').trigger('click');
		await flush();
		expect(window.$('#selected_user_ids').val()).toBe('3');

		window.$('#selected_users .ffc-selected-user .ffc-selected-user-remove').trigger('click');
		await flush();

		expect(window.$('#selected_user_ids').val()).toBe('');
	});

	it('on empty response: hides the results dropdown', async () => {
		mountSearch();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [] } }));

		window.$('#user_search').val('zzz').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#user_results').hasClass('is-active')).toBe(false);
		expect(window.$('#user_results').html()).toBe('');
	});
});

// ----------------------------------------------------------------------
// initEnvironmentFilter — schedule → environment cascade
// ----------------------------------------------------------------------

describe('audience-admin — schedule → environment filter cascade', () => {
	function mountCascade() {
		document.body.innerHTML = `
			<select id="filter-schedule">
				<option value="">All</option>
				<option value="7">Main</option>
			</select>
			<select id="filter-environment">
				<option value="">All Environments</option>
			</select>
		`;
	}

	it('clearing the schedule resets the environment select', async () => {
		mountCascade();
		await reload();
		window.$('#filter-schedule').val('').trigger('change');
		await flush();
		const opts = window.$('#filter-environment option').map((_, el) => el.textContent).get();
		expect(opts).toEqual(['All Environments']);
	});

	it('on schedule change: posts ffc_audience_get_environments and populates the select', async () => {
		mountCascade();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [{ id: 1, name: 'Env A' }, { id: 2, name: 'Env B' }] } }));

		window.$('#filter-schedule').val('7').trigger('change');
		await flush();

		const opts = window.$('#filter-environment option').map((_, el) => el.textContent).get();
		expect(opts).toEqual(['All Environments', 'Env A', 'Env B']);
	});

	it('on response.success=false: leaves the select with the all-environments placeholder', async () => {
		mountCascade();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false } }));

		window.$('#filter-schedule').val('7').trigger('change');
		await flush();

		const opts = window.$('#filter-environment option').map((_, el) => el.textContent).get();
		expect(opts).toEqual(['All Environments']);
	});

	it('on network error: leaves the select with the all-environments placeholder', async () => {
		mountCascade();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('#filter-schedule').val('7').trigger('change');
		await flush();

		const opts = window.$('#filter-environment option').map((_, el) => el.textContent).get();
		expect(opts).toEqual(['All Environments']);
	});
});

// ----------------------------------------------------------------------
// initBookingActions — view + cancel
// ----------------------------------------------------------------------

describe('audience-admin — booking actions', () => {
	function mountBookings() {
		document.body.innerHTML = `
			<div id="ffc-bookings-status" aria-live="polite"></div>
			<table>
				<tr>
					<td>
						<button type="button" class="ffc-btn ffc-view-booking" data-booking-id="42">View</button>
						<button type="button" class="ffc-btn ffc-cancel-booking" data-booking-id="42">Cancel</button>
						<span class="ffc-booking-status-active">Active</span>
					</td>
				</tr>
			</table>
		`;
	}

	it('clicking view opens the modal and renders the booking fields', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					booking_date: '2026-06-01', is_all_day: 0,
					start_time: '08:00', end_time: '18:00',
					environment_name: 'Hall', description: 'Big event',
					booking_type: 'audience', status: 'active',
					created_by: 'Alice', audiences: [{ name: 'G1' }], users: [],
				},
			} }));

		window.$('.ffc-view-booking').trigger('click');
		await flush();

		expect(window.$('#ffc-booking-modal').length).toBe(1);
		const text = window.$('#ffc-booking-modal').text();
		expect(text).toContain('Hall');
		expect(text).toContain('08:00 - 18:00');
		expect(text).toContain('Big event');
		expect(text).toContain('Active');
	});

	it('all-day bookings render the localised "All Day" text', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					booking_date: '2026-06-01', is_all_day: 1,
					start_time: '', end_time: '',
					environment_name: 'Hall', description: '',
					booking_type: 'users', status: 'active',
					created_by: 'Bob', audiences: [], users: [{ name: 'U1', email: 'u@x' }],
				},
			} }));

		window.$('.ffc-view-booking').trigger('click');
		await flush();

		const text = window.$('#ffc-booking-modal').text();
		expect(text).toContain('All Day');
		expect(text).toContain('Custom Users');
		expect(text).toContain('U1');
	});

	it('cancelled bookings include the cancel reason line', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					booking_date: '2026-06-01', is_all_day: 1,
					start_time: '', end_time: '',
					environment_name: 'Hall', description: '',
					booking_type: 'audience', status: 'cancelled',
					created_by: 'Bob', audiences: [], users: [],
					cancel_reason: 'Bad weather',
				},
			} }));

		window.$('.ffc-view-booking').trigger('click');
		await flush();

		expect(window.$('#ffc-booking-modal').text()).toContain('Bad weather');
		expect(window.$('#ffc-booking-modal').text()).toContain('Cancelled');
		// The row label is the localized `cancelReasonLabel`, never the
		// `cancelReason` prompt text (#1771).
		const $th = window.$('#ffc-booking-modal th').filter(function () {
			return window.$(this).next('td').text() === 'Bad weather';
		});
		expect($th.text()).toBe('Cancel Reason');
	});

	it('on view AJAX response.success=false: shows the error message in the modal body', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Booking missing' } } }));

		window.$('.ffc-view-booking').trigger('click');
		await flush();

		expect(window.$('#ffc-booking-modal .ffc-admin-modal-body').text()).toContain('Booking missing');
	});

	it('on view network error: renders the generic error message', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-view-booking').trigger('click');
		await flush();

		expect(window.$('#ffc-booking-modal .ffc-admin-modal-body').text()).toContain('Error');
	});

	it('clicking the close button removes the modal', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					booking_date: '2026-06-01', is_all_day: 1,
					start_time: '', end_time: '',
					environment_name: '', description: '',
					booking_type: 'audience', status: 'active',
					created_by: '', audiences: [], users: [],
				},
			} }));
		window.$('.ffc-view-booking').trigger('click');
		await flush();
		expect(window.$('#ffc-booking-modal').length).toBe(1);

		window.$('.ffc-admin-modal-close').trigger('click');
		await flush();

		expect(window.$('#ffc-booking-modal').length).toBe(0);
	});

	it('Escape key removes the modal', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					booking_date: '2026-06-01', is_all_day: 1,
					start_time: '', end_time: '',
					environment_name: '', description: '',
					booking_type: 'audience', status: 'active',
					created_by: '', audiences: [], users: [],
				},
			} }));
		window.$('.ffc-view-booking').trigger('click');
		await flush();

		const ev = window.$.Event('keydown', { key: 'Escape' });
		window.$(document).trigger(ev);
		await flush();

		expect(window.$('#ffc-booking-modal').length).toBe(0);
	});

	it('cancel: bails when the user declines the confirm', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue(false);
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		expect(postSpy).not.toHaveBeenCalled();
	});

	it('cancel: asks the reason in the confirmation dialog and sends it, with no prompt (#2534)', async () => {
		mountBookings();
		await reload();
		const confirmSpy = vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'Weather' });
		const promptSpy = vi.spyOn(window, 'prompt').mockImplementation(() => null);
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		expect(confirmSpy.mock.calls[0][0].reasonField).toEqual({ label: expect.any(String), min: 1 });
		expect(promptSpy).not.toHaveBeenCalled();
		const sent = postSpy.mock.calls[0][1];
		expect(sent.reason).toBe('Weather');
		expect(sent.scope).toBe('this');
		expect(sent.spaces).toBe('this');
		expect(confirmSpy.mock.calls[0][0].spaces).toBeUndefined();
	});

	// An event in several spaces (#3348): the row tells the dialog how many,
	// and every space goes when the person chose so.
	it('cancel: sends every space of an event when chosen, and reloads', async () => {
		mountBookings();
		window.$('.ffc-cancel-booking').attr('data-spaces', '2');
		await reload();
		const confirmSpy = vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', choices: { spaces: 'all' }, reason: 'Weather' });
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));
		const reloadSpy = vi.fn();
		const original = Object.getOwnPropertyDescriptor(window, 'location');
		Object.defineProperty(window, 'location', { configurable: true, value: { ...window.location, reload: reloadSpy } });

		try {
			window.$('.ffc-cancel-booking').trigger('click');
			await flush();
		} finally {
			Object.defineProperty(window, 'location', original);
		}

		expect(confirmSpy.mock.calls[0][0].spaces).toBe('2');
		expect(postSpy.mock.calls[0][1].spaces).toBe('all');
		expect(reloadSpy).toHaveBeenCalled();
	});

	it('cancel: on success, replaces status pill + removes the cancel link', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'Weather' });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		expect(window.$('.ffc-booking-status-active').length).toBe(0);
		expect(window.$('.ffc-booking-status-cancelled').text()).toBe('Cancelled');
		expect(window.$('.ffc-cancel-booking').length).toBe(0);
		// View, the button before Cancel, stays (#2486).
		expect(window.$('.ffc-view-booking').length).toBe(1);
	});

	it('cancel: on success, the attendance button leaves with it', async () => {
		mountBookings();
		window.$('.ffc-cancel-booking').before('<a class="ffc-btn ffc-attendance-link" href="#attendance">Attendance</a>');
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'Weather' });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		expect(window.$('.ffc-attendance-link').length).toBe(0);
		expect(window.$('.ffc-view-booking').length).toBe(1);
	});

	it('cancel: on success, says it above the list', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'Weather' });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		const $notice = window.$('#ffc-bookings-status .ffc-notice');
		expect($notice.hasClass('ffc-notice-success')).toBe(true);
		expect($notice.attr('role')).toBe('status');
	});

	it('cancel: on response.success=false shows the server message as an alert notice', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'R' });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Already cancelled' } } }));
		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		const $notice = window.$('#ffc-bookings-status .ffc-notice');
		expect($notice.hasClass('ffc-notice-danger')).toBe(true);
		expect($notice.attr('role')).toBe('alert');
		expect($notice.text()).toContain('Already cancelled');
		// Cancel still present, enabled and no longer busy.
		expect(window.$('.ffc-cancel-booking').length).toBe(1);
		expect(window.$('.ffc-cancel-booking').prop('disabled')).toBe(false);
		expect(window.$('.ffc-cancel-booking').hasClass('ffc-btn-loading')).toBe(false);
		expect(window.$('.ffc-cancel-booking').attr('style')).toBeUndefined();
	});

	it('cancel: on network error, shows the generic error', async () => {
		mountBookings();
		await reload();
		vi.spyOn(window.FFC, 'confirmRangeCancel').mockResolvedValue({ choice: 'this', reason: 'R' });
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-cancel-booking').trigger('click');
		await flush();

		expect(window.$('#ffc-bookings-status .ffc-notice').text()).toContain('Error');
	});
});

// ----------------------------------------------------------------------
// initCalendarPermissions
// ----------------------------------------------------------------------

describe('audience-admin — calendar permissions', () => {
	function mountPermissions() {
		document.body.innerHTML = `
			<table id="ffc-permissions-table" data-schedule-id="42">
				<tbody>
					<tr id="ffc-no-permissions-row"><td><em>No users yet</em></td></tr>
				</tbody>
			</table>
			<input id="ffc-user-search">
			<input type="hidden" id="ffc-selected-user-id">
			<div id="ffc-user-search-results"></div>
			<button id="ffc-add-user-btn" disabled>Add</button>
		`;
	}

	it('user search: debounces 300 ms then renders results', async () => {
		mountPermissions();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [{ id: 5, name: 'Alice', email: 'a@x' }] } }));

		window.$('#ffc-user-search').val('alice').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		// jsdom has no layout — :visible always false. Assert directly
		// on the inline display style (jQuery `.show()` sets it).
		expect(window.$('#ffc-user-search-results').css('display')).not.toBe('none');
		expect(window.$('.ffc-user-result').length).toBe(1);
	});

	it('user search: renders the no-users-found message for an empty response', async () => {
		mountPermissions();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [] } }));

		window.$('#ffc-user-search').val('xx').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#ffc-user-search-results').text()).toContain('No users');
	});

	it('selecting a user enables the add button', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-user-search-results').html(
			'<div class="ffc-user-result" data-id="9" data-name="Alice"></div>',
		);

		window.$('#ffc-user-search-results .ffc-user-result').trigger('click');
		await flush();

		expect(window.$('#ffc-selected-user-id').val()).toBe('9');
		expect(window.$('#ffc-add-user-btn').prop('disabled')).toBe(false);
	});

	it('add: on success appends the row HTML returned by the server', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-selected-user-id').val('9');
		window.$('#ffc-add-user-btn').prop('disabled', false);
		// Simulate the JS state that pairs with the input.
		window.$('#ffc-user-search-results').html(
			'<div class="ffc-user-result" data-id="9" data-name="Alice"></div>',
		);
		window.$('.ffc-user-result').trigger('click');
		await flush();

		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { html: '<tr data-user-id="9"><td>Alice</td></tr>' } } }));

		window.$('#ffc-add-user-btn').trigger('click');
		await flush();

		expect(window.$('#ffc-permissions-table tbody tr[data-user-id="9"]').length).toBe(1);
		expect(window.$('#ffc-no-permissions-row').length).toBe(0);
		expect(window.$('#ffc-user-search').val()).toBe('');
	});

	it('toggle permission: posts the schedule + user + perm + value', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-permissions-table tbody').append(
			'<tr data-user-id="9"><td><input type="checkbox" class="ffc-perm-toggle" data-perm="manage" checked></td></tr>',
		);
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => ({}));

		window.$('.ffc-perm-toggle').trigger('change');
		await flush();

		expect(postSpy).toHaveBeenCalled();
		const payload = postSpy.mock.calls[0][1];
		expect(payload).toMatchObject({
			action: 'ffc_audience_update_user_permission',
			schedule_id: 42,
			user_id: 9,
			permission: 'manage',
			value: 1,
		});
	});

	it('remove: bails when confirm is declined', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-permissions-table tbody').append(
			'<tr data-user-id="9"><td><button class="ffc-remove-user-btn">x</button></td></tr>',
		);
		vi.spyOn(window, 'confirm').mockReturnValue(false);
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => ({}));

		window.$('.ffc-remove-user-btn').trigger('click');
		await flush();

		expect(postSpy).not.toHaveBeenCalled();
	});

	it('remove: on success removes the row, shows the no-users-yet placeholder when empty', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-no-permissions-row').remove();
		window.$('#ffc-permissions-table tbody').append(
			'<tr data-user-id="9"><td><button class="ffc-remove-user-btn">x</button></td></tr>',
		);
		const dialog = vi.spyOn(window.FFC, 'confirmDialog').mockReturnValue(Promise.resolve(true));
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-remove-user-btn').trigger('click');
		await flush();
		await flush();

		expect(dialog.mock.calls[0][0].category).toBe('danger');

		expect(window.$('#ffc-permissions-table tbody tr[data-user-id="9"]').length).toBe(0);
		expect(window.$('#ffc-no-permissions-row').length).toBe(1);
	});
});

// ----------------------------------------------------------------------
// Residual branches — error paths + guards
// ----------------------------------------------------------------------

describe('audience-admin — residual branches', () => {
	function mountSearch() {
		document.body.innerHTML = `
			<input id="user_search">
			<div id="user_results"></div>
			<div id="selected_users"></div>
			<input type="hidden" id="selected_user_ids">
		`;
	}

	function mountPermissions(scheduleId = '42') {
		document.body.innerHTML = `
			<table id="ffc-permissions-table" data-schedule-id="${scheduleId}">
				<tbody>
					<tr data-user-id="5"><td>existing</td></tr>
				</tbody>
			</table>
			<input id="ffc-user-search">
			<input type="hidden" id="ffc-selected-user-id">
			<div id="ffc-user-search-results"></div>
			<button id="ffc-add-user-btn" disabled>Add</button>
		`;
	}

	it('user search (group members): hides results on a network error', async () => {
		mountSearch();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));
		window.$('#user_results').addClass('is-active').html('<div>old</div>');

		window.$('#user_search').val('alice').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#user_results').hasClass('is-active')).toBe(false);
		expect(window.$('#user_results').html()).toBe('');
	});

	it('renders a user result even when the name is empty (escHtml falsy guard)', async () => {
		mountSearch();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [{ id: 5, name: '', email: 'a@x' }] } }));

		window.$('#user_search').val('al').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#user_results .ffc-user-result').length).toBe(1);
	});

	it('calendar permissions: bails when the table has no schedule id', async () => {
		// data-schedule-id absent → initCalendarPermissions returns early,
		// so the user-search input never wires up an AJAX call.
		mountPermissions('');
		await reload();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));
		vi.useFakeTimers();

		window.$('#ffc-user-search').val('alice').trigger('input');
		vi.advanceTimersByTime(400);
		expect(postSpy).not.toHaveBeenCalled();
	});

	it('calendar permissions search: under 2 chars hides the results', async () => {
		mountPermissions();
		await reload();
		window.$('#ffc-user-search-results').show().html('<div>x</div>');

		window.$('#ffc-user-search').val('a').trigger('input');
		await flush();

		expect(window.$('#ffc-user-search-results').css('display')).toBe('none');
	});

	it('calendar permissions search: marks already-added users disabled', async () => {
		mountPermissions();
		await reload();
		vi.useFakeTimers();
		// User 5 already has a row → rendered as disabled with the
		// "already added" note; user 6 is selectable.
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: [
			{ id: 5, name: 'Existing', email: 'e@x' },
			{ id: 6, name: 'New', email: 'n@x' },
		] } }));

		window.$('#ffc-user-search').val('ex').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#ffc-user-search-results .ffc-user-exists').length).toBe(1);
		expect(window.$('#ffc-user-search-results').text()).toContain('already added');
		expect(window.$('#ffc-user-search-results .ffc-user-result').length).toBe(2);
	});

	it('calendar permissions search: hides results on a network error', async () => {
		mountPermissions();
		await reload();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ fail: true }));
		window.$('#ffc-user-search-results').show().html('<div>x</div>');

		window.$('#ffc-user-search').val('alice').trigger('input');
		vi.advanceTimersByTime(300);
		await flush();

		expect(window.$('#ffc-user-search-results').css('display')).toBe('none');
	});

	it('add user: says the error on the screen and re-enables on a failed add', async () => {
		mountPermissions();
		await reload();
		// Select user 6 first so selectedUserId is set.
		window.$('#ffc-user-search-results').html('<div class="ffc-user-result" data-id="6" data-name="New"></div>');
		window.$('#ffc-user-search-results .ffc-user-result').trigger('click');
		await flush();

		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Cannot add' } } }));
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		window.$('#ffc-add-user-btn').trigger('click');
		await flush();

		expect(alertSpy).not.toHaveBeenCalled();
		expect(document.getElementById('ffc-admin-status').textContent).toContain('Cannot add');
		expect(window.$('#ffc-add-user-btn').prop('disabled')).toBe(false);
	});

	it('add user: no-ops when no user is selected', async () => {
		mountPermissions();
		await reload();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		// selectedUserId stays 0 → the handler returns before posting.
		window.$('#ffc-add-user-btn').prop('disabled', false).trigger('click');
		await flush();

		expect(postSpy).not.toHaveBeenCalled();
	});
});

// ----------------------------------------------------------------------
// Batched CSV export (#772) — the bookings-page Export button
// ----------------------------------------------------------------------

describe('audience-admin — bookings CSV export', () => {
	afterEach(() => {
		if (window.FFC) { delete window.FFC.BatchedExport; }
	});

	it('drives window.FFC.BatchedExport.run with type + current filters + job nonce', async () => {
		const runSpy = vi.fn();
		window.FFC = window.FFC || {};
		window.FFC.BatchedExport = { run: runSpy };
		// Regression guard: the DOM here has NO #ffc-permissions-table, exactly
		// like the real bookings list. Clear delegated click handlers leaked from
		// earlier reload()s first, so this asserts THIS load registers the export
		// handler — which fails if it lives behind initCalendarPermissions'
		// early-return instead of its own initBookingsExport method.
		window.$(document).off('click');
		document.body.innerHTML = `
			<button type="button" id="ffc-bookings-export-btn"
				data-schedule_id="4" data-environment_id="3" data-status="active"
				data-date_from="2026-05-01" data-date_to="2026-05-31"
				data-audience_id="12" data-s="sync">Export CSV</button>
			<span id="ffc-bookings-export-progress" style="display:none;"></span>
		`;
		await reload();

		window.$('#ffc-bookings-export-btn').trigger('click');

		expect(runSpy).toHaveBeenCalled();
		const arg = runSpy.mock.calls[0][0];
		expect(arg.type).toBe('audience_bookings');
		expect(arg.ajaxUrl).toBe('/wp-admin/admin-ajax.php');
		expect(arg.nonce).toBe('export-nonce');
		expect(arg.startData).toEqual({
			schedule_id: 4,
			environment_id: 3,
			status: 'active',
			date_from: '2026-05-01',
			date_to: '2026-05-31',
			// The list's audience filter and search ride along too (#2243).
			audience_id: 12,
			s: 'sync',
		});
		// Progress is now driven by the shared overlay (#786): the caller passes
		// overlay:true + the button, not per-call callbacks.
		expect(arg.overlay).toBe(true);
		expect(arg.button).toBeTruthy();
	});

	it('is a no-op when the batched-export driver is unavailable', async () => {
		document.body.innerHTML = '<button type="button" id="ffc-bookings-export-btn">Export CSV</button>';
		await reload();
		expect(() => window.$('#ffc-bookings-export-btn').trigger('click')).not.toThrow();
	});
});

// ----------------------------------------------------------------------
// bindEvents — "Keep at least one group" depends on "Visible to members
// only" (#1918)
// ----------------------------------------------------------------------

describe('audience-admin — keep-at-least-one follows members-only', () => {
	function form(membersOnly, keep) {
		document.body.innerHTML = `
			<form>
				<input type="checkbox" id="audience_members_only" ${membersOnly ? 'checked' : ''}>
				<input type="checkbox" id="audience_require_membership" ${keep ? 'checked' : ''} ${membersOnly ? '' : 'disabled'}>
			</form>
		`;
	}

	it('enables the second toggle when members-only turns on', async () => {
		form(false, false);
		await reload();

		window.$('#audience_members_only').prop('checked', true).trigger('change');
		expect(window.$('#audience_require_membership').prop('disabled')).toBe(false);
		expect(window.$('#audience_require_membership').prop('checked')).toBe(false);
	});

	it('disables and clears the second toggle when members-only turns off', async () => {
		form(true, true);
		await reload();

		window.$('#audience_members_only').prop('checked', false).trigger('change');
		expect(window.$('#audience_require_membership').prop('disabled')).toBe(true);
		expect(window.$('#audience_require_membership').prop('checked')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// bindHolidayEdit — a holiday row edited in place (#2212)
// ----------------------------------------------------------------------

describe('audience-admin — holiday edit row', () => {
	function rows() {
		document.body.innerHTML = `
			<table><tbody>
				<tr data-ffc-holiday-view="global-0">
					<td>25/12/2026</td>
					<td><button type="button" data-ffc-holiday-edit-open="global-0">Edit</button></td>
				</tr>
				<tr class="ffc-holiday-edit-row" data-ffc-holiday-edit="global-0" hidden>
					<td colspan="4"><form>
						<input type="date" name="holiday_edit_date" value="2026-12-25">
						<input type="text" name="holiday_edit_description" value="Christmas">
						<button type="button" data-ffc-holiday-cancel="global-0">Cancel</button>
					</form></td>
				</tr>
				<tr data-ffc-holiday-view="global-1"><td>01/01/2027</td></tr>
			</tbody></table>
		`;
	}
	const $ = (sel) => window.$(sel);

	it('Edit swaps the row for its edit row and focuses the date', async () => {
		rows();
		await reload();

		$('[data-ffc-holiday-edit-open="global-0"]').trigger('click');

		expect($('[data-ffc-holiday-view="global-0"]').prop('hidden')).toBe(true);
		expect($('[data-ffc-holiday-edit="global-0"]').prop('hidden')).toBe(false);
		expect($('[data-ffc-holiday-view="global-1"]').prop('hidden')).toBe(false);
		expect(document.activeElement).toBe($('input[name="holiday_edit_date"]')[0]);
	});

	it('Cancel puts the stored values back and shows the row again', async () => {
		rows();
		await reload();

		$('[data-ffc-holiday-edit-open="global-0"]').trigger('click');
		$('input[name="holiday_edit_description"]').val('Changed');
		$('[data-ffc-holiday-cancel="global-0"]').trigger('click');

		expect($('input[name="holiday_edit_description"]').val()).toBe('Christmas');
		expect($('[data-ffc-holiday-edit="global-0"]').prop('hidden')).toBe(true);
		expect($('[data-ffc-holiday-view="global-0"]').prop('hidden')).toBe(false);
		expect(document.activeElement).toBe($('[data-ffc-holiday-edit-open="global-0"]')[0]);
	});

	it('Escape inside the edit row cancels it', async () => {
		rows();
		await reload();

		$('[data-ffc-holiday-edit-open="global-0"]').trigger('click');
		$('input[name="holiday_edit_date"]').val('2026-12-24');
		$('input[name="holiday_edit_date"]').trigger(window.$.Event('keydown', { key: 'Escape' }));

		expect($('input[name="holiday_edit_date"]').val()).toBe('2026-12-25');
		expect($('[data-ffc-holiday-edit="global-0"]').prop('hidden')).toBe(true);
	});
});

// ----------------------------------------------------------------------
// Bulk cancel on the bookings list (#2243)
// ----------------------------------------------------------------------

describe('audience-admin — bulk cancel', () => {
	function mountList() {
		document.body.innerHTML = `
			<div id="ffc-bookings-status" aria-live="polite"></div>
			<button type="button" id="ffc-bookings-bulk-cancel" disabled>Cancel selected</button>
			<input type="checkbox" id="ffc-bookings-select-all">
			<table>
				<tr data-id="11"><td><input type="checkbox" class="ffc-bookings-select" value="11"></td>
					<td><span class="ffc-booking-status-active">Active</span></td>
					<td><a class="ffc-attendance-link" href="#a">Attendance</a><button type="button" class="ffc-cancel-booking">Cancel</button></td></tr>
				<tr data-id="12"><td><input type="checkbox" class="ffc-bookings-select" value="12"></td>
					<td><span class="ffc-booking-status-active">Active</span></td>
					<td><button type="button" class="ffc-cancel-booking">Cancel</button></td></tr>
			</table>
		`;
	}

	it('enables the button once a booking is ticked, and select-all ticks every row', async () => {
		mountList();
		await reload();
		const $ = window.$;

		expect($('#ffc-bookings-bulk-cancel').prop('disabled')).toBe(true);
		$('.ffc-bookings-select').first().prop('checked', true).trigger('change');
		expect($('#ffc-bookings-bulk-cancel').prop('disabled')).toBe(false);

		$('#ffc-bookings-select-all').prop('checked', true).trigger('change');
		expect($('.ffc-bookings-select:checked').length).toBe(2);
	});

	it('asks for a reason in the warning and sends the ticked ids with it', async () => {
		mountList();
		window.ffcAudienceAdmin.strings.bulkCancelSentence = '%d bookings will be cancelled.';
		await reload();
		const $ = window.$;
		const confirm = vi.spyOn(window.FFC, 'overrideConfirm').mockResolvedValue('Building closed');
		const request = vi.spyOn(window.FFC, 'request').mockReturnValue(new Promise(() => {}));

		$('#ffc-bookings-select-all').prop('checked', true).trigger('change');
		$('#ffc-bookings-bulk-cancel').trigger('click');
		await flush();

		const opts = confirm.mock.calls[0][0];
		expect(opts.reasons).toEqual(['2 bookings will be cancelled.']);
		expect(opts.agreeCategory).toBe('danger');
		expect(opts.reasonField.label).toBe('Cancel Reason');
		expect(request.mock.calls[0][0]).toBe('ffc_audience_cancel_bookings');
		expect(request.mock.calls[0][1]).toEqual({ booking_ids: ['11', '12'], reason: 'Building closed' });
	});

	it('updates the rows the server cancelled in place and says how many, with no reload (#2534)', async () => {
		mountList();
		await reload();
		const $ = window.$;
		vi.spyOn(window.FFC, 'overrideConfirm').mockResolvedValue('Building closed');
		vi.spyOn(window.FFC, 'request').mockResolvedValue({ cancelled: [11], message: '1 of 2 bookings cancelled.' });
		const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});

		$('#ffc-bookings-select-all').prop('checked', true).trigger('change');
		$('#ffc-bookings-bulk-cancel').trigger('click');
		await flush();

		const $done = $('tr[data-id="11"]');
		const $kept = $('tr[data-id="12"]');
		expect($done.find('.ffc-booking-status-cancelled').length).toBe(1);
		expect($done.find('.ffc-cancel-booking, .ffc-attendance-link, .ffc-bookings-select').length).toBe(0);
		expect($kept.find('.ffc-booking-status-active').length).toBe(1);
		expect($kept.find('.ffc-bookings-select').length).toBe(1);
		expect($('#ffc-bookings-status .ffc-notice').text()).toContain('1 of 2 bookings cancelled.');
		expect($('#ffc-bookings-select-all').prop('checked')).toBe(false);
		expect($('#ffc-bookings-bulk-cancel').hasClass('ffc-btn-loading')).toBe(false);
		expect(alertSpy).not.toHaveBeenCalled();
	});

	it('shows a refused bulk cancel as an alert notice and leaves the rows', async () => {
		mountList();
		await reload();
		const $ = window.$;
		vi.spyOn(window.FFC, 'overrideConfirm').mockResolvedValue('Building closed');
		vi.spyOn(window.FFC, 'request').mockRejectedValue({ fromServer: true, message: 'Write the reason for the cancellation.' });

		$('#ffc-bookings-select-all').prop('checked', true).trigger('change');
		$('#ffc-bookings-bulk-cancel').trigger('click');
		await flush();

		const $notice = $('#ffc-bookings-status .ffc-notice');
		expect($notice.attr('role')).toBe('alert');
		expect($notice.text()).toContain('Write the reason for the cancellation.');
		expect($('.ffc-booking-status-active').length).toBe(2);
	});

	it('sends nothing when the warning is dismissed', async () => {
		mountList();
		await reload();
		const $ = window.$;
		vi.spyOn(window.FFC, 'overrideConfirm').mockResolvedValue(false);
		const request = vi.spyOn(window.FFC, 'request');

		$('.ffc-bookings-select').first().prop('checked', true).trigger('change');
		$('#ffc-bookings-bulk-cancel').trigger('click');
		await flush();

		expect(request).not.toHaveBeenCalled();
	});
});
