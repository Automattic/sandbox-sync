<?php
/**
 * A worker that dies right after the table swap, and a sandbox a failed
 * sync left closed.
 *
 * Options live in the SQLite table called wp_options, read through a model
 * of WordPress's option cache: the rename moves the job, lease and cancel
 * rows with the table, as on a real site, and the next worker finds the
 * record the way the plugin does. A worker "dies" when the database throws
 * right after the rename; after that the process reaches nothing.
 */

use SandboxSync\Auth;
use SandboxSync\Connections;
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
	/** Empties the option cache of the database-backed store. */
	function wp_cache_flush() {
		++$GLOBALS['ss_test_cache_flushes'];
		if ( isset( $GLOBALS['ss_test_option_store'] ) ) {
			$GLOBALS['ss_test_option_store']->flush();
		}
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/** Drops one option from the cache of the database-backed store. */
	function wp_cache_delete( $key, $group = '' ) {
		if ( isset( $GLOBALS['ss_test_option_store'] ) && 'options' === $group ) {
			$GLOBALS['ss_test_option_store']->forget( $key );
		}
		return true;
	}
}

/** The worker process ends here, as a request timeout or an OOM kill would end it. */
final class SS_Test_Worker_Died extends Exception {
}

/**
 * $wpdb over SQLite, for the statements the swap, its rollback, the failure
 * handling and the restore send.
 */
final class SS_Test_Swap_Wpdb {
	/** @var string */
	public $prefix = 'wp_';

	/** @var string */
	public $options = 'wp_options';

	/** @var string */
	public $users = 'wp_users';

	/** @var string */
	public $usermeta = 'wp_usermeta';

	/** @var string */
	public $last_error = '';

	/** @var int */
	public $insert_id = 0;

	/** @var bool Throw right after the next RENAME TABLE has run. */
	public $die_after_rename = false;

	/** @var bool Run the next RENAME TABLE, then report it as failed (connection lost after the server applied it). */
	public $rename_applied_but_reports_failure = false;

	/** @var int|null RENAME TABLE statements let through before the database refuses the rest (a lock timeout). */
	public $refuse_renames_after = null;

	/** @var int RENAME TABLE statements received. */
	public $renames = 0;

	/** @var bool The process is gone: nothing it sends reaches the database. */
	public $dead = false;

	/** @var callable|null function( string $sql ): void, before each statement. */
	public $before_query = null;

	/** @var string[] Statements received. */
	public $log = array();

