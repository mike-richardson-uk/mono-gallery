<?php
defined( 'ABSPATH' ) || exit;

/**
 * Smart album rule engine.
 *
 * Each smart album stores a JSON array of rules:
 * [
 *   { "field": "camera_model", "op": "contains",  "value": "Fujifilm" },
 *   { "field": "gps_lat",      "op": "not_empty",  "value": "" },
 *   { "field": "taken_date",   "op": "year_is",    "value": "2024" },
 *   { "field": "tags",         "op": "contains",   "value": "architecture" },
 * ]
 *
 * All rules in an album are AND-combined (match all).
 */
class Mono_Gallery_Smart_Albums {

	/** Rebuild memberships for every smart album. */
	public static function run_all(): void {
		foreach ( Mono_Gallery_Album::all( 'smart' ) as $album ) {
			self::run( (int) $album->id );
		}
	}

	/** Rebuild membership for a single smart album. */
	public static function run( int $album_id ): void {
		global $wpdb;
		$album = Mono_Gallery_Album::get( $album_id );
		if ( ! $album || $album->type !== 'smart' || ! $album->smart_rules ) {
			return;
		}

		$rules = json_decode( $album->smart_rules, true );
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return;
		}

		// Build SQL WHERE clause from rules.
		$where  = [];
		$params = [];

		foreach ( $rules as $rule ) {
			$sql = self::rule_to_sql( $rule, $params );
			if ( $sql ) {
				$where[] = $sql;
			}
		}

		if ( empty( $where ) ) {
			return;
		}

		$where_sql  = implode( ' AND ', $where );
		$photo_ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.id FROM {$wpdb->prefix}mono_photos p WHERE $where_sql",
				$params
			)
		);

		// Replace album membership.
		$wpdb->delete( "{$wpdb->prefix}mono_photo_albums", [ 'album_id' => $album_id ] );
		foreach ( $photo_ids as $pid ) {
			$wpdb->replace( "{$wpdb->prefix}mono_photo_albums", [
				'album_id' => $album_id,
				'photo_id' => (int) $pid,
			] );
		}
	}

	// ── Available rule fields ───────────────────────────────────────────────

	public static function fields(): array {
		return [
			'camera_make'   => 'Camera Make',
			'camera_model'  => 'Camera Model',
			'lens'          => 'Lens',
			'iso'           => 'ISO',
			'aperture'      => 'Aperture',
			'focal_length'  => 'Focal Length',
			'taken_date'    => 'Date Taken',
			'gps_lat'       => 'Has GPS Location',
			'source'        => 'Import Source',
			'tags'          => 'Tag',
		];
	}

	public static function operators(): array {
		return [
			'contains'  => 'contains',
			'equals'    => 'equals',
			'starts'    => 'starts with',
			'not_empty' => 'is not empty',
			'empty'     => 'is empty',
			'year_is'   => 'year is',
			'month_is'  => 'month is (1–12)',
		];
	}

	// ── SQL builder ─────────────────────────────────────────────────────────

	private static function rule_to_sql( array $rule, array &$params ): ?string {
		$field = $rule['field'] ?? '';
		$op    = $rule['op']    ?? '';
		$value = $rule['value'] ?? '';

		// Tags require a subquery.
		if ( $field === 'tags' ) {
			return self::tag_sql( $op, $value, $params );
		}

		// Validate column name against allowlist.
		$allowed = array_keys( self::fields() );
		if ( ! in_array( $field, $allowed, true ) || $field === 'tags' ) {
			return null;
		}

		global $wpdb;
		$col = "p.$field";

		return match ( $op ) {
			'contains'  => ( $params[] = '%' . $wpdb->esc_like( $value ) . '%' ) && false
				? null : "$col LIKE %s",
			'equals'    => ( $params[] = $value ) && false ? null : "$col = %s",
			'starts'    => ( $params[] = $wpdb->esc_like( $value ) . '%' ) && false
				? null : "$col LIKE %s",
			'not_empty' => "$col IS NOT NULL AND $col != ''",
			'empty'     => "($col IS NULL OR $col = '')",
			'year_is'   => ( $params[] = (int) $value ) && false ? null : "YEAR($col) = %d",
			'month_is'  => ( $params[] = (int) $value ) && false ? null : "MONTH($col) = %d",
			default     => null,
		};
	}

	private static function tag_sql( string $op, string $value, array &$params ): ?string {
		global $wpdb;
		$sub = "p.id IN (SELECT pt.photo_id FROM {$wpdb->prefix}mono_photo_tags pt
		               JOIN {$wpdb->prefix}mono_tags t ON pt.tag_id = t.id
		               WHERE t.slug = %s)";
		$not = "p.id NOT IN (SELECT pt.photo_id FROM {$wpdb->prefix}mono_photo_tags pt)";

		if ( $op === 'not_empty' ) {
			return "p.id IN (SELECT DISTINCT photo_id FROM {$wpdb->prefix}mono_photo_tags)";
		}
		if ( $op === 'empty' ) {
			return $not;
		}
		$params[] = sanitize_title( $value );
		return $sub;
	}
}
