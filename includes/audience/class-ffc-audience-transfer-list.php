<?php
/**
 * AudienceTransferList
 *
 * The two-column audience picker ("Available" / "Selected") an admin form
 * uses to choose several audiences (#1648).
 *
 * @package FreeFormCertificate\Audience
 * @since   6.35.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the picker and enqueues its assets.
 *
 * It lived in the reregistration module until Date Messages needed the same
 * choice; it belongs here, with the audiences it lists, so neither consumer
 * reaches into the other. The picker posts one hidden input per selected id
 * under the field name its caller gives, and announces every change as
 * `ffc:transfer-list-change` on its wrapper, so a screen can react (the
 * reregistration campaign counts the members) without the picker knowing.
 */
final class AudienceTransferList {

	/**
	 * Script and stylesheet handle.
	 */
	public const HANDLE = 'ffc-audience-transfer-list';

	/**
	 * Enqueue the picker's script and stylesheet.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		wp_enqueue_style(
			self::HANDLE,
			FFC_PLUGIN_URL . "assets/css/ffc-audience-transfer-list{$suffix}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
		wp_enqueue_script(
			self::HANDLE,
			FFC_PLUGIN_URL . "assets/js/ffc-audience-transfer-list{$suffix}.js",
			array( 'jquery', 'ffc-core' ),
			FFC_VERSION,
			true
		);
	}

	/**
	 * Print the picker over the active audiences.
	 *
	 * @param array<int, int|string> $selected_ids Audience ids already chosen.
	 * @param string                 $field_name   Name of each posted hidden input, e.g. `rule[audience_ids][]`.
	 * @param bool                   $required     Whether the form refuses to submit with nothing chosen.
	 * @param bool                   $cascade      Whether choosing an audience brings its sub-audiences. Off where a
	 *                                             choice means only that audience, as a person's membership does (#3118).
	 * @param array<int, int>|null   $offered_ids  The audiences that may be chosen, or null for all. The others stay in
	 *                                             the tree as context, shown but not choosable (#3209).
	 * @return void
	 */
	public static function render( array $selected_ids, string $field_name, bool $required, bool $cascade = true, ?array $offered_ids = null ): void {
		$flat          = self::lock( self::with_member_counts( self::flatten( AudienceReader::get_hierarchical( 'active' ) ), AudienceReader::get_member_ids_by_audience() ), $offered_ids );
		$selected_ids  = array_values( array_unique( array_filter( array_map( 'intval', $selected_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$locked        = array_column( array_filter( $flat, static fn( array $node ): bool => $node['locked'] ), 'id' );
		$selected_ids  = array_values( array_diff( $selected_ids, $locked ) );
		$flat_json     = wp_json_encode( $flat );
		$selected_json = wp_json_encode( $selected_ids );
		// Only an offered audience posts, as the script does: a chosen id that
		// is gone, inactive or locked is dropped on save, never kept by the fallback.
		$posted_ids = array_values( array_intersect( $selected_ids, array_column( $flat, 'id' ) ) );

		include FFC_PLUGIN_DIR . 'templates/admin/audience/transfer-list.php';
	}

	/**
	 * Mark the audiences that may not be chosen.
	 *
	 * @param list<array{id: int, name: string, color: string, parent: int, depth: int, children: list<int>, members: int}> $flat        {@see with_member_counts()}.
	 * @param array<int, int>|null                                                                                          $offered_ids The audiences that may be chosen, or null for all.
	 * @return list<array{id: int, name: string, color: string, parent: int, depth: int, children: list<int>, members: int, locked: bool}>
	 */
	public static function lock( array $flat, ?array $offered_ids ): array {
		$offered = null === $offered_ids ? null : array_fill_keys( array_map( 'intval', $offered_ids ), true );
		$out     = array();
		foreach ( $flat as $node ) {
			$node['locked'] = null !== $offered && ! isset( $offered[ $node['id'] ] );
			$out[]          = $node;
		}
		return $out;
	}

	/**
	 * Give each audience of a flattened tree the number of people it reaches:
	 * its own members and those of every sub-audience, each person once.
	 *
	 * That is the count a choice means, because choosing an audience brings
	 * its whole subtree and every consumer includes sub-audience members.
	 *
	 * @param list<array{id: int, name: string, color: string, parent: int, depth: int, children: list<int>}> $flat    {@see flatten()}.
	 * @param array<int, list<int>>                                                                           $members {@see AudienceReader::get_member_ids_by_audience()}.
	 * @return list<array{id: int, name: string, color: string, parent: int, depth: int, children: list<int>, members: int}>
	 */
	public static function with_member_counts( array $flat, array $members ): array {
		// Children follow their parent in the flat list, so walking it backwards
		// meets every subtree before the audience that holds it.
		$reach = array();
		foreach ( array_reverse( $flat ) as $node ) {
			$people = array_fill_keys( $members[ $node['id'] ] ?? array(), true );
			foreach ( $node['children'] as $child_id ) {
				$people += $reach[ $child_id ] ?? array();
			}
			$reach[ $node['id'] ] = $people;
		}

		$out = array();
		foreach ( $flat as $node ) {
			$node['members'] = count( $reach[ $node['id'] ] );
			$out[]           = $node;
		}
		return $out;
	}

	/**
	 * The audience tree as a flat list in display order, each node naming its
	 * parent, its depth and its direct children.
	 *
	 * Recursive, so a grandchild is listed under its parent: the picker this
	 * replaced read two levels and dropped the third the tree can hold.
	 *
	 * @param array<mixed> $nodes     Audience nodes with `children`.
	 * @param int          $parent_id Parent id, 0 at the root.
	 * @param int          $depth     Nesting depth, 0 at the root.
	 * @return list<array{id: int, name: string, color: string, parent: int, depth: int, children: list<int>}>
	 */
	public static function flatten( array $nodes, int $parent_id = 0, int $depth = 0 ): array {
		$flat = array();
		foreach ( $nodes as $node ) {
			if ( ! is_object( $node ) || ! isset( $node->id ) ) {
				continue;
			}
			$children = isset( $node->children ) && is_array( $node->children ) ? $node->children : array();
			$flat[]   = array(
				'id'       => (int) $node->id,
				'name'     => (string) ( $node->name ?? '' ),
				'color'    => (string) ( $node->color ?? '#ccc' ),
				'parent'   => $parent_id,
				'depth'    => $depth,
				'children' => array_values(
					array_map(
						static fn( $child ): int => (int) $child->id,
						array_filter( $children, static fn( $child ): bool => is_object( $child ) && isset( $child->id ) )
					)
				),
			);
			foreach ( self::flatten( $children, (int) $node->id, $depth + 1 ) as $descendant ) {
				$flat[] = $descendant;
			}
		}
		return $flat;
	}
}
