<?php
/**
 * AudienceOperatorPage
 *
 * The event mode of the Public Operator Access page (#3361).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\Captcha\CaptchaContext;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\PiiExport;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\SecurityService;
use FreeFormCertificate\Core\SyncCsvExport;
use FreeFormCertificate\Frontend\PublicCsvDownload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes over the `[ffc_csv_download]` page when its link names an event:
 * asks for the code, then shows the event's list and offers its CSV.
 *
 * The page is the one Settings → General already points the form links at,
 * so an install sets up nothing new. The form mode is left untouched: this
 * class answers only a request that carries {@see AudienceOperatorAccessMailer::QUERY_EVENT}.
 *
 * @since 7.10.0
 */
final class AudienceOperatorPage {

	/**
	 * The `admin_post` action that streams the CSV.
	 */
	public const CSV_ACTION = 'ffc_audience_operator_csv';

	/**
	 * Wrong codes an event takes before its page waits.
	 */
	public const MAX_TRIES = 5;

	/**
	 * How long the page waits once the wrong codes run out.
	 */
	public const LOCK_SECONDS = 900;

	/**
	 * Field carrying the typed code.
	 */
	private const CODE_FIELD = 'ffc_event_code';

	/**
	 * Field carrying the session token.
	 */
	private const SESSION_FIELD = 'ffc_event_session';

	/**
	 * Wire the takeover and the CSV.
	 *
	 * @return void
	 */
	public static function init(): void {
		// `pre_do_shortcode_tag` lets a module answer for a shortcode before
		// it renders. Priority 20, after the front end's own callback at 10
		// has enqueued the page's assets (the captcha among them), which it
		// does only while the value is still `false`.
		add_filter( 'pre_do_shortcode_tag', array( __CLASS__, 'takeover' ), 20, 2 );
		add_action( 'admin_post_nopriv_' . self::CSV_ACTION, array( __CLASS__, 'handle_csv' ) );
		add_action( 'admin_post_' . self::CSV_ACTION, array( __CLASS__, 'handle_csv' ) );
	}

	/**
	 * Answer for the operator page when its request names an event.
	 *
	 * @param false|string $output What an earlier callback returned.
	 * @param string       $tag    The shortcode about to render.
	 * @return false|string
	 */
	public static function takeover( $output, $tag ) {
		if ( false !== $output || PublicCsvDownload::SHORTCODE !== $tag || self::booking_id() <= 0 ) {
			return $output;
		}

		return self::render( time() );
	}

	/**
	 * The page.
	 *
	 * @param int $now Unix time.
	 * @return string
	 */
	public static function render( int $now ): string {
		$booking_id = self::booking_id();
		$key        = self::key();
		$lead       = AudienceOperatorAccess::find( $booking_id, $key, $now );
		if ( null === $lead ) {
			return self::frame( '<p class="ffc-event-operator-error">' . esc_html__( 'This access link is not valid: it has expired, was revoked or was replaced by a newer one. Ask whoever manages the calendar to send it again.', 'ffcertificate' ) . '</p>' );
		}

		$error = '';
		if ( RequestInput::has_post( self::CODE_FIELD ) ) {
			$error = self::check_code( $lead, $key );
			if ( '' === $error ) {
				return self::frame( self::list_html( $lead, $now ) );
			}
		}

		return self::frame( self::code_form( $lead, $key, $error ) );
	}

