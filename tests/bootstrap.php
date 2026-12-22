<?php
/**
 * Dependency-free test bootstrap: minimal WordPress shims (in-memory options,
 * escaping helpers, WP_Error) so the mu-plugin classes under test can load
 * without a WordPress install. Run the suite with: php tests/run-tests.php
 */

require __DIR__ . '/clock.php';

define( 'ABSPATH', '/tmp/' );
// The loader defines the release. The suite loads the classes without it.
define( 'SANDBOX_SYNC_VERSION', '0.0.0-test' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/sandbox-sync-test-content' );
if ( ! is_dir( WP_CONTENT_DIR ) ) {
	mkdir( WP_CONTENT_DIR, 0700, true );
}

// -- In-memory options store -------------------------------------------------

$GLOBALS['ss_test_options'] = array();

// A test may set $GLOBALS['ss_test_option_store'] to an object with get(),
// update(), add() and delete(): options then live where it keeps them (for
// example a database table that a rename can move).

function get_option( $name, $default = false ) {
	if ( isset( $GLOBALS['ss_test_option_store'] ) ) {
		return $GLOBALS['ss_test_option_store']->get( $name, $default );
	}
	return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	if ( isset( $GLOBALS['ss_test_option_store'] ) ) {
		return $GLOBALS['ss_test_option_store']->update( $name, $value );
	}
	$GLOBALS['ss_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	if ( isset( $GLOBALS['ss_test_option_store'] ) ) {
		return $GLOBALS['ss_test_option_store']->delete( $name );
	}
	unset( $GLOBALS['ss_test_options'][ $name ] );
	return true;
}

function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( isset( $GLOBALS['ss_test_option_store'] ) ) {
		return $GLOBALS['ss_test_option_store']->add( $name, $value );
	}
	if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
		return false;
	}
	$GLOBALS['ss_test_options'][ $name ] = $value;
	return true;
}

function ss_test_reset_options() {
	$GLOBALS['ss_test_options']    = array();
	$GLOBALS['ss_test_transients'] = array();
}

// -- In-memory transients ------------------------------------------------------

$GLOBALS['ss_test_transients'] = array();

function get_transient( $name ) {
	if ( ! isset( $GLOBALS['ss_test_transients'][ $name ] ) ) {
		return false;
	}
	list( $value, $expires ) = $GLOBALS['ss_test_transients'][ $name ];
	if ( $expires > 0 && $expires < time() ) {
		unset( $GLOBALS['ss_test_transients'][ $name ] );
		return false;
	}
	return $value;
}

function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['ss_test_transients'][ $name ] = array( $value, $expiration > 0 ? time() + $expiration : 0 );
	return true;
}

function delete_transient( $name ) {
	unset( $GLOBALS['ss_test_transients'][ $name ] );
	return true;
}

// -- Filters / environment shims -------------------------------------------------

// Filters registered by tests: [ hook => callable ].
$GLOBALS['ss_test_filters'] = array();
$GLOBALS['ss_test_registered_filters'] = array();

function apply_filters( $hook, $value, ...$args ) {
	if ( isset( $GLOBALS['ss_test_filters'][ $hook ] ) ) {
		return call_user_func( $GLOBALS['ss_test_filters'][ $hook ], $value, ...$args );
	}
	return $value;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['ss_test_registered_filters'][ $hook ][] = array( $callback, $priority, $accepted_args );
	return true;
}

function remove_filter( $hook, $callback, $priority = 10 ) {
	foreach ( $GLOBALS['ss_test_registered_filters'][ $hook ] ?? array() as $index => $registered ) {
		if ( $registered[0] === $callback && $registered[1] === $priority ) {
			array_splice( $GLOBALS['ss_test_registered_filters'][ $hook ], $index, 1 );
			return true;
		}
	}
	return false;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}

// Cron events a test scheduled: [ hook => timestamp ]. A sync started in the
// background schedules its worker; no test runs one.
$GLOBALS['ss_test_scheduled'] = array();

function wp_next_scheduled( $hook, $args = array() ) {
	return isset( $GLOBALS['ss_test_scheduled'][ $hook ] ) ? $GLOBALS['ss_test_scheduled'][ $hook ] : false;
}

