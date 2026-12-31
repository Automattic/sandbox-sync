		( function () {
// Relative URL: resolves on the same origin (scheme+host+port) the
// page was loaded from — admin_url() would drop a nonstandard port.
const ajaxUrl = 'admin-ajax.php';
const config = window.SandboxSyncAdmin || {};
const nonce = config.nonce || '';
const initialJob = config.initialJob || null;
// The options of the last sync started on this sandbox, and the defaults for
// the Use the default options link (Remembered_Options::page_config()).
const syncOptions = config.syncOptions || null;
// The pickers open with the last sync's selection until that link is used:
// from then on they open with the defaults.
let useRemembered = !! ( syncOptions && syncOptions.remembered );
// Live's plugin, uploads and constants lists: 'pending' until live answers,
// then 'loaded' or 'failed'. The remembered selection in them is applied only
// once they are shown.
let sourceMeta = 'pending';

function post( data ) {
	const body = new URLSearchParams( Object.assign( { action: 'sandbox_sync', _ajax_nonce: nonce }, data ) );
	return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body } )
		.then( ( r ) =>
			r.text().then( ( text ) => {
				let answer = null;
				try {
					answer = JSON.parse( text );
				} catch ( e ) {
					answer = null;
				}
				// Every answer of this page is an object. WordPress's own
				// refusals parse as JSON all the same and are not one: -1 for a
				// nonce that expired, 0 for a session that did.
				if ( answer && 'object' === typeof answer ) { return answer; }
				const body = text.trim();
				const expired = '-1' === body || ( '0' === body && 400 === r.status );
				const error = new Error(
					'HTTP ' + r.status + ' — unexpected response: ' + text.slice( 0, 120 ) +
					( 403 === r.status || expired ? ' (session/nonce expired? reload the page)' : '' )
				);
				// WordPress refused the request before this page's code ran:
				// what was asked did not happen.
				error.refused = expired;
				throw error;
			} )
		);
}

// ok: true for success, false for an error, 'info' for neither.
function notice( message, ok ) {
	const el = document.getElementById( 'sbs-notice' );
	el.className = 'notice ' + ( 'info' === ok ? 'notice-info' : ( ok ? 'notice-success' : 'notice-error' ) );
	el.style.display = '';
	el.querySelector( 'p' ).textContent = message;
	if ( ! ok ) { revealNotice( el ); }
}

// The bar is under the page's title, and the buttons are far below it once
// live's lists are shown. An error is brought into view when the bar is not
// on screen: a button that only goes back to its label looks like a page
// that did nothing. Anything else the bar says leaves the page where it is.
function revealNotice( el ) {
	if ( 'function' !== typeof el.getBoundingClientRect || 'function' !== typeof el.scrollIntoView ) { return; }
	const box = el.getBoundingClientRect();
	// WordPress's toolbar covers the top of the window: 46px at its tallest.
	if ( box.top >= 46 && box.bottom <= window.innerHeight ) { return; }
	el.scrollIntoView( { block: 'center' } );
}

function fail( err ) {
	console.error( 'sandbox-sync:', err );
	notice( String( err && err.message ? err.message : err ), false );
}

function onClick( id, fn ) {
	const el = document.getElementById( id );
	if ( el ) {
		el.addEventListener( 'click', fn );
	}
}

// -- Pairing / connection ------------------------------------------

onClick( 'sbs-generate-key', () =>
	post( { op: 'generate_key' } ).then( ( res ) => {
		if ( ! res.success ) { return notice( res.data.message, false ); }
		document.getElementById( 'sbs-key' ).textContent = res.data.pairing_key;
		document.getElementById( 'sbs-key-box' ).style.display = '';
		notice( res.data.message, true );
	} ).catch( fail )
);

function revoke( hash ) {
	post( { op: 'revoke', hash: hash || '' } ).then( ( res ) => {
		notice( res.data.message, res.success );
		if ( res.success ) { setTimeout( () => location.reload(), 800 ); }
	} ).catch( fail );
}

onClick( 'sbs-revoke-all', () => revoke( '' ) );
document.querySelectorAll( '.sbs-revoke-one' ).forEach( ( btn ) =>
	btn.addEventListener( 'click', () => revoke( btn.dataset.hash ) )
);

onClick( 'sbs-connect', () => {
	const source_url  = document.getElementById( 'sbs-source-url' ).value.trim();
	const pairing_key = document.getElementById( 'sbs-pairing-key' ).value.trim();
	if ( ! source_url || ! pairing_key ) { return notice( 'Both the live site URL and the pairing key are required.', false ); }
	post( { op: 'connect', source_url, pairing_key } ).then( ( res ) => {
		notice( res.data.message, res.success );
		if ( res.success ) { setTimeout( () => location.reload(), 800 ); }
	} ).catch( fail );
} );

onClick( 'sbs-disconnect', () =>
	post( { op: 'disconnect' } ).then( ( res ) => {
		notice( res.data.message, res.success );
		if ( res.success ) { setTimeout( () => location.reload(), 800 ); }
	} ).catch( fail )
);

const flagEl = document.getElementById( 'sbs-sandbox-flag' );
if ( flagEl ) {
	flagEl.addEventListener( 'change', () =>
		post( { op: 'set_sandbox_flag', enabled: flagEl.checked ? '1' : '0' } ).then( ( res ) => {
			notice( res.data.message, res.success );
			// Not on again under a sync that runs, nor under a start that is
			// on its way.
			refreshStartButtons();
			// What a reset said under its button was about the site as it was.
			clearReset();
			document.getElementById( 'sbs-flag-warning' ).style.display = flagEl.checked ? 'none' : '';
			scheduleDiskCheck();
		} ).catch( fail )
	);
}

// -- Source meta pickers (plugins / constants) --------------------------

function esc( text ) {
	const div = document.createElement( 'div' );
	div.textContent = String( text );
	return div.innerHTML;
}

function updateHints() {
	scheduleDiskCheck();
	const pluginBoxes = document.querySelectorAll( '.sbs-plugin' );
	const pluginsChecked = document.querySelectorAll( '.sbs-plugin:checked' ).length;
	const pluginsHint = document.getElementById( 'sbs-plugins-hint' );
	if ( pluginBoxes.length ) {
		pluginsHint.textContent = pluginsChecked === pluginBoxes.length ? 'all (' + pluginBoxes.length + ')' : pluginsChecked + ' of ' + pluginBoxes.length;
	}
	const uploadBoxes = document.querySelectorAll( '.sbs-uploads-month, .sbs-uploads-year:not([data-has-months]), #sbs-uploads-other' );
	if ( uploadBoxes.length ) {
		const uploadsChecked = Array.from( uploadBoxes ).filter( ( el ) => el.checked ).length;
		document.getElementById( 'sbs-uploads-hint' ).textContent =
			uploadsChecked === uploadBoxes.length ? 'all' : ( uploadsChecked ? uploadsChecked + ' of ' + uploadBoxes.length + ' periods' : 'none' );
	}
	syncYearBoxes();
	const constChecked = document.querySelectorAll( '.sbs-constant:checked' ).length;
	document.getElementById( 'sbs-constants-hint' ).textContent = constChecked ? constChecked + ' selected' : 'none';
	// Said here, where the names are typed, and not in the start notice.
	const excluded = resolveExcluded( document.getElementById( 'sbs-opt-excluded' ).value.split( '\n' ) );
	const excludedCount = excluded.kept.length + excluded.unknown.length;
	document.getElementById( 'sbs-excluded-hint' ).textContent = ( excludedCount ? excludedCount + ' table(s)' : 'none' )
		+ ( excluded.unknown.length ? ' · not on this sandbox: ' + excluded.unknown.join( ', ' ) : '' )
		+ ( excluded.ignored.length ? ' · ignored: ' + excluded.ignored.join( ', ' ) : '' );
	const schemaOnly = document.getElementById( 'sbs-opt-schema-only' ).value.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean );
	document.getElementById( 'sbs-schema-only-hint' ).textContent = schemaOnly.length ? schemaOnly.length + ' table(s)' : 'none';
	const safetyChecked = document.querySelectorAll( '.sbs-safety:checked' ).length;
	document.getElementById( 'sbs-safety-hint' ).textContent = safetyChecked + ' of ' + document.querySelectorAll( '.sbs-safety' ).length + ' rules';
	const connectionsHint = document.getElementById( 'sbs-connections-hint' );
	if ( connectionsHint ) {
		const erased = Array.from( document.querySelectorAll( '.sbs-connection' ) ).filter( ( el ) => ! el.checked ).map( ( el ) => el.dataset.label );
		connectionsHint.textContent = erased.length ? 'erased: ' + erased.join( ', ' ) : 'kept when this sandbox\'s own';
	}
}

