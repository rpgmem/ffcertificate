<?php
/**
 * SubmissionsList v3.0.0
 * Uses Repository Pattern
 * Fixed: PDF button now uses token directly from item
 *
 * @package FreeFormCertificate\Admin
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Repositories\SubmissionRepository;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Submissions List.
 */
class SubmissionsList extends \WP_List_Table {

	/**
	 * Submission handler.
	 *
	 * @var \FreeFormCertificate\Submissions\SubmissionHandler
	 */
	private $submission_handler;

	/**
	 * Repository.
	 *
	 * @var \FreeFormCertificate\Repositories\SubmissionRepository
	 */
	private $repository;

	/**
	 * Form titles cache.
	 *
	 * @var array<int, string>
	 */
	private array $form_titles_cache = array();

	/**
	 * The ffc_reveal_pii nonce, created on the first row that needs it.
	 *
	 * @var string|null
	 */
	private ?string $reveal_nonce = null;

	/**
	 * The view, search and form filter the last prepare_items() ran with, so
	 * the empty state can name what produced nothing.
	 *
	 * @var array{status: string, search: string, form_ids: array<int, int>}
	 */
	private array $query_state = array(
		'status'   => 'publish',
		'search'   => '',
		'form_ids' => array(),
	);

	/**
	 * The "Origin" filter's one value (#2968): certificates a terminal issued.
	 */
	public const ORIGIN_TERMINAL = 'terminal';

	/**
	 * The "Origin" filter's value for submissions made for an audience
	 * event (#3362).
	 */
	public const ORIGIN_AUDIENCE = 'audience';

	/**
	 * The ids, on this page, of the certificates a terminal issued.
	 *
	 * @var list<int>
	 */
	private array $terminal_ids = array();

	/**
	 * Constructor.
	 *
	 * @param \FreeFormCertificate\Submissions\SubmissionHandler $handler Handler.
	 */
	public function __construct( \FreeFormCertificate\Submissions\SubmissionHandler $handler ) {
		parent::__construct(
			array(
				'singular' => 'submission',
				'plural'   => 'submissions',
				'ajax'     => false,
			)
		);
		$this->submission_handler = $handler;
		$this->repository         = new SubmissionRepository();
	}

	/**
	 * Get columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'              => '<input type="checkbox" />',
			'id'              => __( 'ID', 'ffcertificate' ),
			'form'            => __( 'Form', 'ffcertificate' ),
			'email'           => __( 'Email', 'ffcertificate' ),
			'data'            => __( 'Data', 'ffcertificate' ),
			'status'          => __( 'Status', 'ffcertificate' ),
			'submission_date' => __( 'Date', 'ffcertificate' ),
			'actions'         => __( 'Actions', 'ffcertificate' ),
		);
	}

	/**
	 * Get sortable columns.
	 *
	 * @return array<string, array<int, bool|string>>
	 */
	protected function get_sortable_columns() {
		return array(
			'id'              => array( 'id', true ),
			'form'            => array( 'form_id', false ),
			'submission_date' => array( 'submission_date', false ),
		);
	}

	/**
	 * Column default.
	 *
	 * @param mixed $item Item.
	 * @param mixed $column_name Column name.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'id':
				return esc_html( (string) $item['id'] );

			case 'form':
				$form_id    = (int) $item['form_id'];
				$form_title = $this->form_titles_cache[ $form_id ] ?? '';
				return $form_title ? esc_html( \FreeFormCertificate\Core\Utils::truncate( $form_title, 30 ) ) : esc_html__( '(Deleted)', 'ffcertificate' );

			case 'email':
				return $this->render_pii_email( (array) $item );

			case 'data':
				return $this->format_data_preview( $item['data'] );

			case 'status':
				return $this->render_status_badge( $item ) . $this->render_origin_badge( (array) $item );

			case 'submission_date':
				return \FreeFormCertificate\Core\DateFormatter::format_datetime( $item['submission_date'] );

			case 'actions':
				return $this->render_actions( $item );

			default:
				return '';
		}
	}

	/**
	 * Render the email column (#1822). The address is masked for every
	 * viewer, as on the submission edit page: whoever may reveal it (the
	 * owner and the reveal tier, #1863) gets a "Reveal" button that fetches the clear value through the audited ffc_reveal_pii
	 * endpoint, so the plaintext never sits in the list HTML.
	 *
	 * @param array<string, mixed> $item Decrypted submission row.
	 * @return string Escaped HTML for the cell.
	 */
	private function render_pii_email( array $item ): string {
		$email = isset( $item['email'] ) ? (string) $item['email'] : '';
		if ( '' === $email ) {
			return '';
		}

		$html = '<span class="ffc-pii-value" data-field="email">'
			. esc_html( \FreeFormCertificate\Core\DocumentFormatter::mask_email( $email ) )
			. '</span>';

		$can_reveal = \FreeFormCertificate\Core\PiiAccessPolicy::can_reveal(
			'ffc_view_certificates_pii',
			isset( $item['user_id'] ) ? (int) $item['user_id'] : null
		);
		if ( ! $can_reveal ) {
			return $html;
		}

		return $html . ' ' . \FreeFormCertificate\Core\PiiReveal::field_button(
			array(
				'type'          => 'submission',
				'field'         => 'email',
				'submission-id' => (string) ( $item['id'] ?? 0 ),
				'nonce'         => $this->reveal_nonce(),
			)
		);
	}

