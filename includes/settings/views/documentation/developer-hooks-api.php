<?php
/**
 * Documentation partial — Developer: Hooks, REST & Forms API.
 *
 * The plugin's developer surface — action/filter hooks, the REST API (two
 * namespaces) and the authenticated Forms API. Reviewed against the code for
 * the functional reorganization (rpgmem/ffcertificate#697).
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Developer: Hooks, REST & Forms API Section -->
<div class="card">
	<h3 id="developer-hooks-api" class="ffc-icon-code"><?php esc_html_e( 'Hooks, REST & Forms API', 'ffcertificate' ); ?></h3>
	<p><?php esc_html_e( 'The plugin\'s developer surface: action/filter hooks to extend behavior, a REST API for integrations, and the authenticated Forms API. For the front-end shortcodes see the Shortcodes reference.', 'ffcertificate' ); ?> <a href="#reference-shortcodes"><?php esc_html_e( 'Shortcodes', 'ffcertificate' ); ?></a>.</p>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'Filters', 'ffcertificate' ); ?></h4>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Filter', 'ffcertificate' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Purpose', 'ffcertificate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr><td><code>ffc_email</code></td><td><?php esc_html_e( 'Last-mile hook on the composed message ( to / subject / body / headers / attachments ) just before send — after the global disable toggle, before the plain-text part is derived.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_email_plain_text</code></td><td><?php esc_html_e( 'Customize or suppress the auto-derived plain-text part (return an empty string for HTML-only).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_scheduling_email</code></td><td><?php esc_html_e( 'Filter the to / subject / body of the audience, reregistration and date-message emails. Personal Calendars appointment emails do not pass through it (use ffc_email).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_mail_queue_active</code></td><td><?php esc_html_e( 'Override detection of the sibling total-mail-queue plugin.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_is_autosave</code></td><td><?php esc_html_e( 'Whether this request is an autosave, which every save handler skips — args ( doing_autosave ), read from DOING_AUTOSAVE.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_certificate_html</code></td><td><?php esc_html_e( 'Rewrite the certificate HTML before it is rendered to PDF.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_allowed_html_tags</code></td><td><?php esc_html_e( 'Adjust the allowed HTML tags in certificate templates.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_qrcode_url</code></td><td><?php esc_html_e( 'Change the URL a certificate QR code encodes.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_record_data</code> / <code>ffc_record_html</code> / <code>ffc_record_filename</code> / <code>ffc_record_template_html</code> / <code>ffc_record_template_file</code></td><td><?php esc_html_e( 'Filter the Record PDF tokens, final HTML, filename, the pool-resolved template HTML, or the legacy template file. Renamed from the ffcertificate_ficha_* family in 6.26.0; the old names stopped firing in 6.28.0.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_ip_resolver_mode</code></td><td><?php esc_html_e( 'Client-IP resolution strategy for ClientIpResolver — "legacy" (default) or "secure" (trusted-proxy + Cloudflare autodetect). Normally set from the IP Diagnostics tab.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_trusted_proxies</code> / <code>ffc_cloudflare_ip_ranges</code></td><td><?php esc_html_e( 'Extend the trusted reverse-proxy CIDRs, or the Cloudflare edge ranges, the secure strategy honours when walking X-Forwarded-For / CF-Connecting-IP.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_ip_trust_private_peer</code></td><td><?php esc_html_e( 'Whether the secure strategy reads CF-Connecting-IP through a private connection address. False by default; the IP Diagnostics tab sets it from the Load balancer in front toggle or the Cloudflare mode.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_ip_shadow_logging</code></td><td><?php esc_html_e( 'Opt in (off by default) to log where the legacy and secure IP strategies diverge, to validate a switch before flipping.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_validate_rf_check_digit</code></td><td><?php esc_html_e( 'Whether validate_rf() also requires the RF check digit, rejecting a mistyped number at the form instead of storing it. Off by default; normally set from Settings → General, and the filter overrides that setting — args ( enforce ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_rest_form_schema</code></td><td><?php esc_html_e( 'Filter the payload of GET /forms/{id}/schema.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_settings_tabs</code></td><td><?php esc_html_e( 'Register a custom settings tab.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_certificate_data</code></td><td><?php esc_html_e( 'The token map used to build the certificate HTML — args ( data, submission_id, submission_row ).', 'ffcertificate' ); ?> <?php esc_html_e( 'Runs after the schedule and the event date are set, so a filter can replace them.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_certificate_signer_ids</code></td><td><?php esc_html_e( 'The signer ids a certificate prints, position (1 to 3) to id, 0 for none; the audience module answers a booking\'s or its calendar\'s signers — args ( ids, form_id, submission ). Runs after ffc_certificate_data.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_form_invite_only</code></td><td><?php esc_html_e( 'Whether a form takes invitations only although its own restriction is off; the audience module answers true for a form a calendar or a booking uses as its post-event form — args ( required, form_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_certificate_filename</code></td><td><?php esc_html_e( 'The certificate PDF filename — args ( filename, form_title, auth_code, submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_pdf_filename</code></td><td><?php esc_html_e( 'Every plugin PDF filename, before the per-type filters — args ( filename, type, entity_id, auth_code ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_qrcode_html</code></td><td><?php esc_html_e( 'The img tag that replaces a certificate {{qr_code}} placeholder — args ( img_html, url, submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_appointment_receipt_template_html</code> / <code>ffc_appointment_receipt_template_file</code></td><td><?php esc_html_e( 'The appointment receipt template: return HTML to replace it — args ( html, schedule_type ) — or point to another file inside the plugin or theme — args ( file ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_appointment_receipt_filename</code> / <code>ffc_appointment_receipt_bg_image</code></td><td><?php esc_html_e( 'The receipt PDF filename — args ( filename, calendar_id, validation_code, appointment ) — and its background image URL — args ( url, appointment, calendar ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_available_slots</code></td><td><?php esc_html_e( 'The bookable slots of a personal calendar\'s day — args ( slots, calendar_id, date, calendar ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_self_scheduling_cancel_appointments_on_delete</code> / <code>ffc_self_scheduling_send_deletion_notification</code></td><td><?php esc_html_e( 'When a calendar is deleted: whether its appointments are cancelled — args ( true, calendar_id, post_id ) — and whether each person is notified — args ( true, appointment ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_user_email_subject</code> / <code>ffc_user_email_recipients</code> / <code>ffc_user_email_body</code></td><td><?php esc_html_e( 'The certificate confirmation email — args ( subject, form_title, form_config ), ( to, form_title, submission_data ) and ( body, to, form_title, submission_data ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_admin_email_recipients</code></td><td><?php esc_html_e( 'Who receives the new-submission admin notification — args ( recipients, form_title, data ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_emit_source_headers</code></td><td><?php esc_html_e( 'Whether to stamp the mail-queue source headers on an email — args ( emit, source_key ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_export_headers</code> / <code>ffc_export_filename</code> / <code>ffc_export_data</code></td><td><?php esc_html_e( 'Submissions CSV exports (admin and public): the header row — args ( headers, include_edit_columns, form_ids ) — the filename — args ( filename, form_ids, status ) — and each batch of rows — args ( rows, form_ids, status ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_settings_before_save</code></td><td><?php esc_html_e( 'The sanitized ffc_settings array before it is written — args ( clean, current ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_settings_page_entry_caps</code></td><td><?php esc_html_e( 'The capabilities that let a user open the Settings page — args ( caps ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_scheduling_settings_tabs</code></td><td><?php esc_html_e( 'Add a tab to the Scheduling settings screen — args ( tabs ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_migrations_registry</code> / <code>ffc_migration_strategies</code></td><td><?php esc_html_e( 'Register a migration card and its strategy on Settings → Data Migrations — args ( migrations ) / ( strategies ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_geofence_location_users</code></td><td><?php esc_html_e( 'Other things that name a GPS location, as display names, so the location cannot be deleted under them — args ( names, location_id ). Audience Calendars answers with the environments linked to the location.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_schedule_exception_form_url</code></td><td><?php esc_html_e( 'The page URL used for a form\'s schedule-exception link — args ( url, form_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_github_updater_enabled</code> / <code>ffc_github_updater_repo</code></td><td><?php esc_html_e( 'Turn off the GitHub update check — args ( true ) — or point it at another repository — args ( repo ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_create_identity_account</code></td><td><?php esc_html_e( 'Creates the account an identity split moves records onto — args ( null, email ), returns a user id or WP_Error. A filter rather than a direct call because the split and the single account-creation path are in modules that would otherwise depend on each other. It deliberately does NOT resolve the identifier first: the identifier resolves to the account the records are being taken off.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_resolve_identity_account</code></td><td><?php esc_html_e( 'Which account already answers to a set of identifiers — args ( 0, cpf_hash, rf_hash, email ), returns a user id or 0. Read-only: it resolves and never creates, which is what makes it safe to ask BEFORE the filter below. Orphan adoption asks it so the screen can say whether a login was opened or merely matched.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_adopt_identity_account</code></td><td><?php esc_html_e( 'The account for a set of identifiers: the one that answers to them, or a new one, with every unlinked record carrying them adopted into it — args ( null, cpf_hash, rf_hash, email ), returns a user id or WP_Error. Unlike ffc_create_identity_account it DOES resolve first: an orphan has no account to be taken off, so resolving is the point rather than the thing to avoid.', 'ffcertificate' ); ?></td></tr>
			</tbody>
		</table>
	</div>

	<div class="ffc-doc-example" id="developer-contracts">
		<h4><?php esc_html_e( 'Contracts with other plugins', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'Filters another plugin calls to read from this one, inside the same request. Each contract has a version filter: ask it first, and call the others only when it answers 1 or more, so nothing is called that nobody answers.', 'ffcertificate' ); ?></p>

		<h5 class="ffc-doc-contract-title ffc-icon-user"><?php esc_html_e( 'Identity', 'ffcertificate' ); ?></h5>
		<dl class="ffc-doc-hook">
			<dt><code>ffc_identity_api</code></dt>
			<dd>
				<p><?php esc_html_e( 'The version of the identity contract.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>0</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'This plugin\'s version: 1 today.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
			<dt><code>ffc_resolve_identity_user</code></dt>
			<dd>
				<p><?php esc_html_e( 'Which existing account a CPF, an RF or an e-mail belongs to.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>0, kind, value</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'A user id, or 0 when nothing matches.', 'ffcertificate' ); ?></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Note', 'ffcertificate' ); ?></span> <?php esc_html_e( 'kind is cpf, rf or email; value is the plain value, with or without a mask.', 'ffcertificate' ); ?></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Note', 'ffcertificate' ); ?></span> <?php esc_html_e( 'The hash is made inside this plugin and never handed back. An invalid value answers 0, like no match. It never creates an account.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
			<dt><code>ffc_external_activity_retention_days</code></dt>
			<dd>
				<p><?php esc_html_e( 'How long the activity log keeps another plugin\'s entries.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>0</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'Days; 0 while the log or the "Entries from other plugins" item is off.', 'ffcertificate' ); ?></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Note', 'ffcertificate' ); ?></span> <?php esc_html_e( 'A busy site can end an entry sooner through the log\'s record limit, so keep your own records no longer than this.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
			<dt><code>ffc_external_activity_labels</code></dt>
			<dd>
				<p><?php esc_html_e( 'Names another plugin\'s actions in the activity log.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>array( action => label )</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'The same array, with your labels added.', 'ffcertificate' ); ?></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Note', 'ffcertificate' ); ?></span> <?php esc_html_e( 'A stored action is external_<source>_<action>; one with no name shows its code in words.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
		</dl>

		<h5 class="ffc-doc-contract-title ffc-icon-calendar"><?php esc_html_e( 'Audience calendars', 'ffcertificate' ); ?></h5>
		<p><?php esc_html_e( 'Answers only while the Audience Calendars module is on, and only what a visitor already sees on a public calendar: never a person, a private or inactive calendar, or a cancelled booking.', 'ffcertificate' ); ?></p>
		<dl class="ffc-doc-hook">
			<dt><code>ffc_audience_api</code></dt>
			<dd>
				<p><?php esc_html_e( 'The version of the audience-calendar contract.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>0</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'This plugin\'s version: 1 today; 0 while the module is off.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
			<dt><code>ffc_audience_catalogue</code></dt>
			<dd>
				<p><?php esc_html_e( 'What can be picked: the calendars, their spaces and the audiences.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>array()</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'schedules (id, name, spaces) and audiences (id, name, colour, parent_id), active only.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
			<dt><code>ffc_audience_events</code></dt>
			<dd>
				<p><?php esc_html_e( 'The active bookings of a date range.', 'ffcertificate' ); ?></p>
				<ul class="ffc-doc-hook-facts">
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Arguments', 'ffcertificate' ); ?></span> <code>array(), query</code></li>
					<li><span class="ffc-doc-hook-label"><?php esc_html_e( 'Return value', 'ffcertificate' ); ?></span> <?php esc_html_e( 'A list of events, by first day in the range and then start time.', 'ffcertificate' ); ?></li>
				</ul>
			</dd>
		</dl>
		<table class="widefat striped ffc-doc-fields">
			<thead><tr><th scope="col"><?php esc_html_e( 'Query key', 'ffcertificate' ); ?></th><th scope="col"><?php esc_html_e( 'Meaning', 'ffcertificate' ); ?></th></tr></thead>
			<tbody>
				<tr><td><code>start_date</code></td><td><?php esc_html_e( 'First day, Y-m-d. Required.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>end_date</code></td><td><?php esc_html_e( 'Last day, Y-m-d; the first day when absent. A longer range is cut to 31 days.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>schedule_ids</code></td><td><?php esc_html_e( 'Calendars to read; empty means every public calendar.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>space_ids</code></td><td><?php esc_html_e( 'Spaces to read; empty means every space.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>audience_ids</code></td><td><?php esc_html_e( 'Audiences to read, each with its sub-audiences; empty means every booking.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>limit</code></td><td><?php esc_html_e( 'Most events answered; at most 50.', 'ffcertificate' ); ?></td></tr>
			</tbody>
		</table>
		<table class="widefat striped ffc-doc-fields">
			<thead><tr><th scope="col"><?php esc_html_e( 'Event field', 'ffcertificate' ); ?></th><th scope="col"><?php esc_html_e( 'Meaning', 'ffcertificate' ); ?></th></tr></thead>
			<tbody>
				<tr><td><code>id / schedule_id / schedule_name</code></td><td><?php esc_html_e( 'The booking and its calendar.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>space</code></td><td><?php esc_html_e( 'id, name and colour of the space.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>title</code></td><td><?php esc_html_e( 'The booking\'s description, as plain text.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>all_day</code></td><td><?php esc_html_e( 'Whether it takes the whole day.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>days</code></td><td><?php esc_html_e( 'Every day it books, Y-m-d, skipped days left out: a booking of several days is one event.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>times</code></td><td><?php esc_html_e( 'Each day\'s hours: day => start and end, H:i.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>audiences</code></td><td><?php esc_html_e( 'id, name and colour of each audience it is for.', 'ffcertificate' ); ?></td></tr>
			</tbody>
		</table>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'Actions', 'ffcertificate' ); ?></h4>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Action', 'ffcertificate' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Fires', 'ffcertificate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr><td><code>ffc_after_submission_save</code></td><td><?php esc_html_e( 'After a submission is saved — args ( submission_id, form_id, submission_data, user_email ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_after_submission_update</code> / <code>ffc_after_submission_delete</code></td><td><?php esc_html_e( 'After a submission is edited — args ( submission_id, update_data ) — or deleted — args ( submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_after_appointment_create</code> / <code>ffc_appointment_cancelled</code></td><td><?php esc_html_e( 'Personal Calendars appointment lifecycle — args ( appointment_id, data, calendar ) on create, ( appointment_id, appointment, reason, cancelled_by ) on cancel.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_audience_booking_created</code> / <code>ffc_audience_booking_cancelled</code></td><td><?php esc_html_e( 'Audience booking lifecycle — args ( booking_id ) on create, ( booking_id, reason, context ) on cancel; context is empty for one booking and names the ids and dates of a weekly series cancelled together.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_audience_booking_changed</code></td><td><?php esc_html_e( 'After an audience booking is edited or moved, under the same id — args ( booking_id, before ); before holds its space, dates, hours and description as they were.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_short_redirect</code></td><td><?php esc_html_e( 'Before a short-URL redirect is sent — args ( record, target_url, redirect_type ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_export_completed</code></td><td><?php esc_html_e( 'After a submissions CSV export finishes (admin or public) — args ( job_id, file, rows, job ). The other exports do not fire it. Renamed from ffcertificate_csv_export_completed in 6.17.0.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_adopt_orphaned_identity_records</code></td><td><?php esc_html_e( 'After a person is resolved to a WordPress user, so a module can claim its own records that carry the same CPF/RF hash and no user yet — args ( cpf_hash, rf_hash, user_id ). Submissions and appointments are adopted directly; recruitment candidacies subscribe to this.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_grant_certificate_capabilities</code></td><td><?php esc_html_e( 'Per account repaired by the "Restore Access to Owned Certificates" migration — args ( user_id ). An action rather than a direct call because the migration and the capability owner are in modules that would otherwise depend on each other.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_submission_save</code></td><td><?php esc_html_e( 'Before a public submission is stored — args ( form_id, submission_data, user_email, form_config ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_submission_update</code> / <code>ffc_before_submission_delete</code></td><td><?php esc_html_e( 'Before a submission is edited — args ( submission_id, email, data ) — or permanently deleted — args ( submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_submission_trashed</code> / <code>ffc_submission_restored</code></td><td><?php esc_html_e( 'A submission moved to or restored from the trash — args ( submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_after_pdf_generation</code></td><td><?php esc_html_e( 'After a certificate\'s PDF payload is built — args ( pdf_data, submission_id ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_email_send</code></td><td><?php esc_html_e( 'Before the certificate confirmation email is composed — args ( submission_id, user_email, form_id, form_config ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_appointment_create</code></td><td><?php esc_html_e( 'Before a personal-calendar appointment is stored, outside its transaction; status is the one requested — args ( data, calendar ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_self_scheduling_appointment_created_email</code> / <code>…_confirmed_email</code> / <code>…_cancelled_email</code> / <code>…_waitlisted_email</code> / <code>…_promoted_email</code> / <code>…_reminder_email</code> / <code>…_admin_notification</code></td><td><?php esc_html_e( 'Triggers for the Personal Calendars emails; the plugin\'s own email handler listens to them — args ( appointment, calendar ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_audience_booking_create</code></td><td><?php esc_html_e( 'Before an audience booking is stored — args ( booking_data ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_audience_created</code></td><td><?php esc_html_e( 'After an audience (group) is created — args ( audience_id, data ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_audience_register_capabilities</code></td><td><?php esc_html_e( 'While the Audience module registers its capabilities — no args.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_form_cache_purged</code></td><td><?php esc_html_e( 'After a form\'s cached data is purged — args ( form_id, reason ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_settings_saved</code></td><td><?php esc_html_e( 'After the ffc_settings option is saved — args ( clean ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_before_data_deletion</code></td><td><?php esc_html_e( 'Before a Danger Zone data deletion runs — args ( target, reset_counter ).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>ffc_log_external_activity</code></td><td><?php esc_html_e( 'Writes an entry from another plugin into the activity log, on the "Entries from other plugins" audit item — args ( source, action, context, user_id ). Source and action are lowercase slugs of up to 40 characters, and anything else writes nothing; context goes through the same encryption as this plugin\'s entries; user_id defaults to the signed-in user.', 'ffcertificate' ); ?></td></tr>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Signatures vary — check the source for the exact argument list before hooking.', 'ffcertificate' ); ?></p>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'CSV exports (shared batched engine)', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'Every data export in the plugin (submissions, public forms, url-shortener, activity log, audience bookings, appointments, reregistration) flows through one shared, timeout-safe engine rather than a bespoke exporter. A source implements the export contract (auth, columns, filename, and a keyset-paged fetch), and one AJAX trio (start → batch × N → download) drives it over a temp file — safe for large datasets on shared hosts where the request time limit cannot be raised.', 'ffcertificate' ); ?></p>
		<ul>
			<li><?php esc_html_e( 'Rows are fetched by keyset (id-descending), so a long export is stable across concurrent inserts — the order is by id, not the on-screen sort.', 'ffcertificate' ); ?></li>
			<li><?php esc_html_e( 'The completion action', 'ffcertificate' ); ?> <code>ffc_export_completed</code> <?php esc_html_e( 'fires when a submissions export finishes; the other exports do not fire it.', 'ffcertificate' ); ?></li>
			<li><?php esc_html_e( 'Exports that decrypt PII write their temp file under a protected uploads directory (Deny-from-all on Apache), with random filenames, unlinked after download and swept daily. On nginx that path must be denied at the server block.', 'ffcertificate' ); ?></li>
		</ul>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'REST API', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'Every endpoint lives under', 'ffcertificate' ); ?> <code>ffc/v1</code>. <?php esc_html_e( 'Auth ranges from public, to logged-in, to capability-gated.', 'ffcertificate' ); ?></p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Endpoint', 'ffcertificate' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Auth', 'ffcertificate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr><td><code>GET /ffc/v1/forms/{id}/schema</code></td><td><?php esc_html_e( 'Public — read-only form structure.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/verify</code></td><td><?php esc_html_e( 'Public (rate-limited). Returns the certificate with personal data masked, without the fields the verification page hides.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/forms/{id}/submit</code></td><td><?php esc_html_e( 'Authenticated — Application Password + ffc_submit_forms_api. Runs the same checks as the public form; see the Forms API below.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/calendars</code> · <code>…/{id}</code> · <code>…/{id}/slots</code></td><td><?php esc_html_e( 'Public (IP rate-limited). A private calendar answers only a logged-in user or one with the scheduling bypass.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/calendars/{id}/appointments</code></td><td><?php esc_html_e( 'Authenticated — ffc_manage_appointments. Staff book on behalf of a person: the booking belongs to the account matched or created from the CPF/RF and email sent, and the activity log records who booked it. The public booking form does not use this route.', 'ffcertificate' ); ?> <?php esc_html_e( 'Body: date (Y-m-d), time (H:i), name, email, cpf_rf and consent (true), plus optional phone, notes, custom_data, consent_text and confirm_override. A per-account limit (300/hour, 2000/day) applies instead of the per-address one.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET</code> / <code>DELETE /ffc/v1/appointments/{id}</code></td><td><?php esc_html_e( 'Read or cancel one appointment — its owner, a holder of ffc_manage_appointments, or the scheduling bypass on its calendar. Cancelling keeps the calendar\'s rules unless the caller bypasses them; DELETE takes an optional reason in the body. A refusal answers 400, 403, 404 or 409.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/user/certificates</code> · <code>…/appointments</code> · <code>…/reregistrations</code> · <code>…/summary</code> · <code>…/audience-bookings</code> · <code>…/joinable-groups</code> · <code>GET</code> / <code>PUT /ffc/v1/user/profile</code></td><td><?php esc_html_e( 'Logged-in (own data).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/user/change-password</code> · <code>…/privacy-request</code> · <code>…/audience-group/join</code> · <code>…/audience-group/leave</code> · <code>…/audience-group/leave-all</code> · <code>GET …/audience-group/leave-impact</code></td><td><?php esc_html_e( 'Logged-in (acts on the current user).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/audience/bookings</code></td><td><?php esc_html_e( 'Public — anonymous callers get bookings of the schedules they may read, without personal details.', 'ffcertificate' ); ?> <?php esc_html_e( 'The start and end dates must be valid and at most 62 days apart.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/audience/conflicts</code></td><td><?php esc_html_e( 'Booking access, as for creating a booking — the people and audiences named are checked the way a booking checks them, at most 500 of each; the environment must belong to a schedule the caller may read; only bookings in readable schedules are reported; and names reach only a caller who may book people by name.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>POST /ffc/v1/audience/bookings</code> · <code>DELETE …/bookings/{id}</code> · <code>PUT …/bookings/{id}</code></td><td><?php esc_html_e( 'Logged-in — creating needs ffc_view_own_audience_bookings (or the scheduling bypass); cancelling needs ownership of the booking or the bypass.', 'ffcertificate' ); ?> <?php esc_html_e( 'Editing needs what cancelling needs. Without a date it changes the description; with one it moves the booking within its calendar through the checks a new booking passes. A booking whose first day has come changes its description only.', 'ffcertificate' ); ?> <?php esc_html_e( 'A booking names only audiences the caller belongs to, unless the caller holds manage_options, ffc_bypass_audiences or ffc_manage_audiences, who may also book individual users.', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/submissions</code> · <code>…/{id}</code> · <code>GET /ffc/v1/certificates/calendar</code></td><td><?php esc_html_e( 'ffc_view_certificates. Personal data stays masked unless the caller may reveal it and sends reveal=1, a read written to the activity log. The list takes page, per_page (1–100), status (publish or a quiz status) and search, and sends X-WP-Total and X-WP-TotalPages; the calendar takes year and month.', 'ffcertificate' ); ?></td></tr>
					<tr><td><code>POST /ffc/v1/operator/certificates</code> · <code>GET .../{id}/pdf</code></td><td><?php esc_html_e( 'Operator — issuing needs an Application Password + ffc_manage_certificates. The PDF route needs only a login: the certificate\'s owner, or a holder of ffc_view_certificates_pii (audited).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/short-urls/{code}/qr</code></td><td><?php esc_html_e( 'Read tier — Application Password + ffc_view_url_shortener. Returns the short URL\'s QR Code as base64 (png/svg).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>…/ffc/v1/recruitment/*</code></td><td><?php esc_html_e( 'Recruitment capabilities (manage / import / call / delete).', 'ffcertificate' ); ?></td></tr>
				<tr><td><code>GET /ffc/v1/recruitment/me/recruitment</code></td><td><?php esc_html_e( 'Logged-in — the current candidate\'s own recruitment data.', 'ffcertificate' ); ?></td></tr>
			</tbody>
		</table>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'Forms API', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'The authenticated read slice of ffc/v1, gated by the ffc_view_forms_api capability (via a WordPress Application Password or a same-origin cookie):', 'ffcertificate' ); ?></p>
		<ul>
			<li><code>GET /ffc/v1/forms</code> — <?php esc_html_e( 'paginated list (use', 'ffcertificate' ); ?> <code>?per_page=20&amp;page=1</code>, <?php esc_html_e( 'per_page capped at 100). Returns id, title, status, dates and link.', 'ffcertificate' ); ?></li>
			<li><code>GET /ffc/v1/forms/{id}</code> — <?php esc_html_e( 'one form\'s metadata.', 'ffcertificate' ); ?></li>
			<li><code>GET /ffc/v1/forms/{id}/schema</code> — <?php esc_html_e( 'public; the field structure ( name, label, type, required, options ) integrations need to build a matching form.', 'ffcertificate' ); ?></li>
			<li><code>POST /ffc/v1/forms/{id}/submit</code> — <?php esc_html_e( 'submit a form. Needs ffc_submit_forms_api, which existing holders of ffc_view_forms_api received automatically on update. The JSON body carries the form\'s fields and ffc_lgpd_consent set to 1; the checks are the public form\'s: only the fields the form defines are stored, hidden fields keep the form\'s value, field rules, password, allowlist, denylist and ticket restrictions, quiz scoring and the per-form limits all apply, and the authentication code is always generated by the plugin. There is no captcha or form nonce, since the Application Password is the proof, and no per-address limit, since every request comes from the integration\'s server: a per-account limit (300/hour, 2000/day) applies instead. The public form itself does not use this route. When the CPF/RF already holds a certificate that is not the caller\'s own, its link goes to the address stored on it and the response carries reprint set to true and that notice, never the code.', 'ffcertificate' ); ?></li>
		</ul>
		<pre><code>curl -u user:app_password "https://example.com/wp-json/ffc/v1/forms?per_page=20&amp;page=1"</code></pre>
		<p><?php esc_html_e( 'Dates are in ISO 8601 with the site\'s offset (submission_date_iso, created_at_iso, date_iso, modified_iso, revoked_at_iso). The unix-seconds and site-local fields they replaced were removed in 7.0.0. A refused request (429) sends Retry-After.', 'ffcertificate' ); ?></p>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'Operator API (authenticated issuance)', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'An authenticated write API for issuance: a field-operator app issues certificates over WordPress Application Passwords (HTTP Basic auth, so capability checks work with no nonce). Added in 6.18.0.', 'ffcertificate' ); ?></p>
		<ul>
			<li><code>POST /ffc/v1/operator/certificates</code> — <?php esc_html_e( 'issue a certificate. The JSON body carries form_id plus the form\'s fields; only the fields the form defines are stored, a hidden field keeps the form\'s value, the required-field, CPF-RF, e-mail and field-rule checks apply, the authentication code is always generated by the plugin, and no client address is recorded, since the request comes from the operator and not the participant. Gated by ffc_manage_certificates (admins pass via manage_options). Returns the submission id, the formatted authentication code and the PDF endpoint URL.', 'ffcertificate' ); ?></li>
			<li><code>GET /ffc/v1/operator/certificates/{id}/pdf</code> — <?php esc_html_e( 'fetch a certificate\'s PDF payload (HTML + assets, rendered to PDF client-side — the plugin has no server-side PDF binary). Any logged-in user may call it; the owner receives their own certificate, a holder of ffc_view_certificates_pii (or an administrator) receives any certificate and the read is written to the activity log, and anyone else, or a record that is not an issued certificate, gets the same 404 as an id that does not exist.', 'ffcertificate' ); ?></li>
		</ul>
		<?php ob_start(); ?>
			<p>
				<?php esc_html_e( 'Those defend the anonymous public form. The operator endpoint is authenticated and capability-gated, so the gate itself is the control; a generous per-operator rate-limit (300/hour, 2000/day) stays on only as a runaway guard. Per-IP limits are deliberately omitted because many field operators legitimately share one office IP.', 'ffcertificate' ); ?>
			</p>
		<?php
		\FreeFormCertificate\Core\AdminNotice::callout(
			'info',
			(string) ob_get_clean(),
			array( 'title' => __( 'Why no captcha / geofence / per-IP limit here?', 'ffcertificate' ) )
		);
		?>
		<pre><code>curl -u operator:app_password -H "Content-Type: application/json" -d '{"form_id":12,"name":"Jane Doe","cpf_rf":"52998224725","email":"jane@example.com"}' "https://example.com/wp-json/ffc/v1/operator/certificates"</code></pre>

		<h4><?php esc_html_e( 'Short URL QR Code (base64)', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'Fetch a short URL\'s QR Code for reuse in an external automation (e.g. N8N). Cap-gated by ffc_view_url_shortener via an Application Password. The QR encodes the short URL itself, so scans are click-counted, and PNGs are served from the same database cache the admin uses.', 'ffcertificate' ); ?></p>
		<ul>
			<li><code>GET /ffc/v1/short-urls/{code}/qr</code> — <?php esc_html_e( 'returns JSON', 'ffcertificate' ); ?> <code>{ code, short_url, format, mime, data_base64 }</code>. <?php esc_html_e( 'Query args:', 'ffcertificate' ); ?> <code>format=png|svg</code> (<?php esc_html_e( 'default png', 'ffcertificate' ); ?>), <code>size</code> (100–1000, <?php esc_html_e( 'default 300', 'ffcertificate' ); ?>). <?php esc_html_e( '404 for an unknown code.', 'ffcertificate' ); ?></li>
		</ul>
		<pre><code>curl -u user:app_password "https://example.com/wp-json/ffc/v1/short-urls/abc123/qr?format=png"</code></pre>
	</div>
</div>
