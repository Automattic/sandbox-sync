<?php
/**
 * Disk space before a sync: what live reports, what the sandbox holds, and
 * the comparison, which asks for the least the files step's own checks can
 * ask for, mode by mode, and so never refuses a sync that would fit.
 *
 * The agreement cases run the real plan steps on a simulated disk
 * (tests/shim-disk-free-space.php). One byte below the need the comparison
 * names, both refuse. At that need the comparison does not refuse; where the
 * least is also what the job needs, the job passes there too, given
 * SS_WORKING_FILES more for its own manifest file. Where it is not (a file
 * changed without changing size, a full sync), the comparison is an estimate.
 */

use SandboxSync\Auth;
use SandboxSync\Client;
use SandboxSync\Disk_Space;
use SandboxSync\Files;
use SandboxSync\Job;
use SandboxSync\Source_Endpoints;
use SandboxSync\Sync_Runner;
use SandboxSync\Uploads_State;

const SS_MIB = 1048576;

// The job's own working files (the downloaded manifest, the plan) take a few
// bytes of the disk too; the margin is there for them. The job is run with
// this much on top of the need the comparison names.
const SS_WORKING_FILES = 65536;

$ss_disk_live = sys_get_temp_dir() . '/sandbox-sync-disk-live-' . getmypid();

/** Writes $bytes bytes at $path with a fixed mtime, creating its directories. */
function ss_disk_file( $path, $bytes, $fill = 'x' ) {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0755, true );
	}
	file_put_contents( $path, str_repeat( $fill, $bytes ) );
	touch( $path, 1700000000 );
}

/** Empty sandbox (WP_CONTENT_DIR) and live trees, connection and options. */
function ss_disk_reset() {
	ss_test_rmrf( WP_CONTENT_DIR );
	mkdir( WP_CONTENT_DIR, 0700, true );
	ss_test_rmrf( $GLOBALS['ss_disk_live'] );
	mkdir( $GLOBALS['ss_disk_live'], 0755, true );
	ss_test_reset_options();
	Auth::save_connection( 'https://live.example.com', 'test-bearer' );
	unset( $GLOBALS['ss_test_capacity'], $GLOBALS['ss_test_remote_post'], $GLOBALS['ss_test_remote_get'] );
	$GLOBALS['ss_disk_requests'] = array();
}

/** A fresh comparison: what a later request would see, without kept answers. */
function ss_disk_forget() {
	ss_test_reset_options();
	Auth::save_connection( 'https://live.example.com', 'test-bearer' );
}

// No pause before asking a busy live again, in tests.
add_filter(
	'sandbox_sync_sizes_busy_wait',
	function () {
		return 0;
	}
);

/**
 * Live answers `sizes` with Disk_Space::live_sizes() over the live tree, and
 * `files_manifest` with the hashed walk the job plans from. $state stands in
 * for live's uploads generations. Returns live's `sizes` answer, for tests
 * that put another answer in front of it.
 */
function ss_disk_live_answers( $state = null ) {
	$live                           = $GLOBALS['ss_disk_live'];
	$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( $live, $state ) {
		$body                          = json_decode( $args['body'], true );
		$GLOBALS['ss_disk_requests'][] = $body;
		$request                       = Disk_Space::clean_request( $body );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( Disk_Space::live_sizes( $request, microtime( true ) + 60, null, $live, $state ) ),
		);
	};
	$GLOBALS['ss_test_remote_get']  = function ( $url, $args ) use ( $live ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		if ( 'files_manifest' !== $query['sandbox_sync'] ) {
			return array(
				'response' => array( 'code' => 500 ),
				'body'     => '{"error":"unexpected"}',
			);
		}
		$handle = fopen( $args['filename'], 'wb' );
		$walk   = '' !== (string) ( $query['scope'] ?? '' )
			? Files::walk_upload_scope( $live . '/uploads', $query['scope'], true )
			: Files::walk( $live . '/' . $query['dir'], true );
		foreach ( $walk as $file ) {
			fwrite( $handle, wp_json_encode( $file ) . "\n" );
		}
		fclose( $handle );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '',
		);
	};
	return $GLOBALS['ss_test_remote_post'];
}

/** Runs the job's own plan step for $dir; returns its message or error code. */
function ss_disk_job_plan( $options, $dir ) {
	$options = array_merge(
		array(
			'db'                 => false,
			'incremental'        => true,
			'uploads_fast'       => true,
			'uploads_full_audit' => false,
			'uploads_adopt'      => false,
			'excluded_tables'    => array(),
			'schema_only_tables' => array(),
			'safety'             => array(),
			'plugins'            => null,
			'uploads_scope'      => null,
			'config_constants'   => array(),
		),
		$options
	);
	$job     = Job::create( $options, 1, false );
	foreach ( $options['dirs'] as $planned ) {
		$job['steps'][] = Job::make_step( 'dir_plan', "Plan files: {$planned}/", array( 'dir' => $planned ) );
	}
	// What live's plugins listing would say: these entries, no symlinks.
	$job['live_tops'] = array();
	foreach ( array( 'plugins', 'themes' ) as $listed ) {
		$job['live_tops'][ $listed ] = array(
			'real'  => array_values( array_diff( (array) @scandir( $GLOBALS['ss_disk_live'] . '/' . $listed ), array( '.', '..' ) ) ),
			'links' => array(),
		);
	}
	Job::save( $job );
	Job::acquire_slice_lock( $job['id'] );
	$index = null;
	foreach ( $job['steps'] as $position => $step ) {
		if ( 'dir_plan' === $step['type'] && $dir === $step['args']['dir'] ) {
			$index = $position;
		}
	}
	$plan = new ReflectionMethod( Sync_Runner::class, 'step_dir_plan' );
	if ( PHP_VERSION_ID < 80100 ) {
		$plan->setAccessible( true );
	}
	$result = $plan->invokeArgs( null, array( &$job, $index, $dir ) );
	Job::release_slice_lock();
	foreach ( (array) glob( WP_CONTENT_DIR . '/.sandbox-sync-{stage,bak,work}*', GLOB_BRACE ) as $leftover ) {
		ss_test_rmrf( $leftover );
	}
	delete_option( Job::OPT );
	return is_wp_error( $result ) ? $result->get_error_code() : 'ok';
}

ss_test_section( 'Disk space: uploads selection' );

ss_assert_same( true, Uploads_State::scope_selected( '2024/03', null ), 'no selection means every partition' );
ss_assert_same( true, Uploads_State::scope_selected( '2024/03', array( '2024' ) ), 'a year selects its months' );
ss_assert_same( false, Uploads_State::scope_selected( '2024/04', array( '2024/03' ) ), 'another month is not selected' );
ss_assert_same( false, Uploads_State::scope_selected( 'other', array( '2024' ) ), 'other needs its own entry' );
ss_assert_same( true, Uploads_State::valid_selection_entry( '2024/12' ), 'a month is a valid entry' );
ss_assert_same( true, Uploads_State::valid_selection_entry( 'other' ), 'other is a valid entry' );
ss_assert_same( false, Uploads_State::valid_selection_entry( "2024\n" ), 'a trailing newline is not a valid entry' );
ss_assert_same( false, Uploads_State::valid_selection_entry( '2024/99' ), 'month 99 is not a valid entry' );

ss_test_section( 'Disk space: counting a tree' );

