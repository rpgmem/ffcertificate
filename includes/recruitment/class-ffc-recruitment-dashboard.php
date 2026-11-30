<?php
/**
 * Recruitment Dashboard
 *
 * The page the Recruitment menu opens on (#2486): the counts an operator
 * checks first, one card per section with what it holds and a button to
 * open it, and a side column with what needs action — the presentations of
 * the next seven days and the calls whose presentation date has passed.
 *
 * Every figure is a count over the plugin's own tables, read by
 * {@see RecruitmentDashboardQuery}; nothing personal is read, so the page
 * needs no more than the recruitment view capability.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.44.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Recruitment dashboard; its figures come from
 * {@see RecruitmentDashboardQuery} (#3049).
 */
final class RecruitmentDashboard {

	/** Days ahead the presentations are counted over, today included. */
	public const UPCOMING_DAYS = 7;

	/**
	 * Render the dashboard.
	 *
	 * @return void
	 */
	public static function render(): void {
		$stats    = RecruitmentDashboardQuery::stats( (string) wp_date( 'Y-m-d' ) );
		$can_edit = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_recruitment' );
		$reasons  = RecruitmentAdminPage::can_view_reasons();
		$settings = RecruitmentAdminPage::can_view_settings();

		include FFC_PLUGIN_DIR . 'templates/admin/recruitment/admin-page/dashboard.php';

		if ( $can_edit ) {
			RecruitmentAdminPageRenderer::render_create_notice_form();
		}
	}
}