	/**
	 * The ffc_reveal_pii nonce the list's reveal buttons carry, created once
	 * per render rather than once per row.
	 *
	 * @return string
	 */
	private function reveal_nonce(): string {
		if ( null === $this->reveal_nonce ) {
			$this->reveal_nonce = wp_create_nonce( 'ffc_reveal_pii_nonce' );
		}
		return $this->reveal_nonce;
	}

	/**
	 * Render actions.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	private function render_actions( array $item ): string {
		return '<div class="ffc-row-buttons">' . $this->action_buttons( $item ) . '</div>';
	}

	/**
	 * The row's action buttons, by what the viewer may do.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	private function action_buttons( array $item ): string {
		$base_url = admin_url( 'edit.php?post_type=ffc_form&page=ffc-submissions' );

		// 3-state model: editing a record needs ffc_edit_certificates; the
		// trash/restore/delete write actions need ffc_manage_certificates.
		// The PDF button follows the reveal policy instead (#2241).
		$can_manage = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_certificates' );
		$can_edit   = $can_manage || \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_edit_certificates' );

		$actions = '';
		if ( $can_edit ) {
			$edit_url = add_query_arg(
				array(
					'action'        => 'edit',
					'submission_id' => $item['id'],
				),
				$base_url
			);
			$actions .= self::row_action( __( 'Edit', 'ffcertificate' ), 'neutral', 'edit', $edit_url ) . ' ';
		}
		$actions .= $this->render_pdf_button( $item );

		if ( ! $can_manage ) {
			return $actions;
		}

		if ( isset( $item['status'] ) && 'publish' === $item['status'] ) {
			$trash_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'trash',
						'submission_id' => $item['id'],
					),
					$base_url
				),
				'ffc_action_' . $item['id']
			);
			$actions  .= self::row_action( __( 'Trash', 'ffcertificate' ), 'danger', 'delete', $trash_url );
		} else {
			$restore_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'restore',
						'submission_id' => $item['id'],
					),
					$base_url
				),
				'ffc_action_' . $item['id']
			);
			$delete_url  = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'delete',
						'submission_id' => $item['id'],
					),
					$base_url
				),
				'ffc_action_' . $item['id']
			);

			$actions .= self::row_action( __( 'Restore', 'ffcertificate' ), 'caution', 'restore', $restore_url ) . ' ';
			$actions .= self::row_action(
				__( 'Delete', 'ffcertificate' ),
				'danger',
				'delete',
				$delete_url,
				array( 'data-confirm' => __( 'Permanently delete?', 'ffcertificate' ) )
			);
		}

		return $actions;
	}

	/**
	 * Render pdf button.
	 *
	 * The certificate prints the holder's personal data and its magic link
	 * opens all of it, so the button is a reveal: only for whoever may reveal
	 * the submission's data, and through the audited route, never the bare
	 * link in the page (#2241).
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	private function render_pdf_button( array $item ): string {
		if ( ! CertificateOpenHandler::current_user_can_open( (int) ( $item['user_id'] ?? 0 ) ) ) {
			return '';
		}

		return self::row_action(
			__( 'PDF', 'ffcertificate' ),
			'neutral',
			'file',
			CertificateOpenHandler::url( (int) $item['id'] ),
			array(
				'target' => '_blank',
				'title'  => __( 'Opens PDF in new tab', 'ffcertificate' ),
			)
		);
	}

	/**
	 * One button of the Actions column. `ffc-submission-row-action` is the
	 * hook `ffc-admin-submissions-bulk.js` sends trash, restore and delete
	 * through AJAX by, and the class the sheet spaces the column with.
	 *
	 * @param string               $label    Visible label.
	 * @param string               $category Button category.
	 * @param string               $icon     Registry icon.
	 * @param string               $url      Destination.
	 * @param array<string, mixed> $attrs    Further attributes.
	 * @return string
	 */
	private static function row_action( string $label, string $category, string $icon, string $url, array $attrs = array() ): string {
		return AdminUI::button(
			array(
				'label'    => $label,
				'category' => $category,
				'icon'     => $icon,
				'href'     => $url,
				'class'    => 'ffc-submission-row-action',
				'attrs'    => $attrs,
			)
		);
	}