	/**
	 * Check a typed code.
	 *
	 * @param object $lead Lead booking.
	 * @param string $key  Key from the link.
	 * @return string '' when accepted, otherwise the message to show.
	 */
	public static function check_code( object $lead, string $key ): string {
		$lead_id = (int) ( $lead->id ?? 0 );
		$nonce   = RequestInput::get_post_string( '_ffc_event_nonce' );
		if ( false === wp_verify_nonce( $nonce, self::nonce_action( $lead_id ) ) ) {
			return __( 'The page expired. Type the code again.', 'ffcertificate' );
		}

		$tries_key = 'ffc_event_operator_tries_' . $lead_id;
		$tries     = (int) get_transient( $tries_key );
		if ( $tries >= self::MAX_TRIES ) {
			return __( 'Too many wrong codes. Wait 15 minutes and try again.', 'ffcertificate' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was verified above.
		$security = SecurityService::validate_security_fields( $_POST, CaptchaContext::EVENT_ACCESS );
		if ( true !== $security ) {
			return is_string( $security ) ? $security : __( 'The security check failed. Try again.', 'ffcertificate' );
		}

		if ( ! AudienceOperatorAccess::code_matches( $key, RequestInput::get_post_string( self::CODE_FIELD ) ) ) {
			set_transient( $tries_key, $tries + 1, self::LOCK_SECONDS );
			return __( 'The code is not the one sent with this link.', 'ffcertificate' );
		}

		delete_transient( $tries_key );
		ActivityLog::log(
			'event_operator_access',
			ActivityLog::LEVEL_INFO,
			array(
				'booking_id' => $lead_id,
				'step'       => 'opened',
			)
		);

		return '';
	}

	/**
	 * Stream the event's CSV for an open session.
	 *
	 * @return void
	 */
	public static function handle_csv(): void {
		$lead = AudienceOperatorAccess::from_session( RequestInput::get_post_int( 'ffc_event' ), RequestInput::get_post_string( self::SESSION_FIELD ), time() );
		if ( null === $lead ) {
			wp_die( esc_html__( 'The access ended. Open the link from the e-mail and type the code again.', 'ffcertificate' ), '', array( 'response' => 403 ) );
		}

		$rows = AudienceOperatorAccess::roster( $lead );
		PiiExport::log( 'event_operator', count( $rows ), array( 'booking_id' => (int) ( $lead->id ?? 0 ) ) );
		( new SyncCsvExport() )->handle( new AudienceOperatorExportSource( $lead, $rows ) );
		exit;
	}

	/**
	 * The nonce action of an event's code form.
	 *
	 * @param int $booking_id Lead booking ID.
	 * @return string
	 */
	public static function nonce_action( int $booking_id ): string {
		return 'ffc_event_operator_' . $booking_id;
	}

	/**
	 * The form that asks for the code.
	 *
	 * @param object $lead  Lead booking.
	 * @param string $key   Key from the link.
	 * @param string $error Message from a refused code, or ''.
	 * @return string
	 */
	private static function code_form( object $lead, string $key, string $error ): string {
		$lead_id = (int) ( $lead->id ?? 0 );
		$html    = '<p>' . esc_html__( 'Type the six-digit code sent with this link to see who attended the event and who received a certificate.', 'ffcertificate' ) . '</p>';
		if ( '' !== $error ) {
			$html .= '<p class="ffc-event-operator-error" role="alert">' . esc_html( $error ) . '</p>';
		}

		$html .= '<form method="post" class="ffc-verification-form">'
			. wp_nonce_field( self::nonce_action( $lead_id ), '_ffc_event_nonce', true, false )
			. '<input type="hidden" name="' . esc_attr( AudienceOperatorAccessMailer::QUERY_EVENT ) . '" value="' . esc_attr( (string) $lead_id ) . '">'
			. '<input type="hidden" name="' . esc_attr( AudienceOperatorAccessMailer::QUERY_KEY ) . '" value="' . esc_attr( $key ) . '">'
			. '<div class="ffc-form-field"><label for="ffc-event-code">' . esc_html__( 'Code', 'ffcertificate' ) . ' <span class="ffc-required" aria-hidden="true">*</span></label>'
			. '<input type="text" id="ffc-event-code" name="' . esc_attr( self::CODE_FIELD ) . '" class="ffc-input" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" required aria-required="true"></div>'
			. '<div class="ffc-no-js-security">' . SecurityService::render_security_fields( CaptchaContext::EVENT_ACCESS ) . '</div>'
			. Button::html(
				array(
					'label'    => __( 'Open the list', 'ffcertificate' ),
					'category' => 'primary',
					'icon'     => 'checkmark',
					'type'     => 'submit',
					'class'    => 'ffc-btn-block',
				)
			)
			. '</form>';

		return $html;
	}

	/**
	 * The event's list and its CSV.
	 *
	 * @param object $lead Lead booking.
	 * @param int    $now  Unix time.
	 * @return string
	 */
	private static function list_html( object $lead, int $now ): string {
		$rows = AudienceOperatorAccess::roster( $lead );
		$html = '<p class="ffc-event-operator-event"><strong>' . esc_html( (string) ( $lead->description ?? '' ) ) . '</strong></p>'
			. '<p class="ffc-event-operator-until">' . esc_html(
				sprintf(
					/* translators: %s: date and time the access ends */
					__( 'This access is open until %s.', 'ffcertificate' ),
					DateFormatter::format_datetime( AudienceOperatorAccess::expires_at( $lead ) )
				)
			) . '</p>';

		if ( array() === $rows ) {
			return $html . '<p>' . esc_html__( 'Nobody is on this event yet.', 'ffcertificate' ) . '</p>';
		}

		$html .= '<table class="ffc-event-operator-table"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Name', 'ffcertificate' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Days present', 'ffcertificate' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Attendance rule met', 'ffcertificate' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Certificate', 'ffcertificate' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr><td>' . esc_html( $row['name'] ) . '</td>'
				. '<td>' . esc_html( (string) $row['days'] ) . '</td>'
				. '<td>' . esc_html( $row['met'] ? __( 'Yes', 'ffcertificate' ) : __( 'No', 'ffcertificate' ) ) . '</td>'
				. '<td>' . esc_html( $row['code'] ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::CSV_ACTION ) . '">'
			. '<input type="hidden" name="ffc_event" value="' . esc_attr( (string) (int) ( $lead->id ?? 0 ) ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::SESSION_FIELD ) . '" value="' . esc_attr( AudienceOperatorAccess::session( $lead, $now ) ) . '">'
			. Button::html(
				array(
					'label'    => __( 'Download CSV', 'ffcertificate' ),
					'category' => 'neutral',
					'icon'     => 'download',
					'type'     => 'submit',
				)
			)
			. '</form>';

		return $html;
	}

	/**
	 * The page's frame.
	 *
	 * @param string $body Escaped content.
	 * @return string
	 */
	private static function frame( string $body ): string {
		return '<div class="ffc-shortcode ffc-verification-container ffc-verification-manual ffc-event-operator">'
			. '<div class="ffc-verification-header"><h2>' . esc_html__( 'Event Operator Access', 'ffcertificate' ) . '</h2></div>'
			. $body
			. '</div>';
	}

	/**
	 * The event the request names, from the link or the code form.
	 *
	 * @return int
	 */
	private static function booking_id(): int {
		$id = RequestInput::get_get_int( AudienceOperatorAccessMailer::QUERY_EVENT );

		return $id > 0 ? $id : RequestInput::get_post_int( AudienceOperatorAccessMailer::QUERY_EVENT );
	}

	/**
	 * The key the request carries.
	 *
	 * @return string
	 */
	private static function key(): string {
		$key = RequestInput::get_get_string( AudienceOperatorAccessMailer::QUERY_KEY );

		return '' !== $key ? $key : RequestInput::get_post_string( AudienceOperatorAccessMailer::QUERY_KEY );
	}
}
