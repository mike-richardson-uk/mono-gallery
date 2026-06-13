<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_REST_API {

	const NS = 'mono-gallery/v1';

	public static function register_routes(): void {
		// Photos.
		register_rest_route( self::NS, '/photos', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'list_photos' ],
			'permission_callback' => '__return_true',
		] );

		register_rest_route( self::NS, '/photos/(?P<id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_photo' ],
			'permission_callback' => '__return_true',
		] );

		register_rest_route( self::NS, '/photos/(?P<id>\d+)', [
			'methods'             => 'PATCH',
			'callback'            => [ __CLASS__, 'update_photo' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/photos/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'callback'            => [ __CLASS__, 'delete_photo' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// Upload.
		register_rest_route( self::NS, '/upload', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'upload_photo' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// Albums.
		register_rest_route( self::NS, '/albums', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'list_albums' ],
			'permission_callback' => '__return_true',
		] );

		register_rest_route( self::NS, '/albums', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'create_album' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/albums/(?P<id>\d+)', [
			'methods'             => 'PATCH',
			'callback'            => [ __CLASS__, 'update_album' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/albums/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'callback'            => [ __CLASS__, 'delete_album' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/albums/(?P<id>\d+)/photos', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'set_album_photos' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// Tags.
		register_rest_route( self::NS, '/tags', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'list_tags' ],
			'permission_callback' => '__return_true',
		] );

		// Google Photos.
		register_rest_route( self::NS, '/google/auth', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'google_auth_url' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// H-1: callback must be authenticated — Google redirects the admin's browser here,
		// so the WordPress session cookie is present and capability check works correctly.
		register_rest_route( self::NS, '/google/callback', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'google_callback' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/google/albums', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'google_albums' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/google/import', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'google_import' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/google/disconnect', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'google_disconnect' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// Apple Photos.
		register_rest_route( self::NS, '/apple/links', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'apple_list_links' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/apple/links', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'apple_add_link' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/apple/links/(?P<index>\d+)', [
			'methods'             => 'DELETE',
			'callback'            => [ __CLASS__, 'apple_remove_link' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		register_rest_route( self::NS, '/apple/import', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'apple_import' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );

		// Smart album rebuild.
		register_rest_route( self::NS, '/smart-albums/rebuild', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'rebuild_smart_albums' ],
			'permission_callback' => [ __CLASS__, 'require_admin' ],
		] );
	}

	// ── Permission ───────────────────────────────────────────────────────────

	public static function require_admin(): bool {
		return current_user_can( 'manage_options' );
	}

	// ── Photo handlers ───────────────────────────────────────────────────────

	public static function list_photos( WP_REST_Request $req ): WP_REST_Response {
		$args   = [
			'album_id' => (int) $req->get_param( 'album_id' ),
			'tag'      => sanitize_text_field( $req->get_param( 'tag' ) ?? '' ),
			'search'   => sanitize_text_field( $req->get_param( 'search' ) ?? '' ),
			'has_gps'  => (bool) $req->get_param( 'has_gps' ),
			'order'    => $req->get_param( 'order' )   ?? 'taken_date',
			'orderby'  => $req->get_param( 'orderby' ) ?? 'DESC',
			'per_page' => min( 100, max( 1, (int) ( $req->get_param( 'per_page' ) ?? 24 ) ) ),
			'page'     => max( 1, (int) ( $req->get_param( 'page' ) ?? 1 ) ),
		];
		$photos = Mono_Gallery_Photo::query( $args );
		$total  = Mono_Gallery_Photo::count( $args );

		return new WP_REST_Response( [
			'photos' => array_map( [ __CLASS__, 'photo_to_json' ], $photos ),
			'total'  => $total,
		] );
	}

	public static function get_photo( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$photo = Mono_Gallery_Photo::get( (int) $req['id'] );
		if ( ! $photo ) {
			return new WP_Error( 'not_found', 'Photo not found', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( self::photo_to_json( $photo, true ) );
	}

	public static function update_photo( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$id = (int) $req['id'];
		if ( ! Mono_Gallery_Photo::get( $id ) ) {
			return new WP_Error( 'not_found', 'Photo not found', [ 'status' => 404 ] );
		}

		$allowed = [ 'title', 'description', 'gps_location' ];
		$data    = [];
		foreach ( $allowed as $key ) {
			$val = $req->get_param( $key );
			if ( null !== $val ) {
				$data[ $key ] = sanitize_text_field( $val );
			}
		}

		if ( $req->get_param( 'tags' ) !== null ) {
			$tags = array_map( 'sanitize_text_field', (array) $req->get_param( 'tags' ) );
			Mono_Gallery_Photo::set_tags( $id, $tags );
		}

		if ( ! empty( $data ) ) {
			Mono_Gallery_Photo::update( $id, $data );
		}

		// Invalidate watermark cache so a regeneration picks up any changes.
		$photo = Mono_Gallery_Photo::get( $id );
		if ( $photo && $photo->watermark_cache && file_exists( $photo->watermark_cache ) ) {
			unlink( $photo->watermark_cache );
			Mono_Gallery_Photo::update( $id, [ 'watermark_cache' => '' ] );
		}

		return new WP_REST_Response( self::photo_to_json( Mono_Gallery_Photo::get( $id ), true ) );
	}

	public static function delete_photo( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$ok = Mono_Gallery_Photo::delete( (int) $req['id'] );
		if ( ! $ok ) {
			return new WP_Error( 'not_found', 'Photo not found', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	public static function upload_photo( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		// M-3: use the REST API's file abstraction rather than reading $_FILES directly.
		$files = $req->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'no_file', 'No file uploaded', [ 'status' => 400 ] );
		}

		$file = $files['file'];

		// H-3: validate MIME type from actual file bytes, not just the extension.
		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$type    = $checked['type'] ?? '';
		if ( ! in_array( $type, [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
			return new WP_Error( 'invalid_type', 'Only JPEG, PNG, and WebP are supported', [ 'status' => 415 ] );
		}

		// Additional binary-level sanity check — ensures the file is a real image,
		// not a file that merely has an image extension.
		if ( ! @getimagesize( $file['tmp_name'] ) ) {
			return new WP_Error( 'invalid_image', 'File does not appear to be a valid image', [ 'status' => 415 ] );
		}

		$upload   = wp_upload_dir();
		$dest_dir = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/originals/';
		$filename = wp_unique_filename( $dest_dir, sanitize_file_name( $file['name'] ) );
		$dest     = $dest_dir . $filename;

		if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
			return new WP_Error( 'upload_failed', 'Could not move uploaded file', [ 'status' => 500 ] );
		}

		@chmod( $dest, 0644 );
		$exif  = Mono_Gallery_Exif::extract( $dest );
		[ $w, $h ] = getimagesize( $dest ) ?: [ 0, 0 ];

		$id = Mono_Gallery_Photo::insert( array_merge( $exif, [
			'filename' => $filename,
			'filepath' => $dest,
			'title'    => sanitize_text_field( $req->get_param( 'title' ) ?? '' ),
			'width'    => $w,
			'height'   => $h,
			'filesize' => filesize( $dest ),
			'source'   => 'upload',
		] ) );

		if ( ! $id ) {
			return new WP_Error( 'db_error', 'Failed to save photo', [ 'status' => 500 ] );
		}

		if ( $req->get_param( 'tags' ) ) {
			$tags = array_map( 'sanitize_text_field', (array) $req->get_param( 'tags' ) );
			Mono_Gallery_Photo::set_tags( $id, $tags );
		}

		if ( $req->get_param( 'album_id' ) ) {
			Mono_Gallery_Album::add_photo( (int) $req->get_param( 'album_id' ), $id );
		}

		Mono_Gallery_Smart_Albums::run_all();

		return new WP_REST_Response( self::photo_to_json( Mono_Gallery_Photo::get( $id ) ), 201 );
	}

	// ── Album handlers ───────────────────────────────────────────────────────

	public static function list_albums(): WP_REST_Response {
		return new WP_REST_Response( Mono_Gallery_Album::all() );
	}

	public static function create_album( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$name = sanitize_text_field( $req->get_param( 'name' ) ?? '' );
		if ( ! $name ) {
			return new WP_Error( 'missing_name', 'Album name is required', [ 'status' => 400 ] );
		}

		$type  = in_array( $req->get_param( 'type' ), [ 'manual', 'smart' ], true )
			? $req->get_param( 'type' ) : 'manual';
		$rules = $req->get_param( 'smart_rules' ) ? wp_json_encode( $req->get_param( 'smart_rules' ) ) : null;

		$id = Mono_Gallery_Album::create( [
			'name'        => $name,
			'description' => sanitize_textarea_field( $req->get_param( 'description' ) ?? '' ),
			'type'        => $type,
			'smart_rules' => $rules,
		] );

		if ( ! $id ) {
			return new WP_Error( 'db_error', 'Failed to create album', [ 'status' => 500 ] );
		}

		if ( $type === 'smart' ) {
			Mono_Gallery_Smart_Albums::run( $id );
		}

		return new WP_REST_Response( Mono_Gallery_Album::get( $id ), 201 );
	}

	public static function update_album( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$id = (int) $req['id'];
		if ( ! Mono_Gallery_Album::get( $id ) ) {
			return new WP_Error( 'not_found', 'Album not found', [ 'status' => 404 ] );
		}

		$data = [];
		foreach ( [ 'name', 'description' ] as $key ) {
			if ( $req->get_param( $key ) !== null ) {
				$data[ $key ] = sanitize_text_field( $req->get_param( $key ) );
			}
		}

		// M-6: validate sort_order against an explicit allowlist before storing,
		// to prevent future SQL injection if the value were ever used in a query directly.
		$allowed_sort = [ 'taken_date_asc', 'taken_date_desc', 'upload_date_asc', 'upload_date_desc', 'title_asc', 'title_desc' ];
		if ( $req->get_param( 'sort_order' ) !== null ) {
			$sort = $req->get_param( 'sort_order' );
			if ( in_array( $sort, $allowed_sort, true ) ) {
				$data['sort_order'] = $sort;
			}
		}

		if ( $req->get_param( 'cover_id' ) !== null ) {
			$data['cover_id'] = (int) $req->get_param( 'cover_id' );
		}

		if ( $req->get_param( 'smart_rules' ) !== null ) {
			$data['smart_rules'] = wp_json_encode( $req->get_param( 'smart_rules' ) );
			Mono_Gallery_Smart_Albums::run( $id );
		}

		Mono_Gallery_Album::update( $id, $data );
		return new WP_REST_Response( Mono_Gallery_Album::get( $id ) );
	}

	public static function delete_album( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$ok = Mono_Gallery_Album::delete( (int) $req['id'] );
		if ( ! $ok ) {
			return new WP_Error( 'not_found', 'Album not found', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	public static function set_album_photos( WP_REST_Request $req ): WP_REST_Response {
		$ids = array_map( 'intval', (array) ( $req->get_param( 'photo_ids' ) ?? [] ) );
		Mono_Gallery_Album::set_photos( (int) $req['id'], $ids );
		return new WP_REST_Response( [ 'updated' => true ] );
	}

	// ── Tags ─────────────────────────────────────────────────────────────────

	public static function list_tags(): WP_REST_Response {
		return new WP_REST_Response( Mono_Gallery_Photo::all_tags() );
	}

	// ── Google Photos ────────────────────────────────────────────────────────

	public static function google_auth_url(): WP_REST_Response|WP_Error {
		$url = Mono_Gallery_Google_Photos::auth_url();
		if ( ! $url ) {
			return new WP_Error( 'not_configured', 'Google client credentials not set', [ 'status' => 400 ] );
		}
		return new WP_REST_Response( [ 'url' => $url ] );
	}

	public static function google_callback( WP_REST_Request $req ): void {
		$code  = $req->get_param( 'code' )  ?? '';
		$state = $req->get_param( 'state' ) ?? '';
		$ok    = Mono_Gallery_Google_Photos::handle_callback( $code, $state );
		$page  = admin_url( 'admin.php?page=mono-gallery-import&google=' . ( $ok ? 'connected' : 'error' ) );
		wp_redirect( $page );
		exit;
	}

	public static function google_albums(): WP_REST_Response {
		return new WP_REST_Response( Mono_Gallery_Google_Photos::list_albums() );
	}

	public static function google_import( WP_REST_Request $req ): WP_REST_Response {
		$album_id = sanitize_text_field( $req->get_param( 'album_id' ) ?? '' );
		$limit    = min( 500, max( 1, (int) ( $req->get_param( 'limit' ) ?? 100 ) ) );
		$result   = Mono_Gallery_Google_Photos::import_album( $album_id, $limit );
		return new WP_REST_Response( $result );
	}

	public static function google_disconnect(): WP_REST_Response {
		Mono_Gallery_Google_Photos::disconnect();
		return new WP_REST_Response( [ 'disconnected' => true ] );
	}

	// ── Apple Photos ─────────────────────────────────────────────────────────

	public static function apple_list_links(): WP_REST_Response {
		$links = array_map( function ( $l, $i ) {
			return [ 'index' => $i, 'label' => $l['label'], 'url' => $l['url'] ];
		}, Mono_Gallery_Apple_Photos::get_links(), array_keys( Mono_Gallery_Apple_Photos::get_links() ) );
		return new WP_REST_Response( $links );
	}

	public static function apple_add_link( WP_REST_Request $req ): WP_REST_Response|WP_Error {
		$url   = esc_url_raw( $req->get_param( 'url' ) ?? '' );
		$label = sanitize_text_field( $req->get_param( 'label' ) ?? '' );
		$ok    = Mono_Gallery_Apple_Photos::add_link( $url, $label );
		if ( ! $ok ) {
			return new WP_Error( 'invalid_url', 'Not a valid iCloud shared album URL', [ 'status' => 400 ] );
		}
		return new WP_REST_Response( [ 'added' => true ] );
	}

	public static function apple_remove_link( WP_REST_Request $req ): WP_REST_Response {
		Mono_Gallery_Apple_Photos::remove_link( (int) $req['index'] );
		return new WP_REST_Response( [ 'removed' => true ] );
	}

	public static function apple_import( WP_REST_Request $req ): WP_REST_Response {
		$index  = (int) $req->get_param( 'index' );
		$limit  = min( 500, max( 1, (int) ( $req->get_param( 'limit' ) ?? 100 ) ) );
		$result = Mono_Gallery_Apple_Photos::import_link( $index, $limit );
		return new WP_REST_Response( $result );
	}

	// ── Smart albums ─────────────────────────────────────────────────────────

	public static function rebuild_smart_albums(): WP_REST_Response {
		Mono_Gallery_Smart_Albums::run_all();
		return new WP_REST_Response( [ 'rebuilt' => true ] );
	}

	// ── Serialization ────────────────────────────────────────────────────────

	private static function photo_to_json( object $photo, bool $full = false ): array {
		$out = [
			'id'      => (int) $photo->id,
			'title'   => $photo->title,
			'width'   => (int) $photo->width,
			'height'  => (int) $photo->height,
			'urls'    => [
				'thumb'  => Mono_Gallery_Image_Server::url( (int) $photo->id, 'thumb' ),
				'medium' => Mono_Gallery_Image_Server::url( (int) $photo->id, 'medium' ),
				'large'  => Mono_Gallery_Image_Server::url( (int) $photo->id, 'large' ),
			],
		];

		if ( $full ) {
			$out['description']   = $photo->description;
			$out['taken_date']    = $photo->taken_date;
			$out['camera_make']   = $photo->camera_make;
			$out['camera_model']  = $photo->camera_model;
			$out['lens']          = $photo->lens;
			$out['aperture']      = $photo->aperture;
			$out['shutter_speed'] = $photo->shutter_speed;
			$out['iso']           = $photo->iso;
			$out['focal_length']  = $photo->focal_length;
			$out['gps_lat']       = $photo->gps_lat ? (float) $photo->gps_lat : null;
			$out['gps_lng']       = $photo->gps_lng ? (float) $photo->gps_lng : null;
			$out['gps_location']  = $photo->gps_location;
			$out['source']        = $photo->source;
			$out['tags']          = $photo->tags ? explode( ',', $photo->tags ) : [];
		}

		return $out;
	}
}
