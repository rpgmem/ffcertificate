/**
 * Browser smoke on a fresh WordPress (#3311).
 *
 * Usage:
 *   node .github/scripts/browser-smoke/smoke.mjs <manifest.json>
 *
 * The unit and Vitest suites mock the browser, so a script that throws on
 * load in a real one, or a PDF jsPDF can no longer draw, passes them. This
 * drives Chromium through what a visitor does on a site seeded by seed.php:
 *
 *   1. submits the certificate form, and the browser must produce a PDF;
 *   2. opens the verification page from the link the success card gives,
 *      and it must say the certificate is valid;
 *   3. books a slot on the personal calendar, and it must confirm.
 *
 * Every page also fails the run on an uncaught exception, or on a console
 * error that names one of the plugin's scripts, a failed request for one of
 * them included. Errors from WordPress core or the theme are printed and
 * left alone: they are not this plugin's to fix.
 *
 * The captcha follows the site's scheme (#3300): the workflow serves over
 * HTTP, so the math question is the one answered.
 *
 * Exit codes: 0 = pass, 1 = a check failed.
 */

import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';

const [ manifestPath ] = process.argv.slice( 2 );
if ( ! manifestPath ) {
	console.error( 'Usage: node smoke.mjs <manifest.json>' );
	process.exit( 1 );
}
const m = JSON.parse( readFileSync( manifestPath, 'utf8' ) );

// Fewer seconds than this between rendering a form and submitting it reads as
// a script (Core\Honeypot::MIN_SECONDS is 3).
const HONEYPOT_WAIT_MS = 3500;
const PLUGIN_ASSET = /\/wp-content\/plugins\/ffcertificate\//;

let failed = false;
const check = ( ok, label, detail = '' ) => {
	console.log( `  [${ ok ? 'PASS' : 'FAIL' }] ${ label }${ detail ? ` ${ detail }` : '' }` );
	if ( ! ok ) {
		failed = true;
	}
	return ok;
};

const WORDS = [ 'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
	'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty' ];

/**
 * Answer the math challenge the way a person reads it.
 *
 * @param {string} label "Security: How much is 9 times two?"
 * @returns {number}
 */
function solveMath( label ) {
	const parts = label.match( /How much is (\S+) (\S+) (\S+?)\?/ );
	if ( ! parts ) {
		throw new Error( `Unreadable challenge: ${ label }` );
	}
	const num = ( t ) => ( /^\d+$/.test( t ) ? Number( t ) : WORDS.indexOf( t.toLowerCase() ) );
	const [ a, op, b ] = [ num( parts[ 1 ] ), parts[ 2 ].toLowerCase(), num( parts[ 3 ] ) ];
	if ( a < 0 || b < 0 ) {
		throw new Error( `Unreadable operand: ${ label }` );
	}
	if ( [ '+', 'plus' ].includes( op ) ) {
		return a + b;
	}
	if ( [ '-', '−', 'minus' ].includes( op ) ) {
		return a - b;
	}
	if ( [ '×', 'x', '*', 'times' ].includes( op ) ) {
		return a * b;
	}
	throw new Error( `Unknown operator: ${ label }` );
}

/**
 * Answer the captcha inside a form.
 *
 * @param {import('playwright').Locator} form
 */
async function answerCaptcha( form ) {
	const label = await form.locator( '.ffc-captcha-label-text' ).first().innerText();
	await form.locator( 'input[name="ffc_captcha_ans"]' ).first().fill( String( solveMath( label ) ) );
}

/**
 * A fresh signed-out visitor whose page records the plugin's errors.
 */
async function visit( browser ) {
	const context = await browser.newContext( { acceptDownloads: true } );
	const page = await context.newPage();
	const errors = [];
	page.on( 'pageerror', ( e ) => {
		errors.push( `uncaught: ${ e.message }` );
	} );
	page.on( 'console', ( msg ) => {
		if ( 'error' !== msg.type() ) {
			return;
		}
		const where = msg.location().url || '';
		const line = `console: ${ msg.text() } (${ where || 'inline' })`;
		if ( PLUGIN_ASSET.test( where ) || PLUGIN_ASSET.test( msg.text() ) ) {
			errors.push( line );
		} else {
			console.log( `  [INFO] not the plugin's: ${ line }` );
		}
	} );
	page.on( 'requestfailed', ( r ) => {
		if ( PLUGIN_ASSET.test( r.url() ) ) {
			errors.push( `request failed: ${ r.url() } (${ r.failure()?.errorText })` );
		}
	} );
	page.on( 'response', ( r ) => {
		if ( PLUGIN_ASSET.test( r.url() ) && r.status() >= 400 ) {
			errors.push( `HTTP ${ r.status() }: ${ r.url() }` );
		}
	} );
	return { context, page, errors };
}

const browser = await chromium.launch();

