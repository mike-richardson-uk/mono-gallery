<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Photo {

	/** @return object|null */
	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT p.*, GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ',') AS tags
			 FROM {$wpdb->prefix}mono_photos p
			 LEFT JOIN {$wpdb->prefix}mono_photo_tags pt ON p.id = pt.photo_id
			 LEFT JOIN {$wpdb->prefix}mono_tags t ON pt.tag_id = t.id
			 WHERE p.id = %d
			 GROUP BY p.id",
			$id
		) );
	}

	/** @return object[] */
	public static function query( array $args = [] ): array {
		global $wpdb;

		$defaults = [
			'album_id'   => 0,
			'tag'        => '',
			'search'     => '',
			'source'     => '',
			'has_gps'    => false,
			'order'      => 'taken_date',
			'orderby'    => 'DESC',
			'per_page'   => 24,
			'page'       => 1,
		];
		$args = wp_parse_args( $args, $defaults );

		$where  = [ '1=1' ];
		$params = [];

		if ( $args['album_id'] ) {
			$where[]  = "p.id IN (SELECT photo_id FROM {$wpdb->prefix}mono_photo_albums WHERE album_id = %d)";
			$params[] = (int) $args['album_id'];
		}

		if ( $args['tag'] ) {
			$where[]  = "p.id IN (SELECT pt.photo_id FROM {$wpdb->prefix}mono_photo_tags pt JOIN {$wpdb->prefix}mono_tags t ON pt.tag_id = t.id WHERE t.slug = %s)";
			$params[] = sanitize_title( $args['tag'] );
		}

		if ( $args['search'] ) {
			$where[]  = "(p.title LIKE %s OR p.description LIKE %s OR p.camera_model LIKE %s)";
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( $args['source'] ) {
			$where[]  = 'p.source = %s';
			$params[] = $args['source'];
		}

		if ( $args['has_gps'] ) {
			$where[] = 'p.gps_lat IS NOT NULL';
		}

		$allowed_order = [ 'taken_date', 'upload_date', 'id', 'title' ];
		$order         = in_array( $args['order'], $allowed_order, true ) ? $args['order'] : 'taken_date';
		$orderby       = 'ASC' === strtoupper( $args['orderby'] ) ? 'ASC' : 'DESC';
		$per_page      = max( 1, (int) $args['per_page'] );
		$offset        = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );
		$sql       = "SELECT p.* FROM {$wpdb->prefix}mono_photos p WHERE $where_sql ORDER BY p.$order $orderby LIMIT %d OFFSET %d";
		$params[]  = $per_page;
		$params[]  = $offset;

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) ?: [];
	}

	public static function count( array $args = [] ): int {
		global $wpdb;
		$args['per_page'] = PHP_INT_MAX;
		$args['page']     = 1;
		// Re-use query but COUNT(*) — simpler to just count rows.
		return count( self::query( $args ) );
	}

	public static function insert( array $data ): int|false {
		global $wpdb;
		$result = $wpdb->insert( "{$wpdb->prefix}mono_photos", $data );
		return $result ? $wpdb->insert_id : false;
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;
		return (bool) $wpdb->update( "{$wpdb->prefix}mono_photos", $data, [ 'id' => $id ] );
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		$photo = self::get( $id );
		if ( ! $photo ) {
			return false;
		}

		// Remove physical files.
		foreach ( [ $photo->filepath, $photo->watermark_cache ] as $path ) {
			if ( $path && file_exists( $path ) ) {
				unlink( $path );
			}
		}

		// Remove thumbnail variants.
		$upload  = wp_upload_dir();
		$base    = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/thumbs/';
		$pattern = $base . pathinfo( $photo->filename, PATHINFO_FILENAME ) . '-*.jpg';
		array_map( 'unlink', glob( $pattern ) ?: [] );

		$wpdb->delete( "{$wpdb->prefix}mono_photo_albums", [ 'photo_id' => $id ] );
		$wpdb->delete( "{$wpdb->prefix}mono_photo_tags",   [ 'photo_id' => $id ] );
		$wpdb->delete( "{$wpdb->prefix}mono_photos",       [ 'id'       => $id ] );

		return true;
	}

	// ── Tags ────────────────────────────────────────────────────────────────

	public static function set_tags( int $photo_id, array $tag_names ): void {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}mono_photo_tags", [ 'photo_id' => $photo_id ] );

		foreach ( $tag_names as $name ) {
			$name = trim( $name );
			if ( ! $name ) {
				continue;
			}
			$slug   = sanitize_title( $name );
			$tag_id = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mono_tags WHERE slug = %s", $slug
			) );
			if ( ! $tag_id ) {
				$wpdb->insert( "{$wpdb->prefix}mono_tags", [ 'name' => $name, 'slug' => $slug ] );
				$tag_id = $wpdb->insert_id;
			}
			$wpdb->replace( "{$wpdb->prefix}mono_photo_tags", [
				'photo_id' => $photo_id,
				'tag_id'   => (int) $tag_id,
			] );
		}
	}

	/** @return object[] */
	public static function all_tags(): array {
		global $wpdb;
		return $wpdb->get_results(
			"SELECT t.*, COUNT(pt.photo_id) AS photo_count
			 FROM {$wpdb->prefix}mono_tags t
			 LEFT JOIN {$wpdb->prefix}mono_photo_tags pt ON t.id = pt.tag_id
			 GROUP BY t.id ORDER BY t.name"
		) ?: [];
	}

	// ── Sizes ───────────────────────────────────────────────────────────────

	public static function sizes(): array {
		return [
			'thumb'  => [ 'w' => 400,  'h' => 400  ],
			'medium' => [ 'w' => 900,  'h' => 900  ],
			'large'  => [ 'w' => 1600, 'h' => 1600 ],
		];
	}

	public static function thumb_path( int $id, string $filename, string $size = 'thumb' ): string {
		$upload = wp_upload_dir();
		$name   = pathinfo( $filename, PATHINFO_FILENAME );
		return $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . "/thumbs/{$name}-{$size}.jpg";
	}
}
