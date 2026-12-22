<?php
/**
 * Options as WordPress serves them to each PHP process with its own object
 * cache. The suite's options are one array that every runner reads, so a
 * runner always sees what another one just stored. WordPress does not work
 * that way:
 *
 * - get_option() answers from the copy the process keeps once it has read or
 *   written the option, and remembers an option it found missing
 *   ('notoptions').
 * - update_option() compares with that copy, and writes with UPDATE ... WHERE
 *   option_name: nothing is stored when the row is gone.
 * - add_option() does not look for the row when the name is in 'notoptions',
 *   and writes over a row another process added since.
 * - A process sees what another one stored only once it dropped its copy:
 *   wp_cache_delete() for the value, wp_cache_get() and wp_cache_set() for
 *   'notoptions'.
 *
 * A test switches the model on with ss_process_options_on(), runs a second
 * runner as another process with ss_process_options_other(), and switches the
 * model off with ss_process_options_off() before it asserts: read with the
 * model off, an option is what the table holds.
 */

use SandboxSync\Job;

/**
 * The options table, $GLOBALS['ss_test_options'], behind one cache per
 * process.
 */
final class SS_Test_Process_Options {
	/** @var int The process that runs now. */
	public $process = 1;

	/**
	 * @var bool Whether the lease row is cached like any other option. Off, every
	 *           read of it is a read of the table: in WordPress the plugin swaps
	 *           that row with one SQL statement, which the suite has no database
	 *           for.
	 */
	public $lease_cached = false;

	/** @var callable|null Called before each read, with the process and the option: where a test lets another process in. */
	public $before_read = null;

	/** @var array<int, array{values: array<string, mixed>, missing: array<string, bool>}> */
	private $caches = array();

	/** @return array{values: array<string, mixed>, missing: array<string, bool>} The cache of the process that runs now. */
	private function &cache() {
		if ( ! isset( $this->caches[ $this->process ] ) ) {
			$this->caches[ $this->process ] = array(
				'values'  => array(),
				'missing' => array(),
			);
		}
		return $this->caches[ $this->process ];
	}

	/**
	 * @param string $name Option.
	 * @return bool Whether every read of it is a read of the table.
	 */
	private function uncached( $name ) {
		return Job::SLICE_LOCK === $name && ! $this->lease_cached;
	}

	public function get( $name, $default_value ) {
		if ( is_callable( $this->before_read ) ) {
			call_user_func( $this->before_read, $this->process, $name );
		}
		$table = &$GLOBALS['ss_test_options'];
		if ( $this->uncached( $name ) ) {
			return array_key_exists( $name, $table ) ? $table[ $name ] : $default_value;
		}
		$cache = &$this->cache();
		if ( isset( $cache['missing'][ $name ] ) ) {
			return $default_value;
		}
		if ( array_key_exists( $name, $cache['values'] ) ) {
			return $cache['values'][ $name ];
		}
		if ( array_key_exists( $name, $table ) ) {
			$cache['values'][ $name ] = $table[ $name ];
			return $table[ $name ];
		}
		$cache['missing'][ $name ] = true;
		return $default_value;
	}

	public function update( $name, $value ) {
		$table = &$GLOBALS['ss_test_options'];
		if ( $this->uncached( $name ) ) {
			$table[ $name ] = $value;
			return true;
		}
		$old = $this->get( $name, false );
		if ( $value === $old ) {
			return false;
		}
		if ( false === $old ) {
			return $this->add( $name, $value );
		}
		if ( ! array_key_exists( $name, $table ) ) {
			// UPDATE ... WHERE option_name matched no row.
			return false;
		}
		$table[ $name ]           = $value;
		$cache                    = &$this->cache();
		$cache['values'][ $name ] = $value;
		return true;
	}