// Year checkboxes mirror their months (indeterminate on a mix),
// and each year row shows a "n of m months" summary.
function syncYearBoxes() {
	document.querySelectorAll( '.sbs-uploads-year[data-has-months]' ).forEach( ( yearBox ) => {
		const months = document.querySelectorAll( '.sbs-uploads-month[data-year="' + yearBox.dataset.year + '"]' );
		const checked = Array.from( months ).filter( ( el ) => el.checked ).length;
		yearBox.checked = checked === months.length && months.length > 0;
		yearBox.indeterminate = checked > 0 && checked < months.length;

		const sum = document.querySelector( '.sbs-year-sum[data-year="' + yearBox.dataset.year + '"]' );
		if ( sum ) {
			sum.textContent = checked === months.length
				? 'all ' + months.length + ' month' + ( months.length > 1 ? 's' : '' )
				: ( checked ? checked + ' of ' + months.length + ' months' : 'none' );
		}
	} );
}

// picks: the periods to tick ('YYYY' for a year without months, 'YYYY/MM',
// 'other'), or null to tick all.
function renderUploads( data, picks ) {
	const list = document.getElementById( 'sbs-uploads-list' );
	const ticked = ( period ) => ( ! picks || picks.includes( period ) ? ' checked' : '' );
	const years = ( data && data.years ) || [];
	if ( ! years.length && ! ( data && data.other ) ) {
		list.textContent = 'No uploads found on the live site.';
		return;
	}
	let html = years.map( ( y ) => {
		const months = ( y.months || [] ).map( ( m ) =>
			'<label class="sbs-chip"><input type="checkbox" class="sbs-uploads-month" data-year="' + esc( y.year ) + '" value="' + esc( y.year + '/' + m ) + '"' + ticked( y.year + '/' + m ) + '> ' + esc( m ) + '</label>'
		).join( '' );
		return '<div class="sbs-year" data-year="' + esc( y.year ) + '">'
			+ '<div class="sbs-year-row">'
			+ '<label><input type="checkbox" class="sbs-uploads-year" data-year="' + esc( y.year ) + '"' + ( y.months.length ? ' data-has-months="1"' : ticked( y.year ) ) + '> ' + esc( y.year ) + '</label>'
			+ '<span class="sbs-year-sum" data-year="' + esc( y.year ) + '"></span>'
			+ ( months ? '<span class="sbs-year-chevron dashicons dashicons-arrow-down-alt2"></span>' : '' )
			+ '</div>'
			+ ( months ? '<div class="sbs-year-months">' + months + '</div>' : '' )
			+ '</div>';
	} ).join( '' );
	if ( data.other ) {
		html += '<div class="sbs-year"><label class="sbs-other-row"><input type="checkbox" id="sbs-uploads-other"' + ticked( 'other' ) + '> Other files <span class="sbs-meta">(root files, non-dated folders)</span></label></div>';
	}
	list.innerHTML = html;

	// Row click folds/unfolds the months; the checkbox (and its
	// label) keeps its normal behavior.
	list.querySelectorAll( '.sbs-year-row' ).forEach( ( row ) =>
		row.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( 'label' ) ) { return; }
			if ( ! row.parentElement.querySelector( '.sbs-year-months' ) ) { return; }
			row.parentElement.classList.toggle( 'open' );
		} )
	);

	// Year checkbox toggles its months (and unfolds on partial
	// selections so the mix is visible).
	list.querySelectorAll( '.sbs-uploads-year[data-has-months]' ).forEach( ( yearBox ) =>
		yearBox.addEventListener( 'change', () => {
			list.querySelectorAll( '.sbs-uploads-month[data-year="' + yearBox.dataset.year + '"]' )
				.forEach( ( m ) => { m.checked = yearBox.checked; } );
			updateHints();
		} )
	);
	document.getElementById( 'sbs-uploads-all' ).addEventListener( 'click', () => {
		list.querySelectorAll( 'input[type=checkbox]' ).forEach( ( el ) => { el.checked = true; el.indeterminate = false; } );
		updateHints();
	} );
	document.getElementById( 'sbs-uploads-none' ).addEventListener( 'click', () => {
		list.querySelectorAll( 'input[type=checkbox]' ).forEach( ( el ) => { el.checked = false; el.indeterminate = false; } );
		updateHints();
	} );

	updateHints();
}

// null = everything selected (also covers periods added on live
// later); otherwise an array of 'YYYY', 'YYYY/MM', 'other'.
function collectUploadsScope() {
	const list = document.getElementById( 'sbs-uploads-list' );
	if ( ! list || ! list.querySelector( 'input' ) ) { return null; }
	const scopes = [];
	let everything = true;
	list.querySelectorAll( '.sbs-uploads-year' ).forEach( ( yearBox ) => {
		const months = Array.from( list.querySelectorAll( '.sbs-uploads-month[data-year="' + yearBox.dataset.year + '"]' ) );
		if ( ! months.length ) {
			if ( yearBox.checked ) { scopes.push( yearBox.dataset.year ); } else { everything = false; }
			return;
		}
		const checked = months.filter( ( el ) => el.checked );
		if ( checked.length === months.length ) {
			scopes.push( yearBox.dataset.year );
		} else {
			everything = false;
			checked.forEach( ( el ) => scopes.push( el.value ) );
		}
	} );
	const other = document.getElementById( 'sbs-uploads-other' );
	if ( other ) {
		if ( other.checked ) { scopes.push( 'other' ); } else { everything = false; }
	}
	return everything ? null : scopes;
}

// Plugin rows last loaded (live's list annotated with this sandbox's
// state) and the sandbox's release channel, kept for the start summary.
let pluginRows = [];
let sandboxChannel = '';

