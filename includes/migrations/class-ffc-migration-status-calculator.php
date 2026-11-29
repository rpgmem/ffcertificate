<?php
/**
 * MigrationStatusCalculator
 *
 * Delegates status calculation to appropriate strategies.
 *
 * @package FreeFormCertificate\Migrations
 * @since 3.1.0 (Migration Manager refactor - Phase 2)
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Migrations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Migration Status Calculator.
 */
class MigrationStatusCalculator {

	/**
	 * The strategy class of each built-in migration, by migration key.
	 *
	 * The autoloader loads each one the first time it is built. Until #2990
	 * every key had a case that included its strategy, the strategy interface
	 * and the database helper trait by path, which the autoloader already did.
	 *
	 * @var array<string, class-string<Strategies\MigrationStrategyInterface>>
	 */
	private const STRATEGIES = array(
		'activity_log_encrypt_ip'         => Strategies\ActivityLogEncryptIpMigrationStrategy::class,
		'rate_limit_logs_encrypt_ip'      => Strategies\RateLimitLogsEncryptIpMigrationStrategy::class,
		'rate_limit_keyed_identifiers'    => Strategies\RateLimitKeyedIdentifiersMigrationStrategy::class,
		'activity_log_location_cleanup'   => Strategies\ActivityLogLocationCleanupMigrationStrategy::class,
		'activity_log_access_denied_ip'   => Strategies\ActivityLogAccessDeniedIpMigrationStrategy::class,
		'key_rotation'                    => Strategies\KeyRotationMigrationStrategy::class,
		'key_rotation_remaining'          => Strategies\KeyRotationRemainingMigrationStrategy::class,
		'identity_normalization'          => Strategies\IdentityNormalizationMigrationStrategy::class,
		'identity_index_backfill'         => Strategies\IdentityIndexBackfillMigrationStrategy::class,
		'certificate_capability_backfill' => Strategies\CertificateCapabilityBackfillMigrationStrategy::class,
		'display_name_backfill'           => Strategies\DisplayNameBackfillMigrationStrategy::class,
		'name_parts_backfill'             => Strategies\NamePartsBackfillMigrationStrategy::class,
		'custom_field_answers'            => Strategies\CustomFieldAnswersMigrationStrategy::class,
		'event_date_from_layout'          => Strategies\EventDateFromLayoutMigrationStrategy::class,
		'certificate_signing_backfill'    => Strategies\CertificateSigningBackfillMigrationStrategy::class,
		'shared_template_from_layout'     => Strategies\SharedTemplateMigrationStrategy::class,
		'birth_date_backfill'             => Strategies\BirthDateBackfillMigrationStrategy::class,
		'rereg_draft_encryption'          => Strategies\ReregistrationDraftEncryptionMigrationStrategy::class,
		'recruitment_pcd_per_notice'      => Strategies\RecruitmentPcdPerNoticeMigrationStrategy::class,
	);

	/**
	 * Registry.
	 *
	 * @var MigrationRegistry
	 */
	private $registry;

	/**
	 * Strategies.
	 *
	 * @var array<string, \FreeFormCertificate\Migrations\Strategies\MigrationStrategyInterface> Strategy instances mapped by migration key
	 */
	private $strategies = array();

	/**
	 * Strategy errors.
	 *
	 * @var array<string, string> Initialization errors per strategy key
	 */
	private $strategy_errors = array();

	/**
	 * Constructor
	 *
	 * @param MigrationRegistry $registry Migration registry instance.
	 */
	public function __construct( MigrationRegistry $registry ) {
		$this->registry = $registry;

		// Initialize strategies.
		$this->initialize_strategies();
	}

	/**
	 * Initialize all migration strategies
	 *
	 * @return void
	 */
	private function initialize_strategies(): void {
		// Allow plugins to register custom strategies.
		$this->strategies = apply_filters( 'ffcertificate_migration_strategies', $this->strategies );
	}

	/**
	 * Try to create a strategy instance
	 *
	 * If the strategy already exists, does nothing.
	 * If creation fails, logs the error for later reporting.
	 *
	 * @param string $migration_key Migration identifier.
	 * @return void
	 */
	private function try_create_strategy( string $migration_key ): void {
		if ( isset( $this->strategies[ $migration_key ] ) ) {
			return;
		}

		$class = self::STRATEGIES[ $migration_key ] ?? null;
		if ( null === $class ) {
			return;
		}

		try {
			$this->strategies[ $migration_key ] = new $class();
			unset( $this->strategy_errors[ $migration_key ] );
		} catch ( \Throwable $e ) {
			$this->strategy_errors[ $migration_key ] = $e->getMessage();
			if ( class_exists( '\\FreeFormCertificate\\Core\\Utils' ) ) {
				\FreeFormCertificate\Core\Debug::log_migrations(
					'Failed to initialize migration strategy',
					array(
						'key'   => $migration_key,
						'error' => $e->getMessage(),
						'file'  => $e->getFile(),
						'line'  => $e->getLine(),
					)
				);
			}
		}
	}

