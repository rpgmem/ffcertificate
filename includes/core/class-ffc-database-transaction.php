<?php
/**
 * Database Transaction
 *
 * The three statements of a transaction, in one place (#3030), and the one
 * guard MySQL and MariaDB do not give: `START TRANSACTION` inside an open
 * transaction commits it silently. Only the outermost `begin()` opens one;
 * an inner `begin()` / `commit()` pair only counts, and an inner `rollback()`
 * marks the outer transaction so its `commit()` rolls back instead and
 * reports failure. Nothing in the plugin nests today (measured in #3030): the
 * guard is for the next caller that would, a hook listener included.
 *
 * The depth is kept per connection, so the instance repositories, which bind
 * the connection they were built with, share the guard with the static
 * services on the global one, and a test's fresh double starts at zero.
 * `commit()` and `rollback()` with no transaction open send their statement
 * as they always did.
 *
 * @package FreeFormCertificate\Core
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opens, commits and rolls back a transaction, counting nested calls.
 */
final class DatabaseTransaction {

	/**
	 * Open depth and rollback mark per connection.
	 *
	 * @var \WeakMap<object, array{depth: int, rollback_only: bool}>|null
	 */
	private static ?\WeakMap $state = null;

	/**
	 * Start a transaction, or join the one already open.
	 *
	 * @param object|null $db Connection; the global `$wpdb` when null.
	 * @phpstan-param \wpdb|null $db
	 * @return bool False when the database refused to open it.
	 */
	public static function begin( ?object $db = null ): bool {
		$db    = self::connection( $db );
		$state = self::state( $db );

		if ( 0 === $state['depth'] ) {
			if ( ! self::run( $db, 'START TRANSACTION' ) ) {
				return false;
			}
			$state['rollback_only'] = false;
		}

		++$state['depth'];
		self::store( $db, $state );
		return true;
	}

	/**
	 * Commit the transaction, or leave it to the outer level.
	 *
	 * @param object|null $db Connection; the global `$wpdb` when null.
	 * @phpstan-param \wpdb|null $db
	 * @return bool False when the database refused, or when an inner level
	 *              rolled back and the commit became a rollback.
	 */
	public static function commit( ?object $db = null ): bool {
		$db    = self::connection( $db );
		$state = self::state( $db );

		if ( $state['depth'] > 1 ) {
			--$state['depth'];
			self::store( $db, $state );
			return true;
		}

		$rolled_back = $state['rollback_only'];
		self::store(
			$db,
			array(
				'depth'         => 0,
				'rollback_only' => false,
			)
		);

		if ( $rolled_back ) {
			self::run( $db, 'ROLLBACK' );
			return false;
		}

		return self::run( $db, 'COMMIT' );
	}

	/**
	 * Roll the transaction back, or mark the outer level to roll back.
	 *
	 * @param object|null $db Connection; the global `$wpdb` when null.
	 * @phpstan-param \wpdb|null $db
	 * @return bool False when the database refused the statement.
	 */
	public static function rollback( ?object $db = null ): bool {
		$db    = self::connection( $db );
		$state = self::state( $db );

		if ( $state['depth'] > 1 ) {
			--$state['depth'];
			$state['rollback_only'] = true;
			self::store( $db, $state );
			return true;
		}

		self::store(
			$db,
			array(
				'depth'         => 0,
				'rollback_only' => false,
			)
		);

		return self::run( $db, 'ROLLBACK' );
	}

	/**
	 * How many levels are open on a connection.
	 *
	 * @param object|null $db Connection; the global `$wpdb` when null.
	 * @phpstan-param \wpdb|null $db
	 * @return int
	 */
	public static function depth( ?object $db = null ): int {
		return self::state( self::connection( $db ) )['depth'];
	}

	/**
	 * The connection a call acts on.
	 *
	 * @param object|null $db Connection given, or null for the global one.
	 * @phpstan-param \wpdb|null $db
	 * @return object
	 * @phpstan-return \wpdb
	 */
	private static function connection( ?object $db ): object {
		if ( null !== $db ) {
			return $db;
		}
		global $wpdb;
		return $wpdb;
	}

	/**
	 * The state of a connection.
	 *
	 * @param object $db Connection.
	 * @return array{depth: int, rollback_only: bool}
	 */
	private static function state( object $db ): array {
		return self::map()[ $db ] ?? array(
			'depth'         => 0,
			'rollback_only' => false,
		);
	}

	/**
	 * Store the state of a connection.
	 *
	 * @param object                                 $db    Connection.
	 * @param array{depth: int, rollback_only: bool} $state State.
	 * @return void
	 */
	private static function store( object $db, array $state ): void {
		self::map()[ $db ] = $state;
	}

	/**
	 * The per-connection states, created on first use.
	 *
	 * @return \WeakMap<object, array{depth: int, rollback_only: bool}>
	 */
	private static function map(): \WeakMap {
		if ( null === self::$state ) {
			self::$state = new \WeakMap();
		}
		return self::$state;
	}

	/**
	 * Send one transaction-control statement.
	 *
	 * @param object $db        Connection.
	 * @param string $statement `START TRANSACTION`, `COMMIT` or `ROLLBACK`.
	 * @phpstan-param \wpdb $db
	 * @return bool
	 */
	private static function run( object $db, string $statement ): bool {
		return false !== $db->query( $statement ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A fixed transaction-control statement: it names no table, takes no input and has nothing to cache.
	}
}
