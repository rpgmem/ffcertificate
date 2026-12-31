<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceCertificateForm;
use FreeFormCertificate\Core\CertificateTemplateLink;
use FreeFormCertificate\Core\SettingsReader;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The certificate form an audience calendar issues from (#3357).
 *
 * @covers \FreeFormCertificate\Audience\AudienceCertificateForm
 * @covers \FreeFormCertificate\Core\CertificateTemplateLink::choosable
 */
final class AudienceCertificateFormTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	private const TEMPLATE = 30;

	/** @var array<string, mixed> */
	private array $cache = array();

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var list<array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
	private array $updates = array();

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	/** @var list<array<string, mixed>> */
	private array $inserted = array();

	/** @var list<int> */
	private array $deleted = array();

	/** @var int|false */
	private $update_result = 1;

	/** @var int|\WP_Error */
	private $insert_result = 77;

	/** @var int|\WP_Error */
	private $page_result = 78;

	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		$this->cache         = array();
		$this->options       = array();
		$this->updates       = array();
		$this->meta          = array();
		$this->inserted      = array();
		$this->deleted       = array();
		$this->update_result = 1;
		$this->insert_result = 77;
		$this->page_result   = 78;

		Functions\when( '__' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : ( $this->options[ $key ] ?? $default )
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		// Post 30 is a certificate template, 31 a template of another kind, 32 a form.
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$types = array(
					30 => 'ffc_cert_template',
					31 => 'ffc_cert_template',
					32 => 'ffc_form',
				);
				if ( ! isset( $types[ (int) $id ] ) ) {
					return null;
				}
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$post->post_type   = $types[ (int) $id ];
				$post->post_status = 'publish';
				$post->post_title  = 'Template ' . $id;
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			fn( $id, $key ) => CertificateTemplateLink::TEMPLATE_META_KIND === $key && 31 === (int) $id ? 'receipt' : ( $this->meta[ (int) $id ][ $key ] ?? '' )
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $args ) {
				$this->inserted[] = $args;
				if ( 'page' === $args['post_type'] ) {
					return $this->page_result;
				}
				return $this->insert_result;
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				$this->deleted[] = (int) $id;
				return true;
			}
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->updates[] = array(
					'table' => $table,
					'data'  => $data,
					'where' => $where,
				);
				return $this->update_result;
			}
		);
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;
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

	/** Calendar 9 in the repository's cache. */
	private function seed_calendar(): void {
		$this->cache['id_9'] = (object) array(
			'id'   => '9',
			'name' => 'Training',
		);
	}

	public function test_the_default_template_is_kept_only_while_it_is_a_certificate_template(): void {
		$this->assertSame( 0, AudienceCertificateForm::default_template(), 'none by default' );

		AudienceCertificateForm::save_default_template( self::TEMPLATE );
		$this->assertSame( self::TEMPLATE, $this->options[ AudienceCertificateForm::OPTION ] );
		$this->assertSame( self::TEMPLATE, AudienceCertificateForm::default_template() );

		AudienceCertificateForm::save_default_template( 31 );
		$this->assertSame( 0, $this->options[ AudienceCertificateForm::OPTION ], 'a template of another kind is not stored' );

		$this->options[ AudienceCertificateForm::OPTION ] = 99;
		$this->assertSame( 0, AudienceCertificateForm::default_template(), 'a template gone reads as none' );
	}

	public function test_a_form_is_made_from_the_template_and_becomes_the_calendar_s_post_event_form(): void {
		$this->seed_calendar();

		$this->assertSame( 77, AudienceCertificateForm::create( 9, self::TEMPLATE ) );

		$this->assertSame(
			array(
				'post_type'   => 'ffc_form',
				'post_status' => 'publish',
				'post_title'  => 'Attendance certificate — Training',
			),
			$this->inserted[0]
		);
		$this->assertSame(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Attendance certificate — Training',
				'post_content' => '[ffc_form id="77"]',
			),
			$this->inserted[1],
			'the invitations need a page that embeds the form'
		);
		$this->assertSame( self::TEMPLATE, $this->meta[77][ CertificateTemplateLink::META_TEMPLATE_ID ] );
		$this->assertSame( AudienceCertificateForm::fields(), $this->meta[77]['_ffc_form_fields'] );
		$this->assertSame( array(), $this->meta[77]['_ffc_form_config'] );
		$this->assertSame( array( 'post_event_form_id' => 77 ), $this->updates[0]['data'] );
		$this->assertSame( array( 'id' => 9 ), $this->updates[0]['where'] );

		$last = ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ];
		$this->assertSame( AudienceCertificateForm::LOG_ACTION, $last['action'] );
		$this->assertSame(
			array(
				'schedule_id' => 9,
				'form_id'     => 77,
				'page_id'     => 78,
				'template_id' => self::TEMPLATE,
			),
			$last['context']
		);
	}

	public function test_nothing_is_made_for_a_calendar_or_a_template_that_does_not_exist(): void {
		$this->assertSame( 'ffc_calendar_not_found', AudienceCertificateForm::create( 9, self::TEMPLATE )->get_error_code() );
		$this->seed_calendar();
		$this->assertSame( 'ffc_template_not_found', AudienceCertificateForm::create( 9, 31 )->get_error_code() );
		$this->assertSame( 'ffc_template_not_found', AudienceCertificateForm::create( 9, 0 )->get_error_code() );
		$this->assertSame( array(), $this->inserted );
	}

	public function test_a_post_that_could_not_be_made_is_returned_as_the_error(): void {
		$this->seed_calendar();
		$this->insert_result = new \WP_Error( 'db_insert_error', 'no' );

		$this->assertSame( 'db_insert_error', AudienceCertificateForm::create( 9, self::TEMPLATE )->get_error_code() );
		$this->assertSame( array(), $this->updates );
	}

	public function test_a_form_whose_page_could_not_be_made_is_deleted(): void {
		$this->seed_calendar();
		$this->page_result = new \WP_Error( 'db_insert_error', 'no' );

		$this->assertSame( 'db_insert_error', AudienceCertificateForm::create( 9, self::TEMPLATE )->get_error_code() );
		$this->assertSame( array( 77 ), $this->deleted );
		$this->assertSame( array(), $this->updates );
	}

	public function test_a_form_the_calendar_could_not_take_is_deleted(): void {
		$this->seed_calendar();
		$this->update_result = false;

		$this->assertSame( 'ffc_record_not_saved', AudienceCertificateForm::create( 9, self::TEMPLATE )->get_error_code() );
		$this->assertSame( array( 78, 77 ), $this->deleted, 'the page and the form go' );
		$this->assertSame( array(), ActivityLogBuffer::contexts() );
	}

	public function test_the_form_starts_with_every_field_settings_requires(): void {
		$fields = AudienceCertificateForm::fields();

		$this->assertNotSame( array(), $fields );
		$this->assertSame( array_column( SettingsReader::required_form_fields(), 'name' ), array_column( $fields, 'name' ) );
		$this->assertSame( array( '1' ), array_values( array_unique( array_column( $fields, 'required' ) ) ) );
	}

	public function test_a_save_asks_for_a_form_only_when_pressed_or_new_and_never_over_a_chosen_form(): void {
		$this->options[ AudienceCertificateForm::OPTION ] = self::TEMPLATE;

		$this->assertSame( self::TEMPLATE, AudienceCertificateForm::requested_template( true, null, '', 0 ), 'a new calendar takes the default' );
		$this->assertSame( 0, AudienceCertificateForm::requested_template( false, null, '', 0 ), 'an existing one asks for nothing by itself' );
		$this->assertSame( self::TEMPLATE, AudienceCertificateForm::requested_template( false, null, AudienceCertificateForm::CREATE, self::TEMPLATE ) );
		$this->assertSame( 0, AudienceCertificateForm::requested_template( false, null, AudienceCertificateForm::CREATE, 31 ), 'a template of another kind is refused' );
		$this->assertSame( 0, AudienceCertificateForm::requested_template( true, 32, AudienceCertificateForm::CREATE, self::TEMPLATE ), 'a calendar that names a form keeps it' );
		$this->assertSame( self::TEMPLATE, AudienceCertificateForm::requested_template( true, 0, '', 0 ), 'no form chosen is none' );

		$this->options[ AudienceCertificateForm::OPTION ] = 0;
		$this->assertSame( 0, AudienceCertificateForm::requested_template( true, null, '', 0 ), 'without a default a new calendar gets none' );
	}

	public function test_the_choosable_templates_are_the_visible_certificate_ones(): void {
		$query = null;
		Functions\when( 'get_posts' )->alias(
			static function ( $args ) use ( &$query ) {
				$query = $args;
				return array( get_post( 30 ), get_post( 31 ) );
			}
		);

		$this->assertSame( array( 30 => 'Template 30' ), CertificateTemplateLink::choosable() );
		$this->assertSame( CertificateTemplateLink::TEMPLATE_META_VISIBLE, $query['meta_key'] );
		$this->assertSame( '1', $query['meta_value'] );
		$this->assertSame( 'publish', $query['post_status'] );
	}
}
