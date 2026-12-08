<?php
/**
 * A worker that dies right after the table swap: the next worker must find
 * the swap record and carry on, and a failure that cannot put the database
 * back must leave the sandbox closed and its earlier tables in place.
 *
 * The swap runs against an in-memory SQLite database that understands the
 * MySQL statements the swap and its rollback send. The database stops the
 * worker at the chosen point by throwing right after it has run the rename.
 */

use SandboxSync\Auth;
use SandboxSync\Job;
use SandboxSync\Safety;
use SandboxSync\Sync_Runner;

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
defined( 'ARRAY_N' ) || define( 'ARRAY_N', 'ARRAY_N' );

if ( ! function_exists( 'maybe_serialize' ) ) {
	/** WordPress core's maybe_serialize(), without the double-serialization case. */
	function maybe_serialize( $data ) {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	/** WordPress core's maybe_unserialize(). */
	function maybe_unserialize( $data ) {
		return is_serialized( $data ) ? @unserialize( trim( $data ) ) : $data;
	}
}

$GLOBALS['ss_test_cache_flushes'] = 0;
if ( ! function_exists( 'wp_cache_flush' ) ) {
	/** Counts flushes: the swap must drop values cached from the previous tables. */
	function wp_cache_flush() {
		++$GLOBALS['ss_test_cache_flushes'];
		return true;
	}
}

/** The worker process ends here, as a request timeout or an OOM kill would end it. */
final class SS_Test_Worker_Died extends Exception {
}

/**
 * $wpdb over SQLite, for the statements the swap, its rollback and the
 * failure handling send.
 *
 * The options table name is read through __get() and isset() on it is
 * false: Job then keeps the lease in the suite's in-memory option store,
 * as every other test does, instead of in this database.
 */
final class SS_Test_Swap_Wpdb {
	/** @var string */
	public $prefix = 'wp_';

	/** @var string */
	public $last_error = '';

	/** @var int */
	public $insert_id = 0;

	/** @var bool Throw right after the next RENAME TABLE has run. */
	public $die_after_rename = false;

	/** @var PDO */
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
	}

	/**
	 * @param string $name Property.
	 * @return string|null
	 */
	public function __get( $name ) {
		return 'options' === $name ? 'wp_options' : null;
	}

	/**
	 * @param string $name Property.
	 * @return bool
	 */
	public function __isset( $name ) {
		return false;
	}

	/**
	 * @param string $text LIKE operand.
	 * @return string
	 */
	public function esc_like( $text ) {
		return $text;
	}

	/**
	 * Fills %i, %s and %d placeholders in order, as wpdb::prepare() does.
	 *
	 * @param string $query   Statement with placeholders.
	 * @param mixed  ...$args One value per placeholder, or one array of them.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$pdo = $this->pdo;
		return (string) preg_replace_callback(
			'/%[isd]/',
			function ( $match ) use ( &$args, $pdo ) {
				$value = array_shift( $args );
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				return '%i' === $match[0] ? '`' . str_replace( '`', '``', (string) $value ) . '`' : $pdo->quote( (string) $value );
			},
			$query
		);
	}

	/**
	 * @param string $sql Statement.
	 * @return string MySQL statement rewritten for SQLite.
	 */
	private function translate( $sql ) {
		if ( preg_match( "/^SHOW TABLES LIKE ('.*')$/", $sql, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = {$m[1]}";
		}
		return $sql;
	}

	/**
	 * @param string $sql Statement.
	 * @return array[]|null Rows as associative arrays.
	 */
	private function rows( $sql ) {
		if ( preg_match( '/^CHECKSUM TABLE `([^`]+)`$/', $sql, $m ) ) {
			$rows = $this->rows( 'SELECT * FROM `' . $m[1] . '`' );
			return null === $rows ? null : array( array( 'Table' => $m[1], 'Checksum' => (string) crc32( serialize( $rows ) ) ) );
		}
		$statement = $this->pdo->query( $this->translate( $sql ) );
		if ( false === $statement ) {
			$this->last_error = implode( ' ', $this->pdo->errorInfo() );
			return null;
		}
		$this->last_error = '';
		return $statement->fetchAll( PDO::FETCH_ASSOC );
	}

	/**
	 * @param string $sql Statement.
	 * @return string|null First column of the first row.
	 */
	public function get_var( $sql ) {
		$rows = $this->rows( $sql );
		return empty( $rows ) ? null : array_values( $rows[0] )[0];
	}

	/**
	 * @param string $sql    Statement.
	 * @param string $output ARRAY_A or ARRAY_N.
	 * @return array|null
	 */
	public function get_row( $sql, $output = ARRAY_A ) {
		$rows = $this->rows( $sql );
		if ( empty( $rows ) ) {
			return null;
		}
		return ARRAY_N === $output ? array_values( $rows[0] ) : $rows[0];
	}

	/**
	 * @param string $sql    Statement.
	 * @param string $output ARRAY_A.
	 * @return array[]|null
	 */
	public function get_results( $sql, $output = ARRAY_A ) {
		return $this->rows( $sql );
	}

	/**
	 * @param string $table Table.
	 * @param array  $row   Column => value.
	 * @return int|false
	 */
	public function insert( $table, $row ) {
		$columns = '`' . implode( '`, `', array_keys( $row ) ) . '`';
		$values  = implode( ', ', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $row ) ) ) );
		$done    = $this->query( "INSERT INTO `{$table}` ({$columns}) VALUES ({$values})" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $done;
	}

	/**
	 * @param string $sql Statement.
	 * @return int|false Affected rows, or false when the database refuses it.
	 */
	public function query( $sql ) {
		if ( 0 === strpos( $sql, 'RENAME TABLE ' ) ) {
			preg_match_all( '/`([^`]+)` TO `([^`]+)`/', $sql, $pairs, PREG_SET_ORDER );
			$this->pdo->exec( 'BEGIN' );
			foreach ( $pairs as $pair ) {
				if ( false === $this->pdo->exec( "ALTER TABLE `{$pair[1]}` RENAME TO `{$pair[2]}`" ) ) {
					$this->last_error = implode( ' ', $this->pdo->errorInfo() );
					$this->pdo->exec( 'ROLLBACK' );
					return false;
				}
			}
			$this->pdo->exec( 'COMMIT' );
			if ( $this->die_after_rename ) {
				$this->die_after_rename = false;
				throw new SS_Test_Worker_Died( 'Worker died right after the rename.' );
			}
			return 0;
		}
		$affected = $this->pdo->exec( $this->translate( $sql ) );
		if ( false === $affected ) {
			$this->last_error = implode( ' ', $this->pdo->errorInfo() );
			return false;
		}
		$this->last_error = '';
		return $affected;
	}
}

