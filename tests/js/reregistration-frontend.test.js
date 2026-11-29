// Sprint C — deep coverage for `assets/js/ffc-reregistration-frontend.js` (507 LOC).
//
// The existing `csv-and-rereg-frontend.test.js` covers the load-side
// smoke + a single open-form delegate. This file drives the full
// loadForm → initForm → handler flow:
//
//   - loadForm AJAX (success / failure / network error), panel auto-
//     creation, prepend to #ffc-user-dashboard.
//   - Input masks (cpf / phone / cep / rf / number / cin).
//   - Blur validation: required, cpf, email, phone, custom_regex.
//   - Divisão → Setor cascade (valid map, malformed JSON, no map).
//   - Acúmulo de Cargos toggle (show/hide).
//   - Dependent selects (parent/child population, malformed JSON).
//   - Working hours (add row, remove row, sync).
//   - Save draft: success / failure / network error.
//   - Submit: validation gate, AJAX success replaces form, AJAX failure
//     with server errors, network error.
//   - Cancel button slides the panel up.
import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest';
import { loadScript } from './helpers.js';

// FFC.confirmDialog() replaced window.confirm() (#2535): answer it, and read
// back what it asked, joined the way confirm() used to show it.
function answerDialogs(answer) {
	return vi.spyOn(window.FFC, 'confirmDialog').mockImplementation(() => Promise.resolve(answer));
}
const asked = (spy) => spy.mock.calls.map((c) => [].concat(c[0].message).join('\n\n'));

// FFC.request — the migration target — wraps jQuery.post() in a Promise.
// Mock $.post and return a chain whose .done / .fail callback the
// FFC.request internals invoke.
function postChain(spec) {
	const chain = { done: () => chain, fail: () => chain };
	if (spec && 'done' in spec) chain.done = (cb) => { cb(spec.done); return chain; };
	if (spec && spec.fail) chain.fail = (cb) => { cb(spec.fail === true ? undefined : spec.fail); return chain; };
	return chain;
}

// Microtask flush so .then/.catch reactions run before assertions.
function flush() { return Promise.resolve().then(() => Promise.resolve()); }


beforeAll(async () => {
	window.ffcReregistration = {
		ajaxUrl: '/wp-admin/admin-ajax.php',
		restUrl: '/wp-json/ffc/v1/',
		nonce: 'r-nonce',
		strings: {
			loading: 'Loading…',
			saving: 'Saving…',
			saveDraft: 'Save Draft',
			draftSaved: 'Draft saved.',
			draftAutoSaved: 'Draft saved automatically.',
			cancelConfirm: 'Close the form? Changes not saved yet will be lost.',
			errorSaving: 'Error saving.',
			submit: 'Send',
			submitting: 'Sending…',
			submitted: 'Submission received!',
			errorSubmitting: 'Error sending.',
			fixErrors: 'Please fix the errors below.',
			errorLoading: 'Error loading form.',
			required: 'Required.',
			invalidCpf: 'Invalid CPF.',
			invalidEmail: 'Invalid email.',
			invalidPhone: 'Invalid phone.',
			invalidFormat: 'Invalid format.',
			select: 'Select',
			dualPostShowValue: 'I hold',
			sunday: 'Sun',
			monday: 'Mon',
			tuesday: 'Tue',
			wednesday: 'Wed',
			thursday: 'Thu',
			friday: 'Fri',
			saturday: 'Sat',
		},
	};
	if (!window.FFC || !window.FFC.request) { loadScript('assets/js/ffc-core.js'); }
	loadScript('assets/js/ffc-field-behaviours.js');
	loadScript('assets/js/ffc-reregistration-frontend.js');
	await new Promise((r) => setTimeout(r, 0));
});

beforeEach(() => {
	document.body.innerHTML = '';
	window.$.fx.off = true;
});

afterEach(() => {
	vi.restoreAllMocks();
});

// ----------------------------------------------------------------------
// loadForm — banner → AJAX
// ----------------------------------------------------------------------

describe('rereg.loadForm', () => {
	async function setupBanner() {
		document.body.innerHTML = `
			<div id="ffc-user-dashboard"></div>
			<button class="ffc-rereg-open-form" data-reregistration-id="7">Open</button>
		`;
	}

	it('creates the panel and prepends it to #ffc-user-dashboard if missing', async () => {
		await setupBanner();
		// $.post returns a thenable-ish; use the proper chain shape.
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({}));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		const $panel = window.$('#ffc-rereg-form-panel');
		expect($panel.length).toBe(1);
		expect($panel.parent().attr('id')).toBe('ffc-user-dashboard');
		expect($panel.text()).toContain('Loading…');
	});

	it('falls back to appending the panel to body when no dashboard exists', async () => {
		document.body.innerHTML = `<button class="ffc-rereg-open-form" data-reregistration-id="7">Open</button>`;
		const chain = { fail: () => chain };
		vi.spyOn(window.$, 'post').mockImplementation(() => chain);

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		const $panel = window.$('#ffc-rereg-form-panel');
		expect($panel.length).toBe(1);
		expect($panel.parent().is('body')).toBe(true);
	});

	it('writes the returned HTML into the panel on AJAX success', async () => {
		await setupBanner();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: '<form id="ffc-rereg-form"><input name="x" /></form>',
				},
			} }));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('#ffc-rereg-form-panel #ffc-rereg-form').length).toBe(1);
	});

	it('shows the error message on response.success=false', async () => {
		await setupBanner();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Not found' } } }));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('#ffc-rereg-form-panel .ffc-notice.ffc-notice-danger[role="alert"] .ffc-notice-text').text()).toContain('Not found');
	});

	it('prints a server error as text, never as markup, and with no inline style (#1842)', async () => {
		await setupBanner();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: '<img src=x onerror="window.__pwn=1">' } } }));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		const notice = document.querySelector('#ffc-rereg-form-panel .ffc-notice');
		expect(notice.querySelector('img')).toBeNull();
		expect(notice.textContent).toContain('<img src=x');
		expect(notice.querySelector('.ffc-icon-error')).not.toBeNull();
		expect(notice.outerHTML).not.toContain('style=');
	});

	it('falls back to the localised error string when response.data is empty', async () => {
		await setupBanner();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false } }));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('#ffc-rereg-form-panel .ffc-notice.ffc-notice-danger[role="alert"] .ffc-notice-text').text()).toContain('Error loading form.');
	});

	it('shows the error on network failure', async () => {
		await setupBanner();
		vi.spyOn(window.$, "post").mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('#ffc-rereg-form-panel .ffc-notice.ffc-notice-danger[role="alert"] .ffc-notice-text').text()).toContain('Error loading form.');
	});
});

