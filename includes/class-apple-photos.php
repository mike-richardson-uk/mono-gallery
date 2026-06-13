<?php
defined( 'ABSPATH' ) || exit;

/**
 * Apple Photos import via iCloud Shared Albums.
 *
 * Apple has no public Photos Library API. This class imports from an
 * iCloud Shared Album URL (the "copy link" feature in Photos.app).
 *
 * Setup:
 *   1. In Photos.app on Mac/iPhone, open any album
 *   2. File → Share → Copy iCloud Link  (or enable Shared Album → share link)
 *   3. Paste the URL into Mono Gallery → Settings → Import Sources
 *
 * The shared album exposes a JSON feed at an undocumented but stable Apple endpoint.
 * This is read-only and requires no authentication.
 */
class Mono_Gallery_Apple_Photos {

	const OPTION_LINKS = 'mono_gallery_apple_links';

	// ── Link management ──────────────────────────────────────────────────────

	public static function get_links(): array {
		return get_option( self::OPTION_LINKS, [] );
	}

	public static function add_link( string $url, string $label = '' ): bool {
		$parsed = self::parse_shared_url( $url );
		if ( ! $parsed ) {
			return false;
		}

		$links   = self::get_links();
		$links[] = [
			'url'   => $url,
			'label' => $label ?: $url,
			'token' => $parsed['token'],
			'host'  => $parsed['host'],
		];
		update_option( self::OPTION_LINKS, $links );
		return true;
	}

	public static function remove_link( int $index ): void {
		$links = self::get_links();
		unset( $links[ $index ] );
		update_option( self::OPTION_LINKS, array_values( $links ) );
	}

	// ── Import ───────────────────────────────────────────────────────────────

	/**
	 * @return array{ imported: int, skipped: int, errors: string[] }
	 */
	public static function import_link( int $index, int $limit = 100 ): array {
		$links  = self::get_links();
		$result = [ 'imported' => 0, 'skipped' => 0, 'errors' => [] ];

		if ( ! isset( $links[ $index ] ) ) {
			$result['errors'][] = 'Unknown link index';
			return $result;
		}

		$link  = $links[ $index ];
		$items = self::fetch_items( $link['host'], $link['token'] );

		if ( null === $items ) {
			$result['errors'][] = 'Failed to fetch shared album feed. Check the URL is valid and the album is still shared.';
			return $result;
		}

		foreach ( $items as $item ) {
			if ( $result['imported'] >= $limit ) {
				break;
			}

			$res = self::import_item( $item );
			if ( $res === 'imported' ) {
				$result['imported']++;
			} elseif ( $res === 'skipped' ) {
				$result['skipped']++;
			} else {
				$result['errors'][] = $res;
			}
		}

		Mono_Gallery_Smart_Albums::run_all();
		return $result;
	}

	// ── iCloud API ───────────────────────────────────────────────────────────

	private static function fetch_items( string $host, string $token ): ?array {
		// Step 1 — webstream: get the list of photos in the shared album.
		$stream_url  = "https://{$host}/webstream";
		$stream_body = wp_json_encode( [ 'streamCtag' => null ] );

		$stream_response = wp_remote_post( $stream_url, [
			'headers' => [
				'Content-Type' => 'application/json',
				'Host'         => $host,
			],
			'body'    => $stream_body,
			'timeout' => 20,
		] );

		if ( is_wp_error( $stream_response ) ) {
			return null;
		}

		$stream = json_decode( wp_remote_retrieve_body( $stream_response ), true );
		$photos = $stream['photos'] ?? null;
		if ( ! is_array( $photos ) ) {
			return null;
		}

		// Step 2 — webasseturls: get download URLs for each photo.
		$guids       = array_column( $photos, 'photoGuid' );
		$asset_url   = "https://{$host}/webasseturls";
		$asset_body  = wp_json_encode( [ 'photoGuids' => $guids ] );

		$asset_response = wp_remote_post( $asset_url, [
			'headers' => [
				'Content-Type' => 'application/json',
				'Host'         => $host,
			],
			'body'    => $asset_body,
			'timeout' => 30,
		] );

		if ( is_wp_error( $asset_response ) ) {
			return null;
		}

		$assets = json_decode( wp_remote_retrieve_body( $asset_response ), true );
		$items  = $assets['items'] ?? [];

		// Merge download URLs back into photo metadata.
		foreach ( $photos as &$photo ) {
			$guid = $photo['photoGuid'];
			foreach ( $photo['derivatives'] ?? [] as $key => $deriv ) {
				$checksum = $deriv['checksum'] ?? '';
				if ( isset( $items[ $checksum ] ) ) {
					$photo['derivatives'][ $key ]['url'] = $items[ $checksum ]['url_location'] ?? '';
				}
			}
		}
		unset( $photo );

		return $photos;
	}

