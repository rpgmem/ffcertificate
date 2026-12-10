<?php
/**
 * Recruitment Adjutancy Edit Page.
 *
 * Dedicated wp-admin screen reached via the "Edit" row action on the
 * Adjutancies list table:
 *
 *   admin.php?page=ffc-recruitment&tab=adjutancies&action=edit-adjutancy&adjutancy_id=N
 *
 * Adjutancies are catalog rows referenced by both `notice_adjutancy`
 * (notice ↔ adjutancy join) and `classification.adjutancy_id`. Editing
 * is purely about the catalog row's own attributes — slug / name /
 * color — and nothing on this screen cascades into those FK consumers,
 * which keep pointing at the same `id`.
 *
 * Mirrors {@see RecruitmentReasonEditPage} structurally.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.5.7
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adjutancy edit screen renderer + admin-post save handler.
 *
 * @phpstan-import-type AdjutancyRow from RecruitmentAdjutancyReader
 */
final class RecruitmentAdjutancyEditPage {

	private const CAP = 'ffc_manage_recruitment';

	/**
	 * Hook the admin-post save endpoint.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_post_ffc_recruitment_save_adjutancy', array( self::class, 'handle_save' ), 10 );
	}

	/**
	 * Render the edit screen body. Called by RecruitmentAdminPage when
	 * `?action=edit-adjutancy` is detected on the page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Access denied.', 'ffcertificate' ) );
		}

		$adjutancy_id = RequestInput::get_get_int( 'adjutancy_id' );
		$adjutancy    = $adjutancy_id > 0 ? RecruitmentAdjutancyReader::get_by_id( $adjutancy_id ) : null;

		if ( null === $adjutancy ) {
			echo '<h1>' . esc_html__( 'Recruitment', 'ffcertificate' ) . '</h1>';
			\FreeFormCertificate\Core\AdminNotice::render(
				'error',
				esc_html__( 'Adjutancy not found.', 'ffcertificate' )
			);
			\FreeFormCertificate\Core\AdminUI::render_button(
				array(
					'label' => __( 'Back to Adjutancies', 'ffcertificate' ),
					'icon'  => 'chevron-left',
					'href'  => self::back_url(),
				)
			);
			return;
		}

		echo '<h1 class="wp-heading-inline">' . sprintf(
			/* translators: %s — adjutancy name */
			esc_html__( 'Edit adjutancy — %s', 'ffcertificate' ),
			esc_html( (string) $adjutancy->name )
		) . '</h1>';
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label' => __( 'Back to Adjutancies', 'ffcertificate' ),
				'icon'  => 'chevron-left',
				'href'  => self::back_url(),
			)
		);
		echo '<hr class="wp-header-end">';

		self::render_general_section( $adjutancy );
	}

	/**
	 * Section: General editable fields (slug, name, color).
	 *
	 * @param object $adjutancy Adjutancy row.
	 * @phpstan-param AdjutancyRow $adjutancy
	 * @return void
	 */
	private static function render_general_section( object $adjutancy ): void {
		$id           = (int) $adjutancy->id;
		$nonce_action = 'ffc_recruitment_save_adjutancy_' . $id;
		$color        = isset( $adjutancy->color ) && '' !== (string) $adjutancy->color
			? (string) $adjutancy->color
			: RecruitmentAdjutancyReader::DEFAULT_COLOR;

		// One content column with Save in the side column (#2486).
		echo '<div class="ffc-editor"><div class="ffc-editor__main">';
		// One form spans both cards, so Save posts the audiences with the name.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="ffc-adjutancy-form">';
		echo '<input type="hidden" name="action" value="ffc_recruitment_save_adjutancy">';
		echo '<input type="hidden" name="adjutancy_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( $nonce_action );

		echo '<div class="card">';
		echo '<h2 class="ffc-icon-building">' . esc_html__( 'General', 'ffcertificate' ) . '</h2>';
		echo '<div>';

		echo '<table class="form-table"><tbody>';

		echo '<tr><th><label for="ffc-adjutancy-edit-slug">' . esc_html__( 'Slug', 'ffcertificate' ) . '</label></th>';
		echo '<td><input id="ffc-adjutancy-edit-slug" type="text" class="regular-text" value="' . esc_attr( (string) $adjutancy->slug ) . '" readonly disabled>';
		echo '<p class="description">' . esc_html__( 'The slug is locked after creation. URLs (?adjutancy=…) and the CSV import column reference the slug by value, so renaming would break shared links and the next CSV upload. Edit the Name field instead to change the user-facing label.', 'ffcertificate' ) . '</p></td></tr>';

		echo '<tr><th><label for="ffc-adjutancy-edit-name">' . esc_html__( 'Name', 'ffcertificate' ) . '</label></th>';
		echo '<td><input id="ffc-adjutancy-edit-name" type="text" class="regular-text" name="name" value="' . esc_attr( (string) $adjutancy->name ) . '" required></td></tr>';

		echo '<tr><th><label for="ffc-adjutancy-edit-color">' . esc_html__( 'Badge color', 'ffcertificate' ) . '</label></th>';
		echo '<td><input id="ffc-adjutancy-edit-color" type="color" name="color" value="' . esc_attr( $color ) . '">';
		echo ' <code class="ffc-rec-ml-half">' . esc_html( $color ) . '</code>';
		echo '<p class="description">' . esc_html__( 'Background color for the badge on the public shortcode. Accepts #RGB / #RRGGBB / #RRGGBBAA. Bad values fall back to the default.', 'ffcertificate' ) . '</p></td></tr>';

		echo '</tbody></table>';
		echo '</div></div>';

		self::render_audiences_section( $id );
		echo '</form>';

		echo '</div><div class="ffc-editor__side">';
		echo '<div class="card">';
		echo '<h2 class="ffc-icon-save">' . esc_html__( 'Save', 'ffcertificate' ) . '</h2>';
		// Outside the form it posts, so it names the form.
		\FreeFormCertificate\Core\AdminUI::render_save_button(
			__( 'Save adjutancy', 'ffcertificate' ),
			array(
				'value' => __( 'Save adjutancy', 'ffcertificate' ),
				'attrs' => array( 'form' => 'ffc-adjutancy-form' ),
			)
		);
		echo '</div>';
		echo '</div></div>';
	}

	/**
	 * Section: the audiences a hire for this subject joins (#3211). Absent
	 * while the audiences module is off, and the save then keeps the links.
	 *
	 * @param int $adjutancy_id Adjutancy ID.
	 * @return void
	 */
	private static function render_audiences_section( int $adjutancy_id ): void {
		if ( ! \FreeFormCertificate\Core\SettingsReader::module_enabled( 'audiences' ) ) {
			return;
		}
		echo '<div class="card">';
		echo '<h2 class="ffc-icon-users">' . esc_html__( 'Audiences', 'ffcertificate' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A candidate hired for this adjutancy joins these audiences. Leaving the position later keeps them there. With two or more, the person is asked by e-mail to review their groups.', 'ffcertificate' ) . '</p>';
		echo '<input type="hidden" name="ffc_adjutancy_audiences_present" value="1">';
		\FreeFormCertificate\Audience\AudienceTransferList::render( RecruitmentAudienceJoin::audience_ids( $adjutancy_id ), 'audience_ids[]', false, false );
		echo '</div>';
	}

	/**
	 * Admin-post handler for the General save.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Access denied.', 'ffcertificate' ) );
		}
		$adjutancy_id = isset( $_POST['adjutancy_id'] ) ? absint( wp_unslash( (string) $_POST['adjutancy_id'] ) ) : 0;
		check_admin_referer( 'ffc_recruitment_save_adjutancy_' . $adjutancy_id );

		if ( $adjutancy_id <= 0 ) {
			wp_safe_redirect( self::back_url() );
			exit;
		}

		// Slug is locked after creation — see the rendered description.
		// We ignore any tampered $_POST['slug'] and only update the
		// mutable fields. The disabled input in the form doesn't even
		// reach $_POST, but a hostile or out-of-date client could still
		// send one; dropping it from the payload makes the contract
		// explicit at the boundary.
		$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$color = isset( $_POST['color'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['color'] ) ) : '';

		$ok = RecruitmentAdjutancyWriter::update(
			$adjutancy_id,
			array(
				'name'  => $name,
				'color' => $color,
			)
		);

		// The picker posts only while the module is on; its marker tells an
		// emptied picker apart from a form that never drew it.
		if ( isset( $_POST['ffc_adjutancy_audiences_present'] ) && \FreeFormCertificate\Core\SettingsReader::module_enabled( 'audiences' ) ) {
			$audience_ids = isset( $_POST['audience_ids'] ) && is_array( $_POST['audience_ids'] )
				? array_map( 'absint', wp_unslash( $_POST['audience_ids'] ) )
				: array();
			RecruitmentAudienceJoin::save( $adjutancy_id, $audience_ids );
		}

		wp_safe_redirect( self::edit_url( $adjutancy_id, $ok ? 'saved' : 'save-failed' ) );
		exit;
	}

	/**
	 * Build the back-to-adjutancies-list URL.
	 *
	 * @return string
	 */
	private static function back_url(): string {
		return add_query_arg(
			array(
				'page' => RecruitmentAdminPage::PAGE_SLUG,
				'tab'  => 'adjutancies',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Build the edit-adjutancy URL with an optional flash message key.
	 *
	 * @param int    $adjutancy_id Adjutancy ID.
	 * @param string $msg          Flash message key (echoed via `?ffc_msg=`).
	 * @return string
	 */
	private static function edit_url( int $adjutancy_id, string $msg = '' ): string {
		$args = array(
			'page'         => RecruitmentAdminPage::PAGE_SLUG,
			'tab'          => 'adjutancies',
			'action'       => 'edit-adjutancy',
			'adjutancy_id' => $adjutancy_id,
		);
		if ( '' !== $msg ) {
			$args['ffc_msg'] = $msg;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