ss_disk_reset();
$uploads = $ss_disk_live . '/uploads';
ss_disk_file( $uploads . '/2024/03/a.jpg', 100 );
ss_disk_file( $uploads . '/2024/04/b.jpg', 200 );
ss_disk_file( $uploads . '/custom/d.png', 800 );
ss_disk_file( $uploads . '/2025/loose.txt', 1600 );
ss_disk_file( $ss_disk_live . '/elsewhere/big.bin', 5000 );
symlink( $ss_disk_live . '/elsewhere', $uploads . '/2025/02' );
$far = microtime( true ) + 60;
ss_assert_same(
	array(
		'partitions' => array(
			'2024/03' => 100,
			'2024/04' => 200,
			'other'   => 2400,
		),
		'years'      => array( '2025' => 1600 ),
		'complete'   => true,
	),
	Disk_Space::measure_partitions( $uploads, array( '2024/03', '2024/04', 'other' ), $far ),
	'bytes per partition; symlinks skipped; other holds loose year files and non-dated folders, and says how much of it sits in which year'
);
$calls   = 0;
$stopped = Disk_Space::measure_partitions(
	$uploads,
	array( '2024/03', '2024/04', 'other' ),
	function () use ( &$calls ) {
		return ++$calls > 1 ? 'deadline' : '';
	}
);
ss_assert_same( false, $stopped['complete'], 'a count stopped part-way says so' );
ss_assert_same( 100, array_sum( $stopped['partitions'] ), 'a count stopped part-way keeps what it counted, a minimum' );

ss_disk_file( $ss_disk_live . '/plugins/akismet/akismet.php', 300 );
ss_disk_file( $ss_disk_live . '/plugins/akismet/inc/a.php', 700 );
ss_disk_file( $ss_disk_live . '/plugins/hello.php', 50 );
symlink( $ss_disk_live . '/elsewhere', $ss_disk_live . '/plugins/linked' );
ss_assert_same(
	array(
		'tops'     => array(
			'akismet'   => 1000,
			'hello.php' => 50,
		),
		'links'    => array( 'linked' ),
		'complete' => true,
	),
	Disk_Space::measure_tops( $ss_disk_live . '/plugins', $far ),
	'code is counted per top-level entry; a symlink is not counted, only named'
);

ss_test_section( 'Disk space: what live answers' );

ss_assert_same(
	array(
		'dirs'      => array( 'plugins', 'uploads' ),
		'uploads'   => array( '2024', 'other' ),
		'known'     => array( '2024/03' => 7 ),
		'source_id' => str_repeat( 'a', 64 ),
	),
	Disk_Space::clean_request(
		array(
			'dirs'      => array( 'plugins', 'uploads', 'plugins' ),
			'uploads'   => array( '2024', 'other' ),
			'known'     => array( '2024/03' => 7 ),
			'source_id' => str_repeat( 'a', 64 ),
		)
	),
	'a valid request is kept, duplicates dropped'
);
ss_assert( is_wp_error( Disk_Space::clean_request( array( 'dirs' => array( '../etc' ) ) ) ), 'an unknown directory is refused' );
ss_assert( is_wp_error( Disk_Space::clean_request( array( 'dirs' => array( 'uploads' ), 'uploads' => array( '../2024' ) ) ) ), 'an invalid uploads entry is refused' );
ss_assert( is_wp_error( Disk_Space::clean_request( array( 'dirs' => array( 'uploads' ), 'known' => array( '../x' => 1 ) ) ) ), 'an invalid known partition is refused' );
ss_assert( is_wp_error( Disk_Space::clean_request( 'nope' ) ), 'a body that is not an object is refused' );

$live_id = hash( 'sha256', untrailingslashit( home_url() ) );
$state   = array(
	'generations' => array(
		'2024/03' => 7,
		'2024/04' => 9,
		'other'   => 3,
	),
);
// Live always lists the current month, empty or not, as discover_scopes() does.
$now     = Uploads_State::current_scope();
$answer  = Disk_Space::live_sizes(
	array(
		'dirs'      => array( 'uploads' ),
		'uploads'   => null,
		'known'     => array(
			'2024/03' => 7,
			'2024/04' => 8,
		),
		'source_id' => $live_id,
	),
	$far,
	null,
	$ss_disk_live,
	$state
);
ss_assert_same( array( '2024/03' ), $answer['uploads']['unchanged'], 'a partition whose generation the sandbox already synced is not counted' );
$counted = $answer['uploads']['partitions'];
ksort( $counted );
ss_assert_same(
	array(
		'2024/04' => 200,
		$now      => 0,
		'other'   => 2400,
	),
	$counted,
	'changed and unknown partitions are counted'
);
ss_assert_same( $live_id, $answer['uploads']['source_id'], 'live says which site it is' );
$expected = array_merge( $state['generations'], array( $now => 0 ) );
ksort( $expected, SORT_STRING );
ss_assert_same( $expected, $answer['uploads']['generations'], 'live reports its generations, and 0 for a partition it never tracked' );
$other_source = Disk_Space::live_sizes(
	array(
		'dirs'      => array( 'uploads' ),
		'uploads'   => array( '2024' ),
		'known'     => array( '2024/03' => 7 ),
		'source_id' => str_repeat( 'b', 64 ),
	),
	$far,
	null,
	$ss_disk_live,
	$state
);
ss_assert_same( array(), $other_source['uploads']['unchanged'], 'generations synced from another site say nothing' );
ss_assert_same( array( '2024/03', '2024/04' ), array_keys( $other_source['uploads']['partitions'] ), 'only selected partitions are counted' );
$halted = Disk_Space::live_sizes(
	array(
		'dirs'      => array( 'plugins', 'uploads' ),
		'uploads'   => null,
		'known'     => array(),
		'source_id' => '',
	),
	$far,
	function () {
		return true;
	},
	$ss_disk_live,
	$state
);
ss_assert_same( true, $halted['cancelled'], 'an emergency stop on live ends the count' );

ss_test_section( 'Disk space: one count at a time on live, and the emergency stop' );

ss_assert_same( true, Source_Endpoints::begin_size_count(), 'a count starts when none runs' );
$second = Source_Endpoints::begin_size_count();
ss_assert( is_wp_error( $second ) && 'sizes_busy' === $second->get_error_code(), 'a second count is refused while one runs' );
ss_assert_same( false, Source_Endpoints::size_count_stopped(), 'a running count is not stopped' );
Source_Endpoints::emergency_stop();
ss_assert_same( true, Source_Endpoints::size_count_stopped(), 'the emergency stop reaches a running count' );
Source_Endpoints::end_size_count();
ss_assert_same( true, Source_Endpoints::begin_size_count(), 'a count starts again once the last one ended' );
Source_Endpoints::end_size_count();

ss_test_section( 'Disk space: which uploads partitions a sync touches' );

