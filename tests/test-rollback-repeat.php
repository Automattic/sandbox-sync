<?php
/**
 * A rollback of the synced directories that runs a second time: from the
 * record a worker left when it stopped part way through putting a directory
 * back, or after it put everything back and stopped before it saved the job.
 * Uses the fixtures of test-reset-layout.php.
 */

use SandboxSync\Auth;
use SandboxSync\Client;
use SandboxSync\Files;
use SandboxSync\Job;
use SandboxSync\Safety;
use SandboxSync\Sync_Runner;

require_once __DIR__ . '/process-options.php';

/**
 * Thrown in place of a worker being killed.
 */
final class SS_Repeat_Worker_Stopped extends RuntimeException {
}

/**
 * Stands in for the options table while a worker runs, and stops that worker
 * at one save of the job record: the first save for which $stop_at returns
 * true is stored, and nothing of the worker runs after it.
 */
final class SS_Repeat_Stopping_Store {
	/** @var callable Given the job record as it is saved, says whether the worker stops there. */
	public $stop_at;

	public function get( $name, $default_value ) {
		return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default_value;
	}

	public function update( $name, $value ) {
		$GLOBALS['ss_test_options'][ $name ] = $value;
		if ( Job::OPT === $name && call_user_func( $this->stop_at, $value ) ) {
			throw new SS_Repeat_Worker_Stopped( 'The worker was killed.' );
		}
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		return true;
	}

	public function add( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
			return false;
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}
}

/**
 * Stands in for the options table while a worker runs, and stops that worker
 * right after it deleted one option.
 */
class SS_Repeat_Killed_At_Delete {
	/** @var string The option whose deletion is the last thing the worker does. */
	public $name = '';

	public function get( $name, $default_value ) {
		return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default_value;
	}

	public function update( $name, $value ) {
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		if ( $this->name === $name ) {
			throw new SS_Repeat_Worker_Stopped( 'The worker was killed.' );
		}
		return true;
	}

	public function add( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
			return false;
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}
}

/**
 * Runs a worker that is killed right after one save of the job record.
 *
 * @param callable $work    What the worker does.
 * @param callable $stop_at Given the job record as it is saved, says whether the worker stops there.
 * @return bool Whether the worker was stopped. False when it ran to its end.
 */
function ss_repeat_stopped( callable $work, callable $stop_at ) {
	$store                           = new SS_Repeat_Stopping_Store();
	$store->stop_at                  = $stop_at;
	$GLOBALS['ss_test_option_store'] = $store;
	try {
		call_user_func( $work );
		return false;
	} catch ( SS_Repeat_Worker_Stopped $stopped ) {
		return true;
	} finally {
		unset( $GLOBALS['ss_test_option_store'] );
	}
}

/**
 * Stands in for the options table while a worker runs, and lets a second
 * runner in at one point of it: at the first save of the job record, or at
 * the first read of the lease, for which $when returns true. The second
 * runner runs to its end there, and the worker then goes on.
 */
final class SS_Repeat_Interleaving_Store {
	/** @var string 'save' of the job record, or 'lease' for a read of the lease. */
	public $at = 'save';

	/** @var callable Says whether the second runner comes in now. */
	public $when;

	/** @var callable The second runner. */
	public $second;

	/** @var bool Whether the second runner ran. */
	public $ran = false;

	/** @var mixed What the second runner returned. */
	public $returned = null;

	public function get( $name, $default_value ) {
		if ( Job::SLICE_LOCK === $name && 'lease' === $this->at ) {
			$this->let_in();
		}
		return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default_value;
	}

	public function update( $name, $value ) {
		$GLOBALS['ss_test_options'][ $name ] = $value;
		if ( Job::OPT === $name && 'save' === $this->at ) {
			$this->let_in();
		}
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		return true;
	}

	public function add( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
			return false;
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}

	private function let_in() {
		if ( $this->ran || ! call_user_func( $this->when ) ) {
			return;
		}
		$this->ran      = true;
		$this->returned = call_user_func( $this->second );
	}
}

/**
 * Runs a worker, and a second runner at one point of it.
 *
 * @param callable $work   What the worker does.
 * @param string   $at     'save' or 'lease' (SS_Repeat_Interleaving_Store).
 * @param callable $when   Says whether the second runner comes in now.
 * @param callable $second The second runner.
 * @return array{0: mixed, 1: bool, 2: mixed} What the worker returned, whether the second runner
 *               ran, and what it returned.
 */
function ss_repeat_interleaved( callable $work, $at, callable $when, callable $second ) {
	$store                           = new SS_Repeat_Interleaving_Store();
	$store->at                       = $at;
	$store->when                     = $when;
	$store->second                   = $second;
	$GLOBALS['ss_test_option_store'] = $store;
	try {
		$returned = call_user_func( $work );
	} finally {
		unset( $GLOBALS['ss_test_option_store'] );
	}
	return array( $returned, $store->ran, $store->returned );
}

/**
 * Makes the sync of ss_repeat_swapped() a sync with no database, whose one
 * step left is the finalize step, and makes that step fail: live does not
 * answer when the transfer session is renewed.
 *
 * @param array $made What ss_repeat_swapped() returned.
 * @return array The stored job.
 */
function ss_repeat_failing_finalize( array $made ) {
	$job                  = $made['job'];
	$job['options']['db'] = false;
	$job['steps']         = array( Job::make_step( 'finalize', 'Finalize' ) );
	$job['current']       = 0;
	Job::save( $job );
	update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
	$GLOBALS['ss_test_remote_post'] = function () {
		return new WP_Error( 'http_request_failed', 'Live did not answer.' );
	};
	return $job;
}

/**
 * Live answers again, with no transfer session left to renew or to end.
 *
 * @return void
 */
function ss_repeat_live_answers() {
	delete_option( Client::OPT_TRANSFER_ID );
	delete_option( Client::OPT_TRANSFER_RENEWED_AT );
	unset( $GLOBALS['ss_test_remote_post'] );
}

/**
 * Stores the job of a fixture of this file as a running sync with no database
 * swap, whose one step left is the finalize step. Live answers and there is
 * no transfer session to end: run forward, that step goes through.
 *
 * @param array $job Job, as the fixture stored it.
 * @return array The stored job.
 */
function ss_repeat_finalizing( array $job ) {
	$job['status']      = Job::S_RUNNING;
	$job['error']       = '';
	$job['finished_at'] = 0;
	$job['steps']       = array( Job::make_step( 'finalize', 'Finalize' ) );
	$job['current']     = 0;
	// A reset keeps its options: its database had nothing to swap.
	if ( empty( $job['reset'] ) ) {
		$job['options']['db'] = false;
	}
	Job::save( $job );
	ss_repeat_live_answers();
	return $job;
}

/**
 * Stands in for the options table while a worker runs, and stops that worker
 * right after it stored one option.
 */
final class SS_Repeat_Killed_At_Update extends SS_Repeat_Killed_At_Delete {
	public function update( $name, $value ) {
		$GLOBALS['ss_test_options'][ $name ] = $value;
		if ( $this->name === $name ) {
			throw new SS_Repeat_Worker_Stopped( 'The worker was killed.' );
		}
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		return true;
	}
}

/**
 * Stands in for the database while a clean-up drops the working tables of
 * a job: every table it asks about exists, and a second runner can be let in
 * right after the first is dropped.
 */
final class SS_Repeat_Dropping_Wpdb {
	/** @var callable|null Called once, after the first table is dropped. */
	public $before_drop = null;

	/** @var string[] The statements that dropped a table. */
	public $dropped = array();

	public function esc_like( $text ) {
		return $text;
	}

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%i', '%s', $query ), $args );
	}

	public function get_var( $query ) {
		return 'exists';
	}

	public function query( $query ) {
		$this->dropped[] = $query;
		if ( is_callable( $this->before_drop ) ) {
			$let_in            = $this->before_drop;
			$this->before_drop = null;
			call_user_func( $let_in );
		}
		return 1;
	}
}

/**
 * Runs the finalize step of a sync of ss_repeat_swapped(), stored by
 * ss_repeat_finalizing(), in a worker that is killed at one point of it.
 *
 * The step deletes the rollback copy of plugins/, then the one of
 * mu-plugins/, and saves the job after both. A worker killed inside that
 * deletion is one killed at the last save before it, with the entries it had
 * deleted by then gone from the copies.
 *
 * @param array  $made  What ss_repeat_swapped() returned.
 * @param string $where 'records': once the records of the sync are stored, before anything says the
 *                      sync is final. 'marked': once the record says the sync is final, before
 *                      anything is deleted. 'first copy': part way through the rollback copy of
 *                      plugins/. 'second copy': part way through the one of mu-plugins/.
 * @return bool Whether the worker was stopped there. False when it ran to its end.
 */
function ss_repeat_finalize_killed( array $made, $where ) {
	if ( 'records' === $where ) {
		// The record of what the sync wrote to plugins/ is the last thing the
		// step stores before it says the sync is final.
		$job                        = Job::get();
		$job['synced_plugins_next'] = array( 'akismet', 'from-live' );
		Job::save( $job );
		$store                           = new SS_Repeat_Killed_At_Update();
		$store->name                     = Sync_Runner::OPT_SYNCED_PLUGINS;
		$GLOBALS['ss_test_option_store'] = $store;
		try {
			Sync_Runner::process_slice();
			return false;
		} catch ( SS_Repeat_Worker_Stopped $stopped ) {
			return true;
		} finally {
			unset( $GLOBALS['ss_test_option_store'] );
		}
	}
	$stopped = ss_repeat_stopped(
		function () {
			Sync_Runner::process_slice();
		},
		function ( $saved ) {
			return ! empty( $saved['files_final'] );
		}
	);
	if ( ! $stopped ) {
		return false;
	}
	if ( 'first copy' === $where ) {
		ss_test_rmrf( $made['copies']['plugins'] . '/akismet' );
	} elseif ( 'second copy' === $where ) {
		ss_test_rmrf( $made['copies']['plugins'] );
		unlink( $made['copies']['mu-plugins'] . '/own-mu.php' );
		unlink( $made['copies']['mu-plugins'] . '/sandbox-sync/core.php' );
	}
	return true;
}

/**
 * The reports the history holds for one job.
 *
 * @param string $job_id Job id.
 * @return string[] The status of each, oldest first.
 */
function ss_repeat_reported( $job_id ) {
	$statuses = array();
	foreach ( (array) get_option( Sync_Runner::OPT_HISTORY, array() ) as $report ) {
		if ( is_array( $report ) && isset( $report['job_id'], $report['status'] ) && $job_id === $report['job_id'] ) {
			$statuses[] = $report['status'];
		}
	}
	return $statuses;
}

/**
 * Writes files, creating their directories.
 *
 * @param string                $base  Directory the paths are under.
 * @param array<string, string> $files Relative path => contents.
 * @return void
 */
function ss_repeat_put( $base, array $files ) {
	foreach ( $files as $path => $contents ) {
		if ( ! is_dir( dirname( $base . '/' . $path ) ) ) {
			mkdir( dirname( $base . '/' . $path ), 0755, true );
		}
		file_put_contents( $base . '/' . $path, $contents );
	}
}

/**
 * Makes folders read-only, or writable again. Nothing can be deleted from a
 * read-only folder, nothing moved into or out of it, and it cannot be moved
 * to another parent itself.
 *
 * @param string[] $paths Folders.
 * @param int      $mode  0555 or 0755.
 * @return void
 */
function ss_repeat_chmod( array $paths, $mode ) {
	foreach ( $paths as $path ) {
		chmod( $path, $mode );
	}
	// PHP 7.4 goes on answering from what it read of a path before its mode changed.
	clearstatcache( true );
}

/**
 * What the state of a directory holds of entries an undo could not remove
 * (`swap_leftover`): for each name, whether the rollback copy holds an entry
 * of that name too ('both') or not ('only'), and the inode of the entry that
 * could not be removed, as the directory holds it now.
 *
 * @param string                $dir   Directory that holds the entries.
 * @param array<string, string> $kinds Name => 'both' or 'only'.
 * @return array<string, array{kind: string, ino: int}>
 */
function ss_repeat_noted( $dir, array $kinds ) {
	clearstatcache( true );
	$noted = array();
	foreach ( $kinds as $name => $kind ) {
		$stat           = lstat( $dir . '/' . $name );
		$noted[ $name ] = array(
			'kind' => $kind,
			'ino'  => is_array( $stat ) ? $stat['ino'] : 0,
		);
	}
	return $noted;
}

/**
 * Everything a directory holds: each file with its contents, each link with
 * its text, each empty folder.
 *
 * @param string $dir Directory to read.
 * @return array<int|string, string>|null Relative path => what it is; null when there is no such directory.
 */
function ss_repeat_tree( $dir ) {
	clearstatcache( true );
	if ( is_link( $dir ) || ! is_dir( $dir ) ) {
		return null;
	}
	$tree = array();
	foreach ( scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . '/' . $name;
		if ( is_link( $path ) ) {
			$tree[ $name ] = 'link ' . readlink( $path );
		} elseif ( is_dir( $path ) ) {
			$inner = (array) ss_repeat_tree( $path );
			if ( empty( $inner ) ) {
				$tree[ $name . '/' ] = 'empty folder';
			}
			foreach ( $inner as $below => $what ) {
				$tree[ $name . '/' . $below ] = $what;
			}
		} else {
			$tree[ $name ] = 'file ' . file_get_contents( $path );
		}
	}
	ksort( $tree, SORT_STRING );
	return $tree;
}

/**
 * A sync that swapped plugins/ and mu-plugins/ by their contents, the way the
 * activation step does, with the runner's own swap. Its record is stored and
 * says both directories are activated.
 *
 * plugins/ held a plugin live delivers too, one the sync removes, one it
 * leaves in place and a link. mu-plugins/ held this plugin and a file only
 * the sandbox has, and nothing of it was left in place.
 *
 * @param string $root Directory to build the sandbox in; removed first when it exists.
 * @return array 'job' => the stored job, 'root', 'plugins' and 'mu' => the two directories, 'copies'
 *               => their rollback copies, 'before' => ss_repeat_tree() of both before the swap,
 *               'swapped' => the same after it.
 */
function ss_repeat_swapped( $root ) {
	ss_test_rmrf( $root );
	$content = $root . '/wp-content';
	$job     = Job::create( array( 'dirs' => array( 'plugins', 'mu-plugins' ) ), 1, false );
	$trees   = array(
		'plugins'    => array(
			'sandbox' => array(
				'akismet/akismet.php'       => 'the sandbox\'s akismet',
				'legacy/legacy.php'         => 'a plugin the sync removes',
				'own-plugin/own-plugin.php' => 'a plugin the sync leaves in place',
			),
			'live'    => array(
				'akismet/akismet.php'     => 'live\'s akismet',
				'from-live/from-live.php' => 'a plugin only live has',
				'index.php'               => 'live\'s index',
			),
			'left'    => array( 'own-plugin' ),
		),
		'mu-plugins' => array(
			'sandbox' => array(
				'own-mu.php'            => 'a file only the sandbox has',
				'sandbox-sync.php'      => 'the sandbox\'s loader',
				'sandbox-sync/core.php' => 'the sandbox\'s copy of this plugin',
			),
			'live'    => array(
				'sandbox-sync.php'      => 'live\'s loader',
				'sandbox-sync/core.php' => 'live\'s copy of this plugin',
			),
			'left'    => array(),
		),
	);
	mkdir( $root . '/elsewhere', 0755, true );
	$made = array(
		'job'     => $job,
		'root'    => $root,
		'plugins' => $content . '/plugins',
		'mu'      => $content . '/mu-plugins',
		'copies'  => array(),
		'before'  => array(),
		'swapped' => array(),
	);
	foreach ( $trees as $dir => $tree ) {
		$target = $content . '/' . $dir;
		$stage  = $content . '/.sandbox-sync-stage-' . $job['id'] . '-' . $dir;
		$backup = $content . '/.sandbox-sync-bak-' . $job['id'] . '-' . $dir;
		ss_repeat_put( $target, $tree['sandbox'] );
		ss_repeat_put( $stage, $tree['live'] );
		if ( 'plugins' === $dir ) {
			symlink( $root . '/elsewhere', $target . '/dev-link' );
		}
		$made['before'][ $dir ] = ss_repeat_tree( $target );
		$promoted               = ss_layout_runner( 'real_entries' )->invoke( null, $stage );
		ss_layout_runner( 'activate_dir_by_contents' )->invokeArgs( null, array( $target, $stage, $backup, $tree['left'], $promoted ) );
		$job['working_dirs'][ $dir ] = array(
			'target'       => $target,
			'stage'        => $stage,
			'backup'       => $backup,
			'activated'    => true,
			'had_target'   => true,
			'left'         => $tree['left'],
			'promoted'     => $promoted,
			'content_swap' => true,
		);
		$made['copies'][ $dir ]      = $backup;
		$made['swapped'][ $dir ]     = ss_repeat_tree( $target );
	}
	Job::save( $job );
	$made['job'] = $job;
	return $made;
}

/**
 * For ss_repeat_stopped(): whether the undo of mu-plugins/ of a sync of
 * ss_repeat_swapped() has removed what the swap brought in and moved nothing
 * back yet, read from disk.
 *
 * @param array $made What ss_repeat_swapped() returned.
 * @return callable
 */
function ss_repeat_mu_cleared( array $made ) {
	return function () use ( $made ) {
		clearstatcache( true );
		return ! file_exists( $made['mu'] . '/sandbox-sync.php' ) && is_file( $made['copies']['mu-plugins'] . '/sandbox-sync.php' ) && is_file( $made['copies']['mu-plugins'] . '/own-mu.php' );
	};
}

/**
 * Stores a job as failed, the way a failed sync is stored before its
 * directories are put back.
 *
 * @param array $job Job.
 * @return array The stored job.
 */
function ss_repeat_failed( array $job ) {
	$job['status']      = Job::S_FAILED;
	$job['error']       = 'A later step failed.';
	$job['finished_at'] = time();
	Job::save( $job );
	return $job;
}

/**
 * What both directories of ss_repeat_swapped() hold now.
 *
 * @param array $made What ss_repeat_swapped() returned.
 * @return array<string, array|null>
 */
function ss_repeat_now( array $made ) {
	return array(
		'plugins'    => ss_repeat_tree( $made['plugins'] ),
		'mu-plugins' => ss_repeat_tree( $made['mu'] ),
	);
}

/**
 * Ends a fixture of this file: releases the lock a stopped worker held, and
 * removes the job and the sandbox.
 *
 * @param array $made What the fixture returned.
 * @return void
 */
function ss_repeat_end( array $made ) {
	Job::release_slice_lock();
	delete_option( Job::SLICE_LOCK );
	Job::clear_cancel_request();
	ss_layout_forget_job( $made['job'] );
	ss_test_rmrf( WP_CONTENT_DIR . '/.sandbox-sync-work/' . $made['job']['id'] );
	ss_test_rmrf( $made['root'] );
}

/**
 * A sync whose worker was killed while it swapped plugins/: one entry of
 * live's is in the directory, two are still staged, and what the swap had
 * moved away sits in the rollback copy. The record is stored, and says the
 * swap had started.
 *
 * @param string $root Directory to build the sandbox in; removed first when it exists.
 * @return array 'job' => the stored job, 'root', 'plugins', 'stage', 'copy', and 'before' =>
 *               ss_repeat_tree() of plugins/ as it was before the swap.
 */
function ss_repeat_cut_swap( $root ) {
	ss_test_rmrf( $root );
	$content = $root . '/wp-content';
	$job     = Job::create( array( 'dirs' => array( 'plugins' ) ), 1, false );
	$plugins = $content . '/plugins';
	$stage   = $content . '/.sandbox-sync-stage-' . $job['id'] . '-plugins';
	$copy    = $content . '/.sandbox-sync-bak-' . $job['id'] . '-plugins';
	mkdir( $root . '/elsewhere', 0755, true );
	ss_repeat_put(
		$plugins,
		array(
			'a/a.php'       => 'the sandbox\'s a',
			'b/b.php'       => 'the sandbox\'s b',
			'kept/kept.php' => 'a plugin the sync leaves in place',
			'legacy.php'    => 'a file the sync removes',
		)
	);
	symlink( $root . '/elsewhere', $plugins . '/dev-link' );
	$before = ss_repeat_tree( $plugins );
	// The swap moved the three entries away, then brought in the first of live's.
	mkdir( $copy, 0755 );
	foreach ( array( 'a', 'b', 'legacy.php' ) as $name ) {
		rename( $plugins . '/' . $name, $copy . '/' . $name );
	}
	ss_repeat_put(
		$plugins,
		array( 'a/a.php' => 'live\'s a' )
	);
	ss_repeat_put(
		$stage,
		array(
			'b/b.php' => 'live\'s b',
			'c/c.php' => 'a plugin only live has',
		)
	);
	$job['working_dirs']['plugins'] = array(
		'target'       => $plugins,
		'stage'        => $stage,
		'backup'       => $copy,
		'activated'    => false,
		'had_target'   => true,
		'left'         => array( 'kept' ),
		'promoted'     => array( 'a', 'b', 'c' ),
		'swap_started' => true,
	);
	Job::save( $job );
	return array(
		'job'     => $job,
		'root'    => $root,
		'plugins' => $plugins,
		'stage'   => $stage,
		'copy'    => $copy,
		'before'  => $before,
	);
}

/**
 * For ss_repeat_stopped(): whether the undo of the cut-off swap of
 * ss_repeat_cut_swap() has removed the entry that swap had brought in and
 * moved nothing back yet, read from disk.
 *
 * @param array $cut What ss_repeat_cut_swap() returned.
 * @return callable
 */
function ss_repeat_cut_cleared( array $cut ) {
	return function () use ( $cut ) {
		clearstatcache( true );
		return ! file_exists( $cut['plugins'] . '/a' ) && is_file( $cut['copy'] . '/a/a.php' ) && is_file( $cut['copy'] . '/b/b.php' );
	};
}

ss_test_reset_options();
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );

$rr_root       = sys_get_temp_dir() . '/ss-rollback-repeat-' . bin2hex( random_bytes( 4 ) );
$rr_rollback   = ss_layout_runner( 'rollback_file_dirs' );
$rr_activate   = ss_layout_runner( 'step_dir_activate' );
$rr_is_root    = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid();
$rr_page_start = array(
	'db'              => false,
	'dirs'            => array( 'uploads' ),
	'skip_disk_check' => true,
);
// The worker of a failed sync: it holds the job as it failed, and puts its directories back.
$rr_worker = function ( array $job ) use ( $rr_rollback ) {
	return function () use ( $rr_rollback, $job ) {
		$rr_rollback->invokeArgs( null, array( &$job ) );
	};
};
// Live differs from the fixture sandbox of test-reset-layout.php by an entry for every rule.
$rr_answer = ss_layout_live_answer(
	array(
		array( '2024', ss_layout_text( '2024', 'latest' ) ),
		array( 'folder-here', ss_layout_text( 'folder-here', 'alpha' ) ),
		array( 'newcomer', ss_layout_text( 'newcomer', 'alpha' ) ),
		array( 're-pointed', ss_layout_text( 're-pointed', 'alpha' ) ),
		array( 'with-backup', ss_layout_text( 'with-backup', 'latest' ) ),
	),
	array( 'akismet', 'to-folder' )
);
$rr_ops    = array(
	ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
	ss_layout_op( 'folder-here', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ) ),
	ss_layout_op( 'newcomer', 'create_link', array( 'none', '' ), array( 'link', ss_layout_text( 'newcomer', 'alpha' ) ) ),
	ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
	ss_layout_op( 'to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'to-folder', 'latest' ) ), array( 'dir', '' ) ),
	ss_layout_op( 'with-backup', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'with-backup', 'latest' ) ) ),
	ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'with-backup', 'alpha' ) ), array( 'none', '' ), 'with-backup' ),
);

/**
 * A reset that activated plugins/ through its activation step, links and
 * content, and mu-plugins/ by its contents, and then failed: its record is
 * stored as failed with both directories activated, and no worker holds it.
 *
 * @param string $root   Directory to build the sandbox in.
 * @param array  $answer Live's answer to the `plugins` action.
 * @param array  $ops    The operations the start decided.
 * @return array What ss_layout_engine_plan() returned, with 'job' => the stored job, 'mu' =>
 *               mu-plugins/, 'mu_copy' => its rollback copy, 'mu_before' => ss_repeat_tree() of it
 *               before the swap, 'akismet' => the sandbox's file in plugins/akismet before it.
 */
function ss_repeat_failed_reset( $root, array $answer, array $ops ) {
	$asked = 0;
	ss_layout_engine_live( $answer, $root . '/live', $asked );
	$run = ss_layout_engine_plan( $root, $answer, array( 'ops' => $ops ) );
	$job = $run['job'];

	$run['akismet'] = file_get_contents( $run['plugins'] . '/akismet/akismet.php' );
	ss_layout_runner( 'step_dir_activate' )->invokeArgs( null, array( &$job, 'plugins' ) );

	$run['mu']      = $run['content'] . '/mu-plugins';
	$run['mu_copy'] = $run['content'] . '/.sandbox-sync-bak-' . $job['id'] . '-mu-plugins';
	$mu_stage       = $run['content'] . '/.sandbox-sync-stage-' . $job['id'] . '-mu-plugins';
	ss_repeat_put(
		$run['mu'],
		array(
			'own-mu.php'            => 'a file only the sandbox has',
			'sandbox-sync.php'      => 'the sandbox\'s loader',
			'sandbox-sync/core.php' => 'the sandbox\'s copy of this plugin',
		)
	);
	ss_repeat_put(
		$mu_stage,
		array(
			'sandbox-sync.php'      => 'live\'s loader',
			'sandbox-sync/core.php' => 'live\'s copy of this plugin',
		)
	);
	$run['mu_before'] = ss_repeat_tree( $run['mu'] );
	$promoted         = ss_layout_runner( 'real_entries' )->invoke( null, $mu_stage );
	ss_layout_runner( 'activate_dir_by_contents' )->invokeArgs( null, array( $run['mu'], $mu_stage, $run['mu_copy'], array(), $promoted ) );
	$job['working_dirs']['mu-plugins'] = array(
		'target'       => $run['mu'],
		'stage'        => $mu_stage,
		'backup'       => $run['mu_copy'],
		'activated'    => true,
		'had_target'   => true,
		'left'         => array(),
		'promoted'     => $promoted,
		'content_swap' => true,
	);
	$run['job']                        = ss_repeat_failed( $job );
	Job::release_slice_lock();
	return $run;
}

