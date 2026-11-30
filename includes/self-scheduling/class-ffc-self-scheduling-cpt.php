<?php
/**
 * Self-Scheduling CPT
 *
 * Manages the Custom Post Type for calendars.
 * Creates independent menu structure as per requirements:
 * - FFC Calendars (parent menu, independent from FFC Forms)
 *   - All Calendars
 *   - Add New
 *   - Appointments
 *
 * @package FreeFormCertificate\SelfScheduling
 * @since 4.1.0
 * @version 4.1.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Scheduling\CalendarSessions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Self Scheduling C P T.
 */
class SelfSchedulingCPT {

	use \FreeFormCertificate\Core\EmailHelperTrait;

	/**
	 * Calendar repository instance
	 *
	 * @var \FreeFormCertificate\Repositories\CalendarRepository|null
	 */
	private $calendar_repository;

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_calendar_cpt' ) );
		add_filter( 'post_row_actions', array( $this, 'add_duplicate_link' ), 10, 2 );
		add_action( 'admin_action_ffc_duplicate_calendar', array( $this, 'handle_calendar_duplication' ) );

		// Hook into post save to create/update calendar record in database.
		add_action( 'save_post_ffc_self_scheduling', array( $this, 'sync_calendar_data' ), 10, 3 );

		// Hook into post delete to clean up calendar records.
		add_action( 'before_delete_post', array( $this, 'cleanup_calendar_data' ), 10, 2 );
	}

	/**
	 * Initialize repository.
	 *
	 * @return void
	 */
	private function init_repository(): void {
		if ( ! $this->calendar_repository ) {
			$this->calendar_repository = new \FreeFormCertificate\Repositories\CalendarRepository();
		}
	}

	/**
	 * Get the calendar repository, lazy-initializing if needed.
	 *
	 * @return \FreeFormCertificate\Repositories\CalendarRepository
	 */
	private function calendar_repo(): \FreeFormCertificate\Repositories\CalendarRepository {
		$this->init_repository();
		return $this->calendar_repository ?? new \FreeFormCertificate\Repositories\CalendarRepository();
	}

	/**
	 * Register 'ffc_self_scheduling' Custom Post Type
	 *
	 * Creates independent menu structure below FFC Forms menu.
	 *
	 * @return void
	 */
	public function register_calendar_cpt(): void {
		$labels = array(
			'name'               => _x( 'Personal Calendars', 'Post Type General Name', 'ffcertificate' ),
			'singular_name'      => _x( 'Personal Calendar', 'Post Type Singular Name', 'ffcertificate' ),
			'menu_name'          => __( 'Personal Calendars', 'ffcertificate' ),
			'name_admin_bar'     => __( 'Personal Calendar', 'ffcertificate' ),
			'add_new'            => __( 'New Personal Calendar', 'ffcertificate' ),
			'add_new_item'       => __( 'Add New Personal Calendar', 'ffcertificate' ),
			'new_item'           => __( 'New Personal Calendar', 'ffcertificate' ),
			'edit_item'          => __( 'Edit Personal Calendar', 'ffcertificate' ),
			'view_item'          => __( 'View Personal Calendar', 'ffcertificate' ),
			'all_items'          => __( 'Personal Calendars', 'ffcertificate' ),
			'search_items'       => __( 'Search Personal Calendars', 'ffcertificate' ),
			'not_found'          => __( 'No personal calendars found.', 'ffcertificate' ),
			'not_found_in_trash' => __( 'No personal calendars found in Trash.', 'ffcertificate' ),
		);

		$args = array(
			'labels'          => $labels,
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => 'ffc-scheduling', // Unified Scheduling menu.
			'query_var'       => true,
			// Custom capability_type + map_meta_cap so calendar management is
			// gated by the FFC `ffc_manage_calendars` cap instead of native
			// post caps (a plain WP Editor holds `edit_others_posts`). This
			// governs the calendar STRUCTURE + options — distinct from
			// `ffc_manage_appointments`, which governs the bookings made
			// against a calendar. See issue #739.
			//
			// #739 §3.2 read-only viewer: the list/read primitives map to the
			// `ffc_view_calendars` cap so a viewer sees the calendars list
			// read-only; every write primitive stays on `ffc_manage_calendars`.
			// The shared CptCapPolicy map_meta_cap gate (registered in the
			// orchestrator) forces the per-post write meta-caps back to
			// `ffc_manage_calendars`, so viewing never implies editing.
			'capability_type' => 'ffc_calendar',
			'map_meta_cap'    => true,
			// NOTE: only the *primitive* caps are mapped here — the per-post
			// meta caps `read_post` / `edit_post` / `delete_post` are
			// deliberately omitted. Mapping them to `ffc_view_calendars` /
			// `ffc_manage_calendars` would register those strings as meta-cap
			// aliases in WordPress's global `$post_type_meta_caps`, so a plain
			// `current_user_can( 'ffc_view_calendars' )` (the admin-menu check)
			// would be rerouted through `map_meta_cap()` to `read_post` and,
			// without a post ID, collapse to `do_not_allow` — hiding the
			// calendar menus (the #739 regression). Per-post edit/delete stays
			// gated by {@see \FreeFormCertificate\Admin\CptCapPolicy}.
			'capabilities'    => array(
				// Read-only viewer tier (list visibility + read).
				'edit_posts'             => 'ffc_view_calendars',
				'edit_others_posts'      => 'ffc_view_calendars',
				'read_private_posts'     => 'ffc_view_calendars',
				// Write tier (primitives only; per-post writes via CptCapPolicy).
				'delete_posts'           => 'ffc_manage_calendars',
				'delete_others_posts'    => 'ffc_manage_calendars',
				'publish_posts'          => 'ffc_manage_calendars',
				'create_posts'           => 'ffc_manage_calendars',
				'edit_published_posts'   => 'ffc_manage_calendars',
				'delete_published_posts' => 'ffc_manage_calendars',
			),
			'has_archive'     => false,
			'hierarchical'    => false,
			'supports'        => array( 'title' ),
			'rewrite'         => array( 'slug' => 'ffc-calendar' ),
		);

		register_post_type( 'ffc_self_scheduling', $args );
	}

	/**
	 * Add duplicate link to calendar row actions
	 *
	 * @param array<string, mixed> $actions Actions.
	 * @param object               $post Post object.
	 * @phpstan-param \WP_Post $post
	 * @return array<string, string>
	 */
	public function add_duplicate_link( array $actions, object $post ): array {
		if ( 'ffc_self_scheduling' !== $post->post_type ) {
			return $actions;
		}

		$actions = $this->confirm_permanent_delete( $actions, $post );

		// Duplicating creates a calendar, so it takes the post type's write
		// cap — the same one handle_calendar_duplication() checks (#1769).
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_calendars' ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			admin_url( 'admin.php?action=ffc_duplicate_calendar&post=' . $post->ID ),
			'ffc_duplicate_calendar_nonce'
		);

		$actions['duplicate'] = '<a href="' . esc_url( $url ) . '" title="' . esc_attr__( 'Duplicate this calendar', 'ffcertificate' ) . '">' . esc_html__( 'Duplicate', 'ffcertificate' ) . '</a>';

		return $actions;
	}

	/**
	 * Ask before a permanent delete that cancels appointments (#2244).
	 *
	 * Deleting a trashed calendar cancels its open appointments and e-mails
	 * each person, so the "Delete Permanently" link says how many first. The
	 * shared `[data-confirm]` handler in `ffc-core.js` (enqueued on this list
	 * by `SelfSchedulingAdmin`) asks the question; no inline script.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param object                $post    Calendar post.
	 * @phpstan-param \WP_Post $post
	 * @return array<string, string>
	 */
	private function confirm_permanent_delete( array $actions, object $post ): array {
		if ( empty( $actions['delete'] ) || 'trash' !== $post->post_status ) {
			return $actions;
		}

		$this->init_repository();
		$calendar = $this->calendar_repo()->findByPostId( (int) $post->ID );
		if ( ! $calendar ) {
			return $actions;
		}

		$open = count(
			( new \FreeFormCertificate\Repositories\AppointmentRepository() )->findByCalendarAfterWithStatus(
				(int) $calendar['id'],
				current_time( 'Y-m-d' ),
				AppointmentHandler::CANCELLABLE_STATUSES
			)
		);
		if ( 0 === $open ) {
			return $actions;
		}

		$question = sprintf(
			/* translators: %d: number of open appointments */
			_n(
				'Deleting this calendar cancels %d open appointment (pending, confirmed or waitlisted) and e-mails the person. Delete it permanently?',
				'Deleting this calendar cancels %d open appointments (pending, confirmed or waitlisted) and e-mails each person. Delete it permanently?',
				$open,
				'ffcertificate'
			),
			$open
		);

		$actions['delete'] = (string) preg_replace( '/^<a /', '<a data-confirm="' . esc_attr( $question ) . '" ', $actions['delete'], 1 );

		return $actions;
	}

	/**
	 * Handle calendar duplication
	 *
	 * @return void
	 */
	public function handle_calendar_duplication(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_calendars' ) ) {
			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Unauthorized calendar duplication attempt',
				array(
					'user_id' => get_current_user_id(),
					'ip'      => \FreeFormCertificate\Core\RequestInput::get_user_ip(),
				)
			);
			wp_die( esc_html__( 'You do not have permission to duplicate this calendar.', 'ffcertificate' ) );
		}

		$post_id = RequestInput::get_get_int( 'post' );

		check_admin_referer( 'ffc_duplicate_calendar_nonce' );

		$post = get_post( $post_id );

		if ( ! $post || 'ffc_self_scheduling' !== $post->post_type ) {
			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Invalid calendar duplication request',
				array(
					'post_id' => $post_id,
					'user_id' => get_current_user_id(),
				)
			);
			wp_die( esc_html__( 'Invalid calendar.', 'ffcertificate' ) );
		}

		$original_title = $post->post_title;
		/* translators: %s: original calendar title */
		$new_title = sprintf( __( '%s (Copy)', 'ffcertificate' ), $original_title );

		// Create new post.
		$new_post_args = array(
			'post_title'  => $new_title,
			'post_status' => 'draft',
			'post_type'   => $post->post_type,
			'post_author' => get_current_user_id(),
		);

		$new_post_id = wp_insert_post( $new_post_args, true );

		if ( is_wp_error( $new_post_id ) ) {
			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Calendar duplication failed',
				array(
					'error'            => $new_post_id->get_error_message(),
					'original_post_id' => $post_id,
				)
			);
			wp_die( esc_html( $new_post_id->get_error_message() ) );
		}

		// Copy all calendar metadata.
		$config        = get_post_meta( $post_id, '_ffc_self_scheduling_config', true );
		$working_hours = get_post_meta( $post_id, '_ffc_self_scheduling_working_hours', true );
		$email_config  = get_post_meta( $post_id, '_ffc_self_scheduling_email_config', true );
		$names         = get_post_meta( $post_id, \FreeFormCertificate\Scheduling\CalendarAppearance::NAMES_META, true );

		$metadata_copied = array();

		if ( $config ) {
			update_post_meta( $new_post_id, '_ffc_self_scheduling_config', $config );
			$metadata_copied[] = 'config';
		}

		if ( $working_hours ) {
			update_post_meta( $new_post_id, '_ffc_self_scheduling_working_hours', $working_hours );
			$metadata_copied[] = 'working_hours';
		}

		if ( $email_config ) {
			update_post_meta( $new_post_id, '_ffc_self_scheduling_email_config', $email_config );
			$metadata_copied[] = 'email_config';
		}

		// The calendar's own names travel with it (#2223); `wp_slash()`
		// offsets the unslash `update_post_meta()` applies.
		if ( is_array( $names ) && ! empty( $names ) ) {
			update_post_meta( $new_post_id, \FreeFormCertificate\Scheduling\CalendarAppearance::NAMES_META, wp_slash( $names ) );
			$metadata_copied[] = 'names';
		}

		// Custom blocks (#1770). A block is a definition only (date, window,
		// capacity, label); its occupancy is counted from the appointments
		// table, so there is no booking-derived state to reset: the copy has no
		// appointments, so every block starts empty. `decode()` normalises a
		// legacy JSON string to the array the save handler writes, and
		// `wp_slash()` offsets the unslash `update_post_meta()` applies, so a
		// backslash in a label survives the copy.
		$stored_slots = get_post_meta( $post_id, '_ffc_self_scheduling_custom_slots', true );
		$custom_slots = CustomSlots::decode( is_array( $stored_slots ) || is_string( $stored_slots ) ? $stored_slots : null );
		if ( ! empty( $custom_slots ) ) {
			update_post_meta( $new_post_id, '_ffc_self_scheduling_custom_slots', wp_slash( $custom_slots ) );
			$metadata_copied[] = 'custom_slots';
		}

		// The sessions travel without the deleted ones (#2405): the copy has
		// no appointment that could still name one.
		$sessions = CalendarSessions::active( CalendarSessions::decode( get_post_meta( $post_id, CalendarSessions::META, true ) ) );
		if ( array() !== $sessions ) {
			update_post_meta( $new_post_id, CalendarSessions::META, wp_slash( $sessions ) );
			$metadata_copied[] = 'sessions';
		}

		// The calendar's own word for a session (#2413).
		foreach ( array( CalendarSessions::LABEL_META, CalendarSessions::LABEL_PLURAL_META ) as $label_key ) {
			$label = get_post_meta( $post_id, $label_key, true );
			if ( is_string( $label ) && '' !== $label ) {
				update_post_meta( $new_post_id, $label_key, wp_slash( $label ) );
				$metadata_copied[] = $label_key;
			}
		}

		\FreeFormCertificate\Core\Debug::log_self_scheduling(
			'Calendar duplicated successfully',
			array(
				'original_post_id' => $post_id,
				'new_post_id'      => $new_post_id,
				'metadata_copied'  => $metadata_copied,
				'user_id'          => get_current_user_id(),
			)
		);

		wp_safe_redirect( admin_url( 'edit.php?post_type=ffc_self_scheduling' ) );
		exit;
	}

	/**
	 * Sync calendar data to database table
	 *
	 * When a calendar post is saved, update the calendar record in wp_ffc_self_scheduling_calendars table.
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post Post object.
	 * @param bool   $update Update.
	 * @return void
	 */
	/**
	 * Sync calendar metadata to the database row.
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post    Post object.
	 * @phpstan-param \WP_Post $post
	 * @param bool   $update  Whether this is an update.
	 * @return void
	 */
	public function sync_calendar_data( int $post_id, object $post, bool $update ): void {
		// Skip autosaves and revisions.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Only sync published calendars.
		if ( 'publish' !== $post->post_status ) {
			return;
		}

		$this->init_repository();

		// Check if calendar record exists.
		$existing = $this->calendar_repo()->findByPostId( $post_id );

		// Get metadata.
		$config        = get_post_meta( $post_id, '_ffc_self_scheduling_config', true );
		$working_hours = get_post_meta( $post_id, '_ffc_self_scheduling_working_hours', true );
		$custom_slots  = get_post_meta( $post_id, '_ffc_self_scheduling_custom_slots', true );
		$email_config  = get_post_meta( $post_id, '_ffc_self_scheduling_email_config', true );

		// Parse config into database fields.
		$data                  = $this->parse_calendar_config( $config );
		$data['title']         = $post->post_title;
		$data['post_id']       = $post_id;
		$data['working_hours'] = is_array( $working_hours ) ? wp_json_encode( $working_hours ) : $working_hours;
		$data['custom_slots']  = is_array( $custom_slots ) ? wp_json_encode( $custom_slots ) : $custom_slots;
		// The sessions (#2405), deleted ones included: appointments keep their names.
		$data['sessions'] = wp_json_encode( CalendarSessions::decode( get_post_meta( $post_id, CalendarSessions::META, true ) ) );
		// The calendar's own word for a session (#2413); '' keeps the default.
		$data                 = array_merge( $data, CalendarSessions::labels_of_post( $post_id ) );
		$data['email_config'] = is_array( $email_config ) ? wp_json_encode( $email_config ) : $email_config;
		$data['updated_at']   = current_time( 'mysql' );
		$data['updated_by']   = get_current_user_id();

		if ( $existing ) {
			// Update existing record.
			$this->calendar_repo()->update( (int) $existing['id'], $data );
		} else {
			// Create new record.
			$data['created_at'] = current_time( 'mysql' );
			$data['created_by'] = get_current_user_id();
			$this->calendar_repo()->createFromPost( $post_id, $data );
		}
	}

	/**
	 * Parse calendar config into database fields
	 *
	 * @param mixed $config Configuration.
	 * @return array<string, mixed>
	 */
	private function parse_calendar_config( $config ): array {
		if ( is_string( $config ) ) {
			$config = json_decode( $config, true );
		}

		if ( ! is_array( $config ) ) {
			$config = array();
		}

		return array(
			'description'                       => $config['description'] ?? '',
			'slot_duration'                     => $config['slot_duration'] ?? 30,
			'slot_interval'                     => $config['slot_interval'] ?? 0,
			'slots_per_day'                     => $config['slots_per_day'] ?? 0,
			'advance_booking_min'               => $config['advance_booking_min'] ?? 0,
			'advance_booking_max'               => $config['advance_booking_max'] ?? 30,
			'allow_cancellation'                => $config['allow_cancellation'] ?? 1,
			'cancellation_min_hours'            => $config['cancellation_min_hours'] ?? 24,
			'minimum_interval_between_bookings' => $config['minimum_interval_between_bookings'] ?? 24,
			'requires_approval'                 => $config['requires_approval'] ?? 0,
			'max_appointments_per_slot'         => $config['max_appointments_per_slot'] ?? 1,
			'waitlist_enabled'                  => $config['waitlist_enabled'] ?? 0,
			'waitlist_capacity'                 => $config['waitlist_capacity'] ?? 0,
			'max_blocks_per_user'               => $config['max_blocks_per_user'] ?? 0,
			'visibility'                        => $config['visibility'] ?? 'public',
			'scheduling_visibility'             => $config['scheduling_visibility'] ?? 'public',
			'restrict_viewing_to_hours'         => $config['restrict_viewing_to_hours'] ?? 0,
			'restrict_booking_to_hours'         => $config['restrict_booking_to_hours'] ?? 0,
			'show_event_list'                   => empty( $config['show_event_list'] ) ? 0 : 1,
			'event_list_position'               => 'below' === ( $config['event_list_position'] ?? 'side' ) ? 'below' : 'side',
			'schedule_type'                     => ( 'custom' === ( $config['schedule_type'] ?? 'regular' ) ) ? 'custom' : 'regular',
			'status'                            => $config['status'] ?? 'active',
		);
	}

	/**
	 * Cleanup calendar data when post is deleted
	 *
	 * Deletes the calendar record and optionally cancels all future appointments.
	 * The cancellation behavior can be controlled via the
	 * 'ffc_self_scheduling_cancel_appointments_on_delete' filter.
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post    Post object.
	 * @phpstan-param \WP_Post $post
	 * @return void
	 */
	public function cleanup_calendar_data( int $post_id, object $post ): void {
		if ( 'ffc_self_scheduling' !== $post->post_type ) {
			return;
		}

		$this->init_repository();

		// Find calendar record.
		$calendar = $this->calendar_repo()->findByPostId( $post_id );

		if ( $calendar ) {
			$calendar_id    = (int) $calendar['id'];
			$calendar_title = $calendar['title'];

			// Check if we should cancel future appointments.
			// By default, cancel future appointments to prevent orphaned bookings.
			// This can be disabled via filter: add_filter('ffc_self_scheduling_cancel_appointments_on_delete', '__return_false');.
			$cancel_appointments = apply_filters( 'ffc_self_scheduling_cancel_appointments_on_delete', true, $calendar_id, $post_id );

			$cancelled_count = 0;

			if ( $cancel_appointments ) {
				$cancelled_count = $this->cancel_future_appointments( $calendar_id, $calendar_title );
			}

			// Delete calendar record.
			$this->calendar_repo()->delete( $calendar_id );

			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Calendar data cleaned up',
				array(
					'post_id'                => $post_id,
					'calendar_id'            => $calendar_id,
					'calendar_title'         => $calendar_title,
					'cancelled_appointments' => $cancelled_count,
					'user_id'                => get_current_user_id(),
				)
			);
		}
	}

	/**
	 * Cancel all future appointments for a calendar
	 *
	 * Cancels every pending, confirmed and waitlisted appointment dated today
	 * or later, and e-mails each person (#2244: waitlisted people were left
	 * queued for a calendar that no longer existed, and told nothing). Each
	 * cancel writes only over the status read, so a row another request
	 * moved meanwhile is neither cancelled twice nor e-mailed twice.
	 *
	 * @param int    $calendar_id Calendar ID.
	 * @param string $calendar_title Calendar title for notification.
	 * @return int Number of appointments cancelled
	 */
	private function cancel_future_appointments( int $calendar_id, string $calendar_title ): int {
		$today            = current_time( 'Y-m-d' );
		$appointment_repo = new \FreeFormCertificate\Repositories\AppointmentRepository();

		$future_appointments = $appointment_repo->findByCalendarAfterWithStatus( $calendar_id, $today, AppointmentHandler::CANCELLABLE_STATUSES );

		if ( empty( $future_appointments ) ) {
			return 0;
		}

		$cancelled_count = 0;

		foreach ( $future_appointments as $appointment ) {
			// Cancel the appointment.
			$result = $appointment_repo->cancelFrom(
				(int) $appointment['id'],
				(string) $appointment['status'],
				get_current_user_id(),
				/* translators: %s: calendar title */
				sprintf( __( 'Calendar "%s" was deleted', 'ffcertificate' ), $calendar_title )
			);

			if ( $result ) {
				++$cancelled_count;

				// Send cancellation email notification.
				$this->send_calendar_deletion_notification( $appointment, $calendar_title );
			}
		}

		return $cancelled_count;
	}

	/**
	 * Send email notification about appointment cancellation due to calendar deletion
	 *
	 * @param array<string, mixed> $appointment Appointment data.
	 * @param string               $calendar_title Calendar title.
	 * @return void
	 */
	private function send_calendar_deletion_notification( array $appointment, string $calendar_title ): void {
		// Check if we should send notifications.
		// Can be disabled via filter: add_filter('ffc_self_scheduling_send_deletion_notification', '__return_false');.
		$send_notification = apply_filters( 'ffc_self_scheduling_send_deletion_notification', true, $appointment );

		if ( ! $send_notification ) {
			return;
		}

		// Get recipient email (encrypted → plain fallback).
		$email = \FreeFormCertificate\Core\Encryption::decrypt_field( $appointment, 'email' );

		if ( empty( $email ) || ! is_email( $email ) ) {
			return;
		}

		$date_formatted = \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $appointment['appointment_date'] );
		$time_formatted = \FreeFormCertificate\Core\DateFormatter::format_wallclock_time( $appointment['start_time'] );

		// Subject + body: the effective global (hub override → shipped file default,
		// #965), resolved through the one token map. Subject token is plain text (a
		// mail header); body scalars are esc_html'd at substitution.
		$subject = \FreeFormCertificate\Core\TokenResolver::resolve(
			\FreeFormCertificate\Core\EmailTemplates::effective_body( 'calendar-deleted-cancellation', 'subject' ),
			array( '{{calendar_title}}' => $calendar_title )
		);
		$content = \FreeFormCertificate\Core\TokenResolver::resolve(
			\FreeFormCertificate\Core\EmailTemplates::effective_body( 'calendar-deleted-cancellation', 'body' ),
			array(
				'{{calendar_title}}'   => esc_html( $calendar_title ),
				'{{appointment_date}}' => esc_html( $date_formatted ),
				'{{appointment_time}}' => esc_html( $time_formatted ),
			)
		);

		// Email body → shared configurable chrome (#662), like every other email.
		$body = self::ffc_email_document( $content, array( 'recipient' => $email ) );

		// Send email.
		self::ffc_send_mail( $email, $subject, $body, array(), \FreeFormCertificate\Core\EmailSource::SCHEDULING );

		// Log notification.
		if ( class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Calendar deletion notification sent',
				array(
					'appointment_id' => $appointment['id'],
					'email'          => $email,
					'calendar_title' => $calendar_title,
				)
			);
		}
	}
}
