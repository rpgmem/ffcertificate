<?php
/**
 * AudienceFormJoin
 *
 * The audience module's side of the group a person declares on a certificate
 * form (#3209).
 *
 * @package FreeFormCertificate\Audience
 * @since   7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers which groups a form offers, and places an account in the chosen one.
 *
 * Hooked on the two names {@see \FreeFormCertificate\Frontend\FormAudience}
 * declares, repeated here as literals so this module does not reference that
 * one, as {@see AudienceFormInviteResolver} does.
 *
 * What a form offers is the lowest level only: every active group at or under
 * a linked audience that has no active group under it, allows self-join and
 * sits in a tree open to everyone. Joining one never takes the person past
 * the self-join limit; a person at the limit keeps their groups and is asked
 * by e-mail to review them on the dashboard. A person in an ancestor of the
 * chosen group moves down to it: the ancestor membership is replaced, so the
 * person ends at the lowest level whoever placed them higher.
 *
 * @phpstan-import-type AudienceRow from AudienceReader
 */
final class AudienceFormJoin {

	/**
	 * Filter the form asks for its groups.
	 *
	 * @var string
	 */
	public const FILTER = 'ffc_form_audience_choices';

	/**
	 * Action the form fires once its certificate exists.
	 *
	 * @var string
	 */
	public const ACTION = 'ffc_form_audience_join';

	/**
	 * Filter a members-only form asks whether an account may submit (#3210).
	 *
	 * @var string
	 */
	public const MEMBER_FILTER = 'ffc_form_audience_member';

	/**
	 * Filter the form asks which offered groups an account holds (#3212).
	 *
	 * @var string
	 */
	public const MEMBER_OF_FILTER = 'ffc_form_audience_member_of';

	/**
	 * The account joined the chosen group.
	 *
	 * @var string
	 */
	public const JOINED = 'joined';

	/**
	 * The account already belonged to the chosen group.
	 *
	 * @var string
	 */
	public const ALREADY = 'already';

	/**
	 * The self-join limit kept the account out.
	 *
	 * @var string
	 */
	public const LIMIT = 'limit';

	/**
	 * The group stopped being on offer between the form and the join.
	 *
	 * @var string
	 */
	public const REFUSED = 'refused';

	/**
	 * Hook the three names.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( self::FILTER, array( self::class, 'filter_choices' ), 10, 3 );
		add_action( self::ACTION, array( self::class, 'handle_join' ), 10, 4 );
		add_filter( self::MEMBER_FILTER, array( self::class, 'filter_member' ), 10, 3 );
		add_filter( self::MEMBER_OF_FILTER, array( self::class, 'filter_member_of' ), 10, 3 );
	}

	/**
	 * Filter callback: whether an account may submit a members-only form.
	 *
	 * @param mixed $is_member    What earlier listeners answered.
	 * @param mixed $user_id      Account.
	 * @param mixed $audience_ids The audiences the form admits.
	 * @return bool
	 */
	public static function filter_member( $is_member, $user_id, $audience_ids ): bool {
		if ( true === $is_member ) {
			return true;
		}
		if ( ! is_array( $audience_ids ) ) {
			return false;
		}
		return self::is_member( (int) $user_id, array_values( array_map( 'intval', $audience_ids ) ) );
	}

	/**
	 * Whether an account belongs to any of the audiences or to a group below
	 * one, now: a member of a subgroup passes a restriction set on its
	 * parent, and never the reverse.
	 *
	 * @param int             $user_id      Account.
	 * @param array<int, int> $audience_ids Audiences.
	 * @return bool
	 */
	public static function is_member( int $user_id, array $audience_ids ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$ids = AudienceReader::with_descendants( $audience_ids );
		if ( array() === $ids ) {
			return false;
		}
		return array() !== AudienceReader::membership_rows_in( $user_id, $ids );
	}

	/**
	 * Filter callback: the offered groups the account belongs to (#3212).
	 *
	 * @param mixed $ids        What earlier listeners answered.
	 * @param mixed $user_id    Account.
	 * @param mixed $choice_ids Offered group ids.
	 * @return list<int>|mixed
	 */
	public static function filter_member_of( $ids, $user_id, $choice_ids ) {
		if ( ! is_array( $choice_ids ) || (int) $user_id <= 0 ) {
			return $ids;
		}
		$choice_ids = array_values( array_filter( array_map( 'intval', $choice_ids ) ) );
		if ( array() === $choice_ids ) {
			return $ids;
		}
		$held = array();
		foreach ( AudienceReader::membership_rows_in( (int) $user_id, $choice_ids ) as $row ) {
			$held[] = (int) $row['id'];
		}
		return $held;
	}

