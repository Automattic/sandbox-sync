<?php
/**
 * Disk space before a sync: what live reports, what the sandbox already
 * holds, and the comparison with free space, headroom included.
 */

use SandboxSync\Auth;
use SandboxSync\Client;
use SandboxSync\Disk_Space;
use SandboxSync\Files;
use SandboxSync\Uploads_State;

$ss_disk_root = sys_get_temp_dir() . '/sandbox-sync-disk-' . getmypid();
ss_test_rmrf( $ss_disk_root );

/** Writes $bytes bytes at $path, creating its directories. */
function ss_disk_file( $path, $bytes ) {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0755, true );
	}
	file_put_contents( $path, str_repeat( 'x', $bytes ) );
}

ss_test_section( 'Disk space: uploads selection' );

ss_assert_same( true, Uploads_State::scope_selected( '2024/03', null ), 'no selection means every partition' );
ss_assert_same( true, Uploads_State::scope_selected( '2024/03', array( '2024' ) ), 'a year selects its months' );
ss_assert_same( true, Uploads_State::scope_selected( '2024/03', array( '2024/03' ) ), 'a month selects itself' );
ss_assert_same( false, Uploads_State::scope_selected( '2024/04', array( '2024/03' ) ), 'another month is not selected' );
ss_assert_same( false, Uploads_State::scope_selected( 'other', array( '2024' ) ), 'other needs its own entry' );
ss_assert_same( true, Uploads_State::scope_selected( 'other', array( 'other' ) ), 'other is selected by name' );

ss_test_section( 'Disk space: measuring a tree' );

$uploads = $ss_disk_root . '/live/uploads';
ss_disk_file( $uploads . '/2024/03/a.jpg', 100 );
ss_disk_file( $uploads . '/2024/04/b.jpg', 200 );
ss_disk_file( $uploads . '/2025/01/c.jpg', 400 );
ss_disk_file( $uploads . '/custom/d.png', 800 );
ss_disk_file( $uploads . '/2025/loose.txt', 1600 );
ss_disk_file( $ss_disk_root . '/elsewhere/big.bin', 5000 );
symlink( $ss_disk_root . '/elsewhere', $uploads . '/2025/02' );

$far = microtime( true ) + 60;
ss_assert_same( array( 'bytes' => 3100, 'files' => 5, 'complete' => true ), Disk_Space::measure_uploads( $uploads, null, $far ), 'everything: every file once, symlinks skipped' );
ss_assert_same( array( 'bytes' => 300, 'files' => 2, 'complete' => true ), Disk_Space::measure_uploads( $uploads, array( '2024' ), $far ), 'a year counts its months only' );
ss_assert_same( array( 'bytes' => 200, 'files' => 1, 'complete' => true ), Disk_Space::measure_uploads( $uploads, array( '2024/04' ), $far ), 'a month counts itself only' );
ss_assert_same( array( 'bytes' => 2400, 'files' => 2, 'complete' => true ), Disk_Space::measure_uploads( $uploads, array( 'other' ), $far ), 'other counts loose year files and non-dated folders' );
ss_assert_same( array( 'bytes' => 0, 'files' => 0, 'complete' => true ), Disk_Space::measure_uploads( $uploads, array(), $far ), 'an empty selection counts nothing' );
ss_assert_same( array( 'bytes' => 0, 'files' => 0, 'complete' => true ), Disk_Space::measure_uploads( $ss_disk_root . '/missing', null, $far ), 'a missing uploads folder holds nothing' );
$stopped = Disk_Space::measure_uploads( $uploads, null, microtime( true ) - 1 );
ss_assert_same( false, $stopped['complete'], 'a passed deadline stops the count and says so' );
ss_assert( $stopped['bytes'] <= 3100, 'a stopped count never exceeds the real size' );

$plugins = $ss_disk_root . '/live/plugins';
ss_disk_file( $plugins . '/akismet/akismet.php', 300 );
ss_disk_file( $plugins . '/akismet/inc/a.php', 700 );
ss_disk_file( $plugins . '/hello.php', 50 );
symlink( $ss_disk_root . '/elsewhere', $plugins . '/linked' );
ss_assert_same(
	array(
		'tops'     => array(
			'akismet'   => 1000,
			'hello.php' => 50,
		),
		'complete' => true,
	),
	Disk_Space::measure_tops( $plugins, $far ),
	'code is counted per top-level entry; a symlink is not counted'
);

ss_test_section( 'Disk space: the source answer' );

