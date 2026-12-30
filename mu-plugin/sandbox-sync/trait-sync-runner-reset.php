<?php
/**
 * A reset: a full sync with fixed options that also lays out plugins/ and
 * themes/ like live's, symlinks included (see Reset_Layout). Here: the options
 * a reset runs with, what it would change, what its start records, and what
 * the plan, activation, rollback and finalize steps of a reset do on top of
 * those of an ordinary sync, what a reset reports once it stopped, and what
 * the command line needs to run one.
 *
 * Each directory has a journal in the job, $job['reset_links'][ <dir> ], whose
 * state says how far its operations went: 'planned' (the links are parked,
 * nothing in the directory moved), 'applying', 'applied', 'undone' (taken
 * back) or 'final'. Every function here that moves an entry reads it first.
 * Before the side directories of a 'planned' journal are deleted, the disk is
 * read too: a stored job can be older than the renames.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

trait Sync_Runner_Reset {

	/**
	 * The options every reset runs with, started from the page or from the
	 * command line: the database with every table, all four directories with
	 * every plugin and all uploads, unchanged tables and files skipped, the
	 * default safety rules, every connection of the sandbox kept, and no
	 * constant replicated from live. Nothing a request posts, no command-line
	 * flag and nothing the page remembers changes them.
	 *
	 * On a sandbox a failed sync left closed nothing is skipped as unchanged,
	 * as for any sync there (start_job()).
	 *
	 * @return array Options as a job keeps them (clean_options()).
	 */
	public static function options_for_reset() {
		return self::clean_options(
			array_merge(
				self::default_options(),
				array(
					'db'                 => true,
					'dirs'               => Source_Endpoints::SYNCABLE_DIRS,
					'incremental'        => null === self::left_swapped(),
					'uploads_full_audit' => false,
					'uploads_adopt'      => false,
					'excluded_tables'    => array(),
					'schema_only_tables' => self::DEFAULT_SCHEMA_ONLY_TABLES,
					'safety'             => Safety::default_keys(),
					'plugins'            => null,
					'uploads_scope'      => null,
					'config_constants'   => array(),
					'connections'        => Connections::keys(),
				)
			)
		);
	}

	/**
	 * What a reset started now would do: for the lines the command line
	 * prints before its prompt, and for the start itself, which decides
	 * again. Nothing is moved and nothing is stored.
	 *
	 * The fingerprint answers for everything said here that the sandbox or
	 * live can change before the start: the operations of both directories,
	 * the first-sync removals, the closed state and the connections named as
	 * erased. A start that is handed the fingerprint of an earlier preview is
	 * refused when its own differs.
	 *
	 * @param mixed $live_response Decoded answer of the source `plugins` action, or the error
	 *                             the request returned. Null asks live.
	 * @return array|\WP_Error [ 'dirs' => [ 'plugins' => decisions, 'themes' => decisions ],
	 *                         each [ 'ops' => op[], 'left' => left[], 'fingerprint' => string ]
	 *                         (see Reset_Layout); 'fingerprint' => string; 'counts' =>
	 *                         Reset_Layout::counts() over both directories; 'closed' => bool,
	 *                         whether a failed sync left this sandbox closed; 'first_sync' =>
	 *                         string[], first_sync_removal_lines() for a full sync; 'lines' =>
	 *                         string[], the sentences to print: the counts, the entries left
	 *                         alone by reason, each named with its directory ("plugins/akismet"),
	 *                         then what a reset does to safety rules and connections: they are
	 *                         kept, or the ones no earlier sync recorded are named as erased
	 *                         (reset_erased_connections()) ]. The error is
	 *                         Reset_Layout::read_live()'s.
	 */
	public static function reset_preview( $live_response = null ) {
		$response = null === $live_response ? Client::get_source_plugins() : $live_response;
		$live     = Reset_Layout::read_live( $response );
		if ( is_wp_error( $live ) ) {
			return $live;
		}

		$dirs = array();
		$ops  = array();
		$left = array();
		// The entries left alone, as the lines name them: with their directory.
		// A plugin and a theme may share a name.
		$named = array();
		foreach ( Reset_Layout::DIRS as $dir ) {
			$dirs[ $dir ] = self::reset_decide_dir( $dir, WP_CONTENT_DIR . '/' . $dir, $live[ $dir ] );
			$ops          = array_merge( $ops, $dirs[ $dir ]['ops'] );
			$left         = array_merge( $left, $dirs[ $dir ]['left'] );
			foreach ( $dirs[ $dir ]['left'] as $entry ) {
				$entry['name'] = $dir . '/' . $entry['name'];
				$named[]       = $entry;
			}
		}
		$counts     = Reset_Layout::counts( $ops, $left );
		$closed     = null !== self::left_swapped();
		$first_sync = self::first_sync_removal_lines( $response, self::first_sync_dirs( self::options_for_reset() ) );

		// On a closed sandbox every connection is erased, and its line says so.
		$erased = $closed ? array() : self::reset_erased_connections();

		$lines = array( Reset_Layout::describe( $counts ) . '.' );
		$lines = array_merge( $lines, Reset_Layout::left_sentences( $named ) );
		if ( $closed ) {
			$lines[] = 'A failed sync left this sandbox closed: this reset erases every connection and imports everything in full.';
		} elseif ( ! empty( $erased ) ) {
			$labels  = Connections::list_of( array_map( array( Connections::class, 'label' ), $erased ) );
			$lines[] = 1 === count( $erased )
				? sprintf( 'This reset erases %s: no earlier sync recorded it, so it could be live\'s. Set it up again after the reset, and later syncs keep it. The default safety rules apply, and the sandbox\'s own connections that an earlier sync recorded are kept.', $labels )
				: sprintf( 'This reset erases %s: no earlier sync recorded them, so they could be live\'s. Set them up again after the reset, and later syncs keep them. The default safety rules apply, and the sandbox\'s own connections that an earlier sync recorded are kept.', $labels );
		} else {
			$lines[] = 'A reset applies the default safety rules and keeps this sandbox\'s own connections.';
		}

		$parts = array();
		foreach ( Reset_Layout::DIRS as $dir ) {
			$parts[] = $dir . ':' . $dirs[ $dir ]['fingerprint'];
		}
		$parts[] = 'closed:' . ( $closed ? '1' : '0' );
		$parts[] = 'first-sync:' . hash( 'sha256', implode( "\n", $first_sync ) );
		// Only when a connection is named: the fingerprint of a sandbox with
		// none to erase is the same with or without this part.
		if ( ! empty( $erased ) ) {
			$parts[] = 'connections-erased:' . implode( ',', $erased );
		}

		return array(
			'dirs'        => $dirs,
			'fingerprint' => hash( 'sha256', implode( "\n", $parts ) ),
			'counts'      => $counts,
			'closed'      => $closed,
			'first_sync'  => $first_sync,
			'lines'       => $lines,
		);
	}

	/**
	 * The connections of this sandbox a reset started now erases although it
	 * asks to keep every one: those the sandbox holds credentials for and no
	 * earlier sync recorded, which any sync erases because they could be
	 * live's (Connections::decide()). A connection on the same account as
	 * live's is erased too, and cannot be told before live's options arrive.
	 *
	 * @return string[] Connection keys, in display order.
	 */
	private static function reset_erased_connections() {
		$outcomes = Connections::decide_all( self::options_for_reset()['connections'], Connections::record(), Connections::current_values(), null );
		return array_keys( $outcomes, Connections::ERASED_FIRST_SYNC, true );
	}

	/**
	 * Decides one directory of this sandbox against live's entries of it.
	 * Nothing is moved.
	 *
	 * @param string  $dir    'plugins' or 'themes'.
	 * @param string  $target The directory on the sandbox.
	 * @param array[] $live   Live's entries of the directory, from Reset_Layout::read_live().
	 * @return array [ 'ops' => op[], 'left' => left[], 'fingerprint' => string ]: what
	 *               Reset_Layout::decide_dir() returns, and the fingerprint of the operations.
	 */
	private static function reset_decide_dir( $dir, $target, array $live ) {
		$decided                = Reset_Layout::decide_dir(
			$dir,
			$live,
			Reset_Layout::local_entries( $target ),
			'plugins' === $dir ? self::PROTECTED_PLUGINS : array(),
			self::reset_build_exists( $target )
		);
		$decided['fingerprint'] = Reset_Layout::fingerprint( $decided['ops'] );
		return $decided;
	}

	/**
	 * Tells whether the build a managed link names is on this host. The text
	 * is followed from the directory the link goes into, the way the link
	 * itself resolves once it is there.
	 *
	 * @param string $target The directory on the sandbox: plugins/ or themes/.
	 * @return callable Given the text of a managed link, whether it leads to a directory.
	 */
	private static function reset_build_exists( $target ) {
		return static function ( $text ) use ( $target ) {
			clearstatcache( true );
			// A build PHP may not read counts as missing, without a warning per entry.
			return is_string( $text ) && @is_dir( $target . '/' . $text );
		};
	}

	/**
	 * What start_job() needs to start a reset: the preview, decided now, and
	 * the options the job runs with. Two values of the start request are
	 * read and no other. 'fingerprint' is the one of the preview the command
	 * line printed before its prompt: when the preview decided now has
	 * another, the start is refused. The page shows no preview and sends
	 * none. 'skip_disk_check' is the choice to start although the disk
	 * comparison says the reset cannot fit.
	 *
	 * start_job() decides twice: before the disk comparison, where live is
	 * asked, and again once it holds the start lock, from the answer the
	 * first decision returned.
	 *
	 * @param mixed $request       Options as the start request gave them.
	 * @param mixed $live_response Decoded answer of the source `plugins` action, or the error
	 *                             the request returned. Null asks live.
	 * @return array|\WP_Error [ 'preview' => reset_preview(), 'options' => options_for_reset()
	 *                         with 'skip_disk_check', 'response' => live's answer the preview
	 *                         was decided from ]; reset_layout_changed when the fingerprints
	 *                         differ, or reset_preview()'s error.
	 */
	private static function reset_start( $request, $live_response = null ) {
		$response = null === $live_response ? Client::get_source_plugins() : $live_response;
		$preview  = self::reset_preview( $response );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$shown = is_array( $request ) && isset( $request['fingerprint'] ) ? $request['fingerprint'] : '';
		if ( '' !== $shown && ( ! is_string( $shown ) || ! hash_equals( $preview['fingerprint'], $shown ) ) ) {
			return new \WP_Error( 'reset_layout_changed', 'What a reset would change is different now. Check again.' );
		}
		$options                    = self::options_for_reset();
		$options['skip_disk_check'] = is_array( $request ) && ! empty( $request['skip_disk_check'] );
		return array(
			'preview'  => $preview,
			'options'  => $options,
			'response' => $response,
		);
	}

	/**
	 * The fields that make a job a reset, for Job::create() to store with the
	 * job from its first save on: a stored reset is at no time an ordinary
	 * sync. Every reset branch of the runner reads the marker, which is no
	 * option: nothing a request posts can set it. The plan step of each
	 * directory decides again and compares its fingerprint with the one
	 * recorded here.
	 *
	 * @param array $preview reset_preview() result the start decided.
	 * @return array [ 'reset' => true, 'reset_expected' => [ directory => fingerprint of its
	 *               operations ] ].
	 */
	private static function reset_job_fields( array $preview ) {
		$expected = array();
		foreach ( Reset_Layout::DIRS as $dir ) {
			$expected[ $dir ] = $preview['dirs'][ $dir ]['fingerprint'];
		}
		return array(
			'reset'          => true,
			'reset_expected' => $expected,
		);
	}

	/**
	 * Asks live where its plugin and theme links point, for a step of a
	 * running reset. The answer is never taken from the job: the plan and the
	 * activation each need what live holds at that moment.
	 *
	 * The request is short and is repeated twice when it got no usable answer
	 * for a passing reason. A reset that reached its activation step has
	 * transferred everything by then, and one lost request would fail it.
	 *
	 * @return array|\WP_Error The source's `plugins` response.
	 */
	private static function reset_ask_live() {
		$response = null;
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$response = Client::get_source_plugins();
			if ( ! is_wp_error( $response ) || ! Error_Info::retryable( $response->get_error_code() ) ) {
				break;
			}
			if ( $attempt < 3 ) {
				sleep( $attempt );
			}
		}
		return $response;
	}

	/**
	 * Decides what a reset changes in one directory, in its plan step, and
	 * takes those entries out of the plan of the ordinary sync. Runs after
	 * plan_set_aside() and before anything is staged: a failure here leaves
	 * nothing to undo.
	 *
	 * Live is asked again, and the directory is read again. The operations
	 * must be the ones the start recorded for the directory: when their
	 * fingerprint differs, an entry changed on one of the sites since, and
	 * the plan is refused. The operations are then held in the job until
	 * live's file manifest is in (settle_reset_layout()).
	 *
	 * A plan step that runs again finds the journal of its first run. It is
	 * dropped with its parked links while nothing was moved for it.
	 *
	 * @param array  $job           Job; 'staged_<dir>' is set to what the edited plan stages, and
	 *                              'reset_pending' holds the directory, its operations and the
	 *                              entries left alone.
	 * @param string $dir           'plugins' or 'themes'.
	 * @param string $target        The directory on the sandbox.
	 * @param array  $plan          Result of plan_set_aside() for the directory.
	 * @param mixed  $live_response Decoded answer of the source `plugins` action, or the error
	 *                              the request returned. Null asks live.
	 * @return array|\WP_Error The plan, edited (Reset_Layout::edit_plan()). Errors:
	 *                         reset_layout_changed, reset_journal_invalid, or
	 *                         Reset_Layout::read_live()'s.
	 */
	private static function plan_reset_layout( &$job, $dir, $target, array $plan, $live_response = null ) {
		if ( isset( $job['reset_links'][ $dir ] ) ) {
			$journal = $job['reset_links'][ $dir ];
			$planned = is_array( $journal ) && isset( $journal['state'] ) && 'planned' === $journal['state'];
			if ( $planned && isset( $journal['ops'] ) && is_array( $journal['ops'] ) ) {
				foreach ( $journal['ops'] as $op ) {
					// Parked entries of the directory are never dropped, whatever the state says.
					if ( is_array( $op ) && in_array( Reset_Layout::op_state( $journal, $op ), array( 'mid', 'to' ), true ) ) {
						$planned = false;
					}
				}
			}
			if ( ! $planned ) {
				return new \WP_Error( 'reset_journal_invalid', sprintf( 'This reset already recorded changes to %s/ that are not taken back, so the directory is not planned again.', $dir ) );
			}
			Reset_Layout::discard_sides( $journal );
			unset( $job['reset_links'][ $dir ] );
			if ( empty( $job['reset_links'] ) ) {
				unset( $job['reset_links'] );
			}
		}
		// Nothing an earlier run of the step decided for the directory stays.
		foreach ( array( 'reset_pending', 'reset_decided' ) as $key ) {
			if ( isset( $job[ $key ][ $dir ] ) ) {
				unset( $job[ $key ][ $dir ] );
				if ( empty( $job[ $key ] ) ) {
					unset( $job[ $key ] );
				}
			}
		}

		$live = Reset_Layout::read_live( null === $live_response ? self::reset_ask_live() : $live_response );
		if ( is_wp_error( $live ) ) {
			return $live;
		}
		$decided  = self::reset_decide_dir( $dir, $target, $live[ $dir ] );
		$expected = isset( $job['reset_expected'][ $dir ] ) ? $job['reset_expected'][ $dir ] : null;
		if ( ! is_string( $expected ) || ! hash_equals( $expected, $decided['fingerprint'] ) ) {
			return new \WP_Error( 'reset_layout_changed', sprintf( 'What the reset would change in %s/ is no longer what it was when the reset started.', $dir ) );
		}

		$edited                       = Reset_Layout::edit_plan( $plan, $decided['ops'] );
		$job[ 'staged_' . $dir ]      = $edited['staged_tops'];
		$job['reset_pending'][ $dir ] = array(
			'target' => $target,
			'ops'    => $decided['ops'],
			'left'   => $decided['left'],
		);
		return $edited;
	}

	/**
	 * Settles the operations of one directory against live's file manifest,
	 * in its plan step, once plan_kept_entries() has run, and parks the links
	 * they need.
	 *
	 * A name live reported as a link must deliver no file: when it does,
	 * live's layout changed, the stage is discarded and the plan fails. A
	 * folder live reported must deliver some: when it delivers none, the
	 * sandbox link stays, is left alone with that reason, and counts among
	 * the staged entries again, so the sync does not cross it.
	 *
	 * With operations left, the journal is stored with the job before the
	 * side directories are created: a job never holds parked links it has no
	 * record of. With none, no journal is written and no side directory is
	 * created. Either way 'reset_decided' keeps the counts of the directory
	 * and the entries left alone, for the report of the job.
	 *
	 * @param array  $job           Job, after plan_reset_layout() for the directory.
	 * @param string $dir           'plugins' or 'themes'.
	 * @param string $manifest_file Live's file manifest for the directory (NDJSON).
	 * @return true|\WP_Error reset_layout_changed, the error of a checkpoint, or
	 *                        Reset_Layout::stage_links()'s. The stage is discarded with each,
	 *                        except when the worker lost its lease.
	 */
	private static function settle_reset_layout( &$job, $dir, $manifest_file ) {
		if ( ! isset( $job['reset_pending'][ $dir ] ) || ! is_array( $job['reset_pending'][ $dir ] ) ) {
			return true;
		}
		$pending = $job['reset_pending'][ $dir ];
		unset( $job['reset_pending'][ $dir ] );
		if ( empty( $job['reset_pending'] ) ) {
			unset( $job['reset_pending'] );
		}

		$settled = Reset_Layout::settle( $pending['ops'], Files::top_level_names( Files::read_ndjson_manifest( $manifest_file ) ) );
		if ( null !== $settled['error'] ) {
			self::discard_file_stage( $job, $dir );
			return new \WP_Error( 'reset_layout_changed', sprintf( 'Live now delivers files under %s/%s, which it did not hold as a folder when the reset was planned.', $dir, $settled['error'] ) );
		}

		// An operation that was dropped leaves its link where it is. The
		// ordinary sync staged that name, and steps around the link again.
		$running = array();
		foreach ( $settled['ops'] as $op ) {
			$running[] = $op['name'];
		}
		$dropped = array();
		foreach ( $pending['ops'] as $op ) {
			if ( ! in_array( $op['name'], $running, true ) ) {
				$dropped[] = $op['name'];
			}
		}
		if ( ! empty( $dropped ) ) {
			$job[ 'staged_' . $dir ] = self::sorted_names( array_merge( isset( $job[ 'staged_' . $dir ] ) && is_array( $job[ 'staged_' . $dir ] ) ? $job[ 'staged_' . $dir ] : array(), $dropped ) );
		}

		$left                         = array_merge( $pending['left'], $settled['left'] );
		$counts                       = Reset_Layout::counts( $settled['ops'], $left );
		$job['reset_decided'][ $dir ] = array(
			'counts' => $counts,
			'left'   => array_slice( $left, 0, Reset_Layout::MAX_LEFT ),
		);
		self::log_reset_plan( $job, $dir, $settled['ops'], $left, $counts );
		if ( empty( $settled['ops'] ) ) {
			return true;
		}

		// The side directories go in the content directory as the target
		// writes it: whatever comes before "/<dir>", a slash at its end
		// included. Reset_Layout accepts no other spelling of them
		// (Reset_Layout::paths()).
		$journal                    = Reset_Layout::new_journal(
			$pending['target'],
			Reset_Layout::side_paths( substr( $pending['target'], 0, -strlen( '/' . $dir ) ), isset( $job['id'] ) ? $job['id'] : '', $dir ),
			$settled['ops'],
			$left
		);
		$job['reset_links'][ $dir ] = $journal;
		$checkpoint                 = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			if ( 'lease_lost' !== $checkpoint->get_error_code() ) {
				self::discard_file_stage( $job, $dir );
			}
			return $checkpoint;
		}
		$parked = Reset_Layout::stage_links( $journal );
		if ( is_wp_error( $parked ) ) {
			self::discard_file_stage( $job, $dir );
			return $parked;
		}
		return true;
	}

	/**
	 * Logs what a reset planned for one directory: the counts, one line that
	 * names the entries by rule, and the entries left alone by reason. Five
	 * lines at most, however many entries there are.
	 *
	 * @param array   $job    Job.
	 * @param string  $dir    'plugins' or 'themes'.
	 * @param array[] $ops    Operations still to run.
	 * @param array[] $left   Every entry left alone.
	 * @param array   $counts Reset_Layout::counts() of both.
	 * @return void
	 */
	private static function log_reset_plan( &$job, $dir, array $ops, array $left, array $counts ) {
		if ( empty( $ops ) && empty( $left ) ) {
			return;
		}
		// The phrase every summary of a reset uses, said of this directory.
		$said = Reset_Layout::describe( $counts );
		if ( 0 === strpos( $said, 'Reset: ' ) ) {
			$said = substr( $said, strlen( 'Reset: ' ) );
		}
		Job::log( $job, sprintf( 'Reset of %s/: %s.', $dir, $said ) );

		$wording = array(
			'relink'         => 're-pointed',
			'folder_to_link' => 'folder to link',
			'link_to_folder' => 'link to folder',
			'create_link'    => 'link created',
			'remove_backup'  => 'backup link removed',
		);
		$by_rule = array();
		foreach ( $ops as $op ) {
			$by_rule[ $op['rule'] ][] = $op['name'];
		}
		$groups = array();
		foreach ( $wording as $rule => $words ) {
			if ( isset( $by_rule[ $rule ] ) ) {
				$groups[] = $words . ': ' . self::reset_name_list( $by_rule[ $rule ] );
			}
		}
		if ( ! empty( $groups ) ) {
			Job::log( $job, sprintf( 'Reset of %s/ changes: %s.', $dir, implode( '; ', $groups ) ) );
		}

		// Named with their directory, as in the check before a reset.
		$named   = array();
		$reasons = array();
		foreach ( $left as $entry ) {
			$reasons[ $entry['reason'] ] = isset( $reasons[ $entry['reason'] ] ) ? $reasons[ $entry['reason'] ] + 1 : 1;
			$entry['name']               = $dir . '/' . $entry['name'];
			$named[]                     = $entry;
		}
		$sentences = Reset_Layout::left_sentences( $named );
		if ( count( $sentences ) > 3 ) {
			// The first two reasons keep their sentence; the rest share one.
			$told = 0;
			$more = 0;
			foreach ( array_keys( Reset_Layout::LEFT_SENTENCES ) as $reason ) {
				if ( isset( $reasons[ $reason ] ) ) {
					++$told;
					$more += $told > 2 ? $reasons[ $reason ] : 0;
				}
			}
			$sentences   = array_slice( $sentences, 0, 2 );
			$sentences[] = sprintf( 'Left alone for other reasons: %d more in %s/.', $more, $dir );
		}
		foreach ( $sentences as $sentence ) {
			Job::log( $job, $sentence );
		}
	}

	/**
	 * Names for a log line: the first few, then how many more.
	 *
	 * @param string[] $names Names, in the order to give them.
	 * @return string
	 */
	private static function reset_name_list( array $names ) {
		$list = implode( ', ', array_slice( $names, 0, Reset_Layout::MAX_NAMED ) );
		$more = count( $names ) - Reset_Layout::MAX_NAMED;
		return $more > 0 ? sprintf( '%s and %d more', $list, $more ) : $list;
	}

	/**
	 * The first operation live no longer agrees with, if any: at activation
	 * live must still hold, under the name of every operation, the kind of
	 * entry and the link text the operation was decided from.
	 *
	 * @param array[] $ops  Operations of one directory.
	 * @param array[] $live Live's entries of that directory, from Reset_Layout::read_live().
	 * @return string|null Name of the operation, or null when live agrees with all of them.
	 */
	private static function reset_live_differs( array $ops, array $live ) {
		// Keys for lookups only: a name like "2024" is an integer as a key.
		$held  = array();
		$rules = array();
		foreach ( $live as $entry ) {
			$held[ $entry['name'] ] = $entry;
		}
		foreach ( $ops as $op ) {
			$rules[ $op['name'] ] = $op['rule'];
		}
		foreach ( $ops as $op ) {
			$entry = isset( $held[ $op['name'] ] ) ? $held[ $op['name'] ] : null;
			$kind  = null === $entry ? 'none' : $entry['kind'];
			if ( 'remove_backup' === $op['rule'] ) {
				// The backup link goes with a folder that becomes a link, whatever
				// live holds beside its own; beside live's folder it goes only
				// while live has none. A folder or a file of that name on live
				// leaves the whole entry alone.
				$beside_folder = isset( $rules[ $op['for'] ] ) && 'link_to_folder' === $rules[ $op['for'] ];
				if ( 'dir' === $kind || 'file' === $kind || ( $beside_folder && 'none' !== $kind ) ) {
					return $op['name'];
				}
				continue;
			}
			if ( $kind !== $op['to']['kind'] || ( 'link' === $kind && $entry['text'] !== $op['to']['text'] ) ) {
				return $op['name'];
			}
			$backup = $op['name'] . Reset_Layout::BACKUP_SUFFIX;
			if ( isset( $held[ $backup ] ) && in_array( $held[ $backup ]['kind'], array( 'dir', 'file' ), true ) ) {
				return $op['name'];
			}
		}
		return null;
	}

	/**
	 * Changes the links of one directory, in its activation step: before the
	 * content swap, or in place of it for a directory whose files already
	 * matched.
	 *
	 * Nothing moves unless everything still stands as planned. Every entry
	 * and every parked link is read again, every build a link will point at
	 * must still be on this host, and live is asked once more: an entry it
	 * changed since the plan stops the step, and so does an answer that
	 * cannot be read. The journal is saved as 'applying' before the first
	 * rename and as 'applied' after the last, so a rollback knows to take the
	 * entries back however far the step got.
	 *
	 * A step that runs again continues: an applied journal returns at once,
	 * and one cut off half way is finished from what is on disk.
	 *
	 * @param array  $job           Job.
	 * @param string $dir           'plugins' or 'themes'.
	 * @param mixed  $live_response Decoded answer of the source `plugins` action, or the error
	 *                              the request returned. Null asks live.
	 * @return true|\WP_Error|null True once the operations are applied. Null when the directory
	 *                             has no journal, or one that was taken back or is final:
	 *                             nothing is done for it. Errors: Reset_Layout::check()'s,
	 *                             Reset_Layout::read_live()'s, reset_layout_changed, the
	 *                             error of a checkpoint, or Reset_Layout::apply()'s.
	 */
	private static function apply_reset_links( &$job, $dir, $live_response = null ) {
		if ( ! isset( $job['reset_links'][ $dir ] ) || ! is_array( $job['reset_links'][ $dir ] ) ) {
			return null;
		}
		$journal = $job['reset_links'][ $dir ];
		$state   = isset( $journal['state'] ) ? $journal['state'] : '';
		if ( 'applied' === $state ) {
			return true;
		}
		if ( ( 'planned' !== $state && 'applying' !== $state ) || empty( $journal['ops'] ) || ! is_array( $journal['ops'] ) ) {
			return null;
		}

		$checked = Reset_Layout::check( $journal, self::reset_build_exists( isset( $journal['target'] ) && is_string( $journal['target'] ) ? $journal['target'] : '' ) );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$live = Reset_Layout::read_live( null === $live_response ? self::reset_ask_live() : $live_response );
		if ( is_wp_error( $live ) ) {
			return $live;
		}
		$differs = self::reset_live_differs( $journal['ops'], $live[ $dir ] );
		if ( null !== $differs ) {
			return new \WP_Error( 'reset_layout_changed', sprintf( 'Live no longer holds %s/%s as it did when the reset was planned.', $dir, $differs ) );
		}

		$job['reset_links'][ $dir ]['state'] = 'applying';
		$checkpoint                          = self::checkpoint( $job );
		if ( is_wp_error( $checkpoint ) ) {
			// Nothing moved.
			$job['reset_links'][ $dir ]['state'] = $state;
			return $checkpoint;
		}
		$applied = Reset_Layout::apply( $journal );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		$job['reset_links'][ $dir ]['state'] = 'applied';
		$changed                             = count( $journal['ops'] );
		Job::log( $job, sprintf( 'Reset of %s/: %d entr%s moved into place. What they replaced is kept beside %s/ until the sync is final.', $dir, $changed, 1 === $changed ? 'y' : 'ies', $dir ) );
		Job::save( $job );
		clearstatcache( true );
		return true;
	}

	/**
	 * Takes back what a reset changed in plugins/ and themes/, after the
	 * content of the directories was put back (rollback_file_dirs()): a
	 * folder the sync brought in is gone by then, and the link it replaced
	 * can return to its name.
	 *
	 * A journal that was only planned has its parked links removed, once the
	 * directory and the side directories agree that nothing was moved
	 * (Reset_Layout::moved()). The stored state alone does not say so: a
	 * database rollback brings back the job as it was stored before the swap,
	 * and a worker that stops before it saves the job again leaves a journal
	 * that says 'planned' beside links that are applied. Such a journal is
	 * made 'applying' and undone like one.
	 *
	 * A journal that is applying or applied is undone from what is on disk;
	 * once every entry is back, the side directories are removed and the
	 * journal is 'undone'. When an entry cannot be put back, the journal
	 * keeps its state and both side directories stay: they hold the only copy
	 * of what is missing. The log names the entries and the directories,
	 * once, and the directory is added to 'rollback_incomplete'. A journal
	 * that is undone or final is not touched.
	 *
	 * A rollback that runs again, once what was in the way is gone, puts the
	 * remaining entries back. The directory then leaves 'rollback_incomplete'
	 * when this function had added it ('listed' in the journal). One the
	 * content rollback had listed stays until that rollback has put its own
	 * entries back: it takes the directory off the list itself
	 * (rollback_content_dirs()).
	 *
	 * The job is not saved here: the caller saves it, as for the directories.
	 *
	 * @param array|null $job Job.
	 * @return int Directories in which an entry was put back.
	 */
	private static function rollback_reset_links( &$job ) {
		if ( ! is_array( $job ) || empty( $job['reset_links'] ) || ! is_array( $job['reset_links'] ) ) {
			return 0;
		}
		$rolled = 0;
		foreach ( array_reverse( array_keys( $job['reset_links'] ) ) as $dir ) {
			$journal = $job['reset_links'][ $dir ];
			$state   = is_array( $journal ) && isset( $journal['state'] ) ? $journal['state'] : '';
			if ( 'planned' === $state ) {
				if ( ! Reset_Layout::moved( $journal ) ) {
					Reset_Layout::discard_sides( $journal );
					$job['reset_links'][ $dir ]['state'] = 'undone';
					continue;
				}
				// The record is older than the renames. It is put right, so that
				// whatever reads the journal next knows entries are moved.
				$state                               = 'applying';
				$job['reset_links'][ $dir ]['state'] = $state;
				Job::log( $job, sprintf( 'The record of this reset says nothing was moved in %1$s/, but entries of %1$s/ are parked beside it: they are put back.', $dir ) );
			}
			if ( 'applying' !== $state && 'applied' !== $state ) {
				continue;
			}

			$undone = Reset_Layout::undo( $journal );
			if ( $undone['restored'] > 0 ) {
				++$rolled;
			}
			$before = isset( $journal['incomplete'] ) && is_array( $journal['incomplete'] ) ? $journal['incomplete'] : array();
			if ( empty( $undone['incomplete'] ) ) {
				Reset_Layout::discard_sides( $journal );
				$job['reset_links'][ $dir ]['state'] = 'undone';
				if ( ! empty( $journal['listed'] ) && isset( $job['rollback_incomplete'] ) && is_array( $job['rollback_incomplete'] ) ) {
					$job['rollback_incomplete'] = array_values( array_diff( $job['rollback_incomplete'], array( $dir ) ) );
					if ( empty( $job['rollback_incomplete'] ) ) {
						unset( $job['rollback_incomplete'] );
					}
				}
				unset( $job['reset_links'][ $dir ]['incomplete'], $job['reset_links'][ $dir ]['listed'] );
				if ( ! empty( $before ) ) {
					Job::log( $job, sprintf( 'Rollback of %s/ completed: the entries the reset had parked are back in place.', $dir ) );
				}
				continue;
			}
			// Said once: a rollback that is tried again finds the same entries.
			if ( $before !== $undone['incomplete'] ) {
				Job::log(
					$job,
					sprintf(
						'ROLLBACK OF %1$s/ INCOMPLETE: the reset could not put back %2$s. What it moved out of %1$s/ is kept in %3$s, and the links it had not placed yet in %4$s.',
						$dir,
						self::reset_name_list( $undone['incomplete'] ),
						isset( $journal['old'] ) && is_string( $journal['old'] ) ? $journal['old'] : '?',
						isset( $journal['new'] ) && is_string( $journal['new'] ) ? $journal['new'] : '?'
					)
				);
			}
			$job['reset_links'][ $dir ]['incomplete'] = $undone['incomplete'];
			if ( ! isset( $job['rollback_incomplete'] ) || ! is_array( $job['rollback_incomplete'] ) || ! in_array( $dir, $job['rollback_incomplete'], true ) ) {
				$job['rollback_incomplete'][]         = $dir;
				$job['reset_links'][ $dir ]['listed'] = true;
			}
		}
		return $rolled;
	}

	/**
	 * Makes a reset final in plugins/ and themes/: deletes the side
	 * directories of every journal, and with them the folders and links the
	 * reset replaced. Called by the finalize step once the records of the
	 * sync are stored; from here nothing of the reset can be taken back.
	 *
	 * The job is not saved here: finalize_file_dirs() saves it next.
	 *
	 * @param array $job Job.
	 * @return int Journals made final.
	 */
	private static function finalize_reset_links( &$job ) {
		if ( empty( $job['reset_links'] ) || ! is_array( $job['reset_links'] ) ) {
			return 0;
		}
		$finalized = 0;
		foreach ( array_keys( $job['reset_links'] ) as $dir ) {
			$journal = $job['reset_links'][ $dir ];
			$state   = is_array( $journal ) && isset( $journal['state'] ) ? $journal['state'] : '';
			if ( ! is_array( $journal ) || 'final' === $state || 'undone' === $state ) {
				continue;
			}
			if ( ! Reset_Layout::discard_sides( $journal ) ) {
				Job::log( $job, sprintf( 'What the reset replaced in %s/ could not be deleted. It is no longer needed: look for the .sandbox-sync-links-* directories in wp-content and delete them by hand.', $dir ) );
			}
			$job['reset_links'][ $dir ]['state'] = 'final';
			++$finalized;
		}
		return $finalized;
	}

	/**
	 * Puts back what a reset that stopped still holds moved, before its
	 * record is replaced or removed: the journal in that record is the only
	 * account of which entries of plugins/ and themes/ were moved, and where
	 * to. Called for the record of a job that is no longer running, by
	 * start_job() before it creates a job, by cleanup() before it deletes
	 * the record, and by restore_earlier_tables() before it renames the
	 * options table that holds the record away.
	 *
	 * The directories are rolled back like those of a failed job: content
	 * first, then the links. A record that lists a directory whose content a
	 * rollback began and could not put back whole (rollback_unfinished()) is
	 * rolled back again, also when no journal is left to undo. A reset that
	 * is final (sync_is_final()) had finished: its finalize step may have
	 * deleted part of what it replaced, so its links are made final instead.
	 * The record is saved with what was done, so that whatever happens next
	 * finds it as it is.
	 *
	 * @param array $job The record.
	 * @return true|\WP_Error reset_restore_incomplete when an entry could not be put back:
	 *                        the message names each directory, the entries, and the side
	 *                        directories that hold them. lease_lost, with the record not
	 *                        written, when the lease became another worker's meanwhile.
	 */
	private static function undo_abandoned_reset( array &$job ) {
		$open = false;
		foreach ( isset( $job['reset_links'] ) && is_array( $job['reset_links'] ) ? $job['reset_links'] : array() as $journal ) {
			if ( is_array( $journal ) && isset( $journal['state'] ) && in_array( $journal['state'], array( 'planned', 'applying', 'applied' ), true ) ) {
				$open = true;
			}
		}
		// So is a directory whose state says a rollback of its content began
		// and could not finish (`swap_cleared`, `incomplete_said`): it is
		// tried again, also once every link is back. With what was in the
		// way gone, this run moves the rest of its rollback copy back.
		foreach ( isset( $job['working_dirs'] ) && is_array( $job['working_dirs'] ) ? $job['working_dirs'] : array() as $state ) {
			if ( is_array( $state ) && ( ! empty( $state['swap_cleared'] ) || ! empty( $state['incomplete_said'] ) ) && self::rollback_unfinished( $state ) ) {
				$open = true;
			}
		}
		if ( $open ) {
			if ( self::sync_is_final( $job ) ) {
				self::finalize_reset_links( $job );
			} else {
				$leased = Job::holds_slice_lock();
				self::rollback_file_dirs( $job );
				if ( $leased && ! Job::renew_slice_lock() ) {
					return self::lease_lost_in_rollback();
				}
			}
		}
		// Also when a rollback before this call changed the record and did not save it.
		// Read from the table: the record may be another job's by now.
		$stored = Job::get_fresh();
		if ( is_array( $stored ) && isset( $stored['id'], $job['id'] ) && $stored['id'] === $job['id'] && $stored !== $job ) {
			Job::save( $job );
		}

		$kept = array();
		foreach ( isset( $job['reset_links'] ) && is_array( $job['reset_links'] ) ? $job['reset_links'] : array() as $dir => $journal ) {
			if ( ! is_array( $journal ) || ! isset( $journal['state'] ) || ! in_array( $journal['state'], array( 'applying', 'applied' ), true ) ) {
				continue;
			}
			$kept[] = sprintf(
				'%s/ (%s; kept in %s and %s)',
				$dir,
				isset( $journal['incomplete'] ) && is_array( $journal['incomplete'] ) && ! empty( $journal['incomplete'] ) ? self::reset_name_list( $journal['incomplete'] ) : 'entries not known',
				isset( $journal['old'] ) && is_string( $journal['old'] ) ? $journal['old'] : '?',
				isset( $journal['new'] ) && is_string( $journal['new'] ) ? $journal['new'] : '?'
			);
		}
		if ( empty( $kept ) ) {
			return true;
		}
		return new \WP_Error( 'reset_restore_incomplete', sprintf( 'A reset that stopped could not put back every entry it had moved: %s. Nothing new is started, and its record is kept, until they are back.', implode( '; ', $kept ) ) );
	}

	// -- What a reset reports --------------------------------------------------------

	/**
	 * Whether a job is a reset: it carries the marker start_job() sets, or
	 * the journal of a directory.
	 *
	 * @param mixed $job Job.
	 * @return bool
	 */
	public static function is_reset( $job ) {
		return is_array( $job ) && ( ! empty( $job['reset'] ) || ! empty( $job['reset_links'] ) );
	}

	/**
	 * What a reset decided for plugins/ and themes/ and, once it failed or
	 * was cancelled, whether their layout is as it was before: for the report
	 * of the job, its history entry, and the sentences the page and the
	 * command line give at the end.
	 *
	 * The counts and the entries left alone are those the plan step of each
	 * directory kept ('reset_decided'). Whether the layout was restored is
	 * read from the journals: a directory whose journal is still applying or
	 * applied may hold moved entries, and so may one the rollback reported as
	 * incomplete.
	 *
	 * A directory that is not back is one of two things. Either a rollback
	 * was tried and could not finish: the job lists the directory in
	 * 'rollback_incomplete', or its journal names the entries that are not
	 * back, and the log of the sync has the detail. Or no rollback was tried
	 * yet, which is how start_job() reports a stopped job whose database it
	 * could not roll back: the next start puts the entries back before its
	 * job replaces the record (undo_abandoned_reset()). Those directories are
	 * also in 'pending'.
	 *
	 * @param array       $job    Job.
	 * @param string|null $status Status to report the job with. Null reads the job's own:
	 *                            the finalize step writes its report while the job still runs.
	 * @return array|null Null for an ordinary job. Otherwise [ 'counts' => Reset_Layout::counts()
	 *                    over both directories, null while no directory was decided; 'left' =>
	 *                    the entries left alone, each [ 'dir', 'name', 'reason' ], at most
	 *                    Reset_Layout::MAX_LEFT per directory; 'restored' => true once a failed
	 *                    or cancelled reset has the layout back as it was, false when a
	 *                    directory is not back, null for a reset that did not stop or whose
	 *                    links are final; 'incomplete' => the directories that are not back;
	 *                    'pending' => those of them no rollback was tried for yet, present
	 *                    only when there is one ].
	 */
	public static function reset_summary( array $job, $status = null ) {
		if ( ! self::is_reset( $job ) ) {
			return null;
		}

		$counts  = null;
		$left    = array();
		$decided = isset( $job['reset_decided'] ) && is_array( $job['reset_decided'] ) ? $job['reset_decided'] : array();
		foreach ( Reset_Layout::DIRS as $dir ) {
			if ( ! isset( $decided[ $dir ] ) || ! is_array( $decided[ $dir ] ) ) {
				continue;
			}
			if ( null === $counts ) {
				$counts = Reset_Layout::counts( array(), array() );
			}
			$of_dir = isset( $decided[ $dir ]['counts'] ) && is_array( $decided[ $dir ]['counts'] ) ? $decided[ $dir ]['counts'] : array();
			foreach ( array_keys( $counts ) as $key ) {
				$counts[ $key ] += isset( $of_dir[ $key ] ) && is_numeric( $of_dir[ $key ] ) ? (int) $of_dir[ $key ] : 0;
			}
			$named = 0;
			foreach ( isset( $decided[ $dir ]['left'] ) && is_array( $decided[ $dir ]['left'] ) ? $decided[ $dir ]['left'] : array() as $entry ) {
				if ( $named >= Reset_Layout::MAX_LEFT ) {
					break;
				}
				if ( is_array( $entry ) && isset( $entry['name'], $entry['reason'] ) && is_string( $entry['name'] ) && is_string( $entry['reason'] ) ) {
					$left[] = array(
						'dir'    => $dir,
						'name'   => $entry['name'],
						'reason' => $entry['reason'],
					);
					++$named;
				}
			}
		}

		$status     = null === $status && isset( $job['status'] ) ? $job['status'] : $status;
		$restored   = null;
		$incomplete = array();
		$pending    = array();
		if ( Job::S_FAILED === $status || Job::S_CANCELLED === $status ) {
			$reported = isset( $job['rollback_incomplete'] ) && is_array( $job['rollback_incomplete'] ) ? $job['rollback_incomplete'] : array();
			$final    = false;
			foreach ( Reset_Layout::DIRS as $dir ) {
				$state = self::reset_journal_state( $job, $dir );
				$final = $final || 'final' === $state;
				$moved = 'applying' === $state || 'applied' === $state;
				$named = '' !== $state && ! empty( $job['reset_links'][ $dir ]['incomplete'] );
				$tried = $named || in_array( $dir, $reported, true );
				if ( $moved || $tried ) {
					$incomplete[] = $dir;
				}
				if ( $moved && ! $tried ) {
					$pending[] = $dir;
				}
			}
			// Links that are final were not taken back: nothing was restored.
			if ( ! empty( $incomplete ) ) {
				$restored = false;
			} elseif ( ! $final ) {
				$restored = true;
			}
		}

		$summary = array(
			'counts'     => $counts,
			'left'       => $left,
			'restored'   => $restored,
			'incomplete' => $incomplete,
		);
		if ( ! empty( $pending ) ) {
			$summary['pending'] = $pending;
		}
		return $summary;
	}

	/**
	 * The state of the journal a job holds for one directory.
	 *
	 * @param array  $job Job.
	 * @param string $dir 'plugins' or 'themes'.
	 * @return string '' when the job holds no journal for the directory.
	 */
	private static function reset_journal_state( array $job, $dir ) {
		$journal = isset( $job['reset_links'] ) && is_array( $job['reset_links'] ) && isset( $job['reset_links'][ $dir ] ) ? $job['reset_links'][ $dir ] : null;
		return is_array( $journal ) && isset( $journal['state'] ) && is_string( $journal['state'] ) ? $journal['state'] : '';
	}

	/**
	 * What a reset did, in sentences, read from its job: for the end notice
	 * of the page and for the command line, which prints them once the job
	 * stopped. First the counts, then one sentence per reason an entry was
	 * left alone. A reset that failed or was cancelled then says that the
	 * layout of plugins and themes is as it was, or names each directory that
	 * is not back and the side directories that hold its parked entries. For
	 * a directory no rollback was tried for yet, it says that the next start
	 * puts them back.
	 *
	 * @param array $job Job.
	 * @return string[] Plain text: a page escapes it. Empty for an ordinary job.
	 */
	public static function reset_outcome_lines( array $job ) {
		$summary = self::reset_summary( $job );
		if ( null === $summary ) {
			return array();
		}
		// The side directories are kept while the journal says entries are moved.
		$sides = array();
		foreach ( $summary['incomplete'] as $dir ) {
			$journal = isset( $job['reset_links'][ $dir ] ) ? $job['reset_links'][ $dir ] : null;
			$state   = self::reset_journal_state( $job, $dir );
			if ( ( 'applying' === $state || 'applied' === $state ) && isset( $journal['old'], $journal['new'] ) && is_string( $journal['old'] ) && is_string( $journal['new'] ) ) {
				$sides[ $dir ] = array(
					'old' => $journal['old'],
					'new' => $journal['new'],
				);
			}
		}
		return self::reset_summary_lines( $summary, true, $sides );
	}

	/**
	 * The release channel of this sandbox as its links name it now, for the
	 * report of a reset that went through. The plugin comparison of a job
	 * holds the channel read at its manifest step, which for a reset is the
	 * one from before its links changed.
	 *
	 * Only the links are read, not the plugin headers: the label needs
	 * nothing else (Plugin_Compare::site_channel_label()).
	 *
	 * @param string $content_dir wp-content directory whose plugins/ and themes/ hold the links.
	 * @return string '' when no link of the sandbox points at a channel.
	 */
	private static function reset_channel_now( $content_dir = WP_CONTENT_DIR ) {
		return Plugin_Compare::site_channel_label(
			Plugin_Compare::link_states( $content_dir . '/plugins' ),
			Plugin_Compare::link_states( $content_dir . '/themes' ),
			get_option( Plugin_Compare::BRANCH_OPTION, '' )
		);
	}

	/**
	 * What goes under the plugins cell of a history entry for a reset: one
	 * sentence per reason an entry was left alone and, for a reset that
	 * failed or was cancelled, whether the layout was restored. The counts
	 * are in the cell itself (report_plugins_text()). A report holds no path:
	 * for a directory whose rollback could not finish the sentence points to
	 * the log of the sync, which names the side directories.
	 *
	 * @param mixed $report Sync report.
	 * @return string[] Plain text: a page escapes it. Empty for the report of an ordinary sync.
	 */
	public static function reset_report_lines( $report ) {
		$summary = is_array( $report ) && isset( $report['reset'] ) && is_array( $report['reset'] ) ? $report['reset'] : null;
		return null === $summary ? array() : self::reset_summary_lines( $summary, false );
	}

	/**
	 * The plugins cell of a history entry: the sentence of the plugin
	 * comparison, which holds the counts of a reset when the sync was one.
	 * A reset whose comparison could not be made still gives its counts.
	 *
	 * @param mixed       $report Sync report.
	 * @param string|null $status Status to word the sentence for. Null reads the report's own.
	 * @return string '' when the report holds neither a comparison nor the counts of a reset.
	 */
	public static function report_plugins_text( $report, $status = null ) {
		if ( ! is_array( $report ) ) {
			return '';
		}
		if ( isset( $report['plugin_changes'] ) && is_array( $report['plugin_changes'] ) ) {
			if ( null === $status ) {
				$status = isset( $report['status'] ) && is_string( $report['status'] ) ? $report['status'] : '';
			}
			return Plugin_Compare::describe( $report['plugin_changes'], $status, $report );
		}
		$reset  = isset( $report['reset'] ) && is_array( $report['reset'] ) ? $report['reset'] : array();
		$counts = isset( $reset['counts'] ) ? $reset['counts'] : null;
		return is_array( $counts ) ? Reset_Layout::describe( $counts, isset( $reset['restored'] ) && true === $reset['restored'] ) : '';
	}

	/**
	 * The sentences of a reset summary. The summary may come from a stored
	 * report, written by another release: whatever is not of the kind
	 * reset_summary() returns is left out.
	 *
	 * @param array $summary     reset_summary() result.
	 * @param bool  $with_counts Whether the counts open the sentences.
	 * @param array $sides       Directory => [ 'old' => path, 'new' => path ]: the side
	 *                           directories that still hold entries of a directory that is
	 *                           not back.
	 * @return string[]
	 */
	private static function reset_summary_lines( array $summary, $with_counts, array $sides = array() ) {
		$lines  = array();
		$counts = isset( $summary['counts'] ) && is_array( $summary['counts'] ) ? $summary['counts'] : null;
		// A reset whose layout was restored changed none of the entries it
		// counts: they are given as what it had planned.
		if ( $with_counts && null !== $counts ) {
			$lines[] = Reset_Layout::describe( $counts, isset( $summary['restored'] ) && true === $summary['restored'] ) . '.';
		}

		// Named with their directory, as in the check before a reset: a plugin
		// and a theme may share a name.
		$named = array();
		foreach ( isset( $summary['left'] ) && is_array( $summary['left'] ) ? $summary['left'] : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['dir'], $entry['name'], $entry['reason'] ) && in_array( $entry['dir'], Reset_Layout::DIRS, true ) && is_string( $entry['name'] ) && is_string( $entry['reason'] ) ) {
				$named[] = array(
					'name'   => $entry['dir'] . '/' . $entry['name'],
					'reason' => $entry['reason'],
				);
			}
		}
		$lines = array_merge( $lines, Reset_Layout::left_sentences( $named ) );
		$more  = ( null !== $counts && isset( $counts['left'] ) && is_numeric( $counts['left'] ) ? (int) $counts['left'] : 0 ) - count( $named );
		if ( $more > 0 ) {
			$lines[] = 1 === $more
				? '1 more entry was left alone and is not named here.'
				: sprintf( '%d more entries were left alone and are not named here.', $more );
		}

		if ( isset( $summary['restored'] ) && true === $summary['restored'] ) {
			// Worded for a reset that stopped before it moved an entry too: it
			// had nothing to put back.
			$lines[] = 'The plugin and theme layout is as it was before the reset.';
		}
		// A directory no rollback was tried for has no line in the log to point
		// to: its sentence says what puts its entries back.
		$pending = isset( $summary['pending'] ) && is_array( $summary['pending'] ) ? $summary['pending'] : array();
		foreach ( isset( $summary['incomplete'] ) && is_array( $summary['incomplete'] ) ? $summary['incomplete'] : array() as $dir ) {
			if ( ! in_array( $dir, Reset_Layout::DIRS, true ) ) {
				continue;
			}
			if ( in_array( $dir, $pending, true ) ) {
				$lines[] = isset( $sides[ $dir ] )
					? sprintf( 'The layout of %1$s/ is not back yet: what the reset moved out of %1$s/ is kept in %2$s, and the links it had not placed yet in %3$s. The next sync or reset to start puts them back before anything else.', $dir, $sides[ $dir ]['old'], $sides[ $dir ]['new'] )
					: sprintf( 'The layout of %s/ was not back yet when this was recorded: the next sync or reset to start puts back what the reset moved, before anything else.', $dir );
				continue;
			}
			$lines[] = isset( $sides[ $dir ] )
				? sprintf( 'The layout of %1$s/ was not restored: what the reset moved out of %1$s/ is kept in %2$s, and the links it had not placed yet in %3$s.', $dir, $sides[ $dir ]['old'], $sides[ $dir ]['new'] )
				: sprintf( 'The layout of %s/ was not restored: the log of the sync names what could not be put back and where it is kept.', $dir );
		}
		return $lines;
	}

	// -- A reset from the command line -----------------------------------------------

	/**
	 * Refuses `wp sandbox-sync run --reset` given with a flag a reset does
	 * not take. A reset runs with fixed options (options_for_reset()), so a
	 * flag that selects or tunes what a sync does would be ignored without a
	 * word: the command stops instead, before live is contacted.
	 *
	 * A reset takes --yes, --dry-run and --skip-disk-check. The global
	 * parameters of WP-CLI (--user, --url, --path and the like) are not flags
	 * of the command, and pass. Every other flag is refused for being there,
	 * whatever it holds. Of several, the one named is the first in the order
	 * the docblock of the command lists them; a flag the command does not
	 * have comes after those.
	 *
	 * WP-CLI does not hand the command every flag that was typed: one that
	 * needs a value and has none (--plugins) is dropped, with a warning. The
	 * command line as WP-CLI read it still holds that flag, as true, so the
	 * flags as typed are looked at too. They count only when --reset is among
	 * them: a command run from inside another one gets its own flags, while
	 * the flags as typed are those of the outer command.
	 *
	 * @param array $assoc_args Flags of the command, as WP-CLI hands them over: name => value,
	 *                          true for a bare flag, false for one typed with "no-" in front.
	 * @param mixed $typed      Flags as typed on the command line, in the same shape
	 *                          (the assoc_args of WP-CLI's runner). Anything but an array
	 *                          is none.
	 * @return \WP_Error|null reset_flags, with a message that names the flag as it was
	 *                        typed; null when the reset may go on.
	 */
	public static function reset_flag_refusal( array $assoc_args, $typed = null ) {
		$allowed = array( 'reset', 'yes', 'dry-run', 'skip-disk-check' );
		$globals = array( 'path', 'ssh', 'http', 'url', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'help' );
		// In the order of the docblock of CLI::run(). --no-safety arrives as 'safety'.
		$ordered = array( 'db-only', 'files-only', 'skip-uploads', 'full', 'audit-uploads', 'adopt-uploads', 'exclude-tables', 'schema-only-tables', 'safety', 'erase-connections', 'plugins', 'uploads', 'constants' );

		// A flag in both keeps what the command was handed.
		if ( is_array( $typed ) && ! empty( $typed['reset'] ) ) {
			$assoc_args += $typed;
		}

		// A flag made of digits is an integer as a key.
		$given   = array_map( 'strval', array_keys( $assoc_args ) );
		$refused = array_merge(
			array_values( array_intersect( $ordered, $given ) ),
			array_values( array_diff( $given, $allowed, $globals, $ordered ) )
		);
		if ( empty( $refused ) ) {
			return null;
		}
		return new \WP_Error( 'reset_flags', sprintf( '--reset cannot be combined with --%s%s.', false === $assoc_args[ $refused[0] ] ? 'no-' : '', $refused[0] ) );
	}

	/**
	 * What the command line prints for an error that stops `wp sandbox-sync
	 * run` before its job runs, or `wp sandbox-sync restore-earlier-tables`
	 * before it renames a table: the message and, for a code of a reset, the
	 * next step that code has (Error_Info::CODE_REMEDIATION). Every other
	 * error is its message alone.
	 *
	 * An ordinary sync meets a code of a reset too: a reset that stopped and
	 * could not put back what it moved refuses the start of any job, and the
	 * restore of the earlier tables (undo_abandoned_reset()).
	 *
	 * @param \WP_Error $error The error.
	 * @return string
	 */
	public static function reset_error_text( $error ) {
		$code = (string) $error->get_error_code();
		if ( 0 === strpos( $code, 'reset_' ) && isset( Error_Info::CODE_REMEDIATION[ $code ] ) ) {
			return $error->get_error_message() . ' ' . Error_Info::CODE_REMEDIATION[ $code ];
		}
		return $error->get_error_message();
	}

	/**
	 * Whether the command line prints a sentence of a reset as a warning.
	 * It prints what a reset would do before its prompt (reset_preview()) and
	 * what it did once the job stopped (reset_outcome_lines()). A warning is
	 * a sentence that tells of something left as it was, not put back or
	 * erased: an entry left alone, a directory whose layout is not back, a
	 * sandbox a failed sync left closed, a connection the reset erases. The
	 * counts and the ordinary course are not.
	 *
	 * @param mixed $line One sentence of reset_preview()['lines'] or of reset_outcome_lines().
	 * @return bool
	 */
	public static function reset_line_warns( $line ) {
		if ( ! is_string( $line ) ) {
			return false;
		}
		// The sentences of Reset_Layout::left_sentences(), of reset_summary_lines()
		// for a directory that is not back, and of reset_preview() for a closed
		// sandbox and for a connection no earlier sync recorded.
		foreach ( array( 'Left alone', 'The layout of ', 'A failed sync left this sandbox closed', 'This reset erases ' ) as $start ) {
			if ( 0 === strpos( $line, $start ) ) {
				return true;
			}
		}
		// The entries left alone that a summary counts and does not name.
		return 1 === preg_match( '/ left alone and (is|are) not named here\.\z/', $line );
	}
}
