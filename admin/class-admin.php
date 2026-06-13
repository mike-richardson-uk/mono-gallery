<?php
defined( 'ABSPATH' ) || exit;

class Mono_Gallery_Admin {

	public function __construct() {
		add_action( 'admin_menu',            [ $this, 'register_menus' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_post_mono_gallery_save_settings', [ $this, 'save_settings' ] );
	}

	public function register_menus(): void {
		add_menu_page(
			'Mono Gallery',
			'Mono Gallery',
			'manage_options',
			'mono-gallery',
			[ $this, 'page_library' ],
			'dashicons-format-gallery',
			30
		);

		add_submenu_page( 'mono-gallery', 'Library',     'Library',     'manage_options', 'mono-gallery',         [ $this, 'page_library' ] );
		add_submenu_page( 'mono-gallery', 'Albums',      'Albums',      'manage_options', 'mono-gallery-albums',  [ $this, 'page_albums' ] );
		add_submenu_page( 'mono-gallery', 'Import',      'Import',      'manage_options', 'mono-gallery-import',  [ $this, 'page_import' ] );
		add_submenu_page( 'mono-gallery', 'Settings',    'Settings',    'manage_options', 'mono-gallery-settings',[ $this, 'page_settings' ] );
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'mono-gallery' ) ) {
			return;
		}

		wp_enqueue_style(
			'mono-gallery-admin',
			MONO_GALLERY_URL . 'admin/css/admin.css',
			[],
			MONO_GALLERY_VERSION
		);

		wp_enqueue_script(
			'mono-gallery-admin',
			MONO_GALLERY_URL . 'admin/js/admin.js',
			[ 'wp-api-fetch', 'wp-i18n' ],
			MONO_GALLERY_VERSION,
			true
		);

		wp_localize_script( 'mono-gallery-admin', 'monoGalleryAdmin', [
			'apiBase'   => rest_url( 'mono-gallery/v1' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'uploadMax' => wp_max_upload_size(),
			'googleConnected' => Mono_Gallery_Google_Photos::is_connected(),
			'appleLinks'      => Mono_Gallery_Apple_Photos::get_links(),
		] );
	}

	// ── Pages ────────────────────────────────────────────────────────────────

	public function page_library(): void {
		?>
		<div class="wrap mono-gallery-wrap">
			<h1>Mono Gallery — Library</h1>
			<div id="mono-gallery-library"></div>
		</div>
		<?php
	}

	public function page_albums(): void {
		?>
		<div class="wrap mono-gallery-wrap">
			<h1>Albums</h1>
			<div id="mono-gallery-albums"></div>
		</div>
		<?php
	}

	public function page_import(): void {
		$google_status = isset( $_GET['google'] ) ? sanitize_key( $_GET['google'] ) : '';
		?>
		<div class="wrap mono-gallery-wrap">
			<h1>Import Photos</h1>
			<?php if ( $google_status === 'connected' ): ?>
				<div class="notice notice-success"><p>Google Photos connected successfully.</p></div>
			<?php elseif ( $google_status === 'error' ): ?>
				<div class="notice notice-error"><p>Google Photos authorisation failed. Please try again.</p></div>
			<?php endif; ?>
			<div id="mono-gallery-import"></div>
		</div>
		<?php
	}

	public function page_settings(): void {
		$settings    = get_option( 'mono_gallery_settings', [] );
		$active_tab  = sanitize_key( $_GET['tab'] ?? 'watermark' );
		$saved       = isset( $_GET['saved'] );
		$pos_options = [
			'top-left', 'top-center', 'top-right',
			'center-left', 'center', 'center-right',
			'bottom-left', 'bottom-center', 'bottom-right',
		];
		$tabs = [
			'watermark'   => 'Watermark',
			'protection'  => 'Protection',
			'performance' => 'Performance',
			'import'      => 'Import Sources',
			'setup'       => 'Setup &amp; Help',
		];
		?>
		<div class="wrap mono-gallery-wrap">
			<h1>Mono Gallery Settings</h1>

			<?php if ( $saved ): ?>
			<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" style="margin-bottom:0">
				<?php foreach ( $tabs as $slug => $label ): ?>
				<a href="<?php echo esc_url( admin_url( "admin.php?page=mono-gallery-settings&tab=$slug" ) ); ?>"
				   class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html( html_entity_decode( $label ) ); ?>
				</a>
				<?php endforeach; ?>
			</nav>

			<div style="background:#fff;border:1px solid #c3c4c7;border-top:none;padding:20px 24px;margin-bottom:20px">
			<?php if ( $active_tab === 'setup' ): ?>

				<?php $this->render_setup_tab(); ?>

			<?php elseif ( $active_tab === 'performance' ): ?>

				<?php $this->render_performance_tab( $settings ); ?>

			<?php else: ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mono_gallery_settings' ); ?>
				<input type="hidden" name="action" value="mono_gallery_save_settings">
				<input type="hidden" name="tab"    value="<?php echo esc_attr( $active_tab ); ?>">

				<?php if ( $active_tab === 'watermark' ): ?>

				<h2 style="margin-top:8px">Watermark</h2>
				<p class="description">Watermarks are burned into served copies server-side. Your original files are never modified.</p>
				<table class="form-table">
					<tr>
						<th>Enable watermark</th>
						<td><input type="checkbox" name="watermark_enabled" value="1" <?php checked( ! empty( $settings['watermark_enabled'] ) ); ?>>
						<label>Add a copyright watermark to all served images</label></td>
					</tr>
					<tr>
						<th>Watermark text</th>
						<td>
							<input type="text" name="watermark_text" value="<?php echo esc_attr( $settings['watermark_text'] ?? ( '© ' . get_bloginfo( 'name' ) . ' {year}' ) ); ?>" class="regular-text">
							<p class="description">Use <code>{year}</code> for the current year — e.g. <code>© Mike Richardson {year}</code></p>
						</td>
					</tr>
					<tr>
						<th>Position</th>
						<td>
							<select name="watermark_position">
								<?php foreach ( $pos_options as $pos ): ?>
									<option value="<?php echo esc_attr( $pos ); ?>" <?php selected( ( $settings['watermark_position'] ?? 'bottom-right' ), $pos ); ?>>
										<?php echo esc_html( ucwords( str_replace( '-', ' ', $pos ) ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th>Opacity</th>
						<td>
							<input type="range" name="watermark_opacity" min="5" max="80" value="<?php echo esc_attr( $settings['watermark_opacity'] ?? 30 ); ?>">
							<span id="wm-opacity-val"><?php echo esc_html( $settings['watermark_opacity'] ?? 30 ); ?></span>%
							<p class="description">Lower = more subtle. 20–35% is typically unobtrusive but legible.</p>
						</td>
					</tr>
					<tr>
						<th>Size</th>
						<td>
							<input type="range" name="watermark_size" min="5" max="40" value="<?php echo esc_attr( $settings['watermark_size'] ?? 14 ); ?>">
							<span id="wm-size-val"><?php echo esc_html( $settings['watermark_size'] ?? 14 ); ?></span>
							<p class="description">Scales proportionally to image width. 12–16 is recommended for most images.</p>
						</td>
					</tr>
					<tr>
						<th>Font</th>
						<td>
							<?php $font = MONO_GALLERY_PATH . 'assets/fonts/mono.ttf'; ?>
							<?php if ( file_exists( $font ) ): ?>
								<span style="color:green">✓ Custom font loaded</span> (<code>assets/fonts/mono.ttf</code>)
							<?php else: ?>
								<span style="color:#856404">⚠ No custom font found</span> — using PHP built-in bitmap font.
								<p class="description">For crisper text, drop a monospace <code>.ttf</code> into <code>mono-gallery/assets/fonts/</code> and name it <code>mono.ttf</code>. <a href="https://fonts.google.com/specimen/Roboto+Mono" target="_blank">Roboto Mono</a> is a good free option.</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<?php elseif ( $active_tab === 'protection' ): ?>

				<h2 style="margin-top:8px">Image Protection</h2>
				<p class="description">All images are served through a signed PHP proxy — original file paths are never exposed in HTML. The layers below add further friction.</p>
				<table class="form-table">
					<tr>
						<th>Block keyboard shortcuts</th>
						<td><input type="checkbox" name="block_shortcuts" value="1" <?php checked( ! empty( $settings['block_shortcuts'] ) ); ?>>
						<label>Disable Ctrl+S, Ctrl+U, Ctrl+Shift+I, PrintScreen on gallery pages</label></td>
					</tr>
				</table>
				<h3>Active protection layers</h3>
				<ul style="list-style:disc;margin-left:20px;line-height:1.9">
					<li><strong>Signed image URLs</strong> — HMAC-SHA256 token on every URL. Can't be guessed or bulk-scraped.</li>
					<li><strong>Referrer check</strong> — server rejects requests not originating from this domain.</li>
					<li><strong>Transparent overlay</strong> — blocks right-click, drag, and iOS touch-hold "Save Image" on all gallery images.</li>
					<li><strong>pointer-events: none</strong> on <code>&lt;img&gt;</code> — browser drag and selection APIs blocked.</li>
					<li><strong>.htaccess block</strong> — originals directory denies all direct HTTP access.</li>
					<li><strong>Cache-Control: private, no-store</strong> — images won't be stored by Varnish, Breeze, or browser cache.</li>
					<li><strong>X-Robots-Tag: noindex</strong> — image proxy URLs are excluded from search engine indexing.</li>
				</ul>
				<p class="description" style="margin-top:8px">No protection is absolute against determined screen capture. These layers remove casual downloading and automated scraping.</p>

				<?php elseif ( $active_tab === 'import' ): ?>

				<h2 style="margin-top:8px">Google Photos</h2>
				<p class="description">Create OAuth2 credentials at <a href="https://console.cloud.google.com/" target="_blank">console.cloud.google.com</a>. Enable the <strong>Photos Library API</strong>, then create Web Application credentials.</p>
				<table class="form-table">
					<tr>
						<th>Client ID</th>
						<td><input type="text" name="google_client_id" value="<?php echo esc_attr( $settings['google_client_id'] ?? '' ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th>Client Secret</th>
						<td><input type="password" name="google_client_secret" value="<?php echo esc_attr( $settings['google_client_secret'] ?? '' ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th>Redirect URI</th>
						<td>
							<code style="background:#f0f0f1;padding:3px 6px;border-radius:3px"><?php echo esc_html( rest_url( 'mono-gallery/v1/google/callback' ) ); ?></code>
							<button type="button" onclick="navigator.clipboard.writeText('<?php echo esc_js( rest_url( 'mono-gallery/v1/google/callback' ) ); ?>');this.textContent='Copied!';setTimeout(()=>this.textContent='Copy',2000)" class="button button-small" style="margin-left:8px">Copy</button>
							<p class="description">Paste this into <strong>Authorised redirect URIs</strong> in your Google Cloud OAuth2 client.</p>
						</td>
					</tr>
				</table>

				<?php endif; ?>

				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<?php endif; ?>
			</div>
		</div>
		<script>
		document.querySelectorAll('input[type=range]').forEach(function(r){
			var id = r.name === 'watermark_opacity' ? 'wm-opacity-val' : r.name === 'watermark_size' ? 'wm-size-val' : null;
			if(id){ var s = document.getElementById(id); if(s) r.addEventListener('input', function(){ s.textContent = r.value; }); }
		});
		</script>
		<?php
	}

	// ── Setup & Help tab ─────────────────────────────────────────────────────

	private function render_setup_tab(): void {
		$nginx_conf  = MONO_GALLERY_PATH . 'cloudways-nginx.conf';
		$upload      = wp_upload_dir();
		$upload_path = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR;
		?>
		<h2 style="margin-top:8px">Quick Start</h2>
		<ol style="line-height:2;margin-left:20px">
			<li>Upload photos via <strong>Mono Gallery → Library → Upload Photos</strong>, or use Import for Google/Apple Photos.</li>
			<li>Create albums under <strong>Albums</strong>. Use <em>Smart Albums</em> to auto-group by camera, lens, location, date, or tag.</li>
			<li>Embed a gallery in any post or page with the shortcodes below.</li>
			<li>Optionally enable the watermark and tune protection settings.</li>
		</ol>

		<h2>Shortcodes</h2>
		<table class="widefat striped" style="max-width:700px">
			<thead><tr><th>Shortcode</th><th>Description</th></tr></thead>
			<tbody>
				<tr><td><code>[mono_gallery]</code></td><td>All photos, paginated grid</td></tr>
				<tr><td><code>[mono_gallery album="my-trip"]</code></td><td>Photos from album by slug</td></tr>
				<tr><td><code>[mono_gallery tag="architecture"]</code></td><td>Photos with a specific tag</td></tr>
				<tr><td><code>[mono_gallery layout="masonry" columns="4"]</code></td><td>Masonry layout, 4 columns</td></tr>
				<tr><td><code>[mono_gallery show_map="true"]</code></td><td>Gallery + map of geotagged photos</td></tr>
				<tr><td><code>[mono_album slug="japan-2024"]</code></td><td>Album by slug (alias)</td></tr>
				<tr><td><code>[mono_map]</code></td><td>Standalone world map of all geotagged photos</td></tr>
				<tr><td><code>[mono_map album="my-trip" height="600px"]</code></td><td>Map for a single album</td></tr>
			</tbody>
		</table>

		<h2 style="margin-top:28px">Cloudways Setup</h2>
		<p>Mono Gallery is optimised for Cloudways. Follow these steps for best performance.</p>

		<h3>Step 1 — Enable Redis Object Cache</h3>
		<ol style="line-height:1.9;margin-left:20px">
			<li>In Cloudways Platform, go to your Application → <strong>Packages</strong> and confirm <strong>Redis</strong> is installed.</li>
			<li>In WordPress, install the <a href="https://wordpress.org/plugins/redis-cache/" target="_blank"><strong>Redis Object Cache</strong></a> plugin by Till Krüss.</li>
			<li>Go to <strong>Settings → Redis</strong> and click <strong>Enable Object Cache</strong>.</li>
			<li>Mono Gallery will automatically use Redis to cache photo queries, EXIF data, and thumbnail lookups.</li>
		</ol>
		<p><strong>Current cache backend:</strong> <code><?php echo esc_html( Mono_Gallery_Cache::backend() ); ?></code></p>

		<h3>Step 2 — Add Nginx Rules (recommended)</h3>
		<p>These rules block direct image access at the Nginx layer (faster than PHP) and correctly bypass Varnish/Breeze for the image proxy.</p>
		<ol style="line-height:1.9;margin-left:20px">
			<li>In Cloudways Platform, go to your Application → <strong>Settings &amp; Packages</strong> → <strong>Nginx Settings</strong>.</li>
			<li>Click <strong>Custom Vhost</strong> and paste the contents of the config file below.</li>
			<li>Save and restart Nginx.</li>
		</ol>
		<?php if ( file_exists( $nginx_conf ) ): ?>
		<textarea class="widefat" rows="14" readonly style="font-family:monospace;font-size:12px;background:#1e1e1e;color:#d4d4d4;border:none;padding:12px"><?php echo esc_textarea( file_get_contents( $nginx_conf ) ); ?></textarea>
		<p><small>This file is also saved at <code><?php echo esc_html( $nginx_conf ); ?></code></small></p>
		<?php else: ?>
		<p class="notice notice-warning" style="padding:8px 12px">Config file not found. Deactivate and reactivate the plugin to regenerate it.</p>
		<?php endif; ?>

		<h3>Step 3 — Configure Breeze Cache Exclusions</h3>
		<ol style="line-height:1.9;margin-left:20px">
			<li>Go to <strong>Settings → Breeze</strong> in WordPress.</li>
			<li>Under <strong>CDN</strong> or <strong>Advanced</strong>, add these URL patterns to the exclusion list:
				<ul style="list-style:disc;margin-left:20px;margin-top:4px">
					<li><code>/mono-gallery/img/</code></li>
					<li><code>/wp-json/mono-gallery/</code></li>
				</ul>
			</li>
			<li>Clear Breeze cache after saving.</li>
		</ol>

		<h3>Step 4 — Cloudflare CDN Exclusion (if applicable)</h3>
		<p>If you use Cloudways' Cloudflare integration or a standalone Cloudflare account, add a <strong>Cache Rule</strong> to bypass cache for <code>/mono-gallery/img/*</code>. Protected signed URLs must never be served from a shared CDN cache.</p>

		<h3>Step 5 — Enable WebP (optional)</h3>
		<p>Go to <strong>Settings → Performance</strong> to enable WebP conversion. Cloudways servers include GD with WebP support by default.</p>

		<h3>Step 6 — PHP Settings (Cloudways)</h3>
		<p>In Cloudways Platform → Application → <strong>Settings &amp; Packages</strong> → <strong>PHP FPM Settings</strong>, these values are recommended:</p>
		<table class="widefat striped" style="max-width:500px">
			<thead><tr><th>Setting</th><th>Recommended</th></tr></thead>
			<tbody>
				<tr><td><code>memory_limit</code></td><td>256M or higher (for large image processing)</td></tr>
				<tr><td><code>max_execution_time</code></td><td>120 (bulk imports)</td></tr>
				<tr><td><code>upload_max_filesize</code></td><td>50M</td></tr>
				<tr><td><code>post_max_size</code></td><td>50M</td></tr>
				<tr><td><code>max_file_uploads</code></td><td>50</td></tr>
			</tbody>
		</table>

		<h2 style="margin-top:28px">Apple Photos Setup</h2>
		<ol style="line-height:1.9;margin-left:20px">
			<li>Open <strong>Photos.app</strong> on your Mac or iPhone.</li>
			<li>Select an album, then choose <strong>File → Share → Copy iCloud Link</strong> (Mac) or tap the share icon and choose <strong>Copy iCloud Link</strong> (iPhone).</li>
			<li>Make sure the album is set to <strong>shared</strong> — iCloud link sharing must be enabled for the album.</li>
			<li>Paste the link into <strong>Mono Gallery → Import → Apple Photos</strong>.</li>
		</ol>
		<p class="description">Note: Apple does not provide a public Photos Library API. This import method uses iCloud Shared Albums, which requires the album to be publicly shared. Only add albums you intend to be publicly accessible.</p>

		<h2 style="margin-top:28px">Google Photos Setup</h2>
		<ol style="line-height:1.9;margin-left:20px">
			<li>Go to <a href="https://console.cloud.google.com/" target="_blank">console.cloud.google.com</a> and create a new project.</li>
			<li>Navigate to <strong>APIs &amp; Services → Library</strong> and enable the <strong>Photos Library API</strong>.</li>
			<li>Go to <strong>APIs &amp; Services → Credentials → Create Credentials → OAuth client ID</strong>.</li>
			<li>Choose <strong>Web application</strong>. Add the redirect URI shown on the <strong>Import Sources</strong> tab.</li>
			<li>Copy your <strong>Client ID</strong> and <strong>Client Secret</strong> into the Import Sources tab and save.</li>
			<li>Go to <strong>Mono Gallery → Import</strong> and click <strong>Connect Google Photos</strong>.</li>
		</ol>

		<h2 style="margin-top:28px">File Storage Layout</h2>
		<table class="widefat striped" style="max-width:700px">
			<thead><tr><th>Directory</th><th>Contents</th></tr></thead>
			<tbody>
				<tr><td><code><?php echo esc_html( $upload_path ); ?>/originals/</code></td><td>Original files — blocked from direct web access</td></tr>
				<tr><td><code><?php echo esc_html( $upload_path ); ?>/thumbs/</code></td><td>Cached thumbnails (thumb, medium, large sizes)</td></tr>
				<tr><td><code><?php echo esc_html( $upload_path ); ?>/watermarked/</code></td><td>Watermarked copies — regenerated when settings change</td></tr>
				<tr><td><code><?php echo esc_html( $upload_path ); ?>/webp/</code></td><td>WebP-converted thumbnails (auto-generated when enabled)</td></tr>
			</tbody>
		</table>
		<?php
	}

	// ── Performance tab ──────────────────────────────────────────────────────

	private function render_performance_tab( array $settings ): void {
		$webp_stats = class_exists( 'Mono_Gallery_WebP' ) ? Mono_Gallery_WebP::library_stats() : [];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mono_gallery_settings' ); ?>
			<input type="hidden" name="action" value="mono_gallery_save_settings">
			<input type="hidden" name="tab"    value="performance">

			<h2 style="margin-top:8px">Performance</h2>

			<table class="form-table">
				<tr>
					<th>Cache backend</th>
					<td>
						<code><?php echo esc_html( Mono_Gallery_Cache::backend() ); ?></code>
						<?php if ( Mono_Gallery_Cache::is_redis_available() ): ?>
							<span style="color:green;margin-left:8px">✓ Redis active</span>
						<?php else: ?>
							<span style="color:#856404;margin-left:8px">⚠ Redis not detected — see Setup &amp; Help tab</span>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>WebP conversion</th>
					<td>
						<?php if ( Mono_Gallery_WebP::is_supported() ): ?>
							<input type="checkbox" name="webp_enabled" value="1" <?php checked( ! empty( $settings['webp_enabled'] ) ); ?>>
							<label>Serve WebP to browsers that support it (~30% smaller files)</label>
							<?php if ( $webp_stats['jpeg_count'] ): ?>
							<p class="description">
								Library: <?php echo esc_html( $webp_stats['jpeg_count'] ); ?> thumbnails
								(<?php echo esc_html( $webp_stats['jpeg_mb'] ); ?> MB JPEG) —
								<?php echo esc_html( $webp_stats['webp_count'] ); ?> converted
								(<?php echo esc_html( $webp_stats['webp_mb'] ); ?> MB WebP,
								<?php echo esc_html( $webp_stats['converted_pct'] ); ?>% done).
								New photos are converted on first request.
							</p>
							<?php endif; ?>
						<?php else: ?>
							<span style="color:#a00">WebP not available — GD on this server was compiled without WebP support.</span>
							<p class="description">On Cloudways, WebP is enabled by default. Check your PHP version under Application → Settings &amp; Packages.</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>304 Not Modified</th>
					<td>
						<span style="color:green">✓ Always enabled</span>
						<p class="description">ETag headers are sent with every image response. Browsers that have seen an image before will receive a 304 and reload from local cache rather than re-downloading.</p>
					</td>
				</tr>
				<tr>
					<th>Lazy loading</th>
					<td>
						<span style="color:green">✓ Always enabled</span>
						<p class="description">All gallery images use <code>loading="lazy"</code>. Only above-fold images are fetched on page load.</p>
					</td>
				</tr>
				<tr>
					<th>Thumbnail sizes</th>
					<td>
						<ul style="margin:0;list-style:disc;margin-left:20px">
							<li><strong>thumb</strong> — 400×400px — used in grid and map popups</li>
							<li><strong>medium</strong> — 900×900px — used in lightbox</li>
							<li><strong>large</strong> — original file — available via API only</li>
						</ul>
						<p class="description">Thumbnails are generated on first request and cached to disk. EXIF data is always read from the original.</p>
					</td>
				</tr>
			</table>

			<?php submit_button( 'Save Settings' ); ?>
		</form>
		<?php
	}

	public function save_settings(): void {
		if ( ! check_admin_referer( 'mono_gallery_settings' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorised' );
		}

		$tab      = sanitize_key( $_POST['tab'] ?? 'watermark' );
		$existing = get_option( 'mono_gallery_settings', [] );

		// Merge only the fields relevant to the submitted tab — other tabs retain their values.
		$updates = match ( $tab ) {
			'watermark' => [
				'watermark_enabled'    => ! empty( $_POST['watermark_enabled'] ),
				'watermark_text'       => sanitize_text_field( $_POST['watermark_text']     ?? '' ),
				'watermark_position'   => sanitize_key( $_POST['watermark_position']        ?? 'bottom-right' ),
				'watermark_opacity'    => min( 80, max( 5, (int) ( $_POST['watermark_opacity'] ?? 30 ) ) ),
				'watermark_size'       => min( 40, max( 5, (int) ( $_POST['watermark_size']    ?? 14 ) ) ),
			],
			'protection' => [
				'block_shortcuts' => ! empty( $_POST['block_shortcuts'] ),
			],
			'import' => [
				'google_client_id'     => sanitize_text_field( $_POST['google_client_id']     ?? $existing['google_client_id']     ?? '' ),
				'google_client_secret' => sanitize_text_field( $_POST['google_client_secret'] ?? $existing['google_client_secret'] ?? '' ),
			],
			'performance' => [
				'webp_enabled' => ! empty( $_POST['webp_enabled'] ),
			],
			default => [],
		};

		// Replace {year} template in watermark text.
		if ( isset( $updates['watermark_text'] ) ) {
			$updates['watermark_text'] = str_replace( '{year}', date( 'Y' ), $updates['watermark_text'] );
		}

		$new = array_merge( $existing, $updates );
		update_option( 'mono_gallery_settings', $new );

		// If watermark settings changed, purge watermark cache.
		if ( $tab === 'watermark' ) {
			$upload = wp_upload_dir();
			$wm_dir = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/watermarked/';
			array_map( 'unlink', glob( $wm_dir . '*.jpg' ) ?: [] );
		}

		// If WebP toggled off, purge WebP cache.
		if ( $tab === 'performance' && empty( $updates['webp_enabled'] ) ) {
			$upload   = wp_upload_dir();
			$webp_dir = $upload['basedir'] . '/' . MONO_GALLERY_UPLOAD_DIR . '/thumbs/';
			array_map( 'unlink', glob( $webp_dir . '*.webp' ) ?: [] );
		}

		wp_redirect( admin_url( "admin.php?page=mono-gallery-settings&tab=$tab&saved=1" ) );
		exit;
	}
}
