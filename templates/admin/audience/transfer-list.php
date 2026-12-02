<?php
/**
 * Template: audience transfer list (#1648).
 *
 * Printed by AudienceTransferList::render(); the script fills both columns
 * from the data attributes and posts one hidden input per chosen id.
 *
 * @var string|false $flat_json     Every audience, flattened (JSON).
 * @var string|false $selected_json Chosen ids (JSON).
 * @var string       $field_name    Name of each posted hidden input.
 * @var bool         $required      Whether a submit with nothing chosen is refused.
 * @var bool         $cascade       Whether choosing an audience brings its sub-audiences.
 * @var list<int>    $posted_ids    Chosen ids among the offered audiences, posted as they are until the script runs.
 *
 * @package FreeFormCertificate\Audience
 * @since   6.12.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ffc-transfer-list" data-audiences="<?php echo esc_attr( $flat_json ? $flat_json : '[]' ); ?>" data-selected="<?php echo esc_attr( $selected_json ? $selected_json : '[]' ); ?>" data-field-name="<?php echo esc_attr( $field_name ); ?>"<?php echo $required ? ' data-required="1" data-required-message="' . esc_attr__( 'Select at least one audience.', 'ffcertificate' ) . '"' : ''; ?><?php echo $cascade ? '' : ' data-cascade="0"'; ?>>
	<div class="ffc-transfer-col ffc-transfer-available">
		<div class="ffc-transfer-header"><?php esc_html_e( 'Available', 'ffcertificate' ); ?></div>
		<input type="text" class="ffc-transfer-search" placeholder="<?php esc_attr_e( 'Filter...', 'ffcertificate' ); ?>">
		<div class="ffc-transfer-items"></div>
	</div>
	<div class="ffc-transfer-actions">
		<?php
		// Icon-only (#1904): the label is the accessible name and the tooltip.
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label'     => __( 'Add selected', 'ffcertificate' ),
				'icon'      => 'chevron-right',
				'icon_only' => true,
				'class'     => 'ffc-transfer-add',
			)
		);
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label'     => __( 'Add all', 'ffcertificate' ),
				'icon'      => 'chevrons-right',
				'icon_only' => true,
				'class'     => 'ffc-transfer-add-all',
			)
		);
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label'     => __( 'Remove selected', 'ffcertificate' ),
				'icon'      => 'chevron-left',
				'icon_only' => true,
				'class'     => 'ffc-transfer-remove',
			)
		);
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label'     => __( 'Remove all', 'ffcertificate' ),
				'icon'      => 'chevrons-left',
				'icon_only' => true,
				'class'     => 'ffc-transfer-remove-all',
			)
		);
		?>
	</div>
	<div class="ffc-transfer-col ffc-transfer-selected">
		<div class="ffc-transfer-header"><?php esc_html_e( 'Selected', 'ffcertificate' ); ?></div>
		<div class="ffc-transfer-items"></div>
	</div>
	<div class="ffc-transfer-hidden-inputs">
		<?php
		// The chosen ids post as they are without the script, so a save that
		// runs before it (or without it) keeps the choice instead of emptying it.
		foreach ( $posted_ids as $selected_id ) :
			?>
			<input type="hidden" name="<?php echo esc_attr( $field_name ); ?>" value="<?php echo esc_attr( (string) $selected_id ); ?>">
		<?php endforeach; ?>
	</div>
</div>
