<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceTerminalPage;
use FreeFormCertificate\Audience\AudienceTerminalRestController;
use PHPUnit\Framework\TestCase;

/**
 * Every terminal answer names the shell the site serves now (#3001), so an
 * open terminal sees a release and reloads itself.
 *
 * @covers \FreeFormCertificate\Audience\AudienceTerminalRestController::add_shell_header
 */
final class AudienceTerminalShellHeaderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function answer(): object {
		return new class() {
			/** @var array<string, string> */
			public array $headers = array();

			public function header( string $name, string $value ): void {
				$this->headers[ $name ] = $value;
			}
		};
	}

	private static function request( string $route ): object {
		return new class( $route ) {
			private string $route;

			public function __construct( string $route ) {
				$this->route = $route;
			}

			public function get_route(): string {
				return $this->route;
			}
		};
	}

	public function test_a_terminal_answer_carries_the_shell_version(): void {
		$answer = self::answer();

		$same = AudienceTerminalRestController::add_shell_header( $answer, null, self::request( '/ffc/v1/terminal/sync' ) );

		$this->assertSame( $answer, $same, 'The answer itself goes on.' );
		$this->assertSame( array( AudienceTerminalRestController::SHELL_HEADER => AudienceTerminalPage::cache_name( false ) ), $answer->headers );
	}

	public function test_an_answer_on_another_route_is_left_alone(): void {
		$answer = self::answer();

		AudienceTerminalRestController::add_shell_header( $answer, null, self::request( '/ffc/v1/audience/bookings' ) );
		AudienceTerminalRestController::add_shell_header( $answer, null, self::request( '/ffc/v1/terminalx' ) );

		$this->assertSame( array(), $answer->headers );
	}

	public function test_an_answer_without_headers_passes_through(): void {
		$error = new \WP_Error( 'x', 'y' );

		$this->assertSame( $error, AudienceTerminalRestController::add_shell_header( $error, null, self::request( '/ffc/v1/terminal/sync' ) ) );
	}

	public function test_the_routes_register_the_filter(): void {
		$filters = array();
		Functions\when( 'register_rest_route' )->justReturn( true );
		Functions\when( '__' )->returnArg();
		Functions\when( 'add_filter' )->alias(
			static function ( $hook, $callback, $priority, $args ) use ( &$filters ): bool {
				$filters[] = array( $hook, $callback, $priority, $args );
				return true;
			}
		);

		( new AudienceTerminalRestController() )->register_routes();

		$this->assertContains( array( 'rest_post_dispatch', array( AudienceTerminalRestController::class, 'add_shell_header' ), 10, 3 ), $filters );
	}
}