	/**
	 * Calculate migration status
	 *
	 * @param string $migration_key Migration identifier.
	 * @return array<string, mixed>|WP_Error Status array or error
	 */
	public function calculate( string $migration_key ) {
		// Validate migration exists.
		if ( ! $this->registry->exists( $migration_key ) ) {
			return new WP_Error( 'invalid_migration', __( 'Migration not found', 'ffcertificate' ) );
		}

		// Get strategy for this migration.
		$strategy = $this->get_strategy_for_migration( $migration_key );

		if ( is_wp_error( $strategy ) ) {
			return $strategy;
		}

		// Get migration configuration.
		$migration_config = $this->registry->get_migration( $migration_key ) ?? array();

		// Delegate to strategy.
		return $strategy->calculate_status( $migration_key, $migration_config );
	}

	/**
	 * Get strategy instance for a specific migration
	 *
	 * @param string $migration_key Migration identifier.
	 * @return \FreeFormCertificate\Migrations\Strategies\MigrationStrategyInterface|WP_Error Strategy instance or error
	 */
	private function get_strategy_for_migration( string $migration_key ) {
		// Lazy retry: if strategy wasn't loaded during init, try again now.
		if ( ! isset( $this->strategies[ $migration_key ] ) ) {
			$this->try_create_strategy( $migration_key );
		}

		if ( ! isset( $this->strategies[ $migration_key ] ) ) {
			$error_detail = isset( $this->strategy_errors[ $migration_key ] )
				? ': ' . $this->strategy_errors[ $migration_key ]
				: '';
			return new WP_Error(
				'strategy_not_found',
				/* translators: %s: migration key and optional error detail */
				sprintf( __( 'No strategy found for migration: %s', 'ffcertificate' ), $migration_key ) . $error_detail
			);
		}

		return $this->strategies[ $migration_key ];
	}

	/**
	 * Check if a migration can be executed
	 *
	 * Delegates to strategy's can_run() method.
	 *
	 * @param string $migration_key Migration identifier.
	 * @return bool|WP_Error True if can run, WP_Error if cannot
	 */
	public function can_run( string $migration_key ) {
		// Get strategy.
		$strategy = $this->get_strategy_for_migration( $migration_key );

		if ( is_wp_error( $strategy ) ) {
			return $strategy;
		}

		// Get migration configuration.
		$migration_config = $this->registry->get_migration( $migration_key ) ?? array();

		// Delegate to strategy.
		return $strategy->can_run( $migration_key, $migration_config );
	}

	/**
	 * Send a card's walk back to the start, when the card has one to send.
	 *
	 * Resolved through `get_strategy_for_migration()` like every other verb,
	 * so the caller never reaches a strategy's private state. A strategy that
	 * does not offer the method is refused rather than silently ignored: an
	 * operator who pressed a button is owed an answer, and a no-op that
	 * reports success is how a control teaches people it does nothing.
	 *
	 * `can_run()` is deliberately NOT consulted. Re-arming writes no row -- it
	 * clears a cursor -- and the gate it would apply (canonicalisation still
	 * pending) belongs to the walk that follows, which checks it for itself on
	 * both its paths.
	 *
	 * @since 6.33.0
	 * @param string $migration_key Migration identifier.
	 * @return int|WP_Error Rows the re-armed walk will examine, or the refusal.
	 */
	public function rearm( string $migration_key ) {
		$strategy = $this->get_strategy_for_migration( $migration_key );

		if ( is_wp_error( $strategy ) ) {
			return $strategy;
		}

		if ( ! method_exists( $strategy, 'rearm' ) ) {
			return new \WP_Error(
				'migration_not_rearmable',
				__( 'This migration cannot be re-armed.', 'ffcertificate' )
			);
		}

		return (int) $strategy->rearm();
	}

	/**
	 * Execute a migration
	 *
	 * Delegates to strategy's execute() method.
	 *
	 * @param string $migration_key Migration identifier.
	 * @param int    $batch_number Batch number to process.
	 * @return array<string, mixed>|WP_Error Execution result
	 */
	public function execute( string $migration_key, int $batch_number = 0 ) {
		// Check if can run.
		$can_run = $this->can_run( $migration_key );

		if ( is_wp_error( $can_run ) ) {
			return $can_run;
		}

		// Get strategy.
		$strategy = $this->get_strategy_for_migration( $migration_key );

		if ( is_wp_error( $strategy ) ) {
			return $strategy;
		}

		// Get migration configuration.
		$migration_config = $this->registry->get_migration( $migration_key ) ?? array();

		// Delegate to strategy.
		return $strategy->execute( $migration_key, $migration_config, $batch_number );
	}
}
