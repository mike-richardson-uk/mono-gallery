<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Shortcode {

	public static function register(): void {
		add_shortcode( 'mono_gallery', [ __CLASS__, 'render_gallery' ] );
		add_shortcode( 'mono_album',   [ __CLASS__, 'render_album' ] );
		add_shortcode( 'mono_map',     [ __CLASS__, 'render_map' ] );

		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
	}

	public static function enqueue_assets(): void {
		if ( ! is_singular() ) {
			return;
		}

		wp_enqueue_style(
			'mono-gallery',
			MONO_GALLERY_URL . 'public/css/gallery.css',
			[],
			MONO_GALLERY_VERSION
		);

		// Leaflet for map view — loaded from unpkg with Subresource Integrity hashes
		// (L-4) so a compromised CDN cannot inject malicious JS/CSS.
		wp_enqueue_style( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', [], '1.9.4' );
		wp_enqueue_script( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', [], '1.9.4', true );
		wp_script_add_data( 'leaflet', 'crossorigin', 'anonymous' );
		wp_style_add_data(  'leaflet', 'crossorigin', 'anonymous' );

		// Attach SRI integrity attributes via the loader tag filters.
		add_filter( 'script_loader_tag', [ __CLASS__, 'add_leaflet_sri_script' ], 10, 2 );
		add_filter( 'style_loader_tag',  [ __CLASS__, 'add_leaflet_sri_style'  ], 10, 2 );

		wp_enqueue_script(
			'mono-gallery',
			MONO_GALLERY_URL . 'public/js/gallery.js',
			[ 'leaflet' ],
			MONO_GALLERY_VERSION,
			true
		);

		$settings = get_option( 'mono_gallery_settings', [] );
		wp_localize_script( 'mono-gallery', 'monoGallery', [
			'apiBase'         => rest_url( 'mono-gallery/v1' ),
			'blockShortcuts'  => ! empty( $settings['block_shortcuts'] ),
			'siteUrl'         => home_url(),
		] );
	}

	// ── Leaflet SRI ──────────────────────────────────────────────────────────

	// SHA-384 hashes verified against unpkg CDN for Leaflet 1.9.4.
	const LEAFLET_JS_SRI  = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
	const LEAFLET_CSS_SRI = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';

	public static function add_leaflet_sri_script( string $tag, string $handle ): string {
		if ( $handle !== 'leaflet' ) {
			return $tag;
		}
		return str_replace( ' src=', ' integrity="' . self::LEAFLET_JS_SRI . '" crossorigin="anonymous" src=', $tag );
	}

	public static function add_leaflet_sri_style( string $tag, string $handle ): string {
		if ( $handle !== 'leaflet' ) {
			return $tag;
		}
		return str_replace( ' href=', ' integrity="' . self::LEAFLET_CSS_SRI . '" crossorigin="anonymous" href=', $tag );
	}

	// ── [mono_gallery] ───────────────────────────────────────────────────────

	public static function render_gallery( array $atts ): string {
		$atts = shortcode_atts( [
			'album'    => '',
			'tag'      => '',
			'per_page' => 24,
			'columns'  => 3,
			'layout'   => 'grid',   // grid | masonry
			'show_map' => 'false',
		], $atts );

		$album_id = 0;
		if ( $atts['album'] ) {
			$album = Mono_Gallery_Album::get_by_slug( $atts['album'] )
				?? Mono_Gallery_Album::get( (int) $atts['album'] );
			$album_id = $album ? (int) $album->id : 0;
		}

		$photos = Mono_Gallery_Photo::query( [
			'album_id' => $album_id,
			'tag'      => $atts['tag'],
			'per_page' => (int) $atts['per_page'],
		] );

		ob_start();
		?>
		<div class="mono-gallery"
			data-layout="<?php echo esc_attr( $atts['layout'] ); ?>"
			data-columns="<?php echo esc_attr( $atts['columns'] ); ?>"
			data-album="<?php echo esc_attr( $album_id ); ?>"
			data-tag="<?php echo esc_attr( $atts['tag'] ); ?>">

			<div class="mono-gallery-filters">
				<input class="mono-filter-search" type="search" placeholder="Search…" aria-label="Search photos">
			</div>

			<div class="mono-gallery-grid" style="--columns:<?php echo (int) $atts['columns']; ?>">
				<?php foreach ( $photos as $photo ): ?>
				<div class="mono-gallery-item"
					data-id="<?php echo (int) $photo->id; ?>"
					data-w="<?php echo (int) $photo->width; ?>"
					data-h="<?php echo (int) $photo->height; ?>">
					<div class="mono-gallery-img-wrap">
						<div class="mono-gallery-overlay"></div>
						<img
							src="<?php echo esc_url( Mono_Gallery_Image_Server::url( (int) $photo->id, 'thumb' ) ); ?>"
							loading="lazy"
							draggable="false"
							alt="<?php echo esc_attr( $photo->title ?: '' ); ?>"
							oncontextmenu="return false">
					</div>
					<?php if ( $photo->title ): ?>
					<p class="mono-gallery-caption"><?php echo esc_html( $photo->title ); ?></p>
					<?php endif; ?>
				</div>
				<?php endforeach; ?>
			</div>

			<?php if ( $atts['show_map'] === 'true' ): ?>
			<div class="mono-gallery-map" id="mono-map-<?php echo esc_attr( uniqid() ); ?>"
				data-album="<?php echo esc_attr( $album_id ); ?>"
				data-tag="<?php echo esc_attr( $atts['tag'] ); ?>"></div>
			<?php endif; ?>
		</div>

		<!-- Lightbox -->
		<div class="mono-lightbox" id="mono-lightbox" aria-modal="true" role="dialog" aria-label="Photo viewer">
			<button class="mono-lb-close" aria-label="Close">✕</button>
			<button class="mono-lb-prev"  aria-label="Previous">‹</button>
			<button class="mono-lb-next"  aria-label="Next">›</button>
			<div class="mono-lb-img-wrap">
				<div class="mono-lb-overlay"></div>
				<img class="mono-lb-img" src="" alt="" draggable="false" oncontextmenu="return false">
			</div>
			<div class="mono-lb-panel">
				<h3 class="mono-lb-title"></h3>
				<div class="mono-lb-exif"></div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── [mono_album slug="x"] ────────────────────────────────────────────────

	public static function render_album( array $atts ): string {
		$atts = shortcode_atts( [ 'id' => '', 'slug' => '' ], $atts );
		if ( $atts['slug'] ) {
			$atts['album'] = $atts['slug'];
		} elseif ( $atts['id'] ) {
			$atts['album'] = $atts['id'];
		}
		return self::render_gallery( $atts );
	}

	// ── [mono_map] ───────────────────────────────────────────────────────────

	public static function render_map( array $atts ): string {
		$atts  = shortcode_atts( [ 'height' => '500px', 'album' => '', 'tag' => '' ], $atts );
		$uid   = 'mono-map-' . uniqid();
		return sprintf(
			'<div class="mono-gallery-map standalone" id="%s" style="height:%s" data-album="%s" data-tag="%s"></div>',
			esc_attr( $uid ),
			esc_attr( $atts['height'] ),
			esc_attr( $atts['album'] ),
			esc_attr( $atts['tag'] )
		);
	}
}