/**
 * A sandbox database with the shadows of one job imported: options and
 * posts, each with a sandbox value and live's value.
 *
 * @param SS_Test_Swap_Wpdb $db  Database.
 * @param string            $job Job id.
 */
function ss_swap_seed( $db, $job ) {
	foreach ( array( 'wp_options' => 'sandbox', Sync_Runner::working_table_name( 'shadow', $job, 'wp_options' ) => 'live' ) as $table => $side ) {
		$db->query( "CREATE TABLE `{$table}` (option_id INTEGER PRIMARY KEY, option_name TEXT NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL)" );
		$db->query( $db->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES ('blogname', %s, 'yes')", $table, $side ) );
	}
	foreach ( array( 'wp_posts' => 'sandbox post', Sync_Runner::working_table_name( 'shadow', $job, 'wp_posts' ) => 'live post' ) as $table => $title ) {
		$db->query( "CREATE TABLE `{$table}` (ID INTEGER PRIMARY KEY, post_title TEXT NOT NULL)" );
		$db->query( $db->prepare( 'INSERT INTO %i (post_title) VALUES (%s)', $table, $title ) );
	}
}

/**
 * @param SS_Test_Swap_Wpdb $db    Database.
 * @param string            $table Options table.
 * @param string            $name  Option.
 * @return mixed Unserialized value, or null without a row.
 */
function ss_swap_option_row( $db, $table, $name ) {
	$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name ) );
	return null === $raw ? null : maybe_unserialize( $raw );
}

/**
 * @param SS_Test_Swap_Wpdb $db    Database.
 * @param string            $table Table.
 * @return bool
 */
