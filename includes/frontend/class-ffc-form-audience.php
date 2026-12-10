<?php
/**
 * FormAudience
 *
 * The certificate form's side of the audience a person declares on it (#3209).
 *
 * @package FreeFormCertificate\Frontend
 * @since 7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks the audience module which groups a form offers, and tells it who joined.
 *
 * The form stores the audiences an operator linked to it in
 * `_ffc_form_config['audiences']` and knows nothing else about them: what a
 * person may pick is the answer to {@see self::FILTER}, and the join is the
 * {@see self::ACTION} the audience module handles, so this module never
 * references that one, as {@see FormInvite} does for invitations.
 *
 * The chosen group travels in the submission's data as a snapshot of its name
 * and of its chain, so `{{audience}}` and `{{audience_path}}` print what was
 * chosen when the certificate was issued, whatever happens to the group later.
 *
 * @phpstan-type Choice array{id: int, name: string, path: list<string>}
 */
final class FormAudience {

	/**
	 * Key of `_ffc_form_config` holding the linked audience ids.
	 *
	 * @var string
	 */
	public const CONFIG_KEY = 'audiences';

	/**
	 * Posted field carrying the chosen group's id.
	 *
	 * @var string
	 */
	public const FIELD = 'ffc_audience';

	/**
	 * Filter answering the groups a form offers:
	 * `( array $choices, int $form_id, list<int> $audience_ids )` returns a
	 * list of `Choice`.
	 *
	 * @var string
	 */
	public const FILTER = 'ffc_form_audience_choices';

	/**
	 * Action asking the audience module to place an account in the chosen
	 * group: `( int $user_id, int $audience_id, int $form_id, int $submission_id )`.
	 *
	 * @var string
	 */
	public const ACTION = 'ffc_form_audience_join';

	/**
	 * Filter answering which of the offered groups an account already holds:
	 * `( array $ids, int $user_id, list<int> $choice_ids )` returns a list of
	 * ids (#3212).
	 *
	 * @var string
	 */
	public const MEMBER_OF_FILTER = 'ffc_form_audience_member_of';

	/**
	 * Data key and placeholder of the chosen group's name.
	 *
	 * @var string
	 */
	public const DATA_NAME = 'audience';

	/**
	 * Data key and placeholder of the chosen group's chain, top level first.
	 *
	 * @var string
	 */
	public const DATA_PATH = 'audience_path';

	/**
	 * Data key of the chosen group's id; the underscore marks a key the
	 * plugin writes itself, as the quiz's are.
	 *
	 * @var string
	 */
	public const DATA_ID = '_audience_id';

	/**
	 * What separates the levels in `{{audience_path}}`.
	 *
	 * @var string
	 */
	public const SEPARATOR = ' › ';

	/**
	 * Key of the form restriction that admits the members of chosen
	 * audiences only (#3210).
	 */
	public const RESTRICTION = 'audience';

	/**
	 * Config key of the audiences a members-only form admits.
	 */
	public const RESTRICTED_KEY = 'restricted_audiences';

	/**
	 * Filter that answers whether an account belongs to any of the given
	 * audiences or to a group below one: `( false, int $user_id, list<int> $audience_ids )`.
	 */
	public const MEMBER_FILTER = 'ffc_form_audience_member';

	/**
	 * Whether a form admits the members of chosen audiences only.
	 *
	 * @param array<string, mixed> $form_config `_ffc_form_config`.
	 * @return bool
	 */
	public static function members_only( array $form_config ): bool {
		$restrictions = isset( $form_config['restrictions'] ) && is_array( $form_config['restrictions'] ) ? $form_config['restrictions'] : array();
		return '1' === (string) ( $restrictions[ self::RESTRICTION ] ?? '' );
	}

	/**
	 * The audiences a members-only form admits, read leniently.
	 *
	 * @param array<string, mixed> $form_config `_ffc_form_config`.
	 * @return list<int>
	 */
	public static function restricted_ids( array $form_config ): array {
		return self::ids( $form_config[ self::RESTRICTED_KEY ] ?? array() );
	}

