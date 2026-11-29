// Tests for the joinable-groups sub-panel
// (assets/js/ffc-user-dashboard-audience-join.js).
//
// Not a full panel — exposes only `FFC.Dashboard.audienceJoin.load()`,
// which fetches via AJAX and renders into `#ffc-audience-join-section`.
// We mock `$.ajax` to feed deterministic responses and assert against
// the rendered DOM.
//
// Sprint B of #168.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { installDashboardFixtures, loadDashboardCore, loadPanel, flushPromises } from './dashboard-fixtures.js';

beforeAll(() => {
	installDashboardFixtures();
	Object.assign(window.ffcDashboard.strings, {
		joinGroups: 'Join Groups',
		joinGroupsDesc: 'Select up to {max} groups.',
		joinGroup: 'Join',
		leaveGroup: 'Leave',
	});
	window.ffcDashboard.restUrl = 'https://x.test/wp-json/ffc/v1/';
	window.ffcDashboard.nonce = 'test-nonce';

	// Inject the section the load() target writes into.
	document.getElementById('ffc-dashboard').insertAdjacentHTML(
		'beforeend',
		'<div id="ffc-audience-join-section"></div>'
	);

	loadDashboardCore();
	loadPanel('audience-join');
});

beforeEach(() => {
	document.getElementById('ffc-audience-join-section').innerHTML = '';
});

afterEach(() => {
	vi.restoreAllMocks();
});

function mockAjaxSuccess(data) {
	return vi.spyOn(window.$, 'ajax').mockImplementation((opts) => {
		if (opts.success) opts.success(data);
		return {};
	});
}

const audienceJoin = () => window.FFC.Dashboard.audienceJoin;