// ----------------------------------------------------------------------
// Input masks
// ----------------------------------------------------------------------

describe('rereg input masks', () => {
	async function mountWithForm(formHtml) {
		document.body.innerHTML = `
			<div id="ffc-user-dashboard"></div>
			<button class="ffc-rereg-open-form" data-reregistration-id="9">Open</button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { html: formHtml } } }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('applies CPF mask XXX.XXX.XXX-XX', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="cpf" name="cpf"></form>');
		const el = document.querySelector('[data-mask="cpf"]');
		el.value = '12345678909';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123.456.789-09');
	});

	it('applies phone mask (XX) XXXXX-XXXX', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="phone" name="ph"></form>');
		const el = document.querySelector('[data-mask="phone"]');
		el.value = '11987654321';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('(11) 98765-4321');
	});

	it('applies CEP mask XXXXX-XXX', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="cep" name="cep"></form>');
		const el = document.querySelector('[data-mask="cep"]');
		el.value = '04567000';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('04567-000');
	});

	it('applies RF mask XXX.XXX-X', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="rf" name="rf"></form>');
		const el = document.querySelector('[data-mask="rf"]');
		el.value = '1234567';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123.456-7');
	});

	it('applies number-only mask', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="number" name="n"></form>');
		const el = document.querySelector('[data-mask="number"]');
		el.value = 'abc123def';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123');
	});

	it('applies CIN mask XX.XXX.XXX-X', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="cin" name="cin"></form>');
		const el = document.querySelector('[data-mask="cin"]');
		el.value = '123456789';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('12.345.678-9');
	});

	it('formats partial CPF inputs at each length tier', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="cpf" name="cpf"></form>');
		const el = document.querySelector('[data-mask="cpf"]');
		// 7-9 digits → two-dot tier (line 89/90).
		el.value = '1234567';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123.456.7');
		// 4-6 digits → one-dot tier (line 91/92).
		el.value = '1234';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123.4');
	});

	it('formats a partial phone input (2-6 digits)', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="phone" name="ph"></form>');
		const el = document.querySelector('[data-mask="phone"]');
		el.value = '1198';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('(11) 98');
	});

	it('formats a partial RF input (4-6 digits)', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="rf" name="rf"></form>');
		const el = document.querySelector('[data-mask="rf"]');
		el.value = '1234';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('123.4');
	});

	it('formats partial CIN inputs at the 6-8 and 3-5 digit tiers', async () => {
		await mountWithForm('<form id="ffc-rereg-form"><input data-mask="cin" name="cin"></form>');
		const el = document.querySelector('[data-mask="cin"]');
		// 6-8 digits → two-dot tier (line 136/137).
		el.value = '123456';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('12.345.6');
		// 3-5 digits → one-dot tier (line 138/139).
		el.value = '123';
		window.$(el).trigger('input');
		await flush();
		expect(el.value).toBe('12.3');
	});
});

// ----------------------------------------------------------------------
// Blur validation
// ----------------------------------------------------------------------

describe('rereg blur validation', () => {
	async function mountForm(fieldHtml) {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: { html: `<form id="ffc-rereg-form">${fieldHtml}</form>` },
			} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('flags required-empty fields in the field-message standard', async () => {
		await mountForm(`
			<div class="ffc-rereg-field">
				<input name="x" required />
			</div>
		`);
		const el = document.querySelector('[name="x"]');
		window.$(el).trigger('blur');
		await flush();

		expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(true);
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Required.');
	});

	it('flags an unticked required checkbox under its group, and clears it once ticked (#1850)', async () => {
		await mountForm(`
			<div class="ffc-rereg-field">
				<label class="ffc-checkbox-label"><input type="checkbox" id="ffc_rereg_field_7" name="fields[termo_ciencia]" value="1" required> I agree</label>
			</div>
		`);
		const box = window.$('#ffc_rereg_field_7');
		box.trigger('blur');
		await flush();

		expect(box.attr('aria-invalid')).toBe('true');
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Required.');

		box.prop('checked', true).trigger('blur');
		await flush();
		expect(box.attr('aria-invalid')).toBeUndefined();
		expect(window.$('.ffc-rereg-field .ffc-field-message').length).toBe(0);
	});

	it('gives id-less controls of one field a single shared message', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-field-id="4">
				<input class="a" required />
				<input class="b" required />
			</div>
		`);
		window.$('.a').trigger('blur');
		window.$('.b').trigger('blur');
		await flush();
		const $msg = window.$('.ffc-rereg-field .ffc-field-message');
		expect($msg.length).toBe(1);
		expect($msg.attr('id')).toBe('ffc-msg-ffc_rereg_field_4');

		// The message stays while one of them still points at it.
		window.$('.a').val('x').trigger('blur');
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').length).toBe(1);
		window.$('.b').val('y').trigger('blur');
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').length).toBe(0);
	});

	it('checks a CEP against the UF and re-checks it when the UF changes (#2233)', async () => {
		const saved = window.ffcCoreConfig;
		window.ffcCoreConfig = Object.assign({}, saved, { cepRanges: { SP: [[1000, 19999]], RJ: [[20000, 28999]] } });
		await mountForm(`
			<div class="ffc-rereg-field" data-field-key="uf"><select name="fields[uf]"><option>SP</option><option>RJ</option></select></div>
			<div class="ffc-rereg-field" data-field-key="cep" data-format="cep"><input id="cep" name="fields[cep]" value="28615-070" /></div>
		`);

		window.$('#cep').trigger('blur');
		await flush();
		expect(window.$('#cep').attr('aria-invalid')).toBe('true');
		expect(window.$('[data-field-key="cep"] .ffc-field-message').text()).toContain('SP');

		window.$('[name="fields[uf]"]').val('RJ').trigger('change');
		await flush();
		expect(window.$('#cep').attr('aria-invalid')).toBeUndefined();

		window.ffcCoreConfig = saved;
	});

	it('flags invalid CPF and clears on valid CPF', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="cpf">
				<input name="cpf" />
			</div>
		`);
		const el = document.querySelector('[name="cpf"]');

		window.$(el).val('123.456.789-00').trigger('blur');
		await flush();
		expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(true);

		// Known-valid CPF.
		window.$(el).val('529.982.247-25').trigger('blur');
		await flush();
		expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(false);
	});

	it('flags a CPF with the wrong number of digits', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="cpf">
				<input name="cpf" />
			</div>
		`);
		const el = document.querySelector('[name="cpf"]');
		// Only 5 digits → validateCpf length check returns false (line 349).
		window.$(el).val('12345').trigger('blur');
		await flush();
		expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(true);
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Invalid CPF.');
	});

	it('flags a CPF made of repeated digits', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="cpf">
				<input name="cpf" />
			</div>
		`);
		const el = document.querySelector('[name="cpf"]');
		// 11 identical digits → rejected by the repeated-digit guard.
		window.$(el).val('111.111.111-11').trigger('blur');
		await flush();
		expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(true);
	});

	it('flags invalid email', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="email">
				<input name="email" value="not-an-email" />
			</div>
		`);
		window.$('[name="email"]').trigger('blur');
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Invalid email.');
	});

	it('flags invalid phone', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="phone">
				<input name="phone" value="123" />
			</div>
		`);
		window.$('[name="phone"]').trigger('blur');
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Invalid phone.');
	});

	it('flags custom_regex mismatch with the localised message', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="custom_regex" data-regex="^[A-Z]{3}$" data-regex-msg="Three caps.">
				<input name="code" value="ab" />
			</div>
		`);
		window.$('[name="code"]').trigger('blur');
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('Three caps.');
	});

	it('skips silently when the data-regex itself is invalid', async () => {
		await mountForm(`
			<div class="ffc-rereg-field" data-format="custom_regex" data-regex="[invalid">
				<input name="code" value="abc" />
			</div>
		`);
		// Should not throw.
		expect(() => window.$('[name="code"]').trigger('blur')).not.toThrow();
		await flush();
		expect(window.$('.ffc-rereg-field .ffc-field-message').text()).toBe('');
	});
});