$selection = Disk_Space::selection(
	array(
		'dirs'        => array( 'uploads' ),
		'incremental' => true,
	)
);
$cursor    = array(
	'source_id'  => $live_id,
	'partitions' => array(
		'2024/03' => array(
			'source_generation' => 7,
			'local_generation'  => 2,
		),
		'2024/04' => array(
			'source_generation' => 7,
			'local_generation'  => 2,
		),
		'2024/05' => array(
			'source_generation' => 7,
			'local_generation'  => 2,
		),
	),
);
$local     = array(
	'scopes'      => array( '2024/03', '2024/04', '2024/05', 'other' ),
	'generations' => array(
		'2024/03' => 2,
		'2024/04' => 2,
		'2024/05' => 5,
		'other'   => 0,
	),
);
$live      = array(
	'source_id'   => $live_id,
	'generations' => array(
		'2024/03' => 7,
		'2024/04' => 8,
		'2024/05' => 7,
		'other'   => 1,
	),
	'partitions'  => array(),
	'unchanged'   => array(),
);
ss_assert_same(
	array(
		'all'     => array( '2024/03', '2024/04', '2024/05', 'other' ),
		'touched' => array( '2024/04', '2024/05', 'other' ),
	),
	Disk_Space::touched_partitions( $selection, $live, $local, $cursor ),
	'fast uploads: an unchanged committed partition is skipped; changed on live, changed here, or never synced is touched'
);
ss_assert_same(
	array(
		'source_id' => $live_id,
		'known'     => array(
			'2024/03' => 7,
			'2024/04' => 7,
		),
	),
	Disk_Space::known_generations( $selection, $local, $cursor ),
	'live is told the generations of partitions unchanged here, so it can skip them'
);
$audit = Disk_Space::selection(
	array(
		'dirs'               => array( 'uploads' ),
		'incremental'        => true,
		'uploads_full_audit' => true,
	)
);
ss_assert_same( 4, count( Disk_Space::touched_partitions( $audit, $live, $local, $cursor )['touched'] ), 'a rescan touches every partition' );
ss_assert_same( array(), Disk_Space::known_generations( $audit, $local, $cursor )['known'], 'a rescan asks live to count everything' );
$full = Disk_Space::selection(
	array(
		'dirs'        => array( 'uploads' ),
		'incremental' => false,
	)
);
ss_assert_same( 4, count( Disk_Space::touched_partitions( $full, $live, $local, $cursor )['touched'] ), 'a full sync touches every partition' );
ss_assert_same( array(), Disk_Space::known_generations( $full, $local, $cursor )['known'], 'a full sync asks live to count everything' );

ss_test_section( 'Disk space: the comparison, mode by mode' );

$margin  = Disk_Space::MARGIN;
$batches = Disk_Space::batch_headroom();
$assess  = function ( $in ) {
	return Disk_Space::assess(
		array_merge(
			array(
				'order'         => array(),
				'incremental'   => true,
				'uploads_fast'  => true,
				'code'          => array(),
				'uploads'       => null,
				'live_complete' => true,
				'free_content'  => 10 ** 12,
				'free_uploads'  => 10 ** 12,
				'same_volume'   => true,
			),
			$in
		)
	);
};
// A directory as the comparison sees it: live's entries, the sandbox's
// entries the job stages, whether the sandbox holds a symlink there.
$tree    = function ( $live, $local, $links = false ) {
	return array(
		'live'           => $live,
		'local'          => $local,
		'staged'         => array_keys( $local ),
		'links'          => $links,
		'local_complete' => true,
	);
};
$same    = function ( $tops ) use ( $tree ) {
	return $tree( $tops, $tops );
};
$code    = array(
	'plugins'    => $same( array( 'akismet' => 3000 ) ),
	'mu-plugins' => $same( array( 'loader.php' => 1000 ) ),
	'themes'     => $same( array( 'news' => 2000 ) ),
);
$order   = array( 'plugins', 'mu-plugins', 'themes' );
$result  = $assess(
	array(
		'order' => $order,
		'code'  => $code,
	)
);
ss_assert_same( 3000 + $margin, $result['need'], 'incremental, code unchanged: the largest directory and the margin, one stage at a time' );
ss_assert_same( $margin, $result['headroom'], 'the margin is the headroom of a code check' );

$changed            = $code;
$changed['plugins'] = $tree( array( 'akismet' => 5000 ), array( 'akismet' => 3000 ) );
ss_assert_same( 5000 + 2000 + $margin, $assess( array( 'order' => $order, 'code' => $changed ) )['need'], 'incremental, changed plugins: after the clone, the stage and twice what it fetches, and the margin' );
$kept_stage = $assess(
	array(
		'order' => array( 'plugins', 'themes' ),
		'code'  => array(
			'plugins' => $changed['plugins'],
			'themes'  => $same( array( 'news' => 9000 ) ),
		),
	)
);
ss_assert_same( 5000 + 9000 + $margin, $kept_stage['need'], 'a changed directory keeps its stage, so the next one counts on top of it' );
ss_assert_same( 2 * 4000 + $margin, $assess( array( 'order' => array( 'plugins' ), 'code' => array( 'plugins' => $tree( array( 'jetpack' => 4000 ), array() ) ) ) )['need'], 'a plugin the sandbox lacks is fetched whole' );

// Second review, case H: the job checks the clone, then, once the stage has
// lost what live no longer has, twice what it fetches. Not their sum.
$shrank = $assess(
	array(
		'order' => array( 'plugins' ),
		'code'  => array( 'plugins' => $tree( array( 'alpha' => 2000, 'beta' => 3000 ), array( 'alpha' => 8000 ) ) ),
	)
);
ss_assert_same( 8000 + $margin, $shrank['need'], 'incremental, one entry shrank and one is new: the larger of the two checks' );
$deleted = $assess(
	array(
		'order' => array( 'plugins', 'themes' ),
		'code'  => array(
			'plugins' => $tree( array( 'a' => 1000 ), array( 'a' => 1000, 'old' => 4000 ) ),
			'themes'  => $same( array( 'news' => 9000 ) ),
		),
	)
);
ss_assert_same( 1000 + 9000 + $margin, $deleted['need'], 'an entry live no longer has is removed, so that stage stays too' );
// Second review, case I: an entry the job sets aside is not cloned; live's
// copy of it is fetched whole.
$set_aside            = $tree( array( 'alpha' => 1000, 'devtool' => 1000 ), array( 'alpha' => 1000 ) );
ss_assert_same( 1000 + 2 * 1000 + $margin, $assess( array( 'order' => array( 'plugins' ), 'code' => array( 'plugins' => $set_aside ) ) )['need'], 'an entry set aside is not cloned; live\'s copy is fetched whole' );

$full_code = $assess(
	array(
		'order'       => $order,
		'incremental' => false,
		'code'        => $code,
	)
);
// plugins: 3000 cloned, then (stage at least empty) 2 x 3000 fetched;
// mu-plugins: 3000 kept + 2 x 1000; themes: 4000 kept + 2 x 2000.
ss_assert_same( 4000 + 2 * 2000 + $margin, $full_code['need'], 'full: every stage stays; each directory fetches twice its size' );
ss_assert_same( 3000 + 1000 + 2 * 6000 + $margin, $assess( array( 'order' => $order, 'incremental' => false, 'code' => array_merge( $code, array( 'themes' => $same( array( 'news' => 6000 ) ) ) ) ) )['need'], 'full: a later directory counts on top of the stages before it' );
// Second review, case J: a symlink makes the job clone themes/ in a full sync.
$linked = $tree( array( 'news' => 2000 ), array( 'news' => 10000 ), true );
ss_assert_same( 10000 + $margin, $assess( array( 'order' => array( 'themes' ), 'incremental' => false, 'code' => array( 'themes' => $linked ) ) )['need'], 'full: a directory holding a symlink is cloned first' );
ss_assert_same( 2 * 2000 + $margin, $assess( array( 'order' => array( 'themes' ), 'incremental' => false, 'code' => array( 'themes' => array_merge( $linked, array( 'links' => false ) ) ) ) )['need'], 'full: without a symlink, themes/ is not cloned' );