	private static function import_item( array $item ): string {
		global $wpdb;

		$source_id = $item['photoGuid'] ?? '';
		if ( ! $source_id ) {
			return 'skipped';
		}

		// Skip videos.
		$media_type = $item['mediaAssetType'] ?? '';
		if ( str_contains( strtolower( $media_type ), 'video' ) ) {
			return 'skipped';
		}

		// Don't re-import.
		if ( $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}mono_photos WHERE source = 'apple' AND source_id = %s",
			$source_id
		) ) ) {
			return 'skipped';
		}

		// Find the highest resolution derivative.
		$best      = null;
		$best_size = 0;
		foreach ( $item['derivatives'] ?? [] as $deriv ) {
			$sz = ( (int) ( $deriv['width'] ?? 0 ) ) * ( (int) ( $deriv['height'] ?? 0 ) );
			if ( $sz > $best_size && ! empty( $deriv['url'] ) ) {
				$best_size = $sz;
				$best      = $deriv;
			}
		}

		if ( ! $best || empty( $best['url'] ) ) {
			return 'No download URL found for photo ' . $source_id;
		}

		$tmp = download_url( $best['url'] );
		if ( is_wp_error( $tmp ) ) {
			return $tmp->get_error_message();
		}

		$filename  = sanitize_file_name( ( $item['caption'] ?? $source_id ) . '.jpg' );
		$upload    = wp_upload_dir();
		$dest_dir  = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/originals/';
		$dest_path = $dest_dir . wp_unique_filename( $dest_dir, $filename );

		rename( $tmp, $dest_path );
		@chmod( $dest_path, 0644 );

		$exif = Mono_Gallery_Exif::extract( $dest_path );

		if ( ! $exif['taken_date'] && ! empty( $item['dateCreated'] ) ) {
			$exif['taken_date'] = date( 'Y-m-d H:i:s', (int) ( $item['dateCreated'] / 1000 ) );
		}

		[ $w, $h ] = getimagesize( $dest_path ) ?: [ 0, 0 ];

		$id = Mono_Gallery_Photo::insert( array_merge( $exif, [
			'filename'  => basename( $dest_path ),
			'filepath'  => $dest_path,
			'title'     => $item['caption'] ?? '',
			'width'     => $w,
			'height'    => $h,
			'filesize'  => filesize( $dest_path ),
			'source'    => 'apple',
			'source_id' => $source_id,
		] ) );

		return $id ? 'imported' : 'DB insert failed';
	}

	// ── URL parsing ──────────────────────────────────────────────────────────

	/**
	 * Parse an iCloud shared album URL.
	 * Formats seen:
	 *   https://share.icloud.com/photos/abc123#xyz
	 *   https://www.icloud.com/photos/#abc123
	 */
	private static function parse_shared_url( string $url ): ?array {
		$parsed = parse_url( $url );
		if ( ! $parsed ) {
			return null;
		}

		$host  = $parsed['host'] ?? '';
		$token = '';

		if ( str_contains( $host, 'icloud.com' ) ) {
			// Extract token from fragment or path.
			$token = ltrim( $parsed['fragment'] ?? '', '#/' );
			if ( ! $token ) {
				$token = ltrim( basename( $parsed['path'] ?? '' ), '#/' );
			}
		}

		if ( ! $token ) {
			return null;
		}

		// Map to the correct API host — Apple uses partition-specific hosts.
		// The share URL itself redirects to the correct partition host on first load.
		// We use the generic shared-streams host; Apple will redirect if needed.
		$api_host = 'p01-sharedstreams.icloud.com/' . $token . '/sharedstreams';

		return [ 'host' => $api_host, 'token' => $token ];
	}
}
