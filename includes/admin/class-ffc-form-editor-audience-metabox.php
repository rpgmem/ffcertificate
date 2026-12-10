<?php
/**
 * FormEditorAudienceMetabox
 *
 * The form editor's Audience tab (#3209): the audiences whose groups a
 * certificate form offers to the people who submit it.
 *
 * @package FreeFormCertificate\Admin
 * @since 7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Audience\AudienceFormJoin;
use FreeFormCertificate\Audience\AudienceReader;
use FreeFormCertificate\Audience\AudienceTransferList;
use FreeFormCertificate\Core\Notice;
use FreeFormCertificate\Frontend\FormAudience;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Audience tab and sanitizes what it posts.
 *
 * Only an audience that offers a group may be linked: the picker shows the
 * whole tree as context and locks the rest, and the save keeps only what is
 * linkable. A linked audience that stopped offering a group is named here,
 * and leaves the form on the next save.
 */
final class FormEditorAudienceMetabox {

	/**
	 * Name of each posted audience id.
	 */
	public const FIELD = 'ffc_config[' . FormAudience::CONFIG_KEY . '][]';

	/**
	 * Render the tab's panel.
	 *
	 * @param WP_Post $post Form being edited.
	 * @return void
	 */
	public function render( WP_Post $post ): void {
		$config   = get_post_meta( (int) $post->ID, '_ffc_form_config', true );
		$linked   = FormAudience::linked_ids( is_array( $config ) ? $config : array() );
		$linkable = AudienceFormJoin::linkable_ids();
		$stale    = array_values( array_diff( $linked, $linkable ) );
		?>
		<p class="description"><?php esc_html_e( 'Whoever submits this form joins the group they belong to: a person picks one of the lowest-level groups of the audiences linked here that allow joining on one\'s own, and is joined with the same limit as on the dashboard. With one group on offer, it is picked for them.', 'ffcertificate' ); ?></p>
		<p class="description"><?php esc_html_e( 'The certificate prints the group with {{audience}}, and its chain from the top level with {{audience_path}}.', 'ffcertificate' ); ?></p>
		<?php
		if ( array() !== $stale ) {
			$notice = Notice::render(
				'warning',
				'warning',
				sprintf(
					/* translators: %s: comma-separated audience names */
					__( 'No longer offering a group anyone may join, so left out of this form when it is saved: %s.', 'ffcertificate' ),
					implode( ', ', self::names( $stale ) )
				)
			);
			echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
		}
		if ( array() === $linkable ) {
			$notice = Notice::render(
				'info',
				'info',
				__( 'No audience offers a group yet. Allow joining on one\'s own on a lowest-level group, in a tree not open to its members only, to link it here.', 'ffcertificate' )
			);
			echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
			return;
		}
		AudienceTransferList::render( $linked, self::FIELD, false, false, $linkable );
	}

	/**
	 * The audience ids to store, from what the tab posted: linkable ones only.
	 *
	 * @param array<string, mixed> $posted The posted `ffc_config`.
	 * @return list<int>
	 */
	public static function sanitize( array $posted ): array {
		$ids = FormAudience::linked_ids( $posted );
		if ( array() === $ids ) {
			return array();
		}
		return array_values( array_intersect( $ids, AudienceFormJoin::linkable_ids() ) );
	}

	/**
	 * Names of audiences, by id, in the order given; an audience gone is
	 * named by its id.
	 *
	 * @param array<int, int> $ids Audience ids.
	 * @return list<string>
	 */
	private static function names( array $ids ): array {
		$names = array();
		foreach ( $ids as $id ) {
			$audience = AudienceReader::get_by_id( $id );
			$names[]  = $audience && isset( $audience->name ) ? (string) $audience->name : '#' . $id;
		}
		return $names;
	}
}
