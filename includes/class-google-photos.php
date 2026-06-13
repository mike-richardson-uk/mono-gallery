<?php
defined( 'ABSPATH' ) || exit;

/**
 * Google Photos OAuth2 integration.
 *
 * Setup:
 *   1. Create a project at console.cloud.google.com
 *   2. Enable the Photos Library API
 *   3. Create OAuth2 credentials (Web Application), add your redirect URI:
 *      {site_url}/wp-json/mono-gallery/v1/google/callback
 *   4. Enter Client ID + Secret in Mono Gallery → Settings → Import Sources
 */
class Mono_Gallery_Google_Photos {

	const OPTION_TOKENS    = 'mono_gallery_google_tokens';
	const AUTH_URL         = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL        = 'https://oauth2.googleapis.com/token';
	const PHOTOS_BASE      = 'https://photoslibrary.googleapis.com/v1';
	const SCOPE            = 'https://www.googleapis.com/auth/photoslibrary.readonly';

	// ── Auth flow ────────────────────────────────────────────────────────────

	public static function auth_url(): string {
		$settings = get_option( 'mono_gallery_settings', [] );
		$client   = $settings['google_client_id'] ?? '';

		if ( ! $client ) {
			return '';
		}

		$state = wp_create_nonce( 'mono_gallery_google_oauth' );
		update_option( 'mono_gallery_google_state', $state );

		return add_query_arg( [
			'client_id'     => $client,
			'redirect_uri'  => self::redirect_uri(),
			'response_type' => 'code',
			'scope'         => self::SCOPE,
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state,
		], self::AUTH_URL );
	}

	public static function handle_callback( string $code, string $state ): bool {
		// H-2: verify the incoming $state against the nonce we stored at auth time.
		// wp_verify_nonce( nonce_value, action ) — args were previously swapped.
		if ( ! wp_verify_nonce( $state, 'mono_gallery_google_oauth' ) ) {
			return false;
		}

		$settings = get_option( 'mono_gallery_settings', [] );
		$response = wp_remote_post( self::TOKEN_URL, [
			'body' => [
				'code'          => $code,
				'client_id'     => $settings['google_client_id']     ?? '',
				'client_secret' => $settings['google_client_secret'] ?? '',
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
			],
		] );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			return false;
		}

