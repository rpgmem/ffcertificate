// A read-only field marked data-ffc-select-on-click selects its value on
// click, from one delegated listener in ffc-core (#2996), which replaced
// the inline onclick="this.select();" the shortcode and share-link fields
// printed.
import { describe, it, expect, afterEach } from 'vitest';
import { loadScript } from './helpers.js';

loadScript('assets/js/ffc-core.js');

afterEach(() => {
	document.body.innerHTML = '';
});

describe('data-ffc-select-on-click', () => {
	it('selects the whole value of a marked field', () => {
		document.body.innerHTML = '<input type="text" readonly data-ffc-select-on-click value="[ffc_form id=&quot;12&quot;]">';
		const input = document.querySelector('input');

		input.click();

		expect(input.selectionStart).toBe(0);
		expect(input.selectionEnd).toBe(input.value.length);
	});

	it('leaves an unmarked field alone', () => {
		document.body.innerHTML = '<input type="text" readonly value="abc">';
		const input = document.querySelector('input');
		input.setSelectionRange(1, 1);

		input.click();

		expect(input.selectionStart).toBe(1);
		expect(input.selectionEnd).toBe(1);
	});
});