$uploads_in = array(
	'live'     => 50000,
	'local'    => 20000,
	'touched'  => 3,
	'selected' => 3,
);
$fast       = $assess(
	array(
		'order'   => array( 'uploads' ),
		'uploads' => $uploads_in,
	)
);
ss_assert_same( 30000, $fast['need'], 'fast uploads: what they grow by; the fast path keeps no margin of its own' );
ss_assert_same( 0, $fast['headroom'], 'fast uploads add no headroom' );
ss_assert_same( 0, $assess( array( 'order' => array( 'uploads' ), 'uploads' => array_merge( $uploads_in, array( 'local' => 90000 ) ) ) )['need'], 'fast uploads: growth is never below zero' );
$full_uploads = $assess(
	array(
		'order'       => array( 'uploads' ),
		'incremental' => false,
		'uploads'     => $uploads_in,
	)
);
ss_assert_same( 50000 + $batches + $margin, $full_uploads['need'], 'full uploads: every selected byte is fetched again, plus batches and margin' );
ss_assert_same( $batches + $margin, $full_uploads['headroom'], 'the uploads check keeps batches and margin' );
ss_assert_same( 30000 + $batches + $margin, $assess( array( 'order' => array( 'uploads' ), 'uploads_fast' => false, 'uploads' => $uploads_in ) )['need'], 'incremental without the fast path: what uploads grow by, plus batches and margin' );
$after_code = $assess(
	array(
		'order'   => array( 'plugins', 'uploads' ),
		'code'    => array( 'plugins' => $changed['plugins'] ),
		'uploads' => array_merge( $uploads_in, array( 'live' => 100 * SS_MIB, 'local' => 0 ) ),
	)
);
ss_assert_same( 5000 + 100 * SS_MIB, $after_code['need'], 'uploads count on top of a code stage that stays' );

ss_assert_same( 'fits', $assess( array( 'order' => $order, 'code' => $code, 'free_content' => 3000 + $margin ) )['status'], 'free space equal to the least need looks sufficient' );
ss_assert_same( 'short', $assess( array( 'order' => $order, 'code' => $code, 'free_content' => 2999 + $margin ) )['status'], 'one byte less is short' );
ss_assert_same( 'unknown', $assess( array( 'order' => $order, 'code' => $code, 'free_content' => null ) )['status'], 'unknown free space is not compared' );

ss_assert_same( 'unknown', $assess( array( 'order' => array( 'uploads' ), 'uploads' => $uploads_in, 'live_complete' => false ) )['status'], 'a count live cut short never fits' );
ss_assert_same( 'short', $assess( array( 'order' => array( 'uploads' ), 'uploads' => $uploads_in, 'live_complete' => false, 'free_content' => 100, 'free_uploads' => 100 ) )['status'], 'a count live cut short is short when even the minimum does not fit' );
ss_assert_same( 'unknown', $assess( array( 'order' => array( 'uploads' ), 'uploads' => array_merge( $uploads_in, array( 'local' => null ) ) ) )['status'], 'uploads the sandbox could not count leave no verdict' );
$local_partial                              = $code;
$local_partial['plugins']['local_complete'] = false;
ss_assert_same( 'unknown', $assess( array( 'order' => $order, 'code' => $local_partial ) )['status'], 'code the sandbox could not count leaves no verdict' );

$two = $assess(
	array(
		'order'        => array( 'plugins', 'uploads' ),
		'code'         => array( 'plugins' => $code['plugins'] ),
		'uploads'      => $uploads_in,
		'same_volume'  => false,
		'free_content' => 3000 + $margin,
		'free_uploads' => 30000,
	)
);
ss_assert_same( 'fits', $two['status'], 'two volumes: each holds its own part' );
ss_assert_same( 30000, $two['need_uploads'], 'two volumes: what uploads grow by goes to the uploads volume' );
ss_assert_same( 'short', $assess( array( 'order' => array( 'plugins', 'uploads' ), 'code' => array( 'plugins' => $code['plugins'] ), 'uploads' => $uploads_in, 'same_volume' => false, 'free_content' => 3000 + $margin, 'free_uploads' => 29999 ) )['status'], 'two volumes: a short uploads volume is short' );

ss_test_section( 'Disk space: agreement with the files step' );

/**
 * At $need the comparison does not refuse, and (when $exact) the job passes;
 * at $need - 1 both refuse.
 */
function ss_disk_agree( $label, $options, $dir, $need, $exact ) {
	$GLOBALS['ss_test_capacity'] = $need;
	ss_disk_forget();
	$checked = Disk_Space::check( $options );
	ss_assert_same( 'fits', $checked['status'], "{$label}: the comparison does not refuse at its need" );
	ss_assert_same( $need, $checked['need'], "{$label}: the need" );
	if ( $exact ) {
		$GLOBALS['ss_test_capacity'] = $need + SS_WORKING_FILES;
		ss_assert_same( 'ok', ss_disk_job_plan( $options, $dir ), "{$label}: the job passes there, with its working files" );
	}
	$GLOBALS['ss_test_capacity'] = $need - 1;
	ss_disk_forget();
	ss_assert_same( 'short', Disk_Space::check( $options )['status'], "{$label}: one byte less is short" );
	ss_assert_same( 'disk_space', ss_disk_job_plan( $options, $dir ), "{$label}: and the job refuses one byte less too" );
}

$incremental = array(
	'dirs'        => array( 'plugins' ),
	'incremental' => true,
);
$full        = array(
	'dirs'        => array( 'plugins' ),
	'incremental' => false,
);

// Review probe A: code already up to date, incremental. The job clones each
// directory, finds nothing to do and deletes the stage before the next one.
ss_disk_reset();
foreach ( array( WP_CONTENT_DIR, $ss_disk_live ) as $root ) {
	ss_disk_file( $root . '/plugins/akismet/akismet.bin', 3 * SS_MIB );
	ss_disk_file( $root . '/mu-plugins/loader.bin', 1 * SS_MIB );
	ss_disk_file( $root . '/themes/news/style.bin', 2 * SS_MIB );
}
ss_disk_live_answers();
$code_options = array(
	'dirs'        => array( 'plugins', 'mu-plugins', 'themes' ),
	'incremental' => true,
);
ss_disk_agree( 'probe A, unchanged code', $code_options, 'plugins', 3 * SS_MIB + $margin, true );
$GLOBALS['ss_test_capacity'] = 3 * SS_MIB + $margin + SS_WORKING_FILES;
ss_assert_same( array( 'ok', 'ok' ), array( ss_disk_job_plan( $code_options, 'mu-plugins' ), ss_disk_job_plan( $code_options, 'themes' ) ), 'probe A: the other directories pass there too' );

// Plugins grew on live: the clone, then the stage and twice what it fetches.
ss_disk_reset();
foreach ( array( WP_CONTENT_DIR, $ss_disk_live ) as $root ) {
	ss_disk_file( $root . '/plugins/akismet/akismet.bin', 3 * SS_MIB );
}
ss_disk_file( $ss_disk_live . '/plugins/akismet/new.bin', 2 * SS_MIB );
ss_disk_live_answers();
ss_disk_agree( 'changed plugins', $incremental, 'plugins', 3 * SS_MIB + 4 * SS_MIB + $margin, true );