// Meta text of one plugin row: the live version, plus the sandbox version
// when it differs; activation on live; then what a sync does with it here.
function pluginMeta( p ) {
	let meta = p.differs
		? 'live v' + esc( p.version || '?' ) + ' · sandbox v' + esc( p.sandbox_version || '?' ) + ' <span class="sbs-badge sbs-differs">differs</span>'
		: 'v' + esc( p.version || '?' );
	meta += p.active ? ' · active' : ' · inactive';
	if ( p.sandbox_symlink ) {
		meta += p.symlink ? ' · kept (symlink)' : ' · kept (symlink), live copy skipped';
	} else if ( p.symlink ) {
		meta += ' · symlinked on live — not synced';
	}
	if ( p.channel_label ) {
		meta += ' <span class="sbs-badge sbs-channel">' + esc( p.channel_label ) + '</span>';
	}
	return meta;
}

// Renders the plugin rows. picks: the plugins to tick on first load. Without
// it, a box the user had unticked stays unticked, so reading the rows again
// after a sync does not undo the selection.
function renderPlugins( data, picks ) {
	const list = document.getElementById( 'sbs-plugins-list' );
	const unticked = Array.from( list.querySelectorAll( '.sbs-plugin' ) ).filter( ( el ) => ! el.checked ).map( ( el ) => el.value );
	const ticked = ( top ) => ( picks ? picks.includes( top ) : ! unticked.includes( top ) );
	pluginRows = data.plugins || [];
	sandboxChannel = data.channel || '';
	const channelLine = sandboxChannel
		? '<div class="sbs-channel-line">Sandbox release channel: <strong>' + esc( sandboxChannel ) + '</strong></div>'
		: '';
	list.innerHTML = pluginRows.length ? channelLine + pluginRows.map( ( p ) => {
		const meta = pluginMeta( p );
		// A plugin that is a symlink on either side never travels (the
		// file sync skips symlinks on both sides): shown for
		// transparency, not selectable. A symlink on this sandbox is
		// what the sync keeps, so that row is not greyed out.
		if ( p.symlink || p.sandbox_symlink ) {
			return '<label class="' + ( p.sandbox_symlink ? 'sbs-kept' : 'sbs-symlinked' ) + '"><input type="checkbox" disabled> '
				+ '<span>' + esc( p.name || p.top )
				+ ' <span class="sbs-meta">' + meta + '</span></span></label>';
		}
		return '<label><input type="checkbox" class="sbs-plugin" value="' + esc( p.top ) + '"' + ( ticked( p.top ) ? ' checked' : '' ) + '> '
			+ '<span>' + esc( p.name || p.top ) + ' <span class="sbs-meta">' + meta + '</span></span></label>';
	} ).join( '' ) : 'No plugins found on the live site.';
}

// A sync that just ended changed the sandbox side of the rows (versions,
// counts), so they are read again. On failure they stay as they were, with
// a line saying they may be out of date.
function refreshPlugins() {
	const list = document.getElementById( 'sbs-plugins-list' );
	if ( ! list ) { return; }
	const stale = ( why ) => {
		list.querySelectorAll( '.sbs-stale' ).forEach( ( el ) => el.remove() );
		list.insertAdjacentHTML( 'afterbegin', '<div class="sbs-channel-line sbs-stale">These rows were read before the last sync and could not be refreshed (' + esc( why ) + '). Reload the page to see the current versions.</div>' );
	};
	post( { op: 'fetch_source_plugins' } ).then( ( res ) => {
		if ( ! res.success ) { return stale( res.data && res.data.message ? res.data.message : 'live did not answer' ); }
		renderPlugins( res.data );
		firstSyncRemovals = res.data.first_sync_removals || firstSyncRemovals;
		updateHints();
	} ).catch( () => stale( 'the request failed' ) );
}

function loadSourceMeta() {
	const pluginsList = document.getElementById( 'sbs-plugins-list' );
	if ( ! pluginsList ) { return; }
	post( { op: 'fetch_source_meta' } ).then( ( res ) => {
		if ( ! res.success ) {
			sourceMeta = 'failed';
			pluginsList.textContent = 'Could not load from live: ' + res.data.message;
			document.getElementById( 'sbs-constants-list' ).textContent = 'Could not load from live: ' + res.data.message;
			document.getElementById( 'sbs-uploads-list' ).textContent = 'Could not load from live: ' + res.data.message;
			return;
		}

		sourceMeta = 'loaded';
		// The last sync's selection, applied to live's current lists.
		const picked = useRemembered && res.data.picked ? res.data.picked : null;
		// A list that now ticks all of live's entries is no longer named as
		// "not the defaults".
		if ( useRemembered && res.data.remembered ) {
			showRememberedLine( res.data.remembered.line );
		}
		renderUploads( res.data.uploads, picked ? picked.uploads : null );
		firstSyncRemovals = res.data.first_sync_removals || firstSyncRemovals;

		renderPlugins( res.data, picked ? picked.plugins : null );

		const constants = res.data.constants || [];
		const constantsPicked = picked ? picked.constants : [];
		document.getElementById( 'sbs-constants-list' ).innerHTML = constants.length ? constants.map( ( c ) =>
			'<label><input type="checkbox" class="sbs-constant" value="' + esc( c.name ) + '"' + ( constantsPicked.includes( c.name ) ? ' checked' : '' ) + '> '
			+ '<span><code>' + esc( c.name ) + '</code></span></label>'
		).join( '' ) : 'No replicable constants found in the live wp-config.php.';

		updateHints();
	} ).catch( ( err ) => {
		sourceMeta = 'failed';
		pluginsList.textContent = 'Could not load from live: ' + err.message;
	} );
}

// Plugins and themes only this sandbox has that the next sync still removes,
// because no earlier sync is recorded. Previewed with the source meta; until
// that request answers, a first sync is announced without names. What a sync
// keeps is not announced: the job log names it.
let firstSyncRemovals = config.firstSync || { plugins: [], themes: [] };

function firstSyncNotice( dirs, pluginSelection ) {
	return [ 'plugins', 'themes' ].map( ( dir ) => {
		// A per-plugin selection leaves every sandbox-only plugin out of the
		// run, so it removes none, first sync or not.
		if ( ! dirs.includes( dir ) || ( 'plugins' === dir && pluginSelection ) ) { return ''; }
		const removed = firstSyncRemovals[ dir ];
		// Null: live's directory could not be listed, so whether there are
		// such entries, and which, is not known.
		if ( null === removed ) { return '\nIt also removes any ' + dir + ' that are not on live.\n'; }
		return Array.isArray( removed ) && removed.length ? '\nIt also removes ' + dir + ' that are not on live: ' + removed.join( ', ' ) + '.\n' : '';
	} ).join( '' );
}

document.querySelectorAll( '.sbs-check-all, .sbs-check-none' ).forEach( ( btn ) =>
	btn.addEventListener( 'click', () => {
		const checked = btn.classList.contains( 'sbs-check-all' );
		document.querySelectorAll( '.' + btn.dataset.target ).forEach( ( box ) => { box.checked = checked; } );
		updateHints();
	} )
);

document.addEventListener( 'change', ( event ) => {
	// Plugin files that share a directory are one entry to the sync, so
	// their boxes move together: the directory is either synced or not.
	if ( event.target.matches( '.sbs-plugin' ) ) {
		document.querySelectorAll( '.sbs-plugin' ).forEach( ( box ) => {
			if ( box.value === event.target.value ) { box.checked = event.target.checked; }
		} );
	}
	if ( event.target.matches( '.sbs-plugin, .sbs-constant, .sbs-safety, .sbs-connection, .sbs-uploads-month, #sbs-uploads-other' ) ) { updateHints(); }
	if ( event.target.matches( '.sbs-opt, .sbs-opt-dir, #sbs-opt-incremental, #sbs-opt-uploads-audit' ) ) { scheduleDiskCheck(); }
	// A refusal, and its Start anyway, were for the form as it was.
	clearDiskNotice();
} );
document.addEventListener( 'input', () => clearDiskNotice() );
const excludedEl = document.getElementById( 'sbs-opt-excluded' );
if ( excludedEl ) { excludedEl.addEventListener( 'input', updateHints ); }
const schemaOnlyEl = document.getElementById( 'sbs-opt-schema-only' );
if ( schemaOnlyEl ) { schemaOnlyEl.addEventListener( 'input', updateHints ); }