// ----------------------------------------------------------------------
// Acúmulo de Cargos toggle
// ----------------------------------------------------------------------

describe('rereg acumulo toggle', () => {
	async function mountAcumulo() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: `
						<form id="ffc-rereg-form">
							<div class="ffc-rereg-field" data-field-key="acumulo_cargos">
								<select id="ffc_field_1" name="ffc_fields[acumulo_cargos]">
									<option value="">Select</option>
									<option value="I do not hold">I do not hold</option>
									<option value="Pension (Payslip Attached)">Pension (Payslip Attached)</option>
									<option value="I hold">I hold</option>
								</select>
							</div>
							<div class="ffc-rereg-field" data-field-key="jornada_acumulo">
								<select id="ffc_field_2" name="ffc_fields[jornada_acumulo]"><option value="">Select</option></select>
							</div>
							<div class="ffc-rereg-field" data-field-key="cargo_funcao_acumulo">
								<input type="text" id="ffc_field_3" name="ffc_fields[cargo_funcao_acumulo]">
							</div>
							<div class="ffc-rereg-field" data-field-key="horario_trabalho_acumulo">
								<div class="ffc-working-hours" data-target="ffc_field_4">
									<table><tbody><tr>
										<td><input type="time" class="ffc-wh-entry1" required></td>
										<td><input type="time" class="ffc-wh-exit2" required></td>
									</tr></tbody></table>
								</div>
							</div>
						</form>
					`,
				},
			} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	const $dualPost = () => window.$('[data-field-key="acumulo_cargos"] select');
	const $dependents = () => window.$(
		'[data-field-key="jornada_acumulo"],'
		+ '[data-field-key="cargo_funcao_acumulo"],'
		+ '[data-field-key="horario_trabalho_acumulo"]'
	);

	it('hides the dependent fields on init, before any change', async () => {
		// The defect this covers: the handler only bound `change`, so the form
		// opened with the three fields VISIBLE whatever the value was. No event
		// is fired here on purpose.
		await mountAcumulo();

		$dependents().each((_, el) => {
			expect(window.$(el).css('display')).toBe('none');
		});
	});

	it('shows them only for "I hold"', async () => {
		await mountAcumulo();
		$dualPost().val('I hold').trigger('change');
		await flush();

		$dependents().each((_, el) => {
			expect(window.$(el).css('display')).not.toBe('none');
		});
	});

	it('keeps them hidden for "Pension", which the record also blanks', async () => {
		await mountAcumulo();
		$dualPost().val('Pension (Payslip Attached)').trigger('change');
		await flush();

		$dependents().each((_, el) => {
			expect(window.$(el).css('display')).toBe('none');
		});
	});

	it('lifts `required` off the hidden time inputs, and puts it back', async () => {
		// Constraint validation ignores visibility: a hidden `required` blocks
		// the submit without showing what is missing.
		await mountAcumulo();

		expect(window.$('.ffc-wh-entry1').prop('required')).toBe(false);
		expect(window.$('.ffc-wh-entry1').attr('data-ffc-required-off')).toBeDefined();

		$dualPost().val('I hold').trigger('change');
		await flush();

		expect(window.$('.ffc-wh-entry1').prop('required')).toBe(true);
		expect(window.$('.ffc-wh-exit2').prop('required')).toBe(true);
	});
});