// Second review, case H: one plugin shrank on live, another is new.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/keep.bin', 2 * SS_MIB );
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/old.bin', 6 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/alpha/keep.bin', 2 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/beta/new.bin', 3 * SS_MIB );
ss_disk_live_answers();
ss_disk_agree( 'case H, a plugin shrank and one is new', $incremental, 'plugins', 8 * SS_MIB + $margin, true );

// Second review, case I: a plugin installed by hand on the sandbox, not in
// the synced record, that live now delivers smaller. The job sets it aside.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/a.bin', 1 * SS_MIB );
ss_disk_file( WP_CONTENT_DIR . '/plugins/devtool/checkout.bin', 10 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/alpha/a.bin', 1 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/devtool/release.bin', 1 * SS_MIB );
ss_disk_live_answers();
$set_aside_need = 3 * SS_MIB + $margin;
$GLOBALS['ss_test_capacity'] = $set_aside_need;
update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( 'alpha' ) );
ss_assert_same( 'fits', Disk_Space::check( $incremental )['status'], 'case I: a plugin set aside is not counted as clone' );
ss_assert_same( $set_aside_need, Disk_Space::check( $incremental )['need'], 'case I: the need' );
$GLOBALS['ss_test_capacity'] = $set_aside_need + SS_WORKING_FILES;
ss_assert_same( 'ok', ss_disk_job_plan( $incremental, 'plugins' ), 'case I: the job passes there' );

// Full sync of plugins: the clone, then every file fetched again. What the
// stage keeps between the two checks is not known; the least is nothing.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/keep.bin', 2 * SS_MIB );
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/old.bin', 6 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/alpha/keep.bin', 2 * SS_MIB );
ss_disk_live_answers();
ss_disk_agree( 'case H2, full plugins', $full, 'plugins', 8 * SS_MIB + $margin, true );

// Second review, case J: full sync of themes/ holding a symlinked theme. The
// job clones the directory first.
ss_disk_reset();
// The sandbox's copy holds a file live's no longer has, so the stage loses
// it before the fetch check and the clone check is the one that binds.
ss_disk_file( WP_CONTENT_DIR . '/themes/news/old-build.bin', 10 * SS_MIB );
ss_disk_file( $ss_disk_live . '/themes/news/style.bin', 2 * SS_MIB );
mkdir( WP_CONTENT_DIR . '/elsewhere/dev-theme', 0755, true );
symlink( WP_CONTENT_DIR . '/elsewhere/dev-theme', WP_CONTENT_DIR . '/themes/dev-theme' );
ss_disk_live_answers();
ss_disk_agree(
	'case J, full themes with a symlink',
	array(
		'dirs'        => array( 'themes' ),
		'incremental' => false,
	),
	'themes',
	10 * SS_MIB + $margin,
	true
);

// Second review, case G: a plugin changed without changing size. The least
// the job can fetch is nothing, so the comparison passes, as an estimate.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/plugins/akismet/akismet.bin', 4 * SS_MIB, 'x' );
ss_disk_file( $ss_disk_live . '/plugins/akismet/akismet.bin', 4 * SS_MIB, 'y' );
ss_disk_live_answers();
$GLOBALS['ss_test_capacity'] = 70 * SS_MIB;
$estimate                    = Disk_Space::check( $incremental );
ss_assert_same( 'fits', $estimate['status'], 'case G: the least need fits' );
$estimate_lines = implode( ' ', Disk_Space::lines( $estimate ) );
ss_assert( false === strpos( $estimate_lines, 'Enough space' ), 'case G: never says enough space' );
ss_assert( false !== strpos( $estimate_lines, 'Free space looks sufficient for this selection (estimate: about ' ), 'case G: says it is an estimate' );
ss_assert( false !== strpos( $estimate_lines, 'The sync checks again as it copies.' ), 'case G: says the sync checks again' );
ss_assert_same( 'disk_space', ss_disk_job_plan( $incremental, 'plugins' ), 'case G: the job, which fetches the changed file, refuses: why it is an estimate' );

// Review probe C: full sync, the sandbox already holds most uploads. Every
// selected upload is fetched again.
ss_disk_reset();
ss_disk_file( $ss_disk_live . '/uploads/2024/03/a.bin', 10 * SS_MIB );
ss_disk_file( $ss_disk_live . '/uploads/2024/03/b.bin', 2 * SS_MIB );
ss_disk_file( WP_CONTENT_DIR . '/uploads/2024/03/a.bin', 10 * SS_MIB );
ss_disk_live_answers();
$full_uploads_options = array(
	'dirs'        => array( 'uploads' ),
	'incremental' => false,
);
ss_disk_agree( 'probe C, full uploads', $full_uploads_options, 'uploads', 12 * SS_MIB + $batches + $margin, true );

// Second review, finding 8: outside the fast path a file directly in a year
// folder goes with that year, as the job selects it, not with "other".
ss_disk_reset();
ss_disk_file( $ss_disk_live . '/uploads/2025/01/a.bin', 1 * SS_MIB );
ss_disk_file( $ss_disk_live . '/uploads/2025/loose.bin', 8 * SS_MIB );
ss_disk_file( $ss_disk_live . '/uploads/custom/c.bin', 2 * SS_MIB );
ss_disk_live_answers();
foreach ( array(
	'2025'  => 9,
	'other' => 2,
) as $entry => $mib ) {
	// A numeric array key comes back as an int: the selection holds strings.
	$loose = array_merge( $full_uploads_options, array( 'uploads_scope' => array( (string) $entry ) ) );
	ss_disk_agree( "full uploads, selection {$entry}", $loose, 'uploads', $mib * SS_MIB + $batches + $margin, true );
}

ss_test_section( 'Disk space: uploads the fast path will not touch' );

// Review probe B: a committed partition whose generations did not change,
// while live holds 8 MiB more written outside WordPress. The sync copies
// nothing, so nothing is needed, and live is not even asked to count it.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/uploads/2024/03/a.bin', 1 * SS_MIB );
ss_disk_file( $ss_disk_live . '/uploads/2024/03/a.bin', 1 * SS_MIB );
ss_disk_file( $ss_disk_live . '/uploads/2024/03/outside-wordpress.bin', 8 * SS_MIB );
$local_state = Uploads_State::snapshot();
$committed   = array();
foreach ( $local_state['scopes'] as $scope ) {
	$committed[ $scope ] = array(
		'source_generation' => 7,
		'local_generation'  => (int) $local_state['generations'][ $scope ],
	);
}
Uploads_State::commit_partitions( $live_id, $committed );
ss_disk_live_answers( array( 'generations' => array_fill_keys( $local_state['scopes'], 7 ) ) );
$GLOBALS['ss_test_capacity'] = 1;
$probe_b                     = Disk_Space::check(
	array(
		'dirs'        => array( 'uploads' ),
		'incremental' => true,
	)
);
ss_assert_same( 'fits', $probe_b['status'], 'probe B: unchanged committed partitions need no space' );
ss_assert_same( 0, $probe_b['need'], 'probe B: nothing is needed' );
ss_assert_same( array_fill_keys( $local_state['scopes'], 7 ), $GLOBALS['ss_disk_requests'][0]['known'], 'probe B: live is told which partitions are unchanged here' );
ss_assert( 0 === strpos( implode( ' ', Disk_Space::lines( $probe_b ) ), 'Live selection' ), 'probe B: the figures still say what was counted' );