// -- Sandbox connections ---------------------------------------------

// What a setup action answered, by connection. It is shown in the row, since
// the notice at the top of the page is out of sight from there, and kept here
// because the rows are drawn again after the action.
let connectionMessages = {};

function showConnectionMessage( key ) {
	const el = document.querySelector( '.sbs-connection-message[data-key="' + key + '"]' );
	if ( ! el ) { return; }
	const message = connectionMessages[ key ] || { text: '', ok: true };
	el.textContent = message.text;
	el.classList.toggle( 'is-error', ! message.ok );
}

// Renders one row per connection: its tickbox, where the last sync left it,
// what to watch out for, and the action that opens its service for setup.
// The boxes open as the last sync left them. A box the user had unticked
// stays unticked when the rows are read again.
function renderConnections( connections ) {
	const list = document.getElementById( 'sbs-connections-list' );
	if ( ! list || ! connections ) { return; }
	const existing = Array.from( list.querySelectorAll( '.sbs-connection' ) );
	const unticked = existing.filter( ( el ) => ! el.checked ).map( ( el ) => el.value );
	const kept = ! existing.length && syncOptions ? syncOptions.state.connections : null;
	const ticked = ( key ) => ( kept ? kept.includes( key ) : ! unticked.includes( key ) );
	list.innerHTML = Object.keys( connections ).map( ( key ) => {
		const c = connections[ key ];
		const warnings = ( c.warnings || [] ).map( ( text ) => '<br><span class="sbs-connection-warning">' + esc( text ) + '</span>' ).join( '' );
		const reason = c.open ? esc( c.label ) + ' is in offline mode on this sandbox.' : 'Its service is blocked on this sandbox.';
		const action = ( ! c.open || c.offline ) && c.can_open
			? '<span class="sbs-connection-action"><button type="button" class="button button-small sbs-allow-connection" data-key="' + esc( key ) + '">Allow ' + esc( c.label ) + ' setup</button>'
				+ '<span class="description">' + reason + ' Allow it, connect a sandbox account, and later syncs keep the connection.</span></span>'
			: '';
		return '<label class="sbs-rule"><input type="checkbox" class="sbs-connection" value="' + esc( key ) + '" data-label="' + esc( c.label ) + '"' + ( ticked( key ) ? ' checked' : '' ) + '>'
			+ '<span><strong>' + esc( c.label ) + '</strong><br>'
			+ '<span class="description">' + esc( c.help ) + '</span><br>'
			+ '<span class="sbs-connection-state">' + esc( c.state ) + '</span>'
			+ warnings + action
			+ '<span class="sbs-connection-message" data-key="' + esc( key ) + '" role="status"></span></span></label>';
	} ).join( '' );
	Object.keys( connectionMessages ).forEach( showConnectionMessage );
}

// A sync that just ended, or a setup action, changed what the rows say.
function refreshConnections() {
	if ( ! document.getElementById( 'sbs-connections-list' ) ) { return; }
	post( { op: 'connection_status' } ).then( ( res ) => {
		if ( res.success ) {
			renderConnections( res.data.connections );
			updateHints();
		}
	} ).catch( () => {} );
}

document.addEventListener( 'click', ( event ) => {
	const button = event.target.closest( '.sbs-allow-connection' );
	if ( ! button ) { return; }
	event.preventDefault();
	const key    = button.dataset.key;
	const answer = ( text, ok ) => {
		connectionMessages[ key ] = { text, ok };
		showConnectionMessage( key );
	};
	// Cleared first, so the same answer to a second click is seen to be new.
	answer( '', true );
	button.disabled = true;
	post( { op: 'allow_connection', key } ).then( ( res ) => {
		answer( res.data.message, res.success );
		button.disabled = false;
		if ( res.success ) { refreshConnections(); }
	} ).catch( ( err ) => {
		console.error( 'sandbox-sync:', err );
		button.disabled = false;
		answer( String( err && err.message ? err.message : err ), false );
	} );
} );

renderConnections( config.connections );

// -- Remembered options ----------------------------------------------

// Puts every box of the form back to its default. The remembered options are
// left as they are: the next sync started replaces them.
onClick( 'sbs-reset-options', ( event ) => {
	event.preventDefault();
	if ( ! syncOptions ) { return; }
	const defaults = syncOptions.defaults;
	const tick = ( selector, isTicked ) => document.querySelectorAll( selector ).forEach( ( el ) => {
		el.checked = isTicked( el.value );
		el.indeterminate = false;
	} );
	useRemembered = false;
	document.getElementById( 'sbs-opt-db' ).checked = defaults.db;
	tick( '.sbs-opt-dir', ( value ) => defaults.dirs.includes( value ) );
	document.getElementById( 'sbs-opt-incremental' ).checked = defaults.incremental;
	document.getElementById( 'sbs-opt-background' ).checked = defaults.background;
	document.getElementById( 'sbs-opt-uploads-audit' ).checked = false;
	document.getElementById( 'sbs-opt-uploads-adopt' ).checked = false;
	document.getElementById( 'sbs-opt-excluded' ).value = defaults.excluded_tables.join( '\n' );
	document.getElementById( 'sbs-opt-schema-only' ).value = defaults.schema_only_tables.join( '\n' );
	tick( '.sbs-safety', ( value ) => defaults.safety.includes( value ) );
	tick( '.sbs-connection', ( value ) => defaults.connections.includes( value ) );
	tick( '.sbs-plugin', () => true );
	tick( '#sbs-uploads-list input[type=checkbox]', () => true );
	tick( '.sbs-constant', () => false );
	updateHints();
	showRememberedLine( '' );
	hideRememberedWarning();
} );

function hideRememberedWarning() {
	const warning = document.getElementById( 'sbs-remembered-warning' );
	if ( warning ) { warning.style.display = 'none'; }
}

// Lists the remembered selection needs that live has not shown yet. Without
// them the start request would read "all plugins, all uploads, no
// constants", run another sync than the line above the form promises, and
// replace the remembered selection with it.
function rememberedListsMissing() {
	if ( ! useRemembered || ! syncOptions || 'loaded' === sourceMeta ) { return []; }
	const state = syncOptions.state;
	return [
		null !== state.plugins ? 'plugins' : '',
		null !== state.uploads_scope ? 'uploads' : '',
		state.config_constants.length ? 'wp-config.php constants' : '',
	].filter( Boolean );
}

// The line above the options, with the Use the default options link: only
// when the next sync's options are not the defaults.
function showRememberedLine( text ) {
	const line = document.getElementById( 'sbs-remembered' );
	if ( ! line ) { return; }
	document.getElementById( 'sbs-remembered-text' ).textContent = text;
	line.style.display = text ? '' : 'none';
}

// Once a sync starts, the form holds the options it remembers.
function rememberedStarted( text ) {
	showRememberedLine( text );
	// It described the remembered options; the section hints describe these.
	hideRememberedWarning();
}