// ----------------------------------------------------------------------
// Dependent selects
// ----------------------------------------------------------------------

describe('rereg dependent selects', () => {
	async function mountDependent(groupsJson) {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: `
						<form id="ffc-rereg-form">
							<input type="hidden" id="dep-hidden" name="fields[dep]" />
							<div class="ffc-dependent-select" data-target="dep-hidden">
								<select class="ffc-dep-parent">
									<option value="">--</option>
									<option value="A">A</option>
								</select>
								<select class="ffc-dep-child"></select>
								<script class="ffc-dep-groups" type="application/json">${groupsJson}</script>
							</div>
						</form>
					`,
				},
			} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('populates child options when parent changes and writes the hidden JSON', async () => {
		await mountDependent(JSON.stringify({ A: ['A1', 'A2'] }));
		window.$('.ffc-dep-parent').val('A').trigger('change');
		await flush();

		const opts = window.$('.ffc-dep-child option').map((_, el) => el.textContent).get();
		expect(opts).toEqual(['Select', 'A1', 'A2']);

		// Hidden JSON reflects parent + child (child still empty).
		const hidden = JSON.parse(window.$('#dep-hidden').val());
		expect(hidden).toEqual({ parent: 'A', child: '' });
	});

	it('writes parent + child to the hidden input on child change', async () => {
		await mountDependent(JSON.stringify({ A: ['A1', 'A2'] }));
		window.$('.ffc-dep-parent').val('A').trigger('change');
		await flush();
		window.$('.ffc-dep-child').val('A2').trigger('change');
		await flush();

		const hidden = JSON.parse(window.$('#dep-hidden').val());
		expect(hidden).toEqual({ parent: 'A', child: 'A2' });
	});

	it('bails silently when groups JSON is malformed', async () => {
		await mountDependent('{');
	});
});

// ----------------------------------------------------------------------
// Save draft
// ----------------------------------------------------------------------

describe('rereg save draft', () => {
	async function mountForm() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload.action === 'ffc_get_reregistration_form') {
				return postChain({ done: {
					success: true,
					data: {
						html: `
							<form id="ffc-rereg-form">
								<input type="hidden" name="reregistration_id" value="9" />
								<input name="fields[name]" value="Alice" />
								<input type="checkbox" name="fields[opt_in]" checked />
								<span class="ffc-rereg-status"></span>
								<button type="button" class="ffc-rereg-draft-btn">Save Draft</button>
							</form>
						`,
					},
				} });
			}
			return postChain({});
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('POSTs the field data and shows success', async () => {
		await mountForm();
		// Re-mock for the next $.post call (draft save).
		vi.restoreAllMocks();
		const chain = { fail: () => chain };
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-rereg-draft-btn').trigger('click');
		await flush();

		expect(postSpy).toHaveBeenCalled();
		const payload = postSpy.mock.calls[0][1];
		expect(payload.action).toBe('ffc_save_reregistration_draft');
		expect(payload.fields).toEqual({ name: 'Alice', opt_in: '1' });
		expect(window.$('.ffc-rereg-status').text()).toBe('Draft saved.');
	});

	it('shows the error message on response.success=false', async () => {
		await mountForm();
		vi.restoreAllMocks();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Disk full' } } }));

		window.$('.ffc-rereg-draft-btn').trigger('click');
		await flush();

		expect(window.$('.ffc-rereg-status').text()).toBe('Disk full');
		expect(window.$('.ffc-rereg-status').hasClass('is-error')).toBe(true);
	});

	it('shows the error on network failure', async () => {
		await mountForm();
		vi.restoreAllMocks();
		vi.spyOn(window.$, "post").mockImplementation(() => postChain({ fail: true }));

		window.$('.ffc-rereg-draft-btn').trigger('click');
		await flush();

		expect(window.$('.ffc-rereg-status').text()).toBe('Error saving.');
	});

	it('clears the success status after the 3s timeout', async () => {
		await mountForm();
		vi.restoreAllMocks();
		vi.useFakeTimers();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

		window.$('.ffc-rereg-draft-btn').trigger('click');
		// Flush the $.post().done() microtask under fake timers.
		await Promise.resolve(); await Promise.resolve();
		expect(window.$('.ffc-rereg-status').text()).toBe('Draft saved.');

		vi.advanceTimersByTime(3000);
		expect(window.$('.ffc-rereg-status').text()).toBe('');
		expect(window.$('.ffc-rereg-status').hasClass('is-success')).toBe(false);
		vi.useRealTimers();
	});

	it('collects radio values and skips non-matching field names', async () => {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload.action === 'ffc_get_reregistration_form') {
				return postChain({ done: {
					success: true,
					data: {
						html: `
							<form id="ffc-rereg-form">
								<input type="hidden" name="reregistration_id" value="9" />
								<input type="radio" name="fields[gender]" value="m">
								<input type="radio" name="fields[gender]" value="f" checked>
								<input type="text" name="fields_not_matching" value="ignored">
								<span class="ffc-rereg-status"></span>
								<button type="button" class="ffc-rereg-draft-btn">Save</button>
							</form>
						`,
					},
				} });
			}
			return postChain({});
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		vi.restoreAllMocks();
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));
		window.$('.ffc-rereg-draft-btn').trigger('click');
		await flush();

		const payload = postSpy.mock.calls[0][1];
		// Radio → selected value; the `fields_not_matching` name is excluded.
		expect(payload.fields).toEqual({ gender: 'f' });
	});
});

