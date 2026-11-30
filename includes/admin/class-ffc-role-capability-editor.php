<?php
/**
 * RoleCapabilityEditor
 *
 * Global-scope counterpart to the per-user capability panel: lets an admin
 * edit which FFC capabilities each FFC *role* grants, from Settings → User
 * Access. Editing a role's definition affects EVERY user holding that role,
 * so the UI carries an explicit impact banner + per-role user counts, and
 * changes are audit-logged.
 *
 * Persistence is per-toggle via AJAX (`WP_Role::add_cap`/`remove_cap`),
 * isolated from the User Access settings form on the same tab. Restricted to
 * {@see RoleRegistrar::ffc_managed_role_labels()} (the plugin's own
 * roles) and to caps in the {@see CapabilityCatalog} — core/super roles and
 * non-FFC caps are never touched.
 *
 * Scope split (see #484): the *per-user* panel assigns roles + fine-tunes a
 * single user; this editor changes the role template itself.
 *
 * @package FreeFormCertificate\Admin
 * @since   6.9.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\UserDashboard\CapabilityCatalog;
use FreeFormCertificate\UserDashboard\CapabilityManager;
use FreeFormCertificate\UserDashboard\RoleRegistrar;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Role → capability editor (global role definitions).
 */
final class RoleCapabilityEditor {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_ffc_set_role_cap', array( __CLASS__, 'ajax_set_role_cap' ) );
		add_action( 'wp_ajax_ffc_restore_role_default', array( __CLASS__, 'ajax_restore_role_default' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Enqueue assets only on the Settings → User Access tab.
	 *
	 * @param string $hook Admin page hook suffix.
	 * @return void
	 */
	public static function enqueue( string $hook ): void {
		if ( 'toplevel_page_ffc-settings' !== $hook ) {
			return;
		}
		$tab = RequestInput::get_get_key( 'tab' );
		if ( 'user_access' !== $tab || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-user-permissions' );
		// The restore confirmation is the plugin's dialog, in ffc-core.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core' );
		wp_enqueue_script( 'ffc-role-editor', FFC_PLUGIN_URL . "assets/js/ffc-role-editor{$s}.js", array( 'ffc-core' ), FFC_VERSION, true );
		$roles = array();
		foreach ( self::editable_roles() as $role ) {
			$roles[ $role['slug'] ] = array(
				'label' => $role['label'],
				'users' => $role['users'],
			);
		}
		wp_localize_script(
			'ffc-role-editor',
			'ffcRoleEditor',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'ffc_set_role_cap' ),
				'roleCaps'     => self::role_caps_map(),
				'roleDefaults' => self::role_defaults_map(),
				'roles'        => $roles,
				'i18n'         => self::strings(),
			)
		);
	}

	/**
	 * Strings for the editor script.
	 *
	 * @return array<string, mixed>
	 */
	private static function strings(): array {
		return array(
			'error'        => __( 'Could not update the role. Please reload and try again.', 'ffcertificate' ),
			'saved'        => __( 'Saved', 'ffcertificate' ),
			'tagAdded'     => __( 'Added to default', 'ffcertificate' ),
			'tagRemoved'   => __( 'Removed from default', 'ffcertificate' ),
			/* translators: 1: number of capabilities added, 2: number removed */
			'diffSummary'  => __( '%1$d added, %2$d removed.', 'ffcertificate' ),
			/* translators: 1: role name, 2: number of users holding the role */
			'restoreIntro' => __( '%1$s goes back to the plugin\'s definition (users holding it: %2$d):', 'ffcertificate' ),
			/* translators: %s: capability name */
			'comesBack'    => __( '%s comes back', 'ffcertificate' ),
			/* translators: %s: capability name */
			'isRemoved'    => __( '%s is removed', 'ffcertificate' ),
			/* translators: %s: capability name */
			'grantTitle'   => __( 'Grant "%s"?', 'ffcertificate' ),
			/* translators: 1: number of people holding the role, 2: role name */
			'grantIntro'   => __( '%1$d people hold %2$s. Each of them will be able to:', 'ffcertificate' ),
			'grantAgree'   => __( 'Grant', 'ffcertificate' ),
			'dialog'       => array(
				'seconds' => \FreeFormCertificate\Core\ConfirmCountdown::NONE,
				'title'   => __( 'Restore the default capabilities?', 'ffcertificate' ),
				'logged'  => __( 'Recorded in the activity log.', 'ffcertificate' ),
				'agree'   => __( 'Restore', 'ffcertificate' ),
				'cancel'  => __( 'Cancel', 'ffcertificate' ),
			),
		);
	}

	/**
	 * Map of FFC role slug → the cataloged caps its shipped definition grants,
	 * for the roles the plugin defines; the others have no default to differ
	 * from.
	 *
	 * @return array<string, list<string>>
	 */
	public static function role_defaults_map(): array {
		$catalog = CapabilityCatalog::all_slugs();
		$map     = array();
		foreach ( CapabilityManager::module_roles_definition() as $slug => $def ) {
			$map[ (string) $slug ] = array_values( array_intersect( $def['caps'], $catalog ) );
		}
		return $map;
	}

	/**
	 * Registered FFC roles with display label + member count.
	 *
	 * @return list<array{slug: string, label: string, users: int}>
	 */
	public static function editable_roles(): array {
		$out = array();
		foreach ( RoleRegistrar::ffc_managed_role_labels() as $slug => $label ) {
			if ( null === get_role( $slug ) ) {
				continue;
			}
			$out[] = array(
				'slug'  => (string) $slug,
				'label' => (string) $label,
				'users' => self::count_users( (string) $slug ),
			);
		}
		return $out;
	}

	/**
	 * Map of FFC role slug → the cataloged caps it currently grants.
	 *
	 * @return array<string, list<string>>
	 */
	public static function role_caps_map(): array {
		$catalog = CapabilityCatalog::all_slugs();
		$map     = array();
		foreach ( array_keys( RoleRegistrar::ffc_managed_role_labels() ) as $slug ) {
			$role = get_role( (string) $slug );
			if ( null === $role ) {
				continue;
			}
			$granted = array();
			foreach ( $catalog as $cap ) {
				if ( ! empty( $role->capabilities[ $cap ] ) ) {
					$granted[] = $cap;
				}
			}
			$map[ (string) $slug ] = $granted;
		}
		return $map;
	}

	/**
	 * Count users holding a role (0 when WP_User_Query is unavailable).
	 *
	 * @param string $role Role slug.
	 * @return int
	 */
	private static function count_users( string $role ): int {
		if ( ! class_exists( '\WP_User_Query' ) ) {
			return 0;
		}
		$query = new \WP_User_Query(
			array(
				'role'        => $role,
				'number'      => 1,
				'fields'      => 'ID',
				'count_total' => true,
			)
		);
		return (int) $query->get_total();
	}

	/**
	 * Why someone without manage_options cannot edit a role (#2340): shown
	 * in place of the editor, and as the message of a refused request.
	 *
	 * @return string Plain text.
	 */
	public static function admin_only_message(): string {
		return __( 'Only administrators can edit roles, because a role change reaches everyone who holds it. Ask an administrator, or change a single person\'s capabilities on their profile.', 'ffcertificate' );
	}

	/**
	 * Render the editor (included from the User Access tab view, after the
	 * settings form so it is not part of that form's submit).
	 *
	 * @return void
	 */
	public static function render(): void {
		// A role change reaches everyone holding the role, so only an
		// administrator edits one; anyone else is told why (#2340).
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<div class="card">';
			echo '<h2 class="ffc-icon-shield">' . esc_html__( 'FFC Roles & Capabilities', 'ffcertificate' ) . '</h2>';
			\FreeFormCertificate\Core\AdminNotice::callout( 'error', esc_html( self::admin_only_message() ) );
			echo '</div>';
			return;
		}

		$roles = self::editable_roles();

		// Its own card, like every section of a Settings tab (#1631); it sits
		// after the settings form so it is not part of that form's submit.
		echo '<div class="card">';
		echo '<h2 class="ffc-icon-shield">' . esc_html__( 'FFC Roles & Capabilities', 'ffcertificate' ) . '</h2>';
		\FreeFormCertificate\Core\AdminNotice::callout(
			'warning',
			esc_html__( 'Editing a role changes the capabilities for every user holding that role — immediately, and retroactively. Changes save as you toggle and are recorded in the activity log. The role definition is global; to change a single person, use their profile screen instead.', 'ffcertificate' ),
			array( 'classes' => array( 'ffc-role-impact' ) )
		);
		echo '<p class="description">' . esc_html__( 'Each module ships four roles, "FFC <module> - Viewer / Operator / Manager / Administrator", each holding everything the tier below it holds; the activity log and identity resolution are given to FFC Administrator only. Adding a capability here widens one role, it does not change the tiers of the others.', 'ffcertificate' ) . '</p>';

		if ( empty( $roles ) ) {
			echo '<p>' . esc_html__( 'No FFC roles are registered.', 'ffcertificate' ) . '</p></div>';
			return;
		}

		$first   = $roles[0]['slug'];
		$granted = self::role_caps_map()[ $first ] ?? array();

		echo '<div class="ffc-cap-panel ffc-role-editor">';

		// Role picker + search.
		echo '<div class="ffc-cap-toolbar">';
		echo '<label class="ffc-role-pick">' . esc_html__( 'Role:', 'ffcertificate' ) . ' ';
		echo '<select class="ffc-role-select" aria-label="' . esc_attr__( 'Select a role to edit', 'ffcertificate' ) . '">';
		foreach ( $roles as $i => $role ) {
			printf(
				'<option value="%1$s"%2$s>%3$s — %4$s</option>',
				esc_attr( $role['slug'] ),
				0 === $i ? ' selected' : '',
				esc_html( $role['label'] ),
				esc_html(
					sprintf(
						/* translators: %d: number of users holding the role */
						_n( '%d user', '%d users', $role['users'], 'ffcertificate' ),
						$role['users']
					)
				)
			);
		}
		echo '</select></label>';
		printf(
			'<input type="search" class="ffc-cap-search" placeholder="%s" aria-label="%s">',
			esc_attr__( 'Search permission or slug…', 'ffcertificate' ),
			esc_attr__( 'Search permissions', 'ffcertificate' )
		);
		echo '</div>';

		// Filled by the script for a role that differs from its shipped
		// definition; a role with no changes shows nothing (#2340).
		echo '<div class="ffc-role-diff" role="status" hidden>';
		echo '<p><strong>' . esc_html__( 'This role differs from its default:', 'ffcertificate' ) . '</strong> <span class="ffc-role-diff-count"></span> ' . esc_html__( 'These changes stay when the plugin updates.', 'ffcertificate' ) . '</p>';
		\FreeFormCertificate\Core\Button::render(
			array(
				'label'    => __( 'Restore role default', 'ffcertificate' ),
				'category' => 'caution',
				'icon'     => 'restore',
				'class'    => 'ffc-role-restore',
			)
		);
		echo '</div>';

		self::render_catalog_grid( $granted );

		echo '</div></div>';
	}

