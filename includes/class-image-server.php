<?php
defined( 'ABSPATH' ) || exit;

/**
 * Handles protected image delivery and server-side watermarking.
 *
 * URL scheme: /mono-gallery/img/{id}/{size}/{token}
 *   - token = HMAC-SHA256( "{id}:{size}", AUTH_KEY ) — prevents enumeration
 *   - Referrer must match home domain (enforced in JS via overlay + here)
 *   - Watermark applied on first request, cached to disk
 */
class Mono_Gallery_Image_Server {

	const QUERY_VAR_ID   = 'mono_gallery_img';
	const QUERY_VAR_SIZE = 'mono_gallery_size';
	const QUERY_VAR_TOK  = 'mono_gallery_tok';

	public static function register_rewrite(): void {
		add_rewrite_rule(
			'^mono-gallery/img/([0-9]+)/([a-z]+)/([a-zA-Z0-9_-]+)/?$',
			'index.php?' . self::QUERY_VAR_ID . '=$matches[1]&' . self::QUERY_VAR_SIZE . '=$matches[2]&' . self::QUERY_VAR_TOK . '=$matches[3]',
			'top'
		);
		add_filter( 'query_vars', function ( $vars ) {
			$vars[] = self::QUERY_VAR_ID;
			$vars[] = self::QUERY_VAR_SIZE;
			$vars[] = self::QUERY_VAR_TOK;
			return $vars;
		} );
	}

	public static function handle_request(): void {
		$id   = (int) get_query_var( self::QUERY_VAR_ID );
		$size = get_query_var( self::QUERY_VAR_SIZE );
		$tok  = get_query_var( self::QUERY_VAR_TOK );

		if ( ! $id || ! $size ) {
			return;
		}

		// Validate HMAC token (current or previous 24-hour window).
		if ( ! self::validate_token( $id, $size, $tok ) ) {
			status_header( 403 );
			exit( 'Forbidden' );
		}

		// Validate referrer — must come from this site.
		$referrer = $_SERVER['HTTP_REFERER'] ?? '';
		if ( $referrer && ! str_starts_with( $referrer, home_url() ) ) {
			status_header( 403 );
			exit( 'Forbidden' );
		}

		$photo = Mono_Gallery_Photo::get( $id );
		if ( ! $photo ) {
			status_header( 404 );
			exit;
		}

		$allowed_sizes = array_keys( Mono_Gallery_Photo::sizes() );
		if ( ! in_array( $size, $allowed_sizes, true ) ) {
			$size = 'medium';
		}

		$filepath = self::resolve_file( $photo, $size );

		if ( ! $filepath || ! file_exists( $filepath ) ) {
			status_header( 404 );
			exit;
		}

		// Apply watermark if enabled.
		$settings = get_option( 'mono_gallery_settings', [] );
		if ( ! empty( $settings['watermark_enabled'] ) ) {
			$filepath = self::watermark( $photo, $filepath, $settings );
		}

		// Serve WebP to browsers that accept it (saves ~30% bandwidth).
		$served_path = $filepath;
		if ( ! empty( $settings['webp_enabled'] ) && Mono_Gallery_WebP::client_accepts() ) {
			$webp = Mono_Gallery_WebP::get_or_create( $filepath );
			if ( $webp ) {
				$served_path = $webp;
			}
		}

		// 304 Not Modified support — reduces bandwidth on repeat views.
		$etag = Mono_Gallery_Cache::etag( $served_path );
		if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag ) {
			status_header( 304 );
			exit;
		}

		$mime = ( $served_path !== $filepath && str_ends_with( $served_path, '.webp' ) )
			? 'image/webp'
			: ( mime_content_type( $served_path ) ?: 'image/jpeg' );

