<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TerminalVerdict;
use FreeFormCertificate\Frontend\CertificateCompletionLink;
use FreeFormCertificate\Frontend\CertificateFormTarget;
use FreeFormCertificate\Frontend\CertificateTerminalReadingRepository;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A certificate form read at a terminal (#2891): its window, what is issued
 * from the profile, what waits on data, and which of the form's own checks
 * apply there.
 *
 * The submission, the restrictions, the limits and the existing-certificate
 * lookup are the collaborators the site's own form uses and have tests of
 * their own, so each case passes doubles that record what they were asked.
 *
 * @covers \FreeFormCertificate\Frontend\CertificateFormTarget
 * @covers \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository
 * @covers \FreeFormCertificate\Frontend\CertificateCompletionLink
 */
class CertificateFormTargetTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** 2027-01-15 10:00:00 UTC. */
	private const NOW = 1800007200;

	private const FORM = 40;

	private const USER = 7;

	private const CPF = \FreeFormCertificate\Tests\Support\Identifiers::CPF_A;

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	/** @var array<int, array<string, mixed>> */
	private array $user_meta = array();

	/** @var list<array<string, mixed>> */
	private array $saved = array();

	/** @var list<array<string, mixed>> */
	private array $checked = array();

	/** @var list<array<string, mixed>> */
	private array $notified = array();

	/** @var object */
	private $db;

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The offered forms prime their meta in one read (#2985).
		Functions\when( 'update_meta_cache' )->justReturn( true );
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		// A reading waiting on data reserves its certificate code (#2938).
		Functions\when( 'wp_rand' )->alias( static fn( $min = 0, $max = 0 ) => random_int( (int) $min, (int) $max ) );
		Functions\when( 'wp_date' )->alias( static fn( string $format, ?int $ts = null ) => gmdate( $format, $ts ?? time() ) );
		Functions\when( 'date_i18n' )->alias( static fn( string $format, $ts = null ) => gmdate( $format, (int) ( $ts ?? time() ) ) );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? array( 'time_format' => 'H:i' ) + ActivityLogBuffer::ENABLED_SETTINGS : $default
		);
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'get_the_title' )->justReturn( 'Inclusive Education Seminar' );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				if ( self::FORM !== (int) $id ) {
					return null;
				}
				$post              = new \WP_Post();
				$post->ID          = self::FORM;
				$post->post_type   = 'ffc_form';
				$post->post_status = 'publish';
				return $post;
			}
		);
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

		$this->meta[ self::FORM ] = array(
			'_ffc_form_config'     => array(
				CertificateFormTarget::CONFIG_KEY => array( 'enabled' => '1' ),
				'restrictions'                    => array(),
			),
			'_ffc_form_fields'     => array(
				array( 'name' => 'nome_completo', 'type' => 'text', 'required' => '1' ),
				array( 'name' => 'email', 'type' => 'email', 'required' => '1' ),
				array( 'name' => 'cpf_rf', 'type' => 'text', 'required' => '1' ),
				array( 'name' => 'turma', 'type' => 'hidden', 'default_value' => 'A' ),
				array( 'name' => 'about', 'type' => 'info' ),
			),
			'_ffc_geofence_config' => array(
				'datetime_enabled' => '1',
				'date_start'       => '2027-01-15',
				'date_end'         => '2027-01-15',
				'time_start'       => '09:00',
				'time_end'         => '12:00',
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

	// ---- The form as a target ------------------------------------------

	public function test_the_window_is_the_forms_own_opening_and_closing_on_one_day(): void {
		$this->assertSame(
			array(
				'date'   => '2027-01-15',
				'opens'  => gmmktime( 9, 0, 0, 1, 15, 2027 ),
				'closes' => gmmktime( 12, 0, 0, 1, 15, 2027 ),
			),
			CertificateFormTarget::window( self::FORM )
		);
		$this->assertCount( 1, $this->target()->terminal_windows( self::FORM ) );
		$this->assertSame( gmmktime( 12, 0, 0, 1, 15, 2027 ), $this->target()->terminal_ends_at( self::FORM ) );
		$this->assertSame( 'Inclusive Education Seminar', $this->target()->terminal_title( self::FORM ) );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['time_end'] = '';
		$this->assertSame( gmmktime( 0, 0, 0, 1, 16, 2027 ), CertificateFormTarget::window( self::FORM )['closes'], 'no closing time runs to the end of the day' );
	}

	public function test_a_form_that_cannot_take_the_terminal_says_why(): void {
		$this->assertNull( CertificateFormTarget::unavailable( self::FORM ) );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['date_end'] = '2027-01-16';
		$this->assertSame( 'ffc_terminal_form_window', CertificateFormTarget::unavailable( self::FORM )->get_error_code(), 'a window over two days' );
		$this->assertSame( array(), $this->target()->terminal_windows( self::FORM ) );
		$this->assertNull( $this->target()->terminal_ends_at( self::FORM ) );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['date_end'] = '2027-01-15';
		$this->meta[ self::FORM ]['_ffc_geofence_config']['datetime_enabled'] = '';
		$this->assertSame( 'ffc_terminal_form_window', CertificateFormTarget::unavailable( self::FORM )->get_error_code(), 'no dated window' );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['datetime_enabled'] = '1';
		$this->meta[ self::FORM ]['_ffc_form_config']['quiz_enabled']         = '1';
		$this->assertSame( 'ffc_terminal_form_quiz', $this->target()->terminal_queue_error( self::FORM )->get_error_code() );

		unset( $this->meta[ self::FORM ]['_ffc_form_config']['quiz_enabled'] );
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ]['enabled'] = '';
		$this->assertSame( 'ffc_terminal_form_off', CertificateFormTarget::unavailable( self::FORM )->get_error_code(), 'the switch is off' );
		$this->assertSame( 'ffc_terminal_form_off', CertificateFormTarget::unavailable( 99 )->get_error_code(), 'no such form' );
	}

	public function test_the_screen_entry_names_the_hours_and_whether_it_is_open(): void {
		$window = CertificateFormTarget::window( self::FORM );
		$entry  = $this->target()->terminal_entry( self::FORM, $window, self::NOW );
		$this->assertTrue( $entry['open'] );
		$this->assertSame( '09:00–12:00', $entry['hours'] );
		$this->assertFalse( $this->target()->terminal_entry( self::FORM, $window, gmmktime( 8, 0, 0, 1, 15, 2027 ) )['open'] );
		$this->assertFalse( $entry['ticket'], 'a form without a ticket reads the QR alone' );

		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions'] = array( 'ticket' => '1' );
		$this->assertTrue( $this->target()->terminal_entry( self::FORM, $window, self::NOW )['ticket'], 'the terminal asks for the ticket before the QR (#2893)' );
	}

	public function test_the_app_lists_a_form_for_everyone_unless_a_list_leaves_the_person_out(): void {
		$this->assertTrue( CertificateFormTarget::lists_person( self::FORM, self::CPF ), 'no list: like an open event' );
		$this->assertTrue( CertificateFormTarget::lists_person( self::FORM, '' ), 'no list needs no CPF/RF' );

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ]['who'] = CertificateFormTarget::WHO_ALLOWLIST;
		$this->meta[ self::FORM ]['_ffc_form_config']['allowed_users_list']                       = self::CPF;
		$this->assertTrue( CertificateFormTarget::lists_person( self::FORM, self::CPF ), 'on the allow list' );
		$this->assertFalse( CertificateFormTarget::lists_person( self::FORM, \FreeFormCertificate\Tests\Support\Identifiers::CPF_B ), 'off the allow list' );
		$this->assertFalse( CertificateFormTarget::lists_person( self::FORM, '' ), 'a list needs the CPF/RF' );

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ]['who'] = CertificateFormTarget::WHO_ANY;
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions']                             = array( 'denylist' => '1', 'ticket' => '1', 'password' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config']['denied_users_list']                        = self::CPF;
		$this->assertFalse( CertificateFormTarget::lists_person( self::FORM, self::CPF ), 'on the deny list' );
		$this->assertTrue( CertificateFormTarget::lists_person( self::FORM, \FreeFormCertificate\Tests\Support\Identifiers::CPF_B ), 'the ticket and the password never hide a form' );
		$this->assertTrue( CertificateFormTarget::asks_ticket( self::FORM ) );
	}

	public function test_the_presence_list_carries_the_form_with_a_ticket_and_marks_a_certificate_issued(): void {
		$options = array( 'ffc_settings' => array( 'time_format' => 'H:i', 'date_format' => 'Y-m-d' ) );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$options ) {
				return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$options ) {
				$options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			static function ( $key, $value ) use ( &$options ) {
				$options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_posts' )->justReturn( array( self::FORM ) );
		Functions\when( 'get_privacy_policy_url' )->justReturn( 'https://example.test/privacy/' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $text ) => strip_tags( (string) $text ) );
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions'] = array( 'ticket' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_fields'][]                = array( 'name' => 'terms', 'type' => 'checkbox', 'label' => 'I accept the <b>LGPD</b> terms', 'required' => '1', 'profile_source' => \FreeFormCertificate\Frontend\CertificateProfileSource::CONSENT );

		$forms = \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW );
		$this->assertCount( 1, $forms );
		$this->assertSame( CertificateFormTarget::TYPE, $forms[0]['target_type'] );
		$this->assertSame( self::FORM, $forms[0]['target_id'] );
		$this->assertSame( '2027-01-15', $forms[0]['first_date'] );
		$this->assertSame( array( array( 'date' => '2027-01-15', 'label' => '2027-01-15' ) ), $forms[0]['days'] );
		$this->assertSame( '09:00–12:00', $forms[0]['time'] );
		$this->assertSame( gmmktime( 12, 0, 0, 1, 15, 2027 ), $forms[0]['expires'] );
		$this->assertTrue( $forms[0]['needs_ticket'] );
		$this->assertSame( array(), $forms[0]['recorded'] );
		$this->assertSame( 'I accept the LGPD terms', $forms[0]['consent'], 'showing the QR accepts it, so the app shows it first' );
		$this->assertSame( 'https://example.test/privacy/', $forms[0]['terms'] );
		$this->assertFalse( $forms[0]['awaiting'], 'no reading yet' );
		$ticket = \FreeFormCertificate\Audience\AudiencePresenceTicket::verify( \FreeFormCertificate\Core\SigningKeys::unb64( $forms[0]['ticket'] ), self::NOW );
		$this->assertSame( array( CertificateFormTarget::TYPE, self::FORM, self::USER ), array( $ticket['target_type'], $ticket['target_id'], $ticket['user_id'] ), 'the ticket names this form and this person' );

		$this->db->rows[] = array( 'id' => 1, 'form_id' => self::FORM, 'user_id' => self::USER, 'terminal_id' => 3, 'read_at' => gmmktime( 9, 30, 0, 1, 15, 2027 ), 'result' => 'issued', 'reason' => '', 'missing' => null, 'submission_id' => 9, 'updated_at' => self::NOW );
		$again = \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW );
		$this->assertSame( array( array( 'date' => '2027-01-15', 'time' => '09:30' ) ), $again[0]['recorded'], 'issued: the app shows the line, not a code' );
		$this->assertFalse( $again[0]['awaiting'] );

		$this->db->rows[0]['result']  = 'awaiting_data';
		$this->db->rows[0]['missing'] = '["school"]';
		$waiting                      = \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW );
		$this->assertTrue( $waiting[0]['awaiting'], 'recorded but waiting on profile data: the app sends the person to Certificates' );
		$this->assertSame( array(), $waiting[0]['recorded'], 'not issued yet' );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['time_end'] = '23:59';
		$this->assertSame( '09:00–23:59', \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW )[0]['time'], 'open to the end of the day reads 23:59, not the midnight it closes at' );

		$this->meta[ self::FORM ]['_ffc_geofence_config']['time_end'] = '23:59';
		$this->assertSame( '09:00–23:59', \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW )[0]['time'], 'open to the end of the day reads 23:59, not the midnight it closes at' );

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ]['who'] = CertificateFormTarget::WHO_ALLOWLIST;
		$this->assertSame( array(), \FreeFormCertificate\Audience\AudiencePresenceEvents::certificate_forms( self::USER, self::NOW ), 'off the allow list: not listed' );
	}

	public function test_attendance_by_hand_writes_nothing(): void {
		$this->assertSame( 'failed', $this->target()->record( self::FORM, self::USER, self::NOW, 'manual', 5 ) );
	}

	// ---- Issuing -----------------------------------------------------

	public function test_a_reading_issues_the_certificate_from_the_profile(): void {
		$result = $this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::RECORDED, $result['status'], $result['message'] );
		$this->assertSame( 'ffc_terminal_issued', $result['code'] );
		$this->assertSame( 'Maria S.', $result['name'] );
		$this->assertCount( 1, $this->saved );
		$saved = $this->saved[0];
		$this->assertSame( self::FORM, $saved['form_id'] );
		$this->assertSame( 'maria@example.test', $saved['email'], 'the account e-mail, normalised' );
		$this->assertSame( 'Maria da Silva', $saved['data']['nome_completo'], 'the display name, as the site normalises a name' );
		$this->assertSame( self::CPF, $saved['data']['cpf_rf'] );
		$this->assertSame( 'A', $saved['data']['turma'], 'a hidden field carries the form\'s value' );
		$this->assertSame( '1', $saved['data']['ffc_lgpd_consent'], 'showing the QR accepts the consent' );
		$this->assertArrayNotHasKey( 'about', $saved['data'] );
		$this->assertSame( self::NOW, $saved['options']['submission_date'], 'issued at the moment of the reading' );
		$this->assertFalse( $saved['options']['record_ip'], 'a terminal has no visitor address to record' );
		$this->assertSame( array( array( 501, self::USER ) ), $this->db->links, 'the certificate belongs to the account that showed the code' );

		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::ISSUED, $row['result'] );
		$this->assertSame( 501, $row['submission_id'] );
		$this->assertSame( 3, $row['terminal_id'] );

		$this->assertArrayNotHasKey( CertificateFormTarget::CONSENT_AT_KEY, $saved['data'], 'no consent field, no consent record' );
		$logged = $this->logged( 'terminal_certificate_issued' );
		$this->assertCount( 1, $logged );
		$this->assertSame(
			array(
				'form_id'     => self::FORM,
				'terminal_id' => 3,
			),
			$logged[0]['context']
		);
		$entries = ActivityLogBuffer::entries();
		$entry   = end( $entries );
		$this->assertSame( self::USER, (int) $entry['user_id'] );
		$this->assertSame( 501, (int) $entry['submission_id'] );

		$again = $this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( TerminalVerdict::ALREADY, $again['status'] );
		$this->assertCount( 1, $this->saved, 'a second reading issues nothing new' );
	}

	public function test_a_consent_the_reading_accepts_keeps_the_time_and_the_terminal(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array(
			'name'           => 'termo',
			'type'           => 'checkbox',
			'required'       => '1',
			'choices'        => array( 'I agree' ),
			'profile_source' => 'consent',
		);

		$result = $this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::RECORDED, $result['status'], $result['message'] );
		$data = $this->saved[0]['data'];
		$this->assertSame( array( 'I agree' ), $data['termo'] );
		$this->assertSame( self::NOW, $data[ CertificateFormTarget::CONSENT_AT_KEY ], 'accepted at the moment of the reading' );
		$this->assertSame( 3, $data[ CertificateFormTarget::CONSENT_TERMINAL_KEY ], 'by the terminal that read it' );
	}

	public function test_a_form_that_never_set_the_switch_takes_the_terminal(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'] = array( 'restrictions' => array() );
		$this->assertTrue( CertificateFormTarget::settings( self::FORM )['enabled'], 'on by default' );
		$this->assertNull( CertificateFormTarget::unavailable( self::FORM ) );

		$this->meta[ self::FORM ]['_ffc_form_config'] = array( CertificateFormTarget::CONFIG_KEY => array( 'enabled' => '' ) );
		$this->assertFalse( CertificateFormTarget::settings( self::FORM )['enabled'], 'an explicit off stays off' );
	}

	// On-site sign-up (#2968): the form takes it while its switches say so,
	// and the phone goes to the page that carries it only when it asks for
	// what an account is made from and sits on a published page.
	public function test_sign_up_leads_to_the_forms_page_only_when_everything_holds(): void {
		$page = 90;
		Functions\when( 'get_transient' )->alias( static fn() => array( 'ffc_form:' . self::FORM => $page ) );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_post_field' )->justReturn( '[ffc_form id="' . self::FORM . '"]' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/workshop/' );
		$target = new CertificateFormTarget();
		$page   = static fn() => \FreeFormCertificate\Audience\AudienceTerminalJoinCode::join_page( $target, self::FORM );

		$this->assertSame( 0, $target->terminal_join_form( self::FORM ), 'off by default' );
		$this->assertNull( $page() );
		$this->assertFalse( CertificateFormTarget::settings( self::FORM )['only'], 'off by default' );

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array( 'enabled' => '1', 'join' => '1', 'only' => '1' );
		$this->assertSame( self::FORM, $target->terminal_join_form( self::FORM ) );
		$this->assertSame(
			array(
				'form_id' => self::FORM,
				'url'     => 'https://example.com/workshop/',
			),
			$page()
		);
		$this->assertTrue( CertificateFormTarget::opens_only_from_terminal( self::FORM ) );

		$pass = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, CertificateFormTarget::TYPE, self::FORM, self::FORM, self::NOW );
		$this->assertSame( 3, CertificateFormTarget::join_terminal( self::FORM, $pass, self::NOW ) );
		$this->assertSame( 0, CertificateFormTarget::join_terminal( self::FORM + 1, $pass, self::NOW ), 'a pass for another form' );

		$fields = $this->meta[ self::FORM ]['_ffc_form_fields'];
		$this->meta[ self::FORM ]['_ffc_form_fields'] = array_values( array_filter( $fields, static fn( $f ) => 'cpf_rf' !== $f['name'] ) );
		$this->assertNull( $page(), 'no CPF/RF, no account' );
		$this->meta[ self::FORM ]['_ffc_form_fields'] = $fields;

		// A form on no published page opens on the plugin's Event Sign-up
		// page (#3005), made the first time it is needed.
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'get_page_by_path' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_insert_post' )->justReturn( 501 );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.com/?page_id=' . $id );
		$this->assertSame(
			array(
				'form_id' => self::FORM,
				'url'     => 'https://example.com/?page_id=501',
			),
			$page(),
			'a form on no published page'
		);

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array( 'enabled' => '', 'join' => '1', 'only' => '1' );
		$this->assertFalse( CertificateFormTarget::opens_only_from_terminal( self::FORM ), 'a form the terminal does not serve stays open on the site' );
		$this->assertSame( 0, CertificateFormTarget::join_terminal( self::FORM, $pass, self::NOW ) );
	}

	// A booking's sign-up is made on the form linked to it (#2968): the pass
	// names the booking and the form, and the form's own switch has no say,
	// since the booking's decided when the site issued the pass.
	public function test_a_bookings_pass_opens_the_form_it_names(): void {
		$pass = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, 'audience_booking', 77, self::FORM, self::NOW );

		$this->assertSame(
			array(
				'terminal_id' => 3,
				'target_type' => 'audience_booking',
				'target_id'   => 77,
			),
			CertificateFormTarget::join_pass( self::FORM, $pass, self::NOW )
		);
		$this->assertNull( CertificateFormTarget::join_pass( self::FORM + 1, $pass, self::NOW ), 'another form' );
	}

	// The place a sign-up is read inside (#3233) comes from the target the
	// pass names; no pass, a bad one or an unknown target name none.
	public function test_a_sign_up_pass_names_the_place_its_target_asks_for(): void {
		$target = \Mockery::mock( \FreeFormCertificate\Core\TerminalTargetInterface::class );
		$target->shouldReceive( 'type' )->andReturn( 'audience_booking' );
		$target->shouldReceive( 'terminal_join_areas' )->with( 77, 3, self::NOW )->andReturn( array( 'hall' ) );
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register( 'audience_booking', static fn() => $target );
		$pass = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, 'audience_booking', 77, self::FORM, self::NOW );

		try {
			$this->assertSame( array( 'hall' ), CertificateFormTarget::join_place( self::FORM, $pass, self::NOW ) );
			$this->assertSame( array(), CertificateFormTarget::join_place( self::FORM, '', self::NOW ), 'no pass' );
			$this->assertSame( array(), CertificateFormTarget::join_place( self::FORM + 1, $pass, self::NOW ), 'another form' );

			$other = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, 'unknown', 77, self::FORM, self::NOW );
			$this->assertSame( array(), CertificateFormTarget::join_place( self::FORM, $other, self::NOW ), 'a target nobody registered' );
		} finally {
			\FreeFormCertificate\Core\AttendanceTargetRegistry::reset();
		}
	}

	public function test_only_forms_open_today_or_later_are_offered_soonest_first(): void {
		Functions\when( 'get_posts' )->justReturn( array( self::FORM, self::FORM + 1 ) );
		$primed = \FreeFormCertificate\Tests\Support\CallLog::record( 'update_meta_cache', true );
		$this->meta[ self::FORM ]['_ffc_geofence_config'] += array(
			'geo_area_source'       => 'locations',
			'geo_area_location_ids' => array( 'loc_a', '' ),
		);

		$offered = CertificateFormTarget::offered( self::NOW, 7 );
		$this->assertSame( array( array( 'post', array( self::FORM, self::FORM + 1 ) ) ), $primed->calls(), 'every form\'s meta in one read (#2985)' );
		$this->assertCount( 1, $offered );
		$this->assertSame( self::FORM, $offered[0]['id'] );
		$this->assertSame( array( 'loc_a' ), $offered[0]['location_ids'] );

		$this->assertSame( array(), CertificateFormTarget::offered( $offered[0]['closes'], 7 ), 'a form that closed is never offered' );
		$this->assertSame( array(), CertificateFormTarget::offered( $offered[0]['opens'] - 9 * DAY_IN_SECONDS, 7 ), 'nor one beyond the days ahead' );
	}

	public function test_someone_who_already_submitted_on_the_site_gets_that_certificate(): void {
		$target = $this->target(
			array(
				'existing' => static fn( int $form, string $cpf ) => array(
					'is_reprint' => self::CPF === $cpf,
					'id'         => 77,
				),
			)
		);
		$result = $target->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::ALREADY, $result['status'] );
		$this->assertSame( array(), $this->saved );
		$this->assertSame( 77, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['submission_id'] );
	}

	public function test_a_reading_issued_while_this_one_waited_for_the_lock_is_not_issued_again(): void {
		// The other reading of the same person finishes between this one's
		// checks and its lock (#3270): its row is written by the time the
		// first existing-certificate check returns.
		$calls  = 0;
		$target = $this->target(
			array(
				'existing' => static function () use ( &$calls ) {
					if ( 0 === $calls++ ) {
						CertificateTerminalReadingRepository::record( self::FORM, self::USER, 9, self::NOW, CertificateTerminalReadingRepository::ISSUED, '', array(), 600, self::NOW );
					}
					return array(
						'is_reprint' => false,
						'id'         => 0,
					);
				},
			)
		);
		$result = $target->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::ALREADY, $result['status'] );
		$this->assertSame( array(), $this->saved, 'no second certificate' );
		$this->assertSame( 600, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['submission_id'], 'the reading keeps the certificate already issued' );
	}

	public function test_a_certificate_issued_on_the_site_while_this_reading_waited_is_not_issued_again(): void {
		$calls  = 0;
		$target = $this->target(
			array(
				'existing' => static function () use ( &$calls ) {
					return array(
						'is_reprint' => 0 !== $calls++,
						'id'         => 91,
					);
				},
			)
		);
		$result = $target->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::ALREADY, $result['status'] );
		$this->assertSame( array(), $this->saved, 'no second certificate' );
		$this->assertSame( 2, $calls, 'checked again inside the lock' );
		$this->assertSame( 91, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['submission_id'] );
	}

	public function test_the_cpf_comes_from_an_earlier_submission_when_the_profile_holds_only_its_hash(): void {
		$this->user_meta[ self::USER ] = array();
		$this->db->latest_cpf          = (string) \FreeFormCertificate\Core\Encryption::encrypt( self::CPF );

		$this->assertSame( self::CPF, CertificateFormTarget::person( self::USER )['cpf_rf'] );
	}

	public function test_the_rf_wins_over_the_cpf_when_the_profile_holds_both(): void {
		$this->user_meta[ self::USER ] = array(
			'ffc_user_cpf' => (string) \FreeFormCertificate\Core\Encryption::encrypt( self::CPF ),
			'ffc_user_rf'  => (string) \FreeFormCertificate\Core\Encryption::encrypt( \FreeFormCertificate\Tests\Support\Identifiers::RF_A ),
		);

		$this->assertSame( \FreeFormCertificate\Tests\Support\Identifiers::RF_A, CertificateFormTarget::person( self::USER )['cpf_rf'], 'the RF identifies a member of staff' );
	}

	public function test_a_required_field_the_profile_cannot_fill_waits_on_data(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'type' => 'text', 'required' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'notes', 'type' => 'text' );

		$result = $this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::PENDING, $result['status'] );
		$this->assertSame( 'ffc_terminal_awaiting_data', $result['code'] );
		$this->assertSame( array(), $this->saved );
		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::AWAITING_DATA, $row['result'] );
		$this->assertSame( array( 'school' ), $row['missing'], 'only the required field, not the optional one' );
		$this->assertCount( 1, $this->notified, 'the person is sent the link to complete it' );
		$this->assertSame( array( 'school' ), $this->notified[0]['missing'] );
	}

	public function test_a_reading_that_waits_on_data_reads_the_persons_row_no_more_than_it_needs(): void {
		$this->user_meta[ self::USER ] = array();

		$this->target()->terminal_read( self::FORM, $this->reading() );

		// Once to decide, once to reserve the code; the write reuses the
		// first read instead of reading the row again (#2981).
		$this->assertSame( 2, $this->db->person_reads );
	}

	public function test_a_second_reading_that_still_waits_sends_no_second_email(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array(
			'name'     => 'school',
			'label'    => 'School',
			'type'     => 'text',
			'required' => '1',
		);

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->target()->terminal_read( self::FORM, array( 'at' => self::NOW + 60 ) + $this->reading() );

		$this->assertCount( 1, $this->notified );
		$this->assertSame( array( 'School' ), $this->notified[0]['missing'], 'the e-mail names the field by its label' );
		$logged = $this->logged( 'terminal_certificate_awaiting_data' );
		$this->assertCount( 1, $logged, 'logged once per wait, like the e-mail' );
		$this->assertSame( array( 'school' ), $logged[0]['context']['missing'] );
		$this->assertSame( 3, $logged[0]['context']['terminal_id'] );
		$this->assertSame( self::NOW + 60, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['read_at'], 'the later reading reopens the link' );
	}

	public function test_no_cpf_anywhere_waits_on_the_cpf(): void {
		$this->user_meta[ self::USER ] = array();

		$result = $this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::PENDING, $result['status'] );
		$this->assertSame( array( 'cpf_rf' ), CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['missing'] );
	}

	// ---- The form's own checks ---------------------------------------

	public function test_the_password_is_not_asked_and_the_allow_list_is_forced_by_the_terminal_setting(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions'] = array( 'password' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ]['who'] = CertificateFormTarget::WHO_ALLOWLIST;

		$this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertCount( 1, $this->checked );
		$this->assertArrayNotHasKey( 'password', $this->checked[0]['config']['restrictions'], 'the terminal stands at the entrance' );
		$this->assertSame( '1', $this->checked[0]['config']['restrictions']['allowlist'] );
		$this->assertSame( self::CPF, $this->checked[0]['cpf'] );
	}

	public function test_a_restriction_refuses_and_keeps_the_reason(): void {
		$target = $this->target(
			array(
				'restrict' => static fn() => array(
					'allowed'   => false,
					'message'   => 'Not on the list.',
					'is_ticket' => false,
				),
			)
		);
		$result = $target->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::REFUSED, $result['status'] );
		$this->assertSame( 'Not on the list.', $result['message'] );
		$this->assertSame( '', $result['name'], 'a refusal names nobody' );
		$this->assertSame( 'ffc_terminal_restricted', CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['reason'] );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_members_only_form_refuses_a_non_member_without_naming_the_audience(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions']         = array( 'audience' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config']['restricted_audiences'] = array( 3 );

		$result = $this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::REFUSED, $result['status'] );
		$this->assertSame( 'This form is not available to your account.', $result['message'] );
		$this->assertSame( 'ffc_terminal_restricted', CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['reason'] );
		$this->assertSame( array(), $this->checked, 'The other restrictions are never reached.' );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_members_only_form_lets_a_member_through_to_the_other_restrictions(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions']         = array( 'audience' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config']['restricted_audiences'] = array( 3 );
		$asked = array();
		Filters\expectApplied( 'ffc_form_audience_member' )->andReturnUsing(
			static function ( $is_member, $user_id, $ids ) use ( &$asked ) {
				$asked[] = array( $user_id, $ids );
				return true;
			}
		);

		$this->target()->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( array( array( self::USER, array( 3 ) ) ), $asked, 'The account the QR identifies is the one asked about.' );
		$this->assertCount( 1, $this->checked );
	}

	public function test_a_person_over_the_limit_is_refused(): void {
		$result = $this->target( array( 'limit' => static fn() => 'Too many.' ) )->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( 'ffc_terminal_limit', $result['code'] );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_ticket_form_asks_for_the_code_and_spends_it_once(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions']         = array( 'ticket' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config']['generated_codes_list'] = "TK-47\nTK-48";
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = $value;
				return true;
			}
		);

		$asked = $this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( 'ffc_terminal_ticket_required', $asked['code'] );
		$this->assertNull( CertificateTerminalReadingRepository::for_person( self::FORM, self::USER ), 'asking for the code records nothing' );

		$target = $this->target(
			array(
				'restrict' => function ( $config, $cpf, $ticket ) {
					$this->checked[] = array( 'ticket' => $ticket );
					return array(
						'allowed'   => true,
						'message'   => '',
						'is_ticket' => true,
					);
				},
			)
		);
		$result = $target->terminal_read( self::FORM, array( 'ticket_code' => 'tk-48' ) + $this->reading() );

		$this->assertSame( TerminalVerdict::RECORDED, $result['status'] );
		$this->assertSame( 'TK-48', $this->saved[0]['data']['ticket'], 'the row keeps the ticket, as on the site' );
		$this->assertSame( 'TK-47', $this->meta[ self::FORM ]['_ffc_form_config']['generated_codes_list'], 'the spent ticket leaves the list' );
	}

	// A form that requires a check-out (#2974): the first reading checks the
	// person in, an early second one says when the check-out opens, and one
	// after the stay issues the certificate, dated by the check-in.
	public function test_a_form_that_requires_a_check_out_issues_at_the_check_out(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '30',
		);
		$at = static fn( int $offset ): array => array( 'at' => self::NOW + $offset );

		$in = $this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( TerminalVerdict::RECORDED, $in['status'], $in['message'] );
		$this->assertSame( 'ffc_terminal_checked_in', $in['code'] );
		$this->assertSame( 'Come back to the terminal for the check-out, from 10:30.', $in['message'] );
		$this->assertSame( array(), $this->saved, 'nothing is issued at the check-in' );
		$this->assertSame( CertificateTerminalReadingRepository::AWAITING_CHECKOUT, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['result'] );
		$this->assertCount( 1, $this->logged( 'terminal_checked_in' ) );

		$early = $this->target()->terminal_read( self::FORM, $at( 600 ) + $this->reading() );
		$this->assertSame( TerminalVerdict::PENDING, $early['status'] );
		$this->assertSame( 'ffc_terminal_checkout_early', $early['code'] );
		$this->assertSame( 'Checked in at 10:00. The check-out opens at 10:30.', $early['message'] );
		$this->assertSame( array(), $this->saved );

		$out = $this->target()->terminal_read( self::FORM, $at( 1800 ) + $this->reading() );
		$this->assertSame( TerminalVerdict::RECORDED, $out['status'], $out['message'] );
		$this->assertSame( 'ffc_terminal_issued', $out['code'] );
		$this->assertSame( '10:30', $out['time'], 'the result shows the check-out' );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( self::NOW, $this->saved[0]['options']['submission_date'], 'the certificate is dated by the check-in' );
		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::ISSUED, $row['result'] );
		$this->assertSame( self::NOW + 1800, $row['checked_out_at'] );
		$this->assertSame( self::NOW, $row['read_at'], 'the reading keeps the check-in' );
		$this->assertCount( 1, $this->logged( 'terminal_checked_out' ) );

		$again = $this->target()->terminal_read( self::FORM, $at( 1900 ) + $this->reading() );
		$this->assertSame( TerminalVerdict::ALREADY, $again['status'] );
		$this->assertCount( 1, $this->saved );
	}

	public function test_the_operator_menu_learns_who_owes_the_check_out_and_who_checked_out(): void {
		$window = array(
			'date'   => '2027-01-15',
			'opens'  => self::NOW - 3600,
			'closes' => self::NOW + 7200,
		);
		$none = $this->target()->terminal_checkouts( self::FORM, $window );
		$this->assertFalse( $none['required'], 'a form that issues at the check-in owes no check-out' );
		$this->assertSame( array(), $none['pending'] );

		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '30',
		);
		$this->target()->terminal_read( self::FORM, $this->reading() );
		$list = $this->target()->terminal_checkouts( self::FORM, $window );
		$this->assertTrue( $list['required'] );
		$this->assertSame( array( array( 'user_id' => self::USER, 'since' => self::NOW ) ), $list['pending'] );
		$this->assertSame( array(), $list['done'] );

		$this->target()->terminal_read( self::FORM, array( 'at' => self::NOW + 1800 ) + $this->reading() );
		$list = $this->target()->terminal_checkouts( self::FORM, $window );
		$this->assertSame( array(), $list['pending'] );
		$this->assertSame(
			array(
				array(
					'user_id' => self::USER,
					'since'   => self::NOW,
					'at'      => self::NOW + 1800,
				),
			),
			$list['done']
		);

		$elsewhere = array( 'opens' => self::NOW + 3600 ) + $window;
		$this->assertSame( array(), $this->target()->terminal_checkouts( self::FORM, $elsewhere )['done'], 'a reading outside the window is not listed' );
	}

	public function test_a_sign_up_taken_as_a_check_in_issues_at_the_check_out_with_what_was_typed(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '30',
		);
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'unidade', 'type' => 'text', 'required' => '1' );
		$this->user_meta[ self::USER ]                  = array();
		$transients                                     = $this->stub_transients();
		$this->assertTrue( $this->target()->terminal_requires_checkout( self::FORM ) );
		// The form is the event: a sign-up's reading completes it (#3231).
		$this->assertTrue( $this->target()->terminal_join_completes_attendance( self::FORM, self::USER, self::NOW ) );

		CertificateFormTarget::hold_join(
			self::FORM,
			self::USER,
			3,
			self::NOW,
			array(
				'nome_completo' => 'Maria da Silva',
				'cpf_rf'        => self::CPF,
				'unidade'       => 'EMEF Norte',
				'auth_code'     => 'NOT-KEPT',
			),
			''
		);

		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::AWAITING_CHECKOUT, $row['result'] );
		$this->assertSame( 'join', $row['reason'], 'the reading says it came from a sign-up' );
		$this->assertSame( array(), $this->saved, 'nothing is issued at the sign-up' );
		$sealed = $transients->values[ 'ffc_checkout_join_' . self::FORM . '_' . self::USER ] ?? '';
		$this->assertNotSame( '', $sealed );
		$this->assertStringNotContainsString( self::CPF, $sealed, 'what was typed is kept encrypted' );
		$this->assertStringNotContainsString( 'EMEF', $sealed );
		$closes = gmmktime( 12, 0, 0, 1, 15, 2027 );
		$this->assertGreaterThanOrEqual( $closes - time() + DAY_IN_SECONDS - 5, $transients->ttl[ 'ffc_checkout_join_' . self::FORM . '_' . self::USER ], 'kept until the check-out can no longer be taken, plus a day for one by hand (#2981)' );
		$this->assertTrue( $this->logged( 'terminal_checked_in' )[0]['context']['signup'] ?? false );

		$out = $this->target()->terminal_read( self::FORM, array( 'at' => self::NOW + 1800 ) + $this->reading() );
		$this->assertSame( TerminalVerdict::RECORDED, $out['status'], $out['message'] );
		$this->assertSame( 'ffc_terminal_issued', $out['code'] );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( 'EMEF Norte', $this->saved[0]['data']['unidade'], 'a field the profile cannot fill comes from the sign-up' );
		$this->assertSame( self::CPF, $this->saved[0]['data']['cpf_rf'], 'so does the CPF of an account with no certificate yet' );
		$this->assertArrayNotHasKey( 'auth_code', $this->saved[0]['data'] );
		$this->assertSame( self::NOW, $this->saved[0]['options']['submission_date'], 'dated by the check-in' );
		$this->assertArrayNotHasKey( 'ffc_checkout_join_' . self::FORM . '_' . self::USER, $transients->values, 'the typed data leaves once the certificate is issued' );
	}

	// Two terminals read the same person in the same instant (#2981): only
	// the request whose UPDATE changed the row checks out, logs and issues.
	public function test_a_check_out_another_request_took_first_logs_and_issues_nothing(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '0',
		);
		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->db->lose_checkout = true;

		$out = $this->target()->terminal_read( self::FORM, array( 'at' => self::NOW + 60 ) + $this->reading() );
		$this->assertSame( TerminalVerdict::ALREADY, $out['status'] );
		$this->assertSame( array(), $this->logged( 'terminal_checked_out' ) );
		$this->assertSame( array(), $this->saved );

		$this->assertSame( 'ffc_checkout_not_pending', $this->target()->check_out_by_hand( self::FORM, self::USER, self::NOW + 60, 9 )['code'], 'nor by hand' );
		$this->assertSame( array(), $this->logged( 'terminal_checked_out' ) );
	}

	public function test_an_operator_records_a_check_out_by_hand_and_the_certificate_follows(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '60',
		);
		$this->assertSame( 'ffc_checkout_not_pending', $this->target()->check_out_by_hand( self::FORM, self::USER, self::NOW, 9 )['code'], 'nothing to check out before a check-in' );

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( 'ffc_checkout_before_checkin', $this->target()->check_out_by_hand( self::FORM, self::USER, self::NOW - 60, 9 )['code'] );
		$this->assertSame( array(), $this->saved );

		$out = $this->target()->check_out_by_hand( self::FORM, self::USER, self::NOW + 600, 9 );
		$this->assertSame( TerminalVerdict::RECORDED, $out['status'], 'the operator\'s time stands in for the minimum stay' );
		$this->assertSame( 'maria S.', $out['name'] ?? null, 'the short name a reading carries at the terminal (#2981)' );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( self::NOW + 600, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['checked_out_at'] );
		$log = $this->logged( 'terminal_checked_out' );
		$this->assertTrue( $log[0]['context']['by_hand'] );
		$this->assertSame( 9, $log[0]['context']['marked_by'] );

		$this->assertSame( 'ffc_checkout_not_pending', $this->target()->check_out_by_hand( self::FORM, self::USER, self::NOW + 700, 9 )['code'], 'once' );
	}

	/**
	 * Everyone still pending at once (#2981): each at the typed time on their
	 * own check-in day, and a time before someone's check-in left for them
	 * alone.
	 */
	public function test_the_operator_checks_out_everyone_pending_at_one_time(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_rule'     => 'stay',
			'checkout_min_stay' => '60',
		);
		$this->target()->terminal_read( self::FORM, $this->reading() );
		$late            = $this->reading();
		$late['at']      = self::NOW + 1800;
		$late['user_id'] = self::USER + 1;
		$this->target()->terminal_read( self::FORM, $late );
		$time = gmdate( 'H:i', self::NOW + 900 );

		$tally = $this->target()->check_out_pending_by_hand( self::FORM, $time, 9 );

		$this->assertSame( array( 'done' => 1, 'left' => 1 ), $tally, 'the time comes before the second check-in' );
		$this->assertSame( strtotime( gmdate( 'Y-m-d', self::NOW ) . ' ' . $time . ' UTC' ), CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['checked_out_at'] );
		$this->assertNull( CertificateTerminalReadingRepository::for_person( self::FORM, self::USER + 1 )['checked_out_at'] );
		$this->assertSame( array( 'done' => 0, 'left' => 1 ), $this->target()->check_out_pending_by_hand( self::FORM, $time, 9 ), 'a second run finds only who is left' );
		$this->assertSame( array( 'done' => 0, 'left' => 0 ), $this->target()->check_out_pending_by_hand( self::FORM + 1, $time, 9 ), 'another form owes nothing' );
	}

	public function test_a_check_out_after_the_form_closes_is_refused(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'               => '1',
			'checkout'              => '1',
			'checkout_rule'         => 'window',
			'checkout_opens_before' => '30',
			'checkout_closes_after' => '10',
		);

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$late = $this->target()->terminal_read( self::FORM, array( 'at' => self::NOW + 3 * 3600 ) + $this->reading() );

		$this->assertSame( TerminalVerdict::REFUSED, $late['status'] );
		$this->assertSame( 'ffc_terminal_checkout_closed', $late['code'] );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_ticket_spent_at_the_check_in_reaches_the_certificate(): void {
		$this->meta[ self::FORM ]['_ffc_form_config'][ CertificateFormTarget::CONFIG_KEY ] = array(
			'enabled'           => '1',
			'checkout'          => '1',
			'checkout_min_stay' => '0',
		);
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions']         = array( 'ticket' => '1' );
		$this->meta[ self::FORM ]['_ffc_form_config']['generated_codes_list'] = "TK-47\nTK-48";
		$transients = array();
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transients ) {
				$transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				unset( $transients[ $key ] );
				return true;
			}
		);
		$target = $this->target(
			array(
				'restrict' => static fn() => array(
					'allowed'   => true,
					'message'   => '',
					'is_ticket' => true,
				),
			)
		);

		$in = $target->terminal_read( self::FORM, array( 'ticket_code' => 'tk-48' ) + $this->reading() );
		$this->assertSame( 'ffc_terminal_checked_in', $in['code'] );
		$this->assertSame( 'TK-47', $this->meta[ self::FORM ]['_ffc_form_config']['generated_codes_list'], 'the ticket is spent at the check-in' );

		$out = $target->terminal_read( self::FORM, array( 'at' => self::NOW + 60 ) + $this->reading() );
		$this->assertSame( 'ffc_terminal_issued', $out['code'], $out['message'] );
		$this->assertSame( 'TK-48', $this->saved[0]['data']['ticket'] );
		$this->assertSame( array(), $transients, 'the kept ticket leaves once the certificate is issued' );
	}

	public function test_an_offline_reading_of_a_ticket_form_is_refused(): void {
		$this->meta[ self::FORM ]['_ffc_form_config']['restrictions'] = array( 'ticket' => '1' );

		$result = $this->target()->terminal_read( self::FORM, array( 'queued' => true, 'ticket_code' => 'TK-48' ) + $this->reading() );

		$this->assertSame( 'ffc_terminal_ticket_offline', $result['code'] );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_reading_outside_the_window_is_refused_with_the_time(): void {
		$early = $this->target()->terminal_read( self::FORM, array( 'at' => gmmktime( 8, 0, 0, 1, 15, 2027 ) ) + $this->reading() );
		$this->assertSame( 'ffc_terminal_window_not_open', $early['code'] );
		$this->assertSame( 'This form opens at 09:00.', $early['message'] );

		$late = $this->target()->terminal_read( self::FORM, array( 'at' => gmmktime( 12, 0, 0, 1, 15, 2027 ) ) + $this->reading() );
		$this->assertSame( 'ffc_terminal_window_closed', $late['code'] );
		$this->assertSame( 'This form closed at 12:00.', $late['message'] );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_failed_save_is_refused_and_a_refusal_never_overwrites_an_issued_row(): void {
		$failing = $this->target( array( 'save' => static fn() => new \WP_Error( 'db', 'no' ) ) );
		$this->assertSame( 'ffc_terminal_failed', $failing->terminal_read( self::FORM, $this->reading() )['code'] );

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->target( array( 'limit' => static fn() => 'Too many.' ) )->terminal_read( self::FORM, array( 'at' => self::NOW + 60 ) + $this->reading() );
		$this->assertSame( CertificateTerminalReadingRepository::ISSUED, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['result'] );
	}

	// ---- The completion link -----------------------------------------

	public function test_a_completion_code_names_its_person_for_its_form_only(): void {
		$code = CertificateCompletionLink::code( self::FORM, self::USER );

		$this->assertStringStartsWith( CertificateCompletionLink::PREFIX, $code );
		$this->assertSame( self::USER, CertificateCompletionLink::user_of( $code, self::FORM ) );
		$this->assertNull( CertificateCompletionLink::user_of( $code, self::FORM + 1 ), 'another form' );
		$this->assertNull( CertificateCompletionLink::user_of( 'c.8.' . substr( $code, -22 ), self::FORM ), 'another person' );
		$this->assertNull( CertificateCompletionLink::user_of( 'c.7.short', self::FORM ) );
	}

	public function test_a_completion_link_opens_while_the_reading_waits_and_closes_after_seven_days(): void {
		Functions\when( 'is_email' )->justReturn( true );
		$code = CertificateCompletionLink::code( self::FORM, self::USER );

		$this->assertInstanceOf( \WP_Error::class, CertificateCompletionLink::resolve( self::FORM, $code, self::NOW ), 'no reading, no link' );

		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		$invite = CertificateCompletionLink::resolve( self::FORM, $code, self::NOW + 3600 );
		$this->assertIsArray( $invite );
		$this->assertTrue( $invite['completion'] );
		$this->assertSame( self::USER, $invite['user_id'] );
		$this->assertSame( 'Maria@Example.test', $invite['email'] );

		$expired = CertificateCompletionLink::resolve( self::FORM, $code, self::NOW + CertificateCompletionLink::TTL + 1 );
		$this->assertInstanceOf( \WP_Error::class, $expired );
		$this->assertSame( 'expired', $expired->get_error_code() );
	}

	public function test_the_app_lists_a_certificate_to_complete_while_its_link_is_open(): void {
		Functions\when( 'is_email' )->justReturn( true );
		// The page that embeds the form, as the schedule-exception filter names it.
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'ffc_schedule_exception_form_url' === $hook ? 'https://example.test/seminar/' : $value );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . '?' . $key . '=' . $value );
		$this->assertSame( array(), CertificateCompletionLink::pending_for_user( self::USER, self::NOW ), 'nothing read, nothing to complete' );

		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'label' => 'School', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		$items = CertificateCompletionLink::pending_for_user( self::USER, self::NOW + 3600 );
		$this->assertCount( 1, $items );
		$this->assertSame( self::FORM, $items[0]['form_id'] );
		$this->assertSame( 'Inclusive Education Seminar', $items[0]['title'] );
		$this->assertSame( array( 'School' ), $items[0]['missing'] );
		$this->assertStringContainsString( CertificateCompletionLink::code( self::FORM, self::USER ), $items[0]['url'] );

		// Read again: the table keeps one row per form and person, so the
		// form is listed once, never twice.
		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertCount( 1, $this->db->rows );
		$this->assertCount( 1, CertificateCompletionLink::pending_for_user( self::USER, self::NOW + 3600 ) );
		$this->assertSame( array(), CertificateCompletionLink::pending_for_user( self::USER, self::NOW + CertificateCompletionLink::TTL + 1 ), 'the link closed' );
	}

	public function test_a_reading_waiting_on_data_reserves_one_code_and_keeps_it(): void {
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:' . self::FORM => 0 ) );
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'label' => 'School', 'type' => 'text', 'required' => '1' );

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$code = $this->db->rows[0]['reserved_code'] ?? '';
		$this->assertMatchesRegularExpression( '/^[A-Z0-9]{12}$/', $code, 'the code is fixed at the reading (#2938)' );

		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( $code, $this->db->rows[0]['reserved_code'], 'a second reading keeps it' );

		$items = CertificateCompletionLink::pending_for_user( self::USER, self::NOW + 3600 );
		$this->assertSame( 'C-' . substr( $code, 0, 4 ) . '-' . substr( $code, 4, 4 ) . '-' . substr( $code, 8, 4 ), $items[0]['code'], 'the card shows it as the certificate prints it' );
	}

	public function test_the_certificate_it_issues_spends_the_link(): void {
		Functions\when( 'is_email' )->justReturn( true );
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		CertificateCompletionLink::complete( self::FORM, self::USER, 901 );

		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::ISSUED, $row['result'] );
		$this->assertSame( 901, $row['submission_id'] );
		$used = CertificateCompletionLink::resolve( self::FORM, CertificateCompletionLink::code( self::FORM, self::USER ), self::NOW );
		$this->assertInstanceOf( \WP_Error::class, $used );
		$this->assertSame( 'used', $used->get_error_code() );
	}

	public function test_a_certificate_already_issued_on_the_site_answers_before_missing_data(): void {
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'type' => 'text', 'required' => '1' );
		$target = $this->target(
			array(
				'existing' => static fn() => array(
					'is_reprint' => true,
					'id'         => 88,
				),
			)
		);

		$result = $target->terminal_read( self::FORM, $this->reading() );

		$this->assertSame( TerminalVerdict::ALREADY, $result['status'] );
		$this->assertSame( array(), $this->notified, 'no "complete it on the phone" e-mail for a certificate the person holds' );
		$this->assertSame( 88, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['submission_id'] );
	}

	public function test_a_certificate_saved_on_the_forms_own_page_closes_the_link(): void {
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $value ) {
				if ( 'email' !== $field || 'maria@example.test' !== strtolower( (string) $value ) ) {
					return false;
				}
				return new \WP_User( self::USER );
			}
		);
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		CertificateCompletionLink::on_saved( 902, self::FORM, array(), 'nobody@example.test' );
		$this->assertSame( CertificateTerminalReadingRepository::AWAITING_DATA, CertificateTerminalReadingRepository::for_person( self::FORM, self::USER )['result'], 'another person\'s certificate changes nothing' );

		CertificateCompletionLink::on_saved( 903, self::FORM, array(), 'Maria@Example.test' );
		$row = CertificateTerminalReadingRepository::for_person( self::FORM, self::USER );
		$this->assertSame( CertificateTerminalReadingRepository::ISSUED, $row['result'] );
		$this->assertSame( 903, $row['submission_id'] );
		$this->assertInstanceOf( \WP_Error::class, CertificateCompletionLink::resolve( self::FORM, CertificateCompletionLink::code( self::FORM, self::USER ), self::NOW ) );
	}

	public function test_without_site_pwa_the_completion_link_is_the_forms_page(): void {
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $url ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $k . '=' . $v );
		\Brain\Monkey\Filters\expectApplied( 'ffc_schedule_exception_form_url' )->andReturn( 'https://example.test/seminar/' );

		$this->assertSame(
			'https://example.test/seminar/?ffc_invite=' . CertificateCompletionLink::code( self::FORM, self::USER ),
			CertificateCompletionLink::link( self::FORM, self::USER )
		);
	}

	public function test_a_form_with_no_page_is_still_listed_to_complete(): void {
		Functions\when( 'is_email' )->justReturn( true );
		// The page lookup's cache already knows no page embeds the form.
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:' . self::FORM => 0 ) );
		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'label' => 'School', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		$items = CertificateCompletionLink::pending_for_user( self::USER, self::NOW + 3600 );

		$this->assertCount( 1, $items, 'a form used only at the terminal must not vanish (#2936)' );
		$this->assertSame( '', $items[0]['url'] );
	}

	public function test_the_apps_certificates_screen_address_comes_from_site_pwa(): void {
		Functions\when( 'trailingslashit' )->alias( static fn( $s ) => rtrim( $s, '/' ) . '/' );

		$this->assertSame( '', CertificateCompletionLink::app_screen_url( '\\Nowhere\\Routes' ), 'without Site PWA' );
		$this->assertSame( 'https://example.test/app/s/certificates/', CertificateCompletionLink::app_screen_url( CompletionRoutesDouble::class ) );
	}

	public function test_a_screen_link_carries_the_form_and_the_persons_code(): void {
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, $url ) => $url . '?' . http_build_query( $args ) );

		$this->assertSame(
			'https://example.test/app/s/certificates/?ffc_complete=' . self::FORM . '&ffc_invite=' . CertificateCompletionLink::code( self::FORM, self::USER ),
			CertificateCompletionLink::screen_link( 'https://example.test/app/s/certificates/', self::FORM, self::USER )
		);
	}

	public function test_the_screen_opens_the_form_only_for_the_person_and_while_the_code_is_open(): void {
		Functions\when( 'is_email' )->justReturn( true );
		$code = CertificateCompletionLink::code( self::FORM, self::USER );

		$this->assertNull( CertificateCompletionLink::requested( self::USER, self::NOW ), 'nothing asked' );

		$_GET = array( 'ffc_complete' => (string) self::FORM, 'ffc_invite' => $code );
		$this->assertNotSame( '', CertificateCompletionLink::requested( self::USER, self::NOW )['error'], 'no reading waits' );

		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'label' => 'School', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );

		$opened = CertificateCompletionLink::requested( self::USER, self::NOW + 3600 );
		$this->assertSame( self::FORM, $opened['form_id'] );
		$this->assertSame( '', $opened['error'] );
		$this->assertStringStartsWith( 'C-', $opened['code'], 'the screen shows the code the reading reserved' );
		$this->assertStringContainsString( 'another account', CertificateCompletionLink::requested( self::USER + 1, self::NOW + 3600 )['error'] );
		$this->assertStringContainsString( 'expired', CertificateCompletionLink::requested( self::USER, self::NOW + CertificateCompletionLink::TTL + 1 )['error'] );

		$_GET['ffc_invite'] = 'c.7.forged';
		$this->assertStringContainsString( 'not valid', CertificateCompletionLink::requested( self::USER, self::NOW + 3600 )['error'] );
		$_GET = array();
	}

	public function test_the_app_learns_what_the_terminal_made_of_the_code_it_showed(): void {
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:' . self::FORM => 0 ) );
		$none = array(
			'status' => 'none',
			'url'    => '',
		);

		$this->assertSame( $none, CertificateCompletionLink::reading_outcome( self::FORM, self::USER, self::NOW ), 'nothing read yet (#2939)' );

		$this->meta[ self::FORM ]['_ffc_form_fields'][] = array( 'name' => 'school', 'label' => 'School', 'type' => 'text', 'required' => '1' );
		$this->target()->terminal_read( self::FORM, $this->reading() );
		$this->assertSame( 'awaiting', CertificateCompletionLink::reading_outcome( self::FORM, self::USER, 0 )['status'] );
		$this->assertSame( $none, CertificateCompletionLink::reading_outcome( self::FORM, self::USER, PHP_INT_MAX ), 'a reading from before the code went up is not this one' );

		$this->db->rows[0]['result'] = CertificateTerminalReadingRepository::ISSUED;
		$this->assertSame( 'issued', CertificateCompletionLink::reading_outcome( self::FORM, self::USER, 0 )['status'] );

		$this->db->rows[0]['result'] = CertificateTerminalReadingRepository::AWAITING_CHECKOUT;
		$this->assertSame( $none, CertificateCompletionLink::reading_outcome( self::FORM, self::USER, 0 ), 'checked in: the app keeps the code for the check-out (#2974)' );

		$this->db->rows[0]['result'] = CertificateTerminalReadingRepository::REFUSED;
		$this->assertSame(
			array(
				'status' => 'refused',
				'url'    => '',
			),
			CertificateCompletionLink::reading_outcome( self::FORM, self::USER, 0 ),
			'a refusal keeps the person on the code'
		);
	}

	public function test_the_filter_answers_only_its_own_codes(): void {
		$this->assertNull( CertificateCompletionLink::filter( null, self::FORM, '5.7.abcdefghijklmnopqrstuv' ), 'an audience invitation is left to its resolver' );
		$this->assertSame( array( 'user_id' => 3 ), CertificateCompletionLink::filter( array( 'user_id' => 3 ), self::FORM, 'c.7.x' ), 'an earlier answer stands' );
		$this->assertInstanceOf( \WP_Error::class, CertificateCompletionLink::filter( null, self::FORM, 'c.7.x' ) );
	}

	// ---- Helpers -----------------------------------------------------

	/**
	 * The target, with doubles for its collaborators.
	 *
	 * @param array<string, callable> $with Collaborators to replace.
	 * @return CertificateFormTarget
	 */
	/**
	 * The buffered log entries of one action.
	 *
	 * @param string $action Action.
	 * @return list<array{action: string, level: string, context: mixed}>
	 */
	private function logged( string $action ): array {
		return array_values( array_filter( ActivityLogBuffer::contexts(), static fn( array $row ) => $action === $row['action'] ) );
	}

	private function target( array $with = array() ): CertificateFormTarget {
		return new CertificateFormTarget(
			$with['save'] ?? function ( int $form_id, string $title, array $data, string $email, array $fields, array $config, array $options ) {
				$this->saved[] = compact( 'form_id', 'title', 'data', 'email', 'options' );
				return 500 + count( $this->saved );
			},
			function ( int $id, int $user ): bool {
				$this->db->links[] = array( $id, $user );
				return true;
			},
			$with['restrict'] ?? function ( $config, $cpf, $ticket ) {
				$this->checked[] = compact( 'config', 'cpf', 'ticket' );
				return array(
					'allowed'   => true,
					'message'   => '',
					'is_ticket' => false,
				);
			},
			$with['limit'] ?? static fn() => null,
			$with['existing'] ?? static fn() => array(
				'is_reprint' => false,
				'id'         => 0,
			),
			function ( int $form_id, int $user_id, array $missing, int $read_at ): bool {
				$this->notified[] = compact( 'form_id', 'user_id', 'missing', 'read_at' );
				return true;
			}
		);
	}

	/**
	 * A reading, as the terminal path hands it over.
	 *
	 * @return array{user_id: int, name: string, ticket: bool, at: int, terminal_id: int, queued: bool, ticket_code: string}
	 */
	/**
	 * Transients in memory, for the tests that keep data between readings.
	 *
	 * @return object{values: array<string, mixed>, ttl: array<string, int>}
	 */
	private function stub_transients(): object {
		$store         = new \stdClass();
		$store->values = array();
		$store->ttl    = array();
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value, $ttl = 0 ) use ( $store ) {
				$store->values[ $key ] = $value;
				$store->ttl[ $key ]    = (int) $ttl;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( static fn( $key ) => $store->values[ $key ] ?? false );
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( $store ) {
				unset( $store->values[ $key ] );
				return true;
			}
		);
		return $store;
	}

	private function reading(): array {
		return array(
			'user_id'     => self::USER,
			'name'        => 'Maria S.',
			'ticket'      => false,
			'at'          => self::NOW,
			'terminal_id' => 3,
			'queued'      => false,
			'ticket_code' => '',
		);
	}

	/**
	 * A `$wpdb` holding the readings table, the newest-identifier query and
	 * the named lock.
	 *
	 * @return object
	 */
	private function fake_db(): object {
		return new class() {
			/** @var string */
			public $prefix = 'wp_';
			/** @var list<array<string, mixed>> */
			public array $rows = array();
			/** @var list<array{0: int, 1: int}> */
			public array $links = array();
			public string $latest_cpf = '';
			/** How many times a person's reading was read (#2981). */
			public int $person_reads = 0;
			/** Another request checked the person out first (#2981). */
			public bool $lose_checkout = false;

			public function prepare( string $sql, ...$args ): string {
				$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
				return vsprintf( str_replace( array( '%i', '%d', '%s' ), array( '%s', '%d', "'%s'" ), $sql ), $args );
			}

			public function get_var( string $sql ) {
				return false !== strpos( $sql, 'GET_LOCK' ) ? '1' : null;
			}

			public function query( string $sql ) {
				// A check-out on a reading (#2974).
				if ( 1 === preg_match( '/SET checked_out_at = (\d+), updated_at = \d+ WHERE id = (\d+) AND checked_out_at IS NULL/', $sql, $m ) ) {
					if ( $this->lose_checkout ) {
						return 0;
					}
					foreach ( $this->rows as $i => $row ) {
						if ( (int) $row['id'] === (int) $m[2] && null === ( $row['checked_out_at'] ?? null ) ) {
							$this->rows[ $i ]['checked_out_at'] = (int) $m[1];
							return 1;
						}
					}
					return 0;
				}
				return 1;
			}

			public function get_row( string $sql, $output = null ) {
				if ( false !== strpos( $sql, 'ffc_certificate_terminal_readings' ) && 1 === preg_match( '/form_id = (\d+) AND user_id = (\d+)/', $sql, $m ) ) {
					++$this->person_reads;
					foreach ( $this->rows as $row ) {
						if ( (int) $row['form_id'] === (int) $m[1] && (int) $row['user_id'] === (int) $m[2] ) {
							return $row;
						}
					}
					return null;
				}
				if ( false !== strpos( $sql, 'cpf_encrypted, rf_encrypted' ) ) {
					return '' === $this->latest_cpf ? null : array(
						'cpf_encrypted' => $this->latest_cpf,
						'rf_encrypted'  => '',
					);
				}
				return null;
			}

			public function get_results( string $sql, $output = null ) {
				$out = array();
				// The readings of a stretch that owe or have a check-out (#2974).
				if ( 1 === preg_match( '/form_id = (\d+) AND read_at BETWEEN (\d+) AND (\d+) AND \( result = \'(\w+)\' OR checked_out_at IS NOT NULL \)/', $sql, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( (int) $row['form_id'] === (int) $m[1] && (int) $row['read_at'] >= (int) $m[2] && (int) $row['read_at'] <= (int) $m[3]
							&& ( $row['result'] === $m[4] || null !== ( $row['checked_out_at'] ?? null ) ) ) {
							$out[] = $row;
						}
					}
					return $out;
				}
				// Everyone still owed a check-out on a form (#2981).
				if ( 1 === preg_match( '/form_id = (\d+) AND result = \'(\w+)\' AND checked_out_at IS NULL AND user_id IS NOT NULL/', $sql, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( (int) $row['form_id'] === (int) $m[1] && $row['result'] === $m[2] && null === ( $row['checked_out_at'] ?? null ) && null !== ( $row['user_id'] ?? null ) ) {
							$out[] = $row;
						}
					}
					return $out;
				}
				if ( 1 === preg_match( '/user_id = (\d+) AND result = \'(\w+)\' AND read_at >= (\d+)/', $sql, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( (int) $row['user_id'] === (int) $m[1] && $row['result'] === $m[2] && (int) $row['read_at'] >= (int) $m[3] ) {
							$out[] = $row;
						}
					}
				}
				return $out;
			}

			public function insert( string $table, array $data, $format = null ) {
				$this->rows[] = array( 'id' => count( $this->rows ) + 1 ) + $data;
				return 1;
			}

			public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
				foreach ( $this->rows as $i => $row ) {
					if ( (int) $row['id'] === (int) $where['id'] ) {
						$this->rows[ $i ] = array_merge( $row, $data );
					}
				}
				return 1;
			}

			public function get_charset_collate(): string {
				return '';
			}
		};
	}
}

/**
 * Stands in for Site PWA's routes class.
 */
final class CompletionRoutesDouble {

	/**
	 * The address of a route.
	 *
	 * @param string $route Route name.
	 * @return string
	 */
	public static function url( string $route ): string {
		return 'home' === $route ? 'https://example.test/app/' : '';
	}
}
