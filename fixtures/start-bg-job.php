<?php
/**
 * Test helper (wp eval-file): starts a job in the background, as the admin UI
 * would, so the cron worker path can be exercised headlessly.
 *
 *   wp eval-file fixtures/start-bg-job.php          an uploads-only sync
 *   wp eval-file fixtures/start-bg-job.php reset    a reset of the sandbox
 *
 * A reset is started the way Tools → Sandbox Sync starts one: the check the
 * first press of Reset sandbox from live makes, then the start the second
 * press posts, which carries the fingerprint of that check and no option.
 */

// The words after the file name arrive in $args.
$mode = isset( $args[0] ) ? (string) $args[0] : '';
if ( '' !== $mode && 'reset' !== $mode ) {
	WP_CLI::error( "Unknown job '{$mode}': give no argument for an uploads-only sync, or \"reset\"." );
}

if ( 'reset' === $mode ) {
	$check = SandboxSync\Admin_Page::reset_check();
	if ( is_wp_error( $check ) ) {
		WP_CLI::error( $check->get_error_message() );
	}
	// What the page shows under the button before the second press.
	foreach ( array_merge( $check['lines'], $check['first_sync'], array( $check['disk']['line'] ) ) as $line ) {
		if ( '' !== $line ) {
			WP_CLI::log( $line );
		}
	}
	$job = SandboxSync\Admin_Page::reset_start( $check['fingerprint'], false, get_current_user_id() ? get_current_user_id() : 1 );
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
