<?php
/**
 * PHPUnit bootstrap file for FFCertificate unit tests.
 *
 * Unit tests run WITHOUT WordPress loaded. We mock WP functions
 * via Brain\Monkey so tests are fast and isolated.
 *
 * @package FreeFormCertificate\Tests
 */

// Composer autoloader.
$autoloader = dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! file_exists( $autoloader ) ) {
	echo "Run 'composer install' before running tests.\n";
	exit( 1 );
}

require_once $autoloader;

// Define WordPress constants BEFORE loading plugin files
// (the FFC autoloader calls exit() if ABSPATH is not defined).
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wordpress/' );
}
if ( ! defined( 'FFC_PLUGIN_DIR' ) ) {
	define( 'FFC_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'FFC_PLUGIN_URL' ) ) {
	define( 'FFC_PLUGIN_URL', 'https://example.com/wp-content/plugins/ffcertificate/' );
}
if ( ! defined( 'FFC_VERSION' ) ) {
	// Extract version from main plugin file to keep a single source of truth.
	$plugin_contents = file_get_contents( dirname( __DIR__ ) . '/ffcertificate.php' );
	if ( preg_match( "/define\(\s*'FFC_VERSION',\s*'([^']+)'/", $plugin_contents, $version_match ) ) {
		define( 'FFC_VERSION', $version_match[1] );
	} else {
		define( 'FFC_VERSION', 'dev' );
	}
}

foreach ( array( 'FFC_HTML2CANVAS_PRO_VERSION', 'FFC_JSPDF_VERSION', 'FFC_QRCODEGEN_VERSION', 'FFC_JSQR_VERSION' ) as $ffc_lib_const ) {
	// Same single-source-of-truth read as FFC_ALTCHA_VERSION below. These two
	// became load-bearing in #1203, when the vendored bundles gained their
	// version in the filename and the asset URL started being built from the
	// constant — so a test that reaches a PDF enqueue now fatals without them.
	if ( defined( $ffc_lib_const ) ) {
		continue;
	}
	$plugin_contents = $plugin_contents ?? file_get_contents( dirname( __DIR__ ) . '/ffcertificate.php' );
	if ( preg_match( "/define\(\s*'" . $ffc_lib_const . "',\s*'([^']+)'/", $plugin_contents, $ffc_lib_match ) ) {
		define( $ffc_lib_const, $ffc_lib_match[1] );
	} else {
		define( $ffc_lib_const, 'dev' );
	}
}

if ( ! defined( 'FFC_ALTCHA_VERSION' ) ) {
	// Same single-source-of-truth read as FFC_VERSION above: the vendored
	// widget's version is part of its asset URL, so a test that renders the
	// widget needs it defined.
	$plugin_contents = $plugin_contents ?? file_get_contents( dirname( __DIR__ ) . '/ffcertificate.php' );
	if ( preg_match( "/define\(\s*'FFC_ALTCHA_VERSION',\s*'([^']+)'/", $plugin_contents, $altcha_match ) ) {
		define( 'FFC_ALTCHA_VERSION', $altcha_match[1] );
	} else {
		define( 'FFC_ALTCHA_VERSION', 'dev' );
	}
}
if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'test_db' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT_K' ) ) {
	define( 'OBJECT_K', 'OBJECT_K' );
}