function ss_swap_table_exists( $db, $table ) {
	return null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
}

/**
 * A job whose next step activates the database: what process_slice()
 * has saved when step_swap() starts.
 *
 * @return array
 */
function ss_swap_job() {
	$job                    = Job::create(
		array(
			'db'                 => true,
			'dirs'               => array(),
			'schema_only_tables' => array(),
			'excluded_tables'    => array(),
			'safety'             => array(),
			'connections'        => array(),
		),
		0,
		true
	);
	$job['manifest']        = array(
		'site'   => array( 'prefix' => 'wp_' ),
		'tables' => array(
			array(
				'name'     => 'wp_options',
				'checksum' => 'live-options',
			),
			array(
				'name'     => 'wp_posts',
				'checksum' => 'live-posts',
			),
		),
	);
	$job['imported']        = array( 'wp_options', 'wp_posts' );
	$job['prepared_tables'] = array( 'wp_options', 'wp_posts' );
	$job['steps']           = array( Job::make_step( 'activate', 'Activate database' ) );
	$job['steps'][0]['status'] = 'running';
	Job::save( $job );
	return $job;
}

/** @return string Guard file path. */
function ss_swap_guard_path() {
	return WP_CONTENT_DIR . '/.sandbox-sync-activation-guard.php';
}

/**
 * @param string $job_id Job id.
 * @return bool Whether the traffic guard is up and owned by the job.
 */
function ss_swap_guard_owned_by( $job_id ) {
	$raw = is_file( ss_swap_guard_path() ) ? (string) file_get_contents( ss_swap_guard_path() ) : '';
	return false !== strpos( $raw, hash( 'sha256', (string) $job_id ) );
}

$swap_step     = new ReflectionMethod( Sync_Runner::class, 'step_swap' );
$swap_rollback = new ReflectionMethod( Sync_Runner::class, 'rollback_database' );
if ( PHP_VERSION_ID < 80100 ) {
	$swap_step->setAccessible( true );
	$swap_rollback->setAccessible( true );
}
$swap_previous_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;

ss_test_section( 'Swap recovery: a worker that dies right after the rename' );
ss_test_reset_options();
@unlink( ss_swap_guard_path() );

$swap_db         = new SS_Test_Swap_Wpdb();
$GLOBALS['wpdb'] = $swap_db;
$swap_job        = ss_swap_job();
ss_swap_seed( $swap_db, $swap_job['id'] );
// The sandbox's options table holds the job as the worker last saved it.
$swap_db->query( $swap_db->prepare( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Job::OPT, serialize( $swap_job ) ) );
ss_assert_same( true, Job::acquire_slice_lock( $swap_job['id'] ), 'the first worker takes the lease' );

$swap_db->die_after_rename = true;
$swap_died                 = false;
try {
	$swap_step->invokeArgs( null, array( &$swap_job ) );
} catch ( SS_Test_Worker_Died $e ) {
	$swap_died = true;
}
ss_assert_same( true, $swap_died, 'the first worker dies right after the rename' );
ss_assert_same( 'live', ss_swap_option_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox now runs on live\'s options' );

// What the next worker reads: the options table the rename put in place.
$swap_found = ss_swap_option_row( $swap_db, 'wp_options', Job::OPT );
ss_assert( is_array( $swap_found ) && isset( $swap_found['db_swap']['state'] ) && 'activating' === $swap_found['db_swap']['state'], 'the swapped-in options table holds the job with its swap record' );
ss_assert( is_array( $swap_found ) && isset( $swap_found['db_swap']['mapping']['wp_options'], $swap_found['db_swap']['mapping']['wp_posts'] ), 'the record maps every swapped table' );
ss_assert_same( get_option( Job::SLICE_LOCK ), ss_swap_option_row( $swap_db, 'wp_options', Job::SLICE_LOCK ), 'the swapped-in options table holds the lease as the worker last wrote it' );