describe('FFC.Dashboard.audienceJoin.load', () => {
	it('empties the section when parents array is empty', async () => {
		mockAjaxSuccess({ parents: [], max_groups: 3, joined_count: 0 });
		audienceJoin().load();
		await flushPromises();
		expect(document.querySelector('#ffc-audience-join-section').innerHTML).toBe('');
	});

	it('renders a heading + description when parents have items', async () => {
		mockAjaxSuccess({
			parents: [{ id: 1, name: 'Adults', color: '#aa0000', joinable: true, is_member: false }],
			max_groups: 5,
			joined_count: 0,
		});
		audienceJoin().load();
		await flushPromises();
		const section = document.querySelector('#ffc-audience-join-section');
		expect(section.querySelector('h3').textContent).toBe('Join Groups');
		expect(section.querySelector('.ffc-audience-limit-msg').textContent).toContain('5'); // {max} replaced
	});

	it('draws the administrator\'s text under the limit, and nothing when there is none (#2509)', async () => {
		mockAjaxSuccess({
			parents: [{ id: 1, name: 'Adults', color: '#aa0000', joinable: true, is_member: false }],
			max_groups: 5,
			joined_count: 0,
			note: '<p>Ask <a href="https://example.org/rh">HR</a>.</p>',
		});
		audienceJoin().load();
		await flushPromises();
		const note = document.querySelector('#ffc-audience-join-section .ffc-audience-join-note');
		expect(note).not.toBeNull();
		expect(note.previousElementSibling.classList.contains('ffc-audience-limit-msg')).toBe(true);
		expect(note.querySelector('a').getAttribute('href')).toBe('https://example.org/rh');

		mockAjaxSuccess({
			parents: [{ id: 1, name: 'Adults', color: '#aa0000', joinable: true, is_member: false }],
			max_groups: 5,
			joined_count: 0,
			note: '',
		});
		audienceJoin().load();
		await flushPromises();
		expect(document.querySelector('#ffc-audience-join-section .ffc-audience-join-note')).toBeNull();
	});

	it('renders a Join button on a non-member joinable group', async () => {
		mockAjaxSuccess({
			parents: [{ id: 42, name: 'Beta', color: '#00aa00', joinable: true, is_member: false }],
			max_groups: 3,
			joined_count: 0,
		});
		audienceJoin().load();
		await flushPromises();
		const btn = document.querySelector('#ffc-audience-join-section .ffc-audience-join-btn');
		expect(btn).not.toBeNull();
		expect(btn.getAttribute('data-id')).toBe('42');
		expect(btn.disabled).toBe(false);
		// Join mirrors Leave: the tonal create category with the login icon (#1918).
		expect(btn.classList.contains('ffc-btn-create')).toBe(true);
		expect(btn.classList.contains('ffc-icon-login')).toBe(true);
		expect(btn.classList.contains('ffc-icon-plus')).toBe(false);
	});

	it('renders a Leave button on a member joinable group', async () => {
		mockAjaxSuccess({
			parents: [{ id: 7, name: 'In', color: '#0000aa', joinable: true, is_member: true }],
			max_groups: 3,
			joined_count: 1,
		});
		audienceJoin().load();
		await flushPromises();
		const btn = document.querySelector('#ffc-audience-join-section .ffc-audience-leave-btn');
		expect(btn).not.toBeNull();
		expect(btn.getAttribute('data-id')).toBe('7');
		expect(btn.classList.contains('ffc-btn-danger')).toBe(true);
		expect(btn.classList.contains('ffc-icon-logout')).toBe(true);
	});

	it('disables the Join button when joined_count >= max_groups', async () => {
		mockAjaxSuccess({
			parents: [{ id: 9, name: 'Group', color: null, joinable: true, is_member: false }],
			max_groups: 1,
			joined_count: 1,
		});
		audienceJoin().load();
		await flushPromises();
		const btn = document.querySelector('#ffc-audience-join-section .ffc-audience-join-btn');
		expect(btn.disabled).toBe(true);
	});

	it('renders a header-only accordion for a non-joinable parent with children', async () => {
		mockAjaxSuccess({
			parents: [{
				id: 1, name: 'Parent', color: '#000',
				children: [
					{ id: 2, name: 'Child A', color: null, joinable: true, is_member: false },
					{ id: 3, name: 'Child B', color: null, joinable: true, is_member: true },
				],
			}],
			max_groups: 5,
			joined_count: 1,
		});
		audienceJoin().load();
		await flushPromises();
		const section = document.querySelector('#ffc-audience-join-section');
		// Non-joinable parent → header-only (no join/leave button on the parent).
		expect(section.querySelector('.ffc-audience-parent-header')).not.toBeNull();
		expect(section.querySelector('.ffc-audience-parent-header .ffc-audience-join-btn')).toBeNull();
		// One join, one leave (child A non-member, child B member).
		expect(section.querySelectorAll('.ffc-audience-join-btn').length).toBe(1);
		expect(section.querySelectorAll('.ffc-audience-leave-btn').length).toBe(1);
	});

	it('renders a node that is BOTH joinable and a parent (own button + expandable children)', async () => {
		mockAjaxSuccess({
			parents: [{
				id: 1, name: 'Parent', color: '#000', joinable: true, is_member: false,
				children: [
					{ id: 2, name: 'Child A', color: null, joinable: true, is_member: false },
				],
			}],
			max_groups: 5,
			joined_count: 0,
		});
		audienceJoin().load();
		await flushPromises();
		const section = document.querySelector('#ffc-audience-join-section');
		// The parent's own row carries a join button AND the inline toggle.
		const parentRow = section.querySelector('.ffc-audience-join-item[data-group-id="1"]');
		expect(parentRow).not.toBeNull();
		expect(parentRow.querySelector('.ffc-audience-join-btn')).not.toBeNull();
		expect(parentRow.querySelector('.ffc-audience-inline-toggle')).not.toBeNull();
		// Two join buttons total: the parent's own + the child's.
		expect(section.querySelectorAll('.ffc-audience-join-btn').length).toBe(2);
		// The child lives in the collapsed children list.
		const list = section.querySelector('.ffc-audience-parent-group > .ffc-audience-children-list');
		expect(list.querySelector('.ffc-audience-join-item[data-group-id="2"]')).not.toBeNull();
	});

	it('toggles the accordion open/closed on header click', async () => {
		// renderJoinableGroups binds the accordion handler with
		// $section.on(...) on every load(); prior tests in this file
		// already triggered load(), so the SAME section element carries
		// multiple identical delegated handlers — an even count cancels a
		// single click's net effect. Recreate the section so exactly one
		// handler is bound for this assertion.
		document.getElementById('ffc-audience-join-section').remove();
		document.getElementById('ffc-dashboard').insertAdjacentHTML(
			'beforeend',
			'<div id="ffc-audience-join-section"></div>'
		);
		mockAjaxSuccess({
			parents: [{
				id: 1, name: 'Parent', color: '#000',
				children: [
					{ id: 2, name: 'Child A', color: null, joinable: true, is_member: false },
				],
			}],
			max_groups: 5,
			joined_count: 0,
		});
		audienceJoin().load();
		await flushPromises();
		const section = document.querySelector('#ffc-audience-join-section');
		const header = section.querySelector('.ffc-audience-accordion-toggle');
		const list = section.querySelector('.ffc-audience-children-list');
		// Collapsed initially.
		expect(header.getAttribute('aria-expanded')).toBe('false');
		expect(list.classList.contains('ffc-audience-collapsed')).toBe(true);

		window.$(header).trigger('click');
		expect(header.getAttribute('aria-expanded')).toBe('true');
		expect(list.classList.contains('ffc-audience-collapsed')).toBe(false);
		expect(section.querySelector('.ffc-audience-toggle-icon').textContent).toBe('−');

		// Second click collapses again.
		window.$(header).trigger('click');
		expect(header.getAttribute('aria-expanded')).toBe('false');
		expect(list.classList.contains('ffc-audience-collapsed')).toBe(true);
		expect(section.querySelector('.ffc-audience-toggle-icon').textContent).toBe('+');
	});

	it('appends viewAsUserId to the joinable-groups request when impersonating', async () => {
		window.ffcDashboard.viewAsUserId = 33;
		const spy = vi.spyOn(window.$, 'ajax').mockImplementation(() => ({}));
		audienceJoin().load();
		await flushPromises();
		expect(spy.mock.calls[0][0].url).toContain('?viewAsUserId=33');
		delete window.ffcDashboard.viewAsUserId;
	});

	it('empties the section when AJAX errors out', async () => {
		// Pre-populate so we can prove the error branch clears it.
		document.querySelector('#ffc-audience-join-section').innerHTML = '<p>old</p>';
		vi.spyOn(window.$, 'ajax').mockImplementation((opts) => {
			if (opts.error) opts.error({});
			return {};
		});
		audienceJoin().load();
		await flushPromises();
		expect(document.querySelector('#ffc-audience-join-section').innerHTML).toBe('');
	});

	it('is a no-op when the section element is missing from the DOM', async () => {
		// Remove the section entirely.
		document.querySelector('#ffc-audience-join-section').remove();
		const ajaxSpy = vi.spyOn(window.$, 'ajax');
		audienceJoin().load();
		await flushPromises();
		expect(ajaxSpy).not.toHaveBeenCalled();
		// Re-add for subsequent tests in same file (none after).
		document.getElementById('ffc-dashboard').insertAdjacentHTML(
			'beforeend',
			'<div id="ffc-audience-join-section"></div>'
		);
	});
});