// WordPress cryptographic constants needed for Encryption::is_configured()
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', \FreeFormCertificate\Tests\Support\FakeCredentials::SECURE_AUTH_KEY );
}
if ( ! defined( 'LOGGED_IN_KEY' ) ) {
	define( 'LOGGED_IN_KEY', \FreeFormCertificate\Tests\Support\FakeCredentials::LOGGED_IN_KEY );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', \FreeFormCertificate\Tests\Support\FakeCredentials::AUTH_KEY );
}
if ( ! defined( 'NONCE_KEY' ) ) {
	define( 'NONCE_KEY', \FreeFormCertificate\Tests\Support\FakeCredentials::NONCE_KEY );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

// Stub wpdb class for unit tests. Mockery::mock('wpdb') subclasses this
// stub, so methods we never explicitly mock (esc_like / suppress_errors /
// print_error) fall through to safe no-ops instead of throwing
// BadMethodCallException. Tests that exercise these methods set up
// `shouldReceive` expectations themselves; tests that don't care now
// rely on the partial behaviour configured below.
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public $prefix = '';
		public $last_error = '';
		public $suppress_errors = false;
		// Core table-name properties. Real wpdb sets these dynamically from the
		// prefix; declaring them here mirrors that so repositories that read
		// e.g. `$wpdb->posts` (FormRepository) don't hit an undefined property.
		public $posts = 'wp_posts';
		public $postmeta = 'wp_postmeta';
		public $users = 'wp_users';
		public $usermeta = 'wp_usermeta';
		public $options = 'wp_options';
		public $terms = 'wp_terms';
		public $term_taxonomy = 'wp_term_taxonomy';
		public $term_relationships = 'wp_term_relationships';
		public $comments = 'wp_comments';
		public $commentmeta = 'wp_commentmeta';
		public function prepare( $query, ...$args ) { return $query; }
		public function query( $query ) { return 0; }
		public function get_var( $query = null, $x = 0, $y = 0 ) { return null; }
		public function get_row( $query = null, $output = OBJECT, $y = 0 ) { return null; }
		public function get_col( $query = null, $x = 0 ) { return array(); }
		public function get_results( $query = null, $output = OBJECT ) { return array(); }
		public function insert( $table, $data, $format = null ) { return 0; }
		public function update( $table, $data, $where, $format = null, $where_format = null ) { return 0; }
		public function delete( $table, $where, $where_format = null ) { return 0; }
		public function replace( $table, $data, $format = null ) { return 0; }
		public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
		public function suppress_errors( $suppress = true ) {
			$previous              = $this->suppress_errors;
			$this->suppress_errors = (bool) $suppress;
			return $previous;
		}
		public function hide_errors() { return $this->suppress_errors( true ); }
		public function show_errors( $show = true ) { return $this->suppress_errors( ! $show ); }
		public function print_error( $str = '' ) { /* no-op in tests */ }
		public function get_charset_collate() { return ''; }
	}
}

// Stub WP_Query for the obsolete shortcode cleaner (and any other test
// instantiating a WP_Query directly). Consumers seed a FIFO queue in
// `$GLOBALS['ffc_test_wp_query_queue']` — each constructor invocation pops
// the next result array into `->posts`. Constructor args are logged in
// `$GLOBALS['ffc_test_wp_query_calls']` for assertion.
if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		/** @var array<int, mixed> */
		public $posts = array();

		/** @param array<string, mixed> $args */
		public function __construct( $args = array() ) {
			if ( ! isset( $GLOBALS['ffc_test_wp_query_calls'] ) || ! is_array( $GLOBALS['ffc_test_wp_query_calls'] ) ) {
				$GLOBALS['ffc_test_wp_query_calls'] = array();
			}
			$GLOBALS['ffc_test_wp_query_calls'][] = $args;

			if ( ! isset( $GLOBALS['ffc_test_wp_query_queue'] ) || ! is_array( $GLOBALS['ffc_test_wp_query_queue'] ) || empty( $GLOBALS['ffc_test_wp_query_queue'] ) ) {
				$this->posts = array();
				return;
			}
			$this->posts = array_shift( $GLOBALS['ffc_test_wp_query_queue'] );
		}
	}
}

// Stub WP_Post class for unit tests that pass post objects to typehinted methods.
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID = 0;
		public $post_date = '';
		public $post_status = '';
		public $post_title = '';
		public $post_content = '';
		public $post_type = '';
		public $post_author = 0;
	}
}

// Stub WP_Screen class for admin-screen tests (get_current_screen()).
if ( ! class_exists( 'WP_Screen' ) ) {
	class WP_Screen {
		public $id        = '';
		public $base      = '';
		public $post_type = '';
	}
}

// Stub WP_REST_Server class for REST controller tests.
if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
	}
}

// Stub WP_Error class for unit tests (WordPress is not loaded).
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		protected $code;
		protected $message;
		protected $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

// Stub WP_REST_Response class for unit tests (used by audience REST controller).
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();

		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_status() {
			return $this->status;
		}

		public function get_headers() {
			return $this->headers;
		}
	}
}

// Stub WP_Role class for unit tests.
if ( ! class_exists( 'WP_Role' ) ) {
	class WP_Role {
		public $capabilities = array();

		public function add_cap( $cap, $grant = true ) {
			$this->capabilities[ $cap ] = $grant;
		}

		public function remove_cap( $cap ) {
			unset( $this->capabilities[ $cap ] );
		}
	}
}