ss_test_section( 'Disk space: a count live cut short' );

// Review probe D.
ss_disk_reset();
$GLOBALS['ss_test_remote_post'] = function () use ( $live_id ) {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'dirs'    => array(),
				'uploads' => array(
					'source_id'   => $live_id,
					'generations' => array( '2024/03' => 1 ),
					'partitions'  => array( '2024/03' => 5 * SS_MIB ),
					'unchanged'   => array(),
					'complete'    => false,
				),
			)
		),
	);
};
$GLOBALS['ss_test_capacity']    = 6 * SS_MIB;
$cut                            = Disk_Space::check( array( 'dirs' => array( 'uploads' ), 'incremental' => true ) );
ss_assert_same( 'unknown', $cut['status'], 'probe D: a minimum that fits is no verdict' );
$cut_lines = implode( ' ', Disk_Space::lines( $cut ) );
ss_assert( false === strpos( $cut_lines, 'Enough space' ), 'probe D: never says enough space' );
ss_assert( false !== strpos( $cut_lines, 'at least' ), 'probe D: says what was counted is a minimum' );
ss_assert( false !== strpos( $cut_lines, 'incomplete' ), 'probe D: says the check is incomplete' );
$GLOBALS['ss_test_capacity'] = 4 * SS_MIB;
ss_test_reset_options();
Auth::save_connection( 'https://live.example.com', 'test-bearer' );
ss_assert_same( 'short', Disk_Space::check( array( 'dirs' => array( 'uploads' ), 'incremental' => true ) )['status'], 'probe D: a minimum that does not fit refuses' );

ss_test_section( 'Disk space: older live, cache, retries' );

ss_disk_reset();
$posts                          = 0;
$GLOBALS['ss_test_remote_post'] = function () use ( &$posts ) {
	++$posts;
	return array(
		'response' => array( 'code' => 400 ),
		'body'     => wp_json_encode( array( 'error' => 'Unknown action.' ) ),
	);
};
$old_live = Disk_Space::check( array( 'dirs' => array( 'plugins', 'uploads' ) ) );
ss_assert_same( 'unknown', $old_live['status'], 'an older live that does not know the request: size unknown' );
ss_assert_same( 'old', $old_live['reason'], 'the reason is an older live release' );
Disk_Space::check( array( 'dirs' => array( 'plugins', 'uploads' ) ) );
ss_assert_same( 2, $posts, 'a failed answer is not kept: the next check asks again' );

ss_disk_reset();
ss_disk_file( $ss_disk_live . '/uploads/2024/03/a.jpg', 100 );
ss_disk_live_answers( array( 'generations' => array( '2024/03' => 1 ) ) );
$uploads_only = array(
	'dirs'        => array( 'uploads' ),
	'incremental' => true,
);
Disk_Space::check( $uploads_only );
Disk_Space::check( $uploads_only );
ss_assert_same( 1, count( $GLOBALS['ss_disk_requests'] ), 'the same selection within minutes is not counted again' );
Disk_Space::check( array_merge( $uploads_only, array( 'uploads_scope' => array( '2024' ) ) ) );
ss_assert_same( 2, count( $GLOBALS['ss_disk_requests'] ), 'another selection is counted' );
update_option(
	Sync_Runner::OPT_LAST_REPORT,
	array(
		'job_id'      => 'abcdefabcdef',
		'finished_at' => time(),
	)
);
Disk_Space::check( $uploads_only );
ss_assert_same( 3, count( $GLOBALS['ss_disk_requests'] ), 'a sync that ended since is a reason to count again' );

// Second review, case M: only live's answer is kept. Space freed on the
// sandbox counts at the next comparison.
ss_disk_reset();
ss_disk_file( WP_CONTENT_DIR . '/plugins/alpha/a.bin', 1 * SS_MIB );
ss_disk_file( WP_CONTENT_DIR . '/plugins/extra/big.bin', 20 * SS_MIB );
ss_disk_file( $ss_disk_live . '/plugins/alpha/a.bin', 1 * SS_MIB );
ss_disk_live_answers();
$GLOBALS['ss_test_capacity'] = 10 * SS_MIB + $margin;
ss_assert_same( 'short', Disk_Space::check( $incremental )['status'], 'case M: the clone of 21 MiB does not fit' );
ss_test_rmrf( WP_CONTENT_DIR . '/plugins/extra' );
$freed = Disk_Space::check( $incremental );
ss_assert_same( 'fits', $freed['status'], 'case M: after the sandbox freed space, the next comparison sees it' );
ss_assert_same( 1 * SS_MIB + $margin, $freed['need'], 'case M: the need follows what the sandbox holds now' );
ss_assert_same( 1, count( $GLOBALS['ss_disk_requests'] ), 'case M: live was asked once' );

// Second review, finding 6: one count at a time on live.
ss_disk_reset();
ss_disk_file( $ss_disk_live . '/plugins/alpha/a.bin', 1000 );
$answers = array(
	array( 429, array( 'error' => 'Live is already counting a selection. Try again in a moment.', 'code' => 'sizes_busy' ) ),
	null,
);
$live_answer                    = ss_disk_live_answers();
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$answers, $live_answer ) {
	$next = array_shift( $answers );
	if ( null === $next ) {
		return $live_answer( $url, $args );
	}
	$GLOBALS['ss_disk_requests'][] = json_decode( $args['body'], true );
	return array(
		'response' => array( 'code' => $next[0] ),
		'body'     => wp_json_encode( $next[1] ),
	);
};
$retried = Disk_Space::check( $incremental );
ss_assert_same( 2, count( $GLOBALS['ss_disk_requests'] ), 'live busy counting: asked once more' );
ss_assert_same( 'fits', $retried['status'], 'live busy counting: the second answer counts' );
foreach ( array(
	'busy twice'       => array( array( array( 429, array( 'error' => 'busy', 'code' => 'sizes_busy' ) ), array( 429, array( 'error' => 'busy', 'code' => 'sizes_busy' ) ) ), 2, 'busy', 'live is busy counting another selection' ),
	'bearer rate limit' => array( array( array( 429, array( 'error' => 'Too many failed attempts.' ) ) ), 1, 'error', 'Too many failed attempts' ),
	'emergency stop'   => array( array( array( 409, array( 'error' => 'The size count was stopped on live (emergency stop).', 'code' => 'sizes_stopped' ) ) ), 1, 'stopped', 'live stopped counting (emergency stop on live)' ),
) as $label => $case ) {
	ss_disk_forget();
	$GLOBALS['ss_disk_requests'] = array();
	$answers                     = $case[0];
	$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$answers ) {
		$next                          = array_shift( $answers );
		$GLOBALS['ss_disk_requests'][] = json_decode( $args['body'], true );
		return array(
			'response' => array( 'code' => null === $next ? 500 : $next[0] ),
			'body'     => wp_json_encode( null === $next ? array( 'error' => 'unexpected' ) : $next[1] ),
		);
	};
	$said_back = Disk_Space::check( $incremental );
	ss_assert_same( $case[1], count( $GLOBALS['ss_disk_requests'] ), "{$label}: requests" );
	ss_assert_same( 'unknown', $said_back['status'], "{$label}: size unknown, nothing refused" );
	ss_assert_same( $case[2], $said_back['reason'], "{$label}: the reason" );
	ss_assert( false !== strpos( implode( ' ', Disk_Space::lines( $said_back ) ), $case[3] ), "{$label}: what the line says" );
}

