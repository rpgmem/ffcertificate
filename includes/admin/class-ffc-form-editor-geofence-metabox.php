<?php
/**
 * Form Editor Geofence Metabox Renderer
 *
 * Extracted from FormEditorMetaboxRenderer as part of S3 god-object refactor.
 *
 * @since   3.2.0
 * @package FreeFormCertificate\Admin
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Security\Geofence;
use FreeFormCertificate\Security\GeofenceLocationRegistry;
use FreeFormCertificate\Security\GeofenceWindowMessages;
use WP_Post;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Form Editor Geofence Metabox Renderer.
 *
 * Since the form-editor tabs refactor the two concerns this metabox used to
 * stack behind an inner button-bar — *when* (date/time) and *where*
 * (geolocation) — are rendered as two separate top-level tabs via
 * {@see render_time()} and {@see render_geolocation()}. Both write into the
 * same `ffc_geofence` POST namespace / `_ffc_geofence_config` meta, so the
 * save path is unchanged. {@see render()} keeps the old stacked behaviour for
 * any caller still using the single entry point.
 *
 * @since 3.2.0
 */
class FormEditorGeofenceMetabox {

	/**
	 * The key of the one message the date/time order rule shows under Date
	 * Range (#1844); `ffc-geofence-admin.js` reads the same id.
	 */
	public const DATETIME_ORDER_MESSAGE = 'ffc_geofence_datetime_order';

	/**
	 * Read the persisted geofence config blob.
	 *
	 * @param WP_Post $post The post object.
	 * @return array<string, mixed>
	 */
	private function get_config( WP_Post $post ): array {
		$config = get_post_meta( $post->ID, '_ffc_geofence_config', true );
		return is_array( $config ) ? $config : array();
	}

