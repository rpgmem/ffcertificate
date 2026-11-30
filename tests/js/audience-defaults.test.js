// Covers the top of assets/js/ffc-audience.js when WordPress did not
// localize `ffcAudience`: the module leaves window alone (#2996).
//
// This must load the audience IIFE with `ffcAudience` *undefined*, so it
// lives in its own file (a fresh jsdom) — the other audience suites set
// the global in beforeAll before the script ever evaluates.
import { describe, it, expect, beforeAll } from 'vitest';
import { loadScript } from './helpers.js';

beforeAll(() => {
	// Core helper must exist (the audience module uses FFC.rest/request).
	window.ffcAjax = { ajax_url: '/wp/wp-admin/admin-ajax.php', nonce: '', strings: {} };
	// ffc-core is always localized with the AJAX URL (#2600).
	window.ffcCoreConfig = { ajaxUrl: '/wp/wp-admin/admin-ajax.php' };
	loadScript('assets/js/ffc-core.js');
	// Deliberately leave window.ffcAudience undefined.
	delete window.ffcAudience;
	loadScript('assets/js/ffc-audience.js');
});

describe('ffc-audience — without its localized config', () => {
	// The shortcode localizes ffcAudience wherever it enqueues the script,
	// so the module no longer invents one on window (#2996): it stays out.
	it('defines no ffcAudience global and registers no module', () => {
		expect(window.ffcAudience).toBeUndefined();
		expect(window.FFC.Audience).toBeUndefined();
	});
});
