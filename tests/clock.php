<?php
/**
 * Test clock for the plugin namespace: every unqualified time() call in
 * SandboxSync resolves here, so a test can let leases and heartbeats age
 * without waiting. Loaded before any plugin code runs, since PHP keeps the
 * function a call site first resolved to.
 */

namespace SandboxSync;

/** @return int The real time plus the test's offset. */
function time() {
	return \time() + ( isset( $GLOBALS['ss_test_clock_offset'] ) ? (int) $GLOBALS['ss_test_clock_offset'] : 0 );
}