	/** @var PDO */
	public $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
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
		if ( 'SHOW TABLES' === $sql ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table'";
		}
		return $sql;
	}

	/** @param string $sql Statement about to run. */
	private function before( $sql ) {
		$this->log[] = $sql;
		if ( is_callable( $this->before_query ) ) {
			call_user_func( $this->before_query, $sql );
		}
	}

	/**
	 * @param string $sql Statement.
	 * @return array[]|null Rows as associative arrays.
	 */
	private function rows( $sql ) {
		if ( $this->dead ) {
			return null;
		}
		$this->before( $sql );
		if ( preg_match( '/^CHECKSUM TABLE `([^`]+)`$/', $sql, $m ) ) {
			$statement = $this->pdo->query( 'SELECT * FROM `' . $m[1] . '`' );
			return false === $statement ? null : array(
				array(
					'Table'    => $m[1],
					'Checksum' => (string) crc32( serialize( $statement->fetchAll( PDO::FETCH_ASSOC ) ) ),
				),
			);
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
	 * @param string $sql Statement.
	 * @return array First column of every row.
	 */
	public function get_col( $sql ) {
		$col = array();
		foreach ( (array) $this->rows( $sql ) as $row ) {
			$col[] = array_values( $row )[0];
		}
		return $col;
	}

	/**
	 * @param string $table Table.
	 * @param array  $row   Column => value.
	 * @return int|false
	 */
	public function insert( $table, $row ) {
		$columns         = '`' . implode( '`, `', array_keys( $row ) ) . '`';
		$values          = implode( ', ', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $row ) ) ) );
		$done            = $this->query( "INSERT INTO `{$table}` ({$columns}) VALUES ({$values})" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $done;
	}

	/**
	 * @param string $sql Statement.
	 * @return int|false Affected rows, or false when the database refuses it.
	 */
	public function query( $sql ) {
		if ( $this->dead ) {
			return false;
		}
		$this->before( $sql );
		if ( 0 === strpos( $sql, 'RENAME TABLE ' ) ) {
			++$this->renames;
			if ( null !== $this->refuse_renames_after && $this->renames > $this->refuse_renames_after ) {
				$this->last_error = 'Lock wait timeout exceeded; try restarting transaction';
				return false;
			}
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
				$this->dead             = true;
				throw new SS_Test_Worker_Died( 'Worker died right after the rename.' );
			}
			if ( $this->rename_applied_but_reports_failure ) {
				$this->rename_applied_but_reports_failure = false;
				$this->last_error                         = 'MySQL server has gone away';
				return false;
			}
			return 0;
		}
		if ( preg_match( '/^DROP TABLE (`[^`]+`(?:, `[^`]+`)+)$/', $sql, $m ) ) {
			foreach ( explode( ', ', $m[1] ) as $name ) {
				$this->pdo->exec( 'DROP TABLE ' . $name );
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
 * Options in whatever table is called wp_options, with WordPress's option
 * cache: a value or an absence, once read, is what this process keeps
 * seeing until the cache is flushed or the option is written here. A
 * persistent object cache keeps that across requests; otherwise each new
 * request starts empty.
 */
final class SS_Test_Option_Store {
	/** @var SS_Test_Swap_Wpdb */
	private $db;

	/** @var array<string, string> Raw values read or written. */
	private $cache = array();

	/** @var array<string, bool> Options read as absent. */
	private $missing = array();

	/** @param SS_Test_Swap_Wpdb $db Database. */
	public function __construct( $db ) {
		$this->db = $db;
	}

	/**
	 * @param string $name    Option.
	 * @param mixed  $default Value when absent.
	 * @return mixed
	 */
	public function get( $name, $default = false ) {
		if ( $this->db->dead || isset( $this->missing[ $name ] ) ) {
			return $default;
		}
		if ( ! array_key_exists( $name, $this->cache ) ) {
			$statement = $this->db->pdo->query( 'SELECT option_value FROM wp_options WHERE option_name = ' . $this->db->pdo->quote( $name ) );
			$raw       = false === $statement ? false : $statement->fetchColumn();
			if ( false === $raw ) {
				$this->missing[ $name ] = true;
				return $default;
			}
			$this->cache[ $name ] = (string) $raw;
		}
		return maybe_unserialize( $this->cache[ $name ] );
	}

	/**
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function add( $name, $value ) {
		if ( $this->db->dead || false !== $this->get( $name ) ) {
			return false;
		}
		$raw = (string) maybe_serialize( $value );
		if ( false === $this->db->pdo->exec( 'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (' . $this->db->pdo->quote( $name ) . ', ' . $this->db->pdo->quote( $raw ) . ", 'off')" ) ) {
			return false;
		}
		$this->cache[ $name ] = $raw;
		unset( $this->missing[ $name ] );
		return true;
	}

	/**
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function update( $name, $value ) {
		if ( $this->db->dead ) {
			return false;
		}
		$old = $this->get( $name );
		if ( false === $old ) {
			return $this->add( $name, $value );
		}
		$raw = (string) maybe_serialize( $value );
		if ( maybe_serialize( $old ) === $raw ) {
			return false;
		}
		$this->db->pdo->exec( 'UPDATE wp_options SET option_value = ' . $this->db->pdo->quote( $raw ) . ' WHERE option_name = ' . $this->db->pdo->quote( $name ) );
		$this->cache[ $name ] = $raw;
		return true;
	}

	/**
	 * @param string $name Option.
	 * @return bool
	 */
	public function delete( $name ) {
		if ( $this->db->dead ) {
			return false;
		}
		$deleted = $this->db->pdo->exec( 'DELETE FROM wp_options WHERE option_name = ' . $this->db->pdo->quote( $name ) );
		unset( $this->cache[ $name ] );
		$this->missing[ $name ] = true;
		return $deleted > 0;
	}

	/** @param string $name Option to read again from the table. */
	public function forget( $name ) {
		unset( $this->cache[ $name ], $this->missing[ $name ] );
	}

	/** Empties the cache. */
	public function flush() {
		$this->cache   = array();
		$this->missing = array();
	}
}

/**
 * A sandbox with the shadows of one job imported: options and posts, each
 * with a sandbox value and live's value.
 *
 * @return SS_Test_Swap_Wpdb
 */
function ss_swap_site() {
	ss_test_reset_options();
	$db                                = new SS_Test_Swap_Wpdb();
	$GLOBALS['wpdb']                   = $db;
	$GLOBALS['ss_test_option_store']   = new SS_Test_Option_Store( $db );
	$GLOBALS['ss_test_clock_offset']   = 0;
	$GLOBALS['ss_test_cache_flushes']  = 0;
	$db->query( 'CREATE TABLE `wp_options` (option_id INTEGER PRIMARY KEY, option_name TEXT NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL)' );
	$db->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('blogname', 'sandbox', 'yes')" );
	$db->query( 'CREATE TABLE `wp_posts` (ID INTEGER PRIMARY KEY, post_title TEXT NOT NULL)' );
	$db->query( "INSERT INTO wp_posts (post_title) VALUES ('sandbox post')" );
	@unlink( ss_swap_guard_path() );
	ss_swap_new_request();
	return $db;
}

/**
 * Live's shadows for a job.
 *
 * @param SS_Test_Swap_Wpdb $db     Database.
 * @param string            $job_id Job id.
 */
function ss_swap_seed_shadows( $db, $job_id ) {
	$options = Sync_Runner::working_table_name( 'shadow', $job_id, 'wp_options' );
	$posts   = Sync_Runner::working_table_name( 'shadow', $job_id, 'wp_posts' );
	$db->query( "CREATE TABLE `{$options}` (option_id INTEGER PRIMARY KEY, option_name TEXT NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL)" );
	$db->query( "INSERT INTO `{$options}` (option_name, option_value, autoload) VALUES ('blogname', 'live', 'yes')" );
	$db->query( "CREATE TABLE `{$posts}` (ID INTEGER PRIMARY KEY, post_title TEXT NOT NULL)" );
	$db->query( "INSERT INTO `{$posts}` (post_title) VALUES ('live post')" );
}

/**
 * A running job whose steps start with activating the database, as
 * process_slice() finds it after search-replace, with its shadows imported.
 *
 * @param SS_Test_Swap_Wpdb $db    Database.
 * @param string[]          $steps Step types.
 * @return array
 */
function ss_swap_job( $db, $steps = array( 'activate' ) ) {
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
		false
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
	$job['steps']           = array();
	foreach ( $steps as $type ) {
		$job['steps'][] = Job::make_step( $type, 'Step ' . $type );
	}
	$job['runtime_guard_previous'] = Safety::engage_runtime_guard( 'https://live.example' );
	Job::save( $job );
	ss_swap_seed_shadows( $db, $job['id'] );
	return $job;
}

/**
 * A new PHP process: no lease held, the database reachable again, and an
 * empty option cache unless the object cache is persistent.
 *
 * @param bool $persistent_cache Whether the object cache survives requests.
 */
function ss_swap_new_request( $persistent_cache = false ) {
	if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof SS_Test_Swap_Wpdb ) {
		$GLOBALS['wpdb']->dead         = false;
		$GLOBALS['wpdb']->before_query = null;
	}
	if ( ! $persistent_cache && isset( $GLOBALS['ss_test_option_store'] ) ) {
		$GLOBALS['ss_test_option_store']->flush();
	}
	$held = new ReflectionProperty( Job::class, 'held_lock' );
	if ( PHP_VERSION_ID < 80100 ) {
		$held->setAccessible( true );
	}
	$held->setValue( null, null );
}

/**
 * Runs one worker slice; a worker the database kills returns 'died'.
 *
 * @param int $budget Seconds.
 * @return array|string|null
 */
function ss_swap_slice( $budget = 5 ) {
	try {
		return Sync_Runner::process_slice( $budget );
	} catch ( SS_Test_Worker_Died $e ) {
		return 'died';
	}
}

/**
 * @param SS_Test_Swap_Wpdb $db    Database.
 * @param string            $table Options table.
 * @param string            $name  Option.
 * @return mixed Unserialized value, or null without a row.
 */
function ss_swap_row( $db, $table, $name ) {
	$statement = $db->pdo->query( 'SELECT option_value FROM `' . $table . '` WHERE option_name = ' . $db->pdo->quote( $name ) );
	$raw       = false === $statement ? false : $statement->fetchColumn();
	return false === $raw ? null : maybe_unserialize( $raw );
}

/**
 * @param SS_Test_Swap_Wpdb $db Database.
 * @return string Title of the post in wp_posts.
 */
function ss_swap_post( $db ) {
	return (string) $db->pdo->query( 'SELECT post_title FROM wp_posts' )->fetchColumn();
}

/**
 * @param SS_Test_Swap_Wpdb $db Database.
 * @return string[] Working tables left.
 */
function ss_swap_working_tables( $db ) {
	return $db->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'ssx%' ORDER BY name" )->fetchAll( PDO::FETCH_COLUMN );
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

/** @return bool Whether the guard tells visitors the sandbox is closed. */
function ss_swap_guard_says_closed() {
	$raw = is_file( ss_swap_guard_path() ) ? (string) file_get_contents( ss_swap_guard_path() ) : '';
	return false !== strpos( $raw, '"closed":true' );
}

/** Pairs the site with a made-up live site. */
function ss_swap_connect() {
	Auth::save_connection( 'https://live.example', 'test-token' );
	Auth::set_sandbox_flag( true );
}

/**
 * @param array  $job  Job.
 * @param string $text Text a log line starts with or contains.
 * @return bool
 */
function ss_swap_logged( $job, $text ) {
	foreach ( (array) $job['log'] as $line ) {
		if ( false !== strpos( $line[1], $text ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The layout the issue reports, as an earlier release leaves it: the
 * worker saved the swap record into the sandbox's options table, the
 * rename moved that table aside and brought in live's copy, which holds
 * the job without the record, and the worker died. The first sync on this
 * sandbox: no email or request block before it started.
 *
 * @return array{0: SS_Test_Swap_Wpdb, 1: array}
 */
function ss_swap_unrecorded() {
	$db  = ss_swap_site();
	$job = ss_swap_job( $db, array( 'activate' ) );
	$job['runtime_guard_previous'] = array(
		'email' => false,
		'http'  => false,
	);
	$job['steps'][0]['status']     = 'running';
	$renames                       = array();
	foreach ( array( 'wp_options', 'wp_posts' ) as $target ) {
		$shadow                  = Sync_Runner::working_table_name( 'shadow', $job['id'], $target );
		$backup                  = Sync_Runner::working_table_name( 'backup', $job['id'], $target );
		$job['working_tables'][] = $shadow;
		$job['working_tables'][] = $backup;
		$renames[]               = "`{$target}` TO `{$backup}`, `{$shadow}` TO `{$target}`";
	}
	$shadow_options = Sync_Runner::working_table_name( 'shadow', $job['id'], 'wp_options' );
	// What preserve_sandbox_identity() copied: the job before its record,
	// and the email and request blocks.
	foreach ( array( Job::OPT => $job, Safety::OPT_BLOCK_EMAIL => 1, Safety::OPT_BLOCK_HTTP => array( 'https://live.example' ) ) as $name => $value ) {
		$db->pdo->exec( "INSERT INTO `{$shadow_options}` (option_name, option_value, autoload) VALUES (" . $db->pdo->quote( $name ) . ', ' . $db->pdo->quote( (string) maybe_serialize( $value ) ) . ", 'off')" );
	}
	$job['db_swap'] = array(
		'state'   => 'activating',
		'mapping' => array(),
	);
	foreach ( array( 'wp_options', 'wp_posts' ) as $target ) {
		$job['db_swap']['mapping'][ $target ] = array(
			'shadow'     => Sync_Runner::working_table_name( 'shadow', $job['id'], $target ),
			'target'     => $target,
			'backup'     => Sync_Runner::working_table_name( 'backup', $job['id'], $target ),
			'had_target' => true,
		);
	}
	Job::save( $job );
	$db->query( 'RENAME TABLE ' . implode( ', ', $renames ) );
	$GLOBALS['ss_test_clock_offset'] += Job::CHUNK_LOCK_TTL + 5;
	ss_swap_new_request();
	return array( $db, Job::get() );
}

/**
 * A reset on a sandbox that was left closed with plugins/ still as the reset
 * laid it out. Its worker swapped the database, activated plugins/ (the links
 * applied, the content swapped) and stopped. The start that took the job over
 * could not put the database back, so it put no directory back either.
 * Uses the fixtures of test-reset-layout.php: a sandbox whose plugins/ differs
 * from live's by an entry for every rule.
 *
 * @param string $root Directory to build the sandbox in.
 * @return array{0: SS_Test_Swap_Wpdb, 1: array, 2: mixed} The database; what
 *               ss_layout_engine_plan() returned, with 'job' => the job as stored in the
 *               options table in place and 'earlier' => the job as stored in the options
 *               table the swap moved aside; and what the start that took the job over
 *               returned.
 */
function ss_swap_closed_reset( $root ) {
	$db = ss_swap_site();
	ss_swap_connect();
	$answer = ss_layout_live_answer(
		array(
			array( '2024', ss_layout_text( '2024', 'latest' ) ),
			array( 'folder-here', ss_layout_text( 'folder-here', 'alpha' ) ),
			array( 'newcomer', ss_layout_text( 'newcomer', 'alpha' ) ),
			array( 're-pointed', ss_layout_text( 're-pointed', 'alpha' ) ),
			array( 'with-backup', ss_layout_text( 'with-backup', 'latest' ) ),
		),
		array( 'akismet', 'to-folder' )
	);
	$ops    = array(
		ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
		ss_layout_op( 'folder-here', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ) ),
		ss_layout_op( 'newcomer', 'create_link', array( 'none', '' ), array( 'link', ss_layout_text( 'newcomer', 'alpha' ) ) ),
		ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
		ss_layout_op( 'to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'to-folder', 'latest' ) ), array( 'dir', '' ) ),
		ss_layout_op( 'with-backup', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'with-backup', 'latest' ) ) ),
		ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'with-backup', 'alpha' ) ), array( 'none', '' ), 'with-backup' ),
	);
	$asked  = 0;
	ss_layout_engine_live( $answer, $root . '/live', $asked );
	// The plan helper ends without a stand-in for the options table: the
	// database-backed one is put back for the rest of the job.
	$store                           = $GLOBALS['ss_test_option_store'];
	$run                             = ss_layout_engine_plan( $root, $answer, array( 'ops' => $ops ) );
	$GLOBALS['ss_test_option_store'] = $store;
	$job                             = $run['job'];

	// The database of the job, imported and ready to swap (ss_swap_job()).
	$job['manifest']               = array(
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
	$job['imported']               = array( 'wp_options', 'wp_posts' );
	$job['prepared_tables']        = array( 'wp_options', 'wp_posts' );
	$job['steps']                  = array(
		Job::make_step( 'activate', 'Activate database' ),
		Job::make_step( 'dir_activate', 'Activate files: plugins/', array( 'dir' => 'plugins' ) ),
		Job::make_step( 'finalize', 'Finalize' ),
	);
	$job['current']                = 0;
	$job['runtime_guard_previous'] = Safety::engage_runtime_guard( 'https://live.example' );
	Job::save( $job );
	Job::release_slice_lock();
	ss_swap_seed_shadows( $db, $job['id'] );

	// One step per slice: the swap, then plugins/. The worker stops there.
	Sync_Runner::process_slice( 0 );
	$GLOBALS['ss_test_clock_offset'] += 5;
	ss_swap_new_request();
	Sync_Runner::process_slice( 0 );

	// The next start takes the job over, and the database refuses the rename back.
	$GLOBALS['ss_test_clock_offset'] += Sync_Runner::STALE_JOB_SECONDS + 5;
	ss_swap_new_request();
	$db->refuse_renames_after = $db->renames;
	$taken_over               = Sync_Runner::start_job(
		array(
			'db'              => true,
			'skip_disk_check' => true,
		),
		false,
		0
	);
	$db->refuse_renames_after = null;
	ss_swap_new_request();
	$run['job']     = Job::get();
	$run['earlier'] = ss_swap_row( $db, Sync_Runner::working_table_name( 'backup', $job['id'], 'wp_options' ), Job::OPT );
	return array( $db, $run, $taken_over );
}

$swap_step     = new ReflectionMethod( Sync_Runner::class, 'step_swap' );
$swap_rollback = new ReflectionMethod( Sync_Runner::class, 'rollback_database' );
if ( PHP_VERSION_ID < 80100 ) {
	$swap_step->setAccessible( true );
	$swap_rollback->setAccessible( true );
}
$swap_previous_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;

foreach ( array( false, true ) as $swap_persistent ) {
	$swap_cache = $swap_persistent ? ' (persistent object cache)' : '';
	ss_test_section( 'Swap recovery: a worker that dies right after the rename' . $swap_cache );

	$swap_db  = ss_swap_site();
	$swap_job = ss_swap_job( $swap_db, array( 'activate' ) );
	$swap_db->die_after_rename = true;
	ss_assert_same( 'died', ss_swap_slice(), 'the first worker dies right after the rename' . $swap_cache );
	ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox now runs on live\'s options' . $swap_cache );
	$swap_found = ss_swap_row( $swap_db, 'wp_options', Job::OPT );
	ss_assert( is_array( $swap_found ) && 'activating' === $swap_found['db_swap']['state'] && isset( $swap_found['db_swap']['mapping']['wp_options'], $swap_found['db_swap']['mapping']['wp_posts'] ), 'the swapped-in options table holds the job with its swap record' . $swap_cache );
	$swap_lease = ss_swap_row( $swap_db, 'wp_options', Job::SLICE_LOCK );
	ss_assert( is_array( $swap_lease ) && $swap_job['id'] === $swap_lease['job_id'], 'and the dead worker\'s lease' . $swap_cache );

	// A tick right away: the lease still belongs to the dead worker.
	ss_swap_new_request( $swap_persistent );
	ss_swap_slice();
	ss_assert_same( 'running', ss_swap_row( $swap_db, 'wp_options', Job::OPT )['steps'][0]['status'], 'a tick right after the death waits for the lease' . $swap_cache );

	// About two minutes later.
	$GLOBALS['ss_test_clock_offset'] += Job::CHUNK_LOCK_TTL + 5;
	ss_swap_new_request( $swap_persistent );
	$GLOBALS['ss_test_cache_flushes'] = 0;
	$swap_db->log                     = array();
	$swap_after                       = ss_swap_slice();
	ss_assert_same( Job::S_DONE, is_array( $swap_after ) ? $swap_after['status'] : $swap_after, 'the next worker takes the lease and carries the sync on' . $swap_cache );
	ss_assert( is_array( $swap_after ) && false !== strpos( $swap_after['steps'][0]['message'], 'already activated' ), 'it finds the swap done instead of looking for the shadows' . $swap_cache );
	ss_assert_same( 'active', is_array( $swap_after ) ? $swap_after['db_swap']['state'] : null, 'the swap is recorded as active' . $swap_cache );
	ss_assert( $GLOBALS['ss_test_cache_flushes'] > 0, 'it drops values cached from the previous tables' . $swap_cache );
	ss_assert_same( array(), preg_grep( '/^CHECKSUM TABLE/', $swap_db->log ), 'it does not repeat the checksum pass, which has no heartbeat' . $swap_cache );
	$swap_state = get_option( Sync_Runner::OPT_TABLE_STATE );
	ss_assert( ! isset( $swap_state['wp_options'] ) && ! isset( $swap_state['wp_posts'] ), 'the swapped tables have no recorded state, so the next sync compares them in full' . $swap_cache );
	ss_assert_same( null, Sync_Runner::left_swapped(), 'the sandbox is not left closed' . $swap_cache );

	// The earlier tables are still within reach.
	$swap_rolled = $swap_rollback->invokeArgs( null, array( &$swap_after ) );
	ss_assert_same( 2, $swap_rolled, 'a later failure can still roll the swap back' . $swap_cache );
	ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'and the sandbox\'s own options are back' . $swap_cache );
}

