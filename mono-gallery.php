<?php
/**
 * Plugin Name: Mono Gallery
 * Plugin URI:  https://github.com/mike-richardson-uk/mono-gallery
 * Description: Minimal monochrome photography gallery with EXIF metadata, smart albums, map view, and image protection.
 * Version:     1.0.0
 * Author:      Mike Richardson
 * License:     GPL-2.0+
 * Text Domain: mono-gallery
 */

defined( 'ABSPATH' ) || exit;

define( 'MONO_GALLERY_VERSION', '1.0.0' );
define( 'MONO_GALLERY_PATH',    plugin_dir_path( __FILE__ ) );
define( 'MONO_GALLERY_URL',     plugin_dir_url( __FILE__ ) );
define( 'MONO_GALLERY_UPLOAD_DIR', 'mono-gallery' );

require_once MONO_GALLERY_PATH . 'includes/class-cache.php';
require_once MONO_GALLERY_PATH . 'includes/class-webp.php';
require_once MONO_GALLERY_PATH . 'includes/class-activator.php';
require_once MONO_GALLERY_PATH . 'includes/class-photo.php';
require_once MONO_GALLERY_PATH . 'includes/class-album.php';
require_once MONO_GALLERY_PATH . 'includes/class-exif.php';
require_once MONO_GALLERY_PATH . 'includes/class-image-server.php';
require_once MONO_GALLERY_PATH . 'includes/class-google-photos.php';
require_once MONO_GALLERY_PATH . 'includes/class-apple-photos.php';
require_once MONO_GALLERY_PATH . 'includes/class-smart-albums.php';
require_once MONO_GALLERY_PATH . 'includes/class-rest-api.php';
require_once MONO_GALLERY_PATH . 'admin/class-admin.php';
require_once MONO_GALLERY_PATH . 'public/class-shortcode.php';

register_activation_hook( __FILE__,   [ 'Mono_Gallery_Activator', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'Mono_Gallery_Activator', 'deactivate' ] );

add_action( 'init',       [ 'Mono_Gallery_Image_Server', 'register_rewrite' ] );
add_action( 'init',       [ 'Mono_Gallery_Shortcode',    'register' ] );
add_action( 'rest_api_init', [ 'Mono_Gallery_REST_API', 'register_routes' ] );
add_action( 'template_redirect', [ 'Mono_Gallery_Image_Server', 'handle_request' ] );

if ( is_admin() ) {
	new Mono_Gallery_Admin();
}
