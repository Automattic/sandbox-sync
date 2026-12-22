<?php
/** Operational error taxonomy tests. */

use SandboxSync\Error_Info;

ss_test_section( 'Errors: classification and remediation' );

ss_assert_same( 'transport', Error_Info::category( 'http_503' ), 'server errors are classified as transport failures' );
ss_assert_same( true, Error_Info::retryable( 'http_503' ), 'server errors are marked retryable' );
ss_assert_same( 'capacity', Error_Info::category( 'disk_space' ), 'disk preflight failures are capacity errors' );
ss_assert_same( false, Error_Info::retryable( 'disk_space' ), 'capacity errors do not invite blind retries' );
ss_assert_same( 'compatibility', Error_Info::category( 'protocol_mismatch' ), 'protocol mismatch is a compatibility error' );
ss_assert_same( 'integrity', Error_Info::category( 'file_resume_hash' ), 'content hash failure is an integrity error' );
ss_assert_same( 'safety', Error_Info::category( 'not_a_sandbox' ), 'direction guard failure is a safety error' );
ss_assert_same( 'database', Error_Info::category( 'rollback_failed' ), 'rollback failure is a database error' );
ss_assert_same( 'filesystem', Error_Info::category( 'batch_journal' ), 'batch recovery journal failures are filesystem errors' );

$record = Error_Info::from_wp_error( new WP_Error( 'http_429', 'Source throttled the request.' ) );
ss_assert_same( 'http_429', $record['code'], 'public error record retains the stable machine code' );
ss_assert_same( 'transport', $record['category'], 'public error record includes its category' );
ss_assert_same( true, $record['retryable'], 'public error record exposes retryability' );
ss_assert( '' !== $record['remediation'], 'public error record includes actionable remediation' );

ss_test_section( 'Errors: what stops a reset' );

// Read by its letters alone, a reset code lands in the wrong category:
// "reset_release_differs" holds "lease" and would be a job to wait for. Each
// code a reset stops with has a category and a next step of its own.
$reset_errors = array(
	'reset_needs_newer_live'   => array( 'compatibility', 'If the live site runs an earlier Sandbox Sync release than this sandbox, update it there. If both run the same release, the live site could not list its plugins/ or themes/ directory or read one of their links: check them on the live site. Then start the reset again.' ),
	'reset_release_differs'    => array( 'compatibility', 'Put both sites on the same Sandbox Sync version, then start the reset again.' ),
	'reset_layout_invalid'     => array( 'integrity', null ),
	'reset_layout_changed'     => array( 'integrity', 'What the reset would change is no longer what was checked, so it stopped. Start the reset again.' ),
	'reset_restore_incomplete' => array( 'filesystem', null ),
	'reset_link_rename'        => array( 'filesystem', null ),
	'reset_journal_invalid'    => array( 'filesystem', null ),
	'reset_stage_refused'      => array( 'filesystem', null ),
);
$reset_steps  = array();
foreach ( $reset_errors as $reset_code => $reset_expected ) {
	$record = Error_Info::from_wp_error( new WP_Error( $reset_code, 'A reset stopped.' ) );
	ss_assert_same( $reset_expected[0], Error_Info::category( $reset_code ), "{$reset_code} is classified under {$reset_expected[0]}" );
	ss_assert_same( $reset_expected[0], $record['category'], "the public record of {$reset_code} carries that category" );
	ss_assert_same( false, $record['retryable'], "{$reset_code} is not retried on its own" );
	ss_assert( false !== strpos( $record['remediation'], 'reset' ), "the next step of {$reset_code} is about the reset" );
	if ( null !== $reset_expected[1] ) {
		ss_assert_same( $reset_expected[1], $record['remediation'], "{$reset_code} says what to do next" );
	}
	$reset_steps[] = $record['remediation'];
}
ss_assert_same( count( $reset_errors ), count( array_unique( $reset_steps ) ), 'no two reset codes share a next step' );
foreach ( array( 'batch_journal', 'protocol_mismatch', 'rollback_failed' ) as $reset_other ) {
	ss_assert( ! in_array( Error_Info::from_wp_error( new WP_Error( $reset_other, '' ) )['remediation'], $reset_steps, true ), "{$reset_other} keeps the next step of its category" );
}
// reset_layout_changed stops a start, a plan step and an activation. By the
// activation the database is swapped and an earlier directory may hold its
// links. The rollback takes those back, or says which entry it could not
// return in a notice of its own. A start is also refused when only the closed
// state or the first-sync list differs from the check. The next step holds
// for each: it says nothing of what moved, was put back or changed.
$reset_changed = Error_Info::from_wp_error( new WP_Error( 'reset_layout_changed', 'Live no longer holds themes/a-theme as it did when the reset was planned.' ) )['remediation'];
ss_assert( false === strpos( $reset_changed, 'Nothing was moved' ) && false === strpos( $reset_changed, 'being prepared' ), 'the next step of an entry that changed does not say that nothing was moved, nor that the reset was still being prepared' );
ss_assert( false === stripos( $reset_changed, 'check again' ) && 1 === substr_count( $reset_changed, 'Start the reset again.' ), 'and gives one instruction: to start the reset again' );
ss_assert( false === strpos( $reset_changed, 'put back' ) && false === strpos( $reset_changed, 'restored' ), 'it does not say that what the reset had changed was put back: the rollback may have left an entry it names itself' );
ss_assert( false === strpos( $reset_changed, 'entry' ) && false === strpos( $reset_changed, 'plugin' ), 'nor that an entry changed: the closed state or the first-sync list may be all that differs' );
ss_assert( false !== strpos( Error_Info::from_wp_error( new WP_Error( 'reset_restore_incomplete', '' ) )['remediation'], 'docs/RECOVERY.md' ), 'entries a reset could not put back point at the recovery guide' );
$reset_step  = Error_Info::from_wp_error( new WP_Error( 'reset_restore_incomplete', '' ) )['remediation'];
$reset_frees = strpos( $reset_step, 'holds the name of one of them in plugins/ or themes/, take it out of there first' );
ss_assert( false !== $reset_frees && $reset_frees < strpos( $reset_step, 'by hand' ), 'and say, before the move by hand, that whatever else holds the name of an entry has to leave the directory first' );

