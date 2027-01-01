<?php
/**
 * Audience Admin Attendance
 *
 * The attendance screen of one booking (#1947).
 *
 * @package FreeFormCertificate\Audience
 * @since 6.42.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\AdminUI;
use FreeFormCertificate\Core\AppDevice;
use FreeFormCertificate\Core\AssetHelper;
use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\Capabilities;
use FreeFormCertificate\Core\CheckoutRule;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\RecordAutosave;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opens and closes check-in, projects the rotating QR, lists who is present,
 * lets the organiser mark or remove an attendance by hand, sets the
 * booking's attendance rule and exports the list.
 *
 * Reached from the Attendance row action of the bookings list; it has no
 * menu row of its own (the slug is registered without a parent, like the
 * Environments screen).
 *
 * Every write is a POST carrying a nonce bound to the booking, handled on
 * `admin_init` and answered with a redirect, so a reload never repeats it.
 *
 * @since 6.42.0
 *
 * @phpstan-import-type Roster from AudienceAttendanceRoster
 */
class AudienceAdminAttendance {

	/**
	 * Capability that runs check-in: open, close, project, mark by hand.
	 *
	 * @var string
	 */
	public const CAP = 'ffc_checkin_audiences';

	/**
	 * Capability that marks or removes a presence after the day's check-in
	 * has closed, with a reason (#3240).
	 *
	 * @var string
	 */
	public const EDIT_CAP = 'ffc_edit_audiences_attendance';

	/**
	 * Longest reason kept for a late change, in characters.
	 *
	 * @var int
	 */
	public const REASON_MAX = 500;

	/**
	 * View that prints the projected QR as a document of its own.
	 *
	 * @var string
	 */
	public const VIEW_PROJECT = 'project';

	/**
	 * The screen's tabs (#2360). Participants opens unless a write lands on
	 * another.
	 */
	public const TAB_PARTICIPANTS = 'participants';
	public const TAB_CHECKIN      = 'checkin';
	public const TAB_RULE         = 'rule';
	public const TAB_POST_EVENT   = 'post-event';

	/**
	 * Menu slug prefix.
	 *
	 * @var string
	 */
	private string $menu_slug;

	/**
	 * Constructor.
	 *
	 * @param string $menu_slug Menu slug prefix.
	 */
	public function __construct( string $menu_slug ) {
		$this->menu_slug = $menu_slug;
	}

	/**
	 * This screen's `?page=` value.
	 *
	 * @return string
	 */
	public function slug(): string {
		return $this->menu_slug . '-attendance';
	}

