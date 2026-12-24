<?php
/**
 * Seed a throwaway WordPress for the browser smoke (#3311).
 *
 * Usage:
 *   php .github/scripts/browser-smoke/seed.php /path/to/wp-load.php <manifest.json>
 *
 * Creates one certificate form, one personal calendar open every day, a page
 * for each, and writes their URLs and the verification page's to the
 * manifest smoke.mjs reads. Run it against an EMPTY install with the plugin
 * active: it writes forms, a calendar, pages and settings. Every value is
 * fictitious.
 *
 * @package FreeFormCertificate
 */

// phpcs:ignoreFile -- Developer tooling run from the CLI against a throwaway install, never shipped.

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || empty( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php seed.php /path/to/wp-load.php <manifest.json>\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $argv[1];
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_false' );

/**
 * Publish a page and return its permalink.
 *
 * @param string $title   Page title.
 * @param string $content Page content.
 */
function ffc_smoke_page( string $title, string $content ): string {
	$id = (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $content,
		)
	);
	return (string) get_permalink( $id );
}

// The certificate form: the three fields a certificate needs and the first
// shipped layout, so the PDF the browser draws is the one a site gets.
$form = (int) wp_insert_post(
	array(
		'post_type'   => 'ffc_form',
		'post_status' => 'publish',
		'post_title'  => 'Smoke certificate',
	)
);
update_post_meta(
	$form,
	'_ffc_form_fields',
	array(
		array( 'type' => 'text', 'label' => 'Full Name', 'name' => 'name', 'required' => '1', 'options' => '' ),
		array( 'type' => 'email', 'label' => 'Email', 'name' => 'email', 'required' => '1', 'options' => '' ),
		array( 'type' => 'text', 'label' => 'CPF / ID', 'name' => 'cpf_rf', 'required' => '1', 'options' => '' ),
	)
);
update_post_meta(
	$form,
	'_ffc_form_config',
	array(
		'pdf_layout'         => (string) file_get_contents( FFC_PLUGIN_DIR . 'templates/certificate-defaults/default_certificate_1.html' ),
		'bg_image'           => '',
		'enable_restriction' => '',
		'send_user_email'    => '0',
		'restrictions'       => array( 'password' => '0', 'allowlist' => '0', 'denylist' => '0', 'ticket' => '0' ),
		'quiz_enabled'       => '0',
	)
);

// A personal calendar open every day, morning to night, so whichever day
// the run lands on has a free slot.
$calendar = (int) wp_insert_post(
	array(
		'post_type'   => 'ffc_self_scheduling',
		'post_status' => 'draft',
		'post_title'  => 'Smoke calendar',
	)
);
update_post_meta(
	$calendar,
	'_ffc_self_scheduling_config',
	array(
		'description'                       => 'A fictitious calendar for the browser smoke.',
		'slot_duration'                     => 30,
		'slot_interval'                     => 0,
		'slots_per_day'                     => 0,
		'max_appointments_per_slot'         => 5,
		'advance_booking_min'               => 0,
		'advance_booking_max'               => 30,
		'allow_cancellation'                => 1,
		'cancellation_min_hours'            => 0,
		'minimum_interval_between_bookings' => 0,
		'requires_approval'                 => 0,
		'status'                            => 'active',
		'waitlist_enabled'                  => 0,
		'waitlist_capacity'                 => 0,
		'max_blocks_per_user'               => 0,
		'schedule_type'                     => 'regular',
		'visibility'                        => 'public',
		'scheduling_visibility'             => 'public',
		'restrict_viewing_to_hours'         => 0,
		'restrict_booking_to_hours'         => 0,
		'admin_bypass'                      => 0,
	)
);
$hours = array();
foreach ( range( 0, 6 ) as $day ) {
	$hours[] = array( 'day' => $day, 'start' => '08:00', 'end' => '20:00' );
}
update_post_meta( $calendar, '_ffc_self_scheduling_working_hours', $hours );
wp_update_post( array( 'ID' => $calendar, 'post_status' => 'publish' ) );

// One browser issues, books and verifies within a minute from one address:
// the per-IP and per-e-mail limits would answer with a cooldown that says
// nothing about the scripts.
$limits                     = \FreeFormCertificate\Security\RateLimitChecker::get_settings();
$limits['ip']['enabled']    = false;
$limits['email']['enabled'] = false;
update_option( \FreeFormCertificate\Core\RateLimitSettingsReader::OPTION_KEY, $limits );

$manifest = array(
	'pages' => array(
		'form'         => ffc_smoke_page( 'Smoke form', '[ffc_form id="' . $form . '"]' ),
		'calendar'     => ffc_smoke_page( 'Smoke calendar', '[ffc_self_scheduling id="' . $calendar . '"]' ),
		'verification' => (string) get_permalink( (int) get_option( 'ffc_verification_page_id' ) ),
	),
);
foreach ( $manifest['pages'] as $key => $url ) {
	if ( '' === $url ) {
		fwrite( STDERR, "no URL for the {$key} page\n" );
		exit( 1 );
	}
}
file_put_contents( $argv[2], wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
echo "seeded: a form, a calendar and their pages\n";