	/**
	 * Filter callback: the groups a form offers.
	 *
	 * @param mixed $choices      What earlier listeners answered.
	 * @param mixed $form_id      Form ID.
	 * @param mixed $audience_ids Linked audience ids.
	 * @return list<array{id: int, name: string, path: list<string>}>|mixed
	 */
	public static function filter_choices( $choices, $form_id, $audience_ids ) {
		unset( $form_id );
		if ( ! is_array( $audience_ids ) ) {
			return $choices;
		}
		return self::choices( array_values( array_map( 'intval', $audience_ids ) ) );
	}

	/**
	 * Action callback: place the account in the chosen group.
	 *
	 * @param mixed $user_id       Account.
	 * @param mixed $audience_id   Chosen group.
	 * @param mixed $form_id       Form ID.
	 * @param mixed $submission_id The certificate's submission.
	 * @return void
	 */
	public static function handle_join( $user_id, $audience_id, $form_id, $submission_id ): void {
		self::join( (int) $user_id, (int) $audience_id, (int) $form_id, (int) $submission_id );
	}

	/**
	 * The lowest-level groups at or under the given audiences that a person
	 * may join on their own, each with its chain from the top level down.
	 *
	 * @param array<int, int> $audience_ids Linked audiences.
	 * @return list<array{id: int, name: string, path: list<string>}>
	 */
	public static function choices( array $audience_ids ): array {
		$nodes = self::active_nodes();
		$open  = array();
		foreach ( $audience_ids as $audience_id ) {
			if ( ! isset( $nodes[ $audience_id ] ) ) {
				continue;
			}
			foreach ( self::leaves( $audience_id, $nodes ) as $leaf_id ) {
				if ( isset( $open[ $leaf_id ] ) || ! self::offered( $leaf_id, $nodes ) ) {
					continue;
				}
				$open[ $leaf_id ] = array(
					'id'   => $leaf_id,
					'name' => $nodes[ $leaf_id ]['name'],
					'path' => self::path( $leaf_id, $nodes ),
				);
			}
		}
		return array_values( $open );
	}

