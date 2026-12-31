<?php
/**
 * CertificateSignerSelect
 *
 * The select of one signer position, shared by the form editor and the
 * audience calendar and booking screens (#3357).
 *
 * @package FreeFormCertificate\Core
 * @since   7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints a signer select: the active signers, the position's own one kept
 * even when it was deactivated, and a signer whose account has no RF any
 * more shown disabled with the reason.
 */
final class CertificateSignerSelect {

	/**
	 * Print one select.
	 *
	 * @param array{name: string, id: string, chosen: int, described_by?: string, data?: array<string, string>, disabled?: bool, none_label?: string} $args Select.
	 * @return void
	 */
	public static function render( array $args ): void {
		$chosen    = $args['chosen'];
		$described = $args['described_by'] ?? '';
		$data      = '';
		foreach ( $args['data'] ?? array() as $name => $value ) {
			$data .= ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		printf(
			'<select name="%1$s" id="%2$s" class="ffc-signer-select"%3$s%4$s%5$s>',
			esc_attr( $args['name'] ),
			esc_attr( $args['id'] ),
			'' !== $described ? ' aria-describedby="' . esc_attr( $described ) . '"' : '',
			$data, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each name and value escaped above.
			! empty( $args['disabled'] ) ? ' disabled' : ''
		);
		echo '<option value="0">' . esc_html( $args['none_label'] ?? __( '— No signer —', 'ffcertificate' ) ) . '</option>';
		foreach ( CertificateSigners::all() as $signer ) {
			if ( ! $signer['active'] && $signer['id'] !== $chosen ) {
				continue;
			}
			$name  = CertificateSigners::name( $signer );
			$label = '' !== $signer['role'] ? $name . ' — ' . $signer['role'] : $name;
			$no_rf = $signer['user_id'] > 0 && '' === CertificateSigners::user_rf( $signer['user_id'] );
			if ( $no_rf ) {
				/* translators: %s: signer name and role */
				$label = sprintf( __( '%s (no RF on the profile)', 'ffcertificate' ), $label );
			} elseif ( ! $signer['active'] ) {
				/* translators: %s: signer name and role */
				$label = sprintf( __( '%s (inactive)', 'ffcertificate' ), $label );
			}
			printf(
				'<option value="%1$s"%2$s%3$s>%4$s</option>',
				esc_attr( (string) $signer['id'] ),
				selected( $signer['id'], $chosen, false ),
				disabled( $no_rf && $signer['id'] !== $chosen, true, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}
}
