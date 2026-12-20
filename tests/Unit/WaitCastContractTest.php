<?php
/**
 * This side of the contract with WaitCast (rpgmem/waitcast) (#3290).
 *
 * The two plugins meet through hooks and both sides are defensive: an action
 * nobody fires does nothing, a filter nobody answers returns the caller's own
 * default, and a source that sees an `$api` it does not know registers
 * nothing. The behaviour tests here (`WaitCastBookingSourceTest`,
 * `WaitCastPanelsTest`, `ExternalActivityTest`) reach the hooks through the
 * class constants, so a renamed value passes them. This test pins the names
 * and values WaitCast depends on, read from the source as text, so it loads
 * no class and stubs nothing.
 *
 * It pins this side only and cannot see the other repository; the two run
 * together in `.github/scripts/waitcast-integration-check.php`. The contract
 * is written down in `.claude/rules/waitcast-contract.md`; a red test here
 * means the contract moved, so change both sides together, never just the
 * expectation.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class WaitCastContractTest extends TestCase {

	/**
	 * Reads a repository file.
	 *
	 * @param string $path Path relative to the root.
	 * @return string
	 */
	private static function source( string $path ): string {
		$file = dirname( __DIR__, 2 ) . '/' . $path;
		self::assertFileExists( $file, $path . ' moved: update the contract in .claude/rules/waitcast-contract.md and WaitCast.' );
		return (string) file_get_contents( $file );
	}

	/**
	 * Every name or value WaitCast reads, in the file that declares it.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function declarations(): array {
		$booking  = 'includes/self-scheduling/class-ffc-wait-cast-booking-source.php';
		$panels   = 'includes/integrations/class-ffc-wait-cast-panels.php';
		$identity = 'includes/core/class-ffc-identity-contract.php';
		$activity = 'includes/core/class-ffc-external-activity.php';
		$audience = 'includes/audience/class-ffc-audience-contract.php';
		return array(
			'booking action'           => array( $booking, "public const ACTION = 'waitcast_register_booking_sources';" ),
			'booking api'              => array( $booking, 'public const API_VERSION = 1;' ),
			'booking source id'        => array( $booking, "public const SOURCE_ID = 'ffc';" ),
			'panels filter'            => array( $panels, "public const PANELS_FILTER = 'waitcast_panel_message_panels';" ),
			'send filter'              => array( $panels, "public const SEND_FILTER = 'waitcast_send_panel_message';" ),
			'panels api'               => array( $panels, 'public const API = 1;' ),
			'panels source'            => array( $panels, "public const SOURCE = 'ffc';" ),
			'identity api filter'      => array( $identity, "public const API_FILTER = 'ffc_identity_api';" ),
			'identity resolve filter'  => array( $identity, "public const RESOLVE_FILTER = 'ffc_resolve_identity_user';" ),
			'identity api'             => array( $identity, 'public const API = 1;' ),
			'activity action'          => array( $activity, "public const ACTION = 'ffc_log_external_activity';" ),
			'activity retention'       => array( $activity, "public const RETENTION_FILTER = 'ffc_external_activity_retention_days';" ),
			'activity labels'          => array( $activity, "public const LABELS_FILTER = 'ffc_external_activity_labels';" ),
			'activity prefix'          => array( $activity, "public const PREFIX = 'external_';" ),
			'audience api filter'      => array( $audience, "public const API_FILTER = 'ffc_audience_api';" ),
			'audience catalogue'       => array( $audience, "public const CATALOGUE_FILTER = 'ffc_audience_catalogue';" ),
			'audience events'          => array( $audience, "public const EVENTS_FILTER = 'ffc_audience_events';" ),
			'audience api'             => array( $audience, 'public const API = 1;' ),
			'holidays option'          => array( 'includes/scheduling/class-ffc-date-blocking-service.php', "get_option( 'ffc_global_holidays', array() )" ),
			'holidays reader'          => array( 'includes/scheduling/class-ffc-date-blocking-service.php', 'public static function get_global_holidays(' ),
			'holidays screen slug'     => array( 'includes/audience/class-ffc-audience-admin-page.php', "public const MENU_SLUG = 'ffc-scheduling';" ),
			'dark mode values'         => array( 'includes/admin/class-ffc-settings-save-handler.php', "\$allowed_modes      = array( 'off', 'on', 'auto' );" ),
		);
	}

	/**
	 * Each name WaitCast reads keeps its value.
	 *
	 * @dataProvider declarations
	 *
	 * @param string $path        The declaring file.
	 * @param string $declaration The declaration, verbatim.
	 */
	public function test_each_name_waitcast_reads_keeps_its_value( string $path, string $declaration ): void {
		$this->assertStringContainsString( $declaration, self::source( $path ), $path . ' no longer declares what WaitCast reads; change both sides together.' );
	}

	/**
	 * The hooks this plugin answers, each with the arguments WaitCast passes.
	 *
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function listeners(): array {
		return array(
			'booking sources' => array( 'includes/self-scheduling/class-ffc-wait-cast-booking-source.php', 'self::ACTION', 2 ),
			'identity api'    => array( 'includes/core/class-ffc-identity-contract.php', 'self::API_FILTER', 1 ),
			'identity lookup' => array( 'includes/core/class-ffc-identity-contract.php', 'self::RESOLVE_FILTER', 3 ),
			'activity entry'  => array( 'includes/core/class-ffc-external-activity.php', 'self::ACTION', 4 ),
			'retention'       => array( 'includes/core/class-ffc-external-activity.php', 'self::RETENTION_FILTER', 1 ),
			'audience api'    => array( 'includes/audience/class-ffc-audience-contract.php', 'self::API_FILTER', 1 ),
			'catalogue'       => array( 'includes/audience/class-ffc-audience-contract.php', 'self::CATALOGUE_FILTER', 1 ),
			'events'          => array( 'includes/audience/class-ffc-audience-contract.php', 'self::EVENTS_FILTER', 2 ),
		);
	}

	/**
	 * Each listener still takes the arguments WaitCast passes: a missing
	 * accepted_args drops them in silence.
	 *
	 * @dataProvider listeners
	 *
	 * @param string $path  The listener's file.
	 * @param string $hook  The constant naming the hook.
	 * @param int    $arity The arguments WaitCast passes.
	 */
	public function test_each_listener_takes_the_arguments_waitcast_passes( string $path, string $hook, int $arity ): void {
		$tail = 1 === $arity ? '(?:,\s*10\s*,\s*1\s*)?\)\s*;' : ',\s*10\s*,\s*' . $arity . '\s*\)';
		$this->assertMatchesRegularExpression(
			'/add_(?:action|filter)\(\s*' . preg_quote( $hook, '/' ) . '\s*,\s*array\(\s*(?:self::class|\$this)\s*,\s*\'[a-z_]+\'\s*\)\s*' . $tail . '/',
			self::source( $path ),
			$hook . ' is no longer registered with ' . $arity . ' arguments in ' . $path . '.'
		);
	}

	/**
	 * The booking source registers every call WaitCast reads; a missing
	 * booking call makes WaitCast stop offering the issuer's booking modes.
	 */
	public function test_the_booking_source_registers_every_call(): void {
		$src = self::source( 'includes/self-scheduling/class-ffc-wait-cast-booking-source.php' );
		foreach ( array( 'calendars', 'resolve', 'attended', 'absent', 'terms', 'days', 'slots', 'book' ) as $call ) {
			$this->assertMatchesRegularExpression( "/'" . $call . "'\s*=>\s*array\(\s*\\\$this,\s*'" . $call . "'\s*\)/", $src, $call . ' is a call WaitCast reads (its docs/bookings.md)' );
		}
	}

	/**
	 * A panel message carries the keys WaitCast's send filter reads.
	 */
	public function test_a_panel_message_carries_the_keys_waitcast_reads(): void {
		$src = self::source( 'includes/integrations/class-ffc-wait-cast-panels.php' );
		foreach ( array( 'panels', 'title', 'body', 'minutes', 'source' ) as $key ) {
			$this->assertMatchesRegularExpression( "/'" . $key . "'\s*=>/", $src, $key . ' is a key of the message WaitCast reads (its docs/panel-messages.md)' );
		}
		$this->assertMatchesRegularExpression( "/'api'\]/", $src, 'the panel list is read in the version WaitCast answers' );
	}

	/**
	 * WaitCast's agenda refreshes on these booking actions, so each is fired
	 * somewhere in this plugin under exactly this name.
	 */
	public function test_the_booking_actions_the_agenda_listens_to_are_fired(): void {
		$fired = '';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$fired .= (string) file_get_contents( $file->getPathname() );
			}
		}
		$this->assertNotSame( '', $fired, 'the scan of includes/ read nothing' );
		foreach ( array( 'created', 'changed', 'overridden', 'cancelled' ) as $event ) {
			$this->assertMatchesRegularExpression( "/do_action\(\s*'ffc_audience_booking_" . $event . "'/", $fired, 'ffc_audience_booking_' . $event . ' is no longer fired; WaitCast\'s agenda waits an hour for the change.' );
		}
	}

	/**
	 * The holidays tab WaitCast links to is the general tab of the
	 * scheduling settings page, and it keeps the key and kind fields WaitCast reads.
	 */
	public function test_the_holidays_keep_the_screen_and_the_fields_waitcast_reads(): void {
		$this->assertStringContainsString( "self::MENU_SLUG . '-settings'", self::source( 'includes/audience/class-ffc-audience-admin-page.php' ) );
		$settings = self::source( 'includes/audience/class-ffc-audience-admin-settings.php' );
		$this->assertStringContainsString( "case 'general':", $settings );
		foreach ( array( 'date', 'description', 'kind' ) as $key ) {
			$this->assertMatchesRegularExpression( "/'" . $key . "'\s*=>/", $settings, $key . ' is a holiday field WaitCast reads' );
		}
	}
}
