<?php
/**
 * Test clock for the plugin namespace: every unqualified time() call in
 * SandboxSync resolves here, so a test can let leases and heartbeats age
 * without waiting. Loaded before any plugin code runs, since PHP keeps the
 * function a call site first resolved to.
 *
 * Unqualified sleep() calls resolve here too, so a test can count the waits
 * between two attempts without sitting through them.
 */

namespace SandboxSync;

/** @return int The real time plus the test's offset. */
function time() {
	return \time() + ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 );
}

/**
 * Waits like \sleep(). While a test holds a list in $GLOBALS['ss_test_sleeps'],
 * the seconds are added to that list and no time passes.
 *
 * @param int $seconds Seconds to wait.
 * @return int 0, as \sleep() returns once the time has passed.
 */
function sleep( $seconds ) {
	if ( isset( $GLOBALS['ss_test_sleeps'] ) && is_array( $GLOBALS['ss_test_sleeps'] ) ) {
		$GLOBALS['ss_test_sleeps'][] = (int) $seconds;
		return 0;
	}
	return \sleep( $seconds );
}