// -- Job panel -------------------------------------------------------

let pollTimer = null;
let pollInFlight = false;
let jobIsActive = false;
let renderedLogSignature = '';

function duration( seconds ) {
	seconds = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );
	if ( seconds < 60 ) { return seconds + 's'; }
	const hours = Math.floor( seconds / 3600 );
	const minutes = Math.floor( ( seconds % 3600 ) / 60 );
	const secs = seconds % 60;
	if ( hours > 0 ) { return hours + 'h ' + minutes + 'm ' + secs + 's'; }
	return minutes + 'm ' + secs + 's';
}

function fileSize( bytes ) {
	bytes = Math.max( 0, Number( bytes ) || 0 );
	if ( bytes < 1024 ) { return Math.round( bytes ) + ' B'; }
	const units = [ 'KiB', 'MiB', 'GiB', 'TiB' ];
	let value = bytes / 1024;
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) { value /= 1024; unit++; }
	return value.toFixed( value >= 100 ? 0 : ( value >= 10 ? 1 : 2 ) ) + ' ' + units[ unit ];
}

function renderJob( job ) {
	if ( ! job || ! document.getElementById( 'sbs-job' ) ) { return; }
	document.getElementById( 'sbs-job' ).style.display = '';
	document.getElementById( 'sbs-job-id' ).textContent = job.id;

	const active  = 'running' === job.status;
	// A job this page saw running that is no longer: it ended just now. A
	// finished job found on page load is old news and announces nothing.
	const justEnded = jobIsActive && ! active;
	// What a reset said under its button is out of date once a sync starts,
	// and once one ends: a refusal for lack of space was about the disk as
	// it was before.
	if ( justEnded || ( active && ! jobIsActive ) ) {
		clearReset();
		// So is a refusal for lack of space, or a wait for the comparison, that
		// the notice bar still holds: it is about starting the sync form as it
		// was before this job. A sync started from the form cleared it at its
		// start; a reset did not. Cleared here, it does not take what the job
		// says at its end out of the bar when the form is compared again.
		clearDiskNotice();
	}
	// A sync that just ended changed the sandbox side of the plugin rows,
	// and where each connection stands.
	if ( justEnded ) {
		refreshPlugins();
		// The sync closed or kept each service: an earlier answer is out of date.
		connectionMessages = {};
		refreshConnections();
	}
	jobIsActive = active;
	const current = job.steps[ job.current ];
	const uploadsActive = active && current && (
		( 'dir_plan' === current.type && current.label.includes( 'uploads/' ) )
		|| 'uploads_finalize' === current.type
	);
	// Structured, multiline status: a bold headline, the current step, then
	// any step detail (which may itself span several lines), then a muted note.
	let headline = 'Status: ' + job.status;
	const detailLines = [];
	let note = '';
	if ( active ) {
		headline += ' — step ' + ( job.current + 1 ) + ' of ' + job.steps_total + ' — elapsed ' + duration( job.elapsed_s );
		if ( current ) { detailLines.push( current.label ); }
		if ( ! uploadsActive && job.live_progress && ! job.live_progress.done ) {
			detailLines.push(
				( 'source_hashes' === job.live_progress.phase ? 'Hashing transfer candidates from ' : 'Scanning live ' )
				+ job.live_progress.dir + '/: '
				+ Number( job.live_progress.files ).toLocaleString() + ' files, '
				+ fileSize( job.live_progress.bytes ) + ( 'source_hashes' === job.live_progress.phase ? ' read' : ' represented' )
			);
		} else if ( ! uploadsActive && current && current.message ) {
			String( current.message ).split( '\n' ).forEach( ( line ) => {
				if ( line.trim() ) { detailLines.push( line ); }
			} );
		}
		note = job.background
			? ( job.heartbeat_age > 30
				? ( job.lease_active
					? 'The worker is busy with a long operation — this can take a while.'
					: 'The background worker is idle; this page is keeping the job moving.' )
				: 'Running in the background — you can safely close this tab.' )
			: 'Running in the foreground — keep this tab open until it finishes.';
	} else if ( 'failed' === job.status ) {
		detailLines.push( job.error );
		if ( job.error_info ) {
			detailLines.push( 'Error code: ' + job.error_info.category + '/' + job.error_info.code );
			note = job.error_info.remediation;
		}
	}
	document.getElementById( 'sbs-job-statusline' ).innerHTML =
		'<strong>' + esc( headline ) + '</strong>'
		+ detailLines.map( ( line ) => '<span class="sbs-status-line">' + esc( line ) + '</span>' ).join( '' )
		+ ( note ? '<span class="sbs-status-note">' + esc( note ) + '</span>' : '' );

	document.getElementById( 'sbs-progress-bar' ).style.width =
		job.steps_total ? Math.round( ( job.steps_done / job.steps_total ) * 100 ) + '%' : '0';
	document.getElementById( 'sbs-progress-bar' ).style.background =
		'failed' === job.status ? '#b32d2e' : ( 'cancelled' === job.status ? '#996800' : '#2271b1' );

	// The server returns a sliding log window. Reconcile against the newest
	// entry rather than array length: once the window is full its length stays
	// constant while old lines fall off and new lines arrive.
	const logDiv = document.getElementById( 'sbs-log' );
	const newest = job.log.length ? job.log[ job.log.length - 1 ] : null;
	const signature = job.log.length + ':' + ( newest ? newest[ 0 ] + ':' + newest[ 1 ] : '' );
	if ( signature !== renderedLogSignature ) {
		logDiv.textContent = job.log.map( ( entry ) => {
			const ts = new Date( entry[ 0 ] * 1000 ).toLocaleTimeString();
			return '[' + ts + '] ' + entry[ 1 ];
		} ).join( '\n' ) + ( job.log.length ? '\n' : '' );
		renderedLogSignature = signature;
		logDiv.scrollTop = logDiv.scrollHeight;
	}

	// Not on under a start that is on its way: an answer about an earlier job
	// can arrive meanwhile.
	refreshStartButtons();
	document.getElementById( 'sbs-cancel' ).style.display = active ? '' : 'none';

	if ( ! active && pollTimer ) {
		clearTimeout( pollTimer );
		pollTimer = null;
	}
	// Announced on the change of state, not on the poll timer: the timer is
	// already cleared by the time the poll that finds the job ended returns.
	if ( justEnded ) {
		// What a reset says once it stopped: what it changed in plugins and
		// themes, the entries it left alone and, when it failed or was
		// cancelled, whether their layout is back. An ordinary sync has no
		// such sentences.
		const resetSaid = job.reset_notices || [];
		// With the connections the sync was asked to keep and did not, and why.
		if ( 'done' === job.status ) { notice( [ 'Sync complete.' ].concat( resetSaid, job.connection_notices || [] ).join( ' ' ), true ); }
		// The sync used space and changed what the next one would copy.
		diskCheck = null;
		scheduleDiskCheck();
		if ( 'failed' === job.status ) {
			notice( [ 'Sync failed: ' + job.error + ( job.error_info ? ' — ' + job.error_info.remediation : '' ) ].concat( resetSaid ).join( ' ' ), false );
		}
		if ( 'cancelled' === job.status && resetSaid.length ) {
			notice( [ 'Sync cancelled.' ].concat( resetSaid ).join( ' ' ), 'info' );
		}
	}
}

