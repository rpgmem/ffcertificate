<?php
/**
 * AdminUserCapabilities
 *
 * Adds FFC capability management to WordPress user edit page.
 * Allows admins to toggle certificate and appointment capabilities per user.
 *
 * @package FreeFormCertificate\Admin
 * @since 4.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin User Capabilities.
 */
class AdminUserCapabilities {

	/**
	 * Per-request snapshot of the FFC preset roles each user held just before a
	 * native profile save, keyed by user ID. Populated by {@see
	 * self::snapshot_ffc_roles()} and consumed (once) by {@see
	 * self::restore_ffc_roles()} so core's single-role `set_role()` can't drop
	 * them. Only ever holds roles the user already had — never a fresh grant.
	 *
	 * @var array<int, list<string>>
	 */
	private static array $ffc_role_snapshot = array();

	/**
	 * Initialize the class
	 */
	public static function init(): void {
		// Add capability section to user edit page.
		add_action( 'show_user_profile', array( __CLASS__, 'render_capability_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_capability_fields' ) );

		// Save capability changes.
		add_action( 'personal_options_update', array( __CLASS__, 'save_capability_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_capability_fields' ) );

		// Role assignment is applied out-of-band via AJAX (one role at a time)
		// rather than on the profile-form submit. This keeps it isolated from
		// WordPress core's `set_role` and from any third-party multi-role
		// plugin that also writes roles on the same submit — avoiding a
		// last-writer-wins conflict over role membership.
		add_action( 'wp_ajax_ffc_toggle_user_role', array( __CLASS__, 'ajax_toggle_user_role' ) );

		// …but the AJAX-added role is an *additional* role, and WordPress'
		// native profile save still posts the single-role `<select name="role">`.
		// Core then runs `WP_User::set_role( $_POST['role'] )`, which COLLAPSES a
		// multi-role user to that one role — silently dropping the FFC role the
		// chip just added. Guard against it: snapshot the user's FFC preset roles
		// before core processes the form (`personal_options_update` /
		// `edit_user_profile_update` fire *before* `edit_user()`), then re-apply
		// them on `profile_update` (fires *after* `set_role()`). Priority 5 so the
		// snapshot is taken before any other handler can mutate roles.
		add_action( 'personal_options_update', array( __CLASS__, 'snapshot_ffc_roles' ), 5 );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'snapshot_ffc_roles' ), 5 );
		add_action( 'profile_update', array( __CLASS__, 'restore_ffc_roles' ), 5 );

		// Enqueue scripts on user profile pages.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
	}

	/**
	 * Enqueue scripts on user profile pages
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 */
	public static function enqueue_scripts( string $hook_suffix ): void {
		if ( 'user-edit.php' !== $hook_suffix && 'profile.php' !== $hook_suffix ) {
			return;
		}
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		// ffc-common.css carries the .ffc-control-toggle switch styles reused by the
		// capability rows; ffc-user-permissions.css adds the grouped-card
		// layout, slug chips, origin badges and search/preset toolbar.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-user-permissions' );
		// Grant all asks through the plugin's dialog, in ffc-core (#2340).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core' );
		wp_enqueue_script(
			'ffc-user-capabilities',
			FFC_PLUGIN_URL . "assets/js/ffc-user-capabilities{$s}.js",
			array( 'ffc-core' ),
			FFC_VERSION,
			true
		);

		// The target user: own profile (profile.php) or another user
		// (user-edit.php?user_id=N). Mirrors how core resolves it.
		$target_id = 'user-edit.php' === $hook_suffix
			? ( RequestInput::get_get_int( 'user_id' ) )
			: get_current_user_id();

		$presets  = self::ffc_preset_roles();
		$assigned = array();
		$user     = $target_id > 0 ? get_userdata( $target_id ) : false;
		if ( $user instanceof \WP_User ) {
			$assigned = array_values( array_intersect( (array) $user->roles, array_keys( $presets ) ) );
		}

		$role_caps   = array();
		$role_labels = array();
		foreach ( $presets as $slug => $def ) {
			$role_caps[ $slug ]   = $def['caps'];
			$role_labels[ $slug ] = $def['label'];
		}

		wp_localize_script(
			'ffc-user-capabilities',
			'ffcUserPerms',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'ffc_toggle_user_role' ),
				'userId'     => $target_id,
				'roleCaps'   => $role_caps,
				'roleLabels' => $role_labels,
				'assigned'   => $assigned,
				'userName'   => $user instanceof \WP_User ? $user->display_name : '',
				'i18n'       => array(
					'error'         => __( 'Could not update the role. Please reload and try again.', 'ffcertificate' ),
					// Reason-specific messages so a failure is diagnosable instead
					// of always reading as a nonce problem.
					'errNonce'      => __( 'Your session or security token expired. Reload the page and try again.', 'ffcertificate' ),
					'errAdmin'      => __( 'This user is a WordPress administrator — only the FFC Administrator role can be assigned to them. Grant that role, or remove their WordPress administrator role first.', 'ffcertificate' ),
					'errRole'       => __( 'That role cannot be assigned from this screen.', 'ffcertificate' ),
					'errForbidden'  => __( 'You do not have permission to change this user’s roles.', 'ffcertificate' ),
					'errUser'       => __( 'User not found. Reload the page and try again.', 'ffcertificate' ),
					'errNetwork'    => __( 'Network error. Please check your connection and try again.', 'ffcertificate' ),
					'user'          => __( 'User', 'ffcertificate' ),
					'role'          => __( 'Role', 'ffcertificate' ),
					'none'          => __( '—', 'ffcertificate' ),
					/* translators: %s: role name, or a comma-separated list of role names */
					'grantedBy'     => __( 'From the role %s. To remove it, change the role or edit the role itself.', 'ffcertificate' ),
					/* translators: 1: number of capabilities, 2: the person's name */
					'grantAllTitle' => __( 'Grant all %1$d capabilities to %2$s?', 'ffcertificate' ),
					'grantAllIntro' => __( 'Some of them reach personal data or delete records:', 'ffcertificate' ),
					/* translators: %d: number of capabilities */
					'grantAllAgree' => __( 'Grant all %d', 'ffcertificate' ),
					'cancel'        => __( 'Cancel', 'ffcertificate' ),
				),
			)
		);
	}

	/**
	 * Render capability management fields on user profile page
	 *
	 * @param \WP_User $user User object.
	 * @return void
	 */
	public static function render_capability_fields( \WP_User $user ): void {
		// Only show for admins.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// WordPress administrators no longer receive FFC caps automatically
		// (#739) — access now comes from the `ffc_administrator` role. The
		// per-cap checkboxes are noise for them (and saving them could deny a
		// role-level grant), but they still need to be granted or revoked that
		// aggregator role. So render only the role presets for admins.
		// Moved under the WordPress Role select by the script; it asks what a
		// role change does to the FFC roles (#2340).
		self::render_demotion_prompt( $user );

		if ( user_can( $user->ID, 'manage_options' ) ) {
			// No per-capability fields here, and no marker: the save then
			// leaves this account's per-user grants as they are (#2340).
			wp_nonce_field( 'ffc_user_capabilities', 'ffc_capabilities_nonce' );
			echo '<h2>' . esc_html__( 'FFC Permissions', 'ffcertificate' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'This user is a WordPress administrator. Assign the FFC Administrator role to grant full plugin access — administrators are no longer given FFC capabilities automatically.', 'ffcertificate' ) . '</p>';
			echo '<div class="ffc-cap-panel">';
			self::render_role_presets( $user );
			echo '</div>';
			return;
		}

		// Shown for an end user, anyone holding an FFC role, and anyone with
		// per-user FFC access (#2340): a module role used to hide the panel.
		$ffc_roles = array_keys( \FreeFormCertificate\UserDashboard\RoleRegistrar::ffc_managed_role_labels() );
		if ( ! in_array( 'ffc_end_user', $user->roles, true )
			&& array() === array_intersect( (array) $user->roles, $ffc_roles )
			&& ! self::has_any_ffc_capability( $user->ID ) ) {
			return;
		}

		// Add nonce, and the marker that says the per-capability fields and
		// the audience checklist were drawn, so the save may read their absence
		// as "unchecked" (#2340).
		wp_nonce_field( 'ffc_user_capabilities', 'ffc_capabilities_nonce' );
		echo '<input type="hidden" name="ffc_cap_fields_rendered" value="1">';

		echo '<h2>' . esc_html__( 'FFC Permissions', 'ffcertificate' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Manage which FFC features this user can access. These are granted per user, on top of the role permissions.', 'ffcertificate' ) . '</p>';

		echo '<div class="ffc-cap-panel">';
		self::render_context_summary( $user );
		\FreeFormCertificate\Core\AdminNotice::callout(
			'info',
			esc_html__( 'The role buttons above save as soon as you click them. The capability switches below, like the rest of the profile, save with Update Profile.', 'ffcertificate' ),
			array( 'classes' => array( 'ffc-cap-save-note' ) )
		);
		self::render_toolbar();
		self::render_groups( $user );
		echo '</div>';
	}

	/**
	 * Read-only context: the user's role(s) and audience memberships.
	 *
	 * Neither is edited here by design — the role uses WordPress' native
	 * selector on the same screen, and audience membership is managed on the
	 * dedicated Audiences page. Surfacing them gives the admin the context to
	 * read the per-cap origin badges ("Role" vs "User") correctly.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	private static function render_context_summary( \WP_User $user ): void {
		echo '<div class="ffc-cap-context">';

		// Roles — assignable FFC preset chips (applied immediately via AJAX).
		self::render_role_presets( $user );

		// Audiences — editable membership checklist.
		self::render_audience_membership( $user );

		echo '</div>';
	}

	/**
	 * Render the FFC role chips as assignable presets.
	 *
	 * Each chip is a preset that grants a bundle of capabilities; toggling it
	 * assigns/removes the role for *this* user (immediately, via AJAX — see
	 * {@see self::ajax_toggle_user_role()}) and the capability grid below
	 * recomputes live, marking role-granted caps as "Role". The role
	 * *definition* (which caps a role contains) is global and read-only here.
	 *
	 * Non-FFC roles the user holds (e.g. `subscriber`) are shown muted, for
	 * context — they're managed by WordPress / other plugins, never here.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	private static function render_role_presets( \WP_User $user ): void {
		$presets    = self::ffc_preset_roles();
		$user_roles = (array) $user->roles;

		// A WordPress administrator can only be assigned the aggregator role
		// (#739): the server refuses every other FFC role for a `manage_options`
		// user (`ajax_toggle_user_role()` → 409 `cannot_edit_admin`). Mirror that
		// policy in the UI so the admin isn't offered chips that always fail —
		// render the non-aggregator presets disabled (skipping the ones they
		// don't already hold) instead of clickable.
		$target_is_admin = user_can( $user->ID, 'manage_options' );

		echo '<div class="ffc-cap-context-item ffc-cap-roles">';
		echo '<span class="ffc-cap-context-label">' . esc_html__( 'Roles (presets)', 'ffcertificate' ) . '</span>';

		if ( empty( $presets ) ) {
			echo '<span class="ffc-cap-context-val"><em>' . esc_html__( 'No FFC roles available.', 'ffcertificate' ) . '</em></span>';
		} else {
			$admin_hint = __( 'This user is a WordPress administrator — only the FFC Administrator role can be assigned. Remove their WordPress administrator role to assign granular FFC roles.', 'ffcertificate' );

			echo '<div class="ffc-cap-role-chips" role="group" aria-label="' . esc_attr__( 'FFC roles', 'ffcertificate' ) . '">';
			foreach ( $presets as $slug => $def ) {
				$assigned   = in_array( $slug, $user_roles, true );
				$assignable = ! $target_is_admin || 'ffc_administrator' === $slug;

				// Non-assignable chip the user doesn't hold anyway → omit it
				// entirely (it would only ever 409); keep held ones visible but
				// disabled so their state is still shown.
				if ( ! $assignable && ! $assigned ) {
					continue;
				}

				printf(
					'<button type="button" class="ffc-cap-role%1$s%6$s" data-ffc-role="%2$s" aria-pressed="%3$s"%7$s%8$s>'
						. '<span class="ffc-cap-role-mark" aria-hidden="true"></span>'
						. '<span class="ffc-cap-role-nm">%4$s</span>'
						. '<span class="ffc-cap-role-ct">%5$s</span>'
						. '</button>',
					$assigned ? ' is-on' : '',
					esc_attr( $slug ),
					$assigned ? 'true' : 'false',
					esc_html( $def['label'] ),
					esc_html(
						sprintf(
							/* translators: %d: number of capabilities the role grants */
							_n( '%d cap', '%d caps', count( $def['caps'] ), 'ffcertificate' ),
							count( $def['caps'] )
						)
					),
					$assignable ? '' : ' is-disabled',
					$assignable ? '' : ' disabled',
					$assignable ? '' : ' title="' . esc_attr( $admin_hint ) . '"'
				);
			}
			echo '</div>';

			// Non-FFC roles shown read-only for context.
			$other = array_values( array_diff( $user_roles, array_keys( $presets ) ) );
			if ( ! empty( $other ) ) {
				echo '<span class="ffc-cap-role-other">' . esc_html__( 'Other roles:', 'ffcertificate' ) . ' ';
				foreach ( $other as $role_slug ) {
					echo '<span class="ffc-cap-chip ffc-cap-chip--muted">' . esc_html( self::role_label( (string) $role_slug ) ) . '</span> ';
				}
				echo '</span>';
			}
		}

		echo '<span class="ffc-cap-context-hint">' . esc_html__( 'Hover a role to see what it grants. Assigning a role applies immediately and affects only this user; it does not send an e-mail.', 'ffcertificate' ) . '</span>';
		echo '</div>';
	}

	/**
	 * Render the editable audience-membership checklist.
	 *
	 * Lists every *active* audience as a checkbox (pre-checked when the user
	 * is a member). Submitting the profile form syncs membership via
	 * {@see self::sync_audience_membership()}. Only active audiences are
	 * shown, so a membership in an inactive audience is never touched here.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	private static function render_audience_membership( \WP_User $user ): void {
		$all_active = self::active_audiences();
		$member_ids = self::user_audience_ids( $user->ID );

		echo '<div class="ffc-cap-context-item ffc-cap-audiences">';
		echo '<span class="ffc-cap-context-label">' . esc_html__( 'Audiences', 'ffcertificate' ) . '</span>';

		if ( empty( $all_active ) ) {
			echo '<span class="ffc-cap-context-val"><em>' . esc_html__( 'No audiences defined yet.', 'ffcertificate' ) . '</em></span>';
		} else {
			echo '<div class="ffc-cap-audience-list" role="group" aria-label="' . esc_attr__( 'Audience membership', 'ffcertificate' ) . '">';
			foreach ( $all_active as $audience ) {
				$aid     = (int) $audience->id;
				$name    = (string) $audience->name;
				$color   = isset( $audience->color ) ? (string) $audience->color : '';
				$checked = in_array( $aid, $member_ids, true );

				echo '<label class="ffc-cap-aud">';
				echo '<input type="checkbox" name="ffc_audience[]" value="' . esc_attr( (string) $aid ) . '"' . ( $checked ? ' checked' : '' ) . '>';
				if ( '' !== $color ) {
					echo '<span class="ffc-cap-aud-dot" style="--ffc-cap-chip-color:' . esc_attr( $color ) . '"></span>';
				}
				echo '<span class="ffc-cap-aud-name">' . esc_html( $name ) . '</span>';
				echo '</label>';
			}
			echo '</div>';
		}

		printf(
			'<a class="ffc-cap-context-hint" href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=ffc-scheduling-audiences' ) ),
			esc_html__( 'Open the Audiences screen →', 'ffcertificate' )
		);
		echo '</div>';
	}

	/**
	 * Search box + grant/revoke-all preset buttons.
	 *
	 * @return void
	 */
	private static function render_toolbar(): void {
		echo '<div class="ffc-cap-toolbar">';
		printf(
			'<input type="search" class="ffc-cap-search" placeholder="%1$s" aria-label="%2$s">',
			esc_attr__( 'Search permission or slug…', 'ffcertificate' ),
			esc_attr__( 'Search permissions', 'ffcertificate' )
		);
		echo '<span class="ffc-cap-presets">';
		$presets = \FreeFormCertificate\Core\Button::html(
			array(
				'label' => __( 'Grant all', 'ffcertificate' ),
				'icon'  => 'checkmark',
				'attrs' => array( 'data-ffc-preset' => 'all' ),
			)
		) . \FreeFormCertificate\Core\Button::html(
			array(
				'label' => __( 'Revoke all', 'ffcertificate' ),
				'icon'  => 'cross',
				'attrs' => array( 'data-ffc-preset' => 'none' ),
			)
		);
		echo $presets; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Button::html() escapes every value.
		echo '</span>';
		echo '</div>';
	}

	/**
	 * Render every capability group as a collapsible card.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	private static function render_groups( \WP_User $user ): void {
		$user_caps  = $user->caps;
		$role_union = self::user_role_caps_union( $user );

		$prev_level = null;
		foreach ( \FreeFormCertificate\UserDashboard\CapabilityCatalog::groups() as $group ) {
			$is_admin = 'admin' === $group['level'];
			$total    = count( $group['caps'] );

			// Section divider between the self-service and administration tiers.
			if ( $group['level'] !== $prev_level ) {
				echo '<h3 class="ffc-cap-section">' . esc_html( \FreeFormCertificate\UserDashboard\CapabilityCatalog::level_section_label( (string) $group['level'] ) ) . '</h3>';
				$prev_level = $group['level'];
			}

			// Build the rows first so the header can show a live granted count.
			$rows    = '';
			$granted = 0;
			foreach ( $group['caps'] as $slug => $meta ) {
				$granted_user = ! empty( $user_caps[ $slug ] );
				// Role precedence: a cap a role grants is locked/"Role" even if a
				// redundant per-user override also exists (matches the live JS
				// recompute when chips are toggled).
				$by_role = in_array( (string) $slug, $role_union, true );
				$origin  = $by_role ? 'role' : ( $granted_user ? 'user' : 'none' );
				if ( 'none' !== $origin ) {
					++$granted;
				}
				$rows .= self::render_cap_row( (string) $slug, $meta, (string) $group['key'], $granted_user, $origin, $by_role ? self::granting_roles( $user, (string) $slug ) : array() );
			}

			// Every group starts collapsed for easier navigation; the live
			// search auto-expands the groups that still have hits.
			printf(
				'<section class="ffc-cap-group is-collapsed" data-ffc-group="%1$s" data-ffc-hue="%2$s">',
				esc_attr( (string) $group['key'] ),
				esc_attr( \FreeFormCertificate\UserDashboard\CapabilityCatalog::group_hue( (string) $group['key'] ) )
			);

			// Header.
			echo '<button type="button" class="ffc-cap-group-h" aria-expanded="false">';
			echo '<span class="ffc-cap-caret" aria-hidden="true"></span>';
			echo '<span class="ffc-cap-gtitle">' . esc_html( (string) $group['label'] ) . '</span>';
			if ( $is_admin ) {
				echo '<span class="ffc-cap-badge-admin">' . esc_html__( 'admin', 'ffcertificate' ) . '</span>';
			}
			echo '<span class="ffc-cap-gmeta"><span class="ffc-cap-count">' . (int) $granted . '</span>/' . (int) $total . '</span>';
			echo '</button>';

			// Body.
			echo '<div class="ffc-cap-group-body">';
			echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_cap_row() returns markup whose dynamic parts are individually escaped.
			echo '</div>';

			echo '</section>';
		}
	}

	/**
	 * Render a single capability row: switch + label + description +
	 * copyable slug chip + origin badge.
	 *
	 * @param string                $slug         Capability slug.
	 * @param array<string, string> $meta         Catalog metadata (`label`, `description`).
	 * @param string                $group_key    Owning group key (for JS preset/filter hooks).
	 * @param bool                  $checked      Whether a user-level grant exists.
	 * @param string                $origin       `user` | `role` | `none`.
	 * @param array<int, string>    $roles        Names of the roles granting it, when `role`.
	 * @return string Markup with every dynamic part escaped.
	 */
	private static function render_cap_row( string $slug, array $meta, string $group_key, bool $checked, string $origin, array $roles = array() ): string {
		$label         = isset( $meta['label'] ) ? (string) $meta['label'] : $slug;
		$desc          = isset( $meta['description'] ) ? (string) $meta['description'] : '';
		$surface_badge = \FreeFormCertificate\UserDashboard\CapabilityCatalog::surface_badge_html( $meta );

		// Role-granted caps render ON but disabled: a disabled checkbox is not
		// submitted, so the profile-form save never writes a redundant per-user
		// override for something a role already grants — to change it, toggle
		// the role. User-level grants stay enabled and submittable.
		$by_role = 'role' === $origin;
		$toggle  = \FreeFormCertificate\Core\AdminUI::get_toggle(
			array(
				'name'        => 'ffc_cap_' . $slug,
				'id'          => 'ffc_cap_' . $slug,
				'checked'     => $by_role ? true : $checked,
				'disabled'    => $by_role,
				'label'       => '',
				'aria_label'  => $label,
				'class'       => $by_role ? 'ffc-cap-toggle--byrole' : '',
				'input_class' => 'ffc-cap-checkbox',
				'data'        => array( 'ffc-cap-group' => $group_key ),
			)
		);

		return sprintf(
			'<div class="ffc-cap-row" data-ffc-cap-name="%1$s" data-ffc-cap-slug="%2$s" data-ffc-user-granted="%9$s" data-ffc-tier="%11$s" data-ffc-confirm="%15$s">'
				. '<div class="ffc-cap-row-toggle">%3$s</div>'
				. '<div class="ffc-cap-row-text">'
				. '<span class="ffc-cap-row-name">%4$s%10$s</span>%12$s<span class="ffc-cap-role-tag" data-ffc-role-tag></span>'
				. '<span class="ffc-cap-row-desc">%5$s</span>'
				. '<span class="ffc-cap-why" data-ffc-why%14$s>%13$s</span>'
				. '<span class="ffc-cap-slug">%2$s%6$s</span>'
				. '</div>'
				. '<span class="ffc-cap-origin ffc-cap-origin--%7$s" data-ffc-origin>%8$s</span>'
				. '</div>',
			esc_attr( strtolower( $label . ' ' . $slug ) ),
			esc_attr( $slug ),
			$toggle,
			esc_html( $label ),
			esc_html( $desc ),
			\FreeFormCertificate\Core\Button::html(
				array(
					/* translators: %s: capability slug */
					'label'     => sprintf( __( 'Copy %s', 'ffcertificate' ), $slug ),
					'icon'      => 'copy',
					'icon_only' => true,
					'class'     => 'ffc-cap-copy',
					'attrs'     => array( 'data-ffc-copy' => $slug ),
				)
			),
			esc_attr( $origin ),
			esc_html( self::origin_label( $origin ) ),
			$checked ? '1' : '0',
			$surface_badge,
			esc_attr( \FreeFormCertificate\UserDashboard\CapabilityCatalog::cap_tier( $slug ) ),
			\FreeFormCertificate\UserDashboard\CapabilityCatalog::tier_chip( $slug ),
			esc_html( self::granted_by_text( $roles ) ),
			array() === $roles ? ' hidden' : '',
			\FreeFormCertificate\UserDashboard\CapabilityCatalog::needs_grant_confirmation( $slug ) ? '1' : '0'
		);
	}

	/**
	 * Why a role-granted switch cannot be turned off here (#2340).
	 *
	 * @param array<int, string> $roles Names of the roles granting the capability.
	 * @return string Plain text, empty when no role grants it.
	 */
	public static function granted_by_text( array $roles ): string {
		if ( array() === $roles ) {
			return '';
		}
		return sprintf(
			/* translators: %s: role name, or a comma-separated list of role names */
			__( 'From the role %s. To remove it, change the role or edit the role itself.', 'ffcertificate' ),
			implode( ', ', $roles )
		);
	}

	/**
	 * The names of the user's roles that grant a capability.
	 *
	 * @param \WP_User $user User being edited.
	 * @param string   $slug Capability slug.
	 * @return list<string>
	 */
	private static function granting_roles( \WP_User $user, string $slug ): array {
		// The same source as the lock itself (user_role_caps_union()), so the
		// row never names a role that does not lock it.
		$presets = self::ffc_preset_roles();
		$names   = array();
		foreach ( (array) $user->roles as $role_slug ) {
			if ( isset( $presets[ $role_slug ] ) && in_array( $slug, $presets[ $role_slug ]['caps'], true ) ) {
				$names[] = (string) $presets[ $role_slug ]['label'];
			}
		}
		return $names;
	}

	/**
	 * Human label for an origin badge.
	 *
	 * @param string $origin `user` | `role` | `none`.
	 * @return string
	 */
	private static function origin_label( string $origin ): string {
		switch ( $origin ) {
			case 'user':
				return __( 'User', 'ffcertificate' );
			case 'role':
				return __( 'Role', 'ffcertificate' );
			default:
				return __( '—', 'ffcertificate' );
		}
	}

	/**
	 * Display label for a single role slug (falls back to the slug).
	 *
	 * @param string $slug Role slug.
	 * @return string
	 */
	private static function role_label( string $slug ): string {
		if ( function_exists( 'wp_roles' ) ) {
			$names = wp_roles()->get_names();
			if ( isset( $names[ $slug ] ) ) {
				return (string) $names[ $slug ];
			}
		}
		return $slug;
	}

	/**
	 * The FFC "preset" roles: every registered role that grants at least one
	 * cataloged FFC capability and does NOT grant `manage_options` (admins are
	 * excluded — the whole panel is hidden for them anyway).
	 *
	 * Auto-discovered from `wp_roles()` so newly-registered FFC roles appear
	 * without code changes here. Each role is reduced to the subset of caps
	 * that live in the {@see CapabilityCatalog} — that's what the UI can
	 * illuminate; core/other caps a role may carry are irrelevant here.
	 *
	 * @return array<string, array{label: string, caps: list<string>}>
	 */
	private static function ffc_preset_roles(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		$catalog = \FreeFormCertificate\UserDashboard\CapabilityCatalog::all_slugs();
		$names   = wp_roles()->get_names();
		$out     = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? $role['capabilities'] : array();
			// Skip admin-equivalent roles.
			if ( ! empty( $caps['manage_options'] ) ) {
				continue;
			}
			$granted = array();
			foreach ( $catalog as $cap ) {
				if ( ! empty( $caps[ $cap ] ) ) {
					$granted[] = $cap;
				}
			}
			if ( empty( $granted ) ) {
				continue;
			}
			$out[ (string) $slug ] = array(
				'label' => isset( $names[ $slug ] ) ? (string) $names[ $slug ] : (string) $slug,
				'caps'  => $granted,
			);
		}

		return $out;
	}

	/**
	 * Union of cataloged FFC caps granted by the roles the user currently
	 * holds (intersected with the preset role map, so it matches exactly what
	 * the client-side recompute uses).
	 *
	 * @param \WP_User $user User being edited.
	 * @return list<string>
	 */
	private static function user_role_caps_union( \WP_User $user ): array {
		$presets = self::ffc_preset_roles();
		$union   = array();
		foreach ( (array) $user->roles as $slug ) {
			if ( isset( $presets[ $slug ] ) ) {
				foreach ( $presets[ $slug ]['caps'] as $cap ) {
					$union[ $cap ] = true;
				}
			}
		}
		return array_keys( $union );
	}

	/**
	 * All active audiences, name-ordered, for the membership checklist.
	 *
	 * @return list<\stdClass>
	 */
	private static function active_audiences(): array {
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceReader' ) ) {
			return \FreeFormCertificate\Audience\AudienceReader::get_all(
				array(
					'status'  => 'active',
					'orderby' => 'name',
					'order'   => 'ASC',
				)
			);
		}
		return array();
	}

	/**
	 * IDs of the active audiences the user currently belongs to.
	 *
	 * @param int $user_id User ID.
	 * @return array<int>
	 */
	private static function user_audience_ids( int $user_id ): array {
		if ( ! class_exists( '\FreeFormCertificate\Audience\AudienceReader' ) ) {
			return array();
		}
		return array_map(
			static function ( $audience ) {
				return (int) $audience->id;
			},
			\FreeFormCertificate\Audience\AudienceReader::get_user_audiences( $user_id )
		);
	}

	/**
	 * Save capability field changes
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function save_capability_fields( int $user_id ): void {
		// Verify nonce.
		if ( ! wp_verify_nonce( \FreeFormCertificate\Core\RequestInput::get_post_string( 'ffc_capabilities_nonce' ), 'ffc_user_capabilities' ) ) {
			return;
		}

		// Only admins can edit.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Only a form that drew the per-capability fields may clear them. A
		// WordPress administrator's profile shows the role presets alone, and
		// reading the missing boxes as "unchecked" stripped every per-user
		// grant and audience membership the account held (#2340).
		if ( '1' !== \FreeFormCertificate\Core\RequestInput::get_post_string( 'ffc_cap_fields_rendered' ) ) {
			return;
		}

		// Iterate exactly the capabilities the form rendered (the catalog),
		// so a cap that has no checkbox is never silently stripped on save.
		// The catalog is asserted to equal UserManager::get_all_capabilities()
		// by CapabilityCatalogTest, so this stays in lockstep with the registry.
		$all_capabilities = \FreeFormCertificate\UserDashboard\CapabilityCatalog::all_slugs();

		// Get user.
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		// Process each capability, noting what really changes for the audit.
		$granted = array();
		$revoked = array();
		foreach ( $all_capabilities as $cap ) {
			$field_name = 'ffc_cap_' . $cap;
			$grant      = isset( $_POST[ $field_name ] ) && '1' === $_POST[ $field_name ];
			$held       = ! empty( $user->caps[ $cap ] );

			if ( $grant && ! $held ) {
				$granted[] = $cap;
			} elseif ( ! $grant && isset( $user->caps[ $cap ] ) ) {
				$revoked[] = $cap;
			}

			if ( $grant ) {
				$user->add_cap( $cap, true );
			} else {
				// remove_cap() removes the user-level override, letting the role's.
				// value prevail.  Using add_cap($cap, false) would explicitly deny.
				// the capability and override role-level grants (e.g. admin role).
				$user->remove_cap( $cap );
			}
		}

		// Audience membership — gathered here (inside the nonce-verified
		// scope) and synced below. Absent key = every box unchecked = remove
		// all (active) memberships; sync_audience_membership() guards the
		// "no audiences rendered" case so it can't wipe on an unrelated save.
		$submitted_audiences = array();
		if ( isset( $_POST['ffc_audience'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised on the next lines: is_array() then array_map( 'intval' ).
			$raw_audiences = wp_unslash( $_POST['ffc_audience'] );
			if ( is_array( $raw_audiences ) ) {
				$submitted_audiences = array_map( 'intval', $raw_audiences );
			}
		}
		self::sync_audience_membership( $user_id, $submitted_audiences );

		if ( array() !== $granted || array() !== $revoked ) {
			self::log_permission_change(
				'user_capabilities_changed',
				array(
					'target_user_id' => $user_id,
					'granted'        => $granted,
					'revoked'        => $revoked,
				)
			);
		}

		// Log the change.
		if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_user_manager(
				'Admin updated user capabilities',
				array(
					'user_id'      => $user_id,
					'admin_id'     => get_current_user_id(),
					'capabilities' => \FreeFormCertificate\UserDashboard\CapabilityManager::get_user_ffc_capabilities( $user_id ),
				)
			);
		}
	}

	/**
	 * Sync a user's audience memberships against the submitted checklist.
	 *
	 * Diffs the submitted (active, whitelisted) audience IDs against the
	 * user's current active memberships and applies the minimal set of
	 * add/remove operations. Only active audiences participate, so a
	 * membership in an inactive audience — never shown in the checklist —
	 * is preserved.
	 *
	 * Safety: if there are no active audiences (the checklist wouldn't have
	 * rendered), this returns without removing anything, so it can't wipe
	 * memberships when the audience section wasn't part of the form.
	 *
	 * @param int        $user_id            User being edited.
	 * @param array<int> $submitted_audiences Raw submitted audience IDs.
	 * @return void
	 */
	private static function sync_audience_membership( int $user_id, array $submitted_audiences ): void {
		if ( ! class_exists( '\FreeFormCertificate\Audience\AudienceReader' ) ) {
			return;
		}

		$active = self::active_audiences();
		if ( empty( $active ) ) {
			return;
		}

		$valid_ids = array_map(
			static function ( $audience ) {
				return (int) $audience->id;
			},
			$active
		);

		// Whitelist the submission against the real active set.
		$submitted = array_values( array_intersect( $submitted_audiences, $valid_ids ) );
		$current   = self::user_audience_ids( $user_id );

		$to_add    = array_diff( $submitted, $current );
		$to_remove = array_diff( $current, $submitted );

		foreach ( $to_add as $audience_id ) {
			\FreeFormCertificate\Audience\AudienceWriter::add_member( (int) $audience_id, $user_id );
		}
		foreach ( $to_remove as $audience_id ) {
			\FreeFormCertificate\Audience\AudienceWriter::remove_member( (int) $audience_id, $user_id );
		}

		if ( ! empty( $to_add ) || ! empty( $to_remove ) ) {
			self::log_permission_change(
				'user_audiences_changed',
				array(
					'target_user_id' => $user_id,
					'added'          => array_map( 'intval', array_values( $to_add ) ),
					'removed'        => array_map( 'intval', array_values( $to_remove ) ),
				)
			);
		}

		if ( ( ! empty( $to_add ) || ! empty( $to_remove ) ) && class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_user_manager(
				'Admin updated user audience membership',
				array(
					'user_id'  => $user_id,
					'admin_id' => get_current_user_id(),
					'added'    => array_values( $to_add ),
					'removed'  => array_values( $to_remove ),
				)
			);
		}
	}

	/**
	 * AJAX: assign or remove a single FFC preset role for a user.
	 *
	 * Deliberately isolated from the profile-form submit so it never races
	 * WordPress core's `set_role` or a third-party multi-role plugin that
	 * also writes roles on that submit. Restricted to {@see
	 * self::ffc_preset_roles()} so it can't grant arbitrary roles, refuses to
	 * touch `manage_options` users, and is cap- + nonce-gated. Audited.
	 *
	 * @return void
	 */
	public static function ajax_toggle_user_role(): void {
		check_ajax_referer( 'ffc_toggle_user_role', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$user_id = RequestInput::get_post_int( 'user_id' );
		$role    = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict comparison against '1' — the raw value never survives the expression.
		$assign = isset( $_POST['assign'] ) && '1' === (string) wp_unslash( $_POST['assign'] );

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			wp_send_json_error( array( 'message' => 'user_not_found' ), 404 );
		}

		// Changing someone's roles needs the right over THAT account (#2340):
		// `manage_options` alone does not say the editor may promote or edit
		// this user, and on a network the account must belong to this site.
		if ( ! current_user_can( 'promote_user', $user_id ) || ! current_user_can( 'edit_user', $user_id ) ) {
			wp_send_json_error( array( 'message' => 'cannot_edit_user' ), 403 );
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			wp_send_json_error( array( 'message' => 'user_not_on_site' ), 403 );
		}

		// Administrators are managed only through the aggregator role: since
		// #739 they no longer receive FFC caps automatically, so
		// `ffc_administrator` must be assignable to them — but no partial FFC
		// role is (that would be a confusing half-grant on a full admin).
		if ( user_can( $user_id, 'manage_options' ) && 'ffc_administrator' !== $role ) {
			wp_send_json_error( array( 'message' => 'cannot_edit_admin' ), 409 );
		}

		// Only FFC preset roles may be assigned here.
		$presets = self::ffc_preset_roles();
		if ( ! isset( $presets[ $role ] ) ) {
			wp_send_json_error( array( 'message' => 'role_not_assignable' ), 400 );
		}

		$had = in_array( $role, (array) $user->roles, true );
		if ( $assign ) {
			$user->add_role( $role );
		} else {
			$user->remove_role( $role );
		}
		if ( $had !== $assign ) {
			self::log_permission_change(
				'user_role_changed',
				array(
					'target_user_id' => $user_id,
					'role'           => $role,
					'assigned'       => $assign ? 1 : 0,
				)
			);
		}

		if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_user_manager(
				'Admin updated user role assignment',
				array(
					'user_id'  => $user_id,
					'admin_id' => get_current_user_id(),
					'role'     => $role,
					'assigned' => $assign ? 1 : 0,
				)
			);
		}

		wp_send_json_success(
			array(
				'role'     => $role,
				'assigned' => $assign,
				'roles'    => array_values( (array) $user->roles ),
			)
		);
	}

	/**
	 * Snapshot the FFC preset roles a user holds, just before WordPress core
	 * processes the native profile-edit form.
	 *
	 * Hooked on `personal_options_update` / `edit_user_profile_update`, which
	 * fire BEFORE `edit_user()` runs `set_role()`. At this point the user still
	 * carries whatever FFC role the chips applied via AJAX, so we can record it
	 * and re-apply it afterwards (see {@see self::restore_ffc_roles()}).
	 *
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public static function snapshot_ffc_roles( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$presets                             = array_keys( self::ffc_preset_roles() );
		self::$ffc_role_snapshot[ $user_id ] = array_values( array_intersect( (array) $user->roles, $presets ) );

		// "Remove FFC roles" chosen under a changed WordPress role (#2340):
		// the FFC roles core's single-role save drops are then left dropped.
		if ( self::removal_chosen( $user ) ) {
			self::$ffc_role_removal[ $user_id ]  = array_values( array_intersect( self::$ffc_role_snapshot[ $user_id ], self::ffc_role_slugs() ) );
			self::$ffc_role_snapshot[ $user_id ] = array_values( array_diff( self::$ffc_role_snapshot[ $user_id ], self::$ffc_role_removal[ $user_id ] ) );
		}
	}

	/**
	 * Name of the profile-form field that carries the choice.
	 */
	public const DEMOTION_FIELD = 'ffc_demote_ffc_roles';

	/**
	 * FFC roles to take off on this save, by user, set by the snapshot.
	 *
	 * @var array<int, list<string>>
	 */
	private static array $ffc_role_removal = array();

	/**
	 * The plugin's own role slugs, the ones "Remove FFC roles" takes off.
	 * FFC End User is not one of them: it is what a person's own
	 * certificates and bookings hang on, not a staff role.
	 *
	 * @return list<string>
	 */
	private static function ffc_role_slugs(): array {
		$slugs = array_keys( \FreeFormCertificate\UserDashboard\RoleRegistrar::ffc_managed_role_labels() );
		return array_values( array_diff( array_map( 'strval', $slugs ), array( 'ffc_end_user' ) ) );
	}

	/**
	 * Whether this save asks to take the FFC roles off: the choice is
	 * "remove", the WordPress role really changes, and the editor may
	 * promote this account. Core has already checked the profile form's
	 * nonce (`update-user_{id}`) before these hooks fire.
	 *
	 * @param \WP_User $user Account being saved.
	 * @return bool
	 */
	private static function removal_chosen( \WP_User $user ): bool {
		if ( 'remove' !== RequestInput::get_post_string( self::DEMOTION_FIELD ) ) {
			return false;
		}
		$role = sanitize_key( RequestInput::get_post_string( 'role' ) );
		if ( '' === $role || in_array( $role, (array) $user->roles, true ) ) {
			return false;
		}
		return current_user_can( 'promote_user', $user->ID );
	}

	/**
	 * Print the prompt the script moves under the WordPress Role select: the
	 * FFC roles the account holds and whether a role change keeps them.
	 * Hidden until the select changes; "Keep" is chosen by default, so a
	 * save without the script changes nothing.
	 *
	 * @param \WP_User $user Account on screen.
	 * @return void
	 */
	private static function render_demotion_prompt( \WP_User $user ): void {
		if ( ! current_user_can( 'promote_user', $user->ID ) ) {
			return;
		}
		$labels = \FreeFormCertificate\UserDashboard\RoleRegistrar::ffc_managed_role_labels();
		$held   = array_values( array_intersect( (array) $user->roles, self::ffc_role_slugs() ) );
		if ( array() === $held ) {
			return;
		}

		$chips = '';
		foreach ( $held as $slug ) {
			$chips .= '<span class="ffc-cap-chip">' . esc_html( (string) ( $labels[ $slug ] ?? $slug ) ) . '</span> ';
		}
		ob_start();
		AdminUI::render_segmented(
			array(
				'name'    => self::DEMOTION_FIELD,
				'legend'  => __( 'FFC roles', 'ffcertificate' ),
				'options' => array(
					'keep'   => __( 'Keep FFC roles', 'ffcertificate' ),
					'remove' => __( 'Remove FFC roles', 'ffcertificate' ),
				),
				'value'   => 'keep',
				'size'    => 'sm',
			)
		);
		$control = (string) ob_get_clean();

		$message = '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: the user's display name */
				__( '%s also holds FFC roles:', 'ffcertificate' ),
				$user->display_name
			)
		) . '</strong> ' . $chips . '</p>'
			. '<p>' . esc_html__( 'Changing the WordPress role does not change them. What should happen to them?', 'ffcertificate' ) . '</p>';

		// The control sits under the notice, not in it: a notice's message
		// goes through wp_kses_post(), which would strip the radios.
		echo '<div class="ffc-demote-prompt" hidden>';
		\FreeFormCertificate\Core\AdminNotice::callout( 'warning', $message, array( 'role' => 'status' ) );
		echo $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- AdminUI::render_segmented() escapes its own markup.
		echo '<p class="description">' . esc_html__( 'Applied when you click Update User, and recorded in the activity log.', 'ffcertificate' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Re-apply the FFC preset roles that the native profile save collapsed.
	 *
	 * Hooked on `profile_update`, which fires AFTER `set_role()` has run — so by
	 * now core's single-role `<select name="role">` has reduced a multi-role
	 * user to that one role, dropping the FFC role. Re-add every FFC preset role
	 * from the pre-save snapshot that is now missing. Only roles the user
	 * already held are restored (never a new grant), and the snapshot is
	 * consumed once so an unrelated later `profile_update` in the same request
	 * is a no-op.
	 *
	 * @param int $user_id User that was saved.
	 * @return void
	 */
	public static function restore_ffc_roles( int $user_id ): void {
		if ( isset( self::$ffc_role_removal[ $user_id ] ) ) {
			self::finish_role_removal( $user_id );
		}
		if ( ! isset( self::$ffc_role_snapshot[ $user_id ] ) ) {
			return;
		}
		$wanted = self::$ffc_role_snapshot[ $user_id ];
		unset( self::$ffc_role_snapshot[ $user_id ] );
		if ( empty( $wanted ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		// Intersect with the current preset set again so a role removed from the
		// registry between snapshot and restore is never resurrected.
		$presets = array_keys( self::ffc_preset_roles() );
		foreach ( $wanted as $role ) {
			if ( in_array( $role, $presets, true ) && ! in_array( $role, (array) $user->roles, true ) ) {
				$user->add_role( $role );
			}
		}
	}

	/**
	 * Write a Permissions entry to the activity log (#2340): who changed
	 * whose access, and what. Best effort: the access has already changed,
	 * so a log that cannot be written must not fail the save.
	 *
	 * @param string               $action  Activity-log action.
	 * @param array<string, mixed> $context Target and change.
	 * @return void
	 */
	private static function log_permission_change( string $action, array $context ): void {
		try {
			\FreeFormCertificate\Core\ActivityLog::log( $action, \FreeFormCertificate\Core\ActivityLog::LEVEL_WARNING, $context, get_current_user_id() );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Take off the FFC roles the editor chose to remove with a role change
	 * (#2340), whichever survived core's save, and record it.
	 *
	 * @param int $user_id User that was saved.
	 * @return void
	 */
	private static function finish_role_removal( int $user_id ): void {
		$roles = self::$ffc_role_removal[ $user_id ];
		unset( self::$ffc_role_removal[ $user_id ] );
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || array() === $roles ) {
			return;
		}
		foreach ( $roles as $role ) {
			if ( in_array( $role, (array) $user->roles, true ) ) {
				$user->remove_role( $role );
			}
		}
		self::log_permission_change(
			'user_ffc_roles_removed',
			array(
				'target_user_id' => $user_id,
				'roles'          => $roles,
			)
		);
	}

	/**
	 * Check if user has any FFC capability
	 *
	 * @param int $user_id User ID.
	 * @return bool True if user has any FFC capability
	 */
	private static function has_any_ffc_capability( int $user_id ): bool {
		return \FreeFormCertificate\UserDashboard\CapabilityManager::has_certificate_access( $user_id ) ||
				\FreeFormCertificate\UserDashboard\CapabilityManager::has_appointment_access( $user_id );
	}
}
