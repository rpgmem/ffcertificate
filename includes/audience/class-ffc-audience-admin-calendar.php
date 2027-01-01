<?php
/**
 * Audience Admin Calendar
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\Utils;
use FreeFormCertificate\Core\CertificateTemplateLink;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles calendar admin pages (list, form, actions).
 *
 * @phpstan-import-type SchedulePermissionRow from AudienceScheduleRepository
 */
class AudienceAdminCalendar {

	/**
	 * Menu slug prefix.
	 *
	 * @var string
	 */
	private string $menu_slug;

	/**
	 * The Environments screen, rendered as this page's second view (#1761).
	 *
	 * @var AudienceAdminEnvironment|null
	 */
	private ?AudienceAdminEnvironment $environment;

	/**
	 * Constructor.
	 *
	 * @param string                        $menu_slug   The menu slug prefix.
	 * @param AudienceAdminEnvironment|null $environment The Environments view, when the page hosts it.
	 */
	public function __construct( string $menu_slug, ?AudienceAdminEnvironment $environment = null ) {
		$this->menu_slug   = $menu_slug;
		$this->environment = $environment;
	}

	/**
	 * Whether this request shows the Environments view.
	 *
	 * @return bool
	 */
	private function is_environments_view(): bool {
		return null !== $this->environment && $this->environment->is_own_request();
	}

	/**
	 * Render calendars page
	 *
	 * @return void
	 */
	public function render_page(): void {
		$action = RequestInput::get_get_string( 'action', 'list' );
		$id     = RequestInput::get_get_int( 'id' );

		// The add/edit form is a screen of boxed sections (`.ffc-boxed`); the
		// list keeps the plain list-table screen.
		$boxed = in_array( $action, array( 'new', 'edit' ), true );
		?>
		<div class="wrap ffc-admin-page ffc-page-scheduling-calendars <?php echo $boxed ? 'ffc-boxed' : ''; ?>">
			<?php
			if ( null !== $this->environment && $this->is_environments_view() ) {
				// The second view of this page (#1761); its add/edit form is
				// boxed by the same `action` rule as the calendar's.
				$this->environment->render_view();
			} else {
				switch ( $action ) {
					case 'new':
					case 'edit':
						$this->render_form( $id );
						break;
					default:
						$this->render_list();
				}
			}
			?>
		</div>
		<?php
	}

	/**
	 * Add a closed date to a calendar (#2243).
	 *
	 * A date the calendar already closes is refused with a message; the
	 * repository's unique key refused it before, and the screen said it was
	 * added. A date that holds active bookings is not saved until the
	 * request confirms it: the Closed dates tab lists those bookings, and the
	 * confirmation saves the date and cancels each of them, telling their
	 * participants.
	 *
	 * @param int    $schedule_id  Calendar ID.
	 * @param string $holiday_date Date (Y-m-d).
	 * @param string $description  Description, may be empty.
	 * @param string $kind         Closed-date kind.
	 * @return void
	 */
	private function add_holiday( int $schedule_id, string $holiday_date, string $description, string $kind ): void {
		if ( ! empty( AudienceEnvironmentRepository::get_holidays( $schedule_id, $holiday_date, $holiday_date ) ) ) {
			add_settings_error( 'ffc_audience', 'ffc_message', __( 'Not added: this calendar already closes on that date.', 'ffcertificate' ), 'error' );
			return;
		}

		$bookings = AudienceClosedDay::bookings_on( $holiday_date, $schedule_id );
		if ( ! empty( $bookings ) && ! AudienceClosedDay::confirmed() ) {
			AudienceClosedDay::hold(
				$holiday_date,
				$kind,
				$description,
				$bookings,
				array(
					'ffc_action'          => 'add_holiday',
					'ffc_holiday_nonce'   => wp_create_nonce( 'add_holiday' ),
					'schedule_id'         => (string) $schedule_id,
					'holiday_date'        => $holiday_date,
					'holiday_description' => $description,
					'holiday_kind'        => $kind,
				)
			);
			return;
		}

		if ( ! AudienceEnvironmentRepository::add_holiday( $schedule_id, $holiday_date, $description, $kind ) ) {
			add_settings_error( 'ffc_audience', 'ffc_message', __( 'Not added: the date is invalid or this calendar already closes on it.', 'ffcertificate' ), 'error' );
			return;
		}

		$cancelled = AudienceClosedDay::cancel_bookings( $bookings, $holiday_date, $description );
		$message   = 0 === $cancelled
			? __( 'Holiday added successfully.', 'ffcertificate' )
			/* translators: %d: number of bookings cancelled */
			: sprintf( _n( 'Holiday added. %d booking was cancelled and its participants were e-mailed.', 'Holiday added. %d bookings were cancelled and their participants were e-mailed.', $cancelled, 'ffcertificate' ), $cancelled );
		add_settings_error( 'ffc_audience', 'ffc_message', $message, 'success' );
	}

	/**
	 * What keeps a calendar from being deleted: its environments, of any
	 * status, and the bookings made in them (#2243).
	 *
	 * @param int $schedule_id Calendar ID.
	 * @return array{environments: int, bookings: int}
	 */
	private static function delete_blockers( int $schedule_id ): array {
		return array(
			'environments' => AudienceEnvironmentRepository::count( array( 'schedule_id' => $schedule_id ) ),
			'bookings'     => AudienceBookingReader::count_filtered( array( 'schedule_id' => $schedule_id ) ),
		);
	}

