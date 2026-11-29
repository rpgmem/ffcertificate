<?php
/**
 * Template: the page canvas of a visual template: the Edit, Insert, Page and
 * Layers menu beside the page, the keyboard shortcuts and the preview dialog.
 *
 * Moved verbatim from CertTemplateEditor::render_visual_canvas() (#3040),
 * the markup unchanged. The method prepares the values and includes this
 * file, so its locals and `self::` resolve in the method's scope.
 *
 * @var string                               $preview  The test PDF's address.
 * @var string                               $convert  The convert-to-HTML address.
 * @var string                               $list_url The template list's address.
 * @var array<string, array{string, string}> $commands Edit command => label and icon.
 * @var array<string, array{string, string}> $types    Element type => label and icon.
 * @var array<string, array{string, string}> $aligns   Alignment => label and icon.
 * @var array<string, string>                $keys     Key combination => what it does.
 *
 * @package FreeFormCertificate\Admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
		<div class="ffc-visual-editor" data-ffc-visual-editor="ffc_template_layout" hidden>
			<div class="ffc-ve-gate notice notice-info inline" hidden>
				<p>
					<?php esc_html_e( 'Editing the page needs a window at least 1280 pixels wide and a mouse or trackpad. Your changes are kept: widen the window to go on. Meanwhile you can still open the template list or the test PDF.', 'ffcertificate' ); ?>
				</p>
				<p class="ffc-ve-buttons">
					<?php
					\FreeFormCertificate\Core\AdminUI::render_button(
						array(
							'label' => __( 'Template list', 'ffcertificate' ),
							'icon'  => 'list',
							'href'  => $list_url,
						)
					);
					\FreeFormCertificate\Core\AdminUI::render_button(
						array(
							'label' => __( 'Test PDF', 'ffcertificate' ),
							'icon'  => 'eye',
							'href'  => $preview,
							'attrs' => array( 'target' => '_blank' ),
						)
					);
					?>
				</p>
			</div>
			<div class="ffc-ve-workspace">
				<div class="ffc-ve-menu">
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-edit"><?php esc_html_e( 'Edit', 'ffcertificate' ); ?></h3>
						<div class="ffc-ve-buttons">
							<?php
							foreach ( $commands as $command => $button ) {
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'     => $button[0],
										'icon'      => $button[1],
										'icon_only' => true,
										'attrs'     => array( 'data-ffc-ve-cmd' => $command ),
									)
								);
							}
							?>
						</div>
						<p class="description"><?php esc_html_e( 'Copied elements can be pasted into another visual template.', 'ffcertificate' ); ?></p>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-plus"><?php esc_html_e( 'Insert', 'ffcertificate' ); ?></h3>
						<div class="ffc-ve-buttons">
							<?php
							foreach ( $types as $element_type => $button ) {
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'    => $button[0],
										'icon'     => $button[1],
										'category' => 'create',
										'attrs'    => array( 'data-ffc-ve-insert' => $element_type ),
									)
								);
							}
							?>
						</div>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-file"><?php esc_html_e( 'Page', 'ffcertificate' ); ?></h3>
						<p>
							<label for="ffc_ve_orientation"><?php esc_html_e( 'Orientation', 'ffcertificate' ); ?></label>
							<select id="ffc_ve_orientation" data-ffc-ve-orientation>
								<option value="landscape"><?php esc_html_e( 'Landscape', 'ffcertificate' ); ?></option>
								<option value="portrait"><?php esc_html_e( 'Portrait', 'ffcertificate' ); ?></option>
							</select>
						</p>
						<p>
							<label for="ffc_ve_zoom"><?php esc_html_e( 'Zoom', 'ffcertificate' ); ?></label>
							<select id="ffc_ve_zoom" data-ffc-ve-zoom>
								<option value="fit"><?php esc_html_e( 'Fit to screen', 'ffcertificate' ); ?></option>
								<option value="0.5">50%</option>
								<option value="0.75">75%</option>
								<option value="1">100%</option>
							</select>
						</p>
						<p>
							<label><input type="checkbox" data-ffc-ve-snap checked> <?php esc_html_e( 'Snap to a 10 px grid', 'ffcertificate' ); ?></label>
						</p>
						<p>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Preview with sample data', 'ffcertificate' ),
									'icon'  => 'eye',
									'attrs' => array( 'data-ffc-ve-preview' => '1' ),
								)
							);
							?>
						</p>
						<p class="ffc-ve-group-title"><?php esc_html_e( 'Align', 'ffcertificate' ); ?></p>
						<p class="description"><?php esc_html_e( 'One element aligns to the page; several align to each other. Shift-click adds an element to the selection.', 'ffcertificate' ); ?></p>
						<div class="ffc-ve-buttons">
							<?php
							foreach ( $aligns as $align_mode => $button ) {
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'     => $button[0],
										'icon'      => $button[1],
										'icon_only' => true,
										'attrs'     => array( 'data-ffc-ve-align' => $align_mode ),
									)
								);
							}
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label'     => __( 'Distribute horizontally', 'ffcertificate' ),
									'icon'      => 'move',
									'icon_only' => true,
									'attrs'     => array( 'data-ffc-ve-distribute' => 'x' ),
								)
							);
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label'     => __( 'Distribute vertically', 'ffcertificate' ),
									'icon'      => 'grip',
									'icon_only' => true,
									'attrs'     => array( 'data-ffc-ve-distribute' => 'y' ),
								)
							);
							?>
						</div>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-stack-plus"><?php esc_html_e( 'Layers', 'ffcertificate' ); ?></h3>
						<p class="description"><?php esc_html_e( 'The first in the list is in front. Drag to reorder, or use the arrows.', 'ffcertificate' ); ?></p>
						<ul class="ffc-ve-layers"></ul>
					</section>
					<section class="ffc-ve-group">
						<?php
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label'    => __( 'Discard changes', 'ffcertificate' ),
								'icon'     => 'restore',
								'category' => 'caution',
								'attrs'    => array( 'data-ffc-ve-discard' => '1' ),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'Back to the last save. Save with the Update button.', 'ffcertificate' ); ?></p>
						<?php
						\FreeFormCertificate\Core\AdminUI::render_button(
							array(
								'label'    => __( 'Convert to HTML', 'ffcertificate' ),
								'icon'     => 'code',
								'category' => 'caution',
								'href'     => $convert,
								'attrs'    => array(
									'data-confirm'      => __( 'Convert this template to HTML? The page becomes the HTML generated at the last save, edited as code from then on; the visual layout is dropped and cannot be brought back. Forms that use the template keep printing the same document. Save any change first.', 'ffcertificate' ),
									'data-confirm-category' => 'caution',
									'data-confirm-icon' => 'code',
								),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'One way: from then on the template is edited as HTML.', 'ffcertificate' ); ?></p>
					</section>
				</div>
				<div class="ffc-ve-stage">
					<div class="ffc-ve-frame">
						<div class="ffc-ve-page" tabindex="0" role="application" aria-label="<?php esc_attr_e( 'Certificate page. Select an element; the arrow keys move it 1 pixel, with Shift 10, and Delete removes it. The keyboard shortcuts are listed under the page.', 'ffcertificate' ); ?>" aria-describedby="ffc_ve_status"></div>
					</div>
					<p id="ffc_ve_status" class="screen-reader-text" role="status" aria-live="polite" data-ffc-ve-status></p>
					<details class="ffc-ve-keys">
						<summary class="ffc-icon-help"><?php esc_html_e( 'Keyboard shortcuts', 'ffcertificate' ); ?></summary>
						<dl>
							<?php
							foreach ( $keys as $combo => $what ) {
								echo '<dt><kbd>' . esc_html( (string) $combo ) . '</kbd></dt><dd>' . esc_html( $what ) . '</dd>';
							}
							?>
						</dl>
					</details>
				</div>
			</div>
			<dialog class="ffc-ve-preview" aria-labelledby="ffc_ve_preview_title">
				<div class="ffc-ve-preview-header">
					<h2 id="ffc_ve_preview_title"><?php esc_html_e( 'Preview with sample data', 'ffcertificate' ); ?></h2>
					<?php
					\FreeFormCertificate\Core\AdminUI::render_button(
						array(
							'label'     => __( 'Close', 'ffcertificate' ),
							'icon'      => 'cross',
							'icon_only' => true,
							'attrs'     => array( 'data-ffc-ve-preview-close' => '1' ),
						)
					);
					?>
				</div>
				<p class="description"><?php esc_html_e( 'The unsaved layout, drawn by the PDF renderer with sample data: the fit options and the fonts apply as they will print.', 'ffcertificate' ); ?></p>
				<div class="ffc-ve-preview-warnings" data-ffc-ve-preview-warnings></div>
				<p class="ffc-ve-preview-status" role="status" data-ffc-ve-preview-status></p>
				<div class="ffc-ve-preview-body">
					<img class="ffc-ve-preview-page" alt="<?php esc_attr_e( 'Preview of the certificate page', 'ffcertificate' ); ?>" hidden>
				</div>
			</dialog>
		</div>
