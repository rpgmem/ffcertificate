<?php
/**
 * Custom Field Reader
 *
 * Read-side of the custom-field repository split (#563 backlog, A6). Holds every
 * SELECT / lookup / derived-read query and the pure field-introspection helpers.
 * Writes live in {@see CustomFieldWriter}. Callers depend on this reader (reads)
 * and the writer (writes) directly; the delegating façade was retired in
 * #563 B3-A. The canonical field-definition constants live here.
 *
 * @since   6.12.0
 * @package FreeFormCertificate\Reregistration
 */

declare(strict_types=1);

namespace FreeFormCertificate\Reregistration;

use FreeFormCertificate\Audience\AudienceReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$field_id} is an int cast and {$where} a fragment assembled in this class; table names go through %i and every value through a placeholder.

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Read queries for audience-specific custom field definitions.
 *
 * @since 6.12.0
 *
 * @phpstan-type CustomFieldRow \stdClass&object{id: string, audience_id: string, field_key: string, field_label: string, field_type: string, field_group: string, field_source: string, field_profile_key: string|null, field_mask: string|null, is_sensitive: string, field_options: string|null, validation_rules: string|null, sort_order: string, is_required: string, is_active: string, created_at: string, updated_at: string, overrides_field_id?: string|null, is_hidden?: string, source_audience_id?: int|string, source_audience_name?: string, definition_audience_id?: int, override_id?: int}
 */
class CustomFieldReader {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Supported field types.
	 */
	public const FIELD_TYPES = array(
		'text',
		'number',
		'date',
		'select',
		'dependent_select',
		'checkbox',
		'textarea',
		'working_hours',
		'acknowledgment',
	);

	/**
	 * Display-only field types — they render static content (no user input),
	 * so they're skipped during value collection, validation and persistence.
	 * Their content lives in `field_options` (e.g. `acknowledgment` → `html`).
	 */
	public const DISPLAY_ONLY_TYPES = array(
		'acknowledgment',
	);

	/**
	 * Human-facing, translated labels for each supported field type.
	 *
	 * The canonical display map — keyed by the {@see self::FIELD_TYPES}
	 * slugs — so every custom-field `<select>` renders localized, consistent
	 * labels instead of a raw `ucfirst()` of the slug. Callers order the
	 * options for display via {@see \FreeFormCertificate\Core\LabelSorter}
	 * (display-only `acknowledgment` pinned last). Kept in sync with
	 * `FIELD_TYPES` by `CustomFieldReaderTest`.
	 *
	 * @return array<string, string> slug => translated label.
	 */
	public static function field_type_labels(): array {
		return array(
			'text'             => __( 'Text', 'ffcertificate' ),
			'number'           => __( 'Number', 'ffcertificate' ),
			'date'             => __( 'Date', 'ffcertificate' ),
			'select'           => __( 'Select', 'ffcertificate' ),
			'dependent_select' => __( 'Dependent Select', 'ffcertificate' ),
			'checkbox'         => __( 'Checkbox', 'ffcertificate' ),
			'textarea'         => __( 'Textarea', 'ffcertificate' ),
			'working_hours'    => __( 'Working Hours', 'ffcertificate' ),
			'acknowledgment'   => __( 'Acknowledgment', 'ffcertificate' ),
		);
	}

	/**
	 * Built-in validation formats.
	 */
	public const VALIDATION_FORMATS = array(
		'cpf',
		'email',
		'phone',
		'custom_regex',
	);

	/**
	 * User meta key for storing custom field data.
	 */
	public const USER_META_KEY = 'ffc_custom_fields_data';

	/**
	 * Field rows read ahead for one {@see self::get_all_for_user()} call,
	 * by `active_only` flag and audience id (#3129). Set and cleared inside
	 * that call only, so no write can make it stale.
	 *
	 * @var array<int, array<int, list<CustomFieldRow>>>|null
	 */
	private static ?array $preloaded = null;