function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['ss_test_scheduled'][ $hook ] = (int) $timestamp;
	return true;
}

$GLOBALS['ss_test_env_type'] = 'production';
$GLOBALS['ss_test_home_url'] = 'https://example.com';
$GLOBALS['ss_test_site_url'] = 'https://admin.example.com';

function wp_get_environment_type() {
	return $GLOBALS['ss_test_env_type'];
}

function home_url( $path = '' ) {
	return $GLOBALS['ss_test_home_url'] . $path;
}

function site_url( $path = '' ) {
	return $GLOBALS['ss_test_site_url'] . $path;
}

function wp_salt( $scheme = 'auth' ) {
	return 'sandbox-sync-test-salt-' . $scheme;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

// -- Misc WP shims ------------------------------------------------------------

function esc_url_raw( $url ) {
	return trim( (string) $url );
}

function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/' );
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
	return json_encode( $value, $flags, $depth );
}

function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, null === $timestamp ? time() : $timestamp );
}

function size_format( $bytes, $decimals = 0 ) {
	return number_format( (float) $bytes, $decimals ) . ' B';
}

function add_query_arg( $args, $url ) {
	$separator = false === strpos( $url, '?' ) ? '?' : '&';
	return $url . $separator . http_build_query( $args );
}

function wp_remote_post( $url, $args = array() ) {
	if ( isset( $GLOBALS['ss_test_remote_post'] ) && is_callable( $GLOBALS['ss_test_remote_post'] ) ) {
		return call_user_func( $GLOBALS['ss_test_remote_post'], $url, $args );
	}
	return new WP_Error( 'http_request_failed', 'No test HTTP response was configured.' );
}

function wp_remote_get( $url, $args = array() ) {
	if ( isset( $GLOBALS['ss_test_remote_get'] ) && is_callable( $GLOBALS['ss_test_remote_get'] ) ) {
		return call_user_func( $GLOBALS['ss_test_remote_get'], $url, $args );
	}
	return new WP_Error( 'http_request_failed', 'No test HTTP response was configured.' );
}

// Installed plugins as get_plugins() would list them: [ plugin file => headers ].
$GLOBALS['ss_test_plugins'] = array();

function get_plugins() {
	return $GLOBALS['ss_test_plugins'];
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
}

/**
 * Copy of WordPress core's is_serialized() (wp-includes/functions.php),
 * trimmed to the strict-check-off behavior our code relies on.
 */
function is_serialized( $data, $strict = true ) {
	if ( ! is_string( $data ) ) {
		return false;
	}
	$data = trim( $data );
	if ( 'N;' === $data ) {
		return true;
	}
	if ( strlen( $data ) < 4 ) {
		return false;
	}
	if ( ':' !== $data[1] ) {
		return false;
	}
	if ( $strict ) {
		$lastc = substr( $data, -1 );
		if ( ';' !== $lastc && '}' !== $lastc ) {
			return false;
		}
	} else {
		$semicolon = strpos( $data, ';' );
		$brace     = strpos( $data, '}' );
		if ( false === $semicolon && false === $brace ) {
			return false;
		}
		if ( false !== $semicolon && $semicolon < 3 ) {
			return false;
		}
		if ( false !== $brace && $brace < 4 ) {
			return false;
		}
	}
	$token = $data[0];
	switch ( $token ) {
		case 's':
			if ( $strict ) {
				if ( '"' !== substr( $data, -2, 1 ) ) {
					return false;
				}
			} elseif ( false === strpos( $data, '"' ) ) {
				return false;
			}
			// Fall through.
		case 'a':
		case 'O':
		case 'E':
			return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
		case 'b':
		case 'i':
		case 'd':
			$end = $strict ? '$' : '';
			return (bool) preg_match( "/^{$token}:[0-9.E+-]+;{$end}/", $data );
	}
	return false;
}

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

// -- Classes under test --------------------------------------------------------

