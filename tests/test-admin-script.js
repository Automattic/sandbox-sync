/**
 * Checks of the admin page script (no dependencies): node tests/test-admin-script.js
 *
 * The script is run as the page runs it, against a stand-in for the page:
 * the elements it reads and writes, the requests it posts, the confirmation
 * popup, the timers and the clock. Nothing is fetched and no time passes.
 * Each check opens its own page.
 */

'use strict';

const fs   = require( 'fs' );
const path = require( 'path' );
const vm   = require( 'vm' );

const source = fs.readFileSync( path.join( __dirname, '..', 'mu-plugin', 'sandbox-sync', 'assets', 'admin.js' ), 'utf8' );

// -- Assertions --------------------------------------------------------

const stats = { passed: 0, failed: 0, failures: [] };

function assert( condition, label ) {
	if ( condition ) {
		stats.passed++;
		return;
	}
	stats.failed++;
	stats.failures.push( label );
	console.log( '  FAIL: ' + label );
}

// Compared as JSON: the values the script builds belong to its own context.
function assertSame( expected, actual, label ) {
	const wanted = JSON.stringify( expected );
	const got    = JSON.stringify( actual );
	if ( wanted === got ) {
		stats.passed++;
		return;
	}
	stats.failed++;
	stats.failures.push( label );
	console.log( '  FAIL: ' + label );
	console.log( '    expected: ' + wanted );
	console.log( '    actual:   ' + got );
}

function section( title ) {
	console.log( '\n== ' + title + ' ==' );
}

// -- The stand-in for the page -----------------------------------------