ss_test_section( 'Swap recovery: the record stays put when the options table is not swapped' );
$swap_db                     = ss_swap_site();
$swap_job                    = ss_swap_job( $swap_db, array( 'activate' ) );
$swap_job['imported']        = array( 'wp_posts' );
$swap_job['prepared_tables'] = array( 'wp_posts' );
Job::save( $swap_job );
$swap_db->die_after_rename = true;
ss_assert_same( 'died', ss_swap_slice(), 'the worker dies right after the rename' );
ss_assert_same( null, ss_swap_row( $swap_db, Sync_Runner::working_table_name( 'shadow', $swap_job['id'], 'wp_options' ), Job::OPT ), 'no job row is written into an options shadow that is not swapped' );
$GLOBALS['ss_test_clock_offset'] += Job::CHUNK_LOCK_TTL + 5;
ss_swap_new_request();
$swap_after = ss_swap_slice();
ss_assert( is_array( $swap_after ) && Job::S_DONE === $swap_after['status'] && 'active' === $swap_after['db_swap']['state'], 'the next worker reads the record where it was saved and carries on' );

ss_test_section( 'Swap recovery: a cancel requested while the swapping worker runs' );
$swap_db  = ss_swap_site();
$swap_job = ss_swap_job( $swap_db, array( 'activate' ) );
// Another request cancels after this worker has read the cancel row (and
// found none), while it prepares the rename.
$swap_db->before_query = function ( $sql ) use ( $swap_db, $swap_job ) {
	if ( 0 === strpos( $sql, 'DROP TABLE IF EXISTS' ) && null === ss_swap_row( $swap_db, 'wp_options', Job::CANCEL_OPT ) ) {
		$swap_db->pdo->exec( 'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (' . $swap_db->pdo->quote( Job::CANCEL_OPT ) . ', ' . $swap_db->pdo->quote( $swap_job['id'] ) . ", 'off')" );
	}
};
$swap_after = ss_swap_slice();
ss_assert_same( Job::S_CANCELLED, is_array( $swap_after ) ? $swap_after['status'] : $swap_after, 'the cancel is honoured' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox keeps its own options' );
ss_assert_same( 'sandbox post', ss_swap_post( $swap_db ), 'and its own posts' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'the job\'s working tables are gone' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'no traffic guard is left' );

ss_test_section( 'Swap recovery: a rename reported as failed that the server applied' );
$swap_db                                     = ss_swap_site();
$swap_job                                    = ss_swap_job( $swap_db, array( 'activate' ) );
$swap_db->rename_applied_but_reports_failure = true;
$swap_after                                  = ss_swap_slice();
ss_assert_same( Job::S_FAILED, is_array( $swap_after ) ? $swap_after['status'] : $swap_after, 'the job fails' );
ss_assert_same( 'rename_applied', is_array( $swap_after ) ? $swap_after['error_info']['code'] : null, 'saying the swap was applied' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the swap is rolled back from its record' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'and the sandbox is not left closed' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'its traffic guard is lifted' );

ss_test_section( 'Swap recovery: another worker\'s rollback does not leave the job busy' );
$swap_db  = ss_swap_site();
$swap_job = ss_swap_job( $swap_db, array( 'activate', 'bad' ) );
ss_swap_connect();
Sync_Runner::process_slice( 0 );
ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'one worker swaps and ends its slice' );
// Another tick cancels and rolls back.
$GLOBALS['ss_test_clock_offset'] += 5;
ss_swap_new_request();
Job::request_cancel( $swap_job['id'] );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_CANCELLED, $swap_after['status'], 'another worker cancels and rolls back' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox is back on its own data' );
ss_swap_new_request();
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_new ), 'a new sync starts at once, without waiting out the swapping worker\'s lease row' );

