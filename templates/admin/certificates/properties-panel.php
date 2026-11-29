<?php
/**
 * Template: the visual editor's properties panel, one set of controls per
 * element type.
 *
 * Moved verbatim from CertTemplateEditor::render_properties_metabox()
 * (#3040), the markup unchanged. The method prepares the values and includes
 * this file, so its locals and `self::` resolve in the method's scope.
 *
 * @var array<string, array<string, string>> $selects The options of each select control.
 * @var list<string>                         $tokens  The tags a text or a data field offers.
 * @var array<string, string>                $fonts   The font choices, value => label.
 *
 * @package FreeFormCertificate\Admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
		<div class="ffc-ve-props" data-ffc-ve-properties>
			<p class="description" data-ffc-ve-props-empty><?php esc_html_e( 'Select an element on the page, or in the Layers list, to change it here.', 'ffcertificate' ); ?></p>
			<div data-ffc-ve-props-form hidden>
				<p class="ffc-ve-props-title" data-ffc-ve-props-title></p>

				<fieldset class="ffc-ve-props-group">
					<legend><?php esc_html_e( 'Position and size (page pixels)', 'ffcertificate' ); ?></legend>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'x', __( 'Left', 'ffcertificate' ), -2000, 2000, 1 );
						self::number_control( 'y', __( 'Top', 'ffcertificate' ), -2000, 2000, 1 );
						self::number_control( 'w', __( 'Width', 'ffcertificate' ), 1, 2000, 1 );
						self::number_control( 'h', __( 'Height', 'ffcertificate' ), 1, 2000, 1 );
						self::number_control( 'rotation', __( 'Rotation (degrees)', 'ffcertificate' ), -360, 360, 1 );
						?>
					</div>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="text">
					<legend><?php esc_html_e( 'Text', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_text"><?php esc_html_e( 'Content', 'ffcertificate' ); ?></label>
					<textarea id="ffc_ve_prop_text" class="ffc-w100" rows="4" data-ffc-ve-prop="text"></textarea>
					<label for="ffc_ve_prop_insert_token"><?php esc_html_e( 'Insert a tag', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_insert_token" class="ffc-w100" data-ffc-ve-insert-token>
						<option value=""><?php esc_html_e( 'Choose a tag to insert…', 'ffcertificate' ); ?></option>
						<?php foreach ( $tokens as $token ) : ?>
							<option value="<?php echo esc_attr( $token ); ?>"><?php echo esc_html( $token ); ?></option>
						<?php endforeach; ?>
					</select>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="field">
					<legend><?php esc_html_e( 'Data field', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_token"><?php esc_html_e( 'Tag', 'ffcertificate' ); ?></label>
					<input type="text" id="ffc_ve_prop_token" class="ffc-w100 code" list="ffc_ve_tokens" data-ffc-ve-prop="token">
					<datalist id="ffc_ve_tokens">
						<?php foreach ( $tokens as $token ) : ?>
							<option value="<?php echo esc_attr( $token ); ?>"></option>
						<?php endforeach; ?>
					</datalist>
					<p class="description"><?php esc_html_e( 'One tag, such as {{name}}. The preview shows it with sample data.', 'ffcertificate' ); ?></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="text field">
					<legend><?php esc_html_e( 'Font', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_font_family"><?php esc_html_e( 'Family', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_font_family" class="ffc-w100" data-ffc-ve-prop="font_family">
						<?php foreach ( $fonts as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description ffc-ve-font-missing" data-ffc-ve-font-missing hidden></p>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'font_size', __( 'Size (px)', 'ffcertificate' ), 4, 300, 1 );
						self::select_control( 'font_weight', __( 'Weight', 'ffcertificate' ), $selects['font_weight'] );
						self::select_control( 'font_style', __( 'Style', 'ffcertificate' ), $selects['font_style'] );
						self::color_control( 'color', __( 'Colour', 'ffcertificate' ) );
						self::select_control( 'align', __( 'Alignment', 'ffcertificate' ), $selects['align'] );
						self::select_control( 'text_transform', __( 'Case', 'ffcertificate' ), $selects['text_transform'] );
						self::number_control( 'letter_spacing', __( 'Letter spacing (px)', 'ffcertificate' ), -20, 100, 0.1 );
						self::number_control( 'line_height', __( 'Line height', 'ffcertificate' ), 0.5, 5, 0.05 );
						?>
					</div>
					<?php self::select_control( 'fit', __( 'Fit', 'ffcertificate' ), $selects['fit'] ); ?>
					<p class="description"><?php esc_html_e( 'Shrinking keeps a long name inside its box; the preview applies it as the PDF does.', 'ffcertificate' ); ?></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="image">
					<legend><?php esc_html_e( 'Image', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_image_source"><?php esc_html_e( 'Source', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_image_source" class="ffc-w100" data-ffc-ve-image-source>
						<option value="media"><?php esc_html_e( 'An image from the Media Library', 'ffcertificate' ); ?></option>
						<option value="signature"><?php esc_html_e( 'Signer 1’s signature', 'ffcertificate' ); ?></option>
						<option value="signature2"><?php esc_html_e( 'Signer 2’s signature', 'ffcertificate' ); ?></option>
						<option value="signature3"><?php esc_html_e( 'Signer 3’s signature', 'ffcertificate' ); ?></option>
					</select>
					<p data-ffc-ve-image-media>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label' => __( 'Choose image', 'ffcertificate' ),
								'icon'  => 'image',
								'attrs' => array( 'data-ffc-ve-choose-image' => '1' ),
							)
						);
						?>
						<span class="description" data-ffc-ve-image-name></span>
					</p>
					<?php self::select_control( 'fit', __( 'Fit', 'ffcertificate' ), $selects['image_fit'], 'image_fit' ); ?>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="qr">
					<legend><?php esc_html_e( 'QR code', 'ffcertificate' ); ?></legend>
					<?php self::number_control( 'margin', __( 'Quiet zone (modules)', 'ffcertificate' ), 0, 10, 1 ); ?>
					<p class="description"><?php esc_html_e( 'The code links to the validation page; its size is the box.', 'ffcertificate' ); ?></p>
					<p class="description" data-ffc-ve-qr-fit aria-live="polite"></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="frame">
					<legend><?php esc_html_e( 'Frame', 'ffcertificate' ); ?></legend>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'border_width', __( 'Thickness (px)', 'ffcertificate' ), 0, 100, 1 );
						self::select_control( 'border_style', __( 'Line', 'ffcertificate' ), $selects['border_style'] );
						self::color_control( 'border_color', __( 'Line colour', 'ffcertificate' ) );
						self::number_control( 'radius', __( 'Corner radius (px)', 'ffcertificate' ), 0, 600, 1 );
						self::color_control( 'fill', __( 'Fill', 'ffcertificate' ) );
						?>
					</div>
					<p><label><input type="checkbox" data-ffc-ve-no-fill> <?php esc_html_e( 'No fill', 'ffcertificate' ); ?></label></p>
					<p><label><input type="checkbox" data-ffc-ve-gradient-on> <?php esc_html_e( 'Gradient', 'ffcertificate' ); ?></label></p>
					<div class="ffc-ve-gradient" data-ffc-ve-gradient hidden>
						<p class="ffc-ve-prop">
							<label for="ffc_ve_gradient_angle"><?php esc_html_e( 'Angle (degrees)', 'ffcertificate' ); ?></label>
							<input type="number" id="ffc_ve_gradient_angle" min="0" max="360" step="1" data-ffc-ve-gradient-angle>
						</p>
						<?php for ( $stop = 0; $stop < 5; $stop++ ) : ?>
							<div data-ffc-ve-gradient-stop="<?php echo esc_attr( (string) $stop ); ?>"><div class="ffc-ve-props-grid">
								<p class="ffc-ve-prop">
									<label for="ffc_ve_gradient_color_<?php echo esc_attr( (string) $stop ); ?>">
										<?php
										/* translators: %d: the colour's number in the gradient, from 1 */
										echo esc_html( sprintf( __( 'Colour %d', 'ffcertificate' ), $stop + 1 ) );
										?>
									</label>
									<input type="color" id="ffc_ve_gradient_color_<?php echo esc_attr( (string) $stop ); ?>" data-ffc-ve-gradient-color>
								</p>
								<p class="ffc-ve-prop">
									<label for="ffc_ve_gradient_at_<?php echo esc_attr( (string) $stop ); ?>"><?php esc_html_e( 'Position (%)', 'ffcertificate' ); ?></label>
									<input type="number" id="ffc_ve_gradient_at_<?php echo esc_attr( (string) $stop ); ?>" min="0" max="100" step="1" data-ffc-ve-gradient-at>
								</p>
							</div>
							<p><label><input type="checkbox" data-ffc-ve-gradient-clear> <?php esc_html_e( 'Transparent', 'ffcertificate' ); ?></label></p>
							</div>
						<?php endfor; ?>
						<p>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label'    => __( 'Add colour', 'ffcertificate' ),
									'icon'     => 'plus',
									'category' => 'create',
									'attrs'    => array( 'data-ffc-ve-gradient-add' => '1' ),
								)
							);
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Remove last colour', 'ffcertificate' ),
									'icon'  => 'minus',
									'attrs' => array( 'data-ffc-ve-gradient-remove' => '1' ),
								)
							);
							?>
						</p>
					</div>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="html">
					<legend><?php esc_html_e( 'HTML block', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_html"><?php esc_html_e( 'Code', 'ffcertificate' ); ?></label>
					<textarea id="ffc_ve_prop_html" class="ffc-w100 code" rows="8" spellcheck="false" data-ffc-ve-prop="html"></textarea>
					<p class="description"><?php esc_html_e( 'Filtered on save like the HTML templates; tags work here too.', 'ffcertificate' ); ?></p>
				</fieldset>
			</div>
		</div>