	/**
	 * Render the cataloged capabilities as grouped cards of toggles, checked
	 * for the caps the (initially selected) role grants. The JS swaps the
	 * checked state when the role picker changes and persists each toggle.
	 *
	 * @param array<int, string> $granted Caps granted by the initially-selected role.
	 * @return void
	 */
	private static function render_catalog_grid( array $granted ): void {
		$prev_level = null;
		foreach ( CapabilityCatalog::groups() as $group ) {
			$is_admin = 'admin' === $group['level'];
			$total    = count( $group['caps'] );
			$count    = 0;

			// Section divider between the self-service and administration tiers.
			if ( $group['level'] !== $prev_level ) {
				echo '<h3 class="ffc-cap-section">' . esc_html( CapabilityCatalog::level_section_label( (string) $group['level'] ) ) . '</h3>';
				$prev_level = $group['level'];
			}

			$rows = '';
			foreach ( $group['caps'] as $slug => $meta ) {
				$on = in_array( (string) $slug, $granted, true );
				if ( $on ) {
					++$count;
				}
				$toggle        = AdminUI::get_toggle(
					array(
						// Name is unused (persisted via AJAX, not this form) but
						// AdminUI::get_toggle refuses to render without one.
						'name'        => 'ffc_role_cap_' . $slug,
						'id'          => 'ffc_role_cap_' . $slug,
						'checked'     => $on,
						'label'       => '',
						'aria_label'  => (string) $meta['label'],
						'input_class' => 'ffc-role-cap',
						'data'        => array( 'ffc-cap-slug' => (string) $slug ),
					)
				);
				$label         = (string) $meta['label'];
				$desc          = (string) $meta['description'];
				$surface_badge = CapabilityCatalog::surface_badge_html( $meta );
				$rows         .= sprintf(
					'<div class="ffc-cap-row" data-ffc-cap-name="%1$s" data-ffc-cap-slug="%2$s" data-ffc-tier="%7$s" data-ffc-confirm="%9$s">'
						. '<div class="ffc-cap-row-toggle">%3$s</div>'
						. '<div class="ffc-cap-row-text"><span class="ffc-cap-row-name">%4$s%6$s</span>%8$s'
						. '<span class="ffc-cap-row-desc">%5$s</span>'
						. '<span class="ffc-cap-slug">%2$s</span></div>'
						. '<span class="ffc-role-cap-side"><span class="ffc-role-diff-tag" hidden></span>'
						. '<span class="ffc-cap-savestate" data-ffc-savestate aria-live="polite"></span></span>'
						. '</div>',
					esc_attr( strtolower( $label . ' ' . $slug ) ),
					esc_attr( (string) $slug ),
					$toggle,
					esc_html( $label ),
					esc_html( $desc ),
					$surface_badge,
					esc_attr( CapabilityCatalog::cap_tier( (string) $slug ) ),
					CapabilityCatalog::tier_chip( (string) $slug ),
					CapabilityCatalog::needs_grant_confirmation( (string) $slug ) ? '1' : '0'
				);
			}

			// Every group starts collapsed for easier navigation; the live
			// search auto-expands the groups that still have hits.
			printf(
				'<section class="ffc-cap-group is-collapsed" data-ffc-group="%1$s" data-ffc-hue="%2$s">',
				esc_attr( (string) $group['key'] ),
				esc_attr( CapabilityCatalog::group_hue( (string) $group['key'] ) )
			);
			echo '<button type="button" class="ffc-cap-group-h" aria-expanded="false">';
			echo '<span class="ffc-cap-caret" aria-hidden="true"></span>';
			echo '<span class="ffc-cap-gtitle">' . esc_html( (string) $group['label'] ) . '</span>';
			if ( $is_admin ) {
				echo '<span class="ffc-cap-badge-admin">' . esc_html__( 'admin', 'ffcertificate' ) . '</span>';
			}
			echo '<span class="ffc-cap-gmeta"><span class="ffc-cap-count">' . (int) $count . '</span>/' . (int) $total . '</span>';
			echo '</button>';
			echo '<div class="ffc-cap-group-body">';
			echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each dynamic part escaped above.
			echo '</div>';
			echo '</section>';
		}
	}

