<?php
/**
 * Audience Shortcode
 *
 * Renders the audience booking calendar via [ffc_audience] shortcode.
 * Displays a monthly calendar grid with available slots and booking capabilities.
 *
 * Usage:
 * [ffc_audience]                          - Shows all calendars user has access to
 * [ffc_audience schedule_id="1"]          - Shows specific calendar
 * [ffc_audience schedule_id="1,2"]        - Shows only these calendars
 * [ffc_audience environment_id="1"]       - Shows specific environment
 * [ffc_audience audience_id="1"]          - Shows one audience and its sub-audiences
 *
 * @since 4.5.0
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the audience booking calendar via [ffc_audience] shortcode.
 *
 * @since 4.5.0
 *
 * @phpstan-import-type AudienceRow from AudienceReader
 * @phpstan-import-type ScheduleRow from AudienceScheduleRepository
 */
class AudienceShortcode {

	/**
	 * Whether the page already holds a calendar: the calendar's script
	 * drives one instance per page (#3388).
	 *
	 * @var bool
	 */
	private static bool $rendered = false;

	/**
	 * Register shortcode
	 *
	 * @return void
	 */
	public static function init(): void {
		add_shortcode( 'ffc_audience', array( __CLASS__, 'render' ) );
	}

	/**
	 * Render the shortcode
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string HTML output
	 */
	public static function render( $atts = array() ): string {
		// Ensure $atts is an array.
		if ( ! is_array( $atts ) ) {
			$atts = array();
		}

		// Parse attributes.
		$atts = shortcode_atts(
			array(
				'schedule_id'    => 0,
				'environment_id' => 0,
				'audience_id'    => 0,
				'view'           => 'month', // month, week.
			),
			$atts,
			'ffc_audience'
		);

		// A second calendar on the page would share the first one's script
		// and show its items (#3388).
		if ( self::$rendered ) {
			return self::render_second_instance_notice();
		}
		self::$rendered = true;

		// Always enqueue CSS so styles are consistent regardless of login state.
		self::enqueue_styles();

		$is_logged_in = is_user_logged_in();
		$has_bypass   = AudienceScheduleRepository::user_has_bypass_capability();
		// One id shows that calendar; a list limits the page to those (#3388).
		$listed      = self::schedule_ids( $atts['schedule_id'] );
		$specific_id = 1 === count( $listed ) ? $listed[0] : 0;
		$only_ids    = count( $listed ) > 1 ? $listed : array();

		// Handle non-logged-in users.
		if ( ! $is_logged_in && ! $has_bypass ) {
			// Check if specific schedule requested.
			if ( $specific_id > 0 ) {
				$schedule = AudienceScheduleRepository::get_by_id( $specific_id );
				if ( ! $schedule || 'active' !== $schedule->status ) {
					return '';
				}
				if ( 'private' === $schedule->visibility ) {
					return self::render_private_visibility_message( $schedule->name );
				}
				// Public schedule: show read-only calendar.
				$schedules = array( $schedule );
			} else {
				// Get only public active schedules.
				$public    = AudienceScheduleRepository::get_all(
					array(
						'status'     => 'active',
						'visibility' => 'public',
					)
				);
				$schedules = self::only( $public, $only_ids );
				if ( empty( $schedules ) ) {
					return self::render_private_visibility_message();
				}
			}

			// Enqueue assets for read-only view.
			self::enqueue_assets( $schedules );

			$scheduling_message = get_option(
				'ffc_aud_scheduling_message',
				__( 'To book on this calendar you need to be logged in. <a href="%login_url%">Log in</a> to continue.', 'ffcertificate' )
			);
			$scheduling_message = str_replace( '%login_url%', wp_login_url( get_permalink() ? get_permalink() : '' ), $scheduling_message );

			$config = array(
				'scheduleId'          => $specific_id,
				'scheduleIds'         => $only_ids,
				'environmentId'       => absint( $atts['environment_id'] ),
				'audienceId'          => absint( $atts['audience_id'] ),
				'view'                => sanitize_text_field( $atts['view'] ),
				'schedules'           => array_map(
					function ( $s ) {
						return array(
							'id'                     => (int) $s->id,
							'name'                   => $s->name,
							'environmentLabel'       => AudienceScheduleRepository::get_environment_label( $s, true ),
							'environmentLabelPlural' => AudienceScheduleRepository::get_environment_label( $s ),
							'environments'           => self::get_schedule_environments( (int) $s->id ),
							'futureDaysLimit'        => isset( $s->future_days_limit ) ? (int) $s->future_days_limit : null,
							'bookingLabelSingular'   => $s->booking_label_singular ?? null,
							'bookingLabelPlural'     => $s->booking_label_plural ?? null,
							// The booking shape the calendar accepts (#2404); the server
							// enforces it on every booking.
							'allowMultiDay'          => 1 === (int) ( $s->allow_multi_day ?? 1 ),
							'allowTimeSelection'     => 1 === (int) ( $s->allow_time_selection ?? 1 ),
						);
					},
					$schedules
				),
				'showEventList'       => self::should_show_event_list( $schedules ),
				'eventListPosition'   => self::get_event_list_position( $schedules ),
				'audienceBadgeFormat' => self::get_audience_badge_format( $schedules ),
				'canBook'             => false,
				'readOnly'            => true,
				'schedulingMessage'   => $scheduling_message,
				'audiences'           => self::get_public_audiences(),
			);

			return self::render_calendar_html( $schedules, $config, $atts, false );
		}

		$user_id = get_current_user_id();

		// Logged-in users see user-specific content (permissions, booking
		// abilities) — prevent page cache from serving another user's view.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'FFC audience calendar with user-specific content' );

		// Get schedules user can access.
		$schedules = self::only( self::get_user_schedules( $user_id, $specific_id ), $only_ids );

		if ( empty( $schedules ) ) {
			return self::render_no_access();
		}

		// Enqueue JS and localization (only for logged-in users who have access).
		self::enqueue_assets( $schedules );

		// Admin bypass notice.
		$bypass_notice = '';
		if ( $has_bypass ) {
			$private_schedules = array_filter(
				$schedules,
				function ( $s ) {
					return 'private' === $s->visibility;
				}
			);
			if ( ! empty( $private_schedules ) ) {
				$bypass_notice = \FreeFormCertificate\Core\Notice::render(
					'info',
					'unlock',
					'<span class="ffc-badge ffc-badge-private">' . esc_html__( 'Private', 'ffcertificate' ) . '</span> '
					. esc_html__( 'You are viewing this calendar as an administrator (bypass active).', 'ffcertificate' ),
					'',
					array(
						'role'    => 'note',
						'html'    => true,
						'hook'    => 'admin-bypass',
						'classes' => self::notice_classes( $schedules ),
					)
				);
			}
		}

		// Build configuration for JavaScript.
		$config = array(
			'scheduleId'          => $specific_id,
			'scheduleIds'         => $only_ids,
			'environmentId'       => absint( $atts['environment_id'] ),
			'audienceId'          => absint( $atts['audience_id'] ),
			'view'                => sanitize_text_field( $atts['view'] ),
			'schedules'           => array_map(
				function ( $s ) use ( $user_id ) {
					return array(
						// What the booking form may offer (#1859); the server
						// decides again on every booking.
						'canBypass'              => AudienceScheduleRepository::user_has_bypass( (int) $s->id, $user_id ),
						'canOverrideConflicts'   => AudienceScheduleRepository::user_can_override_conflicts( (int) $s->id, $user_id ),
						'id'                     => (int) $s->id,
						'name'                   => $s->name,
						'environmentLabel'       => AudienceScheduleRepository::get_environment_label( $s, true ),
						'environmentLabelPlural' => AudienceScheduleRepository::get_environment_label( $s ),
						'environments'           => self::get_schedule_environments( (int) $s->id ),
						'futureDaysLimit'        => isset( $s->future_days_limit ) ? (int) $s->future_days_limit : null,
						'bookingLabelSingular'   => $s->booking_label_singular ?? null,
						'bookingLabelPlural'     => $s->booking_label_plural ?? null,
						// The booking shape the calendar accepts (#2404); the server
						// enforces it on every booking.
						'allowMultiDay'          => 1 === (int) ( $s->allow_multi_day ?? 1 ),
						'allowTimeSelection'     => 1 === (int) ( $s->allow_time_selection ?? 1 ),
						// The certificate line of the booking dialog (#3357), null
						// when the calendar issues no certificate.
						'certificate'            => AudienceBookingCertificate::config( $s, $user_id ),
					);
				},
				$schedules
			),
			'showEventList'       => self::should_show_event_list( $schedules ),
			'eventListPosition'   => self::get_event_list_position( $schedules ),
			'audienceBadgeFormat' => self::get_audience_badge_format( $schedules ),
			'canBook'             => self::can_user_book( $user_id, $schedules ),
			'audiences'           => self::get_user_audiences( $user_id ),
			// Site-time "today": a booking on or before it has started, and only its text changes (#2243).
			'today'               => AudienceBookingRules::today(),
		);

		return $bypass_notice . self::render_calendar_html( $schedules, $config, $atts, true );
	}