ss_test_section( 'Rollback run again: a reset whose worker stopped after it put everything back' );

// A reset fails after plugins/ and mu-plugins/ were activated. Its worker puts
// both directories back, and is killed before the save that ends the failure:
// the stored record still says both are activated.
$rr_run = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
ss_assert( 'applied' === $rr_run['job']['reset_links']['plugins']['state'] && 'live\'s akismet' === @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ) && 'live\'s loader' === @file_get_contents( $rr_run['mu'] . '/sandbox-sync.php' ), 'a reset failed with the links and the content of plugins/ and the content of mu-plugins/ activated' );
call_user_func( $rr_worker( $rr_run['job'] ) );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'its worker puts plugins/ back as it was' );
ss_assert_same( $rr_run['mu_before'], ss_repeat_tree( $rr_run['mu'] ), 'and mu-plugins/' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['working_dirs']['plugins']['activated'] ) && ! empty( $rr_stored['working_dirs']['mu-plugins']['activated'] ) && 'applied' === $rr_stored['reset_links']['plugins']['state'], 'the worker is killed before it saves the job: the stored record still says both directories are activated and the links applied' );
// The next start of any kind finds that record.
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_run['job']['id'] !== $rr_started['id'], 'the next sync starts' );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'plugins/ still holds every entry: nothing that was put back is removed a second time' );
ss_assert_same( $rr_run['akismet'], @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ), 'with the sandbox\'s own files in the folder the reset had replaced' );
ss_assert_same( $rr_run['mu_before'], ss_repeat_tree( $rr_run['mu'] ), 'and mu-plugins/ still holds this plugin and the file only the sandbox has' );
ss_layout_forget_job( $rr_started );
ss_layout_engine_end( $rr_run );

ss_test_section( 'Rollback run again: a reset whose worker stopped while it put plugins/ back' );

// The worker is killed once it has removed what the swap brought into
// plugins/, before it moves the rollback copy back.
$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
$rr_copy    = $rr_run['backup'];
$rr_plugins = $rr_run['plugins'];
$rr_stopped = ss_repeat_stopped(
	$rr_worker( $rr_run['job'] ),
	function () use ( $rr_plugins, $rr_copy ) {
		clearstatcache( true );
		return ! file_exists( $rr_plugins . '/akismet' ) && is_file( $rr_copy . '/akismet/akismet.php' );
	}
);
ss_assert( $rr_stopped, 'the job is saved once what the swap brought into plugins/ is removed, before anything is moved back' );
ss_assert_same( $rr_run['mu_before'], ss_repeat_tree( $rr_run['mu'] ), 'mu-plugins/ was put back before plugins/' );
// The worker had moved the sandbox's akismet back when it was killed: it has
// the name of the folder the swap brought in.
@rename( $rr_copy . '/akismet', $rr_plugins . '/akismet' );
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_run['job']['id'] !== $rr_started['id'], 'the next sync starts' );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'after the rollback was finished: plugins/ is as it was before the reset, links included' );
ss_assert_same( $rr_run['akismet'], @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'the folder that was already back is the sandbox\'s, not removed for having the name of one live delivered' );
ss_assert_same( $rr_run['mu_before'], ss_repeat_tree( $rr_run['mu'] ), 'and mu-plugins/ is untouched' );
ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_run['mu_copy'] ) && ! file_exists( $rr_run['sides']['old'] ) && ! file_exists( $rr_run['sides']['new'] ), 'no rollback copy and no side directory is left' );
ss_layout_forget_job( $rr_started );
ss_layout_engine_end( $rr_run );

ss_test_section( 'Rollback run again: clean-up of a sync whose worker stopped after it put everything back' );

// An ordinary sync fails after plugins/ and mu-plugins/ were activated, and is
// stored as failed. Its worker puts both back, and none of what it saved
// after that reached the database.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
ss_assert( $rr_made['before'] !== $rr_made['swapped'] && 'file live\'s akismet' === $rr_made['swapped']['plugins']['akismet/akismet.php'] && ! isset( $rr_made['swapped']['plugins']['legacy/legacy.php'] ), 'a sync swapped plugins/ and mu-plugins/ by their contents' );
call_user_func( $rr_worker( $rr_record ) );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'its worker puts both directories back as they were' );
Job::save( $rr_record );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of that sync goes through' );
ss_assert_same( null, Job::get(), 'and removes its record' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'plugins/ and mu-plugins/ keep every entry: nothing that was put back is removed a second time' );
ss_repeat_end( $rr_made );

// The same record met by a rollback: a directory that is already back is not counted.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
call_user_func( $rr_worker( $rr_record ) );
Job::save( $rr_record );
$rr_again = $rr_record;
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from the record stored before the first puts no directory back' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and changes nothing' );
ss_assert_same( array(), $rr_again['working_dirs'], 'the job holds no working directory after it' );
ss_repeat_end( $rr_made );

// The finalize step had deleted the rollback copies when the worker stopped:
// the directories hold what the sync brought in, and nothing to put back.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
ss_test_rmrf( $rr_made['copies']['plugins'] );
ss_test_rmrf( $rr_made['copies']['mu-plugins'] );
$rr_again = $rr_record;
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback that finds no rollback copy puts nothing back' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'and removes nothing: the directories keep what the sync brought in' );
$rr_state = $rr_record['working_dirs']['mu-plugins'];
ss_assert_same( true, ss_layout_runner( 'undo_content_swap' )->invoke( null, $rr_state['target'], $rr_state['backup'], $rr_state['left'], $rr_state['promoted'] ), 'the undo of a swap, given no rollback copy, has nothing to put back' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'and removes nothing either' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a worker stopped between removing what the swap brought in and moving the copy back' );

// The record is of a job that still reads as running, as a failure with no
// database swap leaves it. The worker holds the job as failed.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = $rr_made['job'];
$rr_failed = $rr_record;
$rr_failed['status'] = Job::S_FAILED;
$rr_failed['error']  = 'A later step failed.';
Job::log( $rr_failed, 'FAILED: A later step failed.' );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_cleared = ss_repeat_mu_cleared( $rr_made );
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_failed ), $rr_cleared );
ss_assert( $rr_stopped, 'the job is saved once what the swap brought into mu-plugins/ is removed, before anything is moved back' );
ss_assert_same( array(), ss_repeat_tree( $rr_mu ), 'at that save mu-plugins/ holds nothing' );
ss_assert_same( $rr_made['before']['mu-plugins'], ss_repeat_tree( $rr_mu_copy ), 'and its rollback copy holds every entry' );
$rr_stored = Job::get();
$rr_state  = is_array( $rr_stored ) ? $rr_stored['working_dirs']['mu-plugins'] : array();
$rr_expect = $rr_record;
$rr_expect['working_dirs']['mu-plugins'] = $rr_state;
ss_assert_same( $rr_expect, $rr_stored, 'that save changes the state of mu-plugins/ in the stored record and nothing else: the record still reads as running, with its steps and its cursor as stored' );
ss_assert( $rr_state !== $rr_record['working_dirs']['mu-plugins'] && array_intersect_key( $rr_state, $rr_record['working_dirs']['mu-plugins'] ) === $rr_record['working_dirs']['mu-plugins'], 'the state says one thing more: what the swap brought in is removed' );
// A rollback from that record finishes the restore.
Job::release_slice_lock();
$rr_again = Job::get();
ss_assert_same( 2, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from that record puts both directories back' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ) && ! file_exists( $rr_made['copies']['plugins'] ), 'and the rollback copies are consumed' );
ss_assert( empty( $rr_again['rollback_incomplete'] ), 'nothing is reported as not put back' );
ss_repeat_end( $rr_made );

// The same stop, met by clean-up.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_record  = ss_repeat_failed( $rr_made['job'] );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_cleared = ss_repeat_mu_cleared( $rr_made );
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), $rr_cleared );
ss_assert( $rr_stopped, 'a worker is stopped at the same save' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of that sync goes through' );
ss_assert_same( null, Job::get(), 'and removes its record' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'after it finished the restore: both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ) && ! file_exists( $rr_made['copies']['plugins'] ), 'with no rollback copy left' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a worker stopped part way through moving the copy back' );

// The worker had moved the loader back when it was killed. The swap had
// brought in a loader of that name.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_record  = ss_repeat_failed( $rr_made['job'] );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_cleared = ss_repeat_mu_cleared( $rr_made );
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), $rr_cleared );
ss_assert( $rr_stopped, 'a worker is stopped once what the swap brought in is removed' );
@rename( $rr_mu_copy . '/sandbox-sync.php', $rr_mu . '/sandbox-sync.php' );
ss_assert_same( array( 'sandbox-sync.php' => 'file the sandbox\'s loader' ), ss_repeat_tree( $rr_mu ), 'it had moved one entry back: the sandbox\'s loader, under the name of live\'s' );
Job::release_slice_lock();
$rr_again = Job::get();
ss_assert_same( 2, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from the stored record puts both directories back' );
ss_assert_same( 'the sandbox\'s loader', @file_get_contents( $rr_mu . '/sandbox-sync.php' ), 'the entry that was already back stays: it is not removed for having the name of one the swap brought in' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and the rest of the copy is moved back: both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ) && empty( $rr_again['rollback_incomplete'] ), 'the rollback copy is consumed, and nothing is reported as not put back' );
ss_repeat_end( $rr_made );

// The same stop in a sync whose record still reads as running, long without
// a heartbeat: the next start takes the job over and finishes the restore.
$rr_made               = ss_repeat_swapped( $rr_root );
$rr_record             = $rr_made['job'];
$rr_record['heartbeat'] = $rr_record['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $rr_record );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), ss_repeat_mu_cleared( $rr_made ) );
@rename( $rr_mu_copy . '/sandbox-sync.php', $rr_mu . '/sandbox-sync.php' );
ss_assert( $rr_stopped && Job::is_active( Job::get() ), 'a worker is stopped at the same point, and the record still reads as running' );
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'the next sync starts over it' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'after the takeover finished the restore: both directories are as they were before the sync, the entry that was already back included' );
ss_assert( ! file_exists( $rr_mu_copy ) && ! file_exists( $rr_made['copies']['plugins'] ), 'with no rollback copy left' );
ss_layout_forget_job( $rr_started );
ss_repeat_end( $rr_made );

// Everything was back and only the empty copy was left to delete.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_record  = ss_repeat_failed( $rr_made['job'] );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_cleared = ss_repeat_mu_cleared( $rr_made );
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), $rr_cleared );
foreach ( array( 'own-mu.php', 'sandbox-sync', 'sandbox-sync.php' ) as $rr_name ) {
	@rename( $rr_mu_copy . '/' . $rr_name, $rr_mu . '/' . $rr_name );
}
ss_assert( $rr_stopped && array() === ss_repeat_tree( $rr_mu_copy ), 'a worker is stopped with every entry moved back and the empty copy still there' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of that sync goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and leaves both directories as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ), 'with the empty copy removed' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a cancellation whose worker stopped part way' );

// A sync with no database swap is cancelled after its directories were
// activated. The worker that carries the cancellation out is killed once it
// has removed what the swap brought into mu-plugins/.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_cleared = ss_repeat_mu_cleared( $rr_made );
Job::request_cancel( $rr_made['job']['id'] );
$rr_stopped = ss_repeat_stopped(
	function () {
		Sync_Runner::process_slice();
	},
	$rr_cleared
);
ss_assert( $rr_stopped, 'the worker that cancels the sync is stopped while it puts mu-plugins/ back' );
$rr_stored = Job::get();
ss_assert( Job::is_active( $rr_stored ) && Job::is_cancel_requested( $rr_made['job']['id'] ), 'the stored record still reads as running, with the cancellation requested' );
@rename( $rr_mu_copy . '/sandbox-sync.php', $rr_mu . '/sandbox-sync.php' );
delete_option( Job::SLICE_LOCK );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_CANCELLED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next slice carries the cancellation out' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and finishes the restore: both directories are as they were before the sync' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && Job::S_CANCELLED === $rr_stored['status'] && array() === $rr_stored['working_dirs'] && ! Job::is_cancel_requested( $rr_made['job']['id'] ), 'the stored record is of a cancelled job with no working directory' );
ss_assert( ! file_exists( $rr_mu_copy ) && ! file_exists( $rr_made['copies']['plugins'] ), 'and no rollback copy is left' );
ss_repeat_end( $rr_made );

// The worker that carries the cancellation out is killed later: it had put
// both directories back and cleared the request, and had not saved the job.
// The stored record reads as running, with no cancellation requested.
$rr_made = ss_repeat_swapped( $rr_root );
Job::request_cancel( $rr_made['job']['id'] );
$rr_killed_at_clear              = new SS_Repeat_Killed_At_Delete();
$rr_killed_at_clear->name        = Job::CANCEL_OPT;
$GLOBALS['ss_test_option_store'] = $rr_killed_at_clear;
$rr_stopped                      = false;
try {
	Sync_Runner::process_slice();
} catch ( SS_Repeat_Worker_Stopped $rr_kill ) {
	$rr_stopped = true;
} finally {
	unset( $GLOBALS['ss_test_option_store'] );
}
$rr_stored = Job::get();
ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && ! Job::is_cancel_requested( $rr_made['job']['id'] ) && ! empty( $rr_stored['working_dirs'] ), 'the worker is killed once the request is cleared: the stored record reads as running, with its directories still listed and no cancellation requested' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are back already' );
delete_option( Job::SLICE_LOCK );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_CANCELLED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next slice runs no step of that job: it ends the cancellation' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && Job::S_CANCELLED === $rr_stored['status'] && array() === $rr_stored['working_dirs'] && ! isset( $rr_stored['rolling_back'] ), 'the stored record is of a cancelled job with no working directory' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories stay as they were before the sync' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a slice takes the cancellation while Cancel still waits on live' );

// Cancel stores its request, then tells live, which can take seconds. A
// sync with no database swap, its directories activated and a transfer
// session open, so that live is told.
$rr_cancel_fixture = function () use ( $rr_root ) {
	$made                 = ss_repeat_swapped( $rr_root );
	$job                  = $made['job'];
	$job['options']['db'] = false;
	$job['steps']         = array( Job::make_step( 'finalize', 'Finalize' ) );
	$job['current']       = 0;
	Job::save( $job );
	$made['job'] = $job;
	update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
	return $made;
};

// A slice takes the cancellation during that wait. It notes that the
// directories are being put back, removes what the swap brought into
// mu-plugins/, notes that too, moves the sandbox's loader back and is killed.
$rr_made    = call_user_func( $rr_cancel_fixture );
$rr_mu      = $rr_made['mu'];
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_stopped = false;
$rr_told   = 0;
$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_told, &$rr_stopped, $rr_made, $rr_mu, $rr_mu_copy ) {
	// The first request is the one Cancel sends.
	if ( 1 === ++$rr_told ) {
		$rr_stopped = ss_repeat_stopped(
			function () {
				Sync_Runner::process_slice();
			},
			ss_repeat_mu_cleared( $rr_made )
		);
		@rename( $rr_mu_copy . '/sandbox-sync.php', $rr_mu . '/sandbox-sync.php' );
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_cancelled = Sync_Runner::cancel_job();
$rr_stored    = Job::get();
ss_assert( $rr_stopped && 'the sandbox\'s loader' === @file_get_contents( $rr_mu . '/sandbox-sync.php' ), 'a slice takes the cancellation while Cancel waits on live, and is killed with the sandbox\'s loader moved back' );
ss_assert( Job::is_active( $rr_stored ) && ! empty( $rr_stored['rolling_back']['cancelled'] ) && ! empty( $rr_stored['working_dirs']['mu-plugins']['swap_cleared'] ), 'once Cancel returns, the stored record still holds what that slice noted: the directories are being put back, and what the swap brought into mu-plugins/ is removed' );
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['cancel_requested'] ) && 0 === strpos( (string) end( $rr_stored['log'] )[1], 'Cancellation requested locally' ), 'beside what Cancel itself notes: the request, and its line in the log' );
ss_assert_same( $rr_stored, $rr_cancelled, 'Cancel returns the record as it is stored' );
ss_repeat_live_answers();
delete_option( Job::SLICE_LOCK );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_CANCELLED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next slice carries the cancellation out' );
ss_assert_same( 'the sandbox\'s loader', @file_get_contents( $rr_mu . '/sandbox-sync.php' ), 'the loader that was already back is not removed for having the name of the one the swap brought in' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ) && ! file_exists( $rr_made['copies']['plugins'] ), 'with no rollback copy left' );
ss_repeat_end( $rr_made );

// A slice carries the whole cancellation out during that wait: the job is
// stored as cancelled, with its directories back. Cancel writes nothing
// over that record, and no later slice runs a step of the job.
$rr_made   = call_user_func( $rr_cancel_fixture );
$rr_during = null;
$rr_told  = 0;
$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_told, &$rr_during ) {
	if ( 1 === ++$rr_told ) {
		$rr_during = Sync_Runner::process_slice();
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_cancelled = Sync_Runner::cancel_job();
$rr_stored    = Job::get();
ss_assert( is_array( $rr_during ) && Job::S_CANCELLED === $rr_during['status'] && ss_repeat_now( $rr_made ) === $rr_made['before'], 'a slice carries the cancellation out while Cancel waits on live: the job is cancelled and both directories are back' );
ss_assert_same( $rr_during, $rr_stored, 'once Cancel returns, the stored record is the one that slice saved: the job does not read as running again' );
ss_assert_same( $rr_stored, $rr_cancelled, 'and Cancel returns that record' );
ss_repeat_live_answers();
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_CANCELLED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next poll finds the job cancelled, and runs no step of it' );
ss_assert_same( array( Job::S_CANCELLED ), ss_repeat_reported( $rr_made['job']['id'] ), 'the history holds that sync once, as cancelled' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories stay as they were before the sync' );
ss_repeat_end( $rr_made );

// With no slice in between, Cancel notes its request in the stored record.
$rr_made = call_user_func( $rr_cancel_fixture );
$GLOBALS['ss_test_remote_post'] = function () {
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_before    = Job::get();
$rr_cancelled = Sync_Runner::cancel_job();
$rr_stored    = Job::get();
ss_assert( Job::is_active( $rr_stored ) && ! empty( $rr_stored['cancel_requested'] ) && Job::is_cancel_requested( $rr_made['job']['id'] ) && $rr_stored === $rr_cancelled, 'a cancellation no slice has taken yet is requested, and noted in the stored record, which Cancel returns' );
$rr_expect                     = $rr_before;
$rr_expect['cancel_requested'] = true;
$rr_expect['log'][]            = end( $rr_stored['log'] );
ss_assert( $rr_expect === $rr_stored && false !== strpos( (string) end( $rr_stored['log'] )[1], 'the live abort signal was not acknowledged (Live did not answer.)' ), 'with one line in its log, which says live did not acknowledge, and nothing else changed' );
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a swap that was cut off, then a rollback that was cut off' );

// Live is asked nothing here.
$GLOBALS['ss_test_remote_get'] = null;

// The job never resumed: its rollback puts back a swap the worker did not
// finish. That rollback is stopped once it has removed the one entry the swap
// had brought in.
$rr_cut     = ss_repeat_cut_swap( $rr_root );
$rr_plugins = $rr_cut['plugins'];
$rr_copy    = $rr_cut['copy'];
$rr_cleared = ss_repeat_cut_cleared( $rr_cut );
$rr_failed  = $rr_cut['job'];
$rr_failed['status'] = Job::S_FAILED;
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_failed ), $rr_cleared );
ss_assert( $rr_stopped, 'the job is saved once the entry the cut-off swap had brought in is removed, before anything is moved back' );
$rr_stored = Job::get();
$rr_state  = is_array( $rr_stored ) ? $rr_stored['working_dirs']['plugins'] : array();
$rr_expect = $rr_cut['job'];
$rr_expect['working_dirs']['plugins'] = $rr_state;
ss_assert_same( $rr_expect, $rr_stored, 'that save changes the state of plugins/ in the stored record and nothing else' );
Job::release_slice_lock();
$rr_again = Job::get();
ss_assert_same( 1, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from that record puts plugins/ back' );
ss_assert_same( $rr_cut['before'], ss_repeat_tree( $rr_plugins ), 'as it was before the swap: the entries moved away are back, and nothing of live\'s is left' );
ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_cut['stage'] ) && empty( $rr_again['rollback_incomplete'] ), 'the rollback copy and the stage are gone, and nothing is reported as not put back' );
ss_repeat_end( $rr_cut );

// The rollback had moved the sandbox's "a" back when it was killed: live's
// "a" is the entry the swap had brought in.
$rr_cut     = ss_repeat_cut_swap( $rr_root );
$rr_plugins = $rr_cut['plugins'];
$rr_copy    = $rr_cut['copy'];
$rr_cleared = ss_repeat_cut_cleared( $rr_cut );
$rr_failed  = $rr_cut['job'];
$rr_failed['status'] = Job::S_FAILED;
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_failed ), $rr_cleared );
@rename( $rr_copy . '/a', $rr_plugins . '/a' );
ss_assert( $rr_stopped && 'the sandbox\'s a' === @file_get_contents( $rr_plugins . '/a/a.php' ), 'a rollback is stopped with one entry moved back, under the name of the entry the swap had brought in' );
Job::release_slice_lock();
$rr_again = Job::get();
ss_assert_same( 1, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from the stored record puts plugins/ back' );
ss_assert_same( 'the sandbox\'s a', @file_get_contents( $rr_plugins . '/a/a.php' ), 'the entry that was already back stays' );
ss_assert_same( $rr_cut['before'], ss_repeat_tree( $rr_plugins ), 'and plugins/ is as it was before the swap' );
ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_cut['stage'] ), 'the rollback copy and the stage are gone' );
ss_repeat_end( $rr_cut );

// The job resumed instead: its activation step puts the swap back, and is
// stopped at the same point. The step that runs next finishes.
$rr_cut     = ss_repeat_cut_swap( $rr_root );
$rr_plugins = $rr_cut['plugins'];
$rr_copy    = $rr_cut['copy'];
$rr_cleared = ss_repeat_cut_cleared( $rr_cut );
$rr_resumed = $rr_cut['job'];
$rr_stopped = ss_repeat_stopped(
	function () use ( $rr_activate, $rr_resumed ) {
		$rr_activate->invokeArgs( null, array( &$rr_resumed, 'plugins' ) );
	},
	$rr_cleared
);
@rename( $rr_copy . '/a', $rr_plugins . '/a' );
ss_assert( $rr_stopped && 'the sandbox\'s a' === @file_get_contents( $rr_plugins . '/a/a.php' ), 'the activation step that puts a cut-off swap back is stopped with one entry moved back' );
$rr_resumed = Job::get();
$rr_result  = $rr_activate->invokeArgs( null, array( &$rr_resumed, 'plugins' ) );
ss_assert_same( 'swap_interrupted', ss_layout_code( $rr_result ), 'the step that runs again reports the interrupted swap' );
ss_assert( is_wp_error( $rr_result ) && false !== strpos( $rr_result->get_error_message(), 'The previous entries were put back.' ), 'and says the previous entries were put back' );
$rr_info = \SandboxSync\Error_Info::from_wp_error( $rr_result );
ss_assert( 1 === substr_count( $rr_info['message'] . ' ' . $rr_info['remediation'], 'the sync again' ) && 0 === strpos( $rr_info['remediation'], 'Start the sync again.' ), 'shown with its next step, it says once to start the sync again' );
ss_assert_same( $rr_cut['before'], ss_repeat_tree( $rr_plugins ), 'plugins/ is as it was before the swap, the entry that was already back included' );
ss_assert( ! file_exists( $rr_copy ) && empty( $rr_resumed['rollback_incomplete'] ), 'the rollback copy is consumed, and nothing is reported as not put back' );
$rr_stored = Job::get();
$rr_expect = $rr_cut['job']['working_dirs']['plugins'];
unset( $rr_expect['swap_started'] );
ss_assert_same( $rr_expect, is_array( $rr_stored ) ? $rr_stored['working_dirs']['plugins'] : null, 'the stored state of plugins/ says nothing more of the swap or of putting it back' );
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_resumed ) ), 'the rollback of the job that failed there has no directory to put back' );
ss_assert( $rr_cut['before'] === ss_repeat_tree( $rr_plugins ) && ! file_exists( $rr_cut['stage'] ), 'it leaves plugins/ as it is and removes the stage' );
ss_repeat_end( $rr_cut );

