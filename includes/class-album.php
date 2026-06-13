<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Album {

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}mono_albums WHERE id = %d", $id
		) );
	}

	public static function get_by_slug( string $slug ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}mono_albums WHERE slug = %s", $slug
		) );
	}

	/** @return object[] */
	public static function all( string $type = '' ): array {
		global $wpdb;
		$sql    = "SELECT a.*, COUNT(pa.photo_id) AS photo_count FROM {$wpdb->prefix}mono_albums a LEFT JOIN {$wpdb->prefix}mono_photo_albums pa ON a.id = pa.album_id";
		$params = [];
		if ( $type ) {
			$sql    .= ' WHERE a.type = %s';
			$params[] = $type;
		}
		$sql .= ' GROUP BY a.id ORDER BY a.name';
		return $params
			? ( $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) ?: [] )
			: ( $wpdb->get_results( $sql ) ?: [] );
	}

	public static function create( array $data ): int|false {
		global $wpdb;
		if ( empty( $data['slug'] ) ) {
			$data['slug'] = self::unique_slug( sanitize_title( $data['name'] ) );
		}
		$result = $wpdb->insert( "{$wpdb->prefix}mono_albums", $data );
		return $result ? $wpdb->insert_id : false;
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;
		return (bool) $wpdb->update( "{$wpdb->prefix}mono_albums", $data, [ 'id' => $id ] );
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}mono_photo_albums", [ 'album_id' => $id ] );
		return (bool) $wpdb->delete( "{$wpdb->prefix}mono_albums", [ 'id' => $id ] );
	}

	public static function add_photo( int $album_id, int $photo_id ): void {
		global $wpdb;
		$wpdb->replace( "{$wpdb->prefix}mono_photo_albums", [
			'album_id' => $album_id,
			'photo_id' => $photo_id,
		] );
	}

	public static function remove_photo( int $album_id, int $photo_id ): void {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}mono_photo_albums", [
			'album_id' => $album_id,
			'photo_id' => $photo_id,
		] );
	}

	public static function set_photos( int $album_id, array $photo_ids ): void {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}mono_photo_albums", [ 'album_id' => $album_id ] );
		foreach ( $photo_ids as $pid ) {
			$wpdb->replace( "{$wpdb->prefix}mono_photo_albums", [
				'album_id' => $album_id,
				'photo_id' => (int) $pid,
			] );
		}
	}

	private static function unique_slug( string $base ): string {
		global $wpdb;
		$slug = $base;
		$i    = 1;
		while ( $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}mono_albums WHERE slug = %s", $slug
		) ) ) {
			$slug = "$base-$i";
			$i++;
		}
		return $slug;
	}
}
