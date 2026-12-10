<?php
/**
 * AudienceProfileGroup
 *
 * The group a person must belong to before using their dashboard and the
 * app (#3214).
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
 * Answers which groups a person may pick on the profile-completion screen,
 * whether they already belong to one at the lowest level they can reach,
 * and places them in the one they pick.
 *
 * A group counts at the lowest reachable level: it allows self-join and no
 * active group under it does. A group whose children are all closed to
 * self-join is therefore the lowest a person can reach. A tree open to its
 * members only is left out unless the person belongs to it. A membership
 * higher up does not count, so a person placed in a parent is asked to pick
 * a group below it, and the parent membership is replaced, as on a form
 * ({@see AudienceFormJoin::join()}). One such membership, in any tree, is
 * enough; when no tree offers one, nothing is asked.
 */
final class AudienceProfileGroup {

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
	 * The group is not one the person may pick.
	 *
	 * @var string
	 */
	public const REFUSED = 'refused';

	/**
	 * The groups a person may pick, each with its chain of names from the
	 * top level down, and whether they already hold one.
	 *
	 * @param int $user_id Account.
	 * @return array{choices: list<array{id: int, name: string, path: list<string>}>, satisfied: bool}
	 */
	public static function state( int $user_id ): array {
		$nodes     = self::visible_nodes( $user_id );
		$choices   = array();
		$satisfied = false;
		foreach ( $nodes as $id => $node ) {
			if ( ! self::is_lowest( $id, $nodes ) ) {
				continue;
			}
			$choices[] = array(
				'id'   => $id,
				'name' => $node['name'],
				'path' => self::path( $id, $nodes ),
			);
			if ( $node['member'] ) {
				$satisfied = true;
			}
		}
		usort(
			$choices,
			static fn( array $a, array $b ): int => strcasecmp( implode( "\x1f", $a['path'] ), implode( "\x1f", $b['path'] ) )
		);
		return array(
			'choices'   => $choices,
			'satisfied' => $satisfied,
		);
	}

	/**
	 * Whether a person still has to pick a group: some tree offers one and
	 * they hold none at the lowest level.
	 *
	 * @param int $user_id Account.
	 * @return bool
	 */
	public static function required( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$state = self::state( $user_id );
		return array() !== $state['choices'] && ! $state['satisfied'];
	}

	/**
	 * Place a person in the group they picked, replacing a membership they
	 * hold higher up in the same tree.
	 *
	 * @param int $user_id     Account.
	 * @param int $audience_id Chosen group.
	 * @return string One of the outcome constants.
	 */
	public static function join( int $user_id, int $audience_id ): string {
		$nodes = $user_id > 0 ? self::visible_nodes( $user_id ) : array();
		if ( ! isset( $nodes[ $audience_id ] ) || ! self::is_lowest( $audience_id, $nodes ) ) {
			return self::REFUSED;
		}
		if ( $nodes[ $audience_id ]['member'] ) {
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

		$context = array( 'audience_id' => $audience_id );
		if ( AudienceQueryService::count_user_self_join_memberships( $user_id ) - $freed + 1 > AudienceSelfJoinLimit::get() ) {
			ActivityLog::log( 'audience_profile_join_limited', ActivityLog::LEVEL_INFO, $context, $user_id );
			return self::LIMIT;
		}

		$replaced = array();
		foreach ( $held as $row ) {
			$ancestor_id = (int) ( $row['id'] ?? 0 );
			if ( $ancestor_id > 0 && AudienceWriter::remove_member( $ancestor_id, $user_id ) ) {
				$replaced[] = $ancestor_id;
			}
		}
		if ( false === AudienceWriter::add_member( $audience_id, $user_id ) ) {
			return self::REFUSED;
		}

		ActivityLog::log( 'audience_profile_joined', ActivityLog::LEVEL_INFO, $context + array( 'replaced' => $replaced ), $user_id );
		return self::JOINED;
	}

	/**
	 * The active audiences a person may see, by id: every tree but those open
	 * to their members only that the person does not belong to.
	 *
	 * @param int $user_id Account.
	 * @return array<int, array{parent: int, name: string, self_join: bool, member: bool, children: list<int>}>
	 */
	private static function visible_nodes( int $user_id ): array {
		$nodes = array();
		foreach ( AudienceQueryService::find_user_joinable_audiences( $user_id ) as $row ) {
			$nodes[ (int) $row['id'] ] = array(
				'parent'    => (int) ( $row['parent_id'] ?? 0 ),
				'name'      => (string) $row['name'],
				'self_join' => (bool) $row['allow_self_join'],
				'member'    => (bool) $row['is_member'],
				'children'  => array(),
			);
		}

		$seen = array();
		foreach ( array_keys( $nodes ) as $id ) {
			$root = self::root( $id, $nodes );
			if ( ! isset( $seen[ $root ] ) ) {
				$seen[ $root ] = AudienceTreeRules::can_see( $root, $user_id );
			}
			if ( ! $seen[ $root ] ) {
				unset( $nodes[ $id ] );
			}
		}

		foreach ( $nodes as $id => $node ) {
			if ( isset( $nodes[ $node['parent'] ] ) ) {
				$nodes[ $node['parent'] ]['children'][] = $id;
			}
		}
		return $nodes;
	}

	/**
	 * A group's tree root, walking the active parents and asking the stored
	 * tree once the chain leaves them.
	 *
	 * @param int                            $id    Audience.
	 * @param array<int, array{parent: int}> $nodes Active audiences.
	 * @return int
	 */
	private static function root( int $id, array $nodes ): int {
		$seen = array();
		while ( $nodes[ $id ]['parent'] > 0 && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			if ( ! isset( $nodes[ $nodes[ $id ]['parent'] ] ) ) {
				return AudienceTreeRules::root_id( $id );
			}
			$id = $nodes[ $id ]['parent'];
		}
		return $id;
	}

	/**
	 * Whether a group is at the lowest level a person can reach: it allows
	 * self-join and no visible group under it does.
	 *
	 * @param int                                                     $id    Audience.
	 * @param array<int, array{self_join: bool, children: list<int>}> $nodes Visible audiences.
	 * @return bool
	 */
	private static function is_lowest( int $id, array $nodes ): bool {
		if ( ! $nodes[ $id ]['self_join'] ) {
			return false;
		}
		$pending = $nodes[ $id ]['children'];
		$seen    = array( $id => true );
		while ( array() !== $pending ) {
			$child = (int) array_pop( $pending );
			if ( isset( $seen[ $child ] ) || ! isset( $nodes[ $child ] ) ) {
				continue;
			}
			$seen[ $child ] = true;
			if ( $nodes[ $child ]['self_join'] ) {
				return false;
			}
			foreach ( $nodes[ $child ]['children'] as $grandchild ) {
				$pending[] = $grandchild;
			}
		}
		return true;
	}

	/**
	 * A group's chain of names, top level first.
	 *
	 * @param int                                          $id    Audience.
	 * @param array<int, array{parent: int, name: string}> $nodes Visible audiences.
	 * @return list<string>
	 */
	private static function path( int $id, array $nodes ): array {
		$path = array();
		$seen = array();
		while ( isset( $nodes[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			array_unshift( $path, $nodes[ $id ]['name'] );
			$id = $nodes[ $id ]['parent'];
		}
		return $path;
	}
}