ss_assert_same(
	array(
		'dirs'    => array( 'plugins' ),
		'uploads' => array( '2024', 'other' ),
	),
	Disk_Space::clean_request(
		array(
			'dirs'    => array( 'plugins', 'plugins' ),
			'uploads' => array( '2024', 'other' ),
		)
	),
	'a valid request is kept, duplicates dropped'
);
ss_assert_same(
	array(
		'dirs'    => array( 'uploads' ),
		'uploads' => null,
	),
	Disk_Space::clean_request( array( 'dirs' => array( 'uploads' ) ) ),
	'no uploads selection means all uploads'
);
ss_assert( is_wp_error( Disk_Space::clean_request( array( 'dirs' => array( '../etc' ) ) ) ), 'an unknown directory is refused' );
ss_assert( is_wp_error( Disk_Space::clean_request( array( 'dirs' => array( 'uploads' ), 'uploads' => array( '../2024' ) ) ) ), 'an invalid uploads entry is refused' );
ss_assert( is_wp_error( Disk_Space::clean_request( 'nope' ) ), 'a body that is not an object is refused' );

ss_assert_same(
	array(
		'dirs'    => array(
			'plugins' => array(
				'tops'     => array(
					'akismet'   => 1000,
					'hello.php' => 50,
				),
				'complete' => true,
			),
		),
		'uploads' => array(
			'bytes'    => 300,
			'files'    => 2,
			'complete' => true,
		),
	),
	Disk_Space::live_sizes( array( 'plugins', 'uploads' ), array( '2024' ), $far, $ss_disk_root . '/live' ),
	'live reports code per top-level entry and the selected uploads as one total'
);

ss_test_section( 'Disk space: code the sync stages' );

$live_dirs = array(
	'plugins'    => array(
		'tops'     => array(
			'akismet'   => 1000,
			'jetpack'   => 4000,
			'dev-build' => 9000,
		),
		'complete' => true,
	),
	'themes'     => array(
		'tops'     => array( 'newspack-theme' => 500 ),
		'complete' => false,
	),
	'mu-plugins' => array(
		'tops'     => array( 'loader.php' => 20 ),
		'complete' => true,
	),
);
ss_assert_same(
	array(
		'bytes'    => 14520,
		'complete' => false,
	),
	Disk_Space::code_bytes( $live_dirs, array( 'plugins', 'themes', 'mu-plugins' ), null, array() ),
	'every selected code directory counts in full; an unfinished count says so'
);
ss_assert_same(
	array(
		'bytes'    => 5000,
		'complete' => true,
	),
	Disk_Space::code_bytes( $live_dirs, array( 'plugins' ), null, array( 'plugins' => array( 'dev-build' ) ) ),
	'a plugin the sandbox holds as a symlink is not staged, so it is not counted'
);
ss_assert_same(
	array(
		'bytes'    => 1000,
		'complete' => true,
	),
	Disk_Space::code_bytes( $live_dirs, array( 'plugins' ), array( 'akismet' ), array() ),
	'a plugin selection counts the selected plugins only'
);
ss_assert_same(
	array(
		'bytes'    => 0,
		'complete' => false,
	),
	Disk_Space::code_bytes( array(), array( 'plugins' ), null, array() ),
	'a directory live did not report is an unfinished count'
);

ss_test_section( 'Disk space: comparison and headroom' );

$headroom = Disk_Space::MARGIN + Client::parallel_downloads() * Files::BATCH_MAX_BYTES;
$base     = array(
	'code'          => 1000,
	'live_uploads'  => 50000,
	'local_uploads' => 20000,
	'free_content'  => null,
	'free_uploads'  => null,
	'same_volume'   => true,
);
$need     = 1000 + 30000 + $headroom;

$fits = Disk_Space::compare( array_merge( $base, array( 'free_content' => $need, 'free_uploads' => $need ) ) );
ss_assert_same( 'fits', $fits['status'], 'free space equal to code, new uploads and headroom fits' );
ss_assert_same( $need, $fits['need'], 'need is code plus what uploads grow by plus headroom' );
ss_assert_same( $headroom, $fits['headroom'], 'the headroom is reported on its own' );
$short = Disk_Space::compare( array_merge( $base, array( 'free_content' => $need - 1, 'free_uploads' => $need - 1 ) ) );
ss_assert_same( 'short', $short['status'], 'one byte less than the need is short' );