foreach ( array(
	'attempts 1' => array( array( 'attempts' => 1 ), 1 ),
	'default'    => array( array(), 3 ),
) as $label => $case ) {
	$calls                          = 0;
	$GLOBALS['ss_test_remote_post'] = function () use ( &$calls ) {
		++$calls;
		return array(
			'response' => array( 'code' => 503 ),
			'body'     => '{"error":"busy"}',
		);
	};
	Client::post_json( 'sizes', array( 'dirs' => array( 'uploads' ) ), array(), $case[0] );
	ss_assert_same( $case[1], $calls, "a retryable error is sent {$case[1]} time(s) with {$label}" );
}

ss_test_section( 'Disk space: refused at the start too' );

ss_disk_reset();
ss_disk_file( $ss_disk_live . '/uploads/2024/03/a.jpg', 5 * SS_MIB );
ss_disk_live_answers( array( 'generations' => array( '2024/03' => 1 ) ) );
update_option( Auth::OPT_IS_SANDBOX, 1 );
$GLOBALS['ss_test_capacity'] = SS_MIB;
$refused                     = Sync_Runner::disk_refusal( $uploads_only );
ss_assert( is_wp_error( $refused ) && 'disk_space_short' === $refused->get_error_code(), 'a selection that does not fit is refused at the start' );
ss_assert_same( 1, count( $GLOBALS['ss_disk_requests'] ), 'the start counts once' );
Sync_Runner::disk_refusal( $uploads_only );
ss_assert_same( 1, count( $GLOBALS['ss_disk_requests'] ), 'a start right after a check uses its count' );
ss_assert_same( null, Sync_Runner::disk_refusal( array_merge( $uploads_only, array( 'skip_disk_check' => true ) ) ), 'starting anyway skips the check' );
$started = Sync_Runner::start_job( $uploads_only, false, 1 );
ss_assert( is_wp_error( $started ) && 'disk_space_short' === $started->get_error_code(), 'start_job refuses a selection that does not fit' );
ss_assert( ! is_array( Job::get() ), 'and creates no job' );

// Second review, finding 7: a running sync is said first, without counting.
ss_disk_forget();
update_option( Auth::OPT_IS_SANDBOX, 1 );
$GLOBALS['ss_disk_requests'] = array();
$running                     = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
Job::save( $running );
$second = Sync_Runner::start_job( $uploads_only, false, 1 );
ss_assert( is_wp_error( $second ) && 'job_running' === $second->get_error_code(), 'a start while a sync runs says so' );
ss_assert_same( 0, count( $GLOBALS['ss_disk_requests'] ), 'and does not ask live to count' );
delete_option( Job::OPT );

ss_test_section( 'Disk space: what is said' );

$said = array(
	'status'        => 'short',
	'reason'        => '',
	'error'         => '',
	'live_code'     => 1000,
	'live_uploads'  => 50000,
	'local_uploads' => 20000,
	'touched'       => 2,
	'selected'      => 5,
	'live_complete' => true,
	'incomplete'    => false,
	'free_content'  => 5000,
	'free_uploads'  => 5000,
	'same_volume'   => true,
	'simulated'     => false,
	'need'          => 99000,
	'headroom'      => $margin,
	'need_uploads'  => null,
);
$lines = Disk_Space::lines( $said );
ss_assert_same( 'Live selection: about ' . size_format( 51000, 1 ) . ' (code ' . size_format( 1000, 1 ) . ', uploads ' . size_format( 50000, 1 ) . ').', $lines[0], 'the live selection comes first, split into code and uploads' );
ss_assert( (bool) preg_grep( '/not counted: 3 of 5 selected uploads months/', $lines ), 'uploads the sync will not touch are said to be left out' );
ss_assert( in_array( 'Already on the sandbox in those uploads: about ' . size_format( 20000, 1 ) . '.', $lines, true ), 'what the sandbox already holds is said' );
ss_assert( in_array( 'Free on sandbox: ' . size_format( 5000, 1 ) . '.', $lines, true ), 'free space is said' );
ss_assert( in_array( 'Needed: at least ' . size_format( 99000, 1 ) . ', including ' . size_format( $margin, 1 ) . ' kept free for working files. Not enough space.', $lines, true ), 'the verdict names the need and its headroom' );
ss_assert( 0 === strpos( Disk_Space::refusal( $said, 'admin' ), 'Sync not started: ' ), 'the admin refusal says the sync did not start' );
ss_assert( false === strpos( Disk_Space::refusal( $said, 'admin' ), 'wp sandbox-sync' ), 'the admin refusal hands out no command' );
ss_assert( false !== strpos( Disk_Space::refusal( $said, 'cli' ), '--skip-disk-check' ), 'the command-line refusal names the override' );
ss_assert( 0 === strpos( Disk_Space::refusal( $said, 'dry-run' ), 'A run with this selection would be refused: ' ), 'a dry run says what a run would do' );
ss_assert( in_array( 'Free space looks sufficient for this selection (estimate: no new space needed, ' . size_format( 5000, 1 ) . ' free). The sync checks again as it copies.', Disk_Space::lines( array_merge( $said, array( 'status' => 'fits', 'need' => 0, 'headroom' => 0 ) ) ), true ), 'nothing to add is said plainly, as an estimate' );
ss_assert( in_array( 'Free space looks sufficient for this selection (estimate: about ' . size_format( 4000, 1 ) . ' needed, ' . size_format( 5000, 1 ) . ' free). The sync checks again as it copies.', Disk_Space::lines( array_merge( $said, array( 'status' => 'fits', 'need' => 4000 ) ) ), true ), 'a positive result is an estimate' );
foreach ( array( 'short', 'fits', 'unknown' ) as $status ) {
	ss_assert( ! preg_grep( '/Enough space/', Disk_Space::lines( array_merge( $said, array( 'status' => $status ) ) ) ), "never \"Enough space\" ({$status})" );
}
ss_assert( (bool) preg_grep( '/SANDBOX_SYNC_TEST_FREE_SPACE/', Disk_Space::lines( array_merge( $said, array( 'simulated' => true ) ) ) ), 'simulated free space says where it comes from' );

// The page says one short sentence; the command line keeps every line above.
ss_assert_same( 'Free space looks sufficient for the selected files (about ' . size_format( 4000, 1 ) . ' needed, ' . size_format( 5000, 1 ) . ' free).', Disk_Space::page_line( array_merge( $said, array( 'status' => 'fits', 'need' => 4000 ) ) ), 'page: a fit is one sentence, still an estimate' );
ss_assert_same( 'Free space looks sufficient for the selected files (no new space needed, ' . size_format( 5000, 1 ) . ' free).', Disk_Space::page_line( array_merge( $said, array( 'status' => 'fits', 'need' => 0, 'headroom' => 0 ) ) ), 'page: nothing to add' );
ss_assert_same( 'Not enough free space for the selected files (at least ' . size_format( 99000, 1 ) . ' needed, ' . size_format( 5000, 1 ) . ' free).', Disk_Space::page_line( $said ), 'page: a shortfall names need and free space only' );
ss_assert_same( 'Free space not compared: the check did not finish.', Disk_Space::page_line( array_merge( $said, array( 'status' => 'unknown', 'incomplete' => true ) ) ), 'page: an incomplete check' );
ss_assert_same( 'The selected files need at least ' . size_format( 99000, 1 ) . '. Free space on this sandbox is unknown, so it is not compared.', Disk_Space::page_line( array_merge( $said, array( 'status' => 'unknown', 'free_content' => null ) ) ), 'page: free space unknown, the need is still said' );