ss_test_section( 'Swap recovery: a worker whose lease was taken does not put the database back' );
foreach ( array( 'a failure' => 'end_failed_job', 'a cancellation' => 'finalize_cancel' ) as $swap_what => $swap_ending ) {
	$swap_db  = ss_swap_site();
	$swap_job = ss_swap_job( $swap_db, array( 'activate', 'bad' ) );
	ss_swap_connect();
	Sync_Runner::process_slice( 0 );
	// The worker of the next step holds the lease, as far as its own process
	// knows. It stalled, and another worker has the lease by now: its row in
	// the table is that worker's.
	ss_swap_new_request();
	$swap_held = Job::get();
	Job::acquire_slice_lock( $swap_held['id'] );
	$swap_lock          = ss_swap_row( $swap_db, 'wp_options', Job::SLICE_LOCK );
	$swap_lock['owner'] = 'another-worker';
	++$swap_lock['fence'];
	$swap_db->pdo->exec( 'UPDATE wp_options SET option_value = ' . $swap_db->pdo->quote( (string) maybe_serialize( $swap_lock ) ) . ' WHERE option_name = ' . $swap_db->pdo->quote( Job::SLICE_LOCK ) );
	$swap_row = ss_swap_row( $swap_db, 'wp_options', Job::OPT );
	if ( 'end_failed_job' === $swap_ending ) {
		ss_assert_same( false, ss_layout_runner( $swap_ending )->invokeArgs( null, array( &$swap_held, 1, 'A step failed.', null ) ), "{$swap_what}: the worker is told that the job is no longer its own" );
	} else {
		ss_layout_runner( $swap_ending )->invokeArgs( null, array( &$swap_held ) );
	}
	ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), "{$swap_what}: no table is renamed back under the worker that holds the lease" );
	ss_assert( 'live post' === ss_swap_post( $swap_db ) && $swap_row === ss_swap_row( $swap_db, 'wp_options', Job::OPT ) && $swap_lock === ss_swap_row( $swap_db, 'wp_options', Job::SLICE_LOCK ), "{$swap_what}: the job row and the lease are as that worker has them" );
}

ss_test_section( 'Swap recovery: a sync that had finished is not taken for one left swapped' );
$swap_db  = ss_swap_site();
$swap_job = ss_swap_job( $swap_db, array( 'activate', 'finalize' ) );
Sync_Runner::process_slice( 0 );
// Finalize dropped the backups and the worker died before saving.
foreach ( $swap_job['prepared_tables'] as $swap_target ) {
	$swap_db->query( 'DROP TABLE `' . Sync_Runner::working_table_name( 'backup', $swap_job['id'], $swap_target ) . '`' );
}
update_option( Safety::OPT_BLOCK_EMAIL, 'set by the safety step' );
$GLOBALS['ss_test_clock_offset'] += 5;
ss_swap_new_request();
Job::request_cancel( $swap_job['id'] );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_DONE, $swap_after['status'], 'a cancel finds the sync finished and records it as done' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'the sandbox is not left closed' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'the traffic guard is lifted' );
ss_assert_same( 'set by the safety step', get_option( Safety::OPT_BLOCK_EMAIL ), 'the blocks the safety step set stay' );

ss_test_section( 'Swap recovery: a failure that cannot put the database back keeps the sandbox closed' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
ss_assert( is_array( $swap_job ) && empty( $swap_job['db_swap'] ), 'the next worker reads a job with no swap record' );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the job fails' );
ss_assert( false !== strpos( $swap_after['error'], 'is missing' ), 'the error keeps the step\'s own message' );
ss_assert( false !== strpos( $swap_after['error'], 'live\'s data without the safety rules' ), 'and says what state the sandbox is in' );
ss_assert( false !== strpos( $swap_after['error'], 'ssxbak_' . Sync_Runner::working_table_job_key( $swap_after['id'] ) . '_* (2 tables)' ), 'and which tables hold the earlier data' );
ss_assert_same( 'database_left_swapped', $swap_after['error_info']['code'], 'the error code names the state' );
ss_assert( false !== strpos( $swap_after['error_info']['remediation'], 'restore-earlier-tables' ), 'the next step offered is a sync with the database or the restore command' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ) && ss_swap_guard_says_closed(), 'the traffic guard stays up and tells visitors the sandbox is closed' );
ss_assert_same( '1', get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block stays' );
ss_assert_same( array( 'https://live.example' ), get_option( Safety::OPT_BLOCK_HTTP ), 'the request block stays' );
ss_assert_same( 2, count( preg_grep( '/^ssxbak_/', ss_swap_working_tables( $swap_db ) ) ), 'the earlier tables are kept' );
$swap_closed = Sync_Runner::left_swapped();
ss_assert( is_array( $swap_closed ) && $swap_after['id'] === $swap_closed['kept'][0]['job_id'] && isset( $swap_closed['kept'][0]['mapping']['wp_options'] ), 'the closed state records the kept tables outside the job row' );
ss_assert( ss_swap_logged( $swap_after, 'Earlier tables kept: ' . Sync_Runner::working_table_name( 'backup', $swap_after['id'], 'wp_options' ) ), 'the job log names them' );

$swap_cleanup = Sync_Runner::cleanup();
ss_assert( is_wp_error( $swap_cleanup ) && false !== strpos( $swap_cleanup->get_error_message(), 'restore-earlier-tables' ), 'cleanup refuses and says what to do instead' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ) && null !== Sync_Runner::left_swapped(), 'and leaves the guard and the closed state' );

