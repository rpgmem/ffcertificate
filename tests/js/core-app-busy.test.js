// A form of ours with unsent input holds the installed app's busy hook, so a
// new release does not reload the screen under the person (rpgmem/site-pwa#84).
import { describe, it, expect, beforeEach, afterEach } from 'vitest';
import { loadScript } from './helpers.js';

describe('ffc-core.js — the app busy hook for unsent forms', () => {
	let calls;
	let doc;

	beforeEach(() => {
		loadScript('assets/js/ffc-core.js');
		calls = [];
		window.SitePwa = { busy: (name, on) => { calls.push([name, on]); return on; } };
		// A document of its own, so the listeners of earlier loads do not count.
		doc = document.implementation.createHTMLDocument('app');
		doc.body.innerHTML = '<div class="ffc-shortcode"><form id="ours"><input id="a"></form></div><form id="theirs"><input id="b"></form>';
		window.FFC.watchUnsentForms(doc);
	});

	afterEach(() => {
		delete window.SitePwa;
	});

	const type = (id) => doc.getElementById(id).dispatchEvent(new window.Event('input', { bubbles: true }));
	const send = (id) => doc.getElementById(id).dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));

	it('holds it once while a form of ours has unsent input, and releases it on send', () => {
		type('a');
		type('a');
		expect(calls).toEqual([['ffc-form', true]]);
		send('ours');
		expect(calls).toEqual([['ffc-form', true], ['ffc-form', false]]);
	});

	it('leaves a form that is not ours alone', () => {
		type('b');
		expect(calls).toEqual([]);
	});

	it('does nothing outside the app', () => {
		delete window.SitePwa;
		expect(() => { type('a'); send('ours'); }).not.toThrow();
	});
});