$no_uploads = Disk_Space::compare(
	array_merge(
		$base,
		array(
			'live_uploads'  => null,
			'local_uploads' => null,
			'free_content'  => 1000 + Disk_Space::MARGIN,
			'free_uploads'  => 1000 + Disk_Space::MARGIN,
		)
	)
);
ss_assert_same( 'fits', $no_uploads['status'], 'without uploads the headroom is the margin alone' );
ss_assert_same( 1000 + Disk_Space::MARGIN, $no_uploads['need'], 'no room for download batches without uploads' );

$held = Disk_Space::compare(
	array_merge(
		$base,
		array(
			'local_uploads' => 90000,
			'free_content'  => 1000 + $headroom,
			'free_uploads'  => 1000 + $headroom,
		)
	)
);
ss_assert_same( 'fits', $held['status'], 'uploads the sandbox already holds need no new space' );
ss_assert_same( 1000 + $headroom, $held['need'], 'what uploads grow by is never below zero' );

$unknown_free = Disk_Space::compare( $base );
ss_assert_same( 'unknown', $unknown_free['status'], 'unknown free space is not compared' );

$local_unknown = array_merge( $base, array( 'local_uploads' => null ) );
ss_assert_same( 'unknown', Disk_Space::compare( array_merge( $local_unknown, array( 'free_content' => $need * 10, 'free_uploads' => $need * 10 ) ) )['status'], 'uploads not counted on the sandbox: no verdict while the rest fits' );
ss_assert_same( 'short', Disk_Space::compare( array_merge( $local_unknown, array( 'free_content' => 100, 'free_uploads' => 100 ) ) )['status'], 'uploads not counted on the sandbox: the code alone can still be short' );

$two = array_merge( $base, array( 'same_volume' => false ) );
$two_fits = Disk_Space::compare( array_merge( $two, array( 'free_content' => 1000 + $headroom, 'free_uploads' => 30000 ) ) );
ss_assert_same( 'fits', $two_fits['status'], 'two volumes: each holds its own part' );
ss_assert_same( 1000 + $headroom, $two_fits['need_content'], 'two volumes: code and headroom go to wp-content' );
ss_assert_same( 30000, $two_fits['need_uploads'], 'two volumes: new uploads go to the uploads volume' );
ss_assert_same( 'short', Disk_Space::compare( array_merge( $two, array( 'free_content' => 1000 + $headroom, 'free_uploads' => 29999 ) ) )['status'], 'two volumes: a short uploads volume is short' );
ss_assert_same( 'short', Disk_Space::compare( array_merge( $two, array( 'free_content' => 999 + $headroom, 'free_uploads' => 10 ** 9 ) ) )['status'], 'two volumes: a short wp-content volume is short' );

ss_test_section( 'Disk space: what the sync start says' );

$result = array_merge(
	$base,
	array(
		'status'        => 'short',
		'reason'        => '',
		'complete'      => true,
		'simulated'     => false,
		'free_content'  => 5000,
		'free_uploads'  => 5000,
		'need'          => $need,
		'need_content'  => 1000 + $headroom,
		'need_uploads'  => 30000,
		'headroom'      => $headroom,
	)
);
$lines = Disk_Space::lines( $result );
ss_assert_same( 'Live selection: about ' . size_format( 51000, 1 ) . ' (code ' . size_format( 1000, 1 ) . ', uploads ' . size_format( 50000, 1 ) . ').', $lines[0], 'the live selection comes first, split into code and uploads' );
ss_assert( in_array( 'Already on the sandbox in the selected uploads: about ' . size_format( 20000, 1 ) . '.', $lines, true ), 'what the sandbox already holds is said' );
ss_assert( in_array( 'Free on sandbox: ' . size_format( 5000, 1 ) . '.', $lines, true ), 'free space is said' );
ss_assert( in_array( 'Needed: at least ' . size_format( $need, 1 ) . ', including ' . size_format( $headroom, 1 ) . ' kept free for working files. Not enough space.', $lines, true ), 'the verdict names the need and its headroom' );
ss_assert( false !== strpos( Disk_Space::refusal( $result, true ), '--skip-disk-check' ), 'the command-line refusal names the override' );
ss_assert( 0 === strpos( Disk_Space::refusal( $result, false ), 'Sync not started: ' ), 'the admin refusal says the sync did not start' );
ss_assert( 0 === strpos( Disk_Space::refusal( $result, true, true ), 'A run with this selection would be refused: ' ), 'a dry run says what a run would do' );
ss_assert(
	false !== strpos( Disk_Space::refusal( array_merge( $result, array( 'same_volume' => false, 'free_uploads' => 7000 ) ), true ), ' in wp-content and ' ),
	'two volumes: the refusal names both'
);