ss_swap_connect();
$swap_refused = Sync_Runner::start_job( array( 'db' => false, 'dirs' => array( 'plugins' ) ), false, 0 );
ss_assert( is_wp_error( $swap_refused ) && 'closed_needs_database' === $swap_refused->get_error_code(), 'a files-only sync is refused while the sandbox is closed' );
$swap_refused = Sync_Runner::start_job( array( 'db' => true, 'excluded_tables' => array( 'options' ) ), false, 0 );
ss_assert( is_wp_error( $swap_refused ) && 'closed_needs_database' === $swap_refused->get_error_code(), 'so is a sync that leaves the options table out' );
ss_assert_same( Job::S_FAILED, Job::get()['status'], 'neither creates a job' );
Auth::set_sandbox_flag( true );
$swap_refused = Safety::allow_connection( 'jetpack' );
ss_assert( is_wp_error( $swap_refused ) && 'left_swapped' === $swap_refused->get_error_code(), 'no connection may be opened while the sandbox is closed' );

ss_test_section( 'Swap recovery: putting the earlier tables back' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Sync_Runner::process_slice( 5 );
$swap_failed_id = $swap_job['id'];
$swap_restored  = Sync_Runner::restore_earlier_tables();
ss_assert_same( 2, $swap_restored, 'the restore puts both tables back' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox has its own options again' );
ss_assert_same( 'sandbox post', ss_swap_post( $swap_db ), 'and its own posts' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'the copies of live\'s tables are dropped' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'the sandbox is no longer closed' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'the traffic guard is lifted' );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block is back to how it was before that sync' );
$swap_after = Job::get();
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the job row put back with the options, running before, is marked failed' );
ss_assert_same( 'rolled_back', $swap_after['db_swap']['state'], 'with its swap rolled back' );
ss_assert_same( 'earlier_tables_restored', $swap_after['error_info']['code'], 'and an error that says the earlier tables are back' );
$GLOBALS['ss_test_clock_offset'] += Job::CHUNK_LOCK_TTL + 5;
ss_swap_new_request();
ss_assert_same( Job::S_FAILED, Sync_Runner::process_slice( 5 )['status'], 'so no worker resumes it' );
$swap_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert_same( $swap_failed_id, is_array( $swap_history ) ? end( $swap_history )['job_id'] : null, 'the failed sync is in the history' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'cleanup accepts the job afterwards' );
ss_assert( is_wp_error( Sync_Runner::restore_earlier_tables() ), 'a second restore finds nothing to put back' );

ss_test_section( 'Swap recovery: a new sync over a closed sandbox' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Sync_Runner::process_slice( 5 );
ss_swap_connect();
$swap_new = Sync_Runner::start_job( array( 'db' => true, 'incremental' => true ), false, 0 );
ss_assert( is_array( $swap_new ) && $swap_new['id'] !== $swap_job['id'], 'a sync with the database starts' );
ss_assert_same( $swap_job['id'], is_array( $swap_new ) ? $swap_new['inherited_closed'] : null, 'it knows which sync left the sandbox closed' );
ss_assert_same( false, is_array( $swap_new ) ? $swap_new['options']['incremental'] : null, 'it imports every table in full' );
ss_assert_same( true, is_array( $swap_new ) && ss_swap_guard_owned_by( $swap_new['id'] ) && ss_swap_guard_says_closed(), 'it holds the traffic guard from the start' );
ss_assert_same( true, is_array( $swap_new ) && ! empty( $swap_new['activation_guard_active'] ), 'renewing it at every checkpoint until it completes' );
ss_assert( is_array( $swap_new ) && ss_swap_logged( $swap_new, 'Sync ' . $swap_job['id'] . ' left this sandbox closed' ), 'its log names the sync it took over from' );

// It fails before swapping: the sandbox stays closed.
$swap_new['steps']   = array( Job::make_step( 'bad', 'Unknown step' ) );
$swap_new['current'] = 0;
Job::save( $swap_new );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_FAILED, $swap_after['status'], 'the inheriting sync fails' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ), 'the traffic guard stays up' );
ss_assert_same( '1', get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block stays' );
ss_assert_same( 'database_left_swapped', $swap_after['error_info']['code'], 'the error says what state the sandbox is in' );

// Cleanup on it removes its own leftovers, not the closed state.
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'cleanup accepts the inheriting job' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_after['id'] ), 'and leaves the traffic guard up' );
ss_assert( null !== Sync_Runner::left_swapped(), 'and the closed state in place' );
ss_assert_same( 2, count( preg_grep( '/^ssxbak_/', ss_swap_working_tables( $swap_db ) ) ), 'with the earlier tables' );

// The next sync takes the guard over again, and its finalize resolves the state.
$swap_next = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_next ) && ss_swap_guard_owned_by( $swap_next['id'] ), 'the next sync takes the guard over after cleanup too' );
$swap_next['steps']   = array( Job::make_step( 'finalize', 'Finalize' ) );
$swap_next['current'] = 0;
Job::save( $swap_next );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_DONE, $swap_after['status'], 'a sync with the database that completes' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'ends the closed state' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'lifts the traffic guard' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'and drops the tables the failed sync kept' );

ss_test_section( 'Swap recovery: starting over an abandoned job' );
// With the record, the abandoned job's swap is rolled back.
$swap_db  = ss_swap_site();
$swap_job = ss_swap_job( $swap_db, array( 'activate' ) );
ss_swap_connect();
$swap_db->die_after_rename = true;
ss_assert_same( 'died', ss_swap_slice(), 'the worker dies right after the rename' );
$GLOBALS['ss_test_clock_offset'] += Sync_Runner::STALE_JOB_SECONDS + 5;
ss_swap_new_request();
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_new ) && $swap_new['id'] !== $swap_job['id'], 'a new sync starts over the abandoned job' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'after rolling its swap back from the record' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'and dropping its working tables' );
ss_assert_same( false, ss_swap_guard_owned_by( $swap_job['id'] ), 'its traffic guard is lifted' );
ss_assert( empty( $swap_new['inherited_closed'] ), 'the new sync starts from the sandbox\'s earlier state' );

// Without the record, the abandoned job leaves the sandbox closed.
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
ss_swap_connect();
$GLOBALS['ss_test_clock_offset'] += Sync_Runner::STALE_JOB_SECONDS;
ss_swap_new_request();
$swap_refused = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_wp_error( $swap_refused ) && 'database_left_swapped' === $swap_refused->get_error_code(), 'the first start reports the state the abandoned job left' );
ss_assert( is_wp_error( $swap_refused ) && false !== strpos( $swap_refused->get_error_message(), 'restore-earlier-tables' ), 'with what to do' );
ss_assert_same( true, ss_swap_guard_owned_by( $swap_job['id'] ), 'the traffic guard stays up' );
ss_assert_same( 2, count( preg_grep( '/^ssxbak_/', ss_swap_working_tables( $swap_db ) ) ), 'the earlier tables are kept' );
$swap_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert_same( $swap_job['id'], is_array( $swap_history ) ? end( $swap_history )['job_id'] : null, 'the abandoned job is in the history' );
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_new ) && $swap_job['id'] === $swap_new['inherited_closed'], 'the next start creates a sync that takes the closed sandbox over' );

