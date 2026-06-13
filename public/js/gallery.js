/* Mono Gallery — Frontend JS */
/* global monoGallery, L */

( function () {
	'use strict';

	const api = monoGallery.apiBase;

	// ── Image protection ──────────────────────────────────────────────────

	function applyProtection() {
		// Block right-click on whole document when a gallery is present.
		document.addEventListener( 'contextmenu', e => {
			if ( e.target.closest( '.mono-gallery, .mono-lightbox' ) ) {
				e.preventDefault();
				return false;
			}
		} );

		// Block drag on gallery images.
		document.addEventListener( 'dragstart', e => {
			if ( e.target.closest( '.mono-gallery, .mono-lightbox' ) ) {
				e.preventDefault();
				return false;
			}
		} );

		// Block touch-hold "save image" on iOS.
		document.addEventListener( 'touchstart', e => {
			if ( e.target.closest( '.mono-gallery-overlay, .mono-lb-overlay' ) ) {
				e.preventDefault();
			}
		}, { passive: false } );

		// Block keyboard shortcuts if configured.
		if ( monoGallery.blockShortcuts ) {
			document.addEventListener( 'keydown', e => {
				const ctrl = e.ctrlKey || e.metaKey;
				if ( ctrl && [ 's', 'u', 'p' ].includes( e.key.toLowerCase() ) ) {
					e.preventDefault();
					return false;
				}
				if ( ctrl && e.shiftKey && [ 'i', 'j', 'c' ].includes( e.key.toLowerCase() ) ) {
					e.preventDefault();
					return false;
				}
				// PrintScreen
				if ( e.key === 'PrintScreen' ) {
					e.preventDefault();
				}
			} );
		}

		// Disable text selection within galleries.
		document.querySelectorAll( '.mono-gallery' ).forEach( el => {
			el.style.userSelect        = 'none';
			el.style.webkitUserSelect  = 'none';
		} );
	}

	// ── Gallery init ──────────────────────────────────────────────────────

	document.querySelectorAll( '.mono-gallery' ).forEach( initGallery );

	function initGallery( container ) {
		const layout   = container.dataset.layout   || 'grid';
		const albumId  = container.dataset.album    || '';
		const tag      = container.dataset.tag      || '';
		const grid     = container.querySelector( '.mono-gallery-grid' );
		const search   = container.querySelector( '.mono-filter-search' );

		let photos = [];
		let currentIndex = 0;

		const buildParams = ( extra = {} ) => {
			const p = { per_page: 100, album_id: albumId, tag };
			return Object.assign( p, extra );
		};

		const load = async ( extraParams = {} ) => {
			const params = new URLSearchParams( buildParams( extraParams ) );
			const data   = await fetch( api + '/photos?' + params ).then( r => r.json() );
			photos = data.photos || [];
			renderGrid( photos );
		};

		// Search — debounced.
		if ( search ) {
			let t;
			search.addEventListener( 'input', e => {
				clearTimeout( t );
				t = setTimeout( () => load( { search: e.target.value } ), 350 );
			} );
		}

		// ── Grid rendering ───────────────────────────────────────────────

		function renderGrid( items ) {
			grid.innerHTML = '';
			items.forEach( ( photo, idx ) => {
				const item = document.createElement( 'div' );
				item.className = 'mono-gallery-item';
				item.dataset.id  = photo.id;
				item.dataset.idx = idx;

				const wrap = document.createElement( 'div' );
				wrap.className = 'mono-gallery-img-wrap';

				const overlay = document.createElement( 'div' );
				overlay.className = 'mono-gallery-overlay';

				const img = document.createElement( 'img' );
				img.src          = photo.urls.thumb;
				img.alt          = photo.title || '';
				img.loading      = 'lazy';
				img.draggable    = false;
				img.setAttribute( 'oncontextmenu', 'return false' );

				wrap.appendChild( overlay );
				wrap.appendChild( img );
				item.appendChild( wrap );

				if ( photo.title ) {
					const cap = document.createElement( 'p' );
					cap.className   = 'mono-gallery-caption';
					cap.textContent = photo.title;
					item.appendChild( cap );
				}

				// Click opens lightbox.
				overlay.addEventListener( 'click', () => openLightbox( idx ) );

				// Masonry: set grid row span after image loads.
				if ( layout === 'masonry' ) {
					img.addEventListener( 'load', () => setMasonrySpan( item, img ) );
				}

				grid.appendChild( item );
			} );
		}

		function setMasonrySpan( item, img ) {
			const rowGap    = 10;
			const rowHeight = 10;
			const height    = img.getBoundingClientRect().height || img.naturalHeight;
			const rows      = Math.ceil( ( height + rowGap ) / ( rowHeight + rowGap ) );
			item.style.gridRowEnd = `span ${ rows }`;
		}

		// ── Lightbox ─────────────────────────────────────────────────────

		const lb        = document.getElementById( 'mono-lightbox' );
		const lbImg     = lb?.querySelector( '.mono-lb-img' );
		const lbTitle   = lb?.querySelector( '.mono-lb-title' );
		const lbExif    = lb?.querySelector( '.mono-lb-exif' );
		const lbClose   = lb?.querySelector( '.mono-lb-close' );
		const lbPrev    = lb?.querySelector( '.mono-lb-prev' );
		const lbNext    = lb?.querySelector( '.mono-lb-next' );

		async function openLightbox( idx ) {
			if ( ! lb ) return;
			currentIndex = idx;
			lb.classList.add( 'open' );
			document.body.style.overflow = 'hidden';
			await showPhoto( photos[ idx ] );
		}

		function closeLightbox() {
			if ( ! lb ) return;
			lb.classList.remove( 'open' );
			document.body.style.overflow = '';
			lbImg.src = '';
		}

		async function showPhoto( photo ) {
			if ( ! photo || ! lbImg ) return;
			lbImg.src = '';
			lbImg.src = photo.urls.medium;
			lbTitle.textContent = photo.title || '';
			lbExif.innerHTML    = '';

			// Fetch full EXIF.
			const full = await fetch( api + '/photos/' + photo.id ).then( r => r.json() );
			const fields = [
				[ 'Camera',   [ full.camera_make, full.camera_model ].filter( Boolean ).join( ' ' ) ],
				[ 'Lens',     full.lens ],
				[ 'Aperture', full.aperture ],
				[ 'Shutter',  full.shutter_speed ],
				[ 'ISO',      full.iso ],
				[ 'Focal',    full.focal_length ],
				[ 'Taken',    full.taken_date ? new Date( full.taken_date ).toLocaleDateString( 'en-GB', { year:'numeric', month:'long', day:'numeric' } ) : '' ],
			];
			fields.filter( ( [ , v ] ) => v ).forEach( ( [ label, val ] ) => {
				const span = document.createElement( 'span' );
				span.dataset.label = label;
				span.textContent   = val;
				lbExif.appendChild( span );
			} );
		}

		lbClose?.addEventListener( 'click', closeLightbox );
		lb?.addEventListener( 'click', e => { if ( e.target === lb ) closeLightbox(); } );

		lbPrev?.addEventListener( 'click', async () => {
			currentIndex = ( currentIndex - 1 + photos.length ) % photos.length;
			await showPhoto( photos[ currentIndex ] );
		} );

		lbNext?.addEventListener( 'click', async () => {
			currentIndex = ( currentIndex + 1 ) % photos.length;
			await showPhoto( photos[ currentIndex ] );
		} );

		document.addEventListener( 'keydown', e => {
			if ( ! lb?.classList.contains( 'open' ) ) return;
			if ( e.key === 'Escape' )      closeLightbox();
			if ( e.key === 'ArrowLeft' )   lbPrev?.click();
			if ( e.key === 'ArrowRight' )  lbNext?.click();
		} );

		// Touch swipe for lightbox.
		let touchStartX = null;
		lb?.addEventListener( 'touchstart', e => { touchStartX = e.touches[0].clientX; }, { passive: true } );
		lb?.addEventListener( 'touchend', e => {
			if ( touchStartX === null ) return;
			const dx = e.changedTouches[0].clientX - touchStartX;
			touchStartX = null;
			if ( Math.abs( dx ) < 50 ) return;
			dx > 0 ? lbPrev?.click() : lbNext?.click();
		} );

		// ── Map ──────────────────────────────────────────────────────────

		const mapEl = container.querySelector( '.mono-gallery-map' );
		if ( mapEl && typeof L !== 'undefined' ) {
			initMap( mapEl, albumId, tag );
		}

		load();
	}

	// ── Standalone map shortcode ──────────────────────────────────────────

	document.querySelectorAll( '.mono-gallery-map.standalone' ).forEach( el => {
		if ( typeof L !== 'undefined' ) {
			initMap( el, el.dataset.album || '', el.dataset.tag || '' );
		}
	} );

	async function initMap( el, albumId, tag ) {
		const params = new URLSearchParams( {
			per_page: 500,
			has_gps:  1,
			album_id: albumId,
			tag,
		} );
		const data   = await fetch( api + '/photos?' + params ).then( r => r.json() );
		const photos = ( data.photos || [] ).filter( p => p.gps_lat );

		if ( ! photos.length ) {
			el.innerHTML = '<p style="padding:20px;color:#888;text-align:center">No photos with location data.</p>';
			return;
		}

		const map    = L.map( el );
		const bounds = [];

		L.tileLayer( 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
			attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
			maxZoom: 18,
		} ).addTo( map );

		for ( const photo of photos ) {
			if ( ! photo.gps_lat || ! photo.gps_lng ) continue;

			const lat  = parseFloat( photo.gps_lat );
			const lng  = parseFloat( photo.gps_lng );
			bounds.push( [ lat, lng ] );

			// Minimal monochrome marker using a small circle.
			const icon = L.divIcon( {
				className: '',
				html: '<div style="width:8px;height:8px;border-radius:50%;background:#fff;border:1px solid #000;opacity:.85"></div>',
				iconSize:   [ 8, 8 ],
				iconAnchor: [ 4, 4 ],
			} );

			const marker = L.marker( [ lat, lng ], { icon } ).addTo( map );

			const full = await fetch( api + '/photos/' + photo.id ).then( r => r.json() );

			// L-3: build popup via DOM to avoid injecting any value into innerHTML unsanitized.
			const popupEl  = document.createElement( 'div' );
			popupEl.className = 'mono-map-popup';

			const popupImg = document.createElement( 'img' );
			popupImg.src              = photo.urls.thumb; // DOM assignment — not innerHTML injection
			popupImg.alt              = photo.title || '';
			popupImg.draggable        = false;
			popupImg.oncontextmenu    = () => false;
			popupEl.appendChild( popupImg );

			const popupTitle = document.createElement( 'p' );
			popupTitle.textContent = photo.title || '';
			popupEl.appendChild( popupTitle );

			if ( full.gps_location ) {
				const popupLoc = document.createElement( 'p' );
				popupLoc.style.cssText = 'color:#888;font-size:10px';
				popupLoc.textContent   = full.gps_location;
				popupEl.appendChild( popupLoc );
			}

			marker.bindPopup( popupEl );
		}

		if ( bounds.length ) {
			map.fitBounds( bounds, { padding: [ 30, 30 ] } );
		}
	}

	// ── Helpers ───────────────────────────────────────────────────────────

	function escHtml( s ) {
		return String( s || '' ).replace( /[&<>"']/g, c =>
			( { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' } )[ c ] );
	}

	// ── Boot ──────────────────────────────────────────────────────────────

	applyProtection();

} )();