// Stub WP_User class for unit tests.
if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public $ID = 0;
		public $user_login = '';
		public $user_email = '';
		public $user_pass = '';
		public $display_name = '';
		public $user_registered = '';
		public $roles = array();
		public $caps = array();

		public function __construct( $id = 0 ) {
			$this->ID = $id;
		}

		public function has_cap( $cap ) {
			return ! empty( $this->caps[ $cap ] );
		}

		public function add_cap( $cap, $grant = true ) {
			$this->caps[ $cap ] = $grant;
		}

		public function remove_cap( $cap ) {
			unset( $this->caps[ $cap ] );
		}

		public function add_role( $role ) {
			if ( ! in_array( $role, $this->roles, true ) ) {
				$this->roles[] = $role;
			}
		}

		public function remove_role( $role ) {
			$this->roles = array_values( array_diff( $this->roles, array( $role ) ) );
		}

		public function set_role( $role ) {
			$this->roles = array( $role );
		}
	}
}

// Stub WP_User_Query for unit tests (#2559). The plugin builds one in the
// user search, the identity search, the role editor's member count and the
// user list's sort; without a declared class each test of those had to
// overload or eval one in its own process. The answers are static so a test
// can choose them, and reset() puts them back: a test that sets one resets
// it, or the next test inherits it.
if ( ! class_exists( 'WP_User_Query' ) ) {
	class WP_User_Query {
		/** @var array<int, mixed> What get_results() answers. */
		public static $results = array();

		/** @var callable|null Maps a query's arguments to get_total(); null answers 0. */
		public static $total = null;

		/** @var array<int, array<string, mixed>> Arguments of every query built since reset(). */
		public static $queries = array();

		public $query_vars    = array();
		public $query_from    = '';
		public $query_where   = '';
		public $query_orderby = '';

		public function __construct( $args = array() ) {
			$this->query_vars = (array) $args;
			if ( array() !== $this->query_vars ) {
				self::$queries[] = $this->query_vars;
			}
		}

		public function get_results() {
			return self::$results;
		}

		public function get_total() {
			return null === self::$total ? 0 : (int) call_user_func( self::$total, $this->query_vars );
		}

		public static function reset() {
			self::$results = array();
			self::$total   = null;
			self::$queries = array();
		}
	}
}

// The activator classes call require_once ABSPATH . 'wp-admin/includes/upgrade.php',
// so the file has to exist and declare dbDelta(). UpgradeStub is its only
// writer (#1803); no test writes it.
\FreeFormCertificate\Tests\Support\UpgradeStub::ensure( ABSPATH );

// Stub WP_List_Table for tests that extend it (e.g. SubmissionsList).
// The real class lives in wp-admin/includes/class-wp-list-table.php and is
// loaded via require_once when WordPress is available, but unit tests run
// without WordPress, so we provide a minimal parent class.
if ( ! class_exists( 'WP_List_Table' ) ) {
	class WP_List_Table {
		protected $_args = array();
		protected $items = array();
		protected $_column_headers = array();
		protected $_pagination_args = array();

		public function __construct( $args = array() ) {
			$this->_args = $args;
		}

		public function prepare_items() {}
		public function display() {}
		public function search_box( $text, $input_id ) {}
		public function views() {}
		public function get_columns() { return array(); }
		protected function get_sortable_columns() { return array(); }
		protected function get_bulk_actions() { return array(); }
		protected function set_pagination_args( $args ) { $this->_pagination_args = $args; }
		public function get_pagenum() { return 1; }
		public function has_items() { return ! empty( $this->items ); }
		public function no_items() { echo 'No items found.'; }
		public function get_items_per_page( $option, $default_value = 20 ) { return $default_value; }
		public function current_action() {
			if ( isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ) {
				return sanitize_text_field( $_REQUEST['action'] );
			}
			if ( isset( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
				return sanitize_text_field( $_REQUEST['action2'] );
			}
			return false;
		}
		protected function row_actions( $actions, $always_visible = false ) {
			$out = '<div class="row-actions">';
			$links = array();
			foreach ( $actions as $action => $link ) {
				$links[] = '<span class="' . $action . '">' . $link . '</span>';
			}
			$out .= implode( ' | ', $links );
			$out .= '</div>';
			return $out;
		}
	}
}

// Core's posts list table, which FormsListTable extends; declared here once
// rather than in a test, so no test decides whether it exists (#2125).
if ( ! class_exists( 'WP_Posts_List_Table' ) ) {
	class WP_Posts_List_Table extends WP_List_Table {}
}

// Register the plugin's own PSR-4 autoloader (WordPress file naming conventions).
require_once dirname( __DIR__ ) . '/includes/class-ffc-autoloader.php';
$ffc_autoloader = new \FFC_Autoloader( dirname( __DIR__ ) . '/includes' );
$ffc_autoloader->register();