// The next worker: a new request that reads the job from the database.
$GLOBALS['ss_test_cache_flushes'] = 0;
update_option( Job::OPT, $swap_found );
$swap_next   = Job::get();
$swap_result = $swap_step->invokeArgs( null, array( &$swap_next ) );
ss_assert( is_array( $swap_result ) && false !== strpos( $swap_result['message'], 'already activated' ), 'the next worker finds the swap done and carries on instead of failing' );
ss_assert_same( 'active', isset( $swap_next['db_swap']['state'] ) ? $swap_next['db_swap']['state'] : null, 'the swap is recorded as active' );
ss_assert( $GLOBALS['ss_test_cache_flushes'] > 0, 'the next worker drops values cached from the previous tables' );
$swap_state = get_option( Sync_Runner::OPT_TABLE_STATE );
ss_assert( isset( $swap_state['wp_options']['source_checksum'] ) && 'live-options' === $swap_state['wp_options']['source_checksum'], 'the next worker records live\'s checksum of the options table' );
ss_assert( isset( $swap_state['wp_posts']['local_checksum'] ) && null !== $swap_state['wp_posts']['local_checksum'], 'and the local checksum of each swapped table' );

// The earlier tables are still within reach.
$swap_rolled = $swap_rollback->invokeArgs( null, array( &$swap_next ) );
ss_assert_same( 2, $swap_rolled, 'a later failure can still roll the swap back' );
ss_assert_same( 'sandbox', ss_swap_option_row( $swap_db, 'wp_options', 'blogname' ), 'and the sandbox\'s own options are back' );
Job::release_slice_lock();

ss_test_section( 'Swap recovery: the record stays put when the options table is not swapped' );
ss_test_reset_options();
$swap_db         = new SS_Test_Swap_Wpdb();
$GLOBALS['wpdb'] = $swap_db;
$swap_job        = ss_swap_job();
ss_swap_seed( $swap_db, $swap_job['id'] );
$swap_job['imported']        = array( 'wp_posts' );
$swap_job['prepared_tables'] = array( 'wp_posts' );
Job::save( $swap_job );
ss_assert_same( true, Job::acquire_slice_lock( $swap_job['id'] ), 'the worker takes the lease' );
$swap_db->die_after_rename = true;
try {
	$swap_step->invokeArgs( null, array( &$swap_job ) );
} catch ( SS_Test_Worker_Died $e ) {
	unset( $e );
}
ss_assert_same( null, ss_swap_option_row( $swap_db, Sync_Runner::working_table_name( 'shadow', $swap_job['id'], 'wp_options' ), Job::OPT ), 'no job row is written into an options shadow that is not swapped' );
$swap_next   = Job::get();
$swap_result = $swap_step->invokeArgs( null, array( &$swap_next ) );
ss_assert( is_array( $swap_result ) && 'active' === $swap_next['db_swap']['state'], 'the next worker reads the record where it was saved and carries on' );
Job::release_slice_lock();

ss_test_section( 'Swap recovery: a failure that cannot put the database back keeps the sandbox closed' );

/**
 * The layout the issue reports: the rename ran, the job read by the next
 * worker has no swap record, and the first sync on this sandbox had no
 * email or request block before it started.
 *
 * @return array{0: SS_Test_Swap_Wpdb, 1: array}
 */
function ss_swap_unrecorded() {
	ss_test_reset_options();
	@unlink( ss_swap_guard_path() );
	$db              = new SS_Test_Swap_Wpdb();
	$GLOBALS['wpdb'] = $db;
	$job             = ss_swap_job();
	ss_swap_seed( $db, $job['id'] );
	$renames = array();
	foreach ( array( 'wp_options', 'wp_posts' ) as $target ) {
		$shadow                  = Sync_Runner::working_table_name( 'shadow', $job['id'], $target );
		$backup                  = Sync_Runner::working_table_name( 'backup', $job['id'], $target );
		$job['working_tables'][] = $shadow;
		$job['working_tables'][] = $backup;
		$renames[]               = "`{$target}` TO `{$backup}`, `{$shadow}` TO `{$target}`";
	}
	$db->query( 'RENAME TABLE ' . implode( ', ', $renames ) );
	$job['runtime_guard_previous'] = array(
		'email' => false,
		'http'  => false,
	);
	$job['heartbeat']              = time() - Job::CHUNK_LOCK_TTL - 5;
	Job::save( $job );
	update_option( Safety::OPT_BLOCK_EMAIL, 1 );
	update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example' ) );
	return array( $db, $job );
}

