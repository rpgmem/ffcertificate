<?php
/**
 * Self-Scheduling Shortcode
 *
 * Handles [ffc_self_scheduling id="X"] shortcode rendering.
 * Displays calendar booking interface with date picker and slot selection.
 *
 * @since   4.1.0
 * @version 4.1.0
 * @package FreeFormCertificate\SelfScheduling
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Scheduling\CalendarSessions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles [ffc_self_scheduling] shortcode rendering.
 *
 * @since 4.1.0
 */
class SelfSchedulingShortcode {

	/**
	 * Repositories
	 *
	 * @var \FreeFormCertificate\Repositories\CalendarRepository
	 */
	private $calendar_repository;

	/**
	 * Whether this request already enqueued the calendar's assets.
	 *
	 * @var bool
	 */
	private bool $assets_done = false;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->calendar_repository = new \FreeFormCertificate\Repositories\CalendarRepository();

		// Register shortcode.
		add_shortcode( 'ffc_self_scheduling', array( $this, 'render_calendar' ) );

		// Enqueue assets.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// The fallback for a calendar the post body does not carry: a widget,
		// a block template part, a theme's do_shortcode() (#2344). Priority
		// 10, two args; it returns the short-circuit value untouched.
		add_filter( 'pre_do_shortcode_tag', array( $this, 'enqueue_on_render' ), 10, 2 );
	}

	/**
	 * Enqueue the calendar's assets as it renders, when the post body did not
	 * carry the shortcode (#2344).
	 *
	 * @param false|string $short_circuit The value `pre_do_shortcode_tag` passes on; returned unchanged.
	 * @param string       $tag           The shortcode about to render.
	 * @return false|string
	 */
	public function enqueue_on_render( $short_circuit, $tag ) {
		if ( false === $short_circuit && 'ffc_self_scheduling' === $tag ) {
			$this->enqueue_assets( true );
		}
		return $short_circuit;
	}

	/**
	 * Enqueue frontend assets
	 *
	 * @param bool $force Enqueue without reading the post body (a render-time call).
	 * @return void
	 */
	public function enqueue_assets( bool $force = false ): void {
		if ( $this->assets_done ) {
			return;
		}
		if ( ! $force ) {
			// Only enqueue if shortcode is present in content.
			if ( ! is_singular() && ! is_page() ) {
				return;
			}

			global $post;
			if ( ! $post || ! has_shortcode( $post->post_content, 'ffc_self_scheduling' ) ) {
				return;
			}
		}
		$this->assets_done = true;

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		// The palette alone is not the theme: this script is what puts
		// `.ffc-dark-mode` on <html>, and without it the tokens stay frozen in
		// the light theme however tokenized the sheet is. The public calendar
		// came out light in the 6.24.0 smoke for exactly this reason (#1126).
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();

		// Enqueue FFC common styles (includes CSS variables, honeypot, captcha, etc.).
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();

		// Enqueue FFC frontend styles.
		// The handle the certificate form uses for the same sheet, so a page
		// carrying both loads it once (#1922).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-frontend-css' );

		// Enqueue shared calendar styles (same as ffc-audience).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-audience-css' );
		// The holiday colours chosen in Scheduling settings (#2202).
		\FreeFormCertificate\Scheduling\CalendarAppearance::enqueue_colors( 'ffc-audience-css' );

		// Enqueue calendar frontend styles (timeslots, form, confirmation).
		wp_enqueue_style(
			'ffc-calendar-frontend',
			FFC_PLUGIN_URL . "assets/css/ffc-calendar-frontend{$s}.css",
			array( 'ffc-common', 'ffc-audience-css' ),
			FFC_VERSION
		);

		// Enqueue FFC frontend helpers (for CPF/RF mask), with the shared
		// field behaviours its mask and validators come from (#1920).
		// `ffc-rate-limit` is the one handle for this file; a second handle
		// loaded it twice on a page that also carries a certificate form, each
		// copy with its own state (#1922).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-field-behaviours', 'ffc-rate-limit' );

		// Enqueue shared calendar core component.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-calendar-core' );

		// PDF Libraries for auto-download receipt on booking.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'html2canvas' );

		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'jspdf' );

		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-pdf-generator', 'ffc-preflight' );

		// Enqueue calendar frontend scripts.
		wp_enqueue_script(
			'ffc-calendar-frontend',
			FFC_PLUGIN_URL . "assets/js/ffc-calendar-frontend{$s}.js",
			array( 'jquery', 'ffc-core', 'ffc-calendar-core', 'ffc-rate-limit', 'ffc-pdf-generator', 'ffc-preflight' ),
			FFC_VERSION,
			true
		);

		// The pre-flight's telemetry goes through the request helper, which
		// reads its URL and nonce here (#2040). A page that also carries a
		// certificate form prints the form's fuller `ffcAjax` after this.
		wp_localize_script( 'ffc-core', 'ffcAjax', \FreeFormCertificate\Frontend\BrowserGate::request_config() );

		// Dynamic fragments: refresh captcha + nonces on cached pages.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-dynamic-fragments' );

		// Localize script.
		wp_localize_script(
			'ffc-calendar-frontend',
			'ffcCalendar',
			array(
				'ajaxurl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'ffc_self_scheduling_nonce' ),
				// The browser step before the receipt download (#2040).
				'preflight' => \FreeFormCertificate\Frontend\BrowserGate::script_config( AppointmentReceiptHandler::preflight_strings() ),
				'strings'   => array_merge(
					// The state names (#2215): the administrator's, else the translated default.
					\FreeFormCertificate\Scheduling\CalendarAppearance::strings(),
					array(
						'selectDate'           => __( 'Please select a date', 'ffcertificate' ),
						'selectTime'           => __( 'Please select a time', 'ffcertificate' ),
						'fillRequired'         => __( 'Please fill all required fields', 'ffcertificate' ),
						'consentRequired'      => __( 'You must agree to the terms', 'ffcertificate' ),
						'loading'              => __( 'Loading...', 'ffcertificate' ),
						'availableTimes'       => __( 'Available Times', 'ffcertificate' ),
						'yourInformation'      => __( 'Your Information', 'ffcertificate' ),
						'noSlots'              => __( 'No available slots for this date', 'ffcertificate' ),
						'success'              => __( 'Appointment booked successfully!', 'ffcertificate' ),
						'error'                => __( 'An error occurred. Please try again.', 'ffcertificate' ),
						// Calendar strings.
						'months'               => array(
							__( 'January', 'ffcertificate' ),
							__( 'February', 'ffcertificate' ),
							__( 'March', 'ffcertificate' ),
							__( 'April', 'ffcertificate' ),
							__( 'May', 'ffcertificate' ),
							__( 'June', 'ffcertificate' ),
							__( 'July', 'ffcertificate' ),
							__( 'August', 'ffcertificate' ),
							__( 'September', 'ffcertificate' ),
							__( 'October', 'ffcertificate' ),
							__( 'November', 'ffcertificate' ),
							__( 'December', 'ffcertificate' ),
						),
						'weekdays'             => array(
							__( 'Sun', 'ffcertificate' ),
							__( 'Mon', 'ffcertificate' ),
							__( 'Tue', 'ffcertificate' ),
							__( 'Wed', 'ffcertificate' ),
							__( 'Thu', 'ffcertificate' ),
							__( 'Fri', 'ffcertificate' ),
							__( 'Sat', 'ffcertificate' ),
						),
						'today'                => __( 'Today', 'ffcertificate' ),
						'prevMonth'            => __( 'Previous month', 'ffcertificate' ),
						'nextMonth'            => __( 'Next month', 'ffcertificate' ),
						// Confirmation screen.
						'date'                 => __( 'Date', 'ffcertificate' ),
						'time'                 => __( 'Time', 'ffcertificate' ),
						'name'                 => __( 'Name', 'ffcertificate' ),
						'email'                => __( 'Email', 'ffcertificate' ),
						'status'               => __( 'Status', 'ffcertificate' ),
						'confirmed'            => __( 'Confirmed', 'ffcertificate' ),
						'pendingApproval'      => __( 'Pending Approval', 'ffcertificate' ),
						// Waitlist (#941 phase 2).
						'joinWaitlist'         => __( 'Join waitlist', 'ffcertificate' ),
						'waitlistStatus'       => __( 'On waitlist', 'ffcertificate' ),
						'waitlistNotice'       => __( 'This time is full. Submitting adds you to the waitlist — you will be notified automatically if a spot opens up.', 'ffcertificate' ),
						'confirmationCode'     => __( 'Confirmation Code', 'ffcertificate' ),
						'confirmationCodeHelp' => __( 'Save this code to manage your appointment.', 'ffcertificate' ),
						'downloadReceipt'      => __( 'Download Receipt', 'ffcertificate' ),
						'generatingReceipt'    => __( 'Generating receipt in the background, please wait...', 'ffcertificate' ),
						'validationCode'       => __( 'Validation Code', 'ffcertificate' ),
						'submit'               => __( 'Book Appointment', 'ffcertificate' ),
						'timeout'              => __( 'Connection timeout. Please try again.', 'ffcertificate' ),
						'networkError'         => __( 'Network error. Please check your connection and try again.', 'ffcertificate' ),
						// PDF overlay.
						'generatingPdf'        => __( 'Generating PDF...', 'ffcertificate' ),
						'pleaseWait'           => __( 'Please wait, this may take a few seconds...', 'ffcertificate' ),
						// The session step (#2405).
						'chooseSession'        => __( 'Choose a session', 'ffcertificate' ),
						'changeSession'        => __( 'Change session', 'ffcertificate' ),
						'session'              => __( 'Session', 'ffcertificate' ),
						'sessionFull'          => __( 'Full', 'ffcertificate' ),
						// The free-slots panel (#2405).
						/* translators: %s: month and year, e.g. "March 2027". */
						'panelHeading'         => __( 'Free Slots — %s', 'ffcertificate' ),
						'panelMine'            => __( 'Your bookings', 'ffcertificate' ),
						// The visitor's bookings already held, collapsed (#2728).
						'alreadyHeld'          => __( 'Already held', 'ffcertificate' ),
						'panelNone'            => __( 'No free slots this month.', 'ffcertificate' ),
						'panelFreeOne'         => __( '1 free place', 'ffcertificate' ),
						/* translators: %d: number of free places, two or more. */
						'panelFreeMany'        => __( '%d free places', 'ffcertificate' ),
						'panelTimesOne'        => __( '1 time', 'ffcertificate' ),
						/* translators: %d: number of times with free places, two or more. */
						'panelTimesMany'       => __( '%d times', 'ffcertificate' ),
						// The override warning (#1859).
						'override'             => \FreeFormCertificate\Core\OverrideWarning::strings(),
					)
				),
			)
		);
	}

	/**
	 * Render calendar shortcode
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return string HTML output
	 */
	public function render_calendar( array $atts ): string {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'ffc_self_scheduling'
		);

		$calendar_id = absint( $atts['id'] );

		if ( ! $calendar_id ) {
			return self::error_notice( __( 'Calendar ID is required.', 'ffcertificate' ) );
		}

		// Try to get calendar by Post ID first (most common usage).
		$calendar = $this->calendar_repository->findByPostId( $calendar_id );

		// If not found, try by table ID.
		if ( ! $calendar ) {
			$calendar = $this->calendar_repository->findById( $calendar_id );
		}

		// Decode working hours if found.
		if ( $calendar ) {
			if ( ! empty( $calendar['working_hours'] ) ) {
				$calendar['working_hours'] = json_decode( $calendar['working_hours'], true );
			}
		}

		if ( ! $calendar ) {
			return self::error_notice( __( 'Calendar not found.', 'ffcertificate' ) );
		}

		if ( 'active' !== $calendar['status'] ) {
			return self::error_notice( __( 'This calendar is not accepting bookings.', 'ffcertificate' ) );
		}

		// Ensure working_hours is an array.
		if ( empty( $calendar['working_hours'] ) || ! is_array( $calendar['working_hours'] ) ) {
			return self::error_notice( __( 'Calendar has no working hours configured. Please contact the administrator.', 'ffcertificate' ) );
		}

		$is_logged_in          = is_user_logged_in();
		$calendar_post_id      = isset( $calendar['post_id'] ) ? (int) $calendar['post_id'] : null;
		$has_bypass            = \FreeFormCertificate\Repositories\CalendarRepository::userHasSchedulingBypass( null, $calendar_post_id );
		$visibility            = $calendar['visibility'] ?? 'public';
		$scheduling_visibility = $calendar['scheduling_visibility'] ?? 'public';

		// A visitor who is neither logged in nor bypass-capable is gated out
		// of private viewing AND private booking below. Resolving the predicate
		// once (rather than re-spelling `! $is_logged_in && ! $has_bypass` in
		// both gates) keeps the two checks from being spuriously correlated by
		// static analysis across the early return.
		$is_anonymous_visitor = ! $is_logged_in && ! $has_bypass;

		// Visibility check: Private calendar + not logged in (and no bypass).
		if ( 'private' === $visibility && $is_anonymous_visitor ) {
			return $this->render_private_visibility_message( $calendar );
		}

		// Business hours restriction: viewing.
		$restrict_viewing = ! empty( $calendar['restrict_viewing_to_hours'] );
		$restrict_booking = ! empty( $calendar['restrict_booking_to_hours'] );

		// Prevent page cache when time-based restrictions are active — the
		// server-side is_outside_business_hours() result would otherwise be
		// frozen in the cached HTML, showing stale "closed" messages.
		if ( ( $restrict_viewing || $restrict_booking ) && ! $has_bypass ) {
			self::send_nocache_headers( 'calendar with business hours restriction' );
		}

		if ( $restrict_viewing && ! $has_bypass ) {
			$outside_hours = $this->is_outside_business_hours( $calendar );
			if ( $outside_hours ) {
				return $this->render_business_hours_message( $calendar, 'viewing' );
			}
		}

		// Render calendar interface with scheduling restriction flag.
		$can_book           = true;
		$scheduling_message = '';

		if ( 'private' === $scheduling_visibility && $is_anonymous_visitor ) {
			$can_book           = false;
			$scheduling_message = get_option(
				'ffc_ss_scheduling_message',
				__( 'To book on this calendar you need to be logged in. <a href="%login_url%">Log in</a> to continue.', 'ffcertificate' )
			);
			$current_permalink  = get_permalink();
			$scheduling_message = str_replace( '%login_url%', wp_login_url( $current_permalink ? $current_permalink : '' ), $scheduling_message );
		}

		// Business hours restriction: booking only.
		if ( $can_book && $restrict_booking && ! $has_bypass ) {
			$outside_hours = $this->is_outside_business_hours( $calendar );
			if ( $outside_hours ) {
				$can_book           = false;
				$scheduling_message = $this->get_business_hours_message( $calendar, 'booking' );
			}
		}

		ob_start();
		// Admin bypass badge.
		if ( $has_bypass && ( 'private' === $visibility || $restrict_viewing || $restrict_booking ) ) {
			$badges = '';
			if ( 'private' === $visibility ) {
				$badges .= '<span class="ffc-badge ffc-badge-private">' . esc_html__( 'Private', 'ffcertificate' ) . '</span> ';
			}
			if ( $restrict_viewing || $restrict_booking ) {
				$badges .= '<span class="ffc-badge ffc-badge-private">' . esc_html__( 'Business Hours Restricted', 'ffcertificate' ) . '</span> ';
			}
			$notice_html = \FreeFormCertificate\Core\Notice::render(
				'info',
				'unlock',
				$badges . esc_html__( 'You are viewing this calendar as an administrator (bypass active).', 'ffcertificate' ),
				'',
				array(
					'role'    => 'note',
					'html'    => true,
					'hook'    => 'admin-bypass',
					'classes' => self::show_panel_beside( $calendar ) ? array( 'ffc-calendar-notice', 'ffc-calendar-notice-wide' ) : array( 'ffc-calendar-notice' ),
				)
			);
			echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
		}
		$this->render_calendar_interface( $calendar, $can_book, $scheduling_message );
		$output = ob_get_clean();
		return $output ? $output : '';
	}

	/**
	 * Whether the calendar shows its free-slots panel beside the month (#2405).
	 *
	 * @param array<string, mixed> $calendar Calendar row.
	 * @return bool
	 */
	private static function show_panel_beside( array $calendar ): bool {
		return ! empty( $calendar['show_event_list'] ) && 'below' !== ( $calendar['event_list_position'] ?? 'side' );
	}

	/**
	 * The notice the shortcode prints instead of a calendar it cannot show
	 * (#1842): no id, no calendar, an inactive one, no working hours.
	 *
	 * @param string $message Plain-text message.
	 * @return string
	 */
	private static function error_notice( string $message ): string {
		return \FreeFormCertificate\Core\Notice::render(
			'danger',
			'error',
			$message,
			'',
			array(
				'role'    => 'note',
				'hook'    => 'calendar-error',
				'classes' => array( 'ffc-calendar-notice' ),
			)
		);
	}

	/**
	 * Render message for private visibility restriction
	 *
	 * @since 4.7.0
	 * @param array<string, mixed> $calendar Calendar data.
	 * @return string HTML output
	 */
	private function render_private_visibility_message( array $calendar ): string {
		$display_mode = get_option( 'ffc_ss_private_display_mode', 'show_message' );

		if ( 'hide' === $display_mode ) {
			return '';
		}

		$message           = get_option(
			'ffc_ss_visibility_message',
			__( 'To view this calendar you need to be logged in. <a href="%login_url%">Log in</a> to continue.', 'ffcertificate' )
		);
		$current_permalink = get_permalink();
		$message           = str_replace( '%login_url%', wp_login_url( $current_permalink ? $current_permalink : '' ), $message );

		$output = '<div class="ffc-visibility-restricted">';

		if ( 'show_title_message' === $display_mode ) {
			$output .= '<h3 class="ffc-calendar-title">' . esc_html( $calendar['title'] ) . '</h3>';
		}

		$output .= \FreeFormCertificate\Core\Notice::render( 'warning', 'login', $message, '', array( 'html' => true ) );
		$output .= '</div>';

		return $output;
	}

	/**
	 * Check if the current time is outside the calendar's working hours
	 *
	 * @since 4.7.0
	 * @param array<string, mixed> $calendar Calendar data with working_hours.
	 * @return bool True if currently outside business hours
	 */
	private function is_outside_business_hours( array $calendar ): bool {
		$working_hours = $calendar['working_hours'] ?? array();
		if ( empty( $working_hours ) ) {
			return false;
		}

		$now          = current_time( 'mysql' );
		$now_ts       = strtotime( $now );
		$now_ts       = $now_ts ? $now_ts : time();
		$current_date = gmdate( 'Y-m-d', $now_ts );
		$current_time = gmdate( 'H:i', $now_ts );

		// Check if today is a working day.
		if ( ! \FreeFormCertificate\Scheduling\WorkingHoursService::is_working_day( $current_date, $working_hours ) ) {
			return true;
		}

		// Check if current time is within working hours.
		return ! \FreeFormCertificate\Scheduling\WorkingHoursService::is_within_working_hours( $current_date, $current_time, $working_hours );
	}

	/**
	 * Get today's working hours range formatted for display
	 *
	 * @since 4.7.0
	 * @param array<string, mixed> $calendar Calendar data with working_hours.
	 * @return string Formatted hours range (e.g. "09:00 - 17:00") or empty if closed
	 */
	private function get_today_hours_display( array $calendar ): string {
		$working_hours = $calendar['working_hours'] ?? array();
		if ( empty( $working_hours ) ) {
			return '';
		}

		$now          = current_time( 'mysql' );
		$now_strtime  = strtotime( $now );
		$current_date = gmdate( 'Y-m-d', $now_strtime ? $now_strtime : time() );
		$ranges       = \FreeFormCertificate\Scheduling\WorkingHoursService::get_day_ranges( $current_date, $working_hours );

		if ( empty( $ranges ) ) {
			return __( 'Closed today', 'ffcertificate' );
		}

		$formatted = array();
		foreach ( $ranges as $range ) {
			$formatted[] = $range['start'] . ' - ' . $range['end'];
		}

		return implode( ', ', $formatted );
	}

	/**
	 * Get the business hours restriction message
	 *
	 * @since 4.7.0
	 * @param array<string, mixed> $calendar Calendar data.
	 * @param string               $type 'viewing' or 'booking'.
	 * @return string Message HTML
	 */
	private function get_business_hours_message( array $calendar, string $type ): string {
		$option_key = 'viewing' === $type
			? 'ffc_ss_business_hours_viewing_message'
			: 'ffc_ss_business_hours_booking_message';

		$default = 'viewing' === $type
			/* translators: %hours% is replaced with today's working hours range */
			? __( 'This calendar is available for viewing only during business hours (%hours%).', 'ffcertificate' )
			/* translators: %hours% is replaced with today's working hours range */
			: __( 'Booking is available only during business hours (%hours%).', 'ffcertificate' );

		$message       = get_option( $option_key, $default );
		$hours_display = $this->get_today_hours_display( $calendar );
		$message       = str_replace( '%hours%', $hours_display, $message );

		return $message;
	}

	/**
	 * Render message for business hours viewing restriction
	 *
	 * @since 4.7.0
	 * @param array<string, mixed> $calendar Calendar data.
	 * @param string               $type 'viewing' or 'booking'.
	 * @return string HTML output
	 */
	private function render_business_hours_message( array $calendar, string $type ): string {
		$message = $this->get_business_hours_message( $calendar, $type );

		$output  = '<div class="ffc-visibility-restricted">';
		$output .= '<h3 class="ffc-calendar-title">' . esc_html( $calendar['title'] ) . '</h3>';
		$output .= \FreeFormCertificate\Core\Notice::render( 'warning', 'clock', $message, '', array( 'html' => true ) );
		$output .= '</div>';

		return $output;
	}

	/**
	 * Send no-cache headers to prevent page caching of dynamic content.
	 *
	 * @param string $reason Short description for debugging.
	 */
	private static function send_nocache_headers( string $reason ): void {
		\FreeFormCertificate\Core\NoCache::send( $reason );
	}

	/**
	 * Render calendar booking interface
	 *
	 * @param array<string, mixed> $calendar           Calendar data.
	 * @param bool                 $can_book            Whether the user can book (false when scheduling is restricted).
	 * @param string               $scheduling_message  Message to show when booking is restricted.
	 * @return void
	 */
	private function render_calendar_interface( array $calendar, bool $can_book = true, string $scheduling_message = '' ): void {
		$user         = wp_get_current_user();
		$is_logged_in = is_user_logged_in();

		// Calculate disabled weekdays (non-working days).
		$working_days  = ! empty( $calendar['working_hours'] ) && is_array( $calendar['working_hours'] )
			? array_column( $calendar['working_hours'], 'day' )
			: array();
		$disabled_days = array_diff( array( 0, 1, 2, 3, 4, 5, 6 ), $working_days );

		$show_panel = ! empty( $calendar['show_event_list'] );
		if ( $show_panel ) :
			?>
		<div class="ffc-shortcode ffc-calendar-wrapper ffc-has-event-list <?php echo esc_attr( 'ffc-event-list-' . ( self::show_panel_beside( $calendar ) ? 'side' : 'below' ) ); ?>">
			<?php
		endif;
		?>
		<div class="ffc-shortcode ffc-audience-calendar" data-calendar-id="<?php echo esc_attr( $calendar['id'] ); ?>">

			<?php if ( ! empty( $calendar['description'] ) ) : ?>
				<div class="ffc-calendar-description">
					<p><?php echo esc_html( $calendar['description'] ); ?></p>
				</div>
			<?php endif; ?>

			<!-- Calendar Grid (using shared component) -->
			<div id="ffc-calendar-container-<?php echo esc_attr( $calendar['id'] ); ?>" class="ffc-calendar-container"></div>
			<input type="hidden" id="ffc-selected-date" name="selected_date" value="">

			<!-- Booking Modal (time slots + form) -->
			<div class="ffc-modal" id="ffc-self-scheduling-modal" role="dialog" aria-modal="true" aria-labelledby="ffc-modal-title" style="display: none;">
				<div class="ffc-modal-backdrop"></div>
				<div class="ffc-modal-content ffc-modal-lg">
					<div class="ffc-modal-header">
						<h3 class="ffc-modal-title" id="ffc-modal-title"><?php esc_html_e( 'Available Times', 'ffcertificate' ); ?></h3>
						<?php
						\FreeFormCertificate\Core\Button::render(
							array(
								'label'     => __( 'Close', 'ffcertificate' ),
								'category'  => 'neutral',
								'icon'      => 'cross',
								'icon_only' => true,
								'class'     => 'ffc-modal-close',
							)
						);
						?>
					</div>
					<div class="ffc-modal-body">

					<?php if ( ! $can_book && $scheduling_message ) : ?>
						<!-- Scheduling restricted message (no time slots shown) -->
						<div class="ffc-scheduling-restricted">
							<?php
							// Trusted HTML from the settings screen, printed through wp_kses_post() inside Notice::render().
							echo \FreeFormCertificate\Core\Notice::render( 'warning', 'login', $scheduling_message, '', array( 'html' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every part and passes the message through wp_kses_post().
							?>
						</div>
					<?php else : ?>

						<!-- Step 1: Time Slots -->
						<div class="ffc-timeslots-wrapper">
							<div class="ffc-timeslots-loading" role="status" aria-live="polite">
								<div class="ffc-spinner" aria-hidden="true"></div>
								<p><?php esc_html_e( 'Loading available slots...', 'ffcertificate' ); ?></p>
							</div>
							<?php // The session step (#2405), filled by the script on a calendar with sessions. ?>
							<div id="ffc-session-step" class="ffc-session-step" hidden></div>
							<div id="ffc-timeslots-container" class="ffc-timeslots-grid" role="listbox" aria-label="<?php esc_attr_e( 'Available time slots', 'ffcertificate' ); ?>"></div>
						</div>

						<!-- Step 2: Booking Form (hidden until time slot selected) -->
						<div class="ffc-booking-form-wrapper" style="display: none;">
							<form id="ffc-self-scheduling-form" class="ffc-booking-form" autocomplete="off" aria-label="<?php esc_attr_e( 'Book Appointment', 'ffcertificate' ); ?>">
								<?php wp_nonce_field( 'ffc_self_scheduling_nonce', 'nonce' ); ?>
								<input type="hidden" name="action" value="ffc_book_appointment">
								<input type="hidden" name="calendar_id" value="<?php echo esc_attr( $calendar['id'] ); ?>">
								<input type="hidden" name="date" id="ffc-form-date" value="">
								<input type="hidden" name="time" id="ffc-form-time" value="">
								<input type="hidden" name="session_id" id="ffc-form-session" value="">

								<div class="ffc-form-row">
									<label for="ffc-booking-name">
										<?php esc_html_e( 'Name', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span>
									</label>
									<input
										type="text"
										id="ffc-booking-name"
										name="name"
										value=""
										required
										aria-required="true"
									>
								</div>

								<div class="ffc-form-row">
									<label for="ffc-booking-email">
										<?php esc_html_e( 'Email', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span>
									</label>
									<input
										type="email"
										id="ffc-booking-email"
										name="email"
										value=""
										required
										aria-required="true"
									>
								</div>

								<div class="ffc-form-row">
									<label for="ffc-booking-cpf-rf">
										<?php esc_html_e( 'CPF / RF', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span>
									</label>
									<input
										type="tel"
										id="ffc-booking-cpf-rf"
										name="cpf_rf"
										maxlength="14"
										required
										aria-required="true"
									>
								</div>

								<div class="ffc-form-row">
									<label for="ffc-booking-notes">
										<?php esc_html_e( 'Notes (optional)', 'ffcertificate' ); ?>
									</label>
									<textarea id="ffc-booking-notes" name="notes" rows="3"></textarea>
								</div>

								<?php
								// Shared block (honeypot + the configured challenge). This
								// used to be an inline copy of the certificate form's markup,
								// and the two had drifted — the hidden input carried an id
								// here and not there.
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_security_fields().
								echo \FreeFormCertificate\Core\SecurityService::render_security_fields( \FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING );
								?>

								<!-- LGPD Consent -->
								<div class="ffc-form-row ffc-consent-row">
									<label class="ffc-consent-label">
										<input type="checkbox" id="ffc-booking-consent" name="consent" value="1" required aria-required="true">
										<?php
										echo wp_kses_post(
											sprintf(
											/* translators: %s: "Privacy Policy", linked to the site's privacy page when it has one */
												esc_html__( 'I agree to the collection and processing of my personal data in accordance with the %s (LGPD).', 'ffcertificate' ),
												\FreeFormCertificate\Core\PrivacyPolicyLink::html()
											)
										);
										?>
										<span class="ffc-required" aria-hidden="true">*</span>
									</label>
									<input type="hidden" name="consent_text" value="<?php echo esc_attr( __( 'User consented to data collection for appointment booking.', 'ffcertificate' ) ); ?>">
								</div>

								<!-- Submit Button -->
								<div class="ffc-form-row ffc-submit-row">
									<?php
									\FreeFormCertificate\Core\Button::render(
										array(
											'label'    => __( 'Book Appointment', 'ffcertificate' ),
											'category' => 'primary',
											'icon'     => 'checkmark',
											'type'     => 'submit',
										)
									);
									\FreeFormCertificate\Core\Button::render(
										array(
											'label'    => __( 'Back', 'ffcertificate' ),
											'category' => 'neutral',
											'icon'     => 'chevron-left',
											'class'    => 'ffc-btn-back',
										)
									);
									?>
								</div>

								<!-- Messages -->
								<div class="ffc-form-messages" role="alert" aria-live="assertive"></div>
							</form>
						</div>

					<?php endif; // $can_book ?>

					</div>
				</div>
			</div>

			<!-- Confirmation Message (shown after successful booking, outside modal) -->
			<div class="ffc-confirmation-wrapper" role="status" aria-live="polite" style="display: none;">
				<div class="ffc-confirmation-success">
					<div class="ffc-success-icon" aria-hidden="true">✓</div>
					<h3><?php esc_html_e( 'Appointment Confirmed!', 'ffcertificate' ); ?></h3>
					<div class="ffc-appointment-details"></div>

					<?php
					if ( $calendar['requires_approval'] ) {
						$notice_html = \FreeFormCertificate\Core\Notice::render(
							'warning',
							'clock',
							__( 'Your appointment is pending approval. You will receive an email confirmation once it is approved.', 'ffcertificate' ),
							'',
							array(
								'role' => 'note',
								'hook' => 'booking-approval',
							)
						);
						echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
					}
					?>
					<div class="ffc-confirmation-email" style="display: none;">
						<?php
						$notice_html = \FreeFormCertificate\Core\Notice::render(
							'warning',
							'email',
							__( 'A confirmation email has been sent to your email address.', 'ffcertificate' ),
							'',
							array(
								'role' => 'note',
								'hook' => 'booking-email-sent',
							)
						);
						echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
						?>
					</div>

					<?php
					\FreeFormCertificate\Core\Button::render(
						array(
							'label'    => __( 'Book Another Appointment', 'ffcertificate' ),
							'category' => 'create',
							'icon'     => 'plus',
							'class'    => 'ffc-btn-new-booking',
						)
					);
					?>
				</div>
			</div>
		</div>

		<?php
		if ( $show_panel ) {
			// The month's free slots (#2405), filled by the calendar's script.
			$ffc_panel_heading = __( 'Free Slots', 'ffcertificate' );
			include FFC_PLUGIN_DIR . 'templates/public/scheduling/event-list-panel.php';
			echo '</div><!-- .ffc-calendar-wrapper -->';
		}
		?>

		<?php
		// Build calendar config as data attribute (avoids wp_localize_script timing issues.
		// and WordPress content filter mangling of inline JS).
		$working_days_js = array();
		if ( ! empty( $calendar['working_hours'] ) && is_array( $calendar['working_hours'] ) ) {
			foreach ( $calendar['working_hours'] as $wh ) {
				if ( isset( $wh['day'] ) ) {
					$working_days_js[] = (int) $wh['day'];
				}
			}
		}

		// Custom mode (#941): only the dates that carry a block are bookable.
		$schedule_type = ( 'custom' === ( $calendar['schedule_type'] ?? 'regular' ) ) ? 'custom' : 'regular';
		$enabled_dates = 'custom' === $schedule_type
			? \FreeFormCertificate\SelfScheduling\CustomSlots::dates( $calendar['custom_slots'] ?? '' )
			: array();

		$calendar_config = array(
			'calendarId'    => (int) $calendar['id'],
			'calendarTitle' => $calendar['title'] ?? '',
			'scheduleType'  => $schedule_type,
			'enabledDates'  => $enabled_dates,
			'workingDays'   => $working_days_js,
			'minDateHours'  => isset( $calendar['advance_booking_min'] ) ? (int) $calendar['advance_booking_min'] : 0,
			'maxDateDays'   => isset( $calendar['advance_booking_max'] ) ? (int) $calendar['advance_booking_max'] : 30,
			'canBook'       => $can_book,
			// The free-slots panel beside or below the month (#2405).
			'showPanel'     => $show_panel,
			// The booking form asks for the override warning first (#1859);
			// the server decides again on the submission.
			'canBypass'     => is_user_logged_in() && \FreeFormCertificate\Repositories\CalendarRepository::userHasSchedulingBypass( null, isset( $calendar['post_id'] ) ? (int) $calendar['post_id'] : null ),
			// The state names with this calendar's own applied (#2223); the
			// shared `ffcCalendar.strings` carries only the general ones.
			// The session step's strings take this calendar's own word for a
			// session (#2413).
			'labels'        => array_merge(
				\FreeFormCertificate\Scheduling\CalendarAppearance::strings(
					\FreeFormCertificate\Scheduling\CalendarAppearance::clean_override(
						isset( $calendar['post_id'] ) ? get_post_meta( (int) $calendar['post_id'], \FreeFormCertificate\Scheduling\CalendarAppearance::NAMES_META, true ) : null
					)
				),
				CalendarSessions::step_strings( $calendar )
			),
		);
		?>
		<script type="application/json" id="ffc-calendar-config-<?php echo (int) $calendar['id']; ?>"><?php echo wp_json_encode( $calendar_config ); ?></script>
		<?php
	}
}