	/**
	 * Render calendars list
	 *
	 * The list top of the admin layout (#2498): the screen's actions beside
	 * the title, the labelled filters in a card, the count, the on/off switch
	 * in the Status column and the row actions as buttons.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$status     = RequestInput::get_get_key( 'status' );
		$visibility = RequestInput::get_get_key( 'visibility' );
		$search     = RequestInput::get_get_string( 's' );
		$status     = in_array( $status, array( 'active', 'inactive' ), true ) ? $status : '';
		$visibility = in_array( $visibility, array( 'public', 'private' ), true ) ? $visibility : '';

		$schedules = AudienceScheduleRepository::get_all(
			array(
				'orderby'    => 'name',
				'status'     => '' !== $status ? $status : null,
				'visibility' => '' !== $visibility ? $visibility : null,
			)
		);
		if ( '' !== $search ) {
			$schedules = array_values(
				array_filter(
					$schedules,
					static fn( $schedule ): bool => false !== mb_stripos( (string) $schedule->name, $search )
				)
			);
		}

		$list_url = admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars' );
		$add_url  = $list_url . '&action=new';
		// Row actions render only for the cap handle_actions() checks (#1769).
		$can_manage = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' );
		$can_delete = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_delete_audiences' );

		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Audience Calendars', 'ffcertificate' ); ?></h1>
		<?php
		if ( $can_manage ) {
			\FreeFormCertificate\Core\AdminUI::render_button(
				array(
					'label'    => __( 'New calendar', 'ffcertificate' ),
					'category' => 'create',
					'icon'     => 'plus',
					'href'     => $add_url,
				)
			);
		}
		// The page's second view (#1761), a button beside the title (#2498).
		if ( null !== $this->environment ) {
			\FreeFormCertificate\Core\AdminUI::render_button(
				array(
					'label' => AudienceScheduleRepository::get_environment_label(),
					'icon'  => 'building',
					'href'  => AudienceAdminEnvironment::view_url( $this->menu_slug ),
				)
			);
		}
		?>
		<hr class="wp-header-end">

		<?php \FreeFormCertificate\Core\AdminNotice::settings_errors( 'ffc_audience' ); ?>

		<form method="get" class="ffc-list">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->menu_slug . '-calendars' ); ?>" />
			<div class="ffc-list-filters">
				<div class="ffc-list-filters__field">
					<label class="ffc-list-filters__label" for="ffc-calendar-status-filter"><?php esc_html_e( 'Status', 'ffcertificate' ); ?></label>
					<select name="status" id="ffc-calendar-status-filter">
						<option value="" <?php selected( $status, '' ); ?>><?php esc_html_e( 'All statuses', 'ffcertificate' ); ?></option>
						<option value="active" <?php selected( $status, 'active' ); ?>><?php esc_html_e( 'Active', 'ffcertificate' ); ?></option>
						<option value="inactive" <?php selected( $status, 'inactive' ); ?>><?php esc_html_e( 'Inactive', 'ffcertificate' ); ?></option>
					</select>
				</div>
				<div class="ffc-list-filters__field">
					<label class="ffc-list-filters__label" for="ffc-calendar-visibility-filter"><?php esc_html_e( 'Visibility', 'ffcertificate' ); ?></label>
					<select name="visibility" id="ffc-calendar-visibility-filter">
						<option value="" <?php selected( $visibility, '' ); ?>><?php esc_html_e( 'All', 'ffcertificate' ); ?></option>
						<option value="public" <?php selected( $visibility, 'public' ); ?>><?php esc_html_e( 'Public', 'ffcertificate' ); ?></option>
						<option value="private" <?php selected( $visibility, 'private' ); ?>><?php esc_html_e( 'Private', 'ffcertificate' ); ?></option>
					</select>
				</div>
				<div class="ffc-list-filters__field">
					<label class="ffc-list-filters__label" for="ffc-calendar-search"><?php esc_html_e( 'Search', 'ffcertificate' ); ?></label>
					<input type="search" id="ffc-calendar-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Name', 'ffcertificate' ); ?>" />
				</div>
				<div class="ffc-list-filters__actions">
					<?php
					\FreeFormCertificate\Core\AdminUI::render_button(
						array(
							'label' => __( 'Filter', 'ffcertificate' ),
							'icon'  => 'filter',
							'type'  => 'submit',
						)
					);
					if ( '' !== $status || '' !== $visibility || '' !== $search ) {
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label' => __( 'Clear', 'ffcertificate' ),
								'icon'  => 'eraser',
								'href'  => $list_url,
							)
						);
					}
					?>
				</div>
			</div>
		</form>

		<div class="tablenav top">
			<div class="tablenav-pages one-page">
				<span class="displaying-num">
					<?php
					/* translators: %s: number of calendars */
					echo esc_html( sprintf( _n( '%s calendar', '%s calendars', count( $schedules ), 'ffcertificate' ), number_format_i18n( count( $schedules ) ) ) );
					?>
				</span>
			</div>
			<br class="clear">
		</div>

		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col" class="column-name"><?php esc_html_e( 'Name', 'ffcertificate' ); ?></th>
					<th scope="col" class="column-shortcode"><?php esc_html_e( 'Shortcode', 'ffcertificate' ); ?></th>
					<th scope="col" class="column-visibility"><?php esc_html_e( 'Visibility', 'ffcertificate' ); ?></th>
					<th scope="col" class="column-environments"><?php echo esc_html( AudienceScheduleRepository::get_environment_label() ); ?></th>
					<th scope="col" class="column-status"><?php esc_html_e( 'Status', 'ffcertificate' ); ?></th>
					<th scope="col" class="column-actions"><?php esc_html_e( 'Actions', 'ffcertificate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $schedules ) ) : ?>
					<tr>
						<td colspan="6"><?php esc_html_e( 'No calendars found.', 'ffcertificate' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $schedules as $schedule ) : ?>
						<?php
						$env_count = AudienceEnvironmentRepository::count( array( 'schedule_id' => $schedule->id ) );
						$edit_url  = $list_url . '&action=edit&id=' . $schedule->id;
						$is_active = ( 'active' === $schedule->status );
						?>
						<tr>
							<td class="column-name">
								<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $schedule->name ); ?></a></strong>
								<?php if ( $schedule->description ) : ?>
									<p class="description"><?php echo esc_html( wp_trim_words( $schedule->description, 15 ) ); ?></p>
								<?php endif; ?>
							</td>
							<td class="column-shortcode">
								<?php \FreeFormCertificate\Core\AdminUI::render_shortcode_copy( '[ffc_audience schedule_id="' . (int) $schedule->id . '"]' ); ?>
							</td>
							<td class="column-visibility">
								<?php echo 'public' === $schedule->visibility ? esc_html__( 'Public', 'ffcertificate' ) : esc_html__( 'Private', 'ffcertificate' ); ?>
							</td>
							<td class="column-environments">
								<?php // The count opens this calendar's environments (#1761). ?>
								<a href="<?php echo esc_url( AudienceAdminEnvironment::view_url( $this->menu_slug, '&schedule_id=' . $schedule->id ) ); ?>"><?php echo esc_html( (string) $env_count ); ?></a>
							</td>
							<td class="column-status">
								<?php
								// On/off is a state, so it is a switch in the Status
								// column that saves the moment it flips (#2498), as the
								// short URLs draw it; the badge follows the save.
								if ( $can_manage ) {
									self::render_status_toggle( 'audience_schedule', (int) $schedule->id, $is_active, (string) $schedule->name, 'ffc-calendar-status-' . $schedule->id );
								}
								?>
								<span id="ffc-calendar-status-<?php echo esc_attr( (string) $schedule->id ); ?>" class="ffc-audience-status ffc-audience-status-<?php echo esc_attr( $schedule->status ); ?>" data-ffc-status-on-class="ffc-audience-status-active" data-ffc-status-off-class="ffc-audience-status-inactive">
									<?php echo $is_active ? esc_html__( 'Active', 'ffcertificate' ) : esc_html__( 'Inactive', 'ffcertificate' ); ?>
								</span>
							</td>
							<td class="column-actions">
								<div class="ffc-row-buttons">
									<?php
									if ( $can_manage ) {
										\FreeFormCertificate\Core\AdminUI::render_button(
											array(
												'label' => __( 'Edit', 'ffcertificate' ),
												'icon'  => 'edit',
												'href'  => $edit_url,
											)
										);
									}
									if ( ! $is_active && $can_delete ) {
										if ( array_sum( self::delete_blockers( (int) $schedule->id ) ) > 0 ) {
											echo '<span class="description">' . esc_html__( 'In use, kept', 'ffcertificate' ) . '</span>';
										} else {
											\FreeFormCertificate\Core\AdminUI::render_button(
												array(
													'label' => __( 'Delete', 'ffcertificate' ),
													'category' => 'danger',
													'icon' => 'delete',
													'href' => wp_nonce_url( $list_url . '&action=delete&id=' . $schedule->id, 'delete_schedule_' . $schedule->id ),
													'attrs' => array( 'data-confirm' => __( 'Are you sure you want to permanently delete this calendar?', 'ffcertificate' ) ),
												)
											);
										}
									}
									?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<!-- Styles in ffc-audience-admin.css -->
		<?php
	}

	/**
	 * Print a list row's on/off switch for a record's `status` (#2498).
	 *
	 * Shared by the calendar, environment and audience lists: the switch saves
	 * through the record autosave and names the badge beside it, which follows
	 * the save once it is confirmed (`ffc-admin.js`, #1904).
	 *
	 * @param string $entity    Record autosave entity.
	 * @param int    $id        Record id.
	 * @param bool   $is_active Whether the record is active.
	 * @param string $name      The record's name, for the switch's accessible name.
	 * @param string $target    Id of the badge the switch updates.
	 * @return void
	 */
	public static function render_status_toggle( string $entity, int $id, bool $is_active, string $name, string $target ): void {
		\FreeFormCertificate\Core\AdminUI::render_toggle(
			array(
				'name'       => 'ffc_' . $entity . '_active_' . $id,
				'id'         => 'ffc-' . str_replace( '_', '-', $entity ) . '-active-' . $id,
				'checked'    => $is_active,
				'aria_label' => sprintf(
					/* translators: %s: name of the calendar, environment or audience */
					__( 'Active: %s', 'ffcertificate' ),
					$name
				),
				'data'       => array_merge(
					\FreeFormCertificate\Core\RecordAutosave::attrs( $entity, $id, 'status' ),
					array(
						'ffc-status-target' => $target,
						'ffc-status-on'     => __( 'Active', 'ffcertificate' ),
						'ffc-status-off'    => __( 'Inactive', 'ffcertificate' ),
					)
				),
			)
		);
	}

	/**
	 * Render calendar form
	 *
	 * @param int $id Schedule ID (0 for new).
	 * @return void
	 */
	private function render_form( int $id ): void {
		$schedule   = null;
		$page_title = __( 'Add New Calendar', 'ffcertificate' );

		if ( $id > 0 ) {
			$schedule = AudienceScheduleRepository::get_by_id( $id );
			if ( ! $schedule ) {
				wp_die( esc_html__( 'Calendar not found.', 'ffcertificate' ) );
			}
			$page_title = __( 'Edit Calendar', 'ffcertificate' );
		}

		$back_url = admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars' );
		// 3-state (#1777): the screen opens on `ffc_view_audiences`, and every
		// write on it — the save, the permission AJAX, the holidays — is gated
		// on `ffc_manage_audiences`. Without it the screen renders read-only.
		$can_manage = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' );

		// The vertical tabs (#1761). The last three need a saved calendar, as
		// their sections did before the tabs.
		$tabs = array(
			array(
				'key'   => 'general',
				'label' => __( 'General', 'ffcertificate' ),
				'icon'  => 'ffc-icon-calendar',
			),
			array(
				'key'   => 'notifications',
				'label' => __( 'Notifications', 'ffcertificate' ),
				'icon'  => 'ffc-icon-email',
			),
			array(
				'key'   => 'event-list',
				'label' => __( 'Event list & badges', 'ffcertificate' ),
				'icon'  => 'ffc-icon-list',
			),
			array(
				'key'   => 'post-event',
				'label' => __( 'Post-event form', 'ffcertificate' ),
				'icon'  => 'ffc-icon-award',
			),
			array(
				'key'   => 'checkin',
				'label' => __( 'Check-in', 'ffcertificate' ),
				'icon'  => 'ffc-icon-clock',
			),
		);
		if ( $id > 0 ) {
			$tabs[] = array(
				'key'   => 'environments',
				'label' => AudienceScheduleRepository::get_environment_label( $id ),
				'icon'  => 'ffc-icon-building',
			);
			$tabs[] = array(
				'key'   => 'user-access',
				'label' => __( 'User access', 'ffcertificate' ),
				'icon'  => 'ffc-icon-users',
			);
			$tabs[] = array(
				'key'   => 'closed-dates',
				'label' => __( 'Closed dates', 'ffcertificate' ),
				'icon'  => 'ffc-icon-lock',
			);
		}
		// A holiday added, edited or deleted lands back on its own tab.
		$on_holidays = 'add_holiday' === RequestInput::get_post_string( 'ffc_action' )
			|| in_array( RequestInput::get_get_string( 'message' ), array( 'holiday_deleted', 'holiday_updated', 'holiday_not_updated' ), true );
		$active      = AudienceEditorTabs::active( array_column( $tabs, 'key' ), $on_holidays ? 'closed-dates' : 'general' );
		?>
		<h1 class="wp-heading-inline"><?php echo esc_html( $page_title ); ?></h1>
		<?php
		// Back is a button beside the title on every editor (#2486).
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label' => __( 'Back to Calendars', 'ffcertificate' ),
				'icon'  => 'chevron-left',
				'href'  => $back_url,
			)
		);
		?>
		<hr class="wp-header-end">

		<?php \FreeFormCertificate\Core\AdminNotice::settings_errors( 'ffc_audience' ); ?>
		<?php if ( ! $can_manage ) : ?>
			<p class="description"><em><?php esc_html_e( 'Read-only — you can view this page but do not have permission to change it.', 'ffcertificate' ); ?></em></p>
		<?php endif; ?>

		<div class="ffc-editor">
		<div class="ffc-editor__main">
		<?php AudienceEditorTabs::open( $tabs, $active ); ?>
		<?php // One form across the first five tabs: the tabs only show and hide its panels, so one Save posts every field. ?>
		<form method="post" action="" class="ffc-form" id="ffc-schedule-form">
			<?php wp_nonce_field( 'save_schedule', 'ffc_schedule_nonce' ); ?>
			<input type="hidden" name="schedule_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<input type="hidden" name="ffc_action" value="save_schedule">

			<?php if ( ! $can_manage ) : ?>
				<?php // A disabled fieldset disables every control inside it, the autosave toggles included. ?>
				<fieldset disabled class="ffc-readonly-lock">
			<?php endif; ?>
			<?php AudienceEditorTabs::panel_open( $tabs[0], $active ); ?>
			<table class="form-table" role="presentation"><tbody>
				<?php if ( $id > 0 ) : ?>
				<tr>
					<th scope="row">
						<label><?php esc_html_e( 'Calendar ID', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<code><?php echo esc_html( (string) $id ); ?></code>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row">
						<label for="schedule_name"><?php esc_html_e( 'Name', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
					</th>
					<td>
						<input type="text" name="schedule_name" id="schedule_name" class="regular-text"
								value="<?php echo esc_attr( $schedule->name ?? '' ); ?>" required>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_description"><?php esc_html_e( 'Description', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<textarea name="schedule_description" id="schedule_description" rows="3" class="large-text"><?php echo esc_textarea( $schedule->description ?? '' ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_environment_label"><?php esc_html_e( 'Environment Label', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<input type="text" name="schedule_environment_label" id="schedule_environment_label" class="regular-text"
								value="<?php echo esc_attr( $schedule->environment_label ?? '' ); ?>"
								placeholder="<?php esc_attr_e( 'Environments', 'ffcertificate' ); ?>">
						<p class="description">
							<?php esc_html_e( 'Custom label for the environments of this calendar (e.g. "Rooms", "Categories", "Services"). Leave empty to use the default "Environments".', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_visibility"><?php esc_html_e( 'Visibility', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<input type="hidden" name="schedule_visibility" value="private">
						<?php
						// New calendars start public (#1757); a stored value is left as it is.
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'schedule_visibility',
								'id'      => 'schedule_visibility',
								'value'   => 'public',
								'checked' => 'public' === (string) ( $schedule->visibility ?? 'public' ),
								'label'   => __( 'Public', 'ffcertificate' ),
								'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'visibility' ),
							)
						);
						?>
						<p class="description">
							<?php esc_html_e( 'Public: visible to everyone. Private: only visible to logged-in users who belong to an audience group. Scheduling is always restricted to authorized members.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_future_days"><?php esc_html_e( 'Future Days Limit', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<input type="number" name="schedule_future_days" id="schedule_future_days" class="small-text"
								value="<?php echo esc_attr( $schedule->future_days_limit ?? '' ); ?>" min="1" max="365">
						<p class="description">
							<?php esc_html_e( 'Maximum days in advance that non-admin users can book. Leave empty for no limit.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Isolated Calendar', 'ffcertificate' ); ?></th>
					<td>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'schedule_is_isolated',
								'checked' => 1 === (int) ( $schedule->is_isolated ?? 0 ),
								'label'   => __( 'Ignore conflicts from other calendars', 'ffcertificate' ),
								'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'is_isolated' ),
							)
						);
						?>
						<p class="description">
							<?php esc_html_e( 'When enabled, audience same-day and user overlap checks only consider bookings within this calendar. Environment conflicts are always per-environment regardless of this setting.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Admin bypass', 'ffcertificate' ); ?></th>
					<td>
						<?php
						// Defaults on (#1859): a calendar saved before the toggle keeps the behaviour it had.
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'schedule_admin_bypass',
								'checked' => null === $schedule || ! isset( $schedule->admin_bypass ) || 1 === (int) $schedule->admin_bypass,
								'label'   => __( 'Let bypass holders book outside the rules', 'ffcertificate' ),
								'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'admin_bypass' ),
							)
						);
						?>
						<p class="description">
							<?php esc_html_e( 'When enabled, holders of manage_options or ffc_bypass_audiences may book on closed days and holidays, outside opening hours, in the past and beyond the future days limit, and over an existing booking, each time after confirming a warning that lists every rule the booking breaks. Disable this to apply every rule to them too.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_status"><?php esc_html_e( 'Status', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<input type="hidden" name="schedule_status" value="inactive">
						<?php
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'schedule_status',
								'id'      => 'schedule_status',
								'value'   => 'active',
								'checked' => 'active' === (string) ( $schedule->status ?? 'active' ),
								'label'   => __( 'Active', 'ffcertificate' ),
								'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'status' ),
							)
						);
						?>
					</td>
				</tr>
			</tbody></table>
			<?php AudienceEditorTabs::panel_close(); ?>
			<?php AudienceEditorTabs::panel_open( $tabs[1], $active ); ?>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Notifications', 'ffcertificate' ); ?></th>
					<td>
						<?php \FreeFormCertificate\Core\EmailDisabledNotice::render(); ?>
						<div>
							<p>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'    => 'schedule_notify_booking',
										'checked' => 1 === (int) ( $schedule->notify_on_booking ?? 1 ),
										'label'   => __( 'Send email on new booking', 'ffcertificate' ),
										'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'notify_on_booking' ),
									)
								);
								?>
							</p>
							<p>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'    => 'schedule_notify_cancel',
										'checked' => 1 === (int) ( $schedule->notify_on_cancellation ?? 1 ),
										'label'   => __( 'Send email on cancellation', 'ffcertificate' ),
										'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'notify_on_cancellation' ),
									)
								);
								?>
							</p>
							<p>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'    => 'schedule_include_ics',
										'checked' => 1 === (int) ( $schedule->include_ics ?? 0 ),
										'label'   => __( 'Include .ics calendar file in emails', 'ffcertificate' ),
										'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'include_ics' ),
									)
								);
								?>
							</p>
							<p>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'    => 'schedule_notify_admin_booking',
										'checked' => 1 === (int) ( $schedule->notify_admin_on_booking ?? 0 ),
										'label'   => __( 'Also notify admin on new booking', 'ffcertificate' ),
										'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'notify_admin_on_booking' ),
									)
								);
								?>
							</p>
							<p>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'    => 'schedule_notify_admin_cancel',
										'checked' => 1 === (int) ( $schedule->notify_admin_on_cancellation ?? 0 ),
										'label'   => __( 'Also notify admin on cancellation', 'ffcertificate' ),
										'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'notify_admin_on_cancellation' ),
									)
								);
								?>
							</p>
							<p>
								<label for="schedule_admin_emails"><?php esc_html_e( 'Admin recipient(s)', 'ffcertificate' ); ?></label><br>
								<input type="text" id="schedule_admin_emails" name="schedule_admin_emails" class="regular-text" value="<?php echo esc_attr( $schedule->admin_notification_emails ?? '' ); ?>">
								<span class="description"><?php esc_html_e( 'Comma-separated email addresses for the admin notifications above. Leave empty to use the site admin email.', 'ffcertificate' ); ?></span>
							</p>
						</div>
					</td>
				</tr>
			</tbody></table>
			<?php AudienceEditorTabs::panel_close(); ?>
			<?php AudienceEditorTabs::panel_open( $tabs[2], $active ); ?>
			<table class="form-table" role="presentation"><tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Booking Form', 'ffcertificate' ); ?></th>
					<td>
						<div class="ffc-control-toggle-stack">
						<?php
						// The shape of a booking this calendar accepts (#2404). Both
						// default to on, which is the form every calendar had before.
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'        => 'schedule_allow_multi_day',
								'checked'     => 1 === (int) ( $schedule->allow_multi_day ?? 1 ),
								'label'       => __( 'Allow bookings of several days', 'ffcertificate' ),
								'description' => __( 'Off: each booking covers one day. Weekly series stay available, since each of their dates is one day.', 'ffcertificate' ),
								'data'        => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'allow_multi_day' ),
							)
						);
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'        => 'schedule_allow_time_selection',
								'checked'     => 1 === (int) ( $schedule->allow_time_selection ?? 1 ),
								'label'       => __( 'Allow choosing the time', 'ffcertificate' ),
								'description' => __( 'Off: every booking covers the whole day, from the space\'s opening to its closing.', 'ffcertificate' ),
								'data'        => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'allow_time_selection' ),
							)
						);
						?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Event List', 'ffcertificate' ); ?></th>
					<td>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_toggle(
							array(
								'name'    => 'schedule_show_event_list',
								'checked' => 1 === (int) ( $schedule->show_event_list ?? 0 ),
								'label'   => __( 'Show event list alongside the calendar', 'ffcertificate' ),
								'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'show_event_list' ),
							)
						);
						?>
						<br>
						<label for="schedule_event_list_position"><?php esc_html_e( 'Position', 'ffcertificate' ); ?></label>
						<select name="schedule_event_list_position" id="schedule_event_list_position">
							<option value="side" <?php selected( $schedule->event_list_position ?? 'side', 'side' ); ?>>
								<?php esc_html_e( 'Side (responsive)', 'ffcertificate' ); ?>
							</option>
							<option value="below" <?php selected( $schedule->event_list_position ?? '', 'below' ); ?>>
								<?php esc_html_e( 'Below', 'ffcertificate' ); ?>
							</option>
						</select>
						<p class="description">
							<?php esc_html_e( 'Side: appears next to the calendar on desktop, moves below on mobile. Below: always below the calendar.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_booking_label_singular"><?php esc_html_e( 'Booking Badge Label', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<div class="ffc-aud-flex-center">
							<input type="text" name="schedule_booking_label_singular" id="schedule_booking_label_singular" class="regular-text ffc-aud-maxw-160"
									value="<?php echo esc_attr( $schedule->booking_label_singular ?? '' ); ?>"
									placeholder="<?php echo esc_attr( \FreeFormCertificate\Scheduling\CalendarAppearance::cell( \FreeFormCertificate\Scheduling\CalendarAppearance::BOOKING_SINGULAR ) ); ?>">
							<span>/</span>
							<input type="text" name="schedule_booking_label_plural" id="schedule_booking_label_plural" class="regular-text ffc-aud-maxw-160"
									value="<?php echo esc_attr( $schedule->booking_label_plural ?? '' ); ?>"
									placeholder="<?php echo esc_attr( \FreeFormCertificate\Scheduling\CalendarAppearance::cell( \FreeFormCertificate\Scheduling\CalendarAppearance::BOOKING_PLURAL ) ); ?>">
						</div>
						<p class="description">
							<?php esc_html_e( 'Custom singular/plural label for the booking count shown in calendar day cells (e.g. "session" / "sessions"). Leave empty to use the name set in Calendar Colors and Labels, on the General tab of the Scheduling settings.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Calendar names', 'ffcertificate' ); ?></th>
					<td>
						<?php $this->render_calendar_names( $schedule->appearance_names ?? null ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="schedule_audience_badge_format"><?php esc_html_e( 'Audience Badge Format', 'ffcertificate' ); ?></label>
					</th>
					<td>
						<select name="schedule_audience_badge_format" id="schedule_audience_badge_format">
							<option value="name" <?php selected( $schedule->audience_badge_format ?? 'name', 'name' ); ?>>
								<?php esc_html_e( 'Name only', 'ffcertificate' ); ?>
							</option>
							<option value="parent_name" <?php selected( $schedule->audience_badge_format ?? '', 'parent_name' ); ?>>
								<?php esc_html_e( 'Parent: Name', 'ffcertificate' ); ?>
							</option>
						</select>
						<p class="description">
							<?php esc_html_e( 'How audience badges are displayed. "Name only" shows just the audience name. "Parent: Name" prefixes with the parent category when available.', 'ffcertificate' ); ?>
						</p>
					</td>
				</tr>
			</tbody></table>
			<?php AudienceEditorTabs::panel_close(); ?>
			<?php AudienceEditorTabs::panel_open( $tabs[3], $active ); ?>
			<?php self::render_post_event_fields( $schedule, $id ); ?>
			<?php AudienceEditorTabs::panel_close(); ?>
			<?php AudienceEditorTabs::panel_open( $tabs[4], $active ); ?>
			<?php self::render_checkin_fields( $schedule ); ?>
			<?php AudienceEditorTabs::panel_close(); ?>
			<?php if ( ! $can_manage ) : ?>
				</fieldset>
			<?php endif; ?>
		</form>

		<?php if ( $id > 0 ) : ?>
			<?php AudienceEditorTabs::panel_open( $tabs[5], $active ); ?>
			<?php ( new AudienceAdminEnvironment( $this->menu_slug ) )->render_calendar_tab( $id ); ?>
			<?php AudienceEditorTabs::panel_close(); ?>

			<?php AudienceEditorTabs::panel_open( $tabs[6], $active ); ?>
			<p class="description">
				<?php esc_html_e( 'Manage which users have access to this calendar and what they can do. For private calendars, only listed users can see and book. For public calendars, these permissions control who can book and cancel.', 'ffcertificate' ); ?>
			</p>

			<?php if ( $can_manage ) : ?>
			<div class="ffc-user-access-add ffc-aud-panel">
				<div class="ffc-aud-flex-end">
					<div class="ffc-aud-flex-250">
						<label for="ffc-user-search"><strong><?php esc_html_e( 'Add User', 'ffcertificate' ); ?></strong></label><br>
						<input type="text" id="ffc-user-search" class="regular-text ffc-aud-w-full" placeholder="<?php esc_attr_e( 'Search by name or email...', 'ffcertificate' ); ?>" autocomplete="off">
						<div id="ffc-user-search-results" class="ffc-aud-user-dropdown"></div>
					</div>
					<div>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label'    => __( 'Add User', 'ffcertificate' ),
								'category' => 'create',
								'icon'     => 'user-plus',
								'id'       => 'ffc-add-user-btn',
								'disabled' => true,
							)
						);
						?>
					</div>
				</div>
				<input type="hidden" id="ffc-selected-user-id" value="">
			</div>
			<?php endif; ?>

			<?php
			$permissions = AudienceScheduleRepository::get_all_permissions( $id );
			if ( ! $can_manage ) :
				self::render_permissions_read_only( $permissions );
			else :
				?>
			<table class="wp-list-table widefat fixed striped" id="ffc-permissions-table" data-schedule-id="<?php echo esc_attr( (string) $id ); ?>">
				<thead>
					<tr>
						<th class="ffc-aud-w-30pct"><?php esc_html_e( 'User', 'ffcertificate' ); ?></th>
						<th class="ffc-aud-w-15pct"><?php esc_html_e( 'Can Book', 'ffcertificate' ); ?></th>
						<th class="ffc-aud-w-15pct"><?php esc_html_e( 'Cancel Others', 'ffcertificate' ); ?></th>
						<th class="ffc-aud-w-15pct"><?php esc_html_e( 'Override Conflicts', 'ffcertificate' ); ?></th>
						<th class="ffc-aud-w-10pct"><?php esc_html_e( 'Actions', 'ffcertificate' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $permissions ) ) : ?>
						<tr id="ffc-no-permissions-row">
							<td colspan="5"><em><?php esc_html_e( 'No users have been granted access yet.', 'ffcertificate' ); ?></em></td>
						</tr>
					<?php else : ?>
						<?php
						foreach ( $permissions as $perm ) :
							$user = get_userdata( (int) $perm->user_id );
							if ( ! $user ) {
								continue;
							}
							?>
							<?php self::render_permission_row( $perm, $user ); ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<?php // Calendar permissions logic in ffc-audience-admin.js. ?>
			<?php AudienceEditorTabs::panel_close(); ?>

			<?php AudienceEditorTabs::panel_open( $tabs[7], $active ); ?>
			<p class="description"><?php esc_html_e( 'Add specific dates when the calendar will be closed (holidays, maintenance, etc.).', 'ffcertificate' ); ?></p>
			<?php AudienceClosedDay::render_pending(); ?>

			<?php if ( $can_manage ) : ?>
			<form method="post" action="" class="ffc-holiday-form ffc-aud-panel">
				<?php wp_nonce_field( 'add_holiday', 'ffc_holiday_nonce' ); ?>
				<input type="hidden" name="schedule_id" value="<?php echo esc_attr( (string) $id ); ?>">
				<input type="hidden" name="ffc_action" value="add_holiday">

				<div class="ffc-aud-flex-end">
					<div>
						<label for="holiday_date"><strong><?php esc_html_e( 'Date', 'ffcertificate' ); ?></strong></label><br>
						<input type="date" name="holiday_date" id="holiday_date" required class="ffc-aud-w-180">
					</div>
					<div>
						<span><strong><?php esc_html_e( 'Type', 'ffcertificate' ); ?></strong></span><br>
						<?php \FreeFormCertificate\Core\AdminUI::render_segmented( \FreeFormCertificate\Scheduling\ClosedDateKind::control_args( 'holiday_kind' ) ); ?>
					</div>
					<div class="ffc-aud-flex-200">
						<label for="holiday_description"><strong><?php esc_html_e( 'Description (optional)', 'ffcertificate' ); ?></strong></label><br>
						<input type="text" name="holiday_description" id="holiday_description" class="regular-text" placeholder="<?php esc_attr_e( 'e.g., Christmas Day', 'ffcertificate' ); ?>">
					</div>
					<div>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label'    => __( 'Add Holiday', 'ffcertificate' ),
								'category' => 'create',
								'icon'     => 'plus',
								'type'     => 'submit',
								'name'     => 'submit',
								'value'    => __( 'Add Holiday', 'ffcertificate' ),
							)
						);
						?>
					</div>
				</div>
			</form>
			<?php endif; ?>

			<?php
			$holidays = AudienceEnvironmentRepository::get_holidays( $id );
			if ( ! empty( $holidays ) ) :
				?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th class="ffc-aud-w-150"><?php esc_html_e( 'Date', 'ffcertificate' ); ?></th>
						<th class="ffc-aud-w-180"><?php esc_html_e( 'Type', 'ffcertificate' ); ?></th>
						<th><?php esc_html_e( 'Description', 'ffcertificate' ); ?></th>
						<?php if ( $can_manage ) : ?>
						<th class="ffc-aud-w-180"><?php esc_html_e( 'Actions', 'ffcertificate' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $holidays as $holiday ) : ?>
						<tr data-ffc-holiday-view="<?php echo esc_attr( 'cal-' . $holiday->id ); ?>">
							<td><?php echo esc_html( \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( (string) $holiday->holiday_date ) ); ?></td>
							<td><?php echo \FreeFormCertificate\Scheduling\ClosedDateKind::pill( (string) ( $holiday->kind ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() escapes its class and label. ?></td>
							<td><?php echo esc_html( $holiday->description ? $holiday->description : '—' ); ?></td>
							<?php if ( $can_manage ) : ?>
							<td>
								<?php
								$delete_url = wp_nonce_url(
									admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&action=edit&id=' . $id . '&delete_holiday=' . $holiday->id ),
									'delete_holiday_' . $holiday->id
								);
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'    => __( 'Edit', 'ffcertificate' ),
										'category' => 'neutral',
										'icon'     => 'edit',
										'type'     => 'button',
										'attrs'    => array( 'data-ffc-holiday-edit-open' => 'cal-' . $holiday->id ),
									)
								);
								// The confirm is ffc-core's delegated `[data-confirm]` (#1904),
								// not an inline onclick the family refuses.
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'    => __( 'Delete', 'ffcertificate' ),
										'category' => 'danger',
										'icon'     => 'delete',
										'href'     => $delete_url,
										'attrs'    => array( 'data-confirm' => __( 'Delete this holiday?', 'ffcertificate' ) ),
									)
								);
								?>
							</td>
							<?php endif; ?>
						</tr>
						<?php
						if ( $can_manage ) {
							$edit_row = array(
								'key'          => 'cal-' . $holiday->id,
								'colspan'      => 4,
								'action'       => 'edit_holiday',
								'nonce_action' => 'edit_holiday_' . $holiday->id,
								'nonce_name'   => 'ffc_holiday_edit_nonce',
								'hidden'       => array(
									'holiday_id'  => (int) $holiday->id,
									'schedule_id' => $id,
								),
								'date'         => (string) $holiday->holiday_date,
								'kind'         => (string) ( $holiday->kind ?? '' ),
								'description'  => (string) ( $holiday->description ?? '' ),
							);
							include FFC_PLUGIN_DIR . 'templates/admin/audience/holiday-edit-row.php';
						}
						?>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php else : ?>
				<p><em><?php esc_html_e( 'No holidays defined yet.', 'ffcertificate' ); ?></em></p>
			<?php endif; ?>
			<?php AudienceEditorTabs::panel_close(); ?>
		<?php endif; ?>
		<?php AudienceEditorTabs::close(); ?>
		</div>

		<div class="ffc-editor__side">
			<?php if ( $can_manage ) : ?>
			<div class="card">
				<h2 class="ffc-icon-save"><?php esc_html_e( 'Save', 'ffcertificate' ); ?></h2>
				<?php // Outside the form it posts, so it names the form. ?>
				<?php
				$save_label = $id > 0 ? __( 'Update Calendar', 'ffcertificate' ) : __( 'Create Calendar', 'ffcertificate' );
				\FreeFormCertificate\Core\AdminUI::render_save_button(
					$save_label,
					array(
						'icon'  => $id > 0 ? 'save' : 'plus',
						'value' => $save_label,
						'attrs' => array( 'form' => 'ffc-schedule-form' ),
					)
				);
				?>
			</div>
			<?php endif; ?>
			<?php if ( $id > 0 ) : ?>
			<div class="card">
				<h2 class="ffc-icon-code"><?php esc_html_e( 'Shortcode', 'ffcertificate' ); ?></h2>
				<?php // The list's Shortcode column draws the same cell (#1814). ?>
				<?php \FreeFormCertificate\Core\AdminUI::render_shortcode_copy( '[ffc_audience schedule_id="' . $id . '"]' ); ?>
				<p class="description">
					<?php esc_html_e( 'Use this shortcode to display the calendar on any page or post.', 'ffcertificate' ); ?>
				</p>
			</div>
			<?php endif; ?>
		</div>
		</div>

		<!-- Styles in ffc-audience-admin.css -->
		<?php
	}

	/**
	 * Print one row of the "User Access & Permissions" table.
	 *
	 * The single renderer for both the initial page render and the row the
	 * `ffc_audience_add_user_permission` AJAX handler returns, so a row added
	 * without a reload draws the same toggles (#1771).
	 *
	 * @param object $perm Permission row: `user_id`, `can_book`, `can_cancel_others`, `can_override_conflicts`.
	 * @param object $user The WordPress user (`display_name`, `user_email`).
	 * @phpstan-param object{user_id: int|numeric-string, can_book: int|numeric-string, can_cancel_others: int|numeric-string, can_override_conflicts: int|numeric-string} $perm
	 * @phpstan-param object{display_name: string, user_email: string} $user
	 * @return void
	 */
	public static function render_permission_row( object $perm, object $user ): void {
		$user_id = (string) $perm->user_id;
		$columns = array(
			'can_book'               => $perm->can_book,
			'can_cancel_others'      => $perm->can_cancel_others,
			'can_override_conflicts' => $perm->can_override_conflicts,
		);
		?>
		<tr data-user-id="<?php echo esc_attr( $user_id ); ?>">
			<td>
				<strong><?php echo esc_html( $user->display_name ); ?></strong>
				<br><span class="description"><?php echo AudienceAccountEmail::render( (int) $perm->user_id, (string) $user->user_email ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value. ?></span>
			</td>
			<?php foreach ( $columns as $column => $granted ) : ?>
				<td>
					<?php
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'        => 'ffc_perm_' . $user_id . '_' . $column,
							'input_class' => 'ffc-perm-toggle',
							'data'        => array( 'perm' => $column ),
							'checked'     => ! empty( $granted ),
						)
					);
					?>
				</td>
			<?php endforeach; ?>
			<td>
				<?php
				\FreeFormCertificate\Core\AdminUI::render_button(
					array(
						'label'    => __( 'Remove', 'ffcertificate' ),
						'category' => 'danger',
						'icon'     => 'user-minus',
						'class'    => 'ffc-remove-user-btn',
					)
				);
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Handle calendar actions (save, delete)
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_audiences' ) ) {
			return;
		}

		// The coordinator calls this on every `ffc-scheduling*` screen, and
		// `?message=` / `action=delete` mean something else on the siblings
		// (#1771): act only on the calendars screen. The Environments view
		// shares this page (#1761), and its `message` and
		// `action=delete` are AudienceAdminEnvironment's.
		if ( RequestInput::get_get_string( 'page' ) !== $this->menu_slug . '-calendars' || $this->is_environments_view() ) {
			return;
		}

		// Show feedback for redirect-based actions.
		if ( isset( $_GET['message'] ) ) {
			$msg      = RequestInput::get_get_string( 'message' );
			$messages = array(
				'created'           => __( 'Calendar created successfully.', 'ffcertificate' ),
				'created_with_form' => __( 'Calendar created successfully, with its certificate form.', 'ffcertificate' ),
				'deleted'           => __( 'Calendar deleted successfully.', 'ffcertificate' ),
				'holiday_deleted'   => __( 'Holiday deleted successfully.', 'ffcertificate' ),
				'holiday_updated'   => __( 'Holiday updated successfully.', 'ffcertificate' ),
			);
			if ( isset( $messages[ $msg ] ) ) {
				add_settings_error( 'ffc_audience', 'ffc_message', $messages[ $msg ], 'success' );
			} elseif ( 'in_use' === $msg ) {
				add_settings_error(
					'ffc_audience',
					'ffc_message',
					sprintf(
						/* translators: 1: number of environments, 2: number of bookings */
						__( 'Not deleted: the calendar still has %1$d environment(s) and %2$d booking(s). It stays inactive, so it takes no new bookings; an environment without bookings can be deleted first.', 'ffcertificate' ),
						RequestInput::get_get_int( 'environments' ),
						RequestInput::get_get_int( 'bookings' )
					),
					'error'
				);
			} elseif ( 'created_no_form' === $msg ) {
				add_settings_error( 'ffc_audience', 'ffc_message', __( 'Calendar created, but its certificate form could not be made. Create it on the Post-event form tab.', 'ffcertificate' ), 'warning' );
			} elseif ( 'holiday_not_updated' === $msg ) {
				add_settings_error( 'ffc_audience', 'ffc_message', __( 'The holiday was not changed: the date is invalid or another holiday already uses it.', 'ffcertificate' ), 'error' );
			}
		}

		// Handle save.
		if ( isset( $_POST['ffc_action'] ) && 'save_schedule' === $_POST['ffc_action'] ) {
			if ( ! wp_verify_nonce( RequestInput::get_post_string( 'ffc_schedule_nonce' ), 'save_schedule' ) ) {
				return;
			}

			$id   = RequestInput::get_post_int( 'schedule_id' );
			$data = array(
				'name'                         => RequestInput::get_post_string( 'schedule_name' ),
				'description'                  => isset( $_POST['schedule_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['schedule_description'] ) ) : '',
				'environment_label'            => isset( $_POST['schedule_environment_label'] ) ? sanitize_text_field( wp_unslash( $_POST['schedule_environment_label'] ) ) : null,
				'visibility'                   => 'public' === RequestInput::get_post_string( 'schedule_visibility', 'private' ) ? 'public' : 'private',
				'future_days_limit'            => RequestInput::get_post_optional_int( 'schedule_future_days' ),
				'notify_on_booking'            => isset( $_POST['schedule_notify_booking'] ) ? 1 : 0,
				'notify_on_cancellation'       => isset( $_POST['schedule_notify_cancel'] ) ? 1 : 0,
				'notify_admin_on_booking'      => isset( $_POST['schedule_notify_admin_booking'] ) ? 1 : 0,
				'notify_admin_on_cancellation' => isset( $_POST['schedule_notify_admin_cancel'] ) ? 1 : 0,
				'admin_notification_emails'    => isset( $_POST['schedule_admin_emails'] ) ? sanitize_text_field( wp_unslash( $_POST['schedule_admin_emails'] ) ) : null,
				'include_ics'                  => isset( $_POST['schedule_include_ics'] ) ? 1 : 0,
				'show_event_list'              => isset( $_POST['schedule_show_event_list'] ) ? 1 : 0,
				'event_list_position'          => isset( $_POST['schedule_event_list_position'] ) && in_array( $_POST['schedule_event_list_position'], array( 'side', 'below' ), true )
					? sanitize_text_field( wp_unslash( $_POST['schedule_event_list_position'] ) )
					: 'side',
				'audience_badge_format'        => isset( $_POST['schedule_audience_badge_format'] ) && in_array( $_POST['schedule_audience_badge_format'], array( 'name', 'parent_name' ), true )
					? sanitize_text_field( wp_unslash( $_POST['schedule_audience_badge_format'] ) )
					: 'name',
				'booking_label_singular'       => ! empty( $_POST['schedule_booking_label_singular'] )
					? sanitize_text_field( wp_unslash( $_POST['schedule_booking_label_singular'] ) )
					: null,
				'booking_label_plural'         => ! empty( $_POST['schedule_booking_label_plural'] )
					? sanitize_text_field( wp_unslash( $_POST['schedule_booking_label_plural'] ) )
					: null,
				'is_isolated'                  => isset( $_POST['schedule_is_isolated'] ) ? 1 : 0,
				'admin_bypass'                 => isset( $_POST['schedule_admin_bypass'] ) ? 1 : 0,
				'post_event_form_id'           => AudiencePostEventForm::is_form( RequestInput::get_post_int( 'schedule_post_event_form' ) ) ? RequestInput::get_post_int( 'schedule_post_event_form' ) : null,
				'post_event_window_days'       => AudiencePostEventForm::normalize_window( RequestInput::get_post_int( 'schedule_post_event_window_days', AudiencePostEventForm::DEFAULT_WINDOW_DAYS ) ),
				'post_event_attendees_only'    => isset( $_POST['schedule_post_event_attendees_only'] ) ? 1 : 0,
				'post_event_auto_issue'        => isset( $_POST['schedule_post_event_auto_issue'] ) ? 1 : 0,
				'allow_multi_day'              => isset( $_POST['schedule_allow_multi_day'] ) ? 1 : 0,
				'allow_time_selection'         => isset( $_POST['schedule_allow_time_selection'] ) ? 1 : 0,
				'checkin_auto'                 => isset( $_POST['schedule_checkin_auto'] ) ? 1 : 0,
				'appearance_names'             => \FreeFormCertificate\Scheduling\CalendarAppearance::encode_override( RequestInput::get_post_raw_array( 'schedule_names' ) ),
				'status'                       => RequestInput::get_post_string( 'schedule_status', 'active' ),
			);

			// The signers (#3357), position by position, merged into what the
			// calendar holds so a deactivated signer stays where it was chosen.
			$existing                             = $id > 0 ? AudienceScheduleRepository::get_by_id( $id ) : null;
			$data[ AudienceEventSigners::COLUMN ] = AudienceEventSigners::merged( $existing, AudienceEventSigners::posted( 'schedule_' ) );
			$signers_before                       = $existing->certificate_signers ?? null;

			// The window's distances (#3358). A field left empty or not a number
			// keeps what the calendar holds; a negative one is a real value.
			foreach (
				array(
					'checkin_opens_before' => null === $existing ? AudienceCheckinPolicy::NEW_CALENDAR_OPENS_BEFORE : AudienceCheckinPolicy::calendar_opens_before( $existing ),
					'checkin_closes_after' => AudienceCheckinPolicy::calendar_closes_after( $existing ),
				) as $column => $current
			) {
				$raw             = RequestInput::get_post_string( 'schedule_' . $column );
				$data[ $column ] = is_numeric( $raw ) ? AudienceCheckinPolicy::clamp_offset( (int) $raw ) : $current;
			}

			// The certificate form (#3357): made from the template chosen beside
			// Create certificate form, or from the default one for a new calendar.
			$template = AudienceCertificateForm::requested_template(
				0 === $id,
				$data['post_event_form_id'],
				RequestInput::get_post_string( 'schedule_certificate_form' ),
				RequestInput::get_post_int( 'schedule_certificate_template' )
			);

			if ( $id > 0 ) {
				if ( AudienceScheduleRepository::update( $id, $data ) && $signers_before !== $data[ AudienceEventSigners::COLUMN ] ) {
					AudienceEventSigners::log( 'schedule', $id, $data[ AudienceEventSigners::COLUMN ] );
				}
				add_settings_error( 'ffc_audience', 'ffc_message', __( 'Calendar updated successfully.', 'ffcertificate' ), 'success' );
				if ( $template > 0 ) {
					self::report_certificate_form( AudienceCertificateForm::create( $id, $template ) );
				}
			} else {
				$new_id = AudienceScheduleRepository::create( $data );
				if ( $new_id ) {
					$message = 'created';
					if ( $template > 0 ) {
						$message = is_wp_error( AudienceCertificateForm::create( (int) $new_id, $template ) ) ? 'created_no_form' : 'created_with_form';
					}
					wp_safe_redirect( admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&action=edit&id=' . $new_id . '&message=' . $message ) );
					exit;
				}
			}
		}

		// Handle delete (only inactive items can be permanently deleted).
		if ( isset( $_GET['action'] ) && 'delete' === $_GET['action'] && isset( $_GET['id'] ) ) {
			if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_delete_audiences' ) ) {
				wp_die( esc_html__( 'You do not have permission to delete calendars.', 'ffcertificate' ) );
			}
			$id = RequestInput::get_get_int( 'id' );
			if ( wp_verify_nonce( RequestInput::get_get_string( '_wpnonce' ), 'delete_schedule_' . $id ) ) {
				$schedule = AudienceScheduleRepository::get_by_id( $id );
				// A calendar that still has spaces or bookings stays, as a space
				// with bookings does (#2243): deleting the row alone orphaned them.
				$in_use = self::delete_blockers( $id );
				if ( $schedule && 'active' !== $schedule->status && array_sum( $in_use ) > 0 ) {
					wp_safe_redirect( admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&message=in_use&environments=' . $in_use['environments'] . '&bookings=' . $in_use['bookings'] ) );
					exit;
				}
				if ( $schedule && 'active' !== $schedule->status ) {
					AudienceScheduleRepository::delete( $id );
					wp_safe_redirect( admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&message=deleted' ) );
					exit;
				}
			}
		}

		// Handle add holiday.
		if ( isset( $_POST['ffc_action'] ) && 'add_holiday' === $_POST['ffc_action'] ) {
			if ( ! wp_verify_nonce( RequestInput::get_post_string( 'ffc_holiday_nonce' ), 'add_holiday' ) ) {
				return;
			}

			$schedule_id  = RequestInput::get_post_int( 'schedule_id' );
			$holiday_date = RequestInput::get_post_string( 'holiday_date' );
			$description  = RequestInput::get_post_string( 'holiday_description' );
			$kind         = RequestInput::get_post_string( 'holiday_kind' );

			if ( $schedule_id > 0 && $holiday_date ) {
				$this->add_holiday( $schedule_id, $holiday_date, $description, $kind );
			}
		}

		// Handle edit holiday (#2212): the row's own form, one nonce per row.
		if ( isset( $_POST['ffc_action'] ) && 'edit_holiday' === $_POST['ffc_action'] ) {
			$holiday_id = RequestInput::get_post_int( 'holiday_id' );
			if ( ! wp_verify_nonce( RequestInput::get_post_string( 'ffc_holiday_edit_nonce' ), 'edit_holiday_' . $holiday_id ) ) {
				return;
			}

			$schedule_id = RequestInput::get_post_int( 'schedule_id' );
			$updated     = AudienceEnvironmentRepository::update_holiday(
				$holiday_id,
				$schedule_id,
				RequestInput::get_post_string( 'holiday_edit_date' ),
				RequestInput::get_post_string( 'holiday_edit_description' ),
				RequestInput::get_post_string( 'holiday_edit_kind' )
			);

			wp_safe_redirect( admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&action=edit&id=' . $schedule_id . '&message=' . ( $updated ? 'holiday_updated' : 'holiday_not_updated' ) ) );
			exit;
		}

		// Handle delete holiday.
		if ( isset( $_GET['delete_holiday'] ) && isset( $_GET['id'] ) ) {
			$holiday_id  = RequestInput::get_get_int( 'delete_holiday' );
			$schedule_id = RequestInput::get_get_int( 'id' );
			if ( wp_verify_nonce( RequestInput::get_get_string( '_wpnonce' ), 'delete_holiday_' . $holiday_id ) ) {
				AudienceEnvironmentRepository::remove_holiday( $holiday_id );
				wp_safe_redirect( admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars&action=edit&id=' . $schedule_id . '&message=holiday_deleted' ) );
				exit;
			}
		}
	}

	/**
	 * Say whether the certificate form was made.
	 *
	 * @param int|\WP_Error $result The form id, or why it was not made.
	 */
	private static function report_certificate_form( $result ): void {
		if ( is_wp_error( $result ) ) {
			add_settings_error( 'ffc_audience', 'ffc_certificate_form', $result->get_error_message(), 'error' );
			return;
		}
		add_settings_error( 'ffc_audience', 'ffc_certificate_form', __( 'Certificate form created and set as this calendar\'s post-event form.', 'ffcertificate' ), 'success' );
	}

	/**
	 * Under the form select: a link to edit the calendar's form, or, when it
	 * has none, Create certificate form with the template to make it from
	 * (#3357). The button submits the calendar form, so the calendar is saved
	 * as it shows and the form made after.
	 *
	 * @param int $form_id The calendar's post-event form, 0 for none.
	 */
	private static function render_certificate_form_actions( int $form_id ): void {
		if ( $form_id > 0 ) {
			$link = current_user_can( 'edit_post', $form_id ) ? get_edit_post_link( $form_id, 'raw' ) : null;
			if ( is_string( $link ) && '' !== $link ) {
				echo '<p>';
				\FreeFormCertificate\Core\Button::render(
					array(
						'label'    => __( 'Edit certificate form', 'ffcertificate' ),
						'href'     => $link,
						'category' => 'neutral',
						'icon'     => 'edit',
					)
				);
				echo '</p>';
			}
			return;
		}
		$templates = CertificateTemplateLink::choosable();
		if ( array() === $templates ) {
			return;
		}
		$chosen = AudienceCertificateForm::default_template();
		?>
		<p class="ffc-aud-flex-end">
			<label for="schedule_certificate_template" class="screen-reader-text"><?php esc_html_e( 'Certificate template', 'ffcertificate' ); ?></label>
			<select name="schedule_certificate_template" id="schedule_certificate_template">
				<?php foreach ( $templates as $template_id => $title ) : ?>
					<option value="<?php echo esc_attr( (string) $template_id ); ?>" <?php selected( $chosen, $template_id ); ?>><?php echo esc_html( $title ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php
			\FreeFormCertificate\Core\Button::render(
				array(
					'label'    => __( 'Create certificate form', 'ffcertificate' ),
					'type'     => 'submit',
					'category' => 'create',
					'icon'     => 'plus',
					'name'     => 'schedule_certificate_form',
					'value'    => AudienceCertificateForm::CREATE,
				)
			);
			?>
		</p>
		<p class="description"><?php esc_html_e( 'Makes a form from the template, with the fields every certificate form requires, and sets it as this calendar\'s post-event form. The calendar is saved first.', 'ffcertificate' ); ?></p>
		<?php
	}

	/**
	 * Print the fields of the Post-event form tab (#1948).
	 *
	 * @param object|null $schedule Calendar row, null for a new calendar.
	 * @param int         $id       Calendar ID, 0 for a new calendar.
	 * @return void
	 */
	private static function render_post_event_fields( ?object $schedule, int $id ): void {
		$settings = AudiencePostEventForm::of_schedule( $schedule );
		?>
		<table class="form-table" role="presentation"><tbody>
			<tr>
				<th scope="row">
					<label for="schedule_post_event_form"><?php esc_html_e( 'Certificate form', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<?php self::render_form_select( 'schedule_post_event_form', 'schedule_post_event_form', $settings['form_id'] ); ?>
					<p class="description">
						<?php esc_html_e( 'When the last day of a booking ends, its participants are invited to this form, with their name and e-mail filled in; the CPF/RF they type is checked against their account. A booking can choose another form, or none, on its Attendance screen.', 'ffcertificate' ); ?>
					</p>
					<?php echo AudienceFormInviteMailer::missing_page_notice( $settings['form_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by missing_page_notice(). ?>
					<?php self::render_certificate_form_actions( (int) $settings['form_id'] ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Signers', 'ffcertificate' ); ?></th>
				<td>
					<?php self::render_signer_selects( 'schedule_', 'audience_schedule', $id, AudienceEventSigners::own( $schedule ), true ); ?>
					<p class="description" id="schedule_signers_help">
						<?php esc_html_e( 'Who signs the certificates of this calendar\'s events. A booking can choose its own on its Attendance screen. With no signer chosen in any position, the certificate form\'s signers apply.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="schedule_post_event_window_days"><?php esc_html_e( 'Days open', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<input type="number" name="schedule_post_event_window_days" id="schedule_post_event_window_days" class="small-text"
							value="<?php echo esc_attr( (string) $settings['window_days'] ); ?>" min="1" max="<?php echo esc_attr( (string) AudiencePostEventForm::MAX_WINDOW_DAYS ); ?>" required>
					<p class="description">
						<?php esc_html_e( 'How many days after the end of the event the invitation link works.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Attendees only', 'ffcertificate' ); ?></th>
				<td>
					<?php
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'    => 'schedule_post_event_attendees_only',
							'checked' => $settings['attendees_only'],
							'label'   => __( 'Invite only people whose attendance meets the booking\'s rule', 'ffcertificate' ),
							'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'post_event_attendees_only' ),
						)
					);
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Issue automatically', 'ffcertificate' ); ?></th>
				<td>
					<?php
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'    => 'schedule_post_event_auto_issue',
							'checked' => $settings['auto_issue'],
							'label'   => __( 'Issue the certificate of everyone whose attendance meets the rule, from their profile', 'ffcertificate' ),
							'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'audience_schedule', $id, 'post_event_auto_issue' ),
						)
					);
					?>
					<p class="description">
						<?php esc_html_e( 'Checked once an hour while the form is open. Whoever is issued is not invited; someone whose profile lacks a value the form asks for is invited instead, and completes it on their phone.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>
		</tbody></table>
		<?php
	}

	/**
	 * When the calendar's check-in windows open and close (#3358). A new
	 * calendar starts with them opening on their own, half an hour before
	 * each day starts until half an hour after it ends.
	 *
	 * @param object|null $schedule Calendar row, null for a new one.
	 * @return void
	 */
	private static function render_checkin_fields( ?object $schedule ): void {
		$auto   = null === $schedule || AudienceCheckinPolicy::calendar_opens_itself( $schedule );
		$opens  = null === $schedule ? AudienceCheckinPolicy::NEW_CALENDAR_OPENS_BEFORE : AudienceCheckinPolicy::calendar_opens_before( $schedule );
		$closes = AudienceCheckinPolicy::calendar_closes_after( $schedule );
		?>
		<table class="form-table" role="presentation"><tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'Opens on its own', 'ffcertificate' ); ?></th>
				<td>
					<?php
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'        => 'schedule_checkin_auto',
							'checked'     => $auto,
							'label'       => __( 'Open the check-in of every event at its opening time, with nobody pressing Open', 'ffcertificate' ),
							'description' => __( 'An event can change it on its Check-in tab. Closing check-in by hand keeps it closed for that day.', 'ffcertificate' ),
						)
					);
					?>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="schedule_checkin_opens_before"><?php esc_html_e( 'Opens before the start', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<input type="number" name="schedule_checkin_opens_before" id="schedule_checkin_opens_before" class="small-text"
							value="<?php echo esc_attr( (string) $opens ); ?>" min="<?php echo esc_attr( (string) -AudienceCheckinPolicy::OFFSET_MAX ); ?>" max="<?php echo esc_attr( (string) AudienceCheckinPolicy::OFFSET_MAX ); ?>" step="1" required>
					<?php esc_html_e( 'minutes', 'ffcertificate' ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="schedule_checkin_closes_after"><?php esc_html_e( 'Closes after the end', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<input type="number" name="schedule_checkin_closes_after" id="schedule_checkin_closes_after" class="small-text"
							value="<?php echo esc_attr( (string) $closes ); ?>" min="<?php echo esc_attr( (string) -AudienceCheckinPolicy::OFFSET_MAX ); ?>" max="<?php echo esc_attr( (string) AudienceCheckinPolicy::OFFSET_MAX ); ?>" step="1" required>
					<?php esc_html_e( 'minutes', 'ffcertificate' ); ?>
					<p class="description">
						<?php esc_html_e( 'Measured from each day\'s own hours, so every day of an event keeps the same distance. A negative number opens after the start or closes before the end. An event can set its own times on its Check-in tab.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>
		</tbody></table>
		<?php
	}

	/**
	 * Print the three signer selects of a calendar or a booking (#3357).
	 *
	 * @param string          $prefix     Field name prefix before `certificate_signer_N`.
	 * @param string          $entity     Record autosave entity.
	 * @param int             $id         Record id, 0 for a new calendar (no autosave).
	 * @param array<int, int> $ids        Position → signer id the record holds.
	 * @param bool            $can_edit   Whether the viewer may change them.
	 * @return void
	 */
	public static function render_signer_selects( string $prefix, string $entity, int $id, array $ids, bool $can_edit ): void {
		echo '<div class="ffc-signer-selects">';
		foreach ( $ids as $position => $chosen ) {
			$key   = AudienceEventSigners::FIELD_PREFIX . $position;
			$field = $prefix . $key;
			/* translators: %d: signer position, 1 to 3 */
			echo '<p><label for="' . esc_attr( $field ) . '">' . esc_html( sprintf( __( 'Signer %d', 'ffcertificate' ), $position ) ) . '</label><br>';
			\FreeFormCertificate\Core\CertificateSignerSelect::render(
				array(
					'name'     => $field,
					'id'       => $field,
					'chosen'   => $chosen,
					'data'     => \FreeFormCertificate\Core\RecordAutosave::attrs( $entity, $id, $key ),
					'disabled' => ! $can_edit,
				)
			);
			echo '</p>';
		}
		echo '</div>';
	}

	/**
	 * Print a select of the published certificate forms, with "None" first.
	 *
	 * @param string                $name     Field name.
	 * @param string                $field_id Field ID.
	 * @param int                   $selected Selected form ID, 0 for none.
	 * @param bool                  $disabled Whether the select is disabled.
	 * @param array<string, string> $data     `data-*` attributes (name without `data-` => value).
	 * @return void
	 */
	public static function render_form_select( string $name, string $field_id, int $selected, bool $disabled = false, array $data = array() ): void {
		$forms = get_posts(
			array(
				'post_type'      => 'ffc_form',
				'post_status'    => 'publish',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'posts_per_page' => -1,
			)
		);
		?>
		<select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $field_id ); ?>"
			<?php
			foreach ( $data as $data_name => $data_value ) {
				echo ' data-' . esc_attr( $data_name ) . '="' . esc_attr( $data_value ) . '"';
			}
			echo $disabled ? ' disabled' : '';
			?>
		>
			<option value="0"><?php esc_html_e( 'None', 'ffcertificate' ); ?></option>
			<?php
			foreach ( $forms as $form ) :
				// A copy made for one event is offered only where it is chosen (#3362).
				if ( $selected !== $form->ID && AudienceEventForm::booking_of( $form->ID ) > 0 ) {
					continue;
				}
				?>
				<option value="<?php echo esc_attr( (string) $form->ID ); ?>" <?php selected( $selected, $form->ID ); ?>><?php echo esc_html( $form->post_title ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Print the "User Access & Permissions" table for a viewer without
	 * `ffc_manage_audiences` (#1777): the same grants, as disabled toggles,
	 * with no Remove column. The table carries no `ffc-permissions-table` id,
	 * so the permission script never binds to it.
	 *
	 * @param array<int, object> $permissions Rows from AudienceScheduleRepository::get_all_permissions().
	 * @phpstan-param list<SchedulePermissionRow> $permissions
	 * @return void
	 */
	private static function render_permissions_read_only( array $permissions ): void {
		$columns = array(
			'can_book'               => __( 'Can Book', 'ffcertificate' ),
			'can_cancel_others'      => __( 'Cancel Others', 'ffcertificate' ),
			'can_override_conflicts' => __( 'Override Conflicts', 'ffcertificate' ),
		);
		?>
		<table class="wp-list-table widefat fixed striped ffc-permissions-read-only">
			<thead>
				<tr>
					<th class="ffc-aud-w-30pct"><?php esc_html_e( 'User', 'ffcertificate' ); ?></th>
					<?php foreach ( $columns as $label ) : ?>
						<th class="ffc-aud-w-15pct"><?php echo esc_html( $label ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $permissions ) ) : ?>
					<tr>
						<td colspan="4"><em><?php esc_html_e( 'No users have been granted access yet.', 'ffcertificate' ); ?></em></td>
					</tr>
				<?php endif; ?>
				<?php
				foreach ( $permissions as $perm ) :
					$user = get_userdata( (int) $perm->user_id );
					if ( ! $user ) {
						continue;
					}
					$granted = array(
						'can_book'               => $perm->can_book,
						'can_cancel_others'      => $perm->can_cancel_others,
						'can_override_conflicts' => $perm->can_override_conflicts,
					);
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( $user->display_name ); ?></strong>
							<br><span class="description"><?php echo AudienceAccountEmail::render( (int) $perm->user_id, (string) $user->user_email ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value. ?></span>
						</td>
						<?php foreach ( $columns as $column => $label ) : ?>
							<td>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_toggle(
									array(
										'name'       => 'ffc_perm_' . (string) $perm->user_id . '_' . $column,
										'checked'    => ! empty( $granted[ $column ] ),
										'disabled'   => true,
										'aria_label' => $label,
									)
								);
								?>
							</td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The calendar's own names (#2223), drawn by the partial the personal
	 * calendar editor shares. The audience calendar keeps its own booking
	 * label fields, so the partial leaves the booking names out.
	 *
	 * @param string|null $stored The schedule's `appearance_names` JSON.
	 * @return void
	 */
	private function render_calendar_names( ?string $stored ): void {
		$ffc_names_base     = 'schedule_names';
		$ffc_names          = \FreeFormCertificate\Scheduling\CalendarAppearance::clean_override( $stored ?? '' );
		$ffc_names_booking  = false;
		$ffc_names_audience = true;
		include FFC_PLUGIN_DIR . 'templates/admin/scheduling/calendar-names.php';
	}
}
