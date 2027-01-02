<?php
/**
 * Audience Activator
 *
 * Creates database tables for audience booking system.
 * This system allows users with permission to book audiences/groups for specific environments.
 *
 * Tables created:
 * - wp_ffc_audience_schedules: Calendar configurations
 * - wp_ffc_audience_schedule_permissions: User permissions per calendar
 * - wp_ffc_audience_environments: Physical locations/rooms
 * - wp_ffc_audience_holidays: Holidays per calendar
 * - wp_ffc_audiences: Audience groups (with hierarchy)
 * - wp_ffc_audience_members: Users belonging to audience groups
 * - wp_ffc_audience_bookings: Booking records
 * - wp_ffc_audience_booking_audiences: N:N booking to audiences
 * - wp_ffc_audience_booking_users: N:N booking to individual users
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
 * Plugin activation tasks for audience.
 */
class AudienceActivator {

	use \FreeFormCertificate\Core\DatabaseHelperTrait;

	/**
	 * Revision of the columns {@see self::maybe_heal_columns()} adds. Bump it in
	 * the PR that adds one, so installs on the same `FFC_VERSION` heal too.
	 *
	 * @var string
	 */
	public const SCHEMA_REVISION = '41';

	/**
	 * Option holding the revision last applied.
	 *
	 * @var string
	 */
	public const SCHEMA_REVISION_OPTION = 'ffc_audience_schema_revision';

	/**
	 * Create all audience-related tables
	 *
	 * Called during plugin activation.
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		self::create_schema();
		self::register_capabilities();
	}

	/**
	 * Every table this module declares, and its composite indexes -- the
	 * schema half of {@see self::create_tables()}, which is what an update
	 * applied in place heals (#2343). The capability grant stays activation's.
	 *
	 * @return void
	 */
	private static function create_schema(): void {
		self::create_schedules_table();
		self::create_schedule_permissions_table();
		self::create_environments_table();
		self::create_holidays_table();
		self::create_audiences_table();
		self::create_audience_members_table();
		self::create_bookings_table();
		self::create_booking_audiences_table();
		self::create_booking_users_table();
		self::create_attendance_table();
		self::create_checkin_windows_table();
		self::create_form_invites_table();
		self::create_presence_devices_table();
		self::create_presence_requests_table();
		self::create_terminals_table();
		self::create_terminal_pairings_table();
		self::add_composite_indexes();
	}

	/**
	 * Register audience booking capabilities
	 *
	 * Adds the ffc_view_own_audience_bookings capability to appropriate roles.
	 *
	 * @return void
	 */
	public static function register_capabilities(): void {
		// Get the ffc_end_user role.
		$ffc_user_role = get_role( 'ffc_end_user' );
		if ( $ffc_user_role ) {
			$ffc_user_role->add_cap( 'ffc_view_own_audience_bookings' );
		}

		// WordPress's own `subscriber` role is deliberately NOT given this
		// capability (#1302). It used to be, which put an FFC capability on a
		// core role on every install — and it reached every subscriber on the
		// site, member of an audience or not. What it was covering is that only
		// the self-join route granted the capability; the admin-side paths did
		// not. `AudienceWriter::add_member()` now grants it at the single point
		// all of them pass through, so membership carries the capability and no
		// role WordPress owns has to.

		// Administrator already has all caps via manage_options.
	}