list( $swap_db, $swap_job ) = ss_swap_unrecorded();
$swap_backups               = array(
	Sync_Runner::working_table_name( 'backup', $swap_job['id'], 'wp_options' ),
	Sync_Runner::working_table_name( 'backup', $swap_job['id'], 'wp_posts' ),
);
$swap_unrecorded            = $swap_rollback->invokeArgs( null, array( &$swap_job ) );
ss_assert( is_wp_error( $swap_unrecorded ) && 'swap_unrecorded' === $swap_unrecorded->get_error_code(), 'backup tables without a swap record are not taken for a database that needs no rollback' );
ss_assert( is_wp_error( $swap_unrecorded ) && false !== strpos( $swap_unrecorded->get_error_message(), 'ssxbak_' . $swap_job['id'] . '_* (2 tables)' ), 'the error names the tables that hold the earlier data' );

// The background worker: the activate step fails as in the issue.
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the job fails' );
ss_assert( false !== strpos( $swap_after['error'], 'is missing' ), 'the error keeps the step\'s own message' );
ss_assert( false !== strpos( $swap_after['error'], 'live\'s data without the safety rules' ), 'and says what state the sandbox is in' );
ss_assert_same( 'database_left_swapped', $swap_after['error_info']['code'], 'the error code names the state' );
ss_assert( false !== strpos( $swap_after['error_info']['remediation'], 'Run a new sync' ), 'the next step offered is a new sync or the documented recovery' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ), 'the traffic guard stays up' );
ss_assert_same( 1, get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block stays' );
ss_assert_same( array( 'https://live.example' ), get_option( Safety::OPT_BLOCK_HTTP ), 'the request block stays' );
ss_assert_same( true, ss_swap_table_exists( $swap_db, $swap_backups[0] ) && ss_swap_table_exists( $swap_db, $swap_backups[1] ), 'the earlier tables are kept' );
ss_assert_same( true, ! empty( $swap_after['kept_closed'] ), 'the job records that it left the sandbox closed' );

// Cleanup refuses to discard them as well.
$swap_cleanup = Sync_Runner::cleanup();
ss_assert( is_wp_error( $swap_cleanup ), 'cleanup refuses a job with backup tables and no swap record' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ) && ss_swap_table_exists( $swap_db, $swap_backups[0] ), 'and leaves the guard and the tables as they are' );

// The documented recovery: the statement from the job log, then cleanup.
$swap_restore = '';
foreach ( $swap_after['log'] as $swap_line ) {
	if ( 0 === strpos( $swap_line[1], 'To put the earlier tables back' ) ) {
		$swap_restore = substr( $swap_line[1], (int) strpos( $swap_line[1], 'RENAME TABLE' ) );
	}
}
ss_assert( 0 === strpos( $swap_restore, 'RENAME TABLE ' ), 'the job log holds the statement that puts the earlier tables back' );
if ( '' !== $swap_restore ) {
	$swap_db->query( $swap_restore );
}
ss_assert_same( 'sandbox', ss_swap_option_row( $swap_db, 'wp_options', 'blogname' ), 'running it puts the sandbox\'s own options back' );
ss_assert_same( 'sandbox post', $swap_db->get_var( 'SELECT post_title FROM wp_posts' ), 'and its own posts' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'cleanup then accepts the job' );
ss_assert_same( false, ss_swap_table_exists( $swap_db, Sync_Runner::working_table_name( 'shadow', $swap_job['id'], 'wp_options' ) ), 'and drops live\'s copy' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'and lifts the traffic guard' );