		// Headers:
		// - private, no-store: bypass Cloudways Varnish + Breeze for protected images.
		// - X-Accel-Buffering: off: stops Nginx buffering the full file in memory before sending.
		// - X-Cache-Bypass: 1: Cloudways Breeze reads this to skip its own cache layer.
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $served_path ) );
		header( 'ETag: ' . $etag );
		header( 'Cache-Control: private, no-store, no-cache' );
		header( 'X-Accel-Buffering: no' );
		header( 'X-Cache-Bypass: 1' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Security-Policy: frame-ancestors ' . home_url() );

		// Use X-Sendfile when available (Cloudways can enable mod_xsendfile).
		// This hands file serving back to Nginx/Apache — much faster than readfile().
		if ( function_exists( 'apache_get_modules' ) && in_array( 'mod_xsendfile', apache_get_modules(), true ) ) {
			header( 'X-Sendfile: ' . $served_path );
		} else {
			readfile( $served_path );
		}
		exit;
	}

	/**
	 * M-1: Tokens include a 24-hour time window so a leaked URL eventually expires.
	 * We accept the current window and the previous one to handle tokens generated
	 * just before midnight without breaking in-flight requests.
	 */
	public static function make_token( int $id, string $size, int $window = 0 ): string {
		$secret  = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt( 'auth' );
		$slot    = floor( time() / 86400 ) + $window; // 24-hour window
		return hash_hmac( 'sha256', "$id:$size:$slot", $secret );
	}

	private static function validate_token( int $id, string $size, string $tok ): bool {
		// Accept current window or the previous one (handles near-boundary requests).
		return hash_equals( self::make_token( $id, $size, 0 ), $tok )
			|| hash_equals( self::make_token( $id, $size, -1 ), $tok );
	}

	public static function url( int $id, string $size = 'medium' ): string {
		$token = self::make_token( $id, $size );
		return home_url( "/mono-gallery/img/$id/$size/$token" );
	}

	// ── Thumbnail resolution ─────────────────────────────────────────────

	private static function resolve_file( object $photo, string $size ): ?string {
		if ( $size === 'large' ) {
			// Large serves the original (which lives in the protected dir).
			return file_exists( $photo->filepath ) ? $photo->filepath : null;
		}

		$thumb = Mono_Gallery_Photo::thumb_path( $photo->id, $photo->filename, $size );
		if ( file_exists( $thumb ) ) {
			return $thumb;
		}

		// Generate thumbnail on-demand.
		return self::generate_thumb( $photo->filepath, $thumb, $size );
	}

	private static function generate_thumb( string $src, string $dest, string $size ): ?string {
		$sizes = Mono_Gallery_Photo::sizes();
		if ( ! isset( $sizes[ $size ] ) ) {
			return null;
		}
		[ 'w' => $max_w, 'h' => $max_h ] = $sizes[ $size ];

		if ( ! function_exists( 'imagecreatefromjpeg' ) ) {
			return null;
		}

		$info = @getimagesize( $src );
		if ( ! $info ) {
			return null;
		}

		[ $orig_w, $orig_h, $type ] = $info;
		$ratio  = min( $max_w / $orig_w, $max_h / $orig_h, 1.0 );
		$new_w  = (int) round( $orig_w * $ratio );
		$new_h  = (int) round( $orig_h * $ratio );

		$src_img = match ( $type ) {
			IMAGETYPE_JPEG => @imagecreatefromjpeg( $src ),
			IMAGETYPE_PNG  => @imagecreatefrompng( $src ),
			IMAGETYPE_WEBP => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $src ) : false,
			default        => false,
		};

		if ( ! $src_img ) {
			return null;
		}

		$dest_img = imagecreatetruecolor( $new_w, $new_h );
		imagecopyresampled( $dest_img, $src_img, 0, 0, 0, 0, $new_w, $new_h, $orig_w, $orig_h );
		imagejpeg( $dest_img, $dest, 85 );
		imagedestroy( $src_img );
		imagedestroy( $dest_img );

		return $dest;
	}

	// ── Watermark ───────────────────────────────────────────────────────────

	private static function watermark( object $photo, string $filepath, array $settings ): string {
		$upload     = wp_upload_dir();
		$wm_dir     = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/watermarked/';

		// M-4: cache key uses only the watermark-relevant settings — not the full
		// $settings array, which would include OAuth client secrets.
		$wm_keys    = [
			$filepath,
			$settings['watermark_text']     ?? '',
			$settings['watermark_position'] ?? '',
			$settings['watermark_opacity']  ?? '',
			$settings['watermark_size']     ?? '',
		];
		$cache_name = md5( implode( '|', $wm_keys ) ) . '.jpg';
		$cached     = $wm_dir . $cache_name;

		if ( file_exists( $cached ) ) {
			return $cached;
		}

		$text     = $settings['watermark_text']     ?? ( '© ' . get_bloginfo( 'name' ) );
		$position = $settings['watermark_position']  ?? 'bottom-right';
		$opacity  = (int) ( $settings['watermark_opacity'] ?? 30 );
		$size     = (int) ( $settings['watermark_size']    ?? 14 );

		$info = @getimagesize( $filepath );
		if ( ! $info ) {
			return $filepath;
		}

		[ $w, $h, $type ] = $info;

		$img = match ( $type ) {
			IMAGETYPE_JPEG => @imagecreatefromjpeg( $filepath ),
			IMAGETYPE_PNG  => @imagecreatefrompng( $filepath ),
			default        => false,
		};

		if ( ! $img ) {
			return $filepath;
		}

		// Scale font size relative to image width.
		$font_size = max( 10, (int) ( $w * ( $size / 1000 ) ) );
		$padding   = (int) ( $w * 0.015 );

		// We use imagettftext if a TTF font is available, else imagestring.
		$font_path = MONO_GALLERY_PATH . 'assets/fonts/mono.ttf';
		$use_ttf   = file_exists( $font_path ) && function_exists( 'imagettftext' );

		if ( $use_ttf ) {
			$bbox   = imagettfbbox( $font_size, 0, $font_path, $text );
			$text_w = abs( $bbox[4] - $bbox[0] );
			$text_h = abs( $bbox[5] - $bbox[1] );
		} else {
			$text_w = strlen( $text ) * 6;
			$text_h = 12;
		}

		[ $tx, $ty ] = self::watermark_position( $position, $w, $h, $text_w, $text_h, $padding );

		// Semi-transparent white text — create on a temp image and merge.
		$overlay = imagecreatetruecolor( $w, $h );
		imagecopy( $overlay, $img, 0, 0, 0, 0, $w, $h );

		$alpha_val = (int) round( 127 - ( $opacity / 100 * 127 ) );
		$color     = imagecolorallocatealpha( $overlay, 255, 255, 255, $alpha_val );

		if ( $use_ttf ) {
			// Drop shadow for legibility on dark backgrounds.
			$shadow = imagecolorallocatealpha( $overlay, 0, 0, 0, $alpha_val );
			imagettftext( $overlay, $font_size, 0, $tx + 1, $ty + 1, $shadow, $font_path, $text );
			imagettftext( $overlay, $font_size, 0, $tx, $ty, $color, $font_path, $text );
		} else {
			imagestring( $overlay, 3, $tx, $ty, $text, $color );
		}

		imagecopymerge( $img, $overlay, 0, 0, 0, 0, $w, $h, 100 );
		imagedestroy( $overlay );

		// M-2: write to a temp file then rename atomically to avoid concurrent requests
		// producing a corrupt cache file (TOCTOU race condition).
		$tmp = $cached . '.tmp.' . getmypid();
		imagejpeg( $img, $tmp, 88 );
		imagedestroy( $img );

		if ( file_exists( $tmp ) ) {
			rename( $tmp, $cached );
		}

		return $cached;
	}

	private static function watermark_position(
		string $pos, int $w, int $h, int $tw, int $th, int $pad
	): array {
		return match ( $pos ) {
			'top-left'      => [ $pad,              $pad + $th      ],
			'top-center'    => [ ($w - $tw) / 2,    $pad + $th      ],
			'top-right'     => [ $w - $tw - $pad,   $pad + $th      ],
			'center-left'   => [ $pad,              ($h + $th) / 2  ],
			'center'        => [ ($w - $tw) / 2,    ($h + $th) / 2  ],
			'center-right'  => [ $w - $tw - $pad,   ($h + $th) / 2  ],
			'bottom-left'   => [ $pad,              $h - $pad       ],
			'bottom-center' => [ ($w - $tw) / 2,    $h - $pad       ],
			default         => [ $w - $tw - $pad,   $h - $pad       ], // bottom-right
		};
	}
}