	/**
	 * Create schedules table
	 *
	 * Stores calendar configurations for audience booking.
	 *
	 * @return void
	 */
	private static function create_schedules_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_schedules';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text DEFAULT NULL,
            environment_label varchar(100) DEFAULT NULL COMMENT 'Custom label for environments (default: Environments)',
            visibility enum('public','private') DEFAULT 'private',
            future_days_limit int(10) unsigned DEFAULT NULL COMMENT 'NULL = no limit, only applies to non-admin',
            notify_on_booking tinyint(1) DEFAULT 1,
            notify_on_cancellation tinyint(1) DEFAULT 1,
            notify_admin_on_booking tinyint(1) DEFAULT 0,
            notify_admin_on_cancellation tinyint(1) DEFAULT 0,
            admin_notification_emails text DEFAULT NULL,
            email_template_booking text DEFAULT NULL,
            email_template_cancellation text DEFAULT NULL,
            include_ics tinyint(1) DEFAULT 0,
            show_event_list tinyint(1) DEFAULT 0 COMMENT 'Show event list alongside calendar',
            event_list_position enum('side','below') DEFAULT 'side' COMMENT 'Position of event list',
            status enum('active','inactive') DEFAULT 'active',
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            booking_label_singular varchar(50) DEFAULT NULL COMMENT 'Custom singular label for booking badge',
            booking_label_plural varchar(50) DEFAULT NULL COMMENT 'Custom plural label for booking badge',
            audience_badge_format enum('name','parent_name') DEFAULT 'name' COMMENT 'How audience badges display: name only or parent: child',
            is_isolated tinyint(1) DEFAULT 0 COMMENT 'Ignore conflicts from other schedules',
            admin_bypass tinyint(1) DEFAULT 1 COMMENT 'Audience bypass holders may book outside the rules',
            post_event_form_id bigint(20) unsigned DEFAULT NULL,
            post_event_window_days smallint(5) unsigned DEFAULT NULL,
            post_event_attendees_only tinyint(1) DEFAULT 0,
            post_event_auto_issue tinyint(1) DEFAULT 0,
            appearance_names longtext DEFAULT NULL,
            allow_multi_day tinyint(1) DEFAULT 1,
            allow_time_selection tinyint(1) DEFAULT 1,
            certificate_signers varchar(32) DEFAULT NULL COMMENT 'Signer ids by position, comma-separated',
            checkin_auto tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Check-in windows open on their own',
            checkin_opens_before smallint(6) DEFAULT NULL COMMENT 'Minutes a window opens before each day starts, NULL for the default',
            checkin_closes_after smallint(6) DEFAULT NULL COMMENT 'Minutes a window closes after each day ends, NULL for the default',
            PRIMARY KEY (id),
            KEY idx_status (status),
            KEY idx_created_by (created_by)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create schedule permissions table
	 *
	 * Stores user permissions per calendar.
	 *
	 * @return void
	 */
	private static function create_schedule_permissions_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_schedule_permissions';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            schedule_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            can_book tinyint(1) DEFAULT 1,
            can_cancel_others tinyint(1) DEFAULT 0,
            can_override_conflicts tinyint(1) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_schedule_user (schedule_id, user_id),
            KEY idx_user (user_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create environments table
	 *
	 * Stores physical locations/rooms within a schedule.
	 *
	 * @return void
	 */
	private static function create_environments_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_environments';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            schedule_id bigint(20) unsigned NOT NULL,
            name varchar(255) NOT NULL,
            color varchar(7) DEFAULT '#3788d8' COMMENT 'Hex color for visual identification',
            description text DEFAULT NULL,
            working_hours longtext DEFAULT NULL COMMENT 'JSON: {mon: {start, end, closed}, ...}',
            status enum('active','inactive') DEFAULT 'active',
            location_id varchar(64) NOT NULL DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_schedule (schedule_id),
            KEY idx_status (status)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create holidays table
	 *
	 * Stores holidays/closed dates per calendar.
	 *
	 * @return void
	 */
	private static function create_holidays_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_holidays';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            schedule_id bigint(20) unsigned NOT NULL,
            holiday_date date NOT NULL,
            description varchar(255) DEFAULT NULL,
            kind varchar(20) NOT NULL DEFAULT 'holiday',
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_schedule_date (schedule_id, holiday_date),
            KEY idx_date (holiday_date)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create audiences table
	 *
	 * Stores audience groups with 3-level hierarchy (parent/child/grandchild).
	 *
	 * @return void
	 */
	private static function create_audiences_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audiences';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            color varchar(7) DEFAULT '#3788d8' COMMENT 'Hex color for visual identification',
            parent_id bigint(20) unsigned DEFAULT NULL COMMENT 'NULL = parent group, otherwise child',
            status enum('active','inactive') DEFAULT 'active',
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            allow_self_join tinyint(1) DEFAULT 0 COMMENT 'Allow users to join/leave from dashboard',
            members_only tinyint(1) DEFAULT 0 COMMENT 'Top-level: tree hidden from the Join groups panel for non-members',
            require_membership tinyint(1) DEFAULT 0 COMMENT 'Top-level: a member cannot leave the last group of the tree',
            PRIMARY KEY (id),
            KEY idx_parent (parent_id),
            KEY idx_status (status)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create audience members table
	 *
	 * Stores users belonging to audience groups.
	 *
	 * @return void
	 */
	private static function create_audience_members_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_members';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            audience_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_audience_user (audience_id, user_id),
            KEY idx_user (user_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create bookings table
	 *
	 * Stores booking records.
	 *
	 * @return void
	 */
	private static function create_bookings_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_bookings';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            environment_id bigint(20) unsigned NOT NULL,
            booking_date date NOT NULL,
            start_time time NOT NULL,
            end_time time NOT NULL,
            is_all_day tinyint(1) DEFAULT 0 COMMENT 'All-day event flag',
            booking_type enum('audience','individual') NOT NULL,
            description varchar(300) NOT NULL COMMENT 'Required, 15-300 chars',
            status enum('active','cancelled') DEFAULT 'active',
            created_by bigint(20) unsigned NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            cancelled_by bigint(20) unsigned DEFAULT NULL,
            cancelled_at bigint(20) unsigned DEFAULT NULL,
            cancellation_reason varchar(500) DEFAULT NULL COMMENT 'Required when cancelling',
            end_date date DEFAULT NULL COMMENT 'Last day of a range, NULL for a single day',
            time_mode enum('daily','span') DEFAULT NULL COMMENT 'Hours of a range: daily or span',
            skipped_dates text DEFAULT NULL COMMENT 'JSON list of blocked days a range left out',
            day_times text DEFAULT NULL COMMENT 'JSON hours of each day of a span, frozen at creation',
            attendance_mode enum('single','total') DEFAULT NULL,
            attendance_min_percent tinyint(3) unsigned DEFAULT NULL,
            post_event_custom tinyint(1) DEFAULT 0,
            post_event_form_id bigint(20) unsigned DEFAULT NULL,
            post_event_window_days smallint(5) unsigned DEFAULT NULL,
            post_event_attendees_only tinyint(1) DEFAULT NULL,
            post_event_auto_issue tinyint(1) DEFAULT NULL,
            certificate_signers varchar(32) DEFAULT NULL COMMENT 'Signer ids by position, comma-separated, NULL follows the calendar',
            certificate_template_id bigint(20) unsigned DEFAULT NULL COMMENT 'Certificate template, NULL follows the form',
            series_id bigint(20) unsigned DEFAULT NULL COMMENT 'First booking of its weekly series',
            checkin_open tinyint(1) NOT NULL DEFAULT 0,
            checkin_qr tinyint(1) NOT NULL DEFAULT 1,
            checkin_terminal tinyint(1) NOT NULL DEFAULT 1,
            checkin_join tinyint(1) NOT NULL DEFAULT 0,
            checkin_opens_before smallint(6) DEFAULT NULL COMMENT 'Minutes the check-in window opens before each day starts',
            checkin_closes_after smallint(6) DEFAULT NULL COMMENT 'Minutes the check-in window closes after each day ends',
            checkin_auto tinyint(1) DEFAULT NULL COMMENT 'Window opens on its own, NULL follows the calendar',
            checkout_required tinyint(1) NOT NULL DEFAULT 0,
            checkout_rule enum('stay','window') DEFAULT NULL,
            checkout_min_stay smallint(5) unsigned DEFAULT NULL COMMENT 'Minutes of stay before the check-out',
            checkout_opens_before smallint(5) unsigned DEFAULT NULL COMMENT 'Minutes before each day ends the check-out opens',
            checkout_closes_after smallint(5) unsigned DEFAULT NULL COMMENT 'Minutes after each day ends the check-out closes',
            group_id bigint(20) unsigned DEFAULT NULL COMMENT 'First booking of its event across spaces',
            attendance_scope varchar(10) NOT NULL DEFAULT 'space' COMMENT 'space keeps a list per space, event keeps one list',
            operator_key char(64) DEFAULT NULL COMMENT 'Keyed hash of the event operator access key, NULL when none',
            checkin_qr_fixed tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Projected check-in code stays the same, 0 rotates it',
            checkin_qr_key char(32) DEFAULT NULL COMMENT 'Secret of the space fixed check-in code, replaced to void it',
            PRIMARY KEY (id),
            KEY idx_date (booking_date),
            KEY idx_status (status),
            KEY idx_created_by (created_by),
            KEY idx_env_status_date (environment_id, status, booking_date),
            KEY idx_end_booking_date (end_date, booking_date),
            KEY idx_series (series_id),
            KEY idx_group (group_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the attendance table (#1947).
	 *
	 * One row per person, booking and day they were present. `user_id` is
	 * nullable because a row is a record: deleting the account drops the link
	 * and keeps the line (CLAUDE.md "Security & PII conventions"). The unique
	 * key is what makes a second check-in on the same day a no-op.
	 *
	 * @return void
	 */
	private static function create_attendance_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_attendance';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned DEFAULT NULL,
            attendance_date date NOT NULL,
            checked_at bigint(20) unsigned NOT NULL,
            method enum('qr','manual','terminal') NOT NULL DEFAULT 'qr',
            marked_by bigint(20) unsigned DEFAULT NULL,
            checkout_due tinyint(1) NOT NULL DEFAULT 0,
            checked_out_at bigint(20) unsigned DEFAULT NULL,
            checkout_method enum('qr','manual','terminal') DEFAULT NULL,
            checkout_by bigint(20) unsigned DEFAULT NULL,
            mark_reason text DEFAULT NULL,
            entry_environment_id bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_booking_user_date (booking_id,user_id,attendance_date),
            KEY idx_user (user_id),
            KEY idx_booking_date (booking_id,attendance_date),
            KEY idx_date_method (attendance_date,method)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the check-in windows table (#1947).
	 *
	 * A window is one opening of check-in for one day of a booking. Its id
	 * enters the QR signature, so reopening invalidates every code shown
	 * before; `closes_at` is the automatic close, `closed_at` the actual one.
	 * `geofence_locations` lists the saved geofence locations a check-in must
	 * fall inside (comma-separated registry ids), NULL for none.
	 *
	 * @return void
	 */
	private static function create_checkin_windows_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_checkin_windows';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            window_date date NOT NULL,
            rotation_seconds smallint(5) unsigned NOT NULL DEFAULT 60,
            opened_at bigint(20) unsigned NOT NULL,
            opened_by bigint(20) unsigned DEFAULT NULL,
            closes_at bigint(20) unsigned NOT NULL,
            closed_at bigint(20) unsigned DEFAULT NULL,
            closed_by bigint(20) unsigned DEFAULT NULL,
            geofence_locations varchar(255) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_booking_date (booking_id,window_date)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the post-event invitations table (#1948).
	 *
	 * One row per person and booking whose post-event form invitation was
	 * sent; the unique key is what makes a second send update the row rather
	 * than add one. A row is a relationship, not a record: it is deleted with
	 * the account.
	 *
	 * @return void
	 */
	private static function create_form_invites_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_form_invites';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            form_id bigint(20) unsigned NOT NULL,
            sent_at bigint(20) unsigned NOT NULL,
            send_count smallint(5) unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY uq_booking_user (booking_id,user_id),
            KEY idx_user (user_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the presence devices table (#2741).
	 *
	 * One row per device key a user activated. A row is active while
	 * `revoked_at` is null; a revoked row stays, because it is what reserves
	 * the device to its account for 30 days and what the change limit counts.
	 * `is_change` is decided when the row is written: 1 when the user had a
	 * device before and this one is a different device.
	 *
	 * @return void
	 */
	private static function create_presence_devices_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_presence_devices';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            device_id varchar(64) NOT NULL,
            key_id varchar(16) NOT NULL,
            public_key varchar(100) NOT NULL,
            signals_hash varchar(64) DEFAULT NULL,
            is_change tinyint(1) NOT NULL DEFAULT 0,
            activated_at bigint(20) unsigned NOT NULL,
            revoked_at bigint(20) unsigned DEFAULT NULL,
            revoked_reason varchar(20) DEFAULT NULL,
            revoked_by bigint(20) unsigned DEFAULT NULL,
            released_at bigint(20) unsigned DEFAULT NULL,
            released_by bigint(20) unsigned DEFAULT NULL,
            attested_at bigint(20) unsigned DEFAULT NULL,
            signals_dismissed_at bigint(20) unsigned DEFAULT NULL,
            platform varchar(40) DEFAULT NULL,
            browser varchar(40) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_key_id (key_id),
            KEY idx_user (user_id),
            KEY idx_device (device_id),
            KEY idx_signals (signals_hash)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the presence requests table (#2741).
	 *
	 * An enrolment the rules refused for a reason an administrator can lift
	 * (a device reserved to another account, the change limit) leaves one
	 * pending request here. Approving it lets the next enrolment through
	 * once, and that enrolment marks it used.
	 *
	 * @return void
	 */
	private static function create_presence_requests_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_presence_requests';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            device_id varchar(64) NOT NULL,
            reason varchar(20) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            created_at bigint(20) unsigned NOT NULL,
            decided_at bigint(20) unsigned DEFAULT NULL,
            decided_by bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_user_status (user_id,status),
            KEY idx_status (status)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the check-in terminals table (#2744).
	 *
	 * One row per paired terminal. The terminal holds the token; the site
	 * keeps only its SHA-256, so a copy of the table does not pair anything.
	 * `bookings` is the JSON list of booking ids the terminal may record
	 * attendance for. A row is active while `revoked_at` is null and
	 * `expires_at` is ahead; a revoked row stays, as the record of who paired
	 * it and who ended it.
	 *
	 * @return void
	 */
	private static function create_terminals_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_terminals';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            device_hash char(64) NOT NULL,
            label varchar(100) NOT NULL DEFAULT '',
            bookings text NOT NULL,
            removed text DEFAULT NULL,
            paired_by bigint(20) unsigned DEFAULT NULL,
            paired_at bigint(20) unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            last_seen_at bigint(20) unsigned DEFAULT NULL,
            queued int(10) unsigned NOT NULL DEFAULT 0,
            readings int(10) unsigned NOT NULL DEFAULT 0,
            auto_end_hours smallint(5) unsigned DEFAULT NULL,
            refused_after_revocation int(10) unsigned NOT NULL DEFAULT 0,
            location_id varchar(64) NOT NULL DEFAULT '',
            join_public_key varchar(100) NOT NULL DEFAULT '',
            join_key_at bigint(20) unsigned DEFAULT NULL,
            next_token_hash char(64) DEFAULT NULL,
            previous_token_hash char(64) DEFAULT NULL,
            token_rotated_at bigint(20) unsigned DEFAULT NULL,
            ended_reason varchar(32) NOT NULL DEFAULT '',
            network_hash char(16) DEFAULT NULL,
            network_changed_at bigint(20) unsigned DEFAULT NULL,
            network_switches smallint(5) unsigned NOT NULL DEFAULT 0,
            network_alert_at bigint(20) unsigned DEFAULT NULL,
            revoked_at bigint(20) unsigned DEFAULT NULL,
            revoked_by bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_token (token_hash),
            KEY idx_next_token (next_token_hash),
            KEY idx_previous_token (previous_token_hash),
            KEY idx_paired_by (paired_by),
            KEY idx_expires (expires_at)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create the terminal pairings table (#2744).
	 *
	 * One row per pairing code an operator generated. The code itself is
	 * never stored, only its keyed hash; a row lives five minutes and is
	 * spent by the pairing that uses it.
	 *
	 * @return void
	 */
	private static function create_terminal_pairings_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_terminal_pairings';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            code_hash char(64) NOT NULL,
            label varchar(100) NOT NULL DEFAULT '',
            bookings text NOT NULL,
            created_by bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            used_at bigint(20) unsigned DEFAULT NULL,
            terminal_id bigint(20) unsigned DEFAULT NULL,
            auto_end_hours smallint(5) unsigned DEFAULT NULL,
            location_id varchar(64) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY uq_code (code_hash),
            KEY idx_expires (expires_at)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create booking audiences table
	 *
	 * N:N relationship between bookings and audience groups.
	 *
	 * @return void
	 */
	private static function create_booking_audiences_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_booking_audiences';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            audience_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY unique_booking_audience (booking_id, audience_id),
            KEY idx_audience (audience_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create booking users table
	 *
	 * N:N relationship between bookings and individual users.
	 *
	 * @return void
	 */
	private static function create_booking_users_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_audience_booking_users';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY unique_booking_user (booking_id, user_id),
            KEY idx_user (user_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Run migrations on plugin load
	 * This ensures migrations run even if plugin wasn't re-activated
	 *
	 * @since 4.7.0
	 * @return void
	 */
	/**
	 * Version gate: the chain below only needs to run once per `FFC_VERSION`
	 * (#1231).
	 *
	 * Without it, `AudienceActivator::maybe_migrate()` probed the schema on
	 * EVERY request -- anonymous frontend included -- because `table_exists()`
	 * is an uncached `SHOW TABLES LIKE` and every `add_column_if_missing()`
	 * fires a `SHOW COLUMNS` before deciding to do nothing. Summed across the
	 * `Loader`'s four chains, that was 48 DDL queries per page on an install
	 * with nothing to migrate.
	 *
	 * **The gate is `FFC_VERSION`, and NOT a one-shot marker, on purpose.**
	 * These calls exist because an in-place plugin update (wp-admin's "Update"
	 * button) does NOT fire `register_activation_hook` -- the property to
	 * preserve is "the schema heals itself after an update", not "it runs on
	 * every request". With `FFC_VERSION` the constant changes on the update and
	 * the chain runs once on the first request after it, identical to what it
	 * did before. With a one-shot boolean, a column introduced in a future
	 * release would never reach whoever already had the marker stored.
	 *
	 * The option is written **after** the body, so a failure partway through
	 * does not lock the chain at a version it never finished applying.
	 */
	public static function maybe_migrate(): void {
		// Columns added between releases heal on their own gate first (#1918).
		self::maybe_heal_columns();

		// Version gate (#1231) -- see the note just above the signature.
		$ffc_schema_option = 'ffc_audience_schema_version';
		if ( get_option( $ffc_schema_option, '' ) === FFC_VERSION ) {
			return;
		}

		global $wpdb;

		// Every table this module declares, on an install that was updated
		// rather than activated (#2343). The column heal above already ran,
		// and each create returns at once when its table is there.
		self::create_schema();

		$schedules_table = $wpdb->prefix . 'ffc_audience_schedules';

		if ( self::table_exists( $schedules_table ) ) {
			self::migrate_environment_label_column();
			self::migrate_booking_is_all_day_column();
			self::migrate_environment_color_column();
			self::migrate_schedule_event_list_columns();
			self::migrate_schedule_audience_badge_format_column();
			self::migrate_schedule_booking_label_columns();
			self::migrate_schedule_isolated_column();
			self::migrate_schedule_admin_notification_columns();
			self::migrate_schedule_admin_bypass_column();
			// One-shot: rewrite stored email templates {token} -> {{token}} (#653).
			AudienceEmailTokenMigration::maybe_migrate();
		}

		self::migrate_audience_self_join_column();
		self::migrate_subscriber_cap_to_members();

		update_option( $ffc_schema_option, FFC_VERSION );
	}

	/**
	 * Move `ffc_view_own_audience_bookings` off the `subscriber` role and onto
	 * the people who actually belong to an audience (#1302).
	 *
	 * **The order is forced and is the opposite of the intuitive one.**
	 * `CapabilityManager::grant_audience_capabilities()` skips a user who
	 * already `has_cap()`, and a capability inherited from a role answers that
	 * question yes — so back-filling while `subscriber` still carries the
	 * capability grants nothing at all to the very users this exists for. The
	 * role is stripped first, and only then are the members seeded.
	 *
	 * The flag is written last, so an interrupted run is retried on the next
	 * request rather than leaving members without the capability forever.
	 *
	 * The walk is over `ffc_audience_members`, not over the user base: work is
	 * proportional to how many people belong to an audience, which is the
	 * prefilter rule #1254 established for the capability migrations.
	 *
	 * @since 6.26.0
	 * @return void
	 */
	private static function migrate_subscriber_cap_to_members(): void {
		$flag = 'ffc_audience_cap_off_subscriber_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}

		$subscriber_role = get_role( 'subscriber' );
		if ( $subscriber_role instanceof \WP_Role ) {
			$subscriber_role->remove_cap( 'ffc_view_own_audience_bookings' );
		}

		global $wpdb;
		$members_table = $wpdb->prefix . 'ffc_audience_members';

		if ( self::table_exists( $members_table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration over the plugin's own table; there is no WordPress API for it and the result is used once.
			$member_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i', $members_table ) );

			foreach ( (array) $member_ids as $member_id ) {
				if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
					\FreeFormCertificate\UserDashboard\CapabilityManager::grant_audience_capabilities( (int) $member_id );
				}
			}
		}

		update_option( $flag, '1', true );
	}

	/**
	 * Migrate schedules table to add environment_label column
	 *
	 * Allows each calendar to define a custom label for its environments
	 * (e.g. "Salas", "Consultórios", "Categorias") instead of the default "Ambientes".
	 *
	 * @since 4.7.0
	 * @return void
	 */
	private static function migrate_environment_label_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		// Add environment_label column after description.
		self::add_column_if_missing(
			$table_name,
			'environment_label',
			"varchar(100) DEFAULT NULL COMMENT 'Custom label for environments (default: Environments)'",
			'description'
		);
	}

	/**
	 * Migrate bookings table to add is_all_day column
	 *
	 * @since 4.8.0
	 * @return void
	 */
	private static function migrate_booking_is_all_day_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		self::add_column_if_missing(
			$table_name,
			'is_all_day',
			"tinyint(1) DEFAULT 0 COMMENT 'All-day event flag'",
			'end_time'
		);
	}

	/**
	 * Migrate environments table to add color column
	 *
	 * @since 4.8.0
	 * @return void
	 */
	private static function migrate_environment_color_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_environments';

		self::add_column_if_missing(
			$table_name,
			'color',
			"varchar(7) DEFAULT '#3788d8' COMMENT 'Hex color for visual identification'",
			'name'
		);
	}

	/**
	 * Migrate schedules table to add event list columns
	 *
	 * @since 4.8.0
	 * @return void
	 */
	private static function migrate_schedule_event_list_columns(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'show_event_list',
			"tinyint(1) DEFAULT 0 COMMENT 'Show event list alongside calendar'",
			'include_ics'
		);
		self::add_column_if_missing(
			$table_name,
			'event_list_position',
			"enum('side','below') DEFAULT 'side' COMMENT 'Position of event list'",
			'show_event_list'
		);
	}

	/**
	 * Migrate schedules table to add booking_label_singular / booking_label_plural columns.
	 *
	 * Custom labels for the booking count badge shown in calendar day cells
	 * (e.g. "atendimento" / "atendimentos" instead of "reserva" / "reservas").
	 *
	 * @since 4.9.0
	 * @return void
	 */
	private static function migrate_schedule_booking_label_columns(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'booking_label_singular',
			"varchar(50) DEFAULT NULL COMMENT 'Custom singular label for booking badge'"
		);
		self::add_column_if_missing(
			$table_name,
			'booking_label_plural',
			"varchar(50) DEFAULT NULL COMMENT 'Custom plural label for booking badge'"
		);
	}

	/**
	 * Migrate schedules table to add audience_badge_format column.
	 *
	 * Controls how audience badges are displayed on the frontend:
	 * 'name' (default) shows only the audience name,
	 * 'parent_name' shows "Parent: Child".
	 *
	 * @since 4.9.0
	 * @return void
	 */
	private static function migrate_schedule_audience_badge_format_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'audience_badge_format',
			"enum('name','parent_name') DEFAULT 'name' COMMENT 'How audience badges display: name only or parent: child'"
		);
	}

	/**
	 * Migrate schedules table to add is_isolated column
	 *
	 * When enabled, the schedule ignores audience and user conflicts from
	 * other schedules — only conflicts within the same schedule are checked.
	 *
	 * @since 5.0.0
	 * @return void
	 */
	private static function migrate_schedule_isolated_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'is_isolated',
			"tinyint(1) DEFAULT 0 COMMENT 'Ignore conflicts from other schedules'"
		);
	}

	/**
	 * Migrate schedules table to add the admin-notification columns.
	 *
	 * Adds an opt-in (default off) admin notification for audience bookings and
	 * cancellations — mirroring the self-scheduling calendars — plus a
	 * per-schedule recipient list (empty = fall back to the site admin email).
	 *
	 * @since 6.14.0
	 * @return void
	 */
	private static function migrate_schedule_admin_notification_columns(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'notify_admin_on_booking',
			"tinyint(1) DEFAULT 0 COMMENT 'Notify admin on new booking'",
			'notify_on_cancellation'
		);
		self::add_column_if_missing(
			$table_name,
			'notify_admin_on_cancellation',
			"tinyint(1) DEFAULT 0 COMMENT 'Notify admin on cancellation'",
			'notify_admin_on_booking'
		);
		self::add_column_if_missing(
			$table_name,
			'admin_notification_emails',
			"text DEFAULT NULL COMMENT 'Comma-separated admin recipients (empty = site admin)'",
			'notify_admin_on_cancellation'
		);
	}

	/**
	 * Migrate schedules table to add the admin_bypass column (#1859).
	 *
	 * The per-calendar "Admin bypass" toggle, mirroring the one personal
	 * calendars keep in their config. It defaults on, so an existing calendar
	 * keeps letting administrators book outside its rules after the update.
	 *
	 * @since 6.40.0
	 * @return void
	 */
	private static function migrate_schedule_admin_bypass_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		self::add_column_if_missing(
			$table_name,
			'admin_bypass',
			"tinyint(1) DEFAULT 1 COMMENT 'Audience bypass holders may book outside the rules'"
		);
	}

	/**
	 * Migrate audiences table to add allow_self_join column
	 *
	 * When enabled, logged-in users can join/leave the audience group
	 * from their dashboard (max 2 groups per user).
	 *
	 * @since 4.9.9
	 * @return void
	 */
	private static function migrate_audience_self_join_column(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audiences';

		if ( ! self::table_exists( $table_name ) ) {
			return;
		}

		self::add_column_if_missing(
			$table_name,
			'allow_self_join',
			"tinyint(1) DEFAULT 0 COMMENT 'Allow users to join/leave from dashboard'"
		);
	}

	/**
	 * Heal the columns this module gained without a version bump (#1918).
	 *
	 * The `FFC_VERSION` gate above runs the chain once per release, which is
	 * right for production and wrong for the testes site: `develop` deploys
	 * there on every merge under the same `FFC_VERSION`, so a column added
	 * mid-batch would reach it only at the next release, and every write
	 * naming the column would fail until then. This gate is the module's own
	 * schema revision instead: bump {@see self::SCHEMA_REVISION} in the PR that
	 * adds a column here, and the next request on every install adds it.
	 *
	 * Tables only, never activation's side effects (CLAUDE.md "Schema-
	 * reachability guard"): `add_column_if_missing()` and nothing else. The
	 * option is written when a table is missing, because the table's `CREATE`
	 * already carries every column listed here; it is not written when an
	 * `ALTER` failed, so the next request tries again instead of the install
	 * running for good without the column.
	 *
	 * @return void
	 */
	private static function maybe_heal_columns(): void {
		if ( get_option( self::SCHEMA_REVISION_OPTION, '' ) === self::SCHEMA_REVISION ) {
			return;
		}

		global $wpdb;

		$healed = self::migrate_audience_tree_access_columns();
		$healed = self::migrate_booking_range_columns() && $healed;
		$healed = self::migrate_booking_day_times_column() && $healed;
		$healed = self::migrate_booking_indexes() && $healed;
		$healed = self::migrate_booking_timestamps() && $healed;
		$healed = self::migrate_booking_series_column() && $healed;
		$healed = self::migrate_booking_attendance_columns() && $healed;
		$healed = self::migrate_booking_checkin_columns() && $healed;
		$healed = self::migrate_booking_checkin_window_columns() && $healed;
		$healed = self::migrate_booking_checkout_columns() && $healed;
		$healed = self::migrate_booking_group_column() && $healed;
		$healed = self::migrate_booking_attendance_scope_column() && $healed;
		$healed = self::migrate_booking_operator_key_column() && $healed;
		$healed = self::migrate_booking_fixed_qr_columns() && $healed;
		$healed = self::migrate_post_event_form_columns() && $healed;
		$healed = self::migrate_certificate_signers_columns() && $healed;
		$healed = self::migrate_booking_certificate_template_column() && $healed;
		$healed = self::migrate_checkin_auto_columns() && $healed;
		$healed = self::migrate_checkin_auto_default() && $healed;
		$healed = self::migrate_holiday_kind_column() && $healed;
		$healed = self::migrate_schedule_appearance_names_column() && $healed;
		$healed = self::migrate_schedule_booking_shape_columns() && $healed;
		$healed = self::migrate_environment_location_column() && $healed;

		// The attendance tables of #1947 and the invitations of #1948 reach
		// upgraded installs here: the version-gated chain below never creates
		// a table (#1311).
		self::create_attendance_table();
		self::create_checkin_windows_table();
		self::create_form_invites_table();
		// The presence devices of #2741, the same way.
		self::create_presence_devices_table();
		self::create_presence_requests_table();
		// The terminals of #2744, the same way.
		self::create_terminals_table();
		self::create_terminal_pairings_table();
		$healed = self::migrate_attendance_method_terminal() && $healed;
		$healed = self::migrate_attendance_checkout_columns() && $healed;
		$healed = self::migrate_attendance_reason_column() && $healed;
		$healed = self::migrate_attendance_entry_column() && $healed;
		$healed = self::migrate_attendance_indexes() && $healed;
		$healed = self::migrate_presence_admin_columns() && $healed;
		$healed = self::migrate_terminal_removed_column() && $healed;
		$healed = $healed
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_attendance' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_checkin_windows' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_form_invites' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_presence_devices' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_presence_requests' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_terminals' )
			&& self::table_exists( $wpdb->prefix . 'ffc_audience_terminal_pairings' );

		if ( $healed ) {
			update_option( self::SCHEMA_REVISION_OPTION, self::SCHEMA_REVISION );
		}
	}

	/**
	 * What the Presence devices screen reads (#2743): when the device's last
	 * attestation was signed, so the screen can say until when it works
	 * offline, and when an administrator dismissed its shared-signals alert.
	 *
	 * @return bool Whether the table now has both columns, or does not exist yet.
	 */
	private static function migrate_presence_admin_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_presence_devices';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'attested_at', 'bigint(20) unsigned DEFAULT NULL', 'released_by' );
		self::add_column_if_missing( $table_name, 'signals_dismissed_at', 'bigint(20) unsigned DEFAULT NULL', 'attested_at' );
		// The platform and browser families of the phone, shown on the
		// app's Activate presence screen and the admin list (#2781).
		self::add_column_if_missing( $table_name, 'platform', 'varchar(40) DEFAULT NULL', 'signals_dismissed_at' );
		self::add_column_if_missing( $table_name, 'browser', 'varchar(40) DEFAULT NULL', 'platform' );

		return self::has_columns( $table_name, array( 'attested_at', 'signals_dismissed_at', 'platform', 'browser' ) );
	}

