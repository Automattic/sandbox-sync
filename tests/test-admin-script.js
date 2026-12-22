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
	element.matches            = () => false;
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
 *                          diskTtl, initialJob.
 * @return {Object} The page: requests (every request posted, in order, without the
 *                  action and the nonce), answers (op => function that answers it, or a
 *                  promise of the answer), confirms (the text of every confirmation
 *                  opened), confirmAnswer (what the person answers), and the functions
 *                  below.
 */
function openPage( settings ) {
	const clock     = { now: 1800000000000 };
	const timers    = [];
	const elements  = {};
	const listeners = {};
	let lastTimer   = 0;
	const page      = {
		requests: [],
		answers: {},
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
	add( 'sbs-start', 'button' );
	add( 'sbs-cancel', 'button', { style: { display: 'none' } } );
	add( 'sbs-disk-hint', 'p' );
	add( 'sbs-reset', 'button' );
	add( 'sbs-reset-result', 'div' );
	add( 'sbs-job', 'div', { style: { display: 'none' } } );
	add( 'sbs-job-id', 'code' );
	add( 'sbs-job-statusline', 'div' );
	add( 'sbs-progress-bar', 'div' );
	add( 'sbs-log', 'pre' );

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
		return Promise.resolve( answer ? answer( posted ) : { success: false, data: { message: 'No answer was prepared for ' + posted.op + '.' } } )
			.then( ( body ) => ( { status: 200, text: () => Promise.resolve( JSON.stringify( body ) ) } ) );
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

	// What stands under Reset sandbox from live.
	page.reset = () => {
		const shown = elements[ 'sbs-reset-result' ].children;
		const note  = shown.find( ( child ) => 0 === child.className.indexOf( 'sbs-reset-note' ) );
		return {
			lines: shown.filter( ( child ) => 'sbs-reset-line' === child.className ).map( ( child ) => child.own ),
			note: note ? note.own : '',
			error: !! note && note.className.includes( 'is-error' ),
			button: note && note.children.length ? note.children[ 0 ] : null,
		};
	};

	page.element = ( id ) => elements[ id ];
	page.ops     = () => page.requests.map( ( posted ) => posted.op );
	// The requests posted since the page had as many as count.
	page.since = ( count ) => page.requests.slice( count );

	const config = Object.assign( { nonce: 'nonce', diskTtl: 180, confirm: SENTENCES, firstSync: { plugins: [], themes: [] } }, settings || {} );
	vm.runInNewContext(
		source,
		{
			window: {
				SandboxSyncAdmin: config,
				confirm: ( text ) => {
					page.confirms.push( String( text ) );
					return page.confirmAnswer;
				},
			},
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

const RESET_FITS    = 'Free space looks sufficient for the files of a reset (about 70 MB needed, 1 GB free).';
const RESET_SHORT   = 'Not enough free space for the files of a reset (at least 2 GB needed, 1 GB free).';
const RESET_REFUSAL = 'Reset not started: the reset needs at least 2 GB and 1 GB is free.';
const FINGERPRINT   = 'a'.repeat( 64 );
const CHANGES       = [ 'Reset: 1 link to folder, 1 left alone.', 'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha.' ];
const FIRST_SYNC    = [ 'No earlier sync is recorded for plugins/, so this one still removes the plugins only this sandbox has: own-plugin.' ];
const AGAIN         = 'Press Reset sandbox from live again to start.';
const OUT_OF_DATE   = 'This check is out of date. Press Reset sandbox from live to check again.';

// The answer to reset_check. short: the reset does not fit on the disk.
function checkAnswer( short, set ) {
	return {
		success: true,
		data: Object.assign(
			{
				lines: CHANGES,
				first_sync: FIRST_SYNC,
				first_sync_removals: { plugins: [ 'own-plugin' ], themes: [] },
				fingerprint: FINGERPRINT,
				disk: { line: short ? RESET_SHORT : RESET_FITS, refusal: short ? RESET_REFUSAL : '' },
			},
			set || {}
		),
	};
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

// Presses Reset sandbox from live for the check and lets it answer.
async function checkReset( page, answer ) {
	page.answers.reset_check = () => answer || checkAnswer( false );
	page.click( 'sbs-reset' );
	await page.settle();
}

// Presses again, confirms, and lets the reset start. The job is then polled.
async function startReset( page ) {
	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.reset_start = () => ( { success: true, data: { job: page.job } } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.confirmAnswer       = true;
	page.click( 'sbs-reset' );
	await page.settle();
}

// -- Checks ------------------------------------------------------------

async function run() {
	let page;
	let before;
	let hint;

	section( 'Reset from the page: the first press checks' );

	page = await openSettledPage();
	assertSame( [ 'disk_check' ], page.ops(), 'a page that opens compares the sync form with free space, and asks nothing about a reset' );
	hint   = page.element( 'sbs-disk-hint' ).textContent;
	before = page.requests.length;
	assertSame( FITS, hint, 'the line under Start says what that comparison found' );
	assertSame( { lines: [], note: '', error: false, button: null }, page.reset(), 'nothing stands under Reset sandbox from live before it is pressed' );

	let release;
	page.answers.reset_check = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.click( 'sbs-reset' );
	assertSame( [ { op: 'reset_check' } ], page.since( before ), 'the first press asks the server what a reset would change, and sends nothing else with it' );
	assertSame( 0, page.confirms.length, 'it opens no confirmation' );
	assertSame( 'Checking what a reset would change, and free space on the sandbox…', page.reset().note, 'and says under the button that the check is running' );
	page.click( 'sbs-reset' );
	assertSame( 1, page.since( before ).length, 'a press while the answer is on its way asks nothing more' );
	release( checkAnswer( false ) );
	await page.settle();
	assertSame( CHANGES.concat( FIRST_SYNC, [ RESET_FITS ] ), page.reset().lines, 'the answer is shown under the button: what would change, what a first sync removes, then the free space line' );
	assertSame( AGAIN, page.reset().note, 'followed by the sentence that says to press again' );
	assert( ! page.reset().error && null === page.reset().button, 'as a plain note, with no button of its own' );
	assertSame( hint, page.element( 'sbs-disk-hint' ).textContent, 'the line under Start is left as it was' );
	assertSame( null, page.notice(), 'and the notice bar is not used' );
	assertSame( 0, page.confirms.length, 'still no confirmation was opened' );

	page                     = await openSettledPage();
	page.answers.reset_check = () => ( { success: false, data: { message: 'The live site does not report where its links point.' } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { lines: [], note: 'The live site does not report where its links point.', error: true, button: null }, page.reset(), 'a check the server refuses leaves its message under the button, as an error' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assertSame( [ { op: 'reset_check' } ], page.since( before ), 'and the next press checks again' );

	section( 'Reset from the page: the second press starts' );

	page = await openSettledPage();
	await checkReset( page );
	before             = page.requests.length;
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame( 1, page.confirms.length, 'a press on a fresh check opens the confirmation on the click itself' );
	assertSame(
		SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice + '\n\nIt also removes plugins that are not on live: own-plugin.',
		page.confirms[ 0 ],
		'it asks the question of a reset, says what is replaced, and names what a first sync removes as the check found it'
	);
	await page.settle();
	assertSame( [], page.since( before ), 'answered with Cancel, nothing is posted' );
	assertSame( AGAIN, page.reset().note, 'and the check stays under the button' );

	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.answers.reset_start = () => new Promise( ( resolve ) => {
		release = resolve;
	} );
	page.confirmAnswer       = true;
	page.click( 'sbs-reset' );
	assertSame( 2, page.confirms.length, 'the next press asks again' );
	assertSame( [ { op: 'reset_start', fingerprint: FINGERPRINT } ], page.since( before ), 'answered with OK, the start is posted with the fingerprint of the check and nothing else: no options, no choice to skip the comparison' );
	assertSame( 'Starting the reset…', page.reset().note, 'the page says the reset is starting' );
	page.click( 'sbs-reset' );
	assert( 2 === page.confirms.length && 1 === page.since( before ).length, 'a press while the start is on its way neither asks nor posts again' );
	release( { success: true, data: { job: page.job } } );
	await page.settle();
	assertSame( { lines: [], note: '', error: false, button: null }, page.reset(), 'once the reset runs, nothing is left under the button' );
	assert( '' === page.element( 'sbs-job' ).style.display && 'abcdef012345' === page.element( 'sbs-job-id' ).textContent, 'the job panel shows the reset' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'Start and Reset sandbox from live are off together while it runs' );
	assertSame( '', page.element( 'sbs-cancel' ).style.display, 'and Cancel is offered' );
	assertSame( hint, page.element( 'sbs-disk-hint' ).textContent, 'the line under Start still reads as it did: a reset writes nothing there' );
	assertSame( [], page.ops().filter( ( op ) => 'start_job' === op ), 'no sync was started from the form' );
	assertSame( 1, page.ops().filter( ( op ) => 'disk_check' === op ).length, 'and the form was not compared again for it' );
	assertSame( null, page.notice(), 'the notice bar is still not used' );

	page = await openSettledPage();
	await checkReset( page, checkAnswer( false, { first_sync: [], first_sync_removals: { plugins: [], themes: [] } } ) );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame( SENTENCES.reset_question + '\n\n' + SENTENCES.reset_notice, page.confirms[ 0 ], 'on a sandbox that has synced before, the confirmation is the two sentences of a reset alone' );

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
		await checkReset( page );
		await startReset( page );
		await page.advance( 2000 );
		assertSame( 'job_tick', page.ops().pop(), 'a running reset is polled like any sync (' + status + ')' );
		page.job = jobState( status, Object.assign( { reset: true }, ends[ status ].job ) );
		await page.advance( 2000 );
		assertSame( { text: ends[ status ].text, kind: ends[ status ].kind, button: '' }, page.notice(), 'when the reset ends, the notice bar says how, followed by what the reset says of plugins and themes (' + status + ')' );
		assert( ! page.element( 'sbs-start' ).disabled && ! page.element( 'sbs-reset' ).disabled, 'Start and Reset sandbox from live are on again (' + status + ')' );
		before = page.requests.length;
		await page.advance( 1000 );
		assertSame( [ { op: 'disk_check' } ], page.since( before ).map( ( posted ) => ( { op: posted.op } ) ), 'the sync form is compared with free space again, now that the disk changed (' + status + ')' );
		assertSame( ends[ status ].text, page.notice() ? page.notice().text : null, 'and the notice stays in the bar when that comparison answers (' + status + ')' );
		before = page.requests.length;
		page.click( 'sbs-reset' );
		assertSame( [ { op: 'reset_check' } ], page.since( before ), 'the next press of Reset sandbox from live checks again (' + status + ')' );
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
		await checkReset( page );
		assertSame( REFUSAL, page.notice() ? page.notice().text : null, 'a check of what a reset would change leaves that refusal in the bar (' + status + ')' );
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
	await checkReset( page );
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

	page = await openSettledPage();
	await checkReset( page, checkAnswer( true ) );
	assertSame( CHANGES.concat( FIRST_SYNC ), page.reset().lines, 'a check that finds too little space still says what the reset would change' );
	assert( RESET_REFUSAL === page.reset().note && page.reset().error, 'and shows the refusal in place of the sentence that says to press again' );
	assertSame( 'Reset anyway', page.reset().button ? page.reset().button.textContent : null, 'with the choice to reset anyway' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 0 === page.confirms.length && 'reset_check' === page.since( before )[ 0 ].op && 1 === page.since( before ).length, 'the main button does not start from a refusal: space may have been freed, so it checks again' );
	await page.settle();
	before                   = page.requests.length;
	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.reset_start = () => ( { success: true, data: { job: page.job } } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.click( page.reset().button );
	assertSame( 1, page.confirms.length, 'Reset anyway opens the confirmation on its own click' );
	assertSame( [ { op: 'reset_start', fingerprint: FINGERPRINT, skip_disk_check: '1' } ], page.since( before ), 'and posts the start with the fingerprint and the choice to skip the comparison' );
	await page.settle();
	assert( page.element( 'sbs-reset' ).disabled && '' === page.reset().note, 'the reset then runs' );

	// The check found room; the start, which compares again, does not.
	page = await openSettledPage();
	await checkReset( page );
	page.answers.reset_start = () => ( { success: false, data: { message: RESET_REFUSAL, disk: { line: RESET_SHORT, refusal: RESET_REFUSAL } } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assert( RESET_REFUSAL === page.reset().note && page.reset().error, 'a start the server refuses for lack of space shows that refusal under the button' );
	assertSame( CHANGES.concat( FIRST_SYNC ), page.reset().lines, 'under what the reset would change' );
	assertSame( 'Reset anyway', page.reset().button ? page.reset().button.textContent : null, 'with the choice to reset anyway' );
	assertSame( null, page.notice(), 'and not in the notice bar' );
	before = page.requests.length;
	page.click( page.reset().button );
	assertSame( [ { op: 'reset_start', fingerprint: FINGERPRINT, skip_disk_check: '1' } ], page.since( before ), 'Reset anyway then posts the start with the choice to skip the comparison' );

	// Any other refusal of the start.
	page = await openSettledPage();
	await checkReset( page );
	page.answers.reset_start = () => ( { success: false, data: { message: 'What a reset would change is different now. Check again.' } } );
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { lines: [], note: 'What a reset would change is different now. Check again.', error: true, button: null }, page.reset(), 'a start refused for another reason leaves its message alone under the button' );
	assert( ! page.element( 'sbs-reset' ).disabled && 'none' === page.element( 'sbs-job' ).style.display, 'no job is shown' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 1 === page.confirms.length && 'reset_check' === page.since( before )[ 0 ].op, 'and the next press checks again, without asking' );

	section( 'Reset from the page: a check gets out of date' );

	// With free space comparisons kept 180 seconds, an answer stands 165.
	page = await openSettledPage();
	await checkReset( page );
	await page.advance( 164000 );
	assertSame( AGAIN, page.reset().note, 'a check stands as long as a free space comparison does' );
	page.confirmAnswer = false;
	page.click( 'sbs-reset' );
	assertSame( 1, page.confirms.length, 'and a press within that time still starts from it' );
	await page.advance( 2000 );
	assertSame( { lines: [], note: OUT_OF_DATE, error: false, button: null }, page.reset(), 'past that time the answer leaves the page, which says the check is out of date' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 1 === page.confirms.length && 'reset_check' === page.since( before ).map( ( posted ) => posted.op ).pop(), 'the next press checks again, without asking' );

	page = await openSettledPage( { diskTtl: 60 } );
	await checkReset( page );
	await page.advance( 46000 );
	assertSame( OUT_OF_DATE, page.reset().note, 'the time follows the one the page is served with for comparisons' );

	// A tab kept asleep: time passed and the timer that removes the answer did not fire.
	page = await openSettledPage();
	await checkReset( page );
	page.sleep( 166000 );
	assertSame( AGAIN, page.reset().note, 'in a tab that was asleep, an old answer can still be on the page' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 0 === page.confirms.length && 'reset_check' === page.since( before )[ 0 ].op, 'a press on it checks again and opens no confirmation' );

	page = await openSettledPage();
	await checkReset( page, checkAnswer( true ) );
	page.sleep( 166000 );
	before = page.requests.length;
	page.click( page.reset().button );
	assertSame( 0, page.confirms.length, 'Reset anyway on an answer that old opens no confirmation' );
	assertSame( [ { op: 'reset_check' } ], page.since( before ), 'and checks again in place of starting' );

	section( 'Reset from the page: a sync, and the sandbox flag, drop the check' );

	page = await openSettledPage();
	await checkReset( page );
	page.job               = jobState( 'running' );
	page.answers.start_job = () => ( { success: true, data: { job: page.job, remembered: { line: '' } } } );
	page.answers.job_tick  = () => ( { success: true, data: { job: page.job } } );
	page.click( 'sbs-start' );
	await page.settle();
	assertSame( 'start_job', page.ops().pop(), 'a sync is started from the form while a check of a reset is on the page' );
	assertSame( { lines: [], note: '', error: false, button: null }, page.reset(), 'the check leaves the page: the sync changes what it was made from' );
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'both buttons are off while the sync runs' );
	assertSame( false, page.click( 'sbs-reset' ), 'so Reset sandbox from live cannot be pressed' );
	page.job = jobState( 'done' );
	await page.advance( 2000 );
	assertSame( { text: 'Sync complete.', kind: 'notice notice-success', button: '' }, page.notice(), 'an ordinary sync that ends says so, with no sentence of a reset' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 1 === page.confirms.length && 'reset_check' === page.since( before )[ 0 ].op, 'after it, a press checks again: only the sync was confirmed, no reset' );

	page = await openSettledPage();
	await checkReset( page );
	page.answers.set_sandbox_flag = () => ( { success: true, data: { message: 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	assert( page.element( 'sbs-start' ).disabled && page.element( 'sbs-reset' ).disabled, 'on a site no longer flagged as a sandbox, both buttons are off' );
	assertSame( '', page.reset().note, 'and the check is dropped: it was made for the site as it was' );
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	assert( ! page.element( 'sbs-start' ).disabled && ! page.element( 'sbs-reset' ).disabled, 'flagged again, both are on' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assert( 0 === page.confirms.length && 'reset_check' === page.since( before )[ 0 ].op, 'and a press checks again' );

	// An answer that arrives for a check the page has dropped. The flag is
	// unticked and ticked again while the first check is on its way, and a
	// second check is asked. The first answer then comes in late.
	page = await openSettledPage();
	const waiting = [];
	page.answers.reset_check = () => new Promise( ( resolve ) => {
		waiting.push( resolve );
	} );
	page.click( 'sbs-reset' );
	page.answers.set_sandbox_flag = ( posted ) => ( { success: true, data: { message: '1' === posted.enabled ? 'Sandbox flag set.' : 'Sandbox flag removed: syncs into this site are blocked.' } } );
	page.change( 'sbs-sandbox-flag', false );
	await page.settle();
	page.change( 'sbs-sandbox-flag', true );
	await page.settle();
	page.click( 'sbs-reset' );
	assertSame( 2, waiting.length, 'a check is on its way, the flag is unticked and ticked again, and a second check is asked' );
	waiting[ 0 ]( checkAnswer( false, { lines: [ 'Reset: what the first check found' ], fingerprint: 'b'.repeat( 64 ) } ) );
	await page.settle();
	assertSame( { lines: [], note: 'Checking what a reset would change, and free space on the sandbox…' }, { lines: page.reset().lines, note: page.reset().note }, 'the answer to the first check is not shown: the page still waits for the second' );
	assertSame( [], page.errors, 'and it raises no error' );
	before = page.requests.length;
	page.click( 'sbs-reset' );
	assertSame( [], page.since( before ), 'a press then asks nothing more, and starts nothing on the first answer' );
	waiting[ 1 ]( checkAnswer( false ) );
	await page.settle();
	assertSame( CHANGES.concat( FIRST_SYNC, [ RESET_FITS ] ), page.reset().lines, 'the answer to the second check is the one shown' );
	page.job                 = jobState( 'running', { reset: true, reset_notices: [] } );
	page.answers.reset_start = () => ( { success: true, data: { job: page.job } } );
	page.answers.job_tick    = () => ( { success: true, data: { job: page.job } } );
	page.confirmAnswer       = true;
	before                   = page.requests.length;
	page.click( 'sbs-reset' );
	await page.settle();
	assertSame( { op: 'reset_start', fingerprint: FINGERPRINT }, page.since( before )[ 0 ], 'and the start carries the fingerprint of the second check' );

	section( 'Reset from the page: a page that cannot start one' );

	for ( const served of [ { confirm: { question: SENTENCES.question, notice: SENTENCES.notice, database: SENTENCES.database, safety_none: SENTENCES.safety_none } }, { confirm: null } ] ) {
		page   = await openSettledPage( served );
		before = page.requests.length;
		page.click( 'sbs-reset' );
		await page.settle();
		assertSame( [], page.since( before ), 'a page served without the sentences of a reset, right after an update, asks the server nothing (' + ( served.confirm ? 'older sentences' : 'no sentences' ) + ')' );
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
