<?php
/**
 * Audience Event Form
 *
 * A copy of the calendar's certificate form for one event (#3362).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Personalising an event's certificate form: the form that applies is
 * copied, with its settings and a page that embeds it, and the event's
 * post-event settings switch to the copy. The copy and its page carry the
 * booking they were made for, which the forms list marks and filters on.
 *
 * Only whoever may manage forms personalises, since the copy is edited in
 * the form editor, which asks for that capability.
 *
 * @since 7.10.0
 */
final class AudienceEventForm {

	/**
	 * Post meta on the copy and on its page: the booking it was made for.
	 *
	 * @var string
	 */
	public const META = '_ffc_audience_booking_id';

	/**
	 * The capability that personalises a form.
	 *
	 * @var string
	 */
	public const CAP = 'ffc_manage_forms';

	/**
	 * Query parameter of the forms list filter.
	 *
	 * @var string
	 */
	public const FILTER = 'ffc_audience_event';

	/**
	 * Meta keys a copy does not take: WordPress's own bookkeeping, and the
	 * public CSV's access hash, counters and history, which belong to the
	 * form they were made for.
	 *
	 * @var list<string>
	 */
	private const SKIP_PREFIXES = array( '_edit_', '_wp_', '_ffc_csv_public_hash', '_ffc_csv_public_count', '_ffc_csv_public_download_log', '_ffc_csv_public_start_opened_', '_ffc_csv_public_end_postponed_', '_ffc_short_url', self::META );

	/**
	 * Hook the forms list.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'display_post_states', array( self::class, 'post_states' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'render_filter' ) );
		add_action( 'pre_get_posts', array( self::class, 'apply_filter' ) );
	}

	/**
	 * Whether the current user may personalise an event's form.
	 *
	 * @return bool
	 */
	public static function can_personalise(): bool {
		return Capabilities::current_user_can_admin_or( self::CAP );
	}

	/**
	 * The booking a form was copied for, 0 when it is not a copy.
	 *
	 * @param int $form_id Form post id.
	 * @return int
	 */
	public static function booking_of( int $form_id ): int {
		return $form_id > 0 ? (int) get_post_meta( $form_id, self::META, true ) : 0;
	}