		$body['expires_at'] = time() + ( (int) ( $body['expires_in'] ?? 3600 ) );
		// M-5: store tokens in a non-autoloaded option so they are not loaded on every
		// page request, reducing exposure surface in serialized option dumps.
		update_option( self::OPTION_TOKENS, $body, false );
		return true;
	}

	public static function is_connected(): bool {
		return ! empty( get_option( self::OPTION_TOKENS ) );
	}

	public static function disconnect(): void {
		delete_option( self::OPTION_TOKENS );
	}

	// ── API calls ───────────────────────────────────────────────────────────

	/** @return array[] List of Google Photos albums */
	public static function list_albums(): array {
		$albums = [];
		$page   = null;

		do {
			$params = [ 'pageSize' => 50 ];
			if ( $page ) {
				$params['pageToken'] = $page;
			}

			$response = self::api_get( 'albums', $params );
			if ( ! $response ) {
				break;
			}

			$albums = array_merge( $albums, $response['albums'] ?? [] );
			$page   = $response['nextPageToken'] ?? null;
		} while ( $page );

		return $albums;
	}

	/**
	 * Import media items from a Google Photos album (or all photos).
	 * Returns [ 'imported' => int, 'skipped' => int, 'errors' => string[] ]
	 */
	public static function import_album( string $google_album_id = '', int $limit = 100 ): array {
		$result = [ 'imported' => 0, 'skipped' => 0, 'errors' => [] ];
		$page   = null;

		do {
			$body = [ 'pageSize' => min( $limit - $result['imported'], 100 ) ];
			if ( $google_album_id ) {
				$body['albumId'] = $google_album_id;
			}
			if ( $page ) {
				$body['pageToken'] = $page;
			}

			$response = self::api_post( 'mediaItems:search', $body );
			if ( ! $response ) {
				break;
			}

			foreach ( $response['mediaItems'] ?? [] as $item ) {
				$res = self::import_item( $item );
				if ( $res === 'imported' ) {
					$result['imported']++;
				} elseif ( $res === 'skipped' ) {
					$result['skipped']++;
				} else {
					$result['errors'][] = $res;
				}

				if ( $result['imported'] >= $limit ) {
					break 2;
				}
			}

			$page = $response['nextPageToken'] ?? null;
		} while ( $page );

		// Run smart album rules over newly imported photos.
		Mono_Gallery_Smart_Albums::run_all();

		return $result;
	}

	private static function import_item( array $item ): string {
		global $wpdb;

		// Skip videos.
		if ( ! isset( $item['mediaMetadata']['photo'] ) ) {
			return 'skipped';
		}

		$source_id = $item['id'];

		// Don't re-import.
		if ( $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}mono_photos WHERE source = 'google' AND source_id = %s",
			$source_id
		) ) ) {
			return 'skipped';
		}

		// Download image. Google Photos requires =d suffix on base URL.
		$download_url = rtrim( $item['baseUrl'], '/' ) . '=d';
		$tmp = download_url( $download_url );

		if ( is_wp_error( $tmp ) ) {
			return $tmp->get_error_message();
		}

		$filename  = sanitize_file_name( ( $item['filename'] ?? 'photo' ) );
		$upload    = wp_upload_dir();
		$dest_dir  = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/originals/';
		$dest_path = $dest_dir . wp_unique_filename( $dest_dir, $filename );

		rename( $tmp, $dest_path );
		@chmod( $dest_path, 0644 );

		$exif = Mono_Gallery_Exif::extract( $dest_path );
		$meta = $item['mediaMetadata'] ?? [];
		$photo_meta = $meta['photo'] ?? [];

		// Google provides some metadata we can trust.
		if ( ! $exif['taken_date'] && ! empty( $meta['creationTime'] ) ) {
			$exif['taken_date'] = date( 'Y-m-d H:i:s', strtotime( $meta['creationTime'] ) );
		}

		[ $w, $h ] = getimagesize( $dest_path ) ?: [ 0, 0 ];

		$id = Mono_Gallery_Photo::insert( array_merge( $exif, [
			'filename'    => basename( $dest_path ),
			'filepath'    => $dest_path,
			'title'       => $item['description'] ?? '',
			'width'       => (int) ( $meta['width']  ?? $w ),
			'height'      => (int) ( $meta['height'] ?? $h ),
			'filesize'    => filesize( $dest_path ),
			'source'      => 'google',
			'source_id'   => $source_id,
		] ) );

		if ( ! $id ) {
			return 'DB insert failed';
		}

		return 'imported';
	}

	// ── HTTP helpers ─────────────────────────────────────────────────────────

	private static function access_token(): ?string {
		$tokens = get_option( self::OPTION_TOKENS );
		if ( ! $tokens ) {
			return null;
		}

		if ( time() >= ( $tokens['expires_at'] ?? 0 ) - 60 ) {
			$tokens = self::refresh_token( $tokens );
			if ( ! $tokens ) {
				return null;
			}
		}

		return $tokens['access_token'];
	}

	private static function refresh_token( array $tokens ): ?array {
		$settings = get_option( 'mono_gallery_settings', [] );
		$response = wp_remote_post( self::TOKEN_URL, [
			'body' => [
				'refresh_token' => $tokens['refresh_token'] ?? '',
				'client_id'     => $settings['google_client_id']     ?? '',
				'client_secret' => $settings['google_client_secret'] ?? '',
				'grant_type'    => 'refresh_token',
			],
		] );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			return null;
		}

		$tokens['access_token'] = $body['access_token'];
		$tokens['expires_at']   = time() + ( (int) ( $body['expires_in'] ?? 3600 ) );
		update_option( self::OPTION_TOKENS, $tokens, false );
		return $tokens;
	}

	private static function api_get( string $endpoint, array $params = [] ): ?array {
		$token = self::access_token();
		if ( ! $token ) {
			return null;
		}

		$url      = add_query_arg( $params, self::PHOTOS_BASE . '/' . $endpoint );
		$response = wp_remote_get( $url, [
			'headers' => [ 'Authorization' => 'Bearer ' . $token ],
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	private static function api_post( string $endpoint, array $body ): ?array {
		$token = self::access_token();
		if ( ! $token ) {
			return null;
		}

		$response = wp_remote_post( self::PHOTOS_BASE . '/' . $endpoint, [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( $body ),
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	private static function redirect_uri(): string {
		return rest_url( 'mono-gallery/v1/google/callback' );
	}
}