// ----------------------------------------------------------------------
// Submit
// ----------------------------------------------------------------------

describe('rereg submit', () => {
	async function mountValidForm() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
			<div class="ffc-notice ffc-notice-warning" data-ffc-notice="rereg-banner" data-reregistration-id="9">Banner</div>
		`;
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload.action === 'ffc_get_reregistration_form') {
				return postChain({ done: {
					success: true,
					data: {
						html: `
							<form id="ffc-rereg-form">
								<input type="hidden" name="reregistration_id" value="9" />
								<input name="fields[name]" value="Alice" />
								<span class="ffc-rereg-status"></span>
								<button type="submit" class="ffc-rereg-submit-btn">Send</button>
							</form>
						`,
					},
				} });
			}
			return postChain({});
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	async function mountFormWithRequired() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload.action === 'ffc_get_reregistration_form') {
				return postChain({ done: {
					success: true,
					data: {
						html: `
							<form id="ffc-rereg-form">
								<div class="ffc-rereg-field">
									<input name="fields[name]" required />
								</div>
								<span class="ffc-rereg-status"></span>
								<button type="submit" class="ffc-rereg-submit-btn">Send</button>
							</form>
						`,
					},
				} });
			}
			return postChain({});
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('blocks submission when a required field is empty', async () => {
		// jQuery's `:visible` selector reads layout (offsetWidth/Height),
		// which jsdom doesn't implement, so every element is :hidden by
		// default and the required-field guard would walk an empty set.
		// Override the pseudo to "everything is visible" while this test
		// runs.
		const originalVisible = window.$.expr.pseudos.visible;
		window.$.expr.pseudos.visible = () => true;
		try {
			await mountFormWithRequired();
			vi.restoreAllMocks();
			const chain = { fail: () => chain };
			const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => chain);

			window.$('#ffc-rereg-form').trigger('submit');
			await flush();

			expect(postSpy).not.toHaveBeenCalled();
			expect(window.$('.ffc-rereg-status').text()).toBe('Please fix the errors below.');
			expect((window.$('.ffc-rereg-field .is-invalid').length > 0)).toBe(true);
		} finally {
			window.$.expr.pseudos.visible = originalVisible;
		}
	});

	it('replaces the form with the success notice and hides the banner', async () => {
		await mountValidForm();
		vi.restoreAllMocks();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { message: 'Submitted OK!' } } }));

		window.$('#ffc-rereg-form').trigger('submit');
		await flush();

		expect(window.$('#ffc-rereg-form').length).toBe(0);
		expect(window.$('.ffc-notice.ffc-notice-success[role="status"] .ffc-notice-text').text()).toBe('Submitted OK!');
		// Banner gets slideUp; with fx.off=true display is none.
		expect(window.$('[data-ffc-notice="rereg-banner"]').css('display')).toBe('none');
	});

	it('blocks submission when a non-required format field holds an invalid value', async () => {
		const originalVisible = window.$.expr.pseudos.visible;
		window.$.expr.pseudos.visible = () => true;
		try {
			await mountValidForm();
			// Add an optional (not required) CPF field carrying a bad value so
			// the "validate format fields even if not required" loop runs.
			window.$('#ffc-rereg-form').prepend(`
				<div class="ffc-rereg-field" data-format="cpf">
					<input name="fields[cpf]" value="123" />
				</div>
			`);
			vi.restoreAllMocks();
			const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => {
				const chain = { fail: () => chain };
				return chain;
			});

			window.$('#ffc-rereg-form').trigger('submit');
			await flush();

			// Invalid optional format → submission blocked, no AJAX.
			expect(postSpy).not.toHaveBeenCalled();
			expect(window.$('[data-format="cpf"] input').hasClass('is-invalid')).toBe(true);
		} finally {
			window.$.expr.pseudos.visible = originalVisible;
		}
	});

	it('validates an optional format field that wraps no input by reading the wrapper itself', async () => {
		const originalVisible = window.$.expr.pseudos.visible;
		window.$.expr.pseudos.visible = () => true;
		try {
			await mountValidForm();
			// data-format on an element with a value but no child input → the
			// `if (!$f.length) $f = $(this)` fallback path (line 406).
			window.$('#ffc-rereg-form').prepend(
				'<input class="ffc-rereg-field" name="fields[cpf]" data-format="cpf" value="529.982.247-25" />'
			);
			vi.restoreAllMocks();
			const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true } }));

			window.$('#ffc-rereg-form').trigger('submit');
			await flush();

			// Valid CPF on the wrapper itself → submission proceeds.
			expect(postSpy).toHaveBeenCalled();
		} finally {
			window.$.expr.pseudos.visible = originalVisible;
		}
	});

	it('renders server-side errors on response.success=false with errors map', async () => {
		await mountValidForm();
		// Inject a target field for the server error mapping.
		window.$('#ffc-rereg-form').prepend(`
			<div class="ffc-rereg-field">
				<input name="fields[email]" />
			</div>
		`);
		vi.restoreAllMocks();
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: false,
				data: {
					message: 'Validation failed.',
					errors: { 'fields[email]': 'Already taken.' },
				},
			} }));

		window.$('#ffc-rereg-form').trigger('submit');
		await flush();

		expect(window.$('.ffc-rereg-status').text()).toBe('Validation failed.');
		const $email = window.$('input[name="fields[email]"]');
		// The field-message standard (#1844): state and ARIA on the control,
		// the message at the end of its wrapper.
		expect($email.hasClass('is-invalid')).toBe(true);
		expect($email.attr('aria-invalid')).toBe('true');
		const $msg = $email.closest('.ffc-rereg-field').children('.ffc-field-message').last();
		expect($msg.text()).toBe('Already taken.');
		expect($email.attr('aria-describedby')).toBe($msg.attr('id'));
	});

	it('shows the network-error message and re-enables the submit button', async () => {
		await mountValidForm();
		vi.restoreAllMocks();
		vi.spyOn(window.$, "post").mockImplementation(() => postChain({ fail: true }));

		window.$('#ffc-rereg-form').trigger('submit');
		await flush();

		expect(window.$('.ffc-rereg-status').text()).toBe('Error sending.');
		expect(window.$('.ffc-rereg-submit-btn').prop('disabled')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// Cancel
// ----------------------------------------------------------------------

describe('rereg cancel', () => {
	it('slides up the panel and empties it', async () => {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: '<form id="ffc-rereg-form"><button type="button" class="ffc-rereg-cancel-btn">Cancel</button></form>',
				},
			} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('#ffc-rereg-form-panel').css('display')).not.toBe('none');

		window.$('.ffc-rereg-cancel-btn').trigger('click');
		await flush();

		// slideUp + empty inside the callback. fx.off=true makes both
		// synchronous, so the panel ends hidden and empty.
		expect(window.$('#ffc-rereg-form-panel').css('display')).toBe('none');
		expect(window.$('#ffc-rereg-form-panel').children().length).toBe(0);
	});
});

// ----------------------------------------------------------------------
// Autosave, the leave warning and the Cancel confirmation (#2242)
// ----------------------------------------------------------------------

describe('rereg autosave', () => {
	let posts;

	async function mountForm() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		posts = [];
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload.action === 'ffc_get_reregistration_form') {
				return postChain({ done: {
					success: true,
					data: {
						html: `
							<form id="ffc-rereg-form">
								<input type="hidden" name="reregistration_id" value="9" />
								<input name="fields[name]" value="Alice" />
								<span class="ffc-rereg-status"></span>
								<button type="button" class="ffc-rereg-draft-btn">Save Draft</button>
								<button type="button" class="ffc-rereg-cancel-btn">Cancel</button>
								<button type="submit" class="ffc-rereg-submit-btn">Send</button>
							</form>
						`,
					},
				} });
			}
			posts.push(payload);
			return postChain({ done: { success: true, data: {} } });
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	function leave() {
		const e = new Event('beforeunload', { cancelable: true });
		window.dispatchEvent(e);
		return e.defaultPrevented;
	}

	beforeEach(() => { vi.useFakeTimers(); });
	afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); });

	it('saves the draft 5 s after the last change, not on every keystroke', async () => {
		await mountForm();

		window.$('[name="fields[name]"]').val('Ali').trigger('input');
		vi.advanceTimersByTime(4000);
		window.$('[name="fields[name]"]').val('Alice B').trigger('input');
		vi.advanceTimersByTime(4999);
		expect(posts).toHaveLength(0);

		vi.advanceTimersByTime(1);
		await flush();

		expect(posts).toHaveLength(1);
		expect(posts[0].action).toBe('ffc_save_reregistration_draft');
		expect(posts[0].fields.name).toBe('Alice B');
		expect(window.$('.ffc-rereg-status').text()).toBe('Draft saved automatically.');
	});

	it('warns before leaving with unsaved changes, and not once they are saved', async () => {
		await mountForm();
		expect(leave()).toBe(false);

		window.$('[name="fields[name]"]').val('Bob').trigger('change');
		expect(leave()).toBe(true);

		vi.advanceTimersByTime(5000);
		await flush();
		expect(leave()).toBe(false);
	});

	it('keeps the form unsaved when a change lands while the save is in flight', async () => {
		await mountForm();
		let release;
		window.$.post.mockImplementation(() => ({
			done(cb) { release = () => cb({ success: true, data: {} }); return this; },
			fail() { return this; },
		}));

		window.$('[name="fields[name]"]').val('Bob').trigger('input');
		vi.advanceTimersByTime(5000);
		window.$('[name="fields[name]"]').val('Bobby').trigger('input');
		release();
		await flush();

		expect(leave()).toBe(true);
	});

	it('asks before Cancel closes a form with unsaved changes', async () => {
		await mountForm();
		window.$('[name="fields[name]"]').val('Bob').trigger('input');

		const confirmSpy = answerDialogs(false);
		window.$('.ffc-rereg-cancel-btn').trigger('click');
		expect(asked(confirmSpy)).toContain('Close the form? Changes not saved yet will be lost.');
		expect(window.$('#ffc-rereg-form-panel').children().length).toBe(1);

		confirmSpy.mockResolvedValue(true);
		window.$('.ffc-rereg-cancel-btn').trigger('click');
		await Promise.resolve();
		await Promise.resolve();
		expect(window.$('#ffc-rereg-form-panel').children().length).toBe(0);
		expect(leave()).toBe(false);

		vi.advanceTimersByTime(5000);
		await flush();
		expect(posts).toHaveLength(0);
	});

	it('closes without asking when nothing changed', async () => {
		await mountForm();
		const confirmSpy = answerDialogs(false);

		window.$('.ffc-rereg-cancel-btn').trigger('click');

		expect(confirmSpy).not.toHaveBeenCalled();
	});

	it('drops a pending autosave when the form is submitted', async () => {
		await mountForm();
		window.$('[name="fields[name]"]').val('Bob').trigger('input');

		window.$('#ffc-rereg-form').trigger('submit');
		await flush();
		vi.advanceTimersByTime(5000);
		await flush();

		expect(posts.map((p) => p.action)).toEqual(['ffc_submit_reregistration']);
		expect(leave()).toBe(false);
	});
});

// ----------------------------------------------------------------------
// Working hours add/remove inside the rereg form
// ----------------------------------------------------------------------

describe('rereg working hours', () => {
	async function mountWH() {
		document.body.innerHTML = `
			<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
				success: true,
				data: {
					html: `
						<form id="ffc-rereg-form">
							<input type="hidden" id="wh-hidden" name="fields[wh]" />
							<div class="ffc-working-hours" data-target="wh-hidden">
								<table><tbody></tbody></table>
								<button type="button" class="ffc-wh-add">+</button>
							</div>
						</form>
					`,
				},
			} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('add row creates a Sunday row and syncs the hidden JSON', async () => {
		await mountWH();
		window.$('.ffc-wh-add').trigger('click');
		await flush();

		expect(window.$('.ffc-working-hours tbody tr').length).toBe(1);
		// #1879 — the row's remove is the family's icon-only danger button.
		const remove = window.$('.ffc-working-hours tbody tr .ffc-wh-remove')[0];
		expect(remove.classList.contains('ffc-btn-icon')).toBe(true);
		expect(remove.getAttribute('aria-label')).not.toBe('');
		const hidden = JSON.parse(window.$('#wh-hidden').val());
		expect(hidden).toHaveLength(1);
		expect(hidden[0].day).toBe(0);
	});

	it('remove row drops the row and re-syncs', async () => {
		await mountWH();
		window.$('.ffc-wh-add').trigger('click');
		await flush();
		window.$('.ffc-wh-add').trigger('click');
		await flush();
		expect(window.$('.ffc-working-hours tbody tr').length).toBe(2);

		window.$('.ffc-wh-remove').first().trigger('click');
		await flush();

		expect(window.$('.ffc-working-hours tbody tr').length).toBe(1);
		const hidden = JSON.parse(window.$('#wh-hidden').val());
		expect(hidden).toHaveLength(1);
	});
});

