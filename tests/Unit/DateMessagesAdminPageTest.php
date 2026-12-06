<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\EmailTemplates;
use FreeFormCertificate\DateMessages\DateMessagesAdminPage;
use FreeFormCertificate\DateMessages\MessageBuilder;
use FreeFormCertificate\DateMessages\Rule;
use FreeFormCertificate\Integrations\WaitCastPanels;
use FreeFormCertificate\DateMessages\Runner;
use FreeFormCertificate\Migrations\Strategies\BirthDateBackfillMigrationStrategy;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The Date Messages screen's writes (#1538).
 *
 * Every handler ends in a redirect, which the stub turns into an exception so
 * the test can read the outcome the handler left behind.
 *
 * The rule store, the runner, the recipient preview, the audience reader and
 * the backfill count are the real classes: the `$wpdb` double below answers
 * each query by its SQL text and the values bound to it, from the arrays a
 * test sets, records every write, and fails on a query it does not know.
 *
 * @covers \FreeFormCertificate\DateMessages\DateMessagesAdminPage
 */
class DateMessagesAdminPageTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const RULES     = 'wp_ffc_date_message_rules';
	private const RUNS      = 'wp_ffc_date_message_runs';
	private const LOG       = 'wp_ffc_date_message_log';
	private const AUDIENCES = 'wp_ffc_audiences';
	private const MEMBERS   = 'wp_ffc_audience_members';
	private const PROFILES  = 'wp_ffc_user_profiles';

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	/** @var array<string, mixed> `$_GET` before this test. */
	private array $get_backup = array();

	/** @var array<string, mixed> `$_POST` before this test. */
	private array $post_backup = array();

	/** @var list<array<int, mixed>> Every prepare() call, as its argument list. */
	private array $prepared = array();

	/**
	 * Stored rules, by id, as their columns.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rules = array();

	/** @var int Id the next inserted rule receives. */
	private int $next_rule_id = 12;

	/**
	 * Stored runs, by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $runs = array();

	/** @var int Id the next inserted run receives. */
	private int $next_run_id = 44;

	/**
	 * Every write, as array( operation, table, data, where ).
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $writes = array();

	/** @var bool Whether every write fails, as `$wpdb` reports a failed statement. */
	private bool $fail_writes = false;

	/**
	 * Audience rows.
	 *
	 * @var list<object>
	 */
	private array $audiences = array();

	/**
	 * Members by audience id.
	 *
	 * @var array<int, list<int>>
	 */
	private array $members = array();

	/**
	 * The audience rows each user belongs to directly.
	 *
	 * @var array<int, list<object>>
	 */
	private array $user_audiences = array();

	/**
	 * Membership reads made in one test (#2336: one for the whole list).
	 *
	 * @var int
	 */
	private int $membership_reads = 0;

	/**
	 * Stored preferences JSON by user id.
	 *
	 * @var array<int, string>
	 */
	private array $preferences = array();

	/**
	 * Who has a birthday: called with the first `m-d` the query names, the
	 * cursor and the limit; answers rows of user_id / email / name.
	 *
	 * @var callable|null
	 */
	private $due = null;

	/**
	 * The first `m-d` of every birthday query, in order.
	 *
	 * @var list<string>
	 */
	private array $queried_days = array();

	/**
	 * Hooks cleared, as array( hook, args ).
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $cleared = array();

	/**
	 * Options get_option() answers, by name.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Transients get_transient() answers, by key.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Capabilities the current user holds.
	 *
	 * @var array<int, string>
	 */
	private array $caps = array();

	/**
	 * Last outcome written.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $outcome = null;

	/**
	 * Last redirect target.
	 */
	private string $redirect = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// A single site: every account is a member (#2692 restricts a network).
		Functions\when( 'is_multisite' )->justReturn( false );
		// Shared scripts are enqueued through AssetRegistry, which registers
		// them first; false is WordPress's answer for a handle already
		// registered, so nothing is localized twice (#1931).
		Functions\when( 'wp_register_script' )->justReturn( false );
		// The preview rows carry their date in the plugin's format (#2676).
		Functions\when( 'wp_date' )->alias( static fn( string $format, int $ts ): string => gmdate( $format, $ts ) );
		// Manager addresses and upcoming names are masked (#1863).
		Functions\when( 'is_email' )->alias( static fn( $v ) => is_string( $v ) && 1 === substr_count( $v, '@' ) );

		$this->get_backup  = $_GET ?? array();
		$this->post_backup = $_POST ?? array();
		$_POST             = array();
		$_GET              = array();
		$this->caps        = array( 'ffc_manage_date_messages', 'ffc_send_date_messages', 'ffc_delete_date_messages' );
		$this->outcome     = null;

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'wp_kses_post' )->alias( static fn( $v ) => str_replace( '<script>', '', (string) $v ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://example.org/wp-admin/' . $p );
		Functions\when( 'add_query_arg' )->alias( static fn( array $a, string $u ) => $u . '?' . http_build_query( $a ) );
		// The settings, the scheduled-task times, the e-mail overrides and the
		// active plugins: what the real classes read, chosen per test.
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback );
		Functions\when( 'get_site_option' )->alias( static fn( $name, $fallback = false ) => $fallback );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		$this->cleared = array();
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook, $args = array() ) {
				$this->cleared[] = array( $hook, $args );
				return 0;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->outcome = $value;
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( $url ) {
				$this->redirect = (string) $url;
				throw new \RuntimeException( 'redirect' );
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function ( $message ) {
				throw new \DomainException( (string) $message );
			}
		);

		$this->rules          = array();
		$this->next_rule_id   = 12;
		$this->runs           = array();
		$this->next_run_id    = 44;
		$this->writes         = array();
		$this->fail_writes    = false;
		$this->audiences      = array();
		$this->members        = array();
		$this->user_audiences = array();
		$this->membership_reads = 0;
		$this->preferences    = array();
		$this->due            = null;
		$this->queried_days   = array();
		$this->prepared       = array();

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$this->wpdb        = $this->database();
		$GLOBALS['wpdb']   = $this->wpdb;
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$_POST = $this->post_backup;
		$_GET  = $this->get_backup;
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The `$wpdb` double: every statement the real classes run here, answered
	 * from this test's arrays.
	 *
	 * @return Mockery\MockInterface
	 */
	private function database() {
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( ...$args ) {
				$flat             = 2 === count( $args ) && is_array( $args[1] ) ? array_merge( array( $args[0] ), $args[1] ) : $args;
				$this->prepared[] = $flat;
				return 'Q' . ( count( $this->prepared ) - 1 ) . ':' . $flat[0];
			}
		);
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function ( $sql ) {
				$bound = $this->bound( (string) $sql );
				if ( false !== strpos( (string) $sql, 'WHERE id = %d' ) && self::RULES === $bound[0] ) {
					return $this->rules[ (int) $bound[1] ] ?? null;
				}
				if ( false !== strpos( (string) $sql, 'WHERE id = %d' ) && self::RUNS === $bound[0] ) {
					return $this->runs[ (int) $bound[1] ] ?? null;
				}
				if ( false !== strpos( (string) $sql, 'COALESCE(SUM(sent)' ) && self::RUNS === $bound[0] ) {
					// The dashboard totals (#2486): runs since the bound time, tests left out.
					$totals = array( 'sent' => 0, 'failed' => 0, 'failed_runs' => 0 );
					foreach ( $this->runs as $run ) {
						if ( (int) ( $run['started_at'] ?? 0 ) < (int) $bound[1] || $bound[2] === ( $run['trigger_kind'] ?? '' ) ) {
							continue;
						}
						$totals['sent']        += (int) ( $run['sent'] ?? 0 );
						$totals['failed']      += (int) ( $run['failed'] ?? 0 );
						$totals['failed_runs'] += (int) ( $run['failed'] ?? 0 ) > 0 ? 1 : 0;
					}
					return $totals;
				}
				$this->fail( 'Unexpected get_row(): ' . $sql );
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $sql ) {
				return $this->results( (string) $sql );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $sql ) {
				$bound = $this->bound( (string) $sql );
				if ( false !== strpos( (string) $sql, 'SELECT DISTINCT user_id FROM %i WHERE audience_id IN' ) && self::MEMBERS === $bound[0] ) {
					$users = array();
					foreach ( array_slice( $bound, 1 ) as $audience_id ) {
						$users = array_merge( $users, $this->members[ (int) $audience_id ] ?? array() );
					}
					return array_map( 'strval', array_values( array_unique( $users ) ) );
				}
				if ( self::LOG === $bound[0] ) {
					// Nothing was delivered yet.
					return array();
				}
				$this->fail( 'Unexpected get_col(): ' . $sql );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $sql ) {
				$bound = $this->bound( (string) $sql );
				if ( self::RUNS === $bound[0] && false !== strpos( (string) $sql, 'SELECT COUNT(*)' ) ) {
					return '0';
				}
				$this->fail( 'Unexpected get_var(): ' . $sql );
			}
		);
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) {
				$this->writes[] = array( 'insert', $table, $data, null );
				if ( $this->fail_writes ) {
					return false;
				}
				if ( self::RULES === $table ) {
					$id                  = $this->next_rule_id++;
					$this->rules[ $id ]  = array( 'id' => $id ) + $data;
					$this->wpdb->insert_id = $id;
					return 1;
				}
				if ( self::RUNS === $table ) {
					$id                    = $this->next_run_id++;
					$this->runs[ $id ]     = array( 'id' => $id ) + $data;
					$this->wpdb->insert_id = $id;
					return 1;
				}
				$this->fail( 'Unexpected insert() into ' . $table );
			}
		);
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->writes[] = array( 'update', $table, $data, $where );
				if ( $this->fail_writes ) {
					return false;
				}
				if ( self::RULES === $table && isset( $this->rules[ (int) $where['id'] ] ) ) {
					$this->rules[ (int) $where['id'] ] = array_merge( $this->rules[ (int) $where['id'] ], $data );
					return 1;
				}
				$this->fail( 'Unexpected update() of ' . $table );
			}
		);
		$wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where, $format = null ) {
				$this->writes[] = array( 'delete', $table, $where, $format );
				if ( $this->fail_writes ) {
					return false;
				}
				unset( $this->rules[ (int) $where['id'] ] );
				return 1;
			}
		);

		return $wpdb;
	}

	/**
	 * Answer a get_results() call.
	 *
	 * @param string $sql Prepared statement token.
	 * @return array<int, mixed>
	 */
	private function results( string $sql ): array {
		$bound = $this->bound( $sql );

		if ( self::RULES === ( $bound[0] ?? null ) && false !== strpos( $sql, 'ORDER BY name ASC, id ASC' ) ) {
			$rows = array_values( $this->rules );
			usort( $rows, static fn( $a, $b ) => array( $a['name'], $a['id'] ) <=> array( $b['name'], $b['id'] ) );
			return $rows;
		}
		if ( false !== strpos( $sql, 'FROM wp_users u' ) ) {
			// BirthdaySource::due(): meta key, the month-days, the cursor, the limit.
			$days                 = array_slice( $bound, 1, count( $bound ) - 3 );
			$this->queried_days[] = (string) $days[0];
			return null === $this->due ? array() : ( $this->due )( (string) $days[0], (int) $bound[ count( $bound ) - 2 ], (int) end( $bound ) );
		}
		if ( self::PROFILES === ( $bound[0] ?? null ) && false !== strpos( $sql, 'SELECT user_id, preferences' ) ) {
			$rows = array();
			foreach ( array_slice( $bound, 1 ) as $id ) {
				if ( isset( $this->preferences[ (int) $id ] ) ) {
					$rows[] = array(
						'user_id'     => (string) $id,
						'preferences' => $this->preferences[ (int) $id ],
					);
				}
			}
			return $rows;
		}
		if ( self::AUDIENCES === ( $bound[0] ?? null ) && 0 === strpos( substr( $sql, (int) strpos( $sql, ':' ) + 1 ), 'SELECT * FROM %i' ) ) {
			// AudienceReader::get_all(): an optional parent filter, then an optional status.
			$values = array_slice( $bound, 1 );
			$parent = false !== strpos( $sql, 'parent_id = %d' ) ? (int) array_shift( $values ) : null;
			$status = false !== strpos( $sql, 'status = %s' ) ? (string) array_shift( $values ) : null;
			$rows   = array();
			foreach ( $this->audiences as $audience ) {
				if ( false !== strpos( $sql, 'parent_id IS NULL' ) && ! empty( $audience->parent_id ) ) {
					continue;
				}
				if ( null !== $parent && (int) $audience->parent_id !== $parent ) {
					continue;
				}
				if ( null !== $status && $audience->status !== $status ) {
					continue;
				}
				$rows[] = clone $audience;
			}
			return $rows;
		}
		if ( self::MEMBERS === ( $bound[0] ?? null ) && false !== strpos( $sql, 'SELECT user_id, audience_id FROM %i' ) ) {
			// AudienceReader::memberships_among(): the audiences, then the users.
			++$this->membership_reads;
			preg_match( '/audience_id IN \(([^)]*)\)/', $sql, $m );
			$audience_count = substr_count( $m[1], '%d' );
			$audience_ids   = array_slice( $bound, 1, $audience_count );
			$user_ids       = array_map( 'intval', array_slice( $bound, 1 + $audience_count ) );
			$rows           = array();
			foreach ( $audience_ids as $audience_id ) {
				foreach ( $this->members[ (int) $audience_id ] ?? array() as $user_id ) {
					if ( in_array( (int) $user_id, $user_ids, true ) ) {
						$rows[] = array(
							'user_id'     => (string) $user_id,
							'audience_id' => (string) $audience_id,
						);
					}
				}
			}
			return $rows;
		}
		if ( self::AUDIENCES === ( $bound[0] ?? null ) && false !== strpos( $sql, 'SELECT a.* FROM %i a' ) ) {
			return $this->user_audiences[ (int) $bound[2] ] ?? array();
		}
		if ( self::RUNS === ( $bound[0] ?? null ) && false !== strpos( $sql, 'ORDER BY id DESC' ) ) {
			// The history page asks for a page of runs; the dashboard (#2486)
			// asks for its latest ones and is answered from the stored runs.
			return false !== strpos( $sql, 'trigger_kind <> %s' ) ? array_reverse( array_values( $this->runs ) ) : array();
		}
		$this->fail( 'Unexpected get_results(): ' . $sql . ' with ' . var_export( $bound, true ) );
	}

	/**
	 * The values bound to a prepared statement token.
	 *
	 * @param string $sql Token prepare() returned.
	 * @return array<int, mixed>
	 */
	private function bound( string $sql ): array {
		if ( 1 !== preg_match( '/^Q(\d+):/', $sql, $m ) ) {
			$this->fail( 'A statement that was not prepared: ' . $sql );
		}
		return array_slice( $this->prepared[ (int) $m[1] ], 1 );
	}

	/**
	 * The writes made to one table.
	 *
	 * @param string $table Table.
	 * @return list<array<int, mixed>>
	 */
	private function writes_to( string $table ): array {
		return array_values( array_filter( $this->writes, static fn( array $w ): bool => $table === $w[1] ) );
	}

	/**
	 * Put a rule in the store, as RuleWriter would have written it.
	 *
	 * @param Rule $rule The rule; its id is the row's.
	 * @return void
	 */
	private function store_rule( Rule $rule ): void {
		$this->rules[ $rule->id ] = array( 'id' => $rule->id ) + $rule->to_columns();
	}

	/**
	 * An audience row.
	 *
	 * @param int      $id     Id.
	 * @param string   $name   Name.
	 * @param int|null $parent Parent id.
	 * @return object
	 */
	private static function audience( int $id, string $name, ?int $parent = null ): object {
		return (object) array(
			'id'        => (string) $id,
			'name'      => $name,
			'parent_id' => null === $parent ? null : (string) $parent,
			'status'    => 'active',
		);
	}

	/**
	 * Run a handler to its redirect.
	 *
	 * @param string $method Handler.
	 */
	private function call( string $method ): void {
		try {
			( new DateMessagesAdminPage() )->$method();
			$this->fail( 'The handler did not redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	/**
	 * @param array<string, mixed> $over Overrides.
	 */
	private function rule( array $over = array() ): Rule {
		$rule = Rule::from_array(
			array_merge(
				array(
					'id'      => 3,
					'name'    => 'Birthday',
					'subject' => 'Hi',
					'body'    => '<p>Hi</p>',
				),
				$over
			)
		);
		$this->assertInstanceOf( Rule::class, $rule );
		return $rule;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function posted(): array {
		return array(
			'id'           => '0',
			'name'         => 'Week before',
			'source'       => 'birthday',
			'offset_days'  => '-7',
			'audience_ids' => array( '4', '6' ),
			'subject'      => 'Soon',
			'body'         => '<p>Body</p><script>',
			'send_to_user' => '1',
			'is_active'    => '1',
		);
	}

	public function test_every_write_refuses_an_operator_without_the_manage_capability(): void {
		$this->caps = array( 'ffc_view_date_messages' );

		foreach ( array( 'handle_save', 'handle_delete', 'handle_duplicate', 'handle_send_now' ) as $handler ) {
			try {
				( new DateMessagesAdminPage() )->$handler();
				$this->fail( "{$handler} did not refuse." );
			} catch ( \DomainException $e ) {
				$this->assertSame( 'You do not have permission to do this.', $e->getMessage(), $handler );
			}
		}
		$this->assertSame( array(), $this->writes, 'Nothing reached the rule store.' );
	}

	public function test_view_and_manage_each_open_the_screen_and_only_manage_writes(): void {
		$this->caps = array( 'ffc_view_date_messages' );
		$this->assertTrue( DateMessagesAdminPage::can_view() );
		$this->assertFalse( DateMessagesAdminPage::can_manage() );

		$this->caps = array( 'ffc_manage_date_messages' );
		$this->assertTrue( DateMessagesAdminPage::can_view(), 'A manage grant needs no view grant beside it.' );
		$this->assertFalse( DateMessagesAdminPage::can_view_pii() );

		$this->caps = array();
		$this->assertFalse( DateMessagesAdminPage::can_view() );
	}

	public function test_the_menu_names_the_capability_the_user_holds(): void {
		$registered = array();
		Functions\when( 'add_menu_page' )->alias(
			static function ( ...$args ) use ( &$registered ) {
				$registered[] = array( $args[2], $args[3], $args[6] );
				return 'hook';
			}
		);

		$submenus = array();
		Functions\when( 'add_submenu_page' )->alias(
			static function ( ...$args ) use ( &$submenus ) {
				$submenus[] = array( $args[3], $args[4] );
				return 'hook';
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );

		$this->caps = array( 'ffc_manage_date_messages' );
		( new DateMessagesAdminPage() )->register_menu();
		$this->caps = array( 'ffc_view_date_messages' );
		( new DateMessagesAdminPage() )->register_menu();

		$this->assertSame(
			array(
				array( 'ffc_manage_date_messages', 'ffc-date-messages', 26.5 ),
				array( 'ffc_view_date_messages', 'ffc-date-messages', 26.5 ),
			),
			$registered,
			'A top-level menu in the FFC block.'
		);
		// The dashboard on the bare slug, then a page per section (#2486);
		// Upcoming dates names people and needs the PII capability.
		$this->assertSame(
			array(
				array( 'ffc_view_date_messages', 'ffc-date-messages' ),
				array( 'ffc_view_date_messages', 'ffc-date-messages&tab=rules' ),
				array( 'ffc_view_date_messages', 'ffc-date-messages&tab=send' ),
				array( 'ffc_view_date_messages', 'ffc-date-messages&tab=history' ),
				array( 'ffc_view_date_messages', 'ffc-date-messages&tab=settings' ),
			),
			array_slice( $submenus, 5 )
		);
	}

	public function test_the_dashboard_sums_the_last_runs_and_flags_failures(): void {
		$this->caps = array( 'ffc_view_date_messages', 'ffc_manage_date_messages' );
		$this->store_rule( $this->rule() );
		$this->runs[1] = array( 'id' => 1, 'rule_id' => 1, 'trigger_kind' => 'cron', 'started_at' => time() - 3600, 'sent' => 9, 'failed' => 0 );
		$this->runs[2] = array( 'id' => 2, 'rule_id' => 1, 'trigger_kind' => 'cron', 'started_at' => time() - 1800, 'sent' => 4, 'failed' => 2 );
		$this->runs[3] = array( 'id' => 3, 'rule_id' => 1, 'trigger_kind' => 'cron', 'started_at' => time() - 40 * DAY_IN_SECONDS, 'sent' => 50, 'failed' => 7 );

		$html = $this->render_screen( array() );

		$this->assertMatchesRegularExpression( '#ffc-stat-card__value">13</span><span class="ffc-stat-card__label">E-mails sent in the last 30 days#', $html, 'runs older than the window are left out' );
		$this->assertMatchesRegularExpression( '#ffc-icon-badge-danger ffc-icon-warning" aria-hidden="true"></span><span class="ffc-stat-card__value">2</span>#', $html, 'failures wear the danger tone' );
		$this->assertStringContainsString( '<span>Runs with failures in the last 30 days</span><span>1</span>', $html );
		$this->assertStringContainsString( '4 sent, 2 failed', $html, 'the latest runs say what failed' );
		$this->assertStringContainsString( 'Add rule', $html, 'a manager can add a rule from the dashboard' );
	}

	public function test_the_submenu_lights_the_open_section(): void {
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		$_GET = array( 'page' => 'ffc-date-messages' );
		$this->assertSame( 'ffc-date-messages', DateMessagesAdminPage::highlight_section( 'x' ), 'the dashboard' );
		$_GET = array(
			'page' => 'ffc-date-messages',
			'tab'  => 'history',
		);
		$this->assertSame( 'ffc-date-messages&tab=history', DateMessagesAdminPage::highlight_section( 'x' ) );
		$_GET = array(
			'page' => 'ffc-date-messages',
			'rule' => '4',
		);
		$this->assertSame( 'ffc-date-messages&tab=rules', DateMessagesAdminPage::highlight_section( 'x' ), 'the rule editor belongs to Rules' );
		$_GET = array( 'page' => 'other' );
		$this->assertSame( 'x', DateMessagesAdminPage::highlight_section( 'x' ) );
		$_GET = array();
	}

	public function test_a_new_rule_is_saved_with_its_body_filtered(): void {
		$_POST['rule'] = $this->posted();

		$this->call( 'handle_save' );

		$writes = $this->writes_to( self::RULES );
		$this->assertCount( 1, $writes );
		$this->assertSame( 'insert', $writes[0][0], 'A new rule is inserted, not updated.' );
		$this->assertSame( -7, $writes[0][2]['offset_days'] );
		$this->assertSame( '<p>Body</p>', $writes[0][2]['body'] );
		$this->assertSame( 1, $writes[0][2]['is_active'] );
		$this->assertSame( 'success', $this->outcome['type'] );
		$this->assertStringContainsString( 'rule=12', $this->redirect );
		// The saved rule is read back to schedule an announcement (#1949); a dated rule clears none but its own.
		$this->assertSame( array( array( Runner::ANNOUNCE_HOOK, array( 12 ) ) ), $this->cleared );
	}

	public function test_an_invalid_rule_goes_back_to_the_editor_with_what_was_typed(): void {
		$_POST['rule']                = $this->posted();
		$_POST['rule']['offset_days'] = '400';

		$this->call( 'handle_save' );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'error', $this->outcome['type'] );
		$this->assertSame( 'Week before', $this->outcome['draft']['name'] );
		$this->assertStringContainsString( 'rule=0', $this->redirect );
	}

	public function test_the_digest_settings_are_saved_from_the_form(): void {
		$_POST['rule']                    = $this->posted();
		$_POST['rule']['id']              = '3';
		$_POST['rule']['digest_enabled']  = '1';
		$_POST['rule']['digest_mode']     = 'detailed';
		$_POST['rule']['digest_user_ids'] = array( '9', '9', 'x', '4' );
		$this->store_rule( $this->rule() );

		$this->call( 'handle_save' );

		$writes = $this->writes_to( self::RULES );
		$this->assertCount( 1, $writes );
		$this->assertSame( array( 'update', array( 'id' => 3 ) ), array( $writes[0][0], $writes[0][3] ) );
		$this->assertSame( 1, $writes[0][2]['digest_enabled'] );
		$this->assertSame( 'detailed', $writes[0][2]['digest_mode'] );
		$this->assertSame( '[9,4]', $writes[0][2]['digest_user_ids'] );
		$this->assertSame( 'success', $this->outcome['type'] );
	}

	public function test_an_unchecked_digest_box_turns_the_digest_off(): void {
		$_POST['rule']       = $this->posted();
		$_POST['rule']['id'] = '3';
		$this->store_rule(
			$this->rule(
				array(
					'digest_enabled'  => '1',
					'digest_user_ids' => array( 9 ),
				)
			)
		);

		$this->call( 'handle_save' );

		$writes = $this->writes_to( self::RULES );
		$this->assertCount( 1, $writes );
		$this->assertSame( 0, $writes[0][2]['digest_enabled'] );
		$this->assertSame( '[]', $writes[0][2]['digest_user_ids'] );
	}

	public function test_manager_options_offer_only_accounts_that_may_open_the_screen(): void {
		$queried = null;
		$admin   = new \WP_User();
		$admin->ID           = 1;
		$admin->display_name = 'Admin';
		$admin->user_email   = 'admin@example.org';
		Functions\when( 'get_users' )->alias(
			static function ( $args ) use ( &$queried, $admin ) {
				$queried = $args;
				return array( $admin, 'not a user' );
			}
		);

		$this->assertSame( array( 1 => 'Admin <a***@example.org>' ), DateMessagesAdminPage::manager_options() );
		$this->assertSame(
			array( 'manage_options', 'ffc_view_date_messages', 'ffc_manage_date_messages', 'ffc_view_date_messages_pii' ),
			$queried['capability__in']
		);
	}

	/**
	 * Sending has its own capability: managing rules alone does not allow it,
	 * and the send capability alone does (#1949).
	 *
	 * @return void
	 */
	public function test_sending_needs_its_own_capability_not_the_rules_one(): void {
		$this->caps = array( 'ffc_manage_date_messages' );
		$this->assertFalse( DateMessagesAdminPage::can_send() );

		$this->caps = array( 'ffc_send_date_messages' );
		$this->assertTrue( DateMessagesAdminPage::can_send() );
	}

	/**
	 * The preview reads every day of the period, from its first to its last.
	 *
	 * @dataProvider periods
	 */
	public function test_upcoming_resolves_each_period_to_its_dates( string $period, string $from, string $to ): void {
		$out = DateMessagesAdminPage::upcoming( $period, array(), new \DateTimeImmutable( '2026-10-03', new \DateTimeZone( 'America/Sao_Paulo' ) ) );

		$this->assertSame( $from, $out['from']->format( 'Y-m-d' ) );
		$this->assertSame( $to, $out['to']->format( 'Y-m-d' ) );
		$days = (int) ( new \DateTimeImmutable( $from ) )->diff( new \DateTimeImmutable( $to ) )->format( '%a' ) + 1;
		$this->assertCount( $days, $this->queried_days, 'One birthday query per day of the period.' );
		$this->assertSame( substr( $from, 5 ), $this->queried_days[0] );
		$this->assertSame( substr( $to, 5 ), end( $this->queried_days ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function periods(): array {
		return array(
			'next 7'          => array( 'next7', '2026-10-03', '2026-10-09' ),
			'next 30'         => array( 'next30', '2026-10-03', '2026-11-01' ),
			'unknown → 30'    => array( 'whatever', '2026-10-03', '2026-11-01' ),
			'this month'      => array( 'm10', '2026-10-01', '2026-10-31' ),
			'a later month'   => array( 'm12', '2026-12-01', '2026-12-31' ),
			'a past month'    => array( 'm2', '2027-02-01', '2027-02-28' ),
		);
	}

	public function test_upcoming_drops_people_outside_the_audience_and_keeps_opt_outs_flagged(): void {
		// Audience 9 holds people 1 and 3; 3 opted out of personal messages.
		$this->members[9]     = array( 1, 3 );
		$this->preferences[3] = '{"notify_date_messages":false}';
		// The first day brings the three; the next three days bring 199
		// strangers each, more rows than the preview keeps.
		$day         = 0;
		$this->due   = static function ( string $month_day, int $after ) use ( &$day ): array {
			if ( 0 !== $after ) {
				return array();
			}
			++$day;
			$person = static fn( int $id ): array => array(
				'user_id' => (string) $id,
				'email'   => "p{$id}@example.org",
				'name'    => "P{$id}",
			);
			if ( 1 === $day ) {
				return array_map( $person, array( 1, 2, 3 ) );
			}
			return $day <= 4 ? array_map( $person, range( 1000 * $day, 1000 * $day + 198 ) ) : array();
		};

		$out = DateMessagesAdminPage::upcoming( 'next7', array( 9 ), new \DateTimeImmutable( '2026-10-03' ) );

		$this->assertSame( array( 1, 3 ), array_column( $out['rows'], 'user_id' ) );
		$this->assertSame( 'opted_out', $out['rows'][1]['decision'], 'An opt-out stays listed, flagged.' );
		$this->assertFalse( $out['truncated'], 'People outside the audience no longer fill the row limit (#2336).' );
		$audience_queries = array_filter( $this->prepared, static fn( array $p ): bool => self::MEMBERS === ( $p[1] ?? null ) );
		// The audience asked for, then only that page's candidates (#2336).
		$this->assertSame( array( 9 ), array_slice( array_values( $audience_queries )[0], 2, 1 ), 'The preview reads the members of the audience asked for.' );
	}

	public function test_a_manager_who_cannot_send_may_not_arm_an_announcement(): void {
		$this->caps                 = array( 'ffc_manage_date_messages' );
		$_POST['rule']              = $this->posted();
		$_POST['rule']['kind']      = Rule::KIND_ANNOUNCEMENT;
		$_POST['rule']['send_at']   = ( new \DateTimeImmutable( '+1 day', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->format( 'Y-m-d\TH:i' );

		$this->call( 'handle_save' );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'error', $this->outcome['type'] );
		$this->assertSame( DateMessagesAdminPage::send_refusal(), $this->outcome['message'] );
		$this->assertSame( 'Week before', $this->outcome['draft']['name'], 'What was typed goes back to the editor.' );
	}

	public function test_a_manager_who_cannot_send_may_still_save_an_unarmed_announcement(): void {
		$this->caps               = array( 'ffc_manage_date_messages' );
		$_POST['rule']            = $this->posted();
		$_POST['rule']['kind']    = Rule::KIND_ANNOUNCEMENT;
		$_POST['rule']['send_at'] = '';
		// Saved inactive: activating it would take the right to send (#2336).
		unset( $_POST['rule']['is_active'] );

		$this->call( 'handle_save' );

		$this->assertCount( 1, $this->writes_to( self::RULES ) );
		$this->assertSame( 'success', $this->outcome['type'] );
	}

	/**
	 * Activating a rule of any kind, and forcing it past opt-outs, take the
	 * right to send (#2336); editing a rule already active does not.
	 */
	public function test_activating_or_forcing_a_rule_takes_the_right_to_send(): void {
		$this->caps    = array( 'ffc_manage_date_messages' );
		$_POST['rule'] = $this->posted();
		$this->call( 'handle_save' );
		$this->assertSame( array(), $this->writes, 'A new active dated rule is refused.' );
		$this->assertSame( DateMessagesAdminPage::send_refusal(), $this->outcome['message'] );

		$_POST['rule'] = $this->posted();
		unset( $_POST['rule']['is_active'] );
		// Only an announcement can be forced; a dated rule always respects.
		$_POST['rule']['kind']          = Rule::KIND_ANNOUNCEMENT;
		$_POST['rule']['force_opt_out'] = '1';
		$this->call( 'handle_save' );
		$this->assertSame( array(), $this->writes, 'Forcing past opt-outs is refused.' );
	}

	public function test_a_manager_who_cannot_send_may_edit_a_rule_already_active(): void {
		$this->caps = array( 'ffc_manage_date_messages' );
		$this->store_rule( $this->rule( array( 'is_active' => '1' ) ) );
		$_POST['rule']       = $this->posted();
		$_POST['rule']['id'] = '3';

		$this->call( 'handle_save' );

		$this->assertSame( 'success', $this->outcome['type'] );
	}

	public function test_a_manager_who_cannot_send_may_not_copy_a_forced_rule(): void {
		$this->caps = array( 'ffc_manage_date_messages' );
		$this->store_rule(
			$this->rule(
				array(
					'kind'            => Rule::KIND_ANNOUNCEMENT,
					'respect_opt_out' => '0',
				)
			)
		);
		$_POST['rule_id'] = '3';

		$this->call( 'handle_duplicate' );

		$this->assertSame( array(), $this->writes_to( self::RULES ) );
		$this->assertSame( DateMessagesAdminPage::send_refusal(), $this->outcome['message'] );
	}

	public function test_saving_a_rule_that_was_deleted_meanwhile_fails(): void {
		$_POST['rule']       = $this->posted();
		$_POST['rule']['id'] = '3';

		$this->call( 'handle_save' );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'error', $this->outcome['type'] );
	}

	public function test_delete_takes_its_own_capability(): void {
		// Managing rules no longer includes deleting them (#2336).
		$this->caps       = array( 'ffc_manage_date_messages' );
		$_POST['rule_id'] = '3';

		try {
			$this->call( 'handle_delete' );
			$this->fail( 'A manager without the delete capability reached the writer.' );
		} catch ( \DomainException $e ) {
			$this->assertSame( 'You do not have permission to do this.', $e->getMessage() );
		}
		$this->assertSame( array(), $this->writes );
	}

	public function test_delete_checks_a_nonce_keyed_to_the_rule(): void {
		$_POST['rule_id'] = '3';
		$checked = array();
		Functions\when( 'check_admin_referer' )->alias(
			static function ( $action ) use ( &$checked ) {
				$checked[] = $action;
				return 1;
			}
		);

		$this->call( 'handle_delete' );

		$this->assertSame( array( DateMessagesAdminPage::DELETE_ACTION . '_3' ), $checked );
		$this->assertSame( array( array( 'delete', self::RULES, array( 'id' => 3 ), array( '%d' ) ) ), $this->writes );
		$this->assertSame( 'success', $this->outcome['type'] );
		// A scheduled announcement of the deleted rule would otherwise fire into nothing.
		$this->assertSame( array( array( Runner::ANNOUNCE_HOOK, array( 3 ) ) ), $this->cleared );
	}

	public function test_a_duplicate_is_an_inactive_copy_named_as_such(): void {
		$_POST['rule_id']   = '3';
		$this->next_rule_id = 13;
		$this->store_rule( $this->rule() );

		$this->call( 'handle_duplicate' );

		$writes = $this->writes_to( self::RULES );
		$this->assertCount( 1, $writes );
		$this->assertSame( 'insert', $writes[0][0], 'The copy is a new rule.' );
		$this->assertSame( 0, $writes[0][2]['is_active'] );
		$this->assertSame( 'Birthday (copy)', $writes[0][2]['name'] );
		$this->assertStringContainsString( 'rule=13', $this->redirect );
	}

	public function test_send_now_needs_a_rule_and_two_real_dates(): void {
		$this->store_rule( $this->rule() );
		$_POST = array(
			'rule_id' => '3',
			'from'    => '2026-02-30',
			'to'      => '2026-03-01',
		);

		$this->call( 'handle_send_now' );

		$this->assertSame( array(), $this->writes_to( self::RUNS ), 'No run was started.' );
		$this->assertSame( 'error', $this->outcome['type'] );
		$this->assertStringContainsString( 'tab=send', $this->redirect );
	}

	public function test_send_now_starts_a_manual_run_by_the_operator(): void {
		$this->store_rule( $this->rule() );
		$_POST = array(
			'rule_id' => '3',
			'from'    => '2026-10-01',
			'to'      => '2026-10-07',
		);
		// The first batch primes the page's accounts (#2336).
		Functions\when( 'cache_users' )->justReturn( null );

		$this->call( 'handle_send_now' );

		$runs = $this->writes_to( self::RUNS );
		$this->assertCount( 1, $runs );
		$this->assertSame( 'insert', $runs[0][0] );
		$this->assertSame(
			array(
				'rule_id'      => 3,
				'trigger_kind' => 'manual',
				'target_from'  => '2026-10-01',
				'target_to'    => '2026-10-07',
				'created_by'   => 5,
			),
			array_diff_key( $runs[0][2], array( 'started_at' => true ) )
		);
		$this->assertSame( array( '10-01' ), $this->queried_days, 'The first batch ran over the first day.' );
		$this->assertSame( 'success', $this->outcome['type'] );
		$this->assertStringContainsString( 'tab=history', $this->redirect );
	}

	public function test_send_now_reports_a_range_the_runner_refuses(): void {
		$this->store_rule( $this->rule() );
		$_POST = array(
			'rule_id' => '3',
			'from'    => '2026-10-01',
			'to'      => '2026-12-01',
		);

		$this->call( 'handle_send_now' );

		$this->assertSame( 'Choose a range of 1 to 31 days, starting on or before its end.', $this->outcome['message'] );
		$this->assertSame( array(), $this->writes_to( self::RUNS ) );
	}

	public function test_date_accepts_only_a_real_calendar_day(): void {
		$this->assertSame( '2028-02-29', DateMessagesAdminPage::date( '2028-02-29' )->format( 'Y-m-d' ) );
		$this->assertNull( DateMessagesAdminPage::date( '2027-02-29' ) );
		$this->assertNull( DateMessagesAdminPage::date( '29/02/2028' ) );
		$this->assertNull( DateMessagesAdminPage::date( '' ) );
	}

	public function test_form_data_reads_unchecked_boxes_as_off(): void {
		$data = DateMessagesAdminPage::form_data(
			array(
				'name'    => 'x',
				'subject' => 's',
				'body'    => array( 'not a string' ),
			)
		);

		$this->assertSame( '0', $data['send_to_user'] );
		$this->assertSame( '0', $data['is_active'] );
		$this->assertSame( '', $data['body'] );
		$this->assertSame( 'birthday', $data['source'] );
	}
	public function test_the_screen_refuses_an_operator_with_neither_capability(): void {
		$this->caps = array();

		$this->expectException( \DomainException::class );
		( new DateMessagesAdminPage() )->render_page();
	}

	public function test_assets_load_on_this_screen_only_and_carry_both_nonces(): void {
		// The e-mail defaults the restore button offers: the stored override wins.
		$this->options[ EmailTemplates::OPTION ] = array(
			MessageBuilder::DEFAULT_TEMPLATE      => array(
				'subject' => 'S',
				'body'    => 'DEFAULT',
			),
			MessageBuilder::ANNOUNCEMENT_TEMPLATE => array(
				'subject' => 'A',
				'body'    => 'ANNOUNCE',
			),
		);
		// The rule editor's "This rule" card strings (#2498).
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( 'wp_create_nonce' )->alias( static fn( $a ) => 'nonce-' . $a );
		$media     = 0;
		Functions\when( 'wp_enqueue_media' )->alias(
			static function () use ( &$media ) {
				++$media;
			}
		);
		$scripts   = array();
		$styles    = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$styles ) {
				$styles[] = $handle;
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$scripts ) {
				$scripts[] = $handle;
			}
		);
		Functions\when( 'wp_localize_script' )->alias(
			static function ( $handle, $name, $data ) use ( &$localized ) {
				$localized[ $name ] = $data;
				return true;
			}
		);

		( new DateMessagesAdminPage() )->enqueue( 'toplevel_page_ffc-settings' );
		$this->assertSame( 0, $media );
		$this->assertSame( array(), $scripts );
		$this->assertSame( array(), $styles );

		( new DateMessagesAdminPage() )->enqueue( 'ffc_form_page_ffc-date-messages' );
		$this->assertSame( array( 'ffc-date-messages-admin', 'ffc-audience-transfer-list', 'ffc-core', 'ffc-admin-js', 'ffc-admin-autosave', 'ffc-email-restore-default' ), $scripts, 'the last three are the record autosave (#1757)' );
		$this->assertSame( array( 'ffc-admin-settings', 'wp-color-picker', 'ffc-audience-transfer-list' ), $styles, 'the vertical tab layout lives in that sheet; the body appearance colours use core\'s picker; the rule editor\'s audience picker brings its own' );
		$this->assertSame( 1, $media, 'the background image comes from the Media Library' );
		$this->assertSame( 'nonce-ffc_date_messages_message_preview', $localized['ffcDateMessages']['messageNonce'] );
		$this->assertSame( 'nonce-ffc_date_messages_preview', $localized['ffcDateMessages']['previewNonce'] );
		$this->assertSame( 'nonce-ffc_date_messages_test_send', $localized['ffcDateMessages']['testNonce'] );
		$this->assertSame( 'DEFAULT', $localized['ffcEmailRestoreDefaults']['date_message_body']['body'] );
		$this->assertSame( 'ANNOUNCE', $localized['ffcEmailRestoreDefaults']['date_message_announcement_body']['body'] );
	}

	/**
	 * The walk skips a node that is not an audience row; the real reader only
	 * ever hands it rows, so that guard is not reached from here.
	 */
	public function test_audience_options_indent_the_hierarchy(): void {
		$this->audiences = array( self::audience( 1, 'Schools' ), self::audience( 2, 'Teachers', 1 ) );
		$this->members   = array(
			1 => array( 10, 11, 12 ),
			2 => array( 10 ),
		);

		// Each label carries the reach of its audience, sub-audiences included.
		$this->assertSame(
			array(
				1 => 'Schools (3)',
				2 => '— Teachers (1)',
			),
			DateMessagesAdminPage::audience_options()
		);
	}

	/**
	 * Render the backfill notice with a given pending count.
	 *
	 * @param int $pending Accounts the migration card still has to examine.
	 * @return array{0: string, 1: array<string, mixed>}|null The notice, or null when none was printed.
	 */
	private function backfill_notice( int $pending ): ?array {
		// The migration card's own cached count.
		$this->transients[ BirthDateBackfillMigrationStrategy::PENDING_TRANSIENT ] = $pending;
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		$printed = null;
		Functions\when( 'wp_admin_notice' )->alias(
			function ( $message, $args ) use ( &$printed ) {
				$printed = array( $message, $args );
			}
		);

		DateMessagesAdminPage::render_backfill_notice();

		return $printed;
	}

	/**
	 * An empty preview must never read as "nobody has a birthday" while the
	 * migration has dates it has not copied yet (#1538).
	 */
	public function test_the_backfill_notice_names_the_pending_accounts(): void {
		$notice = $this->backfill_notice( 3 );

		$this->assertNotNull( $notice );
		$this->assertStringContainsString( 'has 3 accounts left to examine', $notice[0] );
		$this->assertSame( 'warning', $notice[1]['type'] );
		$this->assertFalse( $notice[1]['dismissible'] );
	}

	public function test_no_backfill_notice_once_the_migration_is_done(): void {
		$this->assertNull( $this->backfill_notice( 0 ) );
	}

	public function test_the_migrations_link_is_offered_only_to_who_can_run_them(): void {
		$this->caps = array( 'ffc_view_date_messages' );
		$without    = $this->backfill_notice( 1 );

		$this->assertStringContainsString( 'has 1 account left', $without[0] );
		$this->assertStringNotContainsString( 'tab=migrations', $without[0] );
	}

	public function test_the_migrations_link_is_offered_to_a_danger_zone_operator(): void {
		$this->caps = array( 'ffc_view_date_messages', 'ffc_manage_settings_dangerzone' );
		$with       = $this->backfill_notice( 1 );

		$this->assertStringContainsString( 'admin.php?page=ffc-settings&tab=migrations', $with[0] );
	}

	// ------------------------------------------------------------------
	// Upcoming dates filtered by rule, then audience (#1648)
	// ------------------------------------------------------------------

	/**
	 * @param int        $id        Rule id.
	 * @param array<int> $audiences Audience ids.
	 * @param bool       $active    Whether it is active.
	 * @return Rule
	 */
	private function filter_rule( int $id, array $audiences, bool $active = true ): Rule {
		$rule = Rule::from_array(
			array(
				'id'           => $id,
				'name'         => 'R' . $id,
				'subject'      => 's',
				'body'         => 'b',
				'audience_ids' => $audiences,
				'is_active'    => $active ? '1' : '0',
			)
		);
		$this->assertInstanceOf( Rule::class, $rule );
		return $rule;
	}

	public function test_upcoming_audiences_are_those_of_the_chosen_rule(): void {
		$all   = array( 1 => 'A', 2 => '— A1', 3 => 'B', 4 => 'C' );
		$rules = array( $this->filter_rule( 7, array( 3, 1 ) ), $this->filter_rule( 8, array( 4 ) ), $this->filter_rule( 9, array(), false ) );

		$this->assertSame( array( 1 => 'A', 3 => 'B' ), DateMessagesAdminPage::upcoming_audience_options( $rules, 7, $all ), 'In the tree\'s order.' );
		$this->assertSame( array( 1 => 'A', 3 => 'B', 4 => 'C' ), DateMessagesAdminPage::upcoming_audience_options( $rules, 0, $all ), 'No rule chosen: every active rule\'s audiences.' );
	}

	public function test_a_rule_reaching_everyone_offers_every_audience(): void {
		$all = array( 1 => 'A', 3 => 'B' );

		$this->assertSame( $all, DateMessagesAdminPage::upcoming_audience_options( array( $this->filter_rule( 7, array() ) ), 7, $all ) );
		$this->assertSame( $all, DateMessagesAdminPage::upcoming_audience_options( array( $this->filter_rule( 7, array( 1 ) ), $this->filter_rule( 8, array() ) ), 0, $all ), 'An active rule for everyone widens the "all rules" list.' );
		$this->assertSame( $all, DateMessagesAdminPage::upcoming_audience_options( array( $this->filter_rule( 7, array( 1 ), false ) ), 0, $all ), 'With no active rule the filter is not narrowed to nothing.' );
	}

	public function test_upcoming_scope_prefers_the_audience_then_the_rule(): void {
		$rules = array( $this->filter_rule( 7, array( 3, 1 ) ), $this->filter_rule( 9, array( 5 ), false ) );

		$this->assertSame( array( 1 ), DateMessagesAdminPage::upcoming_scope( $rules, 7, 1 ) );
		$this->assertSame( array( 3, 1 ), DateMessagesAdminPage::upcoming_scope( $rules, 7, 0 ) );
		$this->assertSame( array(), DateMessagesAdminPage::upcoming_scope( $rules, 0, 0 ), 'Neither chosen: everyone.' );
		$this->assertSame( array(), DateMessagesAdminPage::upcoming_scope( $rules, 9, 0 ), 'An inactive rule does not narrow the list.' );
	}

	// ------------------------------------------------------------------
	// Hooks, failed writes and the screen itself
	// ------------------------------------------------------------------

	public function test_init_wires_the_menu_assets_and_every_write(): void {
		$hooks = array();
		Functions\when( 'add_action' )->alias(
			static function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
				return true;
			}
		);

		( new DateMessagesAdminPage() )->init();

		$this->assertSame(
			array(
				'admin_menu',
				'admin_enqueue_scripts',
				'admin_post_' . DateMessagesAdminPage::SAVE_ACTION,
				'admin_post_' . DateMessagesAdminPage::DELETE_ACTION,
				'admin_post_' . DateMessagesAdminPage::DUPLICATE_ACTION,
				'admin_post_' . DateMessagesAdminPage::SEND_ACTION,
			),
			$hooks
		);
	}

	public function test_a_rule_the_writer_cannot_save_goes_back_with_the_draft(): void {
		$_POST['rule']     = $this->posted();
		$this->fail_writes = true;

		$this->call( 'handle_save' );

		$this->assertCount( 1, $this->writes_to( self::RULES ), 'The insert was attempted once.' );
		$this->assertSame( 'The rule could not be saved.', $this->outcome['message'] );
		$this->assertSame( 'Week before', $this->outcome['draft']['name'] );
	}

	public function test_delete_reports_a_rule_the_writer_could_not_remove(): void {
		$_POST['rule_id']  = '3';
		$this->fail_writes = true;

		$this->call( 'handle_delete' );

		$this->assertSame( array( array( 'delete', self::RULES, array( 'id' => 3 ), array( '%d' ) ) ), $this->writes );
		$this->assertSame( 'error', $this->outcome['type'] );
		$this->assertSame( 'The rule could not be deleted.', $this->outcome['message'] );
	}

	public function test_delete_without_a_rule_id_never_reaches_the_writer(): void {
		$this->call( 'handle_delete' );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'error', $this->outcome['type'] );
	}

	public function test_duplicate_of_a_missing_rule_fails(): void {
		$_POST['rule_id'] = '3';

		$this->call( 'handle_duplicate' );

		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'That rule no longer exists.', $this->outcome['message'] );
	}

	public function test_duplicate_the_writer_cannot_save_fails(): void {
		$_POST['rule_id']  = '3';
		$this->fail_writes = true;
		$this->store_rule( $this->rule() );

		$this->call( 'handle_duplicate' );

		$this->assertCount( 1, $this->writes_to( self::RULES ), 'The insert was attempted once.' );
		$this->assertSame( 'The rule could not be copied.', $this->outcome['message'] );
	}

	public function test_send_now_without_a_rule_asks_for_one(): void {
		$this->call( 'handle_send_now' );

		$this->assertSame( 'Choose a rule.', $this->outcome['message'] );
		$this->assertStringContainsString( 'tab=send', $this->redirect );
	}

	public function test_upcoming_periods_offer_two_ranges_and_every_month(): void {
		$GLOBALS['wp_locale'] = new class() {
			public function get_month( $month ) {
				return 'Month ' . $month;
			}
		};

		$periods = DateMessagesAdminPage::upcoming_periods();
		unset( $GLOBALS['wp_locale'] );

		$this->assertSame( array( 'next7', 'next30', 'm1', 'm2', 'm3', 'm4', 'm5', 'm6', 'm7', 'm8', 'm9', 'm10', 'm11', 'm12' ), array_keys( $periods ) );
		$this->assertSame( 'Month 12', $periods['m12'] );
		$this->assertSame( '3', DateMessagesAdminPage::upcoming_periods()['m3'], 'without a locale the month is its number' );
	}

	public function test_upcoming_rows_name_the_offered_audiences_a_person_belongs_to(): void {
		// Person 7 is in Schools, its sub-audience Teachers, and an audience
		// the filter does not offer; person 8 in none.
		$this->audiences = array( self::audience( 1, 'Schools' ), self::audience( 2, 'Teachers', 1 ), self::audience( 9, 'Hidden' ) );
		$this->members   = array(
			1 => array( 7 ),
			2 => array( 7 ),
			9 => array( 7 ),
		);
		$method          = new \ReflectionMethod( DateMessagesAdminPage::class, 'with_audience_names' );
		$method->setAccessible( true );

		$rows = $method->invoke( null, array( array( 'user_id' => 7 ), array( 'user_id' => 8 ) ), array( 1 => 'Schools (1)', 2 => '— Teachers (1)' ) );

		$this->assertSame( 'Schools, Teachers', $rows[0]['audiences'], 'Plain names, sub-audiences included, nothing the filter does not offer.' );
		$this->assertSame( '', $rows[1]['audiences'] );
		$this->assertSame( 1, $this->membership_reads, 'One membership read for the whole list, not one per row.' );
		$this->assertSame( array( array( 'user_id' => 7 ) ), $method->invoke( null, array( array( 'user_id' => 7 ) ), array() ), 'nothing offered: the rows are untouched' );
	}

	/**
	 * Stub what the screen reads besides the rule store, then render it.
	 *
	 * @param array<string, string> $get     Query arguments.
	 * @param mixed                 $outcome What the outcome transient holds.
	 * @return string The page.
	 */
	private function render_screen( array $get, $outcome = false ): string {
		$_GET = $get;
		// The backfill has nothing left; the outcome is whatever the last write left.
		$this->transients[ BirthDateBackfillMigrationStrategy::PENDING_TRANSIENT ] = 0;
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => 0 === strpos( (string) $key, DateMessagesAdminPage::OUTCOME_TRANSIENT ) ? $outcome : ( $this->transients[ $key ] ?? false )
		);

		$deleted = array();
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'wp_timezone_string' )->justReturn( 'America/Sao_Paulo' );
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( '_x' )->returnArg();
		Functions\when( 'wp_date' )->alias( static fn( $f, $ts ) => gmdate( (string) $f, (int) $ts ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'remove_query_arg' )->justReturn( 'https://example.org/wp-admin/admin.php' );
		Functions\when( 'add_query_arg' )->alias(
			static fn( $a, $b = '', $c = '' ) => is_array( $a ) ? $b . '?' . http_build_query( $a ) : $c . '&' . $a . '=' . $b
		);
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'wp_admin_notice' )->alias(
			static function ( $message, $args ) {
				echo '<div class="notice notice-' . $args['type'] . '">' . $message . '</div>';
			}
		);

		ob_start();
		( new DateMessagesAdminPage() )->render_page();
		$html = (string) ob_get_clean();

		if ( false !== $outcome ) {
			$this->assertSame( array( DateMessagesAdminPage::OUTCOME_TRANSIENT . '5' ), $deleted, 'the outcome is read once' );
		}
		return $html;
	}

	public function test_the_screen_shows_the_schedule_tab_and_consumes_the_outcome(): void {
		$this->caps = array( 'ffc_view_date_messages' );
		$this->store_rule( $this->rule() );

		$html = $this->render_screen(
			array( 'tab' => 'settings' ),
			array(
				'type'    => 'success',
				'message' => 'Rule saved.',
			)
		);

		$this->assertStringContainsString( '<div class="notice notice-success"><span class="ffc-admin-notice-icon ffc-icon-success ffc-icon-tone-success" aria-hidden="true"></span>Rule saved.</div>', $html );
		$this->assertStringContainsString( '<strong>08:00</strong>', $html );
		$this->assertStringContainsString( 'The daily run is not scheduled.', $html );
		$this->assertStringNotContainsString( 'Add rule', $html, 'a view-only operator gets no add button' );
		$this->assertStringNotContainsString( 'tab=upcoming', $html, 'the upcoming tab needs the PII capability' );
		$this->assertStringNotContainsString( 'tab=scheduled_tasks', $html, 'the Scheduled Tasks button is only for who can open that screen (#2336)' );

		$this->caps[] = 'ffc_view_settings';
		$html         = $this->render_screen( array( 'tab' => 'settings' ) );
		$this->assertStringContainsString( 'tab=scheduled_tasks', $html );
	}

	public function test_an_unknown_tab_and_the_upcoming_tab_without_pii_fall_back_to_the_dashboard(): void {
		$html = $this->render_screen( array( 'tab' => 'upcoming' ), 'not an array' );

		$this->assertStringContainsString( 'id="ffc-date-messages-dashboard"', $html, 'The dashboard is the page shown (#2486).' );
		$this->assertStringContainsString( 'Add rule', $html );
		$this->assertStringNotContainsString( 'tab=upcoming', $html, 'no upcoming card without the PII capability' );
		$this->assertStringNotContainsString( 'class="notice', $html, 'a non-array outcome is no outcome' );
	}

	public function test_the_dashboard_counts_the_rules_and_the_last_runs(): void {
		$this->caps = array( 'ffc_view_date_messages' );
		$this->store_rule( $this->rule() );

		$html = $this->render_screen( array() );

		$this->assertStringContainsString( 'id="ffc-date-messages-dashboard"', $html );
		$this->assertStringContainsString( '<h1 class="wp-heading-inline">Date Messages</h1>', $html );
		$this->assertStringContainsString( 'class="ffc-dashboard"', $html );
		$this->assertStringContainsString( 'tab=rules', $html, 'the Rules card opens the rules page' );
		$this->assertStringContainsString( 'Nothing has run yet.', $html );
		$this->assertStringContainsString( 'The daily run is not scheduled', $html, 'a missing daily run needs attention' );
		$this->assertStringNotContainsString( 'Add rule', $html, 'a view-only operator gets no add button' );
		$this->assertStringNotContainsString( 'ffc-settings-tabs__nav', $html, 'no vertical menu: the WordPress submenu holds the sections' );
	}

	/**
	 * The rule editor follows the admin layout (#2498): a tab per part of the
	 * rule inside one form, and a side column whose first card holds the
	 * Active switch and Save, then the "This rule" summary.
	 */
	public function test_the_rule_editor_is_tabs_and_a_side_column_in_one_form(): void {
		Functions\when( 'wp_editor' )->justReturn( null );
		Functions\when( 'get_users' )->justReturn( array() );
		Functions\when( 'esc_attr_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'checked' )->justReturn( '' );
		$html = $this->render_screen( array( 'rule' => '0' ) );

		preg_match_all( '/id="ffc-tabnav-([a-z]+)"/', $html, $tabs );
		$this->assertSame( array( 'rule', 'message', 'appearance', 'sending', 'summary', 'check' ), $tabs[1] );
		$this->assertStringNotContainsString( 'ffc-sections', $html, 'no stacked sections any more' );

		$form = substr( $html, (int) strpos( $html, '<form' ), (int) strpos( $html, '</form>' ) - (int) strpos( $html, '<form' ) );
		$side = (int) strpos( $form, 'ffc-editor__side' );
		$this->assertGreaterThan( 0, $side, 'the side column is inside the form, so its switch and Save post with it' );
		$this->assertGreaterThan( $side, (int) strpos( $form, 'name="rule[is_active]"' ), 'the Active switch sits in the side column' );
		$this->assertGreaterThan( (int) strpos( $form, 'name="rule[is_active]"' ), (int) strpos( $form, 'Save rule' ), 'Save follows the switch in the first card' );
		$this->assertGreaterThan( (int) strpos( $form, 'Save rule' ), (int) strpos( $form, 'This rule' ), 'the summary is the second card' );
		$this->assertStringContainsString( 'data-ffc-dm-fact="kind">By date<', $html );
		$this->assertStringContainsString( 'data-ffc-dm-fact="offset">On the date itself<', $html );
		$this->assertStringContainsString( 'data-ffc-dm-fact="audiences">Everyone<', $html );
		$this->assertStringContainsString( 'data-ffc-dm-fact="digest">Off<', $html );
	}

	public function test_opening_a_rule_that_no_longer_exists_lands_on_the_list_with_an_error(): void {
		$html = $this->render_screen(
			array(
				'tab'  => 'rules',
				'rule' => '99',
			)
		);

		$this->assertStringContainsString( '<div class="notice notice-error"><span class="ffc-admin-notice-icon ffc-icon-error ffc-icon-tone-danger" aria-hidden="true"></span>That rule no longer exists.</div>', $html );
		$this->assertStringContainsString( 'id="ffc-date-messages-rules"', $html, 'The rules page is the one shown.' );
	}

	public function test_the_history_tab_reads_a_page_of_runs(): void {
		$html = $this->render_screen(
			array(
				'tab'   => 'history',
				'paged' => '0',
				'tests' => 'hide',
			)
		);

		$this->assertStringContainsString( 'Nothing has been sent yet.', $html );
		$this->assertStringContainsString( 'Show test sends', $html, 'hidden tests offer to show them again' );
	}

	/**
	 * The preview masks the name it lists (#1863): the row carries the masked
	 * name, and the Reveal button is what shows it.
	 */
	public function test_the_upcoming_tab_lists_people_with_their_audiences(): void {
		$this->caps = array( 'ffc_view_date_messages', 'ffc_view_date_messages_pii' );
		$this->store_rule( $this->filter_rule( 7, array( 1 ) ) );
		$this->audiences          = array( self::audience( 1, 'Schools' ) );
		$this->members[1]         = array( 42 );
		$this->user_audiences[42] = array( self::audience( 1, 'Schools' ) );
		// Maria's birthday is the first day of the period.
		$served    = false;
		$this->due = static function () use ( &$served ): array {
			if ( $served ) {
				return array();
			}
			$served = true;
			return array(
				array(
					'user_id' => '42',
					'email'   => 'm@example.org',
					'name'    => 'Maria',
				),
			);
		};

		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );

		$html = $this->render_screen(
			array(
				'tab'         => 'upcoming',
				'period'      => 'next7',
				'rule_filter' => '7',
				'audience'    => '1',
			)
		);

		$this->assertStringContainsString( '<span class="ffc-pii-value" data-field="name">M***</span>', $html );
		$this->assertStringNotContainsString( 'Maria', $html, 'The clear name is never in the page.' );
		$this->assertMatchesRegularExpression( '/data-field="name">M\*\*\*<\/span>.*?<\/td>\s*<td>Schools<\/td>/s', $html );
		// Each name reveals on its own, and the page reveals them all (#1863).
		$this->assertStringContainsString( 'data-type="date_messages_person" data-field="name" data-submission-id="42"', $html );
		$this->assertStringContainsString( 'ffc-reveal-pii-page', $html );
		$this->assertCount( 7, $this->queried_days, 'Seven days were read.' );
		$this->assertStringNotContainsString( 'onchange', $html, 'Choosing a rule changes nothing until Filter is pressed (#2336).' );
	}

	public function test_a_toggle_row_has_one_label_the_toggle_s_own(): void {
		$form = (string) file_get_contents( dirname( __DIR__, 2 ) . '/templates/admin/date-messages/rule-form.php' );

		foreach ( array( 'ffc-dm-is-active', 'ffc-dm-send-to-user', 'ffc-dm-digest-enabled' ) as $id ) {
			$this->assertStringNotContainsString( '<label for="' . $id . '"', $form, $id . ': render_toggle() prints the label; a second one in the row header is a duplicate (#2336).' );
		}
	}

	/**
	 * The computer preview must be wider than the layout's phone breakpoint,
	 * which is inclusive: at exactly that width the text column takes the whole
	 * body and runs over the artwork, so the preview showed the phone layout
	 * under the "Computer" button (#1660).
	 */
	public function test_the_computer_preview_is_wider_than_the_phone_breakpoint(): void {
		$root   = dirname( __DIR__, 2 );
		$layout = (string) file_get_contents( $root . '/templates/emails/layout.php' );
		$form   = (string) file_get_contents( $root . '/templates/admin/date-messages/rule-form.php' );

		$this->assertSame( 1, preg_match( '/max-width:\s*<\?php echo esc_attr\( \(string\) \( \$ffc_max \+ (\d+) \) \); \?>px/', $layout, $breakpoint ) );
		$this->assertSame( 1, preg_match( '/\$ffc_dm_desktop = \(int\) \$ffc_dm_model\[\'body_max_width\'\] \+ (\d+);/', $form, $preview ) );
		$this->assertGreaterThan( (int) $breakpoint[1], (int) $preview[1] );
	}

	public function test_panels_take_an_announcement_only(): void {
		$this->assertNull( DateMessagesAdminPage::send_to_panels( $this->rule(), array( 4 ), 10 ) );
	}

	public function test_no_panel_ticked_sends_nothing_to_waitcast(): void {
		Filters\expectApplied( WaitCastPanels::SEND_FILTER )->never();

		$this->assertNull( DateMessagesAdminPage::send_to_panels( $this->rule( array( 'kind' => Rule::KIND_ANNOUNCEMENT ) ), array( 0 ), 10 ) );
	}

	public function test_panels_report_how_many_took_the_announcement(): void {
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( (string) $v ) );
		Filters\expectApplied( WaitCastPanels::SEND_FILTER )->once()->andReturn( array( 4, 6 ) );

		$this->assertSame(
			array(
				'type'    => 'success',
				'message' => 'It also shows on 2 panels.',
			),
			DateMessagesAdminPage::send_to_panels( $this->rule( array( 'kind' => Rule::KIND_ANNOUNCEMENT ) ), array( 4, 6 ), 10 )
		);
	}

	public function test_a_panel_refusal_is_reported_as_an_error_beside_the_send(): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( (string) $v ) );
		Filters\expectApplied( WaitCastPanels::SEND_FILTER )->once()->andReturn( new \WP_Error( 'waitcast_message_panels', 'Choose at least one panel.' ) );

		$this->assertSame(
			array(
				'type'    => 'error',
				'message' => 'The panels did not take it: Choose at least one panel.',
			),
			DateMessagesAdminPage::send_to_panels( $this->rule( array( 'kind' => Rule::KIND_ANNOUNCEMENT ) ), array( 4 ), 10 )
		);
	}
}