	/**
	 * Render the date/time-restriction section ("Time" tab) plus the
	 * per-participant schedule-exception sub-section.
	 *
	 * Carries the `ffc_geofence[_save]` sentinel so the namespace is always
	 * in POST even when every field is left disabled.
	 *
	 * @param WP_Post $post The post object.
	 */
	public function render_time( WP_Post $post ): void {
		$config = $this->get_config( $post );

		$datetime_enabled = ( $config['datetime_enabled'] ?? '0' ) === '1' ? '1' : '0';
		$date_start       = $config['date_start'] ?? '';
		$date_end         = $config['date_end'] ?? '';
		$time_start       = $config['time_start'] ?? '';
		$time_end         = $config['time_end'] ?? '';
		$time_mode        = $config['time_mode'] ?? 'daily'; // 'daily' or 'span'

		// Multi-day toggle. Forms saved before this flag existed don't have
		// the key — infer ON when both dates are populated and differ,
		// otherwise OFF. Once the operator saves once, the explicit value
		// is persisted and this branch stops mattering.
		if ( array_key_exists( 'multi_day', $config ) ) {
			$multi_day = '1' === (string) $config['multi_day'] ? '1' : '0';
		} else {
			$multi_day = ( '' !== $date_start && '' !== $date_end && $date_start !== $date_end ) ? '1' : '0';
		}
		$multi_day_collapsed_class = '1' === $multi_day ? '' : ' ffc-collapsed';
		$multi_day_aria            = '1' === $multi_day ? 'false' : 'true';
		$show_during_row           = ( '1' === $multi_day && 'daily' === $time_mode );
		// Client floor for the End date: with multi-day on it must be at least
		// the day after Start. Only emit `min` when multi-day is on — when off,
		// the End field is hidden and mirrors Start, so a `min` of start+1 would
		// make the hidden control fail native validation and block the whole
		// form from submitting ("invalid form control … is not focusable").
		// The metabox JS keeps this `min` in sync live (and adds/removes it when
		// multi-day toggles).
		$date_end_min = '';
		if ( '1' === $multi_day && '' !== $date_start ) {
			$start_next_ts = strtotime( $date_start . ' +1 day' );
			if ( false !== $start_next_ts ) {
				$date_end_min = gmdate( 'Y-m-d', $start_next_ts );
			}
		}
		$datetime_hide_mode_before = Geofence::resolve_hide_mode( $config, 'before' );
		$datetime_hide_mode_during = Geofence::resolve_hide_mode( $config, 'during' );
		$datetime_hide_mode_after  = Geofence::resolve_hide_mode( $config, 'after' );
		// One message per moment (#2241). A form saved before the split shows
		// its single message in each field, which is what it still prints.
		$window_messages = array();
		foreach ( GeofenceWindowMessages::KEYS as $phase => $key ) {
			$stored                    = $config[ $key ] ?? ( $config[ GeofenceWindowMessages::LEGACY_KEY ] ?? null );
			$window_messages[ $phase ] = is_scalar( $stored ) ? (string) $stored : '';
		}

		// Schedule exception per submission (#366). Four optional keys that
		// live alongside the datetime config: a toggle that enables the
		// operator-driven exception flow, two TIME inputs that override the
		// `{schedule}` placeholder when set (falling back to geofence
		// `time_start`/`time_end` when empty), and a select that controls
		// which mode the operator modal opens in by default.
		$schedule_exception_enabled = ( $config['schedule_exception_enabled'] ?? '0' ) === '1' ? '1' : '0';
		$class_time_start           = $config['class_time_start'] ?? '';
		$class_time_end             = $config['class_time_end'] ?? '';
		// The event's date (#2579): printed by {{schedule:date}} and
		// {{schedule:dates}}, never derived from the opening window above.
		list( $class_date_start, $class_date_end ) = \FreeFormCertificate\Core\EventDate::range_from_config( $config );
		$event_chip_parts                          = array();
		if ( '' !== $class_date_start ) {
			$event_chip_parts[] = \FreeFormCertificate\Core\EventDate::format_range( $class_date_start, $class_date_end );
		}
		if ( '' !== $class_time_start && '' !== $class_time_end ) {
			$event_chip_parts[] = $class_time_start . ' – ' . $class_time_end;
		}
		$schedule_default_mode = $config['schedule_default_mode'] ?? 'now';
		if ( ! in_array( $schedule_default_mode, array( 'now', 'manual' ), true ) ) {
			$schedule_default_mode = 'now';
		}

		// Per-input invalid flags for first-paint feedback when the persisted
		// config has an order error (e.g. an import wrote `date_end <
		// date_start`).
		$invalid_fields     = Geofence::analyze_datetime_order( $config );
		$datetime_order_msg = $invalid_fields ? (string) reset( $invalid_fields ) : '';
		// The field-message standard (#1844): one message for the order rule,
		// under Date Range, which every input that breaks it names.
		$invalid_attr = static function ( string $field ) use ( $invalid_fields, $datetime_order_msg ): string {
			return isset( $invalid_fields[ $field ] )
				? \FreeFormCertificate\Core\FieldMessage::control_attributes( self::DATETIME_ORDER_MESSAGE, $datetime_order_msg )
				: '';
		};
		?>
		<div class="ffc-geofence-container">
			<!-- Sentinel: ensures ffc_geofence is always in POST even when all fields are disabled -->
			<input type="hidden" name="ffc_geofence[_save]" value="1">

			<div class="ffc-sections">
			<?php
			\FreeFormCertificate\Core\AdminUI::render_section_open(
				array(
					'title' => __( 'Event Schedule (Reference)', 'ffcertificate' ),
					'hint'  => __( 'When the event takes place, printed on the certificate. It does not open or close the form.', 'ffcertificate' ),
					'icon'  => 'event',
					'chip'  => $event_chip_parts ? implode( ' · ', $event_chip_parts ) : __( 'Not set', 'ffcertificate' ),
					'open'  => '' !== $class_time_start || '' !== $class_time_end || '' !== $class_date_start,
				)
			);
			?>
				<p class="description">
					<?php esc_html_e( 'When does this event take place? On the certificate, {{schedule}} prints the hours, {{schedule:date}} the first day and {{schedule:dates}} the day or the first and last days. Both date tokens take a format, as in {{schedule:date:format=d/m/Y}}; without one they use the PDF date format from Settings → General. When Settings → Certificates requires a token, the template must contain it — the form save is blocked until it is present.', 'ffcertificate' ); ?>
				</p>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th><label for="ffc_event_date_start"><?php esc_html_e( 'Date', 'ffcertificate' ); ?></label></th>
						<td>
							<label><?php esc_html_e( 'Start:', 'ffcertificate' ); ?> <input type="date" id="ffc_event_date_start" name="ffc_geofence[class_date_start]" value="<?php echo esc_attr( $class_date_start ); ?>"></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'End:', 'ffcertificate' ); ?> <input type="date" id="ffc_event_date_end" name="ffc_geofence[class_date_end]" value="<?php echo esc_attr( $class_date_end ); ?>" min="<?php echo esc_attr( $class_date_start ); ?>"></label>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Use the opening date', 'ffcertificate' ),
									'icon'  => 'copy',
									'id'    => 'ffc_event_date_from_opening',
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Leave End empty for a one-day event. The opening window below is a different date: copy it here only when the two coincide.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'From — To', 'ffcertificate' ); ?></label></th>
						<td>
							<label><?php esc_html_e( 'From:', 'ffcertificate' ); ?> <input type="time" name="ffc_geofence[class_time_start]" value="<?php echo esc_attr( $class_time_start ); ?>"<?php echo $invalid_attr( 'class_time_start' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'To:', 'ffcertificate' ); ?> <input type="time" name="ffc_geofence[class_time_end]" value="<?php echo esc_attr( $class_time_end ); ?>"<?php echo $invalid_attr( 'class_time_end' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
						</td>
					</tr>
				</tbody></table>
			<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>

			<?php
			\FreeFormCertificate\Core\AdminUI::render_section_open(
				array(
					'title'  => __( 'Date/Time Restrictions', 'ffcertificate' ),
					'hint'   => __( 'When the form accepts submissions, and what visitors see outside that window.', 'ffcertificate' ),
					'icon'   => 'lock',
					'master' => 'ffc_geofence_datetime_enabled',
					'on'     => '1' === $datetime_enabled,
					'open'   => '1' === $datetime_enabled || '' !== $datetime_order_msg,
				)
			);
			?>
				<table class="form-table" role="presentation">
					<tbody>
					<tr>
						<th><label><?php esc_html_e( 'Enable Date/Time Restrictions', 'ffcertificate' ); ?></label></th>
						<td>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'    => 'ffc_geofence[datetime_enabled]',
									'id'      => 'ffc_geofence_datetime_enabled',
									'checked' => '1' === (string) $datetime_enabled,
									'label'   => __( 'Restrict form access by date and time', 'ffcertificate' ),
									'data'    => array(
										'ffc-autosave-form-key' => 'geofence_datetime_enabled',
										// On with no date and no time, the window restricts nothing (#1755).
										'ffc-requires' => '#ffc_geofence_date_start, #ffc_geofence_date_end, [name="ffc_geofence[time_start]"], [name="ffc_geofence[time_end]"]',
									),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Control when users can access this form based on date range and daily hours.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					</tbody>
					<tbody class="ffc-collapsed-target<?php echo '1' === $datetime_enabled ? '' : ' ffc-collapsed'; ?>"
						data-ffc-master="ffc_geofence_datetime_enabled"
						aria-hidden="<?php echo '1' === $datetime_enabled ? 'false' : 'true'; ?>">
					<tr>
						<th><label><?php esc_html_e( 'Multiple days', 'ffcertificate' ); ?></label></th>
						<td>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'    => 'ffc_geofence[multi_day]',
									'id'      => 'ffc_geofence_multi_day',
									'checked' => '1' === $multi_day,
									'label'   => __( 'Event spans more than one day', 'ffcertificate' ),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Off: form is open on the start date only, between the start and end times. On: enables the end date and the per-day "Time Behavior" controls below.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Date Range', 'ffcertificate' ); ?></label></th>
						<td>
							<label><?php esc_html_e( 'Start:', 'ffcertificate' ); ?> <input type="date" id="ffc_geofence_date_start" name="ffc_geofence[date_start]" value="<?php echo esc_attr( $date_start ); ?>"<?php echo $invalid_attr( 'date_start' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
							<span class="ffc-collapsed-target<?php echo esc_attr( $multi_day_collapsed_class ); ?>"
								data-ffc-master="ffc_geofence_multi_day"
								aria-hidden="<?php echo esc_attr( $multi_day_aria ); ?>">
								&nbsp;&nbsp;
								<label><?php esc_html_e( 'End:', 'ffcertificate' ); ?> <input type="date" id="ffc_geofence_date_end" name="ffc_geofence[date_end]" value="<?php echo esc_attr( $date_end ); ?>" min="<?php echo esc_attr( $date_end_min ); ?>"<?php echo $invalid_attr( 'date_end' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
							</span>
							<p class="description"><?php esc_html_e( 'Leave empty for no date restriction. Format: YYYY-MM-DD', 'ffcertificate' ); ?></p>
							<?php echo \FreeFormCertificate\Core\FieldMessage::render( self::DATETIME_ORDER_MESSAGE, $datetime_order_msg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes the id, the classes and the text. ?>
						</td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Time Range', 'ffcertificate' ); ?></label></th>
						<td>
							<label><?php esc_html_e( 'From:', 'ffcertificate' ); ?> <input type="time" name="ffc_geofence[time_start]" value="<?php echo esc_attr( $time_start ); ?>"<?php echo $invalid_attr( 'time_start' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'To:', 'ffcertificate' ); ?> <input type="time" name="ffc_geofence[time_end]" value="<?php echo esc_attr( $time_end ); ?>"<?php echo $invalid_attr( 'time_end' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMessage::control_attributes() escapes every value. ?>></label>
							<p class="description"><?php esc_html_e( 'Leave empty for 24/7 access. Default: 00:00 to 23:59', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr id="ffc-time-mode-row" class="ffc-collapsed-target<?php echo esc_attr( $multi_day_collapsed_class ); ?>"
						data-ffc-master="ffc_geofence_multi_day"
						aria-hidden="<?php echo esc_attr( $multi_day_aria ); ?>">
						<th><?php esc_html_e( 'Time Behavior', 'ffcertificate' ); ?></th>
						<td>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_segmented(
								array(
									'name'         => 'ffc_geofence[time_mode]',
									'id'           => 'ffc_geofence_time_mode',
									'value'        => (string) $time_mode,
									'default'      => 'daily',
									'legend'       => __( 'Time Behavior', 'ffcertificate' ),
									'options'      => array(
										'span'  => __( 'Across dates', 'ffcertificate' ),
										'daily' => __( 'Each day', 'ffcertificate' ),
									),
									'descriptions' => array(
										'span'  => __( 'Start time applies to start date, end time applies to end date. Form is open continuously between those timestamps.', 'ffcertificate' ) . ' ' . __( 'Example: Start 01/01 12:00 + End 10/01 23:00 = Open from 12:00 on Jan 1st until 23:00 on Jan 10th', 'ffcertificate' ),
										'daily' => __( 'Time range applies to every day in the date range. Form respects daily hours.', 'ffcertificate' ) . ' ' . __( 'Example: Start 01/01 + End 10/01 + Time 12:00-23:00 = Open 12:00-23:00 every day from Jan 1-10', 'ffcertificate' ),
									),
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Display before opening', 'ffcertificate' ); ?></th>
						<td>
							<?php self::render_hide_mode( 'datetime_hide_mode_before', $datetime_hide_mode_before, __( 'Display before opening', 'ffcertificate' ) ); ?>
							<p class="description"><?php esc_html_e( 'How to display the form before the start date / start time. "Hide form completely" makes the page render as if the form did not exist yet.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr id="ffc-datetime-hide-mode-during-row" class="ffc-datetime-hide-during<?php echo $show_during_row ? '' : ' ffc-hidden'; ?>">
						<th><?php esc_html_e( 'Display during, outside daily slot', 'ffcertificate' ); ?></th>
						<td>
							<?php self::render_hide_mode( 'datetime_hide_mode_during', $datetime_hide_mode_during, __( 'Display during, outside daily slot', 'ffcertificate' ) ); ?>
							<p class="description"><?php esc_html_e( 'How to display the form when the campaign is in its date range but the current time is outside today\'s daily slot (only used in Time Behavior = "applies to each day individually").', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Display after closing', 'ffcertificate' ); ?></th>
						<td>
							<?php self::render_hide_mode( 'datetime_hide_mode_after', $datetime_hide_mode_after, __( 'Display after closing', 'ffcertificate' ) ); ?>
							<p class="description"><?php esc_html_e( 'How to display the form after the end date / end time.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ffc_msg_before_open"><?php esc_html_e( 'Message before it opens', 'ffcertificate' ); ?></label></th>
						<td>
							<textarea id="ffc_msg_before_open" name="ffc_geofence[msg_before_open]" rows="3" class="ffc-w100" placeholder="<?php echo esc_attr( GeofenceWindowMessages::default_message( 'before' ) ); ?>"><?php echo esc_textarea( $window_messages['before'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown before the start date and time. Leave empty for the default shown in the field.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ffc_msg_after_close"><?php esc_html_e( 'Message after it closes', 'ffcertificate' ); ?></label></th>
						<td>
							<textarea id="ffc_msg_after_close" name="ffc_geofence[msg_after_close]" rows="3" class="ffc-w100" placeholder="<?php echo esc_attr( GeofenceWindowMessages::default_message( 'after' ) ); ?>"><?php echo esc_textarea( $window_messages['after'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown after the end date and time. Leave empty for the default shown in the field.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ffc_msg_outside_hours"><?php esc_html_e( 'Message outside the daily hours', 'ffcertificate' ); ?></label></th>
						<td>
							<textarea id="ffc_msg_outside_hours" name="ffc_geofence[msg_outside_hours]" rows="3" class="ffc-w100" placeholder="<?php echo esc_attr( GeofenceWindowMessages::default_message( 'during' ) ); ?>"><?php echo esc_textarea( $window_messages['during'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown within the date range but outside the daily time slot, when the time applies to each day. Leave empty for the default shown in the field.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					</tbody>
				</table>
			<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>

			<?php
			\FreeFormCertificate\Core\AdminUI::render_section_open(
				array(
					'title'  => __( 'Per-participant entry/exit exception', 'ffcertificate' ),
					'hint'   => __( 'Lets an operator change the schedule for one submission.', 'ffcertificate' ),
					'icon'   => 'user',
					'master' => 'ffc_geofence_schedule_exception_enabled',
					'on'     => '1' === $schedule_exception_enabled,
					'open'   => '1' === $schedule_exception_enabled,
				)
			);
			?>
				<p class="description">
					<?php esc_html_e( 'Lets an authenticated operator override the Event Schedule for a single submission via the public CSV-download panel.', 'ffcertificate' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tbody>
					<tr>
						<th><label><?php esc_html_e( 'Enable Schedule Exception', 'ffcertificate' ); ?></label></th>
						<td>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'    => 'ffc_geofence[schedule_exception_enabled]',
									'id'      => 'ffc_geofence_schedule_exception_enabled',
									'checked' => '1' === (string) $schedule_exception_enabled,
									'label'   => __( 'Allow operators to create per-submission schedule exceptions', 'ffcertificate' ),
									'data'    => array( 'ffc-autosave-form-key' => 'geofence_schedule_exception_enabled' ),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Off by default. When on, the public CSV-download panel shows an "Entry/exit exception" button to authenticated operators.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					</tbody>
					<tbody class="ffc-collapsed-target<?php echo '1' === $schedule_exception_enabled ? '' : ' ffc-collapsed'; ?>"
						data-ffc-master="ffc_geofence_schedule_exception_enabled"
						aria-hidden="<?php echo '1' === $schedule_exception_enabled ? 'false' : 'true'; ?>">
					<tr>
						<th><label for="ffc_geofence_schedule_default_mode"><?php esc_html_e( 'Default Modal Mode', 'ffcertificate' ); ?></label></th>
						<td>
							<?php // Two values, so a toggle (#1755): checked posts `now`, the hidden input before it `manual`. ?>
							<input type="hidden" name="ffc_geofence[schedule_default_mode]" value="manual">
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'    => 'ffc_geofence[schedule_default_mode]',
									'id'      => 'ffc_geofence_schedule_default_mode',
									'value'   => 'now',
									'checked' => 'now' === $schedule_default_mode,
									'label'   => __( 'Open on the current time', 'ffcertificate' ),
									'data'    => array( 'ffc-autosave-form-key' => 'geofence_schedule_default_mode' ),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'On: the operator exception modal opens with the end time filled in with the current moment. Off: the operator types both ends. Operators can flip it on each exception.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
					</tbody>
				</table>
			<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>
			</div><!-- /.ffc-sections -->
		</div>
		<?php
		$this->enqueue_metabox_script();
	}

	/**
	 * Render the geolocation-restriction section ("Geolocation" tab).
	 *
	 * @param WP_Post $post The post object.
	 */
	public function render_geolocation( WP_Post $post ): void {
		$config = $this->get_config( $post );

		// Global IP-geolocation kill-switch (Settings → Geolocation). When
		// off, the form-level IP toggle below is rendered disabled — the
		// runtime IP integration short-circuits anyway (see
		// FFC_IP_Geolocation::lookup, which bails when this flag is
		// falsy), so allowing the form-level toggle to be flipped on
		// would silently produce an inert configuration. Read the
		// `ffc_geolocation_settings` group via its dedicated reader —
		// SettingsReader is scoped to `ffc_settings` and would always
		// return false here.
		$global_ip_api_enabled = \FreeFormCertificate\Settings\GeolocationSettingsReader::ip_api_enabled();

		$geo_enabled              = ( $config['geo_enabled'] ?? '0' ) === '1' ? '1' : '0';
		$geo_gps_enabled          = ( $config['geo_gps_enabled'] ?? '0' ) === '1' ? '1' : '0';
		$geo_ip_enabled           = ( $config['geo_ip_enabled'] ?? '0' ) === '1' ? '1' : '0';
		$geo_areas                = $config['geo_areas'] ?? '';
		$geo_area_source          = $config['geo_area_source'] ?? 'custom';
		$geo_area_location_ids    = $config['geo_area_location_ids'] ?? array();
		$geo_ip_areas_permissive  = ( $config['geo_ip_areas_permissive'] ?? '0' ) === '1' ? '1' : '0';
		$geo_ip_areas             = $config['geo_ip_areas'] ?? '';
		$geo_ip_area_source       = $config['geo_ip_area_source'] ?? 'custom';
		$geo_ip_area_location_ids = $config['geo_ip_area_location_ids'] ?? array();

		if ( 'auto-draft' === $post->post_status ) {
			$default_gps = GeofenceLocationRegistry::get_default_gps();
			if ( $default_gps ) {
				$geo_area_source       = 'locations';
				$geo_area_location_ids = array( $default_gps['id'] );
			}
			$default_ip = GeofenceLocationRegistry::get_default_ip();
			if ( $default_ip ) {
				$geo_ip_area_source       = 'locations';
				$geo_ip_area_location_ids = array( $default_ip['id'] );
			}
		}

		$all_locations    = GeofenceLocationRegistry::get_all();
		$geo_gps_ip_logic = $config['geo_gps_ip_logic'] ?? 'or';
		$geo_hide_mode    = $config['geo_hide_mode'] ?? 'message';
		$msg_geo_blocked  = $config['msg_geo_blocked'] ?? __( 'This form is not available in your location.', 'ffcertificate' );
		$msg_geo_error    = $config['msg_geo_error'] ?? __( 'Unable to determine your location. Please enable location services.', 'ffcertificate' );
		?>
		<div class="ffc-geofence-container">
			<table class="form-table">
				<tbody>
				<tr>
					<th><label><?php esc_html_e( 'Enable Geolocation', 'ffcertificate' ); ?></label></th>
					<td>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'ffc_geofence[geo_enabled]',
								'id'      => 'ffc_geofence_geo_enabled',
								'checked' => '1' === (string) $geo_enabled,
								'label'   => __( 'Restrict form access by geographic location', 'ffcertificate' ),
								'data'    => array( 'ffc-autosave-form-key' => 'geofence_geo_enabled' ),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'Limit form access to users within specific geographic areas.', 'ffcertificate' ); ?></p>
					</td>
				</tr>
				</tbody>
			</table>
		<div class="ffc-sections ffc-collapsed-target<?php echo '1' === $geo_enabled ? '' : ' ffc-collapsed'; ?>"
			data-ffc-master="ffc_geofence_geo_enabled"
			aria-hidden="<?php echo '1' === $geo_enabled ? 'false' : 'true'; ?>">
		<?php
		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'Validation methods', 'ffcertificate' ),
				'hint'  => __( 'How a visitor\'s location is checked: GPS in the browser, the IP address, or both.', 'ffcertificate' ),
				'icon'  => 'shield',
				'open'  => true,
			)
		);
		?>
			<table class="form-table">
				<tr>
					<th><label><?php esc_html_e( 'Validation Methods', 'ffcertificate' ); ?></label></th>
					<td>
						<div class="ffc-restriction-label">
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'    => 'ffc_geofence[geo_gps_enabled]',
									'id'      => 'ffc_geofence_geo_gps_enabled',
									'checked' => '1' === (string) $geo_gps_enabled,
									'label'   => __( 'GPS (Browser geolocation)', 'ffcertificate' ),
									'data'    => array(
										'ffc-autosave-form-key' => 'geofence_geo_gps_enabled',
										// GPS with no allowed area admits no one (#1755). Only the
										// source on screen counts: the other is `.ffc-hidden`.
										'ffc-requires' => '[name="ffc_geofence[geo_area_location_ids][]"], [name="ffc_geofence[geo_areas]"]',
									),
								)
							);
							?>
						</div>
						<div class="ffc-restriction-label">
							<?php
							\FreeFormCertificate\Core\AdminUI::render_toggle(
								array(
									'name'     => 'ffc_geofence[geo_ip_enabled]',
									'id'       => 'ffc_geofence_geo_ip_enabled',
									'checked'  => '1' === (string) $geo_ip_enabled,
									'disabled' => ! $global_ip_api_enabled,
									'label'    => __( 'IP Address (backend validation)', 'ffcertificate' ),
									'data'     => array( 'ffc-autosave-form-key' => 'geofence_geo_ip_enabled' ),
								)
							);
							?>
						</div>
						<?php if ( ! $global_ip_api_enabled ) : ?>
							<p class="description ffc-text-warning ffc-icon-warning">
								<?php
								$ffc_geo_settings_url = admin_url( 'admin.php?page=ffc-settings&tab=geolocation' );
								printf(
									/* translators: %s: link to the global geolocation settings page */
									esc_html__( 'IP geolocation is disabled globally. Enable it in %s to allow IP-based validation here.', 'ffcertificate' ),
									'<a href="' . esc_url( $ffc_geo_settings_url ) . '">' . esc_html__( 'Settings → Geolocation', 'ffcertificate' ) . '</a>'
								);
								?>
							</p>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Choose one or both methods. GPS is more accurate but requires user permission.', 'ffcertificate' ); ?></p>
					</td>
				</tr>
				<tr class="ffc-collapsed-target<?php echo '1' === $geo_ip_enabled ? '' : ' ffc-collapsed'; ?>"
					data-ffc-master="ffc_geofence_geo_ip_enabled"
					aria-hidden="<?php echo '1' === $geo_ip_enabled ? 'false' : 'true'; ?>">
					<th><label><?php esc_html_e( 'GPS + IP Logic', 'ffcertificate' ); ?></label></th>
					<td>
						<select name="ffc_geofence[geo_gps_ip_logic]">
							<option value="or" <?php selected( $geo_gps_ip_logic, 'or' ); ?>><?php esc_html_e( 'OR - Allow if GPS OR IP is valid (recommended)', 'ffcertificate' ); ?></option>
							<option value="and" <?php selected( $geo_gps_ip_logic, 'and' ); ?>><?php esc_html_e( 'AND - Require both GPS AND IP to be valid (stricter)', 'ffcertificate' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'When both GPS and IP are enabled, how to combine the results.', 'ffcertificate' ); ?></p>
					</td>
				</tr>
			</table>
		<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>
		<?php
		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'Allowed areas', 'ffcertificate' ),
				'hint'  => __( 'Where submissions are accepted, from registered locations or custom coordinates.', 'ffcertificate' ),
				'icon'  => 'map-pin',
				'open'  => true,
			)
		);
		?>
			<table class="form-table">
				<tr>
					<th><label><?php esc_html_e( 'Allowed Areas (GPS)', 'ffcertificate' ); ?></label></th>
					<td>
						<fieldset>
							<label>
								<input type="radio" name="ffc_geofence[geo_area_source]" value="locations" <?php checked( $geo_area_source, 'locations' ); ?>>
								<?php esc_html_e( 'Registered locations', 'ffcertificate' ); ?>
							</label>
							&nbsp;&nbsp;
							<label>
								<input type="radio" name="ffc_geofence[geo_area_source]" value="custom" <?php checked( $geo_area_source, 'custom' ); ?>>
								<?php esc_html_e( 'Custom coordinates', 'ffcertificate' ); ?>
							</label>
						</fieldset>

						<div class="<?php echo esc_attr( 'ffc-geo-source-locations' . ( 'locations' !== $geo_area_source ? ' ffc-hidden' : '' ) ); ?>">
							<?php $this->render_location_picker( 'geo_area_location_ids', $geo_area_location_ids, $all_locations ); ?>
						</div>

						<div class="<?php echo esc_attr( 'ffc-geo-source-custom' . ( 'custom' !== $geo_area_source ? ' ffc-hidden' : '' ) ); ?>">
							<textarea name="ffc_geofence[geo_areas]" rows="5" class="ffc-w100" placeholder="-23.5505, -46.6333, 5000&#10;-22.9068, -43.1729, 10000"><?php echo esc_textarea( $geo_areas ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Format: latitude, longitude, radius(meters) - One per line. Example: -23.5505, -46.6333, 5000', 'ffcertificate' ); ?></p>
						</div>
					</td>
				</tr>
				<tr class="ffc-collapsed-target<?php echo '1' === $geo_ip_enabled ? '' : ' ffc-collapsed'; ?>"
					data-ffc-master="ffc_geofence_geo_ip_enabled"
					aria-hidden="<?php echo '1' === $geo_ip_enabled ? 'false' : 'true'; ?>">
					<th><label><?php esc_html_e( 'IP Geolocation Areas', 'ffcertificate' ); ?></label></th>
					<td>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'ffc_geofence[geo_ip_areas_permissive]',
								'id'      => 'ffc_geofence_geo_ip_areas_permissive',
								'checked' => '1' === (string) $geo_ip_areas_permissive,
								'label'   => __( 'Use different areas for IP validation', 'ffcertificate' ),
								'data'    => array( 'ffc-autosave-form-key' => 'geofence_geo_ip_areas_permissive' ),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'When unchecked, IP validation uses the same areas as GPS.', 'ffcertificate' ); ?></p>

						<div class="ffc-ip-areas-container ffc-collapsed-target<?php echo '1' !== $geo_ip_areas_permissive ? ' ffc-collapsed' : ''; ?>"
							data-ffc-master="ffc_geofence_geo_ip_areas_permissive"
							aria-hidden="<?php echo '1' !== $geo_ip_areas_permissive ? 'true' : 'false'; ?>">
							<br>
							<fieldset>
								<label>
									<input type="radio" name="ffc_geofence[geo_ip_area_source]" value="locations" <?php checked( $geo_ip_area_source, 'locations' ); ?>>
									<?php esc_html_e( 'Registered locations', 'ffcertificate' ); ?>
								</label>
								&nbsp;&nbsp;
								<label>
									<input type="radio" name="ffc_geofence[geo_ip_area_source]" value="custom" <?php checked( $geo_ip_area_source, 'custom' ); ?>>
									<?php esc_html_e( 'Custom coordinates', 'ffcertificate' ); ?>
								</label>
							</fieldset>

							<div class="<?php echo esc_attr( 'ffc-geo-source-locations' . ( 'locations' !== $geo_ip_area_source ? ' ffc-hidden' : '' ) ); ?>">
								<?php $this->render_location_picker( 'geo_ip_area_location_ids', $geo_ip_area_location_ids, $all_locations ); ?>
							</div>

							<div class="<?php echo esc_attr( 'ffc-geo-source-custom' . ( 'custom' !== $geo_ip_area_source ? ' ffc-hidden' : '' ) ); ?>">
								<textarea name="ffc_geofence[geo_ip_areas]" rows="5" class="ffc-w100" placeholder="-23.5505, -46.6333, 50000&#10;-22.9068, -43.1729, 100000"><?php echo esc_textarea( $geo_ip_areas ); ?></textarea>
								<p class="description"><?php esc_html_e( 'IP geolocation is less precise (1-50km). Use larger radius (in meters).', 'ffcertificate' ); ?></p>
							</div>
						</div>
					</td>
				</tr>
			</table>
		<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>
		<?php
		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'Visitors outside the area', 'ffcertificate' ),
				'hint'  => __( 'What a visitor sees when the location check fails.', 'ffcertificate' ),
				'icon'  => 'eye',
				'open'  => true,
			)
		);
		?>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Display Mode', 'ffcertificate' ); ?></th>
					<td>
						<?php self::render_hide_mode( 'geo_hide_mode', (string) $geo_hide_mode, __( 'Display Mode', 'ffcertificate' ) ); ?>
						<p class="description"><?php esc_html_e( 'How to display the form when user is outside allowed areas.', 'ffcertificate' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label><?php esc_html_e( 'Blocked Message', 'ffcertificate' ); ?></label></th>
					<td>
						<textarea name="ffc_geofence[msg_geo_blocked]" rows="2" class="ffc-w100"><?php echo esc_textarea( $msg_geo_blocked ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Message shown when user is outside allowed geographic areas.', 'ffcertificate' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label><?php esc_html_e( 'Error Message', 'ffcertificate' ); ?></label></th>
					<td>
						<textarea name="ffc_geofence[msg_geo_error]" rows="2" class="ffc-w100"><?php echo esc_textarea( $msg_geo_error ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Message shown when location detection fails (GPS denied, etc).', 'ffcertificate' ); ?></p>
					</td>
				</tr>
			</table>
		<?php \FreeFormCertificate\Core\AdminUI::render_section_close(); ?>
		</div>
		</div>
		<?php
		$this->enqueue_metabox_script();
	}

	/**
	 * A "what does a blocked visitor see" setting, as a steps control
	 * ordered from the most shown to nothing (#1745). The stored values are
	 * the ones the select used to post.
	 *
	 * @param string $key    Key under `ffc_geofence`.
	 * @param string $value  Stored value.
	 * @param string $legend Group name read by screen readers.
	 */
	private static function render_hide_mode( string $key, string $value, string $legend ): void {
		AdminUI::render_steps(
			array(
				'name'         => 'ffc_geofence[' . $key . ']',
				'id'           => 'ffc_' . $key,
				'value'        => $value,
				'default'      => 'message',
				'legend'       => $legend,
				'options'      => array(
					'title_message' => __( 'Title and message', 'ffcertificate' ),
					'message'       => __( 'Message only', 'ffcertificate' ),
					'hide'          => __( 'Hidden', 'ffcertificate' ),
				),
				'descriptions' => array(
					'title_message' => __( 'Show title + description + message', 'ffcertificate' ),
					'message'       => __( 'Show blocked message (Recommended)', 'ffcertificate' ),
					'hide'          => __( 'Hide form completely', 'ffcertificate' ),
				),
			)
		);
	}

	/**
	 * Registered-locations picker: one checkbox per location (#1614).
	 *
	 * It replaced a `<select multiple>` that needed Ctrl/Cmd to pick more
	 * than one, which is easy to lose a selection with and gives no hint on a
	 * touch screen. The POST shape is unchanged — `ffc_geofence[<key>][]`
	 * with one value per checked location, and nothing when none is — so
	 * the save handler reads it as before.
	 *
	 * @param string                           $key      Config key, e.g. `geo_area_location_ids`.
	 * @param array<int|string, mixed>         $selected Location ids currently chosen.
	 * @param array<int, array<string, mixed>> $all      Every registered location.
	 */
	private function render_location_picker( string $key, array $selected, array $all ): void {
		if ( array() === $all ) {
			printf(
				'<p class="description">%s <a href="%s">%s</a></p>',
				esc_html__( 'No locations are registered yet.', 'ffcertificate' ),
				esc_url( admin_url( 'admin.php?page=ffc-settings&tab=geolocation' ) ),
				esc_html__( 'Register them in Settings → Geolocation', 'ffcertificate' )
			);
			return;
		}
		echo '<fieldset class="ffc-location-picker">';
		printf( '<legend class="screen-reader-text">%s</legend>', esc_html__( 'Registered locations', 'ffcertificate' ) );
		foreach ( $all as $loc ) {
			$id = (string) ( $loc['id'] ?? '' );
			printf(
				'<label class="ffc-location-picker__item"><input type="checkbox" name="ffc_geofence[%1$s][]" value="%2$s"%3$s> <span class="ffc-location-picker__name">%4$s</span> <span class="ffc-location-picker__meta">%5$s</span></label>',
				esc_attr( $key ),
				esc_attr( $id ),
				in_array( $id, array_map( 'strval', $selected ), true ) ? ' checked' : '',
				esc_html( (string) ( $loc['name'] ?? '' ) ),
				esc_html( ( $loc['lat'] ?? '' ) . ', ' . ( $loc['lng'] ?? '' ) . ' · ' . ( $loc['radius'] ?? '' ) . ' m' )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * Enqueue the metabox UI-wiring asset. Idempotent across the two render
	 * methods (`render_time` / `render_geolocation`) — WordPress dedupes the
	 * second enqueue by handle, and the asset's two initializers are each
	 * selector-guarded so loading on either section is harmless.
	 */
	private function enqueue_metabox_script(): void {
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_script(
			'ffc-form-editor-geofence-metabox',
			FFC_PLUGIN_URL . "assets/js/ffc-form-editor-geofence-metabox{$s}.js",
			array( 'jquery' ),
			FFC_VERSION,
			true
		);
	}
}