ss_test_section( 'Swap recovery: the restore waits for any other sync to be settled' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Sync_Runner::process_slice( 5 );
ss_swap_connect();
$swap_other = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_assert( is_array( $swap_other ), 'a sync with the database starts over the closed sandbox' );
// It imports live's tables and stalls before its swap.
ss_swap_seed_shadows( $swap_db, $swap_other['id'] );
$swap_other['working_tables'] = array(
	Sync_Runner::working_table_name( 'shadow', $swap_other['id'], 'wp_options' ),
	Sync_Runner::working_table_name( 'shadow', $swap_other['id'], 'wp_posts' ),
);
Job::save( $swap_other );
$GLOBALS['ss_test_clock_offset'] += Sync_Runner::STALE_JOB_SECONDS + 60;
ss_swap_new_request();
$swap_refused = Sync_Runner::restore_earlier_tables();
ss_assert( is_wp_error( $swap_refused ) && 'job_not_settled' === $swap_refused->get_error_code(), 'the restore refuses while that sync has not finished, however long it has been quiet' );
ss_assert( is_wp_error( $swap_refused ) && false !== strpos( $swap_refused->get_error_message(), 'wp sandbox-sync cleanup' ), 'and says what to do first' );
ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'it renames nothing' );
$swap_other_row           = Job::get();
$swap_other_row['status'] = Job::S_FAILED;
Job::save( $swap_other_row );
ss_assert( is_wp_error( Sync_Runner::restore_earlier_tables() ), 'nor once that sync is over while its own tables are still there' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'cleanup settles that sync' );
ss_swap_new_request();
ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'then the restore puts the tables back' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox has its own options again' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'and no table of either sync is left' );

ss_test_section( 'Swap recovery: restoring when the failed sync had not replaced the options table' );
$swap_db                     = ss_swap_site();
$swap_job                    = ss_swap_job( $swap_db, array( 'activate', 'bad' ) );
$swap_job['imported']        = array( 'wp_posts' );
$swap_job['prepared_tables'] = array( 'wp_posts' );
Job::save( $swap_job );
$swap_db->query( 'DROP TABLE `' . Sync_Runner::working_table_name( 'shadow', $swap_job['id'], 'wp_options' ) . '`' );
$swap_db->refuse_renames_after = 1;
$swap_after                    = Sync_Runner::process_slice( 5 );
ss_assert( 'database_left_swapped' === $swap_after['error_info']['code'] && null !== Sync_Runner::left_swapped(), 'a sync that swapped only the posts table and could not roll back leaves the sandbox closed' );
ss_assert_same( 'live post', ss_swap_post( $swap_db ), 'on live\'s posts' );
$swap_db->refuse_renames_after = null;
ss_swap_new_request();
ss_assert_same( 1, Sync_Runner::restore_earlier_tables(), 'the restore puts the posts table back' );
ss_assert_same( 'sandbox post', ss_swap_post( $swap_db ), 'the sandbox has its own posts again' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'the closed state is gone' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'the traffic guard is lifted' );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_EMAIL ), 'the email block is back to how it was before that sync' );
$swap_after = Job::get();
ss_assert_same( 'earlier_tables_restored', $swap_after['error_info']['code'], 'the job says its earlier tables are back' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'no working table is left' );