// WP Cloud gives each site a disk quota that PHP cannot see: disk_free_space()
// reads the shared volume (terabytes). Free space is not compared there.
ss_assert_same( 'The selected files need at least ' . size_format( 99000, 1 ) . ' of free space.', Disk_Space::page_line( array_merge( $said, array( 'status' => 'unknown', 'free_content' => null, 'quota_hidden' => true ) ) ), 'page: on WP Cloud the need is said, without a comparison' );
ss_assert( in_array( 'Free on sandbox: unknown.', Disk_Space::lines( array_merge( $said, array( 'status' => 'unknown', 'free_content' => null, 'quota_hidden' => true ) ) ), true ), 'command line: free space is unknown on WP Cloud' );
$GLOBALS['ss_test_filters']['sandbox_sync_disk_quota_hidden'] = function () {
	return true;
};
ss_assert_same( null, Disk_Space::free_bytes( sys_get_temp_dir() ), 'on WP Cloud free space is unknown, whatever the volume reports' );
ss_assert( false === strpos( Disk_Space::page_hint(), 'Free on sandbox' ), 'and gives no figure' );
unset( $GLOBALS['ss_test_filters']['sandbox_sync_disk_quota_hidden'] );
ss_assert( is_int( Disk_Space::free_bytes( sys_get_temp_dir() ) ), 'elsewhere the volume\'s free space is read' );
ss_assert_same( 'Free space not compared: live did not report the size of the selected files.', Disk_Space::page_line( array_merge( $said, array( 'status' => 'unknown', 'live_code' => null, 'live_uploads' => null, 'reason' => 'error', 'error' => 'timeout' ) ) ), 'page: live sent no size' );
ss_assert_same( '', Disk_Space::page_line( array( 'status' => 'none' ) ), 'page: nothing selected, no sentence' );
ss_assert( (bool) preg_match( '/SANDBOX_SYNC_TEST_FREE_SPACE/', Disk_Space::page_line( array_merge( $said, array( 'status' => 'fits', 'simulated' => true ) ) ) ), 'page: simulated free space still says so' );

ss_assert_same( 1048576, Disk_Space::simulated_free( 1048576 ), 'the test constant: a positive number of bytes' );
ss_assert_same( 1048576, Disk_Space::simulated_free( '1048576' ), 'the test constant: a numeric string' );
foreach ( array( false, 0, '', '10GB', -5, null, true ) as $off ) {
	ss_assert_same( null, Disk_Space::simulated_free( $off ), 'the test constant is off when set to ' . var_export( $off, true ) );
}

ss_test_section( 'Disk space: a sync that runs out of room says so' );
$write_failed = new WP_Error( 'tar_write', 'Cannot write file wp-content/uploads/2024/05/a.jpg.' );
$full         = Disk_Space::recognise_full( $write_failed, 'fwrite(): Write of 8192 bytes failed with errno=122 Disk quota exceeded' );
ss_assert_same( 'disk_full', $full->get_error_code(), 'a write that failed on a full quota is a full disk' );
ss_assert_same( 'The sandbox ran out of disk space (Disk quota exceeded). Cannot write file wp-content/uploads/2024/05/a.jpg.', $full->get_error_message(), 'the message says why, then what failed' );
ss_assert_same( 'disk_full', Disk_Space::recognise_full( $write_failed, 'file_put_contents(): Only 0 of 4096 bytes written, possibly out of free disk space' )->get_error_code(), 'a short file_put_contents() counts' );
ss_assert_same( 'disk_full', Disk_Space::recognise_full( new WP_Error( 'mkdir', 'mkdir(): No space left on device' ) )->get_error_code(), 'the reason in the error itself counts' );
ss_assert_same( 'database_full', Disk_Space::recognise_full( new WP_Error( 'db_import', "Import failed: The table 'ssx_wp_posts' is full" ) )->get_error_code(), 'a full table is the database running out of room' );
ss_assert_same( 'database_full', Disk_Space::recognise_full( new WP_Error( 'db_import', 'Got error 28 "No space left on device" from storage engine InnoDB' ) )->get_error_code(), 'the storage engine\'s error 28 is the database, not the files' );
ss_assert_same( 'tar_write', Disk_Space::recognise_full( $write_failed, 'unlink(x): No such file or directory' )->get_error_code(), 'another warning leaves the error as it is' );
ss_assert_same( 'tar_write', Disk_Space::recognise_full( $write_failed, null )->get_error_code(), 'no warning leaves the error as it is' );
$checked = new WP_Error( 'disk_space', 'uploads/ needs approximately 10.0 MB of free transfer capacity; only 1.0 MB is available.' );
ss_assert_same( $checked, Disk_Space::recognise_full( $checked, 'fwrite(): No space left on device' ), 'the job\'s own free space check keeps its message' );
ss_assert_same( 'capacity', \SandboxSync\Error_Info::category( 'disk_full' ), 'a full disk is a capacity error' );
ss_assert( false !== strpos( \SandboxSync\Error_Info::from_wp_error( $full )['remediation'], 'untick uploads periods' ), 'and its next step names the options' );
ss_assert( false !== strpos( \SandboxSync\Error_Info::from_wp_error( $checked )['remediation'], 'larger disk quota' ), 'as does the job\'s own check' );

// The warning is caught as it is raised, silenced or not, and still reaches
// the handler that was in place before.
$ss_seen = array();
set_error_handler(
	function ( $number, $text ) use ( &$ss_seen ) {
		$ss_seen[] = $text;
		return true;
	}
);
Disk_Space::watch_writes();
@trigger_error( 'fwrite(): Write of 8192 bytes failed with errno=28 No space left on device', E_USER_WARNING );
@trigger_error( 'unlink(/tmp/x): No such file or directory', E_USER_WARNING );
ss_assert_same( 'fwrite(): Write of 8192 bytes failed with errno=28 No space left on device', Disk_Space::stop_watching(), 'the first full-disk warning of the step is kept, not the last warning' );
ss_assert_same( 2, count( $ss_seen ), 'every warning still reaches the earlier handler' );
@trigger_error( 'after: Disk quota exceeded', E_USER_WARNING );
ss_assert_same( 3, count( $ss_seen ), 'stop_watching() puts the earlier handler back' );
restore_error_handler();
Disk_Space::watch_writes();
ss_assert_same( null, Disk_Space::stop_watching(), 'a step without such a warning reports none' );

ss_disk_reset();
unset( $GLOBALS['ss_test_capacity'], $GLOBALS['ss_test_remote_post'], $GLOBALS['ss_test_remote_get'] );
ss_test_rmrf( $ss_disk_live );