// 1 + 2. Issue a certificate, then verify it from the link the card gives.
{
	console.log( 'Certificate form' );
	const { context, page, errors } = await visit( browser );
	await page.goto( m.pages.form );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( HONEYPOT_WAIT_MS );
	const form = page.locator( 'form.ffc-submission-form' );
	await form.locator( 'input[name="name"]' ).fill( 'Maria Teste Silva' );
	await form.locator( 'input[name="email"]' ).fill( 'maria.teste@example.org' );
	await form.locator( 'input[name="cpf_rf"]' ).fill( '529.982.247-25' );
	const consent = form.locator( 'input[name="ffc_lgpd_consent"]' );
	if ( await consent.count() ) {
		await consent.check( { force: true } );
	}
	await answerCaptcha( form );
	const download = page.waitForEvent( 'download', { timeout: 60000 } ).catch( () => null );
	await form.locator( '[type="submit"]' ).click();
	const file = await download;
	let head = '';
	if ( file ) {
		const bytes = readFileSync( await file.path() );
		head = bytes.subarray( 0, 5 ).toString( 'latin1' );
		check( '%PDF-' === head && bytes.length > 1000, 'the browser produced a PDF', `${ file.suggestedFilename() }, ${ bytes.length } bytes` );
	} else {
		check( false, 'the browser produced a PDF', 'no download within 60 s' );
		console.log( ( await page.locator( '.ffc-form-wrapper' ).innerText().catch( () => '' ) ).replace( /\s+/g, ' ' ).slice( 0, 600 ) );
	}
	const link = await page.locator( '.ffc-success-where-is-file, .ffc-form-wrapper' ).first()
		.evaluate( ( el ) => ( el.closest( '.ffc-form-wrapper' ) || el ).innerText.match( /https?:\/\/\S+#token=[a-f0-9]+/ )?.[ 0 ] || '' )
		.catch( () => '' );
	check( '' !== link, 'the success card gives a verification link' );
	check( 0 === errors.length, 'no error from the plugin on the form page', errors.join( ' | ' ) );

	console.log( 'Verification page' );
	errors.length = 0;
	if ( link ) {
		await page.goto( link );
		await page.waitForLoadState( 'networkidle' );
		const valid = await page.locator( '.ffc-verification-container .ffc-status-badge-success' )
			.waitFor( { timeout: 20000 } ).then( () => true, () => false );
		check( valid, 'the certificate verifies as valid' );
	} else {
		await page.goto( m.pages.verification );
		await page.waitForLoadState( 'networkidle' );
	}
	check( await page.locator( '.ffc-verification-container' ).count() > 0, 'the verification page renders' );
	check( 0 === errors.length, 'no error from the plugin on the verification page', errors.join( ' | ' ) );
	await context.close();
}

// 3. Book a slot on the personal calendar.
{
	console.log( 'Personal calendar' );
	const { context, page, errors } = await visit( browser );
	await page.goto( m.pages.calendar );
	await page.waitForLoadState( 'networkidle' );
	// The first open day after today, so the run never races the clock past
	// today's last slot.
	const day = page.locator( '.ffc-day:not(.ffc-disabled):not(.ffc-past):not(.ffc-other-month)' ).nth( 1 );
	const opened = await day.waitFor( { timeout: 15000 } ).then( () => true, () => false );
	if ( check( opened, 'the calendar shows an open day' ) ) {
		await day.click();
		const slot = page.locator( '.ffc-timeslot' ).first();
		if ( check( await slot.waitFor( { timeout: 15000 } ).then( () => true, () => false ), 'the day lists its slots' ) ) {
			await page.waitForTimeout( HONEYPOT_WAIT_MS );
			await slot.click();
			const form = page.locator( '#ffc-self-scheduling-modal form, form#ffc-booking-form, form:has(#ffc-booking-name)' ).first();
			await form.locator( '#ffc-booking-name' ).fill( 'Maria Teste Silva' );
			await form.locator( '#ffc-booking-email' ).fill( 'maria.teste@example.org' );
			await form.locator( '#ffc-booking-cpf-rf' ).fill( '529.982.247-25' );
			await form.locator( '#ffc-booking-consent' ).check( { force: true } );
			await answerCaptcha( form );
			await form.locator( '[type="submit"]' ).click();
			const confirmed = await page.locator( '.ffc-confirmation-wrapper' )
				.waitFor( { state: 'visible', timeout: 20000 } ).then( () => true, () => false );
			if ( ! check( confirmed, 'the booking is confirmed' ) ) {
				console.log( ( await form.locator( '.ffc-form-messages' ).innerText().catch( () => '' ) ).trim() );
			}
		}
	}
	check( 0 === errors.length, 'no error from the plugin on the calendar page', errors.join( ' | ' ) );
	await context.close();
}

await browser.close();
console.log( failed ? '\nBROWSER SMOKE FAILED' : '\nBROWSER SMOKE PASSED' );
process.exit( failed ? 1 : 0 );