	/**
	 * The active audiences a form may link: those that offer at least one
	 * group, which is a group a person may join on their own with no active
	 * group under it, and every audience above one.
	 *
	 * @return list<int>
	 */
	public static function linkable_ids(): array {
		$nodes    = self::active_nodes();
		$linkable = array();
		foreach ( $nodes as $id => $node ) {
			if ( array() !== $node['children'] || ! self::offered( $id, $nodes ) ) {
				continue;
			}
			$seen = array();
			while ( isset( $nodes[ $id ] ) && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ]     = true;
				$linkable[ $id ] = $id;
				$id              = $nodes[ $id ]['parent'];
			}
		}
		return array_values( $linkable );
	}

	/**
	 * Place an account in the chosen group.
	 *
	 * @param int $user_id       Account.
	 * @param int $audience_id   Chosen group.
	 * @param int $form_id       Form ID.
	 * @param int $submission_id The certificate's submission.
	 * @return string One of the outcome constants.
	 */
	public static function join( int $user_id, int $audience_id, int $form_id, int $submission_id ): string {
		$nodes = self::active_nodes();
		if ( $user_id <= 0 || ! isset( $nodes[ $audience_id ] ) || array() !== $nodes[ $audience_id ]['children'] || ! self::offered( $audience_id, $nodes ) ) {
			return self::REFUSED;
		}
		if ( AudienceReader::is_member( $audience_id, $user_id ) ) {
			return self::ALREADY;
		}

		$ancestor_ids = array_values( array_diff( AudienceReader::get_ancestor_ids( $audience_id ), array( $audience_id ) ) );
		$held         = array() === $ancestor_ids ? array() : AudienceReader::membership_rows_in( $user_id, $ancestor_ids );
		$freed        = 0;
		foreach ( $held as $row ) {
			if ( 1 === (int) ( $row['allow_self_join'] ?? 0 ) ) {
				++$freed;
			}
		}

		$context = array(
			'audience_id'   => $audience_id,
			'form_id'       => $form_id,
			'submission_id' => $submission_id,
		);

		if ( AudienceQueryService::count_user_self_join_memberships( $user_id ) - $freed + 1 > AudienceSelfJoinLimit::get() ) {
			ActivityLog::log( 'audience_form_join_limited', ActivityLog::LEVEL_INFO, $context, $user_id );
			AudienceGroupsReviewMail::send( $user_id, AudienceGroupsReviewMail::REASON_LIMIT );
			return self::LIMIT;
		}

		$replaced = array();
		foreach ( $held as $row ) {
			$ancestor_id = (int) ( $row['id'] ?? 0 );
			if ( $ancestor_id > 0 && AudienceWriter::remove_member( $ancestor_id, $user_id ) ) {
				$replaced[] = $ancestor_id;
			}
		}
		AudienceWriter::add_member( $audience_id, $user_id );

		ActivityLog::log( 'audience_form_joined', ActivityLog::LEVEL_INFO, $context + array( 'replaced' => $replaced ), $user_id );
		return self::JOINED;
	}

	/**
	 * Every active audience by id, with its parent, name, flags and the ids
	 * of its active children.
	 *
	 * @return array<int, array{parent: int, name: string, self_join: bool, children: list<int>}>
	 */
	private static function active_nodes(): array {
		$nodes = array();
		foreach ( AudienceReader::get_all( array( 'status' => 'active' ) ) as $row ) {
			$nodes[ (int) $row->id ] = array(
				'parent'    => (int) ( $row->parent_id ?? 0 ),
				'name'      => (string) $row->name,
				'self_join' => 1 === (int) ( $row->allow_self_join ?? 0 ),
				'children'  => array(),
			);
		}
		foreach ( $nodes as $id => $node ) {
			if ( isset( $nodes[ $node['parent'] ] ) ) {
				$nodes[ $node['parent'] ]['children'][] = $id;
			}
		}
		return $nodes;
	}

	/**
	 * The groups with no active group under them, at or under an audience,
	 * in the order the tree draws them.
	 *
	 * @param int                                                                                $audience_id Audience.
	 * @param array<int, array{parent: int, name: string, self_join: bool, children: list<int>}> $nodes       Active audiences.
	 * @return list<int>
	 */
	private static function leaves( int $audience_id, array $nodes ): array {
		$leaves  = array();
		$pending = array( $audience_id );
		$seen    = array();
		while ( array() !== $pending ) {
			$id = (int) array_pop( $pending );
			if ( isset( $seen[ $id ] ) || ! isset( $nodes[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			if ( array() === $nodes[ $id ]['children'] ) {
				$leaves[] = $id;
				continue;
			}
			// Reversed onto a stack, so the leaves come out in tree order.
			foreach ( array_reverse( $nodes[ $id ]['children'] ) as $child_id ) {
				$pending[] = $child_id;
			}
		}
		return $leaves;
	}

	/**
	 * Whether a group may be picked on a form: it allows self-join and its
	 * tree is not open to its members only, since a form takes anyone.
	 *
	 * @param int                                                                                $audience_id Audience.
	 * @param array<int, array{parent: int, name: string, self_join: bool, children: list<int>}> $nodes       Active audiences.
	 * @return bool
	 */
	private static function offered( int $audience_id, array $nodes ): bool {
		if ( ! $nodes[ $audience_id ]['self_join'] ) {
			return false;
		}
		return ! AudienceTreeRules::access( AudienceTreeRules::root_id( $audience_id ) )['members_only'];
	}

	/**
	 * A group's chain of names, top level first.
	 *
	 * @param int                                                                                $audience_id Audience.
	 * @param array<int, array{parent: int, name: string, self_join: bool, children: list<int>}> $nodes       Active audiences.
	 * @return list<string>
	 */
	private static function path( int $audience_id, array $nodes ): array {
		$path = array();
		$seen = array();
		$id   = $audience_id;
		while ( isset( $nodes[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			array_unshift( $path, $nodes[ $id ]['name'] );
			$id = $nodes[ $id ]['parent'];
		}
		return $path;
	}
}