	/**
	 * The screen's URL.
	 *
	 * @param int                   $booking_id Booking.
	 * @param array<string, string> $args       Further query arguments.
	 * @return string
	 */
	public function url( int $booking_id, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'       => $this->slug(),
					'booking_id' => (string) $booking_id,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Nonce action for one booking's writes.
	 *
	 * @param int $booking_id Booking.
	 * @return string
	 */
	public static function nonce_action( int $booking_id ): string {
		return 'ffc_audience_attendance_' . $booking_id;
	}

	/**
	 * The day the screen shows: the one asked for when the booking has it,
	 * else today when it is a booked day, else the next booked day, else the
	 * last one.
	 *
	 * @param string[] $days      Counted days, oldest first.
	 * @param string   $requested Day asked for.
	 * @param string   $today     Today (Y-m-d).
	 * @return string '' when the booking has no counted day.
	 */
	public static function resolve_day( array $days, string $requested, string $today ): string {
		if ( in_array( $requested, $days, true ) ) {
			return $requested;
		}
		foreach ( $days as $day ) {
			if ( $day >= $today ) {
				return $day;
			}
		}
		$last = end( $days );

		return false === $last ? '' : $last;
	}

	/**
	 * Handle the screen's writes and the projected view. Runs on `admin_init`.
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( $this->slug() !== RequestInput::get_get_key( 'page' ) ) {
			return;
		}

		if ( ! Capabilities::current_user_can_admin_or( self::CAP ) ) {
			return;
		}

		$booking_id = RequestInput::get_get_int( 'booking_id' );
		$booking    = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		if ( null === $booking ) {
			return;
		}

		if ( self::VIEW_PROJECT === RequestInput::get_get_key( 'view' ) && AudienceCheckinPolicy::qr_allowed( $booking ) ) {
			$this->render_projection( $booking );
			exit;
		}

		$action = RequestInput::get_post_string( 'ffc_attendance_action' );
		if ( '' === $action ) {
			return;
		}

		check_admin_referer( self::nonce_action( $booking_id ) );

		// One form carries every row's button; the button pressed names the
		// person and whether they are marked or removed.
		if ( 'mark' === $action && RequestInput::has_post( 'unmark_user' ) ) {
			$action = 'unmark';
		}
		if ( 'mark' === $action && RequestInput::has_post( 'checkout_user' ) ) {
			$action = 'checkout';
		}
		if ( 'invite' === $action && RequestInput::has_post( 'invite_all' ) ) {
			$action = 'invite_all';
		}
		if ( 'operator' === $action && RequestInput::has_post( 'operator_revoke' ) ) {
			$action = 'operator_revoke';
		}

		$days = AudienceAttendanceRule::counted_days( $booking );
		$date = RequestInput::get_post_string( 'date' );
		if ( ! in_array( $date, $days, true ) ) {
			$date = self::resolve_day( $days, '', AudienceBookingRules::today() );
		}

		$message = $this->perform( $action, $booking, $date, time() );

		wp_safe_redirect(
			$this->url(
				$booking_id,
				array(
					'date'    => $date,
					'message' => $message,
					'tab'     => self::tab_for( $action ),
				)
			)
		);
		exit;
	}

	/**
	 * The window's distances from the day's hours, from the two times typed
	 * for the day shown (#2782). Null when a time is missing or malformed,
	 * or when either end sits further from the day's hours than
	 * {@see AudienceCheckinPolicy::OFFSET_MAX}. A closing time earlier in the
	 * day than the opening one is read as past midnight.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day the times were typed for (Y-m-d).
	 * @param string $opens   Opening time (H:i).
	 * @param string $closes  Closing time (H:i).
	 * @return array{opens_before: int, closes_after: int}|null
	 */
	public static function window_offsets( object $booking, string $date, string $opens, string $closes ): ?array {
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $opens ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $closes ) ) {
			return null;
		}
		$zone  = wp_timezone();
		$open  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $opens, $zone );
		$close = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $closes, $zone );
		if ( false === $open || false === $close ) {
			return null;
		}
		$open_at  = $open->getTimestamp();
		$close_at = $close->getTimestamp();
		if ( $close_at <= $open_at ) {
			$close_at += DAY_IN_SECONDS;
		}

		$before = intdiv( AudienceCheckinWindowWriter::day_moment( $booking, $date, 'start_time' ) - $open_at, 60 );
		$after  = intdiv( $close_at - AudienceCheckinWindowWriter::day_moment( $booking, $date, 'end_time' ), 60 );
		if ( abs( $before ) > AudienceCheckinPolicy::OFFSET_MAX || abs( $after ) > AudienceCheckinPolicy::OFFSET_MAX ) {
			return null;
		}

		return array(
			'opens_before' => $before,
			'closes_after' => $after,
		);
	}

	/**
	 * Carry out one write.
	 *
	 * @param string $action  Action.
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @param int    $now     Unix time.
	 * @return string Message key for the redirect.
	 */
	public function perform( string $action, object $booking, string $date, int $now ): string {
		$booking_id = (int) ( $booking->id ?? 0 );
		// An event that keeps one list is marked there, from any space (#3348).
		$list  = AudienceEventAttendance::list_of( $booking );
		$entry = AudienceEventAttendance::entry_of( $booking );
		$today = AudienceBookingRules::today();
		$user  = get_current_user_id();

		switch ( $action ) {
			case 'open':
				if ( 'active' !== ( $booking->status ?? '' ) || $date !== $today ) {
					return 'not_today';
				}
				if ( ! AudienceCheckinPolicy::qr_allowed( $booking ) && ! AudienceCheckinPolicy::terminal_allowed( $booking ) ) {
					return 'no_path';
				}
				$closes = AudienceCheckinWindowWriter::auto_close_at( $booking, $date );
				if ( $closes <= $now ) {
					return 'ended';
				}
				if ( AudienceCheckinWindowWriter::planned_open_at( $booking, $date ) > $now ) {
					return 'too_early';
				}
				$known    = array_map( static fn( array $l ): string => (string) ( $l['id'] ?? '' ), \FreeFormCertificate\Security\GeofenceLocationRegistry::get_all() );
				$geofence = array_values( array_intersect( RequestInput::get_post_array( 'geofence_locations' ), $known ) );
				$id       = AudienceCheckinWindowWriter::open(
					$booking_id,
					$date,
					RequestInput::get_post_int( 'rotation_seconds', 60 ),
					$closes,
					$user,
					$now,
					$geofence
				);
				if ( $id <= 0 ) {
					return 'failed';
				}
				return AudienceCheckinPolicy::qr_allowed( $booking ) ? 'opened' : 'opened_terminal';

			case 'close':
				$window = AudienceCheckinWindowReader::open_for( $booking_id, $date, $now );
				if ( null === $window ) {
					return 'not_open';
				}
				if ( ! AudienceCheckinWindowWriter::close( $window['id'], $user, $now ) ) {
					return 'failed';
				}
				// The operator may record the check-out of everyone still
				// pending, at a time they choose (#2974).
				if ( AudienceCheckoutPolicy::required( $booking ) && '1' === RequestInput::get_post_string( 'checkout_pending' ) ) {
					$at = CheckoutRule::moment( $date, RequestInput::get_post_string( 'checkout_time' ) );
					if ( null === $at ) {
						return 'checkout_time_invalid';
					}
					$done = AudienceCheckoutPolicy::check_out_pending( $booking, $date, $at, $user );
					return $done['pending'] > 0 ? 'closed_checkout_partial' : 'closed_checkout';
				}
				return 'closed';

			case 'mark':
				if ( $date > $today ) {
					return 'future';
				}
				// Only someone the booking expects can be marked: a forged
				// user id must not create a line for a stranger.
				if ( ! in_array( RequestInput::get_post_int( 'mark_user' ), array_map( 'intval', AudienceBookingReader::get_all_affected_users( $list ) ), true ) ) {
					return 'failed';
				}
				$reason = self::late_change_reason( $booking, $date, $today, $now );
				if ( null === $reason ) {
					return Capabilities::current_user_can_admin_or( self::EDIT_CAP ) ? 'reason_required' : 'edit_denied';
				}
				// A check-in by hand waits on its check-out like any other (#2974).
				$status = AudienceAttendanceWriter::record( $list, RequestInput::get_post_int( 'mark_user' ), $date, AudienceAttendanceWriter::METHOD_MANUAL, $user, $now, AudienceCheckoutPolicy::required( $booking ), $reason, $entry );
				return AudienceAttendanceWriter::FAILED === $status ? 'failed' : 'marked';

			case 'checkout':
				if ( $date > $today ) {
					return 'future';
				}
				// The operator's judgment stands in for the rule: a check-out
				// by hand is recorded at the time they give.
				$at = CheckoutRule::moment( $date, RequestInput::get_post_string( 'checkout_time' ) );
				if ( null === $at ) {
					return 'checkout_time_invalid';
				}
				$status = AudienceAttendanceWriter::check_out( $list, RequestInput::get_post_int( 'checkout_user' ), $date, AudienceAttendanceWriter::METHOD_MANUAL, $user, $at );
				return AudienceAttendanceWriter::RECORDED === $status ? 'checked_out' : 'failed';

			case 'unmark':
				$reason = self::late_change_reason( $booking, $date, $today, $now );
				if ( null === $reason ) {
					return Capabilities::current_user_can_admin_or( self::EDIT_CAP ) ? 'reason_required' : 'edit_denied';
				}
				return AudienceAttendanceWriter::remove( $list, RequestInput::get_post_int( 'unmark_user' ), $date, $reason ) ? 'unmarked' : 'failed';

			case 'checkin':
				if ( ! Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
					return 'denied';
				}
				$offsets = self::window_offsets( $booking, $date, RequestInput::get_post_string( 'checkin_opens' ), RequestInput::get_post_string( 'checkin_closes' ) );
				if ( null === $offsets ) {
					return 'window_invalid';
				}
				$saved = AudienceBookingWriter::set_checkin_settings(
					$booking_id,
					array(
						'checkin_open'     => '1' === RequestInput::get_post_string( 'checkin_open' ),
						'checkin_qr'       => isset( $_POST['checkin_qr'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
						'checkin_terminal' => isset( $_POST['checkin_terminal'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
						'checkin_join'     => isset( $_POST['checkin_join'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
						'checkin_auto'     => isset( $_POST['checkin_auto'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
						// The switch asks for rotation; the column stores the other way round (#3372).
						'checkin_qr_fixed' => ! isset( $_POST['checkin_qr_rotating'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
					),
					$offsets['opens_before'],
					$offsets['closes_after']
				);
				// The check-out rule rides the same form (#2974). An emptied
				// number keeps the stored one, as every bounded setting does.
				$stored = AudienceCheckoutPolicy::settings( $booking );
				$number = static function ( string $key, int $fallback ): int {
					$raw = RequestInput::get_post_string( $key );
					return '' === $raw ? $fallback : RequestInput::get_post_int( $key, $fallback );
				};
				$saved  = AudienceBookingWriter::set_checkout_settings(
					$booking_id,
					array(
						'required'     => isset( $_POST['checkout_required'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
						'rule'         => RequestInput::get_post_string( 'checkout_rule' ),
						'min_stay'     => $number( 'checkout_min_stay', $stored['min_stay'] ),
						'opens_before' => $number( 'checkout_opens_before', $stored['opens_before'] ),
						'closes_after' => $number( 'checkout_closes_after', $stored['closes_after'] ),
					)
				) && $saved;
				return $saved ? 'checkin_saved' : 'failed';

			case 'rule':
				if ( ! Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
					return 'denied';
				}
				$rule = AudienceAttendanceRule::normalize( RequestInput::get_post_string( 'attendance_mode' ), RequestInput::get_post_int( 'attendance_min_percent', AudienceAttendanceRule::DEFAULT_PERCENT ) );
				return AudienceBookingWriter::set_attendance_rule( $booking_id, $rule['mode'], $rule['percent'] ) ? 'rule_saved' : 'failed';

			case 'post_event':
				if ( ! Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
					return 'denied';
				}
				$form_id = RequestInput::get_post_int( 'post_event_form' );
				if ( 0 !== $form_id && ! AudiencePostEventForm::is_form( $form_id ) ) {
					return 'failed';
				}
				$signers = AudienceEventSigners::posted( '' );
				if ( array() !== $signers && ! AudienceEventSigners::set_many( 'booking', $booking_id, $signers ) ) {
					return 'failed';
				}
				return AudienceBookingWriter::set_post_event_form(
					$booking_id,
					isset( $_POST['post_event_custom'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
					$form_id,
					RequestInput::get_post_int( 'post_event_window_days', AudiencePostEventForm::DEFAULT_WINDOW_DAYS ),
					isset( $_POST['post_event_attendees_only'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
					isset( $_POST['post_event_auto_issue'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_actions() verified the nonce before dispatching here.
				) ? 'post_event_saved' : 'failed';

			case 'invite':
				$invitee = RequestInput::get_post_int( 'invite_user' );
				$allowed = AudiencePostEventForm::eligibility( $booking, $invitee, $now );
				if ( $allowed instanceof \WP_Error ) {
					return 'invite_not_eligible';
				}
				$result = AudienceFormInviteMailer::send( $booking, $invitee, $now );
				if ( true === $result ) {
					return 'invite_sent';
				}
				return 'no_page' === $result->get_error_code() ? 'invite_no_page' : 'invite_failed';

			case 'invite_all':
				if ( ! AudiencePostEventForm::is_open( $booking, $now ) ) {
					return 'invite_none';
				}
				AudienceFormInviteScanner::queue_invite_all( $booking_id );
				return 'invite_queued';

			case 'personalise':
				if ( ! AudienceEventForm::can_personalise() ) {
					return 'denied';
				}
				return is_wp_error( AudienceEventForm::personalise( $booking ) ) ? 'personalise_failed' : 'personalised';

			case 'operator':
			case 'operator_revoke':
				if ( ! Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
					return 'denied';
				}
				return self::operator_action( 'operator' === $action, AudienceOperatorAccess::lead( $booking ), $now );

			case 'export':
				if ( ! Capabilities::current_user_can_admin_or( 'ffc_export_audiences' ) ) {
					return 'denied';
				}
				( new \FreeFormCertificate\Core\SyncCsvExport() )->handle( new AudienceAttendanceExportSource( $booking ) );
				exit;
		}

		return 'failed';
	}

	/**
	 * Send or revoke an event's operator access (#3361).
	 *
	 * @param bool   $send True to send a new access, false to revoke it.
	 * @param object $lead Lead booking.
	 * @param int    $now  Unix time.
	 * @return string Message key.
	 */
	public static function operator_action( bool $send, object $lead, int $now ): string {
		if ( ! $send ) {
			if ( ! AudienceOperatorAccess::revoke( $lead ) ) {
				return 'failed';
			}
			ActivityLog::log(
				'event_operator_access',
				ActivityLog::LEVEL_INFO,
				array(
					'booking_id' => (int) ( $lead->id ?? 0 ),
					'step'       => 'revoked',
				),
				get_current_user_id()
			);
			return 'operator_revoked';
		}

		$result = AudienceOperatorAccessMailer::send( $lead, $now );
		if ( true === $result ) {
			return 'operator_sent';
		}

		return array(
			'no_page'  => 'operator_no_page',
			'no_email' => 'operator_no_email',
			'expired'  => 'operator_expired',
		)[ $result->get_error_code() ] ?? 'operator_failed';
	}

	/**
	 * Messages the redirect can carry.
	 *
	 * @return array<string, array{0: string, 1: string}> Key => [text, notice type].
	 */
	public static function messages(): array {
		return array(
			'opened'                  => array( __( 'Check-in is open. Project the QR code where participants can scan it.', 'ffcertificate' ), 'success' ),
			'opened_terminal'         => array( __( 'Check-in is open. The terminals that hold this event now record readings.', 'ffcertificate' ), 'success' ),
			'closed'                  => array( __( 'Check-in is closed.', 'ffcertificate' ), 'success' ),
			'closed_checkout'         => array( __( 'Check-in is closed and every pending check-out was recorded.', 'ffcertificate' ), 'success' ),
			'closed_checkout_partial' => array( __( 'Check-in is closed. Some check-outs stay pending: their minimum stay had not passed at that time.', 'ffcertificate' ), 'warning' ),
			'checked_out'             => array( __( 'Check-out recorded.', 'ffcertificate' ), 'success' ),
			'checkout_time_invalid'   => array( __( 'The check-out was not recorded: type its time as hours and minutes.', 'ffcertificate' ), 'error' ),
			'no_path'                 => array( __( 'This event takes no check-in: turn on the projected QR code or the terminal first.', 'ffcertificate' ), 'error' ),
			'marked'                  => array( __( 'Attendance marked.', 'ffcertificate' ), 'success' ),
			'unmarked'                => array( __( 'Attendance removed.', 'ffcertificate' ), 'success' ),
			'rule_saved'              => array( __( 'Attendance rule saved.', 'ffcertificate' ), 'success' ),
			'checkin_saved'           => array( __( 'Check-in settings saved.', 'ffcertificate' ), 'success' ),
			'window_invalid'          => array( __( 'The check-in window was not saved: each time must lie within 12 hours of the event\'s hours.', 'ffcertificate' ), 'error' ),
			'too_early'               => array( __( 'Check-in cannot be opened yet: its window starts later today.', 'ffcertificate' ), 'warning' ),
			'post_event_saved'        => array( __( 'Post-event form saved.', 'ffcertificate' ), 'success' ),
			'invite_sent'             => array( __( 'Invitation sent.', 'ffcertificate' ), 'success' ),
			'invite_queued'           => array( __( 'Invitations are being sent to everyone eligible who has not answered. A large booking takes a few minutes.', 'ffcertificate' ), 'success' ),
			'invite_none'             => array( __( 'Nobody can be invited: the form is not open.', 'ffcertificate' ), 'warning' ),
			'invite_not_eligible'     => array( __( 'This person cannot be invited now: the form is not open, or they are not eligible.', 'ffcertificate' ), 'warning' ),
			'invite_no_page'          => array( __( 'No published page embeds the post-event form. Add the form to a page, then send again.', 'ffcertificate' ), 'error' ),
			'invite_failed'           => array( __( 'The invitation could not be sent.', 'ffcertificate' ), 'error' ),
			'operator_sent'           => array( __( 'The operator access was sent to whoever booked the event.', 'ffcertificate' ), 'success' ),
			'operator_revoked'        => array( __( 'The operator access was revoked.', 'ffcertificate' ), 'success' ),
			'operator_no_page'        => array( __( 'No operator page is set: put its address in Settings → General, then send again.', 'ffcertificate' ), 'error' ),
			'operator_no_email'       => array( __( 'Whoever booked the event has no valid e-mail address.', 'ffcertificate' ), 'error' ),
			'operator_expired'        => array( __( 'The event\'s operator access has already ended.', 'ffcertificate' ), 'warning' ),
			'operator_failed'         => array( __( 'The operator access could not be sent.', 'ffcertificate' ), 'error' ),
			'personalised'            => array( __( 'This event now has a form of its own. Edit it to change its text or layout.', 'ffcertificate' ), 'success' ),
			'personalise_failed'      => array( __( 'The event\'s form could not be personalised.', 'ffcertificate' ), 'error' ),
			'ended'                   => array( __( 'Check-in can no longer be opened today: the booking has ended. Mark attendance by hand below.', 'ffcertificate' ), 'warning' ),
			'not_today'               => array( __( 'Check-in opens only on the day itself, for an active booking.', 'ffcertificate' ), 'warning' ),
			'not_open'                => array( __( 'Check-in was not open.', 'ffcertificate' ), 'warning' ),
			'future'                  => array( __( 'Attendance cannot be marked for a day that has not come yet.', 'ffcertificate' ), 'warning' ),
			'denied'                  => array( __( 'You do not have permission to do that.', 'ffcertificate' ), 'error' ),
			'edit_denied'             => array( __( 'Check-in for this day has closed. Only someone allowed to correct attendance can mark or remove a presence now.', 'ffcertificate' ), 'error' ),
			'reason_required'         => array( __( 'Check-in for this day has closed: give the reason for the change, then try again.', 'ffcertificate' ), 'error' ),
			'failed'                  => array( __( 'The change could not be saved.', 'ffcertificate' ), 'error' ),
		);
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$booking = AudienceBookingReader::get_by_id( RequestInput::get_get_int( 'booking_id' ) );

		echo '<div class="wrap ffc-admin-page ffc-page-scheduling-attendance">';

		if ( null === $booking ) {
			echo '<h1>' . esc_html__( 'Attendance', 'ffcertificate' ) . '</h1>';
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Booking not found.', 'ffcertificate' ) . '</p></div></div>';
			return;
		}

		$days   = AudienceAttendanceRule::counted_days( $booking );
		$today  = AudienceBookingRules::today();
		$date   = self::resolve_day( $days, RequestInput::get_get_string( 'date' ), $today );
		$roster = AudienceAttendanceRoster::for_day( $booking, $date );
		$now    = time();
		$window = AudienceCheckinWindowReader::open_for( (int) ( $booking->id ?? 0 ), $date, $now );

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Attendance', 'ffcertificate' ) . '</h1>';
		AdminUI::render_button(
			array(
				'label' => __( 'Back to bookings', 'ffcertificate' ),
				'icon'  => 'chevron-left',
				'href'  => admin_url( 'admin.php?page=' . $this->menu_slug . '-bookings' ),
			)
		);
		echo '<hr class="wp-header-end">';

		$message = self::messages()[ RequestInput::get_get_key( 'message' ) ] ?? null;
		if ( null !== $message ) {
			echo '<div class="notice notice-' . esc_attr( $message[1] ) . ' is-dismissible"><p>' . esc_html( $message[0] ) . '</p></div>';
		}
		// The terminals read codes through Site PWA (#3173).
		echo AudienceAdminTerminals::site_pwa_notice( $now ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every part.

		echo '<p class="ffc-attendance-event"><strong>' . esc_html( (string) ( $booking->description ?? '' ) ) . '</strong> · ' . esc_html( self::event_line( $booking, $date, (int) $roster['total'] ) ) . '</p>';
		echo self::event_list_notice( $booking, $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every part.
		echo self::series_notice( $booking, $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every part.

		if ( count( $days ) > 1 ) {
			$this->render_day_picker( (int) ( $booking->id ?? 0 ), $days, $date );
		}

		// The editor layout the calendar screens use (#2360): vertical tabs,
		// Participants open unless a handler names another, and a summary
		// of the day beside them.
		$tabs   = self::tabs();
		$active = AudienceEditorTabs::active( array_column( $tabs, 'key' ), self::TAB_PARTICIPANTS );

		echo '<div class="ffc-boxed ffc-attendance"><div class="ffc-editor"><div class="ffc-editor__main">';
		AudienceEditorTabs::open( $tabs, $active );
		foreach ( $tabs as $tab ) {
			AudienceEditorTabs::panel_open( $tab, $active );
			switch ( $tab['key'] ) {
				case self::TAB_PARTICIPANTS:
					$this->render_participants_card( $booking, $date, $today, $roster );
					break;
				case self::TAB_CHECKIN:
					$this->render_checkin_card( $booking, $date, $today, $window, $now );
					break;
				case self::TAB_RULE:
					$this->render_rule_card( $booking, $date );
					break;
				default:
					$this->render_post_event_card( $booking, $date, $roster, $now );
			}
			AudienceEditorTabs::panel_close();
		}
		AudienceEditorTabs::close();
		echo '</div><div class="ffc-editor__side">';
		$this->render_checkin_side( $booking, $date, $roster, $now );
		$this->render_summary_card( $booking, $date, $today, $roster, $window, $now );
		echo '</div></div></div></div>';
	}

	/**
	 * The line under the event's name: place, day, hours and how many are
	 * expected (#2782).
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day shown.
	 * @param int    $total   People expected.
	 * @return string
	 */
	public static function event_line( object $booking, string $date, int $total ): string {
		$parts = array();
		$place = trim( (string) ( $booking->environment_name ?? '' ) );
		if ( '' !== $place ) {
			$parts[] = $place;
		}
		$parts[] = DateFormatter::format_wallclock_date( $date );
		if ( ! empty( $booking->is_all_day ) ) {
			$parts[] = __( 'All day', 'ffcertificate' );
		} else {
			$times = AudienceBookingRules::stored_day_times( $booking, $date );
			$start = DateFormatter::format_wallclock_time( $times['start_time'] . ':00' );
			$end   = DateFormatter::format_wallclock_time( $times['end_time'] . ':00' );
			if ( '' !== $start ) {
				$parts[] = '' === $end ? $start : $start . '–' . $end;
			}
		}
		/* translators: %s: number of people expected */
		$parts[] = sprintf( _n( '%s expected', '%s expected', $total, 'ffcertificate' ), number_format_i18n( $total ) );

		return implode( ' · ', $parts );
	}

	/**
	 * The screen's tabs, in display order.
	 *
	 * @return list<array{key: string, label: string, icon: string}>
	 */
	public static function tabs(): array {
		return array(
			array(
				'key'   => self::TAB_PARTICIPANTS,
				'label' => __( 'Participants', 'ffcertificate' ),
				'icon'  => 'ffc-icon-users',
			),
			array(
				'key'   => self::TAB_CHECKIN,
				'label' => __( 'Check-in', 'ffcertificate' ),
				'icon'  => 'ffc-icon-qr',
			),
			array(
				'key'   => self::TAB_RULE,
				'label' => __( 'Attendance rule', 'ffcertificate' ),
				'icon'  => 'ffc-icon-checkmark',
			),
			array(
				'key'   => self::TAB_POST_EVENT,
				'label' => __( 'Post-event form', 'ffcertificate' ),
				'icon'  => 'ffc-icon-award',
			),
		);
	}

	/**
	 * The tab a write lands back on, so the screen opens where the action was.
	 *
	 * @param string $action The write performed.
	 * @return string
	 */
	public static function tab_for( string $action ): string {
		$map = array(
			'open'            => self::TAB_CHECKIN,
			'checkin'         => self::TAB_CHECKIN,
			'close'           => self::TAB_CHECKIN,
			'rule'            => self::TAB_RULE,
			'post_event'      => self::TAB_POST_EVENT,
			'invite'          => self::TAB_POST_EVENT,
			'invite_all'      => self::TAB_POST_EVENT,
			'operator'        => self::TAB_POST_EVENT,
			'operator_revoke' => self::TAB_POST_EVENT,
			'personalise'     => self::TAB_POST_EVENT,
		);
		return $map[ $action ] ?? self::TAB_PARTICIPANTS;
	}

	/**
	 * The day at a glance, beside the tabs: the day shown, who is present,
	 * the check-in, the rule and the post-event form. The rule and form
	 * lines are refreshed by the same fragments as their tabs, and the count
	 * by the same poll as the list.
	 *
	 * @param object                    $booking Booking row.
	 * @param string                    $date    Day shown.
	 * @param string                    $today   Today.
	 * @param array<string, mixed>      $roster  Roster.
	 * @param array<string, mixed>|null $window  The window open now, if any.
	 * @param int                       $now     Unix time.
	 * @phpstan-param Roster $roster
	 * @return void
	 */
	private function render_summary_card( object $booking, string $date, string $today, array $roster, ?array $window, int $now ): void {
		$applied = AudiencePostEventForm::settings( $booking );

		// The Check-in tab draws its own side column; this one is for the others.
		$others = array_diff( array_column( self::tabs(), 'key' ), array( self::TAB_CHECKIN ) );
		echo '<div class="card ffc-attendance-summary" data-ffc-vtab-only="' . esc_attr( implode( ' ', $others ) ) . '"><h2 class="ffc-icon-clipboard">' . esc_html__( 'Summary', 'ffcertificate' ) . '</h2><dl class="ffc-facts">';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Day', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . esc_html( DateFormatter::format_wallclock_date( $date ) ) . '</dd>';
		/* translators: 1: people present, 2: people expected */
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Present', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . wp_kses_post( sprintf( __( '%1$s of %2$s', 'ffcertificate' ), '<strong class="ffc-attendance-present">' . (int) $roster['present'] . '</strong>', '<strong>' . (int) $roster['total'] . '</strong>' ) ) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Check-in', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . esc_html( self::checkin_state( $booking, $date, $today, $window, $now ) ) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Attendance rule', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value" id="ffc-attendance-summary-rule">' . esc_html( self::rule_summary( $booking ) ) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Post-event form', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value" id="ffc-attendance-summary-post-event">' . esc_html( self::post_event_status( $booking, $applied, AudiencePostEventForm::is_custom( $booking ) ) ) . '</dd>';
		echo '</dl></div>';
	}

	/**
	 * Whether the check-in of a day is over (#3240): an earlier day, or today
	 * once no window is open and the planned close has passed. A change made
	 * by hand after that is a correction, not a check-in.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @param string $today   Today (Y-m-d).
	 * @param int    $now     Unix time.
	 * @return bool
	 */
	public static function window_closed( object $booking, string $date, string $today, int $now ): bool {
		if ( $date < $today ) {
			return true;
		}
		if ( $date > $today ) {
			return false;
		}
		if ( null !== AudienceCheckinWindowReader::open_for( (int) ( $booking->id ?? 0 ), $date, $now ) ) {
			return false;
		}

		return AudienceCheckinWindowWriter::auto_close_at( $booking, $date ) <= $now;
	}

	/**
	 * The reason a hand change carries (#3240): '' while the window is open,
	 * the posted reason once it has closed, and null when the change is
	 * refused there — no correction capability, or no reason given.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @param string $today   Today (Y-m-d).
	 * @param int    $now     Unix time.
	 * @return string|null
	 */
	public static function late_change_reason( object $booking, string $date, string $today, int $now ): ?string {
		if ( ! self::window_closed( $booking, $date, $today, $now ) ) {
			return '';
		}
		if ( ! Capabilities::current_user_can_admin_or( self::EDIT_CAP ) ) {
			return null;
		}
		$reason = trim( RequestInput::get_post_string( 'mark_reason' ) );
		if ( '' === $reason ) {
			return null;
		}

		return mb_substr( $reason, 0, self::REASON_MAX );
	}

	/**
	 * The check-in in a few words, for the summary.
	 *
	 * @param object                    $booking Booking row.
	 * @param string                    $date    Day shown.
	 * @param string                    $today   Today.
	 * @param array<string, mixed>|null $window  The window open now, if any.
	 * @param int                       $now     Unix time.
	 * @return string
	 */
	public static function checkin_state( object $booking, string $date, string $today, ?array $window, int $now ): string {
		if ( 'active' !== ( $booking->status ?? '' ) ) {
			return __( 'None: the booking is cancelled', 'ffcertificate' );
		}
		if ( $date !== $today ) {
			return __( 'Opens only on the day itself', 'ffcertificate' );
		}
		if ( null !== $window ) {
			/* translators: %s: time check-in closes on its own */
			return sprintf( __( 'Open until %s', 'ffcertificate' ), DateFormatter::format_time( (int) $window['closes_at'] ) );
		}
		$closes = AudienceCheckinWindowWriter::auto_close_at( $booking, $date );
		if ( $closes <= $now ) {
			/* translators: %s: time check-in closed on its own */
			return sprintf( __( 'Closed at %s', 'ffcertificate' ), DateFormatter::format_time( $closes ) );
		}
		if ( AudienceCheckinPolicy::opens_itself( $booking ) && null === AudienceCheckinWindowReader::latest_for( (int) ( $booking->id ?? 0 ), $date ) ) {
			/* translators: %s: time check-in opens on its own */
			return sprintf( __( 'Opens on its own at %s', 'ffcertificate' ), DateFormatter::format_time( AudienceCheckinWindowWriter::planned_open_at( $booking, $date ) ) );
		}
		return __( 'Not open yet', 'ffcertificate' );
	}

	/**
	 * The day selector of a booking over several days.
	 *
	 * @param int      $booking_id Booking.
	 * @param string[] $days       Counted days.
	 * @param string   $date       Day shown.
	 * @return void
	 */
	private function render_day_picker( int $booking_id, array $days, string $date ): void {
		echo '<form method="get" class="ffc-attendance-day">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->slug() ) . '">';
		echo '<input type="hidden" name="booking_id" value="' . esc_attr( (string) $booking_id ) . '">';
		echo '<label for="ffc-attendance-date">' . esc_html__( 'Day', 'ffcertificate' ) . '</label> ';
		echo '<select id="ffc-attendance-date" name="date">';
		foreach ( $days as $day ) {
			echo '<option value="' . esc_attr( $day ) . '"' . selected( $day, $date, false ) . '>' . esc_html( DateFormatter::format_wallclock_date( $day ) ) . '</option>';
		}
		echo '</select> ';
		AdminUI::render_button(
			array(
				'label' => __( 'Show', 'ffcertificate' ),
				'icon'  => 'calendar',
				'type'  => 'submit',
			)
		);
		echo '</form>';
	}

	/**
	 * Hidden fields every write form carries.
	 *
	 * @param int    $booking_id Booking.
	 * @param string $action     Action.
	 * @param string $date       Day.
	 * @return string
	 */
	private function form_fields( int $booking_id, string $action, string $date ): string {
		return wp_nonce_field( self::nonce_action( $booking_id ), '_wpnonce', true, false )
			. '<input type="hidden" name="ffc_attendance_action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="date" value="' . esc_attr( $date ) . '">';
	}

	/**
	 * The form the Check-in tab saves (#2782): the window's times, who may
	 * check in and the paths. Controls outside it name it through `form`, so
	 * the window card and the side column's Save button reach it.
	 *
	 * @var string
	 */
	public const CHECKIN_FORM = 'ffc-checkin-form';

	/**
	 * The check-in tab (#1947, #2748, #2782): the window, then the paths with
	 * the terminals that hold the event. Who is present now sits in the side
	 * column.
	 *
	 * @param object                    $booking Booking row.
	 * @param string                    $date    Day shown.
	 * @param string                    $today   Today.
	 * @param array<string, mixed>|null $window  The window open now, if any.
	 * @param int                       $now     Unix time.
	 * @return void
	 */
	private function render_checkin_card( object $booking, string $date, string $today, ?array $window, int $now ): void {
		$can_edit = Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' );

		echo '<div class="card ffc-checkin-window"><h2 class="ffc-icon-clock">' . esc_html__( 'Check-in window', 'ffcertificate' ) . '</h2>';
		$this->render_window_times( $booking, $date, $can_edit );
		$this->render_window( $booking, $date, $today, $window, $now );
		echo '</div>';

		echo '<form method="post" id="' . esc_attr( self::CHECKIN_FORM ) . '" class="card ffc-checkin-paths-card">' . $this->form_fields( (int) ( $booking->id ?? 0 ), 'checkin', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		echo '<h2 class="ffc-icon-split">' . esc_html__( 'Check-in paths', 'ffcertificate' ) . '</h2>';
		$this->render_checkin_rules( $booking, $can_edit );
		echo '</form>';
	}

	/**
	 * When the window opens and closes, shown as times of the day on screen
	 * and stored as distances from every day's hours.
	 *
	 * @param object $booking  Booking row.
	 * @param string $date     Day shown.
	 * @param bool   $can_edit Whether the times can be changed.
	 * @return void
	 */
	private function render_window_times( object $booking, string $date, bool $can_edit ): void {
		$opens    = wp_date( 'H:i', AudienceCheckinWindowWriter::planned_open_at( $booking, $date ) );
		$closes   = wp_date( 'H:i', AudienceCheckinWindowWriter::auto_close_at( $booking, $date ) );
		$disabled = disabled( ! $can_edit, true, false );

		echo '<div class="ffc-checkin-times">';
		echo '<p class="ffc-checkin-time"><label for="ffc-checkin-opens">' . esc_html__( 'Opens', 'ffcertificate' ) . '</label>';
		echo '<input type="time" id="ffc-checkin-opens" name="checkin_opens" required form="' . esc_attr( self::CHECKIN_FORM ) . '" value="' . esc_attr( (string) $opens ) . '"' . $disabled . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() returns a fixed attribute.
		echo '<p class="ffc-checkin-time"><label for="ffc-checkin-closes">' . esc_html__( 'Closes', 'ffcertificate' ) . '</label>';
		echo '<input type="time" id="ffc-checkin-closes" name="checkin_closes" required form="' . esc_attr( self::CHECKIN_FORM ) . '" value="' . esc_attr( (string) $closes ) . '"' . $disabled . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() returns a fixed attribute.
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Check-in can be opened from the first time and closes on its own at the second. On an event of several days, each day keeps the same distance from its own start and end.', 'ffcertificate' ) . '</p>';
	}

	/**
	 * Who may check in, and the paths the event takes (#2748), saved with
	 * the window's times by the side column's Save (#2782).
	 *
	 * @param object $booking  Booking row.
	 * @param bool   $can_edit Whether the switches can be changed.
	 * @return void
	 */
	private function render_checkin_rules( object $booking, bool $can_edit ): void {
		echo '<div class="ffc-checkin-path">';
		AdminUI::render_toggle(
			array(
				'name'        => 'checkin_auto',
				'id'          => 'ffc-checkin-auto',
				'checked'     => AudienceCheckinPolicy::opens_itself( $booking ),
				'disabled'    => ! $can_edit,
				'label'       => __( 'Opens on its own', 'ffcertificate' ),
				'description' => __( 'Each day, check-in opens at the window\'s opening time and closes at its closing time with nobody pressing Open. Closing it by hand keeps it closed for that day; Open still works before the time.', 'ffcertificate' ),
			)
		);
		echo '</div>';

		AdminUI::render_segmented(
			array(
				'name'         => 'checkin_open',
				'id'           => 'ffc-checkin-open',
				'legend'       => __( 'Who may check in', 'ffcertificate' ),
				'value'        => AudienceCheckinPolicy::is_open( $booking ) ? '1' : '0',
				'disabled'     => ! $can_edit,
				'options'      => array(
					'0' => __( 'Enrolled only', 'ffcertificate' ),
					'1' => _x( 'Open', 'who may check in', 'ffcertificate' ),
				),
				'descriptions' => array(
					'0' => __( 'Only the people on this booking can check in.', 'ffcertificate' ),
					'1' => __( 'Anyone signed in can check in. Someone not on the booking shows as attendance without enrolment: it counts toward no attendance rule and earns no post-event invitation.', 'ffcertificate' ),
				),
			)
		);

		echo '<div class="ffc-checkin-path">';
		AdminUI::render_toggle(
			array(
				'name'        => 'checkin_qr',
				'checked'     => AudienceCheckinPolicy::qr_allowed( $booking ),
				'disabled'    => ! $can_edit,
				'label'       => __( 'Projected QR code', 'ffcertificate' ),
				'description' => __( 'An organiser projects a code in the room and participants scan it with their own phone.', 'ffcertificate' ),
			)
		);
		AdminUI::render_toggle(
			array(
				'name'        => 'checkin_qr_rotating',
				'checked'     => ! AudienceCheckinPolicy::qr_fixed( $booking ),
				'disabled'    => ! $can_edit,
				'label'       => __( 'Rotating code', 'ffcertificate' ),
				'description' => __( 'The code changes every few minutes, so it only works while a screen shows it. Off, each space keeps one code for every date, which can go on a slide and is sent to whoever booked the event; it is accepted only while check-in is open, and sending a new operator access replaces it.', 'ffcertificate' ),
			)
		);
		if ( AudienceCheckinPolicy::qr_fixed( $booking ) && '' === AudienceCheckinWindowWriter::space_location( $booking ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This space has no location, so the fixed code asks for none: anyone holding its image can check in from anywhere while check-in is open.', 'ffcertificate' ) . '</p></div>';
		}
		echo '</div>';

		echo '<div class="ffc-checkin-path">';
		AdminUI::render_toggle(
			array(
				'name'        => 'checkin_terminal',
				'checked'     => AudienceCheckinPolicy::terminal_allowed( $booking ),
				'disabled'    => ! $can_edit,
				'label'       => __( 'Terminal', 'ffcertificate' ),
				'description' => __( 'A participant shows the presence code from the app at a terminal on site; the terminal there is the proof of presence. Turning it off stops terminals from taking new readings for this event.', 'ffcertificate' ),
			)
		);
		if ( AudienceCheckinPolicy::terminal_allowed( $booking ) ) {
			$this->render_terminals( $booking, time() );
		}
		echo '</div>';

		// Sign-up at the event serves both paths (#3358), so it sits after them.
		echo '<div class="ffc-checkin-path">';
		$this->render_join_switch( $booking, $can_edit );
		echo '</div>';

		$this->render_checkout_rule( $booking, $can_edit );
	}

	/**
	 * Whether the event requires a check-out, and when it takes one (#2974).
	 * Every field shows whatever the switch, so a required number is never
	 * hidden from the browser's validation.
	 *
	 * @param object $booking  Booking row.
	 * @param bool   $can_edit Whether the fields can be changed.
	 * @return void
	 */
	private function render_checkout_rule( object $booking, bool $can_edit ): void {
		$rule = AudienceCheckoutPolicy::settings( $booking );
		echo '<div class="ffc-checkin-path ffc-checkout-rule">';
		AdminUI::render_toggle(
			array(
				'name'        => 'checkout_required',
				'id'          => 'ffc-checkout-required',
				'checked'     => $rule['required'],
				'disabled'    => ! $can_edit,
				'label'       => __( 'Requires check-out', 'ffcertificate' ),
				'description' => __( 'A day counts, and the certificate is released, only after the person checks out: the second reading of their presence code at the terminal. A day without a check-out stays pending.', 'ffcertificate' ),
			)
		);
		AdminUI::render_segmented(
			array(
				'name'         => 'checkout_rule',
				'id'           => 'ffc-checkout-rule',
				'legend'       => __( 'When the check-out is accepted', 'ffcertificate' ),
				'value'        => $rule['rule'],
				'disabled'     => ! $can_edit,
				'options'      => array(
					\FreeFormCertificate\Core\CheckoutRule::STAY   => __( 'Minimum stay', 'ffcertificate' ),
					\FreeFormCertificate\Core\CheckoutRule::WINDOW => __( 'Window at the end', 'ffcertificate' ),
				),
				'descriptions' => array(
					\FreeFormCertificate\Core\CheckoutRule::STAY   => __( 'Recommended: counted from each person\'s own check-in, so it holds when the event runs late or ends early.', 'ffcertificate' ),
					\FreeFormCertificate\Core\CheckoutRule::WINDOW => __( 'The same for everyone: from some minutes before each day ends until some minutes after.', 'ffcertificate' ),
				),
			)
		);
		$field = static function ( string $name, string $label, int $value, bool $can_edit ): void {
			echo '<label class="ffc-checkout-minutes" for="ffc-' . esc_attr( str_replace( '_', '-', $name ) ) . '">' . esc_html( $label ) . ' ';
			echo '<input type="number" id="ffc-' . esc_attr( str_replace( '_', '-', $name ) ) . '" name="' . esc_attr( $name ) . '" min="0" max="' . esc_attr( (string) \FreeFormCertificate\Core\CheckoutRule::MINUTES_MAX ) . '" step="1" required class="small-text" value="' . esc_attr( (string) $value ) . '"' . disabled( ! $can_edit, true, false ) . '> ';
			echo esc_html__( 'minutes', 'ffcertificate' ) . '</label>';
		};
		echo '<p class="ffc-checkout-fields">';
		$field( 'checkout_min_stay', __( 'Minimum stay after the check-in', 'ffcertificate' ), $rule['min_stay'], $can_edit );
		echo '</p><p class="ffc-checkout-fields">';
		$field( 'checkout_opens_before', __( 'Window opens before the day ends', 'ffcertificate' ), $rule['opens_before'], $can_edit );
		$field( 'checkout_closes_after', __( 'and closes after it ends', 'ffcertificate' ), $rule['closes_after'], $can_edit );
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Each day of a multi-day event needs its own check-in and check-out. The check-out never closes later than the day\'s check-in window.', 'ffcertificate' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The switch that lets a person without the app sign up from the
	 * terminal's code (#2968). The sign-up is the certificate form linked to
	 * the booking, so without one the switch is locked and says why.
	 *
	 * @param object $booking  Booking row.
	 * @param bool   $can_edit Whether the switches can be changed.
	 * @return void
	 */
	private function render_join_switch( object $booking, bool $can_edit ): void {
		$form_id = AudienceCheckinPolicy::join_form( $booking );
		$reason  = '';
		if ( $form_id <= 0 ) {
			$reason = __( 'Link a certificate form to this event on the Post-event form tab first: that form is where a person signs up.', 'ffcertificate' );
		} elseif ( ! \FreeFormCertificate\Frontend\CertificateFormTarget::makes_account( $form_id ) ) {
			$reason = __( 'The linked certificate form needs a CPF/RF field and an e-mail field: they are what the account is made from.', 'ffcertificate' );
		}
		AdminUI::render_toggle(
			array(
				'name'        => 'checkin_join',
				'id'          => 'ffc-checkin-join',
				'checked'     => '' === $reason && AudienceCheckinPolicy::join_on( $booking ),
				'disabled'    => ! $can_edit || '' !== $reason,
				'label'       => __( 'Accepts on-site sign-up', 'ffcertificate' ),
				'description' => '' !== $reason
					? $reason
					: __( 'A person who is not enrolled, or has no account, can sign up from the event\'s code: the terminal shows one for people without the app, and the projected code offers it after the scan. Their phone opens the linked certificate form, and submitting it creates their account, records their presence and admits them to the event if they were not enrolled.', 'ffcertificate' ),
			)
		);
	}

	/**
	 * The terminals that hold the event now (#2748, #2782): each one's last
	 * contact and queue, a link to it, the button that pairs another, and how
	 * many of the allowed the event uses.
	 *
	 * @param object $booking Booking row.
	 * @param int    $now     Unix time.
	 * @return void
	 */
	public function render_terminals( object $booking, int $now ): void {
		$terminals = AudienceTerminalReader::active_for_target( (int) ( $booking->id ?? 0 ), $now );
		$limit     = AudienceTerminalPairing::limits()['booking'];
		$list_url  = admin_url( 'admin.php?page=' . $this->menu_slug . AudienceAdminTerminals::SLUG_SUFFIX );

		if ( array() === $terminals ) {
			echo '<p class="description">' . esc_html__( 'No terminal holds this event yet.', 'ffcertificate' ) . '</p>';
		} else {
			echo '<ul class="ffc-checkin-terminals">';
			foreach ( $terminals as $terminal ) {
				$label = '' !== $terminal['label'] ? $terminal['label'] : sprintf( /* translators: %d: terminal id */ __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] );
				$seen  = null === $terminal['last_seen_at']
					? __( 'not used yet', 'ffcertificate' )
					/* translators: %s: date and time the terminal was last seen */
					: sprintf( __( 'seen %s', 'ffcertificate' ), DateFormatter::format_datetime( $terminal['last_seen_at'] ) );
				echo '<li><span class="ffc-checkin-terminal-name"><strong>' . esc_html( $label ) . '</strong> · ' . esc_html( $seen );
				if ( $terminal['queued'] > 0 ) {
					/* translators: %d: number of readings waiting to be sent */
					echo ' · <span class="ffc-checkin-terminal-queued">' . esc_html( sprintf( _n( '%d waiting to be sent', '%d waiting to be sent', $terminal['queued'], 'ffcertificate' ), $terminal['queued'] ) ) . '</span>';
				}
				echo '</span>';
				AdminUI::render_button(
					array(
						'label' => __( 'View', 'ffcertificate' ),
						'icon'  => 'eye',
						'href'  => $list_url,
					)
				);
				echo '</li>';
			}
			echo '</ul>';
		}

		echo '<p class="ffc-checkin-terminal-actions">';
		/* translators: 1: terminals holding the event, 2: terminals allowed per event */
		echo '<span class="ffc-checkin-terminal-count">' . esc_html( sprintf( __( '%1$d of %2$d allowed in this event', 'ffcertificate' ), count( $terminals ), $limit ) ) . '</span></p>';
	}

	/**
	 * The side column of the Check-in tab (#2782): the Save that sends the
	 * tab's form, then who is present now by path, and a warning while a
	 * terminal still holds readings it has not sent.
	 *
	 * @param object               $booking Booking row.
	 * @param string               $date    Day shown.
	 * @param array<string, mixed> $roster  Roster.
	 * @param int                  $now     Unix time.
	 * @phpstan-param Roster $roster
	 * @return void
	 */
	private function render_checkin_side( object $booking, string $date, array $roster, int $now ): void {
		$only = ' data-ffc-vtab-only="' . esc_attr( self::TAB_CHECKIN ) . '"';

		if ( Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
			echo '<div class="card ffc-checkin-save"' . $only . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_attr() above.
			AdminUI::render_button(
				array(
					'label'    => __( 'Save changes', 'ffcertificate' ),
					'category' => 'primary',
					'icon'     => 'save',
					'type'     => 'submit',
					'attrs'    => array( 'form' => self::CHECKIN_FORM ),
				)
			);
			echo '</div>';
		}

		$counts = self::attendance_by_path( AudienceEventAttendance::list_of( $booking ), $date );
		$labels = array(
			AudienceAttendanceWriter::METHOD_TERMINAL => __( 'Terminal', 'ffcertificate' ),
			AudienceAttendanceWriter::METHOD_QR       => __( 'Projected QR code', 'ffcertificate' ),
			AudienceAttendanceWriter::METHOD_MANUAL   => __( 'By hand', 'ffcertificate' ),
		);

		echo '<div class="card ffc-checkin-now"' . $only . '><h2 class="ffc-icon-users">' . esc_html__( 'Attendance now', 'ffcertificate' ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_attr() above.
		/* translators: %s: people expected */
		echo '<p class="ffc-checkin-now-total"><strong class="ffc-attendance-present">' . (int) $roster['present'] . '</strong> <span>' . esc_html( sprintf( __( 'of %s', 'ffcertificate' ), number_format_i18n( (int) $roster['total'] ) ) ) . '</span></p>';
		echo '<dl class="ffc-facts ffc-checkin-by-path">';
		foreach ( $labels as $method => $label ) {
			echo '<dt class="ffc-facts__label">' . esc_html( $label ) . '</dt><dd class="ffc-facts__value">' . esc_html( (string) ( $counts[ $method ] ?? 0 ) ) . '</dd>';
		}
		echo '</dl>';
		echo '<p class="description">' . esc_html__( 'Someone who used both paths counts once.', 'ffcertificate' ) . '</p>';
		echo '</div>';

		self::render_unsent_warning( $booking, $now, $only );
	}

	/**
	 * A warning while any terminal that holds the event still keeps readings
	 * it has not sent, naming each one and when it was last seen.
	 *
	 * @param object $booking Booking row.
	 * @param int    $now     Unix time.
	 * @param string $attrs   Extra attributes for the notice, already escaped.
	 * @return void
	 */
	public static function render_unsent_warning( object $booking, int $now, string $attrs = '' ): void {
		$unsent = array_values(
			array_filter(
				AudienceTerminalReader::active_for_target( (int) ( $booking->id ?? 0 ), $now ),
				static fn( array $terminal ): bool => $terminal['queued'] > 0
			)
		);
		if ( array() === $unsent ) {
			return;
		}

		$names = array();
		foreach ( $unsent as $terminal ) {
			$label   = '' !== $terminal['label'] ? $terminal['label'] : sprintf( /* translators: %d: terminal id */ __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] );
			$names[] = null === $terminal['last_seen_at']
				? $label
				/* translators: 1: terminal name, 2: time it was last seen */
				: sprintf( __( '%1$s, seen at %2$s', 'ffcertificate' ), $label, DateFormatter::format_time( $terminal['last_seen_at'] ) );
		}

		$count = count( $unsent );
		echo '<div class="notice notice-warning inline ffc-checkin-unsent"' . $attrs . '><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The caller passes escaped attributes.
		echo esc_html(
			sprintf(
				/* translators: 1: number of terminals, 2: their names and when they were last seen */
				_n( '%1$d terminal has not sent its readings yet (%2$s). The list may be incomplete until it does.', '%1$d terminals have not sent their readings yet (%2$s). The list may be incomplete until they do.', $count, 'ffcertificate' ),
				$count,
				implode( '; ', $names )
			)
		);
		echo '</p></div>';
	}

	/**
	 * The day's check-in window: closed, open, or how to open it.
	 *
	 * @param object                    $booking Booking row.
	 * @param string                    $date    Day shown.
	 * @param string                    $today   Today.
	 * @param array<string, mixed>|null $window  The window open now, if any.
	 * @param int                       $now     Unix time.
	 * @return void
	 */
	private function render_window( object $booking, string $date, string $today, ?array $window, int $now ): void {
		$booking_id = (int) ( $booking->id ?? 0 );
		$qr         = AudienceCheckinPolicy::qr_allowed( $booking );

		if ( 'active' !== ( $booking->status ?? '' ) ) {
			echo '<p>' . esc_html__( 'This booking is cancelled, so it takes no check-in.', 'ffcertificate' ) . '</p>';
			return;
		}

		if ( ! $qr && ! AudienceCheckinPolicy::terminal_allowed( $booking ) ) {
			echo '<p>' . esc_html__( 'This event takes no check-in: both paths are off. Attendance can still be marked by hand on the Participants tab.', 'ffcertificate' ) . '</p>';
			return;
		}

		if ( $date !== $today ) {
			echo '<p>' . esc_html__( 'Check-in opens only on the day itself. Attendance on other days can be marked by hand on the Participants tab.', 'ffcertificate' ) . '</p>';
			return;
		}

		if ( null !== $window ) {
			echo '<p class="ffc-attendance-open"><span class="ffc-attendance-badge ffc-attendance-badge-open">' . esc_html__( 'Open', 'ffcertificate' ) . '</span> ';
			echo $qr
				/* translators: 1: time check-in closes on its own, 2: rotation in seconds */
				? esc_html( sprintf( __( 'Closes on its own at %1$s. The code changes every %2$d seconds.', 'ffcertificate' ), DateFormatter::format_time( $window['closes_at'] ), $window['rotation_seconds'] ) )
				/* translators: %s: time check-in closes on its own */
				: esc_html( sprintf( __( 'Closes on its own at %s.', 'ffcertificate' ), DateFormatter::format_time( $window['closes_at'] ) ) );
			echo '</p>';
			if ( $qr && array() !== $window['geofence_locations'] ) {
				echo '<p class="ffc-icon-map-pin">' . esc_html__( 'Participants must be inside one of the selected areas.', 'ffcertificate' ) . '</p>';
			}
			echo '<form method="post" class="ffc-attendance-actions">' . $this->form_fields( $booking_id, 'close', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
			$this->render_close_checkout( $booking, $date, $now );
			if ( $qr ) {
				AdminUI::render_button(
					array(
						'label'    => __( 'Project the QR code', 'ffcertificate' ),
						'category' => 'primary',
						'icon'     => 'monitor',
						'href'     => $this->url(
							$booking_id,
							array(
								'view' => self::VIEW_PROJECT,
								'date' => $date,
							)
						),
						'attrs'    => array(
							'target' => '_blank',
							'rel'    => 'noopener',
						),
					)
				);
			}
			AdminUI::render_button(
				array(
					'label'    => __( 'Close check-in', 'ffcertificate' ),
					'category' => 'caution',
					'icon'     => 'lock',
					'type'     => 'submit',
				)
			);
			echo '</form>';
			return;
		}

		$closes = AudienceCheckinWindowWriter::auto_close_at( $booking, $date );
		if ( $closes <= $now ) {
			/* translators: %s: time check-in closed on its own */
			echo '<p>' . esc_html( sprintf( __( 'Check-in closed on its own at %s. Attendance can still be marked by hand on the Participants tab.', 'ffcertificate' ), DateFormatter::format_time( $closes ) ) ) . '</p>';
			return;
		}

		echo '<form method="post" class="ffc-attendance-open-form">' . $this->form_fields( $booking_id, 'open', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		if ( $qr ) {
			$fixed = AudienceCheckinPolicy::qr_fixed( $booking );
			if ( $fixed ) {
				echo '<p>' . esc_html__( 'The code stays the same while check-in is open.', 'ffcertificate' ) . '</p>';
			} else {
				echo '<p><label for="ffc-attendance-rotation">' . esc_html__( 'The code changes every', 'ffcertificate' ) . '</label> <select id="ffc-attendance-rotation" name="rotation_seconds">';
				foreach ( AudienceCheckinCode::ROTATIONS as $seconds ) {
					$label = 60 === $seconds
						? __( '1 minute', 'ffcertificate' )
						/* translators: %d: number of minutes */
						: sprintf( __( '%d minutes', 'ffcertificate' ), intdiv( $seconds, 60 ) );
					echo '<option value="' . esc_attr( (string) $seconds ) . '"' . selected( 60, $seconds, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></p>';
			}

			$locations = \FreeFormCertificate\Security\GeofenceLocationRegistry::get_all();
			if ( array() !== $locations ) {
				// A fixed code can be photographed, so the space's own
				// location starts ticked (#3372), as an automatic window takes it.
				$space = $fixed ? AudienceCheckinWindowWriter::space_location( $booking ) : '';
				echo '<fieldset class="ffc-attendance-geofence"><legend>' . esc_html__( 'Require the participant to be inside (optional)', 'ffcertificate' ) . '</legend>';
				foreach ( $locations as $location ) {
					$id = (string) ( $location['id'] ?? '' );
					echo '<label><input type="checkbox" name="geofence_locations[]" value="' . esc_attr( $id ) . '"' . checked( $space, $id, false ) . '> ' . esc_html( (string) ( $location['name'] ?? $id ) ) . '</label>';
				}
				echo '<p class="description">' . esc_html__( 'The position comes from the participant\'s browser and can be faked: an area makes checking in from elsewhere harder, it does not prove presence.', 'ffcertificate' ) . '</p></fieldset>';
			}
		} else {
			echo '<p class="description">' . esc_html__( 'Opening check-in lets the terminals that hold this event record readings. The projected QR code is off for this event.', 'ffcertificate' ) . '</p>';
		}

		$opens = AudienceCheckinWindowWriter::planned_open_at( $booking, $date );
		if ( $opens > $now ) {
			/* translators: 1: time check-in can be opened, 2: time it closes on its own */
			echo '<p class="description">' . esc_html( sprintf( __( 'Check-in can be opened from %1$s and closes on its own at %2$s.', 'ffcertificate' ), DateFormatter::format_time( $opens ), DateFormatter::format_time( $closes ) ) ) . '</p>';
		} else {
			/* translators: %s: time check-in closes on its own */
			echo '<p class="description">' . esc_html( sprintf( __( 'Check-in closes on its own at %s.', 'ffcertificate' ), DateFormatter::format_time( $closes ) ) ) . '</p>';
		}
		AdminUI::render_button(
			array(
				'label'    => __( 'Open check-in', 'ffcertificate' ),
				'category' => 'primary',
				'icon'     => 'unlock',
				'type'     => 'submit',
				'disabled' => $opens > $now,
			)
		);
		echo '</form>';
	}

	/**
	 * How many people were recorded present on a day, by path.
	 *
	 * @param int    $booking_id Booking.
	 * @param string $date       Day (Y-m-d).
	 * @return array<string, int>
	 */
	public static function attendance_by_path( int $booking_id, string $date ): array {
		$counts = array();
		foreach ( AudienceAttendanceReader::for_day( $booking_id, $date ) as $line ) {
			$method            = (string) $line['method'];
			$counts[ $method ] = ( $counts[ $method ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * The attendance-rule card.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day shown.
	 * @return void
	 */
	private function render_rule_card( object $booking, string $date ): void {
		$rule     = AudienceAttendanceRule::of( $booking );
		$can_edit = Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' );
		$id       = $can_edit ? (int) ( $booking->id ?? 0 ) : 0;

		echo '<form method="post">' . $this->form_fields( (int) ( $booking->id ?? 0 ), 'rule', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		AdminUI::render_segmented(
			array(
				'name'         => 'attendance_mode',
				'id'           => 'ffc-attendance-mode',
				'data'         => RecordAutosave::attrs( 'audience_booking', $id, 'attendance_mode' ),
				'legend'       => __( 'Attendance rule', 'ffcertificate' ),
				'value'        => $rule['mode'],
				'disabled'     => ! $can_edit,
				'options'      => array(
					AudienceAttendanceRule::SINGLE => __( 'Any day', 'ffcertificate' ),
					AudienceAttendanceRule::TOTAL  => __( 'Share of days', 'ffcertificate' ),
				),
				'descriptions' => array(
					AudienceAttendanceRule::SINGLE => __( 'Present on at least one day counts as attended.', 'ffcertificate' ),
					AudienceAttendanceRule::TOTAL  => __( 'Present on at least the share below of the booked days counts as attended. Skipped days do not count.', 'ffcertificate' ),
				),
			)
		);
		echo '<p class="ffc-collapsed-target" data-ffc-master="ffc-attendance-mode" data-ffc-master-value="' . esc_attr( AudienceAttendanceRule::TOTAL ) . '"><label for="ffc-attendance-percent">' . esc_html__( 'Minimum share of days (%)', 'ffcertificate' ) . '</label> ';
		echo '<input type="number" id="ffc-attendance-percent" name="attendance_min_percent" min="1" max="100" step="1" required class="small-text" value="' . esc_attr( (string) ( $rule['percent'] > 0 ? $rule['percent'] : AudienceAttendanceRule::DEFAULT_PERCENT ) ) . '"' . self::data_attrs( RecordAutosave::attrs( 'audience_booking', $id, 'attendance_min_percent' ) ) . disabled( ! $can_edit, true, false ) . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- data_attrs() escapes each name and value.
		echo '<p class="description" id="ffc-attendance-rule-summary">' . esc_html( self::rule_summary( $booking ) ) . '</p>';
		echo '</form>';
	}

	/**
	 * The post-event form card (#1948): what applies to this booking, and the
	 * switch that gives it settings of its own instead of its calendar's.
	 *
	 * @param object               $booking Booking row.
	 * @param string               $date    Day shown.
	 * @param array<string, mixed> $roster  Roster, for the names and the rule.
	 * @param int                  $now     Unix time.
	 * @phpstan-param Roster $roster
	 * @return void
	 */
	private function render_post_event_card( object $booking, string $date, array $roster, int $now ): void {
		$can_edit    = Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' );
		$custom      = AudiencePostEventForm::is_custom( $booking );
		$applied     = AudiencePostEventForm::settings( $booking );
		$schedule_id = (int) ( $booking->schedule_id ?? 0 );
		$schedule    = $schedule_id > 0 ? AudienceScheduleRepository::get_by_id( $schedule_id ) : null;
		// The fields start from what applies now, so turning the switch on
		// begins from the calendar's choice rather than from nothing.
		$fields = $custom ? $applied : AudiencePostEventForm::of_schedule( $schedule );
		$id     = $can_edit ? (int) ( $booking->id ?? 0 ) : 0;

		echo '<p class="ffc-attendance-post-event-status" id="ffc-attendance-post-event-status">' . esc_html( self::post_event_status( $booking, $applied, $custom ) ) . '</p>';
		// Always printed, hidden while empty, so an autosave that picks a form
		// with no page can show it without a reload (#2026).
		$no_page = AudienceFormInviteMailer::missing_page_text( $applied['form_id'] );
		echo '<div id="ffc-post-event-no-page" class="notice notice-warning inline ffc-post-event-no-page' . ( '' === $no_page ? ' hidden' : '' ) . '" data-ffc-fragment-hide-empty><p data-ffc-fragment-text>' . esc_html( $no_page ) . '</p></div>';
		echo '<form method="post">' . $this->form_fields( (int) ( $booking->id ?? 0 ), 'post_event', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		echo '<p>';
		AdminUI::render_toggle(
			array(
				'name'     => 'post_event_custom',
				'id'       => 'ffc-post-event-custom',
				'data'     => RecordAutosave::attrs( 'audience_booking', $id, 'post_event_custom' ),
				'checked'  => $custom,
				'disabled' => ! $can_edit,
				'label'    => __( 'Use settings of its own for this booking', 'ffcertificate' ),
			)
		);
		echo '</p><p class="description">' . esc_html__( 'Off, the booking follows its calendar. On, the settings below apply to this booking only; choose None to invite nobody.', 'ffcertificate' ) . '</p>';
		echo '<div class="ffc-collapsed-target" data-ffc-master="ffc-post-event-custom">';
		echo '<p><label for="ffc-post-event-form">' . esc_html__( 'Certificate form', 'ffcertificate' ) . '</label> ';
		AudienceAdminCalendar::render_form_select( 'post_event_form', 'ffc-post-event-form', $fields['form_id'], ! $can_edit, RecordAutosave::attrs( 'audience_booking', $id, 'post_event_form_id' ) );
		echo '</p><p><label for="ffc-post-event-days">' . esc_html__( 'Days open', 'ffcertificate' ) . '</label> ';
		echo '<input type="number" id="ffc-post-event-days" name="post_event_window_days" min="1" max="' . esc_attr( (string) AudiencePostEventForm::MAX_WINDOW_DAYS ) . '" step="1" required class="small-text" value="' . esc_attr( (string) $fields['window_days'] ) . '"' . self::data_attrs( RecordAutosave::attrs( 'audience_booking', $id, 'post_event_window_days' ) ) . disabled( ! $can_edit, true, false ) . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- data_attrs() escapes each name and value.
		echo '<p>';
		AdminUI::render_toggle(
			array(
				'name'     => 'post_event_attendees_only',
				'data'     => RecordAutosave::attrs( 'audience_booking', $id, 'post_event_attendees_only' ),
				'checked'  => $fields['attendees_only'],
				'disabled' => ! $can_edit,
				'label'    => __( 'Invite only people whose attendance meets the rule', 'ffcertificate' ),
			)
		);
		echo '</p><p>';
		AdminUI::render_toggle(
			array(
				'name'     => 'post_event_auto_issue',
				'data'     => RecordAutosave::attrs( 'audience_booking', $id, 'post_event_auto_issue' ),
				'checked'  => $fields['auto_issue'],
				'disabled' => ! $can_edit,
				'label'    => __( 'Issue the certificate of everyone whose attendance meets the rule, from their profile', 'ffcertificate' ),
			)
		);
		echo '</p></div>';
		// The event's signers (#3357), apart from the switch above: a booking
		// may name its own signers while following its calendar's form.
		echo '<h4>' . esc_html__( 'Signers', 'ffcertificate' ) . '</h4>';
		AudienceAdminCalendar::render_signer_selects( '', 'audience_booking', $id, AudienceEventSigners::own( $booking ), $can_edit );
		echo '<p class="description">' . esc_html__( 'Who signs this event\'s certificates. With no signer chosen in any position, the calendar\'s signers apply, and then the certificate form\'s.', 'ffcertificate' ) . '</p>';
		if ( $can_edit ) {
			echo '<p class="description">' . esc_html__( 'Changes save as you make them. Reload the page to see the invitations.', 'ffcertificate' ) . '</p>';
		}
		echo '</form>';
		$this->render_personalise( $booking, $date, $applied );

		if ( AudiencePostEventForm::is_form( $applied['form_id'] ) && array() !== $roster['rows'] ) {
			$this->render_invite_tracking( $booking, $date, $roster, $now );
		}

		$this->render_operator_access( $booking, $date, $now );
	}

	/**
	 * The event's own form (#3362): a link to edit the copy it uses, or the
	 * button that makes one from the form that applies.
	 *
	 * @param object               $booking Booking row.
	 * @param string               $date    Day shown.
	 * @param array<string, mixed> $applied The post-event settings in force.
	 * @return void
	 */
	private function render_personalise( object $booking, string $date, array $applied ): void {
		$own = AudienceEventForm::own_copy( $booking );
		if ( ! AudiencePostEventForm::is_form( (int) ( $applied['form_id'] ?? 0 ) ) ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Form of this event', 'ffcertificate' ) . '</h4>';
		if ( $own > 0 ) {
			echo '<p class="description">' . esc_html__( 'This event uses a copy of the form made for it alone; editing the copy changes no other event.', 'ffcertificate' ) . '</p>';
			if ( AudienceEventForm::can_personalise() ) {
				echo '<p>';
				AdminUI::render_button(
					array(
						'label' => __( 'Edit this event\'s form', 'ffcertificate' ),
						'icon'  => 'edit',
						'href'  => (string) get_edit_post_link( $own, 'raw' ),
					)
				);
				echo '</p>';
			}
			return;
		}

		echo '<p class="description">' . esc_html__( 'Personalising copies the form that applies, with a page that embeds it, for this event only, so its text or layout can change without touching the calendar\'s other events.', 'ffcertificate' ) . '</p>';
		if ( ! AudienceEventForm::can_personalise() ) {
			echo '<p class="description">' . esc_html__( 'Ask someone who manages forms to personalise it.', 'ffcertificate' ) . '</p>';
			return;
		}
		echo '<form method="post">' . $this->form_fields( (int) ( $booking->id ?? 0 ), 'personalise', $date ) . '<p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		AdminUI::render_button(
			array(
				'label' => __( 'Personalise this event\'s form', 'ffcertificate' ),
				'icon'  => 'copy',
				'type'  => 'submit',
			)
		);
		echo '</p></form>';
	}

	/**
	 * The event's operator access (#3361): whether it is open, and the
	 * buttons that send a new one or end it.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day shown.
	 * @param int    $now     Unix time.
	 * @return void
	 */
	private function render_operator_access( object $booking, string $date, int $now ): void {
		$lead   = AudienceOperatorAccess::lead( $booking );
		$active = AudienceOperatorAccess::active( $lead, $now );

		echo '<h4>' . esc_html__( 'Operator access', 'ffcertificate' ) . '</h4>';
		echo '<p class="description">' . esc_html__( 'A link and a code, e-mailed to whoever booked the event, that show its attendance and certificates and download them as CSV, without logging in. Sending again replaces the earlier link.', 'ffcertificate' ) . '</p>';
		echo '<p class="ffc-attendance-operator-status">' . esc_html(
			$active
				? sprintf(
					/* translators: %s: date and time the access ends */
					__( 'Open until %s.', 'ffcertificate' ),
					DateFormatter::format_datetime( AudienceOperatorAccess::expires_at( $lead ) )
				)
				: __( 'No access is open.', 'ffcertificate' )
		) . '</p>';

		if ( ! Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
			return;
		}

		// A space whose projected code rotates has no image to send (#3372).
		if ( array() !== AudienceFixedCheckinQr::rotating( $lead ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This event still rotates its check-in code, so the e-mail goes without a QR code. To send it, switch Rotating code off on the Check-in tab first.', 'ffcertificate' ) . '</p></div>';
		}

		echo '<form method="post">' . $this->form_fields( (int) ( $booking->id ?? 0 ), 'operator', $date ) . '<p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		AdminUI::render_button(
			array(
				'label' => $active ? __( 'Send a new access', 'ffcertificate' ) : __( 'Send the access', 'ffcertificate' ),
				'icon'  => 'send',
				'type'  => 'submit',
			)
		);
		if ( $active ) {
			echo ' ';
			AdminUI::render_button(
				array(
					'label'    => __( 'Revoke', 'ffcertificate' ),
					'category' => 'danger',
					'icon'     => 'cross',
					'type'     => 'submit',
					'name'     => 'operator_revoke',
					'value'    => '1',
				)
			);
		}
		echo '</p></form>';
	}

	/**
	 * Who was invited to the post-event form, and what they did with it.
	 *
	 * @param object               $booking Booking row.
	 * @param string               $date    Day shown.
	 * @param array<string, mixed> $roster  Roster.
	 * @param int                  $now     Unix time.
	 * @phpstan-param Roster $roster
	 * @return void
	 */
	private function render_invite_tracking( object $booking, string $date, array $roster, int $now ): void {
		$booking_id = (int) ( $booking->id ?? 0 );
		$invited    = AudienceFormInviteReader::for_booking( $booking_id );
		$answers    = AudienceFormInviteReader::answers( $booking_id );
		$open       = AudiencePostEventForm::is_open( $booking, $now );
		$people     = $open ? AudiencePostEventForm::people( $booking ) : array();

		echo '<h3>' . esc_html__( 'Invitations', 'ffcertificate' ) . '</h3>';
		if ( $open && AudiencePostEventForm::settings( $booking )['auto_issue'] ) {
			$pending = AudienceCertificateAutoIssue::pending( $booking );
			echo '<p class="description ffc-attendance-auto-pending">' . esc_html(
				0 === $pending
					? __( 'Certificates are issued automatically: everyone whose attendance meets the rule has theirs.', 'ffcertificate' )
					: sprintf(
						/* translators: %d: number of people */
						_n( 'Certificates are issued automatically: %d person whose attendance meets the rule has none yet, because their profile lacks a value the form asks for or the hourly run has not reached them; they are invited to complete it.', 'Certificates are issued automatically: %d people whose attendance meets the rule have none yet, because their profile lacks a value the form asks for or the hourly run has not reached them; they are invited to complete it.', $pending, 'ffcertificate' ),
						$pending
					)
			) . '</p>';
		}
		echo '<form method="post">' . $this->form_fields( $booking_id, 'invite', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		echo '<table class="widefat striped ffc-attendance-invites"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Name', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Attendance', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Invited', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Answer', 'ffcertificate' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'ffcertificate' ) . '</span></th>';
		echo '</tr></thead><tbody>';

		foreach ( $roster['rows'] as $row ) {
			$user_id = $row['user_id'];
			echo '<tr data-user-id="' . esc_attr( (string) $user_id ) . '">';
			echo '<td>' . esc_html( $row['name'] ) . '</td>';
			echo '<td>' . ( $row['met'] ? '<span class="ffc-attendance-badge ffc-attendance-badge-open">' . esc_html__( 'Met', 'ffcertificate' ) . '</span>' : '—' ) . '</td>';
			echo '<td>' . esc_html( self::invite_cell( $invited[ $user_id ] ?? null ) ) . '</td>';
			echo '<td>' . esc_html( self::answer_label( $answers[ $user_id ] ?? null ) ) . '</td>';
			echo '<td class="ffc-attendance-row-actions">';
			if ( $open && ! isset( $answers[ $user_id ] ) && true === AudiencePostEventForm::eligibility( $booking, $user_id, $now, $people ) ) {
				AdminUI::render_button(
					array(
						'label' => isset( $invited[ $user_id ] ) ? __( 'Resend', 'ffcertificate' ) : __( 'Send', 'ffcertificate' ),
						'icon'  => 'send',
						'type'  => 'submit',
						'name'  => 'invite_user',
						'value' => (string) $user_id,
					)
				);
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $open ) {
			echo '<p>';
			AdminUI::render_button(
				array(
					'label' => __( 'Send to everyone who has not answered', 'ffcertificate' ),
					'icon'  => 'send',
					'type'  => 'submit',
					'name'  => 'invite_all',
					'value' => '1',
				)
			);
			echo '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Invitations go out on their own once the event ends, and can be sent again here while the form is open.', 'ffcertificate' ) . '</p>';
		}
		echo '</form>';
	}

	/**
	 * The "Invited" cell.
	 *
	 * @param array{sent_at: int, send_count: int}|null $invite The record, if any.
	 * @return string
	 */
	public static function invite_cell( ?array $invite ): string {
		if ( null === $invite ) {
			return __( 'Not yet', 'ffcertificate' );
		}
		if ( $invite['send_count'] > 1 ) {
			/* translators: 1: date and time of the last send, 2: number of sends */
			return sprintf( __( '%1$s (sent %2$d times)', 'ffcertificate' ), DateFormatter::format_datetime( $invite['sent_at'] ), $invite['send_count'] );
		}
		return DateFormatter::format_datetime( $invite['sent_at'] );
	}

	/**
	 * The "Answer" cell: nothing yet, answered, or the certificate issued.
	 *
	 * @param string|null $status Submission status, if any.
	 * @return string
	 */
	public static function answer_label( ?string $status ): string {
		if ( null === $status ) {
			return __( 'Not yet', 'ffcertificate' );
		}
		return 'publish' === $status ? __( 'Certificate issued', 'ffcertificate' ) : __( 'Answered', 'ffcertificate' );
	}

	/**
	 * `data-*` attributes for a hand-written control.
	 *
	 * @param array<string, string> $data Name (without `data-`) => value.
	 * @return string Escaped attributes, each with a leading space.
	 */
	private static function data_attrs( array $data ): string {
		$out = '';
		foreach ( $data as $name => $value ) {
			$out .= ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}

	/**
	 * How many of the booked days the saved rule requires.
	 *
	 * @param object $booking Booking row.
	 * @return string
	 */
	public static function rule_summary( object $booking ): string {
		return sprintf(
			/* translators: 1: days required, 2: days booked */
			__( 'As saved, %1$d of the %2$d booked day(s) are required.', 'ffcertificate' ),
			AudienceAttendanceRule::required_days( $booking ),
			count( AudienceAttendanceRule::counted_days( $booking ) )
		);
	}

	/**
	 * The text of the elements that describe a booking's saved rule and
	 * post-event form, by element id, for the autosave to write back (#2026).
	 *
	 * @param object $booking Booking row, as saved.
	 * @return array<string, string>
	 */
	public static function fragments( object $booking ): array {
		$applied = AudiencePostEventForm::settings( $booking );

		return array(
			'ffc-attendance-rule-summary'       => self::rule_summary( $booking ),
			'ffc-attendance-summary-rule'       => self::rule_summary( $booking ),
			'ffc-attendance-post-event-status'  => self::post_event_status( $booking, $applied, AudiencePostEventForm::is_custom( $booking ) ),
			'ffc-attendance-summary-post-event' => self::post_event_status( $booking, $applied, AudiencePostEventForm::is_custom( $booking ) ),
			'ffc-post-event-no-page'            => AudienceFormInviteMailer::missing_page_text( $applied['form_id'] ),
		);
	}

	/**
	 * One sentence saying which form applies to a booking and when it is open.
	 *
	 * @param object                                                                        $booking Booking row.
	 * @param array{form_id: int, window_days: int, attendees_only: bool, auto_issue: bool} $applied Settings in force.
	 * @param bool                                                                          $custom  Whether they are the booking's own.
	 * @return string
	 */
	public static function post_event_status( object $booking, array $applied, bool $custom ): string {
		if ( ! AudiencePostEventForm::is_form( $applied['form_id'] ) ) {
			return $custom
				? __( 'This booking invites nobody to a form.', 'ffcertificate' )
				: __( 'Its calendar names no form, so this booking invites nobody.', 'ffcertificate' );
		}

		$opens  = AudiencePostEventForm::opens_at( $booking );
		$closes = AudiencePostEventForm::closes_at( $booking, $applied['window_days'] );

		return sprintf(
			/* translators: 1: form title, 2: date and time the form opens, 3: date and time it closes */
			__( 'Participants are invited to "%1$s", open from %2$s to %3$s.', 'ffcertificate' ),
			get_the_title( $applied['form_id'] ),
			DateFormatter::format_datetime( $opens ),
			DateFormatter::format_datetime( $closes )
		);
	}

	/**
	 * The participants card: who is present on the day shown, and by hand.
	 *
	 * @param object               $booking Booking row.
	 * @param string               $date    Day shown.
	 * @param string               $today   Today.
	 * @param array<string, mixed> $roster  Roster.
	 * @phpstan-param Roster $roster
	 * @return void
	 */
	private function render_participants_card( object $booking, string $date, string $today, array $roster ): void {
		$booking_id = (int) ( $booking->id ?? 0 );
		$multi      = count( $roster['days'] ) > 1;
		$can_mark   = $date <= $today;
		// After the day's check-in has closed, marking or removing a
		// presence is a correction: its own capability and a reason (#3240).
		$late       = $can_mark && self::window_closed( $booking, $date, $today, time() );
		$can_edit   = Capabilities::current_user_can_admin_or( self::EDIT_CAP );
		$can_change = $can_mark && ( ! $late || $can_edit );

		echo '<div class="ffc-attendance-participants" data-booking-id="' . esc_attr( (string) $booking_id ) . '" data-date="' . esc_attr( $date ) . '">';
		/* translators: 1: people present, 2: people expected, 3: the day */
		echo '<p class="ffc-attendance-count">' . wp_kses_post( sprintf( __( '%1$s of %2$s present on %3$s', 'ffcertificate' ), '<strong class="ffc-attendance-present">' . (int) $roster['present'] . '</strong>', '<strong>' . (int) $roster['total'] . '</strong>', esc_html( DateFormatter::format_wallclock_date( $date ) ) ) ) . '</p>';

		if ( Capabilities::current_user_can_admin_or( 'ffc_export_audiences' ) ) {
			echo '<form method="post" class="ffc-attendance-export">' . $this->form_fields( $booking_id, 'export', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
			AdminUI::render_button(
				array(
					'label' => __( 'Export CSV', 'ffcertificate' ),
					'icon'  => 'download',
					'type'  => 'submit',
				)
			);
			echo '</form>';
		}

		if ( array() === $roster['rows'] ) {
			echo '<p>' . esc_html__( 'This booking has no participants.', 'ffcertificate' ) . '</p></div>';
			return;
		}

		$checkout = AudienceCheckoutPolicy::required( $booking );
		echo '<form method="post">' . $this->form_fields( $booking_id, 'mark', $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by form_fields().
		if ( $checkout && $can_mark && $roster['pending'] > 0 ) {
			// One time for the check-outs recorded by hand from this list (#2974).
			echo '<p class="ffc-checkout-manual"><label for="ffc-checkout-time">' . esc_html__( 'Check-out time for the check-outs you record', 'ffcertificate' ) . '</label> ';
			echo '<input type="time" id="ffc-checkout-time" name="checkout_time" value="' . esc_attr( (string) wp_date( 'H:i', time() ) ) . '"></p>';
		}
		if ( $late && $can_edit ) {
			echo '<p class="ffc-attendance-reason-field"><label for="ffc-mark-reason">' . esc_html__( 'Reason for the change', 'ffcertificate' ) . '</label> ';
			echo '<input type="text" id="ffc-mark-reason" name="mark_reason" class="regular-text" maxlength="' . esc_attr( (string) self::REASON_MAX ) . '"></p>';
			echo '<p class="description">' . esc_html__( 'Check-in for this day has closed. A presence you mark or remove now needs a reason, kept with the attendance and in the activity log.', 'ffcertificate' ) . '</p>';
		} elseif ( $late ) {
			echo '<p class="description">' . esc_html__( 'Check-in for this day has closed. Marking or removing a presence now needs the permission to correct attendance.', 'ffcertificate' ) . '</p>';
		}
		echo '<table class="widefat striped ffc-attendance-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Name', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'This day', 'ffcertificate' ) . '</th>';
		if ( $checkout ) {
			echo '<th scope="col">' . esc_html__( 'Check-out', 'ffcertificate' ) . '</th>';
		}
		if ( $multi ) {
			echo '<th scope="col">' . esc_html__( 'Days present', 'ffcertificate' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Rule', 'ffcertificate' ) . '</th>';
		}
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'ffcertificate' ) . '</span></th>';
		echo '</tr></thead><tbody>';

		foreach ( $roster['rows'] as $row ) {
			$present = null !== $row['present_at'];
			echo '<tr data-user-id="' . esc_attr( (string) $row['user_id'] ) . '">';
			echo '<td>' . esc_html( $row['name'] ) . ( $row['enrolled'] ? '' : ' <span class="description">' . esc_html__( '(not enrolled)', 'ffcertificate' ) . '</span>' ) . '</td>';
			echo '<td class="ffc-attendance-cell">' . self::status_html( $row['present_at'], $row['method'], $row['reason'], self::space_name( $row['entry'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by status_html().
			if ( $checkout ) {
				echo '<td class="ffc-attendance-checkout">' . self::checkout_html( $row ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by checkout_html().
			}
			if ( $multi ) {
				echo '<td class="ffc-attendance-days">' . esc_html( count( $row['days'] ) . ' / ' . $roster['required'] ) . '</td>';
				echo '<td class="ffc-attendance-met">' . ( $row['met'] ? '<span class="ffc-attendance-badge ffc-attendance-badge-open">' . esc_html__( 'Met', 'ffcertificate' ) . '</span>' : '—' ) . '</td>';
			}
			echo '<td class="ffc-attendance-row-actions">';
			if ( $can_mark && $row['checkout'] && null === $row['out_at'] ) {
				AdminUI::render_button(
					array(
						'label'    => __( 'Register check-out', 'ffcertificate' ),
						'category' => 'caution',
						'icon'     => 'logout',
						'type'     => 'submit',
						'name'     => 'checkout_user',
						'value'    => (string) $row['user_id'],
						'class'    => 'ffc-attendance-checkout-button',
					)
				);
			}
			if ( $can_change ) {
				AdminUI::render_button(
					$present
						? array(
							'label'    => __( 'Remove', 'ffcertificate' ),
							'category' => 'danger',
							'icon'     => 'user-minus',
							'type'     => 'submit',
							'name'     => 'unmark_user',
							'value'    => (string) $row['user_id'],
							'class'    => 'ffc-attendance-unmark',
						)
						: array(
							'label'    => __( 'Mark present', 'ffcertificate' ),
							'category' => 'create',
							'icon'     => 'user-check',
							'type'     => 'submit',
							'name'     => 'mark_user',
							'value'    => (string) $row['user_id'],
							'class'    => 'ffc-attendance-mark',
						)
				);
			}
			echo '</td></tr>';
		}

		echo '</tbody></table></form></div>';
	}

	/**
	 * On closing a day that waits on check-outs (#2974): whether to record
	 * every pending one, and at what time.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day.
	 * @param int    $now     Unix time.
	 * @return void
	 */
	private function render_close_checkout( object $booking, string $date, int $now ): void {
		if ( ! AudienceCheckoutPolicy::required( $booking ) ) {
			return;
		}
		$pending = 0;
		foreach ( AudienceAttendanceReader::for_day( AudienceEventAttendance::list_of( $booking ), $date ) as $row ) {
			if ( $row['checkout_due'] && null === $row['checked_out_at'] ) {
				++$pending;
			}
		}
		if ( 0 === $pending ) {
			return;
		}
		echo '<div class="ffc-checkout-close">';
		/* translators: %d: people whose check-out is pending */
		echo '<p>' . esc_html( sprintf( _n( '%d person has the check-out pending.', '%d people have the check-out pending.', $pending, 'ffcertificate' ), $pending ) ) . '</p>';
		AdminUI::render_segmented(
			array(
				'name'    => 'checkout_pending',
				'id'      => 'ffc-checkout-pending',
				'legend'  => __( 'On closing', 'ffcertificate' ),
				'value'   => '1',
				'options' => array(
					'1' => __( 'Register check-out for everyone', 'ffcertificate' ),
					'0' => __( 'Leave pending', 'ffcertificate' ),
				),
			)
		);
		echo '<p><label for="ffc-checkout-close-time">' . esc_html__( 'Check-out time', 'ffcertificate' ) . '</label> ';
		echo '<input type="time" id="ffc-checkout-close-time" name="checkout_time" required value="' . esc_attr( (string) wp_date( 'H:i', $now ) ) . '"></p>';
		echo '<p class="description">' . esc_html__( 'Each check-out is logged with your name. On the minimum-stay rule, anyone who has not completed the stay by that time stays pending.', 'ffcertificate' ) . '</p>';
		echo '</div>';
	}

	/**
	 * A day's check-out cell (#2974): its time, pending, or nothing due.
	 *
	 * @param array<string, mixed> $row Roster row.
	 * @return string
	 */
	public static function checkout_html( array $row ): string {
		if ( empty( $row['checkout'] ) ) {
			return '<span class="ffc-attendance-absent">—</span>';
		}
		if ( null === ( $row['out_at'] ?? null ) ) {
			return '<span class="ffc-attendance-badge ffc-attendance-badge-pending">' . esc_html__( 'Check-out pending', 'ffcertificate' ) . '</span>';
		}
		return '<span class="ffc-attendance-badge ffc-attendance-badge-open">' . esc_html( DateFormatter::format_time( (int) $row['out_at'] ) ) . '</span>';
	}

	/**
	 * A day's status cell.
	 *
	 * @param int|null    $present_at When recorded.
	 * @param string|null $method     How.
	 * @param string      $reason     Why it was marked after the window closed (#3240), or ''.
	 * @param string      $entry      The space the person entered through, on an event-wide list (#3348), or ''.
	 * @return string
	 */
	public static function status_html( ?int $present_at, ?string $method, string $reason = '', string $entry = '' ): string {
		if ( null === $present_at ) {
			return '<span class="ffc-attendance-absent">—</span>';
		}

		$how  = \FreeFormCertificate\Core\Attendance::short_label( (string) $method );
		$html = '<span class="ffc-attendance-badge ffc-attendance-badge-open">' . esc_html( DateFormatter::format_time( $present_at ) ) . '</span> <span class="ffc-attendance-method">' . esc_html( $how ) . '</span>';
		if ( '' !== $entry ) {
			/* translators: %s: the space a person entered the event through */
			$html .= ' <span class="ffc-attendance-entry description">' . esc_html( sprintf( __( 'entered through %s', 'ffcertificate' ), $entry ) ) . '</span>';
		}
		if ( '' !== $reason ) {
			/* translators: %s: why the presence was marked after check-in closed */
			$html .= ' <span class="ffc-attendance-reason description">' . esc_html( sprintf( __( 'Reason: %s', 'ffcertificate' ), $reason ) ) . '</span>';
		}

		return $html;
	}

	/**
	 * The name of the space a person entered an event through (#3348), or ''.
	 *
	 * @param int|null $environment_id The space, or null on a list of one space.
	 * @return string
	 */
	private static function space_name( ?int $environment_id ): string {
		if ( null === $environment_id ) {
			return '';
		}
		$environment = AudienceEnvironmentRepository::get_by_id( $environment_id );
		return null === $environment ? '' : (string) $environment->name;
	}

	/**
	 * Say that this space's attendance is the event's one list (#3348): on
	 * every space of an event that keeps one list, naming the spaces and, on
	 * the others, linking to the first one, where the post-event form lives.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    The day in focus.
	 * @return string The notice, or '' for a booking with a list of its own.
	 */
	private static function event_list_notice( object $booking, string $date ): string {
		if ( ! AudienceEventAttendance::is_event_wide( $booking ) ) {
			return '';
		}
		$group  = AudienceBookingReader::get_group( (int) ( $booking->group_id ?? 0 ) );
		$spaces = wp_sprintf( '%l', array_values( array_unique( array_map( static fn( object $member ): string => (string) $member->environment_name, $group ) ) ) );
		/* translators: %s: the spaces of the event, as a list */
		$lines = array( sprintf( __( 'This event keeps one attendance list for all its spaces: %s. A check-in at any of them counts here, with the space the person entered through.', 'ffcertificate' ), $spaces ) );
		$html  = false;
		if ( AudienceEventAttendance::is_follower( $booking ) ) {
			$url      = add_query_arg(
				array(
					'booking_id' => (int) ( $booking->group_id ?? 0 ),
					'date'       => $date,
				)
			);
			$lines[]  = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the event\'s first space, where its post-event form is set', 'ffcertificate' ) . '</a>';
			$lines[0] = esc_html( $lines[0] );
			$html     = true;
		}
		return \FreeFormCertificate\Core\Notice::render(
			'info',
			'info',
			$lines,
			__( 'One list for the event', 'ffcertificate' ),
			array(
				'html' => $html,
				'hook' => 'event-attendance',
			)
		);
	}

	/**
	 * Say that a weekly series issues one certificate (#3359): on its first
	 * date, which holds the post-event form, and on the others, linking to it.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    The day in focus.
	 * @return string The notice, or '' for a booking outside a series.
	 */
	private static function series_notice( object $booking, string $date ): string {
		if ( (int) ( $booking->series_id ?? 0 ) <= 0 ) {
			return '';
		}
		$lines = array( esc_html__( 'This booking is one date of a weekly series, which issues one certificate: its post-event form opens when the last date that stands ends, and its attendance rule counts the days of every date. A cancelled date leaves the count.', 'ffcertificate' ) );
		if ( AudienceSeriesCertificate::is_member( $booking ) ) {
			$url     = add_query_arg(
				array(
					'booking_id' => AudienceSeriesCertificate::owner_id( $booking ),
					'date'       => $date,
				)
			);
			$lines[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the series\' first date, where its post-event form and attendance rule are set', 'ffcertificate' ) . '</a>';
		}
		return \FreeFormCertificate\Core\Notice::render(
			'info',
			'info',
			$lines,
			__( 'One certificate for the series', 'ffcertificate' ),
			array(
				'html' => true,
				'hook' => 'series-certificate',
			)
		);
	}

	/**
	 * The projected QR: a document of its own, sized for a projector.
	 *
	 * The first code is drawn on the server so the page works before its
	 * script runs; the script then swaps the code at each rotation boundary.
	 *
	 * @param object $booking Booking row.
	 * @return void
	 */
	private function render_projection( object $booking ): void {
		$date  = AudienceBookingRules::today();
		$state = AudienceAttendanceAjax::state( $booking, $date, true, time() );

		nocache_headers();
		// Site PWA's device helpers keep the screen on and offer the full
		// screen (#3173); without them the page works as before, plainly.
		AppDevice::request();
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();
		$this->enqueue_screen_assets( $booking, $date, true );

		echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() returns a safe attribute string.
		echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">';
		echo '<title>' . esc_html__( 'Check-in', 'ffcertificate' ) . ' — ' . esc_html( (string) ( $booking->description ?? '' ) ) . '</title>';
		wp_print_styles();
		echo '</head><body class="ffc-attendance-projection">';
		echo '<main class="ffc-attendance-stage" data-booking-id="' . esc_attr( (string) ( $booking->id ?? 0 ) ) . '" data-date="' . esc_attr( $date ) . '">';
		echo '<h1 class="ffc-attendance-stage-title">' . esc_html( (string) ( $booking->description ?? '' ) ) . '</h1>';

		if ( empty( $state['open'] ) ) {
			echo '<p class="ffc-attendance-stage-closed" role="status">' . esc_html__( 'Check-in is closed.', 'ffcertificate' ) . '</p>';
		}

		echo '<div class="ffc-attendance-qr" aria-label="' . esc_attr__( 'Check-in QR code', 'ffcertificate' ) . '" role="img">' . wp_kses( (string) ( $state['qr'] ?? '' ), self::svg_kses() ) . '</div>';
		echo '<p class="ffc-attendance-stage-hint">' . esc_html__( 'Scan with your phone camera to check in.', 'ffcertificate' ) . '</p>';
		/* translators: 1: people present, 2: people expected */
		echo '<p class="ffc-attendance-stage-count">' . wp_kses_post( sprintf( __( '%1$s of %2$s present', 'ffcertificate' ), '<strong class="ffc-attendance-present">' . (int) $state['present'] . '</strong>', '<strong>' . (int) $state['total'] . '</strong>' ) ) . '</p>';
		echo '<progress class="ffc-attendance-timer" aria-hidden="true"' . ( empty( $state['fixed'] ) ? '' : ' hidden' ) . ' max="' . esc_attr( (string) ( $state['rotation'] ?? 60 ) ) . '" value="' . esc_attr( (string) ( $state['seconds_remaining'] ?? 0 ) ) . '"></progress>';
		// Hidden until the script finds Site PWA's full screen (#3171, #3173).
		Button::render(
			array(
				'label' => __( 'Full screen', 'ffcertificate' ),
				'icon'  => 'monitor',
				'class' => 'ffc-attendance-fullscreen',
				'attrs' => array( 'hidden' => true ),
			)
		);
		echo '</main>';
		wp_print_footer_scripts();
		echo '</body></html>';
	}

	/**
	 * What a server-drawn QR SVG may carry.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function svg_kses(): array {
		$shape = array(
			'd'               => true,
			'fill'            => true,
			'x'               => true,
			'y'               => true,
			'width'           => true,
			'height'          => true,
			'rx'              => true,
			'ry'              => true,
			'cx'              => true,
			'cy'              => true,
			'r'               => true,
			'transform'       => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'shape-rendering' => true,
			'fill-rule'       => true,
			'class'           => true,
		);

		return array(
			'svg'    => array(
				'xmlns'               => true,
				'viewbox'             => true,
				'width'               => true,
				'height'              => true,
				'role'                => true,
				'aria-hidden'         => true,
				'shape-rendering'     => true,
				'preserveaspectratio' => true,
			),
			'g'      => $shape,
			'path'   => $shape,
			'rect'   => $shape,
			'circle' => $shape,
		);
	}

	/**
	 * Enqueue the screen's assets when the current admin request is it.
	 *
	 * @return void
	 */
	public function maybe_enqueue(): void {
		if ( $this->slug() !== RequestInput::get_get_key( 'page' ) ) {
			return;
		}
		$booking = AudienceBookingReader::get_by_id( RequestInput::get_get_int( 'booking_id' ) );
		if ( null === $booking ) {
			return;
		}
		$date = self::resolve_day( AudienceAttendanceRule::counted_days( $booking ), RequestInput::get_get_string( 'date' ), AudienceBookingRules::today() );
		$this->enqueue_screen_assets( $booking, $date, false );
	}

	/**
	 * Enqueue the screen's sheet and script.
	 *
	 * @param object $booking    Booking row.
	 * @param string $date       Day.
	 * @param bool   $projection Whether this is the projected view.
	 * @return void
	 */
	public function enqueue_screen_assets( object $booking, string $date, bool $projection ): void {
		$s = AssetHelper::asset_suffix();

		wp_enqueue_style( 'ffc-audience-attendance', FFC_PLUGIN_URL . "assets/css/ffc-audience-attendance{$s}.css", array( 'ffc-common' ), FFC_VERSION );
		wp_enqueue_script( 'ffc-audience-attendance', FFC_PLUGIN_URL . "assets/js/ffc-audience-attendance{$s}.js", array(), FFC_VERSION, true );
		if ( ! $projection ) {
			AdminUI::enqueue_vertical_tabs();
		}
		if ( ! $projection && Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
			RecordAutosave::enqueue();
		}
		wp_localize_script(
			'ffc-audience-attendance',
			'ffcAttendance',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'action'     => AudienceAttendanceAjax::ACTION,
				'nonce'      => wp_create_nonce( AudienceAttendanceAjax::NONCE ),
				'bookingId'  => (int) ( $booking->id ?? 0 ),
				'date'       => $date,
				'projection' => $projection,
				'strings'    => array(
					'byHand'   => \FreeFormCertificate\Core\Attendance::short_label( \FreeFormCertificate\Core\Attendance::METHOD_MANUAL ),
					'qr'       => \FreeFormCertificate\Core\Attendance::short_label( \FreeFormCertificate\Core\Attendance::METHOD_QR ),
					'terminal' => \FreeFormCertificate\Core\Attendance::short_label( \FreeFormCertificate\Core\Attendance::METHOD_TERMINAL ),
					'closed'   => __( 'Check-in is closed.', 'ffcertificate' ),
				),
			)
		);
	}
}