ss_test_section( 'Rollback run again: a swap that fails and is stopped while it puts the entries back' );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused rename below happens there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	$rr_asked = 0;
	ss_layout_engine_live( $rr_answer, $rr_root . '/live', $rr_asked );
	$rr_run     = ss_layout_engine_plan( $rr_root, $rr_answer, array( 'ops' => $rr_ops ) );
	$rr_job     = $rr_run['job'];
	$rr_plugins = $rr_run['plugins'];
	$rr_copy    = $rr_run['backup'];
	$rr_akismet = file_get_contents( $rr_plugins . '/akismet/akismet.php' );
	// The first staged folder is promoted, the second refuses to move: a
	// read-only directory cannot change parents. The swap then puts back what
	// it had moved, and the worker is killed once live's folder is removed.
	chmod( $rr_run['stage'] . '/to-folder', 0555 );
	try {
		$rr_stopped = ss_repeat_stopped(
			function () use ( $rr_activate, $rr_job ) {
				$rr_activate->invokeArgs( null, array( &$rr_job, 'plugins' ) );
			},
			function () use ( $rr_plugins, $rr_copy ) {
				clearstatcache( true );
				return ! file_exists( $rr_plugins . '/akismet' ) && is_file( $rr_copy . '/akismet/akismet.php' );
			}
		);
	} finally {
		chmod( $rr_run['stage'] . '/to-folder', 0755 );
	}
	ss_assert( $rr_stopped, 'a swap that fails saves the job once what it had brought in is removed, before it moves anything back' );
	@rename( $rr_copy . '/akismet', $rr_plugins . '/akismet' );
	$rr_job    = Job::get();
	$rr_result = $rr_activate->invokeArgs( null, array( &$rr_job, 'plugins' ) );
	ss_assert_same( 'swap_interrupted', ss_layout_code( $rr_result ), 'the step that runs again finds the swap interrupted' );
	ss_assert_same( $rr_akismet, @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'the sandbox\'s folder that was already back stays: it has the name of the folder the swap had brought in' );
	ss_assert( ! file_exists( $rr_copy ), 'and the rollback copy is consumed' );
	$rr_job['status'] = Job::S_FAILED;
	$rr_rollback->invokeArgs( null, array( &$rr_job ) );
	ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_plugins ), 'the rollback of the job then puts the links back: plugins/ is as it was before the reset' );
	ss_assert_same( $rr_akismet, @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'with the sandbox\'s own files' );
	ss_layout_engine_end( $rr_run );

	// The same failing swap, left to finish putting the entries back.
	$rr_asked = 0;
	ss_layout_engine_live( $rr_answer, $rr_root . '/live', $rr_asked );
	$rr_run    = ss_layout_engine_plan( $rr_root, $rr_answer, array( 'ops' => $rr_ops ) );
	$rr_job    = $rr_run['job'];
	$rr_before = $rr_job['working_dirs']['plugins'];
	chmod( $rr_run['stage'] . '/to-folder', 0555 );
	try {
		$rr_result = $rr_activate->invokeArgs( null, array( &$rr_job, 'plugins' ) );
	} finally {
		chmod( $rr_run['stage'] . '/to-folder', 0755 );
	}
	ss_assert_same( 'file_activate', ss_layout_code( $rr_result ), 'a swap that cannot promote every staged entry fails' );
	ss_assert_same( $rr_akismet, @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ), 'after it put back what it had moved away' );
	$rr_stored = Job::get();
	ss_assert_same( array( 'left', 'promoted' ), is_array( $rr_stored ) ? array_keys( array_diff_key( $rr_stored['working_dirs']['plugins'], $rr_before ) ) : null, 'the stored state of plugins/ holds what the swap noted before it started, and nothing of the swap or of putting it back' );
	$rr_rollback->invokeArgs( null, array( &$rr_job ) );
	ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'and the rollback of the job leaves plugins/ as it was before the reset' );
	ss_layout_engine_end( $rr_run );
}

ss_test_section( 'Rollback run again: a swap that starts after an undo' );

// The state of a directory says an undo had removed what a swap brought in.
// A swap that starts after it is a new one, and its rollback undoes it whole.
$rr_asked = 0;
ss_layout_engine_live( $rr_answer, $rr_root . '/live', $rr_asked );
$rr_run     = ss_layout_engine_plan( $rr_root, $rr_answer, array( 'ops' => $rr_ops ) );
$rr_job     = $rr_run['job'];
$rr_akismet = file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' );
$rr_job['working_dirs']['plugins']['swap_cleared'] = true;
Job::save( $rr_job );
$rr_result = $rr_activate->invokeArgs( null, array( &$rr_job, 'plugins' ) );
ss_assert( is_array( $rr_result ) && 'live\'s akismet' === @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ), 'a directory whose state carries the note of an earlier undo is activated' );
ss_assert_same( 2, $rr_rollback->invokeArgs( null, array( &$rr_job ) ), 'the rollback of that job puts the content and the links back' );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'plugins/ is as it was: what the swap brought in is removed' );
ss_assert_same( $rr_akismet, @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ), 'and the sandbox\'s own files are back' );
ss_assert( ! file_exists( $rr_run['backup'] ) && empty( $rr_job['rollback_incomplete'] ), 'the rollback copy is consumed, and nothing is reported as not put back' );
ss_layout_engine_end( $rr_run );
$GLOBALS['ss_test_remote_get'] = null;

ss_test_section( 'Rollback run again: a record written before this release' );

// The release before this one noted what a swap promoted, and nothing about
// a rollback under way. Its record rolls back as it did.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
ss_repeat_put( $rr_made['plugins'], array( 'after-swap/after-swap.php' => 'installed after the swap' ) );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of a failed sync of the earlier release goes through' );
ss_assert_same( $rr_made['before']['mu-plugins'], ss_repeat_tree( $rr_made['mu'] ), 'mu-plugins/ is put back as it was' );
$rr_expect = $rr_made['before']['plugins'] + array( 'after-swap/after-swap.php' => 'file installed after the swap' );
ksort( $rr_expect, SORT_STRING );
ss_assert_same( $rr_expect, ss_repeat_tree( $rr_made['plugins'] ), 'and so is plugins/, around the plugin installed after the swap' );
ss_repeat_end( $rr_made );

// An older release did not note what a swap promoted either: its rollback
// removes every entry the swap did not leave in place.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = $rr_made['job'];
unset( $rr_record['working_dirs']['plugins']['promoted'], $rr_record['working_dirs']['mu-plugins']['promoted'] );
$rr_record = ss_repeat_failed( $rr_record );
ss_repeat_put( $rr_made['plugins'], array( 'after-swap/after-swap.php' => 'installed after the swap' ) );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of a failed sync whose record names no promoted entry goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are put back, and every entry the swap did not leave in place is removed, as before' );
ss_repeat_end( $rr_made );

// The worker of that release had put both directories back and stopped
// before it saved the job. Nothing may be removed then: with no list of what
// was promoted, a second pass would empty both directories.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = $rr_made['job'];
unset( $rr_record['working_dirs']['plugins']['promoted'], $rr_record['working_dirs']['mu-plugins']['promoted'] );
$rr_record = ss_repeat_failed( $rr_record );
call_user_func( $rr_worker( $rr_record ) );
Job::save( $rr_record );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'a worker put both directories of such a sync back' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up from the record stored before that goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and removes nothing: both directories keep every entry' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a directory that was renamed into place' );

// No synced directory is activated by renaming it today. A record that says
// one was is put back by renaming its rollback copy over it, once.
$rr_renamed = $rr_root . '/renamed';
ss_repeat_put( $rr_renamed . '/languages', array( 'fr.mo' => 'what the sync brought in' ) );
ss_repeat_put( $rr_renamed . '/.bak-languages', array( 'fr.mo' => 'what the sandbox had' ) );
$rr_job = array(
	'id'           => 'unitrenamedback',
	'working_dirs' => array(
		'languages' => array(
			'target'     => $rr_renamed . '/languages',
			'stage'      => $rr_renamed . '/.stage-languages',
			'backup'     => $rr_renamed . '/.bak-languages',
			'activated'  => true,
			'had_target' => true,
		),
	),
);
$rr_again = $rr_job;
ss_assert_same( 1, $rr_rollback->invokeArgs( null, array( &$rr_job ) ), 'a directory renamed into place is rolled back' );
ss_assert( 'what the sandbox had' === @file_get_contents( $rr_renamed . '/languages/fr.mo' ) && ! file_exists( $rr_renamed . '/.bak-languages' ), 'by renaming its rollback copy over it' );
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback run again from the record stored before the first puts nothing back' );
ss_assert_same( 'what the sandbox had', @file_get_contents( $rr_renamed . '/languages/fr.mo' ), 'and does not delete the directory that is already back' );
ss_test_rmrf( $rr_renamed );

ss_test_section( 'Rollback run again: a start over a failed sync whose rollback was cut off' );

// A sync with a database swap is stored as failed before its directories are
// put back. Its worker is killed once it has removed what the swap brought
// into mu-plugins/. The record is not of a running job, so the next start
// takes nothing over: it finishes the restore before it replaces the record.
foreach ( array( 'an ordinary sync' => false, 'a reset that had no link to change' => true ) as $rr_what => $rr_is_reset ) {
	$rr_made   = ss_repeat_swapped( $rr_root );
	$rr_record = $rr_made['job'];
	if ( $rr_is_reset ) {
		$rr_record['reset'] = true;
	}
	$rr_record  = ss_repeat_failed( $rr_record );
	$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), ss_repeat_mu_cleared( $rr_made ) );
	$rr_stored  = Job::get();
	ss_assert( $rr_stopped && is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && empty( $rr_stored['reset_links'] ), "{$rr_what}: the rollback of a job stored as failed is cut off, and its record holds no journal of links" );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], "{$rr_what}: the next sync starts" );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_what}: after the start finished the restore: both directories are as they were before the sync" );
	ss_assert( ! file_exists( $rr_made['copies']['mu-plugins'] ) && ! file_exists( $rr_made['copies']['plugins'] ), "{$rr_what}: no rollback copy is left for the new record to leave behind" );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );
}

// The start that takes a stale running job over stores it as failed first.
// It is killed in the rollback itself, and Start is pressed again.
$rr_made                = ss_repeat_swapped( $rr_root );
$rr_record              = $rr_made['job'];
$rr_record['heartbeat'] = $rr_record['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $rr_record );
$rr_stopped = ss_repeat_stopped(
	function () use ( $rr_page_start ) {
		Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	},
	ss_repeat_mu_cleared( $rr_made )
);
$rr_stored  = Job::get();
ss_assert( $rr_stopped && is_array( $rr_stored ) && $rr_made['job']['id'] === $rr_stored['id'] && Job::S_FAILED === $rr_stored['status'], 'a start that takes a stale job over is killed while it puts mu-plugins/ back, with the job stored as failed' );
Job::release_slice_lock();
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'the start pressed again goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'after it finished the restore: both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_made['copies']['mu-plugins'] ) && ! file_exists( $rr_made['copies']['plugins'] ), 'with no rollback copy left' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// An entry that cannot be put back: someone created a file under the name of
// one the rollback copy still holds. Nothing starts while the copy holds it.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_record  = ss_repeat_failed( $rr_made['job'] );
$rr_mu_copy = $rr_made['copies']['mu-plugins'];
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_record ), ss_repeat_mu_cleared( $rr_made ) );
file_put_contents( $rr_made['mu'] . '/own-mu.php', 'created since' );
$rr_refused = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'a start is refused while the sync before it holds an entry it cannot put back' );
ss_assert( is_wp_error( $rr_refused ) && false !== strpos( $rr_refused->get_error_message(), 'mu-plugins/' ) && false !== strpos( $rr_refused->get_error_message(), $rr_mu_copy ) && false === strpos( $rr_refused->get_error_message(), $rr_made['copies']['plugins'] ), 'the refusal names the directory and the rollback copy that holds the entry, and no directory that is back' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && $rr_made['job']['id'] === $rr_stored['id'] && Job::S_FAILED === $rr_stored['status'], 'the record of that sync is not replaced' );
ss_assert_same( array( 'mu-plugins' ), is_array( $rr_stored ) ? array_keys( $rr_stored['working_dirs'] ) : null, 'and still lists the directory that is not back, and that one alone' );
ss_assert( 'a file only the sandbox has' === @file_get_contents( $rr_mu_copy . '/own-mu.php' ) && 'created since' === @file_get_contents( $rr_made['mu'] . '/own-mu.php' ), 'the entry stays in the rollback copy, and the file that holds its name is untouched' );
ss_assert_same( array( 'own-mu.php' => 'file a file only the sandbox has' ), ss_repeat_tree( $rr_mu_copy ), 'it is the one entry left in the copy: the move back went on past it' );
ss_assert( 'the sandbox\'s loader' === @file_get_contents( $rr_made['mu'] . '/sandbox-sync.php' ) && 'the sandbox\'s copy of this plugin' === @file_get_contents( $rr_made['mu'] . '/sandbox-sync/core.php' ), 'this plugin is back in mu-plugins/, loader and folder: nothing holds their names' );
ss_assert( is_wp_error( $rr_refused ) && false !== strpos( $rr_refused->get_error_message(), 'In the way there, under the same name: own-mu.php.' ), 'the refusal names the file that is in the way' );
ss_assert_same( $rr_made['before']['plugins'], ss_repeat_tree( $rr_made['plugins'] ), 'plugins/ was put back' );
ss_assert_same( 'rollback_incomplete', ss_layout_code( Sync_Runner::start_job( $rr_page_start, false, 1, 'page' ) ), 'a second start is refused the same way' );
// The person takes the file out of the way.
unlink( $rr_made['mu'] . '/own-mu.php' );
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the name is free, the next start goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_mu_copy ), 'with the rollback copy consumed' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// A sync that had finished is not rolled back by a start: its record says
// done, or says failed with a database swap that was made final.
foreach ( array( 'reads as done' => array( 'status' => Job::S_DONE ), 'reads as failed after its database swap was made final' => array( 'status' => Job::S_FAILED, 'db_swap' => array( 'state' => 'finalized' ) ) ) as $rr_what => $rr_fields ) {
	$rr_made = ss_repeat_swapped( $rr_root );
	Job::save( array_merge( $rr_made['job'], $rr_fields ) );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['swapped'] === ss_repeat_now( $rr_made ), "a start over a record that {$rr_what} puts no directory back" );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );
}

// A start and a clean-up put the directories of such a sync back inside the
// request that asked for them, and a large directory takes a while. Ended by
// the time limit of the request, or with the browser that sent it, either
// would stop part way with the lease still taken.
$rr_requests = array(
	'a start'    => function () use ( $rr_page_start ) {
		return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	},
	'a clean-up' => function () {
		return Sync_Runner::cleanup();
	},
);
foreach ( $rr_requests as $rr_what => $rr_request ) {
	$rr_made         = ss_repeat_swapped( $rr_root );
	$rr_record       = ss_repeat_failed( $rr_made['job'] );
	$rr_abort_before = (bool) ignore_user_abort();
	// As in a page request: a time limit, and a browser whose leaving ends it.
	set_time_limit( 300 );
	ignore_user_abort( false );
	list( $rr_returned, $rr_ran, $rr_limits ) = ss_repeat_interleaved(
		$rr_request,
		'save',
		ss_repeat_mu_cleared( $rr_made ),
		function () {
			return array( (string) ini_get( 'max_execution_time' ), (bool) ignore_user_abort() );
		}
	);
	// The suite runs with no time limit.
	set_time_limit( 0 );
	ignore_user_abort( $rr_abort_before );
	ss_assert( $rr_ran && ! is_wp_error( $rr_returned ), "{$rr_what} over a failed sync puts mu-plugins/ back" );
	ss_assert_same( array( '0', true ), $rr_limits, "{$rr_what}: while it does, the request has no time limit and does not end with the browser that sent it" );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_what}: both directories are as they were before the sync" );
	ss_layout_forget_job( is_array( $rr_returned ) ? $rr_returned : null );
	ss_repeat_end( $rr_made );
}

ss_test_section( 'Rollback run again: a failed step of a sync with no database swap, whose worker stopped in the rollback' );

// Nothing stores such a job as failed before its directories are put back:
// the worker holds the failure in memory. It is killed once it has removed
// what the swap brought into mu-plugins/.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_failing_finalize( $rr_made );
$rr_stopped = ss_repeat_stopped(
	function () {
		Sync_Runner::process_slice();
	},
	ss_repeat_mu_cleared( $rr_made )
);
$rr_stored  = Job::get();
ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && 'running' === $rr_stored['steps'][0]['status'], 'the worker whose finalize step failed is killed while it puts mu-plugins/ back, and the stored record still reads as running, on that step' );
ss_assert_same( array(), ss_repeat_tree( $rr_made['mu'] ), 'mu-plugins/ holds nothing at that point: every entry is in the rollback copy' );
// Live answers again: run forward, the finalize step would pass.
ss_repeat_live_answers();
delete_option( Job::SLICE_LOCK );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_FAILED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next slice does not run the step again: the job ends failed' );
ss_assert( is_array( $rr_sliced ) && false !== strpos( (string) $rr_sliced['error'], 'Live did not answer.' ) && 'failed' === $rr_sliced['steps'][0]['status'], 'with the error of the step that failed' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and the restore is finished: both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_made['copies']['mu-plugins'] ) && ! file_exists( $rr_made['copies']['plugins'] ), 'the rollback copies are consumed, not deleted with entries in them' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && array() === $rr_stored['working_dirs'] && ! isset( $rr_stored['rolling_back'] ), 'the stored record is of a failed job with no working directory, and says nothing more of a rollback under way' );
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// The last report the history holds for one job.
$rr_last_report = function ( $job_id ) {
	$last = null;
	foreach ( (array) get_option( Sync_Runner::OPT_HISTORY, array() ) as $report ) {
		if ( is_array( $report ) && isset( $report['job_id'] ) && $job_id === $report['job_id'] ) {
			$last = $report;
		}
	}
	return $last;
};