// A reset given with a flag it does not take is refused by the command line
// before anything else. Read by its letters the code would be an internal
// error, to look up in the logs.
$record = Error_Info::from_wp_error( new WP_Error( 'reset_flags', '--reset cannot be combined with --plugins.' ) );
ss_assert_same( 'configuration', Error_Info::category( 'reset_flags' ), 'reset_flags is classified under configuration' );
ss_assert_same( array( 'configuration', false ), array( $record['category'], $record['retryable'] ), 'the public record of reset_flags carries that category and is not retried' );
ss_assert_same( 'Run the reset with no other flag than --yes, --dry-run and --skip-disk-check, or leave --reset out to run an ordinary sync with them.', $record['remediation'], 'reset_flags says which flags a reset takes' );
ss_assert( ! in_array( $record['remediation'], $reset_steps, true ), 'and shares its next step with no other reset code' );

ss_test_section( 'Errors: a sync ended because its directories were part way back' );

// A slice ends a job it finds with a directory part way back to what it held
// before the sync. Read by its letters the code would be a database error,
// with database privileges to check.
$record = Error_Info::from_wp_error( new WP_Error( 'rollback_cut_off', 'A worker stopped while it was putting back what this sync had replaced in plugins/.' ) );
ss_assert_same( array( 'filesystem', false ), array( $record['category'], $record['retryable'] ), 'rollback_cut_off is classified under filesystem and is not retried on its own' );
ss_assert( 0 === strpos( $record['remediation'], 'Start the sync again.' ) && false === stripos( $record['remediation'], 'database' ), 'its next step is to start the sync again, and says nothing of the database' );
ss_assert( false !== strpos( $record['remediation'], 'ROLLBACK OF' ) && false !== strpos( $record['remediation'], 'docs/RECOVERY.md' ), 'and points at the recovery guide for a directory the job log says is not back' );

ss_test_section( 'Errors: a sync ended because a swap of a directory had been cut off' );

// The activation step of a directory finds its swap cut off, puts the
// directory back and ends the job. Read by its letters the code would be a
// database error too. Its message says what to do when entries are not back.
$record = Error_Info::from_wp_error( new WP_Error( 'swap_interrupted', 'The sync was interrupted while plugins/ was being swapped. The previous entries were put back.' ) );
ss_assert_same( array( 'filesystem', false ), array( $record['category'], $record['retryable'] ), 'swap_interrupted is classified under filesystem and is not retried on its own' );
ss_assert( 0 === strpos( $record['remediation'], 'Start the sync again' ) && false === stripos( $record['remediation'], 'database' ), 'its next step is to start the sync again, and says nothing of the database' );
ss_assert( false !== strpos( $record['remediation'], 'rollback copy' ) && false !== strpos( $record['remediation'], 'docs/RECOVERY.md' ), 'after what the message says of a rollback copy, with the place in the recovery guide' );
ss_assert( 0 === preg_match( '/\b(delete|remove|empty)\b/i', $record['remediation'] ), 'and it tells nobody to delete anything' );
