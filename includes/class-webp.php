<?php
defined( 'ABSPATH' ) || exit;

/**
 * WebP conversion and serving.
 *
 * On first request for a JPEG/PNG, converts it to WebP and caches the result.
 * Subsequent requests for browsers that send Accept: image/webp get the
 * WebP version automatically. The original file is never replaced.
 *
 * Cloudways note: Varnish/Breeze may not vary by Accept header by default.
 * Images are served through the PHP proxy, so Varnish is bypassed — the
 * PHP layer handles Accept negotiation correctly.
 */
class Mono_Gallery_WebP {

	public static function is_supported(): bool {
		return function_exists( 'imagewebp' );
	}

	public static function client_accepts(): bool {
		$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
		return str_contains( $accept, 'image/webp' );
	}

	/**
	 * Given a source JPEG/PNG path, return the path to the WebP version.
	 * Generates it on first call. Returns null if conversion not possible.
	 */
	public static function get_or_create( string $src_path ): ?string {
		if ( ! self::is_supported() ) {
			return null;
		}

		$info = pathinfo( $src_path );
		$ext  = strtolower( $info['extension'] ?? '' );

		if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png' ], true ) ) {
			return null;
		}

		$webp_path = $info['dirname'] . '/' . $info['filename'] . '.webp';

		if ( file_exists( $webp_path ) ) {
			return $webp_path;
		}

		return self::convert( $src_path, $webp_path ) ? $webp_path : null;
	}

	private static function convert( string $src, string $dest ): bool {
		$info = @getimagesize( $src );
		if ( ! $info ) {
			return false;
		}

		[ , , $type ] = $info;

		$img = match ( $type ) {
			IMAGETYPE_JPEG => @imagecreatefromjpeg( $src ),
			IMAGETYPE_PNG  => @imagecreatefrompng( $src ),
			default        => false,
		};

		if ( ! $img ) {
			return false;
		}

		// Preserve transparency for PNG.
		if ( $type === IMAGETYPE_PNG ) {
			imagepalettetotruecolor( $img );
			imagealphablending( $img, true );
			imagesavealpha( $img, true );
		}

		$quality = 82; // Good balance: visually lossless, ~25-35% smaller than JPEG.
		$ok      = imagewebp( $img, $dest, $quality );
		imagedestroy( $img );

		return $ok && file_exists( $dest );
	}

	/**
	 * Delete WebP cache files when an original is deleted.
	 */
	public static function purge( string $src_path ): void {
		$info      = pathinfo( $src_path );
		$webp_path = $info['dirname'] . '/' . $info['filename'] . '.webp';
		if ( file_exists( $webp_path ) ) {
			unlink( $webp_path );
		}
	}

	/**
	 * Estimate potential savings across the library — shown on the settings page.
	 */
	public static function library_stats(): array {
		$upload    = wp_upload_dir();
		$thumb_dir = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/thumbs/';

		$jpegs    = glob( $thumb_dir . '*.{jpg,jpeg}', GLOB_BRACE ) ?: [];
		$webps    = glob( $thumb_dir . '*.webp' )                   ?: [];

		$jpeg_bytes = array_sum( array_map( 'filesize', $jpegs ) );
		$webp_bytes = array_sum( array_map( 'filesize', $webps ) );

		return [
			'jpeg_count'    => count( $jpegs ),
			'webp_count'    => count( $webps ),
			'jpeg_mb'       => round( $jpeg_bytes / 1048576, 1 ),
			'webp_mb'       => round( $webp_bytes / 1048576, 1 ),
			'converted_pct' => count( $jpegs ) ? round( count( $webps ) / count( $jpegs ) * 100 ) : 0,
		];
	}
}
