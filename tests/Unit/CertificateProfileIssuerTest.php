<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Frontend\CertificateProfileIssuer;
use FreeFormCertificate\Frontend\CertificateProfileSource;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A certificate issued from a person's profile with nobody at the form
 * (#3242): what it saves, and each reason it leaves the person to fill the
 * form themselves.
 *
 * The save and the booking mark are passed as doubles that record what they
 * were asked; the submission itself has tests of its own.
 *
 * @covers \FreeFormCertificate\Frontend\CertificateProfileIssuer
 */
class CertificateProfileIssuerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	private const USER = 7;

	private const BOOKING = 12;

	private const CPF = \FreeFormCertificate\Tests\Support\Identifiers::CPF_A;

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	/** @var array<int, array<string, mixed>> */
	private array $user_meta = array();

	/** @var list<array<int, mixed>> */
	private array $saved = array();

	/** @var list<array{0: int, 1: int}> */
	private array $marked = array();

	/** @var object */
	private $db;

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default
		);
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'get_the_title' )->justReturn( 'Inclusive Education Seminar' );
		Functions\when( 'get_post_meta' )->alias(
			fn( $id, $key = '', $single = false ) => $this->meta[ (int) $id ][ $key ] ?? ''
		);
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				$user               = new \WP_User( (int) $id );
				$user->display_name = 'maria da silva';
				$user->user_email   = 'Maria@Example.test';
				return $user;
			}
		);
		Functions\when( 'get_user_meta' )->alias(
			fn( $id, $key = '', $single = false ) => $this->user_meta[ (int) $id ][ $key ] ?? ''
		);

		$this->db       = $this->fake_db();
		$this->had_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		if ( $this->had_wpdb ) {
			$this->wpdb_backup = $GLOBALS['wpdb'];
		}
		$GLOBALS['wpdb'] = $this->db;

		$this->meta[ self::FORM ]      = array(
			'_ffc_form_config' => array( 'restrictions' => array() ),
			'_ffc_form_fields' => array(
				array( 'name' => 'nome_completo', 'type' => 'text', 'required' => '1' ),
				array( 'name' => 'email', 'type' => 'email', 'required' => '1' ),
				array( 'name' => 'cpf_rf', 'type' => 'text', 'required' => '1' ),
				array( 'name' => 'turma', 'type' => 'hidden', 'default_value' => 'A' ),
				array( 'name' => 'about', 'type' => 'info' ),
			),
		);
		$this->user_meta[ self::USER ] = array( 'ffc_user_cpf' => (string) \FreeFormCertificate\Core\Encryption::encrypt( self::CPF ) );
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_complete_profile_is_issued_for_the_booking_without_an_address(): void {
		$result = $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true );

		$this->assertSame( CertificateProfileIssuer::ISSUED, $result );
		$this->assertCount( 1, $this->saved );
		list( $form_id, $title, $data, $email, , , $options ) = $this->saved[0];
		$this->assertSame( self::FORM, $form_id );
		$this->assertSame( 'Inclusive Education Seminar', $title );
		$this->assertSame( 'maria@example.test', $email );
		$this->assertSame( 'A', $data['turma'] );
		$this->assertArrayHasKey( 'cpf_rf', $data );
		$this->assertArrayNotHasKey( 'about', $data );
		$this->assertSame(
			array(
				'record_ip' => false,
				'account'   => self::USER,
			),
			$options,
			'nobody was at the form, so no address is recorded, and the certificate is the account\'s'
		);
		$this->assertSame( array( array( 501, self::BOOKING ) ), $this->marked );
		$this->assertContains( 'certificate_auto_issued', array_column( ActivityLogBuffer::entries(), 'action' ) );
		$this->assertSame( 2, $this->db->locks, 'the lock is taken and released' );
	}

	public function test_a_profile_without_a_cpf_or_rf_waits_for_the_person(): void {
		$this->user_meta[ self::USER ] = array();

		$this->assertSame( CertificateProfileIssuer::MISSING, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_required_consent_is_never_given_on_the_persons_behalf(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array(
			'name'           => 'terms',
			'type'           => 'checkbox',
			'required'       => '1',
			'profile_source' => CertificateProfileSource::CONSENT,
		);

		$this->assertSame( CertificateProfileIssuer::MISSING, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->saved );
	}

	public function test_an_optional_consent_is_left_out_of_what_is_saved(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array(
			'name'           => 'news',
			'type'           => 'checkbox',
			'profile_source' => CertificateProfileSource::CONSENT,
		);

		$this->assertSame( CertificateProfileIssuer::ISSUED, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertArrayNotHasKey( 'news', $this->saved[0][2] );
	}

	/**
	 * The site's terms, at version 2, and what user 7 accepted.
	 *
	 * @param int|null $version The version accepted, or null for none.
	 */
	private function terms( ?int $version ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS + array(
				'terms_text'    => 'Be kind.',
				'terms_version' => 2,
			) : $default
		);
		if ( null !== $version ) {
			$this->user_meta[ self::USER ][ \FreeFormCertificate\Core\TermsAcceptance::META ] = array(
				'version' => $version,
				'at'      => 1700000000,
			);
		}
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array(
			'name'           => 'lgpd',
			'type'           => 'checkbox',
			'required'       => '1',
			'options'        => 'I agree',
			'profile_source' => CertificateProfileSource::CONSENT,
		);
	}

	public function test_the_terms_the_person_accepted_are_the_consent_the_form_asks_for(): void {
		$this->terms( 2 );

		$this->assertSame( CertificateProfileIssuer::ISSUED, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array( 'I agree' ), $this->saved[0][2]['lgpd'], '#3360' );
	}

	public function test_terms_accepted_at_an_older_version_are_no_consent(): void {
		$this->terms( 1 );

		$this->assertSame( CertificateProfileIssuer::MISSING, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->saved );
	}

	public function test_terms_never_accepted_are_no_consent(): void {
		$this->terms( null );

		$this->assertSame( CertificateProfileIssuer::MISSING, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
	}

	public function test_a_quiz_is_answered_by_the_person(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['quiz_enabled'] = '1';

		$this->assertSame( CertificateProfileIssuer::MISSING, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_person_answered_meanwhile_is_not_issued_twice(): void {
		$this->assertSame( CertificateProfileIssuer::SKIPPED, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => false ) );
		$this->assertSame( array(), $this->saved );
		$this->assertSame( 2, $this->db->locks, 'the lock is released on the way out' );
	}

	public function test_a_person_another_request_is_saving_is_left_for_the_next_run(): void {
		$this->db->granted = '0';

		$this->assertSame( CertificateProfileIssuer::BUSY, $this->issuer( 501 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_save_that_fails_marks_nothing(): void {
		$this->assertSame( CertificateProfileIssuer::FAILED, $this->issuer( new \WP_Error( 'x', 'no' ) )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( CertificateProfileIssuer::FAILED, $this->issuer( 0 )->issue( self::FORM, self::USER, self::BOOKING, static fn() => true ) );
		$this->assertSame( array(), $this->marked );
	}

	/**
	 * An issuer whose save answers `$answer`.
	 *
	 * @param mixed $answer What the save returns.
	 */
	private function issuer( $answer ): CertificateProfileIssuer {
		return new CertificateProfileIssuer(
			function ( ...$args ) use ( $answer ) {
				$this->saved[] = $args;
				return $answer;
			},
			function ( int $submission_id, int $booking_id ): void {
				$this->marked[] = array( $submission_id, $booking_id );
			}
		);
	}

	private function fake_db(): object {
		return new class() {
			/** @var string */
			public $prefix = 'wp_';
			public string $granted = '1';
			public int $locks = 0;

			public function prepare( string $sql, ...$args ): string {
				$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
				return vsprintf( str_replace( array( '%i', '%d', '%s' ), array( '%s', '%d', "'%s'" ), $sql ), $args );
			}

			public function get_var( string $sql ) {
				if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
					++$this->locks;
					return $this->granted;
				}
				if ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
					++$this->locks;
					return '1';
				}
				return null;
			}

			public function query( string $sql ) {
				return 1;
			}

			public function get_row( string $sql, $output = null ) {
				return null;
			}

			public function get_results( string $sql, $output = null ) {
				return array();
			}

			public function insert( ...$args ) {
				return 1;
			}
		};
	}
}
