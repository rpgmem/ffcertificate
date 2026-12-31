<?php
/**
 * Documentation partial — Configuration: General.
 *
 * The Settings → General tab: appearance and code-editor theme, auto-delete,
 * the RF check-digit switch, date/time formats, institutional address, CSV
 * download URL and branding logos. Part of the functional
 * reorganization (rpgmem/ffcertificate#697). The QR-code defaults moved to
 * their own tab with the QR design (#1563) and are documented with the token.
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Configuration: General Section -->
<div class="card">
	<h3 id="config-general" class="ffc-icon-settings"><?php esc_html_e( 'General', 'ffcertificate' ); ?></h3>

	<p><?php esc_html_e( 'Settings → General holds the plugin-wide basics.', 'ffcertificate' ); ?></p>

	<table class="widefat striped">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Setting', 'ffcertificate' ); ?></th>
				<th scope="col"><?php esc_html_e( 'What it does', 'ffcertificate' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<tr><td><strong><?php esc_html_e( 'Dark Mode', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'Off, On (always dark), or Auto (follow the operating system). Applies to the plugin\'s admin screens and to what it shows visitors: the public forms, the user dashboard and the scheduling, audience and recruitment shortcodes. Certificates and other PDFs are always light.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'Dark Mode in the Code Editor', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'Colours of the certificate HTML editor on the form screen: Off (always light), On (always dark) or Auto (follows Dark Mode). On is the default.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'Auto-delete old submissions', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'Off by default. When switched on, the daily cleanup permanently deletes published submissions older than the "Delete after (days)" window (default 365).', 'ffcertificate' ); ?> <?php esc_html_e( 'Turning it on asks for confirmation, and changing it or its window needs the Danger Zone capability.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'RF check digit', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'Off by default. When on, forms and the recruitment CSV import reject an RF whose check digit does not match. Before turning it on, run the identity audit on the Data Migrations tab to see how many stored RFs would fail.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'Address lookup by CEP', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'Off by default. When on, the reregistration form and the admin user screen look a typed CEP up with ViaCEP or BrasilAPI (the primary provider is chosen here; the other is asked only when the primary is unreachable) and fill street, neighbourhood, city and UF. The request goes from the server, each answer is cached for 30 days and each IP address is limited to 30 lookups every 10 minutes. The Test button asks both providers without the cache.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'Main Address', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'The institutional address; fills the {{main_address}} token in certificate and appointment templates.', 'ffcertificate' ); ?></td></tr>
			<tr><td><strong><?php esc_html_e( 'CSV Download Page URL', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'The base URL of the page hosting the [ffc_csv_download] shortcode. When set, the form editor shows the full operator link instead of just the query string.', 'ffcertificate' ); ?> <?php esc_html_e( 'The operator access of an audience event opens on the same page.', 'ffcertificate' ); ?> <a href="#forms-public-operator-access"><?php esc_html_e( 'See Public Operator Access.', 'ffcertificate' ); ?></a></td></tr>
			<tr><td><strong><?php esc_html_e( 'Branding logos', 'ffcertificate' ); ?></strong></td><td><?php esc_html_e( 'A government / institution logo and an organization logo, picked from the Media Library. They fill the {{logo_gov}} and {{logo_org}} placeholders in the default Record and appointment-receipt templates; a generic placeholder is used when empty.', 'ffcertificate' ); ?></td></tr>
		</tbody>
	</table>

	<h4><?php esc_html_e( 'Date & time formats', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Pick from a catalog of presets (or a custom PHP date/time pattern) for how dates and times render across the plugin — the {{submission_date}} and {{print_date}} tokens, emails and PDFs. Defaults are d/m/Y and H:i. Separate optional overrides let the PDF use a different date/time format from the rest of the plugin (leave them on "Inherit" to reuse the general format).', 'ffcertificate' ); ?> <?php esc_html_e( 'The same formats apply on the admin screens, in the CSV exports, on the user dashboard, in the audience calendars and in the signed QR code verifier, offline included. Calendar day headings are the one exception: they write the month by name, in the site language.', 'ffcertificate' ); ?></p>
	<p class="description"><?php esc_html_e( 'All rendering goes through the plugin\'s date helper, so changing the site timezone re-renders correctly with no data migration.', 'ffcertificate' ); ?></p>
</div>
