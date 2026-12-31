// The cancel confirmation of a booking (FFC.confirmRangeCancel): a range is
// cancelled whole, so the dialog names every day it covers; a single day names
// its one date. The confirm is the danger button and waits out the countdown
// shared with the override warning, so a person cannot confirm unread.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

const strings = {
	title: 'Cancel this booking?',
	intro: 'Read before you confirm:',
	agree: 'Cancel booking',
	agreeIn: 'Cancel booking (%d)',
	cancel: 'Keep booking',
	countdownStart: 'You can confirm in %d seconds.',
	countdownEnd: 'You can confirm now.',
	single: 'This cancels the booking on %s.',
	range: 'This booking covers %1$d days (%2$s). Cancelling it cancels every one of them.',
	seconds: 5,
};

beforeAll(() => {
	window.ffcAjax = { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'n', strings: {} };
	loadScript('assets/js/ffc-core.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
	vi.useFakeTimers();
});

afterEach(() => {
	vi.useRealTimers();
	vi.restoreAllMocks();
});

function dialog() {
	return document.querySelector('.ffc-override-dialog');
}

describe('FFC.confirmRangeCancel — what the dialog says', () => {
	it('names every day of a range with the count and the dates', () => {
		window.FFC.confirmRangeCancel({ count: 3, label: '01/04 – 03/04', strings });
		const items = Array.from(dialog().querySelectorAll('.ffc-override-reasons li')).map((li) => li.textContent);
		expect(items).toEqual(['This booking covers 3 days (01/04 – 03/04). Cancelling it cancels every one of them.']);
	});

	it('names only the date of a single-day booking', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '01/04', strings });
		const items = Array.from(dialog().querySelectorAll('.ffc-override-reasons li')).map((li) => li.textContent);
		expect(items).toEqual(['This cancels the booking on 01/04.']);
	});

	it('reads a count given as a string from a data attribute', () => {
		window.FFC.confirmRangeCancel({ count: '2', label: '01/04 – 02/04', strings });
		expect(dialog().querySelector('.ffc-override-reasons li').textContent).toContain('covers 2 days');
	});
});

describe('FFC.confirmRangeCancel — the countdown', () => {
	it('keeps the danger confirm disabled until the countdown ends', () => {
		window.FFC.confirmRangeCancel({ count: 2, label: 'x', strings });
		const agree = dialog().querySelector('[data-ffc-override="agree"]');
		expect(agree.disabled).toBe(true);
		vi.advanceTimersByTime(4000);
		expect(agree.disabled).toBe(true);
		vi.advanceTimersByTime(1000);
		expect(agree.disabled).toBe(false);
	});

	it('uses the danger category for the confirm, not the override primary', () => {
		window.FFC.confirmRangeCancel({ count: 2, label: 'x', strings });
		const agree = dialog().querySelector('[data-ffc-override="agree"]');
		expect(agree.className).toContain('ffc-btn-danger');
		expect(agree.className).not.toContain('ffc-btn-primary');
	});

	it('resolves true only when the confirm is pressed after the countdown', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 2, label: 'x', strings });
		vi.advanceTimersByTime(5000);
		dialog().querySelector('[data-ffc-override="agree"]').click();
		await expect(promise).resolves.toBe(true);
	});

	it('resolves false when the person keeps the booking, even before the countdown ends', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 2, label: 'x', strings });
		dialog().querySelector('[data-ffc-override="cancel"]').click();
		await expect(promise).resolves.toBe(false);
		expect(dialog()).toBeNull();
	});
});

// A date of a weekly series (#2243): the dialog asks whether the later dates
// go too, with the segmented control, and resolves with the choice.
describe('FFC.confirmRangeCancel — a date of a weekly series', () => {
	const seriesStrings = Object.assign({}, strings, {
		seriesNote: 'This date is part of a weekly series.',
		seriesLegend: 'Cancel',
		seriesThis: 'This date',
		seriesFollowing: 'This and following',
	});

	it('offers this date or this and the following, with this date chosen', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '08/04', series: true, strings: seriesStrings });
		const radios = Array.from(dialog().querySelectorAll('.ffc-override-choice input[type="radio"]'));
		expect(radios.map((r) => r.value)).toEqual(['this', 'following']);
		expect(radios[0].checked).toBe(true);
		expect(dialog().querySelector('.ffc-override-choice legend').textContent).toBe('Cancel');
		expect(dialog().textContent).toContain('This date is part of a weekly series.');
	});

	it('resolves with the choice made', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '08/04', series: true, strings: seriesStrings });
		dialog().querySelector('.ffc-override-choice input[value="following"]').click();
		vi.advanceTimersByTime(5000);
		dialog().querySelector('[data-ffc-override="agree"]').click();
		await expect(promise).resolves.toEqual({ choice: 'following', reason: '' });
	});

	it('asks nothing for a booking outside a series', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '08/04', strings: seriesStrings });
		expect(dialog().querySelector('.ffc-override-choice')).toBeNull();
	});
});

