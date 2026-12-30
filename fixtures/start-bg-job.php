<?php
/**
 * Test helper (wp eval-file): starts a job in the background, as the admin UI
 * would, so the cron worker path can be exercised headlessly.
 *
 *   wp eval-file fixtures/start-bg-job.php          an uploads-only sync
 *   wp eval-file fixtures/start-bg-job.php reset    a reset of the sandbox
 *
 * A reset is started the way Tools → Sandbox Sync starts one: the start
 * Reset sandbox from live posts once its confirmation is answered, which
 * carries no option.
 */

// The words after the file name arrive in $args.
$mode = isset( $args[0] ) ? (string) $args[0] : '';
if ( '' !== $mode && 'reset' !== $mode ) {
	WP_CLI::error( "Unknown job '{$mode}': give no argument for an uploads-only sync, or \"reset\"." );
}

if ( 'reset' === $mode ) {
	$job = SandboxSync\Admin_Page::reset_start( false, get_current_user_id() ? get_current_user_id() : 1 );
} else {
	$job = SandboxSync\Sync_Runner::start_job(
		array(
			'db'          => false,
			'dirs'        => array( 'uploads' ),
			'incremental' => true,
		),
		true, // background
		1
	);
}

if ( is_wp_error( $job ) ) {
	WP_CLI::error( $job->get_error_message() );
}
WP_CLI::log( 'job ' . $job['id'] . ' started in background; cron scheduled: ' . var_export( (bool) wp_next_scheduled( 'sandbox_sync_process_job' ), true ) );