function startPolling() {
	if ( pollTimer || pollInFlight ) { return; }
	pollTimer = setTimeout( () => {
		pollTimer = null;
		if ( pollInFlight || ! jobIsActive ) { return; }
		pollInFlight = true;
		// job_tick advances the job when the slice lock is free
		// (no-op if the cron worker is processing), then returns
		// the fresh state. Works for both foreground and background.
		post( { op: 'job_tick' } )
			.then( ( res ) => { if ( res.success ) { renderJob( res.data.job ); } } )
			.catch( () => {} ) // Transient poll errors: keep polling.
			.finally( () => {
				pollInFlight = false;
				if ( jobIsActive ) { startPolling(); }
			} );
	}, 2000 );
}

// What a sync does with the excluded tables box, for its hint: mirrors
// Start_Confirmation::resolve_excluded(), which start_job() applies.
function resolveExcluded( lines ) {
	const local = config.tables || { tables: [], prefix: '' };
	const prefix = String( local.prefix || '' ).toLowerCase();
	const resolved = { kept: [], unknown: [], ignored: [] };
	const add = ( group, value ) => { if ( ! resolved[ group ].includes( value ) ) { resolved[ group ].push( value ); } };
	lines.join( '\n' ).split( /[\s,]+/ ).filter( Boolean ).forEach( ( entry ) => {
		let name = entry.toLowerCase();
		if ( ! /^[a-z0-9_]+$/.test( name ) ) { return add( 'ignored', entry ); }
		if ( ! local.tables.includes( name ) && prefix && name.startsWith( prefix ) && local.tables.includes( name.slice( prefix.length ) ) ) {
			name = name.slice( prefix.length );
		}
		add( local.tables.includes( name ) ? 'kept' : 'unknown', name );
	} );
	return resolved;
}

// The options a sync started now would get, read from the form.
function collectOptions() {
	const dirs = Array.from( document.querySelectorAll( '.sbs-opt-dir:checked' ) ).map( ( el ) => el.value );
	const safety = Array.from( document.querySelectorAll( '.sbs-safety:checked' ) ).map( ( el ) => el.value );
	const constants = Array.from( document.querySelectorAll( '.sbs-constant:checked' ) ).map( ( el ) => el.value );
	const options = {
		db: document.getElementById( 'sbs-opt-db' ).checked,
		dirs: dirs,
		incremental: document.getElementById( 'sbs-opt-incremental' ).checked,
		uploads_fast: true,
		uploads_full_audit: document.getElementById( 'sbs-opt-uploads-audit' ).checked,
		uploads_adopt: !! ( document.getElementById( 'sbs-opt-uploads-adopt' ) && document.getElementById( 'sbs-opt-uploads-adopt' ).checked ),
		excluded_tables: document.getElementById( 'sbs-opt-excluded' ).value.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
		schema_only_tables: document.getElementById( 'sbs-opt-schema-only' ).value.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
		safety: safety,
		config_constants: constants,
	};
	// Left out when the rows are not on the page: the sync then keeps all.
	const connectionBoxes = Array.from( document.querySelectorAll( '.sbs-connection' ) );
	if ( connectionBoxes.length ) {
		options.connections = connectionBoxes.filter( ( el ) => el.checked ).map( ( el ) => el.value );
	}

	// Plugins: omit when everything (or nothing loaded yet) is
	// checked, so new plugins on live are included by default.
	const pluginBoxes = Array.from( document.querySelectorAll( '.sbs-plugin' ) );
	const pluginsChecked = pluginBoxes.filter( ( el ) => el.checked ).map( ( el ) => el.value );
	if ( pluginBoxes.length && pluginsChecked.length < pluginBoxes.length ) {
		options.plugins = pluginsChecked;
	}

	const uploadsScope = collectUploadsScope();
	if ( uploadsScope !== null ) {
		options.uploads_scope = uploadsScope;
	}
	return options;
}

// -- Free space before a sync ----------------------------------------
//
// Compared ahead of Start: when the page opens and shortly after the
// selection changes, so that Start finds the answer ready and opens the
// confirmation at once. Counting live's files can take seconds. The answer
// is kept for as long as the selection stands: it does not go stale on the
// page, so Start opens the confirmation on it however long the page has
// been open, and asks nothing first. That is safe because this only saves
// the wait and is not what refuses: the server keeps live's figures for a
// few minutes, reads free space and the sandbox's own files again every
// time, and compares again when the sync starts.

let diskCheck = null; // { key, state: running|done|failed, refusal, fromStart }
let diskTimer = null;
let diskNotice = false;

// Only the options that change what the files take.
function diskKey( options ) {
	return JSON.stringify( [ options.dirs, options.incremental, options.uploads_fast, options.uploads_full_audit, options.plugins || null, options.uploads_scope || null ] );
}

function diskHint( text ) {
	const hint = document.getElementById( 'sbs-disk-hint' );
	if ( hint ) { hint.textContent = text; }
}

// A refusal or a "still comparing" notice is about one form.
function clearDiskNotice() {
	if ( ! diskNotice ) { return; }
	document.getElementById( 'sbs-notice' ).style.display = 'none';
	diskNotice = false;
}

// A comparison of this selection, answered or still running. Its age does
// not count.
function diskFresh( options ) {
	return !! diskCheck && diskCheck.key === diskKey( options );
}

// Not while a sync runs (its stages are on the disk, and live is busy with
// it) nor while Start is off (the site is not flagged as a sandbox).
function scheduleDiskCheck() {
	const startButton = document.getElementById( 'sbs-start' );
	if ( ! startButton ) { return; }
	clearTimeout( diskTimer );
	diskTimer = setTimeout( () => {
		if ( jobIsActive || startButton.disabled ) { return; }
		const options = collectOptions();
		if ( diskFresh( options ) ) { return; }
		runDiskCheck( options, false );
	}, 800 );
}

// fromStart: Start was pressed for this check, so a refusal is shown when
// it arrives.
function runDiskCheck( options, fromStart ) {
	clearTimeout( diskTimer );
	const current = { key: diskKey( options ), state: 'running', refusal: '', fromStart: fromStart };
	diskCheck = current;
	if ( ! options.dirs.length ) {
		current.state = 'done';
		return;
	}
	diskHint( 'Comparing the selected files with free space on the sandbox…' );
	const finish = ( state, text, refusal ) => {
		if ( diskCheck !== current ) { return; } // The selection changed since.
		current.state = state;
		current.refusal = refusal || '';
		diskHint( text );
		if ( current.fromStart && current.refusal ) { return diskRefusalNotice( current.refusal ); }
		clearDiskNotice();
	};
	post( { op: 'disk_check', options: JSON.stringify( options ) } )
		.then( ( res ) => {
			if ( ! res.success ) { return finish( 'failed', 'Free space not compared: ' + ( res.data && res.data.message ? res.data.message : 'the check failed.' ) ); }
			finish( 'done', res.data.line || '', res.data.refusal );
		} )
		.catch( ( err ) => finish( 'failed', 'Free space not compared: ' + ( err && err.message ? err.message : 'the check failed.' ) ) );
}

// The refusal, with the choice to start anyway. Start anyway reads the form
// again, as Start does: a change to it clears this notice in any case.
function diskRefusalNotice( message ) {
	notice( message, false );
	diskNotice = true;
	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'button';
	button.style.marginLeft = '8px';
	button.textContent = 'Start anyway';
	button.addEventListener( 'click', () => {
		// Not while a start is on its way: the refusal and this choice stay.
		if ( syncStarting || resetStarting ) { return; }
		clearDiskNotice();
		startSync( true );
	} );
	document.getElementById( 'sbs-notice' ).querySelector( 'p' ).appendChild( button );
}

