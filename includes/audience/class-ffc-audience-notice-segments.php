<?php
/**
 * AudienceNoticeSegments
 *
 * Offers the audiences to Site PWA's Tools → App notice as groups a notice
 * can be narrowed to (#3107), through the `site_pwa_notice_segments` filter
 * (site-pwa#172). A notice reaches the people its "Send to" picks AND who
 * belong to any chosen audience; choosing an audience includes the members
 * of the audiences under it, as a booking for it does.
 *
 * Without Site PWA the filter is never applied and nothing here runs.
 *
 * @package FreeFormCertificate\Audience
 * @since   7.1.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The audiences as a source of App notice groups.
 *
 * @phpstan-type Source array{label: string, options: array<int, string>, users: callable(list<string>): list<int>}
 */
final class AudienceNoticeSegments {

	/**
	 * The source id under which the app lists the audiences. Stored in each
	 * notice's record as part of its segment keys, so it never renames.
	 */
	public const SOURCE = 'ffc_audiences';

	/**
	 * Members read per query while collecting the recipients.
	 */
	public const PAGE = 500;

	/**
	 * Hook into Site PWA. A one-argument filter at the default priority:
	 * the order among sources is the app's, which sorts them by id.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'site_pwa_notice_segments', array( self::class, 'sources' ) );
	}

	/**
	 * Add the audiences to the sources other plugins offer.
	 *
	 * @param mixed $sources The sources so far; anything but an array passes through.
	 * @return mixed
	 */
	public static function sources( $sources ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}
		$options = self::options();
		if ( array() === $options ) {
			return $sources;
		}
		$sources[ self::SOURCE ] = array(
			'label'   => __( 'Free Form Certificate: audiences', 'ffcertificate' ),
			'options' => $options,
			'users'   => array( self::class, 'users' ),
		);
		return $sources;
	}

	/**
	 * The active audiences, a child labelled under its parent ("Parent ›
	 * Child"), in the tree's order.
	 *
	 * @return array<int, string> Audience id => label.
	 */
	public static function options(): array {
		$options = array();
		self::walk( AudienceReader::get_hierarchical( 'active' ), '', $options );
		return $options;
	}

	/**
	 * The members of any of the chosen audiences or of the audiences under
	 * them, each once, ascending.
	 *
	 * @param mixed $ids The chosen option ids.
	 * @return list<int>
	 */
	public static function users( $ids ): array {
		$chosen = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_scalar( $id ) && ctype_digit( (string) $id ) ) {
				$chosen[] = (int) $id;
			}
		}
		$audiences = AudienceReader::with_descendants( $chosen );
		if ( array() === $audiences ) {
			return array();
		}
		$users = array();
		$after = 0;
		do {
			$page = AudienceReader::member_page( $audiences, $after, self::PAGE );
			$read = count( $page );
			foreach ( $page as $user_id ) {
				$users[] = $user_id;
				$after   = $user_id;
			}
		} while ( self::PAGE === $read );
		return $users;
	}

	/**
	 * Flatten one level of the tree into the options.
	 *
	 * @param array<int, object> $nodes   Audiences with a `children` list.
	 * @param string             $prefix  The parents' labels, with the separator.
	 * @param array<int, string> $options The options, filled in place.
	 * @return void
	 */
	private static function walk( array $nodes, string $prefix, array &$options ): void {
		foreach ( $nodes as $node ) {
			$id   = (int) ( $node->id ?? 0 );
			$name = trim( (string) ( $node->name ?? '' ) );
			if ( $id <= 0 || '' === $name ) {
				continue;
			}
			$label          = $prefix . $name;
			$options[ $id ] = $label;
			$children       = $node->children ?? array();
			if ( is_array( $children ) && array() !== $children ) {
				self::walk( $children, $label . ' › ', $options );
			}
		}
	}
}
