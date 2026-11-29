<?php
/**
 * Recruitment Notice Edit Page — Renderer.
 *
 * View-layer helpers split out of {@see RecruitmentNoticeEditPage} per the
 * sprint S1 god-object refactor (rpgmem/ffcertificate#141). Pure rendering
 * methods: every section/table/script generator the edit screen composes.
 * No behavior changes — all methods kept `static` and called from the
 * EditPage facade exactly as before.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.1.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notice edit screen view-layer helpers.
 *
 * @phpstan-import-type NoticeRow         from RecruitmentNoticeReader
 * @phpstan-import-type ClassificationRow from RecruitmentClassificationRepository
 * @phpstan-import-type ReasonRow         from RecruitmentReasonReader
 * @phpstan-import-type NoticeCallRow     from RecruitmentCallReader
 */
final class RecruitmentNoticeEditPageRenderer {

	/**
	 * The statuses a definitive row can hold, in the order the status
	 * filter lists them (#2245).
	 */
	private const DEFINITIVE_STATUSES = array( 'empty', 'called', 'accepted', 'not_shown', 'hired', 'withdrew' );

	/**
	 * Rows per page of the calls record.
	 */
	private const CALLS_PER_PAGE = 50;

	/**
	 * Section: CSV import — list_type selector targeting the current notice.
	 *
	 * Two paths are surfaced based on the notice's status:
	 *
	 *   - draft / preliminary → `POST /notices/{id}/import` writes to the
	 *     `preview` list_type (the "preliminary list" the operator works
	 *     on before promotion).
	 *   - preliminary → `POST /notices/{id}/promote-preview` with
	 *     `mode=definitive_import` writes to `definitive` and transitions
	 *     the notice to `definitive` in one shot (the §5.1 promote flow).
	 *   - definitive / closed → import is disabled per §5.1; the section
	 *     renders an explanation instead of a form.
	 *
	 * Replaces the per-Candidates-tab CSV form (sprint 6.0.4) which
	 * required an explicit notice picker; living on the edit screen
	 * removes that ambiguity entirely.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_csv_import_section( object $notice ): void {
		$notice_id = (int) $notice->id;
		$status    = (string) $notice->status;
		// The same check the import runs (#2245): the definitive option is
		// offered only where the import would accept it.
		$definitive_block = RecruitmentCsvImporter::definitive_import_block( $notice_id, $status );

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/csv-import-section.php';
	}

	/**
	 * The shortcode that shows this notice on the site, ready to copy (#1646).
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_shortcode_section( object $notice ): void {
		$shortcode = sprintf( '[%s notice="%s"]', RecruitmentPublicShortcode::SHORTCODE_TAG, (string) $notice->code );
		$selector  = '[' . RecruitmentPublicShortcode::SHORTCODE_TAG . ']';

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/shortcode-section.php';
	}

	/**
	 * Section 1: General (code + name + public_columns_config).
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_general_section( object $notice ): void {
		$nonce_action = 'ffc_recruitment_save_notice_' . (int) $notice->id;

		// Pre-render the column-toggles grid (already-escaped HTML) so the
		// template can reference it without reaching back into a private
		// renderer helper.
		$columns_toggles = self::render_columns_toggles( (string) $notice->public_columns_config, (int) $notice->id );

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/general-section.php';
	}

	/**
	 * Render the public_columns_config field as a grid of on/off
	 * checkboxes (one per supported column). The mandatory columns
	 * (rank, name) render as disabled checkboxes pre-checked + a
	 * hidden input with `value=1` so they always survive the save —
	 * disabled inputs don't post their value, but a sibling hidden
	 * field with the same name keeps the boolean true on the server.
	 *
	 * Stored as the same JSON shape `parse_columns_config()` already
	 * consumes, so the public shortcode side needs no change.
	 *
	 * A switchable column saves the moment it flips (#1757).
	 *
	 * @param string $current_json Stored `public_columns_config` JSON.
	 * @param int    $notice_id    Notice id, for the record autosave.
	 * @return string
	 */
	private static function render_columns_toggles( string $current_json, int $notice_id = 0 ): string {
		$labels = self::columns_label_map();

		$decoded = json_decode( $current_json, true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		/**
		 * Defaults from the repository so a brand-new notice with an
		 * empty/invalid stored config still renders the canonical "on"
		 * set instead of every checkbox unchecked.
		 *
		 * @var array<string,bool> $defaults
		 */
		$defaults = (array) json_decode( RecruitmentNoticeReader::DEFAULT_PUBLIC_COLUMNS_CONFIG, true );
		$state    = array_merge( $defaults, $decoded );

		$mandatory = array( 'rank', 'name' );
		// `preview_reason` is rendered in its own dedicated row below
		// the column grid (see render_general_section()) because it's
		// not really a column — it's a per-edital toggle controlling
		// whether the preliminary-list reason text is exposed publicly.
		$rendered_in_grid = static fn( string $key ): bool => 'preview_reason' !== $key;

		$html = '<div class="ffc-recruitment-columns-toggles ffc-rec-columns-grid">';
		foreach ( $labels as $key => $label ) {
			if ( ! $rendered_in_grid( $key ) ) {
				continue;
			}
			$is_mandatory = in_array( $key, $mandatory, true );
			$checked      = $is_mandatory || ! empty( $state[ $key ] );
			$id_attr      = 'ffc-notice-pcc-' . $key;
			$html        .= '<div class="ffc-rec-flex-center-6">';
			if ( $is_mandatory ) {
				// A disabled toggle doesn't post; a hidden sibling pins the
				// value=1 so the save handler always sees the mandatory
				// column as on.
				$html .= '<input type="hidden" name="public_columns[' . esc_attr( $key ) . ']" value="1">';
				$html .= \FreeFormCertificate\Admin\AdminUI::get_toggle(
					array(
						'name'     => 'public_columns[' . $key . ']',
						'id'       => $id_attr,
						'checked'  => true,
						'disabled' => true,
						'label'    => $label,
					)
				);
				$html .= ' <em class="ffc-rec-mandatory-note">(' . esc_html__( 'mandatory', 'ffcertificate' ) . ')</em>';
			} else {
				$html .= \FreeFormCertificate\Admin\AdminUI::get_toggle(
					array(
						'name'    => 'public_columns[' . $key . ']',
						'id'      => $id_attr,
						'checked' => $checked,
						'data'    => \FreeFormCertificate\Core\RecordAutosave::attrs( 'recruitment_notice', $notice_id, $key ),
						'label'   => $label,
					)
				);
			}
			$html .= '</div>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * Display labels for every column the public shortcode supports.
	 * The order here drives the order the toggles render in the grid.
	 *
	 * @return array<string,string>
	 */
	public static function columns_label_map(): array {
		return array(
			'rank'           => __( 'Rank', 'ffcertificate' ),
			'name'           => __( 'Name', 'ffcertificate' ),
			'adjutancy'      => __( 'Adjutancy', 'ffcertificate' ),
			'status'         => __( 'Status', 'ffcertificate' ),
			// Storage key kept as `pcd_badge` for backward compatibility
			// (existing notices' public_columns_config JSON keeps working);
			// surfaced as "Subscription type" because the PCD column on
			// the CSV is a boolean PCD/GERAL flag.
			'pcd_badge'      => __( 'Subscription type (PCD / General)', 'ffcertificate' ),
			'date_to_assume' => __( 'Date to assume', 'ffcertificate' ),
			'time_to_assume' => __( 'Time to assume', 'ffcertificate' ),
			'score'          => __( 'Score', 'ffcertificate' ),
			'time_points'    => __( 'Time points', 'ffcertificate' ),
			'hab_emebs'      => __( 'HAB. EMEBs', 'ffcertificate' ),
			'cpf_masked'     => __( 'CPF (masked)', 'ffcertificate' ),
			'rf_masked'      => __( 'RF (masked)', 'ffcertificate' ),
			'email_masked'   => __( 'Email (masked)', 'ffcertificate' ),
			// Rendered as a dedicated row in render_general_section() rather
			// than inside the column-toggles grid; key kept here so the
			// save handler can iterate it the same way as the others.
			'preview_reason' => __( 'Show preliminary reasons publicly', 'ffcertificate' ),
		);
	}

	/**
	 * Modal copy per (current → target) status transition.
	 *
	 * Returns the title / body / consequence bullets / CTA / style /
	 * optional reason_label that the confirm-modal (ffc-recruitment-admin.js)
	 * renders for each transition. Keys are target statuses; if a target
	 * is missing the form falls back to a plain submit (no modal).
	 *
	 * The `closed` current-state branch wires the reopen reason input
	 * into the modal itself — the inline `<input name="reason">` that
	 * used to sit alongside the buttons is gone.
	 *
	 * @param string $current Current notice status.
	 * @return array<string, array{title:string,body:string,consequences:array<int,string>,cta:string,style:string,reason_label?:string,countdown?:int}>
	 */
	private static function transition_modal_config( string $current ): array {
		if ( 'closed' === $current ) {
			return array(
				'definitive' => array(
					'title'        => __( 'Reopen the closed notice?', 'ffcertificate' ),
					'body'         => __( 'Reopening flips the notice back to `definitive` so calls can resume.', 'ffcertificate' ),
					'consequences' => array(
						__( 'A reopen reason is recorded with this transition.', 'ffcertificate' ),
						__( 'Hired and not_shown classifications stay permanently frozen — they cannot be reopened later.', 'ffcertificate' ),
						__( 'The public shortcode no longer shows the "Notice closed." banner.', 'ffcertificate' ),
					),
					'cta'          => __( 'Reopen notice', 'ffcertificate' ),
					'style'        => 'primary',
					'reason_label' => __( 'Reopen reason (required)', 'ffcertificate' ),
				),
			);
		}

		return array(
			'preliminary' => array(
				'title'        => __( 'Publish preliminary list?', 'ffcertificate' ),
				'body'         => __( 'The notice moves to `preliminary`.', 'ffcertificate' ),
				'consequences' => array(
					__( 'The imported candidate list becomes visible on the public shortcode.', 'ffcertificate' ),
					__( 'Candidates can see their position and any preliminary classification reasons exposed by the column toggles.', 'ffcertificate' ),
				),
				'cta'          => __( 'Publish as preliminary', 'ffcertificate' ),
				'style'        => 'primary',
			),
			'definitive'  => array(
				'title'        => __( 'Promote to definitive?', 'ffcertificate' ),
				'body'         => __( 'The notice moves to `definitive`. The classification list is locked as final.', 'ffcertificate' ),
				'consequences' => array(
					__( 'Calls can be issued from this point on.', 'ffcertificate' ),
					__( 'The public shortcode flips to the "Final classification." banner.', 'ffcertificate' ),
					__( 'Going back to `preliminary` is only possible if no call has been issued yet.', 'ffcertificate' ),
				),
				'cta'          => __( 'Promote to definitive', 'ffcertificate' ),
				'style'        => 'primary',
				// The promote step locks the classification list as final,
				// so the modal adds a forced read pause before the CTA
				// enables (#262), as long as every other confirm (#2078).
				'countdown'    => \FreeFormCertificate\Core\ConfirmCountdown::SECONDS,
			),
			'closed'      => array(
				'title'        => __( 'Close this notice?', 'ffcertificate' ),
				'body'         => __( 'Closing freezes the notice and its calls history.', 'ffcertificate' ),
				'consequences' => array(
					__( 'No new calls, status changes or cancellations can happen while closed.', 'ffcertificate' ),
					__( 'The public shortcode shows the "Notice closed." banner above the list.', 'ffcertificate' ),
					__( 'Reopening later requires a reason and permanently freezes hired/withdrew/not_shown classifications.', 'ffcertificate' ),
				),
				'cta'          => __( 'Close notice', 'ffcertificate' ),
				'style'        => 'destructive',
			),
		);
	}

	/**
	 * Section 2: Status — badge + transition buttons.
	 *
	 * Each button posts to `admin-post.php?action=ffc_recruitment_transition_notice`
	 * with the target status; `handle_transition` validates the nonce
	 * and delegates to `NoticeStateMachine::transition_to`. The state
	 * machine surfaces all the §5.1 guards (zero-calls precondition,
	 * reopen-freeze, etc.) — the UI just enumerates the transitions
	 * theoretically valid from the current state.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @param bool   $can_manage False hides the transitions from a reader who does not manage the notice.
	 * @return void
	 */
	public static function render_status_section( object $notice, bool $can_manage = true ): void {
		$current      = (string) $notice->status;
		$nonce_action = 'ffc_recruitment_transition_notice_' . (int) $notice->id;

		// LOGIC pass — the escaped state badge, the affordance transition
		// set for the current state (minus the prelim → definitive path,
		// surfaced separately), and the per-target confirm-modal copy.
		$status_badge = RecruitmentAdminPage::notice_status_badge( $current );
		// Moving the status is the Manager's (#2245); the Operator sees it.
		$transitions  = $can_manage ? self::resolve_status_transitions( $current ) : array();
		$modal_config = self::transition_modal_config( $current );

		// Special-case the preliminary → definitive transition: it has two
		// paths per §5.1 — snapshot the preview list as definitive, or
		// import a brand-new definitive CSV. Pre-render its dual-path UI
		// (only relevant while preliminary) so the template stays free of
		// the private renderer helper.
		$prelim_options_html = '';
		if ( 'preliminary' === $current && $can_manage ) {
			ob_start();
			self::render_preliminary_to_final_options( $notice, $nonce_action );
			$prelim_options_html = (string) ob_get_clean();
		}

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/status-section.php';
	}

	/**
	 * Render the preliminary → definitive dual-path UI.
	 *
	 * §5.1 promotion has two modes:
	 *   - snapshot — copy the current `preview` list into `definitive`
	 *     (no CSV).
	 *   - definitive_import — upload a brand-new CSV that becomes the
	 *     definitive list.
	 *
	 * If `definitive` rows already exist (from a cycle that went back to
	 * preliminary), both modes replace them (#2245): before, a third path
	 * only flipped the status and kept that list, so a corrected
	 * preliminary list never reached the definitive one.
	 *
	 * @param object $notice       Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @param string $nonce_action Nonce key shared with handle_transition.
	 * @return void
	 */
	private static function render_preliminary_to_final_options( object $notice, string $nonce_action ): void {
		$id               = (int) $notice->id;
		$definitive_count = RecruitmentClassificationRepository::count_for_notice_list( $id, 'definitive' );

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/promote-to-definitive-options.php';
	}

	/**
	 * Section 3: Adjutancies — attached pills + attach selector.
	 *
	 * The same controls that lived inline on the Notices row pre-A1,
	 * relocated to the edit screen. Markup unchanged; the inline
	 * `<script>` handlers move to assets/js/ffc-recruitment-admin.js
	 * in a follow-up so this commit doesn't grow the diff further.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_adjutancies_section( object $notice ): void {
		$notice_id    = (int) $notice->id;
		$adjutancies  = RecruitmentAdjutancyReader::get_all();
		$attached_ids = array_values( RecruitmentNoticeAdjutancyRepository::get_adjutancy_ids_for_notice( $notice_id ) );
		$attached_set = array_flip( $attached_ids );

		$attached_objects = array_values(
			array_filter(
				$adjutancies,
				static function ( $a ) use ( $attached_set ) {
					return isset( $attached_set[ (int) $a->id ] );
				}
			)
		);

		$detached_objects = array_values(
			array_filter(
				$adjutancies,
				static function ( $a ) use ( $attached_set ) {
					return ! isset( $attached_set[ (int) $a->id ] );
				}
			)
		);

		// Attach and detach only while the notice may change them (#2245).
		$editable = RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::ADJUTANCIES, (string) $notice->status );

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/adjutancies-section.php';
	}

	/**
	 * LOGIC pass for {@see render_classifications_section()}: the two
	 * list_type fetches, the authoritative empties-by-adjutancy map, the
	 * default-tab resolution, and the filter read + apply. Returns a struct
	 * the section view consumes — no markup emitted.
	 *
	 * Order mirrors the previous inline body exactly so query counts and the
	 * "empties / has_definitive computed from the UNFILTERED list" invariant
	 * are preserved: fetch preview, fetch definitive, compute empties from the
	 * unfiltered definitive list, derive `has_definitive` from the unfiltered
	 * list, resolve the active tab, then read + apply the filters to both
	 * arrays.
	 *
	 * @param int $notice_id Notice id.
	 * @return array{
	 *     preview: array<int, object>,
	 *     definitive_rows: array<int, object>,
	 *     def_empties_by_adj: array<string, array<int, array{id:int, rank:int}>>,
	 *     active_tab: string,
	 *     filters: array<string, mixed>
	 * }
	 * @phpstan-return array{
	 *     preview: list<ClassificationRow>,
	 *     definitive_rows: list<ClassificationRow>,
	 *     def_empties_by_adj: array<string, array<int, array{id:int, rank:int}>>,
	 *     active_tab: string,
	 *     filters: array<string, mixed>,
	 *     def_status_counts: array<string, int>,
	 *     def_status: string,
	 *     def_total: int
	 * }
	 */
	private static function prepare_classifications_section_data( int $notice_id ): array {
		$preview         = RecruitmentClassificationRepository::get_for_notice( $notice_id, 'preview' );
		$definitive_rows = RecruitmentClassificationRepository::get_for_notice( $notice_id, 'definitive' );

		// Authoritative out-of-order source for the client gate (#Item7):
		// computed from the UNFILTERED, unpaginated definitive list before the
		// filter below narrows $definitive_rows for display. Handed to the JS
		// via the definitive panel's data-ffc-empties attribute so the
		// justification prompt fires regardless of the active filter / page.
		$def_empties_by_adj = self::compute_empties_by_adjutancy( $definitive_rows );

		// Once a definitive list exists for the notice the preview tab
		// becomes mostly archival — operators are working off the
		// definitive ranking. Captured from the unfiltered query so an
		// in-flight filter that happens to zero-out the definitive view
		// doesn't bounce the default back to Preliminary mid-session.
		$has_definitive = ! empty( $definitive_rows );
		// `ffc_cls_tab` is set by pagination links (so reload stays on
		// the same tab) and by the JS tab-switch handler via
		// `history.replaceState`. Falls back to the default-tab rule.
		$tab_override = RequestInput::get_get_key( 'ffc_cls_tab' );
		$active_tab   = in_array( $tab_override, array( 'preliminary', 'definitive' ), true )
			? $tab_override
			: ( $has_definitive ? 'definitive' : 'preliminary' );

		// Mirror the filters available on the Candidates list table —
		// adjutancy / name substring / CPF / RF — so operators can narrow
		// a long classifications list (notices with hundreds of rows) the
		// same way they do on the candidate browser. Filtering is applied
		// uniformly to both Preliminary and Definitive arrays so the
		// search context survives a tab switch.
		$filters         = RecruitmentClassificationFilterManager::read_filters( $notice_id );
		$preview         = RecruitmentClassificationFilterManager::apply_filters( $preview, $filters );
		$definitive_rows = RecruitmentClassificationFilterManager::apply_filters( $definitive_rows, $filters );

		// Per-status counts of the definitive list under the other filters,
		// then the status filter itself (#2245). The counts are taken before
		// the status narrows the list, so every link says what it would show.
		$def_status_counts = array_fill_keys( self::DEFINITIVE_STATUSES, 0 );
		foreach ( $definitive_rows as $row ) {
			$key = (string) $row->status;
			if ( isset( $def_status_counts[ $key ] ) ) {
				++$def_status_counts[ $key ];
			}
		}
		$def_status = RequestInput::get_get_key( 'ffc_cls_status' );
		if ( ! in_array( $def_status, self::DEFINITIVE_STATUSES, true ) ) {
			$def_status = '';
		}
		$def_total = count( $definitive_rows );
		if ( '' !== $def_status ) {
			$definitive_rows = array_values( array_filter( $definitive_rows, static fn( $r ) => $def_status === (string) $r->status ) );
		}

		return array(
			'preview'            => $preview,
			'definitive_rows'    => $definitive_rows,
			'def_empties_by_adj' => $def_empties_by_adj,
			'active_tab'         => $active_tab,
			'filters'            => $filters,
			'def_status_counts'  => $def_status_counts,
			'def_status'         => $def_status,
			'def_total'          => $def_total,
		);
	}

	/**
	 * Section 4: Classifications — preliminary + definitive tabs.
	 *
	 * The two list_type stores get separate sub-tabs (one per list).
	 * The Definitive tab additionally exposes per-row action buttons
	 * (call / mark accepted / mark not_shown / mark hired / mark withdrew / cancel /
	 * reopen) so the operator can drive the §5.2 classification
	 * transitions without leaving the edit screen. Preliminary stays
	 * read-only since per the §5.2 invariant preview rows are always
	 * status='empty'.
	 *
	 * Tab switching is pure CSS-free DOM toggle in the inline JS;
	 * the two `<table>` blocks render in the same `<div>` and the
	 * active one gets `style="display:block"`.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_classifications_section( object $notice ): void {
		$notice_id = (int) $notice->id;

		// LOGIC pass — repository fetches, empties map, default-tab
		// resolution, filter read + apply. View consumes the struct below.
		$data = self::prepare_classifications_section_data( $notice_id );

		$preview            = $data['preview'];
		$definitive_rows    = $data['definitive_rows'];
		$def_empties_by_adj = $data['def_empties_by_adj'];
		$active_tab         = $data['active_tab'];
		$filters            = $data['filters'];

		// Pre-render the private sub-blocks (filter form + the two
		// classification tables) so the template stays free of private
		// renderer helpers.
		ob_start();
		self::render_classification_filters_form( $notice_id, $filters );
		$filters_form_html = (string) ob_get_clean();

		// The screen offers only what the notice's status allows (#2245), the
		// same rules the REST routes enforce: preliminary statuses while the
		// notice is preliminary, calls and outcomes while it is definitive.
		$status = (string) $notice->status;

		ob_start();
		self::render_classifications_table( $preview, false, 'preliminary', RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::PREVIEW_MARKS, $status ) );
		$preliminary_table_html = (string) ob_get_clean();

		ob_start();
		if ( ! empty( $data['definitive_rows'] ) || $data['def_total'] > 0 ) {
			self::render_export_button( $notice_id, 'list' );
		}
		self::render_status_filter( $data['def_status_counts'], $data['def_status'], $data['def_total'] );
		self::render_classifications_table( $definitive_rows, RecruitmentNoticeEditPage::can_call() && RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::CALLS, $status ), 'definitive' );
		$definitive_table_html = (string) ob_get_clean();

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/classifications-section.php';
	}

	/**
	 * The status filter above the definitive list: one link per status with
	 * its count under the other filters, and "All" (#2245).
	 *
	 * @param array<string, int> $counts  Rows per status.
	 * @param string             $current Selected status, or '' for all.
	 * @param int                $total   Rows under the other filters.
	 * @return void
	 */
	private static function render_status_filter( array $counts, string $current, int $total ): void {
		if ( 0 === $total ) {
			return;
		}
		$base  = remove_query_arg( array( 'ffc_cls_status', 'ffc_cls_paged_definitive' ) );
		$base  = add_query_arg( 'ffc_cls_tab', 'definitive', $base );
		$links = array( '' => array( __( 'All', 'ffcertificate' ), $total ) );
		foreach ( $counts as $key => $count ) {
			if ( $count > 0 || $key === $current ) {
				$links[ $key ] = array( RecruitmentAdminPage::classification_status_label( $key ), $count );
			}
		}
		echo '<ul class="ffc-rec-status-filter" aria-label="' . esc_attr__( 'Filter by status', 'ffcertificate' ) . '">';
		foreach ( $links as $key => $link ) {
			$url      = '' === $key ? $base : add_query_arg( 'ffc_cls_status', $key, $base );
			$selected = $key === $current;
			printf(
				'<li><a href="%s"%s>%s <span class="ffc-rec-status-count">(%s)</span></a></li>',
				esc_url( $url ),
				$selected ? ' class="current" aria-current="page"' : '',
				esc_html( $link[0] ),
				esc_html( number_format_i18n( $link[1] ) )
			);
		}
		echo '</ul>';
	}

	/**
	 * Render the filter form sitting above the Preliminary/Definitive
	 * tab strip. Submits via GET so the URL stays shareable; preserves
	 * the page+action+notice_id triple via hidden inputs so the form
	 * lands back on the same edit screen.
	 *
	 * @param int                  $notice_id Notice id.
	 * @param array<string, mixed> $filters   Resolved filter values (echoed back).
	 * @return void
	 */
	private static function render_classification_filters_form( int $notice_id, array $filters ): void {
		$adjutancies  = RecruitmentNoticeAdjutancyRepository::get_adjutancy_ids_for_notice( $notice_id );
		$adj_id       = (int) ( $filters['adjutancy_id'] ?? 0 );
		$query        = (string) ( $filters['query'] ?? '' );
		$cpf          = (string) ( $filters['cpf'] ?? '' );
		$rf           = (string) ( $filters['rf'] ?? '' );
		$subscription = (string) ( $filters['subscription'] ?? '' );
		$status_key   = RequestInput::get_get_key( 'ffc_cls_status' );
		$status_key   = in_array( $status_key, self::DEFINITIVE_STATUSES, true ) ? $status_key : '';

		$reset_url = add_query_arg(
			array(
				'page'      => RecruitmentAdminPage::PAGE_SLUG,
				'action'    => 'edit-notice',
				'notice_id' => $notice_id,
			),
			admin_url( 'admin.php' )
		);

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/classification-filters-form.php';
	}

	/**
	 * LOGIC pass for {@see render_classifications_table()}: pagination math,
	 * bulk candidate/adjutancy fetches, the PCD map and the conditional reason
	 * catalog. Returns a struct the view loop consumes — no markup emitted.
	 *
	 * The query/iteration order here mirrors the previous inline body exactly:
	 * the page slice happens first (so the bulk fetches only touch the visible
	 * page), then the single candidate round-trip feeds both the name and PCD
	 * maps, then the adjutancy slug lookup, and finally — only on the
	 * Preliminary tab — the reason catalog. The per-row adjutancy badge lookup
	 * stays inside the render loop (a separate, intentional per-row call).
	 *
	 * @param array<int, object> $rows         Classification rows (post-filter).
	 * @phpstan-param list<ClassificationRow> $rows
	 * @param bool               $with_actions Whether the Actions column renders.
	 * @param string             $tab_key      `preliminary` or `definitive`.
	 * @return array{
	 *     rows: array<int, object>,
	 *     total: int,
	 *     current_page: int,
	 *     per_page: int,
	 *     candidates: array<int, string>,
	 *     pcd_map: array<int, bool>,
	 *     no_email: array<int, bool>,
	 *     adjutancies: array<int, string>,
	 *     reasons: array<int, object>,
	 *     waiting_ids: list<int>
	 * }
	 * @phpstan-return array{
	 *     rows: list<ClassificationRow>,
	 *     total: int,
	 *     current_page: int,
	 *     per_page: int,
	 *     candidates: array<int, string>,
	 *     pcd_map: array<int, bool>,
	 *     no_email: array<int, bool>,
	 *     adjutancies: array<int, string>,
	 *     reasons: list<ReasonRow>,
	 *     waiting_ids: list<int>
	 * }
	 */
	private static function prepare_classifications_table_data( array $rows, bool $with_actions, string $tab_key ): array {
		// Pagination. Per-page matches the activity log helper so the
		// admin viewport feels consistent across the plugin.
		$per_page     = 50;
		$page_param   = 'ffc_cls_paged_' . $tab_key;
		$total        = count( $rows );
		$total_pages  = (int) max( 1, ceil( $total / $per_page ) );
		$current_page = max( 1, RequestInput::get_get_int( $page_param, 1 ) );
		$current_page = min( $current_page, $total_pages );
		$offset       = ( $current_page - 1 ) * $per_page;
		// Every waiting row under the filters, on every page, for "select all
		// across pages" (#2245).
		$waiting_ids = array();
		foreach ( $rows as $r ) {
			if ( 'empty' === (string) $r->status ) {
				$waiting_ids[] = (int) $r->id;
			}
		}
		$rows = array_slice( $rows, $offset, $per_page );

		// Pre-fetch candidate + adjutancy lookups in a single pass to
		// avoid N+1 inside the render loop.
		$candidate_ids = array_map( static fn( $r ) => (int) $r->candidate_id, $rows );
		$adjutancy_ids = array_map( static fn( $r ) => (int) $r->adjutancy_id, $rows );

		// Bulk-load the full candidate rows once: the `name` map and the
		// e-mail flag below come from one SQL round-trip.
		$candidate_rows = RecruitmentCandidateReader::get_by_ids( array_unique( $candidate_ids ) );
		$candidates     = array();
		$pcd_map        = array();
		$no_email       = array();
		foreach ( $candidate_rows as $cand ) {
			$cid = (int) $cand->id;
			// A call e-mail cannot reach a candidate with no address on file
			// (#2245): the operator is told to contact them another way.
			$no_email[ $cid ]   = '' === (string) ( $cand->email_hash ?? '' );
			$candidates[ $cid ] = (string) ( $cand->name ?? '' );
		}
		// PCD belongs to the row, not to the candidate (#2245); an
		// unrecognised hash reads as GERAL, as the public shortcode does.
		foreach ( $rows as $r ) {
			$pcd_map[ (int) $r->id ] = RecruitmentPcdHasher::row_is_pcd( $r );
		}
		$adjutancies = self::lookup_map( array_unique( $adjutancy_ids ), array( RecruitmentAdjutancyReader::class, 'get_by_id' ), 'slug' );

		// On the Preliminary tab the Status column is always "Waiting"
		// (the §5.2 invariant), so we replace it with the editable
		// preview_status + reason dropdown. The Definitive tab keeps the
		// existing Status badge.
		$is_preview_tab = 'preliminary' === $tab_key;
		$reasons        = $is_preview_tab ? RecruitmentReasonReader::get_all() : array();

		return array(
			'rows'         => $rows,
			'total'        => $total,
			'current_page' => $current_page,
			'per_page'     => $per_page,
			'candidates'   => $candidates,
			'pcd_map'      => $pcd_map,
			'no_email'     => $no_email,
			'adjutancies'  => $adjutancies,
			'reasons'      => $reasons,
			'waiting_ids'  => $waiting_ids,
		);
	}

	/**
	 * Render a classifications table for one list_type.
	 *
	 * When `$with_actions` is true (the Definitive tab), each row gets
	 * an extra Actions column with the legal §5.2 transitions exposed
	 * as buttons. The buttons fire inline `fetch()` calls against
	 * `POST /classifications/{id}/call` and
	 * `PATCH /classifications/{id}/status`.
	 *
	 * @param array<int, object> $rows         Classification rows (post-filter).
	 * @phpstan-param list<ClassificationRow> $rows
	 * @param bool               $with_actions Whether to render the action column.
	 * @param string             $tab_key      `preliminary` or `definitive` — used
	 *                                          to scope the `ffc_cls_paged_<key>`
	 *                                          URL param so each tab paginates
	 *                                          independently.
	 * @param bool               $preview_editable Whether the notice's status takes preliminary status changes.
	 * @return void
	 */
	private static function render_classifications_table( array $rows, bool $with_actions, string $tab_key = 'preliminary', bool $preview_editable = true ): void {
		if ( empty( $rows ) ) {
			echo '<p><em>' . esc_html__( '(no rows)', 'ffcertificate' ) . '</em></p>';
			return;
		}

		// LOGIC pass — pagination math, bulk candidate/adjutancy fetches,
		// PCD map, conditional reason catalog. View consumes the struct below.
		$data = self::prepare_classifications_table_data( $rows, $with_actions, $tab_key );

		$rows         = $data['rows'];
		$total        = $data['total'];
		$current_page = $data['current_page'];
		$per_page     = $data['per_page'];
		$candidates   = $data['candidates'];
		$pcd_map      = $data['pcd_map'];
		$no_email     = $data['no_email'];
		$adjutancies  = $data['adjutancies'];
		$reasons      = $data['reasons'];

		// Bulk-call toolbar (Definitive tab only): selected `empty` rows
		// can be called together via POST /classifications/bulk-call. The
		// REST endpoint enforces atomicity (all-or-nothing per §6) so a
		// race-loss on any single row rolls back the entire batch.
		if ( $with_actions ) {
			self::render_bulk_call_toolbar();
			self::render_select_all_pages( $data['waiting_ids'], $rows );
		}

		// On the Preliminary tab the Status column is always "Waiting"
		// (the §5.2 invariant), so we replace it with the editable
		// preview_status + reason dropdown. The Definitive tab keeps the
		// existing Status badge.
		$is_preview_tab = 'preliminary' === $tab_key;
		$can_manage     = RecruitmentNoticeEditPage::can_manage();
		$can_mark       = $can_manage && $preview_editable;

		// The active call of each row that has one, so Cancel and Reopen name
		// the call they end and the list shows when it was made and for when
		// (#2245). One query for the page, and one for the callers' names.
		$active_calls = $is_preview_tab ? array() : self::active_calls_for( $rows );
		$show_callers = ! $is_preview_tab && RecruitmentNoticeEditPage::can_see_callers();
		$callers      = $show_callers ? self::user_names( array_column( $active_calls, 'created_by' ) ) : array();

		echo '<table class="widefat striped"><thead><tr>';
		if ( $with_actions ) {
			echo '<th class="ffc-rec-col-checkbox"><input type="checkbox" id="ffc-cls-bulk-all" title="' . esc_attr__( 'Select all waiting rows on this page', 'ffcertificate' ) . '"></th>';
		}
		// Candidate carries the adjutancy and the subscription, and Status the
		// call, so the table fits the editor panel (#2486).
		echo '<th>' . esc_html__( 'Rank', 'ffcertificate' ) . '</th>';
		echo '<th>' . esc_html__( 'Candidate', 'ffcertificate' ) . '</th>';
		echo '<th>' . esc_html__( 'Score', 'ffcertificate' ) . '</th>';
		if ( $is_preview_tab ) {
			echo '<th>' . esc_html__( 'Preliminary status', 'ffcertificate' ) . '</th>';
			echo '<th>' . esc_html__( 'Reason', 'ffcertificate' ) . '</th>';
		} else {
			echo '<th>' . esc_html__( 'Status', 'ffcertificate' ) . '</th>';
		}
		if ( $with_actions ) {
			echo '<th>' . esc_html__( 'Actions', 'ffcertificate' ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$candidate_name = $candidates[ (int) $row->candidate_id ] ?? '#' . (int) $row->candidate_id;
			$adjutancy_slug = $adjutancies[ (int) $row->adjutancy_id ] ?? '#' . (int) $row->adjutancy_id;
			// data-cls-* attributes drive the out-of-order detection in
			// render_classification_actions_script(): the JS scans all
			// rows to compute the lowest-rank `empty` row per adjutancy
			// and flags clicks/bulk-selects that skip ahead of it.
			printf(
				'<tr data-cls-id="%d" data-cls-rank="%d" data-cls-adjutancy="%s" data-cls-status="%s">',
				(int) $row->id,
				(int) $row->rank,
				esc_attr( (string) $adjutancy_slug ),
				esc_attr( (string) $row->status )
			);
			if ( $with_actions ) {
				// Only `empty` rows can be bulk-called (the §5.2
				// state-machine guard rejects everything else with
				// race_lost), so the checkbox is rendered disabled
				// otherwise.
				$is_empty = 'empty' === (string) $row->status;
				echo '<td><input type="checkbox" class="ffc-cls-bulk-cb" value="' . esc_attr( (string) $row->id ) . '"' . ( $is_empty ? '' : ' disabled' ) . '></td>';
			}
			echo '<td>' . esc_html( (string) $row->rank ) . '</td>';
			echo '<td>' . esc_html( $candidate_name );
			if ( $with_actions && ( $no_email[ (int) $row->candidate_id ] ?? false ) ) {
				echo ' <span class="ffc-icon-warning ffc-icon-tone-warning ffc-rec-ml-half">' . esc_html__( 'No email — contact manually', 'ffcertificate' ) . '</span>';
			}
			$is_pcd = $pcd_map[ (int) $row->id ] ?? false;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both helpers return escaped HTML.
			echo '<span class="ffc-cls-meta">' . RecruitmentAdminPage::adjutancy_badge( RecruitmentAdjutancyReader::get_by_id( (int) $row->adjutancy_id ) ) . ' ' . RecruitmentPublicShortcodeRenderer::render_subscription_badge( $is_pcd ) . '</span>';
			echo '</td>';
			echo '<td>' . esc_html( (string) $row->score ) . '</td>';
			if ( $is_preview_tab ) {
				$current_preview = isset( $row->preview_status ) ? (string) $row->preview_status : 'empty';
				$current_reason  = isset( $row->preview_reason_id ) ? (int) $row->preview_reason_id : 0;
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped HTML.
				echo '<td>' . self::render_preview_status_select( (int) $row->id, $current_preview, $can_mark ) . '</td>';
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped HTML.
				echo '<td>' . self::render_preview_reason_select( (int) $row->id, $current_preview, $current_reason, $reasons, $can_mark ) . '</td>';
			} else {
				$active = $active_calls[ (int) $row->id ] ?? null;
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped HTML.
				echo '<td>' . RecruitmentAdminPage::classification_status_badge( (string) $row->status );
				if ( null !== $active ) {
					echo '<span class="ffc-cls-meta">' . esc_html(
						sprintf(
							/* translators: %s: date and time the candidate is to assume */
							__( 'To assume: %s', 'ffcertificate' ),
							self::assume_label( $active['date'], $active['time'] )
						)
					) . '</span>';
					$called = $show_callers
						? sprintf(
							/* translators: 1: date and time of the call, 2: user name */
							__( 'Called %1$s by %2$s', 'ffcertificate' ),
							DateFormatter::format_datetime( $active['called_at'] ),
							self::user_label( $callers, $active['created_by'] )
						)
						: sprintf(
							/* translators: %s: date and time of the call */
							__( 'Called %s', 'ffcertificate' ),
							DateFormatter::format_datetime( $active['called_at'] )
						);
					echo '<span class="ffc-cls-meta">' . esc_html( $called ) . '</span>';
				}
				echo '</td>';
			}
			if ( $with_actions ) {
				$call    = $active_calls[ (int) $row->id ] ?? null;
				$actions = self::render_classification_actions(
					(int) $row->id,
					(string) $row->status,
					null === $call ? 0 : $call['id'],
					$can_manage,
					null !== $call && ( $can_manage || get_current_user_id() === $call['created_by'] )
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_classification_actions returns escaped HTML.
				echo '<td class="ffc-cls-actions">' . $actions . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		self::render_classifications_pagination( $tab_key, $total, $current_page, $per_page );

		// The per-row Call / bulk-call / preview-status handlers ship in
		// assets/js/ffc-recruitment-notice-edit.js (frontend-audit Item 10),
		// enqueued + localized by RecruitmentAdminAssetsManager. The markup
		// here only needs the data-* hooks the script reads.
	}

	/**
	 * Pagination strip below a classifications table.
	 *
	 * Outputs WordPress' `paginate_links()` scoped to the tab-specific
	 * `ffc_cls_paged_<tab>` URL parameter, plus a localized
	 * "X candidates" count. Links carry `ffc_cls_tab=<tab>` so reload
	 * lands the operator back on the same tab.
	 *
	 * @param string $tab_key      `preliminary` or `definitive`.
	 * @param int    $total        Total post-filter row count.
	 * @param int    $current_page Currently displayed page (1-indexed).
	 * @param int    $per_page     Page size.
	 * @return void
	 */
	private static function render_classifications_pagination( string $tab_key, int $total, int $current_page, int $per_page ): void {
		$total_pages = (int) ceil( $total / max( 1, $per_page ) );
		$page_param  = 'ffc_cls_paged_' . $tab_key;

		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		echo '<span class="displaying-num">';
		printf(
			/* translators: %s: number of candidate rows */
			esc_html( _n( '%s candidate', '%s candidates', $total, 'ffcertificate' ) ),
			esc_html( number_format_i18n( $total ) )
		);
		echo '</span>';

		if ( $total_pages > 1 ) {
			// `paginate_links` uses the current request URL as base by
			// default; we add `ffc_cls_tab` so the operator lands back on
			// the same tab after the navigation reload.
			$base  = add_query_arg( 'ffc_cls_tab', $tab_key );
			$base  = remove_query_arg( $page_param, $base );
			$links = paginate_links(
				array(
					'base'      => add_query_arg( $page_param, '%#%', $base ),
					'format'    => '',
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
					'total'     => $total_pages,
					'current'   => $current_page,
				)
			);
			echo wp_kses_post( (string) $links );
		}

		echo '</div></div>';
	}

	/**
	 * The calls record of a notice: every call made on it, cancelled ones
	 * included, newest first (#2245). Who made and who cancelled each call is
	 * shown to a WordPress administrator or the module's Administrator tier
	 * only.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_calls_section( object $notice ): void {
		$calls = RecruitmentCallReader::get_for_notice( (int) $notice->id );
		if ( empty( $calls ) ) {
			// The tab is always there (#2370), so an empty record says so.
			echo '<p>' . esc_html__( 'No call has been made on this notice yet.', 'ffcertificate' ) . '</p>';
			return;
		}
		$total        = count( $calls );
		$total_pages  = (int) max( 1, ceil( $total / self::CALLS_PER_PAGE ) );
		$current_page = min( max( 1, RequestInput::get_get_int( 'ffc_calls_paged', 1 ) ), $total_pages );
		$calls        = array_slice( $calls, ( $current_page - 1 ) * self::CALLS_PER_PAGE, self::CALLS_PER_PAGE );

		$show_callers = RecruitmentNoticeEditPage::can_see_callers();
		$can_resend   = current_user_can( 'ffc_call_recruitment' ) || current_user_can( 'ffc_manage_recruitment' );
		$candidates   = array();
		foreach ( RecruitmentCandidateReader::get_by_ids( array_values( array_unique( array_map( static fn( $c ) => (int) $c->candidate_id, $calls ) ) ) ) as $cand ) {
			$candidates[ (int) $cand->id ] = (string) ( $cand->name ?? '' );
		}
		$users = array();
		if ( $show_callers ) {
			$ids = array();
			foreach ( $calls as $call ) {
				$ids[] = (int) $call->created_by;
				$ids[] = (int) ( $call->cancelled_by ?? 0 );
			}
			$users = self::user_names( $ids );
		}

		self::render_export_button( (int) $notice->id, 'calls' );
		echo '<p class="description">' . esc_html(
			$show_callers
				? __( 'Every call made on this notice, newest first, with who made it and who cancelled it.', 'ffcertificate' )
				: __( 'Every call made on this notice, newest first.', 'ffcertificate' )
		) . '</p>';
		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Calls of this notice', 'ffcertificate' ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Called on', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Candidate', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Adjutancy', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Rank', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Date to assume', 'ffcertificate' ) . '</th>';
		if ( $show_callers ) {
			echo '<th scope="col">' . esc_html__( 'Called by', 'ffcertificate' ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Out of order', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'E-mail', 'ffcertificate' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Call', 'ffcertificate' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $calls as $call ) {
			$candidate_id = (int) $call->candidate_id;
			echo '<tr>';
			echo '<td>' . esc_html( DateFormatter::format_datetime( (int) $call->called_at ) ) . '</td>';
			echo '<td>' . esc_html( $candidates[ $candidate_id ] ?? '#' . $candidate_id ) . '</td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped HTML.
			echo '<td>' . RecruitmentAdminPage::adjutancy_badge( RecruitmentAdjutancyReader::get_by_id( (int) $call->adjutancy_id ) ) . '</td>';
			echo '<td>' . esc_html( (string) $call->rank ) . '</td>';
			echo '<td>' . esc_html( self::assume_label( (string) $call->date_to_assume, (string) $call->time_to_assume ) ) . '</td>';
			if ( $show_callers ) {
				echo '<td>' . esc_html( self::user_label( $users, (int) $call->created_by ) ) . '</td>';
			}
			$reason = (string) ( $call->out_of_order_reason ?? '' );
			echo '<td>' . esc_html( '1' === (string) $call->out_of_order ? ( '' !== $reason ? $reason : __( 'Yes', 'ffcertificate' ) ) : '—' ) . '</td>';
			echo '<td>' . self::call_email_state( $call, $can_resend ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- call_email_state() returns escaped HTML.
			echo '<td>' . self::call_state( $call, $show_callers, $users ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- call_state() returns escaped HTML.
			echo '</tr>';
		}
		echo '</tbody></table>';

		if ( $total_pages > 1 ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'      => add_query_arg(
							array(
								'ffc_calls_paged' => '%#%',
								'tab_section'     => 'calls',
							),
							remove_query_arg( 'ffc_calls_paged' )
						),
						'format'    => '',
						'prev_text' => '&laquo;',
						'next_text' => '&raquo;',
						'total'     => $total_pages,
						'current'   => $current_page,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * The notice at a glance, beside the tabs (#2370): its status, how many
	 * adjutancies it takes, the rows of each list and the calls made.
	 *
	 * @param object $notice Notice row.
	 * @phpstan-param NoticeRow $notice
	 * @return void
	 */
	public static function render_summary( object $notice ): void {
		$id = (int) $notice->id;

		echo '<div class="card"><h2 class="ffc-icon-clipboard">' . esc_html__( 'Summary', 'ffcertificate' ) . '</h2><dl class="ffc-facts">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_status_badge() returns escaped HTML.
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Status', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . RecruitmentAdminPage::notice_status_badge( (string) $notice->status ) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Adjutancies', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . esc_html( (string) count( RecruitmentNoticeAdjutancyRepository::get_adjutancy_ids_for_notice( $id ) ) ) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Classifications', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . esc_html(
			sprintf(
				/* translators: 1: rows of the definitive list, 2: rows of the preliminary list */
				__( '%1$d definitive · %2$d preliminary', 'ffcertificate' ),
				RecruitmentClassificationRepository::count_for_notice_list( $id, 'definitive' ),
				RecruitmentClassificationRepository::count_for_notice_list( $id, 'preview' )
			)
		) . '</dd>';
		echo '<dt class="ffc-facts__label">' . esc_html__( 'Calls', 'ffcertificate' ) . '</dt><dd class="ffc-facts__value">' . esc_html( (string) RecruitmentCallReader::count_for_notice( $id ) ) . '</dd>';
		echo '</dl></div>';
	}

	/**
	 * The "Export CSV" button of the definitive list or of the calls record,
	 * for a holder of `ffc_export_recruitment` (#2245). The click runs the
	 * batched export through `ffc-recruitment-notice-edit.js`.
	 *
	 * @param int    $notice_id Notice ID.
	 * @param string $kind      `list` or `calls`.
	 * @return void
	 */
	private static function render_export_button( int $notice_id, string $kind ): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( RecruitmentExportSource::CAP ) ) {
			return;
		}
		echo '<p>';
		\FreeFormCertificate\Core\Button::render(
			array(
				'label' => 'calls' === $kind ? __( 'Export calls (CSV)', 'ffcertificate' ) : __( 'Export definitive list (CSV)', 'ffcertificate' ),
				'icon'  => 'download',
				'attrs' => array(
					'data-ffc-rec-export' => $kind,
					'data-notice-id'      => (string) $notice_id,
				),
			)
		);
		echo '</p>';
	}

	/**
	 * Whether the call's e-mail went out, and when, with Send again for a
	 * call still in force (#2694).
	 *
	 * @param object $call       Call row.
	 * @phpstan-param NoticeCallRow $call
	 * @param bool   $can_resend Whether the user may call candidates.
	 * @return string Escaped HTML.
	 */
	private static function call_email_state( object $call, bool $can_resend ): string {
		$status = (string) ( $call->email_status ?? '' );
		$when   = is_numeric( $call->email_sent_at ?? null ) ? (int) $call->email_sent_at : 0;
		switch ( $status ) {
			case RecruitmentCallMailQueue::STATUS_SENT:
				$out = esc_html_x( 'Sent', 'call e-mail status', 'ffcertificate' );
				break;
			case RecruitmentCallMailQueue::STATUS_NOT_SENT:
				$out = esc_html_x( 'Not sent', 'call e-mail status', 'ffcertificate' );
				break;
			case RecruitmentCallMailQueue::STATUS_QUEUED:
				$out = esc_html_x( 'Waiting to be sent', 'call e-mail status', 'ffcertificate' );
				break;
			default:
				$out = '—';
		}
		if ( $when > 0 ) {
			$out .= '<br><span class="description">' . esc_html( DateFormatter::format_datetime( $when ) ) . '</span>';
		}
		$open = null === $call->cancelled_at
			&& ! RecruitmentCallService::is_past( (string) $call->date_to_assume, (string) $call->time_to_assume );
		if ( $can_resend && $open && RecruitmentCallMailQueue::STATUS_QUEUED !== $status ) {
			$out .= ' ' . self::cls_button( (int) $call->classification_id, 'resend', __( 'Send the e-mail again', 'ffcertificate' ), 'neutral', 'send', (int) $call->id );
		}
		return $out;
	}

	/**
	 * Whether a call is still in force, or when, why and by whom it was
	 * cancelled.
	 *
	 * @param object             $call         Call row.
	 * @phpstan-param NoticeCallRow $call
	 * @param bool               $show_callers Whether to name who cancelled it.
	 * @param array<int, string> $users        Names by user ID.
	 * @return string Escaped HTML.
	 */
	private static function call_state( object $call, bool $show_callers, array $users ): string {
		if ( null === $call->cancelled_at ) {
			return esc_html__( 'Active', 'ffcertificate' );
		}
		$parts = array(
			sprintf(
				/* translators: %s: date and time */
				__( 'Cancelled on %s', 'ffcertificate' ),
				DateFormatter::format_datetime( (int) $call->cancelled_at )
			),
		);
		if ( $show_callers ) {
			$parts[] = sprintf(
				/* translators: %s: user name */
				__( 'by %s', 'ffcertificate' ),
				self::user_label( $users, (int) ( $call->cancelled_by ?? 0 ) )
			);
		}
		$out    = esc_html( implode( ' ', $parts ) );
		$reason = (string) ( $call->cancellation_reason ?? '' );
		if ( '' !== $reason ) {
			$out .= '<br><span class="description">' . esc_html( $reason ) . '</span>';
		}
		return $out;
	}

	/**
	 * Localized labels for the five preview-status enum values.
	 *
	 * @return array<string, string>
	 */
	private static function preview_status_label_map(): array {
		return array(
			'empty'          => __( 'Empty (no decision)', 'ffcertificate' ),
			'denied'         => __( 'Denied', 'ffcertificate' ),
			'granted'        => __( 'Granted', 'ffcertificate' ),
			'appeal_denied'  => __( 'Appeal denied', 'ffcertificate' ),
			'appeal_granted' => __( 'Appeal granted', 'ffcertificate' ),
		);
	}

	/**
	 * Render the preview-status <select> for one preliminary-list row.
	 *
	 * The change handler installed by {@see self::render_preview_status_script()}
	 * PATCHes the row via REST when the operator commits a value.
	 *
	 * @param int    $cls_id   Classification ID.
	 * @param string $current  Current `preview_status` enum value.
	 * @param bool   $editable False for a reader who does not manage the notice.
	 * @return string Already-escaped HTML.
	 */
	private static function render_preview_status_select( int $cls_id, string $current, bool $editable = true ): string {
		$options = self::preview_status_label_map();
		$html    = '<select class="ffc-cls-preview-status" data-cls-id="' . esc_attr( (string) $cls_id ) . '"' . ( $editable ? '' : ' disabled' ) . '>';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Render the per-row reason <select>.
	 *
	 * The dropdown's enabled state, option set, and selected value all
	 * depend on the chosen preview_status: when status is "empty" we
	 * disable the dropdown (no reason can apply); otherwise we list every
	 * reason whose `applies_to` covers the chosen status (or whose
	 * `applies_to` is empty = "applies to all"). The change handler
	 * re-PATCHes the row.
	 *
	 * @param int                $cls_id      Classification ID.
	 * @param string             $current     Current preview_status enum.
	 * @param int                $reason_id   Currently-selected reason id (0 = none).
	 * @param array<int, object> $reasons     Full reason catalog (passed in from the caller to avoid N+1 lookups).
	 * @phpstan-param list<ReasonRow> $reasons
	 * @param bool               $editable    False for a reader who does not manage the notice.
	 * @return string Already-escaped HTML.
	 */
	private static function render_preview_reason_select( int $cls_id, string $current, int $reason_id, array $reasons, bool $editable = true ): string {
		$disabled = ( 'empty' === $current || ! $editable ) ? ' disabled' : '';
		$html     = '<select class="ffc-cls-preview-reason" data-cls-id="' . esc_attr( (string) $cls_id ) . '"' . $disabled . '>';
		$html    .= '<option value="0">' . esc_html__( '— none —', 'ffcertificate' ) . '</option>';
		foreach ( $reasons as $reason ) {
			$applies = RecruitmentReasonReader::decode_applies_to( (string) ( $reason->applies_to ?? '' ) );
			// `data-applies` lets the JS re-filter the options without a
			// round-trip when the operator flips the status dropdown.
			$applies_attr = implode( ',', $applies );
			// On first render, hide options that don't cover the current
			// status. The JS will reveal them as needed when the status
			// changes.
			$visible = 'empty' === $current || in_array( $current, $applies, true );
			$style   = $visible ? '' : 'display:none;';
			$rid     = (int) $reason->id;
			$html   .= '<option value="' . esc_attr( (string) $rid ) . '"'
				. ' data-applies="' . esc_attr( $applies_attr ) . '"'
				. selected( $rid, $reason_id, false )
				. ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' )
				. '>'
				. esc_html( (string) $reason->label )
				. '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Render the bulk-call toolbar above the Definitive classifications
	 * table. Single date+time form that applies to every `empty`-status
	 * row checked in the table; submit hits POST /classifications/bulk-call
	 * which is atomic per §6.
	 *
	 * @return void
	 */
	private static function render_bulk_call_toolbar(): void {
		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/notice-edit/bulk-call-toolbar.php';
	}

	/**
	 * Render the per-row action buttons appropriate for a classification's
	 * current status (the §5.2 state machine).
	 *
	 * Returns escaped HTML — already safe to echo.
	 *
	 * Outcomes are recorded by whoever calls; ending a call (Cancel,
	 * Reopen) by whoever made it or a Manager; undoing a decision only by a
	 * Manager (#2245).
	 *
	 * @param int    $id         Classification ID.
	 * @param string $current    Current status.
	 * @param int    $call_id    The row's active call, or 0 when it has none.
	 * @param bool   $can_manage Whether the user manages the notice.
	 * @param bool   $can_end    Whether the user may end the active call.
	 * @return string
	 */
	private static function render_classification_actions( int $id, string $current, int $call_id = 0, bool $can_manage = true, bool $can_end = true ): string {
		$out = '';
		switch ( $current ) {
			case 'empty':
				$out .= self::cls_button( $id, 'call', __( 'Call', 'ffcertificate' ), 'neutral', 'user-call' );
				break;
			case 'called':
				$out .= self::cls_button( $id, 'accepted', __( 'Mark accepted', 'ffcertificate' ), 'neutral', 'checkmark' );
				$out .= self::cls_button( $id, 'hired', __( 'Mark hired', 'ffcertificate' ), 'neutral', 'user-check' );
				$out .= self::cls_button( $id, 'not_shown', __( 'Mark no-show', 'ffcertificate' ), 'neutral', 'flag' );
				$out .= self::cls_button( $id, 'withdrew', __( 'Mark withdrawn', 'ffcertificate' ), 'neutral', 'user-minus' );
				$out .= $can_end ? self::cls_button( $id, 'cancel', __( 'Cancel call', 'ffcertificate' ), 'caution', 'cross', $call_id ) : '';
				break;
			case 'accepted':
				$out .= self::cls_button( $id, 'hired', __( 'Mark hired', 'ffcertificate' ), 'neutral', 'user-check' );
				$out .= self::cls_button( $id, 'not_shown', __( 'Mark no-show', 'ffcertificate' ), 'neutral', 'flag' );
				$out .= self::cls_button( $id, 'withdrew', __( 'Mark withdrawn', 'ffcertificate' ), 'neutral', 'user-minus' );
				$out .= $can_end ? self::cls_button( $id, 'cancel', __( 'Cancel call', 'ffcertificate' ), 'caution', 'cross', $call_id ) : '';
				break;
			case 'not_shown':
				$out .= $can_end ? self::cls_button( $id, 'reopen', __( 'Reopen (if not frozen)', 'ffcertificate' ), 'caution', 'unlock', $call_id ) : '';
				// Admin override (#Item 8): reset to waiting even when the
				// reopen-freeze would block the plain `reopen` above.
				$out .= $can_manage ? self::cls_button( $id, 'override', __( 'Undo decision (admin)', 'ffcertificate' ), 'caution', 'restore' ) : '';
				break;
			case 'hired':
			case 'withdrew':
				// Terminal under the normal lifecycle — but an admin may undo a
				// realized decision via the audited override (#Item 8): reopens
				// the vacancy and returns the candidate to the waiting queue.
				$out .= $can_manage ? self::cls_button( $id, 'override', __( 'Undo decision (admin)', 'ffcertificate' ), 'caution', 'restore' ) : '';
				break;
		}
		return $out;
	}

	/**
	 * Render a single action button: icon only, the label as its name and
	 * tip, so a row's actions sit on one line in the editor panel (#2486).
	 * `data-cls-action` drives the delegated click handler in
	 * ffc-recruitment-notice-edit.js; each action maps to either a /call POST
	 * (status='empty' → 'called') or a /status PATCH (every other transition).
	 *
	 * @param int    $id       Classification ID.
	 * @param string $action   Action key.
	 * @param string $label    Button label (already i18n'd).
	 * @param string $category A `Core\Button` category.
	 * @param string $icon     A `Core\Icons` class name without `ffc-icon-`.
	 * @param int    $call_id  The call the action ends, or 0.
	 * @return string
	 */
	private static function cls_button( int $id, string $action, string $label, string $category, string $icon, int $call_id = 0 ): string {
		return Button::html(
			array(
				'label'     => $label,
				'category'  => $category,
				'icon'      => $icon,
				'icon_only' => true,
				'class'     => 'ffc-cls-action',
				'attrs'     => array(
					'data-cls-id'     => (string) $id,
					'data-cls-action' => $action,
					'data-call-id'    => $call_id > 0 ? (string) $call_id : null,
				),
			)
		);
	}

	/**
	 * The active call of each row that has one: classification ID → the
	 * call's ID and the user who made it.
	 *
	 * @param array $rows Classification rows on the page.
	 * @phpstan-param list<ClassificationRow> $rows
	 * @return array<int, array{id: int, created_by: int, date: string, time: string, called_at: int}>
	 */
	private static function active_calls_for( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( 'empty' !== (string) $row->status ) {
				$ids[] = (int) $row->id;
			}
		}
		$out = array();
		foreach ( RecruitmentCallReader::get_history_for_classifications( $ids ) as $call ) {
			$cls = (int) $call->classification_id;
			if ( null === $call->cancelled_at && ! isset( $out[ $cls ] ) ) {
				$out[ $cls ] = array(
					'id'         => (int) $call->id,
					'created_by' => (int) $call->created_by,
					'date'       => (string) $call->date_to_assume,
					'time'       => (string) $call->time_to_assume,
					'called_at'  => (int) $call->called_at,
				);
			}
		}
		return $out;
	}

	/**
	 * A call's date and time to assume, in the site's formats. Both are wall
	 * clock values with no time zone.
	 *
	 * @param string $date `Y-m-d`.
	 * @param string $time `H:i:s`.
	 * @return string
	 */
	private static function assume_label( string $date, string $time ): string {
		return trim( DateFormatter::format_wallclock_date( $date ) . ' ' . DateFormatter::format_wallclock_time( $time ) );
	}

	/**
	 * Display names of the given users, by ID, in one query.
	 *
	 * @param array<int|string, int> $ids User IDs.
	 * @return array<int, string>
	 */
	private static function user_names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( get_users(
			array(
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			if ( is_object( $user ) && isset( $user->ID ) ) {
				$out[ (int) $user->ID ] = (string) ( $user->display_name ?? '' );
			}
		}
		return $out;
	}

	/**
	 * A user's display name, or a placeholder for an account that no longer
	 * exists.
	 *
	 * @param array<int, string> $names   Names by ID.
	 * @param int                $user_id User ID.
	 * @return string
	 */
	private static function user_label( array $names, int $user_id ): string {
		if ( isset( $names[ $user_id ] ) && '' !== $names[ $user_id ] ) {
			return $names[ $user_id ];
		}
		return $user_id > 0
			/* translators: %d: user ID */
			? sprintf( __( 'Deleted user #%d', 'ffcertificate' ), $user_id )
			: '—';
	}

	/**
	 * The "select all across pages" prompt of the definitive list (#2245).
	 * Hidden until every waiting row of the page is checked, and printed only
	 * when the filtered list holds waiting rows on other pages.
	 *
	 * @param array<int, int> $waiting_ids Waiting rows under the filters, every page.
	 * @phpstan-param list<int> $waiting_ids
	 * @param array           $page_rows   Rows of the current page.
	 * @phpstan-param list<ClassificationRow> $page_rows
	 * @return void
	 */
	private static function render_select_all_pages( array $waiting_ids, array $page_rows ): void {
		$on_page = 0;
		foreach ( $page_rows as $r ) {
			if ( 'empty' === (string) $r->status ) {
				++$on_page;
			}
		}
		$total = count( $waiting_ids );
		if ( $total <= $on_page ) {
			return;
		}
		echo '<div class="ffc-rec-select-all-pages" data-ffc-waiting-ids="' . esc_attr( (string) wp_json_encode( $waiting_ids ) ) . '" hidden>';
		echo '<span data-ffc-select-all-page>';
		printf(
			/* translators: %s: number of waiting rows on this page */
			esc_html( _n( 'The %s waiting row on this page is selected.', 'All %s waiting rows on this page are selected.', $on_page, 'ffcertificate' ) ),
			esc_html( number_format_i18n( $on_page ) )
		);
		echo ' <button type="button" class="ffc-btn ffc-btn-neutral ffc-icon-checkmark" data-ffc-rec-action="select-all-pages" data-ffc-on="1">';
		printf(
			/* translators: %s: number of waiting rows on every page */
			esc_html( _n( 'Select the %s waiting row on every page', 'Select all %s waiting rows on every page', $total, 'ffcertificate' ) ),
			esc_html( number_format_i18n( $total ) )
		);
		echo '</button></span>';
		echo '<span data-ffc-select-all-every hidden>';
		printf(
			/* translators: %s: number of waiting rows on every page */
			esc_html( _n( 'The %s waiting row on every page is selected.', 'All %s waiting rows on every page are selected.', $total, 'ffcertificate' ) ),
			esc_html( number_format_i18n( $total ) )
		);
		echo ' <button type="button" class="ffc-btn ffc-btn-neutral ffc-icon-cross" data-ffc-rec-action="select-all-pages" data-ffc-on="0">' . esc_html__( 'Clear the selection', 'ffcertificate' ) . '</button>';
		echo '</span></div>';
	}


	/**
	 * Build a {id → field} map by calling a repository getter for each id.
	 *
	 * @param array<int, int> $ids       Unique entity ids.
	 * @param callable        $getter    Repository static method `(int) => ?object`.
	 * @param string          $field     Field name to read off the resolved object.
	 * @return array<int, string>
	 */
	private static function lookup_map( array $ids, callable $getter, string $field ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$row = $getter( $id );
			if ( null !== $row && isset( $row->$field ) ) {
				$out[ $id ] = (string) $row->$field;
			}
		}
		return $out;
	}

	/**
	 * Authoritative out-of-order map for the client gate (#Item7).
	 *
	 * Groups every `empty` classification by adjutancy slug, each list sorted
	 * ascending by rank. The client-side out-of-order detection in
	 * {@see render_classification_actions_script()} previously scanned the
	 * rendered DOM, but that table is both filtered (server-side) and
	 * paginated — so a narrowed view drops the true lower-rank empties and the
	 * called candidate looks like next-in-queue, skipping the justification
	 * prompt. This map is built from the full, unfiltered/unpaginated
	 * definitive list (the same queue the server's `find_lowest_rank_empty`
	 * enforces) and handed to the JS via the panel's `data-ffc-empties`
	 * attribute. Keyed by slug to match the rows' `data-cls-adjutancy`.
	 *
	 * @param array<int, object> $rows Definitive-list classification rows.
	 * @phpstan-param list<ClassificationRow> $rows
	 * @return array<string, array<int, array{id:int, rank:int}>>
	 */
	private static function compute_empties_by_adjutancy( array $rows ): array {
		$empties = array_filter( $rows, static fn( $r ) => 'empty' === (string) $r->status );
		if ( empty( $empties ) ) {
			return array();
		}

		$adj_ids = array_map( static fn( $r ) => (int) $r->adjutancy_id, $empties );
		$slugs   = self::lookup_map( array_unique( $adj_ids ), array( RecruitmentAdjutancyReader::class, 'get_by_id' ), 'slug' );

		$map = array();
		foreach ( $empties as $r ) {
			$slug           = $slugs[ (int) $r->adjutancy_id ] ?? '#' . (int) $r->adjutancy_id;
			$map[ $slug ][] = array(
				'id'   => (int) $r->id,
				'rank' => (int) $r->rank,
			);
		}

		foreach ( $map as &$list ) {
			usort( $list, static fn( $a, $b ) => $a['rank'] <=> $b['rank'] );
		}
		unset( $list );

		return $map;
	}

	/**
	 * Allowed transitions from `$current` per §5.1.
	 *
	 * The state machine still enforces the runtime guards (zero-calls,
	 * reopen-freeze, etc.); this map is for UI affordance only.
	 *
	 * @param string $current Current notice status.
	 * @return array<string, string> map of target_status => label.
	 */
	private static function transitions_from( string $current ): array {
		switch ( $current ) {
			case 'draft':
				return array( 'preliminary' => __( 'Move to preliminary', 'ffcertificate' ) );
			case 'preliminary':
				// No way back to draft (#2245): the state machine has no such
				// edge, because reaching preliminary already published the
				// list and queued the candidates' accounts.
				return array(
					'definitive' => __( 'Promote to definitive', 'ffcertificate' ),
				);
			case 'definitive':
				return array(
					'preliminary' => __( 'Back to preliminary (zero-calls only)', 'ffcertificate' ),
					'closed'      => __( 'Close', 'ffcertificate' ),
				);
			case 'closed':
				return array(
					'definitive' => __( 'Reopen (closed → definitive)', 'ffcertificate' ),
				);
			default:
				return array();
		}
	}

	/**
	 * LOGIC pass for {@see render_status_section()}: the transition affordance
	 * set actually offered as buttons for the current state. Identical to
	 * {@see transitions_from()} except the prelim → definitive path is dropped
	 * on the `preliminary` state, since that transition is rendered separately
	 * by {@see render_preliminary_to_final_options()} above the button strip.
	 *
	 * @param string $current Current notice status.
	 * @return array<string, string> map of target_status => label.
	 */
	private static function resolve_status_transitions( string $current ): array {
		$transitions = self::transitions_from( $current );

		if ( 'preliminary' === $current ) {
			// Already rendered the prelim → definitive controls above; here we
			// only need the back-to-draft path.
			unset( $transitions['definitive'] );
		}

		return $transitions;
	}
}