function escapeHtml( text ) {
	return String( text ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
}

// The first element below one with the given tag name.
function findByTag( element, tag ) {
	for ( const child of element.children ) {
		if ( child.tagName === tag.toUpperCase() ) { return child; }
		const deeper = findByTag( child, tag );
		if ( deeper ) { return deeper; }
	}
	return null;
}

// An element as far as the script uses one. own is the text set on the
// element itself; its children hold theirs. Setting the text removes the
// children, as in a browser.
function makeElement( tag, id ) {
	const element = {
		tagName: String( tag ).toUpperCase(),
		id: id || '',
		className: '',
		style: {},
		dataset: {},
		disabled: false,
		checked: false,
		value: '',
		children: [],
		listeners: {},
		scrollTop: 0,
		scrollHeight: 0,
		own: '',
		html: null,
	};
	Object.defineProperty( element, 'textContent', {
		get: () => element.own + element.children.map( ( child ) => child.textContent ).join( '' ),
		set: ( text ) => {
			element.own      = String( text );
			element.html     = null;
			element.children = [];
		},
	} );
	Object.defineProperty( element, 'innerHTML', {
		get: () => ( null !== element.html ? element.html : escapeHtml( element.own ) ),
		set: ( html ) => {
			element.html     = String( html );
			element.own      = '';
			element.children = [];
		},
	} );
	element.appendChild = ( child ) => {
		element.children.push( child );
		return child;
	};
	element.addEventListener = ( type, listener ) => {
		element.listeners[ type ] = ( element.listeners[ type ] || [] ).concat( [ listener ] );
	};
	element.querySelector      = ( selector ) => findByTag( element, selector );
	element.querySelectorAll   = () => [];
	element.closest            = () => null;
	// By id alone: the boxes of the sync form the script tells apart that way.
	element.matches            = ( selector ) => !! element.id && String( selector ).split( ',' ).some( ( part ) => part.trim() === '#' + element.id );
	element.remove             = () => {};
	element.insertAdjacentHTML = () => {};
	element.classList          = {
		contains: ( name ) => element.className.split( ' ' ).includes( name ),
		toggle: () => {},
	};
	return element;
}

// The sentences the page is served with. Their wording is held by
// tests/test-start-confirmation.php: the script only puts them together.
const SENTENCES = {
	question: 'Sync this sandbox from live?',
	notice: 'This replaces %s with the copy from live.',
	database: 'the database',
	safety_none: 'no safety rules',
	reset_question: 'Reset this sandbox from live?',
	reset_notice: 'This replaces the database and files with those of live.',
};

/**
 * Opens a page on a sandbox that is connected and flagged, with plugins/ and
 * themes/ ticked in the sync form, and runs the script on it.
 *
 * @param {Object} settings What the page is served with, over the defaults: confirm,
 *                          firstSync, initialJob.
 * @return {Object} The page: requests (every request posted, in order, without the
 *                  action and the nonce), answers (op => function that answers it, or a
 *                  promise of the answer), confirms (the text of every confirmation
 *                  opened), confirmAnswer (what the person answers), and the functions
 *                  below.
 */
// answers: what the server answers from the moment the page loads. A page
// given an answer for fetch_source_meta has the lists live's answer fills.
function openPage( settings, answers ) {
	const clock     = { now: 1800000000000 };
	const timers    = [];
	const elements  = {};
	const listeners = {};
	let lastTimer   = 0;
	const page      = {
		requests: [],
		answers: answers || {},
		unanswered: [],
		confirms: [],
		confirmAnswer: true,
		errors: [],
	};

	const add = ( id, tag, set ) => {
		elements[ id ] = Object.assign( makeElement( tag, id ), set || {} );
		return elements[ id ];
	};
	add( 'sbs-notice', 'div', { style: { display: 'none' } } ).appendChild( makeElement( 'p' ) );
	add( 'sbs-sandbox-flag', 'input', { checked: true } );
	add( 'sbs-flag-warning', 'p', { style: { display: 'none' } } );
	add( 'sbs-opt-db', 'input', { checked: true } );
	add( 'sbs-opt-incremental', 'input', { checked: true } );
	add( 'sbs-opt-uploads-audit', 'input' );
	add( 'sbs-opt-background', 'input', { checked: true } );
	add( 'sbs-opt-excluded', 'textarea' );
	add( 'sbs-opt-schema-only', 'textarea' );
	add( 'sbs-start', 'button', { textContent: 'Start sync from live' } );
	add( 'sbs-cancel', 'button', { style: { display: 'none' } } );
	add( 'sbs-disk-hint', 'p' );
	add( 'sbs-reset', 'button', { textContent: 'Reset sandbox from live' } );
	add( 'sbs-reset-result', 'div' );
	add( 'sbs-job', 'div', { style: { display: 'none' } } );
	add( 'sbs-job-id', 'code' );
	add( 'sbs-job-statusline', 'div' );
	add( 'sbs-progress-bar', 'div' );
	add( 'sbs-log', 'pre' );
	if ( page.answers.fetch_source_meta ) {
		[ 'sbs-plugins-list', 'sbs-uploads-list', 'sbs-constants-list' ].forEach( ( id ) => add( id, 'div' ) );
		// The hints of the sections, which are written when the lists change.
		[ 'sbs-constants-hint', 'sbs-excluded-hint', 'sbs-schema-only-hint', 'sbs-safety-hint' ].forEach( ( id ) => add( id, 'span' ) );
	}

	// What the form holds, by the selector the script reads it with.
	const ticked = {
		'.sbs-opt-dir:checked': [ { value: 'plugins' }, { value: 'themes' } ],
		'.sbs-safety:checked': [ { value: 'block_email' } ],
	};

	const document = {
		getElementById: ( id ) => elements[ id ] || null,
		querySelectorAll: ( selector ) => ticked[ selector ] || [],
		querySelector: () => null,
		createElement: ( tag ) => makeElement( tag ),
		addEventListener: ( type, listener ) => {
			listeners[ type ] = ( listeners[ type ] || [] ).concat( [ listener ] );
		},
	};

	const fetch = ( url, request ) => {
		const posted = {};
		new URLSearchParams( String( request.body ) ).forEach( ( value, key ) => {
			if ( 'action' !== key && '_ajax_nonce' !== key ) { posted[ key ] = value; }
		} );
		page.requests.push( posted );
		const answer = page.answers[ posted.op ];
		if ( ! answer ) { page.unanswered.push( posted.op ); }
		// An answer with raw is sent as it is, with its status: what a proxy or
		// WordPress itself answers in place of the page's JSON.
		return Promise.resolve( answer ? answer( posted ) : { success: false, data: { message: 'No answer was prepared for ' + posted.op + '.' } } )
			.then( ( body ) => ( body && 'string' === typeof body.raw
				? { status: body.status || 200, text: () => Promise.resolve( body.raw ) }
				: { status: 200, text: () => Promise.resolve( JSON.stringify( body ) ) } ) );
	};

	class PageDate extends Date {
		constructor( ...args ) {
			if ( args.length ) {
				super( ...args );
			} else {
				super( clock.now );
			}
		}

		static now() {
			return clock.now;
		}
	}

	// Lets every request that was answered reach the script.
	page.settle = async () => {
		for ( let turn = 0; turn < 3; turn++ ) {
			await new Promise( ( resolve ) => setImmediate( resolve ) );
		}
	};

	// Lets time pass: every timer due in it fires, in order, and what it
	// posted is answered before the next one.
	page.advance = async ( ms ) => {
		const until = clock.now + ms;
		await page.settle();
		for ( ;; ) {
			const due = timers.filter( ( timer ) => timer.at <= until ).sort( ( a, b ) => a.at - b.at || a.id - b.id )[ 0 ];
			if ( ! due ) { break; }
			timers.splice( timers.indexOf( due ), 1 );
			clock.now = Math.max( clock.now, due.at );
			due.run();
			await page.settle();
		}
		clock.now = until;
	};

	// The clock moves and no timer fires: a tab the browser kept asleep.
	page.sleep = ( ms ) => {
		clock.now += ms;
	};

	// A press. A button that is off gets none, as in a browser.
	page.click = ( target ) => {
		const element = 'string' === typeof target ? elements[ target ] : target;
		if ( ! element || element.disabled ) { return false; }
		const event = { target: element, preventDefault: () => {} };
		( element.listeners.click || [] ).concat( listeners.click || [] ).forEach( ( listener ) => listener( event ) );
		return true;
	};

	// The person ticks or unticks a box of the page.
	page.change = ( id, checked ) => {
		const element   = elements[ id ];
		element.checked = checked;
		const event     = { target: element, preventDefault: () => {} };
		( element.listeners.change || [] ).concat( listeners.change || [] ).forEach( ( listener ) => listener( event ) );
	};

	// The person leaves these directories ticked in the sync form, and no
	// other.
	page.dirs = ( values ) => {
		ticked[ '.sbs-opt-dir:checked' ] = values.map( ( value ) => ( { value: value } ) );
		const box = Object.assign( makeElement( 'input' ), { matches: ( selector ) => String( selector ).split( ',' ).some( ( part ) => '.sbs-opt-dir' === part.trim() ) } );
		( listeners.change || [] ).forEach( ( listener ) => listener( { target: box, preventDefault: () => {} } ) );
	};

	// The person types in the sync form.
	page.input = () => {
		( listeners.input || [] ).forEach( ( listener ) => listener( { target: elements[ 'sbs-opt-excluded' ] } ) );
	};

	// The notice bar at the top of the page: null while it is hidden.
	page.notice = () => {
		const bar  = elements[ 'sbs-notice' ];
		const text = bar.children[ 0 ];
		if ( 'none' === bar.style.display ) { return null; }
		return { text: text.own, kind: bar.className, button: text.children.length ? text.children[ 0 ].textContent : '' };
	};

	// What stands under Reset sandbox from live: one sentence at most.
	page.reset = () => {
		const shown = elements[ 'sbs-reset-result' ].children;
		const note  = shown.find( ( child ) => 0 === child.className.indexOf( 'sbs-reset-note' ) );
		return {
			count: shown.length,
			note: note ? note.own : '',
			error: !! note && note.className.includes( 'is-error' ),
			button: note && note.children.length ? note.children[ 0 ] : null,
		};
	};

	// Start sync from live and Reset sandbox from live: what Start reads, and
	// whether each can be pressed.
	page.buttons = () => ( {
		label: elements[ 'sbs-start' ].textContent,
		start: ! elements[ 'sbs-start' ].disabled,
		reset: ! elements[ 'sbs-reset' ].disabled,
	} );

	page.element = ( id ) => elements[ id ];
	page.ops     = () => page.requests.map( ( posted ) => posted.op );
	// The requests posted since the page had as many as count.
	page.since = ( count ) => page.requests.slice( count );

	const config = Object.assign( { nonce: 'nonce', confirm: SENTENCES, firstSync: { plugins: [], themes: [] } }, settings || {} );
	// The window the script sees. A test gives it a height when it places the
	// notice bar in it (barAt()).
	page.window = {
		SandboxSyncAdmin: config,
		confirm: ( text ) => {
			page.confirms.push( String( text ) );
			return page.confirmAnswer;
		},
	};
	vm.runInNewContext(
		source,
		{
			window: page.window,
			document: document,
			fetch: fetch,
			setTimeout: ( run, ms ) => {
				timers.push( { id: ++lastTimer, at: clock.now + ( Number( ms ) || 0 ), run: run } );
				return lastTimer;
			},
			clearTimeout: ( id ) => {
				const at = timers.findIndex( ( timer ) => timer.id === id );
				if ( at >= 0 ) { timers.splice( at, 1 ); }
			},
			URLSearchParams: URLSearchParams,
			Date: PageDate,
			location: { reload: () => {} },
			console: { error: ( ...said ) => page.errors.push( said.map( String ).join( ' ' ) ), log: () => {} },
		},
		{ filename: 'admin.js' }
	);
	return page;
}

// -- What the server answers -------------------------------------------

const FITS    = 'Free space looks sufficient for the selected files (about 70 MB needed, 1 GB free).';
const SHORT   = 'Not enough free space for the selected files (at least 2 GB needed, 1 GB free).';
const REFUSAL = 'Sync not started: the selected files need at least 2 GB and 1 GB is free.';

const RESET_REFUSAL = 'Reset not started: the reset needs at least 2 GB and 1 GB is free.';
const STARTING      = 'Starting the reset…';
const NOTHING       = { count: 0, note: '', error: false, button: null };
// What stands under the button when a start got no answer.
const UNANSWERED    = ( why ) => 'The page got no answer, so it cannot tell whether the reset started. Reload the page to check. (' + why + ')';
// What the notice bar says when a start of a sync got no answer.
const SYNC_UNANSWERED = ( why ) => 'The page got no answer, so it cannot tell whether the sync started. Reload the page to check. (' + why + ')';
// What WordPress answers in place of the page when the nonce expired, and
// when the session did.
const NONCE_EXPIRED   = { raw: '-1', status: 403 };
const SESSION_EXPIRED = { raw: '0', status: 400 };
const EXPIRED_SAYS    = ( status, body ) => 'HTTP ' + status + ' — unexpected response: ' + body + ' (session/nonce expired? reload the page)';

// The confirmation of a sync of the form as the page opens with it.
const SYNC_CONFIRM     = SENTENCES.question + '\n\nThis replaces the database, plugins and themes with the copy from live.';
// What the notice bar says to a press that comes before the comparison.
const COMPARING        = 'Free space is being compared with the selected files. Press Start again when the line under the button shows the result.';
// The two buttons: as a page opens, from the confirmation of a sync to the
// server's answer, and while a sync runs.
const BUTTONS_ON       = { label: 'Start sync from live', start: true, reset: true };
const BUTTONS_STARTING = { label: 'Starting…', start: false, reset: false };
const BUTTONS_OFF      = { label: 'Start sync from live', start: false, reset: false };
// What a start is answered while another sync runs.
const ALREADY_RUNNING  = { success: false, data: { message: 'A sync is already running.' } };

// What a start is answered when the reset does not fit on the disk.
function shortAnswer() {
	return { success: false, data: { message: RESET_REFUSAL, disk: { refusal: RESET_REFUSAL } } };
}

// A job as Job::public_state() describes it. An ordinary sync has neither
// reset nor reset_notices.
function jobState( status, set ) {
	return Object.assign(
		{
			id: 'abcdef012345',
			status: status,
			background: true,
			steps: [ { type: 'preflight', label: 'Preflight', status: 'running', message: '' } ],
			current: 0,
			steps_total: 1,
			steps_done: 'running' === status ? 0 : 1,
			elapsed_s: 5,
			heartbeat_age: 0,
			lease_active: false,
			live_progress: null,
			log: [],
			error: '',
			error_info: null,
		},
		set || {}
	);
}

// A page whose comparison of the sync form has answered, as a moment after
// it opens. refused: the form's selection does not fit on the disk.
async function openSettledPage( settings, refused ) {
	const page              = openPage( settings );
	page.answers.disk_check = () => ( { success: true, data: { line: refused ? SHORT : FITS, refusal: refused ? REFUSAL : '' } } );
	await page.advance( 1000 );
	return page;
}

// Prepares the answers of a reset that starts and is then polled.
function resetStarts( page ) {
	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.reset_start = () => ( { success: true, data: { job: page.job } } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
}

// Presses Reset sandbox from live, confirms, and lets the reset start.
async function startReset( page ) {
	resetStarts( page );
	page.confirmAnswer = true;
	page.click( 'sbs-reset' );
	await page.settle();
}

// Prepares a start of a sync that the server answers when the check says so:
// page.answer( body ).
function syncStartWaits( page ) {
	page.answers.start_job = () => new Promise( ( resolve ) => {
		page.answer = resolve;
	} );
}

// What the server answers when the sandbox flag is ticked or unticked.
function flagAnswer( posted ) {
	return { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } };
}

// What a start is answered on a site that is not flagged as a sandbox.
const NOT_A_SANDBOX = { success: false, data: { message: 'This site is not marked as a sandbox.' } };

// Places the notice bar in a window 800 pixels high: its top edge is at top,
// and it is 40 pixels high. Answers the bar, which records in shown every
// time the script brings it into view, and how.
function barAt( page, top ) {
	const bar                 = page.element( 'sbs-notice' );
	page.window.innerHeight   = 800;
	bar.shown                 = [];
	bar.getBoundingClientRect = () => ( { top: top, bottom: top + 40 } );
	bar.scrollIntoView        = ( how ) => bar.shown.push( how );
	return bar;
}

// Presses Reset sandbox from live, confirms, and lets the server refuse the
// start for lack of space.
async function refuseReset( page ) {
	page.answers.reset_start = shortAnswer;
	page.confirmAnswer       = true;
	page.click( 'sbs-reset' );
	await page.settle();
}

// -- Checks ------------------------------------------------------------

async function run() {
	let page;
	let before;
	let hint;
	let release;
	let bar;

	section( 'Reset from the page: one press confirms and starts' );

	page = await openSettledPage();
	assertSame( [ 'disk_check' ], page.ops(), 'a page that opens compares the sync form with free space, and asks nothing about a reset' );
	hint   = page.element( 'sbs-disk-hint' ).textContent;
	before = page.requests.length;
	assertSame( FITS, hint, 'the line under Start says what that comparison found' );
	assertSame( NOTHING, page.reset(), 'nothing stands under Reset sandbox from live' );

	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame( 1, page.confirms.length, 'a press opens the confirmation on the click itself' );
	assertSame( SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice, page.confirms[ 0 ], 'it asks the question of a reset and says what is replaced, and nothing more on a sandbox that has synced before' );
	await page.settle();
	assertSame( [], page.since( before ), 'answered with Cancel, nothing is posted: the server is asked nothing before the confirmation, and nothing without it' );
	assertSame( NOTHING, page.reset(), 'and nothing is said under the button' );

	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.answers.reset_start = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.confirmAnswer       = true;
	page.click( 'sbs-reset' );
	assertSame( 2, page.confirms.length, 'the next press asks again' );
	assertSame( [ { op: 'reset_start' } ], page.since( before ), 'answered with OK, the start is posted and nothing with it: no options, no choice to skip the comparison' );
	assertSame( { count: 1, note: STARTING, error: false, button: null }, page.reset(), 'the page says under the button that the reset is starting' );
	assertSame( BUTTONS_OFF, page.buttons(), 'and both buttons are off until the server answers, as when a sync starts' );
	assert( false === page.click( 'sbs-reset' ) && false === page.click( 'sbs-start' ), 'neither can be pressed meanwhile' );
	// The script itself holds a second start back, whatever the buttons do.
	page.element( 'sbs-reset' ).listeners.click[ 0 ]();
	page.element( 'sbs-start' ).listeners.click[ 0 ]();
	assert( 2 === page.confirms.length && 1 === page.since( before ).length, 'and a press that reached the script all the same would neither ask nor post, for a reset or for a sync' );
	release( { success: true, data: { job: page.job } } );
	await page.settle();
	assertSame( NOTHING, page.reset(), 'once the reset runs, nothing is left under the button' );
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'the job panel shows the reset' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'Start and Reset sandbox from live are off together while it runs' );
	assertSame( '', page.element( 'sbs-cancel' ).style.display, 'and Cancel is offered' );
	assertSame( hint, page.element( 'sbs-disk-hint' ).textContent, 'the line under Start still reads as it did: a reset writes nothing there' );
	assertSame( [], page.ops().filter( ( op ) => 'start_job' === op ), 'no sync was started from the form' );
	assertSame( 1, page.ops().filter( ( op ) => 'disk_check' === op ).length, 'and the form was not compared again for it' );
	assertSame( null, page.notice(), 'the notice bar is not used' );
	assertSame( [], page.unanswered, 'every request the page made is one a page makes' );

	// A sandbox no sync has recorded yet: the confirmation of a reset names
	// what a first sync removes, as that of any full sync does.
	page               = await openSettledPage( { firstSync: { plugins: [ 'own-plugin' ], themes: [] } } );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame(
		SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice + '\n\nIt also removes plugins that are not on live: own-plugin.',
		page.confirms[ 0 ],
		'on a sandbox that has not synced before, the confirmation names the plugins a first sync removes, as the page knows them'
	);
	page               = await openSettledPage( { firstSync: { plugins: [], themes: null } } );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame(
		SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice + '\n\nIt also removes any themes that are not on live.',
		page.confirms[ 0 ],
		'and says so without names where live\'s directory could not be listed'
	);

	// The names come from live when the page loads, and again when a sync
	// ends. The confirmation uses what live said last.
	page = openPage(
		{ firstSync: { plugins: [ 'own-plugin' ], themes: [] } },
		{
			disk_check: () => ( { success: true, data: { line: FITS, refusal: '' } } ),
			fetch_source_meta: () => ( { success: true, data: { plugins: [], uploads: { years: [] }, constants: [], first_sync_removals: { plugins: [ 'own-plugin', 'second-plugin' ], themes: null } } } ),
			fetch_source_plugins: () => ( { success: true, data: { plugins: [], first_sync_removals: { plugins: [], themes: [] } } } ),
		}
	);
	await page.advance( 1000 );
	assert( page.ops().includes( 'fetch_source_meta' ), 'a page with live\'s lists asks live for them as it loads' );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame(
		SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice + '\n\nIt also removes plugins that are not on live: own-plugin, second-plugin.\n\nIt also removes any themes that are not on live.',
		page.confirms[ 0 ],
		'the confirmation of a reset names what live said a first sync removes, not what the page was served with'
	);
	await startReset( page );
	page.job = jobState( 'done', { reset: true, reset_notices: [ 'Reset: no plugin or theme link to change.' ] } );
	await page.advance( 2000 );
	assert( page.ops().includes( 'fetch_source_plugins' ), 'when the reset ends, the page reads live\'s plugins again' );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame( SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice, page.confirms[ page.confirms.length - 1 ], 'and a sandbox that has now synced is told of no removal' );

	section( 'Reset from the page: when the reset ends' );

	const ends = {
		done: {
			job: { reset_notices: [ 'Reset: 1 link to folder, 1 left alone.', 'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha.' ] },
			text: 'Sync complete. Reset: 1 link to folder, 1 left alone. Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha.',
			kind: 'notice notice-success',
		},
		failed: {
			job: { error: 'The files could not be swapped.', error_info: { category: 'files', code: 'swap_failed', remediation: 'Start it again.' }, reset_notices: [ 'The layout of plugins/ and themes/ was put back.' ] },
			text: 'Sync failed: The files could not be swapped. — Start it again. The layout of plugins/ and themes/ was put back.',
			kind: 'notice notice-error',
		},
		cancelled: {
			job: { reset_notices: [ 'The layout of plugins/ could not be put back: its entries are in .sandbox-sync-links-abcdef012345-plugins-old.' ] },
			text: 'Sync cancelled. The layout of plugins/ could not be put back: its entries are in .sandbox-sync-links-abcdef012345-plugins-old.',
			kind: 'notice notice-info',
		},
	};
	for ( const status of Object.keys( ends ) ) {
		page = await openSettledPage();
		await startReset( page );
		await page.advance( 2000 );
		assertSame( 'job_tick', page.ops().pop(), 'a running reset is polled like any sync (' + status + ')' );
		page.job = jobState( status, Object.assign( { reset: true }, ends[ status ].job ) );
		await page.advance( 2000 );
		assertSame( { text: ends[ status ].text, kind: ends[ status ].kind, button: '' }, page.notice(), 'when the reset ends, the notice bar says how, followed by what the reset says of plugins and themes (' + status + ')' );
		assert( ! page.element( 'sbs-start' ).disabled && ! page.element( 'sbs-reset' ).disabled, 'Start and Reset sandbox from live are on again (' + status + ')' );
		assertSame( NOTHING, page.reset(), 'and nothing stands under Reset sandbox from live (' + status + ')' );
		before = page.requests.length;
		await page.advance( 1000 );
		assertSame( [ { op: 'disk_check' } ], page.since( before ).map( ( posted ) => ( { op: posted.op } ) ), 'the sync form is compared with free space again, now that the disk changed (' + status + ')' );
		assertSame( ends[ status ].text, page.notice() ? page.notice().text : null, 'and the notice stays in the bar when that comparison answers (' + status + ')' );
		before             = page.requests.length;
		page.confirmAnswer = false;
		page.click( 'sbs-reset' );
		assert( 2 === page.confirms.length && 0 === page.since( before ).length, 'the next press of Reset sandbox from live asks again, and posts nothing until it is answered (' + status + ')' );
		assertSame( [], page.unanswered, 'every request the page made is one a page makes (' + status + ')' );
	}

	section( 'Reset from the page: a refusal of the sync form in the notice bar' );

	// Start was pressed and the form's selection does not fit: the bar holds
	// the refusal and Start anyway. The person then resets instead.
	for ( const status of Object.keys( ends ) ) {
		page = await openSettledPage( {}, true );
		assertSame( null, page.notice(), 'a selection that does not fit is not announced before Start is pressed (' + status + ')' );
		page.click( 'sbs-start' );
		await page.settle();
		assertSame( { text: REFUSAL, kind: 'notice notice-error', button: 'Start anyway' }, page.notice(), 'pressed, Start is refused in the notice bar, with the choice to start anyway (' + status + ')' );
		assertSame( 0, page.confirms.length, 'and no confirmation is opened (' + status + ')' );
		page.confirmAnswer = false;
		page.click( 'sbs-reset' );
		assertSame( REFUSAL, page.notice() ? page.notice().text : null, 'a reset that is not confirmed leaves that refusal in the bar (' + status + ')' );
		await startReset( page );
		assertSame( null, page.notice(), 'once the reset runs, the refusal and its Start anyway are gone: they were about a sync that can no longer be started (' + status + ')' );
		page.job = jobState( status, Object.assign( { reset: true }, ends[ status ].job ) );
		await page.advance( 2000 );
		assertSame( { text: ends[ status ].text, kind: ends[ status ].kind, button: '' }, page.notice(), 'when the reset ends, the bar says how (' + status + ')' );
		await page.advance( 1000 );
		assertSame( 'disk_check', page.ops().pop(), 'the form is compared again after the reset (' + status + ')' );
		assertSame( ends[ status ].text, page.notice() ? page.notice().text : null, 'and what the reset said stays in the bar when that comparison answers (' + status + ')' );
		page.input();
		assertSame( ends[ status ].text, page.notice() ? page.notice().text : null, 'also when the person then changes the form (' + status + ')' );
	}

	// The comparison Start asked for answers only after the reset started.
	page                    = openPage();
	page.answers.disk_check = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-start' );
	assertSame( 'notice notice-info', page.notice() ? page.notice().kind : null, 'while free space is still being compared, Start says so in the notice bar' );
	await startReset( page );
	assertSame( null, page.notice(), 'that wait leaves the bar when a reset starts' );
	release( { success: true, data: { line: SHORT, refusal: REFUSAL } } );
	await page.settle();
	page.job = jobState( 'done', Object.assign( { reset: true }, ends.done.job ) );
	await page.advance( 2000 );
	assertSame( ends.done.text, page.notice() ? page.notice().text : null, 'a refusal that arrived while the reset ran gives way to what the reset says at its end' );
	page.answers.disk_check = () => ( { success: true, data: { line: SHORT, refusal: REFUSAL } } );
	await page.advance( 1000 );
	assertSame( ends.done.text, page.notice() ? page.notice().text : null, 'which stays when the form is compared again' );

	section( 'Reset from the page: a reset that does not fit' );

	// The server compares the files of a reset with free space when it is
	// asked to start: the page learns of a reset that cannot fit then.
	page   = await openSettledPage();
	before = page.requests.length;
	await refuseReset( page );
	assertSame( [ { op: 'reset_start' } ], page.since( before ), 'the start is posted once the confirmation is answered' );
	assert( 1 === page.reset().count && RESET_REFUSAL === page.reset().note && page.reset().error, 'a start the server refuses for lack of space shows that refusal under the button, as an error' );
	assertSame( 'Reset anyway', page.reset().button ? page.reset().button.textContent : null, 'with the choice to reset anyway' );
	assertSame( null, page.notice(), 'and not in the notice bar' );
	assert( ! page.element( 'sbs-reset' ).disabled && 'none' === page.element( 'sbs-job' ).style.display, 'no job is shown, and the button stays on' );

	before = page.requests.length;
	page.click( 'sbs-reset' );
	assertSame( 2, page.confirms.length, 'the main button asks for the confirmation again' );
	assertSame( [ { op: 'reset_start' } ], page.since( before ), 'and posts the start without the choice to skip the comparison: space may have been freed since, so the server compares again' );
	await page.settle();
	assert( RESET_REFUSAL === page.reset().note && null !== page.reset().button, 'refused again, the refusal and its choice stand under the button again' );

	before             = page.requests.length;
	page.confirmAnswer = false;
	page.click( page.reset().button );
	assertSame( 3, page.confirms.length, 'Reset anyway opens the confirmation on its own click' );
	await page.settle();
	assertSame( [], page.since( before ), 'answered with Cancel, it posts nothing' );
	assert( RESET_REFUSAL === page.reset().note && null !== page.reset().button, 'and the refusal stays with its choice' );

	resetStarts( page );
	page.confirmAnswer = true;
	page.click( page.reset().button );
	assertSame( [ { op: 'reset_start', skip_disk_check: '1' } ], page.since( before ), 'answered with OK, it posts the start with the choice to skip the comparison' );
	await page.settle();
	assert( page.element( 'sbs-reset' ).disabled && '' === page.reset().note && '' === page.element( 'sbs-job' ).style.display, 'the reset then runs' );

	// A refusal of the kind without its comparison: its message alone.
	page                     = await openSettledPage();
	page.answers.reset_start = () => ( { success: false, data: { message: RESET_REFUSAL } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: RESET_REFUSAL, error: true, button: null }, page.reset(), 'a disk refusal that came without its comparison is shown without the choice to reset anyway' );

	section( 'Reset from the page: a start that is refused' );

	page                     = await openSettledPage();
	page.answers.reset_start = () => ( { success: false, data: { message: 'The live site does not report where its links point.' } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: 'The live site does not report where its links point.', error: true, button: null }, page.reset(), 'a start refused for another reason leaves its message alone under the button, as an error' );
	assert( ! page.element( 'sbs-reset' ).disabled && 'none' === page.element( 'sbs-job' ).style.display, 'no job is shown' );
	assertSame( null, page.notice(), 'and the notice bar is not used' );
	before = page.requests.length;
	resetStarts( page );
	page.click( 'sbs-reset' );
	await page.settle();
	assert( 2 === page.confirms.length && 'reset_start' === page.since( before )[ 0 ].op, 'the next press asks and starts again' );
	assert( page.element( 'sbs-reset' ).disabled && '' === page.reset().note, 'and the reset then runs' );

	page                     = await openSettledPage();
	page.answers.reset_start = () => ( { success: false, data: {} } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: 'The reset was not started.', error: true, button: null }, page.reset(), 'a refusal that says nothing is shown as a reset that was not started' );

	section( 'Reset from the page: a start that gets no answer' );

	// The request may have reached the server: the page cannot say the start
	// failed. It asks once whether a sync is running.
	page                     = await openSettledPage();
	page.answers.reset_start = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status  = () => ( { success: true, data: { job: null } } );
	before                   = page.requests.length;
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: UNANSWERED( 'Failed to fetch' ), error: true, button: null }, page.reset(), 'a start that gets no answer says the page cannot tell whether the reset started, and why' );
	assertSame( 1, page.errors.length, 'and is written to the console' );
	assertSame( [ 'reset_start', 'job_status' ], page.since( before ).map( ( posted ) => posted.op ), 'the page asks once whether a sync is running' );
	assert( ! page.element( 'sbs-reset' ).disabled && 'none' === page.element( 'sbs-job' ).style.display, 'none is, so no job is shown and the buttons stay on' );
	await page.advance( 10000 );
	assertSame( 0, page.since( before + 2 ).filter( ( posted ) => 'job_status' === posted.op || 'job_tick' === posted.op ).length, 'and it does not ask again by itself' );
	before = page.requests.length;
	resetStarts( page );
	page.click( 'sbs-reset' );
	await page.settle();
	assert( 2 === page.confirms.length && 1 === page.since( before ).filter( ( posted ) => 'reset_start' === posted.op ).length, 'the next press asks and starts again' );
	assert( page.element( 'sbs-reset' ).disabled && '' === page.reset().note, 'and the reset then runs' );

	// The server did start the reset: the answer alone was lost.
	page                     = await openSettledPage();
	page.answers.reset_start = () => Promise.reject( new Error( 'HTTP 504 — unexpected response: <html>' ) );
	page.job                 = jobState( 'running', { reset: true, reset_notices: [], log: [ [ 1800000000, 'Reset: 2 re-pointed.' ] ] } );
	page.answers.job_status  = () => ( { success: true, data: { job: page.job } } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.element( 'sbs-log' ).textContent = 'The log of the sync before.';
	page.click( 'sbs-reset' );
	await page.settle();
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'a reset the server started all the same is shown' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'with both buttons off' );
	assertSame( NOTHING, page.reset(), 'and nothing is left under the button' );
	assert( ! page.element( 'sbs-log' ).textContent.includes( 'The log of the sync before.' ) && page.element( 'sbs-log' ).textContent.includes( 'Reset: 2 re-pointed.' ), 'its log takes the place of the one the page held' );
	await page.advance( 2000 );
	assertSame( 'job_tick', page.ops().pop(), 'and it is polled' );

	// A sync that ended before is no sign of a reset.
	page                     = await openSettledPage();
	page.answers.reset_start = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status  = () => ( { success: true, data: { job: jobState( 'done' ) } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: UNANSWERED( 'Failed to fetch' ), error: true, button: null }, page.reset(), 'a sync that ended earlier is not taken for the reset: the sentence stays' );
	assert( 'none' === page.element( 'sbs-job' ).style.display && ! page.element( 'sbs-reset' ).disabled, 'and no job is shown' );

	// The question whether a sync is running gets no answer either.
	page                     = await openSettledPage();
	page.answers.reset_start = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status  = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: UNANSWERED( 'Failed to fetch' ), error: true, button: null }, page.reset(), 'when that question fails too, the sentence stays' );
	assertSame( 1, page.errors.length, 'and only the start is written to the console' );

	// A start the page has cleared fails late. The request is still with the
	// server until then, so no second start is asked meanwhile.
	page = await openSettledPage();
	let failing = [];
	page.answers.reset_start      = () => new Promise( ( resolve, reject ) => {
		failing.push( reject );
	} );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.click( 'sbs-reset' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assertSame( BUTTONS_OFF, page.buttons(), 'a start is on its way, the flag is unticked and ticked again, and both buttons stay off' );
	page.element( 'sbs-reset' ).listeners.click[ 0 ]();
	assert( 1 === failing.length && 1 === page.confirms.length, 'a press that reached the script all the same would not ask for a second start' );
	before = page.requests.length;
	failing[ 0 ]( new Error( 'Failed to fetch' ) );
	await page.settle();
	assertSame( NOTHING, page.reset(), 'that start failing late says nothing: what it would say was cleared with the flag' );
	assertSame( 0, page.since( before ).length, 'and the page asks nothing for it' );
	assertSame( BUTTONS_ON, page.buttons(), 'both buttons are on again' );

	// WordPress refused the request: no reset started, and the page can tell.
	page                     = await openSettledPage();
	page.answers.reset_start = () => NONCE_EXPIRED;
	before                   = page.requests.length;
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { count: 1, note: 'The reset was not started. ' + EXPIRED_SAYS( 403, '-1' ), error: true, button: null }, page.reset(), 'a start WordPress refuses because the page is too old says the reset was not started, and to reload the page' );
	assertSame( [ 'reset_start' ], page.since( before ).map( ( posted ) => posted.op ), 'the page does not ask whether a sync is running' );
	assertSame( BUTTONS_ON, page.buttons(), 'and both buttons are on' );

	section( 'Reset from the page: a sync, and the sandbox flag, clear what a reset said' );

	page = await openSettledPage();
	await refuseReset( page );
	page.job               = jobState( 'running' );
	page.answers.start_job = () => ( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	page.answers.job_tick  = () => ( { success: true, data: { job: page.job } } );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 'start_job', page.ops().pop(), 'a sync is started from the form while a refusal of a reset stands under its button' );
	assertSame( NOTHING, page.reset(), 'the refusal leaves the page with its choice: the sync changes the disk it was about' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'both buttons are off while the sync runs' );
	assertSame( false, page.click( 'sbs-reset' ), 'so Reset sandbox from live cannot be pressed' );
	page.job = jobState( 'done' );
	await page.advance( 2000 );
	assertSame( { text: 'Sync complete.', kind: 'notice notice-success', button: '' }, page.notice(), 'an ordinary sync that ends says so, with no sentence of a reset' );
	before             = page.requests.length;
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assert( 3 === page.confirms.length && 0 === page.since( before ).length, 'after it, a press asks for the confirmation of a reset: only the sync was confirmed' );
	assertSame( SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice, page.confirms[ 2 ], 'in the sentences of a reset' );

	page = await openSettledPage();
	await refuseReset( page );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'on a site no longer flagged as a sandbox, both buttons are off' );
	assertSame( NOTHING, page.reset(), 'and the refusal is gone with its choice: it was about the site as it was' );
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assert( ! page.element( 'sbs-start' ).disabled && ! page.element( 'sbs-reset' ).disabled, 'flagged again, both are on' );
	assertSame( NOTHING, page.reset(), 'and nothing stands under Reset sandbox from live' );

	// The flag is unticked and ticked again while a start is on its way, and
	// the server then refuses that start.
	page = await openSettledPage();
	let waiting = [];
	page.answers.reset_start      = () => new Promise( ( resolve ) => {
		waiting.push( resolve );
	} );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.click( 'sbs-reset' );
	assertSame( STARTING, page.reset().note, 'a start is on its way' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	assertSame( NOTHING, page.reset(), 'the flag is unticked, and the page no longer says a reset is starting' );
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	waiting[ 0 ]( shortAnswer() );
	await page.settle();
	assertSame( NOTHING, page.reset(), 'a refusal that arrives for that start is not shown: it was about the site as it was' );
	assertSame( [], page.errors, 'and it raises no error' );
	page.click( 'sbs-reset' );
	assert( 2 === page.confirms.length && 2 === waiting.length, 'a press then asks and starts again' );
	assertSame( STARTING, page.reset().note, 'and the page says so' );

	// The same, with a press before that start is answered: the page forgot
	// what the start would say, not that its request is with the server.
	page    = await openSettledPage();
	waiting = [];
	page.answers.reset_start      = () => new Promise( ( resolve ) => {
		waiting.push( resolve );
	} );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.click( 'sbs-reset' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	before = page.requests.length;
	assert( false === page.click( 'sbs-reset' ) && false === page.click( 'sbs-start' ), 'a start is on its way, the flag is unticked and ticked again, and neither button can be pressed' );
	page.element( 'sbs-reset' ).listeners.click[ 0 ]();
	page.element( 'sbs-start' ).listeners.click[ 0 ]();
	assert( 1 === page.confirms.length && 0 === page.since( before ).length && 1 === waiting.length, 'a press that reached the script all the same would neither ask nor post, for a reset or for a sync' );
	waiting[ 0 ]( { success: false, data: { message: 'This site is not flagged as a sandbox.' } } );
	await page.settle();
	assertSame( NOTHING, page.reset(), 'the refusal of that start is not shown' );
	assertSame( BUTTONS_ON, page.buttons(), 'and both buttons are on once it is answered' );
	resetStarts( page );
	page.click( 'sbs-reset' );
	await page.settle();
	assert( page.element( 'sbs-reset' ).disabled && '' === page.element( 'sbs-job' ).style.display && '' === page.reset().note, 'the next press starts a reset, which is shown' );

	// A start the page has cleared that the server did carry out: the reset
	// runs, so the page shows it.
	page    = await openSettledPage();
	waiting = [];
	page.answers.reset_start      = () => new Promise( ( resolve ) => {
		waiting.push( resolve );
	} );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.click( 'sbs-reset' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	page.job              = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.job_tick = () => ( { success: true, data: { job: page.job } } );
	waiting[ 0 ]( { success: true, data: { job: page.job } } );
	await page.settle();
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'a start that was answered with a running reset shows it, although the flag changed meanwhile' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'with both buttons off' );
	await page.advance( 2000 );
	assertSame( 'job_tick', page.ops().pop(), 'and the reset is polled' );

	section( 'Reset from the page: a page that cannot start one' );

	for ( const served of [ { confirm: { question: SENTENCES.question, notice: SENTENCES.notice, database: SENTENCES.database, safety_none: SENTENCES.safety_none } }, { confirm: null } ] ) {
		page   = await openSettledPage( served );
		before = page.requests.length;
		page.click( 'sbs-reset' );
		await page.settle();
		assert( 0 === page.since( before ).length && 0 === page.confirms.length, 'a page served without the sentences of a reset, right after an update, opens no confirmation and asks the server nothing (' + ( served.confirm ? 'older sentences' : 'no sentences' ) + ')' );
		assert( page.reset().error && 0 === page.reset().note.indexOf( 'The plugin was just updated' ), 'and says to reload (' + ( served.confirm ? 'older sentences' : 'no sentences' ) + ')' );
	}

	page                  = openPage( { initialJob: jobState( 'running', { reset: true, reset_notices: [] } ) } );
	page.answers.job_tick = () => ( { success: true, data: { job: jobState( 'running', { reset: true, reset_notices: [] } ) } } );
	await page.advance( 3000 );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'a page opened while a reset runs has both buttons off' );
	assertSame( [ 'job_tick' ], page.ops(), 'and follows the job without comparing the form' );
	assertSame( false, page.click( 'sbs-reset' ), 'Reset sandbox from live cannot be pressed there' );

	page = await openSettledPage( { initialJob: jobState( 'done', { reset: true, reset_notices: [ 'Reset: 1 link to folder.' ] } ) } );
	assertSame( null, page.notice(), 'a reset that had ended before the page opened is not announced again' );
	assert( ! page.element( 'sbs-reset' ).disabled, 'and Reset sandbox from live is on' );

	section( 'Start from the page: a comparison made earlier does not go stale' );

	const HOUR = 3600000;
	const ops  = ( posted ) => posted.op;

	page   = await openSettledPage();
	before = page.requests.length;
	await page.advance( HOUR );
	page.sleep( HOUR );
	assertSame( [], page.since( before ), 'a page left open for hours does not compare the form again by itself' );
	page.confirmAnswer = false;
	page.click( 'sbs-start' );
	assertSame( [ SYNC_CONFIRM ], page.confirms, 'Start pressed hours after the comparison answered opens the confirmation on the first press' );
	await page.settle();
	assertSame( [], page.since( before ), 'with no new comparison before it, and nothing posted when it is declined' );
	assertSame( null, page.notice(), 'no notice asks for a second press' );
	assertSame( FITS, page.element( 'sbs-disk-hint' ).textContent, 'the line under Start still says what the comparison found' );
	assertSame( BUTTONS_ON, page.buttons(), 'and a confirmation that is declined leaves the buttons as they were' );

	// What still starts a comparison: a change of the selection.
	page.change( 'sbs-opt-incremental', false );
	await page.advance( 1000 );
	assertSame( [ 'disk_check' ], page.since( before ).map( ops ), 'a change of the selection is compared, as before' );
	assertSame( false, JSON.parse( page.since( before )[ 0 ].options ).incremental, 'with the form as it now is' );
	page.click( 'sbs-start' );
	assert( 2 === page.confirms.length && 1 === page.since( before ).length, 'and Start then opens the confirmation on that answer' );

	// A press that comes before the answer still waits for it.
	page.answers.disk_check = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.change( 'sbs-opt-incremental', true );
	await page.advance( 1000 );
	page.click( 'sbs-start' );
	assertSame( { text: COMPARING, kind: 'notice notice-info', button: '' }, page.notice(), 'a press while the comparison of a changed selection is still running says so, as before' );
	assert( 2 === page.confirms.length && 2 === page.since( before ).length, 'it opens no confirmation and asks for no second comparison' );
	release( { success: true, data: { line: FITS, refusal: '' } } );
	await page.settle();
	assertSame( null, page.notice(), 'the notice leaves the bar when the comparison answers' );
	page.click( 'sbs-start' );
	assertSame( 3, page.confirms.length, 'and the next press opens the confirmation' );
	assertSame( [], page.unanswered, 'every request the page made is one a page makes' );

	// A refusal is not kept: space may have been freed since.
	page = await openSettledPage( {}, true );
	await page.advance( HOUR );
	before = page.requests.length;
	page.click( 'sbs-start' );
	assertSame( [ 'disk_check' ], page.since( before ).map( ops ), 'a selection that did not fit is compared again on the press, however old that answer' );
	assertSame( { text: COMPARING, kind: 'notice notice-info', button: '' }, page.notice(), 'the bar says so meanwhile' );
	await page.settle();
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: 'Start anyway' }, page.notice(), 'and holds the refusal, with the choice to start anyway, when it still does not fit' );
	assertSame( 0, page.confirms.length, 'no confirmation is opened' );

	// A comparison that could not be made refuses nothing, however old.
	page                    = openPage();
	page.answers.disk_check = () => ( { success: false, data: { message: 'Live did not answer.' } } );
	await page.advance( 1000 );
	assertSame( 'Free space not compared: Live did not answer.', page.element( 'sbs-disk-hint' ).textContent, 'a comparison that could not be made says so under Start' );
	await page.advance( HOUR );
	before             = page.requests.length;
	page.confirmAnswer = false;
	page.click( 'sbs-start' );
	assert( 1 === page.confirms.length && 0 === page.since( before ).length && null === page.notice(), 'Start then opens the confirmation on the first press too: the server compares when the sync starts' );

	section( 'Start from the page: the page says at once that the sync is starting' );

	page                  = await openSettledPage();
	page.job              = jobState( 'running' );
	page.answers.job_tick = () => ( { success: true, data: { job: page.job } } );
	syncStartWaits( page );
	assertSame( BUTTONS_ON, page.buttons(), 'on a page that opens, Start reads Start sync from live, and both buttons are on' );
	before             = page.requests.length;
	page.confirmAnswer = false;
	page.click( 'sbs-start' );
	await page.settle();
	assert( 1 === page.confirms.length && 0 === page.since( before ).length, 'a confirmation that is declined posts nothing' );
	assert( JSON.stringify( BUTTONS_ON ) === JSON.stringify( page.buttons() ) && null === page.notice() && 'none' === page.element( 'sbs-job' ).style.display, 'and changes nothing on the page' );

	page.confirmAnswer = true;
	page.click( 'sbs-start' );
	assertSame( [ 'start_job' ], page.since( before ).map( ops ), 'accepted, it posts the start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'from that moment, before the server answers, Start reads Starting… and is off with Reset sandbox from live' );
	assertSame( 'none', page.element( 'sbs-job' ).style.display, 'while the job panel has nothing to show yet' );
	await page.advance( 30000 );
	assertSame( BUTTONS_STARTING, page.buttons(), 'it stays so for as long as the server takes' );
	assert( false === page.click( 'sbs-start' ) && false === page.click( 'sbs-reset' ), 'neither button can be pressed meanwhile' );
	// The script itself holds a second start back, whatever the button does.
	page.element( 'sbs-start' ).listeners.click[ 0 ]();
	assert( 2 === page.confirms.length && 1 === page.since( before ).length, 'and a press that reached the script all the same would neither ask nor post: one start is on its way' );
	page.answer( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	await page.settle();
	assertSame( BUTTONS_OFF, page.buttons(), 'once the server answers that the sync started, Start reads Start sync from live again, and both buttons stay off while it runs' );
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'the job panel shows the sync' );
	assert( page.element( 'sbs-job-statusline' ).innerHTML.includes( 'Status: running' ) && '0%' === page.element( 'sbs-progress-bar' ).style.width, 'with its status and its progress bar' );
	assertSame( '', page.element( 'sbs-cancel' ).style.display, 'and Cancel is offered' );
	assertSame( null, page.notice(), 'the notice bar is not used' );
	await page.advance( 2000 );
	assertSame( 'job_tick', page.ops().pop(), 'the sync is polled' );
	assertSame( 1, page.ops().filter( ( op ) => 'disk_check' === op ).length, 'and the form is not compared again while it runs' );
	page.job = jobState( 'done' );
	await page.advance( 2000 );
	assertSame( BUTTONS_ON, page.buttons(), 'when the sync ends, both buttons are on again' );
	assertSame( [], page.unanswered, 'every request the page made is one a page makes' );

	section( 'Start from the page: a start that is refused, or gets no answer' );

	// The server compared again as the sync started, and it no longer fits.
	page = await openSettledPage();
	syncStartWaits( page );
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'a start is on its way' );
	page.answer( { success: false, data: { message: REFUSAL, disk: { line: SHORT, refusal: REFUSAL } } } );
	await page.settle();
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: 'Start anyway' }, page.notice(), 'a start the server refuses for lack of space shows the refusal in the notice bar, with the choice to start anyway, as before' );
	assertSame( SHORT, page.element( 'sbs-disk-hint' ).textContent, 'and what the server found under Start' );
	assertSame( BUTTONS_ON, page.buttons(), 'Start reads Start sync from live again, and both buttons are on' );
	assertSame( 'none', page.element( 'sbs-job' ).style.display, 'no job is shown' );
	before                = page.requests.length;
	page.job              = jobState( 'running' );
	page.answers.job_tick = () => ( { success: true, data: { job: page.job } } );
	page.click( page.element( 'sbs-notice' ).children[ 0 ].children[ 0 ] );
	assert( 2 === page.confirms.length && 1 === page.since( before ).length && true === JSON.parse( page.since( before )[ 0 ].options ).skip_disk_check, 'Start anyway asks again and posts the start with the choice to skip the comparison' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'that start says it is on its way like any other' );
	assertSame( null, page.notice(), 'and the refusal is gone from the bar' );
	page.answer( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	await page.settle();
	assert( JSON.stringify( BUTTONS_OFF ) === JSON.stringify( page.buttons() ) && '' === page.element( 'sbs-job' ).style.display, 'the sync then runs' );

	// Refused for another reason.
	page                   = await openSettledPage();
	page.answers.start_job = () => ALREADY_RUNNING;
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'a start is on its way' );
	await page.settle();
	assertSame( { text: 'A sync is already running.', kind: 'notice notice-error', button: '' }, page.notice(), 'a start refused for another reason shows its message in the notice bar, as before' );
	assertSame( BUTTONS_ON, page.buttons(), 'Start reads Start sync from live again, and both buttons are on' );
	assertSame( 'none', page.element( 'sbs-job' ).style.display, 'no job is shown' );
	before = page.requests.length;
	page.click( 'sbs-start' );
	assert( 2 === page.confirms.length && 'start_job' === page.since( before )[ 0 ].op, 'the next press asks and starts again' );

	// The request fails: no answer reaches the page. It may have reached the
	// server, so the page cannot say the start failed. It asks once whether a
	// sync is running, as it does for a reset.
	page                    = await openSettledPage();
	page.answers.start_job  = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status = () => ( { success: true, data: { job: null } } );
	before                  = page.requests.length;
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'a start is on its way' );
	await page.settle();
	assertSame( { text: SYNC_UNANSWERED( 'Failed to fetch' ), kind: 'notice notice-error', button: '' }, page.notice(), 'a start that gets no answer says in the notice bar that the page cannot tell whether the sync started, and why' );
	assertSame( 1, page.errors.length, 'and is written to the console' );
	assertSame( [ 'start_job', 'job_status' ], page.since( before ).map( ops ), 'the page asks once whether a sync is running' );
	assertSame( BUTTONS_ON, page.buttons(), 'none is: Start reads Start sync from live again, and both buttons are on' );
	assertSame( 'none', page.element( 'sbs-job' ).style.display, 'and no job is shown' );
	await page.advance( 10000 );
	assertSame( 0, page.since( before + 2 ).filter( ( posted ) => 'job_status' === posted.op || 'job_tick' === posted.op ).length, 'it does not ask again by itself' );
	before = page.requests.length;
	page.click( 'sbs-start' );
	assert( 2 === page.confirms.length && 'start_job' === page.since( before )[ 0 ].op, 'the next press asks and starts again' );

	// The server did start the sync: the answer alone was lost on the way.
	page                    = await openSettledPage();
	page.answers.start_job  = () => ( { raw: '<html>504 Gateway Time-out</html>', status: 504 } );
	page.job                = jobState( 'running', { log: [ [ 1800000000, 'Preflight passed.' ] ] } );
	page.answers.job_status = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.answers.job_tick   = () => ( { success: true, data: { job: page.job } } );
	page.element( 'sbs-log' ).textContent = 'The log of the sync before.';
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( SYNC_UNANSWERED( 'HTTP 504 — unexpected response: <html>504 Gateway Time-out</html>' ), page.notice() ? page.notice().text : null, 'an answer that is a proxy\'s page, not the sandbox\'s, is no answer either' );
	release( { success: true, data: { job: page.job } } );
	await page.settle();
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'a sync the server started all the same is shown' );
	assertSame( BUTTONS_OFF, page.buttons(), 'with both buttons off' );
	assertSame( null, page.notice(), 'and the bar no longer says the page cannot tell' );
	assert( ! page.element( 'sbs-log' ).textContent.includes( 'The log of the sync before.' ) && page.element( 'sbs-log' ).textContent.includes( 'Preflight passed.' ), 'its log takes the place of the one the page held' );
	await page.advance( 2000 );
	assertSame( 'job_tick', page.ops().pop(), 'and it is polled' );

	// The bar says something else by the time the sync is found.
	page                          = await openSettledPage();
	page.answers.start_job        = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.set_sandbox_flag = flagAnswer;
	page.job                      = jobState( 'running' );
	page.answers.job_status       = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.answers.job_tick         = () => ( { success: true, data: { job: page.job } } );
	page.click( 'sbs-start' );
	await page.settle();
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	release( { success: true, data: { job: page.job } } );
	await page.settle();
	assertSame( 'Sandbox flag removed: syncs into this site are blocked.', page.notice() ? page.notice().text : null, 'what the bar came to say meanwhile is left in it when the sync is shown' );
	assertSame( '', page.element( 'sbs-job' ).style.display, 'and the sync is shown' );

	// A sync that ended before is no sign of this start.
	page                    = await openSettledPage();
	page.answers.start_job  = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status = () => ( { success: true, data: { job: jobState( 'done' ) } } );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( SYNC_UNANSWERED( 'Failed to fetch' ), page.notice() ? page.notice().text : null, 'a sync that ended earlier is not taken for the one asked: the sentence stays' );
	assert( 'none' === page.element( 'sbs-job' ).style.display && JSON.stringify( BUTTONS_ON ) === JSON.stringify( page.buttons() ), 'and no job is shown' );

	// The question whether a sync is running gets no answer either.
	page                    = await openSettledPage();
	page.answers.start_job  = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( SYNC_UNANSWERED( 'Failed to fetch' ), page.notice() ? page.notice().text : null, 'when that question fails too, the sentence stays' );
	assertSame( 1, page.errors.length, 'and only the start is written to the console' );

	// WordPress refused the request: no sync started, and the page can tell.
	page                   = await openSettledPage();
	page.answers.start_job = () => NONCE_EXPIRED;
	before                 = page.requests.length;
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( { text: EXPIRED_SAYS( 403, '-1' ), kind: 'notice notice-error', button: '' }, page.notice(), 'a start WordPress refuses because the page is too old says to reload the page, in place of an error of the script' );
	assertSame( [ 'start_job' ], page.since( before ).map( ops ), 'the page does not ask whether a sync is running: none started' );
	assertSame( BUTTONS_ON, page.buttons(), 'and both buttons are on' );
	page.answers.start_job = () => SESSION_EXPIRED;
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( EXPIRED_SAYS( 400, '0' ), page.notice() ? page.notice().text : null, 'so does a start on a session that has ended' );
	// A page too old to compare says so under Start.
	page                    = openPage();
	page.answers.disk_check = () => NONCE_EXPIRED;
	await page.advance( 1000 );
	assertSame( 'Free space not compared: ' + EXPIRED_SAYS( 403, '-1' ), page.element( 'sbs-disk-hint' ).textContent, 'a comparison WordPress refuses says the same under Start' );

	// The sandbox flag is unticked while the start is on its way.
	page = await openSettledPage();
	syncStartWaits( page );
	page.answers.set_sandbox_flag = flagAnswer;
	page.click( 'sbs-start' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	assertSame( BUTTONS_STARTING, page.buttons(), 'the sandbox flag is unticked while a start is on its way' );
	page.answer( { success: false, data: { message: 'This site is not flagged as a sandbox.' } } );
	await page.settle();
	assertSame( BUTTONS_OFF, page.buttons(), 'on a site that is not flagged as a sandbox, a refused start gives Start its label back and leaves both buttons off' );
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assertSame( BUTTONS_ON, page.buttons(), 'flagged again, both are on' );

	// The flag is unticked and ticked again before the server answers.
	page = await openSettledPage();
	syncStartWaits( page );
	page.answers.set_sandbox_flag = flagAnswer;
	page.click( 'sbs-start' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assertSame( BUTTONS_STARTING, page.buttons(), 'the flag unticked and ticked again does not turn the buttons on under a start that is on its way' );
	page.answer( ALREADY_RUNNING );
	await page.settle();
	assertSame( BUTTONS_ON, page.buttons(), 'they are on once that start is answered' );

	// The form is changed while the start is on its way.
	page = await openSettledPage();
	syncStartWaits( page );
	page.click( 'sbs-start' );
	before = page.requests.length;
	page.change( 'sbs-opt-incremental', false );
	await page.advance( 1000 );
	assertSame( [], page.since( before ), 'a change of the selection is not compared while a start is on its way: Start is off' );
	page.answer( ALREADY_RUNNING );
	await page.advance( 1000 );
	assertSame( [ 'disk_check' ], page.since( before ).map( ops ), 'it is compared once that start is refused' );
	page.confirmAnswer = false;
	page.click( 'sbs-start' );
	assert( 2 === page.confirms.length && 1 === page.since( before ).length, 'so the next press finds the answer ready and opens the confirmation' );

	section( 'Start from the page: one start at a time, a sync or a reset' );

	// Reset anyway is not one of the two buttons the start turns off.
	page = await openSettledPage();
	await refuseReset( page );
	syncStartWaits( page );
	page.click( 'sbs-start' );
	before = page.requests.length;
	assertSame( BUTTONS_STARTING, page.buttons(), 'a sync is starting while a refusal of a reset stands under its button' );
	page.click( page.reset().button );
	assert( 2 === page.confirms.length && 0 === page.since( before ).length, 'Reset anyway neither asks nor posts while that start is on its way' );
	page.answer( ALREADY_RUNNING );
	await page.settle();
	page.confirmAnswer = false;
	page.click( page.reset().button );
	assertSame( 3, page.confirms.length, 'it asks again once the start is answered' );

	// The reverse: a reset is starting, and Start is pressed.
	page                     = await openSettledPage();
	page.answers.reset_start = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-reset' );
	before = page.requests.length;
	assertSame( STARTING, page.reset().note, 'a reset is starting' );
	assertSame( BUTTONS_OFF, page.buttons(), 'Start is off with Reset sandbox from live: it does not look as if it could be pressed' );
	page.element( 'sbs-start' ).listeners.click[ 0 ]();
	assert( 1 === page.confirms.length && 0 === page.since( before ).length, 'and a press that reached the script all the same would neither ask nor post' );
	release( shortAnswer() );
	await page.settle();
	assertSame( BUTTONS_ON, page.buttons(), 'both are on once the reset is answered' );
	page.confirmAnswer = false;
	page.click( 'sbs-start' );
	assertSame( SYNC_CONFIRM, page.confirms[ 1 ], 'and Start asks again' );

	// Start anyway is not one of the two buttons the start of a reset turns off.
	page = await openSettledPage( {}, true );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: 'Start anyway' }, page.notice(), 'a refusal of the sync form stands in the notice bar, with the choice to start anyway' );
	page.answers.reset_start = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-reset' );
	before = page.requests.length;
	page.click( page.element( 'sbs-notice' ).children[ 0 ].children[ 0 ] );
	assert( 1 === page.confirms.length && 0 === page.since( before ).length, 'Start anyway neither asks nor posts while a reset is starting' );
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: 'Start anyway' }, page.notice(), 'and the refusal stays in the bar with its choice' );
	release( shortAnswer() );
	await page.settle();
	page.confirmAnswer = false;
	page.click( page.element( 'sbs-notice' ).children[ 0 ].children[ 0 ] );
	assertSame( 2, page.confirms.length, 'it asks again once the reset is answered' );

	// A change of the form made while a reset was starting is compared once
	// the reset is refused, as after a start of a sync.
	page                     = await openSettledPage();
	page.answers.reset_start = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-reset' );
	before = page.requests.length;
	page.change( 'sbs-opt-incremental', false );
	await page.advance( 1000 );
	assertSame( [], page.since( before ), 'a change of the selection is not compared while a reset is starting: Start is off' );
	release( shortAnswer() );
	await page.advance( 1000 );
	assertSame( [ 'disk_check' ], page.since( before ).map( ops ), 'it is compared once that start is refused' );

	// A reset whose start got no answer runs all the same, and the page
	// learns of it while a sync is starting.
	page                     = await openSettledPage();
	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.reset_start = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status  = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.click( 'sbs-reset' );
	await page.settle();
	syncStartWaits( page );
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'a sync is started while the page still asks whether a reset it got no answer for is running' );
	release( { success: true, data: { job: page.job } } );
	await page.settle();
	assert( '' === page.element( 'sbs-job' ).style.display && JSON.stringify( BUTTONS_STARTING ) === JSON.stringify( page.buttons() ), 'that reset is running, and is shown' );
	page.answer( ALREADY_RUNNING );
	await page.settle();
	assertSame( 'A sync is already running.', page.notice() ? page.notice().text : null, 'the start of the sync is refused' );
	assertSame( BUTTONS_OFF, page.buttons(), 'Start gets its label back, and both buttons stay off: a sync runs' );

	section( 'Start from the page: what a start leaves in the notice bar, and the buttons under it' );

	// The form is changed while the start is on its way, and the server then
	// refuses the start for lack of space.
	page = await openSettledPage();
	syncStartWaits( page );
	page.click( 'sbs-start' );
	before = page.requests.length;
	page.change( 'sbs-opt-incremental', false );
	page.answer( { success: false, data: { message: REFUSAL, disk: { line: SHORT, refusal: REFUSAL } } } );
	await page.settle();
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: '' }, page.notice(), 'a refusal for a selection that has changed since comes without Start anyway, which would start the form as it now is' );
	assertSame( FITS, page.element( 'sbs-disk-hint' ).textContent, 'and the line under Start is left to the comparison of that form' );
	await page.advance( 1000 );
	assertSame( [ 'disk_check' ], page.since( before ).map( ops ), 'the form as it now is is compared' );
	assertSame( { text: REFUSAL, kind: 'notice notice-error', button: '' }, page.notice(), 'and the refusal stays in the bar when that comparison answers: it says the sync did not start' );

	// Start is pressed while the comparison runs, every directory is then
	// unticked, and the database alone is started before the form is
	// compared again. The comparison still on its way was for the directories.
	const pressedWhileComparing = async () => {
		const opened             = openPage();
		opened.answers.disk_check = () => new Promise( ( resolve ) => {
			release = resolve;
		} );
		await opened.advance( 1000 );
		opened.click( 'sbs-start' );
		assertSame( COMPARING, opened.notice() ? opened.notice().text : null, 'Start is pressed while the comparison of the directories is still running' );
		opened.dirs( [] );
		opened.job              = jobState( 'running' );
		opened.answers.job_tick = () => ( { success: true, data: { job: opened.job } } );
		syncStartWaits( opened );
		opened.click( 'sbs-start' );
		assert( 1 === opened.confirms.length && 'start_job' === opened.ops().pop(), 'every directory is unticked and Start pressed again: the database alone is confirmed and started' );
		return opened;
	};
	page = await pressedWhileComparing();
	release( { success: true, data: { line: SHORT, refusal: REFUSAL } } );
	await page.settle();
	assertSame( null, page.notice(), 'the comparison of the directories answering that they do not fit refuses nothing: no directory is being synced' );
	page.answer( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	await page.settle();
	assert( null === page.notice() && '' === page.element( 'sbs-job' ).style.display, 'and the sync starts with nothing in the bar' );
	// The other order: the sync has started when that comparison answers.
	page = await pressedWhileComparing();
	page.answer( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	await page.settle();
	release( { success: true, data: { line: SHORT, refusal: REFUSAL } } );
	await page.settle();
	assertSame( null, page.notice(), 'nor does it when the sync is already running' );

	// The sandbox flag is unticked and ticked again while a sync runs.
	page = openPage( { initialJob: jobState( 'running' ) }, { set_sandbox_flag: flagAnswer } );
	assertSame( BUTTONS_OFF, page.buttons(), 'on a page that opens on a running sync, both buttons are off' );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assertSame( BUTTONS_OFF, page.buttons(), 'the flag unticked and ticked again does not turn them on under a sync that runs' );

	// Cancel is answered late: the sync it stopped has ended meanwhile, and
	// another is starting.
	page                    = openPage( { initialJob: jobState( 'running' ) } );
	page.job                = jobState( 'running' );
	page.answers.job_tick   = () => ( { success: true, data: { job: page.job } } );
	page.answers.disk_check = () => ( { success: true, data: { line: FITS, refusal: '' } } );
	page.answers.cancel_job = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-cancel' );
	page.job = jobState( 'cancelled' );
	await page.advance( 3000 );
	assertSame( BUTTONS_ON, page.buttons(), 'a sync is cancelled, a poll reports it stopped, and both buttons are on' );
	syncStartWaits( page );
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'another sync is started' );
	release( { success: true, data: { message: 'Emergency stop requested.', job: jobState( 'cancelled' ) } } );
	await page.settle();
	assertSame( BUTTONS_STARTING, page.buttons(), 'the answer to Cancel arriving then does not turn the buttons on under that start' );
	assertSame( [], page.unanswered, 'every request the page made is one a page makes' );

	section( 'The notice bar: an error is brought into view' );

	// The bar is under the page's title. Start is far below it once live's
	// lists are shown, so the bar is above the window when Start is pressed.
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	bar                    = barAt( page, -1200 );
	page.click( 'sbs-start' );
	assertSame( BUTTONS_STARTING, page.buttons(), 'a start is on its way' );
	assertSame( [], bar.shown, 'and the page stays where it is' );
	await page.settle();
	assertSame( { text: 'This site is not marked as a sandbox.', kind: 'notice notice-error', button: '' }, page.notice(), 'a start the server refuses says why in the notice bar' );
	assertSame( [ { block: 'center' } ], bar.shown, 'and the bar, which was above the window, is brought into view' );
	assertSame( BUTTONS_ON, page.buttons(), 'Start reads Start sync from live again' );

	// Below the window, and under WordPress's toolbar.
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	bar                    = barAt( page, 900 );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 1, bar.shown.length, 'so is a bar below the window' );
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	bar                    = barAt( page, 780 );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 1, bar.shown.length, 'one that is only partly in it' );
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	bar                    = barAt( page, 10 );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 1, bar.shown.length, 'and one that WordPress\'s toolbar covers' );

	// A bar the person can read is left where it is.
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	bar                    = barAt( page, 120 );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 'This site is not marked as a sandbox.', page.notice() ? page.notice().text : null, 'a refusal shown in a bar that is on screen' );
	assertSame( [], bar.shown, 'does not move the page' );

	// A refusal for lack of space carries Start anyway in the bar.
	page                   = await openSettledPage();
	page.answers.start_job = () => ( { success: false, data: { message: REFUSAL, disk: { line: SHORT, refusal: REFUSAL } } } );
	bar                    = barAt( page, -1200 );
	page.click( 'sbs-start' );
	await page.settle();
	assert( 1 === bar.shown.length && 'Start anyway' === page.notice().button, 'a refusal for lack of space is brought into view with its choice to start anyway' );

	// A start that gets no answer, and one WordPress refuses.
	page                    = await openSettledPage();
	page.answers.start_job  = () => Promise.reject( new Error( 'Failed to fetch' ) );
	page.answers.job_status = () => ( { success: true, data: { job: null } } );
	bar                     = barAt( page, -1200 );
	page.click( 'sbs-start' );
	await page.settle();
	assert( 1 === bar.shown.length && SYNC_UNANSWERED( 'Failed to fetch' ) === page.notice().text, 'a start that gets no answer brings into view that the page cannot tell' );
	page                   = await openSettledPage();
	page.answers.start_job = () => NONCE_EXPIRED;
	bar                    = barAt( page, -1200 );
	page.click( 'sbs-start' );
	await page.settle();
	assert( 1 === bar.shown.length && EXPIRED_SAYS( 403, '-1' ) === page.notice().text, 'and a start WordPress refuses brings into view that the page is to be reloaded' );

	// What is not an error leaves the page where it is.
	page                    = openPage();
	page.answers.disk_check = () => new Promise( () => {} );
	bar                     = barAt( page, -1200 );
	await page.advance( 1000 );
	page.click( 'sbs-start' );
	assertSame( COMPARING, page.notice() ? page.notice().text : null, 'a press while the comparison runs is told to press again when the line under the button shows the result' );
	assertSame( [], bar.shown, 'and the page stays on that line' );
	page = await openSettledPage();
	page.answers.set_sandbox_flag = flagAnswer;
	bar                           = barAt( page, -1200 );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	assert( 'notice notice-success' === page.notice().kind && 0 === bar.shown.length, 'nor does a notice that something was done move the page' );
	page                  = openPage( { initialJob: jobState( 'running' ) } );
	page.job              = jobState( 'done' );
	page.answers.job_tick = () => ( { success: true, data: { job: page.job } } );
	page.answers.disk_check = () => ( { success: true, data: { line: FITS, refusal: '' } } );
	bar                   = barAt( page, -1200 );
	await page.advance( 3000 );
	assert( 'Sync complete.' === page.notice().text && 0 === bar.shown.length, 'a sync that ends well is said in the bar without moving the page' );
	page                  = openPage( { initialJob: jobState( 'running' ) } );
	page.job              = jobState( 'failed', { error: 'Live did not answer.' } );
	page.answers.job_tick = () => ( { success: true, data: { job: page.job } } );
	page.answers.disk_check = () => ( { success: true, data: { line: FITS, refusal: '' } } );
	bar                   = barAt( page, -1200 );
	await page.advance( 3000 );
	assert( 'Sync failed: Live did not answer.' === page.notice().text && 1 === bar.shown.length, 'a sync that fails is brought into view' );

	// A browser without the two calls shows the bar where it is, as before.
	page                   = await openSettledPage();
	page.answers.start_job = () => NOT_A_SANDBOX;
	page.click( 'sbs-start' );
	await page.settle();
	assert( 'This site is not marked as a sandbox.' === page.notice().text && 0 === page.errors.length, 'a page that cannot place the bar says the refusal in it all the same' );

	console.log( '\n----------------------------------------' );
	console.log( 'Passed: ' + stats.passed + '  Failed: ' + stats.failed );
	if ( stats.failed > 0 ) {
		console.log( 'Failing assertions:' );
		stats.failures.forEach( ( label ) => console.log( '  - ' + label ) );
		process.exit( 1 );
	}
	console.log( 'All tests passed.' );
}

run().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
