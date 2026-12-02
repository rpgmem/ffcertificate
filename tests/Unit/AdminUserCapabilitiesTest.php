<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\AdminUserCapabilities;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;

/**
 * Tests for AdminUserCapabilities: per-user FFC capability management
 * on WordPress user edit / profile pages.
 *
 * Covers hook registration, enqueue gating, render guard clauses,
 * render output (HTML checkboxes), save guard clauses, grant/remove
 * capability logic, and Debug logging.
 *
 * The collaborators run for real -- CapabilityManager, CapabilityCatalog,
 * AudienceReader / AudienceWriter, AssetHelper / AssetRegistry, RequestInput,
 * AdminUI and Debug -- over a `$wpdb` double that answers the audience queries
 * from the rows a test stores, and records every membership write.
 *
 * @covers \FreeFormCertificate\Admin\AdminUserCapabilities
 */
class AdminUserCapabilitiesTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var list<object> Active audiences the audiences table answers. */
	private array $audiences = array();

	/** @var array<int, list<int>> Audience ids each user belongs to, keyed by user id. */
	private array $memberships = array();

	/** @var list<array<string, int>> Rows inserted into the members table. */
	private array $member_inserts = array();

	/** @var list<array<string, int>> Rows deleted from the members table. */
	private array $member_deletes = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->reset_role_snapshot();
		$this->audiences      = array();
		$this->memberships    = array();
		$this->member_inserts = array();
		$this->member_deletes = array();

		// Common WP stubs
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) {
			echo $text;
		} );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'checked' )->alias( function ( $checked, $current = true, $echo = true ) {
			$result = $checked == $current ? ' checked=\'checked\'' : '';
			if ( $echo ) {
				echo $result;
			}
			return $result;
		} );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_nonce_field' )->alias( function () {
			echo '<input type="hidden" name="ffc_capabilities_nonce" value="test_nonce" />';
		} );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// Debug::is_enabled() and SettingsReader read this: nothing stored, so
		// debug logging, the activity log and the grant e-mail are all off.
		Functions\when( 'get_option' )->justReturn( array() );
		// LabelSorter guards on function_exists( 'get_locale' ): choose the
		// branch here, or it depends on whether an earlier test stubbed it.
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'sanitize_key' )->returnArg();
		// The demotion prompt's notice runs its message through wp_kses_post().
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'role-nonce' );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( '_n' )->alias(
			static function ( $single, $plural, $number ) {
				return 1 === $number ? $single : $plural;
			}
		);

		// wp_roles(): a minimal stand-in exposing ->roles + get_names(), so
		// ffc_preset_roles() can discover the FFC roles (those granting an FFC
		// cap and NOT manage_options).
		$roles_obj = new class() {
			/** @var array<string,array<string,mixed>> */
			public $roles = array(
				'ffc_end_user'             => array(
					'capabilities' => array(
						'read'                      => true,
						'ffc_view_own_certificates' => true,
						'ffc_book_own_appointments' => true,
					),
				),
				'ffc_recruitment_manager'  => array(
					'capabilities' => array(
						'read'                   => true,
						'ffc_manage_recruitment' => true,
						'ffc_view_recruitment'   => true,
					),
				),
				'administrator'            => array(
					'capabilities' => array(
						'manage_options'      => true,
						'ffc_manage_settings' => true,
					),
				),
				'subscriber'               => array(
					'capabilities' => array( 'read' => true ),
				),
			);
			public function get_names() {
				return array(
					'ffc_end_user'            => 'FFC End User',
					'ffc_recruitment_manager' => 'FFC Recruitment - Manager',
					'administrator'           => 'Administrator',
					'subscriber'              => 'Subscriber',
				);
			}
		};
		Functions\when( 'wp_roles' )->justReturn( $roles_obj );

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $this->wpdb_double();
	}

	/**
	 * A `$wpdb` that answers the audience reader's and writer's queries from
	 * the stored audiences and memberships, records each membership write, and
	 * fails the test on any other query.
	 *
	 * @return Mockery\MockInterface
	 */
	private function wpdb_double() {
		$wpdb            = Mockery::mock( 'wpdb' );
		$wpdb->prefix    = 'wp_';
		$wpdb->insert_id = 0;
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				$flat = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return array(
					'sql'  => $sql,
					'args' => $flat,
				);
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( false !== strpos( $q['sql'], 'INNER JOIN %i m ON a.id = m.audience_id' ) ) {
					$member_of = $this->memberships[ (int) $q['args'][2] ] ?? array();
					return array_map( static fn( $id ) => (object) array( 'id' => $id ), $member_of );
				}
				if ( 0 === strpos( $q['sql'], 'SELECT * FROM %i WHERE status = %s ORDER BY name ASC' ) ) {
					$this->assertSame( array( 'wp_ffc_audiences', 'active' ), $q['args'] );
					return $this->audiences;
				}
				if ( 'SELECT audience_id, user_id FROM %i' === $q['sql'] ) {
					// The transfer list's member counts (#3118).
					$rows = array();
					foreach ( $this->memberships as $user_id => $audience_ids ) {
						foreach ( $audience_ids as $audience_id ) {
							$rows[] = array(
								'audience_id' => $audience_id,
								'user_id'     => $user_id,
							);
						}
					}
					return $rows;
				}
				$this->fail( 'Unexpected get_results(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $q ) {
				if ( 'SELECT COUNT(*) FROM %i WHERE audience_id = %d AND user_id = %d' === $q['sql'] ) {
					$member_of = $this->memberships[ (int) $q['args'][2] ] ?? array();
					return in_array( (int) $q['args'][1], $member_of, true ) ? '1' : '0';
				}
				$this->fail( 'Unexpected get_var(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) use ( $wpdb ) {
				$this->assertSame( 'wp_ffc_audience_members', $table, 'Only the members table is written.' );
				$this->member_inserts[] = $data;
				$wpdb->insert_id        = count( $this->member_inserts );
				return 1;
			}
		);
		$wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where ) {
				$this->assertSame( 'wp_ffc_audience_members', $table, 'Only the members table is written.' );
				$this->member_deletes[] = $where;
				return 1;
			}
		);
		return $wpdb;
	}

	/**
	 * Empty the per-request role snapshot the class keeps in a static.
	 */
	private function reset_role_snapshot(): void {
		$ref = new \ReflectionProperty( AdminUserCapabilities::class, 'ffc_role_snapshot' );
		$ref->setAccessible( true );
		$ref->setValue( null, array() );
	}

	protected function tearDown(): void {
		\FreeFormCertificate\Core\ActivityLog::enable_logging();
		unset( $_POST['ffc_capabilities_nonce'], $_POST['ffc_cap_fields_rendered'], $_POST['ffc_audience'], $_GET['user_id'] );
		// Reset the per-request role snapshot so it never leaks between tests.
		$this->reset_role_snapshot();
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// init()
	// ==================================================================

	public function test_init_registers_hooks(): void {
		Functions\expect( 'add_action' )
			->once()
			->with( 'show_user_profile', array( AdminUserCapabilities::class, 'render_capability_fields' ) );

		Functions\expect( 'add_action' )
			->once()
			->with( 'edit_user_profile', array( AdminUserCapabilities::class, 'render_capability_fields' ) );

		Functions\expect( 'add_action' )
			->once()
			->with( 'personal_options_update', array( AdminUserCapabilities::class, 'save_capability_fields' ) );

		Functions\expect( 'add_action' )
			->once()
			->with( 'edit_user_profile_update', array( AdminUserCapabilities::class, 'save_capability_fields' ) );

		Functions\expect( 'add_action' )
			->once()
			->with( 'admin_enqueue_scripts', array( AdminUserCapabilities::class, 'enqueue_scripts' ) );

		// Multi-role preservation across the native profile save (snapshot
		// before core's set_role, restore after).
		Functions\expect( 'add_action' )
			->once()
			->with( 'personal_options_update', array( AdminUserCapabilities::class, 'snapshot_ffc_roles' ), 5 );

		Functions\expect( 'add_action' )
			->once()
			->with( 'edit_user_profile_update', array( AdminUserCapabilities::class, 'snapshot_ffc_roles' ), 5 );

		Functions\expect( 'add_action' )
			->once()
			->with( 'profile_update', array( AdminUserCapabilities::class, 'restore_ffc_roles' ), 5 );

		AdminUserCapabilities::init();
	}

	// ==================================================================
	// enqueue_scripts()
	// ==================================================================

	public function test_enqueue_scripts_on_user_edit_page(): void {
		Functions\expect( 'wp_enqueue_style' )
			->once()
			->with(
				'ffc-common',
				Mockery::pattern( '/ffc-common\.min\.css/' ),
				array(),
				FFC_VERSION
			);
		Functions\expect( 'wp_enqueue_style' )
			->once()
			->with(
				'ffc-user-permissions',
				Mockery::pattern( '/ffc-user-permissions\.min\.css/' ),
				array( 'ffc-common' ),
				FFC_VERSION
			);
		// ffc-core goes through AssetRegistry, which registers it first;
		// false is WordPress's answer for a handle already registered.
		Functions\when( 'wp_register_script' )->justReturn( false );
		$scripts = array();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '', $deps = array(), $ver = false, $footer = false ) use ( &$scripts ) {
				$scripts[ $handle ] = array( $src, $deps, $ver, $footer );
			}
		);

		AdminUserCapabilities::enqueue_scripts( 'user-edit.php' );

		// Grant all asks through the plugin's dialog, so ffc-core comes first (#2340).
		$this->assertArrayHasKey( 'ffc-core', $scripts );
		$this->assertMatchesRegularExpression( '/ffc-user-capabilities\.min\.js/', $scripts['ffc-user-capabilities'][0] );
		$this->assertSame( array( 'ffc-core' ), $scripts['ffc-user-capabilities'][1] );
		$this->assertTrue( $scripts['ffc-user-capabilities'][3] );
	}

	public function test_enqueue_scripts_skips_other_pages(): void {
		Functions\expect( 'wp_enqueue_script' )->never();

		AdminUserCapabilities::enqueue_scripts( 'edit.php' );
	}

	// ==================================================================
	// render_capability_fields() — guard clauses
	// ==================================================================

	public function test_render_skips_for_non_admin(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$user = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	public function test_render_shows_only_role_presets_for_admin(): void {
		// #739: admins no longer get FFC caps automatically, so the panel now
		// renders the role-preset chips (to assign ffc_administrator) — but
		// NOT the per-cap checkbox groups, which are noise for a full admin.
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );

		$user = new \WP_User( 1 );
		$user->roles = array( 'administrator' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'FFC Permissions', $output );
		$this->assertStringContainsString( 'ffc-cap-roles', $output );
		$this->assertStringNotContainsString( 'ffc-cap-group', $output );
		// No per-capability fields, so no marker: the save leaves them alone.
		$this->assertStringNotContainsString( 'ffc_cap_fields_rendered', $output );
	}

	public function test_render_offers_only_aggregator_chip_for_wp_admin(): void {
		// #739: a WordPress administrator can only be assigned ffc_administrator.
		// The UI must offer that chip (enabled) and omit the granular FFC roles
		// the admin doesn't hold — clicking them would only ever 409.
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_roles' )->justReturn( self::admin_aware_roles_stub() );

		$user        = new \WP_User( 1 );
		$user->roles = array( 'administrator' ); // WP admin, holds no FFC preset.

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		// The aggregator chip is offered and NOT disabled.
		$this->assertStringContainsString( 'data-ffc-role="ffc_administrator"', $output );
		$this->assertDoesNotMatchRegularExpression(
			'/data-ffc-role="ffc_administrator"[^>]*\sdisabled/',
			$output
		);
		// The granular role the admin does not hold is omitted entirely.
		$this->assertStringNotContainsString( 'data-ffc-role="ffc_recruitment_manager"', $output );
	}

	public function test_render_shows_held_granular_role_disabled_for_wp_admin(): void {
		// A WP admin who legacy-holds a granular FFC role: the chip stays visible
		// (so its state shows) but renders disabled — the server refuses to
		// toggle it (#739), so it must not be a live control.
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_roles' )->justReturn( self::admin_aware_roles_stub() );

		$user        = new \WP_User( 1 );
		$user->roles = array( 'administrator', 'ffc_recruitment_manager' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression(
			'/data-ffc-role="ffc_recruitment_manager"[^>]*\sdisabled/',
			$output
		);
		$this->assertStringContainsString( 'is-disabled', $output );
	}

	/**
	 * wp_roles() stand-in that includes the ffc_administrator aggregator, so the
	 * WP-admin-target rendering path (only ffc_administrator assignable) can be
	 * exercised. Distinct from the setUp() stub, which omits it.
	 *
	 * @return object
	 */
	private static function admin_aware_roles_stub(): object {
		return new class() {
			/** @var array<string,array<string,mixed>> */
			public $roles = array(
				'ffc_administrator'       => array(
					'capabilities' => array(
						'read'                      => true,
						'ffc_view_own_certificates' => true,
						'ffc_manage_recruitment'    => true,
					),
				),
				'ffc_recruitment_manager' => array(
					'capabilities' => array(
						'read'                   => true,
						'ffc_manage_recruitment' => true,
					),
				),
			);
			public function get_names() {
				return array(
					'ffc_administrator'       => 'FFC Administrator',
					'ffc_recruitment_manager' => 'FFC Recruitment - Manager',
				);
			}
		};
	}

	public function test_render_skips_for_non_ffc_users(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );

		// No ffc_end_user role and no FFC capabilities: the real
		// CapabilityManager reads the user and finds neither access kind.
		$user = new \WP_User( 10 );
		$user->roles = array( 'subscriber' );
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => 10 === $id ? $user : false );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	// ==================================================================
	// render_capability_fields() — HTML output
	// ==================================================================

	public function test_render_outputs_capability_checkboxes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );

		$user = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		// Heading + panel wrapper.
		$this->assertStringContainsString( 'FFC Permissions', $output );
		$this->assertStringContainsString( 'ffc-cap-panel', $output );

		// Checkbox inputs across the user-level groups…
		$this->assertStringContainsString( 'ffc_cap_ffc_view_own_certificates', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_download_own_certificates', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_book_own_appointments', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_view_own_appointments', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_manage_reregistration', $output );

		// …and the admin-level caps that the old flat form never rendered
		// (proves the full 26-cap catalog is now shown, fixing the silent
		// remove_cap() on save).
		$this->assertStringContainsString( 'ffc_cap_ffc_manage_recruitment', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_view_recruitment_pii', $output );
		$this->assertStringContainsString( 'ffc_cap_ffc_manage_settings', $output );

		// New affordances: slug chips, origin badges, search box, presets.
		$this->assertStringContainsString( 'ffc-cap-slug', $output );
		$this->assertStringContainsString( 'ffc-cap-origin', $output );
		$this->assertStringContainsString( 'ffc-cap-search', $output );
		$this->assertStringContainsString( 'data-ffc-preset="all"', $output );
		$this->assertStringContainsString( 'data-ffc-preset="none"', $output );

		// Read-only context summary (role + audiences).
		$this->assertStringContainsString( 'ffc-cap-context', $output );
		$this->assertStringContainsString( 'ffc_end_user', $output );
		$this->assertStringContainsString( 'page=ffc-scheduling-audiences', $output );

		// Nonce field, and the marker that lets the save clear unticked boxes.
		$this->assertStringContainsString( 'ffc_capabilities_nonce', $output );
		$this->assertStringContainsString( 'name="ffc_cap_fields_rendered" value="1"', $output );
	}

	public function test_render_outputs_audience_membership_transfer_list(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		// The transfer list counts members whose account still exists.
		Functions\when( 'get_users' )->alias( static fn( array $args ): array => $args['include'] );
		// What the picker's template and the reader's query need.
		Functions\when( 'esc_html_e' )->alias( static fn( $s ) => print $s );
		Functions\when( 'esc_attr_e' )->alias( static fn( $s ) => print $s );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'user_can' )->justReturn( false );

		$this->audiences = array(
			(object) array(
				'id'    => 3,
				'name'  => 'Teachers',
				'color' => '#ff0000',
			),
			(object) array(
				'id'    => 7,
				'name'  => 'Staff',
				'color' => '',
			),
		);
		// The user is a member of audience 7 only.
		$this->memberships = array( 5 => array( 7 ) );

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		// The membership is the shared transfer list, without the cascade
		// (#3118): a membership in a parent is not one in its children.
		$this->assertStringContainsString( 'class="ffc-transfer-list"', $output );
		$this->assertStringContainsString( 'data-field-name="ffc_audience[]"', $output );
		$this->assertStringContainsString( 'data-cascade="0"', $output );
		$this->assertStringNotContainsString( 'data-required', $output );
		$this->assertStringContainsString( 'Teachers', $output );
		$this->assertStringContainsString( 'data-selected="[7]"', $output );

		// The current membership posts as it is before the script runs, so a
		// save without it keeps 7 and does not add 3.
		$this->assertStringContainsString( '<input type="hidden" name="ffc_audience[]" value="7">', $output );
		$this->assertStringNotContainsString( 'name="ffc_audience[]" value="3"', $output );
		$this->assertStringNotContainsString( 'type="checkbox" name="ffc_audience[]"', $output );
	}

	// ==================================================================
	// render_capability_fields() — role preset chips (#Frente A)
	// ==================================================================

	public function test_render_outputs_role_preset_chips_and_locks_role_caps(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		// FFC roles render as assignable chips; ffc_end_user is currently assigned.
		$this->assertStringContainsString( 'data-ffc-role="ffc_end_user"', $output );
		$this->assertStringContainsString( 'data-ffc-role="ffc_recruitment_manager"', $output );
		$this->assertMatchesRegularExpression( '/data-ffc-role="ffc_end_user"[^>]*aria-pressed="true"/', $output );

		// administrator (manage_options) and subscriber (no FFC cap) are excluded.
		$this->assertStringNotContainsString( 'data-ffc-role="administrator"', $output );
		$this->assertStringNotContainsString( 'data-ffc-role="subscriber"', $output );

		// Caps the ffc_end_user role grants lock as "Role" (byrole toggle + badge).
		$this->assertStringContainsString( 'ffc-cap-toggle--byrole', $output );
		$this->assertStringContainsString( 'ffc-cap-origin--role', $output );

		// A locked row names the role that locks it; an open row keeps the
		// line hidden (#2340).
		$this->assertMatchesRegularExpression( '/data-ffc-cap-slug="ffc_view_own_certificates".*?<span class="ffc-cap-why" data-ffc-why>From the role [^<]+\. To remove it/s', $output );
		$this->assertMatchesRegularExpression( '/data-ffc-cap-slug="ffc_view_recruitment_pii".*?<span class="ffc-cap-why" data-ffc-why hidden><\/span>/s', $output );
		// What saves when.
		$this->assertStringContainsString( 'ffc-cap-save-note', $output );
		$this->assertStringContainsString( 'save with Update Profile', $output );
		// Every switch has a name, the copy control is an icon-only family
		// button, and Grant all / Revoke all are family buttons.
		$this->assertMatchesRegularExpression( '/name="ffc_cap_ffc_view_recruitment_pii"[^>]*aria-label="[^"]+"|aria-label="[^"]+"[^>]*name="ffc_cap_ffc_view_recruitment_pii"/', $output );
		$this->assertMatchesRegularExpression( '/<button[^>]*class="[^"]*ffc-btn-icon[^"]*ffc-icon-copy[^"]*ffc-cap-copy"[^>]*aria-label="Copy ffc_view_recruitment_pii"/', $output );
		$this->assertMatchesRegularExpression( '/<button[^>]*class="[^"]*ffc-btn[^"]*"[^>]*data-ffc-preset="all"/', $output );
		$this->assertStringNotContainsString( '⧉', $output );
		// A personal-data capability asks before Grant all.
		$this->assertMatchesRegularExpression( '/data-ffc-cap-slug="ffc_view_recruitment_pii"[^>]*data-ffc-confirm="1"/', $output );
	}

	public function test_the_panel_shows_for_a_module_role_without_per_user_grants(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );

		$user        = new \WP_User( 6 );
		$user->roles = array( 'ffc_recruitment_manager' );
		$user->caps  = array( 'ffc_recruitment_manager' => true );

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'ffc_cap_fields_rendered', $output, 'A module role used to hide the panel (#2340).' );
	}

	public function test_granted_by_text_names_every_role(): void {
		$this->assertSame( '', AdminUserCapabilities::granted_by_text( array() ) );
		$this->assertSame(
			'From the role A, B. To remove it, change the role or edit the role itself.',
			AdminUserCapabilities::granted_by_text( array( 'A', 'B' ) )
		);
	}

	// ==================================================================
	// ajax_toggle_user_role() — role assignment (#Frente A)
	// ==================================================================

	/**
	 * Invoke the AJAX handler, capturing the wp_send_json_* payload. The
	 * stubs throw so execution halts exactly where the real wp_die would.
	 *
	 * @return array<string, mixed>
	 */
	private function run_ajax_role(): array {
		$captured = array();
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) use ( &$captured ) {
				$captured = array( 'ok' => true, 'data' => $data );
				throw new \Exception( 'ffc_json_halt' );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null, $code = null ) use ( &$captured ) {
				$captured = array( 'ok' => false, 'data' => $data, 'code' => $code );
				throw new \Exception( 'ffc_json_halt' );
			}
		);
		try {
			AdminUserCapabilities::ajax_toggle_user_role();
		} catch ( \Exception $e ) {
			if ( 'ffc_json_halt' !== $e->getMessage() ) {
				throw $e;
			}
		}
		return $captured;
	}

	public function test_ajax_assigns_a_preset_role(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_recruitment_manager';
		$_POST['assign']  = '1';

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$res = $this->run_ajax_role();

		$this->assertTrue( $res['ok'] );
		$this->assertContains( 'ffc_recruitment_manager', $user->roles );
		$this->assertContains( 'ffc_end_user', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_removes_a_preset_role(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_end_user';
		$_POST['assign']  = '0';

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user', 'ffc_recruitment_manager' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$res = $this->run_ajax_role();

		$this->assertTrue( $res['ok'] );
		$this->assertNotContains( 'ffc_end_user', $user->roles );
		$this->assertContains( 'ffc_recruitment_manager', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_rejects_non_preset_role(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'editor';
		$_POST['assign']  = '1';

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$res = $this->run_ajax_role();

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'role_not_assignable', $res['data']['message'] );
		$this->assertNotContains( 'editor', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_refuses_to_edit_admin_target(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_end_user';
		$_POST['assign']  = '0';

		Functions\when( 'user_can' )->justReturn( true ); // target is an administrator
		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$res = $this->run_ajax_role();

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'cannot_edit_admin', $res['data']['message'] );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_allows_ffc_administrator_on_admin_target(): void {
		// #739: the aggregator role must be assignable to a WP administrator
		// (partial FFC roles on an admin are still refused above).
		$roles_obj = new class() {
			/** @var array<string, array<string, mixed>> */
			public $roles = array(
				'ffc_administrator' => array(
					'capabilities' => array( 'ffc_manage_certificates' => true ),
				),
			);
			/** @return array<string, string> */
			public function get_names(): array {
				return array( 'ffc_administrator' => 'FFC Administrator' );
			}
		};
		Functions\when( 'wp_roles' )->justReturn( $roles_obj );

		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_administrator';
		$_POST['assign']  = '1';

		Functions\when( 'user_can' )->justReturn( true ); // target is an administrator
		$user        = new \WP_User( 5 );
		$user->roles = array( 'administrator' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$res = $this->run_ajax_role();

		$this->assertTrue( $res['ok'] );
		$this->assertContains( 'ffc_administrator', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_requires_manage_options(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_end_user';
		$_POST['assign']  = '1';

		Functions\when( 'current_user_can' )->justReturn( false );

		$res = $this->run_ajax_role();

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'forbidden', $res['data']['message'] );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	// ==================================================================
	// save_capability_fields() — guard clauses
	// ==================================================================

	public function test_save_aborts_without_nonce(): void {
		// No $_POST nonce set
		unset( $_POST['ffc_capabilities_nonce'] );

		Functions\when( 'wp_verify_nonce' )->justReturn( false );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		// Should return early — user caps should not change
		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertEmpty( $user->caps );
	}

	public function test_save_aborts_without_permission(): void {
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertEmpty( $user->caps );
	}

	// ==================================================================
	// save_capability_fields() — grant / remove
	// ==================================================================

	public function test_save_grants_capabilities(): void {
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		$_POST['ffc_cap_ffc_view_own_certificates'] = '1';
		$_POST['ffc_cap_ffc_book_own_appointments'] = '1';

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		// Granted capabilities should be true
		$this->assertTrue( $user->caps['ffc_view_own_certificates'] );
		$this->assertTrue( $user->caps['ffc_book_own_appointments'] );

		// Non-granted capabilities should have been removed (not present)
		$this->assertArrayNotHasKey( 'download_own_certificates', $user->caps );
		$this->assertArrayNotHasKey( 'ffc_view_own_appointments', $user->caps );

		// Clean up
		unset( $_POST['ffc_cap_ffc_view_own_certificates'], $_POST['ffc_cap_ffc_book_own_appointments'] );
	}

	public function test_save_removes_capabilities(): void {
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		// No ffc_cap_* fields set — all capabilities should be removed

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$user = new \WP_User( 5 );
		// Pre-grant some capabilities
		$user->add_cap( 'ffc_view_own_certificates', true );
		$user->add_cap( 'ffc_book_own_appointments', true );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		// All capabilities should have been removed
		$this->assertArrayNotHasKey( 'ffc_view_own_certificates', $user->caps );
		$this->assertArrayNotHasKey( 'ffc_book_own_appointments', $user->caps );
	}

	public function test_save_without_the_fields_marker_keeps_every_grant(): void {
		// A WordPress administrator's profile draws the role presets alone:
		// the boxes it never drew must not read as unticked.
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$user = new \WP_User( 5 );
		$user->add_cap( 'ffc_view_own_certificates', true );
		$user->add_cap( 'ffc_book_own_appointments', true );
		Functions\when( 'get_userdata' )->justReturn( $user );
		$this->memberships = array( 5 => array( 7 ) );

		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertArrayHasKey( 'ffc_view_own_certificates', $user->caps );
		$this->assertArrayHasKey( 'ffc_book_own_appointments', $user->caps );
		$this->assertSame( array(), $this->member_deletes );
	}

	public function test_ajax_refuses_a_target_the_editor_may_not_promote(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_recruitment_manager';
		$_POST['assign']  = '1';

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );
		Functions\when( 'get_userdata' )->justReturn( $user );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'promote_user' !== $cap;
			}
		);

		$res = $this->run_ajax_role();

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 403, $res['code'] );
		$this->assertSame( 'cannot_edit_user', $res['data']['message'] );
		$this->assertNotContains( 'ffc_recruitment_manager', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	public function test_ajax_refuses_a_target_from_another_site_of_the_network(): void {
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_recruitment_manager';
		$_POST['assign']  = '1';

		$user        = new \WP_User( 5 );
		$user->roles = array( 'ffc_end_user' );
		Functions\when( 'get_userdata' )->justReturn( $user );
		Functions\when( 'is_user_member_of_blog' )->justReturn( false );

		$captured = array();
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) use ( &$captured ) {
				$captured = array( 'ok' => true, 'data' => $data );
				throw new \Exception( 'ffc_json_halt' );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null, $code = null ) use ( &$captured ) {
				$captured = array( 'ok' => false, 'data' => $data, 'code' => $code );
				throw new \Exception( 'ffc_json_halt' );
			}
		);
		try {
			AdminUserCapabilities::ajax_toggle_user_role();
		} catch ( \Exception $e ) {
			$this->assertSame( 'ffc_json_halt', $e->getMessage() );
		}

		$this->assertFalse( $captured['ok'] );
		$this->assertSame( 403, $captured['code'] );
		$this->assertSame( 'user_not_on_site', $captured['data']['message'] );
		$this->assertNotContains( 'ffc_recruitment_manager', $user->roles );

		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );
	}

	// ==================================================================
	// save_capability_fields() — audience membership sync
	// ==================================================================

	public function test_save_adds_audience_membership(): void {
		// The membership change is audited by default (#2340); its entry is
		// asserted by test_an_audience_change_writes_a_permissions_entry.
		\FreeFormCertificate\Core\ActivityLog::disable_logging();
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		$_POST['ffc_audience']           = array( '3', '7' );

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->audiences = array(
			(object) array( 'id' => 3, 'name' => 'Teachers' ),
			(object) array( 'id' => 7, 'name' => 'Staff' ),
		);
		// Already a member of 7 → only 3 should be added, nothing removed.
		$this->memberships = array( 5 => array( 7 ) );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertSame(
			array( array( 'audience_id' => 3, 'user_id' => 5 ) ),
			$this->member_inserts
		);
		$this->assertSame( array(), $this->member_deletes );
	}

	public function test_save_removes_audience_membership_when_unchecked(): void {
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		// No ffc_audience key → every box unchecked → drop current memberships.

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->audiences   = array( (object) array( 'id' => 7, 'name' => 'Staff' ) );
		$this->memberships = array( 5 => array( 7 ) );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertSame(
			array( array( 'audience_id' => 7, 'user_id' => 5 ) ),
			$this->member_deletes
		);
		$this->assertSame( array(), $this->member_inserts );
	}

	public function test_save_does_not_touch_audiences_when_none_active(): void {
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		// No active audiences → the checklist never rendered → sync must be a
		// no-op so an unrelated save can't wipe memberships.
		// The user still holds a stored membership the sync must not drop.
		$this->audiences   = array();
		$this->memberships = array( 5 => array( 7 ) );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );

		$this->assertSame( array(), $this->member_inserts );
		$this->assertSame( array(), $this->member_deletes );
	}

	// ==================================================================
	// save_capability_fields() — Debug logging
	// ==================================================================

	public function test_save_reaches_debug_log_path(): void {
		// The real Debug class runs: verify the save completes without error
		// when it is present (class_exists returns true naturally since the
		// autoloader loaded it).
		$_POST['ffc_capabilities_nonce'] = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		$_POST['ffc_cap_ffc_view_own_certificates'] = '1';

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );

		$user = new \WP_User( 5 );
		Functions\when( 'get_userdata' )->justReturn( $user );

		// The save method will call Debug::log_user_manager() since
		// the class exists.  The real Debug class calls get_option (stubbed
		// in setUp) and should not throw.
		AdminUserCapabilities::save_capability_fields( 5 );

		// If we reached here without error, the debug log path was executed.
		$this->assertTrue( $user->caps['ffc_view_own_certificates'] );

		// Clean up
		unset( $_POST['ffc_cap_ffc_view_own_certificates'] );
	}

	// ==================================================================
	// snapshot_ffc_roles() / restore_ffc_roles() — survive the native save
	// ==================================================================

	public function test_snapshot_then_restore_readds_role_core_collapsed(): void {
		// The user carries an FFC role (added earlier via the AJAX chip) on top
		// of a plain WordPress role.
		$user        = new \WP_User( 5 );
		$user->roles = array( 'subscriber', 'ffc_recruitment_manager' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		// 1) Snapshot before core processes the profile form.
		AdminUserCapabilities::snapshot_ffc_roles( 5 );

		// 2) Core's single-role dropdown collapses the user to one role.
		$user->set_role( 'subscriber' );
		$this->assertSame( array( 'subscriber' ), $user->roles );

		// 3) Restoring re-adds the dropped FFC role, keeping the primary one.
		AdminUserCapabilities::restore_ffc_roles( 5 );
		$this->assertContains( 'ffc_recruitment_manager', $user->roles );
		$this->assertContains( 'subscriber', $user->roles );
	}

	public function test_restore_is_noop_without_a_snapshot(): void {
		$user        = new \WP_User( 7 );
		$user->roles = array( 'subscriber' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::restore_ffc_roles( 7 );

		$this->assertSame( array( 'subscriber' ), $user->roles );
	}

	public function test_snapshot_with_no_ffc_roles_restores_nothing(): void {
		$user        = new \WP_User( 8 );
		$user->roles = array( 'subscriber' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::snapshot_ffc_roles( 8 );
		AdminUserCapabilities::restore_ffc_roles( 8 );

		$this->assertSame( array( 'subscriber' ), $user->roles );
	}

	public function test_snapshot_ignores_a_missing_user(): void {
		Functions\when( 'get_userdata' )->justReturn( false );

		AdminUserCapabilities::snapshot_ffc_roles( 999 );
		AdminUserCapabilities::restore_ffc_roles( 999 );

		// "No snapshot recorded" was the claim; read the store and check it.
		// A snapshot for a user that does not exist would later re-grant roles
		// from stale data.
		$store = new \ReflectionProperty( AdminUserCapabilities::class, 'ffc_role_snapshot' );
		$store->setAccessible( true );
		$this->assertArrayNotHasKey( 999, (array) $store->getValue() );
	}

	// ==================================================================
	// The demotion prompt (#2340): Keep / Remove FFC roles on a role change
	// ==================================================================

	/**
	 * Run a profile save of user 5 through the snapshot, core's collapse and
	 * the restore.
	 *
	 * @param string $choice     Posted choice ('' for none).
	 * @param string $new_role   Role posted by the WordPress select.
	 * @param bool   $may_promote Whether the editor may promote the user.
	 * @return \WP_User
	 */
	private function save_with_choice( string $choice, string $new_role, bool $may_promote = true ): \WP_User {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( $may_promote ) {
				return 'promote_user' === $cap ? $may_promote : true;
			}
		);
		$user        = new \WP_User( 5 );
		$user->roles = array( 'subscriber', 'ffc_recruitment_manager' );
		Functions\when( 'get_userdata' )->justReturn( $user );
		if ( '' !== $choice ) {
			$_POST[ AdminUserCapabilities::DEMOTION_FIELD ] = $choice;
		}
		$_POST['role'] = $new_role;

		AdminUserCapabilities::snapshot_ffc_roles( 5 );
		$user->set_role( $new_role );
		AdminUserCapabilities::restore_ffc_roles( 5 );

		unset( $_POST[ AdminUserCapabilities::DEMOTION_FIELD ], $_POST['role'] );
		return $user;
	}

	public function test_remove_with_a_role_change_leaves_the_ffc_roles_off(): void {
		$user = $this->save_with_choice( 'remove', 'editor' );

		$this->assertSame( array( 'editor' ), $user->roles );
	}

	public function test_keep_with_a_role_change_restores_the_ffc_roles(): void {
		$user = $this->save_with_choice( 'keep', 'editor' );

		$this->assertContains( 'ffc_recruitment_manager', $user->roles );
		$this->assertContains( 'editor', $user->roles );
	}

	public function test_remove_without_a_role_change_removes_nothing(): void {
		$user = $this->save_with_choice( 'remove', 'subscriber' );

		$this->assertContains( 'ffc_recruitment_manager', $user->roles );
	}

	public function test_remove_needs_the_right_to_promote_the_account(): void {
		$user = $this->save_with_choice( 'remove', 'editor', false );

		$this->assertContains( 'ffc_recruitment_manager', $user->roles );
	}

	public function test_the_prompt_lists_the_ffc_roles_and_defaults_to_keep(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( false );
		$user               = new \WP_User( 5 );
		$user->roles        = array( 'subscriber', 'ffc_recruitment_manager' );
		$user->display_name = 'Ana Souza';

		ob_start();
		AdminUserCapabilities::render_capability_fields( $user );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<div class="ffc-demote-prompt" hidden>', $output );
		$this->assertStringContainsString( 'Ana Souza also holds FFC roles:', $output );
		$this->assertStringContainsString( '<span class="ffc-cap-chip">FFC Recruitment - Manager</span>', $output );
		$this->assertMatchesRegularExpression( '/name="ffc_demote_ffc_roles" value="keep" checked/', $output );
		$this->assertStringContainsString( 'name="ffc_demote_ffc_roles" value="remove"', $output );
	}

	public function test_no_prompt_without_an_ffc_role_or_the_right_to_promote(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$plain        = new \WP_User( 6 );
		$plain->roles = array( 'subscriber', 'ffc_end_user' );
		Functions\when( 'current_user_can' )->justReturn( true );
		ob_start();
		AdminUserCapabilities::render_capability_fields( $plain );
		$this->assertStringNotContainsString( 'ffc-demote-prompt', (string) ob_get_clean(), 'FFC End User is not a role the prompt removes.' );

		$staff        = new \WP_User( 5 );
		$staff->roles = array( 'subscriber', 'ffc_recruitment_manager' );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'promote_user' !== $cap );
		ob_start();
		AdminUserCapabilities::render_capability_fields( $staff );
		$this->assertStringNotContainsString( 'ffc-demote-prompt', (string) ob_get_clean() );
	}

	// ==================================================================
	// Permissions entries in the activity log (#2340)
	// ==================================================================

	/**
	 * Turn the activity log on over the real buffer.
	 */
	private function log_on(): void {
		ActivityLogBuffer::reset();
		ActivityLogBuffer::stub_functions();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default
		);
	}

	public function test_a_role_chip_writes_a_permissions_entry(): void {
		$this->log_on();
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_recruitment_manager';
		$_POST['assign']  = '1';
		$user             = new \WP_User( 5 );
		$user->roles      = array( 'ffc_end_user' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$this->run_ajax_role();
		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );

		$this->assertSame(
			array(
				array(
					'action'  => 'user_role_changed',
					'level'   => 'warning',
					'context' => array(
						'target_user_id' => 5,
						'role'           => 'ffc_recruitment_manager',
						'assigned'       => 1,
					),
				),
			),
			ActivityLogBuffer::contexts()
		);
		ActivityLogBuffer::reset();
	}

	public function test_a_profile_save_logs_only_what_changed(): void {
		$this->log_on();
		$_POST['ffc_capabilities_nonce']            = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered']           = '1';
		$_POST['ffc_cap_ffc_view_own_certificates'] = '1';
		$_POST['ffc_cap_ffc_book_own_appointments'] = '1';
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$user = new \WP_User( 5 );
		$user->add_cap( 'ffc_view_own_certificates', true );
		$user->add_cap( 'ffc_view_own_appointments', true );
		Functions\when( 'get_userdata' )->justReturn( $user );

		AdminUserCapabilities::save_capability_fields( 5 );
		unset( $_POST['ffc_cap_ffc_view_own_certificates'], $_POST['ffc_cap_ffc_book_own_appointments'] );

		$entries = array_values(
			array_filter( ActivityLogBuffer::contexts(), static fn( $e ) => 'user_capabilities_changed' === $e['action'] )
		);
		$this->assertCount( 1, $entries );
		$this->assertSame(
			array(
				'target_user_id' => 5,
				'granted'        => array( 'ffc_book_own_appointments' ),
				'revoked'        => array( 'ffc_view_own_appointments' ),
			),
			$entries[0]['context']
		);
		ActivityLogBuffer::reset();
	}

	public function test_an_unchanged_role_writes_no_entry(): void {
		$this->log_on();
		$_POST['user_id'] = '5';
		$_POST['role']    = 'ffc_recruitment_manager';
		$_POST['assign']  = '1';
		$user             = new \WP_User( 5 );
		$user->roles      = array( 'ffc_recruitment_manager' );
		Functions\when( 'get_userdata' )->justReturn( $user );

		$this->run_ajax_role();
		unset( $_POST['user_id'], $_POST['role'], $_POST['assign'] );

		$this->assertSame( array(), ActivityLogBuffer::contexts() );
		ActivityLogBuffer::reset();
	}

	public function test_an_audience_change_writes_a_permissions_entry(): void {
		$this->log_on();
		$_POST['ffc_capabilities_nonce']  = 'valid_nonce';
		$_POST['ffc_cap_fields_rendered'] = '1';
		$_POST['ffc_audience']            = array( '3', '7' );
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->audiences   = array(
			(object) array( 'id' => 3, 'name' => 'Teachers' ),
			(object) array( 'id' => 7, 'name' => 'Staff' ),
		);
		$this->memberships = array( 5 => array( 7 ) );
		Functions\when( 'get_userdata' )->justReturn( new \WP_User( 5 ) );

		AdminUserCapabilities::save_capability_fields( 5 );

		$entries = array_values(
			array_filter( ActivityLogBuffer::contexts(), static fn( $e ) => 'user_audiences_changed' === $e['action'] )
		);
		$this->assertSame(
			array(
				'target_user_id' => 5,
				'added'          => array( 3 ),
				'removed'        => array(),
			),
			$entries[0]['context'] ?? null
		);
		ActivityLogBuffer::reset();
	}
}
