<?php
/**
 * Stands in for WP-CLI, so that a test can run a command of
 * class-cli.php: what the command prints is kept in
 * $GLOBALS['ss_test_cli'], one array( kind, text ) per call, and an error
 * stops the command, as WP_CLI::error() does. Loaded by the test that needs
 * it, before class-cli.php.
 */

/**
 * Thrown where WP_CLI::error() ends the process.
 */
final class SS_Test_CLI_Stopped extends RuntimeException {
}

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static function add_command( ...$args ) {}

		/**
		 * Keeps the question. A test that set $GLOBALS['ss_test_cli_on_confirm']
		 * has it called here: what happens while the prompt waits.
		 */
		public static function confirm( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'confirm', (string) $args[0] );
			if ( isset( $GLOBALS['ss_test_cli_on_confirm'] ) && is_callable( $GLOBALS['ss_test_cli_on_confirm'] ) ) {
				call_user_func( $GLOBALS['ss_test_cli_on_confirm'] );
			}
		}

		public static function error( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'error', (string) $args[0] );
			throw new SS_Test_CLI_Stopped( (string) $args[0] );
		}

		/** @return \stdClass With the flags the command was called with, as WP-CLI keeps them. */
		public static function get_runner() {
			$runner             = new \stdClass();
			$runner->assoc_args = isset( $GLOBALS['ss_test_cli_flags'] ) ? (array) $GLOBALS['ss_test_cli_flags'] : array();
			return $runner;
		}

		public static function log( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'log', (string) $args[0] );
		}

		public static function line( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'line', isset( $args[0] ) ? (string) $args[0] : '' );
		}

		public static function success( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'success', (string) $args[0] );
		}

		public static function warning( ...$args ) {
			$GLOBALS['ss_test_cli'][] = array( 'warning', (string) $args[0] );
		}
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 1;
	}
}

/**
 * Runs `wp sandbox-sync run` with the given flags.
 *
 * @param array<string, mixed> $flags Flags, as WP-CLI hands them to the command.
 * @return array{0: array<int, array{0: string, 1: string}>, 1: bool} What was printed, in order,
 *               and whether the command ended with an error.
 */
function ss_test_cli_run( array $flags ) {
	$GLOBALS['ss_test_cli']       = array();
	$GLOBALS['ss_test_cli_flags'] = $flags;
	$stopped                      = false;
	try {
		( new \SandboxSync\CLI() )->run( array(), $flags );
	} catch ( SS_Test_CLI_Stopped $error ) {
		$stopped = true;
	}
	$printed = $GLOBALS['ss_test_cli'];
	unset( $GLOBALS['ss_test_cli'], $GLOBALS['ss_test_cli_flags'], $GLOBALS['ss_test_cli_on_confirm'] );
	return array( $printed, $stopped );
}