	/**
	 * AJAX: grant/remove one cataloged capability on one FFC role.
	 *
	 * @return void
	 */
	public static function ajax_set_role_cap(): void {
		check_ajax_referer( 'ffc_set_role_cap', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => self::admin_only_message() ), 403 );
		}

		$role_slug = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		$cap       = isset( $_POST['cap'] ) ? sanitize_key( wp_unslash( $_POST['cap'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict comparison against '1' — the raw value never survives the expression.
		$grant = isset( $_POST['grant'] ) && '1' === (string) wp_unslash( $_POST['grant'] );

		if ( ! array_key_exists( $role_slug, RoleRegistrar::ffc_managed_role_labels() ) ) {
			wp_send_json_error( array( 'message' => 'role_not_editable' ), 400 );
		}
		if ( ! in_array( $cap, CapabilityCatalog::all_slugs(), true ) ) {
			wp_send_json_error( array( 'message' => 'cap_not_in_catalog' ), 400 );
		}

		$role = get_role( $role_slug );
		if ( null === $role ) {
			wp_send_json_error( array( 'message' => 'role_not_found' ), 404 );
		}

		if ( $grant ) {
			$role->add_cap( $cap, true );
		} else {
			$role->remove_cap( $cap );
		}
		// Kept as an override so the next request does not undo it (#2340).
		RoleRegistrar::record_override( $role_slug, $cap, $grant );
		self::log_activity(
			'role_capability_changed',
			array(
				'role'    => $role_slug,
				'cap'     => $cap,
				'granted' => $grant ? 1 : 0,
			)
		);

		if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_user_manager(
				'Admin edited role capability',
				array(
					'admin_id' => get_current_user_id(),
					'role'     => $role_slug,
					'cap'      => $cap,
					'granted'  => $grant ? 1 : 0,
				)
			);
		}

		wp_send_json_success(
			array(
				'role'    => $role_slug,
				'cap'     => $cap,
				'granted' => $grant,
			)
		);
	}

	/**
	 * AJAX: put a role back to its shipped definition (#2340).
	 *
	 * Only the cataloged capabilities move: one the definition grants and the
	 * role lacks is added, one the role holds and the definition does not is
	 * removed. `read` and anything outside the catalog stay as they are. The
	 * operator's recorded changes to the role are then forgotten.
	 *
	 * @return void
	 */
	public static function ajax_restore_role_default(): void {
		check_ajax_referer( 'ffc_set_role_cap', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => self::admin_only_message() ), 403 );
		}

		$role_slug = sanitize_key( RequestInput::get_post_string( 'role' ) );
		$defaults  = self::role_defaults_map();
		if ( ! isset( $defaults[ $role_slug ] ) || ! array_key_exists( $role_slug, RoleRegistrar::ffc_managed_role_labels() ) ) {
			wp_send_json_error( array( 'message' => 'role_has_no_default' ), 400 );
		}

		$role = get_role( $role_slug );
		if ( null === $role ) {
			wp_send_json_error( array( 'message' => 'role_not_found' ), 404 );
		}

		$restored = array();
		$removed  = array();
		foreach ( CapabilityCatalog::all_slugs() as $cap ) {
			$shipped = in_array( $cap, $defaults[ $role_slug ], true );
			$held    = ! empty( $role->capabilities[ $cap ] );
			if ( $shipped && ! $held ) {
				$role->add_cap( $cap, true );
				$restored[] = $cap;
			} elseif ( ! $shipped && $held ) {
				$role->remove_cap( $cap );
				$removed[] = $cap;
			}
		}
		RoleRegistrar::clear_overrides( $role_slug );
		self::log_activity(
			'role_default_restored',
			array(
				'role'     => $role_slug,
				'restored' => $restored,
				'removed'  => $removed,
			)
		);

		wp_send_json_success(
			array(
				'role'     => $role_slug,
				'caps'     => self::role_caps_map()[ $role_slug ] ?? array(),
				'restored' => $restored,
				'removed'  => $removed,
			)
		);
	}

	/**
	 * Record a role change in the activity log.
	 *
	 * Best effort: the role has already changed, so a log that cannot be
	 * written must not turn the answer into an error.
	 *
	 * @param string               $action  Activity-log action.
	 * @param array<string, mixed> $context Details.
	 * @return void
	 */
	private static function log_activity( string $action, array $context ): void {
		try {
			\FreeFormCertificate\Core\ActivityLog::log( $action, \FreeFormCertificate\Core\ActivityLog::LEVEL_WARNING, $context, get_current_user_id() );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
