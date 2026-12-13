<?php
/**
 * CapabilityMigrator
 *
 * One-shot, option-flagged capability migrations — the 6.9.0 taxonomy renames
 * and the per-tier grant back-fills (delete / export / import / reasons).
 * Extracted from CapabilityManager (#563 Sprint 2): these run once per install
 * via the Loader on `plugins_loaded` and do not belong in the live capability
 * manager. (The pre-6.2.0 legacy certificate-cap rename was removed in 6.18.0,
 * #809 — long dormant on any install that passed through 6.2.0–6.17.0.)
 *
 * @package FreeFormCertificate\UserDashboard
 */

declare(strict_types=1);

namespace FreeFormCertificate\UserDashboard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-shot capability migrations.
 */
class CapabilityMigrator {

	/**
	 * IDs of the users carrying ANY personal `ffc_*` (#1254).
	 *
	 * WHAT THIS REPLACES, AND WHY IT IS NOT A BATCH
	 *
	 * Eleven migrations in this file called `get_users( array( 'fields' =>
	 * 'ID' ) )` -- every user of the install -- and did one `get_userdata()`
	 * per user. Running on `plugins_loaded`, that could land in an anonymous
	 * frontend request; and since the completion flag is only written AFTER the
	 * sweep, a timeout partway through made the next request start again from
	 * zero, indefinitely.
	 *
	 * The obvious answer would be to batch with a cursor. The better one is not
	 * to walk at all: **every** decision in these migrations depends on a
	 * PERSONAL `ffc_*` capability or role, and the overwhelming majority of
	 * users receive capabilities through their ROLE, not personally. The work
	 * becomes proportional to whoever has a grant of their own -- the operators
	 * -- and not to the size of the user base.
	 *
	 * WHY ONE QUERY COVERS BOTH CAPABILITIES AND ROLES
	 *
	 * Both live in the SAME serialized meta, `{prefix}capabilities`: a role
	 * appears in it as `s:13:"ffc_readonly";b:1;` exactly like a capability. And
	 * the six old roles {@see self::role_renames()} renames all begin with
	 * `ffc_`. So the same prefilter serves `$user->caps` and `$user->roles`.
	 *
	 * THE PREFILTER IS A SUPERSET, ON PURPOSE
	 *
	 * It returns whoever has ANY `ffc_*` in the meta -- including a capability
	 * stored as `false`, which some of these migrations ignore. The per-user
	 * logic did not change a single line: it still decides with `isset()` /
	 * `true ===` as before. A narrower prefilter is what could miss somebody.
	 *
	 * `get_users()` with `meta_compare` LIKE escapes the term's `_`, so `ffc_`
	 * matches the literal prefix and not `ffcX`.
	 *
	 * NARROWED TO THE MIGRATION'S OWN SOURCES (#2340)
	 *
	 * Every end user carries `ffc_end_user` in that meta, so the bare `ffc_`
	 * prefilter still returned the whole user base on a site with many of
	 * them. Each migration decides on a short list of names (the capabilities
	 * it seeds from, the names it renames), so it passes that list and the
	 * query keeps only the users whose meta names one of them, quoted the way
	 * the serialized meta stores a key. Still a superset of what the per-user
	 * logic acts on: a name stored as `false` matches too, and the logic below
	 * keeps deciding with `isset()` / `true ===`.
	 *
	 * @since 6.25.0
	 * @param array<int, string> $names Capability or role names the caller decides on; empty for every `ffc_*` holder.
	 * @return array<int, int>
	 */
	private static function users_with_ffc_grants( array $names = array() ): array {
		global $wpdb;

		$key  = $wpdb->get_blog_prefix() . 'capabilities';
		$args = array(
			'fields'  => 'ID',
			'orderby' => 'ID',
			'order'   => 'ASC',
		);
		if ( array() === $names ) {
			$args['meta_key']     = $key; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The capabilities meta is indexed by `meta_key`; this query exists precisely so that every user does NOT have to be scanned (#1254).
			$args['meta_value']   = 'ffc_'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Deliberate prefilter; see the docblock.
			$args['meta_compare'] = 'LIKE';
		} else {
			$query = array( 'relation' => 'OR' );
			foreach ( array_values( array_unique( $names ) ) as $name ) {
				$query[] = array(
					'key'     => $key,
					'value'   => '"' . $name . '"',
					'compare' => 'LIKE',
				);
			}
			$args['meta_query'] = $query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Same indexed key, narrowed to the names this migration acts on (#2340).
		}

		return array_map( 'intval', (array) get_users( $args ) );
	}

	/**
	 * Taxonomy rename map (old => new) for the plugin-wide capability naming
	 * standard `ffc_<action>_[own_]<domain>[_<qualifier>]`.
	 *
	 * ⚠ The `ffc_view_self_scheduling => ffc_view_own_appointments` entry
	 * **reverses** the historical 4.5.0 migration
	 * ({@see \FreeFormCertificate\Migrations\MigrationRenameCapabilities},
	 * which mapped `ffc_view_own_appointments => ffc_view_self_scheduling`).
	 * It is applied here under a **new** option flag so the two never collide.
	 *
	 * @since 6.9.0
	 * @return array<string, string>
	 */
	public static function taxonomy_cap_renames(): array {
		return array(
			'ffc_view_certificate_history'    => 'ffc_view_own_certificate_history',
			'ffc_view_self_scheduling'        => 'ffc_view_own_appointments',
			'ffc_view_audience_bookings'      => 'ffc_view_own_audience_bookings',
			'ffc_book_appointments'           => 'ffc_book_own_appointments',
			'ffc_manage_self_scheduling'      => 'ffc_manage_appointments',
			'ffc_certificate_update'          => 'ffc_edit_certificates',
			'ffc_manage_user_custom_fields'   => 'ffc_manage_custom_fields',
			'ffc_import_recruitment_csv'      => 'ffc_import_recruitment',
			'ffc_call_recruitment_candidates' => 'ffc_call_recruitment',
			'ffc_read_forms_api'              => 'ffc_view_forms_api',
		);
	}

	/**
	 * Idempotent migration that rewrites every taxonomy-renamed cap grant on
	 * (1) every user's user-meta caps and (2) every role definition (including
	 * `administrator` and the FFC roles), preserving the boolean value.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by a dedicated option so it never re-runs and
	 * never collides with the 4.5.0 rename migration.
	 *
	 * @since 6.9.0
	 * @return array<string, int> Per-rename count of users migrated.
	 */
	public static function migrate_taxonomy_renames(): array {
		$renames = self::taxonomy_cap_renames();
		$counts  = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $renames ) );
		foreach ( $renames as $old => $new ) {
			$counts[ $old ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $old ] ) ) {
					$value = (bool) $user->caps[ $old ];
					$user->add_cap( $new, $value );
					$user->remove_cap( $old );
					++$counts[ $old ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $renames as $old => $new ) {
				if ( isset( $role->capabilities[ $old ] ) ) {
					$value = (bool) $role->capabilities[ $old ];
					$role->add_cap( $new, $value );
					$role->remove_cap( $old );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of `manage` cap => the `delete` cap it seeds on upgrade (GAP E).
	 *
	 * The one-shot migration {@see self::migrate_delete_caps_grant()} grants the
	 * value cap to every user/role that already holds the key cap, so existing
	 * managers keep their delete ability after the destructive tier is split out
	 * of `manage`. To take delete away from a manager, remove the delete cap
	 * from that role/user after the migration has run.
	 *
	 * @since 6.9.0
	 * @return array<string, string>
	 */
	public static function delete_cap_grant_map(): array {
		return array(
			'ffc_manage_certificates'   => 'ffc_delete_certificates',
			'ffc_manage_appointments'   => 'ffc_delete_appointments',
			'ffc_manage_audiences'      => 'ffc_delete_audiences',
			'ffc_manage_reregistration' => 'ffc_delete_reregistration',
			'ffc_manage_custom_fields'  => 'ffc_delete_custom_fields',
			'ffc_manage_recruitment'    => 'ffc_delete_recruitment',
			'ffc_manage_url_shortener'  => 'ffc_delete_url_shortener',
		);
	}

	/**
	 * Idempotent migration that seeds each `ffc_delete_<domain>` cap onto every
	 * user and role that already holds the matching `ffc_manage_<domain>` cap
	 * (GAP E). Preserves current delete behavior when the destructive tier is
	 * introduced; never removes a `manage` cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_delete_caps_granted_v1` option.
	 *
	 * @since 6.9.0
	 * @return array<string, int> Per-delete-cap count of users seeded.
	 */
	public static function migrate_delete_caps_grant(): array {
		$map    = self::delete_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $manage => $delete ) {
			$counts[ $delete ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				// Seed only where the manage cap is an explicit grant and the
				// delete cap isn't already present (idempotent).
				if ( isset( $user->caps[ $manage ] ) && true === $user->caps[ $manage ]
					&& ! isset( $user->caps[ $delete ] ) ) {
					$user->add_cap( $delete, true );
					++$counts[ $delete ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $manage => $delete ) {
				if ( isset( $role->capabilities[ $manage ] ) && true === $role->capabilities[ $manage ]
					&& ! isset( $role->capabilities[ $delete ] ) ) {
					$role->add_cap( $delete, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of the `manage` cap => the settings sub-caps it seeds on upgrade (#711).
	 *
	 * The one-shot migration {@see self::migrate_settings_split_caps_grant()}
	 * grants every listed sub-cap to each user/role already holding the key cap,
	 * so existing settings managers keep saving SMTP and running danger-zone
	 * actions after those surfaces are carved out of `ffc_manage_settings`. To
	 * withhold a surface from a manager, remove the sub-cap from that role/user
	 * after the migration has run.
	 *
	 * @since 6.15.0
	 * @return array<string, array<int, string>>
	 */
	public static function settings_split_cap_grant_map(): array {
		return array(
			'ffc_manage_settings' => array(
				'ffc_manage_settings_smtp',
				'ffc_manage_settings_dangerzone',
			),
		);
	}

	/**
	 * Idempotent migration seeding the settings sub-caps (#711) onto every user
	 * and role that already holds `ffc_manage_settings`. Preserves current SMTP /
	 * danger-zone behavior when those sub-caps are split out of the blanket cap;
	 * never removes the source cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_settings_split_caps_v1` option.
	 *
	 * @since 6.15.0
	 * @return array<string, int> Per-sub-cap count of users seeded.
	 */
	public static function migrate_settings_split_caps_grant(): array {
		return self::seed_caps( self::settings_split_cap_grant_map() );
	}

	/**
	 * Map of the source cap => the email-template cap it seeds on upgrade (#964).
	 *
	 * The one-shot migration {@see self::migrate_email_templates_cap_grant()}
	 * grants `ffc_manage_email_templates` to every user/role already holding
	 * `ffc_manage_settings`, so existing settings managers keep editing email
	 * copy after the email-template hub is carved out of the blanket cap. To
	 * withhold it from a manager, remove the sub-cap from that role/user after
	 * the migration has run.
	 *
	 * @since 6.20.0
	 * @return array<string, array<int, string>>
	 */
	public static function email_templates_cap_grant_map(): array {
		return array(
			'ffc_manage_settings' => array(
				'ffc_manage_email_templates',
			),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_manage_email_templates` (#964) onto every
	 * user and role that already holds `ffc_manage_settings`. Preserves current
	 * behavior when the email-template hub cap is split out of the blanket cap;
	 * never removes the source cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_email_templates_cap_v1` option.
	 *
	 * @since 6.20.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_email_templates_cap_grant(): array {
		return self::seed_caps( self::email_templates_cap_grant_map() );
	}

	/**
	 * Map of `manage` cap => the `export` cap it seeds on upgrade (GAP G).
	 *
	 * The one-shot migration {@see self::migrate_export_caps_grant()} grants the
	 * value cap to every user/role that already holds the key cap, so existing
	 * managers keep their bulk-export ability after the export tier is split out
	 * of `manage`. To take export away from a manager, remove the export cap from
	 * that role/user after the migration has run.
	 *
	 * Certificates is intentionally absent: `ffc_export_certificates` predates
	 * this split and has always been a standalone cap (never granted by
	 * `ffc_manage_certificates`), so there is nothing to seed for it.
	 *
	 * @since 6.9.0
	 * @return array<string, string>
	 */
	public static function export_cap_grant_map(): array {
		return array(
			'ffc_manage_appointments'   => 'ffc_export_appointments',
			'ffc_manage_reregistration' => 'ffc_export_reregistration',
			'ffc_manage_audiences'      => 'ffc_export_audiences',
		);
	}

	/**
	 * Idempotent migration that seeds each `ffc_export_<domain>` cap onto every
	 * user and role that already holds the matching `ffc_manage_<domain>` cap
	 * (GAP G). Preserves current export behavior when the export tier is split
	 * out of `manage`; never removes a `manage` cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_export_caps_granted_v1` option.
	 *
	 * @since 6.9.0
	 * @return array<string, int> Per-export-cap count of users seeded.
	 */
	public static function migrate_export_caps_grant(): array {
		$map    = self::export_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $manage => $export ) {
			$counts[ $export ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				// Seed only where the manage cap is an explicit grant and the
				// export cap isn't already present (idempotent).
				if ( isset( $user->caps[ $manage ] ) && true === $user->caps[ $manage ]
					&& ! isset( $user->caps[ $export ] ) ) {
					$user->add_cap( $export, true );
					++$counts[ $export ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $manage => $export ) {
				if ( isset( $role->capabilities[ $manage ] ) && true === $role->capabilities[ $manage ]
					&& ! isset( $role->capabilities[ $export ] ) ) {
					$role->add_cap( $export, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of the source cap => the activity-log export cap it seeds on upgrade
	 * (#711 §5). Unlike the other export caps (which split out of `manage`),
	 * activity-log export historically rode the read-only `ffc_view_activity_log`
	 * cap, so the migration seeds `ffc_export_activity_log` onto every current
	 * `ffc_view_activity_log` holder — preserving their export ability when the
	 * dedicated cap is introduced. To take export away from a viewer, remove the
	 * export cap after the migration has run.
	 *
	 * @since 6.15.0
	 * @return array<string, string>
	 */
	public static function activity_log_export_cap_grant_map(): array {
		return array(
			'ffc_view_activity_log' => 'ffc_export_activity_log',
		);
	}

	/**
	 * Idempotent migration seeding `ffc_export_activity_log` (#711 §5) onto every
	 * user and role that already holds `ffc_view_activity_log`. Never removes the
	 * source cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_activity_log_export_cap_v1` option.
	 *
	 * @since 6.15.0
	 * @return array<string, int> Per-export-cap count of users seeded.
	 */
	public static function migrate_activity_log_export_cap_grant(): array {
		$map    = self::activity_log_export_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $source => $export ) {
			$counts[ $export ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $source ] ) && true === $user->caps[ $source ]
					&& ! isset( $user->caps[ $export ] ) ) {
					$user->add_cap( $export, true );
					++$counts[ $export ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $source => $export ) {
				if ( isset( $role->capabilities[ $source ] ) && true === $role->capabilities[ $source ]
					&& ! isset( $role->capabilities[ $export ] ) ) {
					$role->add_cap( $export, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of the manage cap => the send cap it seeds (#1949).
	 *
	 * Sending is split out of managing rules, because an announcement reaches an
	 * audience at once. The migration seeds `ffc_send_date_messages` onto every
	 * current `ffc_manage_date_messages` holder, so nobody loses the ability to send.
	 *
	 * @since 6.42.0
	 * @return array<string, string> Manage cap => the send cap it seeds.
	 */
	public static function date_messages_send_cap_grant_map(): array {
		return array(
			'ffc_manage_date_messages' => 'ffc_send_date_messages',
		);
	}

	/**
	 * Idempotent migration seeding `ffc_send_date_messages` onto every user and
	 * role that already holds `ffc_manage_date_messages` (#1949). Never removes the
	 * source cap. Runs once per install via the Loader, flagged by
	 * `ffc_date_messages_send_cap_v1`.
	 *
	 * @since 6.42.0
	 * @return array<string, int> Send-cap count of users seeded.
	 */
	public static function migrate_date_messages_send_cap_grant(): array {
		$map    = self::date_messages_send_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $manage => $send ) {
			$counts[ $send ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $manage ] ) && true === $user->caps[ $manage ]
					&& ! isset( $user->caps[ $send ] ) ) {
					$user->add_cap( $send, true );
					++$counts[ $send ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $manage => $send ) {
				if ( isset( $role->capabilities[ $manage ] ) && true === $role->capabilities[ $manage ]
					&& ! isset( $role->capabilities[ $send ] ) ) {
					$role->add_cap( $send, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of the manage cap => the delete cap it seeds (#2336).
	 *
	 * Deleting a rule is split out of managing rules, like every delete cap.
	 * The migration seeds `ffc_delete_date_messages` onto every current
	 * `ffc_manage_date_messages` holder, so nobody loses the ability to delete.
	 *
	 * @return array<string, string> Manage cap => the delete cap it seeds.
	 */
	public static function date_messages_delete_cap_grant_map(): array {
		return array(
			'ffc_manage_date_messages' => 'ffc_delete_date_messages',
		);
	}

	/**
	 * Idempotent migration seeding `ffc_delete_date_messages` onto every user
	 * and role that already holds `ffc_manage_date_messages` (#2336). Never
	 * removes the source cap. Runs once per install via the Loader, flagged by
	 * `ffc_date_messages_delete_cap_v1`.
	 *
	 * @return array<string, int> Delete-cap count of users seeded.
	 */
	public static function migrate_date_messages_delete_cap_grant(): array {
		return self::seed_from_map( self::date_messages_delete_cap_grant_map() );
	}

	/**
	 * Seed each target cap onto every user and role holding its source cap,
	 * never removing the source.
	 *
	 * @param array<string, string> $map Source cap => cap it seeds.
	 * @return array<string, int> Users seeded per target cap.
	 */
	private static function seed_from_map( array $map ): array {
		$counts = array();

		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $source => $target ) {
			$counts[ $target ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $source ] ) && true === $user->caps[ $source ]
					&& ! isset( $user->caps[ $target ] ) ) {
					$user->add_cap( $target, true );
					++$counts[ $target ];
				}
			}
		}

		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $source => $target ) {
				if ( isset( $role->capabilities[ $source ] ) && true === $role->capabilities[ $source ]
					&& ! isset( $role->capabilities[ $target ] ) ) {
					$role->add_cap( $target, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of the source cap => the URL-shortener export cap it seeds on upgrade.
	 * Like every other export cap it splits out of `manage`, so the migration
	 * seeds `ffc_export_url_shortener` onto every current `ffc_manage_url_shortener`
	 * holder — preserving their bulk-export ability when the dedicated cap is
	 * introduced. To take export away from a manager, remove the export cap after
	 * the migration has run.
	 *
	 * @since 6.16.0
	 * @return array<string, string>
	 */
	public static function url_shortener_export_cap_grant_map(): array {
		return array(
			'ffc_manage_url_shortener' => 'ffc_export_url_shortener',
		);
	}

	/**
	 * Idempotent migration seeding `ffc_export_url_shortener` onto every user and
	 * role that already holds `ffc_manage_url_shortener`. Never removes the source
	 * cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_url_shortener_export_cap_v1` option.
	 *
	 * @since 6.16.0
	 * @return array<string, int> Per-export-cap count of users seeded.
	 */
	public static function migrate_url_shortener_export_cap_grant(): array {
		$map    = self::url_shortener_export_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $source => $export ) {
			$counts[ $export ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $source ] ) && true === $user->caps[ $source ]
					&& ! isset( $user->caps[ $export ] ) ) {
					$user->add_cap( $export, true );
					++$counts[ $export ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $source => $export ) {
				if ( isset( $role->capabilities[ $source ] ) && true === $role->capabilities[ $source ]
					&& ! isset( $role->capabilities[ $export ] ) ) {
					$role->add_cap( $export, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of `manage` cap => the `import` cap it seeds on upgrade (GAP H).
	 *
	 * The one-shot migration {@see self::migrate_import_caps_grant()} grants the
	 * value cap to every user/role that already holds the key cap, so existing
	 * managers keep their bulk-import ability after the import tier is enforced
	 * strictly. Covers the newly-split `ffc_import_audiences` and the
	 * `ffc_import_recruitment` cap whose umbrella fallback WAS removed in 6.9.0
	 * (custom roles relying on `ffc_manage_recruitment` to import keep working).
	 * Past tense on purpose: `is removed in 6.9.0` reads as a promise for a
	 * release that shipped long ago, and telling a live cycle from finished
	 * history by the tense of a verb is what `DeprecationDueTest` refuses to
	 * do -- a removal date is a marker, never prose.
	 * To take import away from a manager, remove the import cap afterward.
	 *
	 * `ffc_import_reregistration` joined the map in 6.26.0 (#1214). **A new pair
	 * here does not reach an install on its own**: the migration is flagged
	 * once, so an install that already wrote `ffc_import_caps_granted_v1` would
	 * never run it again and the new cap would silently reach nobody. The flag
	 * is therefore bumped alongside the pair (`_v2` in `Loader`), which is safe
	 * because every grant below is guarded on the cap not already being
	 * present — re-running seeds only what is missing.
	 *
	 * @since 6.9.0
	 * @return array<string, string>
	 */
	public static function import_cap_grant_map(): array {
		return array(
			'ffc_manage_audiences'      => 'ffc_import_audiences',
			'ffc_manage_recruitment'    => 'ffc_import_recruitment',
			'ffc_manage_reregistration' => 'ffc_import_reregistration',
		);
	}

	/**
	 * Idempotent migration that seeds each `ffc_import_<domain>` cap onto every
	 * user and role that already holds the matching `ffc_manage_<domain>` cap
	 * (GAP H). Preserves current import behavior when the import tier is enforced
	 * strictly; never removes a `manage` cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_import_caps_granted_v1` option.
	 *
	 * @since 6.9.0
	 * @return array<string, int> Per-import-cap count of users seeded.
	 */
	public static function migrate_import_caps_grant(): array {
		$map    = self::import_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $manage => $import ) {
			$counts[ $import ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				// Seed only where the manage cap is an explicit grant and the
				// import cap isn't already present (idempotent).
				if ( isset( $user->caps[ $manage ] ) && true === $user->caps[ $manage ]
					&& ! isset( $user->caps[ $import ] ) ) {
					$user->add_cap( $import, true );
					++$counts[ $import ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $manage => $import ) {
				if ( isset( $role->capabilities[ $manage ] ) && true === $role->capabilities[ $manage ]
					&& ! isset( $role->capabilities[ $import ] ) ) {
					$role->add_cap( $import, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Map of source cap => the recruitment-reasons cap it seeds on upgrade
	 * (GAP I). Unlike the delete/export/import maps (all keyed on a `manage`
	 * cap), reasons split into a *pair*: the read tier is seeded from whoever
	 * could already see the Reasons tab (`ffc_view_recruitment`), and the edit
	 * tier from whoever could already edit reasons via the umbrella
	 * (`ffc_manage_recruitment`). This preserves both read and edit access when
	 * the reasons sub-domain is carved out of the page/umbrella caps.
	 *
	 * @since 6.9.0
	 * @return array<string, string>
	 */
	public static function reasons_cap_grant_map(): array {
		return array(
			'ffc_view_recruitment'   => 'ffc_view_recruitment_reasons',
			'ffc_manage_recruitment' => 'ffc_manage_recruitment_reasons',
		);
	}

	/**
	 * Idempotent migration that seeds the recruitment-reasons caps onto every
	 * user/role that already holds the matching source cap (GAP I). Preserves
	 * current read/edit access when the Reasons tab is moved onto its own strict
	 * 3-state tier; never removes a source cap.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_reasons_caps_wired_v1` option.
	 *
	 * @since 6.9.0
	 * @return array<string, int> Per-reasons-cap count of users seeded.
	 */
	public static function migrate_reasons_caps_grant(): array {
		$map    = self::reasons_cap_grant_map();
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $source => $reasons_cap ) {
			$counts[ $reasons_cap ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $source ] ) && true === $user->caps[ $source ]
					&& ! isset( $user->caps[ $reasons_cap ] ) ) {
					$user->add_cap( $reasons_cap, true );
					++$counts[ $reasons_cap ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $source => $reasons_cap ) {
				if ( isset( $role->capabilities[ $source ] ) && true === $role->capabilities[ $source ]
					&& ! isset( $role->capabilities[ $reasons_cap ] ) ) {
					$role->add_cap( $reasons_cap, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * Move admins from role-capability grants to the `ffc_administrator` role.
	 *
	 * Historically {@see \FreeFormCertificate\Loader::ensure_admin_capabilities()}
	 * granted the 43 `ADMIN_CAPABILITIES` directly to the native `administrator`
	 * role. This one-shot migration switches to the role model instead:
	 *
	 *   1. Every EXISTING administrator is given the `ffc_administrator` role as
	 *      an additional role (they keep `administrator` for `manage_options`),
	 *      so no FFC access is lost.
	 *   2. The FFC admin caps previously granted to the native `administrator`
	 *      role are stripped, so that role stops carrying plugin caps.
	 *
	 * Administrators created AFTER this migration are NOT auto-elevated — the
	 * `ffc_administrator` role is granted explicitly from then on (per the
	 * agreed model). Order matters: step 1 assigns the role before step 2
	 * strips the caps, so there is no window where an admin lacks access.
	 *
	 * @since 6.16.0
	 * @return array{roles_assigned:int, caps_stripped:int}
	 */
	public static function migrate_admin_role_assignment(): array {
		$counts = array(
			'roles_assigned' => 0,
			'caps_stripped'  => 0,
		);

		// The `ffc_administrator` role is registered on `init:1`, which runs
		// after the `plugins_loaded` migration sequence on the very first
		// request. Self-heal so the back-fill never no-ops against a role that
		// has not been created yet.
		if ( ! get_role( 'ffc_administrator' ) ) {
			RoleRegistrar::register_module_roles();
		}

		// 1. Back-fill: assign `ffc_administrator` to every current admin.
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		foreach ( $admins as $admin_id ) {
			$user = get_userdata( (int) $admin_id );
			if ( ! $user ) {
				continue;
			}
			if ( ! in_array( 'ffc_administrator', (array) $user->roles, true ) ) {
				$user->add_role( 'ffc_administrator' );
				++$counts['roles_assigned'];
			}
		}

		// 2. Stop polluting the native `administrator` role: strip the FFC admin
		// caps the old grant added. Admins keep every FFC cap through the
		// `ffc_administrator` role assigned in step 1.
		$admin_role = get_role( 'administrator' );
		if ( $admin_role ) {
			foreach ( CapabilityManager::ADMIN_CAPABILITIES as $cap ) {
				if ( isset( $admin_role->capabilities[ $cap ] ) ) {
					$admin_role->remove_cap( $cap );
					++$counts['caps_stripped'];
				}
			}
		}

		return $counts;
	}

	/**
	 * #739 RBAC-redesign capability renames (grammar / consistency pass).
	 *
	 * Distinct from {@see self::taxonomy_cap_renames()} (already flagged as run
	 * on existing installs) — these ship in a separate one-shot so upgrades pick
	 * them up. Role renames are handled apart, in {@see self::migrate_role_renames()}.
	 *
	 * @since 6.16.0
	 * @return array<string, string>
	 */
	public static function rbac_cap_renames(): array {
		return array(
			'ffc_scheduling_bypass' => 'ffc_bypass_appointments',
		);
	}

	/**
	 * Apply {@see self::rbac_cap_renames()} to user-meta grants + role defs.
	 *
	 * @since 6.16.0
	 * @return array<string, int> Old cap slug => number of user-meta rewrites.
	 */
	public static function migrate_rbac_cap_renames(): array {
		$renames = self::rbac_cap_renames();
		$counts  = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $renames ) );
		foreach ( $renames as $old => $new ) {
			$counts[ $old ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( isset( $user->caps[ $old ] ) ) {
					$value = (bool) $user->caps[ $old ];
					$user->add_cap( $new, $value );
					$user->remove_cap( $old );
					++$counts[ $old ];
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $renames as $old => $new ) {
				if ( isset( $role->capabilities[ $old ] ) ) {
					$value = (bool) $role->capabilities[ $old ];
					$role->add_cap( $new, $value );
					$role->remove_cap( $old );
				}
			}
		}

		return $counts;
	}

	/**
	 * #739 RBAC-redesign role renames.
	 *
	 * Role slugs (not caps) — the renamed definitions are registered by
	 * {@see RoleRegistrar::register_module_roles()}; this reassigns every user
	 * from the old role to the new one and then removes the orphaned old role,
	 * so no access is lost on upgrade.
	 *
	 * @since 6.16.0
	 * @return array<string, string>
	 */
	public static function role_renames(): array {
		return array(
			'ffc_user'                    => 'ffc_end_user',
			'ffc_operator'                => 'ffc_readonly',
			'ffc_self_scheduling_manager' => 'ffc_appointments_manager',
			// #739 §3.2/§6 — pluralize the domain token to match the caps, and
			// align the recruitment read-only tier to the uniform vocabulary
			// (auditor → viewer). Folded into the same one-shot migration so
			// user-meta / role defs are rewritten a single time.
			'ffc_certificate_manager'     => 'ffc_certificates_manager',
			'ffc_audience_manager'        => 'ffc_audiences_manager',
			'ffc_recruitment_auditor'     => 'ffc_recruitment_viewer',
		);
	}

	/**
	 * Apply {@see self::role_renames()}: reassign users + drop old roles.
	 *
	 * @since 6.16.0
	 * @return array<string, int> Old role slug => number of users reassigned.
	 */
	public static function migrate_role_renames(): array {
		$renames = self::role_renames();

		// Ensure the renamed roles exist before reassigning users onto them.
		// `register_role()` creates `ffc_end_user` (the end-user role);
		// `register_module_roles()` creates the module-manager roles
		// (`ffc_readonly`, `ffc_appointments_manager`, …).
		RoleRegistrar::register_role();
		RoleRegistrar::register_module_roles();

		$counts = array();
		$users  = self::users_with_ffc_grants( array_keys( $renames ) );
		foreach ( $renames as $old => $new ) {
			$counts[ $old ] = 0;
			foreach ( $users as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				if ( in_array( $old, (array) $user->roles, true ) ) {
					$user->add_role( $new );
					$user->remove_role( $old );
					++$counts[ $old ];
				}
			}
			remove_role( $old );
		}

		return $counts;
	}

	/**
	 * Map of the source cap => the identity-resolution cap it seeds (#1368).
	 *
	 * Seeded from `ffc_manage_settings_dangerzone` rather than from the
	 * blanket `ffc_manage_settings`, because that is who can run the
	 * destructive maintenance today -- so nobody loses an ability they
	 * already had, and nobody gains one they did not.
	 *
	 * The point of the new cap is what happens AFTER this runs: the identity
	 * queue can then be delegated to whoever does the HR round-trips by
	 * granting `ffc_manage_identities` alone, without handing them delete-all
	 * and the cleanups.
	 *
	 * @since 6.28.2
	 * @return array<string, array<int, string>>
	 */
	public static function identities_cap_grant_map(): array {
		return array(
			'ffc_manage_settings_dangerzone' => array(
				'ffc_manage_identities',
			),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_manage_identities` onto every user and
	 * role already holding `ffc_manage_settings_dangerzone`.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_identities_cap_v1` option.
	 *
	 * @since 6.28.2
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_identities_cap_grant(): array {
		return self::seed_caps( self::identities_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the identity-verb split (#1397).
	 *
	 * @since 6.28.4
	 * @return array<string, array<int, string>>
	 */
	public static function identity_verbs_cap_grant_map(): array {
		return array(
			'ffc_manage_identities' => array(
				'ffc_split_identities',
				'ffc_merge_identities',
			),
		);
	}

	/**
	 * Idempotent migration seeding the two identity verbs onto every user and
	 * role already holding `ffc_manage_identities`.
	 *
	 * WITHOUT IT THE SPLIT IS A SILENT REVOCATION.
	 *
	 * Splitting and merging were reachable with `ffc_manage_identities` alone
	 * until #1397 gave them capabilities of their own. Adding a gate without
	 * seeding it takes both verbs away from everybody who could use them
	 * yesterday -- and takes them away QUIETLY, since the screen simply stops
	 * offering the buttons. Seeding restores the status quo and leaves the
	 * split to do what it is for: letting an administrator hand out the queue
	 * WITHOUT them, from here on.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_identity_verbs_cap_v1` option.
	 *
	 * @since 6.28.4
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_identity_verbs_cap_grant(): array {
		return self::seed_caps( self::identity_verbs_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the quiz grading cap (#1732).
	 *
	 * @since 6.39.0
	 * @return array<string, array<int, string>>
	 */
	public static function grade_cap_grant_map(): array {
		return array(
			'ffc_edit_certificates' => array( 'ffc_grade_certificates' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_grade_certificates` onto every user
	 * and role already holding `ffc_edit_certificates`: whoever could open a
	 * submission to fix it can grade it, until an administrator says not.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_grade_cap_v1` option.
	 *
	 * @since 6.39.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_grade_cap_grant(): array {
		return self::seed_caps( self::grade_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the reregistration PII cap (#1815).
	 *
	 * @since 6.40.0
	 * @return array<string, array<int, string>>
	 */
	public static function reregistration_pii_cap_grant_map(): array {
		return array(
			'ffc_manage_reregistration' => array( 'ffc_view_reregistration_pii' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_view_reregistration_pii` onto every
	 * user and role already holding `ffc_manage_reregistration`. Before #1815
	 * the details modal, which decrypts CPF / RF / RG, was gated on the manage
	 * cap; the PII cap now gates it, so whoever could open it keeps opening
	 * it until an administrator says not.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_reregistration_pii_cap_v1` option.
	 *
	 * @since 6.40.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_reregistration_pii_cap_grant(): array {
		return self::seed_caps( self::reregistration_pii_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the audiences PII cap (#1863).
	 *
	 * @since 6.40.0
	 * @return array<string, array<int, string>>
	 */
	public static function audiences_pii_cap_grant_map(): array {
		return array(
			'ffc_manage_audiences' => array( 'ffc_view_audiences_pii' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_view_audiences_pii` onto every user
	 * and role already holding `ffc_manage_audiences`. Before #1863 the
	 * audience screens revealed an account's email through the appointments
	 * PII cap; the module's own cap now gates it, and whoever manages
	 * audiences keeps revealing until an administrator says not.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_audiences_pii_cap_v1` option.
	 *
	 * @since 6.40.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_audiences_pii_cap_grant(): array {
		return self::seed_caps( self::audiences_pii_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the address reveal caps (#2109).
	 *
	 * @since 6.43.0
	 * @return array<string, array<int, string>>
	 */
	public static function ip_pii_caps_grant_map(): array {
		return array(
			'ffc_view_activity_log' => array( 'ffc_view_activity_log_pii' ),
			'ffc_manage_settings'   => array( 'ffc_view_settings_pii' ),
		);
	}

	/**
	 * Idempotent migration seeding the address reveal caps onto every user
	 * and role already holding the screen's cap: `ffc_view_activity_log_pii`
	 * onto activity log viewers, who saw every address in clear until #2109,
	 * and `ffc_view_settings_pii` onto settings managers, who saw the top
	 * blocked addresses in clear on the Rate Limit tab.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_ip_pii_caps_v1` option.
	 *
	 * @since 6.43.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_ip_pii_caps_grant(): array {
		return self::seed_caps( self::ip_pii_caps_grant_map() );
	}

	/**
	 * Source-to-target map for the REST submit cap (#1861).
	 *
	 * @since 6.40.0
	 * @return array<string, array<int, string>>
	 */
	public static function forms_api_submit_cap_grant_map(): array {
		return array(
			'ffc_view_forms_api' => array( 'ffc_submit_forms_api' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_submit_forms_api` onto every user and
	 * role already holding `ffc_view_forms_api`. The submit route was
	 * anonymous before #1861; an integration holding the read cap keeps
	 * submitting until an administrator says not.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_forms_api_submit_cap_v1` option.
	 *
	 * @since 6.40.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_forms_api_submit_cap_grant(): array {
		return self::seed_caps( self::forms_api_submit_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the certificate check-in cap (#2892): the
	 * caps of the tiers that hold it, Certificates - Submissions Operator
	 * and Certificates - Forms Manager.
	 *
	 * @since 7.0.0
	 * @return array<string, array<int, string>>
	 */
	public static function checkin_certificates_cap_grant_map(): array {
		return array(
			'ffc_edit_certificates' => array( 'ffc_checkin_certificates' ),
			'ffc_manage_forms'      => array( 'ffc_checkin_certificates' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_checkin_certificates` onto every user
	 * and role already holding `ffc_edit_certificates` or `ffc_manage_forms`,
	 * so whoever runs certificate forms today sees their terminal readings.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_checkin_certificates_cap_v1` option.
	 *
	 * @since 7.0.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_checkin_certificates_cap_grant(): array {
		return self::seed_caps( self::checkin_certificates_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the check-in terminals cap (#2744).
	 *
	 * @since 7.0.0
	 * @return array<string, array<int, string>>
	 */
	public static function terminals_cap_grant_map(): array {
		return array(
			'ffc_manage_audiences' => array( 'ffc_manage_audiences_terminals' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_manage_audiences_terminals` onto
	 * every user and role already holding `ffc_manage_audiences`: the
	 * Manager tier and above, which is where the capability sits, so nobody
	 * who runs audience calendars today loses the terminals.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_terminals_cap_v1` option.
	 *
	 * @since 7.0.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_terminals_cap_grant(): array {
		return self::seed_caps( self::terminals_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the attendance corrections cap (#3240).
	 *
	 * @since 7.5.0
	 * @return array<string, array<int, string>>
	 */
	public static function edit_attendance_cap_grant_map(): array {
		return array(
			'ffc_manage_audiences' => array( 'ffc_edit_audiences_attendance' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_edit_audiences_attendance` onto
	 * every user and role already holding `ffc_manage_audiences`: the
	 * Manager tier and above, where the capability sits, so whoever runs
	 * audience calendars today can still correct a closed day.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_edit_attendance_cap_v1` option.
	 *
	 * @since 7.5.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_edit_attendance_cap_grant(): array {
		return self::seed_caps( self::edit_attendance_cap_grant_map() );
	}

	/**
	 * Source-to-target map for the presence devices cap (#2743).
	 *
	 * @since 7.0.0
	 * @return array<string, array<int, string>>
	 */
	public static function presence_cap_grant_map(): array {
		return array(
			'ffc_manage_audiences' => array( 'ffc_manage_audiences_presence' ),
		);
	}

	/**
	 * Idempotent migration seeding `ffc_manage_audiences_presence` onto every
	 * user and role already holding `ffc_manage_audiences`, so whoever runs
	 * audience calendars today can also look after their presence devices.
	 *
	 * Runs once per install via {@see \FreeFormCertificate\Loader} on
	 * `plugins_loaded`, flagged by the `ffc_presence_cap_v1` option.
	 *
	 * @since 7.0.0
	 * @return array<string, int> Per-target-cap count of users seeded.
	 */
	public static function migrate_presence_cap_grant(): array {
		return self::seed_caps( self::presence_cap_grant_map() );
	}

	/**
	 * Every edge a seeding migration in this class follows: source cap =>
	 * the caps it seeds onto the roles holding the source.
	 *
	 * Read by {@see self::role_tier_removals()}, because those seeds walk
	 * EVERY role, the FFC ones included: on a fresh install the roles exist
	 * (activation registers them) before the first `plugins_loaded` runs the
	 * seeds, so a role holding a source receives its targets whether or not
	 * its tier owns them -- `ffc_manage_settings` would bring the SMTP and
	 * Danger Zone caps to the FFC Settings Manager, and through the danger
	 * zone the identity caps.
	 *
	 * @since 6.40.0
	 * @return array<string, list<string>>
	 */
	private static function seed_grant_edges(): array {
		$edges = array();

		// The `source => target` maps.
		$single = array(
			self::delete_cap_grant_map(),
			self::export_cap_grant_map(),
			self::import_cap_grant_map(),
			self::activity_log_export_cap_grant_map(),
			self::url_shortener_export_cap_grant_map(),
			self::reasons_cap_grant_map(),
			self::date_messages_delete_cap_grant_map(),
			self::date_messages_send_cap_grant_map(),
		);
		foreach ( $single as $map ) {
			foreach ( $map as $source => $target ) {
				$edges[ $source ][] = $target;
			}
		}

		// The `source => targets[]` maps.
		$multiple = array(
			self::settings_split_cap_grant_map(),
			self::email_templates_cap_grant_map(),
			self::identities_cap_grant_map(),
			self::identity_verbs_cap_grant_map(),
			self::grade_cap_grant_map(),
			self::reregistration_pii_cap_grant_map(),
			self::audiences_pii_cap_grant_map(),
			self::ip_pii_caps_grant_map(),
			self::forms_api_submit_cap_grant_map(),
			self::presence_cap_grant_map(),
			self::terminals_cap_grant_map(),
			self::checkin_certificates_cap_grant_map(),
			self::edit_attendance_cap_grant_map(),
		);
		foreach ( $multiple as $map ) {
			foreach ( $map as $source => $targets ) {
				foreach ( $targets as $target ) {
					$edges[ $source ][] = $target;
				}
			}
		}

		return $edges;
	}

	/**
	 * The caps each FFC role loses on the #1860 tier alignment.
	 *
	 * Per role (every one but `ffc_administrator`), the union of:
	 *
	 * - the administrator-only caps
	 *   ({@see CapabilityManager::ADMINISTRATOR_ONLY_CAPABILITIES}) -- the
	 *   activity log leaves the read-only role here;
	 * - the bypass, for Personal Calendars - Bookings Operator and Manager;
	 * - whatever the seeding migrations would add from the caps the role
	 *   holds, followed to a fixed point ({@see self::seed_grant_edges()});
	 *
	 * minus the caps the role's tier defines. A cap the definition grants is
	 * never on the list, so the step only takes away what the tier does not
	 * own.
	 *
	 * @since 6.40.0
	 * @return array<string, list<string>> Role slug => caps to remove.
	 */
	public static function role_tier_removals(): array {
		$explicit = array(
			'ffc_appointments_operator' => array( 'ffc_bypass_appointments' ),
			'ffc_appointments_manager'  => array( 'ffc_bypass_appointments' ),
		);
		$edges    = self::seed_grant_edges();
		$removals = array();

		foreach ( CapabilityManager::module_roles_definition() as $slug => $def ) {
			if ( 'ffc_administrator' === $slug ) {
				continue;
			}
			$held    = $def['caps'];
			$reached = array();
			$queue   = $held;
			while ( array() !== $queue ) {
				$source = (string) array_shift( $queue );
				foreach ( $edges[ $source ] ?? array() as $target ) {
					if ( ! in_array( $target, $reached, true ) ) {
						$reached[] = $target;
						$queue[]   = $target;
					}
				}
			}
			$candidates = array_unique(
				array_merge(
					CapabilityManager::ADMINISTRATOR_ONLY_CAPABILITIES,
					$explicit[ $slug ] ?? array(),
					$reached
				)
			);
			$remove     = array_values( array_diff( $candidates, $held ) );
			if ( array() !== $remove ) {
				$removals[ $slug ] = $remove;
			}
		}

		return $removals;
	}

	/**
	 * Align the stored FFC roles with the #1860 tiers and labels.
	 *
	 * Three halves, because `RoleRegistrar::register_module_roles()` only
	 * ever ADDS:
	 *
	 * 1. Register, so a role new in this release (Short URLs, Date Messages,
	 *    FFC Settings, Audience Calendars Administrator) exists and a role
	 *    whose tier grew holds its new caps.
	 * 2. Remove {@see self::role_tier_removals()} from each stored role.
	 * 3. Rewrite the display name stored in the roles option. WordPress keeps
	 *    the name given to `add_role()`, and the relabel on `wp_roles_init`
	 *    changes it in memory only, so anything reading the option directly
	 *    would still show the old label.
	 *
	 * Role definitions only: a capability granted to a user personally is
	 * that user's, and stays.
	 *
	 * Runs once per install from `Loader::register_ffc_roles_safe()` on
	 * `init` (the labels are translated, so not on `plugins_loaded`), after
	 * every seeding migration has run, flagged by `ffc_role_tiers_v1`.
	 *
	 * @since 6.40.0
	 * @return array{caps_removed: int, roles_renamed: int}
	 */
	public static function migrate_role_tiers(): array {
		$counts = array(
			'caps_removed'  => 0,
			'roles_renamed' => 0,
		);

		RoleRegistrar::register_module_roles();

		foreach ( self::role_tier_removals() as $slug => $caps ) {
			$role = get_role( $slug );
			if ( ! $role instanceof \WP_Role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				if ( isset( $role->capabilities[ $cap ] ) ) {
					$role->remove_cap( $cap );
					++$counts['caps_removed'];
				}
			}
		}

		$counts['roles_renamed'] = self::rename_stored_role_labels();

		return $counts;
	}

	/**
	 * Rewrite the stored name of every FFC-managed role to its current label.
	 * Renames only, so it is safe to run on its own (#1949: "Date Messages"
	 * became "Messages").
	 *
	 * @since 6.42.0
	 * @return int Roles renamed.
	 */
	public static function rename_stored_role_labels(): int {
		$wp_roles = wp_roles();
		$stored   = get_option( $wp_roles->role_key );
		if ( ! is_array( $stored ) ) {
			return 0;
		}
		$renamed = 0;
		foreach ( RoleRegistrar::ffc_managed_role_labels() as $slug => $label ) {
			if ( isset( $stored[ $slug ] ) && is_array( $stored[ $slug ] ) && ( $stored[ $slug ]['name'] ?? '' ) !== $label ) {
				$stored[ $slug ]['name'] = $label;
				++$renamed;
			}
		}
		if ( $renamed > 0 ) {
			update_option( $wp_roles->role_key, $stored );
		}
		return $renamed;
	}

	/**
	 * Role-label rename on its own, for installs whose tier migration already ran
	 * before a label changed. Flagged by `ffc_module_role_labels_v1` (#1949).
	 *
	 * @since 6.42.0
	 * @return array<string, int> `roles_renamed` => count.
	 */
	public static function migrate_module_role_labels(): array {
		return array( 'roles_renamed' => self::rename_stored_role_labels() );
	}

	/**
	 * Seed every target capability onto whoever already holds its source.
	 *
	 * ONE BODY, BECAUSE THERE WERE ALREADY TWO IDENTICAL ONES
	 *
	 * The settings-split and email-template grants were byte-identical apart
	 * from the map they read, and #1368 would have added a third copy. Three
	 * identical bodies is the recurring, reader-facing kind of duplication
	 * `CLAUDE.md` says consistency should win over leaving alone -- and a
	 * later fix applied to one copy and not the others is the defect this
	 * removes by construction.
	 *
	 * The `export_cap_grant_map()` family is deliberately NOT routed through
	 * here: it is shaped `source => target` rather than `source => targets[]`,
	 * so folding it in would mean a shape check inside the loop to serve one
	 * caller.
	 *
	 * Idempotent on both halves: a target already present is skipped, and
	 * only an EXPLICIT `true` grant of the source seeds it -- a `false` entry
	 * is a deliberate denial and must not be read as a holder.
	 *
	 * @since 6.28.2
	 * @param array<string, array<int, string>> $map Source cap => target caps.
	 * @return array<string, int> Per-target count of users seeded.
	 */
	private static function seed_caps( array $map ): array {
		$counts = array();

		// 1. User-meta grants.
		$users = self::users_with_ffc_grants( array_keys( $map ) );
		foreach ( $map as $source => $targets ) {
			foreach ( $targets as $target ) {
				if ( ! isset( $counts[ $target ] ) ) {
					$counts[ $target ] = 0;
				}
				foreach ( $users as $user_id ) {
					$user = get_userdata( (int) $user_id );
					if ( ! $user ) {
						continue;
					}
					if ( isset( $user->caps[ $source ] ) && true === $user->caps[ $source ]
						&& ! isset( $user->caps[ $target ] ) ) {
						$user->add_cap( $target, true );
						++$counts[ $target ];
					}
				}
			}
		}

		// 2. Role definitions — administrator + every FFC/custom role.
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( ! $role ) {
				continue;
			}
			foreach ( $map as $source => $targets ) {
				foreach ( $targets as $target ) {
					if ( isset( $role->capabilities[ $source ] ) && true === $role->capabilities[ $source ]
						&& ! isset( $role->capabilities[ $target ] ) ) {
						$role->add_cap( $target, true );
					}
				}
			}
		}

		return $counts;
	}
}