// The page shows such a job as running, on the step that failed, and Cancel
// is pressed. The job was failing before that: the slice that ends it stores
// it as failed, with the error of the step, not as cancelled with no error.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_failing_finalize( $rr_made );
$rr_stopped = ss_repeat_stopped(
	function () {
		Sync_Runner::process_slice();
	},
	ss_repeat_mu_cleared( $rr_made )
);
$rr_stored  = Job::get();
ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && isset( $rr_stored['rolling_back']['cancelled'] ) && false === $rr_stored['rolling_back']['cancelled'], 'the stored record of a job killed while it failed reads as running, and notes that its directories are being put back for a failure' );
ss_repeat_live_answers();
Job::request_cancel( $rr_made['job']['id'] );
delete_option( Job::SLICE_LOCK );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_FAILED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'a cancellation requested after that does not make the failure a cancellation: the next slice ends the job as failed' );
ss_assert( is_array( $rr_sliced ) && false !== strpos( (string) $rr_sliced['error'], 'Live did not answer.' ) && isset( $rr_sliced['error_info']['code'] ) && 'http_request_failed' === $rr_sliced['error_info']['code'] && 'failed' === $rr_sliced['steps'][0]['status'], 'with the error of the step that failed, and what that error says to do' );
$rr_report = call_user_func( $rr_last_report, $rr_made['job']['id'] );
ss_assert_same( array( Job::S_FAILED ), ss_repeat_reported( $rr_made['job']['id'] ), 'the history holds that sync once, as failed' );
ss_assert( is_array( $rr_report ) && false !== strpos( (string) $rr_report['error'], 'Live did not answer.' ) && isset( $rr_report['error_info']['code'] ) && 'http_request_failed' === $rr_report['error_info']['code'], 'with the same error' );
ss_assert_same( false, Job::is_cancel_requested( $rr_made['job']['id'] ), 'the request to cancel is not left standing for a job that ended' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
ss_repeat_end( $rr_made );

// Nobody comes back to such a job for half an hour, and Start is pressed. The
// start takes the job over and stores it as failed: with the error of the
// step, which says more than that the job was abandoned.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_failing_finalize( $rr_made );
$rr_stopped = ss_repeat_stopped(
	function () {
		Sync_Runner::process_slice();
	},
	ss_repeat_mu_cleared( $rr_made )
);
ss_repeat_live_answers();
delete_option( Job::SLICE_LOCK );
$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
$rr_started                      = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
$GLOBALS['ss_test_clock_offset'] = 0;
$rr_report                       = call_user_func( $rr_last_report, $rr_made['job']['id'] );
ss_assert( $rr_stopped && is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a start half an hour later takes the job over and creates a new one' );
ss_assert( is_array( $rr_report ) && Job::S_FAILED === $rr_report['status'] && false !== strpos( (string) $rr_report['error'], 'Live did not answer.' ) && isset( $rr_report['error_info']['code'] ) && 'http_request_failed' === $rr_report['error_info']['code'], 'the job it took over is reported as failed with the error of its step, not as abandoned' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// A job that was being cancelled, or that noted nothing, has no error of its
// own to keep: taken over, it is reported as abandoned.
$rr_made = ss_repeat_swapped( $rr_root );
Job::request_cancel( $rr_made['job']['id'] );
$rr_stopped = ss_repeat_stopped(
	function () {
		Sync_Runner::process_slice();
	},
	ss_repeat_mu_cleared( $rr_made )
);
$rr_stored  = Job::get();
delete_option( Job::SLICE_LOCK );
$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
$rr_started                      = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
$GLOBALS['ss_test_clock_offset'] = 0;
$rr_report                       = call_user_func( $rr_last_report, $rr_made['job']['id'] );
ss_assert( $rr_stopped && ! empty( $rr_stored['rolling_back']['cancelled'] ) && is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a start takes over a job whose worker was killed while it cancelled the sync' );
ss_assert( is_array( $rr_report ) && Job::S_FAILED === $rr_report['status'] && 'Job abandoned (no heartbeat).' === $rr_report['error'] && isset( $rr_report['error_info']['code'] ) && 'job_abandoned' === $rr_report['error_info']['code'], 'and reports it as abandoned' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// The finalize step never deletes the rollback copy of a directory whose
// state says an undo had begun: that copy may hold the only copy of an entry.
$rr_made                                             = ss_repeat_swapped( $rr_root );
$rr_job                                              = $rr_made['job'];
$rr_job['working_dirs']['mu-plugins']['swap_cleared'] = true;
Job::save( $rr_job );
ss_layout_runner( 'finalize_file_dirs' )->invokeArgs( null, array( &$rr_job ) );
ss_assert( is_dir( $rr_made['copies']['mu-plugins'] ) && ! file_exists( $rr_made['copies']['plugins'] ), 'finalize keeps the rollback copy of a directory whose undo had begun, and removes the other' );
ss_assert( false !== strpos( implode( "\n", array_column( $rr_job['log'], 1 ) ), $rr_made['copies']['mu-plugins'] ), 'and the job log names the copy it kept' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: a second runner comes in while the first worker is still alive' );

// The first worker stalls right after it removed what the swap brought into
// mu-plugins/, for longer than a lease lasts without a heartbeat. The next
// slice takes the lease, and the first worker then wakes up.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_job    = ss_repeat_failing_finalize( $rr_made );
$rr_second = function () {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Job::CHUNK_LOCK_TTL + 5;
	ss_repeat_live_answers();
	return Sync_Runner::process_slice();
};
list( $rr_first, $rr_ran, $rr_other ) = ss_repeat_interleaved(
	function () {
		return Sync_Runner::process_slice();
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && is_array( $rr_other ) && Job::S_FAILED === $rr_other['status'], 'the slice that comes in ends the job as failed: it does not run the failed step again' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync, after the first worker woke up' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && $rr_other === $rr_stored, 'the stored record is the one the second slice saved: the first worker wrote nothing over it' );
ss_assert_same( $rr_stored, $rr_first, 'and the first worker returns the stored record, not its own' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// The same stall, and Start is pressed half an hour later: the start takes
// the job over and creates a new one.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_job    = ss_repeat_failing_finalize( $rr_made );
$rr_second = function () use ( $rr_page_start ) {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Sync_Runner::STALE_JOB_SECONDS + 5;
	ss_repeat_live_answers();
	return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
};
list( $rr_first, $rr_ran, $rr_started ) = ss_repeat_interleaved(
	function () {
		return Sync_Runner::process_slice();
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'the start that comes in takes the job over and creates a new one' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'the stored record is the new job: the first worker, once awake, did not write its failed job over it' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// The first worker stalls in the middle of the removal: it has removed one
// entry of mu-plugins/ and not the next. Clean-up comes in, puts everything
// back and removes the record. The first worker reads its lease before each
// entry it removes, and removes nothing once the lease is another's.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_job    = ss_repeat_failing_finalize( $rr_made );
$rr_mu     = $rr_made['mu'];
$rr_second = function () {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Sync_Runner::STALE_JOB_SECONDS + 5;
	ss_repeat_live_answers();
	return Sync_Runner::cleanup();
};
list( $rr_first, $rr_ran, $rr_cleaned ) = ss_repeat_interleaved(
	function () {
		return Sync_Runner::process_slice();
	},
	'lease',
	function () use ( $rr_mu ) {
		clearstatcache( true );
		return ! file_exists( $rr_mu . '/sandbox-sync' ) && 'live\'s loader' === @file_get_contents( $rr_mu . '/sandbox-sync.php' );
	},
	$rr_second
);
ss_assert( $rr_ran, 'a worker that puts a directory back reads its lease between two entries it removes' );
ss_assert( $rr_ran && ! is_wp_error( $rr_cleaned ), 'the clean-up that comes in there goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync: the first worker removed nothing that clean-up had put back' );
ss_assert( $rr_ran && null === Job::get() && null === $rr_first, 'and the record clean-up removed is not written back' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// The stalled worker is one that cancels the sync. A start half an hour
// later takes the job over and creates a new one.
$rr_made = ss_repeat_swapped( $rr_root );
Job::request_cancel( $rr_made['job']['id'] );
$rr_second = function () use ( $rr_page_start ) {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Sync_Runner::STALE_JOB_SECONDS + 5;
	return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
};
list( $rr_first, $rr_ran, $rr_started ) = ss_repeat_interleaved(
	function () {
		return Sync_Runner::process_slice();
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a start comes in while a worker that cancels the sync is stalled, and creates a new job' );
ss_assert( is_array( $rr_first ) && is_array( $rr_started ) && $rr_started['id'] === $rr_first['id'] && $rr_first === Job::get(), 'the worker that was cancelling stops once awake: it returns the stored record, which is the new job' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// The stalled worker is a clean-up of a failed sync. A start comes in,
// finishes the restore and creates a job. Clean-up must not remove that job.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
$rr_second = function () use ( $rr_page_start ) {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Job::CHUNK_LOCK_TTL + 5;
	return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
};
list( $rr_first, $rr_ran, $rr_started ) = ss_repeat_interleaved(
	function () {
		return Sync_Runner::cleanup();
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a start comes in while a clean-up is stalled, and creates a new job' );
ss_assert_same( 'cleanup_busy', ss_layout_code( $rr_first ), 'the clean-up stops once awake, and says another worker has the lease' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'], 'it does not remove the record, which is the new job\'s' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// The stalled worker is a start that takes a stale job over. Its lease runs
// out, and clean-up comes in and removes the record.
$rr_made                = ss_repeat_swapped( $rr_root );
$rr_record              = $rr_made['job'];
$rr_record['heartbeat'] = $rr_record['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $rr_record );
$rr_second = function () {
	$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Job::SLICE_LOCK_TTL + 5;
	return Sync_Runner::cleanup();
};
list( $rr_first, $rr_ran, $rr_cleaned ) = ss_repeat_interleaved(
	function () use ( $rr_page_start ) {
		return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && ! is_wp_error( $rr_cleaned ), 'a clean-up comes in while a start that takes a job over is stalled' );
ss_assert_same( 'job_start_busy', ss_layout_code( $rr_first ), 'the start stops once awake, and creates no job' );
ss_assert_same( null, Job::get(), 'no record is stored' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_end( $rr_made );

// The same with a start over a job stored as failed, which takes nothing
// over and finishes the restore itself.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_record = ss_repeat_failed( $rr_made['job'] );
list( $rr_first, $rr_ran, $rr_cleaned ) = ss_repeat_interleaved(
	function () use ( $rr_page_start ) {
		return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	},
	'save',
	ss_repeat_mu_cleared( $rr_made ),
	$rr_second
);
ss_assert( $rr_ran && ! is_wp_error( $rr_cleaned ), 'a clean-up comes in while a start that finishes the restore of a failed sync is stalled' );
ss_assert( 'job_start_busy' === ss_layout_code( $rr_first ) && null === Job::get(), 'the start stops once awake, and creates no job' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_end( $rr_made );

// The first worker stalls after the rollback, while it tells live that the
// transfer is over. Clean-up comes in and removes the record. The worker
// ends its failure with a save, which must not bring the record back.
$rr_made  = ss_repeat_swapped( $rr_root );
$rr_job   = ss_repeat_failing_finalize( $rr_made );
$rr_ends  = 0;
$rr_ran   = false;
$rr_trees = null;
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$rr_ends, &$rr_ran, &$rr_trees, $rr_made ) {
	// The request that ends the transfer, not the renewal that fails the step.
	if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) && 1 === ++$rr_ends ) {
		$rr_trees                        = ss_repeat_now( $rr_made );
		$GLOBALS['ss_test_clock_offset'] = ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 ) + Sync_Runner::STALE_JOB_SECONDS + 5;
		$rr_ran                          = ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get();
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_first = Sync_Runner::process_slice();
ss_assert( $rr_ran && $rr_made['before'] === $rr_trees, 'clean-up comes in after the first worker put the directories back, and removes the record' );
ss_assert_same( null, Job::get(), 'the save that ends the failure of the first worker does not write the removed record back' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// The undo itself asks before it moves the first entry back: the lease may
// have gone during the save that notes the removal.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_state  = $rr_made['job']['working_dirs']['mu-plugins'];
$rr_noted  = false;
$rr_fenced = ss_layout_runner( 'undo_content_swap' )->invoke(
	null,
	$rr_state['target'],
	$rr_state['backup'],
	$rr_state['left'],
	$rr_state['promoted'],
	false,
	function () use ( &$rr_noted ) {
		$rr_noted = true;
	},
	function () use ( &$rr_noted ) {
		return ! $rr_noted;
	}
);
ss_assert_same( 'lease_lost', ss_layout_code( $rr_fenced ), 'an undo whose worker lost the lease once the removal was noted stops there' );
ss_assert( array() === ss_repeat_tree( $rr_made['mu'] ) && $rr_made['before']['mu-plugins'] === ss_repeat_tree( $rr_made['copies']['mu-plugins'] ), 'it moves nothing back: every entry is still in the rollback copy, for the worker that holds the lease' );
ss_repeat_end( $rr_made );

// Inside a folder it deletes, the removal asks again before each entry.
$rr_tree = $rr_root . '/removal';
ss_repeat_put(
	$rr_tree,
	array(
		'big/a.php' => 'a',
		'big/b.php' => 'b',
		'big/c.php' => 'c',
		'zz.php'    => 'z',
	)
);
$rr_asked  = array();
$rr_fenced = ss_layout_runner( 'delete_dir_children' )->invoke(
	null,
	$rr_tree,
	true,
	null,
	function ( $now = true ) use ( &$rr_asked ) {
		$rr_asked[] = $now;
		return count( array_keys( $rr_asked, false, true ) ) < 2;
	}
);
ss_assert_same( 'lease_lost', ss_layout_code( $rr_fenced ), 'a removal whose worker loses the lease inside a folder stops with that error' );
ss_assert_same(
	array(
		'big/b.php' => 'file b',
		'big/c.php' => 'file c',
		'zz.php'    => 'file z',
	),
	ss_repeat_tree( $rr_tree ),
	'it had deleted one file of the folder, and deletes neither the rest of it nor the next entry'
);
ss_assert_same( array( true, false, false, true ), $rr_asked, 'it asks before each entry of the directory, and inside a folder only for a renewal that is due' );
ss_test_rmrf( $rr_tree );

// A rollback under a lease keeps the stored heartbeat fresh, and writes
// nothing else of the job it holds.
$rr_made                = ss_repeat_swapped( $rr_root );
$rr_record              = $rr_made['job'];
$rr_record['heartbeat'] = time() - 60;
$rr_record              = ss_repeat_failed( $rr_record );
Job::acquire_slice_lock( $rr_record['id'] );
call_user_func( $rr_worker( $rr_record ) );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && $rr_stored['heartbeat'] >= time() - 5, 'a rollback whose worker holds the lease renews the heartbeat of the stored record' );
ss_assert( is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && array( 'plugins', 'mu-plugins' ) === array_keys( $rr_stored['working_dirs'] ) && Job::holds_slice_lock(), 'the rest of the record is as stored, and the worker still holds the lease' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are put back' );
ss_repeat_end( $rr_made );

// A reset: once the lease is another worker's, neither the content nor a
// link is touched.
$rr_run = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
$rr_job = $rr_run['job'];
Job::acquire_slice_lock( $rr_job['id'] );
$rr_then = ss_layout_fs_listing( $rr_run['plugins'] );
$GLOBALS['ss_test_options'][ Job::SLICE_LOCK ] = array(
	'owner'       => 'another-worker',
	'job_id'      => $rr_job['id'],
	'fence'       => 99,
	'acquired_at' => time(),
	'expires_at'  => time() + Job::SLICE_LOCK_TTL,
);
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_job ) ), 'a rollback whose lease is another worker\'s puts no directory back' );
ss_assert( $rr_then === ss_layout_fs_listing( $rr_run['plugins'] ) && 'live\'s akismet' === @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ) && 'live\'s loader' === @file_get_contents( $rr_run['mu'] . '/sandbox-sync.php' ), 'plugins/ and mu-plugins/ are as the reset laid them out: no content and no link was touched' );
ss_assert( $rr_run['job'] === $rr_job && ! Job::holds_slice_lock(), 'the job is as it was, and the worker knows it holds no lease' );
// The same for what a start, a clean-up or a restore of the earlier tables
// calls before it replaces or removes the record of a reset.
delete_option( Job::SLICE_LOCK );
Job::acquire_slice_lock( $rr_job['id'] );
$rr_others                                     = $GLOBALS['ss_test_options'][ Job::SLICE_LOCK ];
$rr_others['owner']                            = 'another-worker';
$GLOBALS['ss_test_options'][ Job::SLICE_LOCK ] = $rr_others;
$rr_abandoned                                  = ss_layout_runner( 'undo_abandoned_reset' )->invokeArgs( null, array( &$rr_job ) );
ss_assert_same( 'lease_lost', ss_layout_code( $rr_abandoned ), 'putting a stopped reset back says so when the lease is another worker\'s, and not that an entry could not be put back' );
ss_assert( $rr_run['job'] === $rr_job && $rr_run['job'] === Job::get() && $rr_then === ss_layout_fs_listing( $rr_run['plugins'] ), 'the job, its record and plugins/ are untouched' );
// A reset with no content to put back still has links to put back, and
// nothing asks for the lease on the way to them but the rollback itself.
delete_option( Job::SLICE_LOCK );
Job::acquire_slice_lock( $rr_job['id'] );
$rr_others                                     = $GLOBALS['ss_test_options'][ Job::SLICE_LOCK ];
$rr_others['owner']                            = 'another-worker';
$GLOBALS['ss_test_options'][ Job::SLICE_LOCK ] = $rr_others;
$rr_links_only                                 = $rr_job;
$rr_links_only['working_dirs']                 = array();
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_links_only ) ), 'a rollback with no content to put back, whose lease is another worker\'s, puts no link back' );
ss_assert( $rr_then === ss_layout_fs_listing( $rr_run['plugins'] ) && ! Job::holds_slice_lock(), 'plugins/ is untouched, and the worker knows it holds no lease' );
delete_option( Job::SLICE_LOCK );
ss_assert_same( 3, $rr_rollback->invokeArgs( null, array( &$rr_job ) ), 'the worker that holds the job next puts the content of both directories and the links of plugins/ back' );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'plugins/ is as it was before the reset' );
ss_layout_engine_end( $rr_run );
$GLOBALS['ss_test_remote_get'] = null;

ss_test_section( 'Rollback run again: each runner is a process of its own, with the options WordPress caches for it' );

// In the tests above both runners share one PHP process: the second one's
// release of the lease is what tells the first that it holds none, and each
// reads what the other just stored. Here each runner has its own lease state
// and its own copy of the options (tests/process-options.php), as two
// requests have.
$rr_other_slice = function ( SS_Test_Process_Options $store, $budget = 15 ) {
	return ss_process_options_other(
		$store,
		function () use ( $budget ) {
			// Live answers this runner, and goes on not answering the first.
			$hook = isset( $GLOBALS['ss_test_remote_post'] ) ? $GLOBALS['ss_test_remote_post'] : null;
			ss_repeat_live_answers();
			$sliced                         = Sync_Runner::process_slice( $budget );
			$GLOBALS['ss_test_remote_post'] = $hook;
			return $sliced;
		}
	);
};
$rr_other_start = function ( SS_Test_Process_Options $store ) use ( $rr_page_start ) {
	return ss_process_options_other(
		$store,
		function () use ( $rr_page_start ) {
			$hook = isset( $GLOBALS['ss_test_remote_post'] ) ? $GLOBALS['ss_test_remote_post'] : null;
			ss_repeat_live_answers();
			$started                        = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
			$GLOBALS['ss_test_remote_post'] = $hook;
			return $started;
		}
	);
};
$rr_table_job   = function () {
	return isset( $GLOBALS['ss_test_options'][ Job::OPT ] ) && is_array( $GLOBALS['ss_test_options'][ Job::OPT ] ) ? $GLOBALS['ss_test_options'][ Job::OPT ] : null;
};

// The first worker put the directories back and stalls while it tells live
// that the transfer is over. Two minutes later the next slice of the same job
// takes the lease and ends the job. Nothing in the first worker's own process
// says that its lease is gone. The job ends for a step that failed, or for a
// cancellation.
foreach ( array( Job::S_FAILED, Job::S_CANCELLED ) as $rr_ending ) {
	$rr_made = ss_repeat_swapped( $rr_root );
	if ( Job::S_FAILED === $rr_ending ) {
		$rr_job = ss_repeat_failing_finalize( $rr_made );
	} else {
		update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
		Job::request_cancel( $rr_made['job']['id'] );
	}
	$rr_store = ss_process_options_on();
	$rr_ends  = 0;
	$rr_other = null;
	$rr_then  = null;
	$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$rr_ends, &$rr_other, &$rr_then, $rr_store, $rr_other_slice, $rr_table_job ) {
		if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) && 1 === ++$rr_ends ) {
			$GLOBALS['ss_test_clock_offset'] = Job::CHUNK_LOCK_TTL + 5;
			$rr_other                        = call_user_func( $rr_other_slice, $rr_store );
			$rr_then                         = call_user_func( $rr_table_job );
		}
		return new WP_Error( 'http_request_failed', 'Live did not answer.' );
	};
	$rr_sliced = Sync_Runner::process_slice();
	ss_process_options_off();
	ss_assert( is_array( $rr_other ) && $rr_ending === $rr_other['status'] && $rr_other === $rr_then, "the slice that comes in while the first worker waits on live ends the job as {$rr_ending}, and stores it" );
	ss_assert_same( $rr_then, Job::get(), "{$rr_ending}: the first worker, once live let go of it, wrote nothing over the record the other slice stored" );
	ss_assert_same( $rr_then, $rr_sliced, "{$rr_ending}: and answers with that record, not with its own copy of a job that still runs" );
	ss_assert_same( array( $rr_ending ), ss_repeat_reported( $rr_made['job']['id'] ), "{$rr_ending}: and the history holds that sync once: the first worker wrote no second report" );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_ending}: both directories are as they were before the sync" );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_repeat_live_answers();
	ss_repeat_end( $rr_made );
}

// The same stall, and Start is pressed half an hour later. The start takes
// the job over, ends it and creates a new one, which blocks email and
// outbound requests while it runs.
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_failing_finalize( $rr_made );
$rr_store   = ss_process_options_on();
$rr_ends    = 0;
$rr_started = null;
$rr_blocks  = function () {
	return array(
		isset( $GLOBALS['ss_test_options'][ SandboxSync\Safety::OPT_BLOCK_EMAIL ] ) ? $GLOBALS['ss_test_options'][ SandboxSync\Safety::OPT_BLOCK_EMAIL ] : false,
		isset( $GLOBALS['ss_test_options'][ SandboxSync\Safety::OPT_BLOCK_HTTP ] ),
	);
};
$rr_then    = null;
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$rr_ends, &$rr_started, &$rr_then, $rr_store, $rr_other_start, $rr_blocks ) {
	if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) && 1 === ++$rr_ends ) {
		$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
		$rr_started                      = call_user_func( $rr_other_start, $rr_store );
		$rr_then                         = call_user_func( $rr_blocks );
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
Sync_Runner::process_slice();
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'] && array( 1, true ) === $rr_then, 'a start that comes in while the first worker waits on live takes the job over and creates a new one, which blocks email and outbound requests' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'the stored record is the new job, running: the first worker, whose own copy of the record still names its job, did not write over it' );
ss_assert_same( array( 1, true ), call_user_func( $rr_blocks ), 'and the first worker did not lift the blocks of the new job' );
ss_assert_same( array( Job::S_FAILED ), ss_repeat_reported( $rr_made['job']['id'] ), 'the history holds the first sync once, as the start reported it' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );

// plugins/ and mu-plugins/ are activated and two steps are left. The first
// worker's request to live hangs for two minutes. Another slice takes the
// lease and runs the first of the two steps. The request then fails: the
// first worker holds a failed step of a job that is no longer its to end.
$rr_made                 = ss_repeat_swapped( $rr_root );
$rr_job                  = $rr_made['job'];
$rr_job['options']['db'] = false;
$rr_job['steps']         = array(
	Job::make_step( 'dir_activate', 'Activate themes', array( 'dir' => 'themes' ) ),
	Job::make_step( 'finalize', 'Finalize' ),
);
$rr_job['current']       = 0;
Job::save( $rr_job );
update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
$rr_store = ss_process_options_on();
$rr_calls = 0;
$rr_other = null;
$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_calls, &$rr_other, $rr_store, $rr_other_slice ) {
	if ( 1 === ++$rr_calls ) {
		$GLOBALS['ss_test_clock_offset'] = Job::CHUNK_LOCK_TTL + 5;
		$rr_other                        = call_user_func( $rr_other_slice, $rr_store, 0 );
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
Sync_Runner::process_slice();
$rr_stored = call_user_func( $rr_table_job );
ss_assert( is_array( $rr_other ) && Job::is_active( $rr_other ) && 1 === $rr_other['current'], 'the slice that comes in while the first worker\'s request hangs runs the next step, and the job goes on' );
ss_assert( is_array( $rr_stored ) && Job::is_active( $rr_stored ) && 1 === $rr_stored['current'] && ! isset( $rr_stored['rolling_back'] ), 'the first worker, whose step then fails, notes no rollback in the record of the job: the record is as the other slice stored it' );
ss_assert_same( $rr_other, $rr_stored, 'nothing else of the record is written either' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'and both directories are as the sync left them' );
// The job the other slice was running is not ended for a failure that was
// not its own: its next slice runs the last step.
$rr_next = call_user_func( $rr_other_slice, $rr_store );
ss_process_options_off();
ss_assert( is_array( $rr_next ) && Job::S_DONE === $rr_next['status'] && '' === $rr_next['error'], 'the next slice of that job runs its last step, and the sync completes' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'with what it brought in still in both directories' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// The request that hangs is the comparison with live's checksums, and that
// step goes through whatever live answers. Another slice has run the job to
// its end by then. The first worker holds a step that went through, of a job
// that is over: stored as done with the next step to run, the job would run
// again, on working tables and rollback copies that are gone. The worker is a
// request of the page or a cron run, which ends there, or the command line,
// which goes on with the next slice in the same process.
foreach ( array( 'a worker that ends there' => false, 'a worker that asks for its next slice' => true ) as $rr_case => $rr_goes_on ) {
	$rr_made                 = ss_repeat_swapped( $rr_root );
	$rr_job                  = $rr_made['job'];
	$rr_job['options']['db'] = false;
	$rr_job['imported']      = array( 'wp_posts' );
	$rr_job['steps']         = array(
		Job::make_step( 'validate_db', 'Compare with live' ),
		Job::make_step( 'finalize', 'Finalize' ),
	);
	$rr_job['current']       = 0;
	Job::save( $rr_job );
	$rr_store = ss_process_options_on();
	$rr_calls = 0;
	$rr_other = null;
	$rr_then  = null;
	$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_calls, &$rr_other, &$rr_then, $rr_store, $rr_other_slice, $rr_table_job ) {
		if ( 1 === ++$rr_calls ) {
			$GLOBALS['ss_test_clock_offset'] = Job::CHUNK_LOCK_TTL + 5;
			$rr_other                        = call_user_func( $rr_other_slice, $rr_store );
			$rr_then                         = call_user_func( $rr_table_job );
		}
		return new WP_Error( 'http_request_failed', 'Live did not answer.' );
	};
	$rr_sliced = Sync_Runner::process_slice();
	if ( $rr_goes_on ) {
		$rr_sliced = Sync_Runner::process_slice();
	}
	ss_process_options_off();
	ss_assert( is_array( $rr_other ) && Job::S_DONE === $rr_other['status'] && $rr_other === $rr_then, "{$rr_case}: the slice that comes in while the comparison waits on live runs the job to its end" );
	ss_assert_same( $rr_then, Job::get(), "{$rr_case}: the worker, whose step then goes through, stores nothing over the record of the finished job" );
	ss_assert_same( $rr_then, $rr_sliced, "{$rr_case}: and answers with that record, so nothing goes on with the job" );
	ss_assert_same( array( Job::S_DONE ), ss_repeat_reported( $rr_made['job']['id'] ), "{$rr_case}: the history holds that sync once, as done" );
	ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), "{$rr_case}: and what the sync brought in is still in both directories" );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_repeat_live_answers();
	ss_repeat_end( $rr_made );
}

// The request that hangs is the renewal of the transfer session, before the
// step begins. Live then answers it, so nothing failed: the worker is about
// to run a step of a job another slice ended. That step would ask live for
// its checksums.
$rr_made                 = ss_repeat_swapped( $rr_root );
$rr_job                  = $rr_made['job'];
$rr_job['options']['db'] = false;
$rr_job['imported']      = array( 'wp_posts' );
$rr_job['steps']         = array(
	Job::make_step( 'validate_db', 'Compare with live' ),
	Job::make_step( 'finalize', 'Finalize' ),
);
$rr_job['current']       = 0;
Job::save( $rr_job );
update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
$rr_store = ss_process_options_on();
$rr_calls = 0;
$rr_then  = null;
$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_calls, &$rr_then, $rr_store, $rr_other_slice, $rr_table_job ) {
	if ( 1 === ++$rr_calls ) {
		$GLOBALS['ss_test_clock_offset'] = Job::CHUNK_LOCK_TTL + 5;
		call_user_func( $rr_other_slice, $rr_store );
		$rr_then = call_user_func( $rr_table_job );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'renewed'     => true,
				'transfer_id' => str_repeat( 'a', 64 ),
			)
		),
	);
};
$rr_sliced = Sync_Runner::process_slice();
ss_process_options_off();
ss_assert( is_array( $rr_then ) && Job::S_DONE === $rr_then['status'], 'the slice that comes in while the renewal of the session hangs runs both steps, and the job is done' );
ss_assert_same( $rr_then, Job::get(), 'the first worker, once live answered the renewal, stores nothing over that record' );
ss_assert_same( $rr_then, $rr_sliced, 'and answers with it' );
ss_assert_same( 1, $rr_calls, 'it asked live nothing more: the step it was about to run did not begin' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// `wp sandbox-sync run` asks for one slice after another in one process, and
// gives the lease back in between. Whatever another process did with the job
// in the meantime is not in that process's own copy of the record: it may be
// over when the next slice is asked for, or be ended or replaced by another
// job while that slice takes the lease.
$rr_ended_elsewhere = array(
	'over before the slice'             => array( 'before', 'ended' ),
	'over once the slice holds a lease' => array( 'lease', 'ended' ),
	'replaced by another job meanwhile' => array( 'lease', 'replaced' ),
);
foreach ( $rr_ended_elsewhere as $rr_case => $rr_how ) {
	$rr_made                 = ss_repeat_swapped( $rr_root );
	$rr_job                  = $rr_made['job'];
	$rr_job['options']['db'] = false;
	$rr_job['steps']         = array( Job::make_step( 'finalize', 'Finalize' ) );
	$rr_job['current']       = 0;
	Job::save( $rr_job );
	$rr_store     = ss_process_options_on();
	$rr_elsewhere = function () use ( $rr_store, $rr_other_slice, $rr_how ) {
		call_user_func( $rr_other_slice, $rr_store );
		if ( 'replaced' === $rr_how[1] ) {
			ss_process_options_other(
				$rr_store,
				function () {
					Job::create( array( 'dirs' => array( 'themes' ) ), 1, false );
				}
			);
		}
	};
	$rr_slicing   = $rr_store->process;
	$rr_before    = Job::get();
	if ( 'before' === $rr_how[0] ) {
		call_user_func( $rr_elsewhere );
	} else {
		$rr_store->before_read = function ( $process, $name ) use ( $rr_store, $rr_slicing, $rr_elsewhere ) {
			if ( $rr_slicing === $process && Job::SLICE_LOCK === $name ) {
				$rr_store->before_read = null;
				call_user_func( $rr_elsewhere );
			}
		};
	}
	$rr_sliced = Sync_Runner::process_slice();
	$rr_holds  = Job::holds_slice_lock();
	ss_process_options_off();
	$rr_stored = Job::get();
	ss_assert( Job::is_active( $rr_before ) && is_array( $rr_stored ) && ( 'replaced' === $rr_how[1] ? $rr_made['job']['id'] !== $rr_stored['id'] && Job::is_active( $rr_stored ) && 0 === $rr_stored['current'] : Job::S_DONE === $rr_stored['status'] ), "{$rr_case}: the record on file is as the other process left it" );
	ss_assert_same( $rr_stored, $rr_sliced, "{$rr_case}: the slice answers with it" );
	ss_assert_same( array( Job::S_DONE ), ss_repeat_reported( $rr_made['job']['id'] ), "{$rr_case}: and ran no step of the job that is over: the history holds that sync once" );
	ss_assert( ! $rr_holds && false === get_option( Job::SLICE_LOCK ), "{$rr_case}: it leaves no lease behind" );
	ss_layout_forget_job( $rr_stored );
	ss_repeat_end( $rr_made );
}

// A worker asks the table for its lease before it puts anything back, and
// again once the database is back, before it notes a rollback in the record:
// putting tables back takes time too. The second runner comes in at one
// reading of the lease or the other.
foreach ( array( 'a failure' => 'end_failed_job', 'a cancellation' => 'finalize_cancel' ) as $rr_what => $rr_ending ) {
	foreach ( array( 1 => 'before it puts anything back', 2 => 'once the database is back' ) as $rr_at => $rr_when ) {
		$rr_made                 = ss_repeat_swapped( $rr_root );
		$rr_job                  = $rr_made['job'];
		$rr_job['options']['db'] = false;
		$rr_job['steps']         = array(
			Job::make_step( 'dir_activate', 'Activate themes', array( 'dir' => 'themes' ) ),
			Job::make_step( 'finalize', 'Finalize' ),
		);
		$rr_job['current']       = 0;
		Job::save( $rr_job );
		$rr_store = ss_process_options_on();
		$rr_job   = Job::get();
		Job::acquire_slice_lock( $rr_job['id'] );
		$rr_reads              = 0;
		$rr_other              = null;
		$rr_store->before_read = function ( $process, $name ) use ( &$rr_reads, &$rr_other, $rr_at, $rr_store, $rr_other_slice ) {
			if ( 1 === $process && Job::SLICE_LOCK === $name && $rr_at === ++$rr_reads ) {
				$GLOBALS['ss_test_clock_offset'] = Job::CHUNK_LOCK_TTL + 5;
				$rr_other                        = call_user_func( $rr_other_slice, $rr_store, 0 );
			}
		};
		$rr_ended              = 'finalize_cancel' === $rr_ending
			? ss_layout_runner( $rr_ending )->invokeArgs( null, array( &$rr_job ) )
			: ss_layout_runner( $rr_ending )->invokeArgs( null, array( &$rr_job, 0, 'A step failed.', null ) );
		$rr_store->before_read = null;
		ss_process_options_off();
		ss_assert( is_array( $rr_other ) && Job::is_active( $rr_other ) && 1 === $rr_other['current'], "{$rr_what}, {$rr_when}: another slice takes the lease of the worker that ends the job, and runs the next step" );
		ss_assert_same( $rr_other, Job::get(), "{$rr_what}, {$rr_when}: the worker writes nothing to the record, which is as the other slice stored it" );
		ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), "{$rr_what}, {$rr_when}: and puts no directory back" );
		if ( 'end_failed_job' === $rr_ending ) {
			ss_assert_same( false, $rr_ended, "{$rr_what}, {$rr_when}: it says that the job is no longer its own" );
		}
		$GLOBALS['ss_test_clock_offset'] = 0;
		ss_repeat_live_answers();
		ss_repeat_end( $rr_made );
	}
}

// The stalled runner is a start that took a stale job over, put its
// directories back, and waits on live to end the transfer for longer than
// the start lock lasts. Another start comes in and creates a job.
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );
$rr_made                = ss_repeat_swapped( $rr_root );
$rr_record              = $rr_made['job'];
$rr_record['heartbeat'] = $rr_record['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $rr_record );
update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
$rr_store   = ss_process_options_on();
$rr_ends    = 0;
$rr_started = null;
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$rr_ends, &$rr_started, $rr_store, $rr_other_start ) {
	if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) && 1 === ++$rr_ends ) {
		$GLOBALS['ss_test_clock_offset'] = Job::SLICE_LOCK_TTL + 5;
		$rr_started                      = call_user_func( $rr_other_start, $rr_store );
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_first = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a start comes in while a start that took a job over waits on live, and creates a job' );
ss_assert_same( 'job_start_busy', ss_layout_code( $rr_first ), 'the first start, once live let go of it, creates no job' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'the stored record is the job of the second start' );
ss_assert_same( array( 1, true ), call_user_func( $rr_blocks ), 'whose blocks on email and outbound requests the first start did not lift' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync' );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_repeat_live_answers();
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );

// Two starts. The second runs whole between the first one's test for a
// running sync, which found none, and its taking of the start lock.
delete_option( Job::OPT );
delete_option( Job::SLICE_LOCK );
$rr_store               = ss_process_options_on();
$rr_started             = null;
$rr_store->before_read = function ( $process, $name ) use ( &$rr_started, $rr_store, $rr_other_start ) {
	// The first start reads the lease, to take it.
	if ( 1 === $process && Job::SLICE_LOCK === $name && null === $rr_started ) {
		$rr_started = false;
		$rr_started = call_user_func( $rr_other_start, $rr_store );
	}
};
$rr_first               = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_started ) && Job::is_active( $rr_started ), 'a second start runs whole while the first is on its way to the start lock, and creates a job' );
ss_assert_same( 'job_running', ss_layout_code( $rr_first ), 'the first start, once it holds the lock, reads the record again and is refused: its own copy still said that no sync was on record' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'], 'the stored record is the job of the second start, not one created over it' );
ss_layout_forget_job( is_array( $rr_first ) ? $rr_first : null );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
delete_option( Job::SLICE_LOCK );
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );

// A sync failed three minutes ago and was put back whole, with a transfer
// session it could not end. Clean-up is run, and waits on live to end that
// session. Start is pressed meanwhile: the lease of a clean-up over a job
// with so old a heartbeat is taken at once.
$rr_cleanup_job = function () {
	$job                = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
	$job['status']      = Job::S_FAILED;
	$job['error']       = 'A step failed.';
	$job['finished_at'] = time() - 180;
	$job['heartbeat']   = time() - 180;
	Job::save( $job );
	return $job;
};
$rr_job         = call_user_func( $rr_cleanup_job );
// It left a working table too, which the clean-up would drop.
$rr_job['working_tables'] = array( Sync_Runner::working_table_name( 'shadow', $rr_job['id'], 'wp_posts' ) );
Job::save( $rr_job );
update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
$rr_store         = ss_process_options_on();
$rr_calls         = 0;
$rr_started       = null;
$rr_previous_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$rr_wpdb          = new SS_Repeat_Dropping_Wpdb();
$GLOBALS['ss_test_remote_post'] = function () use ( &$rr_calls, &$rr_started, $rr_store, $rr_other_start ) {
	if ( 1 === ++$rr_calls ) {
		// The start runs in a process of its own, with no stand-in database.
		$mine = $GLOBALS['wpdb'];
		unset( $GLOBALS['wpdb'] );
		$rr_started      = call_user_func( $rr_other_start, $rr_store );
		$GLOBALS['wpdb'] = $mine;
	}
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$GLOBALS['wpdb']  = $rr_wpdb;
try {
	$rr_cleaned = Sync_Runner::cleanup();
} finally {
	if ( null === $rr_previous_wpdb ) {
		unset( $GLOBALS['wpdb'] );
	} else {
		$GLOBALS['wpdb'] = $rr_previous_wpdb;
	}
}
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], 'a start comes in while a clean-up waits on live, and creates a job' );
ss_assert_same( 'cleanup_busy', ss_layout_code( $rr_cleaned ), 'the clean-up, once live let go of it, says another worker has the lease' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'and removes nothing: the stored record is the job the start created' );
ss_assert_same( array(), $rr_wpdb->dropped, 'and it drops no table' );
ss_repeat_live_answers();
ss_layout_forget_job( $rr_job );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
delete_option( Job::SLICE_LOCK );

// The failed sync left a working table, and the start comes in while the
// clean-up drops it: after live answered, and before the record is removed.
$rr_job                   = call_user_func( $rr_cleanup_job );
$rr_job['working_tables'] = array( Sync_Runner::working_table_name( 'shadow', $rr_job['id'], 'wp_posts' ) );
Job::save( $rr_job );
$rr_store                 = ss_process_options_on();
$rr_started               = null;
$rr_previous_wpdb         = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$rr_wpdb                  = new SS_Repeat_Dropping_Wpdb();
$rr_wpdb->before_drop     = function () use ( &$rr_started, $rr_store, $rr_other_start ) {
	// The start runs in a process of its own, with no stand-in database.
	$mine = $GLOBALS['wpdb'];
	unset( $GLOBALS['wpdb'] );
	$rr_started      = call_user_func( $rr_other_start, $rr_store );
	$GLOBALS['wpdb'] = $mine;
};
$GLOBALS['wpdb']          = $rr_wpdb;
try {
	$rr_cleaned = Sync_Runner::cleanup();
} finally {
	if ( null === $rr_previous_wpdb ) {
		unset( $GLOBALS['wpdb'] );
	} else {
		$GLOBALS['wpdb'] = $rr_previous_wpdb;
	}
}
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( 1 === count( $rr_wpdb->dropped ) && is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], 'a start comes in while a clean-up drops the working table of the failed sync, and creates a job' );
ss_assert_same( 'cleanup_busy', ss_layout_code( $rr_cleaned ), 'the clean-up asks for its lease once more before it removes the record, and says another worker has it' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'the stored record is the job the start created' );
ss_layout_forget_job( $rr_job );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
delete_option( Job::SLICE_LOCK );

// The start runs whole before the clean-up has the lease: between the
// clean-up's first look at the record and its taking of the lease.
$rr_job                 = call_user_func( $rr_cleanup_job );
$rr_store               = ss_process_options_on();
$rr_started             = null;
$rr_store->before_read = function ( $process, $name ) use ( &$rr_started, $rr_store, $rr_other_start ) {
	if ( 1 === $process && Job::SLICE_LOCK === $name && null === $rr_started ) {
		$rr_started = false;
		$rr_started = call_user_func( $rr_other_start, $rr_store );
	}
};
$rr_cleaned             = Sync_Runner::cleanup();
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], 'a start runs whole while a clean-up is on its way to the lease' );
ss_assert_same( 'job_running', ss_layout_code( $rr_cleaned ), 'the clean-up reads the record again once it holds the lease, and is refused: a sync is running' );
ss_assert( is_array( $rr_stored ) && is_array( $rr_started ) && $rr_started['id'] === $rr_stored['id'] && Job::is_active( $rr_stored ), 'the job the start created is still on record' );
ss_assert_same( false, get_option( Job::SLICE_LOCK ), 'and the clean-up gave the lease back' );
ss_layout_forget_job( $rr_job );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
delete_option( Job::SLICE_LOCK );
delete_option( SandboxSync\Safety::OPT_BLOCK_EMAIL );
delete_option( SandboxSync\Safety::OPT_BLOCK_HTTP );

// Each read of the record whose answer decides a write is a read of the
// table. A worker's own copy of the record is the one it last read or wrote,
// and names its job whatever another process has stored since.
$rr_save_own = ss_layout_runner( 'save_own_record' );
foreach ( array( 'replaced the record with a new job\'s' => true, 'removed the record' => false ) as $rr_what => $rr_replaced ) {
	$rr_job   = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
	$rr_store = ss_process_options_on();
	Job::get();
	$rr_new           = ss_process_options_other(
		$rr_store,
		function () use ( $rr_replaced ) {
			Job::delete();
			return $rr_replaced ? Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false ) : null;
		}
	);
	$rr_job['status'] = Job::S_FAILED;
	$rr_saved         = $rr_save_own->invoke( null, $rr_job );
	ss_process_options_off();
	ss_assert_same( false, $rr_saved, "a worker that ends its failure after another process {$rr_what} is told that the record is not its own" );
	ss_assert_same( $rr_new, Job::get(), 'and the record is as that process left it' );
	ss_layout_forget_job( $rr_job );
	ss_layout_forget_job( $rr_new );
}

// Cancel is pressed while a worker's step fails: Cancel adds its mark to the
// stored record after the worker last read it. The worker's note that a
// rollback is under way goes into the record as stored, mark included.
$rr_made  = ss_repeat_swapped( $rr_root );
$rr_store = ss_process_options_on();
$rr_job   = Job::get();
$rr_mark  = function () {
	$stored                     = Job::get();
	$stored['cancel_requested'] = true;
	Job::log( $stored, 'Stored by another process.' );
	Job::save( $stored );
};
ss_process_options_other( $rr_store, $rr_mark );
$rr_job['error'] = 'A step failed.';
ss_layout_runner( 'note_rolling_back' )->invoke( null, $rr_job, false );
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && isset( $rr_stored['rolling_back']['error'] ) && 'A step failed.' === $rr_stored['rolling_back']['error'], 'a worker notes that a rollback is under way' );
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['cancel_requested'] ) && false !== strpos( implode( "\n", array_column( $rr_stored['log'], 1 ) ), 'Stored by another process.' ), 'in the record as the table holds it: what another process stored since the worker last read the record is kept' );
ss_repeat_end( $rr_made );

// The same for the note that a removal is over.
$rr_made  = ss_repeat_swapped( $rr_root );
$rr_store = ss_process_options_on();
$rr_job   = Job::get();
ss_process_options_other( $rr_store, $rr_mark );
call_user_func( ss_layout_runner( 'note_swap_cleared' )->invokeArgs( null, array( &$rr_job, 'mu-plugins' ) ) );
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['working_dirs']['mu-plugins']['swap_cleared'] ) && ! empty( $rr_stored['cancel_requested'] ), 'the note that a removal is over goes into the record as the table holds it too' );
ss_repeat_end( $rr_made );

// And for the heartbeat a rollback under a lease renews.
$rr_made                = ss_repeat_swapped( $rr_root );
$rr_record              = $rr_made['job'];
$rr_record['heartbeat'] = time() - 60;
Job::save( $rr_record );
$rr_store = ss_process_options_on();
$rr_job   = Job::get();
Job::acquire_slice_lock( $rr_job['id'] );
ss_process_options_other( $rr_store, $rr_mark );
$rr_alive = call_user_func( ss_layout_runner( 'rollback_pulse' )->invoke( null, $rr_job ) );
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( true === $rr_alive && is_array( $rr_stored ) && $rr_stored['heartbeat'] >= time() - 5, 'a rollback whose worker holds the lease renews the heartbeat of the stored record' );
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['cancel_requested'] ), 'in the record as the table holds it: what another process stored meanwhile is kept' );
ss_repeat_end( $rr_made );

// Cancel waits on live, and a worker stores a step it ran meanwhile. Cancel
// had read the record before: that read is now its own copy of the option.
$rr_made  = call_user_func( $rr_cancel_fixture );
$rr_store = ss_process_options_on();
$GLOBALS['ss_test_remote_post'] = function () use ( $rr_store ) {
	ss_process_options_other(
		$rr_store,
		function () {
			$stored            = Job::get();
			$stored['current'] = 1;
			Job::log( $stored, 'Stored by another process.' );
			Job::save( $stored );
		}
	);
	return new WP_Error( 'http_request_failed', 'Live did not answer.' );
};
$rr_cancelled                   = Sync_Runner::cancel_job();
ss_process_options_off();
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['cancel_requested'] ) && 1 === $rr_stored['current'] && false !== strpos( implode( "\n", array_column( $rr_stored['log'], 1 ) ), 'Stored by another process.' ), 'Cancel adds its mark to the record as the table holds it after live was told: what a worker stored during the wait is kept' );
ss_assert_same( $rr_stored, $rr_cancelled, 'and returns that record' );
ss_repeat_live_answers();
ss_repeat_end( $rr_made );

// A start that finishes the rollback of the sync before it saves that record
// with what it did, and so does what puts a stopped reset back. Neither
// writes it over the record of another job. Here the worker of each sync had
// put everything back and stopped before it saved, so the record still lists
// the directories and nothing is left to do but that save.
$rr_made          = ss_repeat_swapped( $rr_root );
$rr_record        = ss_repeat_failed( $rr_made['job'] );
call_user_func( $rr_worker( $rr_record ) );
$rr_store         = ss_process_options_on();
$rr_job           = Job::get();
$rr_replace       = function () {
	Job::delete();
	return Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
};
$rr_new           = ss_process_options_other( $rr_store, $rr_replace );
$rr_finished      = ss_layout_runner( 'finish_file_rollback' )->invokeArgs( null, array( &$rr_job ) );
ss_process_options_off();
ss_assert( true === $rr_finished && $rr_made['before'] === ss_repeat_now( $rr_made ), 'the rollback of a failed sync is finished from a copy of its record' );
ss_assert_same( $rr_new, Job::get(), 'and that copy is not saved over the record of the job another process created meanwhile' );
ss_layout_forget_job( $rr_new );
ss_repeat_end( $rr_made );

$rr_run   = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
call_user_func( $rr_worker( $rr_run['job'] ) );
$rr_store = ss_process_options_on();
$rr_job   = Job::get();
$rr_new   = ss_process_options_other( $rr_store, $rr_replace );
$rr_back  = ss_layout_runner( 'undo_abandoned_reset' )->invokeArgs( null, array( &$rr_job ) );
ss_process_options_off();
ss_assert( true === $rr_back && $rr_run['seeded'] === ss_layout_fs_listing( $rr_run['plugins'] ), 'a stopped reset is put back from a copy of its record' );
ss_assert_same( $rr_new, Job::get(), 'and that copy is not saved over the record of the job another process created meanwhile' );
ss_layout_forget_job( $rr_new );
ss_layout_engine_end( $rr_run );
$GLOBALS['ss_test_remote_get'] = null;

ss_test_section( 'A sync that is final: a worker stopped while the finalize step deletes the rollback copies' );

// A sync with no database swap reaches its finalize step with plugins/ and
// mu-plugins/ activated. The step stores that the sync is final, and only
// then deletes the rollback copies.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_finalizing( $rr_made['job'] );
$rr_copies  = array_map( 'ss_repeat_tree', $rr_made['copies'] );
$rr_stopped = ss_repeat_finalize_killed( $rr_made, 'marked' );
$rr_stored  = Job::get();
ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && ! empty( $rr_stored['files_final'] ), 'the finalize step of a sync with no database swap stores that the sync is final, in a record that still reads as running' );
ss_assert_same( $rr_copies, array_map( 'ss_repeat_tree', $rr_made['copies'] ), 'at that save both rollback copies still hold every entry: nothing a rollback would read is deleted before it' );
ss_assert( is_array( $rr_stored ) && array( 'plugins', 'mu-plugins' ) === array_keys( $rr_stored['working_dirs'] ), 'and the record still lists both directories, for whatever finishes the deletion' );
ss_repeat_end( $rr_made );

// Whatever takes the job up after a worker was killed in that deletion
// completes the sync. The copies no longer hold every entry, so nothing may
// be put back from them.
$rr_ways = array(
	'the next slice'                              => array(
		'done',
		function () {
			return Sync_Runner::process_slice();
		},
	),
	'a cancellation'                              => array(
		'done',
		function () {
			Sync_Runner::cancel_job();
			return Sync_Runner::process_slice();
		},
	),
	'a slice whose finalize step fails this time' => array(
		'done',
		function () {
			update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
			$GLOBALS['ss_test_remote_post'] = function () {
				return new WP_Error( 'http_request_failed', 'Live did not answer.' );
			};
			return Sync_Runner::process_slice();
		},
	),
	'a slice that finds a rollback noted'         => array(
		'done',
		function () {
			$noted                 = Job::get();
			$noted['rolling_back'] = array(
				'cancelled'  => false,
				'error'      => 'A later step failed.',
				'error_info' => null,
			);
			Job::save( $noted );
			return Sync_Runner::process_slice();
		},
	),
	'clean-up half an hour later'                 => array(
		'removed',
		function () {
			$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
			return Sync_Runner::cleanup();
		},
	),
	'a start half an hour later'                  => array(
		'replaced',
		function () use ( $rr_page_start ) {
			$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
			return Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
		},
	),
);
// What the record of the job is afterwards.
$rr_record_is = function ( $expected, array $job, $result ) {
	$stored = Job::get();
	if ( 'removed' === $expected ) {
		return null === $stored;
	}
	if ( 'replaced' === $expected ) {
		return is_array( $result ) && is_array( $stored ) && $job['id'] !== $result['id'] && $result['id'] === $stored['id'] && Job::is_active( $stored );
	}
	return is_array( $stored ) && $job['id'] === $stored['id'] && $expected === $stored['status'] && array() === $stored['working_dirs'] && ! isset( $stored['rolling_back'] ) && ! Job::is_cancel_requested( $job['id'] );
};
$rr_kills     = array(
	'marked'      => 'before it deleted anything',
	'first copy'  => 'part way through the rollback copy of plugins/',
	'second copy' => 'part way through the rollback copy of mu-plugins/',
);
foreach ( $rr_kills as $rr_where => $rr_said ) {
	foreach ( $rr_ways as $rr_way => $rr_next ) {
		$rr_what    = "killed {$rr_said}, then {$rr_way}";
		$rr_made    = ss_repeat_swapped( $rr_root );
		$rr_job     = ss_repeat_finalizing( $rr_made['job'] );
		$rr_stopped = ss_repeat_finalize_killed( $rr_made, $rr_where );
		$rr_stored  = Job::get();
		ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && ! empty( $rr_stored['files_final'] ) && array( 'plugins', 'mu-plugins' ) === array_keys( $rr_stored['working_dirs'] ), "{$rr_what}: the stored record reads as running, says the sync is final and lists both directories" );
		$rr_result                       = call_user_func( $rr_next[1] );
		$GLOBALS['ss_test_clock_offset'] = 0;
		ss_repeat_live_answers();
		ss_assert( ! is_wp_error( $rr_result ), "{$rr_what}: it goes through" );
		ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), "{$rr_what}: plugins/ and mu-plugins/ hold every entry live delivered and every entry the sync left in place" );
		ss_assert( ! file_exists( $rr_made['copies']['plugins'] ) && ! file_exists( $rr_made['copies']['mu-plugins'] ), "{$rr_what}: no rollback copy is left" );
		ss_assert_same( array( 'done' ), ss_repeat_reported( $rr_job['id'] ), "{$rr_what}: the sync is reported once, as done" );
		ss_assert( call_user_func( $rr_record_is, $rr_next[0], $rr_job, $rr_result ), "{$rr_what}: the record is {$rr_next[0]}" );
		ss_layout_forget_job( Job::get() );
		ss_repeat_end( $rr_made );
	}
}

// Killed one statement earlier, the sync is not final. Both copies are whole,
// and what stops it puts both directories back from them, as before.
$rr_before_final = array(
	'a cancellation'              => 'cancelled',
	'clean-up half an hour later' => 'removed',
	'a start half an hour later'  => 'replaced',
);
foreach ( $rr_before_final as $rr_way => $rr_expected ) {
	$rr_what    = "killed right before the sync is stored as final, then {$rr_way}";
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_job     = ss_repeat_finalizing( $rr_made['job'] );
	$rr_stopped = ss_repeat_finalize_killed( $rr_made, 'records' );
	$rr_stored  = Job::get();
	ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && empty( $rr_stored['files_final'] ), "{$rr_what}: the stored record reads as running and does not say the sync is final" );
	$rr_result                       = call_user_func( $rr_ways[ $rr_way ][1] );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_assert( ! is_wp_error( $rr_result ), "{$rr_what}: it goes through" );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_what}: both directories are put back as they were before the sync" );
	ss_assert( ! file_exists( $rr_made['copies']['plugins'] ) && ! file_exists( $rr_made['copies']['mu-plugins'] ), "{$rr_what}: the rollback copies are consumed" );
	ss_assert( ! in_array( 'done', ss_repeat_reported( $rr_job['id'] ), true ), "{$rr_what}: the sync is not reported as done" );
	ss_assert( call_user_func( $rr_record_is, $rr_expected, $rr_job, $rr_result ), "{$rr_what}: the record is {$rr_expected}" );
	ss_layout_forget_job( Job::get() );
	delete_option( Sync_Runner::OPT_SYNCED_PLUGINS );
	ss_repeat_end( $rr_made );
}

// A start that takes such a sync over does not store it as failed, not even
// for the time it needs to finish the deletion: killed in its turn, it would
// leave a sync that went through reading as abandoned. Start is pressed again.
$rr_taken_over = array(
	'part way through the rollback copy of plugins/' => false,
	'after it deleted both rollback copies'          => true,
);
foreach ( $rr_taken_over as $rr_said => $rr_all_deleted ) {
	$rr_what = "killed {$rr_said}, then a start half an hour later that is killed too";
	$rr_made = ss_repeat_swapped( $rr_root );
	$rr_job  = ss_repeat_finalizing( $rr_made['job'] );
	if ( $rr_all_deleted ) {
		$rr_stopped = ss_repeat_stopped(
			function () {
				Sync_Runner::process_slice();
			},
			function ( $saved ) {
				return ! empty( $saved['files_final'] ) && array() === $saved['working_dirs'];
			}
		);
	} else {
		$rr_stopped = ss_repeat_finalize_killed( $rr_made, 'first copy' );
	}
	$rr_stored = Job::get();
	ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && ! empty( $rr_stored['files_final'] ), "{$rr_what}: the stored record reads as running and says the sync is final" );
	$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 5;
	$rr_stopped                      = ss_repeat_stopped(
		function () use ( $rr_page_start ) {
			Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
		},
		function ( $saved ) use ( $rr_job ) {
			return $rr_job['id'] === $saved['id'];
		}
	);
	$rr_stored                       = Job::get();
	ss_assert( $rr_stopped && is_array( $rr_stored ) && $rr_job['id'] === $rr_stored['id'] && ! empty( $rr_stored['files_final'] ), "{$rr_what}: that start is killed at the first save it makes of the record" );
	ss_assert( is_array( $rr_stored ) && ! in_array( $rr_stored['status'], array( Job::S_FAILED, Job::S_CANCELLED ), true ) && false === strpos( (string) $rr_stored['error'], 'abandoned' ), "{$rr_what}: the record it leaves does not say that the sync failed or was abandoned" );
	$rr_started                      = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_assert( is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], "{$rr_what}: the start pressed again goes through" );
	ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), "{$rr_what}: nothing was put back: both directories hold what the sync brought in" );
	ss_assert( ! file_exists( $rr_made['copies']['plugins'] ) && ! file_exists( $rr_made['copies']['mu-plugins'] ), "{$rr_what}: no rollback copy is left for the new record to leave behind" );
	ss_assert_same( array(), array_values( array_diff( ss_repeat_reported( $rr_job['id'] ), array( 'done' ) ) ), "{$rr_what}: no report says the sync failed" );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );
}

// A rollback handed such a record puts nothing back, whoever calls it.
$rr_made = ss_repeat_swapped( $rr_root );
$rr_job  = ss_repeat_finalizing( $rr_made['job'] );
ss_repeat_finalize_killed( $rr_made, 'second copy' );
$rr_again = Job::get();
$rr_copy  = ss_repeat_tree( $rr_made['copies']['mu-plugins'] );
ss_assert_same( 0, $rr_rollback->invokeArgs( null, array( &$rr_again ) ), 'a rollback handed the record of a sync that is final puts no directory back' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'it removes nothing the sync brought in' );
ss_assert( $rr_copy === ss_repeat_tree( $rr_made['copies']['mu-plugins'] ) && Job::get() === $rr_again, 'and leaves the half-deleted copy and the record as they are, for the slice that completes the sync' );
ss_repeat_end( $rr_made );

// A sync that ran to its end is stored as done, and its record goes on saying
// that it is final. A clean-up of that record has nothing to complete: it
// reports nothing a second time, and removes the record.
$rr_made   = ss_repeat_swapped( $rr_root );
$rr_job    = ss_repeat_finalizing( $rr_made['job'] );
$rr_sliced = Sync_Runner::process_slice();
ss_assert( is_array( $rr_sliced ) && Job::S_DONE === $rr_sliced['status'] && ! empty( $rr_sliced['files_final'] ) && array( 'done' ) === ss_repeat_reported( $rr_job['id'] ), 'a sync with no database swap that runs to its end is stored as done and final, and reported once' );
$rr_logged  = Job::read_log_file( $rr_job['id'] );
$rr_cleaned = Sync_Runner::cleanup();
ss_assert( ! is_wp_error( $rr_cleaned ) && null === Job::get(), 'a clean-up after it goes through and removes the record' );
ss_assert_same( array( 'done' ), ss_repeat_reported( $rr_job['id'] ), 'it does not report the sync a second time' );
ss_assert( is_string( $rr_logged ) && '' !== $rr_logged && Job::read_log_file( $rr_job['id'] ) === $rr_logged && false === strpos( $rr_logged, 'had already finished' ), 'and adds no line to the job log: nothing of the sync was left to finish' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'both directories keep what the sync brought in' );
ss_repeat_end( $rr_made );