ss_test_section( 'Swap recovery: the sync that ends the closed state imports every table the failed sync replaced' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Sync_Runner::process_slice( 5 );
ss_swap_connect();
foreach ( array( 'posts', 'WP_POSTS' ) as $swap_excluded ) {
	$swap_refused = Sync_Runner::start_job( array( 'db' => true, 'excluded_tables' => array( $swap_excluded ) ), false, 0 );
	ss_assert( is_wp_error( $swap_refused ) && 'closed_needs_database' === $swap_refused->get_error_code() && false !== strpos( $swap_refused->get_error_message(), 'wp_posts' ), "a sync excluding {$swap_excluded}, which the failed sync replaced, is refused and the table named" );
}
$swap_new = Sync_Runner::start_job( array( 'db' => true, 'excluded_tables' => array( 'comments' ) ), false, 0 );
ss_assert( is_array( $swap_new ), 'excluding a table the failed sync did not replace is allowed' );

ss_test_section( 'Swap recovery: the sync that ends the closed state keeps no connection' );
foreach ( array( false, true ) as $swap_inherits ) {
	$swap_db  = ss_swap_site();
	$swap_job = ss_swap_job( $swap_db, array( 'activate' ) );
	if ( $swap_inherits ) {
		$swap_job['inherited_closed'] = 'abcdef123456';
	}
	$swap_job['options']['connections'] = Connections::keys();
	$swap_none                          = array();
	foreach ( Connections::keys() as $swap_key ) {
		$swap_none[ $swap_key ] = Connections::NONE;
	}
	update_option( Connections::OPT_STATE, Connections::state_to_store( $swap_none ) );
	$swap_shadow = Sync_Runner::working_table_name( 'shadow', $swap_job['id'], 'wp_options' );
	// In place: live's Jetpack connection from the failed sync. Incoming:
	// live's after it reconnected.
	foreach ( array( 'wp_options' => array( 1234567, 'LIVE.TOKEN.BEFORE' ), $swap_shadow => array( 7654321, 'LIVE.TOKEN.NOW' ) ) as $swap_table => $swap_values ) {
		foreach ( array( 'jetpack_options' => array( 'id' => $swap_values[0], 'master_user' => 1 ), 'jetpack_private_options' => array( 'blog_token' => $swap_values[1] ) ) as $swap_name => $swap_value ) {
			$swap_db->pdo->exec( "INSERT INTO `{$swap_table}` (option_name, option_value, autoload) VALUES (" . $swap_db->pdo->quote( $swap_name ) . ', ' . $swap_db->pdo->quote( serialize( $swap_value ) ) . ", 'off')" );
		}
	}
	Job::save( $swap_job );
	Job::acquire_slice_lock( $swap_job['id'] );
	$swap_carry = new ReflectionMethod( Sync_Runner::class, 'carry_kept_connections' );
	if ( PHP_VERSION_ID < 80100 ) {
		$swap_carry->setAccessible( true );
	}
	$swap_carry->invokeArgs( null, array( &$swap_job, $swap_shadow ) );
	Job::release_slice_lock();
	if ( $swap_inherits ) {
		ss_assert_same( Connections::ERASED_CLOSED, $swap_job['connections']['jetpack'], 'over a closed sandbox, a connection in the options in place is erased, with the closed state as the reason' );
		ss_assert_same( array( 'blog_token' => 'LIVE.TOKEN.NOW' ), ss_swap_row( $swap_db, $swap_shadow, 'jetpack_private_options' ), 'and the options in place, live\'s earlier copy, are not carried over' );
	} else {
		ss_assert_same( Connections::KEPT, $swap_job['connections']['jetpack'], 'on an open sandbox the same options count as its own connection (control)' );
	}
}

ss_test_section( 'Swap recovery: a sync found finished is completed, not rolled back' );
list( $swap_db, $swap_job ) = ss_swap_unrecorded();
Sync_Runner::process_slice( 5 );
ss_swap_connect();
$swap_new = Sync_Runner::start_job( array( 'db' => true ), false, 0 );
ss_swap_seed_shadows( $swap_db, $swap_new['id'] );
$swap_new['manifest']        = $swap_job['manifest'];
$swap_new['imported']        = array( 'wp_options', 'wp_posts' );
$swap_new['prepared_tables'] = array( 'wp_options', 'wp_posts' );
$swap_new['steps']           = array( Job::make_step( 'activate', 'Activate' ), Job::make_step( 'finalize', 'Finalize' ) );
$swap_new['current']         = 0;
Job::save( $swap_new );
Sync_Runner::process_slice( 0 );
// The plugins directory was activated: the synced copy in place, the
// sandbox's earlier one in the backup.
$swap_dirs = array();
foreach ( array( 'target' => 'synced.txt', 'backup' => 'earlier.txt' ) as $swap_role => $swap_file ) {
	$swap_dirs[ $swap_role ] = WP_CONTENT_DIR . '/ss-swap-plugins-' . $swap_role;
	ss_test_rmrf( $swap_dirs[ $swap_role ] );
	mkdir( $swap_dirs[ $swap_role ], 0700, true );
	file_put_contents( $swap_dirs[ $swap_role ] . '/' . $swap_file, 'x' );
}
$swap_new                         = Job::get();
$swap_new['working_dirs']         = array(
	'plugins' => array(
		'activated'  => true,
		'had_target' => true,
		'target'     => $swap_dirs['target'],
		'backup'     => $swap_dirs['backup'],
		'stage'      => WP_CONTENT_DIR . '/ss-swap-plugins-stage',
	),
);
$swap_new['synced_plugins_next']  = array( 'akismet' );
Job::save( $swap_new );
// Finalize dropped the backups and the worker died before saving.
foreach ( $swap_new['prepared_tables'] as $swap_target ) {
	$swap_db->query( 'DROP TABLE `' . Sync_Runner::working_table_name( 'backup', $swap_new['id'], $swap_target ) . '`' );
}
$GLOBALS['ss_test_clock_offset'] += 5;
ss_swap_new_request();
Job::request_cancel( $swap_new['id'] );
$swap_after = Sync_Runner::process_slice( 5 );
ss_assert_same( Job::S_DONE, $swap_after['status'], 'a cancel finds the sync finished and records it as done' );
ss_assert( is_file( $swap_dirs['target'] . '/synced.txt' ), 'the synced plugins stay in place: no file rollback ran' );
ss_assert_same( false, is_dir( $swap_dirs['backup'] ), 'the plugins rollback copy is removed, as finalize does' );
ss_assert_same( array( 'akismet' ), get_option( Sync_Runner::OPT_SYNCED_PLUGINS ), 'what the sync wrote to plugins/ is recorded' );
ss_assert_same( null, Sync_Runner::left_swapped(), 'the closed state this sync was the way out of is cleared' );
ss_assert_same( array(), ss_swap_working_tables( $swap_db ), 'with the tables the failed sync kept' );
ss_assert_same( false, is_file( ss_swap_guard_path() ), 'and the traffic guard is lifted' );
ss_test_rmrf( $swap_dirs['target'] );

ss_test_section( 'Swap recovery: putting the earlier tables back after a reset changed plugins/' );
$swap_previous_get                           = isset( $GLOBALS['ss_test_remote_get'] ) ? $GLOBALS['ss_test_remote_get'] : null;
$swap_root                                   = sys_get_temp_dir() . '/ss-swap-reset-' . bin2hex( random_bytes( 4 ) );
list( $swap_db, $swap_run, $swap_taken_over ) = ss_swap_closed_reset( $swap_root );
$swap_job                                    = $swap_run['job'];
$swap_old                                    = $swap_run['sides']['old'];
$swap_new_side                               = $swap_run['sides']['new'];
ss_assert( is_wp_error( $swap_taken_over ) && 'database_left_swapped' === $swap_taken_over->get_error_code(), 'the start that takes over a stopped reset and cannot put its database back leaves the sandbox closed' );
ss_assert( null !== Sync_Runner::left_swapped() && 'live' === ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'on live\'s tables' );
ss_assert( is_array( $swap_job ) && Job::S_FAILED === $swap_job['status'] && 'applied' === $swap_job['reset_links']['plugins']['state'] && ! empty( $swap_job['working_dirs']['plugins']['activated'] ), 'the job on record, in the options table in place, says the links of plugins/ are applied and its content swapped' );
ss_assert( is_array( $swap_run['earlier'] ) && $swap_job['id'] === $swap_run['earlier']['id'] && 'planned' === $swap_run['earlier']['reset_links']['plugins']['state'] && empty( $swap_run['earlier']['working_dirs']['plugins']['activated'] ), 'while the row of that job in the options table the restore brings back says neither happened' );
clearstatcache( true );
ss_assert(
	'live\'s akismet' === @file_get_contents( $swap_run['plugins'] . '/akismet/akismet.php' ) && 'live\'s to-folder' === @file_get_contents( $swap_run['plugins'] . '/to-folder/to-folder.php' ) && is_link( $swap_run['plugins'] . '/folder-here' ) && is_dir( $swap_old . '/folder-here' ) && is_dir( $swap_run['backup'] . '/akismet' ),
	'plugins/ is as the reset laid it out, and what it replaced is kept beside it: no directory was put back'
);

ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'the restore puts both tables back' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox has its own options again' );
ss_assert_same( $swap_run['seeded'], ss_layout_fs_listing( $swap_run['plugins'] ), 'and plugins/ as it was before the reset: every link with its text, and every folder the very folder it was' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $swap_run['plugins'] . '/akismet/akismet.php' ), 'with the sandbox\'s own files in the folder the sync had replaced' );
clearstatcache( true );
ss_assert( ! file_exists( $swap_new_side ) && ! file_exists( $swap_old ) && ! file_exists( $swap_run['backup'] ) && ! file_exists( $swap_run['stage'] ), 'the side directories, the stage and the rollback copy of plugins/ are gone' );
$swap_after = Job::get();
ss_assert( is_array( $swap_after ) && $swap_job['id'] === $swap_after['id'] && Job::S_FAILED === $swap_after['status'] && 'earlier_tables_restored' === $swap_after['error_info']['code'], 'the job row put back with the options is marked failed, with an error that says the earlier tables are back' );
ss_assert_same( true, is_array( $swap_after ) ? Sync_Runner::reset_summary( $swap_after )['restored'] : null, 'and reports the layout of plugins and themes as restored' );
ss_swap_new_request();
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get(), 'cleanup accepts the job afterwards and removes its record: no entry of the reset is left to put back' );
ss_assert_same( $swap_run['seeded'], ss_layout_fs_listing( $swap_run['plugins'] ), 'plugins/ stays as it was before the reset' );
ss_layout_engine_end( $swap_run );

// Someone changed an entry the reset had changed: it cannot be put back.
list( $swap_db, $swap_run ) = ss_swap_closed_reset( $swap_root );
$swap_job                   = $swap_run['job'];
$swap_old                   = $swap_run['sides']['old'];
$swap_new_side              = $swap_run['sides']['new'];
unlink( $swap_run['plugins'] . '/folder-here' );
symlink( $swap_root . '/elsewhere', $swap_run['plugins'] . '/folder-here' );
$swap_refused = Sync_Runner::restore_earlier_tables();
ss_assert( is_wp_error( $swap_refused ) && 'reset_restore_incomplete' === $swap_refused->get_error_code(), 'the restore is refused while an entry the reset moved cannot be put back' );
ss_assert( is_wp_error( $swap_refused ) && false !== strpos( $swap_refused->get_error_message(), 'plugins/' ) && false !== strpos( $swap_refused->get_error_message(), 'folder-here' ) && false !== strpos( $swap_refused->get_error_message(), $swap_old ), 'the refusal names the directory, the entry and where it is kept' );
ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'no table is renamed' );
ss_assert( null !== Sync_Runner::left_swapped() && 2 === count( preg_grep( '/^ssxbak_/', ss_swap_working_tables( $swap_db ) ) ), 'the sandbox stays closed, with the earlier tables kept' );
ss_swap_new_request();
$swap_after = Job::get();
ss_assert( is_array( $swap_after ) && $swap_job['id'] === $swap_after['id'] && 'applied' === $swap_after['reset_links']['plugins']['state'] && array( 'folder-here' ) === $swap_after['reset_links']['plugins']['incomplete'], 'the job on record still holds the journal, which names the entry' );
clearstatcache( true );
ss_assert( is_dir( $swap_old . '/folder-here' ) && 'link ' . $swap_root . '/elsewhere' === ss_layout_fs_at( $swap_run['plugins'] . '/folder-here' ), 'the folder is still kept beside plugins/, and what holds its name is untouched' );
// The person frees the name and moves the folder back.
unlink( $swap_run['plugins'] . '/folder-here' );
rename( $swap_old . '/folder-here', $swap_run['plugins'] . '/folder-here' );
ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'once the entry is back, the restore puts the tables back' );
ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox has its own options again' );
ss_assert_same( $swap_run['seeded'], ss_layout_fs_listing( $swap_run['plugins'] ), 'and plugins/ as it was before the reset' );
clearstatcache( true );
ss_assert( ! file_exists( $swap_new_side ) && ! file_exists( $swap_old ), 'with the side directories gone' );
ss_swap_new_request();
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get(), 'and cleanup removes the record' );
ss_layout_engine_end( $swap_run );