// ----------------------------------------------------------------------
// Import the previous cycle (#1213)
// ----------------------------------------------------------------------

describe('rereg import previous', () => {
	const FORM_HTML = `
		<div class="ffc-rereg-form-container" data-reregistration-id="9">
			<div class="ffc-notice ffc-notice-info" data-ffc-notice="rereg-import">
				<button type="button" class="button ffc-rereg-import-btn">Bring</button>
				<span class="ffc-rereg-import-status"></span>
			</div>
			<form id="ffc-rereg-form">
				<div class="ffc-rereg-field" data-field-key="display_name">
					<input type="text" id="f1" name="ffc_fields[display_name]">
				</div>
				<div class="ffc-rereg-field" data-field-key="phone">
					<input type="text" id="f2" name="ffc_fields[phone]" value="ALREADY TYPED">
				</div>
			</form>
		</div>
	`;

	// One response per ACTION: loading the form and importing are two POSTs, and
	// swapping them is the easy mistake in this test.
	function mockByAction(importData) {
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload && payload.action === 'ffc_import_previous_reregistration') {
				return postChain({ done: { success: true, data: importData } });
			}
			return postChain({ done: { success: true, data: { html: FORM_HTML } } });
		});
	}

	async function mountImport(importData) {
		document.body.innerHTML = '<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>';
		mockByAction(importData);
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('fills an empty field from the previous cycle', async () => {
		await mountImport({ fields: { display_name: 'Maria Silva' } });

		window.$('.ffc-rereg-import-btn').trigger('click');
		await flush();

		expect(window.$('#f1').val()).toBe('Maria Silva');
	});

	it('does NOT overwrite what the participant already typed', async () => {
		// The rule that matters: whoever started filling in before accepting
		// wins. Without it, accepting the offer would erase work already done.
		await mountImport({ fields: { display_name: 'Maria Silva', phone: 'FROM THE PREVIOUS CYCLE' } });

		window.$('.ffc-rereg-import-btn').trigger('click');
		await flush();

		expect(window.$('#f2').val()).toBe('ALREADY TYPED');
		expect(window.$('#f1').val()).toBe('Maria Silva');
	});

	it('shapes an imported document like a typed one', async () => {
		const html = FORM_HTML.replace(
			'</form>',
			'<div class="ffc-rereg-field" data-field-key="cpf"><input type="text" id="f3" name="ffc_fields[cpf]" data-mask="cpf"></div></form>'
		);
		document.body.innerHTML = '<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>';
		vi.spyOn(window.$, 'post').mockImplementation((url, payload) => {
			if (payload && payload.action === 'ffc_import_previous_reregistration') {
				return postChain({ done: { success: true, data: { fields: { cpf: '52998224725' } } } });
			}
			return postChain({ done: { success: true, data: { html } } });
		});
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		window.$('.ffc-rereg-import-btn').trigger('click');
		await flush();

		expect(window.$('#f3').val()).toBe('529.982.247-25');
	});

	it('hides the offer after importing', async () => {
		await mountImport({ fields: { display_name: 'Maria Silva' } });

		window.$('.ffc-rereg-import-btn').trigger('click');
		await flush();

		expect(window.$('[data-ffc-notice="rereg-import"]').css('display')).toBe('none');
	});

	it('does nothing when the form carries no offer', async () => {
		// The notice is only printed when a source exists. Without it the handler
		// has to bail early, not blow up.
		document.body.innerHTML = '<button class="ffc-rereg-open-form" data-reregistration-id="9"></button>';
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: {
			success: true,
			data: { html: '<div class="ffc-rereg-form-container" data-reregistration-id="9"><form id="ffc-rereg-form"></form></div>' },
		} }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();

		expect(window.$('.ffc-rereg-import-btn').length).toBe(0);
	});
});