// An event in several spaces (#3348): the dialog also asks whether every
// space goes, as a second group beside the series' one.
describe('FFC.confirmRangeCancel — an event in several spaces', () => {
	const spaceStrings = Object.assign({}, strings, {
		seriesLegend: 'Cancel',
		seriesThis: 'This date',
		seriesFollowing: 'This and following',
		spacesNote: 'This event takes %d spaces.',
		spacesLegend: 'Spaces',
		spacesThis: 'Only this space',
		spacesAll: 'Every space (%d)',
	});
	const groups = () => Array.from(dialog().querySelectorAll('.ffc-override-choice'));

	it('asks about the spaces, this space chosen, beside the series question', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '08/04', series: true, spaces: '3', strings: spaceStrings });
		expect(groups().map((g) => g.querySelector('legend').textContent)).toEqual(['Cancel', 'Spaces']);
		const radios = Array.from(groups()[1].querySelectorAll('input[type="radio"]'));
		expect(radios.map((r) => r.value)).toEqual(['this', 'all']);
		expect(radios[0].checked).toBe(true);
		expect(groups()[1].textContent).toContain('Every space (3)');
		expect(dialog().textContent).toContain('This event takes 3 spaces.');
		expect(radios[0].name).not.toBe(groups()[0].querySelector('input').name);
	});

	it('resolves with both answers', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '08/04', series: true, spaces: 2, strings: spaceStrings });
		groups()[0].querySelector('input[value="following"]').click();
		groups()[1].querySelector('input[value="all"]').click();
		vi.advanceTimersByTime(5000);
		dialog().querySelector('[data-ffc-override="agree"]').click();
		await expect(promise).resolves.toEqual({ choice: 'following', choices: { scope: 'following', spaces: 'all' }, reason: '' });
	});

	it('asks about the spaces alone outside a series', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '08/04', spaces: 2, strings: spaceStrings });
		expect(groups()).toHaveLength(1);
		groups()[0].querySelector('input[value="all"]').click();
		vi.advanceTimersByTime(5000);
		dialog().querySelector('[data-ffc-override="agree"]').click();
		const answer = await promise;
		expect(answer.choices).toEqual({ spaces: 'all' });
	});

	it('asks nothing about spaces for one space', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '08/04', spaces: 1, strings: spaceStrings });
		expect(groups()).toHaveLength(0);
	});
});

// The reason is typed in the same dialog (#2534), where a prompt() used to
// follow it: one answer, `{choice, reason}`, single date or series.
describe('FFC.confirmRangeCancel — the reason asked in the dialog', () => {
	const reasonField = { label: 'Cancel Reason', min: 1 };

	function typeReason(text) {
		const field = dialog().querySelector('.ffc-override-reason textarea');
		field.value = text;
		field.dispatchEvent(new Event('input'));
		return field;
	}

	it('draws a labelled, required reason field', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '01/04', strings, reasonField });
		const field = dialog().querySelector('.ffc-override-reason textarea');
		expect(field.required).toBe(true);
		expect(dialog().querySelector('label[for="' + field.id + '"]').textContent).toBe('Cancel Reason');
	});

	it('keeps the confirm disabled until a reason is typed, after the countdown too', () => {
		window.FFC.confirmRangeCancel({ count: 1, label: '01/04', strings, reasonField });
		vi.advanceTimersByTime(5000);
		const agree = dialog().querySelector('[data-ffc-override="agree"]');
		expect(agree.disabled).toBe(true);
		typeReason('   ');
		expect(agree.disabled).toBe(true);
		typeReason('Room flooded');
		expect(agree.disabled).toBe(false);
	});

	it('resolves a single date with choice "this" and the trimmed reason', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '01/04', strings, reasonField });
		vi.advanceTimersByTime(5000);
		typeReason('  Room flooded ');
		dialog().querySelector('[data-ffc-override="agree"]').click();
		await expect(promise).resolves.toEqual({ choice: 'this', reason: 'Room flooded' });
	});

	it('resolves a series date with the choice and the reason', async () => {
		const seriesStrings = Object.assign({}, strings, { seriesLegend: 'Cancel', seriesThis: 'This date', seriesFollowing: 'This and following' });
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '08/04', series: true, strings: seriesStrings, reasonField });
		dialog().querySelector('.ffc-override-choice input[value="following"]').click();
		vi.advanceTimersByTime(5000);
		typeReason('Course ended');
		dialog().querySelector('[data-ffc-override="agree"]').click();
		await expect(promise).resolves.toEqual({ choice: 'following', reason: 'Course ended' });
	});

	it('resolves false when the person keeps the booking', async () => {
		const promise = window.FFC.confirmRangeCancel({ count: 1, label: '01/04', strings, reasonField });
		dialog().querySelector('[data-ffc-override="cancel"]').click();
		await expect(promise).resolves.toBe(false);
	});
});