ss_test_section( 'Swap recovery: cancelling with no swap record keeps the sandbox closed' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Job::request_cancel( $swap_job['id'] );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the cancelled job is reported as failed' );
ss_assert_same( 'database_left_swapped', $swap_after['error_info']['code'], 'with the state of the sandbox' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ), 'the traffic guard stays up' );
ss_assert_same( 1, get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block stays' );
ss_assert_same( true, ss_swap_table_exists( $swap_db, Sync_Runner::working_table_name( 'backup', $swap_job['id'], 'wp_options' ) ), 'the earlier tables are kept' );

ss_test_section( 'Swap recovery: starting over an abandoned job' );

/** Pairs the in-memory site with a made-up live site. */
function ss_swap_connect() {
	Auth::save_connection( 'https://live.example', 'test-token' );
	Auth::set_sandbox_flag( true );
}

// With the record, the abandoned job's swap is rolled back.
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
ss_swap_connect();
$swap_job['db_swap']   = array(
	'state'   => 'activating',
	'mapping' => array(),
);
foreach ( array( 'wp_options', 'wp_posts' ) as $swap_target ) {
	$swap_job['db_swap']['mapping'][ $swap_target ] = array(
		'shadow'     => Sync_Runner::working_table_name( 'shadow', $swap_job['id'], $swap_target ),
		'target'     => $swap_target,
		'backup'     => Sync_Runner::working_table_name( 'backup', $swap_job['id'], $swap_target ),
		'had_target' => true,
	);
}
$swap_job['heartbeat'] = time() - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $swap_job );
Safety::begin_activation_guard( $swap_job['id'] );
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_new ) && $swap_new['id'] !== $swap_job['id'], 'a new sync starts over an abandoned job that holds its swap record' );
ss_assert_same( 'sandbox', ss_swap_option_row( $swap_db, 'wp_options', 'blogname' ), 'the abandoned job\'s swap is rolled back first' );
ss_assert_same( false, ss_swap_table_exists( $swap_db, Sync_Runner::working_table_name( 'backup', $swap_job['id'], 'wp_options' ) ), 'and its working tables are gone' );
ss_assert_same( false, ss_swap_guard_owned_by( $swap_job['id'] ), 'its traffic guard is lifted' );
ss_assert( empty( $swap_new['inherited_closed'] ), 'the new sync starts from a sandbox in its earlier state' );

// Without the record, the abandoned job leaves the sandbox closed.
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
ss_swap_connect();
$swap_job['status']    = Job::S_RUNNING;
$swap_job['heartbeat'] = time() - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $swap_job );
Safety::begin_activation_guard( $swap_job['id'] );
$swap_refused = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_wp_error( $swap_refused ) && 'database_left_swapped' === $swap_refused->get_error_code(), 'the first start reports the state the abandoned job left' );
ss_assert( is_wp_error( $swap_refused ) && false !== strpos( $swap_refused->get_error_message(), 'live\'s data without the safety rules' ), 'in words' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_job['id'] ), 'the traffic guard stays up' );
ss_assert_same( true, ss_swap_table_exists( $swap_db, Sync_Runner::working_table_name( 'backup', $swap_job['id'], 'wp_options' ) ), 'the earlier tables are kept' );
ss_assert_same( Job::S_FAILED, Job::get()['status'], 'the abandoned job is recorded as failed' );

// The next sync is what puts the sandbox right: it takes the guard over.
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_new ) && $swap_new['id'] !== $swap_job['id'], 'the next start creates a new sync' );
ss_assert_same( $swap_job['id'], is_array( $swap_new ) && isset( $swap_new['inherited_closed'] ) ? $swap_new['inherited_closed'] : null, 'which knows the sandbox was left closed' );
ss_assert_same( true, is_array( $swap_new ) && ss_swap_guard_owned_by( $swap_new['id'] ), 'and holds the traffic guard from the start' );
ss_assert_same( true, is_array( $swap_new ) && ! empty( $swap_new['activation_guard_active'] ), 'renewing it at every checkpoint until it completes' );

// A sync that inherited the closed sandbox and fails keeps it closed too.
$swap_new            = is_array( $swap_new ) ? $swap_new : Job::get();
$swap_new['steps']           = array( Job::make_step( 'bad', 'Unknown step' ) );
$swap_new['current']         = 0;
$swap_new['steps'][0]['status'] = 'pending';
Job::save( $swap_new );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the inheriting sync fails' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ), 'the traffic guard stays up' );
ss_assert_same( 1, get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block stays' );
ss_assert_same( 'database_left_swapped', $swap_after['error_info']['code'], 'and the error says what state the sandbox is in' );

@unlink( ss_swap_guard_path() );
ss_test_reset_options();
if ( null === $swap_previous_wpdb ) {
	unset( $GLOBALS['wpdb'] );
} else {
	$GLOBALS['wpdb'] = $swap_previous_wpdb;
}