	/**
	 * When each event left a terminal's queue (#2746): a JSON map of booking
	 * id to the moment it was removed, so a reading the terminal took
	 * offline while the event was still in its queue is still recorded.
	 * And what the Terminals screen counts (#2748): the readings a terminal
	 * holds unsent, and the attendances it recorded.
	 *
	 * @return bool Whether the column exists, or the table does not exist yet.
	 */
	private static function migrate_terminal_removed_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_terminals';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'removed', 'text DEFAULT NULL', 'bookings' );
		// What the Terminals screen counts (#2748): the readings the terminal
		// last said it holds unsent, and the attendances it recorded.
		self::add_column_if_missing( $table_name, 'queued', 'int(10) unsigned NOT NULL DEFAULT 0', 'last_seen_at' );
		self::add_column_if_missing( $table_name, 'readings', 'int(10) unsigned NOT NULL DEFAULT 0', 'queued' );
		// How long after its last event the terminal ends itself, chosen
		// when it was paired (#2781); empty means the Check-in settings.
		self::add_column_if_missing( $table_name, 'auto_end_hours', 'smallint(5) unsigned DEFAULT NULL', 'readings' );
		// The queued readings a revoked terminal sent that it took after the
		// revocation, refused and counted on the Terminals screen (#2802).
		self::add_column_if_missing( $table_name, 'refused_after_revocation', 'int(10) unsigned NOT NULL DEFAULT 0', 'auto_end_hours' );
		$pairings = $wpdb->prefix . 'ffc_audience_terminal_pairings';
		if ( self::table_exists( $pairings ) ) {
			self::add_column_if_missing( $pairings, 'auto_end_hours', 'smallint(5) unsigned DEFAULT NULL', 'terminal_id' );
			// The GPS location a terminal follows (#2900); empty for one
			// paired to chosen events.
			self::add_column_if_missing( $pairings, 'location_id', "varchar(64) NOT NULL DEFAULT ''", 'auto_end_hours' );
			if ( ! self::has_columns( $pairings, array( 'auto_end_hours', 'location_id' ) ) ) {
				return false;
			}
		}
		self::add_column_if_missing( $table_name, 'location_id', "varchar(64) NOT NULL DEFAULT ''", 'refused_after_revocation' );
		// The public key the terminal signs its on-site sign-up codes with
		// (#2968), base64url of the raw P-256 point, and when it was set.
		self::add_column_if_missing( $table_name, 'join_public_key', "varchar(100) NOT NULL DEFAULT ''", 'location_id' );
		self::add_column_if_missing( $table_name, 'join_key_at', 'bigint(20) unsigned DEFAULT NULL', 'join_public_key' );
		// The token the site offered next, the one it replaced, when that
		// happened, and why the terminal ended when the site ended it (#3000).
		self::add_column_if_missing( $table_name, 'next_token_hash', 'char(64) DEFAULT NULL', 'join_key_at' );
		self::add_column_if_missing( $table_name, 'previous_token_hash', 'char(64) DEFAULT NULL', 'next_token_hash' );
		self::add_column_if_missing( $table_name, 'token_rotated_at', 'bigint(20) unsigned DEFAULT NULL', 'previous_token_hash' );
		self::add_column_if_missing( $table_name, 'ended_reason', "varchar(32) NOT NULL DEFAULT ''", 'token_rotated_at' );
		// The network the terminal last called from, as a keyed hash, and how
		// often it alternated between networks, for the Terminals screen (#3000).
		self::add_column_if_missing( $table_name, 'network_hash', 'char(16) DEFAULT NULL', 'ended_reason' );
		self::add_column_if_missing( $table_name, 'network_changed_at', 'bigint(20) unsigned DEFAULT NULL', 'network_hash' );
		self::add_column_if_missing( $table_name, 'network_switches', 'smallint(5) unsigned NOT NULL DEFAULT 0', 'network_changed_at' );
		self::add_column_if_missing( $table_name, 'network_alert_at', 'bigint(20) unsigned DEFAULT NULL', 'network_switches' );
		self::add_index_if_missing( $table_name, 'idx_next_token', '(next_token_hash)' );
		self::add_index_if_missing( $table_name, 'idx_previous_token', '(previous_token_hash)' );