// A sync that is final, killed part way through the rollback copy of
// plugins/, and whose record was then stored as failed: what took it up was
// killed between that save and completing it. A start finds a failed record
// that lists working directories. It completes that sync as done, deletes
// what is left of its copies, and puts nothing back from them.
$rr_made = ss_repeat_swapped( $rr_root );
$rr_job  = ss_repeat_finalizing( $rr_made['job'] );
ss_repeat_finalize_killed( $rr_made, 'first copy' );
Job::release_slice_lock();
$rr_stored = ss_repeat_failed( Job::get() );
ss_assert( ! empty( $rr_stored['files_final'] ) && array( 'plugins', 'mu-plugins' ) === array_keys( $rr_stored['working_dirs'] ) && is_dir( $rr_made['copies']['plugins'] ) && is_dir( $rr_made['copies']['mu-plugins'] ), 'a record stored as failed says the sync is final and still lists both directories, with a copy of each on disk' );
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], 'a start over that record goes through' );
ss_assert_same( array( 'done' ), ss_repeat_reported( $rr_job['id'] ), 'the sync on record is reported as done, once: it had finished' );
ss_assert_same( $rr_made['swapped'], ss_repeat_now( $rr_made ), 'nothing is put back from the half-deleted copy: both directories hold what the sync brought in' );
ss_assert( ! file_exists( $rr_made['copies']['plugins'] ) && ! file_exists( $rr_made['copies']['mu-plugins'] ), 'and no rollback copy is left behind for the new record' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

// A reset whose database had nothing to swap: what it changed among the
// links is final from the same save on. The worker is killed while it deletes
// what the reset replaced in plugins/.
foreach ( $rr_ways as $rr_way => $rr_next ) {
	$rr_what    = "a reset killed while its finalize step deletes what it replaced, then {$rr_way}";
	$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
	$rr_job     = ss_repeat_finalizing( $rr_run['job'] );
	$rr_stopped = ss_repeat_stopped(
		function () {
			Sync_Runner::process_slice();
		},
		function ( $saved ) {
			return ! empty( $saved['files_final'] );
		}
	);
	$rr_stored  = Job::get();
	ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && 'applied' === $rr_stored['reset_links']['plugins']['state'] && is_dir( $rr_run['sides']['old'] . '/folder-here' ) && is_dir( $rr_run['backup'] ), "{$rr_what}: the step stores that the sync is final before it deletes a side directory or a rollback copy" );
	$rr_laid = ss_layout_fs_listing( $rr_run['plugins'] );
	$rr_mu   = ss_repeat_tree( $rr_run['mu'] );
	ss_test_rmrf( $rr_run['sides']['old'] . '/folder-here' );
	$rr_result                       = call_user_func( $rr_next[1] );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_repeat_live_answers();
	ss_assert( ! is_wp_error( $rr_result ), "{$rr_what}: it goes through" );
	ss_assert_same( $rr_laid, ss_layout_fs_listing( $rr_run['plugins'] ), "{$rr_what}: plugins/ keeps the links and folders the reset laid out: no link is put back from a side directory that no longer holds everything" );
	ss_assert( 'live\'s akismet' === @file_get_contents( $rr_run['plugins'] . '/akismet/akismet.php' ) && $rr_mu === ss_repeat_tree( $rr_run['mu'] ), "{$rr_what}: plugins/ and mu-plugins/ keep the content live delivered" );
	ss_assert( ! file_exists( $rr_run['sides']['old'] ) && ! file_exists( $rr_run['sides']['new'] ) && ! file_exists( $rr_run['backup'] ) && ! file_exists( $rr_run['mu_copy'] ), "{$rr_what}: no side directory and no rollback copy is left" );
	ss_assert_same( array( 'done' ), ss_repeat_reported( $rr_job['id'] ), "{$rr_what}: the reset is reported once, as done" );
	ss_assert( call_user_func( $rr_record_is, $rr_next[0], $rr_job, $rr_result ), "{$rr_what}: the record is {$rr_next[0]}" );
	$rr_stored = Job::get();
	ss_assert( 'done' !== $rr_next[0] || ( is_array( $rr_stored ) && 'final' === $rr_stored['reset_links']['plugins']['state'] ), "{$rr_what}: its journal says the links are final" );
	ss_layout_forget_job( $rr_stored );
	ss_layout_engine_end( $rr_run );
}
$GLOBALS['ss_test_remote_get'] = null;

ss_test_section( 'Rollback run again: a clean-up that is stopped while it puts the directories back' );

// A sync with no database swap stopped with plugins/ and mu-plugins/
// activated, and its record has read as running for half an hour. Clean-up
// stores it as failed before it puts anything back: a clean-up that is killed
// in its turn then leaves no job for a slice to run forward, and nothing that
// refuses the next clean-up or start.
$rr_cuts = array(
	'before it removed anything'                         => 'first save',
	'part way through removing what the swap brought in' => 'removing',
	'once it had removed what the swap brought in'       => 'cleared',
	'part way through moving the copy back'              => 'moving back',
);
foreach ( $rr_cuts as $rr_said => $rr_cut_at ) {
	foreach ( array( 'a slice and clean-up again', 'a start' ) as $rr_way ) {
		$rr_what             = "clean-up killed {$rr_said}, then {$rr_way}";
		$rr_made             = ss_repeat_swapped( $rr_root );
		$rr_job              = ss_repeat_finalizing( $rr_made['job'] );
		$rr_job['heartbeat'] = $rr_job['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
		Job::save( $rr_job );
		$rr_at_first = function () {
			return true;
		};
		$rr_stopped  = ss_repeat_stopped(
			function () {
				Sync_Runner::cleanup();
			},
			in_array( $rr_cut_at, array( 'first save', 'removing' ), true ) ? $rr_at_first : ss_repeat_mu_cleared( $rr_made )
		);
		if ( 'removing' === $rr_cut_at ) {
			// It had removed the first of the two entries the swap brought into mu-plugins/.
			ss_test_rmrf( $rr_made['mu'] . '/sandbox-sync' );
		} elseif ( 'moving back' === $rr_cut_at ) {
			@rename( $rr_made['copies']['mu-plugins'] . '/sandbox-sync.php', $rr_made['mu'] . '/sandbox-sync.php' );
		}
		// The lease of the clean-up that was killed has run out.
		Job::release_slice_lock();
		$rr_stored = Job::get();
		ss_assert( $rr_stopped && is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && 'Job abandoned (no heartbeat).' === $rr_stored['error'] && array( 'plugins', 'mu-plugins' ) === array_keys( $rr_stored['working_dirs'] ), "{$rr_what}: the stored record is of a failed job, abandoned, that still lists both directories" );
		if ( 'a start' === $rr_way ) {
			$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
			ss_assert( is_array( $rr_started ) && $rr_job['id'] !== $rr_started['id'], "{$rr_what}: the start goes through" );
		} else {
			$rr_then   = ss_repeat_now( $rr_made );
			$rr_sliced = Sync_Runner::process_slice();
			ss_assert( is_array( $rr_sliced ) && Job::S_FAILED === $rr_sliced['status'] && $rr_stored === Job::get(), "{$rr_what}: the slice runs no step of that job and does not end it as done" );
			ss_assert_same( $rr_then, ss_repeat_now( $rr_made ), "{$rr_what}: the slice leaves both directories as they are" );
			$rr_cleaned = Sync_Runner::cleanup();
			ss_assert( ! is_wp_error( $rr_cleaned ) && null === Job::get(), "{$rr_what}: clean-up run again is not refused, and removes the record" );
		}
		ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_what}: the restore is finished: both directories are as they were before the sync" );
		ss_assert( ! file_exists( $rr_made['copies']['plugins'] ) && ! file_exists( $rr_made['copies']['mu-plugins'] ), "{$rr_what}: no rollback copy is left" );
		ss_layout_forget_job( Job::get() );
		ss_repeat_end( $rr_made );
	}
}

// A record that reads as running and says an undo removed what the swap
// brought into a directory: whatever left it so, no step of that job runs
// again. The slice ends the job and finishes the restore.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_job     = ss_repeat_finalizing( $rr_made['job'] );
$rr_stopped = ss_repeat_stopped( $rr_worker( $rr_job ), ss_repeat_mu_cleared( $rr_made ) );
$rr_stored  = Job::get();
ss_assert( $rr_stopped && Job::is_active( $rr_stored ) && ! empty( $rr_stored['working_dirs']['mu-plugins']['swap_cleared'] ) && empty( $rr_stored['rolling_back'] ), 'a record reads as running and notes nothing of a rollback but the removal in mu-plugins/' );
ss_assert_same( array(), ss_repeat_tree( $rr_made['mu'] ), 'mu-plugins/ holds nothing: every entry is in the rollback copy' );
$rr_sliced = Sync_Runner::process_slice();
ss_assert_same( Job::S_FAILED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'the next slice does not run the finalize step on it: the job ends failed' );
ss_assert( is_array( $rr_sliced ) && false !== strpos( (string) $rr_sliced['error'], 'mu-plugins/' ) && false !== strpos( (string) $rr_sliced['error'], 'its directories are being put back as they were before it.' ) && 'failed' === $rr_sliced['steps'][0]['status'], 'its error names the directory that was being put back, and says that the directories are being put back, not that they are' );
ss_assert( is_array( $rr_sliced ) && 0 === strpos( (string) $rr_sliced['error_info']['remediation'], 'Start the sync again.' ) && 1 === substr_count( $rr_sliced['error'] . ' ' . $rr_sliced['error_info']['remediation'], 'Start the sync again' ), 'shown with its next step, it says once to start the sync again' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and the restore is finished: both directories are as they were before the sync' );
ss_assert( ! file_exists( $rr_made['copies']['mu-plugins'] ) && ! file_exists( $rr_made['copies']['plugins'] ), 'the rollback copies are consumed, not deleted with entries in them' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && array() === $rr_stored['working_dirs'], 'the stored record is of a failed job with no working directory' );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback run again: what the note of a removal is written into' );

// The note goes into the stored record of the job it is for, and of the
// directory it is for. A worker that lost its job to another writes nothing.
$rr_note            = ss_layout_runner( 'note_swap_cleared' );
$rr_made            = ss_repeat_swapped( $rr_root );
$rr_held            = $rr_made['job'];
$rr_other           = $rr_made['job'];
$rr_other['id']     = 'anotherjob01';
Job::save( $rr_other );
call_user_func( $rr_note->invokeArgs( null, array( &$rr_held, 'mu-plugins' ) ) );
ss_assert_same( $rr_other, Job::get(), 'a note for a job whose record was replaced by another job\'s leaves that record as it is' );
$rr_gone = $rr_made['job'];
unset( $rr_gone['working_dirs']['mu-plugins'] );
Job::save( $rr_gone );
$rr_held = $rr_made['job'];
call_user_func( $rr_note->invokeArgs( null, array( &$rr_held, 'mu-plugins' ) ) );
ss_assert_same( $rr_gone, Job::get(), 'a note for a directory the stored record no longer lists leaves that record as it is' );
ss_repeat_end( $rr_made );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused removal below happens there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	// The removal fails: mu-plugins/ is read-only, and so does every move
	// back. The undo stores which of live's entries it could not remove, with
	// the note that the removal is over.
	$rr_made   = ss_repeat_swapped( $rr_root );
	$rr_record = ss_repeat_failed( $rr_made['job'] );
	$rr_again  = $rr_record;
	ss_repeat_chmod( array( $rr_made['mu'] ), 0555 );
	try {
		// The removal warns of the entry it cannot delete.
		@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	} finally {
		ss_repeat_chmod( array( $rr_made['mu'] ), 0755 );
	}
	$rr_stored = Job::get();
	ss_assert( is_array( $rr_stored ) && ! empty( $rr_stored['working_dirs']['mu-plugins']['swap_cleared'] ), 'an undo whose removal fails stores that the removal is over' );
	$rr_expect = ss_repeat_noted(
		$rr_made['mu'],
		array(
			'sandbox-sync'     => 'both',
			'sandbox-sync.php' => 'both',
		)
	);
	ss_assert_same( $rr_expect, is_array( $rr_stored ) && isset( $rr_stored['working_dirs']['mu-plugins']['swap_leftover'] ) ? $rr_stored['working_dirs']['mu-plugins']['swap_leftover'] : null, 'in the same record it stores the entries it could not remove, each as one the sandbox had under that name too, with the inode that tells it from an entry put under that name later' );
	ss_assert( isset( $rr_again['rollback_incomplete'] ) && array( 'mu-plugins' ) === $rr_again['rollback_incomplete'] && array( 'mu-plugins' ) === array_keys( $rr_again['working_dirs'] ), 'the job reports the directory as not put back, and keeps its state and no other' );
	ss_assert( ! empty( $rr_again['working_dirs']['mu-plugins']['swap_cleared'] ) && isset( $rr_again['working_dirs']['mu-plugins']['swap_leftover'] ) && $rr_expect === $rr_again['working_dirs']['mu-plugins']['swap_leftover'], 'that state carries both notes too, for a run from the job as the worker holds it' );
	ss_assert_same( $rr_made['before']['mu-plugins'], ss_repeat_tree( $rr_made['copies']['mu-plugins'] ), 'the rollback copy holds every entry: none could be moved into the read-only directory' );
	// The directory can be written again. A run from that job removes what
	// the first could not, and moves everything back.
	$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	ss_assert_same( $rr_made['before']['mu-plugins'], ss_repeat_tree( $rr_made['mu'] ), 'a run from that job removes the entries the first run could not, and moves the sandbox\'s back under their names: mu-plugins/ is as it was before the sync' );
	ss_assert( ! file_exists( $rr_made['copies']['mu-plugins'] ) && array() === $rr_again['working_dirs'] && empty( $rr_again['rollback_incomplete'] ), 'the rollback copy is consumed, the job keeps no state of the directory and no longer reports it' );
	ss_assert_same( 1, count( preg_grep( '/^Rollback of mu-plugins\/ completed/', array_column( $rr_again['log'], 1 ) ) ), 'and the job log says that the rollback of the directory is complete' );
	ss_repeat_end( $rr_made );
}

ss_test_section( 'Rollback of a directory: entries of live\'s the removal cannot delete' );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused removals below happen there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	// How often the stored job says that a directory is not back.
	$rr_said = function ( $dir ) {
		$stored = Job::get();
		return is_array( $stored ) ? count( preg_grep( '/^ROLLBACK OF ' . preg_quote( $dir, '/' ) . '\/ INCOMPLETE/', array_column( $stored['log'], 1 ) ) ) : -1;
	};
	// What the stored job notes of the entries it could not remove from plugins/.
	$rr_leftover = function () {
		$stored = Job::get();
		return is_array( $stored ) && isset( $stored['working_dirs']['plugins']['swap_leftover'] ) ? $stored['working_dirs']['plugins']['swap_leftover'] : null;
	};

	// A failed sync rolls plugins/ back. Two of the folders it brought in
	// cannot be deleted: live's akismet, whose name the sandbox's own akismet
	// has too, and from-live, which only live has.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	ss_assert( ! file_exists( $rr_plugins . '/index.php' ), 'the removal goes on past an entry it cannot delete: live\'s index.php, which comes after both, is gone' );
	ss_assert_same(
		ss_repeat_noted(
			$rr_plugins,
			array(
				'akismet'   => 'both',
				'from-live' => 'only',
			)
		),
		call_user_func( $rr_leftover ),
		'the record names the two entries that were not removed: one the sandbox had an entry of that name for, and one only live has'
	);
	ss_assert_same( 'a plugin the sync removes', @file_get_contents( $rr_plugins . '/legacy/legacy.php' ), 'the move back goes on past akismet, whose name is taken: the sandbox\'s legacy is back' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'the rollback copy holds the sandbox\'s akismet and nothing else' );
	ss_assert( 'live\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ) && is_dir( $rr_plugins . '/from-live' ), 'the two folders that could not be deleted are still in plugins/' );
	ss_assert( isset( $rr_again['rollback_incomplete'] ) && array( 'plugins' ) === $rr_again['rollback_incomplete'] && array( 'plugins' ) === array_keys( $rr_again['working_dirs'] ), 'the job reports plugins/ as not put back and keeps its state; mu-plugins/ is back' );
	ss_assert_same( 1, call_user_func( $rr_said, 'plugins' ), 'the job log says once that plugins/ is not back' );
	// Nothing starts, however often it is tried, and the log is not filled.
	$rr_refused = null;
	for ( $rr_try = 0; $rr_try < 3; $rr_try++ ) {
		$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	}
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'a start is refused while those entries are there' );
	$rr_text = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( false !== strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, $rr_plugins ) && false === strpos( $rr_text, $rr_made['copies']['mu-plugins'] ), 'the refusal names the rollback copy of plugins/ and plugins/ itself, and nothing of mu-plugins/' );
	ss_assert( false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live.' ), 'it names the entry that is in the way of the one in the copy, and the one the sync brought in and could not remove' );
	ss_assert_same( 1, call_user_func( $rr_said, 'plugins' ), 'three refused starts add no line to the job log: it still says once that plugins/ is not back' );
	ss_assert( 'live\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ) && 'the sandbox\'s akismet' === @file_get_contents( $rr_copy . '/akismet/akismet.php' ) && 'a plugin the sync removes' === @file_get_contents( $rr_plugins . '/legacy/legacy.php' ), 'and they change nothing: the sandbox\'s akismet is in the copy, and its legacy stays where it was moved back to' );
	// from-live can be deleted again: the next start removes it, and says what is left.
	ss_repeat_chmod( array( $rr_plugins . '/from-live' ), 0755 );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && ! file_exists( $rr_plugins . '/from-live' ), 'once from-live can be deleted, the next start removes it and is still refused for akismet' );
	ss_assert( false === strpos( $rr_text, 'from-live' ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ), 'the refusal no longer names from-live' );
	ss_assert_same( ss_repeat_noted( $rr_plugins, array( 'akismet' => 'both' ) ), call_user_func( $rr_leftover ), 'nor does the record' );
	ss_assert_same( 2, call_user_func( $rr_said, 'plugins' ), 'the job log says what is left now, in a second line' );
	// live's akismet can be deleted again.
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once live\'s akismet can be deleted too, the next start goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'after it removed live\'s akismet and moved the sandbox\'s back: both directories are as they were before the sync' );
	ss_assert( ! file_exists( $rr_copy ), 'with the rollback copy consumed' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The same refusal. The person takes live's akismet out of plugins/ by
	// hand. A run moves the sandbox's akismet back under that name, and no
	// run after it deletes it, though the record names akismet.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0755 );
	ss_test_rmrf( $rr_plugins . '/akismet' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert_same( 'the sandbox\'s akismet', @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'once the person freed the name, the next start moves the sandbox\'s akismet back' );
	ss_assert( ! file_exists( $rr_copy ), 'the rollback copy is empty, and removed' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'that start is refused all the same: plugins/ still holds from-live, which the sync brought in' );
	ss_assert( false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live.' ) && false === strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, $rr_plugins ), 'the refusal names from-live and plugins/, and no rollback copy: there is none left' );
	$rr_stored = Job::get();
	ss_assert( is_array( $rr_stored ) && array( 'plugins' ) === array_keys( $rr_stored['working_dirs'] ) && in_array( 'plugins', (array) $rr_stored['rollback_incomplete'], true ), 'the record keeps the state of plugins/ and reports it as not put back, without a rollback copy' );
	ss_assert_same( ss_repeat_noted( $rr_plugins, array( 'from-live' => 'only' ) ), call_user_func( $rr_leftover ), 'and no longer names akismet' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && 'the sandbox\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'a start after it is refused too, and does not delete the sandbox\'s akismet for having the name of an entry that could not be removed' );
	// The person removes from-live by hand as well.
	ss_repeat_chmod( array( $rr_plugins . '/from-live' ), 0755 );
	ss_test_rmrf( $rr_plugins . '/from-live' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the person removed from-live too, the next start goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The record of the first run names akismet as an entry the sandbox had
	// too. The person frees the name and moves the sandbox's akismet back by
	// hand, with another file in it. No run deletes that folder.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0755 );
	ss_test_rmrf( $rr_plugins . '/akismet' );
	rename( $rr_copy . '/akismet', $rr_plugins . '/akismet' );
	file_put_contents( $rr_plugins . '/akismet/notes.txt', 'written by the person' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'after the person moved the last entry back by hand, the next start goes through' );
	ss_assert( 'the sandbox\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ) && 'written by the person' === @file_get_contents( $rr_plugins . '/akismet/notes.txt' ), 'the folder the person moved back is untouched' );
	ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_plugins . '/from-live' ) && ! file_exists( $rr_plugins . '/index.php' ), 'the empty copy is removed, and nothing of live\'s is left in plugins/: the first run had removed the rest' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The entry that cannot be deleted is one only live has. Every entry of
	// the sandbox is moved back and the copy is removed, and still nothing
	// starts while that entry is in plugins/.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/from-live' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	ss_assert( ! file_exists( $rr_copy ) && 'the sandbox\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'a rollback that cannot delete an entry only live has moves every entry of the sandbox back and removes the copy' );
	ss_assert( array( 'plugins' ) === array_keys( $rr_again['working_dirs'] ) && isset( $rr_again['rollback_incomplete'] ) && array( 'plugins' ) === $rr_again['rollback_incomplete'], 'it is not complete: the job keeps the state of plugins/ and reports it as not put back' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'a start is refused while plugins/ holds an entry the sync brought in, though no rollback copy is left' );
	$rr_stored = Job::get();
	ss_assert( is_array( $rr_stored ) && $rr_made['job']['id'] === $rr_stored['id'], 'and the record of the failed sync is not replaced' );
	ss_repeat_chmod( array( $rr_plugins . '/from-live' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the entry can be deleted, the next start removes it and goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'and both directories are as they were before the sync' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// A run after the first deletes an entry under a name the record lists
	// only while it is still the entry the first run could not delete: the
	// record holds its inode. What a person put under that name since is
	// another entry, and is not the rollback's to delete.
	//
	// Where a test stands for someone who deleted an entry, it moves that
	// entry out of plugins/ instead: some filesystems give the next entry
	// created the inode of one just deleted, and these tests are about an
	// entry that reads as another one.
	//
	// The person takes live's akismet out of plugins/ and puts an akismet of
	// their own there, while the copy still holds the sandbox's.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	Job::release_slice_lock();
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0755 );
	$rr_noted = call_user_func( $rr_leftover );
	ss_assert_same( ss_repeat_noted( $rr_plugins, array( 'akismet' => 'both' ) ), $rr_noted, 'the record names live\'s akismet, which could not be deleted, with its inode' );
	rename( $rr_plugins . '/akismet', $rr_made['root'] . '/lives-akismet' );
	ss_repeat_put( $rr_plugins, array( 'akismet/akismet.php' => 'installed by the person since' ) );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert_same( 'installed by the person since', @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'an akismet the person put in plugins/ since, under the name of live\'s, is not deleted by the next start' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'that start is refused: the rollback of plugins/ is not over' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'the rollback copy still holds the sandbox\'s akismet' );
	ss_assert( false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'In plugins/, rename or remove only the entries named, then start again' ), 'the refusal names akismet as in the way, and says what to do' );
	ss_assert_same( $rr_noted, call_user_func( $rr_leftover ), 'the record names akismet as before' );
	$rr_stored = Job::get();
	ss_assert_same( 1, is_array( $rr_stored ) ? count( preg_grep( '/Left akismet in .* not known to be the entry the sync brought in/', array_column( $rr_stored['log'], 1 ) ) ) : -1, 'and the job log says that akismet was left, and why' );
	// The person moves it out of the way.
	rename( $rr_plugins . '/akismet', $rr_made['root'] . '/the-persons-akismet' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the person moved their akismet out of the way, the next start goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync, the sandbox\'s akismet included' );
	ss_assert_same( 'installed by the person since', @file_get_contents( $rr_made['root'] . '/the-persons-akismet/akismet.php' ), 'and the person\'s akismet where they moved it' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// A run after the first deleted from-live and was killed before it stored
	// that: the record still names from-live, which is gone. A plugin of that
	// name is installed before the next start, while akismet is still stuck.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	Job::release_slice_lock();
	ss_repeat_chmod( array( $rr_plugins . '/from-live' ), 0755 );
	$rr_noted = call_user_func( $rr_leftover );
	rename( $rr_plugins . '/from-live', $rr_made['root'] . '/deleted-by-the-killed-run' );
	ss_repeat_put( $rr_plugins, array( 'from-live/from-live.php' => 'installed by the person since' ) );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert_same( 'installed by the person since', @file_get_contents( $rr_plugins . '/from-live/from-live.php' ), 'a plugin installed under a name the record still lists, of an entry that is gone, is not deleted by the next start' );
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live.' ), 'that start is refused, and names akismet as in the way and from-live as not removed' );
	ss_assert_same( $rr_noted, call_user_func( $rr_leftover ), 'the record names both as before' );
	// Live's akismet can be deleted again: the sandbox's returns, and the
	// rollback stays unfinished for the name the person's plugin holds.
	ss_repeat_chmod( array( $rr_plugins . '/akismet' ), 0755 );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( 'the sandbox\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ) && ! file_exists( $rr_copy ), 'once live\'s akismet can be deleted, the next start deletes it, the entry the record names, and moves the sandbox\'s back' );
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live.' ) && false === strpos( $rr_text, 'akismet' ), 'it is refused for from-live alone' );
	ss_assert_same( 'installed by the person since', @file_get_contents( $rr_plugins . '/from-live/from-live.php' ), 'and the person\'s plugin is still there' );
	rename( $rr_plugins . '/from-live', $rr_made['root'] . '/the-persons-plugin' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the person moved their plugin out of the way, the next start goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The entry is the one the record names for as long as it is the same
	// folder, whatever happens inside it: a folder in live's akismet refuses,
	// and the person deletes a file of that akismet by hand before they
	// correct the folder. The next start deletes what is left of it.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_put(
		$rr_plugins . '/akismet',
		array(
			'inc/inc.php' => 'a second file of live\'s akismet',
			'zz.php'      => 'a third',
		)
	);
	ss_repeat_chmod( array( $rr_plugins . '/akismet/inc' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	Job::release_slice_lock();
	$rr_noted = call_user_func( $rr_leftover );
	ss_assert( ss_repeat_noted( $rr_plugins, array( 'akismet' => 'both' ) ) === $rr_noted && ! file_exists( $rr_plugins . '/akismet/akismet.php' ) && is_file( $rr_plugins . '/akismet/zz.php' ), 'the record names live\'s akismet, which the first run emptied in part' );
	unlink( $rr_plugins . '/akismet/zz.php' );
	touch( $rr_plugins . '/akismet', time() + 600 );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/inc' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'a folder that changed inside since the record was written is still the entry it names: the next start deletes it and goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync' );
	ss_assert( ! file_exists( $rr_copy ), 'and the rollback copy consumed' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// A record that names the entries and does not say which they were: the
	// names alone, each with 'both' or 'only'. Nothing under such a name is
	// deleted. The refusal names them, and the person takes them out.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0755 );
	$rr_again['working_dirs']['plugins']['swap_leftover'] = array(
		'akismet'   => 'both',
		'from-live' => 'only',
	);
	Job::save( $rr_again );
	Job::release_slice_lock();
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( 'live\'s akismet' === @file_get_contents( $rr_plugins . '/akismet/akismet.php' ) && 'a plugin only live has' === @file_get_contents( $rr_plugins . '/from-live/from-live.php' ), 'a start over a record that names entries without their inode deletes neither, though both could be deleted' );
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live.' ), 'it is refused, and names akismet as in the way and from-live as not removed' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'the rollback copy still holds the sandbox\'s akismet' );
	ss_test_rmrf( $rr_plugins . '/akismet' );
	ss_test_rmrf( $rr_plugins . '/from-live' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the person removed both, the next start goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The worker is killed at the save that notes what it could not remove,
	// before it moves anything back.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0555 );
	$rr_stopped = @ss_repeat_stopped(
		$rr_worker( $rr_record ),
		function ( $saved ) {
			return ! empty( $saved['working_dirs']['plugins']['swap_cleared'] );
		}
	);
	ss_repeat_chmod( array( $rr_plugins . '/akismet', $rr_plugins . '/from-live' ), 0755 );
	ss_assert(
		$rr_stopped && ss_repeat_noted(
			$rr_plugins,
			array(
				'akismet'   => 'both',
				'from-live' => 'only',
			)
		) === call_user_func( $rr_leftover ),
		'the save that says the removal is over names the entries that were not removed'
	);
	ss_assert_same( array( 'akismet/akismet.php', 'legacy/legacy.php' ), array_keys( (array) ss_repeat_tree( $rr_copy ) ), 'at that save nothing is moved back yet: the copy holds both entries of the sandbox' );
	Job::release_slice_lock();
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'the next start finishes the rollback and goes through' );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'both directories are as they were before the sync: the two entries are removed, and the sandbox\'s are back' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// The first run met a plugins/ that refused everything: nothing of live's
	// could be removed from it and nothing moved back into it. The run that
	// comes next has three entries to delete, two to move back and the copy to
	// remove. It is killed between any two of them, in whatever order it takes
	// them: each state it can leave is built here, and the start after it has
	// to end with plugins/ as it was, the sandbox's akismet included.
	$rr_steps = array(
		'live\'s akismet deleted'         => function ( $plugins, $copy ) {
			rmdir( $plugins . '/akismet' );
		},
		'from-live deleted'               => function ( $plugins, $copy ) {
			rmdir( $plugins . '/from-live' );
		},
		'live\'s index.php deleted'       => function ( $plugins, $copy ) {
			unlink( $plugins . '/index.php' );
		},
		'the sandbox\'s akismet moved back' => function ( $plugins, $copy ) {
			rename( $copy . '/akismet', $plugins . '/akismet' );
		},
		'legacy moved back'               => function ( $plugins, $copy ) {
			rename( $copy . '/legacy', $plugins . '/legacy' );
		},
		'the copy removed'                => function ( $plugins, $copy ) {
			rmdir( $copy );
		},
	);
	$rr_names = array_keys( $rr_steps );
	$rr_built = 0;
	for ( $rr_mask = 0; $rr_mask < 64; $rr_mask++ ) {
		$rr_done = array();
		foreach ( $rr_names as $rr_bit => $rr_name ) {
			if ( $rr_mask & ( 1 << $rr_bit ) ) {
				$rr_done[] = $rr_name;
			}
		}
		// The sandbox's akismet takes the name live's had; the copy goes last.
		if ( in_array( $rr_names[3], $rr_done, true ) && ! in_array( $rr_names[0], $rr_done, true ) ) {
			continue;
		}
		if ( in_array( $rr_names[5], $rr_done, true ) && ( ! in_array( $rr_names[3], $rr_done, true ) || ! in_array( $rr_names[4], $rr_done, true ) ) ) {
			continue;
		}
		$rr_what    = empty( $rr_done ) ? 'a run killed before its first step' : 'a run killed with ' . implode( ', ', $rr_done );
		$rr_made    = ss_repeat_swapped( $rr_root );
		$rr_record  = ss_repeat_failed( $rr_made['job'] );
		$rr_plugins = $rr_made['plugins'];
		$rr_copy    = $rr_made['copies']['plugins'];
		$rr_again   = $rr_record;
		ss_repeat_chmod( array( $rr_plugins ), 0555 );
		try {
			@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
		} finally {
			ss_repeat_chmod( array( $rr_plugins ), 0755 );
		}
		Job::save( $rr_again );
		if ( 0 === $rr_built++ ) {
			ss_assert_same(
				ss_repeat_noted(
					$rr_plugins,
					array(
						'akismet'   => 'both',
						'from-live' => 'only',
						'index.php' => 'only',
					)
				),
				call_user_func( $rr_leftover ),
				'a rollback that can remove nothing from plugins/ names every entry the sync brought in'
			);
			ss_assert( array( 'akismet/akismet.php', 'legacy/legacy.php' ) === array_keys( (array) ss_repeat_tree( $rr_copy ) ) && is_dir( $rr_plugins . '/akismet' ) && is_file( $rr_plugins . '/index.php' ), 'and moves nothing back: the copy holds both entries of the sandbox, and plugins/ what could not be removed' );
		}
		foreach ( $rr_done as $rr_name ) {
			call_user_func( $rr_steps[ $rr_name ], $rr_plugins, $rr_copy );
		}
		clearstatcache( true );
		$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
		ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], "{$rr_what}: the next start goes through" );
		ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), "{$rr_what}: both directories are as they were before the sync, with the sandbox's akismet" );
		ss_assert( ! file_exists( $rr_copy ), "{$rr_what}: no rollback copy is left" );
		ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
		ss_repeat_end( $rr_made );
	}
	ss_assert_same( 28, $rr_built, 'every state a killed run can leave was built' );
}

ss_test_section( 'Rollback of a directory: the move back goes on past an entry it cannot move' );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused move below happens there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	// The sandbox's akismet cannot leave the rollback copy: a read-only
	// folder cannot change parents. Its name is free in plugins/.
	$rr_made    = ss_repeat_swapped( $rr_root );
	$rr_record  = ss_repeat_failed( $rr_made['job'] );
	$rr_plugins = $rr_made['plugins'];
	$rr_copy    = $rr_made['copies']['plugins'];
	$rr_again   = $rr_record;
	ss_repeat_chmod( array( $rr_copy . '/akismet' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	ss_assert_same( 'a plugin the sync removes', @file_get_contents( $rr_plugins . '/legacy/legacy.php' ), 'the entry that comes after the one that cannot be moved is back' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'and the copy holds the one entry that could not be moved' );
	$rr_logged = implode( "\n", preg_grep( '/^ROLLBACK OF plugins\/ INCOMPLETE/', array_column( $rr_again['log'], 1 ) ) );
	ss_assert( false !== strpos( $rr_logged, 'akismet' ) && false === strpos( $rr_logged, 'legacy' ) && false !== strpos( $rr_logged, 'are kept in ' . $rr_copy ), 'the job log names that entry, not the one that is back, and the copy' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && false !== strpos( $rr_text, $rr_copy ) && false === strpos( $rr_text, 'In the way' ), 'a start is refused, and the refusal names the copy and no entry in the way: the name is free' );
	ss_assert( false !== strpos( $rr_text, 'Not moved, though the name is free there: akismet.' ), 'it names the entry that could not be moved' );
	ss_repeat_chmod( array( $rr_copy . '/akismet' ), 0755 );
	$rr_again = Job::get();
	$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'once the folder can be moved, a rollback run again puts it back: both directories are as they were before the sync' );
	ss_assert( array() === $rr_again['working_dirs'] && empty( $rr_again['rollback_incomplete'] ) && ! file_exists( $rr_copy ), 'the job keeps no state of plugins/, no longer reports it, and the copy is consumed' );
	ss_repeat_end( $rr_made );
}

// The move of top-level entries itself: from a rollback copy it goes on, and
// names every entry it left; a swap that moves entries in stops at the first.
$rr_move  = ss_layout_runner( 'move_dir_children' );
$rr_moves = array(
	'back from a rollback copy' => true,
	'of a swap'                 => false,
);
foreach ( $rr_moves as $rr_what => $rr_goes_on ) {
	$rr_tree = $rr_root . '/moving';
	ss_test_rmrf( $rr_tree );
	ss_repeat_put(
		$rr_tree . '/from',
		array(
			'a.php'   => 'a',
			'b/b.php' => 'b',
			'c.php'   => 'c',
			'd/d.php' => 'd',
			'e.php'   => 'e',
		)
	);
	ss_repeat_put(
		$rr_tree . '/to',
		array(
			'b/other.php' => 'holds the name of b',
			'd'           => 'holds the name of d',
		)
	);
	$rr_moved = $rr_move->invoke( null, $rr_tree . '/from', $rr_tree . '/to', $rr_goes_on ? array( 'keep_going' => true ) : array() );
	ss_assert_same( 'file_activate', ss_layout_code( $rr_moved ), "a move {$rr_what} that finds two names taken reports an error" );
	ss_assert_same( $rr_goes_on ? array( 'b/b.php', 'd/d.php' ) : array( 'b/b.php', 'c.php', 'd/d.php', 'e.php' ), array_keys( (array) ss_repeat_tree( $rr_tree . '/from' ) ), $rr_goes_on ? "a move {$rr_what} leaves behind the two entries whose names are taken, and no other" : "a move {$rr_what} stops at the first name that is taken" );
	$rr_text = is_wp_error( $rr_moved ) ? $rr_moved->get_error_message() : '';
	ss_assert( false !== strpos( $rr_text, 'b' ) && ( $rr_goes_on ? 1 === preg_match( '/\bd\b/', $rr_text ) && false !== strpos( $rr_text, $rr_tree . '/from' ) : 0 === preg_match( '/\bd\b/', str_replace( $rr_tree, '', $rr_text ) ) ), $rr_goes_on ? 'its error names both, and the directory they are still in' : 'its error names that entry alone' );
	ss_assert( 'holds the name of b' === file_get_contents( $rr_tree . '/to/b/other.php' ) && 'holds the name of d' === file_get_contents( $rr_tree . '/to/d' ), "a move {$rr_what} leaves what holds a name as it is" );
	ss_test_rmrf( $rr_tree );
}

// A link holds the name of an entry that waits in the rollback copy: after
// the swap, a person took live's akismet out of plugins/ and linked the name
// to a checkout. A rollback never removes a link, and the move back does not
// give the copy's entry up for one: the sandbox's akismet stays in the copy,
// and nothing starts until its name is free.
$rr_made    = ss_repeat_swapped( $rr_root );
$rr_record  = ss_repeat_failed( $rr_made['job'] );
$rr_plugins = $rr_made['plugins'];
$rr_copy    = $rr_made['copies']['plugins'];
ss_test_rmrf( $rr_plugins . '/akismet' );
ss_repeat_put( $rr_made['root'] . '/checkout/akismet', array( 'akismet.php' => 'a checkout of the person' ) );
symlink( $rr_made['root'] . '/checkout/akismet', $rr_plugins . '/akismet' );
$rr_again = $rr_record;
$rr_rollback->invokeArgs( null, array( &$rr_again ) );
Job::save( $rr_again );
ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'a rollback that finds a link under the name of an entry of the rollback copy keeps that entry in the copy' );
ss_assert( is_link( $rr_plugins . '/akismet' ) && 'a checkout of the person' === @file_get_contents( $rr_made['root'] . '/checkout/akismet/akismet.php' ), 'the link stays, and so does what it points at' );
ss_assert_same( 'a plugin the sync removes', @file_get_contents( $rr_plugins . '/legacy/legacy.php' ), 'the other entry of the copy is back' );
ss_assert( isset( $rr_again['rollback_incomplete'] ) && array( 'plugins' ) === $rr_again['rollback_incomplete'] && array( 'plugins' ) === array_keys( $rr_again['working_dirs'] ), 'the job reports plugins/ as not put back and keeps its state' );
$rr_refused = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && false !== strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ), 'a start is refused, and the refusal names the copy and the link as what is in the way' );
ss_assert_same( array( 'akismet/akismet.php' => 'file the sandbox\'s akismet' ), ss_repeat_tree( $rr_copy ), 'the rollback that start ran again keeps the entry in the copy too' );
$rr_stored = Job::get();
ss_assert_same( array(), is_array( $rr_stored ) ? array_values( preg_grep( '/^Rollback of plugins\/ completed/', array_column( $rr_stored['log'], 1 ) ) ) : null, 'and the job log does not say that plugins/ is back' );
unlink( $rr_plugins . '/akismet' );
$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
ss_assert( is_array( $rr_started ) && $rr_made['job']['id'] !== $rr_started['id'], 'once the link is out of the way, the next start goes through' );
ss_assert_same( $rr_made['before'], ss_repeat_now( $rr_made ), 'with both directories as they were before the sync, the sandbox\'s akismet included' );
ss_assert( ! file_exists( $rr_copy ), 'and the rollback copy consumed' );
ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
ss_repeat_end( $rr_made );

