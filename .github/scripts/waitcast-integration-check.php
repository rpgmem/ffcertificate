<?php
/**
 * The contract with WaitCast, checked with both plugins running (#3290).
 *
 * **WHY.** The two plugins meet in PHP, and both sides are defensive: an
 * action nobody fires does nothing, a source that sees an `$api` it does not
 * know registers nothing, a filter nobody answers returns the caller's own
 * default, and a class that is gone fails an `is_callable()` and falls back.
 * So a break on either side is silent, and each side's unit tests stub the
 * other one. This script boots a WordPress with both plugins active and asks
 * WaitCast's own classes what they received from this plugin, and this
 * plugin's classes what they received from WaitCast.
 *
 * **WHO RUNS IT.**
 *   - `waitcast-integration.yml` here, against WaitCast's `develop`, on every
 *     pull request, on `develop` and daily, so a change in either repository
 *     shows up within a day.
 *   - WaitCast's `ffc-integration.yml`, against this repository's `develop`,
 *     with this same file, so the check has one source.
 *   - By hand, with `--read-only`, against a real site: there it writes
 *     nothing and judges only shapes, because the site's settings are the
 *     administrator's.
 *
 * **WHAT IT CHECKS.**
 *   1. Both plugins are loaded: WaitCast's classes exist and `FFC_VERSION` is
 *      defined, and WaitCast sees this plugin as active. With `--write` a
 *      missing one fails, because a CI run that checked nothing must not read
 *      as a pass; read-only, a plugin left inactive is a setting, and the
 *      check says SKIPPED.
 *   2. The booking source (`waitcast_register_booking_sources`): WaitCast's
 *      registry holds `ffc` exactly while Personal Calendars is on, for the
 *      `$api` WaitCast sends, with `absent` and all four booking calls, and a
 *      text that is no booking is answered "not a booking", not "failed".
 *   3. Identity (`ffc_identity_api`, `ffc_resolve_identity_user`): WaitCast's
 *      access control sees the version it speaks, and links the
 *      administrator's e-mail to the administrator's account.
 *   4. The activity log (`ffc_log_external_activity`,
 *      `ffc_external_activity_retention_days`, `ffc_external_activity_labels`):
 *      WaitCast reads the same retention this plugin answers, and every label
 *      WaitCast declares names an action this plugin stores under WaitCast's
 *      source and shows that label.
 *   5. Panel messages (`waitcast_panel_message_panels`,
 *      `waitcast_send_panel_message`): Date Messages gets a panel list in the
 *      version it speaks, and a send with no panel comes back as WaitCast's
 *      own refusal, never as "WaitCast did not answer".
 *   6. The agenda (`ffc_audience_api`, `ffc_audience_catalogue`,
 *      `ffc_audience_events`): WaitCast's agenda is available exactly while
 *      Audience Calendars is on, and the events filter answers a list.
 *   7. Holidays and Dark Mode, which WaitCast reads from this plugin's
 *      options and classes: WaitCast takes its holidays from
 *      `DateBlockingService`, links to the screen that edits them, and lets
 *      this plugin's Dark Mode decide.
 *   8. With `--write` only: a published personal calendar is offered as a
 *      WaitCast booking calendar with terms; a holiday saved here reaches
 *      WaitCast's list with its kind; each Dark Mode value reaches WaitCast;
 *      a public audience calendar with a space reaches the agenda's
 *      catalogue; an announcement reaches a WaitCast panel with its text and
 *      this plugin as its source; an entry WaitCast logs lands in this
 *      plugin's activity log.
 *      Everything written is removed before the script exits.
 *
 * Usage: php waitcast-integration-check.php <wp-root> [--write | --read-only]
 * Exit codes: 0 = every check passed (or skipped, read-only), 1 = a check
 * failed, 2 = usage.
 *
 * @package FreeFormCertificate\CI
 */

declare(strict_types=1);

