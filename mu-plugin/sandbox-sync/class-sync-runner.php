<?php
/**
 * Sandbox-side sync engine, built around a persistent Job (class-job.php).
 *
 * A job is a queue of steps processed in "slices" (time-budgeted batches).
 * Two drivers share the same slice processor, serialized by the slice lock:
 *   - browser ticks (AJAX) while the admin screen is open, and
 *   - a WP-Cron worker, so background jobs survive a closed tab.
 *
 * Step types:
 *   manifest        fetch source manifest, expand the step plan
 *   dir_plan        hash-diff code into a stage or uploads into an in-place plan
 *   dir_fetch       pull one batch of changed files (incremental)
 *   dir_file        resume one oversized file in bounded byte ranges
 *   table           import one table into a shadow table (or skip via checksums)
 *   search_replace  rewrite source URLs in imported shadow tables
 *   activate        guarded database swap and safety application
 *   dir_activate    activate staged code or validate/quarantine uploads
 *   finalize        release the guard after database and files agree
 *
 * Direction guardrails (enforced at job creation):
 *   - the site must be explicitly flagged as a sandbox by an admin,
 *   - a site with paired sandboxes (source role) refuses to sync into itself.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Sync_Runner {
	use Sync_Runner_Database;
	use Sync_Runner_Files;
	use Sync_Runner_Reset;

	const OPT_LAST_REPORT = 'sandbox_sync_last_report';
	const OPT_HISTORY     = 'sandbox_sync_history';
	// Per-table checksums recorded after each sync; powers incremental skips.
	const OPT_TABLE_STATE = 'sandbox_sync_table_state';

	// Set while a failed sync has left the sandbox closed on tables it could
	// not put back. Stored in the options table in place, so it moves with
	// the tables: putting the earlier ones back takes it away.
	const OPT_LEFT_SWAPPED = 'sandbox_sync_left_swapped';

	// Tables a sync over a closed sandbox must replace: the connections are
	// decided from the options, and the sign-in from users and usermeta.
	const CLOSED_STATE_TABLES = array( 'options', 'users', 'usermeta' );

	const SHADOW_PREFIX = 'ssx_';
	const BACKUP_PREFIX = 'ssxbak_';

	const CRON_HOOK = 'sandbox_sync_process_job';

	// Target bytes per table-export chunk; the row limit adapts to this.
	const CHUNK_TARGET_BYTES = 4194304; // 4 MB
	const CHUNK_MIN_ROWS     = 1;
	const CHUNK_MAX_ROWS     = 2000;

	// A running job whose heartbeat is older than this is considered dead.
	const STALE_JOB_SECONDS          = 1800;
	const DEFAULT_SCHEMA_ONLY_TABLES = array( 'newspack_newsletters_subscription_attempts' );

	/**
	 * Unix time when the current slice's budget runs out. Long chunked steps
	 * consult this (via slice_deadline_reached) to yield instead of running to
	 * completion inside one PHP process: hosted platforms kill long web
	 * requests mid-step, and a hard-killed worker blocks the job for its
	 * remaining lease TTL.
	 *
	 * @var int|null
	 */
	private static $slice_deadline = null;

	private static function slice_deadline_reached() {
		return null !== self::$slice_deadline && time() >= self::$slice_deadline;
	}

	public static function default_options() {
		return array(
			'db'                 => true,
			'dirs'               => Source_Endpoints::SYNCABLE_DIRS,
			'incremental'        => true,
			// Default uploads mode: metadata-diff only hook-dirty date partitions,
			// then SHA-256 only the payloads that will actually travel.
			'uploads_fast'       => true,
			'uploads_full_audit' => false,
			// First sync from a source with files already on disk: compare in
			// place and transfer only differences instead of the destructive
			// clear-and-restream bulk baseline.
			'uploads_adopt'      => false,
			'excluded_tables'    => array(),
			// Recreate these tables from the source schema but intentionally copy
			// no rows. Suitable for disposable logs, caches and recovery data.
			'schema_only_tables' => self::DEFAULT_SCHEMA_ONLY_TABLES,
			'safety'             => Safety::default_keys(),
			// null = sync all plugins; an array limits plugins/ to those
			// top-level entries (per-plugin selection).
			'plugins'            => null,
			// null = all uploads; an array of 'YYYY', 'YYYY/MM' or 'other'
			// limits uploads/ to those date scopes.
			'uploads_scope'      => null,
			// Constants from the live wp-config.php to replicate.
			'config_constants'   => array(),
			// Connections of this sandbox the sync keeps when they are its own
			// (see Connections). The others are erased.
			'connections'        => Connections::keys(),
		);
	}

	// Sandbox-local plugins the sync must never delete or overwrite: the
	// email kill switch installed by the safety step.
	const PROTECTED_PLUGINS = array( Safety::STOP_EMAILS_SLUG );

	// Top-level entries the last sync wrote into plugins/ and themes/. An entry
	// on the sandbox that is neither on live nor in its record was installed
	// there by someone, so the sync keeps it instead of deleting it.
	const OPT_SYNCED_PLUGINS = 'sandbox_sync_synced_plugins';
	const OPT_SYNCED_THEMES  = 'sandbox_sync_synced_themes';
	const KEPT_DIRS          = array(
		'plugins' => self::OPT_SYNCED_PLUGINS,
		'themes'  => self::OPT_SYNCED_THEMES,
	);

	// -- Kept sandbox-only entries -------------------------------------------------

	/**
	 * Top-level entries of plugins/ or themes/ that only the sandbox has and
	 * that the sync must leave alone.
	 *
	 * With a record, an entry survives when live does not deliver it and no
	 * earlier sync wrote it. Without one there is no telling a local install
	 * from an entry live has since removed, so only an entry live runs as a
	 * symlink is kept: a symlink never travels, which makes a real directory
	 * of that name on the sandbox a local build.
	 *
	 * One exception: a first sync limited to some plugins cannot speak for
	 * the ones it leaves out. Those live does not have are kept, from that
	 * sync on: recording them as synced would have a later sync remove a
	 * plugin only this sandbox has, with no first-sync notice left to say so.
	 *
	 * Every caller decides through this function, each with the best account
	 * of live it has at that point: nothing yet (what to set aside), its
	 * reported layout (the previews, a sync without plugins/), or its file
	 * manifest (the plan).
	 *
	 * @param string[]      $local      Candidate entries on the sandbox.
	 * @param string[]      $remote     Top-level names in live's file manifest.
	 * @param mixed         $record     Names the last sync wrote; anything but an array means no record yet.
	 * @param string[]      $live_links Names live holds as symlinks.
	 * @param string[]      $protected  Names with their own unconditional protection.
	 * @param string[]|null $selection  Per-plugin selection, or null when the whole directory syncs.
	 * @return string[] Sorted names.
	 */
	public static function kept_top_level_names( $local, $remote, $record, $live_links, $protected = array(), $selection = null ) {
		$live_links = self::sorted_names( $live_links );
		$candidates = array_diff( self::sorted_names( $local ), (array) $protected, self::sorted_names( $remote ) );
		if ( is_array( $record ) ) {
			$kept = array_diff( $candidates, array_diff( self::sorted_names( $record ), $live_links ) );
		} elseif ( is_array( $selection ) ) {
			$kept = array_merge( array_intersect( $candidates, $live_links ), array_diff( $candidates, $selection ) );
		} else {
			$kept = array_intersect( $candidates, $live_links );
		}
		return self::sorted_names( $kept );
	}

	/**
	 * What this sandbox contributes to the decision for one directory.
	 *
	 * @param string      $dir    'plugins' or 'themes'.
	 * @param string|null $target The directory on the sandbox, when the caller has resolved it.
	 * @return array{listing:array,candidates:string[],record:string[]|null,protected:string[]}
	 */
	private static function kept_inputs( $dir, $target = null ) {
		$listing = Files::top_level_listing( null !== $target ? $target : WP_CONTENT_DIR . '/' . $dir );
		$record  = get_option( self::KEPT_DIRS[ $dir ] );
		return array(
			'listing'    => $listing,
			'candidates' => self::kept_candidates( $dir, $listing ),
			'record'     => is_array( $record ) ? self::sorted_names( $record ) : null,
			'protected'  => 'plugins' === $dir ? self::PROTECTED_PLUGINS : array(),
		);
	}

	/**
	 * Sandbox entries that can be a plugin or a theme: real directories, plus
	 * single PHP files in plugins/. Any other stray file keeps following live,
	 * and so does index.php: it guards the directory and is no plugin, and a
	 * live site that reports its plugins only would never account for it.
	 *
	 * @param string $dir     'plugins' or 'themes'.
	 * @param array  $listing Files::top_level_listing() of the sandbox directory.
	 * @return string[] Sorted names.
	 */
	public static function kept_candidates( $dir, $listing ) {
		$candidates = isset( $listing['dirs'] ) && is_array( $listing['dirs'] ) ? $listing['dirs'] : array();
		if ( 'plugins' === $dir && isset( $listing['files'] ) && is_array( $listing['files'] ) ) {
			foreach ( $listing['files'] as $file ) {
				if ( is_string( $file ) && 'index.php' !== $file && 'php' === strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
					$candidates[] = $file;
				}
			}
		}
		return self::sorted_names( $candidates );
	}

	/**
	 * The record to store once this sync is final: what live delivered, minus
	 * the names the sandbox holds as symlinks, which a sync never writes. A
	 * per-plugin selection only speaks for the selected entries.
	 *
	 * @param string[]      $remote      Top-level names in live's file manifest.
	 * @param string[]      $previous    The record before this sync.
	 * @param string[]|null $selection   Per-plugin selection, or null when the whole directory synced.
	 * @param string[]      $local_links Names the sandbox holds as symlinks.
	 * @return string[] Sorted names.
	 */
	public static function next_synced_record( $remote, $previous, $selection, $local_links ) {
		$written = array_diff( self::sorted_names( $remote ), self::sorted_names( $local_links ) );
		if ( ! is_array( $selection ) ) {
			return self::sorted_names( $written );
		}
		$selection = self::sorted_names( $selection );
		return self::sorted_names(
			array_merge(
				array_diff( self::sorted_names( $previous ), $selection ),
				array_intersect( $written, $selection )
			)
		);
	}

	/**
	 * Live's activation list with the sandbox's kept plugins appended, so a
	 * kept plugin that was active is still active after the swap. Live's own
	 * order is left as it is.
	 *
	 * @param mixed    $imported     active_plugins as imported from live.
	 * @param mixed    $local_active active_plugins on the sandbox before the swap.
	 * @param string[] $kept         Kept top-level plugin entries.
	 * @return string[]
	 */
	public static function carry_kept_active_plugins( $imported, $local_active, $kept ) {
		$merged = array();
		foreach ( is_array( $imported ) ? $imported : array() as $plugin ) {
			if ( is_string( $plugin ) ) {
				$merged[] = $plugin;
			}
		}
		foreach ( is_array( $local_active ) ? $local_active : array() as $plugin ) {
			if ( is_string( $plugin ) && in_array( strtok( $plugin, '/' ), (array) $kept, true ) && ! in_array( $plugin, $merged, true ) ) {
				$merged[] = $plugin;
			}
		}
		return $merged;
	}

	/**
	 * Real and symlinked top-level names live reports for a code directory.
	 * 'real' is null when live cannot say: a release that predates the layout
	 * report describes its plugins only.
	 *
	 * @param mixed  $response Decoded response of the source `plugins` action.
	 * @param string $dir      'plugins' or 'themes'.
	 * @return array{real:string[]|null,links:string[]}
	 */
	public static function live_top_levels( $response, $dir ) {
		$none = array(
			'real'  => null,
			'links' => array(),
		);
		if ( ! is_array( $response ) ) {
			return $none;
		}
		if ( isset( $response['tops'] ) && is_array( $response['tops'] ) && isset( $response['tops'][ $dir ] ) && is_array( $response['tops'][ $dir ] ) ) {
			$tops = $response['tops'][ $dir ];
			return array(
				'real'  => self::sorted_names(
					array_merge(
						isset( $tops['dirs'] ) && is_array( $tops['dirs'] ) ? $tops['dirs'] : array(),
						isset( $tops['files'] ) && is_array( $tops['files'] ) ? $tops['files'] : array()
					)
				),
				'links' => self::sorted_names( isset( $tops['links'] ) ? $tops['links'] : array() ),
			);
		}
		if ( 'plugins' !== $dir || ! isset( $response['plugins'] ) || ! is_array( $response['plugins'] ) ) {
			return $none;
		}
		$real  = array();
		$links = array();
		foreach ( $response['plugins'] as $plugin ) {
			if ( ! is_array( $plugin ) || ! isset( $plugin['top'] ) ) {
				continue;
			}
			if ( ! empty( $plugin['symlink'] ) ) {
				$links[] = $plugin['top'];
			} else {
				$real[] = $plugin['top'];
			}
		}
		return array(
			'real'  => self::sorted_names( $real ),
			'links' => self::sorted_names( $links ),
		);
	}

	/**
	 * What a sync started now would keep, for the start confirmation. The
	 * plan step decides again from live's file manifest; this stands in live's
	 * reported layout for it, so the two can only differ when live changes
	 * in between. Where live cannot report its layout, nothing is promised.
	 *
	 * @param mixed $response       Decoded response of the source `plugins` action.
	 * @param bool  $plugins_picked Preview a sync limited to some plugins instead of all of them. Which
	 *                              ones does not matter: only plugins live has can be picked.
	 * @return array{plugins:string[],themes:string[]}
	 */
	public static function preview_kept( $response, $plugins_picked = false ) {
		$preview = array();
		foreach ( array_keys( self::KEPT_DIRS ) as $dir ) {
			$live            = self::live_top_levels( $response, $dir );
			$local           = self::kept_inputs( $dir );
			$preview[ $dir ] = ! is_array( $live['real'] ) ? array() : self::kept_top_level_names(
				$local['candidates'],
				$live['real'],
				$local['record'],
				$live['links'],
				$local['protected'],
				$plugins_picked && 'plugins' === $dir ? array() : null
			);
		}
		return $preview;
	}

	/**
	 * Sandbox-only entries the next sync removes because no earlier sync is
	 * recorded yet, for the start confirmation: the one time this still
	 * happens deserves to be said before the sync starts, not in its log.
	 * Empty once a record exists. Null where live's directory cannot be
	 * listed: the sync removes what live lacks all the same, but whether the
	 * sandbox has such entries, and which, cannot be said.
	 *
	 * @param mixed $response Decoded response of the source `plugins` action, or its error.
	 * @return array{plugins:string[]|null,themes:string[]|null}
	 */
	public static function preview_first_sync_removals( $response ) {
		$removals = array();
		foreach ( array_keys( self::KEPT_DIRS ) as $dir ) {
			$removals[ $dir ] = array();
			$local            = self::kept_inputs( $dir );
			if ( null !== $local['record'] ) {
				continue;
			}
			$protected  = $local['protected'];
			$candidates = array_diff( $local['candidates'], $protected );
			$live       = self::live_top_levels( $response, $dir );
			if ( ! is_array( $live['real'] ) ) {
				$removals[ $dir ] = array() === $candidates ? array() : null;
				continue;
			}
			$kept             = self::kept_top_level_names( $candidates, $live['real'], null, $live['links'], $protected );
			$removals[ $dir ] = self::sorted_names( array_diff( $candidates, $live['real'], $kept ) );
		}
		return $removals;
	}

	/**
	 * Code directories from which a sync with these options still removes
	 * sandbox-only entries: the selected ones no earlier sync has recorded.
	 * A per-plugin selection leaves every plugin outside it alone.
	 *
	 * @param array $options Sync options: 'dirs' and, for a per-plugin selection, 'plugins'.
	 * @return string[]
	 */
	public static function first_sync_dirs( $options ) {
		$selected = isset( $options['dirs'] ) && is_array( $options['dirs'] ) ? $options['dirs'] : array();
		$dirs     = array();
		foreach ( self::KEPT_DIRS as $dir => $option ) {
			if ( ! in_array( $dir, $selected, true ) || is_array( get_option( $option ) ) ) {
				continue;
			}
			if ( 'plugins' === $dir && isset( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
				continue;
			}
			$dirs[] = $dir;
		}
		return $dirs;
	}

	/**
	 * What a first sync removes from the given directories, one sentence
	 * each, for the command line. The wp-admin confirmation lists the same
	 * from preview_first_sync_removals().
	 *
	 * @param mixed    $response Decoded response of the source `plugins` action, or its error.
	 * @param string[] $dirs     Result of first_sync_dirs().
	 * @return string[]
	 */
	public static function first_sync_removal_lines( $response, $dirs ) {
		$removals = self::preview_first_sync_removals( $response );
		$lines    = array();
		foreach ( $removals as $dir => $names ) {
			if ( ! in_array( $dir, (array) $dirs, true ) ) {
				continue;
			}
			if ( null === $names ) {
				$lines[] = sprintf( 'No earlier sync is recorded for %1$s/, so this one still removes any %1$s only this sandbox has. Live\'s %1$s could not be listed, so they cannot be named here.', $dir );
			} elseif ( array() !== $names ) {
				$lines[] = sprintf( 'No earlier sync is recorded for %1$s/, so this one still removes the %1$s only this sandbox has: %2$s.', $dir, implode( ', ', $names ) );
			}
		}
		return $lines;
	}

	/**
	 * One line naming what a finished sync kept, for the history table.
	 * Empty when it kept nothing, or for a report older than this record.
	 *
	 * @param mixed $report Sync report.
	 * @return string
	 */
	public static function kept_summary( $report ) {
		$parts = array();
		foreach ( array_keys( self::KEPT_DIRS ) as $dir ) {
			$names = self::sorted_names( is_array( $report ) && isset( $report[ 'kept_' . $dir ] ) ? $report[ 'kept_' . $dir ] : array() );
			if ( ! empty( $names ) ) {
				$parts[] = 'kept ' . $dir . ': ' . implode( ', ', $names );
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * Unique non-empty string names, sorted. Names stay values throughout: a
	 * directory called "2024" would turn into an integer as an array key.
	 *
	 * @param mixed $names Candidate names.
	 * @return string[]
	 */
	private static function sorted_names( $names ) {
		$clean = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$clean[] = $name;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		sort( $clean, SORT_STRING );
		return $clean;
	}

	// -- Job lifecycle -----------------------------------------------------------

	/**
	 * Refuses a start the disk space comparison says cannot fit, whatever
	 * asked for it: the admin page, the command line or a direct request.
	 * skip_disk_check in the options is the person's choice to start anyway.
	 * A comparison made in the last minutes for the same selection is reused.
	 *
	 * @param array      $options  Sync options, as given.
	 * @param bool       $reset    Whether the start is a reset's. Only the wording of the
	 *                             refusal differs: what is measured comes from the options.
	 * @param array|null $compared Set to the check() result, or to null when nothing
	 *                             was compared because the person chose to start anyway.
	 * @return \WP_Error|null disk_space_short, with the check() result as data.
	 */
	public static function disk_refusal( $options, $reset = false, &$compared = null ) {
		$compared = null;
		if ( ! empty( $options['skip_disk_check'] ) ) {
			return null;
		}
		$compared = Disk_Space::check( $options );
		if ( 'short' !== $compared['status'] ) {
			return null;
		}
		return new \WP_Error( 'disk_space_short', Disk_Space::refusal( $compared, 'start', $reset ), $compared );
	}

	/**
	 * A sync that is running and alive, which a new start must not replace.
	 * A job without a heartbeat for STALE_JOB_SECONDS is not: start_job()
	 * takes it over.
	 *
	 * @param array|null $job Job::get().
	 * @return \WP_Error|null job_running.
	 */
	private static function running_refusal( $job ) {
		if ( Job::is_active( $job ) && ( time() - (int) $job['heartbeat'] ) < self::STALE_JOB_SECONDS ) {
			return new \WP_Error( 'job_running', 'A sync is already running. Cancel it first or wait for it to finish.' );
		}
		return null;
	}

	/**
	 * Why this site may not run a sync at all, or null when it may. Checked
	 * by start_job(), and by the command line before it contacts live or
	 * warns about what a sync removes.
	 *
	 * @return \WP_Error|null
	 */
	public static function sync_refusal() {
		if ( ! Auth::get_connection() ) {
			return new \WP_Error( 'not_connected', 'This site is not connected to a source site.' );
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return new \WP_Error( 'multisite_unsupported', 'Multisite synchronization is not supported yet; refusing a partial network clone.' );
		}

		// Guardrail 1: explicit opt-in. Syncing OVERWRITES this site. The flag
		// is read from the table: a copy of it can say it is missing after
		// it was set, and can still hold it after it was removed.
		if ( ! Auth::is_sandbox_site_now() ) {
			return new \WP_Error(
				'not_a_sandbox',
				'This site is not marked as a sandbox. An administrator must explicitly flag it as a sandbox before its content can be overwritten by a sync.'
			);
		}

		// Guardrail 2: a source site (has paired sandboxes) must never be
		// overwritten by a sync — that is the wrong direction.
		if ( Auth::is_source_paired() ) {
			return new \WP_Error(
				'is_a_source',
				'This site has paired sandboxes (it acts as a live/source site). Refusing to overwrite it. Revoke its sandboxes first if this is intentional.'
			);
		}
		return null;
	}

	/**
	 * The options of a start request as a job keeps them: known values only.
	 * A missing list gets its default, but `db` and `incremental` are off
	 * unless given, although both are on by default. Also reads back the
	 * remembered options of the last sync (Remembered_Options), which merges
	 * default_options() in first, so both are cleaned alike.
	 *
	 * @param array $options Partial options.
	 * @return array
	 */
	public static function clean_options( $options ) {
		$defaults = self::default_options();
		$clean    = array(
			'db'                 => ! empty( $options['db'] ),
			'incremental'        => ! empty( $options['incremental'] ),
			'uploads_fast'       => ! array_key_exists( 'uploads_fast', $options ) || ! empty( $options['uploads_fast'] ),
			'uploads_full_audit' => ! empty( $options['uploads_full_audit'] ),
			'uploads_adopt'      => ! empty( $options['uploads_adopt'] ),
			'dirs'               => array(),
			'excluded_tables'    => array(),
			'schema_only_tables' => array(),
		);
		$dirs     = isset( $options['dirs'] ) && is_array( $options['dirs'] ) ? $options['dirs'] : $defaults['dirs'];
		foreach ( $dirs as $dir ) {
			if ( in_array( $dir, Source_Endpoints::SYNCABLE_DIRS, true ) ) {
				$clean['dirs'][] = $dir;
			}
		}
		// The same reading of the entries as the start confirmation gave.
		$local_tables             = Start_Confirmation::local_tables();
		$excluded                 = Start_Confirmation::resolve_excluded( isset( $options['excluded_tables'] ) ? $options['excluded_tables'] : array(), $local_tables['tables'], $local_tables['prefix'] );
		$clean['excluded_tables'] = array_merge( $excluded['kept'], $excluded['unknown'] );
		$schema_only = isset( $options['schema_only_tables'] ) && is_array( $options['schema_only_tables'] )
			? $options['schema_only_tables']
			: $defaults['schema_only_tables'];
		foreach ( array_filter( $schema_only, 'is_scalar' ) as $suffix ) {
			$suffix = strtolower( trim( (string) $suffix ) );
			if ( '' !== $suffix
				&& preg_match( '/^[a-z0-9_]+$/', $suffix )
				&& ! in_array( $suffix, $clean['excluded_tables'], true ) ) {
				$clean['schema_only_tables'][] = $suffix;
			}
		}
		$clean['excluded_tables']    = array_values( array_unique( $clean['excluded_tables'] ) );
		$clean['schema_only_tables'] = array_values( array_unique( $clean['schema_only_tables'] ) );

		// Safety rules: only known keys pass through. Absent key = defaults;
		// an explicit empty array means "apply no rules" (still clears the
		// email block / constants set by earlier syncs).
		$clean['safety'] = array();
		$safety          = array_key_exists( 'safety', $options ) && is_array( $options['safety'] ) ? $options['safety'] : $defaults['safety'];
		foreach ( array_filter( $safety, 'is_string' ) as $key ) {
			if ( array_key_exists( $key, Safety::rules() ) ) {
				$clean['safety'][] = $key;
			}
		}

		// Per-plugin selection: null/absent = all plugins.
		$clean['plugins'] = null;
		if ( isset( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$clean['plugins'] = array();
			foreach ( array_filter( $options['plugins'], 'is_scalar' ) as $top ) {
				$top = basename( trim( (string) $top ) );
				if ( '' !== $top && preg_match( '/^[A-Za-z0-9._-]+$/', $top ) ) {
					$clean['plugins'][] = $top;
				}
			}
		}

		// Uploads date scopes: null/absent = everything.
		$clean['uploads_scope'] = null;
		if ( isset( $options['uploads_scope'] ) && is_array( $options['uploads_scope'] ) ) {
			$clean['uploads_scope'] = array();
			foreach ( array_filter( $options['uploads_scope'], 'is_scalar' ) as $scope ) {
				$scope = trim( (string) $scope );
				if ( Uploads_State::valid_selection_entry( $scope ) ) {
					$clean['uploads_scope'][] = $scope;
				}
			}
		}

		// Live wp-config.php constants to replicate (validated again against
		// the source's offered list when the safety step runs).
		$clean['config_constants'] = array();
		if ( isset( $options['config_constants'] ) && is_array( $options['config_constants'] ) ) {
			foreach ( array_filter( $options['config_constants'], 'is_scalar' ) as $name ) {
				$name = trim( (string) $name );
				if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
					$clean['config_constants'][] = $name;
				}
			}
		}

		// Sandbox connections to keep: absent = all of them.
		$clean['connections'] = Connections::clean_selection( array_key_exists( 'connections', $options ) ? $options['connections'] : null );

		return $clean;
	}

	/**
	 * Creates a new sync job after checking the direction guardrails.
	 *
	 * @param array  $options    Partial options, merged over defaults. For a reset,
	 *                           only 'fingerprint' and 'skip_disk_check' are read
	 *                           (reset_start()).
	 * @param bool   $background Schedule the cron worker.
	 * @param int    $user_id    Admin whose session survives the swap.
	 * @param string $via        'page' or 'cli': where the sync was started.
	 *                           'reset': a reset, wherever it was started. Only
	 *                           a sync started from the page is remembered.
	 * @return array|\WP_Error The created job.
	 */
	public static function start_job( $options, $background, $user_id, $via = 'page' ) {
		// A start may first have to finish putting back the directories of
		// the sync before it, under the lease, in the request of a page. That
		// can take minutes. A request the server ends for its time limit, or
		// because the browser went away, runs no clean-up: the lease would
		// stay taken, and refuse every start and clean-up until it expires.
		set_time_limit( 0 );
		ignore_user_abort( true );
		$refusal = self::sync_refusal();
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}
		// A running sync is said first, without counting anything. The start
		// lock below repeats the test; the comparison stays ahead of the
		// lock, because it can wait on live for a while.
		$running = self::running_refusal( Job::get() );
		if ( is_wp_error( $running ) ) {
			return $running;
		}
		// A reset decides what it would change before anything is measured,
		// and runs with its own options in place of the request's.
		$reset   = null;
		$request = $options;
		if ( 'reset' === $via ) {
			$reset = self::reset_start( $request );
			if ( is_wp_error( $reset ) ) {
				return $reset;
			}
			$options = $reset['options'];
		}
		$compared = null;
		$refusal  = self::disk_refusal( $options, null !== $reset, $compared );
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}
		$connection = Auth::get_connection();
		if ( ! Job::acquire_slice_lock( 'job-start' ) ) {
			return new \WP_Error( 'job_start_busy', 'Another worker is creating or recovering a sync job. Retry shortly.' );
		}

		try {
			// Read from the table: the copy this process kept from the test
			// above is older than the lock, and another start may have
			// created a job in between.
			$existing = Job::get_fresh();
			if ( Job::is_active( $existing ) ) {
				$running = self::running_refusal( $existing );
				if ( is_wp_error( $running ) ) {
					return $running;
				}
				// Dead job (no heartbeat for a long time): mark failed, clean up, move on.
				// A sync its record says is final is not stored as failed first:
				// it is completed below, and a start killed in between would
				// leave a sync that went through reading as abandoned.
				if ( ! self::sync_is_final( $existing ) ) {
					$existing['status']     = Job::S_FAILED;
					$existing['error']      = 'Job abandoned (no heartbeat).';
					$existing['error_info'] = Error_Info::from_wp_error( new \WP_Error( 'job_abandoned', $existing['error'] ) );
					// A worker that stopped while it put the directories back for
					// a step that failed noted the error of that step
					// (note_rolling_back()). It says why the sync stopped, which
					// "abandoned" does not, so the job keeps it.
					$begun = isset( $existing['rolling_back'] ) && is_array( $existing['rolling_back'] ) ? $existing['rolling_back'] : array();
					if ( empty( $begun['cancelled'] ) && isset( $begun['error'] ) && is_string( $begun['error'] ) && '' !== $begun['error'] ) {
						$existing['error'] = $begun['error'];
						if ( isset( $begun['error_info'] ) && is_array( $begun['error_info'] ) ) {
							$existing['error_info'] = $begun['error_info'];
						}
					}
					Job::save( $existing );
				}
				$rolled_back = self::rollback_database( $existing );
				if ( is_wp_error( $rolled_back ) || ! self::complete_finished_sync( $existing ) ) {
					if ( self::must_stay_closed( $existing, $rolled_back ) ) {
						self::keep_sandbox_closed( $existing, $rolled_back );
						Job::save( $existing );
					}
					if ( is_wp_error( $rolled_back ) ) {
						self::write_report( $existing, 'failed' );
						return new \WP_Error( $existing['error_info']['code'], $existing['error'] . ' ' . $existing['error_info']['remediation'] );
					}
					self::rollback_file_dirs( $existing );
					if ( ! Job::renew_slice_lock() ) {
						return new \WP_Error( 'job_start_busy', 'Another worker took over while the abandoned sync was being rolled back. Retry shortly.' );
					}
					Client::end_transfer_session();
					// Live can take minutes to answer, longer than the start
					// lock lasts.
					if ( ! Job::renew_slice_lock() ) {
						return new \WP_Error( 'job_start_busy', 'Another worker took over while the abandoned sync was being rolled back. Retry shortly.' );
					}
					if ( empty( $existing['kept_closed'] ) ) {
						self::lift_guards( $existing );
					}
					self::drop_working_tables( $existing );
					self::write_report( $existing, $existing['status'] );
				}
			}
			// A job that is over may still own the traffic guard: the clean-up
			// that stored it as failed was stopped before it lifted the guard.
			// Its record no longer reads as running, so the takeover above
			// passed it by, and the guard would keep the site closed to
			// visitors and refuse the new sync the guard it asks for. It is
			// lifted here, as a clean-up lifts it, also when this start is
			// refused below. It stays when the sandbox was left closed, and
			// when the record does not say that the database is back.
			if (
				is_array( $existing ) && ! empty( $existing['id'] )
				&& in_array( $existing['status'], array( Job::S_FAILED, Job::S_CANCELLED ), true )
				&& empty( $existing['kept_closed'] ) && null === self::left_swapped()
				&& ( empty( $existing['db_swap']['state'] ) || 'rolled_back' === $existing['db_swap']['state'] )
			) {
				Safety::end_activation_guard( $existing['id'] );
			}
			// A sync that failed or was cancelled may still list working
			// directories: its worker stopped while it put them back, or the
			// takeover above could not put one back whole. Its record is the
			// only account of where the rollback copies are, so the rollback
			// is finished before a job of any kind replaces that record. While
			// a copy still holds an entry that cannot be put back, nothing
			// starts: the refusal names the copy.
			if ( is_array( $existing ) && ! empty( $existing['working_dirs'] ) && in_array( $existing['status'], array( Job::S_FAILED, Job::S_CANCELLED ), true ) ) {
				$finished = self::finish_file_rollback( $existing );
				if ( is_wp_error( $finished ) ) {
					return 'lease_lost' === $finished->get_error_code() ? new \WP_Error( 'job_start_busy', 'Another worker took over while the sync before this one was being rolled back. Retry shortly.' ) : $finished;
				}
			}
			// A reset that stopped may still hold entries of plugins/ and
			// themes/ moved, and its record is the only account of them. They
			// are put back before a job of any kind replaces that record. When
			// one cannot be, nothing starts: the refusal says where it is.
			if ( is_array( $existing ) && ! empty( $existing['reset_links'] ) ) {
				$put_back = self::undo_abandoned_reset( $existing );
				if ( is_wp_error( $put_back ) ) {
					return $put_back;
				}
			}
			// A reset decides again here, from the answer live already gave.
			// The first decision is older than the disk comparison, and than
			// the directories the takeover above puts back for the sync it
			// ends. Nothing from here to the job's first save changes
			// plugins/ or themes/, so this decision is the one the job
			// records. A start that was handed the fingerprint of the command
			// line's preview is refused when the decision no longer matches it.
			if ( null !== $reset ) {
				$reset = self::reset_start( $request, $reset['response'] );
				if ( is_wp_error( $reset ) ) {
					return $reset;
				}
				$options = $reset['options'];
			}
			// A failed sync left the sandbox closed. Only a sync that replaces
			// the database puts it right: it takes over the traffic guard and
			// holds it until it completes.
			$closed = self::left_swapped();
			if ( null !== $closed ) {
				$refused = self::closed_state_refusal( $options );
				if ( is_wp_error( $refused ) ) {
					return $refused;
				}
			}

			$clean = self::clean_options( $options );

			if ( ! $clean['db'] && empty( $clean['dirs'] ) ) {
				return new \WP_Error( 'nothing_selected', 'Nothing selected: enable the database and/or at least one directory.' );
			}

			if ( null !== $closed ) {
				// Every table is imported: a table skipped as unchanged would
				// keep the copy of live's that the failed sync left.
				$clean['incremental'] = false;
			}

			Client::reset_transfer_session();
			// A reset is stored as one from the job's first save on.
			$job                           = Job::create( $clean, $user_id, $background, null !== $reset ? self::reset_job_fields( $reset['preview'] ) : array() );
			$job['runtime_guard_previous'] = Safety::engage_runtime_guard( $connection['source_url'] );
			if ( null !== $closed ) {
				$job['inherited_closed'] = implode( ', ', self::kept_job_ids( $closed ) );
				if ( ! empty( $closed['guard_job'] ) ) {
					Safety::end_activation_guard( $closed['guard_job'] );
				}
				$guarded = Safety::begin_activation_guard( $job['id'], true );
				if ( is_wp_error( $guarded ) ) {
					Job::log( $job, 'The traffic guard of the closed sandbox could not be taken over: ' . $guarded->get_error_message() );
				} else {
					$job['activation_guard_active'] = true;
					$closed['guard_job']            = $job['id'];
					update_option( self::OPT_LEFT_SWAPPED, $closed, false );
				}
				Job::log( $job, sprintf( 'Sync %s left this sandbox closed. This sync keeps it closed to visitors until it completes, imports every table in full, erases every connection as on a first sync, and drops the tables that sync kept when it finishes.', $job['inherited_closed'] ) );
			}
			Job::log(
				$job,
				sprintf(
					'Job %s created (db: %s, dirs: %s, incremental: %s, mode: %s).',
					$job['id'],
					$clean['db'] ? 'yes' : 'no',
					$clean['dirs'] ? implode( ' ', $clean['dirs'] ) : 'none',
					$clean['incremental'] ? 'yes' : 'no',
					$background ? 'background' : 'foreground'
				)
			);
			if ( null !== $reset ) {
				Job::log( $job, Reset_Layout::describe( $reset['preview']['counts'] ) . '.' );
				// The page shows no comparison before a reset, and one that
				// could not be made refuses nothing: the log says what the
				// start found, or that free space was not compared.
				$space = is_array( $compared ) ? Disk_Space::page_line( $compared, true ) : '';
				if ( '' !== $space ) {
					Job::log( $job, $space );
				}
			}
			Job::save( $job );
			// The form opens with these next time. Kept in an option that
			// survives the swap (Auth::preserved_option_names()). A command-
			// line run is left out, so a script cannot change what the page
			// opens with. So is a reset: its options are fixed, and are not
			// the choices to open the form with.
			if ( 'cli' !== $via && 'reset' !== $via ) {
				Remembered_Options::remember( $clean, $background );
			}

			if ( $background ) {
				self::schedule_worker();
			}

			return $job;
		} finally {
			Job::release_slice_lock();
		}
	}

	/**
	 * Asks the active job to stop: stores the request, which a worker reads
	 * at its next safe checkpoint, and tells live to abort what it is
	 * sending. The worker that takes the request rolls the job back.
	 *
	 * The request is stored in an option of its own. Telling live can take
	 * seconds, and a worker writes to the record of the job meanwhile: what
	 * it notes of a rollback under way, or the job as cancelled once it has
	 * carried the request out. So the record is read again after live was
	 * told, and only the mark of the request and its line of the log are
	 * added to it, as note_rolling_back() adds its note. Nothing is written
	 * to a job that has ended since: saved over, it would read as running
	 * again.
	 *
	 * @return array|\WP_Error The job as it is stored now, or as it was read first when its
	 *                         record was removed or replaced since. no_job when no sync runs.
	 */
	public static function cancel_job() {
		$job = Job::get();
		if ( ! Job::is_active( $job ) ) {
			return new \WP_Error( 'no_job', 'No sync is currently running.' );
		}
		Job::request_cancel( $job['id'] );
		$job['cancel_requested'] = true;
		$source_cancelled        = Client::request_transfer_cancel();
		$stored                  = Job::get_fresh();
		if ( ! is_array( $stored ) || ! isset( $stored['id'] ) || $stored['id'] !== $job['id'] ) {
			return $job;
		}
		if ( ! Job::is_active( $stored ) ) {
			return $stored;
		}
		$stored['cancel_requested'] = true;
		if ( is_wp_error( $source_cancelled ) ) {
			Job::log( $stored, 'Cancellation requested locally; the live abort signal was not acknowledged (' . $source_cancelled->get_error_message() . '). The worker will still stop at its next safe checkpoint.' );
		} else {
			Job::log( $stored, 'Cancellation requested locally and signalled to the live source; active source traversal will stop cooperatively.' );
		}
		Job::save( $stored );
		self::schedule_worker();
		return $stored;
	}

	private static function finalize_cancel( &$job ) {
		// A worker that stalled for longer than its lease lasts was taken for
		// dead, and nothing in its own process says so: the table is asked
		// (Job::renew_slice_lock()), here and after each call below that can
		// take that long. Once the lease is another worker's, the job and its
		// record are that worker's, and this one writes nothing more.
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return;
		}
		$job['status']           = Job::S_CANCELLED;
		$job['cancel_requested'] = false;
		$job['finished_at']      = time();
		$job['heartbeat']        = time();
		$db_rolled               = self::rollback_database( $job );
		if ( ! is_wp_error( $db_rolled ) && self::complete_finished_sync( $job ) ) {
			return;
		}
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return;
		}
		self::note_rolling_back( $job, true );
		$rolled = self::rollback_file_dirs( $job );
		if ( ! Job::renew_slice_lock() ) {
			// Another worker took the job over, and the record is its to write.
			$job = Job::get_fresh();
			return;
		}
		$session_closed = Client::end_transfer_session();
		// Live can take minutes to answer.
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return;
		}
		Job::log( $job, sprintf( 'Job cancelled at a safe checkpoint; %d database table(s) and %d file directorie(s) rolled back.', is_wp_error( $db_rolled ) ? 0 : $db_rolled, $rolled ) );
		if ( is_wp_error( $db_rolled ) ) {
			$job['status'] = Job::S_FAILED;
			$job['error']  = 'Cancellation reached a safe checkpoint, but database rollback failed.';
			Job::log( $job, 'DATABASE ROLLBACK FAILED: ' . $db_rolled->get_error_message() );
		} else {
			self::drop_working_tables( $job );
		}
		if ( self::must_stay_closed( $job, $db_rolled ) ) {
			self::keep_sandbox_closed( $job, $db_rolled );
		} else {
			self::lift_guards( $job );
		}
		if ( is_wp_error( $session_closed ) ) {
			Job::log( $job, 'SOURCE TRANSFER SESSION RELEASE FAILED (it will expire automatically): ' . $session_closed->get_error_message() );
		}
		Job::clear_cancel_request();
		unset( $job['rolling_back'] );
		if ( self::save_own_record( $job ) ) {
			self::write_report( $job, $job['status'] );
		}
	}

	/**
	 * Notes in the stored record of a job that still reads as running that
	 * its directories are being put back, right before the first of them
	 * is touched. A sync with no database swap is stored as failed or
	 * cancelled only once its rollback is over. A worker killed before
	 * that leaves a record that reads as running on directories that are
	 * no longer as its steps left them, and the next slice would run the
	 * step again. With the note, that slice ends the job the way the
	 * first worker was ending it (process_slice()).
	 *
	 * Only that key is written. Status, steps and cursor stay as stored,
	 * as for note_swap_cleared(): as the table holds them, not as this
	 * process last read them. The caller has just renewed its lease.
	 *
	 * @param array $job       Job, as the worker holds it: failed, or being cancelled.
	 * @param bool  $cancelled Whether the job is being cancelled.
	 * @return void
	 */
	private static function note_rolling_back( $job, $cancelled ) {
		if ( empty( $job['working_dirs'] ) && empty( $job['reset_links'] ) ) {
			return;
		}
		$stored = Job::get_fresh();
		if ( ! Job::is_active( $stored ) || ! isset( $stored['id'], $job['id'] ) || $stored['id'] !== $job['id'] ) {
			return;
		}
		$stored['rolling_back'] = array(
			'cancelled'  => (bool) $cancelled,
			'error'      => $cancelled ? '' : (string) $job['error'],
			'error_info' => $cancelled ? null : $job['error_info'],
		);
		Job::save( $stored );
	}

	/**
	 * Saves a job at the end of its failure or cancellation, unless the
	 * stored record is no longer its own: a worker that stalled may come
	 * back after another runner replaced or removed the record. The record
	 * is read from the table (Job::get_fresh()): the copy this process
	 * keeps is the one it last wrote, which always names its own job.
	 *
	 * @param array $job Job.
	 * @return bool Whether it was saved.
	 */
	private static function save_own_record( $job ) {
		$stored = Job::get_fresh();
		if ( ! is_array( $stored ) || ! isset( $stored['id'], $job['id'] ) || $stored['id'] !== $job['id'] ) {
			return false;
		}
		Job::save( $job );
		return true;
	}

	/**
	 * Ends a job one of whose steps failed: puts its database and its
	 * directories back, keeps the sandbox closed when the database cannot
	 * be put back, and stores the job as failed with its report.
	 *
	 * @param array      $job        Job.
	 * @param int        $index      The step that failed.
	 * @param string     $message    Its error message.
	 * @param array|null $error_info Error_Info::from_wp_error() of its error.
	 * @param-out array|null $job
	 * @return bool False when the lease is another worker's, found before anything was
	 *              put back, while the directories were, or once live was told that
	 *              the transfer is over: the job is then the stored record, or null
	 *              when none is left, and nothing more was written for it.
	 */
	private static function end_failed_job( &$job, $index, $message, $error_info ) {
		// As for finalize_cancel(): a step can fail in a worker that another
		// one took for dead meanwhile, and the job is then that worker's. The
		// table is asked here, and after each call below that can outlast a
		// lease.
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return false;
		}
		$job['steps'][ $index ]['status']  = 'failed';
		$job['steps'][ $index ]['message'] = $message;
		$job['status']                     = Job::S_FAILED;
		$job['error']                      = $message;
		$job['error_info']                 = $error_info;
		$job['finished_at']                = time();
		Job::log( $job, 'FAILED: ' . $message );
		$db_rolled = self::rollback_database( $job );
		if ( is_wp_error( $db_rolled ) ) {
			Job::log( $job, 'DATABASE ROLLBACK FAILED: ' . $db_rolled->get_error_message() );
		} elseif ( self::complete_finished_sync( $job ) ) {
			return true;
		}
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return false;
		}
		self::note_rolling_back( $job, false );
		$rolled = self::rollback_file_dirs( $job );
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return false;
		}
		$session_closed = Client::end_transfer_session();
		// Live can take minutes to answer.
		if ( ! Job::renew_slice_lock() ) {
			$job = Job::get_fresh();
			return false;
		}
		if ( self::must_stay_closed( $job, $db_rolled ) ) {
			self::keep_sandbox_closed( $job, $db_rolled );
		} else {
			self::lift_guards( $job );
		}
		if ( $rolled > 0 ) {
			Job::log( $job, sprintf( 'Rolled back %d activated file directorie(s).', $rolled ) );
		}
		if ( is_wp_error( $session_closed ) ) {
			Job::log( $job, 'SOURCE TRANSFER SESSION RELEASE FAILED (it will expire automatically): ' . $session_closed->get_error_message() );
		}
		if ( ! is_wp_error( $db_rolled ) ) {
			self::drop_working_tables( $job );
		}
		unset( $job['rolling_back'] );
		if ( self::save_own_record( $job ) ) {
			self::write_report( $job, 'failed' );
		}
		return true;
	}

	/**
	 * The closed state a failed sync left, or null.
	 *
	 * @return array|null since, guard_job, error, kept (one entry per job
	 *                    whose tables were kept: job_id, mapping, tables,
	 *                    runtime_guard_previous).
	 */
	public static function left_swapped() {
		$closed = get_option( self::OPT_LEFT_SWAPPED );
		return is_array( $closed ) && ! empty( $closed['kept'] ) ? $closed : null;
	}

	/**
	 * @param array $closed left_swapped().
	 * @return string[] Ids of the jobs whose tables are kept.
	 */
	private static function kept_job_ids( $closed ) {
		$ids = array();
		foreach ( (array) $closed['kept'] as $entry ) {
			$ids[] = (string) $entry['job_id'];
		}
		return $ids;
	}

	/**
	 * Why a sync with these options may not start on a closed sandbox, or
	 * null. Checked by start_job(), and by the command line before its
	 * prompt.
	 *
	 * @param array $options Sync options, as given.
	 * @return \WP_Error|null
	 */
	public static function closed_state_refusal( $options ) {
		$closed = self::left_swapped();
		if ( null === $closed ) {
			return null;
		}
		if ( empty( $options['db'] ) ) {
			return new \WP_Error(
				'closed_needs_database',
				'A failed sync left this sandbox closed, possibly on live\'s data without the safety rules. Only a sync with the database brings it back to a safe state. Start a sync with Database ticked (no --files-only on the command line).'
			);
		}
		// The sync that ends the closed state drops the tables the failed
		// sync kept: a table it left out would stay live's copy, with the
		// sandbox's own gone.
		$local     = Start_Confirmation::local_tables();
		$prefix    = strtolower( (string) $local['prefix'] );
		$protected = self::CLOSED_STATE_TABLES;
		foreach ( $closed['kept'] as $entry ) {
			foreach ( (array) $entry['mapping'] as $names ) {
				$target      = strtolower( (string) $names['target'] );
				$protected[] = '' !== $prefix && 0 === strpos( $target, $prefix ) ? substr( $target, strlen( $prefix ) ) : $target;
			}
		}
		$resolved = Start_Confirmation::resolve_excluded( isset( $options['excluded_tables'] ) ? $options['excluded_tables'] : array(), $local['tables'], $local['prefix'] );
		$excluded = array_values( array_unique( array_intersect( array_merge( $resolved['kept'], $resolved['unknown'] ), $protected ) ) );
		if ( empty( $excluded ) ) {
			return null;
		}
		return new \WP_Error(
			'closed_needs_database',
			sprintf(
				'A failed sync left this sandbox closed. The sync that brings it back imports every table that sync replaced, and the options, users and usermeta tables. Take %s out of the excluded tables, then start again.',
				implode(
					', ',
					array_map(
						static function ( $name ) use ( $local ) {
							return $local['prefix'] . $name;
						},
						$excluded
					)
				)
			)
		);
	}

	/**
	 * Whether a job that stops without completing must leave the sandbox
	 * closed: its database could not be put back, or a failed sync had left
	 * the sandbox closed before it and it did not complete.
	 *
	 * @param array          $job       Job that failed or was cancelled.
	 * @param int|\WP_Error $db_rolled rollback_database() result.
	 * @return bool
	 */
	private static function must_stay_closed( $job, $db_rolled ) {
		return is_wp_error( $db_rolled ) || null !== self::left_swapped();
	}

	/**
	 * Lifts the traffic guard and puts the email and request blocks back as
	 * they were before the job. After a finalized swap the safety step has
	 * set the blocks, so they stay.
	 *
	 * @param array $job Job.
	 */
	private static function lift_guards( $job ) {
		Safety::end_activation_guard( $job['id'] );
		if ( ! isset( $job['db_swap']['state'] ) || 'finalized' !== $job['db_swap']['state'] ) {
			Safety::restore_runtime_guard( isset( $job['runtime_guard_previous'] ) ? $job['runtime_guard_previous'] : array() );
		}
	}

	/**
	 * Whether the finalize step made a sync final: it dropped the database
	 * backups (the swap is 'finalized'), or it stored `files_final` before
	 * it deleted the first rollback copy. From either point on, the tables
	 * and the copies a rollback would read may be gone, or half deleted,
	 * so nothing of the sync is put back.
	 *
	 * @param mixed $job Job.
	 * @return bool
	 */
	private static function sync_is_final( $job ) {
		if ( ! is_array( $job ) ) {
			return false;
		}
		return ! empty( $job['files_final'] ) || ( isset( $job['db_swap']['state'] ) && 'finalized' === $job['db_swap']['state'] );
	}

	/**
	 * A job asked to stop, or found failed or abandoned, that turns out to
	 * be final (sync_is_final()) had finished: the finalize step was
	 * deleting what a rollback would need, and the worker stopped before
	 * saving. Nothing may be rolled back then, files included: the rest of
	 * finalize runs, and the job is recorded as done.
	 *
	 * @param array|null $job Job; saved and reported when it had finished.
	 * @return bool Whether it had finished.
	 */
	private static function complete_finished_sync( &$job ) {
		if ( ! self::sync_is_final( $job ) ) {
			return false;
		}
		// Clean-up can meet a record that was stored as done. That sync was
		// completed and reported: nothing is left to run or to report again.
		if ( Job::S_DONE === $job['status'] ) {
			return true;
		}
		$swap_final                     = isset( $job['db_swap']['state'] ) && 'finalized' === $job['db_swap']['state'];
		$job['status']                  = Job::S_DONE;
		$job['error']                   = '';
		$job['error_info']              = null;
		$job['cancel_requested']        = false;
		$job['finished_at']             = time();
		$job['heartbeat']               = time();
		$job['activation_guard_active'] = false;
		foreach ( $job['steps'] as $index => $step ) {
			if ( 'done' !== $step['status'] && 'skipped' !== $step['status'] ) {
				$job['steps'][ $index ]['status'] = 'done';
			}
		}
		$job['current'] = count( $job['steps'] );
		unset( $job['rolling_back'] );
		Job::log(
			$job,
			$swap_final
				? 'The sync had already finished: its database swap was finalized before the worker stopped. The rest of its finalize step ran now.'
				: 'The sync had already finished: its finalize step had stored it as final before it was stopped. Nothing of it was rolled back, and the rest of that step ran now.'
		);
		Safety::end_activation_guard( $job['id'] );
		Client::end_transfer_session();
		self::finish_finalize( $job );
		Job::clear_cancel_request();
		Job::save( $job );
		self::write_report( $job );
		return true;
	}

	/**
	 * The sandbox may run on live's tables with no safety rule applied:
	 * the swap ran and could not be undone, or an earlier sync left it so.
	 * Lifting the traffic guard or the email and request blocks would open
	 * it as it is, so the guard is renewed and the blocks stay, the tables
	 * that hold the earlier data are recorded in the closed state, and the
	 * job error says what state the sandbox is in. Working tables are
	 * dropped by the caller only after a rollback that succeeded.
	 *
	 * @param array          $job       Job that failed or was cancelled.
	 * @param int|\WP_Error $db_rolled rollback_database() result.
	 */
	private static function keep_sandbox_closed( &$job, $db_rolled ) {
		$closed = self::left_swapped();
		if ( null === $closed ) {
			$closed = array(
				'since' => time(),
				'kept'  => array(),
			);
		}
		$kept = null;
		if ( is_wp_error( $db_rolled ) && ! in_array( (string) $job['id'], self::kept_job_ids( $closed ), true ) ) {
			$kept              = array(
				'job_id'                 => (string) $job['id'],
				'mapping'                => self::kept_swap_mapping( $job ),
				'tables'                 => isset( $job['working_tables'] ) ? array_values( (array) $job['working_tables'] ) : array(),
				'runtime_guard_previous' => isset( $job['runtime_guard_previous'] ) ? $job['runtime_guard_previous'] : array(),
			);
			$closed['kept'][]  = $kept;
		}
		$job['kept_closed'] = true;
		$cause              = is_wp_error( $db_rolled )
			? 'The database could not be put back: ' . $db_rolled->get_error_message()
			: 'The sandbox is as an earlier failed sync left it.';
		$state              = 'It may be running on live\'s data without the safety rules. It stays closed to visitors for the next hour, and email and outbound requests stay blocked until a sync completes.';
		$job['error']       = trim( ( isset( $job['error'] ) ? (string) $job['error'] : '' ) . ' ' . $cause . ' ' . $state );
		$job['error_info']  = Error_Info::from_wp_error( new \WP_Error( 'database_left_swapped', $job['error'] ) );
		Job::log( $job, 'SANDBOX KEPT CLOSED: ' . $cause . ( is_wp_error( $db_rolled ) ? ' The traffic guard, the email and request blocks, and the working tables stay.' : ' The traffic guard and the email and request blocks stay.' ) );
		if ( null !== $kept ) {
			$pairs = array();
			foreach ( $kept['mapping'] as $names ) {
				$pairs[] = ! empty( $names['had_target'] ) ? $names['backup'] . ' (was ' . $names['target'] . ')' : $names['target'] . ' (new; moves to ' . $names['shadow'] . ')';
			}
			Job::log( $job, 'Earlier tables kept: ' . ( empty( $pairs ) ? 'none found' : implode( ', ', $pairs ) ) . '. A sync with the database replaces them; `wp sandbox-sync restore-earlier-tables` puts them back.' );
		}
		$closed['guard_job'] = (string) $job['id'];
		$closed['error']     = $job['error'];
		update_option( self::OPT_LEFT_SWAPPED, $closed, false );
		$guarded = Safety::begin_activation_guard( $job['id'], true );
		if ( is_wp_error( $guarded ) ) {
			Job::log( $job, 'The traffic guard could not be renewed: ' . $guarded->get_error_message() );
		}
	}

	/**
	 * Puts back the tables a failed sync kept, newest first, and opens the
	 * sandbox on them: what the rollback of that sync could not do. Each
	 * rename brings back the options table that was in place before that
	 * sync swapped, with its job row and closed state as they stood then,
	 * so the loop reads the closed state again after each one.
	 *
	 * A reset on record that changed links, so that its row holds a journal,
	 * has every directory it activated put back before the first rename,
	 * content first and then links (undo_abandoned_reset()). A reset that had
	 * no link to change holds no journal: like an ordinary sync on record it
	 * is not touched, and a directory it still holds activated keeps live's
	 * content, with what it replaced in its .sandbox-sync-bak-* copy.
	 *
	 * @return int|\WP_Error Tables put back. With no table renamed: reset_restore_incomplete
	 *                       when a link or a folder that reset moved cannot be put back,
	 *                       rollback_incomplete when the content of a directory cannot
	 *                       (rollback_unfinished()). Each message names what is left and
	 *                       where it is kept.
	 */
	public static function restore_earlier_tables() {
		global $wpdb;
		$closed = self::left_swapped();
		if ( null === $closed ) {
			return new \WP_Error( 'not_left_swapped', 'No failed sync left this sandbox closed: there are no kept tables to put back.' );
		}
		// Another sync on record may hold tables or activated directories of
		// its own, which the restore would orphan: renaming the options table
		// back takes its job row away. However long it has been quiet, it is
		// settled first.
		$job = Job::get();
		if ( is_array( $job ) && ! empty( $job['id'] ) && ! in_array( (string) $job['id'], self::kept_job_ids( $closed ), true ) ) {
			if ( Job::is_active( $job ) ) {
				return new \WP_Error( 'job_not_settled', sprintf( 'Sync %s has not finished. Cancel it (wp sandbox-sync cancel) and let it stop, or, if it no longer runs, remove it with wp sandbox-sync cleanup; then put the earlier tables back.', $job['id'] ) );
			}
			if ( array() !== self::existing_working_tables( $job ) ) {
				return new \WP_Error( 'job_not_settled', sprintf( 'Sync %s left tables of its own. Remove them with wp sandbox-sync cleanup, then put the earlier tables back.', $job['id'] ) );
			}
		}
		if ( ! Job::acquire_slice_lock( 'restore' ) ) {
			return new \WP_Error( 'restore_busy', 'Another worker holds the job lease. Retry in a few minutes.' );
		}
		$restored  = 0;
		$guard_job = isset( $closed['guard_job'] ) ? (string) $closed['guard_job'] : '';
		$entry     = null;
		$settled   = false;
		try {
			while ( null !== $closed ) {
				$entry   = end( $closed['kept'] );
				$mapping = $entry['mapping'];
				if ( empty( $mapping ) || ! self::database_swap_looks_active( $mapping ) ) {
					return new \WP_Error( 'restore_state', sprintf( 'The tables kept by sync %s are not laid out as its swap left them, so nothing more was renamed (%d table(s) put back before). See "Ambiguous database state" in docs/RECOVERY.md.', $entry['job_id'], $restored ) );
				}
				// A reset on record that changed links may still hold its
				// directories as it laid them out: links applied, content
				// swapped. The job row in the options table in place is the
				// only record that says so. The table the first rename brings
				// back holds that job as it was stored before its swap, when
				// nothing had moved. So every directory that row lists as
				// activated is put back from it, content first and then links,
				// before any table is renamed. When an entry cannot be put
				// back, no table is renamed. The row is read under the lease,
				// which no worker of that job holds, so it is used whatever
				// status it stores.
				if ( ! $settled ) {
					$settled   = true;
					$on_record = Job::get_fresh();
					if ( is_array( $on_record ) && ! empty( $on_record['reset_links'] ) ) {
						$put_back = self::undo_abandoned_reset( $on_record );
						if ( is_wp_error( $put_back ) ) {
							return $put_back;
						}
						// The links are back. A directory whose content is not,
						// for an entry that could not be removed or moved, still
						// has its rollback copy, and that row is the only record
						// of where the copy is and of what is left to do: it too
						// would go with the first rename.
						$kept = array();
						foreach ( isset( $on_record['working_dirs'] ) && is_array( $on_record['working_dirs'] ) ? $on_record['working_dirs'] : array() as $dir => $state ) {
							if ( self::rollback_unfinished( $state ) ) {
								$kept[ $dir ] = $state;
							}
						}
						if ( ! empty( $kept ) ) {
							$names = array();
							foreach ( array_keys( $kept ) as $dir ) {
								$names[] = $dir . '/';
							}
							return new \WP_Error(
								'rollback_incomplete',
								sprintf(
									1 === count( $names ) ? 'A reset that stopped could not put %s back as it was, so no table was renamed. %s' : 'A reset that stopped could not put %s back as they were, so no table was renamed. %s',
									self::name_series( $names ),
									self::rollback_remainder_text( $kept, 'run wp sandbox-sync restore-earlier-tables again: it moves the rest back itself.' )
								)
							);
						}
					}
				}
				$renames = array();
				foreach ( $mapping as $names ) {
					$renames[] = $wpdb->prepare( '%i TO %i', $names['target'], $names['shadow'] );
					if ( ! empty( $names['had_target'] ) ) {
						$renames[] = $wpdb->prepare( '%i TO %i', $names['backup'], $names['target'] );
					}
				}
				if ( false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every rename fragment is prepared with identifier placeholders.
					return new \WP_Error( 'restore_failed', 'Putting the earlier tables back failed: ' . $wpdb->last_error );
				}
				$restored += count( $mapping );
				wp_cache_flush();
				Job::reassert_slice_lock();
				// The copies of live's tables, now under their shadow names,
				// and the job's other working tables.
				self::drop_working_tables( array( 'working_tables' => $entry['tables'] ) );
				$next = self::left_swapped();
				if ( null !== $next && in_array( (string) $entry['job_id'], self::kept_job_ids( $next ), true ) ) {
					// A sync that did not replace the options table leaves the
					// closed state where it was, rather than taking it away
					// with the table.
					if ( in_array( $wpdb->options, array_column( $mapping, 'target' ), true ) ) {
						return new \WP_Error( 'restore_state', sprintf( 'The options table put back still records sync %s as kept; stopped after %d table(s).', $entry['job_id'], $restored ) );
					}
					$next['kept'] = array_values(
						array_filter(
							$next['kept'],
							static function ( $kept ) use ( $entry ) {
								return (string) $kept['job_id'] !== (string) $entry['job_id'];
							}
						)
					);
					if ( empty( $next['kept'] ) ) {
						delete_option( self::OPT_LEFT_SWAPPED );
						$next = null;
					} else {
						update_option( self::OPT_LEFT_SWAPPED, $next, false );
					}
				}
				$closed = $next;
			}

			// The job row put back is the oldest kept sync as it was right
			// before its swap: running. Nothing may resume it.
			$job = Job::get();
			if ( is_array( $job ) && null !== $entry && hash_equals( (string) $entry['job_id'], (string) $job['id'] ) ) {
				$job['status']      = Job::S_FAILED;
				$job['db_swap']     = array( 'state' => 'rolled_back' ) + (array) $job['db_swap'];
				$job['finished_at'] = time();
				$job['heartbeat']   = time();
				$job['error']       = 'The database swap of this sync could not be undone by the sync itself; its earlier tables were put back with `wp sandbox-sync restore-earlier-tables`.';
				$job['error_info']  = Error_Info::from_wp_error( new \WP_Error( 'earlier_tables_restored', $job['error'] ) );
				if ( isset( $job['steps'][ $job['current'] ] ) ) {
					$job['steps'][ $job['current'] ]['status'] = 'failed';
				}
				Job::log( $job, sprintf( 'Earlier tables put back: %d table(s). The sandbox is open again on the data it had before this sync.', $restored ) );
				Job::save( $job );
				self::write_report( $job, 'failed' );
			}
			if ( '' !== $guard_job ) {
				Safety::end_activation_guard( $guard_job );
			}
			if ( null !== $entry ) {
				Safety::end_activation_guard( $entry['job_id'] );
				Safety::restore_runtime_guard( $entry['runtime_guard_previous'] );
			}
			Job::clear_cancel_request();
			return $restored;
		} finally {
			Job::release_slice_lock();
		}
	}

	/**
	 * Renews the fenced lease and publishes a heartbeat from inside long steps.
	 *
	 * @return true|\WP_Error
	 */
	private static function checkpoint( &$job, $maintain_source = true, $lease_ttl = null ) {
		if ( Job::is_cancel_requested( $job['id'] ) ) {
			return new \WP_Error( 'job_cancelled', 'Cancellation requested.' );
		}
		if ( ! Job::renew_slice_lock( $lease_ttl ) ) {
			return new \WP_Error( 'lease_lost', 'Job execution lease was lost; stopping before further mutation.' );
		}
		if ( $maintain_source ) {
			$maintained = self::maintain_source_transfer( $job );
			if ( is_wp_error( $maintained ) ) {
				return $maintained;
			}
		}
		if ( ! empty( $job['activation_guard_active'] ) ) {
			$guarded = Safety::begin_activation_guard( $job['id'] );
			if ( is_wp_error( $guarded ) ) {
				return $guarded;
			}
		}
		$job['heartbeat'] = time();
		Job::save( $job );
		return true;
	}

	/** @return true|\WP_Error */
	public static function checkpoint_public( &$job, $maintain_source = true, $lease_ttl = null ) {
		return self::checkpoint( $job, $maintain_source, $lease_ttl );
	}

	/** @return array */
	public static function build_replacement_pairs_public( $source_site ) {
		return self::build_replacement_pairs( $source_site );
	}

	/** @return int */
	public static function database_statement_limit_public( $packet = null ) {
		return self::database_statement_limit( $packet );
	}

	/**
	 * Removes any finished/failed job record and leftover working tables.
	 */
	public static function cleanup() {
		// Putting directories back can take minutes, here in the request of
		// a page: as for start_job(), it is not ended part way with the lease
		// still taken.
		set_time_limit( 0 );
		ignore_user_abort( true );
		$job = Job::get();
		if ( Job::is_active( $job ) && ( time() - (int) $job['heartbeat'] ) < self::STALE_JOB_SECONDS ) {
			return new \WP_Error( 'job_running', 'A sync is running; cancel it instead.' );
		}
		$job_id = is_array( $job ) && isset( $job['id'] ) ? $job['id'] : '';
		if ( ! Job::acquire_slice_lock( $job_id ) ) {
			return new \WP_Error( 'cleanup_busy', 'Cleanup could not acquire the job lease; another worker is still active.' );
		}
		// The record is read again now that the lease is held, from the
		// table, and that copy is the one acted on: a start may have run
		// whole since the read above, and created a job.
		$job = Job::get_fresh();
		if ( Job::is_active( $job ) && ( time() - (int) $job['heartbeat'] ) < self::STALE_JOB_SECONDS ) {
			Job::release_slice_lock();
			return new \WP_Error( 'job_running', 'A sync is running; cancel it instead.' );
		}
		$db_rolled = self::rollback_database( $job );
		if ( is_wp_error( $db_rolled ) ) {
			Job::release_slice_lock();
			if ( null !== self::left_swapped() ) {
				return new \WP_Error( 'database_left_swapped', $db_rolled->get_error_message() . ' Cleanup does not remove the tables of a sandbox a failed sync left closed: run a sync with the database, or `wp sandbox-sync restore-earlier-tables`.' );
			}
			return $db_rolled;
		}
		if ( ! self::complete_finished_sync( $job ) ) {
			// A job whose worker stopped is stored as failed before its
			// directories are put back, as a start that takes it over does.
			// This clean-up can be killed in its turn, and the record of a
			// reset may outlive it (below): a record that still read as
			// running would be taken up by the next slice, on directories
			// that are no longer as its steps left them, and would refuse the
			// next clean-up and the next start.
			if ( Job::is_active( $job ) ) {
				$job['status']      = Job::S_FAILED;
				$job['error']       = 'Job abandoned (no heartbeat).';
				$job['error_info']  = Error_Info::from_wp_error( new \WP_Error( 'job_abandoned', $job['error'] ) );
				$job['finished_at'] = time();
				Job::save( $job );
			}
			self::rollback_file_dirs( $job );
			if ( ! Job::renew_slice_lock() ) {
				return new \WP_Error( 'cleanup_busy', 'Another worker took the job lease while the directories were being put back. Retry shortly.' );
			}
		}
		// The record of a reset is not removed while an entry it moved is
		// not back: it is the only account of where that entry is.
		if ( is_array( $job ) && ! empty( $job['reset_links'] ) ) {
			$put_back = self::undo_abandoned_reset( $job );
			if ( is_wp_error( $put_back ) ) {
				$opened = 'lease_lost' === $put_back->get_error_code() ? true : self::open_after_refused_cleanup( $job );
				Job::release_slice_lock();
				return is_wp_error( $opened ) ? $opened : $put_back;
			}
			// Nor while the content of a directory is not back: the rollback
			// goes on past an entry it cannot remove or move, so the links
			// can all be back while the rollback copy still holds an entry.
			// The record is the only account of that copy too.
			$kept = array();
			foreach ( isset( $job['working_dirs'] ) && is_array( $job['working_dirs'] ) ? $job['working_dirs'] : array() as $dir => $state ) {
				if ( self::rollback_unfinished( $state ) ) {
					$kept[ $dir ] = $state;
				}
			}
			if ( ! empty( $kept ) ) {
				$opened = self::open_after_refused_cleanup( $job );
				Job::release_slice_lock();
				if ( is_wp_error( $opened ) ) {
					return $opened;
				}
				$names = array();
				foreach ( array_keys( $kept ) as $dir ) {
					$names[] = $dir . '/';
				}
				return new \WP_Error(
					'rollback_incomplete',
					sprintf(
						1 === count( $names ) ? 'A reset that stopped could not put %s back as it was, so its record was not removed. %s' : 'A reset that stopped could not put %s back as they were, so its record was not removed. %s',
						self::name_series( $names ),
						self::rollback_remainder_text( $kept, 'clean up again (wp sandbox-sync cleanup): it moves the rest back itself.' )
					)
				);
			}
		}
		// A sandbox a failed sync left closed stays closed: cleanup removes
		// this job's leftovers, not the closed state.
		if ( is_array( $job ) && ! empty( $job['id'] ) && null === self::left_swapped() ) {
			Safety::end_activation_guard( $job['id'] );
		}
		Client::end_transfer_session();
		// Live can take minutes to answer, and the lease of a clean-up over a
		// job whose heartbeat is old is one a start takes at once. Once it is
		// another worker's, the record on file may be a new job's: no table
		// is dropped and no record removed. The table is asked again before
		// the record goes, since dropping tables takes a moment too.
		if ( ! Job::renew_slice_lock() ) {
			return new \WP_Error( 'cleanup_busy', 'Another worker took the job lease while this clean-up waited on live. Nothing more was removed. Retry shortly.' );
		}
		$dropped = self::drop_working_tables( $job );
		if ( ! Job::renew_slice_lock() ) {
			return new \WP_Error( 'cleanup_busy', 'Another worker took the job lease while this clean-up dropped the working tables. The job record was not removed. Retry shortly.' );
		}
		Job::delete();
		Job::clear_cancel_request();
		Job::release_slice_lock();
		return $dropped;
	}

	/**
	 * What a clean-up that keeps the record of a reset still does before it
	 * answers with its refusal. That record reads as failed from then on, so
	 * no start takes it over, and a take-over is where a start ends the
	 * transfer session and lifts the guards of a job that stopped
	 * (start_job()). Left as they were, the guard of the reset would keep the
	 * site closed to visitors until the next start or until it lapsed.
	 *
	 * The guard stays while a failed sync left the sandbox closed, as for any
	 * clean-up. The record and the rollback copies are kept.
	 *
	 * @param array $job The record, of a job that is no longer running. Saved when it said the guard was on.
	 * @return true|\WP_Error cleanup_busy, with the guard and the record untouched, when the lease
	 *                        became another worker's while live was asked to end the session.
	 */
	private static function open_after_refused_cleanup( array &$job ) {
		Client::end_transfer_session();
		// Live can take minutes to answer, longer than the lease lasts.
		if ( ! Job::renew_slice_lock() ) {
			return new \WP_Error( 'cleanup_busy', 'Another worker took the job lease while this clean-up waited on live. Retry shortly.' );
		}
		if ( empty( $job['id'] ) || ! empty( $job['kept_closed'] ) || null !== self::left_swapped() ) {
			return true;
		}
		Safety::end_activation_guard( $job['id'] );
		if ( ! empty( $job['activation_guard_active'] ) ) {
			$job['activation_guard_active'] = false;
			Job::save( $job );
		}
		return true;
	}

	public static function schedule_worker() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 2, self::CRON_HOOK );
		}
	}

	/**
	 * Cron worker entry point.
	 */
	public static function cron_worker() {
		self::process_slice( 20 );
	}

	// -- Slice processing ---------------------------------------------------------

	/**
	 * Processes queued steps for up to $budget seconds. Safe to call from
	 * anywhere: returns immediately if another process holds the slice lock.
	 *
	 * @return array|null The job after processing.
	 */
	public static function process_slice( $budget = 15 ) {
		// Read from the table: `wp sandbox-sync run` calls this again and
		// again in one process, and another worker may have run the job, or
		// ended it, since that process last read or stored the record.
		$job = Job::get_fresh();
		if ( ! Job::is_active( $job ) ) {
			return $job;
		}
		$job_id = $job['id'];
		if ( ! Job::acquire_slice_lock( $job_id ) ) {
			return $job;
		}
		// And again now that the lease is held: the worker that held it until
		// then may have stored steps, ended the job, or made way for another.
		$job = Job::get_fresh();
		if ( ! Job::is_active( $job ) || $job_id !== $job['id'] ) {
			Job::release_slice_lock();
			return $job;
		}

		set_time_limit( 0 );
		ignore_user_abort( true );
		$slice_start          = time();
		$lease_lost           = false;
		$session_checked      = false;
		self::$slice_deadline = $slice_start + max( 1, (int) $budget );

		try {
			while ( Job::is_active( $job ) && $job['current'] < count( $job['steps'] ) ) {
				// A job that notes its directories are being put back for a step
				// that failed is ended as failed, below, also when a cancellation
				// was requested since: the page shows such a job as running, and
				// a job ended as cancelled would lose the error of that step.
				$failing = ! empty( $job['rolling_back'] ) && is_array( $job['rolling_back'] ) && empty( $job['rolling_back']['cancelled'] );
				// Another request may have cancelled the job mid-slice.
				if ( ! $failing && Job::is_cancel_requested( $job['id'] ) ) {
					self::finalize_cancel( $job );
					break;
				}
				if ( ! Job::renew_slice_lock() ) {
					$lease_lost = true;
					break;
				}

				$index = $job['current'];
				// A worker stopped while it put the directories of this job
				// back (note_rolling_back()). They are no longer as the steps
				// left them, so no step runs again: the job is ended the way
				// that worker was ending it.
				if ( ! empty( $job['rolling_back'] ) && is_array( $job['rolling_back'] ) ) {
					$begun = $job['rolling_back'];
					if ( ! empty( $begun['cancelled'] ) ) {
						self::finalize_cancel( $job );
					} elseif ( ! self::end_failed_job( $job, $index, isset( $begun['error'] ) ? (string) $begun['error'] : '', isset( $begun['error_info'] ) && is_array( $begun['error_info'] ) ? $begun['error_info'] : null ) ) {
						$lease_lost = true;
					} elseif ( is_array( $job ) && Job::is_cancel_requested( $job['id'] ) ) {
						// The request came for a job that was already failing,
						// and that job has ended.
						Job::clear_cancel_request();
					}
					break;
				}
				// The state of a directory says an undo removed what the swap
				// brought into it (`swap_cleared`): that directory is part way
				// back to what it held before the sync, whatever left the record
				// reading as running with no note of a rollback. No step runs on
				// it either. The job is ended as failed, which finishes putting
				// its directories back.
				$cut_off = array();
				foreach ( isset( $job['working_dirs'] ) && is_array( $job['working_dirs'] ) ? $job['working_dirs'] : array() as $dir => $state ) {
					if ( is_array( $state ) && ! empty( $state['swap_cleared'] ) ) {
						$cut_off[] = $dir . '/';
					}
				}
				if ( ! empty( $cut_off ) ) {
					$ended = new \WP_Error( 'rollback_cut_off', sprintf( 'A worker stopped while it was putting back what this sync had replaced in %s. The sync was not resumed from there: its directories are being put back as they were before it.', implode( ', ', $cut_off ) ) );
					if ( ! self::end_failed_job( $job, $index, $ended->get_error_message(), Error_Info::from_wp_error( $ended ) ) ) {
						$lease_lost = true;
					}
					break;
				}
				$job['steps'][ $index ]['status'] = 'running';
				// A yielded step keeps its original start time across re-entries.
				if ( empty( $job['steps'][ $index ]['yielded'] ) || empty( $job['steps'][ $index ]['started_at'] ) ) {
					$job['steps'][ $index ]['started_at'] = time();
				}
				$job['heartbeat'] = time();
				Job::save( $job );

				$session_ready = true;
				if ( ! $session_checked ) {
					$session_ready   = self::maintain_source_transfer( $job );
					$session_checked = true;
					// Live can take minutes to answer. A worker that took the
					// job over since may have run this step, or ended the job.
					if ( ! Job::renew_slice_lock() ) {
						$lease_lost = true;
						break;
					}
				}
				// A failure is checked for a full disk against the warnings
				// PHP raised during this step.
				$full_warning = null;
				Disk_Space::watch_writes();
				try {
					$result = is_wp_error( $session_ready ) ? $session_ready : self::run_step( $job, $index );
				} finally {
					$full_warning = Disk_Space::stop_watching();
				}
				// A step can outlast the lease and still go through, as one that
				// waited minutes for live. The record is then another worker's:
				// stored from here, a job that worker had completed would read
				// as running again, with steps to run on working tables and
				// rollback copies that are gone.
				if ( ! Job::renew_slice_lock() ) {
					$lease_lost = true;
					break;
				}
				// Cancellation can arrive while a blocking source request is in
				// progress. Prefer the operator's cancellation over classifying the
				// source's cooperative abort response as an ordinary job failure.
				if ( Job::is_cancel_requested( $job['id'] ) ) {
					self::finalize_cancel( $job );
					break;
				}

				$job['steps'][ $index ]['finished_at'] = time();
				if ( is_wp_error( $result ) ) {
					if ( 'job_cancelled' === $result->get_error_code() ) {
						self::finalize_cancel( $job );
						break;
					}
					if ( 'lease_lost' === $result->get_error_code() ) {
						$lease_lost = true;
						break;
					}
					$result = Disk_Space::recognise_full( $result, $full_warning );
					if ( ! self::end_failed_job( $job, $index, $result->get_error_message(), Error_Info::from_wp_error( $result ) ) ) {
						$lease_lost = true;
					}
					break;
				}

				if ( ! empty( $result['yield'] ) ) {
					// The step committed durable progress and paused at the slice
					// deadline; it stays current and re-enters on the next tick.
					// This bounds every worker process to one slice budget so a
					// platform request kill can no longer strand a long step.
					$job['steps'][ $index ]['status']  = 'running';
					$job['steps'][ $index ]['yielded'] = true;
					if ( ! empty( $result['message'] ) ) {
						$job['steps'][ $index ]['message'] = $result['message'];
					}
					$job['heartbeat'] = time();
					Job::save( $job );
					break;
				}

				$job['steps'][ $index ]['status']  = ! empty( $result['skipped'] ) ? 'skipped' : 'done';
				$job['steps'][ $index ]['message'] = $result['message'];
				$job['steps'][ $index ]['yielded'] = false;
				Job::log( $job, $result['message'] );
				++$job['current'];

				if ( $job['current'] >= count( $job['steps'] ) ) {
					$job['status']      = Job::S_DONE;
					$job['finished_at'] = time();
					Job::log( $job, sprintf( 'Sync complete in %s.', Job::format_duration( time() - (int) $job['created_at'] ) ) );
				}

				$job['heartbeat'] = time();
				Job::save( $job );

				if ( ( time() - $slice_start ) >= $budget ) {
					break;
				}
			}
		} finally {
			self::$slice_deadline = null;
			Job::release_slice_lock();
		}

		if ( $lease_lost ) {
			// Never overwrite the successor's state after fencing. The answer is
			// the record on file, read from the table: this worker's own copy
			// still says that the job runs, which it may not. When it does, a
			// foreground poll or the worker scheduled below will reacquire the
			// lease and replay the current idempotent step immediately.
			$job = Job::get_fresh();
		}
		if ( Job::is_active( $job ) && ! empty( $job['background'] ) ) {
			self::schedule_worker();
		}

		return $job;
	}

	// -- Step planning --------------------------------------------------------------

	/**
	 * Builds the step list that follows the manifest step. Pure function
	 * (unit-tested): no I/O, no globals.
	 *
	 * @param array $manifest ['site' =>, 'tables' =>, 'dirs' =>].
	 * @param array $options  Normalized job options.
	 * @return array[] Steps.
	 */
	public static function plan_steps_from_manifest( $manifest, $options ) {
		$steps = array();
		$dirs  = array();

		$source_prefix = isset( $manifest['site']['prefix'] ) ? $manifest['site']['prefix'] : '';

		foreach ( (array) $options['dirs'] as $dir ) {
			if ( in_array( $dir, (array) $manifest['dirs'], true ) ) {
				$dirs[]  = $dir;
				$steps[] = Job::make_step( 'dir_plan', "Plan files: {$dir}/", array( 'dir' => $dir ) );
			}
		}
		$fast_uploads = in_array( 'uploads', $dirs, true ) && ! empty( $options['incremental'] ) && ! empty( $options['uploads_fast'] );
		if ( ! empty( $options['db'] ) ) {
			$steps[] = Job::make_step( 'refresh_manifest', 'Refresh the database manifest after online pre-copy' );
		}
		if ( $fast_uploads ) {
			$steps[] = Job::make_step( 'uploads_finalize', 'Guard sandbox and close the final uploads delta' );
		}

		if ( ! empty( $options['db'] ) ) {
			$table_steps = array();
			foreach ( (array) $manifest['tables'] as $table ) {
				$suffix = ( '' !== $source_prefix && 0 === strpos( $table['name'], $source_prefix ) )
					? substr( $table['name'], strlen( $source_prefix ) )
					: $table['name'];
				if ( in_array( strtolower( $suffix ), (array) $options['excluded_tables'], true ) ) {
					continue;
				}
				$schema_only = in_array( strtolower( $suffix ), (array) ( $options['schema_only_tables'] ?? array() ), true );
				$table_steps[] = Job::make_step(
					'table',
					$schema_only
						? "Prepare empty schema-only table: {$table['name']}"
						: "Import table: {$table['name']} (~{$table['rows']} rows)",
					array(
						'table'       => $table['name'],
						'schema_only' => $schema_only,
					)
				);
			}
			// posts before postmeta so the row plan exists before meta is scoped.
			usort(
				$table_steps,
				function ( $a, $b ) use ( $source_prefix ) {
					$rank = function ( $step ) use ( $source_prefix ) {
						$name = isset( $step['args']['table'] ) ? (string) $step['args']['table'] : '';
						$suf  = Table_Delta::table_suffix( $name, $source_prefix );
						if ( 'posts' === $suf ) {
							return 0;
						}
						if ( 'postmeta' === $suf ) {
							return 1;
						}
						return 2;
					};
					return $rank( $a ) - $rank( $b );
				}
			);
			foreach ( $table_steps as $step ) {
				$steps[] = $step;
			}
			$steps[] = Job::make_step( 'validate_db', 'Check the imported snapshot against the live database' );
			$steps[] = Job::make_step( 'search_replace', 'Search & replace URLs' );
			$steps[] = Job::make_step( 'activate', 'Activate database under the sandbox traffic guard' );
		}
		foreach ( $dirs as $dir ) {
			$steps[] = Job::make_step( 'dir_activate', "Activate files: {$dir}/", array( 'dir' => $dir ) );
		}
		$steps[] = Job::make_step( 'safety', 'Apply sandbox safety rules to the activated snapshot' );

		$steps[] = Job::make_step( 'finalize', 'Finalize sync and remove rollback data' );

		return $steps;
	}

	/** Exact database scope used both for initial binding and session recovery. */
	public static function transfer_table_scope( $job ) {
		$scope = array(
			'tables'             => array(),
			'schema_only_tables' => array(),
		);
		if ( empty( $job['options']['db'] ) || empty( $job['manifest']['tables'] ) ) {
			return $scope;
		}
		$prefix      = isset( $job['manifest']['site']['prefix'] ) ? (string) $job['manifest']['site']['prefix'] : '';
		$excluded    = array_map( 'strtolower', (array) ( $job['options']['excluded_tables'] ?? array() ) );
		$schema_only = array_map( 'strtolower', (array) ( $job['options']['schema_only_tables'] ?? array() ) );
		foreach ( (array) $job['manifest']['tables'] as $table ) {
			if ( ! is_array( $table ) || empty( $table['name'] ) ) {
				continue;
			}
			$name   = (string) $table['name'];
			$suffix = '' !== $prefix && 0 === strpos( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : $name;
			$suffix = strtolower( $suffix );
			if ( in_array( $suffix, $excluded, true ) ) {
				continue;
			}
			$scope['tables'][] = $name;
			if ( in_array( $suffix, $schema_only, true ) ) {
				$scope['schema_only_tables'][] = $name;
			}
		}
		return $scope;
	}

	/** Renews local-work keepalive or narrowly reopens an expired source grant. */
	private static function maintain_source_transfer( &$job ) {
		$scope      = self::transfer_table_scope( $job );
		$maintained = Client::maintain_transfer_session( $job['options'], $scope['tables'], $scope['schema_only_tables'] );
		if ( is_wp_error( $maintained ) ) {
			return $maintained;
		}
		if ( 'reopened' === $maintained ) {
			Job::log( $job, 'Reopened an expired source transfer session with the same job ID and exact directory/table scope; resuming from the durable batch checkpoint.' );
		}
		return true;
	}

	// -- Step executors ---------------------------------------------------------------

	/**
	 * @param array $job   By reference; steps may be inserted.
	 * @param int   $index Step being executed.
	 * @return array|\WP_Error [ 'message' => string, 'skipped' => bool? ]
	 */
	private static function run_step( &$job, $index ) {
		$step = $job['steps'][ $index ];
		$args = $step['args'];

		switch ( $step['type'] ) {
			case 'transfer_session':
				return self::step_transfer_session( $job );
			case 'manifest':
				return self::step_manifest( $job, $index );
			case 'refresh_manifest':
				return self::step_refresh_manifest( $job );
			case 'dir_plan':
				return self::step_dir_plan( $job, $index, $args['dir'] );
			case 'dir_fetch':
				return self::step_dir_fetch( $job, $args['dir'], $args['batch_file'], isset( $args['scope'] ) ? (string) $args['scope'] : '' );
			case 'dir_file':
				return self::step_dir_file( $job, $args['dir'], $args['entry'], isset( $args['scope'] ) ? (string) $args['scope'] : '' );
			case 'uploads_bulk':
				return self::step_uploads_bulk_baseline( $job, $index, $args );
			case 'uploads_finalize':
				return self::step_uploads_finalize( $job, $index );
			case 'dir_activate':
				return self::step_dir_activate( $job, $args['dir'] );
			case 'table':
				return self::step_table( $job, $args['table'], ! empty( $args['schema_only'] ) );
			case 'validate_db':
				return self::step_validate_db( $job );
			case 'search_replace':
				return self::step_search_replace( $job );
			case 'swap':
				return self::step_swap( $job );
			case 'activate':
				return self::step_activate( $job );
			case 'safety':
				return self::step_safety( $job );
			case 'finalize':
				return self::step_finalize( $job );
		}
		return new \WP_Error( 'bad_step', "Unknown step type: {$step['type']}" );
	}

	/**
	 * Rebinds row/checksum/schema metadata right before table import. Online
	 * pre-copy can take hours; ordinary live writes during that time must become
	 * part of this snapshot rather than being exported from stale metadata.
	 */
	private static function step_refresh_manifest( &$job ) {
		$manifest = Client::get_json( 'manifest', array( 'checksums' => 1 ) );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		if ( ! isset( $manifest['site']['protocol'], $manifest['tables'] ) || SANDBOX_SYNC_PROTOCOL !== (int) $manifest['site']['protocol'] ) {
			return new \WP_Error( 'refresh_manifest', 'Source returned an invalid refreshed database manifest.' );
		}
		$old_names = array_column( (array) $job['manifest']['tables'], 'name' );
		$new_names = array_column( (array) $manifest['tables'], 'name' );
		sort( $old_names, SORT_STRING );
		sort( $new_names, SORT_STRING );
		if ( $old_names !== $new_names ) {
			return new \WP_Error( 'table_set_changed', 'The live table set changed during online file pre-copy. Retry to build a new exact plan.' );
		}
		$preflight = self::database_preflight( $manifest, $job['options'] );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		$job['preflight']          = array_merge( (array) $job['preflight'], $preflight );
		$job['manifest']['site']   = $manifest['site'];
		$job['manifest']['tables'] = $manifest['tables'];

		// Re-evaluate the options/users/usermeta consistency group against the
		// refreshed checksums. If any member changed during pre-copy, import all.
		$prefix   = (string) $manifest['site']['prefix'];
		$identity = array( $prefix . 'options', $prefix . 'users', $prefix . 'usermeta' );
		$by_name  = array();
		foreach ( (array) $manifest['tables'] as $table ) {
			$by_name[ $table['name'] ] = $table;
		}
		if ( ! empty( $job['options']['incremental'] ) && 3 === count( array_intersect( $identity, array_keys( $by_name ) ) ) ) {
			$state = get_option( self::OPT_TABLE_STATE );
			$state = is_array( $state ) ? $state : array();
			$all_unchanged = true;
			foreach ( $identity as $source_table ) {
				$target = self::target_table_name( $prefix, $source_table );
				$entry  = $by_name[ $source_table ];
				$all_unchanged = $all_unchanged
					&& isset( $entry['checksum'], $state[ $target ]['source_checksum'], $state[ $target ]['local_checksum'] )
					&& null !== $entry['checksum']
					&& (string) $entry['checksum'] === (string) $state[ $target ]['source_checksum']
					&& self::table_exists( $target )
					&& (string) DB_Exporter::table_checksum( $target ) === (string) $state[ $target ]['local_checksum'];
			}
			$job['force_tables'] = $all_unchanged ? array() : $identity;
		}
		// A sync that does not plan plugins/ still replaces the activation
		// list, so it needs the same answer about which plugins live lacks.
		// It asks only when that answer can change something. When live
		// answers with an error, the sync goes on without it as long as the
		// sandbox's own record can decide. Without a record it stops: going
		// on would switch off a branch build that the same sync keeps active
		// whenever live answers. A request that got no answer stops the step
		// too, like any other request here.
		$carry_candidates = isset( $job['kept_plugins'] ) ? array() : self::activation_carry_candidates( $job );
		if ( array() !== $carry_candidates ) {
			$live_tops = self::live_tops( $job );
			if ( is_wp_error( $live_tops ) && self::activation_carry_must_stop( $live_tops ) ) {
				return self::live_answered_unusably( $live_tops )
					? new \WP_Error(
						$live_tops->get_error_code(),
						sprintf( 'Live could not list its plugins (%s). No earlier sync is recorded on this sandbox, so without that list the sync cannot tell which of the sandbox\'s own plugins to keep active. Run the sync again.', $live_tops->get_error_message() )
					)
					: $live_tops;
			}
			$checkpoint = self::checkpoint( $job );
			if ( is_wp_error( $checkpoint ) ) {
				return $checkpoint;
			}
			self::plan_activation_carry( $job, $live_tops, $carry_candidates );
		}
		Job::save( $job );
		return array( 'message' => sprintf( 'Database manifest refreshed after online pre-copy: %d tables rebound to fresh row/checksum metadata.', count( $manifest['tables'] ) ) );
	}

	private static function step_transfer_session( &$job ) {
		$result = Client::begin_transfer_session( $job['options'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array( 'message' => 'Opened an expiring source transfer session scoped to the selected database and content directories.' );
	}

	private static function step_manifest( &$job, $index ) {
		$want_checksums = ! empty( $job['options']['incremental'] ) && ! empty( $job['options']['db'] );

		$manifest = Client::get_json( 'manifest', $want_checksums ? array( 'checksums' => 1 ) : array() );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		$checkpoint = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		if ( empty( $manifest['site']['prefix'] ) || ( ! empty( $job['options']['db'] ) && empty( $manifest['tables'] ) ) ) {
			return new \WP_Error( 'bad_manifest', 'Source returned an empty or invalid manifest.' );
		}
		if ( ! isset( $manifest['site']['protocol'] ) || SANDBOX_SYNC_PROTOCOL !== (int) $manifest['site']['protocol'] ) {
			return new \WP_Error( 'protocol_mismatch', sprintf( 'Source transfer protocol is incompatible (source: %s, sandbox: %d). Upgrade Sandbox Sync on both sites.', $manifest['site']['protocol'] ?? 'missing', SANDBOX_SYNC_PROTOCOL ) );
		}
		$preflight = self::database_preflight( $manifest, $job['options'] );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		$job['preflight'] = $preflight;
		$connection       = Auth::get_connection();
		if ( $connection ) {
			$job['preflight']['transport'] = Client::transport_security( $connection['source_url'] );
		}
		if ( ! empty( $job['options']['db'] ) ) {
			$source_prefix = (string) $manifest['site']['prefix'];
			$unsupported   = array();
			foreach ( (array) $manifest['tables'] as $table ) {
				$suffix = 0 === strpos( $table['name'], $source_prefix ) ? substr( $table['name'], strlen( $source_prefix ) ) : $table['name'];
				if ( in_array( strtolower( $suffix ), (array) $job['options']['excluded_tables'], true ) ) {
					continue;
				}
				$schema_only = in_array( strtolower( $suffix ), (array) ( $job['options']['schema_only_tables'] ?? array() ), true );
				$supported   = $schema_only ? ! empty( $table['compat']['schema_only_supported'] ) : ! empty( $table['compat']['supported'] );
				if ( ! $supported ) {
					$reasons       = $schema_only ? ( $table['compat']['schema_only_reasons'] ?? array() ) : ( $table['compat']['reasons'] ?? array() );
					$policy        = $schema_only ? 'schema-only' : 'full-sync';
					$unsupported[] = $table['name'] . " [{$policy}] (" . implode( '; ', (array) ( $reasons ? $reasons : array( 'compatibility metadata missing' ) ) ) . ')';
				}
			}
			if ( ! empty( $unsupported ) ) {
				return new \WP_Error( 'unsupported_tables', 'Database preflight found unsupported tables; exclude or migrate them before syncing: ' . implode( ', ', $unsupported ) );
			}
		}

		// Final direction sanity check: never sync a site onto itself.
		$source_home = untrailingslashit( (string) $manifest['site']['home'] );
		if ( untrailingslashit( home_url() ) === $source_home ) {
			return new \WP_Error( 'self_sync', 'The source site reports the same URL as this site. Refusing to sync a site onto itself.' );
		}

		$job['manifest'] = array(
			'site'   => $manifest['site'],
			'tables' => $manifest['tables'],
			'dirs'   => isset( $manifest['dirs'] ) ? $manifest['dirs'] : array(),
		);

		// WordPress identity is a three-table consistency group. Importing only
		// users or usermeta can mismatch IDs/capabilities, while importing options
		// alone can replace role definitions. Either all three remain unchanged,
		// or all three are forced through the same atomic swap.
		if ( ! empty( $job['options']['db'] ) ) {
			$prefix   = $job['manifest']['site']['prefix'];
			$identity = array( $prefix . 'options', $prefix . 'users', $prefix . 'usermeta' );
			foreach ( array( 'options', 'users', 'usermeta' ) as $identity_suffix ) {
				if ( in_array( $identity_suffix, (array) ( $job['options']['schema_only_tables'] ?? array() ), true ) ) {
					return new \WP_Error( 'identity_schema_only', 'options, users and usermeta cannot be schema-only because sandbox identity preservation requires their complete row data.' );
				}
			}
			$included = array();
			$by_name  = array();
			foreach ( $job['manifest']['tables'] as $table ) {
				$by_name[ $table['name'] ] = $table;
			}
			foreach ( $identity as $table ) {
				$suffix = substr( $table, strlen( $prefix ) );
				if ( isset( $by_name[ $table ] ) && ! in_array( strtolower( $suffix ), (array) $job['options']['excluded_tables'], true ) ) {
					$included[] = $table;
				}
			}
			if ( count( $included ) > 0 && count( $included ) < 3 ) {
				return new \WP_Error( 'identity_group', 'options, users and usermeta must be synced or excluded as one consistency group.' );
			}
			if ( 3 === count( $included ) && ! empty( $job['options']['incremental'] ) ) {
				$state         = get_option( self::OPT_TABLE_STATE );
				$state         = is_array( $state ) ? $state : array();
				$all_unchanged = true;
				foreach ( $identity as $source_table ) {
					$target        = self::target_table_name( $prefix, $source_table );
					$entry         = $by_name[ $source_table ];
					$all_unchanged = $all_unchanged
						&& isset( $entry['checksum'], $state[ $target ]['source_checksum'], $state[ $target ]['local_checksum'] )
						&& null !== $entry['checksum']
						&& (string) $entry['checksum'] === (string) $state[ $target ]['source_checksum']
						&& self::table_exists( $target )
						&& (string) DB_Exporter::table_checksum( $target ) === (string) $state[ $target ]['local_checksum'];
				}
				if ( ! $all_unchanged ) {
					$job['force_tables'] = $identity;
				}
			}
			$scope  = self::transfer_table_scope( $job );
			$scoped = Client::restrict_transfer_tables( $scope['tables'], $scope['schema_only_tables'] );
			if ( is_wp_error( $scoped ) ) {
				return $scoped;
			}
		}

		$steps = self::plan_steps_from_manifest( $job['manifest'], $job['options'] );
		// Persist the complete, exact working-table ownership set once while the
		// plan is published. Per-table steps then avoid two option writes apiece,
		// while cleanup remains safe even if a worker dies during table creation.
		$working_tables = array();
		foreach ( $steps as $step ) {
			if ( 'table' !== $step['type'] ) {
				continue;
			}
			$source_table = $step['args']['table'];
			$target       = self::target_table_name( $job['manifest']['site']['prefix'], $source_table );
			$working_tables[] = self::working_table_name( 'shadow', $job['id'], $target );
			$working_tables[] = self::working_table_name( 'checkpoint', $job['id'], $target . '_checkpoint' );
			$working_tables[] = self::working_table_name( 'backup', $job['id'], $target );
		}
		self::register_working_tables( $job, $working_tables );
		Job::insert_steps( $job, $index, $steps );
		self::record_plugin_changes( $job );

		$total_size_mb = round( array_sum( wp_list_pluck( $manifest['tables'], 'size' ) ) / 1048576, 1 );
		$transport     = isset( $job['preflight']['transport'] ) ? $job['preflight']['transport'] : array();
		$tls           = ! empty( $transport ) ? sprintf( ' Transport: %s://%s%s, certificate verification %s%s.', $transport['scheme'], $transport['host'], ! empty( $transport['resolved_ip'] ) ? ' (' . $transport['resolved_ip'] . ')' : '', ! empty( $transport['verified'] ) ? 'ON' : 'OFF', ! empty( $transport['subject'] ) ? ', leaf ' . $transport['subject'] : '' ) : '';
		return array(
			'message' => sprintf(
				'Manifest received from %s: %d tables (~%s MB), dirs: %s. %d steps planned.%s',
				$manifest['site']['home'],
				count( $manifest['tables'] ),
				$total_size_mb,
				implode( ', ', array_intersect( (array) $job['options']['dirs'], (array) $job['manifest']['dirs'] ) ),
				count( $steps ),
				$tls
			),
		);
	}

	/**
	 * Records, before anything is swapped, how many plugins this job moves to
	 * another version and how many it keeps as symlinks. The counts go to the
	 * job log, the report and the history; they decide nothing. When live's
	 * plugin list cannot be read the job simply carries none.
	 *
	 * A reset records no count of links kept: it changes links, and reports
	 * what it does to them in its own summary (reset_summary()).
	 *
	 * Runs once the manifest is validated and the plan inserted, on a single
	 * short read of live's plugin list, and must not checkpoint or save: a
	 * replayed manifest step would then insert the plan twice.
	 *
	 * @param array  $job         By reference.
	 * @param string $content_dir wp-content directory whose plugins/ and
	 *                            themes/ are this site's side of the comparison.
	 */
	private static function record_plugin_changes( &$job, $content_dir = WP_CONTENT_DIR ) {
		if ( ! in_array( 'plugins', (array) $job['options']['dirs'], true ) || ! in_array( 'plugins', (array) $job['manifest']['dirs'], true ) ) {
			return;
		}
		$live_plugins = Client::get_source_plugins();
		// This site's plugins are only read once live's list is usable.
		$summary = is_wp_error( $live_plugins )
			? null
			: Plugin_Compare::job_summary( $live_plugins, Plugin_Compare::read_local( $content_dir ), $job['options']['plugins'] );
		if ( null === $summary ) {
			Job::log(
				$job,
				sprintf(
					'Plugins: the live plugin list could not be read (%s), so this job reports no version comparison. The sync itself is not affected.',
					is_wp_error( $live_plugins ) ? $live_plugins->get_error_message() : 'unexpected response'
				)
			);
			return;
		}
		// A reset keeps no link for being one: what it does to the links is in
		// its own summary, which takes the place of that count in the sentence.
		$reset = self::reset_summary( $job );
		if ( null !== $reset ) {
			unset( $summary['kept_symlinks'] );
		}
		$job['plugin_changes'] = $summary;
		Job::log( $job, 'Plugins: ' . Plugin_Compare::describe( $summary, $job['status'], null === $reset ? null : array( 'reset' => $reset ) ) . '.' );
	}

	/**
	 * Whether this job's swap replaced the options table, so that the
	 * sandbox now runs on live's options. Read from the swap's mapping,
	 * which a job swapped by an earlier release holds as well.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function options_came_from_live( $job ) {
		$prefix = isset( $job['manifest']['site']['prefix'] ) && is_string( $job['manifest']['site']['prefix'] ) ? $job['manifest']['site']['prefix'] : '';
		return '' !== $prefix && isset( $job['db_swap']['mapping'] ) && is_array( $job['db_swap']['mapping'] ) && isset( $job['db_swap']['mapping'][ $prefix . 'options' ] );
	}

	/**
	 * What the safety step hands to Safety::apply().
	 *
	 * @param array    $job    Job, with its decided connections.
	 * @param string[] $ticked Connections the sync is asked to keep.
	 * @return array
	 */
	private static function safety_context( $job, $ticked ) {
		return array(
			'preserve_user_id' => ! empty( $job['preserved_user_id'] ) ? (int) $job['preserved_user_id'] : (int) ( $job['user_id'] ?? 0 ),
			'options_replaced' => self::options_came_from_live( $job ),
			'connections'      => array(
				'ticked'   => $ticked,
				'outcomes' => $job['connections'],
			),
		);
	}

	private static function step_safety( &$job ) {
		$checkpoint = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		$enabled  = isset( $job['options']['safety'] ) ? (array) $job['options']['safety'] : array();
		$selected = isset( $job['options']['config_constants'] ) ? (array) $job['options']['config_constants'] : array();

		// Values were deliberately omitted from discovery. Fetch only the exact
		// names bound to this active transfer session and fail if the source
		// selection changed before safety activation.
		$replicated = array();
		if ( ! empty( $selected ) ) {
			$response = Client::post_json( 'constants', array( 'names' => array_values( array_unique( $selected ) ) ) );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$checkpoint = self::checkpoint( $job );
			if ( is_wp_error( $checkpoint ) ) {
				return $checkpoint;
			}
			foreach ( (array) $response['constants'] as $constant ) {
				if ( in_array( $constant['name'], $selected, true ) ) {
					$replicated[ $constant['name'] ] = $constant['value'];
				}
			}
			if ( count( $replicated ) !== count( array_unique( $selected ) ) ) {
				return new \WP_Error( 'constant_selection_changed', 'The source did not return every selected wp-config.php constant.' );
			}
			Job::log( $job, 'Safety: replicating ' . count( $replicated ) . ' wp-config constant(s) from live: ' . implode( ', ', array_keys( $replicated ) ) . '.' );
		}

		// The swap decided the connections when it replaced the options table,
		// with live's incoming options at hand. A sync that replaced no
		// options decides here, from what the sandbox has. Either way the
		// decision is saved before anything is erased, so a replayed step
		// does not decide again from options it has already changed.
		$ticked = Connections::clean_selection( isset( $job['options']['connections'] ) ? $job['options']['connections'] : null );
		if ( ! isset( $job['connections'] ) || ! is_array( $job['connections'] ) ) {
			$job['connections'] = Connections::decide_all( $ticked, Connections::record(), Connections::current_values(), null );
			$checkpoint         = self::checkpoint( $job );
			if ( is_wp_error( $checkpoint ) ) {
				return $checkpoint;
			}
		}

		$result = Safety::apply( $enabled, $replicated, self::safety_context( $job, $ticked ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		foreach ( $result as $line ) {
			Job::log( $job, 'Safety: ' . $line );
		}

		if ( empty( $enabled ) && empty( $replicated ) ) {
			return array(
				'message' => 'No safety rules selected; cleared any previously applied stateful rules.',
				'skipped' => true,
			);
		}

		$message = sprintf( 'Applied %d safety rule(s)%s.', count( $enabled ), $enabled ? ': ' . implode( ', ', $enabled ) : '' );
		if ( ! empty( $replicated ) ) {
			$message .= sprintf( ' Replicated %d wp-config constant(s).', count( $replicated ) );
		}
		return array( 'message' => $message );
	}

	private static function step_finalize( &$job ) {
		$checkpoint = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		$uploads_committed = self::commit_fast_uploads_cursor( $job );
		if ( is_wp_error( $uploads_committed ) ) {
			return $uploads_committed;
		}
		$session_closed = Client::end_transfer_session();
		if ( is_wp_error( $session_closed ) ) {
			return $session_closed;
		}
		$checkpoint = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		if ( ! empty( $job['activation_guard_active'] ) ) {
			$guarded = Safety::begin_activation_guard( $job['id'] );
			if ( is_wp_error( $guarded ) || ! Safety::end_activation_guard( $job['id'] ) ) {
				return is_wp_error( $guarded ) ? $guarded : new \WP_Error( 'activation_guard_release', 'The synchronized state is ready, but the sandbox traffic guard could not be removed.' );
			}
			$job['activation_guard_active'] = false;
			Job::save( $job );
		}
		$db_removed = self::finalize_database_swap( $job );
		if ( is_wp_error( $db_removed ) ) {
			return $db_removed;
		}
		list( $more_removed, $removed ) = self::finish_finalize( $job );
		self::write_report( $job );
		return array( 'message' => sprintf( 'Finalized sync and removed %d database plus %d file rollback/staging resource(s).', $db_removed + $more_removed, $removed ) );
	}

	/**
	 * What finalize does once the database backups are dropped: from there
	 * the sync is final, so this also completes a sync whose worker stopped
	 * right after that point.
	 *
	 * @param array $job Job.
	 * @return int[] Database and file resources removed.
	 */
	private static function finish_finalize( &$job ) {
		// Backups are gone and shadows were renamed into place, so the only
		// registered working tables left are per-table import checkpoints —
		// drop them here or every successful sync leaks one per chunked table.
		$db_removed = self::drop_working_tables( $job );
		// A sandbox a failed sync left closed is in a safe state again: this
		// sync replaced its database and ran the safety rules. The tables the
		// failed sync kept held the data this sync replaced.
		$closed = self::left_swapped();
		if ( null !== $closed ) {
			foreach ( $closed['kept'] as $entry ) {
				$db_removed += self::drop_working_tables( array( 'working_tables' => $entry['tables'] ) );
			}
			delete_option( self::OPT_LEFT_SWAPPED );
			Job::log( $job, sprintf( 'The sandbox that sync %s left closed is open again; the tables it kept were dropped.', implode( ', ', self::kept_job_ids( $closed ) ) ) );
		}
		// Before the rollback trees are deleted, which can take long enough for
		// a hosted platform to kill the worker: the sync is final from here on.
		self::commit_synced_records( $job );
		// The stored record says so before the first of them is deleted. A
		// sync with no database swap has nothing else that does, and a worker
		// killed in the deletion leaves copies that no longer hold every
		// entry: whatever takes the job up next completes it instead of
		// putting the directories back from them (sync_is_final()). Only that
		// key is written: the record keeps the status it was stored with.
		$job['files_final'] = true;
		$stored             = Job::get();
		if ( is_array( $stored ) && isset( $stored['id'], $job['id'] ) && $stored['id'] === $job['id'] && empty( $stored['files_final'] ) ) {
			$stored['files_final'] = true;
			Job::save( $stored );
		}
		// What a reset replaced in plugins/ and themes/ is deleted now: from
		// here its links stay as they are.
		if ( ! empty( $job['reset_links'] ) ) {
			self::finalize_reset_links( $job );
		}
		$removed = self::finalize_file_dirs( $job );
		return array( $db_removed, $removed );
	}

	/**
	 * Stores what this sync wrote to plugins/ and themes/. Called only by the
	 * finalize step: a sync that failed or was cancelled leaves the sandbox
	 * as it was, and so must its records.
	 *
	 * @param array $job Finished job.
	 */
	private static function commit_synced_records( $job ) {
		foreach ( self::KEPT_DIRS as $dir => $option ) {
			$key = 'synced_' . $dir . '_next';
			if ( isset( $job[ $key ] ) && is_array( $job[ $key ] ) ) {
				update_option( $option, self::sorted_names( $job[ $key ] ), false );
			}
		}
	}

	/**
	 * Stores the report of a job that ended: as the last report when the
	 * sync went through, and as an entry of the history either way.
	 *
	 * @param array  $job         Job.
	 * @param string $status      Status to report the job with. The finalize step
	 *                            writes its report while the job still runs.
	 * @param string $content_dir wp-content directory whose plugins/ and themes/
	 *                            a reset that went through has its release
	 *                            channel read from.
	 */
	private static function write_report( $job, $status = 'done', $content_dir = WP_CONTENT_DIR ) {
		$skipped = 0;
		foreach ( $job['steps'] as $step ) {
			if ( 'table' === $step['type'] && 'skipped' === $step['status'] ) {
				++$skipped;
			}
		}
		$job_id = isset( $job['id'] ) ? (string) $job['id'] : '';
		$report = array(
			'job_id'          => $job_id,
			'status'          => $status,
			'finished_at'     => time(),
			'duration_s'      => time() - (int) $job['created_at'],
			'source'          => isset( $job['manifest']['site']['home'] ) ? $job['manifest']['site']['home'] : '',
			'tables_imported' => count( $job['imported'] ),
			'tables_skipped'  => $skipped,
			'dirs'            => $job['options']['dirs'],
			'kept_plugins'    => self::sorted_names( isset( $job['kept_plugins'] ) ? $job['kept_plugins'] : array() ),
			'kept_themes'     => self::sorted_names( isset( $job['kept_themes'] ) ? $job['kept_themes'] : array() ),
			'error'           => isset( $job['error'] ) ? $job['error'] : '',
			'error_info'      => isset( $job['error_info'] ) && is_array( $job['error_info'] ) ? $job['error_info'] : null,
			'has_log'         => null !== Job::log_path( $job_id ) && is_file( (string) Job::log_path( $job_id ) ),
		);
		// Present only when the manifest step compared the plugin lists.
		if ( isset( $job['plugin_changes'] ) && is_array( $job['plugin_changes'] ) ) {
			$report['plugin_changes'] = $job['plugin_changes'];
		}
		// Present only when the job got as far as deciding its connections.
		if ( isset( $job['connections'] ) && is_array( $job['connections'] ) ) {
			$report['connections'] = $job['connections'];
		}
		// Directories whose previous entries could not all be put back. The
		// job log has the detail; the history must not read as if they were.
		if ( ! empty( $job['rollback_incomplete'] ) && is_array( $job['rollback_incomplete'] ) ) {
			$report['rollback_incomplete'] = array_values( array_unique( $job['rollback_incomplete'] ) );
		}
		// Present only for a reset: what it changed in plugins/ and themes/,
		// the entries it left alone, and whether a failed one put the layout back.
		$reset = self::reset_summary( $job, $status );
		if ( null !== $reset ) {
			$report['reset'] = $reset;
			// The manifest step read the release channel before the reset
			// changed the links that name it. A reset that went through
			// reports the channel they name now. One that failed keeps the
			// earlier one: its rollback put those links back.
			if ( 'done' === $status && isset( $report['plugin_changes'] ) ) {
				$report['plugin_changes']['channel'] = self::reset_channel_now( $content_dir );
			}
		}
		if ( 'done' === $status ) {
			update_option( self::OPT_LAST_REPORT, $report, false );
		}
		$history   = get_option( self::OPT_HISTORY );
		$history   = is_array( $history ) ? $history : array();
		$history[] = $report;
		$limit     = max( 1, (int) apply_filters( 'sandbox_sync_history_limit', 20 ) );
		$kept      = array_slice( $history, -$limit );
		update_option( self::OPT_HISTORY, $kept, false );
		// Drop log files that fell out of the retained history window. Those
		// of syncs whose tables are kept stay: they say which tables.
		$closed   = self::left_swapped();
		$keep_ids = null === $closed ? array() : self::kept_job_ids( $closed );
		foreach ( $kept as $entry ) {
			if ( ! empty( $entry['job_id'] ) ) {
				$keep_ids[] = $entry['job_id'];
			}
		}
		Job::prune_log_files( $keep_ids );
	}

	/**
	 * Replacement pairs, longest key first so full URLs win over bare hosts.
	 */
}
