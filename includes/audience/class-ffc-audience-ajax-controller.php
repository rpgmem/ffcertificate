<?php
/**
 * AudienceAjaxController
 *
 * The admin-ajax endpoints for the audience booking system (bookings,
 * conflicts, user search, per-user permissions, and the custom-fields
 * editor). Split out of {@see AudienceLoader} in the
 * frontend-audit Item 3 fragmentation so the loader handles bootstrap/hooks/
 * enqueue while this controller owns the request handlers. Pure code
 * movement — no behavior change. Uses the shared AjaxTrait for nonce,
 * permission, $_POST and exception helpers.
 *
 * @package FreeFormCertificate\Audience
 * @since 4.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audience admin-ajax controller.
 */
final class AudienceAjaxController {

	use \FreeFormCertificate\Core\AjaxTrait;

	/**
	 * Register the wp_ajax_* hooks for the audience admin AJAX endpoints.
	 *
	 * @return void
	 */
	public function register(): void {
		// AJAX handlers.
		add_action( 'wp_ajax_ffc_audience_cancel_booking', array( $this, 'ajax_cancel_booking' ) );
		add_action( 'wp_ajax_ffc_audience_cancel_bookings', array( $this, 'ajax_cancel_bookings' ) );
		add_action( 'wp_ajax_ffc_audience_get_booking', array( $this, 'ajax_get_booking' ) );
		add_action( 'wp_ajax_ffc_search_users', array( $this, 'ajax_search_users' ) );
		add_action( 'wp_ajax_ffc_audience_get_environments', array( $this, 'ajax_get_environments' ) );
		add_action( 'wp_ajax_ffc_audience_add_user_permission', array( $this, 'ajax_add_user_permission' ) );
		add_action( 'wp_ajax_ffc_audience_update_user_permission', array( $this, 'ajax_update_user_permission' ) );
		add_action( 'wp_ajax_ffc_audience_remove_user_permission', array( $this, 'ajax_remove_user_permission' ) );

		// Custom fields AJAX.
		add_action( 'wp_ajax_ffc_save_custom_fields', array( $this, 'ajax_save_custom_fields' ) );
		add_action( 'wp_ajax_ffc_delete_custom_field', array( $this, 'ajax_delete_custom_field' ) );
		add_action( 'wp_ajax_ffc_custom_field_inheritance', array( $this, 'ajax_custom_field_inheritance' ) );
		add_action( 'wp_ajax_ffc_replicate_field_options', array( $this, 'ajax_replicate_field_options' ) );
	}