	/**
	 * The copy the booking uses, 0 when it uses none.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function own_copy( object $booking ): int {
		$form_id = (int) AudiencePostEventForm::settings( $booking )['form_id'];

		return AudiencePostEventForm::is_custom( $booking ) && $form_id > 0 && self::booking_of( $form_id ) === (int) ( $booking->id ?? 0 ) ? $form_id : 0;
	}

	/**
	 * Copy the form that applies to a booking and switch the booking to it.
	 * A booking that already has its copy keeps it.
	 *
	 * @param object $booking Booking row.
	 * @return int|\WP_Error The copy's id; `no_form` or `not_saved`.
	 */
	public static function personalise( object $booking ) {
		$own = self::own_copy( $booking );
		if ( $own > 0 ) {
			return $own;
		}

		$settings = AudiencePostEventForm::settings( $booking );
		$source   = get_post( (int) $settings['form_id'] );
		if ( ! AudiencePostEventForm::is_form( (int) $settings['form_id'] ) || ! $source instanceof \WP_Post ) {
			return new \WP_Error( 'no_form', __( 'This event has no certificate form to personalise.', 'ffcertificate' ) );
		}

		$booking_id = (int) ( $booking->id ?? 0 );
		/* translators: 1: the calendar's form title, 2: the event's description */
		$title = sprintf( __( '%1$s — %2$s', 'ffcertificate' ), $source->post_title, (string) ( $booking->description ?? '' ) );
		$copy  = wp_insert_post(
			array(
				'post_type'    => 'ffc_form',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $source->post_content,
				'post_author'  => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $copy ) ) {
			return new \WP_Error( 'not_saved', __( 'The form could not be copied.', 'ffcertificate' ) );
		}

		foreach ( self::meta_to_copy( $source->ID ) as $key => $values ) {
			foreach ( $values as $value ) {
				add_post_meta( $copy, $key, $value );
			}
		}
		update_post_meta( $copy, self::META, $booking_id );

		// Invitations link to a page that embeds the form, so the copy gets one.
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '[ffc_form id="' . $copy . '"]',
				'post_author'  => get_current_user_id(),
			),
			true
		);
		if ( ! is_wp_error( $page ) ) {
			update_post_meta( $page, self::META, $booking_id );
		}

		if ( ! AudienceBookingWriter::set_post_event_form( $booking_id, true, $copy, (int) $settings['window_days'], (bool) $settings['attendees_only'], (bool) $settings['auto_issue'] ) ) {
			return new \WP_Error( 'not_saved', __( 'The form was copied, but the event could not be switched to it.', 'ffcertificate' ) );
		}

		return $copy;
	}

	/**
	 * The meta a copy takes from its form, values unserialized.
	 *
	 * @param int $form_id Form post id.
	 * @return array<string, list<mixed>>
	 */
	public static function meta_to_copy( int $form_id ): array {
		$out = array();
		foreach ( (array) get_post_meta( $form_id ) as $key => $values ) {
			$key = (string) $key;
			foreach ( self::SKIP_PREFIXES as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					continue 2;
				}
			}
			$out[ $key ] = array();
			foreach ( (array) $values as $value ) {
				$out[ $key ][] = maybe_unserialize( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Mark a copy in the forms list with the event it was made for.
	 *
	 * @param array<string, string> $states Post states.
	 * @param \WP_Post              $post   The post.
	 * @return array<string, string>
	 */
	public static function post_states( array $states, \WP_Post $post ): array {
		if ( 'ffc_form' !== $post->post_type ) {
			return $states;
		}
		$booking_id = self::booking_of( (int) $post->ID );
		if ( $booking_id > 0 ) {
			/* translators: %d: booking id */
			$states['ffc_audience_event'] = sprintf( __( 'Audience event #%d', 'ffcertificate' ), $booking_id );
		}
		return $states;
	}

	/**
	 * The forms list filter: every form, calendar forms only, or event copies.
	 *
	 * @param string $post_type The list's post type.
	 * @return void
	 */
	public static function render_filter( string $post_type ): void {
		if ( 'ffc_form' !== $post_type ) {
			return;
		}
		$current = self::filter_value();
		echo '<label class="screen-reader-text" for="ffc-audience-event-filter">' . esc_html__( 'Filter by origin', 'ffcertificate' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="ffc-audience-event-filter">';
		echo '<option value="">' . esc_html__( 'Every form', 'ffcertificate' ) . '</option>';
		echo '<option value="only"' . selected( 'only', $current, false ) . '>' . esc_html__( 'Audience event copies', 'ffcertificate' ) . '</option>';
		echo '<option value="none"' . selected( 'none', $current, false ) . '>' . esc_html__( 'No audience event copies', 'ffcertificate' ) . '</option>';
		echo '</select>';
	}

	/**
	 * Apply the forms list filter.
	 *
	 * @param \WP_Query $query The list's query.
	 * @return void
	 */
	public static function apply_filter( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'ffc_form' !== $query->get( 'post_type' ) ) {
			return;
		}
		$value = self::filter_value();
		if ( '' === $value ) {
			return;
		}
		$query->set(
			'meta_query',
			array(
				array(
					'key'     => self::META,
					'compare' => 'only' === $value ? 'EXISTS' : 'NOT EXISTS',
				),
			)
		);
	}

	/**
	 * The filter's value from the request: `only`, `none` or ''.
	 *
	 * @return string
	 */
	private static function filter_value(): string {
		$value = \FreeFormCertificate\Core\RequestInput::get_get_key( self::FILTER );

		return in_array( $value, array( 'only', 'none' ), true ) ? $value : '';
	}
}
