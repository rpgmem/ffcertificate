<?php
/**
 * Tests for the calendar states' colours and names (#2215): the stored
 * settings read safely, the save keeps what a cleared colour field had, the
 * light-theme CSS prints only what changed, and the scripts get the names.
 *
 * @covers \FreeFormCertificate\Scheduling\CalendarAppearance
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Scheduling\CalendarAppearance;
use PHPUnit\Framework\TestCase;

final class CalendarAppearanceTest extends TestCase {

	/**
	 * Options written during the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options = array();
		Functions\when( '__' )->returnArg();
		Functions\when( '_x' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => trim( strip_tags( (string) $value ) ) );
		Functions\when( 'sanitize_hex_color' )->alias(
			static fn( $color ) => is_string( $color ) && 1 === preg_match( '/^#([0-9a-f]{3}){1,2}$/i', $color ) ? $color : ''
		);
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_nothing_stored_reads_as_every_default_with_the_label_shown(): void {
		$stored = CalendarAppearance::stored();

		$this->assertSame( CalendarAppearance::DEFAULT_COLORS, $stored['colors'] );
		$this->assertTrue( $stored['show_closed_label'] );
		$this->assertSame( 'Available', CalendarAppearance::legend( 'available' ) );
		$this->assertSame( 'Booked', CalendarAppearance::legend( 'booked' ) );
		$this->assertSame( 'Optional Holiday', CalendarAppearance::legend( 'optional' ) );
		$this->assertSame( 'Optional', CalendarAppearance::cell( 'optional' ) );
		$this->assertSame( 'Closed', CalendarAppearance::cell( 'closed' ) );
	}

	public function test_garbage_in_the_option_falls_back_to_the_defaults(): void {
		$this->options[ CalendarAppearance::OPTION ] = 'garbage';
		$this->assertSame( CalendarAppearance::DEFAULT_COLORS, CalendarAppearance::colors() );

		$this->options[ CalendarAppearance::OPTION ] = array(
			'colors' => array(
				'available' => 'red',
				'booked'    => '#ABCDEF',
			),
			'legend' => array( 'closed' => array( 'not', 'a', 'string' ) ),
		);
		$this->assertSame( '#00801e', CalendarAppearance::colors()['available'] );
		$this->assertSame( '#abcdef', CalendarAppearance::colors()['booked'] );
		$this->assertSame( 'Closed', CalendarAppearance::legend( 'closed' ) );
	}

	public function test_saving_keeps_a_cleared_colour_and_clears_an_empty_name(): void {
		CalendarAppearance::save(
			array(
				'available' => '#AA0000',
				'closed'    => 'red; } body { display: none',
			),
			array(
				'closed'  => '  Encerrado  ',
				'booked'  => '<b>Ocupado</b>',
				'holiday' => '',
			),
			array( 'closed' => str_repeat( 'x', 60 ) ),
			false
		);

		$stored = $this->options[ CalendarAppearance::OPTION ];
		$this->assertSame( '#aa0000', $stored['colors']['available'] );
		$this->assertSame( '#f6f7f7', $stored['colors']['closed'], 'An invalid colour keeps the stored one.' );
		$this->assertSame( 'Encerrado', $stored['legend']['closed'] );
		$this->assertSame( 'Ocupado', $stored['legend']['booked'], 'A name is plain text.' );
		$this->assertSame( '', $stored['legend']['holiday'] );
		$this->assertSame( 40, strlen( $stored['cell']['closed'] ), 'A name is cut at 40 characters.' );
		$this->assertFalse( CalendarAppearance::show_closed_label() );
		$this->assertSame( 'Holiday', CalendarAppearance::legend( 'holiday' ), 'An empty name is the default.' );
	}

	public function test_reset_returns_every_state_to_its_default(): void {
		CalendarAppearance::save( array( 'booked' => '#123456' ), array( 'booked' => 'X' ), array(), false );
		CalendarAppearance::reset();

		$this->assertArrayNotHasKey( CalendarAppearance::OPTION, $this->options );
		$this->assertSame( CalendarAppearance::DEFAULT_COLORS, CalendarAppearance::colors() );
		$this->assertTrue( CalendarAppearance::show_closed_label() );
	}

	public function test_no_css_while_every_colour_is_the_default(): void {
		$this->assertSame( '', CalendarAppearance::inline_css() );

		$attached = array();
		Functions\when( 'wp_add_inline_style' )->alias(
			function ( $handle, $data ) use ( &$attached ) {
				$attached[] = array( $handle, $data );
				return true;
			}
		);
		CalendarAppearance::enqueue_colors( 'ffc-audience-css' );
		$this->assertSame( array(), $attached, 'Nothing is attached when the sheet already declares the colours.' );
	}

	public function test_each_chosen_colour_sets_its_own_tokens_in_the_light_theme_only(): void {
		$this->options[ CalendarAppearance::OPTION ] = array(
			'colors' => array(
				'available' => '#6a1b9a',
				'booked'    => '#ffd54f',
				'holiday'   => '#8a6500',
				'optional'  => '#000080',
				'closed'    => '#333333',
			),
		);

		$this->assertSame(
			':root:not(.ffc-dark-mode):not(.ffc-contrast-high){'
				. '--ffc-cal-available:#6a1b9a;--ffc-cal-available-ring:#6a1b9a;'
				. '--ffc-cal-booked:#ffd54f;--ffc-text-on-cal-booked:#000000;'
				. '--ffc-optional-holiday:#000080;--ffc-text-on-optional-holiday:#ffffff;'
				. '--ffc-cal-closed:#333333;--ffc-text-on-cal-closed:#ffffff;--ffc-cal-closed-dot:#333333;'
				. '}',
			CalendarAppearance::inline_css(),
			'The default holiday prints nothing; every other state its tokens, with ContrastColor text.'
		);

		$attached = array();
		Functions\when( 'wp_add_inline_style' )->alias(
			function ( $handle, $data ) use ( &$attached ) {
				$attached[] = $handle;
				return true;
			}
		);
		CalendarAppearance::enqueue_colors( 'ffc-audience-admin' );
		$this->assertSame( array( 'ffc-audience-admin' ), $attached );
	}

	public function test_the_scripts_get_the_names_and_the_switch(): void {
		$this->options[ CalendarAppearance::OPTION ] = array(
			'legend'            => array( 'closed' => 'Sem expediente' ),
			'cell'              => array( 'closed' => 'Fechado' ),
			'show_closed_label' => false,
		);

		$strings = CalendarAppearance::strings();

		$this->assertSame( 'Sem expediente', $strings['closed'] );
		$this->assertSame( 'Fechado', $strings['closedCell'] );
		$this->assertFalse( $strings['showClosedLabel'] );
		$this->assertSame( 'Available', $strings['available'] );
		$this->assertSame( array( 'label', 'short' ), array_keys( $strings['closedDateKinds']['optional'] ) );
	}

	public function test_an_available_day_carries_no_text_until_named(): void {
		$this->assertSame( '', CalendarAppearance::cell( 'available' ) );
		$this->assertSame( '', CalendarAppearance::strings()['availableCell'] );

		CalendarAppearance::save( array(), array(), array( 'available' => 'Livre' ), true );
		$this->assertSame( 'Livre', CalendarAppearance::strings()['availableCell'] );
	}

	public function test_the_booking_badge_takes_its_two_names_from_the_card(): void {
		$this->assertSame( 'booking', CalendarAppearance::cell( CalendarAppearance::BOOKING_SINGULAR ) );
		$this->assertSame( 'bookings', CalendarAppearance::cell( CalendarAppearance::BOOKING_PLURAL ) );

		CalendarAppearance::save( array(), array(), array( 'booking_singular' => 'sessão', 'booking_plural' => '' ), true );

		$strings = CalendarAppearance::strings();
		$this->assertSame( 'sessão', $strings['booking'] );
		$this->assertSame( 'bookings', $strings['bookings'], 'An empty plural keeps the default (#2221).' );
	}

	public function test_the_word_for_a_session_takes_its_two_names_from_the_card(): void {
		$this->assertSame( 'Session', CalendarAppearance::cell( CalendarAppearance::SESSION_SINGULAR ) );
		$this->assertSame( 'Sessions', CalendarAppearance::cell( CalendarAppearance::SESSION_PLURAL ) );

		CalendarAppearance::save( array(), array(), array( 'session_singular' => 'Sala', 'session_plural' => '' ), true );

		$this->assertSame( 'Sala', CalendarAppearance::cell( CalendarAppearance::SESSION_SINGULAR ), 'Stored like the other names (#2420).' );
		$this->assertSame( 'Sessions', CalendarAppearance::cell( CalendarAppearance::SESSION_PLURAL ), 'An empty plural keeps the default.' );
	}

	public function test_the_names_table_offers_the_session_row_only_when_given_and_shows_the_general_name(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $text ) => print( $text ) );
		foreach ( array( 'esc_html', 'esc_attr', 'esc_html__', 'esc_attr__' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		CalendarAppearance::save( array(), array(), array( 'session_singular' => 'Sala', 'session_plural' => 'Salas' ), true );

		$render = static function ( ?array $sessions ): string {
			$ffc_names_base    = 'ffc_calendar_names';
			$ffc_names         = array();
			$ffc_names_booking = false;
			if ( null !== $sessions ) {
				$ffc_names_sessions = $sessions;
			}
			ob_start();
			include dirname( __DIR__, 2 ) . '/templates/admin/scheduling/calendar-names.php';
			return (string) ob_get_clean();
		};

		$audience = $render( null );
		$this->assertStringNotContainsString( 'ffc_self_scheduling_session_label', $audience, 'The audience calendar has no sessions.' );

		$personal = $render(
			array(
				'session_label'        => 'Room',
				'session_label_plural' => '',
			)
		);
		$this->assertMatchesRegularExpression( '#name="ffc_self_scheduling_session_label"[^>]*value="Room"[^>]*placeholder="Sala"#s', $personal, 'Its own name, the general one as the placeholder.' );
		$this->assertMatchesRegularExpression( '#name="ffc_self_scheduling_session_label_plural"[^>]*value=""[^>]*placeholder="Salas"#s', $personal, 'Empty inherits the general plural.' );
		$this->assertLessThan( strpos( $personal, '</table>' ), strpos( $personal, 'ffc_self_scheduling_session_label' ), 'The row sits inside the names table (#2420).' );
	}

	public function test_a_calendar_name_wins_over_the_general_one_which_wins_over_the_default(): void {
		CalendarAppearance::save( array(), array( 'closed' => 'Sem expediente' ), array( 'closed' => 'Fechado' ), true );
		$override = CalendarAppearance::clean_override(
			array(
				'legend' => array( 'booked' => 'Lotado' ),
				'cell'   => array( 'closed' => 'Sem atendimento' ),
			)
		);

		$this->assertSame( 'Lotado', CalendarAppearance::legend( 'booked', $override ) );
		$this->assertSame( 'Sem expediente', CalendarAppearance::legend( 'closed', $override ), 'An unset calendar name keeps the general one.' );
		$this->assertSame( 'Available', CalendarAppearance::legend( 'available', $override ), 'And the general one keeps the default.' );
		$this->assertSame( 'Sem atendimento', CalendarAppearance::cell( 'closed', $override ) );

		$strings = CalendarAppearance::strings( $override );
		$this->assertSame( 'Lotado', $strings['booked'] );
		$this->assertSame( 'Sem atendimento', $strings['closedCell'] );
		$this->assertSame( 'Lotado', CalendarAppearance::strings( CalendarAppearance::clean_override( array( 'legend' => array( 'booked' => 'Lotado' ) ) ) )['booked'] );
		$this->assertSame(
			'Feriado',
			CalendarAppearance::strings( CalendarAppearance::clean_override( array( 'legend' => array( 'holiday' => 'Feriado' ) ) ) )['closedDateKinds']['holiday']['label'],
			'The closed-date kinds read the override too.'
		);
	}

	public function test_a_calendar_choice_on_the_closed_name_wins_and_inherit_follows_the_general_switch(): void {
		CalendarAppearance::save( array(), array(), array(), false );

		$this->assertFalse( CalendarAppearance::show_closed_label( CalendarAppearance::clean_override( array( 'show_closed_label' => 'inherit' ) ) ) );
		$this->assertTrue( CalendarAppearance::show_closed_label( CalendarAppearance::clean_override( array( 'show_closed_label' => 'show' ) ) ) );

		CalendarAppearance::save( array(), array(), array(), true );
		$this->assertFalse( CalendarAppearance::show_closed_label( CalendarAppearance::clean_override( array( 'show_closed_label' => 'hide' ) ) ) );
		$this->assertTrue( CalendarAppearance::show_closed_label( CalendarAppearance::clean_override( array( 'show_closed_label' => 'bogus' ) ) ), 'An unknown choice inherits.' );
	}

	public function test_a_stored_override_reads_safely_from_json_an_array_or_garbage(): void {
		$json = '{"legend":{"closed":"  <b>Encerrado</b> ","nope":"x"},"cell":{"available":"Livre","booked":"x"},"show_closed_label":"hide"}';
		$this->assertSame(
			array(
				'legend'            => array( 'closed' => 'Encerrado' ),
				'cell'              => array( 'available' => 'Livre' ),
				'show_closed_label' => 'hide',
			),
			CalendarAppearance::clean_override( $json ),
			'Unknown states drop, names are plain text.'
		);

		$empty = array(
			'legend'            => array(),
			'cell'              => array(),
			'show_closed_label' => 'inherit',
		);
		foreach ( array( null, '', 'not json', 42, array( 'legend' => 'x' ) ) as $garbage ) {
			$this->assertSame( $empty, CalendarAppearance::clean_override( $garbage ) );
		}
		$this->assertTrue( CalendarAppearance::override_is_empty( CalendarAppearance::clean_override( array( 'cell' => array( 'closed' => '   ' ) ) ) ) );
	}

	public function test_an_untouched_override_is_stored_as_nothing(): void {
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );

		$this->assertNull( CalendarAppearance::encode_override( array( 'legend' => array( 'closed' => '' ), 'show_closed_label' => 'inherit' ) ) );
		$this->assertSame(
			'{"legend":[],"cell":{"closed":"Fechado"},"show_closed_label":"inherit"}',
			CalendarAppearance::encode_override( array( 'cell' => array( 'closed' => 'Fechado' ) ) )
		);
	}

	public function test_several_calendars_merge_first_name_wins(): void {
		$merged = CalendarAppearance::merge_overrides(
			array(
				CalendarAppearance::clean_override( array( 'cell' => array( 'closed' => 'A' ) ) ),
				CalendarAppearance::clean_override(
					array(
						'legend'            => array( 'booked' => 'B' ),
						'cell'              => array( 'closed' => 'C' ),
						'show_closed_label' => 'hide',
					)
				),
				CalendarAppearance::clean_override( array( 'show_closed_label' => 'show' ) ),
			)
		);

		$this->assertSame( 'A', $merged['cell']['closed'] );
		$this->assertSame( 'B', $merged['legend']['booked'] );
		$this->assertSame( 'hide', $merged['show_closed_label'], 'The first explicit choice wins.' );
	}

	public function test_the_available_contrast_is_measured_on_white(): void {
		$this->assertGreaterThan( 4.5, CalendarAppearance::available_contrast( '#00801e' ) );
		$this->assertLessThan( 4.5, CalendarAppearance::available_contrast( '#ffd54f' ) );
	}

	public function test_the_defaults_are_the_values_the_stylesheet_draws(): void {
		$sheet = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$root  = substr( $sheet, 0, (int) strpos( $sheet, ':root.ffc-dark-mode' ) );

		$chains = array(
			'holiday'   => '--ffc-holiday',
			'optional'  => '--ffc-optional-holiday',
			'available' => '--ffc-success',
			'booked'    => '--ffc-primary',
			'closed'    => '--ffc-bg-alt',
			'mixed'     => '--ffc-cal-mixed',
		);
		foreach ( $chains as $state => $token ) {
			$this->assertMatchesRegularExpression(
				'/' . preg_quote( $token, '/' ) . ':\s*' . preg_quote( CalendarAppearance::DEFAULT_COLORS[ $state ], '/' ) . ';/',
				$root,
				$state . ' default disagrees with ' . $token . '.'
			);
		}
		$this->assertStringContainsString( '--ffc-cal-available: var(--ffc-success);', $root );
		$this->assertStringContainsString( '--ffc-cal-booked: var(--ffc-primary);', $root );
		$this->assertStringContainsString( '--ffc-cal-closed: var(--ffc-bg-alt);', $root );
	}

	public function test_several_environments_is_an_audience_only_state_with_a_default(): void {
		$this->assertSame( '#646970', CalendarAppearance::colors()[ CalendarAppearance::MIXED ] );
		$this->assertSame( 'Several environments', CalendarAppearance::legend( CalendarAppearance::MIXED ) );
		$this->assertContains( CalendarAppearance::MIXED, CalendarAppearance::states(), 'The card and the audience calendars offer it (#3229).' );
		$this->assertNotContains( CalendarAppearance::MIXED, CalendarAppearance::states( false ), 'A personal calendar has no environments.' );
		$this->assertSame(
			array( 'available', 'booked', 'holiday', 'optional', 'closed' ),
			CalendarAppearance::states( false ),
			'The personal states keep their order.'
		);
	}

	public function test_several_environments_saves_draws_its_tokens_and_resets(): void {
		CalendarAppearance::save( array( CalendarAppearance::MIXED => '#FFD54F' ), array( CalendarAppearance::MIXED => 'Vários espaços' ), array(), true );

		$this->assertSame( '#ffd54f', CalendarAppearance::colors()[ CalendarAppearance::MIXED ] );
		$this->assertSame( 'Vários espaços', CalendarAppearance::legend( CalendarAppearance::MIXED ) );
		$this->assertSame(
			':root:not(.ffc-dark-mode):not(.ffc-contrast-high){--ffc-cal-mixed:#ffd54f;--ffc-text-on-cal-mixed:#000000;}',
			CalendarAppearance::inline_css(),
			'A light colour takes dark text, in the light theme only.'
		);

		CalendarAppearance::reset();
		$this->assertSame( '#646970', CalendarAppearance::colors()[ CalendarAppearance::MIXED ] );
		$this->assertSame( '', CalendarAppearance::inline_css() );
	}

	public function test_a_cleared_colour_returns_to_its_default_and_an_absent_one_is_kept(): void {
		CalendarAppearance::save(
			array(
				CalendarAppearance::MIXED => '#123456',
				'booked'                  => '#654321',
			),
			array(),
			array(),
			true
		);
		CalendarAppearance::save( array( CalendarAppearance::MIXED => '' ), array(), array(), true );

		$colors = CalendarAppearance::colors();
		$this->assertSame( '#646970', $colors[ CalendarAppearance::MIXED ], 'A cleared picker is the default, so the state always has a colour (#3229).' );
		$this->assertSame( '#654321', $colors['booked'], 'A colour the form did not post keeps the stored one.' );
	}

	public function test_the_names_table_offers_several_environments_to_audience_calendars_only(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $text ) => print( $text ) );
		foreach ( array( 'esc_html', 'esc_attr', 'esc_html__', 'esc_attr__' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}

		$render = static function ( bool $audience ): string {
			$ffc_names_base    = 'schedule_names';
			$ffc_names         = array();
			$ffc_names_booking = ! $audience;
			if ( $audience ) {
				$ffc_names_audience = true;
			}
			ob_start();
			include dirname( __DIR__, 2 ) . '/templates/admin/scheduling/calendar-names.php';
			return (string) ob_get_clean();
		};

		$this->assertStringContainsString( 'name="schedule_names[legend][mixed]"', $render( true ) );
		$this->assertStringNotContainsString( '[mixed]', $render( false ), 'A personal calendar has no environments (#3229).' );
	}
}