// The links can all be put back, and a folder of the content cannot: live's
// akismet holds a folder that cannot be emptied, so it keeps the name the
// sandbox's akismet waits for in the rollback copy. The row that names that
// copy is in the options table the first rename would take away.
$swap_is_root = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid();
ss_assert( ! $swap_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the refused removal below happens there' );
if ( $swap_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	list( $swap_db, $swap_run ) = ss_swap_closed_reset( $swap_root );
	$swap_job                   = $swap_run['job'];
	$swap_locked                = $swap_run['plugins'] . '/akismet/languages';
	mkdir( $swap_locked, 0755 );
	file_put_contents( $swap_locked . '/fr.mo', 'live\'s translation' );
	chmod( $swap_locked, 0555 );
	try {
		$swap_refused = @Sync_Runner::restore_earlier_tables();
	} finally {
		chmod( $swap_locked, 0755 );
	}
	$swap_said = is_wp_error( $swap_refused ) ? $swap_refused->get_error_message() : '';
	ss_assert_same( 'rollback_incomplete', is_wp_error( $swap_refused ) ? $swap_refused->get_error_code() : $swap_refused, 'the restore is refused while a folder the reset replaced cannot be put back' );
	ss_assert( false !== strpos( $swap_said, 'plugins/' ) && false !== strpos( $swap_said, $swap_run['backup'] ) && false !== strpos( $swap_said, 'under the same name: akismet.' ), 'the refusal names the directory, the rollback copy that holds the folder, and the entry that has its name' );
	ss_assert( false !== strpos( $swap_said, 'no table was renamed' ) && false !== strpos( $swap_said, 'run wp sandbox-sync restore-earlier-tables again' ) && false === strpos( $swap_said, 'start again' ), 'it says that no table was renamed, and to run the restore again once the entry is out of the way' );
	// What it tells the reader to delete is a rollback copy, and what to remove an entry it names.
	ss_assert( 0 === preg_match( '/\bdelete\b(?! (the|that) rollback copy\b)/i', $swap_said ) && 0 === preg_match( '/\bremove\b(?! only the entries named\b)/i', $swap_said ) && 0 === preg_match( '/\b(empty|clear|erase|wipe)\b/i', $swap_said ), 'and nothing in it reads as an instruction to delete or empty a content directory' );
	ss_assert_same( $swap_said, is_wp_error( $swap_refused ) ? Sync_Runner::reset_error_text( $swap_refused ) : null, 'the command line prints it as it is: the text says what to do itself' );
	ss_assert_same( 'live', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'no table is renamed' );
	ss_assert( null !== Sync_Runner::left_swapped() && 2 === count( preg_grep( '/^ssxbak_/', ss_swap_working_tables( $swap_db ) ) ), 'the sandbox stays closed, with the earlier tables kept' );
	ss_swap_new_request();
	$swap_after = Job::get();
	ss_assert( is_array( $swap_after ) && $swap_job['id'] === $swap_after['id'] && isset( $swap_after['working_dirs']['plugins']['backup'] ) && $swap_run['backup'] === $swap_after['working_dirs']['plugins']['backup'] && 'undone' === $swap_after['reset_links']['plugins']['state'], 'the job on record still lists plugins/ with its rollback copy, beside a journal that says every link is back' );
	clearstatcache( true );
	ss_assert( 'a sandbox folder' === @file_get_contents( $swap_run['backup'] . '/akismet/akismet.php' ) && is_file( $swap_locked . '/fr.mo' ), 'the sandbox\'s akismet is still in the rollback copy, and live\'s holds its name' );
	ss_assert( ! file_exists( $swap_run['sides']['old'] ) && ! file_exists( $swap_run['sides']['new'] ) && 'link ' . ss_layout_text( 'to-folder', 'latest' ) === ss_layout_fs_at( $swap_run['plugins'] . '/to-folder' ), 'the links are back, and their side directories gone' );
	// The folder can be emptied now. What says plugins/ is not back is the
	// state of the directory itself: the list of directories reported as
	// incomplete, which the rollback of the links writes to as well, no
	// longer names it.
	unset( $swap_after['rollback_incomplete'] );
	Job::save( $swap_after );
	ss_swap_new_request();
	ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'once it can, the restore run again puts the folder back itself, and then the tables' );
	ss_assert_same( 'sandbox', ss_swap_row( $swap_db, 'wp_options', 'blogname' ), 'the sandbox has its own options again' );
	ss_assert_same( $swap_run['seeded'], ss_layout_fs_listing( $swap_run['plugins'] ), 'and plugins/ as it was before the reset' );
	clearstatcache( true );
	ss_assert( 'a sandbox folder' === @file_get_contents( $swap_run['plugins'] . '/akismet/akismet.php' ) && ! file_exists( $swap_locked ) && ! file_exists( $swap_run['backup'] ), 'with the sandbox\'s own akismet in place and the rollback copy consumed' );
	ss_swap_new_request();
	ss_assert( ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get(), 'and cleanup removes the record' );
	ss_layout_engine_end( $swap_run );
}

// The worker that closed the sandbox stopped before it stored the job as
// failed: the row in place still reads as running. The restore holds the
// lease, so no worker is on that job, and its directories are put back all
// the same.
list( $swap_db, $swap_run ) = ss_swap_closed_reset( $swap_root );
$swap_job                   = $swap_run['job'];
$swap_job['status']         = Job::S_RUNNING;
$swap_job['finished_at']    = 0;
Job::save( $swap_job );
ss_swap_new_request();
ss_assert( Job::is_active( Job::get() ) && in_array( (string) $swap_job['id'], array_column( Sync_Runner::left_swapped()['kept'], 'job_id' ), true ), 'the reset whose tables are kept is on record as running' );
ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'the restore puts both tables back for a kept reset whose row still reads as running' );
ss_assert_same( $swap_run['seeded'], ss_layout_fs_listing( $swap_run['plugins'] ), 'and plugins/ as it was before the reset, from the row that was in place' );
clearstatcache( true );
ss_assert( ! file_exists( $swap_run['sides']['new'] ) && ! file_exists( $swap_run['sides']['old'] ) && ! file_exists( $swap_run['backup'] ), 'with the side directories and the rollback copy gone' );
ss_swap_new_request();
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ) && null === Job::get(), 'and cleanup removes the record' );
ss_layout_engine_end( $swap_run );

// The row the restore goes by is the one the table holds once the lease is
// taken, not the copy this process read before it. Here another process has
// stored the row since that read: it says every link is back and lists no
// directory. Nothing on disk was touched, which shows which of the two the
// restore went by.
list( $swap_db, $swap_run ) = ss_swap_closed_reset( $swap_root );
ss_swap_new_request();
$swap_settled = Job::get();
foreach ( array_keys( $swap_settled['reset_links'] ) as $swap_dir ) {
	$swap_settled['reset_links'][ $swap_dir ]['state'] = 'undone';
}
$swap_settled['working_dirs'] = array();
$swap_db->pdo->exec( 'UPDATE wp_options SET option_value = ' . $swap_db->pdo->quote( (string) maybe_serialize( $swap_settled ) ) . ' WHERE option_name = ' . $swap_db->pdo->quote( Job::OPT ) );
$swap_then = ss_layout_fs_listing( $swap_run['plugins'] );
ss_assert( 'applied' === Job::get()['reset_links']['plugins']['state'] && 'undone' === ss_swap_row( $swap_db, 'wp_options', Job::OPT )['reset_links']['plugins']['state'], 'the copy this process read says the links of plugins/ are applied, and the row another process stored since says they are back' );
ss_assert_same( 2, Sync_Runner::restore_earlier_tables(), 'the restore puts both tables back' );
ss_assert_same( $swap_then, ss_layout_fs_listing( $swap_run['plugins'] ), 'and moves nothing in plugins/: it went by the row as the table held it under the lease' );
ss_layout_engine_end( $swap_run );
$GLOBALS['ss_test_remote_get'] = $swap_previous_get;
clearstatcache( true );
ss_assert( ! file_exists( $swap_root ), 'the fixture of the closed reset is removed' );

@unlink( ss_swap_guard_path() );
unset( $GLOBALS['ss_test_option_store'] );
$GLOBALS['ss_test_clock_offset'] = 0;
ss_test_reset_options();
if ( null === $swap_previous_wpdb ) {
	unset( $GLOBALS['wpdb'] );
} else {
	$GLOBALS['wpdb'] = $swap_previous_wpdb;
}
