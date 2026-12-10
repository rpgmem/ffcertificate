<?php
/**
 * FormPrefill
 *
 * A signed-in person's certificate form starts from what their account holds
 * (#3212): the name, the e-mail, the CPF/RF and every field set to fill from
 * the profile (#2891).
 *
 * @package FreeFormCertificate\Frontend
 * @since   7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills a certificate form from the signed-in account.
 *
 * Unlike an invitation, nothing but the CPF/RF is locked: the name, the
 * e-mail and the profile's answers are a starting point the person may
 * correct. The CPF/RF is drawn masked and posted by nobody, as on a
 * completion link (#2944), because a form is a screen others may see; the
 * submission takes it from the account ({@see Submission\SignedInIdentity}),
 * and links to the account whatever the request carries.
 */
final class FormPrefill {

	/**
	 * The form's fields with the account's values as their defaults.
	 *
	 * @param array<int, array<string, mixed>> $fields  Stored fields.
	 * @param int                              $user_id Signed-in account.
	 * @return array<int, array<string, mixed>>
	 */
	public static function fill_fields( array $fields, int $user_id ): array {
		if ( $user_id <= 0 ) {
			return $fields;
		}
		$person = CertificateFormTarget::person( $user_id );
		$filled = array();
		foreach ( $fields as $i => $field ) {
			$name = (string) ( $field['name'] ?? '' );
			if ( FormInvite::is_name_field( $field ) && '' !== $person['name'] ) {
				$fields[ $i ]['default_value'] = $person['name'];
				$filled[ $name ]               = true;
			} elseif ( FormInvite::is_email_field( $field ) && '' !== $person['email'] ) {
				$fields[ $i ]['default_value'] = $person['email'];
				$filled[ $name ]               = true;
			} elseif ( 'cpf_rf' === $name && '' !== $person['cpf_rf'] ) {
				$fields[ $i ]['default_value'] = FormInvite::masked_identifier( $person['cpf_rf'] );
				$fields[ $i ]['profile_held']  = true;
				$filled[ $name ]               = true;
			}
		}

		$held = FormInvite::pick_profile_values( $fields, CertificateProfileSource::values( $user_id, array_values( $fields ) ) );
		foreach ( $fields as $i => $field ) {
			$name = (string) ( $field['name'] ?? '' );
			if ( '' !== $name && ! isset( $filled[ $name ] ) && isset( $held[ $name ] ) ) {
				$fields[ $i ]['default_value'] = is_array( $held[ $name ] ) ? (string) reset( $held[ $name ] ) : $held[ $name ];
			}
		}

		return $fields;
	}

	/**
	 * The CPF/RF the account holds, digits only, or ''.
	 *
	 * @param int $user_id Signed-in account.
	 * @return string
	 */
	public static function identifier( int $user_id ): string {
		return $user_id > 0 ? CertificateFormTarget::person( $user_id )['cpf_rf'] : '';
	}
}
