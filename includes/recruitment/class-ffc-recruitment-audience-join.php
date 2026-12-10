<?php
/**
 * RecruitmentAudienceJoin
 *
 * Joins a hired candidate to the audiences linked to the subject they were
 * hired for (#3211).
 *
 * @package FreeFormCertificate\Recruitment
 * @since   7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

use FreeFormCertificate\Audience\AudienceGroupsReviewMail;
use FreeFormCertificate\Audience\AudienceReader;
use FreeFormCertificate\Audience\AudienceWriter;
use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A subject (adjutancy) names the audiences its hires belong to. A hire adds
 * the person to each of them and never removes anything: leaving the
 * classification later keeps the membership, which an operator removes by
 * hand. The self-join limit does not apply, because staff chose the groups.
 *
 * The links live in one option keyed by adjutancy id rather than in a column,
 * so the recruitment tables keep their schema.
 *
 * @phpstan-import-type ClassificationRow from RecruitmentClassificationRepository
 */
final class RecruitmentAudienceJoin {

	/**
	 * Option holding `adjutancy_id => list<audience_id>`; not autoloaded.
	 *
	 * @var string
	 */
	public const OPTION = 'ffc_recruitment_adjutancy_audiences';

	/**
	 * Classification status that joins.
	 *
	 * @var string
	 */
	public const HIRED = 'hired';

	/**
	 * Audiences linked to a subject.
	 *
	 * @param int $adjutancy_id Adjutancy ID.
	 * @return list<int>
	 */
	public static function audience_ids( int $adjutancy_id ): array {
		$map = self::map();
		return $map[ $adjutancy_id ] ?? array();
	}

	/**
	 * Store the audiences linked to a subject, keeping only audiences that
	 * exist.
	 *
	 * @param int        $adjutancy_id Adjutancy ID.
	 * @param array<int> $ids          Audience IDs.
	 * @return list<int> What was stored.
	 */
	public static function save( int $adjutancy_id, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$ids = array_values( array_intersect( $ids, AudienceReader::get_all_ids() ) );

		$map = self::map();
		if ( array() === $ids ) {
			unset( $map[ $adjutancy_id ] );
		} else {
			$map[ $adjutancy_id ] = $ids;
		}
		self::store( $map );
		return $ids;
	}

	/**
	 * Drop a deleted subject's links.
	 *
	 * @param int $adjutancy_id Adjutancy ID.
	 * @return void
	 */
	public static function forget( int $adjutancy_id ): void {
		$map = self::map();
		if ( isset( $map[ $adjutancy_id ] ) ) {
			unset( $map[ $adjutancy_id ] );
			self::store( $map );
		}
	}

	/**
	 * A classification moved to hired: join its candidate's account.
	 *
	 * @param object $classification Classification row.
	 * @phpstan-param ClassificationRow $classification
	 * @return int Audiences joined.
	 */
	public static function on_hired( object $classification ): int {
		if ( ! self::any_link() ) {
			return 0;
		}
		$candidate = RecruitmentCandidateReader::get_by_id( (int) $classification->candidate_id );
		$user_id   = null !== $candidate ? (int) $candidate->user_id : 0;
		return self::join( $user_id, (int) $classification->adjutancy_id, (int) $classification->id );
	}

	/**
	 * A candidate gained an account: join it for each hire it already has.
	 *
	 * @param int $candidate_id Candidate ID.
	 * @param int $user_id      Account.
	 * @return int Audiences joined.
	 */
	public static function on_linked( int $candidate_id, int $user_id ): int {
		if ( ! self::any_link() ) {
			return 0;
		}
		$joined = 0;
		foreach ( RecruitmentClassificationRepository::get_for_candidate( $candidate_id ) as $row ) {
			if ( self::HIRED === $row->status ) {
				$joined += self::join( $user_id, (int) $row->adjutancy_id, (int) $row->id );
			}
		}
		return $joined;
	}

	/**
	 * An account claimed candidacies by identity: join it for each hire they
	 * carry. Audiences it already belongs to are skipped, so the candidacies
	 * it held before change nothing.
	 *
	 * @param int $user_id Account.
	 * @return int Audiences joined.
	 */
	public static function on_user_linked( int $user_id ): int {
		if ( ! self::any_link() ) {
			return 0;
		}
		$joined = 0;
		foreach ( RecruitmentCandidateReader::get_by_user_id( $user_id ) as $candidate ) {
			$joined += self::on_linked( (int) $candidate->id, $user_id );
		}
		return $joined;
	}

	/**
	 * Add an account to the active audiences linked to a subject.
	 *
	 * With two or more linked audiences the person is asked by e-mail to
	 * review their groups, since a hire for one subject rarely belongs in all
	 * of them; with one there is nothing to review.
	 *
	 * @param int $user_id           Account.
	 * @param int $adjutancy_id      Subject hired for.
	 * @param int $classification_id Classification, for the log.
	 * @return int Audiences joined.
	 */
	public static function join( int $user_id, int $adjutancy_id, int $classification_id ): int {
		if ( $user_id <= 0 || ! SettingsReader::module_enabled( 'audiences' ) ) {
			return 0;
		}
		$linked = self::audience_ids( $adjutancy_id );
		if ( array() === $linked ) {
			return 0;
		}

		$joined = array();
		foreach ( $linked as $audience_id ) {
			$audience = AudienceReader::get_by_id( $audience_id );
			if ( null === $audience || 'active' !== $audience->status || AudienceReader::is_member( $audience_id, $user_id ) ) {
				continue;
			}
			if ( false !== AudienceWriter::add_member( $audience_id, $user_id ) ) {
				$joined[] = $audience_id;
			}
		}
		if ( array() === $joined ) {
			return 0;
		}

		ActivityLog::log(
			'audience_recruitment_joined',
			ActivityLog::LEVEL_INFO,
			array(
				'audience_ids'      => $joined,
				'adjutancy_id'      => $adjutancy_id,
				'classification_id' => $classification_id,
			),
			$user_id
		);
		if ( count( $linked ) > 1 ) {
			AudienceGroupsReviewMail::send( $user_id, AudienceGroupsReviewMail::REASON_HIRED );
		}
		return count( $joined );
	}

	/**
	 * Whether any subject links an audience while the module is on, so the
	 * hooks read no candidate or classification on a site that uses none.
	 *
	 * @return bool
	 */
	private static function any_link(): bool {
		return array() !== self::map() && SettingsReader::module_enabled( 'audiences' );
	}

	/**
	 * The stored map, cleaned.
	 *
	 * @return array<int, list<int>>
	 */
	private static function map(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$map = array();
		foreach ( $raw as $adjutancy_id => $ids ) {
			if ( ! is_array( $ids ) || (int) $adjutancy_id <= 0 ) {
				continue;
			}
			$clean = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
			if ( array() !== $clean ) {
				$map[ (int) $adjutancy_id ] = $clean;
			}
		}
		return $map;
	}

	/**
	 * Write the map; an empty map deletes the option.
	 *
	 * @param array<int, list<int>> $map Map.
	 * @return void
	 */
	private static function store( array $map ): void {
		if ( array() === $map ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $map, false );
	}
}
