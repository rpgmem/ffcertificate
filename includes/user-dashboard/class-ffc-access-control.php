<?php
/**
 * AccessControl
 *
 * Controls wp-admin access for FFC users
 *
 * @package FreeFormCertificate\UserDashboard
 * @since 3.1.0
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\UserDashboard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Access Control.
 */
class AccessControl {

	/**
	 * Initialize access control
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'block_wp_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar' ) );
	}

	/**
	 * Block wp-admin access for configured roles
	 *
	 * Redirects users to configured URL when they try to access wp-admin.
	 * AJAX requests (admin-ajax.php) and form posts (admin-post.php) are
	 * excluded: both are endpoints the front end posts to (magic link
	 * verification, the profile completion form, a receipt, an .ics), and
	 * each handler checks its own nonce and capability. The block is a
	 * redirect away from the admin screens, not an authorization layer.
	 */
	public static function block_wp_admin(): void {
		// Never block AJAX requests — admin-ajax.php lives under /wp-admin/
		// but is the standard WordPress endpoint for frontend AJAX calls.
		if ( wp_doing_ajax() ) {
			return;
		}

		// Nor a form post: admin-post.php fires admin_init before its
		// admin_post_* handler, so a redirect here dropped the submission
		// (#3081), as AdminMenuVisibility already allows.
		global $pagenow;
		if ( isset( $pagenow ) && 'admin-post.php' === $pagenow ) {
			return;
		}

		$settings = get_option( 'ffc_user_access_settings', array() );

		// Check if blocking is enabled.
		if ( empty( $settings['block_wp_admin'] ) ) {
			return;
		}

		// Bypass for admins (if configured).
		if ( ! empty( $settings['bypass_for_admins'] ) && current_user_can( 'manage_options' ) ) {
			return;
		}

		// Check if user has blocked role. A role that administers the site is
		// never blocked, whatever the stored list says (#2338).
		$user          = wp_get_current_user();
		$blocked_roles = self::blockable( isset( $settings['blocked_roles'] ) ? (array) $settings['blocked_roles'] : array( 'ffc_end_user' ) );

		// Block only if ALL of the user's roles are in the blocked list.
		// If the user has at least one non-blocked role (e.g. editor + ffc_end_user),.
		// they should retain wp-admin access.
		if ( ! empty( $user->roles ) && ! array_diff( $user->roles, $blocked_roles ) ) {
			// Behind the user-manager debug toggle: what the decision saw, so a
			// "this user should have got in" report is answered by reading the
			// log rather than by guessing which role was missing (#1600).
			if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
				\FreeFormCertificate\Core\Debug::log_user_manager(
					'wp-admin access redirected: every role of the user is blocked',
					array(
						'user_id'       => (int) $user->ID,
						'roles'         => array_values( (array) $user->roles ),
						'blocked_roles' => array_values( (array) $blocked_roles ),
					)
				);
			}

			// Get redirect URL.
			$redirect_url = isset( $settings['redirect_url'] ) ? $settings['redirect_url'] : home_url();

			// Add query parameter for notice.
			$redirect_url = add_query_arg( 'ffc_redirect', 'access_denied', $redirect_url );

			// Redirect.
			wp_safe_redirect( $redirect_url );
			exit;
		}
	}

	/**
	 * Hide admin bar for blocked users
	 *
	 * @param bool $show_admin_bar Whether to show admin bar.
	 * @return bool
	 */
	public static function hide_admin_bar( $show_admin_bar ): bool {
		$settings = get_option( 'ffc_user_access_settings', array() );

		// Check if hiding admin bar is enabled.
		if ( ! empty( $settings['allow_admin_bar'] ) ) {
			return $show_admin_bar; // Allow admin bar.
		}

		// Check if user has blocked role.
		$user          = wp_get_current_user();
		$blocked_roles = self::blockable( isset( $settings['blocked_roles'] ) ? (array) $settings['blocked_roles'] : array( 'ffc_end_user' ) );

		// Hide admin bar only if ALL of the user's roles are blocked.
		if ( ! empty( $user->roles ) && ! array_diff( $user->roles, $blocked_roles ) ) {
			return false;
		}

		return $show_admin_bar;
	}

	/**
	 * Roles that can never be blocked from wp-admin (#2338): `administrator`
	 * and any role granting `manage_options`. Blocking one would lock the
	 * site's administrators out of the screen that unblocks them.
	 *
	 * @return array<int, string>
	 */
	public static function protected_roles(): array {
		$protected = array( 'administrator' );
		$roles     = function_exists( 'wp_roles' ) ? wp_roles() : null;
		$all       = is_object( $roles ) ? (array) $roles->roles : array();
		foreach ( $all as $slug => $definition ) {
			$caps = ( isset( $definition['capabilities'] ) && is_array( $definition['capabilities'] ) ) ? $definition['capabilities'] : array();
			if ( ! empty( $caps['manage_options'] ) ) {
				$protected[] = (string) $slug;
			}
		}
		return array_values( array_unique( $protected ) );
	}

	/**
	 * A role list with the protected roles removed.
	 *
	 * @param array<int|string, mixed> $roles Role slugs.
	 * @return array<int, string>
	 */
	public static function blockable( array $roles ): array {
		$roles = array_map( 'strval', array_filter( $roles, 'is_scalar' ) );
		return array_values( array_diff( $roles, self::protected_roles() ) );
	}

	/**
	 * Get default settings
	 *
	 * @return array<string, mixed> Default settings
	 */
	public static function get_default_settings(): array {
		return array(
			'block_wp_admin'    => false,
			'blocked_roles'     => array( 'ffc_end_user' ),
			// The dashboard page the plugin manages, wherever its slug ended up (#2690).
			'redirect_url'      => \FreeFormCertificate\Core\PasswordInvite::dashboard_url(),
			'redirect_message'  => __( 'You were redirected from the admin panel. Use this dashboard to access your certificates.', 'ffcertificate' ),
			'allow_admin_bar'   => false,
			'bypass_for_admins' => true,
		);
	}
}