	/**
	 * Cache group for custom field queries.
	 *
	 * Must match {@see CustomFieldWriter::cache_group()} so writes invalidate
	 * the entries reads populate.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_custom_fields';
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_custom_fields';
	}

	/**
	 * Get a single field by ID.
	 *
	 * @param int $field_id Field ID.
	 * @return CustomFieldRow|null
	 */
	public static function get_by_id( int $field_id ): ?object {
		/**
		 * The object cache is untyped — `wp_cache_get()` returns mixed — and
		 * this key is the one written a few lines below, so the assertion is
		 * checkable against the `cache_set()` in the same method. It is stated
		 * per key rather than on the trait's `cache_get()` because the cache
		 * is heterogeneous: this class also stores other shapes under other
		 * keys, and one type on the accessor would be a lie for those.
		 *
		 * @var CustomFieldRow|false $cached
		 */
		$cached = static::cache_get( "id_{$field_id}" );
		if ( false !== $cached ) {
			return $cached;
		}

		$wpdb  = self::db();
		$table = self::get_table_name();

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var CustomFieldRow|null $result
		 */
		$result = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $field_id )
		);

		if ( $result ) {
			static::cache_set( "id_{$field_id}", $result );
		}

		return $result;
	}

	/**
	 * Get fields for a specific audience.
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $active_only Only return active fields.
	 * @return list<CustomFieldRow>
	 */
	public static function get_by_audience( int $audience_id, bool $active_only = true ): array {
		$flag = (int) $active_only;
		if ( isset( self::$preloaded[ $flag ] ) ) {
			return self::$preloaded[ $flag ][ $audience_id ] ?? array();
		}

		$wpdb  = self::db();
		$table = self::get_table_name();

		$where  = 'WHERE audience_id = %d';
		$values = array( $audience_id );

		if ( $active_only ) {
			$where .= ' AND is_active = 1';
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i {$where} ORDER BY sort_order ASC, id ASC",
				array_merge( array( $table ), $values )
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<CustomFieldRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * The columns an audience may change on a field it inherits (#2502).
	 *
	 * Everything else -- the key, the type, the sensitivity, the profile
	 * binding, the mask and the source -- follows the field the change
	 * points at, because answers are stored by key, read by type and
	 * encrypted by sensitivity (#2242).
	 *
	 * @var list<string>
	 */
	public const OVERRIDABLE_COLUMNS = array(
		'field_label',
		'field_group',
		'field_options',
		'validation_rules',
		'sort_order',
		'is_required',
		'is_active',
	);

	/**
	 * Get fields for an audience including inherited fields: the global list,
	 * then every parent audience, then the audience itself (#2502).
	 *
	 * Hidden fields are left out; see {@see self::resolve()} for how the
	 * levels combine.
	 *
	 * @param int  $audience_id Audience ID; 0 reads the global list alone.
	 * @param bool $active_only Only return active fields.
	 * @return list<CustomFieldRow> Fields with added 'source_audience_id' and 'source_audience_name' properties.
	 */
	public static function get_by_audience_with_parents( int $audience_id, bool $active_only = true ): array {
		$fields = array();
		foreach ( self::resolve( $audience_id, $active_only ) as $field ) {
			// Inactive rows were not read when $active_only: a change is
			// always active, so the SQL filter is the whole filter.
			if ( ! empty( $field->is_hidden ) ) {
				continue;
			}
			$fields[] = $field;
		}
		return $fields;
	}

	/**
	 * The fields an audience asks, level by level: global, then each parent
	 * from the top, then the audience itself (#2502). Hidden fields are
	 * included, flagged by `is_hidden`; inactive ones too.
	 *
	 * Per `field_key`, a row is one of three things:
	 *
	 *  - **a definition** -- no `overrides_field_id`. The first level that
	 *    defines a key owns it, and its id is the id answers are stored under.
	 *  - **a change** -- `overrides_field_id` names the definition. Its
	 *    {@see self::OVERRIDABLE_COLUMNS} replace the inherited ones and the
	 *    field keeps the definition's id, so a person answering in two
	 *    audiences answers one field. With `is_hidden` it removes the field
	 *    from that audience and the ones below it instead.
	 *  - **an older copy** -- a definition of a key a level above already
	 *    defines. Every audience received its own copy of the standard
	 *    fields before #2502, each with its own id and its own answers, so a
	 *    copy is kept beside the field it repeats, exactly as this method
	 *    returned it before. {@see self::get_for_audiences()} picks one.
	 *
	 * Each field carries `source_audience_id` / `source_audience_name` (the
	 * level its current values come from; 0 and '' for the global list),
	 * `definition_audience_id` (the level that owns its key) and
	 * `override_id` (the id of the change row, 0 when there is none).
	 *
	 * The order is the definition's level, then `sort_order`, then id: the
	 * global fields first, then each parent's own, as before.
	 *
	 * A change row is always active -- an audience that stops asking a field
	 * hides it ({@see CustomFieldWriter::update_override()}) -- so reading
	 * active rows only drops an inactive definition and every change to it,
	 * and never a change on its own.
	 *
	 * @param int  $audience_id Audience ID; 0 reads the global list alone.
	 * @param bool $active_only Read active rows only.
	 * @return list<CustomFieldRow>
	 */
	public static function resolve( int $audience_id, bool $active_only = false ): array {
		$levels = self::levels( $audience_id );
		if ( empty( $levels ) ) {
			return array();
		}

		$resolved = array();
		$rank     = array();
		$copies   = array();
		$sequence = 0;

		foreach ( $levels as $depth => $level ) {
			foreach ( self::get_by_audience( $level['id'], $active_only ) as $row ) {
				$key     = (string) ( $row->field_key ?? '' );
				$base    = $resolved[ $key ] ?? null;
				$pointer = (int) ( $row->overrides_field_id ?? 0 );

				if ( $pointer > 0 ) {
					// A change whose field is not inherited here -- deleted, or
					// defined in a branch this audience is not under -- changes
					// nothing.
					if ( null === $base || (int) $base->id !== $pointer ) {
						continue;
					}
					$field = clone $base;
					if ( ! empty( $row->is_hidden ) ) {
						$field->is_hidden = '1';
					} else {
						foreach ( self::OVERRIDABLE_COLUMNS as $column ) {
							$field->{$column} = $row->{$column} ?? null;
						}
						$field->is_hidden = '0';
						$rank[ $key ][1]  = (int) ( $row->sort_order ?? 0 );
					}
					$field->override_id          = (int) $row->id;
					$field->source_audience_id   = $level['id'];
					$field->source_audience_name = $level['name'];
					$resolved[ $key ]            = $field;
					continue;
				}

				$row->is_hidden              = '0';
				$row->override_id            = 0;
				$row->source_audience_id     = $level['id'];
				$row->source_audience_name   = $level['name'];
				$row->definition_audience_id = $level['id'];

				if ( null !== $base ) {
					$copies[] = array( array( $depth, (int) ( $row->sort_order ?? 0 ), $sequence++ ), $row );
					continue;
				}

				$resolved[ $key ] = $row;
				$rank[ $key ]     = array( $depth, (int) ( $row->sort_order ?? 0 ), $sequence++ );
			}
		}

		$entries = $copies;
		foreach ( $resolved as $key => $field ) {
			$entries[] = array( $rank[ $key ], $field );
		}
		usort(
			$entries,
			static function ( array $a, array $b ): int {
				return $a[0] <=> $b[0];
			}
		);

		/**
		 * Rows of this table with the properties added above.
		 *
		 * @var list<CustomFieldRow>
		 */
		return array_column( $entries, 1 );
	}

	/**
	 * The levels an audience inherits from, top-down: the global list, each
	 * parent from the top, then the audience. Empty for an audience that
	 * does not exist.
	 *
	 * @param int $audience_id Audience ID; 0 for the global list alone.
	 * @return list<array{id: int, name: string}>
	 */
	public static function levels( int $audience_id ): array {
		$chain = array();
		if ( $audience_id > 0 ) {
			$current = AudienceReader::get_by_id( $audience_id );
			if ( ! $current ) {
				return array();
			}
			$seen = array();
			while ( $current && ! isset( $seen[ (int) $current->id ] ) ) {
				$seen[ (int) $current->id ] = true;
				$chain[]                    = array(
					'id'   => (int) $current->id,
					'name' => (string) $current->name,
				);
				$current                    = ! empty( $current->parent_id ) ? AudienceReader::get_by_id( (int) $current->parent_id ) : null;
			}
		}
		$chain[] = array(
			'id'   => 0,
			'name' => '',
		);
		return array_reverse( $chain );
	}

	/**
	 * What each audience keeps of its own on the field list (#2502), for the
	 * global page's "Changed in audiences" card: its changes to inherited
	 * fields, the fields it hides, and the fields it defines itself.
	 *
	 * @return array<int, array{changed: int, hidden: int, own: int}> Audience id => counts; audiences with none are absent.
	 */
	public static function level_counts(): array {
		$wpdb = self::db();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT audience_id, SUM( overrides_field_id IS NOT NULL AND is_hidden = 0 ) AS changed, SUM( is_hidden = 1 ) AS hidden, SUM( overrides_field_id IS NULL ) AS own FROM %i WHERE audience_id > 0 GROUP BY audience_id',
				self::get_table_name()
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_numeric( $row['audience_id'] ?? null ) ) {
				continue;
			}
			$out[ (int) $row['audience_id'] ] = array(
				'changed' => is_numeric( $row['changed'] ?? null ) ? (int) $row['changed'] : 0,
				'hidden'  => is_numeric( $row['hidden'] ?? null ) ? (int) $row['hidden'] : 0,
				'own'     => is_numeric( $row['own'] ?? null ) ? (int) $row['own'] : 0,
			);
		}
		return $out;
	}

	/**
	 * The fields a form over several audiences shows, one per `field_key`
	 * (#2225).
	 *
	 * Every audience carries its own copy of the standard fields, so a form
	 * reaching a child and its parent -- or two audiences -- met the same key
	 * once per copy, each with its own id, and posted it twice. The most
	 * specific definition wins: a child's over its parent's, since that is
	 * where an operator customised it. Between audiences of equal depth the
	 * first one listed wins. A field keeps the place of its first
	 * occurrence, so the order the parent set stays.
	 *
	 * @param array<int> $audience_ids Audience IDs, in display order.
	 * @param bool       $active_only  Only active fields.
	 * @return list<CustomFieldRow>
	 */
	public static function get_for_audiences( array $audience_ids, bool $active_only = true ): array {
		$fields = array();
		$depths = array();

		foreach ( $audience_ids as $aud_id ) {
			$chain = array();
			foreach ( self::get_by_audience_with_parents( (int) $aud_id, $active_only ) as $field ) {
				$source = (int) ( $field->source_audience_id ?? 0 );
				if ( ! isset( $chain[ $source ] ) ) {
					$chain[ $source ] = count( $chain );
				}
				$depth = $chain[ $source ];
				$key   = (string) $field->field_key;
				if ( ! isset( $fields[ $key ] ) ) {
					$fields[ $key ] = $field;
					$depths[ $key ] = $depth;
				} elseif ( $depth > $depths[ $key ] ) {
					$fields[ $key ] = $field;
					$depths[ $key ] = $depth;
				}
			}
		}

		return array_values( $fields );
	}

	/**
	 * Get all fields for a user based on their audience memberships.
	 *
	 * @param int  $user_id    User ID.
	 * @param bool $active_only Only return active fields.
	 * @return list<CustomFieldRow> Fields grouped conceptually, with source_audience_* properties.
	 */
	public static function get_all_for_user( int $user_id, bool $active_only = true ): array {
		$all_fields = array();
		$seen_ids   = array();
		foreach ( self::get_for_user_by_audience( $user_id, $active_only ) as $fields ) {
			foreach ( $fields as $field ) {
				// Avoid duplicates when user belongs to sibling audiences sharing a parent.
				if ( ! isset( $seen_ids[ (int) $field->id ] ) ) {
					$seen_ids[ (int) $field->id ] = true;
					$all_fields[]                 = $field;
				}
			}
		}
		return $all_fields;
	}

	/**
	 * Each of a user's audiences with the fields it asks, in the order
	 * {@see AudienceReader::get_user_audiences()} returns the audiences.
	 *
	 * @param int  $user_id     User ID.
	 * @param bool $active_only Only return active fields.
	 * @return array<int, list<CustomFieldRow>> Audience id => its fields.
	 */
	public static function get_for_user_by_audience( int $user_id, bool $active_only = true ): array {
		$ids = array_map(
			static fn( object $audience ): int => (int) $audience->id,
			AudienceReader::get_user_audiences( $user_id )
		);
		return self::get_by_audiences_with_parents( $ids, $active_only );
	}

	/**
	 * {@see self::get_by_audience_with_parents()} for several audiences,
	 * read in a few queries whatever their number (#3129, #3133): the
	 * audiences' ancestry one level at a time, then every level's fields in
	 * one query.
	 *
	 * @param array<int> $audience_ids Audience ids, in the order wanted.
	 * @phpstan-param list<int> $audience_ids
	 * @param bool       $active_only  Only return active fields.
	 * @return array<int, list<CustomFieldRow>> Audience id => its fields.
	 */
	public static function get_by_audiences_with_parents( array $audience_ids, bool $active_only = true ): array {
		if ( empty( $audience_ids ) ) {
			return array();
		}

		AudienceReader::prime_ancestry( $audience_ids );
		$levels = array( 0 );
		foreach ( $audience_ids as $id ) {
			$levels = array_merge( $levels, AudienceReader::get_ancestor_ids( (int) $id ) );
		}
		self::$preloaded = array( (int) $active_only => self::by_audiences( $levels, $active_only ) );

		$by_audience = array();
		try {
			foreach ( $audience_ids as $id ) {
				$by_audience[ (int) $id ] = self::get_by_audience_with_parents( (int) $id, $active_only );
			}
		} finally {
			self::$preloaded = null;
		}

		return $by_audience;
	}

	/**
	 * The fields of several audiences in one query, grouped by audience in
	 * {@see self::get_by_audience()}'s order. An audience with no field
	 * maps to an empty list, so a lookup never falls through to a query.
	 *
	 * @param array<int> $audience_ids Audience ids (0 is the global list).
	 * @param bool       $active_only  Only active fields.
	 * @return array<int, list<CustomFieldRow>>
	 */
	private static function by_audiences( array $audience_ids, bool $active_only ): array {
		$audience_ids = array_values( array_unique( array_map( 'intval', $audience_ids ) ) );
		$grouped      = array_fill_keys( $audience_ids, array() );
		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );
		$active       = $active_only ? ' AND is_active = 1' : '';
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE audience_id IN ({$placeholders}){$active} ORDER BY audience_id ASC, sort_order ASC, id ASC",
				array_merge( array( self::get_table_name() ), $audience_ids )
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<CustomFieldRow> $rows
		 */
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $row ) {
			$grouped[ (int) $row->audience_id ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Get field count for an audience.
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $active_only Only count active fields.
	 * @return int
	 */
	public static function count_by_audience( int $audience_id, bool $active_only = true ): int {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$where  = 'WHERE audience_id = %d';
		$values = array( $audience_id );

		if ( $active_only ) {
			$where .= ' AND is_active = 1';
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", array_merge( array( $table ), $values ) )
		);
	}

	/**
	 * Get fields for an audience grouped by field_group.
	 *
	 * Preserves sort_order within groups. Groups appear in the order they
	 * are first encountered in the sort sequence, so that drag-and-drop
	 * ordering in the admin UI determines both field and group order.
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $active_only Only return active fields.
	 * @return array<string, array<object>> Map of group_key => fields[].
	 */
	public static function get_by_audience_grouped( int $audience_id, bool $active_only = true ): array {
		$fields  = self::get_by_audience( $audience_id, $active_only );
		$grouped = array();

		foreach ( $fields as $field ) {
			$group = isset( $field->field_group ) ? (string) $field->field_group : '';
			if ( ! isset( $grouped[ $group ] ) ) {
				$grouped[ $group ] = array();
			}
			$grouped[ $group ][] = $field;
		}

		return $grouped;
	}

	/**
	 * Get sensitive (is_sensitive=1) fields for an audience.
	 *
	 * Used by the data processor to know which values must be encrypted
	 * before persistence and decrypted on read.
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $active_only Only active fields.
	 * @return list<CustomFieldRow>
	 */
	public static function get_sensitive_fields( int $audience_id, bool $active_only = true ): array {
		$fields = self::get_by_audience( $audience_id, $active_only );
		return array_values(
			array_filter(
				$fields,
				static function ( $field ) {
					return ! empty( $field->is_sensitive );
				}
			)
		);
	}

	/**
	 * Get a single field by (audience_id, field_key).
	 *
	 * @param int    $audience_id Audience ID.
	 * @param string $field_key   Field key.
	 * @return CustomFieldRow|null
	 */
	public static function get_by_key( int $audience_id, string $field_key ): ?object {
		$wpdb  = self::db();
		$table = self::get_table_name();

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var CustomFieldRow|null $result
		 */
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE audience_id = %d AND field_key = %s LIMIT 1',
				$table,
				$audience_id,
				$field_key
			)
		);

		return $result ? $result : null;
	}

	/**
	 * Get custom field data for a user.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, mixed> Associative array of field_id => value.
	 */
	public static function get_user_data( int $user_id ): array {
		$data = get_user_meta( $user_id, self::USER_META_KEY, true );
		if ( empty( $data ) || ! is_array( $data ) ) {
			return array();
		}
		/**
		 * Every key is written as `'field_' . $id` by
		 * {@see CustomFieldWriter::save_user_data()} — the only writer —
		 * so no key is a numeric string and PHP never coerces one to an
		 * int. That is what makes `array<string, mixed>` true here
		 * rather than merely declared (#1060).
		 *
		 * @var array<string, mixed> $data
		 */
		// Answers under an audience's former copy of a field read as the
		// field's own until the migration rewrites them (#2502).
		return CustomFieldAnswerMerge::converge( $user_id, $data )['data'];
	}

	/**
	 * Validate a field value against its definition.
	 *
	 * @param object               $field   Field definition object.
	 * @param mixed                $value   Value to validate.
	 * @param array<string, mixed> $context The form's other values by field key.
	 * @phpstan-param CustomFieldRow $field
	 * @return true|\WP_Error True if valid, WP_Error with message if invalid.
	 */
	public static function validate_field_value( object $field, $value, array $context = array() ) {
		return CustomFieldValidator::validate( $field, $value, $context );
	}

	/**
	 * Get grouped choices for a dependent_select field.
	 *
	 * Expected field_options format:
	 *   {"groups": {"Parent Label": ["Child 1", "Child 2"], ...},
	 *    "parent_label": "Divisão", "child_label": "Setor"}
	 *
	 * @param object $field Field definition.
	 * @phpstan-param CustomFieldRow $field
	 * @return array<string, array<string>> Parent => [children].
	 */
	public static function get_dependent_choices( object $field ): array {
		$options = $field->field_options;
		if ( is_string( $options ) ) {
			$options = json_decode( $options, true );
		}
		if ( ! is_array( $options ) || ! isset( $options['groups'] ) || ! is_array( $options['groups'] ) ) {
			return array();
		}

		// The blob is admin-authored JSON, so the declared shape is
		// enforced here instead of asserted: a nested array reaching a
		// view renders as the literal `Array` (#1060).
		$groups = array();
		foreach ( $options['groups'] as $parent => $children ) {
			if ( ! is_array( $children ) ) {
				continue;
			}
			$groups[ (string) $parent ] = self::scalar_list( $children );
		}
		return $groups;
	}

	/**
	 * Keep the scalar entries of a decoded JSON list, as strings.
	 *
	 * @param array<mixed> $values Decoded list.
	 * @return list<string>
	 */
	private static function scalar_list( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) ) {
				$out[] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Get choices for a select field.
	 *
	 * @param object $field Field definition.
	 * @phpstan-param CustomFieldRow $field
	 * @return array<string>
	 */
	public static function get_field_choices( object $field ): array {
		$options = $field->field_options;
		if ( is_string( $options ) ) {
			$options = json_decode( $options, true );
		}
		if ( ! is_array( $options ) || ! isset( $options['choices'] ) || ! is_array( $options['choices'] ) ) {
			return array();
		}
		return self::scalar_list( $options['choices'] );
	}

	/**
	 * Get validation rules for a field.
	 *
	 * @param object $field Field definition.
	 * @phpstan-param CustomFieldRow $field
	 * @return array<string, mixed>
	 */
	public static function get_validation_rules( object $field ): array {
		$rules = $field->validation_rules;
		if ( is_string( $rules ) ) {
			$rules = json_decode( $rules, true );
		}
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * List every `field_key` that currently has `is_sensitive = 1`
	 * AND `is_active = 1`. Used by
	 * {@see \FreeFormCertificate\Core\SensitiveFieldRegistry::dynamic_sensitive_keys()}
	 * to grow its sensitivity allow-list with admin-flagged fields.
	 *
	 * Centralizes a query that lived inline in the registry (issue #340).
	 * Guards the table-existence via SHOW TABLES so a fresh install or
	 * a test environment without the table degrades to an empty list
	 * instead of throwing.
	 *
	 * @since 6.6.2
	 * @return list<string> Field keys (unique, alphabetical not enforced).
	 */
	public static function list_sensitive_field_keys(): array {
		global $wpdb;
		$table = self::get_table_name();

		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return array();
		}

		// Column-existence guard: installs that pre-date the dynamic-fields
		// migration (#249) carry the table without the `is_sensitive` column.
		// SettingsTab callers can trigger this read during activity-log
		// writes long before that migration runs, so detect the older shape
		// and degrade to an empty list rather than emit a "Unknown column"
		// query into debug.log on every settings save.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'is_sensitive' ) );
		if ( empty( $columns ) ) {
			return array();
		}

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT field_key FROM %i WHERE is_sensitive = 1 AND is_active = 1',
				$table
			)
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $field_key ) {
			if ( is_string( $field_key ) && '' !== $field_key ) {
				$out[] = $field_key;
			}
		}
		return $out;
	}

	/**
	 * Return the set of `field_key` values already present for an
	 * audience — used by the standard-fields seeder to skip rows that
	 * were inserted in a previous run (the seeder is idempotent).
	 *
	 * Issue #340 centralization.
	 *
	 * @since 6.6.2
	 * @param int $audience_id Audience ID.
	 * @return array<string, bool> Map of `field_key => true` for O(1) lookup.
	 */
	public static function existing_field_keys_for_audience( int $audience_id ): array {
		// 0 is the global list (#2502).
		if ( $audience_id < 0 ) {
			return array();
		}
		global $wpdb;
		$table = self::get_table_name();

		$rows = $wpdb->get_col(
			$wpdb->prepare( 'SELECT field_key FROM %i WHERE audience_id = %d', $table, $audience_id )
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$keys = array();
		foreach ( $rows as $field_key ) {
			$key = is_scalar( $field_key ) ? (string) $field_key : '';
			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Ids of the standard fields with a given key that still carry one of the
	 * given labels -- what a one-shot relabel needs to find, and nothing an
	 * operator renamed since.
	 *
	 * @param string   $field_key Standard field key.
	 * @param string[] $labels    Exact labels to match.
	 * @return list<int>
	 */
	public static function standard_field_ids_with_label( string $field_key, array $labels ): array {
		if ( '' === $field_key || empty( $labels ) ) {
			return array();
		}
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $labels ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The sniff counts the literal's placeholders and does not know `prepare()` accepts a single array of arguments, which is how the table, the key and the labels arrive.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE field_source = 'standard' AND field_key = %s AND field_label IN ( {$placeholders} )",
				array_merge( array( self::get_table_name(), $field_key ), array_values( $labels ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$ids = array();
		foreach ( $rows as $raw ) {
			$id = is_numeric( $raw ) ? (int) $raw : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Ids of the standard fields with a given key that carry no validation
	 * rules, for a one-shot step that gives them the definition's.
	 *
	 * @param string $field_key Standard field key.
	 * @return list<int>
	 */
	public static function standard_field_ids_without_rules( string $field_key ): array {
		if ( '' === $field_key ) {
			return array();
		}
		global $wpdb;

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE field_source = 'standard' AND field_key = %s AND ( validation_rules IS NULL OR validation_rules = '' OR validation_rules = 'null' )",
				self::get_table_name(),
				$field_key
			)
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$ids = array();
		foreach ( $rows as $raw ) {
			$id = is_numeric( $raw ) ? (int) $raw : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Where a standard field sits in each audience that carries it:
	 * `audience_id => sort_order`, for a one-shot step that places a new
	 * field beside an existing one.
	 *
	 * @param string $field_key Standard field key.
	 * @return array<int, int>
	 */
	public static function standard_field_positions( string $field_key ): array {
		if ( '' === $field_key ) {
			return array();
		}
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT audience_id, sort_order FROM %i WHERE field_source = 'standard' AND field_key = %s",
				self::get_table_name(),
				$field_key
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$audience_id = is_array( $row ) && is_numeric( $row['audience_id'] ?? null ) ? (int) $row['audience_id'] : 0;
			if ( $audience_id > 0 ) {
				$out[ $audience_id ] = is_numeric( $row['sort_order'] ?? null ) ? (int) $row['sort_order'] : 0;
			}
		}
		return $out;
	}

	/**
	 * The stored options of every standard field with a given key, by id --
	 * what a one-shot options update needs to compare against the shipped
	 * list before touching a row (#2225).
	 *
	 * @param string $field_key Standard field key.
	 * @return array<int, string> Field id => raw `field_options` JSON ('' when NULL).
	 */
	public static function standard_field_options( string $field_key ): array {
		if ( '' === $field_key ) {
			return array();
		}
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, field_options FROM %i WHERE field_source = 'standard' AND field_key = %s",
				self::get_table_name(),
				$field_key
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$id = is_array( $row ) && is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			if ( $id > 0 ) {
				$out[ $id ] = is_string( $row['field_options'] ?? null ) ? $row['field_options'] : '';
			}
		}
		return $out;
	}
	/**
	 * Whether anybody answered this field yet (#2242).
	 *
	 * Once they have, the field's key, type, sensitivity and profile binding
	 * are locked and it cannot be deleted: answers are stored by key, read by
	 * type, encrypted by sensitivity and copied by binding, so changing any of
	 * them silently loses what was answered. Two stores hold answers:
	 *
	 *  - a reregistration submission's `data`, keyed by `field_key`
	 *    (`{"fields":{"<key>":…}}`);
	 *  - the user's profile meta, keyed by `field_<id>` in a serialised array.
	 *
	 * A yes is memoised for the request, keyed by id and key; a no is not,
	 * because the first answer can arrive at any moment and a stale no would
	 * leave the field unlocked.
	 *
	 * @param object $field Field row.
	 * @phpstan-param CustomFieldRow $field
	 * @return bool
	 */
	public static function has_answers( object $field ): bool {
		static $memo = array();

		$id  = (int) $field->id;
		$key = (string) $field->field_key;
		$tag = $id . '|' . $key;
		if ( isset( $memo[ $tag ] ) ) {
			return $memo[ $tag ];
		}

		$wpdb     = self::db();
		$answered = false;
		if ( '' !== $key ) {
			$answered = null !== $wpdb->get_var(
				$wpdb->prepare(
					'SELECT 1 FROM %i WHERE data LIKE %s LIMIT 1',
					ReregistrationSubmissionReader::get_table_name(),
					'%' . $wpdb->esc_like( '"' . $key . '":' ) . '%'
				)
			);
		}

		// The ids folded into this field still hold answers until the
		// migration rewrites them (#2502).
		foreach ( $id > 0 ? array_merge( array( $id ), CustomFieldAnswerMerge::old_ids_of( $id ) ) : array() as $stored_id ) {
			if ( $answered ) {
				break;
			}
			$users    = get_users(
				array(
					'meta_key'     => self::USER_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- Run only when the editor renders a field or a locked property changes; one row is enough.
					'meta_value'   => '"field_' . $stored_id . '";', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value -- Same lookup as the meta key above, capped at one row.
					'meta_compare' => 'LIKE',
					'number'       => 1,
					'fields'       => 'ID',
					'count_total'  => false,
				)
			);
			$answered = ! empty( $users );
		}

		if ( $answered ) {
			$memo[ $tag ] = true;
		}
		return $answered;
	}
}