	/**
	 * Whether an account may submit a form, as far as the audience
	 * restriction goes.
	 *
	 * Membership lives on the account, so a members-only form admits nobody
	 * without one, and nobody at all while it names no audience or no
	 * listener answers (the audience module off): it fails closed, never
	 * open. The answer is the current membership, read now.
	 *
	 * @param int                  $user_id     Account, 0 for none.
	 * @param array<string, mixed> $form_config `_ffc_form_config`.
	 * @return bool
	 */
	public static function admits( int $user_id, array $form_config ): bool {
		if ( ! self::members_only( $form_config ) ) {
			return true;
		}
		$ids = self::restricted_ids( $form_config );
		if ( $user_id <= 0 || array() === $ids ) {
			return false;
		}
		return true === apply_filters( self::MEMBER_FILTER, false, $user_id, $ids ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::MEMBER_FILTER is 'ffc_form_audience_member', prefixed.
	}

	/**
	 * What a members-only form says to whoever it does not admit: never
	 * which audience, so the refusal tells nobody who belongs where.
	 *
	 * @return string
	 */
	public static function refusal(): string {
		return __( 'This form is not available to your account.', 'ffcertificate' );
	}

	/**
	 * The audience ids linked to a form, read leniently.
	 *
	 * @param array<string, mixed> $form_config `_ffc_form_config`.
	 * @return list<int>
	 */
	public static function linked_ids( array $form_config ): array {
		return self::ids( $form_config[ self::CONFIG_KEY ] ?? array() );
	}

	/**
	 * Positive integer ids from a stored list, each once.
	 *
	 * @param mixed $stored Stored value.
	 * @return list<int>
	 */
	private static function ids( $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$ids = array();
		foreach ( $stored as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * The groups a person may pick on a form, as the audience module answers.
	 *
	 * An answer out of shape is dropped entry by entry, so a broken listener
	 * offers fewer groups and never a malformed one.
	 *
	 * @param int                  $form_id     Form ID.
	 * @param array<string, mixed> $form_config `_ffc_form_config`.
	 * @return list<Choice>
	 */
	public static function choices( int $form_id, array $form_config ): array {
		$ids = self::linked_ids( $form_config );
		if ( array() === $ids ) {
			return array();
		}
		$answer = apply_filters( self::FILTER, array(), $form_id, $ids ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is 'ffc_form_audience_choices', prefixed.
		if ( ! is_array( $answer ) ) {
			return array();
		}
		$choices = array();
		foreach ( $answer as $choice ) {
			if ( ! is_array( $choice ) || ! isset( $choice['id'], $choice['name'], $choice['path'] ) || ! is_array( $choice['path'] ) ) {
				continue;
			}
			$id   = (int) $choice['id'];
			$name = (string) $choice['name'];
			if ( $id <= 0 || '' === $name || isset( $choices[ $id ] ) ) {
				continue;
			}
			$path = array();
			foreach ( $choice['path'] as $level ) {
				if ( is_string( $level ) && '' !== $level ) {
					$path[] = $level;
				}
			}
			$choices[ $id ] = array(
				'id'   => $id,
				'name' => $name,
				'path' => array() === $path ? array( $name ) : $path,
			);
		}
		return array_values( $choices );
	}

	/**
	 * The offered group a signed-in person already belongs to, or 0 (#3212).
	 *
	 * Only one: a person in two of the offered groups is asked again, since
	 * the form cannot tell which one this certificate is for. A membership
	 * above the offered level matches nothing, so that person still chooses.
	 *
	 * @param array<int, Choice> $choices {@see self::choices()}.
	 * @param int                $user_id Signed-in account.
	 * @return int
	 */
	public static function current_choice( array $choices, int $user_id ): int {
		if ( $user_id <= 0 || array() === $choices ) {
			return 0;
		}
		$offered = array();
		foreach ( $choices as $choice ) {
			$offered[ $choice['id'] ] = $choice['id'];
		}
		$answer = apply_filters( self::MEMBER_OF_FILTER, array(), $user_id, array_values( $offered ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::MEMBER_OF_FILTER is 'ffc_form_audience_member_of', prefixed.
		if ( ! is_array( $answer ) ) {
			return 0;
		}
		$held = array();
		foreach ( $answer as $id ) {
			if ( is_numeric( $id ) && isset( $offered[ (int) $id ] ) ) {
				$held[ (int) $id ] = (int) $id;
			}
		}
		return 1 === count( $held ) ? (int) reset( $held ) : 0;
	}

	/**
	 * The group picker a form shows, or '' when it offers fewer than two
	 * groups: with one it is picked for the person, with none nobody joins.
	 *
	 * A select, so it works without the script and with any keyboard; the
	 * groups that share a chain sit under it as an option group, so the tree
	 * a person finds their group in reads off the list.
	 *
	 * @param array<int, Choice> $choices  {@see self::choices()}.
	 * @param int                $selected Group drawn as chosen, or 0 (#3212).
	 * @return string
	 */
	public static function field_markup( array $choices, int $selected = 0 ): string {
		if ( count( $choices ) < 2 ) {
			return '';
		}
		$hint_id = self::FIELD . '_hint';
		$options = '';
		$group   = '';
		$open    = false;
		foreach ( $choices as $choice ) {
			$chain = implode( self::SEPARATOR, array_slice( $choice['path'], 0, -1 ) );
			if ( ! $open || $chain !== $group ) {
				$options .= $open && '' !== $group ? '</optgroup>' : '';
				$options .= '' !== $chain ? '<optgroup label="' . esc_attr( $chain ) . '">' : '';
				$group    = $chain;
				$open     = true;
			}
			$options .= '<option value="' . esc_attr( (string) $choice['id'] ) . '"' . ( $selected === $choice['id'] ? ' selected' : '' ) . '>' . esc_html( $choice['name'] ) . '</option>';
		}
		$options .= '' !== $group ? '</optgroup>' : '';

		return '<div class="ffc-form-field ffc-audience-field">'
			. '<label for="' . esc_attr( self::FIELD ) . '">' . esc_html__( 'Your group', 'ffcertificate' ) . ' <span class="ffc-required" aria-hidden="true">*</span></label>'
			. '<select class="ffc-input" name="' . esc_attr( self::FIELD ) . '" id="' . esc_attr( self::FIELD ) . '" required aria-required="true" aria-describedby="' . esc_attr( $hint_id ) . '">'
			. '<option value="">' . esc_html__( 'Select...', 'ffcertificate' ) . '</option>'
			. $options
			. '</select>'
			. '<div class="ffc-field-foot"><p class="ffc-field-hint" id="' . esc_attr( $hint_id ) . '">' . esc_html__( 'Submitting the form joins you to this group.', 'ffcertificate' ) . '</p></div>'
			. '</div>';
	}

	/**
	 * The snapshot a chosen group leaves in the submission's data.
	 *
	 * @param array{id: int, name: string, path: list<string>} $choice The chosen group.
	 * @return array<string, int|string>
	 */
	public static function data( array $choice ): array {
		return array(
			self::DATA_NAME => $choice['name'],
			self::DATA_PATH => implode( self::SEPARATOR, $choice['path'] ),
			self::DATA_ID   => $choice['id'],
		);
	}

	/**
	 * Ask the audience module to place the account in the chosen group.
	 *
	 * @param int $user_id       Account.
	 * @param int $audience_id   Chosen group.
	 * @param int $form_id       Form ID.
	 * @param int $submission_id The certificate's submission.
	 * @return void
	 */
	public static function join( int $user_id, int $audience_id, int $form_id, int $submission_id ): void {
		if ( $user_id <= 0 || $audience_id <= 0 ) {
			return;
		}
		do_action( self::ACTION, $user_id, $audience_id, $form_id, $submission_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::ACTION is 'ffc_form_audience_join', prefixed.
	}
}
