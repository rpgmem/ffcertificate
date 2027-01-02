// Coverage for the profile-completion screen's glue
// (`assets/js/ffc-profile-completion.js`, #3384): the fields it draws take
// the shared masks, so a CPF or an RF is shaped and capped as it is typed.
import { describe, it, expect, beforeAll, beforeEach } from 'vitest';
import { loadScript } from './helpers.js';

beforeAll(() => {
	if (!window.FFC || !window.FFC.setRequiredWithin) { loadScript('assets/js/ffc-core.js'); }
	if (!window.FFC.Fields) { loadScript('assets/js/ffc-field-behaviours.js'); }
	loadScript('assets/js/ffc-profile-completion.js');
});

beforeEach(() => {
	document.body.innerHTML = '';
});

function type($input, value) {
	$input.val(value).trigger('input');
	return $input.val();
}

describe('FFC.ProfileCompletion', () => {
	it('masks the CPF and the RF the screen draws, and caps their length', () => {
		document.body.innerHTML = '<form class="ffc-profile-completion-form">'
			+ '<input id="cpf" data-mask="cpf"><input id="rf" data-mask="rf"><input id="unit">'
			+ '</form><input id="outside" data-mask="cpf">';
		window.FFC.ProfileCompletion.init();

		expect(type(window.$('#cpf'), '80844792020123')).toBe('808.447.920-20');
		expect(type(window.$('#rf'), '80263351234')).toBe('802.633-5');
		expect(type(window.$('#unit'), 'EMEF 12345')).toBe('EMEF 12345');
		expect(type(window.$('#outside'), '80844792020'), 'only the screen\'s form is wired').toBe('80844792020');
	});

	it('does nothing on a page without the form', () => {
		document.body.innerHTML = '<input id="cpf" data-mask="cpf">';
		expect(() => window.FFC.ProfileCompletion.init()).not.toThrow();
		expect(type(window.$('#cpf'), '80844792020')).toBe('80844792020');
	});
});