	/**
	 * Render status badge.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	private function render_status_badge( array $item ): string {
		$status = $item['status'] ?? 'publish';

		// Extract quiz score from data if available.
		$score_html = '';
		$data_json  = $item['data'] ?? '';
		if ( ! empty( $data_json ) ) {
			$data = json_decode( $data_json, true );
			if ( ! is_array( $data ) ) {
				$data = json_decode( wp_unslash( $data_json ), true );
			}
			if ( is_array( $data ) && isset( $data['_quiz_percent'] ) ) {
				$score_html = ' <small>(' . absint( $data['_quiz_percent'] ) . '%)</small>';
			}
		}

		switch ( $status ) {
			case 'publish':
				return '<span class="ffc-badge ffc-badge-success">' . esc_html__( 'Published', 'ffcertificate' ) . $score_html . '</span>';
			case 'trash':
				return '<span class="ffc-badge ffc-badge-muted">' . esc_html__( 'Trash', 'ffcertificate' ) . '</span>';
			case 'quiz_in_progress':
				return '<span class="ffc-badge ffc-badge-warning">' . esc_html__( 'Quiz: Retry', 'ffcertificate' ) . $score_html . '</span>';
			case 'quiz_failed':
				return '<span class="ffc-badge ffc-badge-danger">' . esc_html__( 'Quiz: Failed', 'ffcertificate' ) . $score_html . '</span>';
			case 'quiz_pending':
				// No score yet: the open answers are not graded (#1732).
				return '<span class="ffc-badge ffc-badge-info">' . esc_html__( 'Quiz: Awaiting Grading', 'ffcertificate' ) . '</span>';
			default:
				return '<span class="ffc-badge">' . esc_html( $status ) . '</span>';
		}
	}

	/**
	 * The origin marks of a certificate: "Terminal" when a terminal issued
	 * it (#2968), read at it or signed up for through its code, and
	 * "Audience event" when it was made for an audience event (#3362).
	 *
	 * @param array<string, mixed> $item Item.
	 * @return string
	 */
	private function render_origin_badge( array $item ): string {
		$badges = '';
		if ( in_array( (int) ( $item['id'] ?? 0 ), $this->terminal_ids, true ) ) {
			$badges .= ' <span class="ffc-badge ffc-badge-info">' . esc_html__( 'Terminal', 'ffcertificate' ) . '</span>';
		}
		// Made for an audience event (#3362), from the column the row carries.
		if ( (int) ( $item['audience_booking_id'] ?? 0 ) > 0 ) {
			$badges .= ' <span class="ffc-badge ffc-badge-info">' . esc_html__( 'Audience event', 'ffcertificate' ) . '</span>';
		}
		return $badges;
	}