// A start of a sync is on its way: from its confirmation to the server's
// answer.
let syncStarting = false;

// anyway: the person chose to start without the comparison.
function startSync( anyway ) {
	// Not while a start is on its way, of a sync or of a reset.
	if ( syncStarting || resetStarting ) { return; }
	// Said in the notice bar, never in the confirmation.
	const missing = rememberedListsMissing();
	if ( missing.length ) {
		const lists = missing.length > 1 ? missing.slice( 0, -1 ).join( ', ' ) + ' and ' + missing[ missing.length - 1 ] : missing[ 0 ];
		return notice(
			'failed' === sourceMeta
				? 'The ' + lists + ' lists could not be loaded from live, so the last sync\'s selection in them cannot be applied. Reload the page to try again, or choose Use the default options to sync with the defaults.'
				: 'The ' + lists + ' lists are still loading from live. Start the sync once they are shown, so that it uses the last sync\'s selection.',
			false
		);
	}
	const options = collectOptions();
	const dirs = options.dirs;
	const safety = options.safety;
	const background = document.getElementById( 'sbs-opt-background' ).checked;

	// A short notice, not an account of the run: what is replaced, and the
	// two things the form does not show. The command line prints the detail
	// (Start_Confirmation::mode_lines()). The sentences come from PHP, and
	// are missing when PHP still serves an older copy of the plugin than
	// this script, right after an update.
	const text = config.confirm;
	if ( ! text ) { return notice( 'The plugin was just updated and this page is not consistent yet. Wait a moment, reload, and start the sync again.', false ); }
	const targets = ( options.db ? [ text.database ] : [] ).concat( dirs );
	if ( ! targets.length ) { return notice( 'Nothing selected: tick the database or at least one directory.', false ); }
	const replaced = targets.length > 1 ? targets.slice( 0, -1 ).join( ', ' ) + ' and ' + targets[ targets.length - 1 ] : targets[ 0 ];
	const summary = text.question + '\n\n'
		+ text.notice.replace( '%s', replaced ) + '\n'
		+ firstSyncNotice( dirs, options.plugins )
		+ ( safety.length ? '' : '\n' + text.safety_none.charAt( 0 ).toUpperCase() + text.safety_none.slice( 1 ) + '\n' );
	const start = () => {
		if ( ! window.confirm( summary.trim() ) ) { return; }
		const sent = anyway ? Object.assign( {}, options, { skip_disk_check: true } ) : options;
		// Shown from the confirmation on: the server can take seconds to
		// answer, and a page on which nothing moves looks broken. The button
		// the person just pressed says so, and is off with Reset sandbox.
		const button = document.getElementById( 'sbs-start' );
		const label = button.textContent;
		syncStarting = true;
		button.textContent = 'Starting…';
		refreshStartButtons();
		// What the bar says about a comparison ends here, and a comparison
		// still on its way no longer answers a press: it was asked for a
		// selection that this start may not have.
		clearDiskNotice();
		if ( diskCheck ) { diskCheck.fromStart = false; }
		// Answered, or not at all: the label is back, and the buttons are as
		// they are with no start on its way. A sync that started turns them
		// off again as it is shown. A change to the form made meanwhile was
		// not compared while Start was off, so it is now.
		const answered = () => {
			syncStarting = false;
			button.textContent = label;
			refreshStartButtons();
			scheduleDiskCheck();
		};
		post( { op: 'start_job', options: JSON.stringify( sent ), background: background ? '1' : '0' } )
			.finally( answered )
			.then( ( res ) => {
				if ( ! res.success ) {
					// The server compared again, with free space read now.
					if ( res.data && res.data.disk ) {
						// The form changed while the start was on its way: the
						// refusal is about the selection that was sent. It comes
						// without Start anyway, which reads the form as it is
						// now, and it stays in the bar when that form is compared.
						if ( diskKey( collectOptions() ) !== diskKey( options ) ) { return notice( res.data.disk.refusal, false ); }
						diskHint( res.data.disk.line || '' );
						return diskRefusalNotice( res.data.disk.refusal );
					}
					return notice( res.data.message, false );
				}
				rememberedStarted( res.data.remembered ? res.data.remembered.line : '' );
				renderedLogSignature = '';
				document.getElementById( 'sbs-log' ).textContent = '';
				renderJob( res.data.job );
				startPolling();
			}, ( err ) => {
				// WordPress refused the request: no sync started. Any other
				// request that fails leaves the page unable to tell.
				if ( err && err.refused ) { return fail( err ); }
				syncUnanswered( err );
			} ).catch( fail );
	};
	if ( anyway || ! dirs.length ) { return start(); }

	// The confirmation opens only on a comparison already made: a popup
	// opened after a wait of seconds may be suppressed by the browser. A
	// refusal is not replayed: space may have been freed since, so the
	// server is asked again, and the refusal shows when it answers.
	if ( diskFresh( options ) && 'running' !== diskCheck.state && ! diskCheck.refusal ) {
		clearDiskNotice();
		return start();
	}
	if ( diskFresh( options ) && 'running' === diskCheck.state ) {
		diskCheck.fromStart = true;
	} else {
		runDiskCheck( options, true );
	}
	notice( 'Free space is being compared with the selected files. Press Start again when the line under the button shows the result.', 'info' );
	diskNotice = true;
}

// A start the page got no answer to: the request timed out on the way, or
// the connection dropped. The server may have started the sync all the
// same, and a sync that runs in the foreground then waits for a page to
// move it. So the page does not say the start failed. It says it cannot
// tell, and asks once whether a sync is running: one that is, is shown as
// after any start. A sync the server is still starting is not there yet, so
// the notice stays until the page is reloaded. A reset does the same under
// its button (resetUnanswered()).
function syncUnanswered( err ) {
	console.error( 'sandbox-sync:', err );
	const said = 'The page got no answer, so it cannot tell whether the sync started. Reload the page to check. (' + String( err && err.message ? err.message : err ) + ')';
	notice( said, false );
	post( { op: 'job_status' } ).then( ( res ) => {
		const job = res.success && res.data ? res.data.job : null;
		if ( ! job || 'running' !== job.status || jobIsActive ) { return; }
		// The sync is shown: the bar no longer says the page cannot tell.
		const bar = document.getElementById( 'sbs-notice' );
		if ( said === bar.querySelector( 'p' ).textContent ) { bar.style.display = 'none'; }
		renderedLogSignature = '';
		document.getElementById( 'sbs-log' ).textContent = '';
		renderJob( job );
		startPolling();
	} ).catch( () => {} );
}

onClick( 'sbs-start', () => startSync( false ) );

if ( document.getElementById( 'sbs-start' ) ) { scheduleDiskCheck(); }

// -- Reset sandbox ---------------------------------------------------
//
// One button, one press. The confirmation opens on the click itself, and
// the start is posted when it is answered: the server is asked nothing
// before. It decides what the reset changes as it starts, and compares the
// files of a reset with free space. A reset that cannot fit is refused, and
// the refusal is shown under the button with the choice to reset anyway.
//
// Nothing of the sync form is read or written here. A reset runs with fixed
// values built on the server, always in the background, and is not
// remembered.

// The start whose answer is still to be shown, or null. clearReset() forgets
// it, so that a refusal that arrives afterwards is not shown.
let resetStart = null;

