<?php
/**
 * ExternalActivity
 *
 * The activity-log half of the contract with other plugins (#3243). A plugin
 * that keeps personal data under this plugin's audit (WaitCast's access
 * records, rpgmem/waitcast#375) writes its entries here instead of keeping a
 * second audit trail, and reads how long they are kept, so it never keeps a
 * record longer than the audit that covers it.
 *
 * An entry is `external_<source>_<action>` in the log, on the audit item
 * `external_audit`, so it is recorded whatever the minimum level and is
 * switched off only with the Danger Zone capability, like every other audit
 * item. Its context goes through the same encryption and address rules as
 * this plugin's own entries. A source names its actions in the log through
 * `ffc_external_activity_labels`.
 *
 * @package FreeFormCertificate\Core
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entries other plugins write into the activity log.
 */
final class ExternalActivity {

	/**
	 * The action a plugin writes an entry through:
	 * `do_action( 'ffc_log_external_activity', $source, $action, $context, $user_id )`.
	 */
	public const ACTION = 'ffc_log_external_activity';

	/**
	 * The filter a plugin reads the retention through, in days; 0 when
	 * nothing would audit its entries, the longest setting when the log
	 * keeps them indefinitely.
	 */
	public const RETENTION_FILTER = 'ffc_external_activity_retention_days';

	/**
	 * The filter a plugin names its actions through (stored action => label).
	 */
	public const LABELS_FILTER = 'ffc_external_activity_labels';

	/**
	 * The prefix of every stored action, which sends it to its item.
	 */
	public const PREFIX = 'external_';

	/**
	 * The audit item the entries belong to.
	 */
	public const ITEM = 'external_audit';

	/**
	 * What a source and an action may be: a short slug.
	 */
	private const SLUG = '/^[a-z][a-z0-9_]{0,39}$/';

	/**
	 * Register the action and the filter.
	 */
	public static function init(): void {
		add_action( self::ACTION, array( self::class, 'record' ), 10, 4 );
		add_filter( self::RETENTION_FILTER, array( self::class, 'retention_days' ) );
	}

	/**
	 * The action stored for a source's action.
	 *
	 * @param string $source The plugin's slug.
	 * @param string $action The action's slug.
	 */
	public static function stored_action( string $source, string $action ): string {
		return self::PREFIX . $source . '_' . $action;
	}

	/**
	 * The listener on {@see self::ACTION}: an action callback returns nothing.
	 *
	 * @param mixed $source  The plugin's slug.
	 * @param mixed $action  The action's slug.
	 * @param mixed $context What the entry is about.
	 * @param mixed $user_id Who acted.
	 */
	public static function record( $source, $action, $context = array(), $user_id = 0 ): void {
		self::write( $source, $action, $context, $user_id );
	}

	/**
	 * Write one entry. A malformed source or action writes nothing: the hook
	 * has no caller to answer, and a free-form action would spill into the
	 * log's filter list.
	 *
	 * @param mixed $source  The plugin's slug, e.g. `waitcast`.
	 * @param mixed $action  The action's slug, e.g. `access_revealed`.
	 * @param mixed $context What the entry is about; personal values in it are encrypted as any entry's.
	 * @param mixed $user_id Who acted; 0 means the signed-in user, or nobody.
	 * @return bool Whether an entry was written.
	 */
	public static function write( $source, $action, $context = array(), $user_id = 0 ): bool {
		if ( ! is_string( $source ) || ! is_string( $action ) || 1 !== preg_match( self::SLUG, $source ) || 1 !== preg_match( self::SLUG, $action ) ) {
			return false;
		}
		$context = is_array( $context ) ? $context : array();
		$user_id = is_int( $user_id ) && $user_id > 0 ? $user_id : get_current_user_id();

		return ActivityLog::log( self::stored_action( $source, $action ), ActivityLog::LEVEL_INFO, array( 'source' => $source ) + $context, $user_id );
	}

	/**
	 * How long an entry is kept, in days, or 0 while the log or the item is
	 * off, when nothing would be kept at all. A log kept indefinitely answers
	 * {@see ActivityLogRetention::DAYS_MAX}: a consumer reads the value as an
	 * upper bound, and 0 must keep meaning "not audited".
	 *
	 * The log also keeps at most its record limit, oldest first; on a busy
	 * site that limit can end an entry sooner, which a consumer cannot read
	 * from a number of days, so the documentation names it.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		if ( ! SettingsReader::activity_log_enabled() || ! SettingsReader::activity_log_item_enabled( self::ITEM ) ) {
			return 0;
		}
		$days = SettingsReader::activity_log_retention_days();
		// A log kept indefinitely bounds nothing: answer the longest retention
		// the setting allows, so 0 keeps meaning "nothing audits" (#3245).
		return ActivityLogRetention::DAYS_MIN === $days ? ActivityLogRetention::DAYS_MAX : $days;
	}

	/**
	 * The label of a stored external action: the one its source gives, or
	 * the action in words.
	 *
	 * @param string $action The stored action.
	 * @return string|null Null when the action is not an external one.
	 */
	public static function label( string $action ): ?string {
		if ( 0 !== strpos( $action, self::PREFIX ) ) {
			return null;
		}
		$labels = apply_filters( 'ffc_external_activity_labels', array() );
		if ( is_array( $labels ) && isset( $labels[ $action ] ) && is_string( $labels[ $action ] ) && '' !== $labels[ $action ] ) {
			return $labels[ $action ];
		}
		return ucwords( str_replace( '_', ' ', substr( $action, strlen( self::PREFIX ) ) ) );
	}
}
