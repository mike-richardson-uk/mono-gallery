<?php
defined( 'ABSPATH' ) || exit;

/**
 * Two-tier cache: Redis (when available via Cloudways) → WordPress transients.
 *
 * Cloudways provisions Redis at 127.0.0.1:6379 by default and installs
 * the redis-cache or WP Redis drop-in. When the WordPress object cache
 * is backed by Redis, wp_cache_* calls hit Redis automatically — no extra
 * configuration needed here. We use wp_cache_* for short-lived data and
 * transients for data that must survive across page loads / cron.
 */
class Mono_Gallery_Cache {

	const GROUP   = 'mono_gallery';
	const VERSION = 1;

	// ── Photo queries ────────────────────────────────────────────────────────

	public static function get_photos( string $key ): mixed {
		return wp_cache_get( self::key( $key ), self::GROUP );
	}

	public static function set_photos( string $key, mixed $value, int $ttl = 300 ): void {
		wp_cache_set( self::key( $key ), $value, self::GROUP, $ttl );
	}

	public static function invalidate_photos(): void {
		// Bump the version key — all existing keys become cache misses.
		$v = (int) wp_cache_get( 'version', self::GROUP );
		wp_cache_set( 'version', $v + 1, self::GROUP, 0 );
	}

	// ── Thumb existence cache ────────────────────────────────────────────────
	// Avoids stat() on every image request for already-generated thumbnails.

	public static function thumb_exists( string $path ): ?bool {
		$val = wp_cache_get( 'thumb:' . md5( $path ), self::GROUP );
		return $val === false ? null : (bool) $val;
	}

	public static function set_thumb_exists( string $path, bool $exists ): void {
		wp_cache_set( 'thumb:' . md5( $path ), $exists, self::GROUP, 3600 );
	}

	// ── EXIF cache ───────────────────────────────────────────────────────────
	// EXIF extraction is expensive — cache results keyed by filepath + mtime.

	public static function get_exif( string $path ): ?array {
		$key = 'exif:' . md5( $path . ':' . @filemtime( $path ) );
		$val = wp_cache_get( $key, self::GROUP );
		return $val === false ? null : $val;
	}

	public static function set_exif( string $path, array $data ): void {
		$key = 'exif:' . md5( $path . ':' . @filemtime( $path ) );
		wp_cache_set( $key, $data, self::GROUP, 86400 );
	}

	// ── Photo count cache ────────────────────────────────────────────────────

	public static function get_count( string $key ): mixed {
		return wp_cache_get( 'count:' . self::key( $key ), self::GROUP );
	}

	public static function set_count( string $key, int $count ): void {
		wp_cache_set( 'count:' . self::key( $key ), $count, self::GROUP, 300 );
	}

	// ── HTTP response caching for protected images ───────────────────────────
	// Store ETag for served files so we can return 304 Not Modified.

	public static function etag( string $path ): string {
		return '"' . md5( $path . ':' . @filemtime( $path ) . ':' . @filesize( $path ) ) . '"';
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	private static function key( string $key ): string {
		$v = (int) wp_cache_get( 'version', self::GROUP );
		return "v{$v}:" . self::VERSION . ':' . $key;
	}

	// ── Redis availability check ─────────────────────────────────────────────

	public static function is_redis_available(): bool {
		if ( ! class_exists( 'Redis' ) && ! class_exists( 'Predis\Client' ) ) {
			return false;
		}
		// WP Redis drop-in sets this global when connected.
		global $redis_server;
		return ! empty( $redis_server ) || defined( 'WP_REDIS_HOST' );
	}

	public static function backend(): string {
		if ( self::is_redis_available() ) {
			return 'Redis';
		}
		if ( function_exists( 'memcache_connect' ) || class_exists( 'Memcached' ) ) {
			return 'Memcached';
		}
		return 'WordPress transients (no persistent cache detected)';
	}
}
