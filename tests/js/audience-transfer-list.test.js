// Shared audience picker (#1648), assets/js/ffc-audience-transfer-list.js.
// Moved out of the reregistration admin script when Date Messages needed the
// same picker; these tests moved with it.
import { describe, it, expect, vi } from 'vitest';
import { loadScript } from './helpers.js';

function flush() { return Promise.resolve().then(() => Promise.resolve()); }

async function reload() {
	loadScript('assets/js/ffc-core.js');
	loadScript('assets/js/ffc-audience-transfer-list.js');
	await new Promise((r) => setTimeout(r, 0));
}

describe('audience transfer list', () => {
	function mountTransfer(opts) {
		opts = opts || {};
		const audiences = opts.audiences || [
			{ id: 1, name: 'Group A', color: '#aaa' },
			{ id: 2, name: 'Group B', color: '#bbb' },
			{ id: 3, name: 'Group C', color: '#ccc' },
		];
		const selected = opts.selected || [];
		document.body.innerHTML = `
			<form>
				<div class="ffc-transfer-list"
					data-audiences='${JSON.stringify(audiences)}'
					data-selected='${JSON.stringify(selected)}'
					data-field-name="${opts.fieldName || 'rule[audience_ids][]'}"${opts.required === false ? '' : ' data-required="1"'}${opts.cascade === false ? ' data-cascade="0"' : ''}>
					<input type="text" class="ffc-transfer-search">
					<div class="ffc-transfer-available">
						<div class="ffc-transfer-items"></div>
					</div>
					<button type="button" class="ffc-transfer-add">→</button>
					<button type="button" class="ffc-transfer-add-all">»</button>
					<button type="button" class="ffc-transfer-remove">←</button>
					<button type="button" class="ffc-transfer-remove-all">«</button>
					<div class="ffc-transfer-selected">
						<div class="ffc-transfer-items"></div>
					</div>
					<div class="ffc-transfer-hidden-inputs"></div>
				</div>
				<div class="ffc-transfer-member-count"></div>
				<button type="submit">Save</button>
			</form>
		`;
	}

	it('initial render shows availables on the left and seeds selected hidden inputs', async () => {
		mountTransfer({ selected: [2] });
		await reload();

		const $sel = window.$('.ffc-transfer-selected .ffc-transfer-item');
		const $av = window.$('.ffc-transfer-available .ffc-transfer-item');
		expect($sel.length).toBe(1);
		expect($av.length).toBe(2);
		expect(window.$('.ffc-transfer-hidden-inputs input').length).toBe(1);
		expect(window.$('.ffc-transfer-hidden-inputs input').val()).toBe('2');
	});

	it('double-click on an available item moves it to selected', async () => {
		mountTransfer();
		await reload();
		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="1"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="1"]').length).toBe(1);
	});

	it('double-click on a selected item moves it back to available', async () => {
		mountTransfer({ selected: [1, 2] });
		await reload();
		window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="1"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="1"]').length).toBe(0);
		expect(window.$('.ffc-transfer-available .ffc-transfer-item[data-id="1"]').length).toBe(1);
	});

	it('arrow button "→" moves all highlighted availables to selected', async () => {
		mountTransfer();
		await reload();
		window.$('.ffc-transfer-available .ffc-transfer-item').addClass('ffc-transfer-highlight');
		window.$('.ffc-transfer-add').trigger('click');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(3);
	});

	it('"add all" button moves every item to selected', async () => {
		mountTransfer();
		await reload();
		window.$('.ffc-transfer-add-all').trigger('click');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(3);
	});

	it('"remove all" button clears the selected column', async () => {
		mountTransfer({ selected: [1, 2, 3] });
		await reload();
		window.$('.ffc-transfer-remove-all').trigger('click');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(0);
	});

	it('search filter narrows the available list', async () => {
		mountTransfer();
		await reload();
		window.$('.ffc-transfer-search').val('group a').trigger('input');
		await flush();
		const labels = window.$('.ffc-transfer-available .ffc-transfer-label').map((_, el) => el.textContent).get();
		expect(labels.every((l) => l.toLowerCase().includes('group a'))).toBe(true);
	});

	it('selecting a parent cascades its children into the selected column', async () => {
		mountTransfer({
			audiences: [
				{ id: 10, name: 'Parent', color: '#000', children: [11, 12] },
				{ id: 11, name: 'Child 1', color: '#111', parent: 10 },
				{ id: 12, name: 'Child 2', color: '#222', parent: 10 },
			],
		});
		await reload();
		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="10"]').trigger('dblclick');
		await flush();
		// Parent + both children land in selected.
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(3);
	});

	it('removing a selected parent cascades its children back to available', async () => {
		mountTransfer({
			audiences: [
				{ id: 10, name: 'Parent', color: '#000', children: [11, 12] },
				{ id: 11, name: 'Child 1', color: '#111', parent: 10 },
				{ id: 12, name: 'Child 2', color: '#222', parent: 10 },
			],
			selected: [10, 11, 12],
		});
		await reload();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(3);

		// Double-click the parent in the selected column → removeAudience(10)
		// also splices its children (11, 12) out of selectedIds.
		window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="10"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(0);
		expect(window.$('.ffc-transfer-available .ffc-transfer-item').length).toBe(3);
	});

	it('without the cascade each audience moves alone (#3118)', async () => {
		mountTransfer({
			audiences: [
				{ id: 10, name: 'Parent', color: '#000', children: [11] },
				{ id: 11, name: 'Child', color: '#111', parent: 10 },
			],
			selected: [11],
			required: false,
			cascade: false,
		});
		await reload();

		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="10"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-hidden-inputs input').map((i, el) => el.value).get()).toEqual(['10', '11']);

		// Leaving the parent keeps the child membership.
		window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="10"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-hidden-inputs input').map((i, el) => el.value).get()).toEqual(['11']);
	});

	it('arrow button "←" moves all highlighted selected items back to available', async () => {
		mountTransfer({ selected: [1, 2, 3] });
		await reload();
		window.$('.ffc-transfer-selected .ffc-transfer-item').addClass('ffc-transfer-highlight');
		window.$('.ffc-transfer-remove').trigger('click');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(0);
		expect(window.$('.ffc-transfer-available .ffc-transfer-item').length).toBe(3);
	});

	it('"←" tolerates a child already removed via its parent cascade', async () => {
		// Parent + children all selected and highlighted. Removing the parent
		// cascade-removes the children; the subsequent removeAudience(child)
		// then finds idx === -1 and short-circuits.
		mountTransfer({
			audiences: [
				{ id: 10, name: 'Parent', color: '#000', children: [11, 12] },
				{ id: 11, name: 'Child 1', color: '#111', parent: 10 },
				{ id: 12, name: 'Child 2', color: '#222', parent: 10 },
			],
			selected: [10, 11, 12],
		});
		await reload();
		window.$('.ffc-transfer-selected .ffc-transfer-item').addClass('ffc-transfer-highlight');
		window.$('.ffc-transfer-remove').trigger('click');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(0);
		expect(window.$('.ffc-transfer-available .ffc-transfer-item').length).toBe(3);
	});

	it('form submit with no selection prevents default and shows a field message', async () => {
		mountTransfer();
		window.$('.ffc-transfer-list').attr('data-required-message', 'Select at least one audience.');
		await reload();
		const ev = window.$.Event('submit');
		window.$('form').trigger(ev);
		await flush();
		expect(ev.isDefaultPrevented()).toBe(true);
		// The field-message standard (#1844): the selected column takes the
		// invalid state, the message goes after the picker and is announced.
		const $column = window.$('.ffc-transfer-selected');
		expect($column.hasClass('is-invalid')).toBe(true);
		expect($column.attr('aria-invalid')).toBe('true');
		const $msg = window.$('.ffc-transfer-list').next('.ffc-field-message');
		expect($msg.text()).toBe('Select at least one audience.');
		expect($msg.attr('role')).toBe('alert');
		expect($column.attr('aria-describedby')).toBe($msg.attr('id'));
	});

	it('keeps the message until a choice is made, then clears it', async () => {
		mountTransfer();
		await reload();
		window.$('form').trigger(window.$.Event('submit'));
		expect(window.$('.ffc-field-message').length).toBe(1);
		window.$('.ffc-transfer-add-all').trigger('click');
		await flush();
		expect(window.$('.ffc-field-message').length).toBe(0);
		expect(window.$('.ffc-transfer-selected').hasClass('is-invalid')).toBe(false);
	});

	it('clicking a transfer-item toggles the highlight class', async () => {
		mountTransfer();
		await reload();
		const $first = window.$('.ffc-transfer-available .ffc-transfer-item').first();
		$first.trigger('click');
		await flush();
		expect($first.hasClass('ffc-transfer-highlight')).toBe(true);
		$first.trigger('click');
		await flush();
		expect($first.hasClass('ffc-transfer-highlight')).toBe(false);
	});
	it('posts the hidden inputs under the field name the caller gave', async () => {
		mountTransfer({ selected: [1, 3], fieldName: 'rereg_audience_ids[]' });
		await reload();
		const names = window.$('.ffc-transfer-hidden-inputs input').map((_, el) => el.name).get();
		expect(names).toEqual(['rereg_audience_ids[]', 'rereg_audience_ids[]']);
	});

	it('lets an optional picker submit with nothing chosen', async () => {
		mountTransfer({ required: false });
		await reload();
		const ev = window.$.Event('submit');
		window.$('form').trigger(ev);
		expect(ev.isDefaultPrevented()).toBe(false);
	});

	it('cascades a whole subtree, grandchildren included, and indents by depth', async () => {
		mountTransfer({
			audiences: [
				{ id: 10, name: 'Root', color: '#000', parent: 0, depth: 0, children: [11] },
				{ id: 11, name: 'Child', color: '#111', parent: 10, depth: 1, children: [12] },
				{ id: 12, name: 'Grandchild', color: '#222', parent: 11, depth: 2, children: [] },
			],
		});
		await reload();
		expect(window.$('.ffc-transfer-available .ffc-transfer-item[data-id="12"]').hasClass('ffc-transfer-grandchild')).toBe(true);
		expect(window.$('.ffc-transfer-available .ffc-transfer-item[data-id="12"] .ffc-transfer-label').text()).toBe('— — Grandchild');

		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="10"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(3);

		window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="11"]').trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').map((_, el) => el.getAttribute('data-id')).get()).toEqual(['10']);
	});

	it('announces every change with the chosen ids', async () => {
		mountTransfer();
		const seen = [];
		window.$(document).on('ffc:transfer-list-change.test', '.ffc-transfer-list', (e, ids) => { seen.push(ids); });
		await reload();
		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="2"]').trigger('dblclick');
		await flush();
		window.$(document).off('.test');
		expect(seen[0]).toEqual([]);
		expect(seen[seen.length - 1]).toEqual([2]);
	});

	it('shows how many people each audience reaches, in both columns', async () => {
		mountTransfer({
			audiences: [
				{ id: 1, name: 'Group A', color: '#aaa', members: 12 },
				{ id: 2, name: 'Group B', color: '#bbb', members: 0 },
				{ id: 3, name: 'Group C', color: '#ccc' },
			],
			selected: [1],
		});
		await reload();

		expect(window.$('.ffc-transfer-selected [data-id="1"] .ffc-transfer-count').text()).toBe('(12)');
		expect(window.$('.ffc-transfer-available [data-id="2"] .ffc-transfer-count').text()).toBe('(0)');
		expect(window.$('[data-id="3"] .ffc-transfer-count').length).toBe(0);
		// The filter still matches the name alone.
		window.$('.ffc-transfer-search').val('12').trigger('input');
		expect(window.$('.ffc-transfer-available .ffc-transfer-item').length).toBe(0);
	});

	it('ignores malformed data attributes', async () => {
		document.body.innerHTML = '<form><div class="ffc-transfer-list" data-audiences="{oops" data-selected="nope"><div class="ffc-transfer-available"><div class="ffc-transfer-items"></div></div><div class="ffc-transfer-selected"><div class="ffc-transfer-items"></div></div><div class="ffc-transfer-hidden-inputs"></div></div></form>';
		await reload();
		expect(window.$('.ffc-transfer-item').length).toBe(0);
	});

	it('initialises a picker inserted later through initAll', async () => {
		document.body.innerHTML = '';
		await reload();
		mountTransfer({ selected: [1] });
		window.FFC.AudienceTransferList.initAll(document);
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item').length).toBe(1);
	});

	it('a locked audience is shown as context and never chosen (#3209)', async () => {
		mountTransfer({
			required: false,
			cascade: false,
			audiences: [
				{ id: 1, name: 'School', color: '#aaa', locked: true, children: [2] },
				{ id: 2, name: 'Grade 5', color: '#bbb', parent: 1, depth: 1, children: [] },
				{ id: 3, name: 'Staff', color: '#ccc', locked: true, children: [] },
			],
		});
		await reload();

		const $locked = window.$('.ffc-transfer-available .ffc-transfer-item[data-id="1"]');
		expect($locked.hasClass('is-locked')).toBe(true);
		expect($locked.attr('aria-disabled')).toBe('true');

		$locked.trigger('click');
		expect($locked.hasClass('ffc-transfer-highlight')).toBe(false);
		$locked.trigger('dblclick');
		await flush();
		expect(window.$('.ffc-transfer-selected .ffc-transfer-item[data-id="1"]').length).toBe(0);

		window.$('.ffc-transfer-add-all').trigger('click');
		await flush();
		const posted = window.$('.ffc-transfer-hidden-inputs input').map(function () { return this.value; }).get();
		expect(posted).toEqual(['2']);
	});

	it('a cascade skips the locked audiences under the one chosen', async () => {
		mountTransfer({
			required: false,
			audiences: [
				{ id: 1, name: 'School', color: '#aaa', children: [2, 3] },
				{ id: 2, name: 'Open', color: '#bbb', parent: 1, depth: 1, children: [] },
				{ id: 3, name: 'Closed', color: '#ccc', parent: 1, depth: 1, locked: true, children: [] },
			],
		});
		await reload();
		window.$('.ffc-transfer-available .ffc-transfer-item[data-id="1"]').trigger('dblclick');
		await flush();
		const posted = window.$('.ffc-transfer-hidden-inputs input').map(function () { return this.value; }).get();
		expect(posted).toEqual(['1', '2']);
	});
});