	/**
	 * The certificate line of the booking dialog and the screen it opens
	 * (#3357). The script shows it on a calendar that issues a certificate,
	 * for a new booking only, and fills it from the calendar's settings.
	 *
	 * @return void
	 */
	private static function render_certificate_section(): void {
		?>
		<section class="ffc-booking-section ffc-booking-certificate" id="ffc-booking-certificate" aria-labelledby="ffc-booking-certificate-title" hidden>
			<h4 class="ffc-booking-section-title" id="ffc-booking-certificate-title"><?php esc_html_e( 'Certificate', 'ffcertificate' ); ?></h4>
			<div class="ffc-booking-certificate-line">
				<p class="ffc-booking-certificate-summary" id="booking-certificate-summary" aria-live="polite"></p>
				<?php
				\FreeFormCertificate\Core\Button::render(
					array(
						'label'    => __( 'Change', 'ffcertificate' ),
						'category' => 'neutral',
						'icon'     => 'edit',
						'class'    => 'ffc-booking-certificate-change',
						'id'       => 'booking-certificate-change',
						'attrs'    => array(
							'aria-controls' => 'booking-certificate-panel',
							'aria-expanded' => 'false',
						),
					)
				);
				?>
			</div>
			<div class="ffc-booking-certificate-panel" id="booking-certificate-panel" hidden>
				<div class="ffc-booking-certificate-bar">
					<span class="ffc-booking-certificate-bar-title"><?php esc_html_e( 'Certificate', 'ffcertificate' ); ?></span>
					<?php
					\FreeFormCertificate\Core\Button::render(
						array(
							'label'    => __( 'Done', 'ffcertificate' ),
							'category' => 'primary',
							'icon'     => 'checkmark',
							'class'    => 'ffc-booking-certificate-done',
						)
					);
					?>
				</div>
				<div class="ffc-booking-field">
					<label for="booking-certificate-template"><?php esc_html_e( 'Template', 'ffcertificate' ); ?></label>
					<select name="<?php echo esc_attr( AudienceBookingCertificate::PARAM_TEMPLATE ); ?>" id="booking-certificate-template">
						<option value="0"><?php esc_html_e( 'The calendar\'s template', 'ffcertificate' ); ?></option>
						<?php foreach ( \FreeFormCertificate\Core\CertificateTemplateLink::choosable() as $template_id => $template_title ) : ?>
							<option value="<?php echo esc_attr( (string) $template_id ); ?>"><?php echo esc_html( $template_title ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<fieldset class="ffc-booking-certificate-signers">
					<legend><?php esc_html_e( 'Who signs', 'ffcertificate' ); ?></legend>
					<?php
					for ( $position = 1; $position <= \FreeFormCertificate\Core\CertificateSigners::MAX_PER_FORM; $position++ ) {
						$field = 'booking-certificate-signer-' . $position;
						/* translators: %d: signer position, 1 to 3 */
						echo '<p><label for="' . esc_attr( $field ) . '">' . esc_html( sprintf( __( 'Signer %d', 'ffcertificate' ), $position ) ) . '</label><br>';
						\FreeFormCertificate\Core\CertificateSignerSelect::render(
							array(
								'name'   => AudienceBookingCertificate::PARAM_SIGNERS . '[' . $position . ']',
								'id'     => $field,
								'chosen' => 0,
								'data'   => array( 'position' => (string) $position ),
							)
						);
						echo '</p>';
					}
					?>
				</fieldset>
				<div class="ffc-booking-field">
					<?php
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'        => AudienceBookingCertificate::PARAM_EVALUATION,
							'id'          => 'booking-require-evaluation',
							'label'       => __( 'Require evaluation', 'ffcertificate' ),
							'description' => __( 'On, participants answer the event\'s form and are issued when they do. Off, those who attended are issued from their profile.', 'ffcertificate' ),
						)
					);
					?>
				</div>
				<div class="ffc-booking-field" id="booking-evaluation-days-group" hidden>
					<label for="booking-evaluation-days"><?php esc_html_e( 'Days to answer after the event', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
					<input type="number" name="<?php echo esc_attr( AudienceBookingCertificate::PARAM_DAYS ); ?>" id="booking-evaluation-days" min="1" max="<?php echo esc_attr( (string) AudiencePostEventForm::MAX_WINDOW_DAYS ); ?>" value="<?php echo esc_attr( (string) AudiencePostEventForm::DEFAULT_WINDOW_DAYS ); ?>" required>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Layout classes for a notice printed above the calendar (#2200).
	 *
	 * The notice sits outside the calendar, so without these it takes the
	 * content's full width while the calendar is capped; the wide variant
	 * follows the wrapper when the event list sits beside the calendar.
	 *
	 * @param array<int, object> $schedules Schedules the calendar shows.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return list<string>
	 */
	private static function notice_classes( array $schedules ): array {
		$classes = array( 'ffc-calendar-notice' );
		if ( self::should_show_event_list( $schedules ) && 'side' === self::get_event_list_position( $schedules ) ) {
			$classes[] = 'ffc-calendar-notice-wide';
		}
		return $classes;
	}

	/**
	 * Render the calendar HTML (shared between logged-in and public views)
	 *
	 * @since 4.7.0
	 * @param array<int, object>   $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @param array<string, mixed> $config JS configuration.
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @param bool                 $show_booking_modal Whether to show the booking modal.
	 * @return string HTML output
	 */
	private static function render_calendar_html( array $schedules, array $config, array $atts, bool $show_booking_modal ): string {
		$show_event_list     = ! empty( $config['showEventList'] );
		$event_list_position = $config['eventListPosition'] ?? 'side';
		// The wrapper is a plugin root (#1832): the event-list panel is the
		// calendar's sibling, so without the root class here no rule reaches it.
		$wrapper_class = 'ffc-shortcode ffc-calendar-wrapper';
		if ( $show_event_list ) {
			$wrapper_class .= ' ffc-has-event-list ffc-event-list-' . esc_attr( $event_list_position );
		}

		ob_start();
		$config_json = wp_json_encode( $config );
		?>
		<div class="<?php echo esc_attr( $wrapper_class ); ?>">
		<div class="ffc-shortcode ffc-audience-calendar" id="ffc-audience-calendar" data-config="<?php echo esc_attr( $config_json ? $config_json : '' ); ?>">
			<!-- What a booking or a cancellation did (#2534): a live region, empty until then. -->
			<div class="ffc-audience-status" id="ffc-audience-status" aria-live="polite"></div>
			<!-- Header -->
			<div class="ffc-calendar-header">
				<div class="ffc-calendar-nav">
					<button type="button" class="ffc-nav-btn ffc-prev-month" aria-label="<?php esc_attr_e( 'Previous month', 'ffcertificate' ); ?>">
						&lsaquo;
					</button>
					<h2 class="ffc-current-month"></h2>
					<button type="button" class="ffc-nav-btn ffc-next-month" aria-label="<?php esc_attr_e( 'Next month', 'ffcertificate' ); ?>">
						&rsaquo;
					</button>
					<button type="button" class="ffc-nav-btn ffc-today-btn">
						<?php esc_html_e( 'Today', 'ffcertificate' ); ?>
					</button>
				</div>

				<div class="ffc-calendar-filters">
					<?php if ( count( $schedules ) > 1 ) : ?>
						<select class="ffc-schedule-select" id="ffc-schedule-select">
							<option value=""><?php esc_html_e( 'All Calendars', 'ffcertificate' ); ?></option>
							<?php foreach ( $schedules as $schedule ) : ?>
								<option value="<?php echo esc_attr( $schedule->id ); ?>" <?php selected( (int) ( $config['scheduleId'] ?? 0 ), (int) $schedule->id ); ?>>
									<?php echo esc_html( $schedule->name ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>

					<?php
					$first_env_label_plural   = ! empty( $schedules )
						? AudienceScheduleRepository::get_environment_label( $schedules[0] )
						: AudienceScheduleRepository::get_environment_label();
					$first_env_label_singular = ! empty( $schedules )
						? AudienceScheduleRepository::get_environment_label( $schedules[0], true )
						: AudienceScheduleRepository::get_environment_label( null, true );
					?>
					<select class="ffc-environment-select" id="ffc-environment-select" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: environment label (singular) */ __( 'Filter by %s', 'ffcertificate' ), $first_env_label_singular ) ); ?>">
						<option value="">
							<?php
							/* translators: %s: environment label (plural) */
							printf( esc_html__( 'All %s', 'ffcertificate' ), esc_html( $first_env_label_plural ) );
							?>
						</option>
						<!-- Populated by JavaScript -->
					</select>

					<?php // One audience and its sub-audiences (#3350); drawn by the script when there are two or more. ?>
					<select class="ffc-audience-select" id="ffc-audience-select" aria-label="<?php esc_attr_e( 'Filter by audience', 'ffcertificate' ); ?>" hidden>
						<option value=""><?php esc_html_e( 'All audiences', 'ffcertificate' ); ?></option>
					</select>
				</div>
			</div>

			<!-- Calendar Grid -->
			<div class="ffc-calendar-grid">
				<!-- Day headers -->
				<div class="ffc-calendar-weekdays">
					<div class="ffc-weekday"><?php esc_html_e( 'Sun', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Mon', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Tue', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Wed', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Thu', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Fri', 'ffcertificate' ); ?></div>
					<div class="ffc-weekday"><?php esc_html_e( 'Sat', 'ffcertificate' ); ?></div>
				</div>

				<!-- Calendar days (populated by JavaScript) -->
				<div class="ffc-calendar-days" id="ffc-calendar-days">
					<div class="ffc-loading">
						<?php esc_html_e( 'Loading calendar...', 'ffcertificate' ); ?>
					</div>
				</div>
			</div>

			<!-- Legend -->
			<div class="ffc-calendar-legend">
				<?php
				$ffc_names_override = self::names_override( $schedules );
				$ffc_legend_states  = array(
					'available' => 'ffc-available',
					'booked'    => 'ffc-booked',
					'mixed'     => 'ffc-mixed',
					'holiday'   => 'ffc-holiday',
					'optional'  => 'ffc-optional-holiday',
					'closed'    => 'ffc-closed',
				);
				// A day can only span several environments where the calendar has several (#3229).
				if ( self::environment_count( $config ) < 2 ) {
					unset( $ffc_legend_states['mixed'] );
				}
				foreach ( $ffc_legend_states as $ffc_state => $ffc_dot ) :
					?>
					<span class="ffc-legend-item"><span class="ffc-legend-dot <?php echo esc_attr( $ffc_dot ); ?>"></span> <?php echo esc_html( \FreeFormCertificate\Scheduling\CalendarAppearance::legend( $ffc_state, $ffc_names_override ) ); ?></span>
				<?php endforeach; ?>
			</div>
		</div>

		<?php if ( $show_event_list ) : ?>
			<?php
			$ffc_panel_heading = __( 'Events', 'ffcertificate' );
			include FFC_PLUGIN_DIR . 'templates/public/scheduling/event-list-panel.php';
			?>
		<?php endif; ?>
		</div><!-- .ffc-calendar-wrapper -->

		<?php if ( $show_booking_modal ) : ?>
		<!-- Booking Modal -->
		<div class="ffc-shortcode ffc-modal ffc-booking-modal" id="ffc-booking-modal" role="dialog" aria-modal="true" aria-labelledby="ffc-booking-modal-title" style="display: none;">
			<div class="ffc-modal-backdrop"></div>
			<div class="ffc-modal-content ffc-booking-dialog">
				<div class="ffc-modal-header ffc-booking-header">
					<div class="ffc-booking-heading">
						<h3 id="ffc-booking-modal-title" data-ffc-new-title="<?php esc_attr_e( 'New Booking', 'ffcertificate' ); ?>" data-ffc-edit-title="<?php esc_attr_e( 'Edit Booking', 'ffcertificate' ); ?>"><?php esc_html_e( 'New Booking', 'ffcertificate' ); ?></h3>
						<p class="ffc-booking-date-display ffc-icon-calendar"></p>
					</div>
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
				<div class="ffc-modal-body ffc-booking-body">
					<form id="ffc-booking-form" class="ffc-audience-booking-form">
						<input type="hidden" name="booking_date" id="booking-date">

						<section class="ffc-booking-section" aria-labelledby="ffc-booking-when-title">
							<h4 class="ffc-booking-section-title" id="ffc-booking-when-title"><?php esc_html_e( 'When', 'ffcertificate' ); ?></h4>
							<?php // Editing a booking moves it to another date too (#2243); a new one takes the day clicked. ?>
							<p class="ffc-booking-choice-hint" id="booking-edit-note" hidden></p>
							<div class="ffc-form-group" id="booking-move-date-group" hidden>
								<label for="booking-move-date"><?php esc_html_e( 'Date', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
								<input type="date" id="booking-move-date">
							</div>
							<?php
							// One day or several: the end date and the range options
							// belong to the second, so they show only with it (#2008).
							\FreeFormCertificate\Core\AdminUI::render_segmented(
								array(
									'name'    => 'booking_span',
									'id'      => 'booking-span',
									'legend'  => __( 'Duration', 'ffcertificate' ),
									'options' => array(
										'single' => __( 'One day', 'ffcertificate' ),
										'range'  => __( 'Several days', 'ffcertificate' ),
										'weekly' => __( 'Weekly', 'ffcertificate' ),
									),
									'value'   => 'single',
									'size'    => 'lg',
									'fluid'   => true,
								)
							);
							?>

							<div class="ffc-form-group" id="booking-end-date-group" hidden>
								<label for="booking-end-date"><?php esc_html_e( 'Until', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
								<input type="date" name="end_date" id="booking-end-date">
							</div>

							<?php // The same day of the week and hours, up to a year (#2243). ?>
							<div class="ffc-form-group" id="booking-repeat-group" hidden>
								<label for="booking-repeat-until"><?php esc_html_e( 'Repeat until', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
								<input type="date" name="repeat_until" id="booking-repeat-until" aria-describedby="booking-repeat-hint">
								<span class="ffc-booking-choice-hint" id="booking-repeat-hint">
									<?php
									/* translators: %d: the most weeks a series may repeat. */
									echo esc_html( sprintf( __( 'Every week on the same day and hours, for up to %d weeks. The check lists the dates that cannot be booked; they are left out.', 'ffcertificate' ), AudienceBookingRules::SERIES_MAX_WEEKS ) );
									?>
								</span>
							</div>

							<div class="ffc-booking-field" id="booking-all-day-group">
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'        => 'is_all_day',
										'id'          => 'booking-all-day',
										'label'       => __( 'All day', 'ffcertificate' ),
										'description' => __( 'Takes the space for the whole day.', 'ffcertificate' ),
									)
								);
								?>
							</div>

							<?php // A calendar that books whole days says so where the hours would be (#2404). ?>
							<p class="ffc-booking-choice-hint" id="booking-whole-day-note" hidden></p>

							<div class="ffc-form-row" id="booking-time-row">
								<div class="ffc-form-group">
									<label for="booking-start-time"><?php esc_html_e( 'Start Time', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
									<input type="time" name="start_time" id="booking-start-time" required>
								</div>
								<div class="ffc-form-group">
									<label for="booking-end-time"><?php esc_html_e( 'End Time', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
									<input type="time" name="end_time" id="booking-end-time" required>
								</div>
							</div>

							<div class="ffc-booking-range" id="booking-range-options" hidden>
								<fieldset class="ffc-booking-choices">
									<legend><?php esc_html_e( 'Hours on each day', 'ffcertificate' ); ?></legend>
									<label class="ffc-booking-choice">
										<input type="radio" name="time_mode" value="daily" checked>
										<span class="ffc-booking-choice-text">
											<span class="ffc-booking-choice-title"><?php esc_html_e( 'The same hours every day', 'ffcertificate' ); ?></span>
											<span class="ffc-booking-choice-hint" data-ffc-time-mode-hint="daily"></span>
										</span>
									</label>
									<label class="ffc-booking-choice">
										<input type="radio" name="time_mode" value="span">
										<span class="ffc-booking-choice-text">
											<span class="ffc-booking-choice-title"><?php esc_html_e( 'Continuous', 'ffcertificate' ); ?></span>
											<span class="ffc-booking-choice-hint" data-ffc-time-mode-hint="span"></span>
										</span>
									</label>
								</fieldset>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'        => 'skip_blocked',
										'id'          => 'booking-skip-blocked',
										'label'       => __( 'Skip blocked days', 'ffcertificate' ),
										'description' => __( 'Holidays, global closures and the weekdays the space is closed are left out instead of refusing the booking.', 'ffcertificate' ),
									)
								);
								?>
							</div>
						</section>

						<section class="ffc-booking-section" aria-labelledby="ffc-booking-where-title">
							<h4 class="ffc-booking-section-title" id="ffc-booking-where-title"><?php esc_html_e( 'Where', 'ffcertificate' ); ?></h4>
							<?php // One list for the event's spaces (#3376), drawn like the audience list: the first ticked is the event's first space. ?>
							<fieldset class="ffc-space-picker" id="booking-spaces">
								<legend id="booking-spaces-legend">
									<?php echo esc_html( $first_env_label_singular ); ?> <span class="ffc-required" aria-hidden="true">*</span>
								</legend>
								<div class="ffc-audience-picker-search ffc-icon-search" id="booking-space-search-group" hidden>
									<input type="search" id="booking-space-search" placeholder="<?php esc_attr_e( 'Search spaces', 'ffcertificate' ); ?>" aria-label="<?php esc_attr_e( 'Search spaces', 'ffcertificate' ); ?>">
								</div>
								<div class="ffc-audience-picker-list" id="booking-spaces-list" role="group" aria-labelledby="booking-spaces-legend">
									<!-- Populated by JavaScript -->
								</div>
								<p class="description ffc-booking-spaces-hint" id="booking-spaces-hint" hidden><?php esc_html_e( 'Tick more than one space to book the same event in each. The first ticked is the event\'s first space.', 'ffcertificate' ); ?></p>
								<?php // The first space, which the rest of the dialog reads; set from the list. ?>
								<select name="environment_id" id="booking-environment-id" hidden>
									<!-- Populated by JavaScript -->
								</select>
							</fieldset>
							<div class="ffc-form-group ffc-booking-attendance-scope" id="booking-attendance-scope-group" hidden>
								<?php
								// How an event in several spaces counts attendance (#3348): shown once a second space is ticked.
								\FreeFormCertificate\Core\AdminUI::render_segmented(
									array(
										'name'         => 'attendance_scope',
										'id'           => 'booking-attendance-scope',
										'legend'       => __( 'Attendance', 'ffcertificate' ),
										'options'      => array(
											'space' => __( 'Per space', 'ffcertificate' ),
											'event' => __( 'For the whole event', 'ffcertificate' ),
										),
										'descriptions' => array(
											'space' => __( 'Each space keeps its own list, and a person present in two spaces counts in both.', 'ffcertificate' ),
											'event' => __( 'One list for the event: a check-in at any space counts once, and the post-event form and certificate come from the first space.', 'ffcertificate' ),
										),
										'value'        => 'space',
										'fluid'        => true,
									)
								);
								?>
							</div>
							<div class="ffc-booking-spaces-notice" id="booking-spaces-notice" hidden></div>
						</section>

						<section class="ffc-booking-section" id="ffc-booking-who" aria-labelledby="ffc-booking-who-title">
							<h4 class="ffc-booking-section-title" id="ffc-booking-who-title"><?php esc_html_e( 'For whom', 'ffcertificate' ); ?></h4>
							<?php
							// Only someone who may book for named people sees the choice
							// (#2243); without it the booking is for audiences.
							if ( AudienceBookingRules::can_book_individuals() ) :
								\FreeFormCertificate\Core\AdminUI::render_segmented(
									array(
										'name'    => 'booking_type',
										'id'      => 'booking-type',
										'legend'  => __( 'Booking Type', 'ffcertificate' ),
										'options' => array(
											'audience'   => __( 'Audience Groups', 'ffcertificate' ),
											'individual' => __( 'Individual Users', 'ffcertificate' ),
										),
										'value'   => 'audience',
										'size'    => 'lg',
										'fluid'   => true,
									)
								);
							endif;
							?>

							<div class="ffc-booking-field" id="audience-select-group">
								<!-- On a phone the picker is its own screen; this button opens it. -->
								<button type="button" class="ffc-audience-picker-summary ffc-icon-chevron-right" id="booking-audience-summary" aria-controls="booking-audience-picker" aria-expanded="false">
									<span class="ffc-audience-picker-summary-text">
										<span class="ffc-audience-picker-summary-title"><?php esc_html_e( 'Audiences', 'ffcertificate' ); ?></span>
										<span class="ffc-audience-picker-summary-value" id="booking-audience-summary-value"><?php esc_html_e( 'None selected', 'ffcertificate' ); ?></span>
									</span>
								</button>
								<div class="ffc-audience-picker" id="booking-audience-picker">
									<div class="ffc-audience-picker-bar">
										<span class="ffc-audience-picker-bar-title"><?php esc_html_e( 'Select Audiences', 'ffcertificate' ); ?></span>
										<?php
										\FreeFormCertificate\Core\Button::render(
											array(
												'label'    => __( 'Done', 'ffcertificate' ),
												'category' => 'primary',
												'icon'     => 'checkmark',
												'class'    => 'ffc-audience-picker-done',
											)
										);
										?>
									</div>
									<div class="ffc-audience-picker-search ffc-icon-search">
										<input type="search" id="booking-audience-search" placeholder="<?php esc_attr_e( 'Search audiences', 'ffcertificate' ); ?>" aria-label="<?php esc_attr_e( 'Search audiences', 'ffcertificate' ); ?>">
									</div>
									<div class="ffc-audience-picker-list" id="booking-audiences" role="group" aria-label="<?php esc_attr_e( 'Select Audiences', 'ffcertificate' ); ?>">
										<!-- Populated by JavaScript -->
									</div>
									<div class="ffc-audience-picker-chips" id="booking-audience-chips" hidden></div>
								</div>
							</div>

							<div class="ffc-form-group" id="user-select-group" hidden>
								<label for="booking-user-search"><?php esc_html_e( 'Select Users', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
								<input type="text" id="booking-user-search" placeholder="<?php esc_attr_e( 'Search users...', 'ffcertificate' ); ?>">
								<div id="booking-user-results" class="ffc-user-results"></div>
								<div id="booking-selected-users" class="ffc-selected-users"></div>
								<input type="hidden" name="user_ids" id="booking-user-ids">
							</div>
						</section>

						<div class="ffc-form-group">
							<label for="booking-description"><?php esc_html_e( 'Description', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
							<textarea name="description" id="booking-description" rows="3" required minlength="15" maxlength="300"
										placeholder="<?php esc_attr_e( 'Describe the purpose of this booking (15-300 characters)', 'ffcertificate' ); ?>"></textarea>
							<div class="ffc-field-foot">
								<span class="ffc-field-counter" aria-hidden="true" data-ffc-counter-for="booking-description"><span id="desc-char-count">0</span>/300</span>
							</div>
						</div>

						<?php self::render_certificate_section(); ?>

						<!-- Soft conflict warning: ffc-audience-booking-form.js builds the
							notice (#1842) and moves the acknowledgement into it. -->
						<div id="ffc-conflict-warning" hidden>
							<label class="ffc-conflict-acknowledge">
								<input type="checkbox" id="ffc-conflict-acknowledge">
								<?php esc_html_e( 'I am aware of the conflicts and want to proceed.', 'ffcertificate' ); ?>
							</label>
						</div>

						<!-- Hard conflict error: the script builds the notice here. -->
						<div id="ffc-conflict-error" hidden></div>
					</form>
				</div>
				<div class="ffc-modal-footer ffc-booking-footer">
					<?php
					\FreeFormCertificate\Core\Button::render(
						array(
							'label'    => __( 'Cancel', 'ffcertificate' ),
							'category' => 'neutral',
							'icon'     => 'cross',
							'class'    => 'ffc-modal-cancel',
						)
					);
					// One button for both steps (#2008): it checks the conflicts,
					// then, with the check passed, creates the booking.
					\FreeFormCertificate\Core\Button::render(
						array(
							'label'    => __( 'Check Conflicts', 'ffcertificate' ),
							'category' => 'primary',
							'icon'     => 'search',
							'id'       => 'ffc-booking-submit',
							'attrs'    => array( 'data-step' => 'check' ),
						)
					);
					?>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<!-- Day Detail Modal -->
		<div class="ffc-shortcode ffc-modal" id="ffc-day-modal" role="dialog" aria-modal="true" aria-labelledby="ffc-day-modal-title" style="display: none;">
			<div class="ffc-modal-backdrop"></div>
			<div class="ffc-modal-content ffc-modal-lg">
				<div class="ffc-modal-header">
					<h3 class="ffc-day-modal-title" id="ffc-day-modal-title"></h3>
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
					<div class="ffc-day-status" id="ffc-day-status" aria-live="polite"></div>
					<div class="ffc-day-filter">
						<label>
							<input type="checkbox" id="ffc-show-cancelled">
							<?php esc_html_e( 'Show cancelled bookings', 'ffcertificate' ); ?>
						</label>
					</div>
					<div class="ffc-day-bookings" id="ffc-day-bookings">
						<div class="ffc-loading"><?php esc_html_e( 'Loading bookings...', 'ffcertificate' ); ?></div>
					</div>
				</div>
				<div class="ffc-modal-footer">
					<?php
					\FreeFormCertificate\Core\Button::render(
						array(
							'label'    => __( 'Close', 'ffcertificate' ),
							'category' => 'neutral',
							'icon'     => 'cross',
							'class'    => 'ffc-modal-cancel',
						)
					);
					if ( $show_booking_modal ) {
						\FreeFormCertificate\Core\Button::render(
							array(
								'label'    => __( 'New Booking', 'ffcertificate' ),
								'category' => 'create',
								'icon'     => 'plus',
								'id'       => 'ffc-new-booking-btn',
							)
						);
					}
					?>
				</div>
			</div>
		</div>
		<?php

		$output = ob_get_clean();
		return is_string( $output ) ? $output : '';
	}

	/**
	 * Determine if event list should be shown based on schedules
	 *
	 * @since 4.8.0
	 * @param array<int, object> $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return bool
	 */
	private static function should_show_event_list( array $schedules ): bool {
		foreach ( $schedules as $s ) {
			if ( ! empty( $s->show_event_list ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get event list position from schedules (first one that has it enabled)
	 *
	 * @since 4.8.0
	 * @param array<int, object> $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return string 'side' or 'below'
	 */
	private static function get_event_list_position( array $schedules ): string {
		foreach ( $schedules as $s ) {
			if ( ! empty( $s->show_event_list ) && ! empty( $s->event_list_position ) ) {
				return $s->event_list_position;
			}
		}
		return 'side';
	}

	/**
	 * The calendars' own names as one (#2223): the first schedule naming a
	 * state wins, in the order the page lists them, as the booking label does.
	 *
	 * @param array<int, object> $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return array{legend: array<string, string>, cell: array<string, string>, show_closed_label: string}
	 */
	private static function names_override( array $schedules ): array {
		$overrides = array();
		foreach ( $schedules as $s ) {
			$overrides[] = \FreeFormCertificate\Scheduling\CalendarAppearance::clean_override( $s->appearance_names ?? '' );
		}
		return \FreeFormCertificate\Scheduling\CalendarAppearance::merge_overrides( $overrides );
	}

	/**
	 * Get audience badge format from schedules (first one with a value)
	 *
	 * @since 4.9.0
	 * @param array<int, object> $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return string 'name' or 'parent_name'
	 */
	private static function get_audience_badge_format( array $schedules ): string {
		foreach ( $schedules as $s ) {
			if ( ! empty( $s->audience_badge_format ) ) {
				return $s->audience_badge_format;
			}
		}
		return 'name';
	}

	/**
	 * Render private visibility message based on settings
	 *
	 * @since 4.7.0
	 * @param string|null $schedule_name Optional schedule name for title display.
	 * @return string HTML output
	 */
	private static function render_private_visibility_message( ?string $schedule_name = null ): string {
		$display_mode = get_option( 'ffc_aud_private_display_mode', 'show_message' );

		if ( 'hide' === $display_mode ) {
			return '';
		}

		$message = get_option(
			'ffc_aud_visibility_message',
			__( 'To view this calendar you need to be logged in. <a href="%login_url%">Log in</a> to continue.', 'ffcertificate' )
		);
		$message = str_replace( '%login_url%', wp_login_url( get_permalink() ? get_permalink() : '' ), $message );

		$output = '<div class="ffc-visibility-restricted">';

		if ( 'show_title_message' === $display_mode && $schedule_name ) {
			$output .= '<h3 class="ffc-calendar-title">' . esc_html( $schedule_name ) . '</h3>';
		}

		$output .= \FreeFormCertificate\Core\Notice::render( 'warning', 'login', $message, '', array( 'html' => true ) );
		$output .= '</div>';

		return $output;
	}

	/**
	 * Render no access message
	 *
	 * @return string HTML output
	 */
	private static function render_no_access(): string {
		return \FreeFormCertificate\Core\Notice::render(
			'info',
			'lock',
			__( 'You do not have access to any calendars.', 'ffcertificate' ),
			'',
			array(
				'role'    => 'note',
				'hook'    => 'audience-no-access',
				'classes' => array( 'ffc-calendar-notice' ),
			)
		);
	}

	/**
	 * The calendar ids a `schedule_id` attribute names: one, or a list
	 * separated by commas (#3388), without zeros or repeats.
	 *
	 * @param mixed $value The attribute.
	 * @return list<int>
	 */
	public static function schedule_ids( $value ): array {
		$ids = array();
		foreach ( explode( ',', is_scalar( $value ) ? (string) $value : '' ) as $part ) {
			$id = absint( trim( $part ) );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * The schedules among those a list names; all of them when the list is
	 * empty.
	 *
	 * @param array<int, object> $schedules Schedules.
	 * @param int[]              $ids       The listed ids, or none.
	 * @return array<int, object>
	 * @phpstan-param array<int, ScheduleRow> $schedules
	 * @phpstan-return list<ScheduleRow>
	 */
	private static function only( array $schedules, array $ids ): array {
		if ( array() === $ids ) {
			return array_values( $schedules );
		}
		return array_values( array_filter( $schedules, static fn( $schedule ): bool => in_array( (int) $schedule->id, $ids, true ) ) );
	}

	/**
	 * What a second `[ffc_audience]` on the same page shows (#3388): a note
	 * to whoever can edit the page, saying how to show several calendars,
	 * and nothing to anyone else.
	 *
	 * @return string
	 */
	private static function render_second_instance_notice(): string {
		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		return \FreeFormCertificate\Core\Notice::render(
			'warning',
			'alert',
			esc_html__( 'A page shows one audience calendar. To show several calendars, list them in one shortcode, for example [ffc_audience schedule_id="1,2"].', 'ffcertificate' ),
			'',
			array( 'hook' => 'audience-second-instance' )
		);
	}

	/**
	 * Get schedules user can access
	 *
	 * @param int $user_id User ID.
	 * @param int $specific_id Specific schedule ID (0 for all).
	 * @return list<ScheduleRow>
	 */
	private static function get_user_schedules( int $user_id, int $specific_id = 0 ): array {
		// Admin and audience-bypass holders can access all.
		if ( AudienceScheduleRepository::user_has_bypass_capability( $user_id ) ) {
			if ( $specific_id > 0 ) {
				$schedule = AudienceScheduleRepository::get_by_id( $specific_id );
				return $schedule ? array( $schedule ) : array();
			}
			return AudienceScheduleRepository::get_all( array( 'status' => 'active' ) );
		}

		// Get schedules user has explicit access to.
		$schedules = AudienceScheduleRepository::get_by_user_access( $user_id );

		if ( $specific_id > 0 ) {
			$schedules = array_filter(
				$schedules,
				function ( $s ) use ( $specific_id ) {
					return (int) $s->id === $specific_id;
				}
			);
		}

		return array_values( $schedules );
	}

	/**
	 * How many environments the calendars on the page offer, read from the
	 * configuration the script receives (#3229).
	 *
	 * @param array<string, mixed> $config JS configuration.
	 * @return int
	 */
	private static function environment_count( array $config ): int {
		$count = 0;
		foreach ( (array) ( $config['schedules'] ?? array() ) as $schedule ) {
			$count += is_array( $schedule ) ? count( (array) ( $schedule['environments'] ?? array() ) ) : 0;
		}
		return $count;
	}

	/**
	 * Get environments for a schedule
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return list<array{id: int, name: string, color: string}>
	 */
	private static function get_schedule_environments( int $schedule_id ): array {
		$environments = AudienceEnvironmentRepository::get_by_schedule( $schedule_id, 'active' );

		return array_map(
			function ( $e ) {
				return array(
					'id'    => (int) $e->id,
					'name'  => $e->name,
					'color' => $e->color ?? '#3788d8',
				);
			},
			$environments
		);
	}

	/**
	 * Check if user can book on any of the schedules
	 *
	 * @param int                $user_id User ID.
	 * @param array<int, object> $schedules Schedules.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return bool
	 */
	private static function can_user_book( int $user_id, array $schedules ): bool {
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		foreach ( $schedules as $schedule ) {
			if ( AudienceScheduleRepository::user_can_book( (int) $schedule->id, $user_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get audiences user can book for
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_public_audiences(): array {
		// Read-only view: no booking dialog, so no reach -- and no member
		// counts handed to a visitor who is not logged in.
		$audiences = AudienceReader::get_hierarchical( 'active' );
		return array_map(
			static fn( $audience ): array => self::audience_to_array( $audience, null ),
			$audiences
		);
	}

	/**
	 * The audience tree for the script, each node carrying its reach.
	 *
	 * The reach is the people a booking for the audience reaches: its own
	 * members and those of every sub-audience listed under it, each person
	 * once -- the count the booking dialog shows beside each audience
	 * (#2008), worked out the way the admin transfer list works it out. It is
	 * read over the tree the caller may book, never the whole one.
	 *
	 * @param array<int, object> $audiences Audience objects with optional children.
	 * @phpstan-param list<AudienceRow> $audiences
	 * @return array<int, array<string, mixed>>
	 */
	private static function audiences_payload( array $audiences ): array {
		$reach = array();
		foreach (
			AudienceTransferList::with_member_counts(
				AudienceTransferList::flatten( $audiences ),
				AudienceReader::get_member_ids_by_audience()
			) as $node
		) {
			$reach[ $node['id'] ] = $node['members'];
		}
		return array_map(
			static fn( $audience ): array => self::audience_to_array( $audience, $reach ),
			$audiences
		);
	}

	/**
	 * Recursively convert an audience object (with children) to an array.
	 *
	 * @param object               $audience Audience object with optional children.
	 * @phpstan-param AudienceRow|\stdClass $audience A root row, or a child the row carries untyped.
	 * @param array<int, int>|null $reach    People reached, keyed by audience id; null leaves the count out.
	 * @return array<string, mixed>
	 */
	private static function audience_to_array( object $audience, ?array $reach ): array {
		$item = array(
			'id'        => $audience->id,
			'name'      => $audience->name,
			'color'     => $audience->color,
			'parent_id' => $audience->parent_id ?? null,
		);
		if ( null !== $reach ) {
			$item['members'] = $reach[ (int) $audience->id ] ?? 0;
		}
		if ( ! empty( $audience->children ) ) {
			$item['children'] = array_map(
				static fn( $child ): array => self::audience_to_array( $child, $reach ),
				$audience->children
			);
		}
		return $item;
	}

	/**
	 * The audiences the user may book: every active one for whoever may book
	 * any audience, otherwise the ones they belong to and their parents (#3199).
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_user_audiences( int $user_id ): array {
		// The rule the booking route enforces, so the dialog offers what it accepts.
		if ( AudienceBookingRules::can_book_any_audience( $user_id ) ) {
			$audiences = AudienceReader::get_hierarchical( 'active' );
		} else {
			// Regular users can only book for audiences they belong to.
			$audiences = AudienceReader::get_user_audiences( $user_id, true );
		}

		return self::audiences_payload( $audiences );
	}

	/**
	 * Enqueue frontend assets
	 *
	 * @return void
	 */
	/**
	 * Enqueue CSS only (safe for all users)
	 */
	private static function enqueue_styles(): void {
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		// Without this script `.ffc-dark-mode` never reaches this page's <html>,
		// and the palette stays frozen in the light theme (#1126).
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();

		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-audience-css' );
		// The holiday colours chosen in Scheduling settings (#2202).
		\FreeFormCertificate\Scheduling\CalendarAppearance::enqueue_colors( 'ffc-audience-css' );
	}

	/**
	 * Enqueue JavaScript assets and localize script
	 *
	 * @param array<int, object> $schedules Array of schedule objects.
	 * @phpstan-param list<ScheduleRow> $schedules
	 * @return void
	 */
	private static function enqueue_assets( array $schedules = array() ): void {
		// CSS (in case enqueue_styles wasn't called yet).
		self::enqueue_styles();

		// JavaScript.
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-audience' );

		// Calendar modules split out of the former monolith. Each depends on
		// 'ffc-audience' (the shared core that owns window.FFC.Audience and the
		// normalized ffcAudience config) and extends the namespace.
		foreach (
			array(
				'ffc-audience-calendar',
				'ffc-audience-bookings',
				'ffc-audience-booking-form',
			) as $ffc_audience_module
		) {
			wp_enqueue_script(
				$ffc_audience_module,
				FFC_PLUGIN_URL . "assets/js/{$ffc_audience_module}{$s}.js",
				array( 'jquery', 'ffc-core', 'ffc-audience' ),
				FFC_VERSION,
				true
			);
		}

		// Dynamic fragments: refresh the wp_rest + ffc_search_users nonces
		// localised on `ffcAudience` so cached (per-user) pages don't keep
		// serving the nonce of whoever the cache entry was generated for.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-dynamic-fragments' );

		// Resolve custom booking labels from schedule config (first non-empty
		// wins), else the name set in Calendar Colors and Labels (#2221).
		$booking_singular = \FreeFormCertificate\Scheduling\CalendarAppearance::cell( \FreeFormCertificate\Scheduling\CalendarAppearance::BOOKING_SINGULAR );
		$booking_plural   = \FreeFormCertificate\Scheduling\CalendarAppearance::cell( \FreeFormCertificate\Scheduling\CalendarAppearance::BOOKING_PLURAL );
		foreach ( $schedules as $sch ) {
			if ( ! empty( $sch->booking_label_singular ) ) {
				$booking_singular = $sch->booking_label_singular;
			}
			if ( ! empty( $sch->booking_label_plural ) ) {
				$booking_plural = $sch->booking_label_plural;
			}
			if ( ! empty( $sch->booking_label_singular ) || ! empty( $sch->booking_label_plural ) ) {
				break;
			}
		}

		// Localize script.
		wp_localize_script(
			'ffc-audience',
			'ffcAudience',
			array(
				'ajaxUrl'                => admin_url( 'admin-ajax.php' ),
				'restUrl'                => rest_url( 'ffc/v1/audience/' ),
				'nonce'                  => wp_create_nonce( 'wp_rest' ),
				'searchUsersNonce'       => wp_create_nonce( 'ffc_search_users' ),
				'locale'                 => get_locale(),
				'firstDayOfWeek'         => (int) get_option( 'start_of_week', 0 ),
				'multipleAudiencesColor' => get_option( 'ffc_aud_multiple_audiences_color', '' ),
				'seriesMaxWeeks'         => AudienceBookingRules::SERIES_MAX_WEEKS,
				'cancelReasonMin'        => AudienceBookingRules::CANCEL_REASON_MIN,
				'strings'                => array_merge(
					// The state names (#2215): the calendar's own (#2223), else the general ones, else the translated default.
					\FreeFormCertificate\Scheduling\CalendarAppearance::strings( self::names_override( $schedules ) ),
					array(
						'loading'                => __( 'Loading...', 'ffcertificate' ),
						'error'                  => __( 'An error occurred. Please try again.', 'ffcertificate' ),
						'noBookings'             => __( 'No bookings for this day.', 'ffcertificate' ),
						'noActiveBookings'       => __( 'No active bookings for this day.', 'ffcertificate' ),
						'bookingCreated'         => __( 'Booking created successfully!', 'ffcertificate' ),
						// An event in several spaces (#3348).
						'spacesNoticeTitle'      => __( 'One event in several spaces', 'ffcertificate' ),
						/* translators: %d: how many spaces the event takes. */
						'spacesNoticeCount'      => __( 'This creates one booking in each of the %d spaces, tied together as one event; a weekly event creates one per space and date.', 'ffcertificate' ),
						'spacesNoticeUse'        => __( 'Use it only when the event happens at the same time in different places.', 'ffcertificate' ),
						'spacesNoticeAttendance' => __( 'Each space keeps its own attendance list, check-in code and terminal.', 'ffcertificate' ),
						'spacesNoticeEvent'      => __( 'Every space keeps its own check-in code and terminal, and all of them count in one attendance list for the event.', 'ffcertificate' ),
						/* translators: %d: how many spaces the event takes. */
						'eventInSpaces'          => __( 'Event in %d spaces', 'ffcertificate' ),
						/* translators: %s: the event's other spaces, comma-separated. */
						'alsoIn'                 => __( 'also in %s', 'ffcertificate' ),
						'bookingCancelled'       => __( 'Booking cancelled successfully.', 'ffcertificate' ),
						'confirmCancel'          => __( 'Are you sure you want to cancel this booking?', 'ffcertificate' ),
						'cancelConfirm'          => AudienceBookingRules::cancel_strings(),
						'cancelReasonLabel'      => __( 'Cancel Reason', 'ffcertificate' ),
						'invalidTime'            => __( 'End time must be after start time.', 'ffcertificate' ),
						'fillTimeFields'         => __( 'Please fill in the time fields.', 'ffcertificate' ),
						'selectAudience'         => __( 'Please select at least one audience.', 'ffcertificate' ),
						'selectUser'             => __( 'Please select at least one user.', 'ffcertificate' ),
						'descriptionRequired'    => __( 'Description is required (15-300 characters).', 'ffcertificate' ),
						'conflictWarning'        => __( 'Warning: Conflicts detected with existing bookings.', 'ffcertificate' ),
						'audienceSameDayWarning' => __( 'Warning: The following groups already have bookings on this day:', 'ffcertificate' ),
						/* translators: %d: always 1. */
						'memberOverlapping'      => __( '%d member has overlapping bookings.', 'ffcertificate' ),
						/* translators: %d: number of members, 2 or more. */
						'membersOverlapping'     => __( '%d members have overlapping bookings.', 'ffcertificate' ),
						/* translators: %d: number of further people not named */
						'andMore'                => __( 'and %d more', 'ffcertificate' ),
						'hardConflict'           => __( 'This time slot is already booked for this environment. You cannot create a booking at this time.', 'ffcertificate' ),
						'noConflicts'            => __( 'No conflicts found. You may proceed.', 'ffcertificate' ),
						'months'                 => array(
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
						'cancel'                 => __( 'Cancel', 'ffcertificate' ),
						'cancelled'              => __( 'Cancelled', 'ffcertificate' ),
						'timeout'                => __( 'Request timed out. Please try again.', 'ffcertificate' ),
						'checkConflicts'         => __( 'Check Conflicts', 'ffcertificate' ),
						'booking'                => $booking_singular,
						'bookings'               => $booking_plural,
						'createBooking'          => __( 'Create Booking', 'ffcertificate' ),
						/* translators: %s: the dates of a booking range that another booking already takes. */
						'collidingDays'          => __( 'Already booked on: %s', 'ffcertificate' ),
						// The reason an override must give (#2243), asked in the warning.
						'overrideReason'         => __( 'Reason, sent to the people whose days are cancelled', 'ffcertificate' ),
						/* translators: 1: fewest characters, 2: most characters. */
						'overrideReasonHint'     => __( 'Between %1$d and %2$d characters.', 'ffcertificate' ),
						'newBooking'             => __( 'New Booking', 'ffcertificate' ),
						'environmentLabel'       => __( 'Environment', 'ffcertificate' ),
						'allEnvironments'        => __( 'All Environments', 'ffcertificate' ),
						'allDay'                 => __( 'All Day', 'ffcertificate' ),
						'events'                 => __( 'Events', 'ffcertificate' ),
						'noEvents'               => __( 'No events this month.', 'ffcertificate' ),
						// The side panel's collapsed past days and today's mark (#2728).
						'earlierDays'            => __( 'Earlier days', 'ffcertificate' ),
						'today'                  => __( 'Today', 'ffcertificate' ),
						'multipleAudiences'      => __( 'Multiple audiences', 'ffcertificate' ),
						// The "all spaces" option of the filter (#1859): "All" before
						// the calendar's own plural label.
						'all'                    => __( 'All', 'ffcertificate' ),
						/* translators: %s: environment label (plural) */
						'allOf'                  => __( 'All %s', 'ffcertificate' ),
						// Why a space cannot be booked on a date (#1859).
						'reasonClosed'           => __( 'Closed', 'ffcertificate' ),
						'reasonHoliday'          => __( 'Holiday', 'ffcertificate' ),
						'reasonOutsideHours'     => __( 'Outside hours', 'ffcertificate' ),
						'reasonPast'             => __( 'Past date', 'ffcertificate' ),
						'reasonBeyondWindow'     => __( 'Beyond the booking window', 'ffcertificate' ),
						'noOpenEnvironments'     => __( 'No space is open on this date.', 'ffcertificate' ),
						'override'               => \FreeFormCertificate\Core\OverrideWarning::strings(),
						// The booking dialog's audience picker and range hints (#2008).
						'noneSelected'           => __( 'None selected', 'ffcertificate' ),
						/* translators: %d: how many more audiences are chosen than the summary names. */
						'moreAudiences'          => __( '+%d more', 'ffcertificate' ),
						/* translators: %s: audience name. */
						'removeAudience'         => __( 'Remove %s', 'ffcertificate' ),
						'onePerson'              => __( '1 person', 'ffcertificate' ),
						/* translators: %d: number of people an audience reaches (more than one). */
						'people'                 => __( '%d people', 'ffcertificate' ),
						/* translators: 1: start time, 2: end time. */
						'hintDaily'              => __( '%1$s–%2$s on each day', 'ffcertificate' ),
						/* translators: 1: start time, 2: first day, 3: end time, 4: last day. */
						'hintSpan'               => __( 'From %1$s on %2$s to %3$s on %4$s', 'ffcertificate' ),
						'endDateRequired'        => __( 'Choose the last day.', 'ffcertificate' ),
						'endDateInvalid'         => __( 'The last day must come after the first.', 'ffcertificate' ),
						// A weekly series (#2243).
						/* translators: 1: the first date, 2: the last day the series may reach. */
						'weeklyUntil'            => __( '%1$s, every week until %2$s', 'ffcertificate' ),
						'wholeDayNote'           => __( 'This calendar books the whole day, from the space\'s opening to its closing.', 'ffcertificate' ),
						'wholeDaysNote'          => __( 'This calendar books whole days: each day takes the space\'s opening hours.', 'ffcertificate' ),
						/* translators: 1: dates that can be booked, 2: dates in the series. */
						'seriesBookable'         => __( '%1$d of %2$d dates can be booked.', 'ffcertificate' ),
						'seriesSkipped'          => __( 'These dates will be left out:', 'ffcertificate' ),
						'repeatUntilRequired'    => __( 'Choose until when the booking repeats.', 'ffcertificate' ),
						'repeatUntilInvalid'     => __( 'Repeat until must be at least a week after the first date.', 'ffcertificate' ),
						/* translators: %d: the most weeks a series may repeat. */
						'repeatUntilTooLong'     => __( 'A weekly series can repeat for at most %d weeks.', 'ffcertificate' ),
						// Editing a booking (#2243).
						'edit'                   => __( 'Edit', 'ffcertificate' ),
						'saveChanges'            => __( 'Save changes', 'ffcertificate' ),
						'bookingChanged'         => __( 'Booking changed. Its participants will be told.', 'ffcertificate' ),
						'editMoveNote'           => __( 'Change the date, hours, space or description. Who the booking is for stays as booked; the participants receive one e-mail with the change.', 'ffcertificate' ),
						'editStartedNote'        => __( 'This booking has started: only its description can change.', 'ffcertificate' ),
						// The certificate line (#3357).
						/* translators: %s: signer names */
						'certificateSignedBy'    => __( 'Signed by %s', 'ffcertificate' ),
						'certificateNoSigner'    => __( 'The calendar\'s signers', 'ffcertificate' ),
						/* translators: %d: days */
						'certificateEvaluation'  => __( 'Evaluation required, %d days to answer', 'ffcertificate' ),
						'certificateFromProfile' => __( 'Issued from the profile of those who attended', 'ffcertificate' ),
						/* translators: %s: certificate template title */
						'certificateTemplate'    => __( 'Template %s', 'ffcertificate' ),
					)
				),
			)
		);
	}
}