	/**
	 * AJAX: Cancel booking
	 *
	 * @return void
	 */
	public function ajax_cancel_booking(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$booking_id = $this->get_post_int( 'booking_id' );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via verify_ajax_nonce() above.
			$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

			if ( ! $booking_id ) {
				wp_send_json_error( array( 'message' => __( 'Invalid booking ID.', 'ffcertificate' ) ) );
			}

			$booking = AudienceBookingReader::get_by_id( $booking_id );
			if ( ! $booking ) {
				wp_send_json_error( array( 'message' => __( 'Booking not found.', 'ffcertificate' ) ) );
			}

			if ( 'cancelled' === $booking->status ) {
				wp_send_json_error( array( 'message' => __( 'Booking is already cancelled.', 'ffcertificate' ) ) );
			}

			// A date of a weekly series may take every later date with it,
			// told in one e-mail (#2243).
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via verify_ajax_nonce() above.
			$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via verify_ajax_nonce() above.
			$spaces    = isset( $_POST['spaces'] ) ? sanitize_key( wp_unslash( $_POST['spaces'] ) ) : '';
			$following = AudienceBookingSeries::SCOPE_FOLLOWING === $scope && (int) ( $booking->series_id ?? 0 ) > 0;

			// Every space of an event goes at once, told in one e-mail (#3348).
			if ( AudienceBookingGroup::wants_all( $booking, $spaces ) ) {
				$cancelled = AudienceBookingGroup::cancel( $booking, $reason, $following );
				if ( array() === $cancelled ) {
					wp_send_json_error( array( 'message' => __( 'Booking is already cancelled.', 'ffcertificate' ) ) );
				}
				wp_send_json_success(
					array(
						'cancelled' => $cancelled,
						'message'   => sprintf(
							/* translators: %d: how many bookings of the event were cancelled, across its spaces. */
							_n( '%d booking of the event cancelled.', '%d bookings of the event cancelled.', count( $cancelled ), 'ffcertificate' ),
							count( $cancelled )
						),
					)
				);
			}
			if ( AudienceBookingGroup::holds_the_list( $booking ) ) {
				wp_send_json_error( array( 'message' => AudienceBookingGroup::holds_the_list_message() ) );
			}

			if ( $following ) {
				$cancelled = AudienceBookingSeries::cancel_following( $booking, $reason );
				if ( array() === $cancelled ) {
					wp_send_json_error( array( 'message' => __( 'Booking is already cancelled.', 'ffcertificate' ) ) );
				}
				wp_send_json_success(
					array(
						'cancelled' => $cancelled,
						'message'   => sprintf(
							/* translators: %d: how many dates of the series were cancelled. */
							_n( '%d date of the series cancelled.', '%d dates of the series cancelled.', count( $cancelled ), 'ffcertificate' ),
							count( $cancelled )
						),
					)
				);
			}

			// A request that lost the race to another one changes nothing (#2243).
			$result = AudienceBookingWriter::cancel( $booking_id, $reason );
			if ( ! $result && AudienceBookingReader::is_cancelled( $booking_id ) ) {
				wp_send_json_error( array( 'message' => __( 'Booking is already cancelled.', 'ffcertificate' ) ) );
			}
			if ( ! $result ) {
				wp_send_json_error( array( 'message' => __( 'Failed to cancel booking.', 'ffcertificate' ) ) );
			}

			do_action( 'ffc_audience_booking_cancelled', $booking_id, $reason );

			wp_send_json_success( array( 'message' => __( 'Booking cancelled successfully.', 'ffcertificate' ) ) );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * The most bookings one bulk cancel takes: a list page holds 50.
	 */
	private const BULK_CANCEL_LIMIT = 100;

	/**
	 * AJAX: Cancel the bookings ticked on the list, with one reason (#2243).
	 *
	 * Each goes through the same conditional cancel as a single one, so a
	 * booking cancelled meanwhile is skipped, not cancelled twice, and each
	 * one cancelled queues its participants' e-mails.
	 *
	 * @return void
	 */
	public function ajax_cancel_bookings(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$ids = array_values( array_unique( array_filter( array_map( 'intval', $this->get_post_array( 'booking_ids' ) ) ) ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via verify_ajax_nonce() above.
			$reason = isset( $_POST['reason'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) ) : '';

			if ( array() === $ids || count( $ids ) > self::BULK_CANCEL_LIMIT ) {
				wp_send_json_error( array( 'message' => __( 'Select the bookings to cancel.', 'ffcertificate' ) ) );
			}
			if ( '' === $reason ) {
				wp_send_json_error( array( 'message' => __( 'Write the reason for the cancellation.', 'ffcertificate' ) ) );
			}

			$cancelled = array();
			foreach ( $ids as $booking_id ) {
				if ( AudienceBookingWriter::cancel( $booking_id, $reason ) ) {
					$cancelled[] = $booking_id;
					do_action( 'ffc_audience_booking_cancelled', $booking_id, $reason );
				}
			}

			wp_send_json_success(
				array(
					'cancelled' => $cancelled,
					'message'   => sprintf(
						/* translators: 1: bookings cancelled, 2: bookings selected. */
						_n( '%1$d of %2$d booking cancelled.', '%1$d of %2$d bookings cancelled.', count( $ids ), 'ffcertificate' ),
						count( $cancelled ),
						count( $ids )
					),
				)
			);
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Get booking details
	 *
	 * @return void
	 */
	public function ajax_get_booking(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$booking_id = $this->get_post_int( 'booking_id' );
			if ( ! $booking_id ) {
				wp_send_json_error( array( 'message' => __( 'Invalid booking ID.', 'ffcertificate' ) ) );
			}

			$booking = AudienceBookingReader::get_by_id( $booking_id );
			if ( ! $booking ) {
				wp_send_json_error( array( 'message' => __( 'Booking not found.', 'ffcertificate' ) ) );
			}

			// Get creator name.
			$creator      = get_userdata( (int) $booking->created_by );
			$creator_name = $creator ? $creator->display_name : __( 'Unknown', 'ffcertificate' );

			// Format audiences.
			$audiences = array();
			if ( ! empty( $booking->audiences ) ) {
				foreach ( $booking->audiences as $aud ) {
					$audiences[] = array(
						'id'   => $aud->audience_id ?? $aud->id ?? 0,
						'name' => $aud->name ?? $aud->audience_name ?? '',
					);
				}
			}

			// Format users. The email is masked, with the audited Reveal
			// button for whoever may reveal it (#2243).
			$users = array();
			if ( ! empty( $booking->users ) ) {
				foreach ( $booking->users as $u ) {
					$user_data = get_userdata( (int) $u );
					if ( $user_data ) {
						$users[] = array(
							'id'         => $user_data->ID,
							'name'       => $user_data->display_name,
							'email'      => AudienceAccountEmail::for_response( (int) $user_data->ID, (string) $user_data->user_email ),
							'email_html' => AudienceAccountEmail::render( (int) $user_data->ID, (string) $user_data->user_email ),
						);
					}
				}
			}

			wp_send_json_success(
				array(
					'id'               => $booking->id,
					'booking_date'     => $booking->booking_date,
					'end_date'         => $booking->end_date ?? null,
					'time_mode'        => $booking->time_mode ?? null,
					'days'             => AudienceBookingRules::booked_days( (string) $booking->booking_date, $booking->end_date ?? null, $booking->skipped_dates ?? null ),
					// Date and hours in the plugin's format, as the REST
					// controller sends them (#2676).
					'date_label'       => AudienceBookingRules::date_label(
						(string) $booking->booking_date,
						$booking->end_date ?? null,
						static fn( string $date ): string => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $date )
					),
					'time_label'       => AudienceBookingRules::time_label(
						(string) $booking->start_time,
						(string) $booking->end_time,
						AudienceBookingRules::is_span( $booking ),
						static fn( string $time ): string => \FreeFormCertificate\Core\DateFormatter::format_wallclock_time( $time )
					),
					'start_time'       => $booking->start_time,
					'end_time'         => $booking->end_time,
					'is_all_day'       => (int) ( $booking->is_all_day ?? 0 ),
					'environment_name' => $booking->environment_name,
					'description'      => $booking->description,
					'booking_type'     => $booking->booking_type,
					'status'           => $booking->status,
					'cancel_reason'    => (string) ( $booking->cancellation_reason ?? '' ),
					'created_by'       => $creator_name,
					// UTC seconds, rendered in the site's zone and format (#2243).
					'created_at'       => \FreeFormCertificate\Core\DateFormatter::format_datetime( (int) $booking->created_at ),
					'audiences'        => $audiences,
					'users'            => $users,
				)
			);
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Search users for member selection
	 *
	 * @return void
	 */
	public function ajax_search_users(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_search_users' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$query = $this->get_post_param( 'query' );

			if ( strlen( $query ) < 2 ) {
				wp_send_json_success( array() );
			}

			// Searching by address would confirm which account holds it, so
			// only whoever may reveal emails searches that column (#2243).
			$columns = array( 'user_login', 'display_name' );
			if ( \FreeFormCertificate\Core\PiiAccessPolicy::can_reveal_any( AudienceAccountEmail::PII_CAP ) ) {
				$columns[] = 'user_email';
			}

			$users = get_users(
				array(
					'search'         => '*' . $query . '*',
					'search_columns' => $columns,
					'number'         => 20,
					'orderby'        => 'display_name',
				)
			);

			$results = array();
			foreach ( $users as $user ) {
				$results[] = array(
					'id'    => $user->ID,
					'name'  => $user->display_name,
					'email' => AudienceAccountEmail::for_response( (int) $user->ID, (string) $user->user_email ),
				);
			}

			wp_send_json_success( $results );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Get environments by schedule ID
	 *
	 * @return void
	 */
	public function ajax_get_environments(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$schedule_id = $this->get_post_int( 'schedule_id' );

			if ( $schedule_id <= 0 ) {
				wp_send_json_success( array() );
			}

			$environments = AudienceEnvironmentRepository::get_by_schedule( $schedule_id );

			$results = array();
			foreach ( $environments as $env ) {
				$results[] = array(
					'id'   => $env->id,
					'name' => $env->name,
				);
			}

			wp_send_json_success( $results );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Add user permission to a schedule
	 *
	 * @return void
	 */
	public function ajax_add_user_permission(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_schedule_permissions', '_wpnonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$schedule_id = $this->get_post_int( 'schedule_id' );
			$user_id     = $this->get_post_int( 'user_id' );

			if ( ! $schedule_id || ! $user_id ) {
				wp_send_json_error( array( 'message' => __( 'Missing required parameters.', 'ffcertificate' ) ) );
			}

			$schedule = AudienceScheduleRepository::get_by_id( $schedule_id );
			if ( ! $schedule ) {
				wp_send_json_error( array( 'message' => __( 'Calendar not found.', 'ffcertificate' ) ) );
			}

			$user = get_userdata( $user_id );
			if ( ! $user ) {
				wp_send_json_error( array( 'message' => __( 'User not found.', 'ffcertificate' ) ) );
			}

			$existing = AudienceScheduleRepository::get_user_permissions( $schedule_id, $user_id );
			if ( $existing ) {
				wp_send_json_error( array( 'message' => __( 'User already has access to this calendar.', 'ffcertificate' ) ) );
			}

			$result = AudienceScheduleRepository::set_user_permissions(
				$schedule_id,
				$user_id,
				array(
					'can_book'               => 1,
					'can_cancel_others'      => 0,
					'can_override_conflicts' => 0,
				)
			);

			if ( ! $result ) {
				wp_send_json_error( array( 'message' => __( 'Error adding user permissions.', 'ffcertificate' ) ) );
			}

			ob_start();
			AudienceAdminCalendar::render_permission_row(
				(object) array(
					'user_id'                => $user_id,
					'can_book'               => 1,
					'can_cancel_others'      => 0,
					'can_override_conflicts' => 0,
				),
				$user
			);
			$html = ob_get_clean();

			wp_send_json_success( array( 'html' => $html ) );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Update a single user permission on a schedule
	 *
	 * @return void
	 */
	public function ajax_update_user_permission(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_schedule_permissions', '_wpnonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$schedule_id = $this->get_post_int( 'schedule_id' );
			$user_id     = $this->get_post_int( 'user_id' );
			$permission  = $this->get_post_param( 'permission' );
			$value       = $this->get_post_int( 'value' );

			if ( ! $schedule_id || ! $user_id || ! $permission ) {
				wp_send_json_error( array( 'message' => __( 'Missing required parameters.', 'ffcertificate' ) ) );
			}

			$allowed_permissions = array( 'can_book', 'can_cancel_others', 'can_override_conflicts' );
			if ( ! in_array( $permission, $allowed_permissions, true ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid permission.', 'ffcertificate' ) ) );
			}

			$existing = AudienceScheduleRepository::get_user_permissions( $schedule_id, $user_id );
			if ( ! $existing ) {
				wp_send_json_error( array( 'message' => __( 'User does not have access to this calendar.', 'ffcertificate' ) ) );
			}

			$perms                = array(
				'can_book'               => (int) $existing->can_book,
				'can_cancel_others'      => (int) $existing->can_cancel_others,
				'can_override_conflicts' => (int) $existing->can_override_conflicts,
			);
			$perms[ $permission ] = $value ? 1 : 0;

			$result = AudienceScheduleRepository::set_user_permissions( $schedule_id, $user_id, $perms );

			if ( ! $result ) {
				wp_send_json_error( array( 'message' => __( 'Error updating permission.', 'ffcertificate' ) ) );
			}

			wp_send_json_success();
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Save custom fields for an audience (create/update/reorder)
	 *
	 * @since 4.11.0
	 * @return void
	 */
	public function ajax_save_custom_fields(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_permission( 'ffc_manage_custom_fields' );

			$audience_id = $this->get_post_int( 'audience_id' );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in $this->verify_ajax_nonce() above; JSON decoded and sanitized per-field below.
			$fields_json = isset( $_POST['fields'] ) ? wp_unslash( $_POST['fields'] ) : '[]';
			$fields      = json_decode( $fields_json, true );

			if ( ! is_array( $fields ) ) {
				\FreeFormCertificate\Core\Debug::log_audience(
					'json_decode failed in ajax_save_custom_fields',
					array(
						'json_error' => json_last_error_msg(),
					)
				);
				wp_send_json_error( array( 'message' => __( 'Invalid field data format.', 'ffcertificate' ) ) );
			}

			// 0 is the global list every audience inherits (#2502).
			if ( $audience_id < 0 ) {
				wp_send_json_error( array( 'message' => __( 'Invalid data.', 'ffcertificate' ) ) );
			}

			if ( $audience_id > 0 && ! AudienceReader::get_by_id( $audience_id ) ) {
				wp_send_json_error( array( 'message' => __( 'Audience not found.', 'ffcertificate' ) ) );
			}

			$saved_ids = array();
			$errors    = array();

			foreach ( $fields as $index => $field_data ) {
				$field_id = $field_data['id'] ?? null;
				$is_new   = ! $field_id || strpos( (string) $field_id, 'new_' ) === 0;

				$label = sanitize_text_field( $field_data['label'] ?? '' );
				if ( empty( $label ) ) {
					$errors[] = sprintf(
						/* translators: %d: field position */
						__( 'Field #%d: label is required.', 'ffcertificate' ),
						$index + 1
					);
					continue;
				}

				// Build field_options JSON.
				$options = array();
				if ( ! empty( $field_data['choices'] ) ) {
					$choices            = array_map( 'sanitize_text_field', $field_data['choices'] );
					$choices            = array_values(
						array_filter(
							$choices,
							function ( $c ) {
								return '' !== $c;
							}
						)
					);
					$options['choices'] = $choices;
				}
				if ( ! empty( $field_data['help_text'] ) ) {
					$options['help_text'] = sanitize_text_field( $field_data['help_text'] );
				}
				// dependent_select groups (e.g. divisao_setor division→sector map).
				if ( isset( $field_data['groups'] ) && is_array( $field_data['groups'] ) ) {
					$groups = $this->sanitize_dependent_groups( $field_data['groups'] );
					if ( ! empty( $groups ) ) {
						$options['groups'] = $groups;
					}
				}
				// acknowledgment rich-text block (display-only field). Only
				// stored when non-empty so a bulk save never wipes an existing
				// notice (mirrors the standard-field wipe guard below).
				if ( isset( $field_data['html'] ) && '' !== trim( (string) $field_data['html'] ) ) {
					$options['html'] = wp_kses_post( (string) $field_data['html'] );
				}

				// Build validation_rules JSON.
				$rules = array();
				if ( ! empty( $field_data['format'] ) ) {
					$format = sanitize_text_field( $field_data['format'] );
					if ( in_array( $format, \FreeFormCertificate\Reregistration\CustomFieldReader::VALIDATION_FORMATS, true ) ) {
						$rules['format'] = $format;
						if ( 'custom_regex' === $format ) {
							$rules['custom_regex']         = $field_data['custom_regex'] ?? '';
							$rules['custom_regex_message'] = sanitize_text_field( $field_data['custom_regex_message'] ?? '' );
						}
					}
				}

				$data = array(
					'audience_id'       => $audience_id,
					'field_label'       => $label,
					'field_key'         => sanitize_key( $field_data['key'] ?? '' ),
					'field_type'        => sanitize_text_field( $field_data['type'] ?? 'text' ),
					'field_group'       => sanitize_text_field( $field_data['group'] ?? '' ),
					'field_profile_key' => isset( $field_data['profile_key'] ) && '' !== $field_data['profile_key']
						? sanitize_key( (string) $field_data['profile_key'] )
						: null,
					'field_mask'        => isset( $field_data['mask'] ) && '' !== $field_data['mask']
						? sanitize_text_field( (string) $field_data['mask'] )
						: null,
					'is_sensitive'      => ! empty( $field_data['is_sensitive'] ) ? 1 : 0,
					'field_options'     => ! empty( $options ) ? $options : null,
					'validation_rules'  => ! empty( $rules ) ? $rules : null,
					'sort_order'        => $index,
					'is_required'       => ! empty( $field_data['is_required'] ) ? 1 : 0,
					'is_active'         => isset( $field_data['is_active'] ) ? (int) $field_data['is_active'] : 1,
				);

				// Standard fields are locked: admin can only toggle
				// active/label/group/sort/required, PLUS the field's option
				// lists (select choices / dependent_select groups). Type, key,
				// mask, profile_key, etc. stay immutable for standard fields.
				if ( ! $is_new ) {
					$existing = \FreeFormCertificate\Reregistration\CustomFieldReader::get_by_id( (int) $field_id );
					// A screen edits its own level only: an inherited field is
					// changed through Customize, never by posting its id (#2502).
					if ( ! $existing || (int) $existing->audience_id !== $audience_id ) {
						$errors[] = sprintf(
							/* translators: %s: field label */
							__( 'Field "%s" belongs to another audience or to the global list and was not saved.', 'ffcertificate' ),
							$label
						);
						continue;
					}
					if ( (int) ( $existing->overrides_field_id ?? 0 ) > 0 ) {
						// A change keeps its place in the inherited order and
						// writes only what an audience may change.
						unset( $data['sort_order'] );
						if ( null !== $data['field_options'] ) {
							$data['field_options'] = $this->preserve_dependent_labels( $existing, $data['field_options'] );
						} else {
							unset( $data['field_options'] );
						}
						if ( 'standard' === ( $existing->field_source ?? '' ) ) {
							unset( $data['validation_rules'] );
						}
						if ( \FreeFormCertificate\Reregistration\CustomFieldWriter::update_override( (int) $field_id, $data ) ) {
							$saved_ids[] = (int) $field_id;
						} else {
							$errors[] = sprintf(
								/* translators: %s: field label */
								__( 'Failed to update field "%s".', 'ffcertificate' ),
								$label
							);
						}
						continue;
					}
					if ( 'standard' === ( $existing->field_source ?? '' ) ) {
						$allowed = array(
							'field_label',
							'field_group',
							'sort_order',
							'is_required',
							'is_active',
						);
						// Unlock option-list editing — but only when the payload
						// actually carries options. Empty options never overwrite,
						// so a bulk save whose row had no (or an unpopulated)
						// options editor can't null an existing list.
						if ( null !== $data['field_options'] ) {
							$data['field_options'] = $this->preserve_dependent_labels( $existing, $data['field_options'] );
							$allowed[]             = 'field_options';
						}
						$data = array_intersect_key( $data, array_flip( $allowed ) );
					}
				}

				// A field bound to the login e-mail, or to any key stored in
				// wp_users, let a participant change it from a form (#2242).
				if ( isset( $data['field_profile_key'] ) && ! \FreeFormCertificate\UserDashboard\UserProfileFieldMap::is_bindable( (string) $data['field_profile_key'] ) ) {
					$errors[] = sprintf(
						/* translators: 1: field label, 2: profile key */
						__( 'Field "%1$s" cannot write to the profile key "%2$s": the account e-mail and the plugin\'s own settings are not filled from forms.', 'ffcertificate' ),
						$label,
						(string) $data['field_profile_key']
					);
					continue;
				}

				if ( $is_new ) {
					// New fields are always marked as custom; standard fields.
					// are only ever created via the seeder.
					$data['field_source'] = 'custom';
					$new_id               = \FreeFormCertificate\Reregistration\CustomFieldWriter::create( $data );
					if ( $new_id ) {
						$saved_ids[] = $new_id;
					} else {
						$errors[] = sprintf(
							/* translators: %s: field label */
							__( 'Failed to create field "%s".', 'ffcertificate' ),
							$label
						);
					}
				} else {
					$result = \FreeFormCertificate\Reregistration\CustomFieldWriter::update( (int) $field_id, $data );
					if ( false !== $result ) {
						$saved_ids[] = (int) $field_id;
					} else {
						$errors[] = sprintf(
							/* translators: %s: field label */
							__( 'Failed to update field "%s".', 'ffcertificate' ),
							$label
						);
					}
				}
			}

			if ( ! empty( $errors ) ) {
				wp_send_json_error(
					array(
						'message'   => implode( ' ', $errors ),
						'saved_ids' => $saved_ids,
					)
				);
			}

			wp_send_json_success(
				array(
					'message'   => __( 'Custom fields saved successfully.', 'ffcertificate' ),
					'saved_ids' => $saved_ids,
				)
			);
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: change how an audience inherits a field (#2502).
	 *
	 * `customize` and `hide` take the inherited field's id and add a change
	 * row for the audience; `show` and `revert` take the change row's id and
	 * undo it. Each answers with the list to reload, never a partial one.
	 *
	 * @return void
	 */
	public function ajax_custom_field_inheritance(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_permission( 'ffc_manage_custom_fields' );

			$audience_id = $this->get_post_int( 'audience_id' );
			$field_id    = $this->get_post_int( 'field_id' );
			$operation   = \FreeFormCertificate\Core\RequestInput::get_post_string( 'operation' );

			if ( $audience_id <= 0 || $field_id <= 0 || ! AudienceReader::get_by_id( $audience_id ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid data.', 'ffcertificate' ) ) );
			}

			$done = false;
			if ( in_array( $operation, array( 'customize', 'hide' ), true ) ) {
				$inherited = null;
				foreach ( \FreeFormCertificate\Reregistration\CustomFieldReader::resolve( $audience_id ) as $field ) {
					if ( (int) $field->id === $field_id && (int) ( $field->definition_audience_id ?? -1 ) !== $audience_id ) {
						$inherited = $field;
						break;
					}
				}
				if ( null === $inherited ) {
					wp_send_json_error( array( 'message' => __( 'This audience does not inherit that field.', 'ffcertificate' ) ) );
				}
				$done = false !== \FreeFormCertificate\Reregistration\CustomFieldWriter::override( $audience_id, $inherited, 'hide' === $operation );
			} elseif ( in_array( $operation, array( 'show', 'revert' ), true ) ) {
				$row = \FreeFormCertificate\Reregistration\CustomFieldReader::get_by_id( $field_id );
				if ( null === $row || (int) $row->audience_id !== $audience_id || (int) ( $row->overrides_field_id ?? 0 ) <= 0 ) {
					wp_send_json_error( array( 'message' => __( 'This audience has no change to that field.', 'ffcertificate' ) ) );
				}
				$done = 'show' === $operation
					? \FreeFormCertificate\Reregistration\CustomFieldWriter::unhide( $field_id )
					: \FreeFormCertificate\Reregistration\CustomFieldWriter::revert( $field_id );
			} else {
				wp_send_json_error( array( 'message' => __( 'Invalid data.', 'ffcertificate' ) ) );
			}

			if ( ! $done ) {
				wp_send_json_error( array( 'message' => __( 'The field could not be changed. Reload the page and try again.', 'ffcertificate' ) ) );
			}

			wp_send_json_success( array( 'message' => __( 'Saved!', 'ffcertificate' ) ) );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Replicate a parent audience's standard-field option lists
	 * (departments / unions / work schedules…) to all its descendants.
	 *
	 * @return void
	 */
	public function ajax_replicate_field_options(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			$this->check_ajax_permission( 'ffc_manage_custom_fields' );

			$audience_id = $this->get_post_int( 'audience_id' );
			if ( ! $audience_id ) {
				wp_send_json_error( array( 'message' => __( 'Invalid data.', 'ffcertificate' ) ) );
			}

			$audience = AudienceReader::get_by_id( $audience_id );
			if ( ! $audience ) {
				wp_send_json_error( array( 'message' => __( 'Audience not found.', 'ffcertificate' ) ) );
			}

			if ( ! class_exists( '\FreeFormCertificate\Reregistration\ReregistrationStandardFieldsSeeder' ) ) {
				wp_send_json_error( array( 'message' => __( 'Reregistration module unavailable.', 'ffcertificate' ) ) );
			}

			$updated = \FreeFormCertificate\Reregistration\ReregistrationStandardFieldsSeeder::replicate_field_options_to_descendants( $audience_id );

			wp_send_json_success(
				array(
					/* translators: %d: number of descendant fields updated */
					'message' => sprintf( _n( 'Replicated to %d field across descendants.', 'Replicated to %d fields across descendants.', $updated, 'ffcertificate' ), $updated ),
					'updated' => $updated,
				)
			);
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * Sanitize a dependent_select groups map (division => list of sectors).
	 *
	 * Every key and leaf runs through `sanitize_text_field`; empty division
	 * names are dropped and sectors are de-duplicated.
	 *
	 * @param array<int|string, mixed> $raw Decoded groups payload.
	 * @return array<string, array<string>>
	 */
	private function sanitize_dependent_groups( array $raw ): array {
		$clean = array();
		foreach ( $raw as $division => $sectors ) {
			$name = sanitize_text_field( (string) $division );
			if ( '' === $name || ! is_array( $sectors ) ) {
				continue;
			}
			$list = array();
			foreach ( $sectors as $sector ) {
				$sector_name = sanitize_text_field( (string) $sector );
				if ( '' !== $sector_name && ! in_array( $sector_name, $list, true ) ) {
					$list[] = $sector_name;
				}
			}
			$clean[ $name ] = $list;
		}
		return $clean;
	}

	/**
	 * Carry over a dependent_select field's display labels
	 * (`parent_label` / `child_label`) from its existing field_options when
	 * the incoming payload only updates `groups`. The editor edits the map,
	 * not the labels, so they'd otherwise be lost on save.
	 *
	 * @param object               $existing Existing field row.
	 * @param array<string, mixed> $options  New options being written.
	 * @return array<string, mixed>
	 */
	private function preserve_dependent_labels( object $existing, array $options ): array {
		if ( ! isset( $options['groups'] ) ) {
			return $options;
		}
		$existing_raw  = $existing->field_options ?? null;
		$existing_opts = is_string( $existing_raw ) ? json_decode( $existing_raw, true ) : $existing_raw;
		if ( is_array( $existing_opts ) ) {
			foreach ( array( 'parent_label', 'child_label' ) as $label_key ) {
				if ( isset( $existing_opts[ $label_key ] ) && ! isset( $options[ $label_key ] ) ) {
					$options[ $label_key ] = $existing_opts[ $label_key ];
				}
			}
		}
		return $options;
	}

	/**
	 * AJAX: Delete a custom field
	 *
	 * @since 4.11.0
	 * @return void
	 */
	public function ajax_delete_custom_field(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_admin_nonce' );
			// Deleting a field definition is destructive — gated by the dedicated
			// delete cap (GAP E), not the broader manage cap.
			$this->check_ajax_permission( 'ffc_delete_custom_fields' );

			$field_id = $this->get_post_int( 'field_id' );
			if ( ! $field_id ) {
				wp_send_json_error( array( 'message' => __( 'Invalid field ID.', 'ffcertificate' ) ) );
			}

			$field = \FreeFormCertificate\Reregistration\CustomFieldReader::get_by_id( $field_id );
			if ( ! $field ) {
				wp_send_json_error( array( 'message' => __( 'Field not found.', 'ffcertificate' ) ) );
			}

			// Standard fields cannot be deleted, only deactivated.
			if ( isset( $field->field_source ) && 'standard' === $field->field_source ) {
				wp_send_json_error(
					array(
						'message' => __( 'Standard fields cannot be deleted. Deactivate instead.', 'ffcertificate' ),
					)
				);
			}

			// Answers are stored by key: an answered field is deactivated, so
			// they stay readable in review, the Record and the export (#2242).
			if ( \FreeFormCertificate\Reregistration\CustomFieldReader::has_answers( $field ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'This field already has answers and cannot be deleted. Deactivate it instead; its answers stay in review, the Record and the export.', 'ffcertificate' ),
					)
				);
			}

			$result = \FreeFormCertificate\Reregistration\CustomFieldWriter::delete( $field_id );
			if ( ! $result ) {
				wp_send_json_error( array( 'message' => __( 'Failed to delete field.', 'ffcertificate' ) ) );
			}

			wp_send_json_success( array( 'message' => __( 'Field deleted successfully.', 'ffcertificate' ) ) );
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}

	/**
	 * AJAX: Remove user permission from a schedule
	 *
	 * @return void
	 */
	public function ajax_remove_user_permission(): void {
		try {
			$this->verify_ajax_nonce( 'ffc_schedule_permissions', '_wpnonce' );
			$this->check_ajax_admin_or( 'ffc_manage_audiences' );

			$schedule_id = $this->get_post_int( 'schedule_id' );
			$user_id     = $this->get_post_int( 'user_id' );

			if ( ! $schedule_id || ! $user_id ) {
				wp_send_json_error( array( 'message' => __( 'Missing required parameters.', 'ffcertificate' ) ) );
			}

			$result = AudienceScheduleRepository::remove_user_permissions( $schedule_id, $user_id );

			if ( ! $result ) {
				wp_send_json_error( array( 'message' => __( 'Error removing user access.', 'ffcertificate' ) ) );
			}

			wp_send_json_success();
		} catch ( \Throwable $e ) {
			$this->handle_ajax_exception( $e );
		}
	}
}