// ----------------------------------------------------------------------
// retract — the member takes back an unreviewed submission (#2242)
// ----------------------------------------------------------------------

describe('rereg retract', () => {
	function mountBanner() {
		document.body.innerHTML = `
			<div class="ffc-notice ffc-notice-info" data-ffc-notice="rereg-banner">
				<button type="button" class="ffc-btn ffc-rereg-retract" data-reregistration-id="7">Retract submission</button>
			</div>
		`;
	}

	it('asks first and sends nothing when the member declines', async () => {
		mountBanner();
		const dialogSpy = answerDialogs(false);
		const postSpy = vi.spyOn(window.$, 'post');

		window.$('.ffc-rereg-retract').trigger('click');
		await flush();

		expect(dialogSpy).toHaveBeenCalled();
		expect(postSpy).not.toHaveBeenCalled();
	});

	it('posts the campaign and reloads on success', async () => {
		mountBanner();
		answerDialogs(true);
		const postSpy = vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: {} } }));
		const original = window.location;
		const stub = { reload: vi.fn(), href: '/', pathname: '/', hostname: '' };
		Object.defineProperty(window, 'location', { configurable: true, writable: true, value: stub });

		try {
			window.$('.ffc-rereg-retract').trigger('click');
			await flush();

			const payload = postSpy.mock.calls[0][1];
			expect(payload.action).toBe('ffc_retract_reregistration');
			expect(payload.reregistration_id).toBe(7);
			expect(payload.nonce).toBe('r-nonce');
			expect(stub.reload).toHaveBeenCalled();
		} finally {
			Object.defineProperty(window, 'location', { configurable: true, writable: true, value: original });
		}
	});

	it('shows the server refusal under the banner and re-enables the button', async () => {
		mountBanner();
		answerDialogs(true);
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: false, data: { message: 'Already reviewed.' } } }));

		window.$('.ffc-rereg-retract').trigger('click');
		await flush();
		window.$('.ffc-rereg-retract').trigger('click');
		await flush();

		const $errors = window.$('.ffc-rereg-retract-error');
		expect($errors.length).toBe(1);
		expect($errors.text()).toContain('Already reviewed.');
		expect(window.$('.ffc-rereg-retract').prop('disabled')).toBe(false);
	});
});

