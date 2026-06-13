<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Activator {

	public static function activate(): void {
		self::create_tables();
		self::create_upload_dir();
		self::add_htaccess();
		self::protect_plugin_dir();
		self::write_nginx_config();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	private static function create_tables(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		$photos = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mono_photos (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title           VARCHAR(255)    DEFAULT '',
			description     TEXT            DEFAULT '',
			filename        VARCHAR(255)    NOT NULL,
			filepath        VARCHAR(512)    NOT NULL,
			width           INT             DEFAULT 0,
			height          INT             DEFAULT 0,
			filesize        BIGINT          DEFAULT 0,
			taken_date      DATETIME        NULL,
			upload_date     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			camera_make     VARCHAR(100)    DEFAULT '',
			camera_model    VARCHAR(100)    DEFAULT '',
			lens            VARCHAR(150)    DEFAULT '',
			aperture        VARCHAR(20)     DEFAULT '',
			shutter_speed   VARCHAR(20)     DEFAULT '',
			iso             VARCHAR(20)     DEFAULT '',
			focal_length    VARCHAR(20)     DEFAULT '',
			gps_lat         DECIMAL(10,7)   NULL,
			gps_lng         DECIMAL(10,7)   NULL,
			gps_location    VARCHAR(255)    DEFAULT '',
			source          VARCHAR(20)     DEFAULT 'upload',
			source_id       VARCHAR(255)    DEFAULT '',
			watermark_cache VARCHAR(512)    DEFAULT '',
			PRIMARY KEY (id),
			KEY taken_date  (taken_date),
			KEY source      (source)
		) $charset;";

		$albums = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mono_albums (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name        VARCHAR(255)    NOT NULL,
			slug        VARCHAR(255)    NOT NULL,
			description TEXT            DEFAULT '',
			cover_id    BIGINT UNSIGNED DEFAULT 0,
			type        ENUM('manual','smart') DEFAULT 'manual',
			smart_rules LONGTEXT        DEFAULT NULL,
			sort_order  VARCHAR(20)     DEFAULT 'taken_date_desc',
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY slug (slug)
		) $charset;";

		$photo_albums = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mono_photo_albums (
			photo_id  BIGINT UNSIGNED NOT NULL,
			album_id  BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (photo_id, album_id)
		) $charset;";

		$tags = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mono_tags (
			id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(100)    NOT NULL,
			slug VARCHAR(100)    NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY slug (slug)
		) $charset;";

		$photo_tags = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mono_photo_tags (
			photo_id BIGINT UNSIGNED NOT NULL,
			tag_id   BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (photo_id, tag_id)
		) $charset;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $photos );
		dbDelta( $albums );
		dbDelta( $photo_albums );
		dbDelta( $tags );
		dbDelta( $photo_tags );

		if ( ! get_option( 'mono_gallery_db_version' ) ) {
			update_option( 'mono_gallery_db_version', MONO_GALLERY_VERSION );
		}
	}

	private static function create_upload_dir(): void {
		$upload = wp_upload_dir();
		$base   = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR;

		foreach ( [ $base, "$base/originals", "$base/thumbs", "$base/watermarked", "$base/webp" ] as $dir ) {
			if ( ! file_exists( $dir ) ) {
				wp_mkdir_p( $dir );
			}
		}

		// Protect originals directory from direct web access.
		$htaccess = $base . '/originals/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
		}
	}

	private static function add_htaccess(): void {
		$upload   = wp_upload_dir();
		$base     = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR;
		$htaccess = $base . '/.htaccess';

		$rules = "# Mono Gallery — block direct image access\n"
			. "<FilesMatch \"\\.(jpg|jpeg|png|gif|webp)$\">\n"
			. "  Order deny,allow\n"
			. "  Deny from all\n"
			. "  Allow from 127.0.0.1\n"
			. "</FilesMatch>\n";

		file_put_contents( $htaccess, $rules );
	}

	/**
	 * L-1: Deny direct web access to generated config files in the plugin directory.
	 * The cloudways-nginx.conf contains server paths and is for admin use only.
	 */
	private static function protect_plugin_dir(): void {
		$htaccess = MONO_GALLERY_PATH . '.htaccess';
		if ( file_exists( $htaccess ) ) {
			return;
		}
		file_put_contents( $htaccess, "<FilesMatch \"\\.(conf|log|md|txt)$\">\n  Order deny,allow\n  Deny from all\n</FilesMatch>\n" );
	}

	/**
	 * Write a ready-to-paste Nginx server block snippet.
	 * Cloudways uses Nginx as the primary server; .htaccess works for Apache
	 * backend but Nginx rules are faster. This file is written to the plugin
	 * directory so the admin can copy it into their Cloudways Nginx vhost config.
	 */
	public static function write_nginx_config(): void {
		$upload      = wp_upload_dir();
		$upload_path = str_replace( ABSPATH, '', $upload['basedir'] );
		$home        = parse_url( home_url(), PHP_URL_HOST );
		$config_path = MONO_GALLERY_PATH . 'cloudways-nginx.conf';

		$conf = <<<NGINX
# ============================================================
# Mono Gallery — Nginx config snippet for Cloudways
# ============================================================
# Paste these blocks inside your server {} context via:
#   Cloudways Platform → App → Settings → Nginx Settings → Custom Vhost
# ============================================================

# 1. Block direct access to gallery originals, thumbs, and watermarks.
#    The PHP image proxy is the only authorised delivery path.
location ~* ^/{$upload_path}/mono-gallery/(originals|thumbs|watermarked|webp)/ {
    deny all;
    return 403;
}

# 2. Bypass Varnish + Breeze cache for the protected image proxy endpoint.
#    These URLs are per-user signed tokens and must never be stored by
#    a shared cache layer.
location ~* ^/mono-gallery/img/ {
    # Pass through to PHP-FPM without caching.
    set \$skip_cache 1;
    set \$skip_reason "mono-gallery-protected";

    # If you use Nginx FastCGI cache (not Varnish), add:
    # fastcgi_cache_bypass \$skip_cache;
    # fastcgi_no_cache     \$skip_cache;

    # Increase timeout for large image files.
    fastcgi_read_timeout 120s;
    fastcgi_send_timeout 120s;

    # Enable X-Sendfile — lets Nginx serve the file directly after PHP
    # sets the X-Sendfile header, bypassing PHP's readfile() overhead.
    # Requires mod_xsendfile compiled in (enabled by default on Cloudways).
    # Also set allow_url_fopen = On in Cloudways PHP settings.
    include /etc/nginx/fastcgi_params;
}

# 3. REST API cache bypass — prevent Breeze/Varnish caching API responses.
location ~* ^/wp-json/mono-gallery/ {
    set \$skip_cache 1;
    add_header X-Cache-Bypass "mono-gallery-api" always;
}

# 4. WebP auto-negotiation for static assets (thumbs served directly, if
#    you ever disable the PHP proxy for public non-protected images).
#    Only applies to files in the thumbs dir if you choose to expose them.
map \$http_accept \$webp_suffix {
    default   "";
    "~*image/webp" ".webp";
}
NGINX;

		file_put_contents( $config_path, $conf );
	}
}