ss_test_section( 'Rollback of a directory: an activation step that cannot put the entries back itself' );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused removals below happen there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	// A worker died while it swapped plugins/. The slice that resumes the job
	// puts the swap back in its activation step, and cannot delete live's "a":
	// its folder is read-only. The step fails, and the job with it.
	$rr_cut     = ss_repeat_cut_swap( $rr_root );
	$rr_plugins = $rr_cut['plugins'];
	$rr_copy    = $rr_cut['copy'];
	$rr_job     = $rr_cut['job'];
	$rr_job['options']['db'] = false;
	$rr_job['steps']         = array( Job::make_step( 'dir_activate', 'Activate files: plugins/', array( 'dir' => 'plugins' ) ), Job::make_step( 'finalize', 'Finalize' ) );
	$rr_job['current']       = 0;
	Job::save( $rr_job );
	ss_repeat_live_answers();
	ss_repeat_chmod( array( $rr_plugins . '/a' ), 0555 );
	$rr_sliced = @Sync_Runner::process_slice();
	ss_assert_same( Job::S_FAILED, is_array( $rr_sliced ) ? $rr_sliced['status'] : null, 'a job whose activation step cannot put a cut-off swap back fails' );
	$rr_text = is_array( $rr_sliced ) ? (string) $rr_sliced['error'] : '';
	ss_assert( false !== strpos( $rr_text, 'could not all be put back' ) && false !== strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, 'In the way there, under the same name: a.' ) && false !== strpos( $rr_text, 'In plugins/, rename or remove only the entries named, then start again' ), 'its error names the rollback copy and the entry in the way, and says what to do' );
	$rr_stored = Job::get();
	$rr_state  = is_array( $rr_stored ) && isset( $rr_stored['working_dirs']['plugins'] ) ? $rr_stored['working_dirs']['plugins'] : array();
	ss_assert( is_array( $rr_stored ) && Job::S_FAILED === $rr_stored['status'] && array( 'plugins' ) === array_keys( $rr_stored['working_dirs'] ), 'the stored record of the failed job still lists plugins/: it is the only account of the rollback copy' );
	ss_assert( ! empty( $rr_state['swap_started'] ) && ! empty( $rr_state['swap_cleared'] ) && isset( $rr_state['swap_leftover'] ) && ss_repeat_noted( $rr_plugins, array( 'a' => 'both' ) ) === $rr_state['swap_leftover'], 'the state of plugins/ still says the swap had started and the removal is over, and names the entry that was not removed' );
	ss_assert_same( array( 'plugins' ), is_array( $rr_stored ) && isset( $rr_stored['rollback_incomplete'] ) ? $rr_stored['rollback_incomplete'] : null, 'the job reports plugins/ as not put back, once' );
	ss_assert_same( 1, is_array( $rr_stored ) ? count( preg_grep( '/^ROLLBACK OF plugins\/ INCOMPLETE/', array_column( $rr_stored['log'], 1 ) ) ) : -1, 'and its log says so once, though the step and the rollback of the job both tried' );
	ss_assert_same( array( 'a/a.php' => 'file the sandbox\'s a' ), ss_repeat_tree( $rr_copy ), 'the rollback copy holds the sandbox\'s "a" and nothing else: the entries after it were moved back' );
	ss_assert( 'live\'s a' === @file_get_contents( $rr_plugins . '/a/a.php' ) && 'the sandbox\'s b' === @file_get_contents( $rr_plugins . '/b/b.php' ) && 'a file the sync removes' === @file_get_contents( $rr_plugins . '/legacy.php' ), 'plugins/ holds live\'s "a", which could not be deleted, and the sandbox\'s other entries' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'the next start is refused' );
	ss_assert( is_wp_error( $rr_refused ) && false !== strpos( $rr_refused->get_error_message(), $rr_copy ), 'and names the rollback copy' );
	ss_repeat_chmod( array( $rr_plugins . '/a' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_cut['job']['id'] !== $rr_started['id'], 'once live\'s "a" can be deleted, the next start goes through' );
	ss_assert_same( $rr_cut['before'], ss_repeat_tree( $rr_plugins ), 'after it finished the rollback: plugins/ is as it was before the swap' );
	ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_cut['stage'] ), 'the rollback copy and the stage are gone' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_cut );

	// A worker died while the swap was still moving the sandbox's entries
	// away: one is in the rollback copy, the others are still in plugins/,
	// and nothing of live's was brought in. The rollback that runs first
	// cannot list plugins/. It removes nothing and moves nothing, and the
	// stage stays: it is what says that nothing was brought in.
	$rr_cut     = ss_repeat_cut_swap( $rr_root );
	$rr_plugins = $rr_cut['plugins'];
	$rr_copy    = $rr_cut['copy'];
	ss_test_rmrf( $rr_plugins . '/a' );
	ss_repeat_put( $rr_cut['stage'], array( 'a/a.php' => 'live\'s a' ) );
	rename( $rr_copy . '/b', $rr_plugins . '/b' );
	rename( $rr_copy . '/legacy.php', $rr_plugins . '/legacy.php' );
	$rr_again = ss_repeat_failed( $rr_cut['job'] );
	ss_repeat_chmod( array( $rr_plugins ), 0300 );
	try {
		@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	} finally {
		ss_repeat_chmod( array( $rr_plugins ), 0755 );
	}
	Job::save( $rr_again );
	$rr_state = isset( $rr_again['working_dirs']['plugins'] ) ? $rr_again['working_dirs']['plugins'] : array();
	ss_assert( ! empty( $rr_state['swap_started'] ) && empty( $rr_state['swap_cleared'] ), 'a rollback that cannot list plugins/ keeps the state of the directory, and does not note that the removal is over' );
	ss_assert( is_file( $rr_cut['stage'] . '/b/b.php' ) && is_file( $rr_copy . '/a/a.php' ), 'it keeps the stage, which says what the swap had brought in, and the rollback copy' );
	ss_assert_same( array( 'plugins' ), isset( $rr_again['rollback_incomplete'] ) ? $rr_again['rollback_incomplete'] : null, 'and reports plugins/ as not put back' );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_cut['job']['id'] !== $rr_started['id'], 'once plugins/ can be listed, the next start goes through' );
	ss_assert_same( $rr_cut['before'], ss_repeat_tree( $rr_plugins ), 'with plugins/ as it was before the swap: the entries the swap had not moved away yet are still there' );
	ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_cut['stage'] ), 'the rollback copy and the stage are gone' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_cut );

	// A swap fails part way: a staged folder refuses to move. The swap puts
	// back what it had moved, and cannot delete live's akismet, which it had
	// already brought in: a folder inside it is read-only.
	$rr_asked = 0;
	ss_layout_engine_live( $rr_answer, $rr_root . '/live', $rr_asked );
	$rr_run     = ss_layout_engine_plan( $rr_root, $rr_answer, array( 'ops' => $rr_ops ) );
	$rr_job     = $rr_run['job'];
	$rr_plugins = $rr_run['plugins'];
	$rr_copy    = $rr_run['backup'];
	$rr_akismet = file_get_contents( $rr_plugins . '/akismet/akismet.php' );
	ss_repeat_put( $rr_run['live'] . '/plugins', array( 'akismet/inc/inc.php' => 'a second file of live\'s akismet' ) );
	mkdir( $rr_run['stage'] . '/akismet/inc', 0755 );
	Files::copy_preserving_metadata( $rr_run['live'] . '/plugins/akismet/inc/inc.php', $rr_run['stage'] . '/akismet/inc/inc.php' );
	ss_repeat_chmod( array( $rr_run['stage'] . '/akismet/inc', $rr_run['stage'] . '/to-folder' ), 0555 );
	try {
		$rr_result = @$rr_activate->invokeArgs( null, array( &$rr_job, 'plugins' ) );
	} finally {
		ss_repeat_chmod( array( $rr_run['stage'] . '/to-folder' ), 0755 );
	}
	ss_assert_same( 'file_activate', ss_layout_code( $rr_result ), 'a swap that cannot promote every staged entry fails' );
	$rr_text = is_wp_error( $rr_result ) ? $rr_result->get_error_message() : '';
	ss_assert( false !== strpos( $rr_text, 'Cannot move to-folder' ) && false !== strpos( $rr_text, 'The previous entries could not all be put back.' ) && false !== strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ), 'its error says what the swap could not move, that the previous entries are not all back, where they are and what is in their way' );
	$rr_stored = Job::get();
	$rr_state  = is_array( $rr_stored ) && isset( $rr_stored['working_dirs']['plugins'] ) ? $rr_stored['working_dirs']['plugins'] : array();
	ss_assert( ! empty( $rr_state['swap_started'] ) && ! empty( $rr_state['swap_cleared'] ) && isset( $rr_state['swap_leftover'] ) && ss_repeat_noted( $rr_plugins, array( 'akismet' => 'both' ) ) === $rr_state['swap_leftover'], 'the stored state of plugins/ still says the swap had started and the removal is over, and names live\'s akismet' );
	ss_assert_same( array( 'plugins' ), is_array( $rr_stored ) && isset( $rr_stored['rollback_incomplete'] ) ? $rr_stored['rollback_incomplete'] : null, 'the job reports plugins/ as not put back' );
	ss_assert_same( $rr_akismet, @file_get_contents( $rr_copy . '/akismet/akismet.php' ), 'the sandbox\'s akismet is in the rollback copy' );
	// The job fails on that step, and its rollback finds the same refusal.
	$rr_job['status'] = Job::S_FAILED;
	@$rr_rollback->invokeArgs( null, array( &$rr_job ) );
	Job::save( $rr_job );
	Job::release_slice_lock();
	ss_assert( array( 'plugins' ) === array_keys( $rr_job['working_dirs'] ) && @file_get_contents( $rr_copy . '/akismet/akismet.php' ) === $rr_akismet, 'the rollback of the job keeps the state of plugins/, and the copy' );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'the next start is refused while the copy holds the sandbox\'s akismet' );
	ss_assert( is_dir( $rr_plugins . '/akismet/inc' ) && ! file_exists( $rr_run['stage'] . '/akismet' ), 'live\'s akismet is still in plugins/, where the swap had brought it' );
	ss_repeat_chmod( array_filter( array( $rr_plugins . '/akismet/inc', $rr_run['stage'] . '/akismet/inc' ), 'is_dir' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_run['job']['id'] !== $rr_started['id'], 'once live\'s akismet can be deleted, the next start goes through' );
	ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_plugins ), 'plugins/ is as it was before the reset, links included' );
	ss_assert_same( $rr_akismet, @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'with the sandbox\'s own akismet' );
	ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_run['stage'] ), 'and no rollback copy or stage is left' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_layout_engine_end( $rr_run );
	$GLOBALS['ss_test_remote_get'] = null;
}

ss_test_section( 'Rollback of a directory: what the refusal says' );