$partial = Disk_Space::lines( array_merge( $result, array( 'complete' => false ) ) );
ss_assert( 0 === strpos( $partial[0], 'Live selection: at least ' ), 'an unfinished count is a minimum' );

$simulated = Disk_Space::lines( array_merge( $result, array( 'simulated' => true ) ) );
ss_assert( (bool) preg_grep( '/SANDBOX_SYNC_TEST_FREE_SPACE/', $simulated ), 'simulated free space says where it comes from' );

$old = Disk_Space::lines(
	array_merge(
		$result,
		array(
			'status'       => 'unknown',
			'reason'       => 'old',
			'code'         => null,
			'live_uploads' => null,
		)
	)
);
ss_assert( 0 === strpos( $old[0], 'Live selection: size unknown' ), 'an older live gives no size' );

ss_test_section( 'Disk space: check before a sync' );

ss_test_reset_options();
Auth::save_connection( 'https://live.example.com', 'test-bearer' );
$sandbox = $ss_disk_root . '/sandbox';
ss_disk_file( $sandbox . '/uploads/2024/03/a.jpg', 100 );
mkdir( $sandbox . '/plugins', 0755, true );
symlink( $ss_disk_root . '/elsewhere', $sandbox . '/plugins/dev-build' );

$requests = array();
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$requests ) {
	$requests[] = array(
		'url'  => $url,
		'body' => json_decode( $args['body'], true ),
		'args' => $args,
	);
	return array(
		'response' => array( 'code' => 400 ),
		'body'     => wp_json_encode( array( 'error' => 'Unknown action.' ) ),
	);
};
$old_live = Disk_Space::check(
	array(
		'dirs'          => array( 'plugins', 'uploads' ),
		'uploads_scope' => array( '2024' ),
	),
	$sandbox
);
ss_assert_same( 'unknown', $old_live['status'], 'an older live that does not know the request: size unknown' );
ss_assert_same( 'old', $old_live['reason'], 'the reason is an older live release' );
ss_assert_same( 1, count( $requests ), 'the size request is sent once, not retried' );
ss_assert( false !== strpos( $requests[0]['url'], 'sandbox_sync=sizes' ), 'the size request goes to the sizes action' );
ss_assert_same( array( 'plugins', 'uploads' ), $requests[0]['body']['dirs'], 'live is asked about the selected directories' );
ss_assert_same( array( '2024' ), $requests[0]['body']['uploads'], 'live is asked about the selected uploads' );

$GLOBALS['ss_test_remote_post'] = function () {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'dirs'    => array(
					'plugins' => array(
						'tops'     => array(
							'akismet'   => 1000,
							'dev-build' => 9000,
						),
						'complete' => true,
					),
				),
				'uploads' => array(
					'bytes'    => 5000,
					'files'    => 3,
					'complete' => true,
				),
			)
		),
	);
};
$none = Disk_Space::check( array( 'dirs' => array() ), $sandbox );
ss_assert_same( 'none', $none['status'], 'a database-only sync has no files to compare' );

// The one way to make free space small in this suite: the test-only constant.
define( 'SANDBOX_SYNC_TEST_FREE_SPACE', 2 * 1048576 );
$checked = Disk_Space::check(
	array(
		'dirs'          => array( 'plugins', 'uploads' ),
		'uploads_scope' => array( '2024' ),
	),
	$sandbox
);
ss_assert_same( 1000, $checked['code'], 'the sandbox symlink is left out of the code live reports' );
ss_assert_same( 5000, $checked['live_uploads'], 'live uploads come from the answer' );
ss_assert_same( 100, $checked['local_uploads'], 'the sandbox counts its own selected uploads' );
ss_assert_same( true, $checked['simulated'], 'the test constant is reported as simulated' );
ss_assert_same( 2 * 1048576, $checked['free_content'], 'free space comes from the test constant' );
ss_assert_same( 'short', $checked['status'], 'two MiB is short of the headroom alone' );

$GLOBALS['ss_test_remote_post'] = function () {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array( 'unexpected' => true ) ),
	);
};
$odd = Disk_Space::check( array( 'dirs' => array( 'uploads' ) ), $sandbox );
ss_assert_same( 'unknown', $odd['status'], 'an answer without sizes is not compared' );

unset( $GLOBALS['ss_test_remote_post'] );
ss_test_rmrf( $ss_disk_root );