$ffc_wc_root  = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$ffc_wc_write = in_array( '--write', $argv, true );

if ( '' === $ffc_wc_root || ! is_readable( $ffc_wc_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php waitcast-integration-check.php <wp-root> [--write | --read-only]\n" );
	exit( 2 );
}

echo 'WaitCast integration check (' . ( $ffc_wc_write ? 'write' : 'read-only' ) . ")\n";

// wp_die() on an unreachable database prints its page and exits 0, which
// would read as a pass with nothing checked. Any end before the verdict fails.
$ffc_wc_done = false;
register_shutdown_function(
	static function () use ( &$ffc_wc_done ): void {
		if ( ! $ffc_wc_done ) {
			echo "\n  [FAIL] WordPress ended before the check finished (database unreachable, or a fatal while booting).\n";
			exit( 1 );
		}
	}
);

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
define( 'WP_USE_THEMES', false );
require $ffc_wc_root . '/wp-load.php';

$ffc_wc_failures = 0;

/**
 * Print one result and count a failure.
 *
 * @param bool   $ok     Whether it passed.
 * @param string $label  What was checked.
 * @param string $detail What was seen.
 */
function ffc_wc_report( bool $ok, string $label, string $detail = '' ): void {
	global $ffc_wc_failures;
	if ( ! $ok ) {
		++$ffc_wc_failures;
	}
	printf( "  [%s] %s%s\n", $ok ? 'OK' : 'FAIL', $label, '' === $detail ? '' : ': ' . $detail );
}

/**
 * Print the verdict and exit.
 *
 * @return never
 */
function ffc_wc_finish(): void {
	global $ffc_wc_failures, $ffc_wc_done;
	$ffc_wc_done = true;
	echo 0 === $ffc_wc_failures ? "\nINTEGRATION PASSED\n" : "\nINTEGRATION FAILED ({$ffc_wc_failures})\n";
	exit( 0 === $ffc_wc_failures ? 0 : 1 );
}

// 1. Both plugins are loaded. On a real site (read-only) a plugin that is not
// active is the administrator's choice, so the check skips; in CI, where the
// workflow activated both, a missing one fails.
$ffc_wc_classes = array(
	'\WaitCast\Plugin',
	'\WaitCast\Bookings\Sources',
	'\WaitCast\Bookings\Booker',
	'\WaitCast\Access\Identity',
	'\WaitCast\Access\AccountLink',
	'\WaitCast\Access\Retention',
	'\WaitCast\Access\Capture',
	'\WaitCast\Panel\Messages',
	'\WaitCast\Content\Agenda',
	'\WaitCast\Model\Holidays',
	'\WaitCast\Admin\Theme',
	'\WaitCast\Admin\LocationsPage',
);
$ffc_wc_missing = array_values( array_filter( $ffc_wc_classes, static fn( string $c ): bool => ! class_exists( $c ) ) );
if ( ! $ffc_wc_write && ( array() !== $ffc_wc_missing || ! defined( 'FFC_VERSION' ) ) ) {
	echo "  SKIPPED: WaitCast and Free Form Certificate are not both active on this site.\n";
	$ffc_wc_done = true;
	exit( 0 );
}
ffc_wc_report( array() === $ffc_wc_missing, 'WaitCast is loaded', array() === $ffc_wc_missing ? '' : 'missing ' . implode( ', ', $ffc_wc_missing ) );
ffc_wc_report( defined( 'FFC_VERSION' ), 'Free Form Certificate is loaded', defined( 'FFC_VERSION' ) ? FFC_VERSION : 'FFC_VERSION is not defined' );
if ( array() !== $ffc_wc_missing || ! defined( 'FFC_VERSION' ) ) {
	ffc_wc_finish();
}
ffc_wc_report( \WaitCast\Plugin::ffcActive(), 'WaitCast sees Free Form Certificate as active (FFC_VERSION)' );

$ffc_wc_admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
ffc_wc_report( array() !== $ffc_wc_admins, 'an administrator exists to ask as' );
if ( array() === $ffc_wc_admins ) {
	ffc_wc_finish();
}
$ffc_wc_admin = (int) $ffc_wc_admins[0];
wp_set_current_user( $ffc_wc_admin );

// 2. The booking source, in WaitCast's own registry.
$ffc_wc_scheduling = \FreeFormCertificate\Core\SettingsReader::module_enabled( 'self_scheduling' );
ffc_wc_report(
	\WaitCast\Bookings\Sources::API_VERSION === \FreeFormCertificate\SelfScheduling\WaitCastBookingSource::API_VERSION,
	'waitcast_register_booking_sources: $api',
	sprintf( 'WaitCast sends %d, WaitCastBookingSource speaks %d', \WaitCast\Bookings\Sources::API_VERSION, \FreeFormCertificate\SelfScheduling\WaitCastBookingSource::API_VERSION )
);
\WaitCast\Bookings\Sources::reset();
$ffc_wc_source = \WaitCast\Bookings\Sources::get( \FreeFormCertificate\SelfScheduling\WaitCastBookingSource::SOURCE_ID );
ffc_wc_report(
	$ffc_wc_scheduling === ( null !== $ffc_wc_source ),
	'booking source "' . \FreeFormCertificate\SelfScheduling\WaitCastBookingSource::SOURCE_ID . '" registered exactly while Personal Calendars is on',
	( $ffc_wc_scheduling ? 'module on' : 'module off' ) . ', sources: ' . implode( ', ', array_keys( \WaitCast\Bookings\Sources::all() ) )
);
if ( null !== $ffc_wc_source ) {
	ffc_wc_report( null !== $ffc_wc_source['absent'], 'the source tells WaitCast\'s day close about no-shows (absent)' );
	ffc_wc_report( null !== $ffc_wc_source['booking'], 'the source books at an issuer (terms, days, slots and book all callable)' );
	ffc_wc_report( \WaitCast\Bookings\Sources::books(), 'WaitCast offers the issuer\'s booking modes' );
	$ffc_wc_resolved = \WaitCast\Bookings\Sources::resolve( 'ffc-integration-check-not-a-booking', time() );
	ffc_wc_report(
		is_wp_error( $ffc_wc_resolved ) && 'waitcast_booking_unknown' === $ffc_wc_resolved->get_error_code(),
		'a text that is no booking reads as "not a booking", not as a failing source',
		is_wp_error( $ffc_wc_resolved ) ? $ffc_wc_resolved->get_error_code() : (string) wp_json_encode( $ffc_wc_resolved )
	);
}

// 3. Identity, as WaitCast's access control reads it.
ffc_wc_report(
	\WaitCast\Access\Identity::available() && \WaitCast\Access\Identity::API === \FreeFormCertificate\Core\IdentityContract::API,
	'ffc_identity_api: WaitCast speaks the version this plugin answers',
	sprintf( 'answered %d, WaitCast speaks %d', \WaitCast\Access\Identity::version(), \WaitCast\Access\Identity::API )
);
$ffc_wc_email = (string) get_userdata( $ffc_wc_admin )->user_email;
$ffc_wc_link  = \WaitCast\Access\AccountLink::resolve( '', '', $ffc_wc_email );
ffc_wc_report( $ffc_wc_admin === $ffc_wc_link, 'ffc_resolve_identity_user: WaitCast links the administrator\'s e-mail to the account', (string) $ffc_wc_link );

// 4. The activity log.
ffc_wc_report(
	\FreeFormCertificate\Core\ExternalActivity::retention_days() === \WaitCast\Access\Retention::audit(),
	'ffc_external_activity_retention_days: WaitCast reads the retention this plugin answers',
	sprintf( 'answered %d, WaitCast reads %d', \FreeFormCertificate\Core\ExternalActivity::retention_days(), \WaitCast\Access\Retention::audit() )
);
ffc_wc_report( false !== has_action( \FreeFormCertificate\Core\ExternalActivity::ACTION ), 'ffc_log_external_activity has a listener for WaitCast\'s entries' );
$ffc_wc_labels = \WaitCast\Access\Capture::labels( array() );
ffc_wc_report( array() !== $ffc_wc_labels, 'WaitCast declares the labels of its log entries', count( $ffc_wc_labels ) . ' labels' );
foreach ( $ffc_wc_labels as $ffc_wc_stored => $ffc_wc_label ) {
	$ffc_wc_action = substr( (string) $ffc_wc_stored, strlen( \FreeFormCertificate\Core\ExternalActivity::stored_action( \WaitCast\Access\Capture::LOG_SOURCE, '' ) ) );
	ffc_wc_report(
		\FreeFormCertificate\Core\ExternalActivity::stored_action( \WaitCast\Access\Capture::LOG_SOURCE, $ffc_wc_action ) === $ffc_wc_stored
			&& \FreeFormCertificate\Core\ExternalActivity::label( (string) $ffc_wc_stored ) === $ffc_wc_label,
		'the log shows WaitCast\'s label for ' . $ffc_wc_stored,
		\FreeFormCertificate\Core\ExternalActivity::label( (string) $ffc_wc_stored )
	);
}

// 5. Panel messages, as Date Messages reads them.
ffc_wc_report(
	\WaitCast\Panel\Messages::API_VERSION === \FreeFormCertificate\Integrations\WaitCastPanels::API,
	'waitcast_panel_message_panels: api',
	sprintf( 'WaitCast answers %d, WaitCastPanels speaks %d', \WaitCast\Panel\Messages::API_VERSION, \FreeFormCertificate\Integrations\WaitCastPanels::API )
);
$ffc_wc_panels = \FreeFormCertificate\Integrations\WaitCastPanels::panels();
ffc_wc_report( is_array( $ffc_wc_panels ), 'Date Messages gets WaitCast\'s panel list', null === $ffc_wc_panels ? 'null: no answer in a known version' : count( $ffc_wc_panels ) . ' panels' );
// No panel named, so nothing is shown anywhere: the refusal proves the
// message reached WaitCast's own checks through the send filter.
$ffc_wc_sent = \FreeFormCertificate\Integrations\WaitCastPanels::send( array(), 'Integration check', '', \FreeFormCertificate\Integrations\WaitCastPanels::DEFAULT_MINUTES );
ffc_wc_report(
	is_wp_error( $ffc_wc_sent ) && 'waitcast_message_panels' === $ffc_wc_sent->get_error_code(),
	'waitcast_send_panel_message: a send with no panel is WaitCast\'s own refusal',
	is_wp_error( $ffc_wc_sent ) ? $ffc_wc_sent->get_error_code() : (string) $ffc_wc_sent
);

// 6. The agenda.
$ffc_wc_audiences = \FreeFormCertificate\Core\SettingsReader::module_enabled( 'audiences' );
ffc_wc_report(
	$ffc_wc_audiences === \WaitCast\Content\Agenda::available(),
	'ffc_audience_api: WaitCast\'s agenda is available exactly while Audience Calendars is on',
	sprintf( 'module %s, WaitCast speaks %d, this plugin answers %d', $ffc_wc_audiences ? 'on' : 'off', \WaitCast\Content\Agenda::API, \FreeFormCertificate\Audience\AudienceContract::API )
);
if ( $ffc_wc_audiences ) {
	ffc_wc_report( \WaitCast\Content\Agenda::API === \FreeFormCertificate\Audience\AudienceContract::API, 'ffc_audience_api: one version on both sides' );
	$ffc_wc_today  = (string) wp_date( 'Y-m-d' );
	$ffc_wc_events = apply_filters(
		\FreeFormCertificate\Audience\AudienceContract::EVENTS_FILTER, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- This plugin's own filter, asked the way WaitCast's agenda asks it.
		null,
		array(
			'start_date'   => $ffc_wc_today,
			'end_date'     => $ffc_wc_today,
			'schedule_ids' => array(),
			'space_ids'    => array(),
			'audience_ids' => array(),
			'limit'        => \WaitCast\Content\Agenda::READ_LIMIT,
		)
	);
	ffc_wc_report( is_array( $ffc_wc_events ) && array_is_list( $ffc_wc_events ), 'ffc_audience_events answers a list of events', (string) wp_json_encode( is_array( $ffc_wc_events ) ? count( $ffc_wc_events ) : $ffc_wc_events ) );
}

// 7. Holidays and Dark Mode, read from this plugin.
ffc_wc_report( \WaitCast\Model\Holidays::fromFfc(), 'WaitCast takes its holidays from ' . \WaitCast\Model\Holidays::FFC_SERVICE );
$ffc_wc_holiday_page = 'admin.php?page=' . \FreeFormCertificate\Audience\AudienceAdminPage::MENU_SLUG . '-settings&tab=general';
ffc_wc_report(
	$ffc_wc_holiday_page === \WaitCast\Admin\LocationsPage::FFC_HOLIDAYS_PAGE,
	'WaitCast links to the screen that edits the holidays',
	\WaitCast\Admin\LocationsPage::FFC_HOLIDAYS_PAGE
);
ffc_wc_report( \WaitCast\Admin\Theme::ffcControls(), 'this plugin\'s Dark Mode decides WaitCast\'s screens' );

// 8. End to end, with what was written removed afterwards.
if ( $ffc_wc_write ) {
	$ffc_wc_saved    = array(
		'ffc_settings'                         => get_option( 'ffc_settings', null ),
		\WaitCast\Model\Holidays::FFC_OPTION => get_option( \WaitCast\Model\Holidays::FFC_OPTION, null ),
		\WaitCast\Panel\Messages::OPTION     => get_option( \WaitCast\Panel\Messages::OPTION, null ),
	);
	$ffc_wc_calendar = 0;
	$ffc_wc_schedule = 0;
	$ffc_wc_space    = 0;
	$ffc_wc_location = 0;
	$ffc_wc_panel    = 0;
	try {
		// A published personal calendar reaches the issuer's choices.
		if ( null !== $ffc_wc_source ) {
			$ffc_wc_calendar = (int) wp_insert_post(
				array(
					'post_type'   => 'ffc_self_scheduling',
					'post_status' => 'publish',
					'post_title'  => 'FFC integration check calendar',
				)
			);
			$ffc_wc_row = ( new \FreeFormCertificate\Repositories\CalendarRepository() )->findByPostId( $ffc_wc_calendar );
			$ffc_wc_key = \FreeFormCertificate\SelfScheduling\WaitCastBookingSource::SOURCE_ID . ':' . (string) ( $ffc_wc_row['id'] ?? '' );
			ffc_wc_report(
				isset( \WaitCast\Bookings\Sources::calendars()[ $ffc_wc_key ] ),
				'a published personal calendar is a WaitCast booking calendar',
				(string) wp_json_encode( \WaitCast\Bookings\Sources::calendars() )
			);
			$ffc_wc_terms = \WaitCast\Bookings\Booker::terms( $ffc_wc_key );
			ffc_wc_report(
				is_array( $ffc_wc_terms ) && '' !== (string) ( $ffc_wc_terms['consent'] ?? '' ) && false === ( $ffc_wc_terms['approval'] ?? null ),
				'the issuer reads its terms (consent text, no approval)',
				(string) wp_json_encode( $ffc_wc_terms )
			);
		}

		// A holiday saved here reaches WaitCast's list, with its kind.
		update_option(
			\WaitCast\Model\Holidays::FFC_OPTION,
			array(
				array(
					'date'        => '2031-01-02',
					'description' => 'FFC integration check holiday',
					'kind'        => \WaitCast\Model\Holidays::KIND_OPTIONAL,
				),
			)
		);
		$ffc_wc_days = array_column( \WaitCast\Model\Holidays::all(), null, 'day' );
		ffc_wc_report(
			\WaitCast\Model\Holidays::KIND_OPTIONAL === ( $ffc_wc_days['2031-01-02']['kind'] ?? null ) && 'FFC integration check holiday' === ( $ffc_wc_days['2031-01-02']['label'] ?? null ),
			'a holiday saved here closes WaitCast\'s day, with its kind and name',
			(string) wp_json_encode( $ffc_wc_days['2031-01-02'] ?? null )
		);

		// Each Dark Mode value reaches WaitCast's screens as itself.
		foreach ( array( 'on', 'off', 'auto' ) as $ffc_wc_mode ) {
			update_option( 'ffc_settings', array_merge( (array) get_option( 'ffc_settings', array() ), array( 'dark_mode' => $ffc_wc_mode ) ) );
			$ffc_wc_got = \WaitCast\Admin\Theme::mode();
			ffc_wc_report( $ffc_wc_mode === $ffc_wc_got, "Dark Mode \"{$ffc_wc_mode}\" reaches WaitCast", $ffc_wc_got );
		}

		// A public audience calendar with a space reaches the agenda's choices.
		if ( $ffc_wc_audiences ) {
			$ffc_wc_schedule = (int) \FreeFormCertificate\Audience\AudienceScheduleRepository::create(
				array(
					'name'       => 'FFC integration check schedule',
					'visibility' => 'public',
				)
			);
			\FreeFormCertificate\Audience\AudienceEnvironmentRepository::create(
				array(
					'schedule_id' => $ffc_wc_schedule,
					'name'        => 'FFC integration check space',
				)
			);
			// The space is read back rather than taken from create(), whose
			// return is not the new row's id on the call that first writes the
			// cache-version option; a wrong id here would delete another space.
			foreach ( \FreeFormCertificate\Audience\AudienceEnvironmentRepository::get_by_schedule( $ffc_wc_schedule ) as $ffc_wc_row ) {
				$ffc_wc_space = (int) $ffc_wc_row->id;
			}
			$ffc_wc_listed   = array_column( \WaitCast\Content\Agenda::catalogue()['schedules'], null, 'id' );
			ffc_wc_report(
				$ffc_wc_space > 0 && in_array( $ffc_wc_space, array_column( $ffc_wc_listed[ $ffc_wc_schedule ]['spaces'] ?? array(), 'id' ), true ),
				'a public audience calendar and its space reach the agenda\'s catalogue',
				(string) wp_json_encode( $ffc_wc_listed[ $ffc_wc_schedule ] ?? null )
			);
		}

		// An announcement reaches a WaitCast panel, with its text and as
		// this plugin's: the send filter's message keys are the contract.
		$ffc_wc_location = \WaitCast\Model\Locations::insert( array( 'name' => 'FFC integration check location' ) );
		$ffc_wc_location = is_int( $ffc_wc_location ) ? $ffc_wc_location : 0;
		$ffc_wc_panel    = $ffc_wc_location > 0 ? \WaitCast\Model\Devices::insert(
			array(
				'location_id' => $ffc_wc_location,
				'kind'        => \WaitCast\Model\Devices::KIND_PANEL,
				'label'       => 'FFC integration check panel',
				'token_hash'  => hash( 'sha256', 'fake-integration-check-token' ),
				'rotated_at'  => time(),
				'paired_at'   => time(),
			)
		) : 0;
		$ffc_wc_panel    = is_int( $ffc_wc_panel ) ? $ffc_wc_panel : 0;
		ffc_wc_report(
			$ffc_wc_panel > 0 && in_array( $ffc_wc_panel, array_column( (array) \FreeFormCertificate\Integrations\WaitCastPanels::panels(), 'id' ), true ),
			'a WaitCast panel is offered to Date Messages',
			(string) wp_json_encode( \FreeFormCertificate\Integrations\WaitCastPanels::panels() )
		);
		$ffc_wc_sent = \FreeFormCertificate\Integrations\WaitCastPanels::send( array( $ffc_wc_panel ), 'Integration check {{site_name}}', '<p>Shown on the panel.</p>', 5 );
		$ffc_wc_shown = \WaitCast\Panel\Messages::live( time() )[ $ffc_wc_panel ] ?? array();
		ffc_wc_report(
			1 === $ffc_wc_sent && \FreeFormCertificate\Integrations\WaitCastPanels::SOURCE === ( $ffc_wc_shown['source'] ?? null ) && 'Shown on the panel.' === ( $ffc_wc_shown['body'] ?? null ) && 0 === strpos( (string) ( $ffc_wc_shown['title'] ?? '' ), 'Integration check' ),
			'an announcement reaches the panel with its subject, its text and this plugin as its source',
			is_wp_error( $ffc_wc_sent ) ? $ffc_wc_sent->get_error_code() : (string) wp_json_encode( $ffc_wc_shown )
		);

		// An entry WaitCast logs lands in this plugin's log, under its item.
		if ( \WaitCast\Access\Retention::audit() > 0 ) {
			do_action(
				'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The hook WaitCast fires, fired as WaitCast fires it.
				\WaitCast\Access\Capture::LOG_SOURCE,
				\WaitCast\Access\Capture::LOG_ENTRY,
				array( 'entry' => 0 ),
				$ffc_wc_admin
			);
			\FreeFormCertificate\Core\ActivityLog::flush_buffer();
			global $wpdb;
			$ffc_wc_stored = \FreeFormCertificate\Core\ExternalActivity::stored_action( \WaitCast\Access\Capture::LOG_SOURCE, \WaitCast\Access\Capture::LOG_ENTRY );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The check's own row in the plugin's table.
			$ffc_wc_logged = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE action = %s AND user_id = %d', $wpdb->prefix . 'ffc_activity_log', $ffc_wc_stored, $ffc_wc_admin ) );
			ffc_wc_report( $ffc_wc_logged > 0, 'an entry WaitCast logs lands in this plugin\'s activity log', $ffc_wc_stored );
			if ( $ffc_wc_logged > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The check's own row in the plugin's table.
				$wpdb->delete( $wpdb->prefix . 'ffc_activity_log', array( 'id' => $ffc_wc_logged ), array( '%d' ) );
			}
		} else {
			ffc_wc_report( true, 'an entry WaitCast logs', 'skipped: the activity log or its external item is off' );
		}
	} finally {
		if ( $ffc_wc_calendar > 0 ) {
			wp_delete_post( $ffc_wc_calendar, true );
		}
		if ( $ffc_wc_space > 0 ) {
			\FreeFormCertificate\Audience\AudienceEnvironmentRepository::delete( $ffc_wc_space );
		}
		if ( $ffc_wc_schedule > 0 ) {
			\FreeFormCertificate\Audience\AudienceScheduleRepository::delete( $ffc_wc_schedule );
		}
		if ( $ffc_wc_panel > 0 ) {
			\WaitCast\Model\Devices::delete( $ffc_wc_panel );
		}
		if ( $ffc_wc_location > 0 ) {
			\WaitCast\Model\Locations::delete( $ffc_wc_location );
		}
		foreach ( $ffc_wc_saved as $ffc_wc_option => $ffc_wc_value ) {
			if ( null === $ffc_wc_value ) {
				delete_option( $ffc_wc_option );
			} else {
				update_option( $ffc_wc_option, $ffc_wc_value );
			}
		}
	}
}

wp_set_current_user( 0 );
ffc_wc_finish();