// A start of a reset is on its way: from its confirmation to the server's
// answer, whether or not that answer is still to be shown.
let resetStarting = false;

// Start and Reset sandbox are off together.
function setStartButtons( disabled ) {
	[ 'sbs-start', 'sbs-reset' ].forEach( ( id ) => {
		const button = document.getElementById( id );
		if ( button ) { button.disabled = disabled; }
	} );
}

// They are off while a sync runs, while a start is on its way, of a sync or
// of a reset, and on a site that is not flagged as a sandbox. Every place
// that changes one of these sets the buttons from all of them.
function refreshStartButtons() {
	setStartButtons( jobIsActive || syncStarting || resetStarting || !! ( flagEl && ! flagEl.checked ) );
}

// Shows one sentence under the button, which may carry a button, or
// nothing. The sentence is set as text.
function resetSays( said, isError, button ) {
	const area = document.getElementById( 'sbs-reset-result' );
	if ( ! area ) { return; }
	area.textContent = '';
	if ( ! said ) { return; }
	const el = document.createElement( 'span' );
	el.className = 'sbs-reset-note' + ( isError ? ' is-error' : '' );
	el.textContent = said;
	if ( button ) { el.appendChild( button ); }
	area.appendChild( el );
}

// Leaves nothing under the button: a sync started or ended, or the sandbox
// flag changed, and what stood there was about the site as it was.
function clearReset() {
	resetStart = null;
	resetSays( '' );
}

// The two sentences of the confirmation come from PHP, and are missing when
// PHP still serves an older copy of the plugin than this script, right after
// an update. Nothing is started then.
function resetSentences() {
	const text = config.confirm;
	if ( ! text || ! text.reset_question || ! text.reset_notice ) {
		resetSays( 'The plugin was just updated and this page is not consistent yet. Wait a moment, reload, and press the button again.', true );
		return null;
	}
	return text;
}

// A reset that cannot fit: the refusal, with the choice to reset anyway.
function resetRefused( refusal ) {
	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'button';
	button.textContent = 'Reset anyway';
	// The confirmation opens on this click, as on that of the main button.
	button.addEventListener( 'click', () => startReset( true ) );
	resetSays( refusal, true, button );
}

// anyway: the person chose to reset although the comparison says the reset
// cannot fit.
function startReset( anyway ) {
	const text = resetSentences();
	// Not while an earlier start is on its way, nor that of a sync: Reset
	// anyway stays on the page when the two main buttons are off.
	if ( ! text || resetStarting || syncStarting ) { return; }

	// A short notice, like that of a sync: the question, what is replaced,
	// and what a first sync removes.
	const summary = text.reset_question + '\n\n'
		+ text.reset_notice + '\n'
		+ firstSyncNotice( [ 'plugins', 'themes' ], null );
	if ( ! window.confirm( summary.trim() ) ) { return; }

	const request = { op: 'reset_start' };
	if ( anyway ) { request.skip_disk_check = '1'; }
	const current = {};
	resetStart = current;
	resetStarting = true;
	refreshStartButtons();
	resetSays( 'Starting the reset…' );
	// Answered, or not at all: the buttons are as they are with no start on
	// its way. A reset that started turns them off again as it is shown. A
	// change to the sync form made meanwhile was not compared while Start
	// was off, so it is now.
	const answered = () => {
		resetStarting = false;
		refreshStartButtons();
		scheduleDiskCheck();
	};
	post( request ).finally( answered ).then( ( res ) => {
		// Cleared since: a sync started, or the sandbox flag changed.
		const cleared = resetStart !== current;
		if ( ! cleared ) { resetStart = null; }
		if ( ! res.success ) {
			if ( cleared ) { return; }
			const message = res.data && res.data.message ? res.data.message : 'The reset was not started.';
			// The server compared the files of a reset with free space read now.
			if ( res.data && res.data.disk ) { return resetRefused( res.data.disk.refusal || message ); }
			return resetSays( message, true );
		}
		// A reset that started is shown, whatever happened on the page since.
		// The line above the sync form stays as it is: a reset is not remembered.
		clearReset();
		renderedLogSignature = '';
		document.getElementById( 'sbs-log' ).textContent = '';
		renderJob( res.data.job );
		startPolling();
	} ).catch( ( err ) => {
		console.error( 'sandbox-sync:', err );
		if ( resetStart !== current ) { return; }
		resetStart = null;
		// WordPress refused the request: no reset started.
		if ( err && err.refused ) { return resetSays( 'The reset was not started. ' + err.message, true ); }
		resetUnanswered( err );
	} );
}

// A start the page got no answer to: the request timed out on the way, or
// the connection dropped. The server may have started the reset all the
// same, and that reset runs whether this page shows it or not. So the page
// does not say the start failed. It says it cannot tell, and asks once
// whether a sync is running: one that is, is shown as after any start. A
// reset the server is still starting is not there yet, so the sentence
// stays until the page is reloaded.
function resetUnanswered( err ) {
	const why = String( err && err.message ? err.message : err );
	resetSays( 'The page got no answer, so it cannot tell whether the reset started. Reload the page to check. (' + why + ')', true );
	post( { op: 'job_status' } ).then( ( res ) => {
		const job = res.success && res.data ? res.data.job : null;
		if ( ! job || 'running' !== job.status || jobIsActive ) { return; }
		renderedLogSignature = '';
		document.getElementById( 'sbs-log' ).textContent = '';
		renderJob( job );
		startPolling();
	} ).catch( () => {} );
}

onClick( 'sbs-reset', () => startReset( false ) );

// -- Cancel, history log, page load ----------------------------------

onClick( 'sbs-cancel', () => {
	if ( ! window.confirm( 'Request cancellation? The worker will stop at a safe checkpoint and roll back activated database/files.' ) ) { return; }
	post( { op: 'cancel_job' } ).then( ( res ) => {
		notice( res.data.message, res.success );
		if ( res.success ) { renderJob( res.data.job ); }
	} ).catch( fail );
} );

document.addEventListener( 'click', ( event ) => {
	const button = event.target.closest( '.sbs-view-log' );
	if ( ! button ) { return; }
	const jobId = button.getAttribute( 'data-job-id' ) || '';
	const dialog = document.getElementById( 'sbs-log-dialog' );
	const title = document.getElementById( 'sbs-log-dialog-title' );
	const body = document.getElementById( 'sbs-log-dialog-body' );
	if ( ! dialog || ! body ) { return; }
	title.textContent = 'Job log — ' + jobId;
	body.textContent = 'Loading…';
	if ( typeof dialog.showModal === 'function' ) {
		dialog.showModal();
	} else {
		dialog.setAttribute( 'open', 'open' );
	}
	post( { op: 'job_log', job_id: jobId } ).then( ( res ) => {
		if ( ! res.success ) {
			body.textContent = res.data && res.data.message ? res.data.message : 'Could not load the log.';
			return;
		}
		body.textContent = res.data.log ? res.data.log : '(empty log file)';
	} ).catch( ( err ) => {
		body.textContent = err && err.message ? err.message : 'Could not load the log.';
	} );
} );

// Reattach to an existing job on page load.
if ( initialJob ) {
	renderJob( initialJob );
	if ( 'running' === initialJob.status ) {
		startPolling();
	}
}

if ( document.getElementById( 'sbs-plugins-list' ) ) {
	updateHints();
	loadSourceMeta();
}
		} )();