	public function add( $name, $value ) {
		$table = &$GLOBALS['ss_test_options'];
		if ( $this->uncached( $name ) ) {
			if ( array_key_exists( $name, $table ) ) {
				return false;
			}
			$table[ $name ] = $value;
			return true;
		}
		$cache = &$this->cache();
		if ( ! isset( $cache['missing'][ $name ] ) && false !== $this->get( $name, false ) ) {
			return false;
		}
		// INSERT ... ON DUPLICATE KEY UPDATE.
		$table[ $name ] = $value;
		unset( $cache['missing'][ $name ] );
		$cache['values'][ $name ] = $value;
		return true;
	}

	public function delete( $name ) {
		$table = &$GLOBALS['ss_test_options'];
		if ( ! array_key_exists( $name, $table ) ) {
			return false;
		}
		unset( $table[ $name ] );
		if ( ! $this->uncached( $name ) ) {
			$cache = &$this->cache();
			unset( $cache['values'][ $name ] );
			$cache['missing'][ $name ] = true;
		}
		return true;
	}

	/**
	 * What wp_cache_delete( $name, 'options' ) does for the process that runs now.
	 *
	 * @param string $name Option.
	 * @return void
	 */
	public function forget( $name ) {
		$cache = &$this->cache();
		unset( $cache['values'][ $name ] );
	}

	/** @return array<string, bool> What wp_cache_get( 'notoptions', 'options' ) returns to the process that runs now. */
	public function missing() {
		$cache = &$this->cache();
		return $cache['missing'];
	}

	/**
	 * What wp_cache_set( 'notoptions', $missing, 'options' ) does for the process that runs now.
	 *
	 * @param array<string, bool> $missing Options the process takes for missing.
	 * @return void
	 */
	public function set_missing( array $missing ) {
		$cache            = &$this->cache();
		$cache['missing'] = $missing;
	}
}

/**
 * Switches the model on. The process that runs from here on starts with an
 * empty cache, as a request does.
 *
 * @return SS_Test_Process_Options
 */
function ss_process_options_on() {
	$store                           = new SS_Test_Process_Options();
	$GLOBALS['ss_test_option_store'] = $store;
	return $store;
}

/**
 * Switches the model off: options are the suite's array again.
 *
 * @return void
 */
function ss_process_options_off() {
	unset( $GLOBALS['ss_test_option_store'] );
}

/**
 * Runs a second runner as another PHP process would run it: with an option
 * cache of its own, empty at first, and holding no lease. The process that
 * was running has its cache and its lease back afterwards, as it left them.
 *
 * @param SS_Test_Process_Options $store  The model.
 * @param callable                $second The second runner.
 * @return mixed What the second runner returned.
 */
function ss_process_options_other( SS_Test_Process_Options $store, callable $second ) {
	static $last = 1;
	$held = new ReflectionProperty( Job::class, 'held_lock' );
	if ( PHP_VERSION_ID < 80100 ) {
		$held->setAccessible( true );
	}
	$mine_held      = $held->getValue();
	$mine           = $store->process;
	$store->process = ++$last;
	$held->setValue( null, null );
	try {
		return call_user_func( $second );
	} finally {
		$held->setValue( null, $mine_held );
		$store->process = $mine;
	}
}

// The three cache calls the plugin uses to drop its copy of an option. They
// reach whatever stands in for the options table, when it keeps a cache.

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$store = isset( $GLOBALS['ss_test_option_store'] ) ? $GLOBALS['ss_test_option_store'] : null;
		if ( 'options' === $group && is_object( $store ) && method_exists( $store, 'forget' ) ) {
			$store->forget( $key );
		}
		return true;
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '' ) {
		$store = isset( $GLOBALS['ss_test_option_store'] ) ? $GLOBALS['ss_test_option_store'] : null;
		if ( 'notoptions' === $key && 'options' === $group && is_object( $store ) && method_exists( $store, 'missing' ) ) {
			return $store->missing();
		}
		return false;
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( $key, $data, $group = '' ) {
		$store = isset( $GLOBALS['ss_test_option_store'] ) ? $GLOBALS['ss_test_option_store'] : null;
		if ( 'notoptions' === $key && 'options' === $group && is_array( $data ) && is_object( $store ) && method_exists( $store, 'set_missing' ) ) {
			$store->set_missing( $data );
		}
		return true;
	}
}
