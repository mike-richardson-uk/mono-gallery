/* Mono Gallery Admin JS */
/* global monoGalleryAdmin, wpApiSettings */

( function () {
	'use strict';

	const api  = monoGalleryAdmin.apiBase;
	const nonce = monoGalleryAdmin.nonce;

	const fetchApi = ( path, opts = {} ) => fetch( api + path, {
		headers: {
			'X-WP-Nonce': nonce,
			...( opts.json ? { 'Content-Type': 'application/json' } : {} ),
			...( opts.headers || {} ),
		},
		body: opts.json ? JSON.stringify( opts.json ) : opts.body,
		method: opts.method || ( opts.json || opts.body ? 'POST' : 'GET' ),
	} ).then( r => r.json() );

	// ── Library page ──────────────────────────────────────────────────────

	const libraryEl = document.getElementById( 'mono-gallery-library' );
	if ( libraryEl ) {
		renderLibrary( libraryEl );
	}

	async function renderLibrary( container ) {
		container.innerHTML = `
			<div class="mg-toolbar">
				<button class="button button-primary" id="mg-upload-btn">Upload Photos</button>
				<input type="search" id="mg-search" placeholder="Search…">
				<select id="mg-filter-album"><option value="">All albums</option></select>
				<select id="mg-filter-tag"><option value="">All tags</option></select>
				<span id="mg-selected-count"></span>
				<button class="button" id="mg-bulk-delete" style="display:none;color:#a00">Delete selected</button>
			</div>
			<div class="mg-upload-zone" id="mg-upload-zone">
				<p>Drag &amp; drop photos here, or <strong>click to browse</strong></p>
				<input type="file" id="mg-file-input" accept="image/jpeg,image/png,image/webp" multiple style="display:none">
				<div class="mg-upload-progress" id="mg-upload-progress" style="display:none">
					<progress id="mg-progress-bar" value="0" max="100"></progress>
					<span id="mg-progress-label"></span>
				</div>
			</div>
			<div class="mg-grid" id="mg-grid"></div>
			<div class="mg-pagination" id="mg-pagination"></div>
			<div class="mg-detail-panel" id="mg-detail-panel"></div>
		`;

		let state = { page: 1, search: '', album_id: 0, tag: '', selected: new Set() };

		const grid      = container.querySelector( '#mg-grid' );
		const detail    = container.querySelector( '#mg-detail-panel' );
		const countEl   = container.querySelector( '#mg-selected-count' );
		const bulkBtn   = container.querySelector( '#mg-bulk-delete' );
		const pagination = container.querySelector( '#mg-pagination' );

		// Populate album + tag filters.
		const [ albums, tags ] = await Promise.all( [
			fetchApi( '/albums' ),
			fetchApi( '/tags' ),
		] );
		const albumSel = container.querySelector( '#mg-filter-album' );
		const tagSel   = container.querySelector( '#mg-filter-tag' );

		albums.forEach( a => albumSel.insertAdjacentHTML( 'beforeend',
			`<option value="${ a.id }">${ escHtml( a.name ) }</option>` ) );
		tags.forEach( t => tagSel.insertAdjacentHTML( 'beforeend',
			`<option value="${ t.slug }">${ escHtml( t.name ) } (${ t.photo_count })</option>` ) );

		const load = async () => {
			grid.innerHTML = '<p>Loading…</p>';
			const params = new URLSearchParams( {
				per_page: 48,
				page: state.page,
				search: state.search,
				album_id: state.album_id,
				tag: state.tag,
			} );
			const data = await fetchApi( '/photos?' + params );
			grid.innerHTML = '';
			data.photos.forEach( p => {
				const div = document.createElement( 'div' );
				div.className = 'mg-grid-item' + ( state.selected.has( p.id ) ? ' selected' : '' );
				div.dataset.id = p.id;
				div.innerHTML = `
					<img src="${ p.urls.thumb }" loading="lazy" alt="${ escHtml( p.title ) }" draggable="false">
					<span class="mg-check">✓</span>`;
				div.addEventListener( 'click', e => {
					if ( e.shiftKey || e.ctrlKey || e.metaKey ) {
						div.classList.toggle( 'selected' );
						state.selected[ div.classList.contains( 'selected' ) ? 'add' : 'delete' ]( p.id );
					} else {
						openDetail( p.id );
					}
					updateSelection();
				} );
				grid.appendChild( div );
			} );

			// Pagination.
			const total_pages = Math.ceil( data.total / 48 );
			pagination.innerHTML = '';
			if ( total_pages > 1 ) {
				for ( let i = 1; i <= total_pages; i++ ) {
					const btn = document.createElement( 'button' );
					btn.className = 'button' + ( i === state.page ? ' button-primary' : '' );
					btn.textContent = i;
					btn.addEventListener( 'click', () => { state.page = i; load(); } );
					pagination.appendChild( btn );
				}
			}
		};

		const updateSelection = () => {
			countEl.textContent = state.selected.size ? `${ state.selected.size } selected` : '';
			bulkBtn.style.display = state.selected.size ? '' : 'none';
		};

		container.querySelector( '#mg-search' ).addEventListener( 'input', debounce( e => {
			state.search = e.target.value; state.page = 1; load();
		}, 400 ) );
		albumSel.addEventListener( 'change', e => { state.album_id = e.target.value; state.page = 1; load(); } );
		tagSel.addEventListener( 'change',   e => { state.tag = e.target.value; state.page = 1; load(); } );

		bulkBtn.addEventListener( 'click', async () => {
			if ( ! confirm( `Delete ${ state.selected.size } photo(s)? This cannot be undone.` ) ) return;
			for ( const id of state.selected ) {
				await fetchApi( `/photos/${ id }`, { method: 'DELETE' } );
			}
			state.selected.clear();
			updateSelection();
			load();
		} );

		// ── Upload zone ────────────────────────────────────────────────────

		const zone     = container.querySelector( '#mg-upload-zone' );
		const fileInput = container.querySelector( '#mg-file-input' );
		const progress  = container.querySelector( '#mg-upload-progress' );
		const bar       = container.querySelector( '#mg-progress-bar' );
		const label     = container.querySelector( '#mg-progress-label' );

		container.querySelector( '#mg-upload-btn' ).addEventListener( 'click', () => fileInput.click() );
		zone.addEventListener( 'click', e => { if ( e.target === zone || e.target.tagName === 'P' ) fileInput.click(); } );

		zone.addEventListener( 'dragover', e => { e.preventDefault(); zone.classList.add( 'drag-over' ); } );
		zone.addEventListener( 'dragleave', () => zone.classList.remove( 'drag-over' ) );
		zone.addEventListener( 'drop', e => {
			e.preventDefault();
			zone.classList.remove( 'drag-over' );
			uploadFiles( Array.from( e.dataTransfer.files ) );
		} );
		fileInput.addEventListener( 'change', () => uploadFiles( Array.from( fileInput.files ) ) );

		async function uploadFiles( files ) {
			const images = files.filter( f => f.type.startsWith( 'image/' ) );
			if ( ! images.length ) return;

			progress.style.display = '';
			let done = 0;

			for ( const file of images ) {
				label.textContent = `Uploading ${ file.name } (${ done + 1 }/${ images.length })…`;
				bar.value = Math.round( ( done / images.length ) * 100 );

				const fd = new FormData();
				fd.append( 'file', file );

				await fetch( api + '/upload', {
					method: 'POST',
					headers: { 'X-WP-Nonce': nonce },
					body: fd,
				} );
				done++;
			}

			bar.value = 100;
			label.textContent = `${ done } photo(s) uploaded.`;
			setTimeout( () => { progress.style.display = 'none'; bar.value = 0; }, 3000 );
			load();
		}

		// ── Detail panel ───────────────────────────────────────────────────

		async function openDetail( id ) {
			detail.classList.add( 'open' );
			detail.innerHTML = '<p>Loading…</p>';
			const p = await fetchApi( `/photos/${ id }` );

			const exifRows = [
				[ 'Camera',   [ p.camera_make, p.camera_model ].filter( Boolean ).join( ' ' ) ],
				[ 'Lens',     p.lens ],
				[ 'Aperture', p.aperture ],
				[ 'Shutter',  p.shutter_speed ],
				[ 'ISO',      p.iso ],
				[ 'Focal',    p.focal_length ],
				[ 'Taken',    p.taken_date ? new Date( p.taken_date ).toLocaleDateString() : '' ],
				[ 'Location', p.gps_location || ( p.gps_lat ? `${ p.gps_lat.toFixed( 5 ) }, ${ p.gps_lng.toFixed( 5 ) }` : '' ) ],
				[ 'Source',   p.source ],
			].filter( ( [ , v ] ) => v ).map( ( [ k, v ] ) =>
				`<tr><td>${ escHtml( k ) }</td><td>${ escHtml( v ) }</td></tr>` ).join( '' );

			detail.innerHTML = `
				<button class="button" id="mg-detail-close" style="float:right">✕</button>
				<img src="${ p.urls.medium }" alt="${ escHtml( p.title ) }" draggable="false">
				<label><strong>Title</strong><input type="text" id="mg-title" value="${ escHtml( p.title ) }" class="widefat"></label>
				<label><strong>Description</strong><textarea id="mg-desc" class="widefat" rows="3">${ escHtml( p.description ) }</textarea></label>
				<label><strong>Tags</strong> <small>(comma-separated)</small><input type="text" id="mg-tags" value="${ escHtml( ( p.tags || [] ).join( ', ' ) ) }" class="widefat"></label>
				<button class="button button-primary" id="mg-detail-save" style="margin-top:8px">Save</button>
				<hr>
				<table class="mg-exif-table"><tbody>${ exifRows }</tbody></table>
				<hr>
				<button class="button" id="mg-detail-delete" style="color:#a00">Delete photo</button>
			`;

			detail.querySelector( '#mg-detail-close' ).addEventListener( 'click', () => detail.classList.remove( 'open' ) );
			detail.querySelector( '#mg-detail-save' ).addEventListener( 'click', async () => {
				await fetchApi( `/photos/${ id }`, { method: 'PATCH', json: {
					title:       detail.querySelector( '#mg-title' ).value,
					description: detail.querySelector( '#mg-desc' ).value,
					tags:        detail.querySelector( '#mg-tags' ).value.split( ',' ).map( s => s.trim() ).filter( Boolean ),
				} } );
				load();
			} );
			detail.querySelector( '#mg-detail-delete' ).addEventListener( 'click', async () => {
				if ( ! confirm( 'Delete this photo? This cannot be undone.' ) ) return;
				await fetchApi( `/photos/${ id }`, { method: 'DELETE' } );
				detail.classList.remove( 'open' );
				load();
			} );
		}

		load();
	}

	// ── Albums page ───────────────────────────────────────────────────────

	const albumsEl = document.getElementById( 'mono-gallery-albums' );
	if ( albumsEl ) {
		renderAlbums( albumsEl );
	}

	async function renderAlbums( container ) {
		const refresh = async () => {
			const albums = await fetchApi( '/albums' );

			container.innerHTML = `
				<div class="mg-toolbar">
					<button class="button button-primary" id="mg-new-album">New Album</button>
					<button class="button" id="mg-new-smart">New Smart Album</button>
				</div>
				<div class="mg-album-list">
					${ albums.map( a => `
						<div class="mg-album-card" data-id="${ a.id }">
							<div class="mg-album-cover">
								${ a.cover_id ? `<img src="" data-cover="${ a.cover_id }">` : '' }
							</div>
							<div class="mg-album-info">
								<h4>${ escHtml( a.name ) } ${ a.type === 'smart' ? '<small>(smart)</small>' : '' }</h4>
								<span>${ a.photo_count } photo${ a.photo_count !== 1 ? 's' : '' }</span>
								<button class="button button-small mg-edit-album" data-id="${ a.id }" style="float:right">Edit</button>
							</div>
						</div>
					` ).join( '' ) }
				</div>
			`;

			// Load cover thumbnails.
			container.querySelectorAll( 'img[data-cover]' ).forEach( async img => {
				const p = await fetchApi( `/photos/${ img.dataset.cover }` );
				img.src = p.urls.thumb;
			} );

			container.querySelector( '#mg-new-album' ).addEventListener( 'click', () => openAlbumModal( null, 'manual', refresh ) );
			container.querySelector( '#mg-new-smart' ).addEventListener( 'click', () => openAlbumModal( null, 'smart', refresh ) );
			container.querySelectorAll( '.mg-edit-album' ).forEach( btn =>
				btn.addEventListener( 'click', async e => {
					const album = await fetchApi( '/albums/' + e.target.dataset.id + '?_notreal=1' )
						.catch( () => albums.find( a => a.id == e.target.dataset.id ) );
					openAlbumModal( album || albums.find( a => a.id == e.target.dataset.id ), album?.type || 'manual', refresh );
				} )
			);
		};

		refresh();
	}

	function openAlbumModal( album, type, onSave ) {
		const isEdit  = !! album;
		const isSmart = type === 'smart';
		const rules   = album?.smart_rules ? JSON.parse( album.smart_rules ) : [];

		const overlay = document.createElement( 'div' );
		overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;display:flex;align-items:center;justify-content:center';
		overlay.innerHTML = `
			<div style="background:#fff;padding:24px;border-radius:6px;width:520px;max-height:80vh;overflow:auto">
				<h2 style="margin-top:0">${ isEdit ? 'Edit' : 'New' } ${ isSmart ? 'Smart ' : '' }Album</h2>
				<label>Name<input type="text" id="mg-al-name" value="${ escHtml( album?.name || '' ) }" class="widefat" style="margin-bottom:10px"></label>
				<label>Description<textarea id="mg-al-desc" class="widefat" rows="2" style="margin-bottom:10px">${ escHtml( album?.description || '' ) }</textarea></label>
				${ isSmart ? `
				<strong>Rules</strong> <small>(match ALL)</small>
				<div id="mg-rules-list" class="mg-rules-list">${ rules.map( renderRuleRow ).join( '' ) }</div>
				<button class="button" id="mg-add-rule">+ Add Rule</button>
				` : '' }
				<div style="margin-top:16px;display:flex;gap:8px">
					<button class="button button-primary" id="mg-al-save">${ isEdit ? 'Save' : 'Create' }</button>
					${ isEdit ? '<button class="button" id="mg-al-delete" style="color:#a00">Delete</button>' : '' }
					<button class="button" id="mg-al-cancel">Cancel</button>
				</div>
			</div>
		`;
		document.body.appendChild( overlay );

		const close = () => document.body.removeChild( overlay );
		overlay.querySelector( '#mg-al-cancel' ).addEventListener( 'click', close );
		overlay.addEventListener( 'click', e => { if ( e.target === overlay ) close(); } );

		if ( isSmart ) {
			overlay.querySelector( '#mg-add-rule' ).addEventListener( 'click', () => {
				const list = overlay.querySelector( '#mg-rules-list' );
				list.insertAdjacentHTML( 'beforeend', renderRuleRow( {} ) );
				bindRuleRemove( list.lastElementChild );
			} );
			overlay.querySelectorAll( '.mg-remove-rule' ).forEach( bindRuleRemove );
		}

		overlay.querySelector( '#mg-al-save' ).addEventListener( 'click', async () => {
			const name = overlay.querySelector( '#mg-al-name' ).value.trim();
			if ( ! name ) return;

			const body = {
				name,
				description: overlay.querySelector( '#mg-al-desc' ).value,
				type,
			};

			if ( isSmart ) {
				body.smart_rules = Array.from( overlay.querySelectorAll( '.mg-rule-row' ) ).map( row => ( {
					field: row.querySelector( '.mg-rf' ).value,
					op:    row.querySelector( '.mg-ro' ).value,
					value: row.querySelector( '.mg-rv' ).value,
				} ) );
			}

			if ( isEdit ) {
				await fetchApi( `/albums/${ album.id }`, { method: 'PATCH', json: body } );
			} else {
				await fetchApi( '/albums', { json: body } );
			}

			close();
			onSave();
		} );

		if ( isEdit ) {
			overlay.querySelector( '#mg-al-delete' ).addEventListener( 'click', async () => {
				if ( ! confirm( 'Delete this album? Photos will not be deleted.' ) ) return;
				await fetchApi( `/albums/${ album.id }`, { method: 'DELETE' } );
				close();
				onSave();
			} );
		}
	}

	function renderRuleRow( rule ) {
		const fields = { camera_make:'Camera Make', camera_model:'Camera Model', lens:'Lens', iso:'ISO', aperture:'Aperture', focal_length:'Focal Length', taken_date:'Date Taken', gps_lat:'Has GPS', source:'Source', tags:'Tag' };
		const ops    = { contains:'contains', equals:'equals', starts:'starts with', not_empty:'is not empty', empty:'is empty', year_is:'year is', month_is:'month is' };
		return `<div class="mg-rule-row">
			<select class="mg-rf">${ Object.entries( fields ).map( ( [ v, l ] ) => `<option value="${ v }" ${ rule.field === v ? 'selected' : '' }>${ l }</option>` ).join( '' ) }</select>
			<select class="mg-ro">${ Object.entries( ops ).map( ( [ v, l ] ) => `<option value="${ v }" ${ rule.op === v ? 'selected' : '' }>${ l }</option>` ).join( '' ) }</select>
			<input type="text" class="mg-rv" value="${ escHtml( rule.value || '' ) }" placeholder="value">
			<span class="mg-remove-rule" title="Remove">✕</span>
		</div>`;
	}

	function bindRuleRemove( el ) {
		el.querySelector( '.mg-remove-rule' )?.addEventListener( 'click', e => e.target.closest( '.mg-rule-row' ).remove() );
	}

	// ── Import page ───────────────────────────────────────────────────────

	const importEl = document.getElementById( 'mono-gallery-import' );
	if ( importEl ) {
		renderImport( importEl );
	}

	function renderImport( container ) {
		const googleConnected = monoGalleryAdmin.googleConnected;
		const appleLinks      = monoGalleryAdmin.appleLinks || [];

		container.innerHTML = `
			<div class="mg-import-section">
				<h3>Google Photos</h3>
				${ googleConnected ? `
					<p>✅ Connected to Google Photos.</p>
					<button class="button" id="mg-google-load-albums">Load Albums</button>
					<select id="mg-google-album-sel" style="margin-left:8px"><option value="">All Photos</option></select>
					<input type="number" id="mg-google-limit" value="50" min="1" max="500" style="width:70px;margin-left:8px" title="Max photos">
					<button class="button button-primary" id="mg-google-import" style="margin-left:8px">Import</button>
					<button class="button" id="mg-google-disconnect" style="margin-left:8px;color:#a00">Disconnect</button>
				` : `
					<p>Connect your Google Photos account to import photos.</p>
					<button class="button button-primary" id="mg-google-connect">Connect Google Photos</button>
				` }
				<div class="mg-import-log" id="mg-google-log"></div>
			</div>

			<div class="mg-import-section">
				<h3>Apple Photos (iCloud Shared Albums)</h3>
				<p>In Photos.app: open an album → Share → Copy iCloud Link. Paste the URL below.</p>
				<div id="mg-apple-links-list">
					${ appleLinks.map( ( l, i ) => `
						<div class="mg-apple-link" data-index="${ i }">
							<strong>${ escHtml( l.label || l.url ) }</strong>
							<button class="button button-small mg-apple-import-btn" data-index="${ i }">Import</button>
							<button class="button button-small mg-apple-remove-btn" data-index="${ i }" style="color:#a00">Remove</button>
						</div>
					` ).join( '' ) }
				</div>
				<div style="display:flex;gap:8px;margin-top:12px">
					<input type="url" id="mg-apple-url" placeholder="https://share.icloud.com/photos/…" style="flex:1">
					<input type="text" id="mg-apple-label" placeholder="Label (optional)" style="width:180px">
					<button class="button button-primary" id="mg-apple-add">Add Link</button>
				</div>
				<div class="mg-import-log" id="mg-apple-log"></div>
			</div>
		`;

		const googleLog = container.querySelector( '#mg-google-log' );
		const appleLog  = container.querySelector( '#mg-apple-log' );

		const logMsg = ( el, msg, type = '' ) => {
			el.classList.add( 'active' );
			el.insertAdjacentHTML( 'beforeend', `<div class="${ type }">${ escHtml( msg ) }</div>` );
			el.scrollTop = el.scrollHeight;
		};

		// Google.
		if ( ! googleConnected ) {
			container.querySelector( '#mg-google-connect' ).addEventListener( 'click', async () => {
				const data = await fetchApi( '/google/auth' );
				if ( data.url ) window.location.href = data.url;
				else logMsg( googleLog, 'Error: ' + ( data.message || 'Check Google credentials in Settings.' ), 'mg-notice-error' );
			} );
		} else {
			container.querySelector( '#mg-google-load-albums' ).addEventListener( 'click', async () => {
				const albums = await fetchApi( '/google/albums' );
				const sel = container.querySelector( '#mg-google-album-sel' );
				sel.innerHTML = '<option value="">All Photos</option>';
				( albums || [] ).forEach( a => {
					sel.insertAdjacentHTML( 'beforeend', `<option value="${ a.id }">${ escHtml( a.title ) } (${ a.mediaItemsCount || '?' })</option>` );
				} );
			} );

			container.querySelector( '#mg-google-import' ).addEventListener( 'click', async () => {
				const album_id = container.querySelector( '#mg-google-album-sel' ).value;
				const limit    = container.querySelector( '#mg-google-limit' ).value;
				logMsg( googleLog, `Importing up to ${ limit } photos…` );
				const result = await fetchApi( '/google/import', { json: { album_id, limit: parseInt( limit ) } } );
				logMsg( googleLog, `Done. Imported: ${ result.imported }, Skipped: ${ result.skipped }` );
				if ( result.errors?.length ) result.errors.forEach( e => logMsg( googleLog, 'Error: ' + e, 'mg-notice-error' ) );
			} );

			container.querySelector( '#mg-google-disconnect' ).addEventListener( 'click', async () => {
				if ( ! confirm( 'Disconnect Google Photos? Existing imported photos will not be deleted.' ) ) return;
				await fetchApi( '/google/disconnect', { method: 'POST' } );
				location.reload();
			} );
		}

		// Apple.
		container.querySelector( '#mg-apple-add' ).addEventListener( 'click', async () => {
			const url   = container.querySelector( '#mg-apple-url' ).value;
			const label = container.querySelector( '#mg-apple-label' ).value;
			const result = await fetchApi( '/apple/links', { json: { url, label } } );
			if ( result.added ) location.reload();
			else logMsg( appleLog, 'Error: ' + ( result.message || 'Invalid iCloud URL' ), 'mg-notice-error' );
		} );

		container.querySelectorAll( '.mg-apple-import-btn' ).forEach( btn => {
			btn.addEventListener( 'click', async () => {
				const index = btn.dataset.index;
				logMsg( appleLog, `Importing from album ${ index }…` );
				const result = await fetchApi( '/apple/import', { json: { index: parseInt( index ), limit: 100 } } );
				logMsg( appleLog, `Done. Imported: ${ result.imported }, Skipped: ${ result.skipped }` );
				if ( result.errors?.length ) result.errors.forEach( e => logMsg( appleLog, 'Error: ' + e, 'mg-notice-error' ) );
			} );
		} );

		container.querySelectorAll( '.mg-apple-remove-btn' ).forEach( btn => {
			btn.addEventListener( 'click', async () => {
				if ( ! confirm( 'Remove this iCloud link? Imported photos will not be deleted.' ) ) return;
				await fetchApi( '/apple/links/' + btn.dataset.index, { method: 'DELETE' } );
				location.reload();
			} );
		} );
	}

	// ── Utilities ─────────────────────────────────────────────────────────

	function escHtml( s ) {
		return String( s || '' ).replace( /[&<>"']/g, c => ( { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' } )[ c ] );
	}

	function debounce( fn, ms ) {
		let t;
		return ( ...args ) => { clearTimeout( t ); t = setTimeout( () => fn( ...args ), ms ); };
	}

} )();