		return self::has_columns( $table_name, array( 'removed', 'queued', 'readings', 'auto_end_hours', 'refused_after_revocation', 'location_id', 'join_public_key', 'join_key_at', 'next_token_hash', 'previous_token_hash', 'token_rotated_at', 'ended_reason', 'network_hash', 'network_changed_at', 'network_switches', 'network_alert_at' ) );
	}

	/**
	 * Let the attendance method say `terminal` (#2740).
	 *
	 * The table's `CREATE` already carries the value, so a table created on
	 * this revision needs nothing; one created earlier has the two-value enum
	 * and would refuse a terminal reading. `MODIFY` keeps every stored value,
	 * since it only adds one.
	 *
	 * @return bool Whether the column accepts `terminal`, or the table does not exist yet.
	 */
	private static function migrate_attendance_method_terminal(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_audience_attendance';

		if ( ! self::table_exists( $table ) ) {
			return true;
		}

		$type = self::attendance_method_type( $table );
		if ( false === strpos( $type, "'terminal'" ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema heal of the plugin's own table, gated on the module's schema revision; dbDelta cannot widen an enum.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY method enum('qr','manual','terminal') NOT NULL DEFAULT 'qr'", $table ) );
			$type = self::attendance_method_type( $table );
		}

		return false !== strpos( $type, "'terminal'" );
	}

	/**
	 * The attendance method column's declared type, as the server reports it.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	private static function attendance_method_type( string $table ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the plugin's own table's definition once, inside the revision-gated heal.
		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'method' ) );
		$column  = is_array( $columns ) ? ( $columns[0] ?? null ) : null;

		return is_object( $column ) && isset( $column->Type ) ? (string) $column->Type : '';
	}

	/**
	 * Whether a table holds every column named, after the heal ran.
	 * `add_column_if_missing()` answers `false` both for a column that was
	 * already there and for an `ALTER` that failed, so its answer cannot say
	 * whether the schema is complete; reading the columns back can.
	 *
	 * @param string   $table_name Table name.
	 * @param string[] $columns    Column names.
	 * @return bool
	 */
	private static function has_columns( string $table_name, array $columns ): bool {
		foreach ( $columns as $column ) {
			if ( ! self::column_exists( $table_name, $column ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add the range columns to bookings (#1946).
	 *
	 * All three default to NULL, so a stored single-day booking reads exactly as
	 * before: `end_date` NULL means one day, `time_mode` and `skipped_dates` apply
	 * only to a range.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_booking_range_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'end_date', 'date DEFAULT NULL', 'booking_date' );
		self::add_column_if_missing( $table_name, 'time_mode', "enum('daily','span') DEFAULT NULL", 'end_date' );
		self::add_column_if_missing( $table_name, 'skipped_dates', 'text DEFAULT NULL', 'time_mode' );

		return self::has_columns( $table_name, array( 'end_date', 'time_mode', 'skipped_dates' ) );
	}

	/**
	 * Add the frozen hours of a span to bookings (#2243), and freeze them on
	 * the active spans that do not end in the past.
	 *
	 * A span's middle days took the space's opening window read at every
	 * conflict check, so editing the working hours moved bookings already
	 * made. The hours each span takes today are written once, which is what
	 * those readers computed until now; past spans are left as they are,
	 * since nothing books against them any more. The walk is bounded by the
	 * active spans still to happen, a handful on any install.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_booking_day_times_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'day_times', 'text DEFAULT NULL', 'skipped_dates' );
		if ( ! self::has_columns( $table_name, array( 'day_times' ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration over the plugin's own table; there is no WordPress API for it and the result is used once.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, environment_id, booking_date, end_date, time_mode, skipped_dates, day_times, start_time, end_time FROM %i
                WHERE status = 'active' AND time_mode = 'span' AND day_times IS NULL AND end_date > booking_date AND end_date >= CURDATE()",
				$table_name
			)
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_object( $row ) ) {
				continue;
			}
			$days = array();
			foreach ( AudienceBookingRules::booked_days( (string) ( $row->booking_date ?? '' ), (string) ( $row->end_date ?? '' ), isset( $row->skipped_dates ) ? (string) $row->skipped_dates : null ) as $day ) {
				$days[] = array( 'date' => $day ) + AudienceBookingRules::stored_day_times( $row, $day );
			}
			$frozen = AudienceBookingRules::encode_day_times( $days, 'span' );
			if ( null !== $frozen ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration over the plugin's own table; there is no WordPress API for it.
				$wpdb->update( $table_name, array( 'day_times' => $frozen ), array( 'id' => (int) ( $row->id ?? 0 ) ), array( '%s' ), array( '%d' ) );
			}
		}

		return true;
	}

	/**
	 * Index the attendance by day and method (#2981): the terminal's daily
	 * count by method reads `attendance_date` with no booking, which no
	 * existing key leads with.
	 *
	 * @return bool Whether the index is in place.
	 */
	private static function migrate_attendance_indexes(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_attendance';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_index_if_missing( $table_name, 'idx_date_method', '(attendance_date, method)' );
		return self::index_exists( $table_name, 'idx_date_method' );
	}

	/**
	 * Give bookings the two indexes their hot reads need, and drop the ones
	 * they replace (#2243).
	 *
	 * The conflict read and the writer's `FOR UPDATE` filter on the space,
	 * `status = 'active'` and a `booking_date` range, so the equality columns
	 * come first: `(environment_id, status, booking_date)`. It replaces
	 * `(environment_id, booking_date, status)`, whose range column in the
	 * middle left `status` unused, and `(environment_id)`, a prefix of it.
	 * The hourly invitation scan reads `end_date` in a range, or a NULL
	 * `end_date` and `booking_date` in a range; `(end_date, booking_date)`
	 * serves both halves. The new indexes are added before the old ones go,
	 * so the space is never without an index on `environment_id`.
	 *
	 * @return bool Whether the table now has exactly these indexes, or does not exist yet.
	 */
	private static function migrate_booking_indexes(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_index_if_missing( $table_name, 'idx_env_status_date', '(environment_id, status, booking_date)' );
		self::add_index_if_missing( $table_name, 'idx_end_booking_date', '(end_date, booking_date)' );
		if ( ! self::index_exists( $table_name, 'idx_env_status_date' ) || ! self::index_exists( $table_name, 'idx_end_booking_date' ) ) {
			return false;
		}

		foreach ( array( 'idx_env_date_status', 'idx_environment' ) as $replaced ) {
			if ( self::index_exists( $table_name, $replaced ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema change on the plugin's own table; WordPress exposes no API for DROP INDEX.
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table_name, $replaced ) );
			}
		}

		return ! self::index_exists( $table_name, 'idx_env_date_status' ) && ! self::index_exists( $table_name, 'idx_environment' );
	}

	/**
	 * Add the column that ties the occurrences of a weekly series (#2243).
	 *
	 * Each occurrence stays an ordinary booking, with its own attendance,
	 * invitations and cancellation; `series_id` names the first one, so the
	 * series can be told once and cancelled from a date onward.
	 *
	 * @return bool Whether the column and its index exist, or the table does not exist yet.
	 */
	private static function migrate_booking_series_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'series_id', 'bigint(20) unsigned DEFAULT NULL', 'post_event_attendees_only' );
		self::add_index_if_missing( $table_name, 'idx_series', '(series_id)' );

		return self::has_columns( $table_name, array( 'series_id' ) ) && self::index_exists( $table_name, 'idx_series' );
	}

	/**
	 * Add the column that ties the spaces of one event (#3348).
	 *
	 * An event in several spaces is one booking per space; `group_id` names
	 * the booking of its first space on that date, so the event can be told
	 * once and its spaces found from any of them.
	 *
	 * @return bool Whether the column and its index exist, or the table does not exist yet.
	 */
	private static function migrate_booking_group_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'group_id', 'bigint(20) unsigned DEFAULT NULL', 'checkout_closes_after' );
		self::add_index_if_missing( $table_name, 'idx_group', '(group_id)' );

		return self::has_columns( $table_name, array( 'group_id' ) ) && self::index_exists( $table_name, 'idx_group' );
	}

	/**
	 * Add how an event in several spaces counts attendance (#3348): one list
	 * per space, or one list for the whole event, kept on its first booking.
	 *
	 * @return bool Whether the column exists, or the table does not exist yet.
	 */
	private static function migrate_booking_attendance_scope_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'attendance_scope', "varchar(10) NOT NULL DEFAULT 'space'", 'group_id' );

		return self::has_columns( $table_name, array( 'attendance_scope' ) );
	}

	/**
	 * Add the event operator access (#3361): the keyed hash of the key its
	 * link carries, NULL when the event has none.
	 *
	 * @return bool Whether the column exists, or the table does not exist yet.
	 */
	private static function migrate_booking_operator_key_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'operator_key', "char(64) DEFAULT NULL COMMENT 'Keyed hash of the event operator access key, NULL when none'", 'attendance_scope' );

		return self::has_columns( $table_name, array( 'operator_key' ) );
	}

	/**
	 * Add the fixed projected check-in code of a booking (#3372): whether it
	 * stays the same, and the secret it is signed with. A booking made before
	 * keeps its rotating code, which is what the default 0 says.
	 *
	 * @return bool Whether both columns exist.
	 */
	private static function migrate_booking_fixed_qr_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'checkin_qr_fixed', "tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Projected check-in code stays the same, 0 rotates it'", 'operator_key' );
		self::add_column_if_missing( $table_name, 'checkin_qr_key', "char(32) DEFAULT NULL COMMENT 'Secret of the space fixed check-in code, replaced to void it'", 'checkin_qr_fixed' );

		return self::has_columns( $table_name, array( 'checkin_qr_fixed', 'checkin_qr_key' ) );
	}

	/**
	 * Add the space a person entered through to an attendance row (#3348),
	 * for an event that keeps one list for all its spaces.
	 *
	 * @return bool Whether the column exists, or the table does not exist yet.
	 */
	private static function migrate_attendance_entry_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_attendance';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'entry_environment_id', 'bigint(20) unsigned DEFAULT NULL', 'mark_reason' );

		return self::has_columns( $table_name, array( 'entry_environment_id' ) );
	}

	/**
	 * Store a booking's creation and cancellation as UTC seconds (#2243).
	 *
	 * Both are instants the list, the CSV and the details show, and they
	 * disagreed: `created_at` was MySQL's `CURRENT_TIMESTAMP`, in the
	 * database session's zone, and `cancelled_at` was `current_time()`, in
	 * the site's. Each converts by the rule of the zone that wrote it:
	 * `UNIX_TIMESTAMP()` reads `created_at` in the same session zone that
	 * stamped it, so that column is staged, filled and swapped here; and
	 * {@see self::migrate_datetime_column_to_unix()} reads `cancelled_at` in
	 * `wp_timezone()`.
	 *
	 * @return bool Whether both columns are now BIGINT, or the table does not exist yet.
	 */
	private static function migrate_booking_timestamps(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		$created_type = strtolower( (string) self::column_type( $table_name, 'created_at' ) );
		if ( '' !== $created_type && 0 !== strpos( $created_type, 'bigint' ) ) {
			self::add_column_if_missing( $table_name, 'created_at_ts', 'BIGINT UNSIGNED NOT NULL DEFAULT 0', 'created_at' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-shot schema migration on the plugin's own table.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at_ts = UNIX_TIMESTAMP(created_at) WHERE created_at_ts = 0 AND created_at IS NOT NULL', $table_name ) );
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table_name, 'created_at' ) );
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i BIGINT UNSIGNED NOT NULL DEFAULT 0', $table_name, 'created_at_ts', 'created_at' ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		self::migrate_datetime_column_to_unix( $table_name, 'cancelled_at', true );

		foreach ( array( 'created_at', 'cancelled_at' ) as $column ) {
			$type = strtolower( (string) self::column_type( $table_name, $column ) );
			if ( '' !== $type && 0 !== strpos( $type, 'bigint' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add the attendance rule to bookings (#1947).
	 *
	 * Both default to NULL, which reads as the *single* rule: one day of
	 * attendance is enough.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_booking_attendance_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'attendance_mode', "enum('single','total') DEFAULT NULL", 'skipped_dates' );
		self::add_column_if_missing( $table_name, 'attendance_min_percent', 'tinyint(3) unsigned DEFAULT NULL', 'attendance_mode' );

		return self::has_columns( $table_name, array( 'attendance_mode', 'attendance_min_percent' ) );
	}

	/**
	 * Who may check in at a booking and by which paths (#2748). Existing
	 * bookings read as before: enrolled only, both paths on.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_booking_checkin_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'checkin_open', 'tinyint(1) NOT NULL DEFAULT 0', 'series_id' );
		self::add_column_if_missing( $table_name, 'checkin_qr', 'tinyint(1) NOT NULL DEFAULT 1', 'checkin_open' );
		self::add_column_if_missing( $table_name, 'checkin_terminal', 'tinyint(1) NOT NULL DEFAULT 1', 'checkin_qr' );
		// On-site sign-up from the terminal's code (#2968), off by default.
		self::add_column_if_missing( $table_name, 'checkin_join', 'tinyint(1) NOT NULL DEFAULT 0', 'checkin_terminal' );

		return self::has_columns( $table_name, array( 'checkin_open', 'checkin_qr', 'checkin_terminal', 'checkin_join' ) );
	}

	/**
	 * Whether an event requires a check-out and when it accepts one (#2974).
	 * Existing bookings read as before: no check-out.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_booking_checkout_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'checkout_required', 'tinyint(1) NOT NULL DEFAULT 0', 'checkin_closes_after' );
		self::add_column_if_missing( $table_name, 'checkout_rule', "enum('stay','window') DEFAULT NULL", 'checkout_required' );
		self::add_column_if_missing( $table_name, 'checkout_min_stay', 'smallint(5) unsigned DEFAULT NULL', 'checkout_rule' );
		self::add_column_if_missing( $table_name, 'checkout_opens_before', 'smallint(5) unsigned DEFAULT NULL', 'checkout_min_stay' );
		self::add_column_if_missing( $table_name, 'checkout_closes_after', 'smallint(5) unsigned DEFAULT NULL', 'checkout_opens_before' );

		return self::has_columns( $table_name, array( 'checkout_required', 'checkout_rule', 'checkout_min_stay', 'checkout_opens_before', 'checkout_closes_after' ) );
	}

	/**
	 * The check-out of an attendance row (#2974): whether its day waits on
	 * one, and when, how and by whom it was recorded. Existing rows count as
	 * they did: no check-out due.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_attendance_checkout_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_attendance';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'checkout_due', 'tinyint(1) NOT NULL DEFAULT 0', 'marked_by' );
		self::add_column_if_missing( $table_name, 'checked_out_at', 'bigint(20) unsigned DEFAULT NULL', 'checkout_due' );
		self::add_column_if_missing( $table_name, 'checkout_method', "enum('qr','manual','terminal') DEFAULT NULL", 'checked_out_at' );
		self::add_column_if_missing( $table_name, 'checkout_by', 'bigint(20) unsigned DEFAULT NULL', 'checkout_method' );

		return self::has_columns( $table_name, array( 'checkout_due', 'checked_out_at', 'checkout_method', 'checkout_by' ) );
	}

	/**
	 * The reason given for a presence marked by hand after the booking's
	 * check-in window closed (#3240). NULL on every other row.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_attendance_reason_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_attendance';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'mark_reason', 'text DEFAULT NULL', 'checkout_by' );

		return self::has_columns( $table_name, array( 'mark_reason' ) );
	}

	/**
	 * When an event's check-in window opens and closes (#2782), as minutes
	 * before each day starts and after it ends. NULL reads as the window every
	 * event had before: from the start until 30 minutes after the end.
	 *
	 * @return bool Whether the table now has both columns, or does not exist yet.
	 */
	private static function migrate_booking_checkin_window_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'checkin_opens_before', 'smallint(6) DEFAULT NULL', 'checkin_terminal' );
		self::add_column_if_missing( $table_name, 'checkin_closes_after', 'smallint(6) DEFAULT NULL', 'checkin_opens_before' );

		return self::has_columns( $table_name, array( 'checkin_opens_before', 'checkin_closes_after' ) );
	}

	/**
	 * Link an environment to a GPS location of Settings → Geolocation
	 * (#2900), so a terminal paired to that location reads its events. An
	 * empty id means no location.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_environment_location_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_environments';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'location_id', "varchar(64) NOT NULL DEFAULT ''", 'status' );

		return self::has_columns( $table_name, array( 'location_id' ) );
	}

	/**
	 * Add a calendar's own names to schedules (#2223): the JSON override of
	 * the state names and the Show "Closed" switch, read through
	 * CalendarAppearance::clean_override(). NULL reads as no override, so an
	 * existing calendar keeps the general names.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_schedule_appearance_names_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'appearance_names', 'longtext DEFAULT NULL', 'post_event_attendees_only' );

		return self::has_columns( $table_name, array( 'appearance_names' ) );
	}

	/**
	 * Add the two booking-shape switches to calendars (#2404): whether a
	 * booking may cover several days, and whether it may choose its hours.
	 * Both default to on, so every calendar stored before keeps the form it
	 * had.
	 *
	 * @return bool Whether the table now has both columns, or does not exist yet.
	 */
	private static function migrate_schedule_booking_shape_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_schedules';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'allow_multi_day', 'tinyint(1) DEFAULT 1', 'appearance_names' );
		self::add_column_if_missing( $table_name, 'allow_time_selection', 'tinyint(1) DEFAULT 1', 'allow_multi_day' );

		return self::has_columns( $table_name, array( 'allow_multi_day', 'allow_time_selection' ) );
	}

	/**
	 * Add the kind to closed dates (#2202): a holiday or an optional holiday.
	 * It defaults to `holiday`, so every closed date stored before reads as
	 * it did.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_holiday_kind_column(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_holidays';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing( $table_name, 'kind', "varchar(20) NOT NULL DEFAULT 'holiday'", 'description' );

		return self::has_columns( $table_name, array( 'kind' ) );
	}

	/**
	 * Option that records the one pass of {@see self::migrate_checkin_auto_default()}.
	 *
	 * @var string
	 */
	public const CHECKIN_AUTO_DEFAULT_FLAG = 'ffc_audience_checkin_auto_default_v1';

	/**
	 * Turn the automatic check-in window on, once, for every calendar that
	 * existed before it (#3392). New calendars are created with it on, and the
	 * column added by #3358 started the existing ones off, so a calendar made
	 * before it needed an operator to open each window by hand.
	 *
	 * Once, because afterwards off is a choice: a calendar switched off after
	 * this ran stays off. The flag is written only once the update ran, so a
	 * failed one is tried again with the revision. A booking that follows its
	 * calendar (NULL) now opens on its own too; one with its own value keeps it.
	 *
	 * @return bool Whether the pass is done, or the table does not exist yet.
	 */
	private static function migrate_checkin_auto_default(): bool {
		if ( '1' === get_option( self::CHECKIN_AUTO_DEFAULT_FLAG, '' ) ) {
			return true;
		}

		global $wpdb;
		$schedules = $wpdb->prefix . 'ffc_audience_schedules';
		if ( ! self::table_exists( $schedules ) || ! self::has_columns( $schedules, array( 'checkin_auto' ) ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration over the plugin's own table; no WordPress API covers it.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET checkin_auto = 1 WHERE checkin_auto = 0', $schedules ) );
		if ( false === $updated ) {
			return false;
		}

		update_option( self::CHECKIN_AUTO_DEFAULT_FLAG, '1', true );
		return true;
	}

	/**
	 * Add the automatic check-in window (#3358): a switch and two distances
	 * on calendars, a switch on bookings. The column starts every existing
	 * calendar off; {@see self::migrate_checkin_auto_default()} turns them on
	 * once (#3392). A booking with NULL follows its calendar.
	 *
	 * @return bool Whether both tables now have the columns, or do not exist yet.
	 */
	private static function migrate_checkin_auto_columns(): bool {
		global $wpdb;
		$schedules = $wpdb->prefix . 'ffc_audience_schedules';
		$bookings  = $wpdb->prefix . 'ffc_audience_bookings';
		$healed    = true;

		if ( self::table_exists( $schedules ) ) {
			self::add_column_if_missing( $schedules, 'checkin_auto', "tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Check-in windows open on their own'", 'certificate_signers' );
			self::add_column_if_missing( $schedules, 'checkin_opens_before', "smallint(6) DEFAULT NULL COMMENT 'Minutes a window opens before each day starts, NULL for the default'", 'checkin_auto' );
			self::add_column_if_missing( $schedules, 'checkin_closes_after', "smallint(6) DEFAULT NULL COMMENT 'Minutes a window closes after each day ends, NULL for the default'", 'checkin_opens_before' );
			$healed = self::has_columns( $schedules, array( 'checkin_auto', 'checkin_opens_before', 'checkin_closes_after' ) );
		}

		if ( self::table_exists( $bookings ) ) {
			self::add_column_if_missing( $bookings, 'checkin_auto', "tinyint(1) DEFAULT NULL COMMENT 'Window opens on its own, NULL follows the calendar'", 'checkin_closes_after' );
			$healed = self::has_columns( $bookings, array( 'checkin_auto' ) ) && $healed;
		}

		return $healed;
	}

	/**
	 * Add the certificate template a booking prints with (#3357). NULL
	 * follows the template its certificate form references, so an existing
	 * booking prints as before.
	 *
	 * @return bool Whether the table now has the column, or does not exist yet.
	 */
	private static function migrate_booking_certificate_template_column(): bool {
		global $wpdb;
		$bookings = $wpdb->prefix . 'ffc_audience_bookings';
		if ( ! self::table_exists( $bookings ) ) {
			return true;
		}
		self::add_column_if_missing( $bookings, 'certificate_template_id', "bigint(20) unsigned DEFAULT NULL COMMENT 'Certificate template, NULL follows the form'", 'certificate_signers' );
		return self::has_columns( $bookings, array( 'certificate_template_id' ) );
	}

	/**
	 * Add the certificate signers to calendars and bookings (#3357).
	 *
	 * Signer ids by position, comma-separated. NULL on a booking follows its
	 * calendar, and NULL on a calendar follows the certificate form, so an
	 * existing install prints the signers it printed before.
	 *
	 * @return bool Whether both tables now have the column, or do not exist yet.
	 */
	private static function migrate_certificate_signers_columns(): bool {
		global $wpdb;
		$schedules = $wpdb->prefix . 'ffc_audience_schedules';
		$bookings  = $wpdb->prefix . 'ffc_audience_bookings';
		$healed    = true;

		if ( self::table_exists( $schedules ) ) {
			self::add_column_if_missing( $schedules, 'certificate_signers', "varchar(32) DEFAULT NULL COMMENT 'Signer ids by position, comma-separated'", 'allow_time_selection' );
			$healed = self::has_columns( $schedules, array( 'certificate_signers' ) );
		}

		if ( self::table_exists( $bookings ) ) {
			self::add_column_if_missing( $bookings, 'certificate_signers', "varchar(32) DEFAULT NULL COMMENT 'Signer ids by position, comma-separated, NULL follows the calendar'", 'post_event_auto_issue' );
			$healed = self::has_columns( $bookings, array( 'certificate_signers' ) ) && $healed;
		}

		return $healed;
	}

	/**
	 * Add the post-event form to calendars and bookings (#1948).
	 *
	 * A calendar names the certificate form its bookings lead to, how many
	 * days it stays open after the event and whether only those present may
	 * answer. A booking follows its calendar until `post_event_custom` is set,
	 * and then reads its own three columns instead. Everything defaults to
	 * NULL or 0, which reads as no form: an existing calendar invites nobody.
	 * `post_event_auto_issue` (#3242) issues the certificate from the profile
	 * of each participant who met the rule; it defaults off.
	 *
	 * @return bool Whether both tables now have the columns, or do not exist yet.
	 */
	private static function migrate_post_event_form_columns(): bool {
		global $wpdb;
		$schedules = $wpdb->prefix . 'ffc_audience_schedules';
		$bookings  = $wpdb->prefix . 'ffc_audience_bookings';
		$healed    = true;

		if ( self::table_exists( $schedules ) ) {
			self::add_column_if_missing( $schedules, 'post_event_form_id', 'bigint(20) unsigned DEFAULT NULL' );
			self::add_column_if_missing( $schedules, 'post_event_window_days', 'smallint(5) unsigned DEFAULT NULL', 'post_event_form_id' );
			self::add_column_if_missing( $schedules, 'post_event_attendees_only', 'tinyint(1) DEFAULT 0', 'post_event_window_days' );
			self::add_column_if_missing( $schedules, 'post_event_auto_issue', 'tinyint(1) DEFAULT 0', 'post_event_attendees_only' );
			$healed = self::has_columns( $schedules, array( 'post_event_form_id', 'post_event_window_days', 'post_event_attendees_only', 'post_event_auto_issue' ) );
		}

		if ( self::table_exists( $bookings ) ) {
			self::add_column_if_missing( $bookings, 'post_event_custom', 'tinyint(1) DEFAULT 0', 'attendance_min_percent' );
			self::add_column_if_missing( $bookings, 'post_event_form_id', 'bigint(20) unsigned DEFAULT NULL', 'post_event_custom' );
			self::add_column_if_missing( $bookings, 'post_event_window_days', 'smallint(5) unsigned DEFAULT NULL', 'post_event_form_id' );
			self::add_column_if_missing( $bookings, 'post_event_attendees_only', 'tinyint(1) DEFAULT NULL', 'post_event_window_days' );
			self::add_column_if_missing( $bookings, 'post_event_auto_issue', 'tinyint(1) DEFAULT NULL', 'post_event_attendees_only' );
			$healed = self::has_columns( $bookings, array( 'post_event_custom', 'post_event_form_id', 'post_event_window_days', 'post_event_attendees_only', 'post_event_auto_issue' ) ) && $healed;
		}

		return $healed;
	}

	/**
	 * Migrate audiences table to add the two tree-access flags (#1918).
	 *
	 * Both are read on a top-level audience only and cover its whole tree:
	 * `members_only` hides the tree from the dashboard's Join groups panel for
	 * users who belong to none of its groups, and `require_membership` keeps a
	 * member from leaving the last group they hold in it. Both default off, so
	 * an existing tree behaves as before.
	 *
	 * @return bool Whether the table now has the columns, or does not exist yet.
	 */
	private static function migrate_audience_tree_access_columns(): bool {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audiences';

		if ( ! self::table_exists( $table_name ) ) {
			return true;
		}

		self::add_column_if_missing(
			$table_name,
			'members_only',
			"tinyint(1) DEFAULT 0 COMMENT 'Top-level: tree hidden from the Join groups panel for non-members'"
		);
		self::add_column_if_missing(
			$table_name,
			'require_membership',
			"tinyint(1) DEFAULT 0 COMMENT 'Top-level: a member cannot leave the last group of the tree'"
		);

		return self::has_columns( $table_name, array( 'members_only', 'require_membership' ) );
	}

	/**
	 * Add composite indexes for common query patterns.
	 *
	 * @since 4.6.2
	 */
	private static function add_composite_indexes(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_audience_bookings';

		self::add_indexes_if_missing(
			$table_name,
			array(
				'idx_date_status'     => '(booking_date, status)',
				'idx_created_by_date' => '(created_by, booking_date)',
			)
		);
	}
}