// ----------------------------------------------------------------------
// Acknowledgment tokens (#2964)
// ----------------------------------------------------------------------

describe('rereg acknowledgment tokens', () => {
	async function mountWithForm(formHtml) {
		document.body.innerHTML = `
			<div id="ffc-user-dashboard"></div>
			<button class="ffc-rereg-open-form" data-reregistration-id="11">Open</button>
		`;
		vi.spyOn(window.$, 'post').mockImplementation(() => postChain({ done: { success: true, data: { html: formHtml } } }));
		window.$('.ffc-rereg-open-form').trigger('click');
		await flush();
	}

	it('keeps a token in step with the field it names, as text', async () => {
		await mountWithForm(`<form id="ffc-rereg-form">
			<input name="fields[unidade_exercicio]" value="DRE MP">
			<select name="fields[sindicato]"><option value="">Select</option><option value="s1">SINESP</option></select>
			<div class="ffc-rereg-termo-text">Em exercício na <span data-ffc-token="unidade_exercicio">DRE MP</span>, <span data-ffc-token="sindicato"></span></div>
		</form>`);

		const unit = document.querySelector('[name="fields[unidade_exercicio]"]');
		unit.value = 'EMEF <b>Exemplo</b>';
		window.$(unit).trigger('input');
		const token = document.querySelector('[data-ffc-token="unidade_exercicio"]');
		expect(token.textContent).toBe('EMEF <b>Exemplo</b>');
		expect(token.querySelector('b')).toBeNull();

		const union = document.querySelector('[name="fields[sindicato]"]');
		union.value = 's1';
		window.$(union).trigger('change');
		expect(document.querySelector('[data-ffc-token="sindicato"]').textContent).toBe('SINESP');

		union.value = '';
		window.$(union).trigger('change');
		expect(document.querySelector('[data-ffc-token="sindicato"]').textContent).toBe('');
	});
});
