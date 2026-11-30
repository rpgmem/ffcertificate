<?php
/**
 * Files outside the data layer that use $wpdb (#3030), each with its reason (#3050).
 *
 * A reason opens with one of three kinds, which DataLayerWpdbTest::KINDS owns:
 *   data-layer      — the file owns its table but its name is not one the guard
 *                     reads; the fix is a rename, made when a PR already touches it.
 *   cross-module    — one operation reads or writes several modules' tables, so
 *                     splitting it across Readers would add module-boundary edges.
 *   wordpress-table — a WordPress core table, or its meta keys, with no API for
 *                     the job.
 *
 * Regenerate after a file stops using $wpdb:
 *   FFC_UPDATE_DIRECT_WPDB_BASELINE=1 vendor/bin/phpunit --filter DataLayerWpdb
 * A new file is added here by hand, with its reason; the regeneration refuses one without.
 */

return array(
	'includes/admin/class-ffc-admin-user-columns.php' => 'wordpress-table: rewrites WP_User_Query FROM and ORDER BY against the users table to sort by the plugin counts.',
	'includes/admin/class-ffc-csv-exporter.php' => 'wordpress-table: reaps the transients of abandoned CSV export jobs from the options table by LIKE.',
	'includes/admin/class-ffc-html-refs-notice.php' => 'wordpress-table: scans postmeta by LIKE for certificate layouts that still reference html/ files.',
	'includes/admin/class-ffc-identity-merge-preview-ajax-endpoint.php' => 'cross-module: names the identity stores of every module, reading only the table prefix to show them.',
	'includes/audience/class-ffc-audience-admin-dashboard.php' => 'cross-module: counts personal-calendar appointments and calendar posts; a Reader call would add an Audience>Repositories edge.',
	'includes/audience/class-ffc-audience-booking-rules.php' => 'data-layer: builds the SQL fragment AudienceBookingReader runs, using $wpdb for esc_like() only.',
	'includes/audience/class-ffc-audience-query-service.php' => 'data-layer: the audience module query object over its own tables.',
	'includes/core/class-ffc-activity-log-instants.php' => 'data-layer: converts the activity log own timestamps, one statement per offset stretch.',
	'includes/core/class-ffc-activity-log.php' => 'data-layer: owns the ffc_activity_log table, its writes, reads and retention.',
	'includes/core/class-ffc-auth-code-service.php' => 'cross-module: checks an auth code is unique across the submissions, appointments, reregistration and terminal tables.',
	'includes/core/class-ffc-named-lock.php' => 'data-layer: a database primitive (GET_LOCK / RELEASE_LOCK), like DatabaseTransaction.',
	'includes/date-messages/class-ffc-announcement-source.php' => 'wordpress-table: selects the recipients from the users table.',
	'includes/date-messages/class-ffc-birthday-source.php' => 'wordpress-table: reads birthdays from usermeta joined to users.',
	'includes/date-messages/class-ffc-delivery-log.php' => 'data-layer: owns the date-message delivery log table.',
	'includes/date-messages/class-ffc-digest.php' => 'wordpress-table: selects the digest recipients from the users table.',
	'includes/date-messages/class-ffc-opt-out.php' => 'cross-module: reads the opt-out from the user-dashboard profiles table.',
	'includes/date-messages/class-ffc-site-membership.php' => 'wordpress-table: reads the site capabilities key from usermeta (get_blog_prefix()).',
	'includes/frontend/class-ffc-access-restriction-checker.php' => 'wordpress-table: claims a single-use ticket atomically with INSERT IGNORE on the unique option_name, and sweeps expired claims by LIKE.',
	'includes/frontend/class-ffc-csv-download-validator.php' => 'wordpress-table: counts a public CSV download with one conditional UPDATE on postmeta, which is what makes the limit atomic.',
	'includes/frontend/class-ffc-schedule-exception-session.php' => 'wordpress-table: claims a schedule exception atomically with INSERT IGNORE on the unique option_name, and sweeps expired claims by LIKE.',
	'includes/integrations/class-ffc-ip-geolocation.php' => 'wordpress-table: flushes its cached lookups (transients) from the options table by LIKE.',
	'includes/maintenance/class-ffc-candidacy-merge.php' => 'cross-module: merges a candidacy across the recruitment and identity stores in one operation.',
	'includes/maintenance/class-ffc-identity-account-facts.php' => 'cross-module: reads an account facts from every identity store.',
	'includes/maintenance/class-ffc-identity-agreement.php' => 'cross-module: compares the identity stores of every module.',
	'includes/maintenance/class-ffc-identity-check-digit-scan.php' => 'cross-module: scans the identifiers of every identity store.',
	'includes/maintenance/class-ffc-identity-finding-verdicts.php' => 'cross-module: reads the findings across the identity stores.',
	'includes/maintenance/class-ffc-identity-merge.php' => 'cross-module: merges two identities across every store in one operation.',
	'includes/maintenance/class-ffc-identity-record-names.php' => 'cross-module: reads the record names of every identity store.',
	'includes/maintenance/class-ffc-identity-relink.php' => 'cross-module: relinks records across every identity store.',
	'includes/maintenance/class-ffc-identity-repair.php' => 'cross-module: repairs the identity columns of every store.',
	'includes/maintenance/class-ffc-identity-split.php' => 'cross-module: splits an identity across every store.',
	'includes/maintenance/class-ffc-identity-stores.php' => 'cross-module: the list of identity stores, one per module, and what each holds.',
	'includes/privacy/class-ffc-privacy-erasers.php' => 'cross-module: erases a data subject from every module table, the WordPress GDPR eraser.',
	'includes/privacy/class-ffc-privacy-exporters.php' => 'cross-module: exports a data subject from every module table, the WordPress GDPR exporter.',
	'includes/privacy/class-ffc-privacy-subject.php' => 'cross-module: builds the prepared ownership predicate the exporters and erasers run on every module table.',
	'includes/recruitment/class-ffc-csv-staging-service.php' => 'data-layer: owns the recruitment import staging tables.',
	'includes/reregistration/class-ffc-reregistration-import-staging-service.php' => 'data-layer: owns the reregistration import staging tables.',
	'includes/security/class-ffc-device-limiter.php' => 'data-layer: owns the ffc_device_signals table.',
	'includes/security/class-ffc-rate-limit-logger.php' => 'data-layer: owns the rate-limit log table.',
	'includes/security/class-ffc-rate-limit-stats.php' => 'data-layer: reads the rate-limit tables for the settings statistics.',
	'includes/services/class-ffc-user-identifiers-query-service.php' => 'cross-module: one UNION across the submissions and appointments tables.',
	'includes/services/class-ffc-user-service.php' => 'cross-module: probes a user footprint across four modules tables.',
	'includes/submissions/class-ffc-submission-lifecycle-service.php' => 'wordpress-table: sweeps the migration flags from the options table by LIKE when the submissions are emptied.',
	'includes/user-dashboard/class-ffc-capability-migrator.php' => 'wordpress-table: reads the site capabilities meta key (get_blog_prefix()) to find grant holders.',
	'includes/user-dashboard/class-ffc-user-cleanup.php' => 'cross-module: anonymises a deleted user across every module table (UserCleanup).',
	'includes/user-dashboard/class-ffc-user-creator.php' => 'cross-module: runs one identity statement against the profiles and submissions stores.',
);