// No sentence of a refusal may be read as an instruction to delete or empty
// a content directory: what is deleted is a rollback copy, and what is
// removed is an entry the text names.
$rr_never_a_directory = function ( $text ) {
	return 0 === preg_match( '/\bdelete\b(?! (the|that) rollback copy\b)/i', $text )
		&& 0 === preg_match( '/\bremove\b(?! only the entries named\b)/i', $text )
		&& 0 === preg_match( '/\b(empty|clear|erase|wipe)\b/i', $text );
};
$rr_said_of = ss_layout_runner( 'rollback_remainder_text' );
// plugins/: thirteen entries wait in the copy, each with its name taken, and
// twelve that the sync brought in could not be removed. mu-plugins/: one entry
// waits, and its name is free.
$rr_wording = $rr_root . '/wording';
$rr_dirs    = array(
	'plugins'    => array(
		'target'        => $rr_wording . '/plugins',
		'backup'        => $rr_wording . '/.sandbox-sync-bak-unit-plugins',
		'swap_cleared'  => true,
		'swap_leftover' => array(),
	),
	'mu-plugins' => array(
		'target' => $rr_wording . '/mu-plugins',
		'backup' => $rr_wording . '/.sandbox-sync-bak-unit-mu-plugins',
	),
);
for ( $rr_n = 1; $rr_n <= 13; $rr_n++ ) {
	$rr_name = sprintf( 'waiting-%02d', $rr_n );
	ss_repeat_put( $rr_dirs['plugins']['target'], array( $rr_name . '/in-the-way.php' => 'in the way' ) );
	ss_repeat_put( $rr_dirs['plugins']['backup'], array( $rr_name . '/own.php' => 'the sandbox\'s' ) );
	if ( $rr_n <= 12 ) {
		$rr_name = sprintf( 'from-live-%02d', $rr_n );
		ss_repeat_put( $rr_dirs['plugins']['target'], array( $rr_name . '/live.php' => 'live\'s' ) );
		$rr_dirs['plugins']['swap_leftover'][ $rr_name ] = 'only';
	}
}
mkdir( $rr_dirs['mu-plugins']['target'], 0755, true );
ss_repeat_put( $rr_dirs['mu-plugins']['backup'], array( 'own-mu.php' => 'the sandbox\'s' ) );
$rr_text = $rr_said_of->invoke( null, $rr_dirs );
ss_assert( false !== strpos( $rr_text, 'plugins/: the rollback copy ' . $rr_dirs['plugins']['backup'] . ' still holds 13 entries to move back into ' . $rr_dirs['plugins']['target'] . '.' ), 'the text gives, per directory, the rollback copy as what still holds entries, and where they go' );
ss_assert( false !== strpos( $rr_text, 'In the way there, under the same name: waiting-01, waiting-02, waiting-03, waiting-04, waiting-05, waiting-06, waiting-07, waiting-08, waiting-09, waiting-10 and 3 more.' ), 'it names ten of the entries that are in the way, and says how many more there are' );
ss_assert( false !== strpos( $rr_text, 'Still in ' . $rr_dirs['plugins']['target'] . ', brought in by the sync and not removed: from-live-01, from-live-02, from-live-03, from-live-04, from-live-05, from-live-06, from-live-07, from-live-08, from-live-09, from-live-10 and 2 more.' ), 'and the same of the entries the sync brought in and could not remove' );
ss_assert( false !== strpos( $rr_text, 'mu-plugins/: the rollback copy ' . $rr_dirs['mu-plugins']['backup'] . ' still holds 1 entry to move back into ' . $rr_dirs['mu-plugins']['target'] . '. Not moved, though the name is free there: own-mu.php.' ), 'for a directory whose one entry has a free name, it says that the entry was not moved' );
ss_assert( false !== strpos( $rr_text, 'In plugins/, rename or remove only the entries named, then start again: the sync moves the rest back itself.' ), 'it says to free the names in the directory that has some taken, and that the sync does the rest' );
ss_assert( false !== strpos( $rr_text, 'Or move what each rollback copy still holds into its directory by hand, then delete that rollback copy.' ) && false !== strpos( $rr_text, 'docs/RECOVERY.md' ), 'and gives the other way, by hand, for several directories, with the place in the recovery guide' );
ss_assert( call_user_func( $rr_never_a_directory, $rr_text ), 'with several directories, nothing in it reads as an instruction to delete or empty a content directory' );
// One directory.
$rr_text = $rr_said_of->invoke( null, array( 'mu-plugins' => $rr_dirs['mu-plugins'] ) );
ss_assert( false === strpos( $rr_text, 'plugins/: the rollback copy ' . $rr_dirs['plugins']['backup'] ) && false !== strpos( $rr_text, 'Or move what the rollback copy still holds into ' . $rr_dirs['mu-plugins']['target'] . ' by hand, then delete the rollback copy.' ), 'for one directory, the way by hand names that directory and its one copy' );
ss_assert( false === strpos( $rr_text, 'rename or remove' ) && false !== strpos( $rr_text, 'Once that is corrected, start again' ), 'and with no name taken, it does not ask for an entry to be renamed or removed' );
ss_assert( call_user_func( $rr_never_a_directory, $rr_text ), 'with one directory, nothing in it reads as an instruction to delete or empty a content directory' );
// The entries of live's are all that is left: the copy is gone.
ss_test_rmrf( $rr_dirs['plugins']['backup'] );
$rr_text = $rr_said_of->invoke( null, array( 'plugins' => $rr_dirs['plugins'] ) );
ss_assert( false === strpos( $rr_text, 'rollback copy' ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: from-live-01' ) && false !== strpos( $rr_text, 'In plugins/, rename or remove only the entries named' ), 'once no rollback copy is left, the text names none, and no way by hand: only the entries to remove' );
ss_assert( call_user_func( $rr_never_a_directory, $rr_text ), 'and nothing in it reads as an instruction to delete or empty a content directory' );
// mu-plugins/: the folder of this plugin waits in the copy, and live's copy
// of that folder holds its name. The loader beside it requires the folder on
// every request, so the name is never to be left free.
ss_repeat_put(
	$rr_dirs['mu-plugins']['target'],
	array(
		'sandbox-sync.php'      => 'the loader',
		'sandbox-sync/core.php' => 'live\'s',
	)
);
ss_repeat_put( $rr_dirs['mu-plugins']['backup'], array( 'sandbox-sync/core.php' => 'the sandbox\'s' ) );
$rr_text = $rr_said_of->invoke( null, array( 'mu-plugins' => $rr_dirs['mu-plugins'] ) );
ss_assert( false !== strpos( $rr_text, 'In the way there, under the same name: sandbox-sync.' ) && false === strpos( $rr_text, 'rename or remove' ), 'for an entry that is in the way in mu-plugins/, the text does not say to rename or remove it and then start again' );
ss_assert( false !== strpos( $rr_text, 'In mu-plugins/, do not leave the name of an entry that is in the way free: a file there can load a folder beside it on every request, as sandbox-sync.php loads sandbox-sync/, and the site stops answering while that folder is missing.' ), 'it says why: a file of mu-plugins/ can load a folder beside it on every request' );
ss_assert( false !== strpos( $rr_text, 'Move each entry that is in the way out of mu-plugins/ and the rollback copy\'s entry of that name into its place, one right after the other. Then start again: the sync moves the rest back itself.' ), 'and what to do instead: put the entry of the rollback copy in its place in one go, then start again' );
ss_assert( call_user_func( $rr_never_a_directory, $rr_text ), 'nothing in it reads as an instruction to delete or empty a content directory' );
$rr_text = $rr_said_of->invoke( null, array( 'mu-plugins' => $rr_dirs['mu-plugins'] ), 'run wp sandbox-sync restore-earlier-tables again: it moves the rest back itself.' );
ss_assert( false !== strpos( $rr_text, 'one right after the other. Then run wp sandbox-sync restore-earlier-tables again: it moves the rest back itself.' ), 'the restore of the earlier tables names its own command after it' );
$rr_text = $rr_said_of->invoke( null, $rr_dirs );
ss_assert( false !== strpos( $rr_text, 'In plugins/, rename or remove only the entries named. In mu-plugins/, do not leave the name of an entry that is in the way free' ) && false === strpos( $rr_text, 'mu-plugins/, rename or remove' ), 'with plugins/ too, the entries named in plugins/ are still renamed or removed, and those in the way in mu-plugins/ are not' );
// mu-plugins/ with both: an entry in the way, and an entry only the sync
// brought in. The second is named, so the text says what to do with it too,
// after the first: a file of live's that is in the way may load it.
ss_repeat_put( $rr_dirs['mu-plugins']['target'], array( 'live-only/x.php' => 'live\'s' ) );
$rr_text = $rr_said_of->invoke(
	null,
	array(
		'mu-plugins' => $rr_dirs['mu-plugins'] + array(
			'swap_cleared'  => true,
			'swap_leftover' => array( 'live-only' => 'only' ),
		),
	)
);
ss_assert( false !== strpos( $rr_text, 'In the way there, under the same name: sandbox-sync.' ) && false !== strpos( $rr_text, 'brought in by the sync and not removed: live-only.' ), 'mu-plugins/ with an entry in the way and an entry the sync brought in: the text names both' );
ss_assert( false !== strpos( $rr_text, 'one right after the other. After that, rename or remove only the entries named as brought in by the sync and not removed. Then start again: the sync moves the rest back itself.' ), 'and says what to do with the second, after the first and before the start' );
ss_assert( false === strpos( $rr_text, 'mu-plugins/, rename or remove' ) && call_user_func( $rr_never_a_directory, $rr_text ), 'it still does not say to rename or remove an entry that is in the way there, and nothing in it reads as an instruction to delete or empty a content directory' );
$rr_text = $rr_said_of->invoke( null, array( 'mu-plugins' => $rr_dirs['mu-plugins'] ) );
ss_assert( false === strpos( $rr_text, 'After that' ), 'without an entry the sync brought in, the text has no such sentence' );
ss_test_rmrf( $rr_dirs['mu-plugins']['target'] . '/live-only' );
// An entry the sync brought into mu-plugins/ and could not remove waits for no name.
$rr_text = $rr_said_of->invoke(
	null,
	array(
		'mu-plugins' => array(
			'target'        => $rr_dirs['mu-plugins']['target'],
			'backup'        => $rr_wording . '/.sandbox-sync-bak-unit-none',
			'swap_cleared'  => true,
			'swap_leftover' => array( 'sandbox-sync.php' => 'only' ),
		),
	)
);
ss_assert( false !== strpos( $rr_text, 'In mu-plugins/, rename or remove only the entries named, then start again' ), 'an entry of mu-plugins/ that only the sync brought in is still one to rename or remove' );
ss_test_rmrf( $rr_wording );

ss_assert( ! $rr_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused moves below happen there' );
if ( $rr_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	// The refusal of a start, for two directories that are not back: plugins/
	// holds an entry of live's that cannot be deleted, and the loader folder
	// of this plugin cannot leave the rollback copy of mu-plugins/.
	$rr_made   = ss_repeat_swapped( $rr_root );
	$rr_record = ss_repeat_failed( $rr_made['job'] );
	$rr_again  = $rr_record;
	ss_repeat_chmod( array( $rr_made['plugins'] . '/akismet', $rr_made['copies']['mu-plugins'] . '/sandbox-sync' ), 0555 );
	@$rr_rollback->invokeArgs( null, array( &$rr_again ) );
	Job::save( $rr_again );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'a start is refused while two directories are not back' );
	ss_assert( 0 === strpos( $rr_text, 'The sync before this one could not put plugins/ and mu-plugins/ back as they were, and nothing new is started until they are. ' ), 'the refusal opens with both directories' );
	ss_assert( false !== strpos( $rr_text, $rr_made['copies']['plugins'] ) && false !== strpos( $rr_text, $rr_made['copies']['mu-plugins'] ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'Not moved, though the name is free there: sandbox-sync.' ), 'names both rollback copies, the entry in the way in plugins/ and the entry that was not moved into mu-plugins/' );
	ss_assert( call_user_func( $rr_never_a_directory, $rr_text ), 'and nothing in it reads as an instruction to delete or empty a content directory' );
	ss_assert( 'the sandbox\'s loader' === @file_get_contents( $rr_made['mu'] . '/sandbox-sync.php' ) && 'a file only the sandbox has' === @file_get_contents( $rr_made['mu'] . '/own-mu.php' ), 'the loader of this plugin and the sandbox\'s own file are back in mu-plugins/, around the folder that could not be moved' );
	ss_repeat_chmod( array( $rr_made['plugins'] . '/akismet', $rr_made['copies']['mu-plugins'] . '/sandbox-sync' ), 0755 );
	// One directory: the same refusal once mu-plugins/ is back.
	ss_repeat_chmod( array( $rr_made['plugins'] . '/akismet' ), 0555 );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_text    = is_wp_error( $rr_refused ) ? $rr_refused->get_error_message() : '';
	ss_assert( 0 === strpos( $rr_text, 'The sync before this one could not put plugins/ back as it was, and nothing new is started until it is. ' ) && false === strpos( $rr_text, 'mu-plugins' ), 'once mu-plugins/ is back, the refusal is about plugins/ alone' );
	ss_assert( false !== strpos( $rr_text, 'Or move what the rollback copy still holds into ' . $rr_made['plugins'] . ' by hand, then delete the rollback copy.' ) && call_user_func( $rr_never_a_directory, $rr_text ), 'it reads for one directory, and nothing in it reads as an instruction to delete or empty a content directory' );
	ss_assert_same( $rr_made['before']['mu-plugins'], ss_repeat_tree( $rr_made['mu'] ), 'mu-plugins/ is as it was before the sync' );
	ss_repeat_chmod( array( $rr_made['plugins'] . '/akismet' ), 0755 );
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && ss_repeat_now( $rr_made ) === $rr_made['before'], 'once nothing refuses, the next start goes through with both directories as they were before the sync' );
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_repeat_end( $rr_made );

	// A reset fails, and its rollback cannot delete live's akismet from
	// plugins/: a folder inside it is read-only. The rollback goes on, puts
	// every link back and removes both side directories, so the journal has
	// nothing left to undo. The sandbox's akismet is still in the rollback
	// copy, and the record is the only account of that copy: a clean-up does
	// not remove it.
	$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
	$rr_plugins = $rr_run['plugins'];
	$rr_copy    = $rr_run['backup'];
	ss_repeat_put( $rr_plugins . '/akismet', array( 'languages/fr.mo' => 'a file of live\'s akismet' ) );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0555 );
	$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	$rr_stored  = Job::get();
	ss_assert( 'rollback_incomplete' === ss_layout_code( $rr_refused ) && is_array( $rr_stored ) && 'undone' === $rr_stored['reset_links']['plugins']['state'] && ! file_exists( $rr_run['sides']['old'] ) && ! file_exists( $rr_run['sides']['new'] ), 'a start over a failed reset puts its links back, and is refused for the content of plugins/' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file ' . $rr_run['akismet'] ), ss_repeat_tree( $rr_copy ), 'the sandbox\'s akismet is in the rollback copy' );
	$rr_cleaned = @Sync_Runner::cleanup();
	$rr_text    = is_wp_error( $rr_cleaned ) ? $rr_cleaned->get_error_message() : '';
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_cleaned ), 'a clean-up of that reset is refused while the copy holds an entry' );
	ss_assert( 0 === strpos( $rr_text, 'A reset that stopped could not put plugins/ back as it was, so its record was not removed. ' ), 'the refusal says that the record was kept' );
	ss_assert( false !== strpos( $rr_text, $rr_copy ) && false !== strpos( $rr_text, 'In the way there, under the same name: akismet.' ) && false !== strpos( $rr_text, 'then clean up again (wp sandbox-sync cleanup): it moves the rest back itself.' ) && false === strpos( $rr_text, 'run wp sandbox-sync cleanup again' ), 'it names the rollback copy and the entry in the way, and says to clean up again in words that fit the page and the command line' );
	ss_assert( call_user_func( $rr_never_a_directory, $rr_text ) && is_wp_error( $rr_cleaned ) && Sync_Runner::reset_error_text( $rr_cleaned ) === $rr_text, 'nothing in it reads as an instruction to delete or empty a content directory, and it is shown as it is' );
	$rr_stored = Job::get();
	ss_assert( is_array( $rr_stored ) && $rr_run['job']['id'] === $rr_stored['id'] && array( 'plugins' ) === array_keys( $rr_stored['working_dirs'] ), 'the record is still there, and still lists plugins/' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file ' . $rr_run['akismet'] ), ss_repeat_tree( $rr_copy ), 'and so is the rollback copy, with the sandbox\'s akismet' );
	ss_assert_same( 'rollback_incomplete', ss_layout_code( @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' ) ), 'the next start is still refused: the clean-up gave its lease back, and the record still says what is left' );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
	$rr_cleaned = Sync_Runner::cleanup();
	ss_assert( ! is_wp_error( $rr_cleaned ) && null === Job::get(), 'once live\'s akismet can be deleted, the clean-up goes through and removes the record' );
	ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_plugins ), 'plugins/ is as it was before the reset, links included' );
	ss_assert_same( $rr_run['akismet'], @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'with the sandbox\'s own akismet' );
	ss_assert( ! file_exists( $rr_copy ) && ! file_exists( $rr_run['mu_copy'] ), 'and no rollback copy is left' );
	ss_layout_engine_end( $rr_run );
	$GLOBALS['ss_test_remote_get'] = null;

	// The worker of a reset stopped while the site was closed to visitors: its
	// record still reads as running, the traffic guard is its own, and live
	// still holds its transfer session. Half an hour later a clean-up is asked
	// for, and is refused as above. The record reads as failed from then on,
	// so no start takes that reset over, and a take-over is the one place a
	// start lifts the guard of a job that stopped. The clean-up that is
	// refused does it: it ends the transfer session and lifts the guard.
	$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
	$rr_plugins = $rr_run['plugins'];
	$rr_copy    = $rr_run['backup'];
	ss_repeat_put( $rr_plugins . '/akismet', array( 'languages/fr.mo' => 'a file of live\'s akismet' ) );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0555 );
	$rr_stopped           = Job::get();
	$rr_stopped['status'] = Job::S_RUNNING;
	$rr_stopped['error']  = '';
	unset( $rr_stopped['finished_at'] );
	Safety::begin_activation_guard( $rr_stopped['id'] );
	$rr_stopped['activation_guard_active'] = true;
	Job::save( $rr_stopped );
	update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
	$rr_ends                        = 0;
	$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$rr_ends ) {
		if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) ) {
			++$rr_ends;
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"ok":true}',
		);
	};
	$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 60;
	ss_assert( Safety::activation_guard_expires_at() > time() + Sync_Runner::STALE_JOB_SECONDS + 60, 'half an hour after the worker of a reset stopped, its traffic guard is still on' );
	$rr_cleaned = @Sync_Runner::cleanup();
	ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_cleaned ), 'a clean-up of that reset is refused while live\'s akismet cannot be deleted' );
	ss_assert_same( 0, Safety::activation_guard_expires_at(), 'the clean-up that is refused lifts the traffic guard: the site is open to visitors again' );
	// A guard this test left would refuse the guard of every job after it.
	Safety::end_activation_guard( $rr_stopped['id'] );
	ss_assert( 1 === $rr_ends && '' === get_option( Client::OPT_TRANSFER_ID, '' ), 'and tells live that the transfer session of that reset is over' );
	$rr_stored = Job::get();
	ss_assert( is_array( $rr_stored ) && $rr_run['job']['id'] === $rr_stored['id'] && Job::S_FAILED === $rr_stored['status'] && empty( $rr_stored['activation_guard_active'] ), 'the record is kept, as that of a failed job, and no longer says that the guard is on' );
	ss_assert( is_array( $rr_stored ) && array( 'plugins' ) === array_keys( $rr_stored['working_dirs'] ), 'it still lists plugins/' );
	ss_assert_same( array( 'akismet/akismet.php' => 'file ' . $rr_run['akismet'] ), ss_repeat_tree( $rr_copy ), 'and the rollback copy still holds the sandbox\'s akismet' );
	ss_assert_same( false, Job::holds_slice_lock(), 'the clean-up gave its lease back' );
	// Refused a second time, with nothing left to lift.
	ss_assert( 'rollback_incomplete' === ss_layout_code( @Sync_Runner::cleanup() ) && 0 === Safety::activation_guard_expires_at() && 1 === $rr_ends, 'a second clean-up is refused the same way, with no guard and no session left to end' );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
	ss_repeat_live_answers();
	$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
	ss_assert( is_array( $rr_started ) && $rr_run['job']['id'] !== $rr_started['id'], 'once live\'s akismet can be deleted, the next sync starts' );
	ss_assert_same( $rr_run['akismet'], @file_get_contents( $rr_plugins . '/akismet/akismet.php' ), 'with the sandbox\'s own akismet back in plugins/' );
	$rr_guarded = is_array( $rr_started ) ? Safety::begin_activation_guard( $rr_started['id'] ) : null;
	ss_assert_same( true, $rr_guarded, 'and takes the traffic guard when it comes to activate a directory: the reset that is over no longer owns it' );
	if ( is_array( $rr_started ) ) {
		Safety::end_activation_guard( $rr_started['id'] );
	}
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_layout_forget_job( is_array( $rr_started ) ? $rr_started : null );
	ss_layout_engine_end( $rr_run );
	$GLOBALS['ss_test_remote_get'] = null;

	// The same clean-up, when another worker takes the lease while it waits
	// for live to answer about the transfer session: the guard and the record
	// are that worker's business from then on, and the clean-up touches
	// neither.
	$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
	$rr_plugins = $rr_run['plugins'];
	ss_repeat_put( $rr_plugins . '/akismet', array( 'languages/fr.mo' => 'a file of live\'s akismet' ) );
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0555 );
	$rr_stopped           = Job::get();
	$rr_stopped['status'] = Job::S_RUNNING;
	$rr_stopped['error']  = '';
	unset( $rr_stopped['finished_at'] );
	Safety::begin_activation_guard( $rr_stopped['id'] );
	$rr_stopped['activation_guard_active'] = true;
	Job::save( $rr_stopped );
	update_option( Client::OPT_TRANSFER_ID, str_repeat( 'a', 64 ), false );
	$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 60;
	$rr_store                        = ss_process_options_on();
	$rr_taken                        = null;
	$GLOBALS['ss_test_remote_post']  = function ( $url, $args ) use ( &$rr_taken, $rr_store ) {
		if ( false !== strpos( (string) $args['body'], '"operation":"end"' ) && null === $rr_taken ) {
			$GLOBALS['ss_test_clock_offset'] += Job::SLICE_LOCK_TTL + 5;
			$rr_taken                         = ss_process_options_other(
				$rr_store,
				function () {
					return Job::acquire_slice_lock( 'job-start' );
				}
			);
		}
		return new WP_Error( 'http_request_failed', 'Live did not answer.' );
	};
	$rr_cleaned                      = @Sync_Runner::cleanup();
	ss_process_options_off();
	ss_assert_same( true, $rr_taken, 'another worker takes the lease while the clean-up waits for live' );
	ss_assert_same( 'cleanup_busy', ss_layout_code( $rr_cleaned ), 'the clean-up answers that another worker is active' );
	$rr_stored = Job::get();
	ss_assert( Safety::activation_guard_expires_at() > 0 && is_array( $rr_stored ) && ! empty( $rr_stored['activation_guard_active'] ), 'and leaves the traffic guard and what the record says of it as they were' );
	delete_option( Job::SLICE_LOCK );
	$GLOBALS['ss_test_clock_offset'] = 0;
	ss_repeat_live_answers();
	ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
	Safety::end_activation_guard( $rr_stopped['id'] );
	ss_assert( ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get(), 'once live\'s akismet can be deleted, the clean-up goes through' );
	ss_layout_engine_end( $rr_run );
	$GLOBALS['ss_test_remote_get'] = null;

	// The refused clean-up does not lift the guard of a sandbox that must
	// stay closed: one an earlier failed sync left closed, or one the record
	// of the reset itself says is kept closed. That sandbox may be running
	// on live's data.
	foreach (
		array(
			'an earlier failed sync left the sandbox closed' => false,
			'the record says the sandbox is kept closed'     => true,
		) as $rr_case => $rr_on_record
	) {
		$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
		$rr_plugins = $rr_run['plugins'];
		ss_repeat_put( $rr_plugins . '/akismet', array( 'languages/fr.mo' => 'a file of live\'s akismet' ) );
		ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0555 );
		$rr_stopped           = Job::get();
		$rr_stopped['status'] = Job::S_RUNNING;
		$rr_stopped['error']  = '';
		unset( $rr_stopped['finished_at'] );
		Safety::begin_activation_guard( $rr_stopped['id'] );
		$rr_stopped['activation_guard_active'] = true;
		if ( $rr_on_record ) {
			$rr_stopped['kept_closed'] = true;
		} else {
			update_option(
				Sync_Runner::OPT_LEFT_SWAPPED,
				array(
					'since'     => time(),
					'guard_job' => $rr_stopped['id'],
					'kept'      => array(
						array(
							'job_id'                 => 'earlier0job0',
							'mapping'                => array(),
							'tables'                 => array(),
							'runtime_guard_previous' => array(),
						),
					),
				),
				false
			);
		}
		Job::save( $rr_stopped );
		$GLOBALS['ss_test_clock_offset'] = Sync_Runner::STALE_JOB_SECONDS + 60;
		$rr_cleaned                      = @Sync_Runner::cleanup();
		$rr_stored                       = Job::get();
		ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_cleaned ), 'a clean-up of a stopped reset is refused while live\'s akismet cannot be deleted (' . $rr_case . ')' );
		ss_assert( Safety::activation_guard_expires_at() > 0 && is_array( $rr_stored ) && ! empty( $rr_stored['activation_guard_active'] ), 'and it leaves the traffic guard on, and the record saying so: ' . $rr_case );
		$GLOBALS['ss_test_clock_offset'] = 0;
		Safety::end_activation_guard( $rr_stopped['id'] );
		delete_option( Sync_Runner::OPT_LEFT_SWAPPED );
		delete_option( Job::SLICE_LOCK );
		ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
		ss_layout_forget_job( Job::get() );
		ss_layout_engine_end( $rr_run );
		$GLOBALS['ss_test_remote_get'] = null;
	}

	// A clean-up that is stopped, not refused: it stored the reset as failed
	// and was killed while it put plugins/ back, before it lifted the guard.
	// The record no longer reads as running, so the start that follows does
	// not take the job over. It lifts that guard all the same, also when it
	// is refused itself, unless the sandbox is to stay closed or the record
	// does not say that the database is back.
	foreach (
		array(
			'the record says the sandbox is kept closed'  => array( 'kept_closed' => true ),
			'the record says the database is still live\'s' => array( 'db_swap' => array( 'state' => 'active' ) ),
			''                                            => array(),
		) as $rr_case => $rr_extra
	) {
		$rr_run     = ss_repeat_failed_reset( $rr_root, $rr_answer, $rr_ops );
		$rr_plugins = $rr_run['plugins'];
		ss_repeat_put( $rr_plugins . '/akismet', array( 'languages/fr.mo' => 'a file of live\'s akismet' ) );
		ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0555 );
		$rr_stopped = Job::get();
		Safety::begin_activation_guard( $rr_stopped['id'] );
		$rr_stopped['activation_guard_active'] = true;
		Job::save( array_merge( $rr_stopped, $rr_extra ) );
		$rr_refused = @Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
		if ( '' !== $rr_case ) {
			ss_assert( is_wp_error( $rr_refused ) && Safety::activation_guard_expires_at() > 0, 'a start that finds a failed reset with the traffic guard on leaves the guard when ' . $rr_case );
		} else {
			ss_assert_same( 'rollback_incomplete', ss_layout_code( $rr_refused ), 'a start after a clean-up that was stopped is refused while live\'s akismet cannot be deleted' );
			ss_assert_same( 0, Safety::activation_guard_expires_at(), 'and lifts the traffic guard of the reset that is over: the site is open to visitors again' );
			Safety::begin_activation_guard( $rr_stopped['id'] );
			ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
			ss_repeat_live_answers();
			$rr_started = Sync_Runner::start_job( $rr_page_start, false, 1, 'page' );
			ss_assert( is_array( $rr_started ) && $rr_stopped['id'] !== $rr_started['id'], 'once live\'s akismet can be deleted, the next sync starts' );
			ss_assert_same( true, is_array( $rr_started ) ? Safety::begin_activation_guard( $rr_started['id'] ) : null, 'and takes the traffic guard when it comes to activate a directory, though the guard was the old reset\'s when it started' );
			if ( is_array( $rr_started ) ) {
				Safety::end_activation_guard( $rr_started['id'] );
			}
		}
		Safety::end_activation_guard( $rr_stopped['id'] );
		delete_option( Job::SLICE_LOCK );
		ss_repeat_chmod( array( $rr_plugins . '/akismet/languages' ), 0755 );
		ss_layout_forget_job( Job::get() );
		ss_layout_engine_end( $rr_run );
		$GLOBALS['ss_test_remote_get'] = null;
	}
}

ss_test_rmrf( $rr_root );
$GLOBALS['ss_test_remote_get'] = null;
Auth::disconnect();
ss_test_reset_options();
ss_assert( ! file_exists( $rr_root ), 'the fixtures of the repeated rollbacks are removed' );
