<?php
/**
 * A simulated disk for the disk space tests. Loaded before the plugin's
 * classes, so every unqualified disk_free_space() call in the SandboxSync
 * namespace (the comparison before a sync and the files step's own checks
 * alike) resolves here. Without $GLOBALS['ss_test_capacity'] it is the real
 * function. With it, free space is that capacity minus what the sync's
 * working copies hold right now, so a stage the job keeps uses up space the
 * next check sees.
 */

namespace SandboxSync;

function disk_free_space( $path ) {
	if ( ! isset( $GLOBALS['ss_test_capacity'] ) ) {
		return \disk_free_space( $path );
	}
	$used    = 0;
	$entries = glob( WP_CONTENT_DIR . '/.sandbox-sync-{stage,bak,work}*', GLOB_BRACE );
	foreach ( false === $entries ? array() : $entries as $entry ) {
		$used += ss_test_disk_usage( $entry );
	}
	return (float) max( 0, $GLOBALS['ss_test_capacity'] - $used );
}

function ss_test_disk_usage( $path ) {
	if ( is_link( $path ) ) {
		return 0;
	}
	if ( is_file( $path ) ) {
		return (int) filesize( $path );
	}
	$total = 0;
	foreach ( (array) @scandir( $path ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$total += ss_test_disk_usage( $path . '/' . $entry );
		}
	}
	return $total;
}