	/**
	 * Format data preview.
	 *
	 * @param string|null $data_json Data json.
	 * @return string
	 */
	private function format_data_preview( ?string $data_json ): string {
		if ( null === $data_json || 'null' === $data_json || '' === $data_json ) {
			return '<em class="ffc-empty-data">' . __( 'Only mandatory fields', 'ffcertificate' ) . '</em>';
		}

		$data = json_decode( $data_json, true );
		if ( ! is_array( $data ) ) {
			$data = json_decode( wp_unslash( $data_json ), true );
		}

		if ( ! is_array( $data ) || empty( $data ) ) {
			return '<em class="ffc-empty-data">' . __( 'Only mandatory fields', 'ffcertificate' ) . '</em>';
		}

		$skip_fields   = array( 'email', 'user_email', 'e-mail', 'auth_code', 'cpf_rf', 'cpf', 'rf', 'is_edited', 'edited_at', AnswerCorrectionHandler::CORRECTED_KEY );
		$preview_items = array();
		$count         = 0;

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, $skip_fields, true ) || $count >= 3 ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}

			// The list is seen by every tier, so a personal value is masked
			// by its kind, as on every other staff surface (#2241).
			$value           = \FreeFormCertificate\Core\DocumentFormatter::mask_field_value( (string) $key, (string) $value );
			$value           = \FreeFormCertificate\Core\Utils::truncate( (string) $value, 40 );
			$label           = ucfirst( str_replace( '_', ' ', $key ) );
			$preview_items[] = '<strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value );
			++$count;
		}

		if ( empty( $preview_items ) ) {
			return '<em class="ffc-empty-data">' . __( 'Only mandatory fields', 'ffcertificate' ) . '</em>';
		}

		return '<div class="ffc-data-preview">' . implode( '<br>', $preview_items ) . '</div>';
	}

	/**
	 * Column cb.
	 *
	 * @param mixed $item Item.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="submission[]" value="%s" />', $item['id'] );
	}

	/**
	 * Get bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		// Read-only viewers (ffc_view_certificates without manage) get no bulk
		// write actions.
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_certificates' ) ) {
			return array();
		}

		$status = RequestInput::get_get_key( 'status', 'publish' );
		if ( 'trash' === $status ) {
			return array(
				'bulk_restore' => __( 'Restore', 'ffcertificate' ),
				'bulk_delete'  => __( 'Delete Permanently', 'ffcertificate' ),
			);
		}

		$actions = array(
			'bulk_trash'     => __( 'Move to Trash', 'ffcertificate' ),
			'bulk_send_link' => __( 'Send link by e-mail', 'ffcertificate' ),
		);

		// "Move to form…" is only meaningful when the list is filtered by a
		// single source form — otherwise the source form is ambiguous and
		// the conflict-detection scope (per-form duplicate identifier) is
		// undefined.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filter_form_id is a display-only filter. Shape-checked as an array below, then each element through absint().
		$filter_raw = isset( $_GET['filter_form_id'] ) ? wp_unslash( $_GET['filter_form_id'] ) : null;
		$single_id  = 0;
		if ( is_array( $filter_raw ) && 1 === count( $filter_raw ) ) {
			$single_id = absint( reset( $filter_raw ) );
		} elseif ( is_string( $filter_raw ) ) {
			$single_id = absint( $filter_raw );
		}
		if ( $single_id > 0 ) {
			$actions['move_to_form'] = __( 'Move to form…', 'ffcertificate' );
		}

		return $actions;
	}

	/**
	 * Process bulk actions.
	 *
	 * @return void
	 */
	public function process_bulk_action() {
		// Intentionally empty: bulk actions are handled in the admin page callback.
	}

	/**
	 * Prepare items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->process_bulk_action();

		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = $this->get_sortable_columns();
		$this->_column_headers = array( $columns, $hidden, $sortable );

		$per_page     = 20;
		$current_page = $this->get_pagenum();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These are standard WP_List_Table filter/sort parameters.
		$status  = RequestInput::get_get_key( 'status', 'publish' );
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$orderby = ( ! empty( $_GET['orderby'] ) ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
		$order   = \FreeFormCertificate\Core\RequestInput::get_get_string( 'order' ) === 'asc' ? 'ASC' : 'DESC';

		$filter_form_ids = array();
		if ( ! empty( $_GET['filter_form_id'] ) ) {
			if ( is_array( $_GET['filter_form_id'] ) ) {
				$filter_form_ids = array_map( 'absint', wp_unslash( $_GET['filter_form_id'] ) );
			} else {
				$filter_form_ids = array( RequestInput::get_get_int( 'filter_form_id' ) );
			}
		}
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

		$terminal_only = self::ORIGIN_TERMINAL === RequestInput::get_get_key( 'filter_origin' );
		$audience_only = self::ORIGIN_AUDIENCE === RequestInput::get_get_key( 'filter_origin' );

		$this->query_state = array(
			'status'   => $status,
			'search'   => $search,
			'form_ids' => $filter_form_ids,
		);

		$result = $this->repository->findPaginated(
			array(
				'status'         => $status,
				'search'         => $search,
				'per_page'       => $per_page,
				'page'           => $current_page,
				'orderby'        => $orderby,
				'order'          => $order,
				'form_ids'       => $filter_form_ids,
				'issued_through' => $terminal_only ? \FreeFormCertificate\Frontend\CertificateTerminalActivator::table() : '',
				'audience_only'  => $audience_only,
			)
		);

		$this->items = array();
		if ( ! empty( $result['items'] ) ) {
			foreach ( $result['items'] as $item ) {
				$this->items[] = $this->submission_handler->decrypt_submission_data( $item );
			}
		}

		// Batch load form titles to avoid N+1 queries in column_default().
		$this->preload_form_titles();
		// Which rows a terminal issued, in one query (#2968).
		$page_ids           = array_values( array_map( static fn( array $item ): int => (int) ( $item['id'] ?? 0 ), $this->items ) );
		$this->terminal_ids = $terminal_only ? $page_ids : \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository::issued_among( $page_ids );

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => $result['pages'],
			)
		);
	}

	/**
	 * Batch load form titles for all items to avoid N+1 queries.
	 */
	private function preload_form_titles(): void {
		if ( empty( $this->items ) ) {
			return;
		}

		$form_ids = array_unique(
			array_filter(
				array_map(
					function ( $item ) {
						return (int) ( $item['form_id'] ?? 0 );
					},
					$this->items
				)
			)
		);

		if ( empty( $form_ids ) ) {
			return;
		}

		$posts = get_posts(
			array(
				'post_type'      => 'ffc_form',
				'include'        => $form_ids,
				'posts_per_page' => count( $form_ids ),
				'post_status'    => 'any',
			)
		);

		foreach ( $posts as $post ) {
			$this->form_titles_cache[ $post->ID ] = $post->post_title;
		}
	}

	/**
	 * Get views.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$counts  = $this->repository->countByStatus();
		$current = RequestInput::get_get_key( 'status', 'publish' );

		return array(
			'all'              => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				remove_query_arg( 'status' ),
				( 'publish' === $current ? 'current' : '' ),
				__( 'Published', 'ffcertificate' ),
				$counts['publish']
			),
			'trash'            => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				add_query_arg( 'status', 'trash' ),
				( 'trash' === $current ? 'current' : '' ),
				__( 'Trash', 'ffcertificate' ),
				$counts['trash']
			),
			'quiz_in_progress' => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				add_query_arg( 'status', 'quiz_in_progress' ),
				( 'quiz_in_progress' === $current ? 'current' : '' ),
				__( 'Quiz: Retry', 'ffcertificate' ),
				$counts['quiz_in_progress']
			),
			'quiz_failed'      => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				add_query_arg( 'status', 'quiz_failed' ),
				( 'quiz_failed' === $current ? 'current' : '' ),
				__( 'Quiz: Failed', 'ffcertificate' ),
				$counts['quiz_failed']
			),
			// A count cached before #1732 has no key for it yet.
			'quiz_pending'     => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				add_query_arg( 'status', 'quiz_pending' ),
				( 'quiz_pending' === $current ? 'current' : '' ),
				__( 'Quiz: Awaiting Grading', 'ffcertificate' ),
				$counts['quiz_pending'] ?? 0
			),
		);
	}

	/**
	 * No items.
	 *
	 * @return void
	 */
	public function no_items() {
		echo $this->get_empty_state(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- AdminUI::get_empty_state() escapes every value.
	}

	/**
	 * The empty state for the current view: what is empty, and the way out.
	 *
	 * A search or a form filter that matches nothing is a different situation
	 * from a view with nothing in it, so it says so and offers to clear them;
	 * the view itself is left as it is, because it is a tab the reader chose.
	 *
	 * @return string
	 */
	public function get_empty_state(): string {
		$views  = array(
			'publish'          => __( 'Published', 'ffcertificate' ),
			'trash'            => __( 'Trash', 'ffcertificate' ),
			'quiz_in_progress' => __( 'Quiz: Retry', 'ffcertificate' ),
			'quiz_failed'      => __( 'Quiz: Failed', 'ffcertificate' ),
			'quiz_pending'     => __( 'Quiz: Awaiting Grading', 'ffcertificate' ),
		);
		$status = $this->query_state['status'];
		$view   = $views[ $status ] ?? $views['publish'];

		if ( '' !== $this->query_state['search'] || array() !== $this->query_state['form_ids'] ) {
			return AdminUI::get_empty_state(
				array(
					'icon'    => 'filter',
					'title'   => __( 'No submissions match', 'ffcertificate' ),
					/* translators: %s: name of the current view, e.g. "Published" */
					'text'    => sprintf( __( 'Nothing in "%s" matches the current search or form filter.', 'ffcertificate' ), $view ),
					'actions' => array(
						array(
							'label' => __( 'Clear Filter', 'ffcertificate' ),
							'url'   => remove_query_arg( array( 's', 'filter_form_id', 'paged' ) ),
							'icon'  => 'eraser',
						),
					),
				)
			);
		}

		$empty = array(
			'publish'          => array( 'inbox', __( 'No submissions yet', 'ffcertificate' ), __( 'Submissions appear here once someone fills in one of your forms.', 'ffcertificate' ) ),
			'trash'            => array( 'delete', __( 'Trash is empty', 'ffcertificate' ), __( 'Submissions moved to the trash appear here until they are restored or deleted permanently.', 'ffcertificate' ) ),
			'quiz_in_progress' => array( 'sync', __( 'No quiz retries', 'ffcertificate' ), __( 'Participants who failed a quiz and may still try again appear here.', 'ffcertificate' ) ),
			'quiz_failed'      => array( 'error', __( 'No failed quiz attempts', 'ffcertificate' ), __( 'Participants who used every quiz attempt without passing appear here.', 'ffcertificate' ) ),
			'quiz_pending'     => array( 'clock', __( 'Nothing to grade', 'ffcertificate' ), __( 'Quiz attempts with open answers waiting for a grade appear here.', 'ffcertificate' ) ),
		);
		$case  = $empty[ $status ] ?? $empty['publish'];

		return AdminUI::get_empty_state(
			array(
				'icon'  => $case[0],
				'title' => $case[1],
				'text'  => $case[2],
			)
		);
	}

	/**
	 * The bulk bar's extra control (#2486): "Reveal this page", beside Apply.
	 *
	 * The filters left this bar for their own card, {@see self::render_filters()}.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$reveal = \FreeFormCertificate\Core\PiiReveal::page_button( 'ffc_view_certificates_pii' );
		if ( '' !== $reveal ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_button() escapes every value.
			echo '<div class="alignleft actions">' . $reveal . '</div>';
		}
	}

	/**
	 * The filter card (#2486): the forms, the search and Filter / Clear.
	 *
	 * The forms are a checklist in a dialog, since several can be picked; the
	 * card shows how many are, and the dialog's Apply submits the same form.
	 *
	 * @return void
	 */
	public function render_filters(): void {
		// Get all forms ordered by ID descending (newest first).
		$forms = get_posts(
			array(
				'post_type'      => 'ffc_form',
				'posts_per_page' => -1,
				'post_status'    => 'publish',
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display filter parameters.
		$selected_form_ids = array();
		if ( ! empty( $_GET['filter_form_id'] ) ) {
			if ( is_array( $_GET['filter_form_id'] ) ) {
				$selected_form_ids = array_map( 'absint', wp_unslash( $_GET['filter_form_id'] ) );
			} else {
				$selected_form_ids = array( RequestInput::get_get_int( 'filter_form_id' ) );
			}
		}
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
		$search  = \FreeFormCertificate\Core\RequestInput::get_get_string( 's' );
		$origin  = in_array( RequestInput::get_get_key( 'filter_origin' ), array( self::ORIGIN_TERMINAL, self::ORIGIN_AUDIENCE ), true ) ? RequestInput::get_get_key( 'filter_origin' ) : '';
		$status  = \FreeFormCertificate\Core\RequestInput::get_get_key( 'status' );
		$orderby = \FreeFormCertificate\Core\RequestInput::get_get_key( 'orderby' );
		$order   = \FreeFormCertificate\Core\RequestInput::get_get_key( 'order' );

		$filter_count = count( $selected_form_ids );
		$forms_label  = $filter_count > 0
			/* translators: %d: number of forms picked in the filter */
			? sprintf( _n( '%d form', '%d forms', $filter_count, 'ffcertificate' ), $filter_count )
			: __( 'All forms', 'ffcertificate' );
		?>
		<div class="ffc-list-filters">
			<?php if ( '' !== $status ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
			<?php endif; ?>
			<?php if ( '' !== $orderby ) : ?>
				<input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>">
				<input type="hidden" name="order" value="<?php echo esc_attr( $order ); ?>">
			<?php endif; ?>
			<?php if ( ! empty( $forms ) ) : ?>
			<div class="ffc-list-filters__field">
				<span class="ffc-list-filters__label" id="ffc-filter-forms-label"><?php esc_html_e( 'Forms', 'ffcertificate' ); ?></span>
				<?php
				AdminUI::render_button(
					array(
						'label' => $forms_label,
						'icon'  => 'filter',
						'id'    => 'ffc-open-filter-overlay',
						'attrs' => array( 'aria-describedby' => 'ffc-filter-forms-label' ),
					)
				);
				?>
			</div>
			<?php endif; ?>
			<div class="ffc-list-filters__field">
				<label class="ffc-list-filters__label" for="ffc-submissions-origin"><?php esc_html_e( 'Origin', 'ffcertificate' ); ?></label>
				<select id="ffc-submissions-origin" name="filter_origin">
					<option value=""><?php esc_html_e( 'Any', 'ffcertificate' ); ?></option>
					<option value="<?php echo esc_attr( self::ORIGIN_TERMINAL ); ?>"<?php echo self::ORIGIN_TERMINAL === $origin ? ' selected' : ''; ?>><?php esc_html_e( 'Terminal', 'ffcertificate' ); ?></option>
					<option value="<?php echo esc_attr( self::ORIGIN_AUDIENCE ); ?>"<?php echo self::ORIGIN_AUDIENCE === $origin ? ' selected' : ''; ?>><?php esc_html_e( 'Audience event', 'ffcertificate' ); ?></option>
				</select>
			</div>
			<div class="ffc-list-filters__field">
				<label class="ffc-list-filters__label" for="ffc-submissions-search"><?php esc_html_e( 'Search', 'ffcertificate' ); ?></label>
				<input type="search" id="ffc-submissions-search" name="s" class="regular-text" value="<?php echo esc_attr( $search ); ?>">
			</div>
			<div class="ffc-list-filters__actions">
				<?php
				AdminUI::render_button(
					array(
						'label' => __( 'Filter', 'ffcertificate' ),
						'icon'  => 'filter',
						'type'  => 'submit',
					)
				);
				if ( $filter_count > 0 || '' !== $search || '' !== $origin ) {
					AdminUI::render_button(
						array(
							'label' => __( 'Clear', 'ffcertificate' ),
							'icon'  => 'eraser',
							'href'  => remove_query_arg( array( 'filter_form_id', 's', 'filter_origin', 'paged' ) ),
						)
					);
				}
				?>
			</div>
			<?php if ( ! empty( $forms ) ) : ?>
			<!-- Filter Overlay -->
			<div id="ffc-filter-overlay" class="ffc-filter-overlay" style="display: none;">
				<div class="ffc-filter-overlay-backdrop"></div>
				<div class="ffc-filter-overlay-content">
					<div class="ffc-filter-overlay-header">
						<h3><?php esc_html_e( 'Filter by Form', 'ffcertificate' ); ?></h3>
						<?php
						\FreeFormCertificate\Core\Button::render(
							array(
								'label'     => __( 'Close', 'ffcertificate' ),
								'category'  => 'neutral',
								'icon'      => 'cross',
								'icon_only' => true,
								'class'     => 'ffc-filter-overlay-close',
							)
						);
						?>
					</div>
					<div class="ffc-filter-overlay-body">
						<?php
						foreach ( $forms as $form ) :
							$checked = in_array( $form->ID, $selected_form_ids, true ) ? 'checked' : '';
							?>
							<label class="ffc-filter-form-item">
								<input type="checkbox" name="filter_form_id[]" value="<?php echo esc_attr( (string) $form->ID ); ?>" <?php echo $checked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'checked' literal ?>>
								<span class="ffc-filter-form-title"><?php echo esc_html( $form->post_title ); ?></span>
								<span class="ffc-filter-form-id">#<?php echo esc_html( (string) $form->ID ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<div class="ffc-filter-overlay-footer">
						<?php
						AdminUI::render_button(
							array(
								'label'    => __( 'Apply Filter', 'ffcertificate' ),
								'category' => 'primary',
								'icon'     => 'filter',
								'type'     => 'submit',
							)
						);
						AdminUI::render_button(
							array(
								'label' => __( 'Cancel', 'ffcertificate' ),
								'icon'  => 'cross',
								'class' => 'ffc-filter-overlay-close',
							)
						);
						?>
					</div>
				</div>
			</div>
			<?php endif; ?>
		</div>
		<?php
		// Filter overlay logic in ffc-admin.js.
	}
}
