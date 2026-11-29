<?php
/**
 * URL Shortener Admin Page
 *
 * Admin submenu page listing all short URLs with CRUD operations.
 *
 * @package FreeFormCertificate\UrlShortener
 * @since 5.1.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\UrlShortener;

use FreeFormCertificate\Core\AjaxTrait;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page for url shortener admin.
 */
class UrlShortenerAdminPage {

	use AjaxTrait;

	/**
	 * Description.
	 *
	 * @var UrlShortenerService
	 */
	private UrlShortenerService $service;

	/**
	 * Constructor.
	 *
	 * @param UrlShortenerService $service Service.
	 */
	public function __construct( UrlShortenerService $service ) {
		$this->service = $service;
	}

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 25 );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_ffc_edit_short_url', array( $this, 'ajax_edit_short_url' ) );
		// Read by wp_admin_canonical_url() on admin_head, after the notice
		// has read `msg` from the request: the address bar loses it, so the
		// notice is not shown again on a reload or a later page (#2337).
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Drop the flash keys from this screen's address once shown (#2337).
	 *
	 * @param array<int, string> $args Query args WordPress removes.
	 * @return array<int, string>
	 */
	public function removable_query_args( array $args ): array {
		if ( 'ffc-short-urls' === \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' ) ) {
			$args[] = 'msg';
			$args[] = 'count';
		}
		return $args;
	}

	/**
	 * Enqueue assets on the Short URLs admin page.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$page = \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' );
		if ( 'ffc-short-urls' !== $page ) {
			return;
		}

		// ffc-url-shortener-admin.css paints through `var(--ffc-*)` since #1126
		// (defeito B), and ffc-common.css is where those tokens are declared.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();

		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-url-shortener-admin-css' );
		// Shared batched-export driver (#772): the CSV export button drives the
		// unified `ffc_export_*` dispatcher through window.FFC.BatchedExport.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-batched-export' );
		// Shared progress-overlay modal styles (#786): the batched-export driver
		// renders window.FFC.ProgressOverlay, identical to the public download.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-progress-overlay' );
		// Saving and rasterising QR images, shared with the manual generator (#1563).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-qr-raster' );
		// `ffc-admin-js` carries FFC.Admin.notify(), the one toast the admin
		// has (#1843): copy and regenerate report through it.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core', 'ffc-admin-js' );
		// Each row's on/off toggle saves through the record autosave (#1904).
		\FreeFormCertificate\Core\RecordAutosave::enqueue();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-url-shortener-admin' );
		wp_localize_script(
			'ffc-url-shortener-admin',
			'ffcUrlShortener',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'ffc_short_url_nonce' ),
				'exportNonce' => wp_create_nonce( 'ffc_url_shortener_export' ),
				// The extensions that download a file, owned by the service (#2337).
				'downloads'   => UrlShortenerService::DOWNLOAD_EXTENSIONS,
				'recommended' => UrlShortenerService::RECOMMENDED_SCHEMES,
				'i18n'        => array(
					/* translators: %s: a URL scheme such as ftp: */
					'scheme'          => __( 'A short URL is a web redirect, and some phones and QR readers do not follow it into %s addresses. Prefer http or https when you can. You can save it anyway.', 'ffcertificate' ),
					/* translators: %s: a file extension such as .pdf */
					'download'        => __( 'This address ends in %s and downloads a file instead of opening a page: whoever scans the code receives the file directly. You can save it anyway.', 'ffcertificate' ),
					'copied'          => __( 'Copied!', 'ffcertificate' ),
					'copyFailed'      => __( 'Copy failed', 'ffcertificate' ),
					'error'           => __( 'An error occurred.', 'ffcertificate' ),
					'qrLoadFailed'    => __( 'Failed to load QR Code', 'ffcertificate' ),
					'copy'            => __( 'Copy', 'ffcertificate' ),
					'requestFailed'   => __( 'Request failed', 'ffcertificate' ),
					'exportPreparing' => __( 'Preparing…', 'ffcertificate' ),
					/* translators: %1$d processed, %2$d total */
					'exportProgress'  => __( 'Exporting %1$d/%2$d…', 'ffcertificate' ),
					'exportDone'      => __( 'Done!', 'ffcertificate' ),
				),
			)
		);
	}

	/**
	 * Register the URL Shortener as a top-level admin menu.
	 *
	 * The module is a first-class feature, so it gets its own sidebar icon
	 * rather than hiding under the ffc_form CPT. The whole menu only
	 * registers when the module is enabled in settings — `UrlShortenerLoader`
	 * bails out of `init()` (which hooks this method) before that point.
	 *
	 * Position 26.4 keeps it contiguous with the other FFC top-level menus
	 * (Scheduling 26.1, Reregistration 26.2, Recruitment 26.3).
	 */
	public function register_menu(): void {
		add_menu_page(
			\FreeFormCertificate\Core\PluginAreas::label( 'url_shortener' ),
			\FreeFormCertificate\Core\PluginAreas::label( 'url_shortener' ),
			'ffc_view_url_shortener',
			'ffc-short-urls',
			array( $this, 'render_page' ),
			'none', // Drawn from the icon registry by AdminMenuIcons (#1640).
			26.4
		);
	}

	/**
	 * Handle the non-AJAX row actions (trash, restore, delete, empty trash).
	 * Active / disabled is a toggle that saves through the record autosave.
	 */
	public function handle_actions(): void {
		if ( \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' ) !== 'ffc-short-urls' ) {
			return;
		}

		if ( ! isset( $_GET['ffc_action'] ) ) {
			return;
		}

		// These GET-link actions are all writes (trash/restore/delete/
		// empty_trash). A refusal says why instead of reloading the list as
		// if nothing had been asked (#2337).
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_url_shortener' ) ) {
			wp_die( esc_html__( 'You do not have permission to change short URLs.', 'ffcertificate' ), '', array( 'response' => 403 ) );
		}

		$action = sanitize_key( wp_unslash( $_GET['ffc_action'] ) );
		$nonce  = \FreeFormCertificate\Core\RequestInput::get_get_string( '_wpnonce' );

		// Removal actions (trash/restore/delete/empty_trash) require the dedicated
		// destructive cap (GAP E).
		$removal_actions = array( 'trash', 'restore', 'delete', 'empty_trash' );
		if ( in_array( $action, $removal_actions, true )
			&& ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_delete_url_shortener' ) ) {
			wp_die( esc_html__( 'You do not have permission to delete short URLs.', 'ffcertificate' ) );
		}

		if ( 'trash' === $action && isset( $_GET['id'] ) ) {
			if ( ! wp_verify_nonce( $nonce, 'ffc_short_url_trash_' . RequestInput::get_get_int( 'id' ) ) ) {
				wp_die( esc_html__( 'Security check failed.', 'ffcertificate' ) );
			}
			$done = $this->service->trash_short_url( RequestInput::get_get_int( 'id' ) );
			// A change that did not happen is said, never reported as done (#2693).
			wp_safe_redirect( admin_url( 'admin.php?page=ffc-short-urls&msg=' . ( $done ? 'trashed' : 'action_failed' ) ) );
			exit;
		}

		if ( 'restore' === $action && isset( $_GET['id'] ) ) {
			if ( ! wp_verify_nonce( $nonce, 'ffc_short_url_restore_' . RequestInput::get_get_int( 'id' ) ) ) {
				wp_die( esc_html__( 'Security check failed.', 'ffcertificate' ) );
			}
			$done = $this->service->restore_short_url( RequestInput::get_get_int( 'id' ) );
			// A change that did not happen is said, never reported as done (#2693).
			wp_safe_redirect( admin_url( 'admin.php?page=ffc-short-urls&status=trashed&msg=' . ( $done ? 'restored' : 'action_failed' ) ) );
			exit;
		}

		if ( 'delete' === $action && isset( $_GET['id'] ) ) {
			if ( ! wp_verify_nonce( $nonce, 'ffc_short_url_delete_' . RequestInput::get_get_int( 'id' ) ) ) {
				wp_die( esc_html__( 'Security check failed.', 'ffcertificate' ) );
			}
			$done = $this->service->delete_short_url( RequestInput::get_get_int( 'id' ) );
			// A change that did not happen is said, never reported as done (#2693).
			wp_safe_redirect( admin_url( 'admin.php?page=ffc-short-urls&status=trashed&msg=' . ( $done ? 'deleted' : 'action_failed' ) ) );
			exit;
		}

		if ( 'empty_trash' === $action ) {
			if ( ! wp_verify_nonce( $nonce, 'ffc_short_url_empty_trash' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'ffcertificate' ) );
			}
			// Every trashed link, in batches, and the count of what went (#2337).
			$deleted = $this->service->empty_trash();
			wp_safe_redirect( admin_url( 'admin.php?page=ffc-short-urls&msg=emptied&count=' . $deleted ) );
			exit;
		}
	}

	/**
	 * AJAX: Edit the destination + title of a manually-created short URL.
	 *
	 * Post-linked short URLs (`post_id` set) are rejected server-side — their
	 * destination follows the page's permalink and must not be hand-edited
	 * (#888).
	 */
	public function ajax_edit_short_url(): void {
		$this->verify_ajax_nonce( 'ffc_short_url_nonce' );
		$this->check_ajax_permission( 'ffc_manage_url_shortener' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Nonce verified in $this->verify_ajax_nonce() above. Cast to int, which sanitises; unslashing a value that becomes an int is a no-op.
		$id = (int) ( $_POST['id'] ?? 0 );
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid short URL.', 'ffcertificate' ) ) );
		}

		$record = $this->service->get_repository()->findById( $id );
		if ( ! is_array( $record ) ) {
			wp_send_json_error( array( 'message' => __( 'Short URL not found.', 'ffcertificate' ) ) );
		}

		if ( ! empty( $record['post_id'] ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Short URLs linked to a post or page are not editable — their destination follows the page.', 'ffcertificate' ) )
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$url   = esc_url_raw( wp_unslash( $_POST['target_url'] ?? '' ), UrlShortenerService::DESTINATION_SCHEMES );
		$title = \FreeFormCertificate\Core\RequestInput::get_post_string( 'title' );

		if ( empty( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'URL is required.', 'ffcertificate' ) ) );
		}
		// One list of destinations with the generator's shorten action (#2337).
		if ( ! UrlShortenerService::is_allowed_destination( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'A short URL can send to https, http, ftp, ftps, sftp, ssh, mailto, tel or sms addresses only.', 'ffcertificate' ) ) );
		}

		if ( $this->service->update_short_url( $id, $url, $title ) ) {
			wp_send_json_success(
				array(
					'id'         => $id,
					'target_url' => $url,
					'title'      => $title,
				)
			);
		}

		wp_send_json_error( array( 'message' => __( 'Failed to update short URL.', 'ffcertificate' ) ) );
	}

	/**
	 * Render the admin page.
	 */
	public function render_page(): void {
		$page    = max( 1, RequestInput::get_get_int( 'paged', 1 ) );
		$search  = \FreeFormCertificate\Core\RequestInput::get_get_string( 's' );
		$orderby = RequestInput::get_get_key( 'orderby', 'created_at' );
		$order   = strtoupper( RequestInput::get_get_key( 'order', 'DESC' ) );
		$status  = RequestInput::get_get_key( 'status', 'all' );

		// Retired codes are an administrator's view, read only when asked for (#2337).
		$can_see_retired = self::can_see_retired();
		if ( 'retired' === $status && ! $can_see_retired ) {
			$status = 'all';
		}
		$retired_count = $can_see_retired ? $this->service->get_repository()->countRetired() : 0;
		$count         = RequestInput::get_get_int( 'count', 0 );

		$per_page = 20;
		if ( 'retired' === $status ) {
			$items = $this->service->get_repository()->findRetiredPaginated( $search, $page, $per_page );
			$total = $this->service->get_repository()->countRetired( $search );
		} else {
			$result = $this->service->get_repository()->findPaginated(
				array(
					'per_page' => $per_page,
					'page'     => $page,
					'orderby'  => $orderby,
					'order'    => $order,
					'search'   => $search,
					'status'   => $status,
				)
			);
			$items  = $result['items'];
			$total  = $result['total'];
		}

		$total_pages = (int) ceil( $total / $per_page );
		$stats       = $this->service->get_stats();
		$msg         = RequestInput::get_get_key( 'msg' );

		include FFC_PLUGIN_DIR . 'templates/admin/url-shortener/short-urls-page.php';
	}

	/**
	 * Whether the current user may list retired codes: WordPress
	 * administrators only (#2337).
	 *
	 * @return bool
	 */
	public static function can_see_retired(): bool {
		return current_user_can( 'manage_options' );
	}
}