define( 'SANDBOX_SYNC_TEST_MU_DIR', dirname( __DIR__ ) . '/mu-plugin/sandbox-sync' );
// Before the classes: their disk_free_space() calls must resolve to the shim.
require_once __DIR__ . '/shim-disk-free-space.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-env.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-error-info.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-start-confirmation.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-db-exporter.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-table-delta.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-db-shell.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-db-shell-dump-reader.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-auth.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-search-replace.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-tar-exporter.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-tar-extractor.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-tar-stream-extractor.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-files.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-plugin-compare.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-reset-layout.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-uploads-state.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-source-state.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-safety.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-connections.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-job.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-source-endpoints.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-client.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-disk-space.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/trait-sync-runner-database.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/trait-sync-runner-files.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/trait-sync-runner-reset.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-sync-runner.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-remembered-options.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-admin-page.php';

// -- Shared filesystem/tar test helpers -------------------------------------------

function ss_test_rmrf( $path ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( is_dir( $path ) ) {
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				ss_test_rmrf( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	}
}

/**
 * Puts the wp-content of the suite back in a state every test file can start
 * from. It outlives a run, and a run that was killed can leave three things
 * in it: plugins/ or themes/ at mode 0000, from the test that holds one closed
 * for a moment; the side directories of a reset that had entries parked; and
 * the rollback copy, the stage and the work files of a sync that held a
 * directory swapped.
 *
 * @param string $content_dir The wp-content directory.
 * @return void
 */
function ss_test_repair_content_dir( $content_dir = WP_CONTENT_DIR ) {
	foreach ( array( 'plugins', 'themes' ) as $dir ) {
		$path = $content_dir . '/' . $dir;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			chmod( $path, 0755 );
		}
	}
	foreach ( array( '.sandbox-sync-links-*', '.sandbox-sync-bak-*', '.sandbox-sync-stage-*', '.sandbox-sync-work' ) as $pattern ) {
		foreach ( (array) glob( $content_dir . '/' . $pattern ) as $leftover ) {
			ss_test_rmrf( $leftover );
		}
	}
	clearstatcache( true );
}

ss_test_repair_content_dir();

/** Recomputes the ustar checksum of the first header block after tampering. */
function ss_tar_reseal_header( $bytes ) {
	$bytes    = substr_replace( $bytes, '        ', 148, 8 );
	$checksum = 0;
	for ( $i = 0; $i < 512; $i++ ) {
		$checksum += ord( $bytes[ $i ] );
	}
	return substr_replace( $bytes, str_pad( decoct( $checksum ), 6, '0', STR_PAD_LEFT ) . "\0 ", 148, 8 );
}

// -- Tiny assertion framework ---------------------------------------------------

$GLOBALS['ss_test_stats'] = array(
	'passed'   => 0,
	'failed'   => 0,
	'failures' => array(),
);

function ss_assert( $condition, $label ) {
	if ( $condition ) {
		$GLOBALS['ss_test_stats']['passed']++;
		return;
	}
	$GLOBALS['ss_test_stats']['failed']++;
	$GLOBALS['ss_test_stats']['failures'][] = $label;
	echo "  FAIL: {$label}\n";
}

function ss_assert_same( $expected, $actual, $label ) {
	if ( $expected === $actual ) {
		$GLOBALS['ss_test_stats']['passed']++;
		return;
	}
	$GLOBALS['ss_test_stats']['failed']++;
	$GLOBALS['ss_test_stats']['failures'][] = $label;
	echo "  FAIL: {$label}\n";
	echo '    expected: ' . var_export( $expected, true ) . "\n";
	echo '    actual:   ' . var_export( $actual, true ) . "\n";
}

function ss_test_section( $title ) {
	echo "\n== {$title} ==\n";
}

function ss_test_summary() {
	$stats = $GLOBALS['ss_test_stats'];
	echo "\n----------------------------------------\n";
	echo "Passed: {$stats['passed']}  Failed: {$stats['failed']}\n";
	if ( $stats['failed'] > 0 ) {
		echo "Failing assertions:\n";
		foreach ( $stats['failures'] as $failure ) {
			echo "  - {$failure}\n";
		}
		exit( 1 );
	}
	echo "All tests passed.\n";
	exit( 0 );
}
