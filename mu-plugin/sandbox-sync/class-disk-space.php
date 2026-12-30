<?php
/**
 * Free disk space on the sandbox, compared with the selected files before a
 * sync starts.
 *
 * The files step checks free space per directory, once the job runs. The four
 * file plans run first, so on a sandbox with less disk than live's uploads
 * that check used to fail after the earlier directories had been planned and
 * fetched. This comparison runs before anything starts, from the admin page,
 * the start request and the command line.
 *
 * It asks for the least the files step's own checks can ask for, in the order
 * the job runs them, so it never refuses a sync that would fit. When that
 * least fits, the verdict is an estimate: a file changed without changing size
 * is fetched, and the job checks again as it copies.
 *  - plugins, mu-plugins and themes are staged one after the other. The job
 *    first clones the entries it stages (incremental syncs, always plugins/,
 *    and any directory where a symlink must be kept) and checks the clone.
 *    Then, once the stage has lost what live does not have, it checks twice
 *    what it fetches on top of the stage. Per entry that is at least live's
 *    size plus what the entry grew by (all of it in a full sync). A directory
 *    found up to date loses its stage before the next one; one that certainly
 *    changes keeps a copy of live's until the swap.
 *  - uploads on the fast path (incremental) take only the partitions never
 *    synced or whose generations moved, the job's own rule; they count by what
 *    they grow, and that path keeps no margin. Otherwise every selected file
 *    is compared, chosen as the job chooses it, and the check wants what is
 *    fetched plus room for the download batches and the margin.
 * The database is not compared: managed database services keep their storage
 * where PHP cannot measure it (see docs/COMPATIBILITY.md).
 *
 * Live reports the sizes through the bearer-only `sizes` action. A live
 * release without it answers "Unknown action": the size is unknown, and
 * nothing is refused. A count cut short is a minimum: it can refuse, but it
 * never says that free space looks sufficient.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Disk_Space {

	// The margin each per-directory check of the files step keeps free on top
	// of what it needs. The step and this comparison both read it here.
	const MARGIN = 67108864; // 64 MiB.

	// Seconds live spends counting before it answers with what it has.
	const LIVE_BUDGET = 20;

	// Seconds the sandbox spends counting its own files.
	const LOCAL_BUDGET = 15;

	// Seconds live's answer for one selection is kept on the sandbox, so that
	// the page, the start request and the command line do not each make live
	// count again. Free space and the sandbox's own files are read every time.
	const CACHE_TTL = 180;

	// Seconds to wait before asking a live that is busy counting once more.
	const BUSY_WAIT = 5;

	const CODE_DIRS = array( 'plugins', 'mu-plugins', 'themes' );

	/** Room the uploads check keeps for the download batches in flight. */
	public static function batch_headroom() {
		return Client::parallel_downloads() * Files::BATCH_MAX_BYTES;
	}

	// -- Source side ----------------------------------------------------------

	/**
	 * Reads a `sizes` request body.
	 *
	 * @param mixed $body Decoded JSON: dirs; uploads (selection, null for all);
	 *                    known (partition => generation the sandbox synced and
	 *                    has not changed since) and source_id (the site those
	 *                    generations came from).
	 * @return array|\WP_Error
	 */
	public static function clean_request( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['dirs'] ) || ! is_array( $body['dirs'] ) || empty( $body['dirs'] ) ) {
			return new \WP_Error( 'sizes_request', 'A list of directories is required.' );
		}
		foreach ( $body['dirs'] as $dir ) {
			if ( ! is_string( $dir ) || ! in_array( $dir, Source_Endpoints::SYNCABLE_DIRS, true ) ) {
				return new \WP_Error( 'sizes_request', 'An unknown directory was requested.' );
			}
		}
		$uploads = null;
		if ( isset( $body['uploads'] ) ) {
			if ( ! is_array( $body['uploads'] ) || count( $body['uploads'] ) > 2000 ) {
				return new \WP_Error( 'sizes_request', 'The uploads selection must be a list of at most 2000 entries.' );
			}
			foreach ( $body['uploads'] as $entry ) {
				if ( ! Uploads_State::valid_selection_entry( $entry ) ) {
					return new \WP_Error( 'sizes_request', 'An invalid uploads entry was requested.' );
				}
			}
			$uploads = array_values( array_unique( $body['uploads'] ) );
		}
		$known = array();
		if ( isset( $body['known'] ) ) {
			if ( ! is_array( $body['known'] ) || count( $body['known'] ) > 5000 ) {
				return new \WP_Error( 'sizes_request', 'The known generations must be a map of at most 5000 partitions.' );
			}
			foreach ( $body['known'] as $scope => $generation ) {
				if ( ! Uploads_State::valid_scope( (string) $scope ) || ! is_int( $generation ) ) {
					return new \WP_Error( 'sizes_request', 'An invalid known generation was sent.' );
				}
				$known[ (string) $scope ] = $generation;
			}
		}
		$source_id = isset( $body['source_id'] ) && is_string( $body['source_id'] ) && preg_match( '/^[a-f0-9]{64}$/', $body['source_id'] ) ? $body['source_id'] : '';
		return array(
			'dirs'      => array_values( array_unique( $body['dirs'] ) ),
			'uploads'   => $uploads,
			'known'     => $known,
			'source_id' => $source_id,
		);
	}

	/**
	 * What live answers to `sizes`: code per top-level entry, so the sandbox
	 * can leave out what it does not stage and see what changed; uploads per
	 * partition with live's generations, so the sandbox can apply the fast
	 * path's rule. A partition the sandbox synced at the generation live still
	 * has is not counted. Everything shares one deadline; cancelled is set
	 * when $stop said so.
	 *
	 * @param array         $request     clean_request() result.
	 * @param float         $deadline    microtime() at which counting stops.
	 * @param callable|null $stop        Returns true when counting must end.
	 * @param string        $content_dir wp-content of this site.
	 * @param array|null    $state       Uploads generations (Uploads_State::snapshot()).
	 * @return array
	 */
	public static function live_sizes( $request, $deadline, $stop = null, $content_dir = WP_CONTENT_DIR, $state = null ) {
		$clock = self::clock( $deadline, $stop );
		$sizes = array( 'dirs' => array() );
		foreach ( $request['dirs'] as $dir ) {
			if ( 'uploads' !== $dir ) {
				$sizes['dirs'][ $dir ] = self::measure_tops( $content_dir . '/' . $dir, $clock );
			}
		}
		if ( in_array( 'uploads', $request['dirs'], true ) ) {
			$state       = null === $state ? Uploads_State::snapshot() : $state;
			$generations = array();
			foreach ( is_array( $state ) ? (array) $state['generations'] : array() as $scope => $generation ) {
				if ( Uploads_State::valid_scope( (string) $scope ) && Uploads_State::scope_selected( (string) $scope, $request['uploads'] ) ) {
					$generations[ (string) $scope ] = (int) $generation;
				}
			}
			foreach ( Uploads_State::discover_scopes( $content_dir . '/uploads' ) as $scope ) {
				if ( ! isset( $generations[ $scope ] ) && Uploads_State::scope_selected( $scope, $request['uploads'] ) ) {
					$generations[ $scope ] = 0;
				}
			}
			ksort( $generations, SORT_STRING );
			$source_id = hash( 'sha256', untrailingslashit( home_url() ) );
			$same_site = '' !== $request['source_id'] && hash_equals( $source_id, $request['source_id'] );
			$count     = array();
			$unchanged = array();
			foreach ( $generations as $scope => $generation ) {
				if ( $same_site && isset( $request['known'][ $scope ] ) && $request['known'][ $scope ] === $generation ) {
					$unchanged[] = $scope;
				} else {
					$count[] = $scope;
				}
			}
			$measured         = self::measure_partitions( $content_dir . '/uploads', $count, $clock );
			$sizes['uploads'] = array(
				'source_id'   => $source_id,
				'generations' => $generations,
				'partitions'  => $measured['partitions'],
				'years'       => $measured['years'],
				'unchanged'   => $unchanged,
				'complete'    => $measured['complete'],
			);
		}
		if ( 'stopped' === $clock() ) {
			$sizes['cancelled'] = true;
		}
		return $sizes;
	}

	/**
	 * Bytes per top-level entry of a code directory. Symlinks are skipped, as
	 * the sync skips them; top-level ones are named, because the job decides
	 * what to set aside with them.
	 *
	 * @param string         $base_dir Directory to count.
	 * @param float|callable $deadline microtime() at which counting stops, or a clock().
	 * @return array{tops:array<string,int>,links:string[],complete:bool}
	 */
	public static function measure_tops( $base_dir, $deadline ) {
		$clock    = is_callable( $deadline ) ? $deadline : self::clock( $deadline, null );
		$measured = array(
			'tops'     => array(),
			'links'    => Files::top_level_listing( $base_dir )['links'],
			'complete' => true,
		);
		foreach ( Files::walk( $base_dir ) as $file ) {
			if ( '' !== $clock() ) {
				$measured['complete'] = false;
				break;
			}
			$top                      = explode( '/', $file['p'], 2 )[0];
			$measured['tops'][ $top ] = ( $measured['tops'][ $top ] ?? 0 ) + (int) $file['s'];
		}
		return $measured;
	}

	/**
	 * Bytes of each listed uploads partition, read from the disk. A count cut
	 * short keeps what it counted. Of "other", the bytes that sit in a year
	 * folder are also given per year: outside the fast path the job selects
	 * them with that year (file_in_scope()), on it with "other".
	 *
	 * @param string         $base_dir Uploads directory.
	 * @param string[]       $scopes   YYYY/MM partitions and/or "other".
	 * @param float|callable $deadline microtime() at which counting stops, or a clock().
	 * @return array{partitions:array<string,int>,years:array<string,int>,complete:bool}
	 */
	public static function measure_partitions( $base_dir, $scopes, $deadline ) {
		$clock    = is_callable( $deadline ) ? $deadline : self::clock( $deadline, null );
		$measured = array(
			'partitions' => array(),
			'years'      => array(),
			'complete'   => true,
		);
		foreach ( $scopes as $scope ) {
			$measured['partitions'][ $scope ] = 0;
			foreach ( Files::walk_upload_scope( $base_dir, $scope, false ) as $file ) {
				if ( '' !== $clock() ) {
					$measured['complete'] = false;
					return $measured;
				}
				$measured['partitions'][ $scope ] += (int) $file['s'];
				if ( 'other' === $scope && preg_match( '#^(\d{4})/#', $file['p'], $year ) ) {
					$measured['years'][ $year[1] ] = ( $measured['years'][ $year[1] ] ?? 0 ) + (int) $file['s'];
				}
			}
		}
		return $measured;
	}

	/**
	 * Bytes of an uploads selection the way the job selects files outside
	 * the fast path: a file in a year folder goes with that year.
	 *
	 * @param array      $measured  measure_partitions() result (or live's answer).
	 * @param array|null $selection Uploads selection, null for all.
	 */
	private static function selected_bytes( $measured, $selection ) {
		$total = 0;
		$years = array_map( 'intval', (array) ( $measured['years'] ?? array() ) );
		foreach ( (array) $measured['partitions'] as $scope => $bytes ) {
			$scope = (string) $scope;
			if ( 'other' === $scope ) {
				if ( null === $selection || in_array( 'other', $selection, true ) ) {
					$total += max( 0, (int) $bytes - array_sum( $years ) );
				}
			} elseif ( Uploads_State::scope_selected( $scope, $selection ) ) {
				$total += max( 0, (int) $bytes );
			}
		}
		foreach ( $years as $year => $bytes ) {
			foreach ( null === $selection ? array( (string) $year ) : $selection as $entry ) {
				if ( (string) $year === $entry || 0 === strpos( $entry, $year . '/' ) ) {
					$total += max( 0, $bytes );
					break;
				}
			}
		}
		return $total;
	}

	/**
	 * A clock for one count: '' while counting may go on, then 'deadline' or
	 * 'stopped' for good. $stop is asked at most once a second.
	 */
	private static function clock( $deadline, $stop ) {
		$state = (object) array(
			'asked'  => 0.0,
			'reason' => '',
		);
		return function () use ( $deadline, $stop, $state ) {
			if ( '' !== $state->reason ) {
				return $state->reason;
			}
			$now = microtime( true );
			if ( $now >= $deadline ) {
				$state->reason = 'deadline';
			} elseif ( null !== $stop && $now - $state->asked >= 1 ) {
				$state->asked = $now;
				if ( call_user_func( $stop ) ) {
					$state->reason = 'stopped';
				}
			}
			return $state->reason;
		};
	}

	// -- Sandbox side ---------------------------------------------------------

	/**
	 * The parts of the sync options that decide what the files step needs,
	 * read as start_job() reads them. Directories keep their order: it is the
	 * order the job plans them in.
	 */
	public static function selection( $options ) {
		$options = is_array( $options ) ? $options : array();
		$asked   = isset( $options['dirs'] ) && is_array( $options['dirs'] ) ? $options['dirs'] : Source_Endpoints::SYNCABLE_DIRS;
		$dirs    = array();
		foreach ( $asked as $dir ) {
			if ( is_string( $dir ) && in_array( $dir, Source_Endpoints::SYNCABLE_DIRS, true ) && ! in_array( $dir, $dirs, true ) ) {
				$dirs[] = $dir;
			}
		}
		$uploads = null;
		if ( isset( $options['uploads_scope'] ) && is_array( $options['uploads_scope'] ) ) {
			$uploads = array();
			foreach ( $options['uploads_scope'] as $entry ) {
				$entry = trim( (string) $entry );
				if ( Uploads_State::valid_selection_entry( $entry ) && ! in_array( $entry, $uploads, true ) ) {
					$uploads[] = $entry;
				}
			}
		}
		return array(
			'dirs'         => $dirs,
			'plugins'      => isset( $options['plugins'] ) && is_array( $options['plugins'] ) ? array_values( array_map( 'strval', $options['plugins'] ) ) : null,
			'uploads'      => $uploads,
			'incremental'  => ! empty( $options['incremental'] ),
			'uploads_fast' => ! array_key_exists( 'uploads_fast', $options ) || ! empty( $options['uploads_fast'] ),
			'full_audit'   => ! empty( $options['uploads_full_audit'] ),
		);
	}

	/** Whether uploads take the fast path, as step_dir_plan() decides. */
	private static function fast_uploads( $selection ) {
		return $selection['incremental'] && $selection['uploads_fast'];
	}

	/**
	 * Partitions the sandbox has synced and not changed since, with the
	 * generation live had then. Live does not count those still at that
	 * generation: the fast path will not touch them.
	 *
	 * @return array{source_id:string,known:array<string,int>}
	 */
	public static function known_generations( $selection, $local, $cursor ) {
		$known = array();
		if ( ! self::fast_uploads( $selection ) || $selection['full_audit'] || empty( $cursor['source_id'] ) ) {
			return array(
				'source_id' => '',
				'known'     => $known,
			);
		}
		foreach ( (array) ( $cursor['partitions'] ?? array() ) as $scope => $entry ) {
			$scope = (string) $scope;
			if ( ! is_array( $entry ) || ! Uploads_State::valid_scope( $scope ) || ! Uploads_State::scope_selected( $scope, $selection['uploads'] ) ) {
				continue;
			}
			if ( (int) ( $local['generations'][ $scope ] ?? 0 ) === (int) ( $entry['local_generation'] ?? -1 ) ) {
				$known[ $scope ] = (int) ( $entry['source_generation'] ?? -1 );
			}
		}
		return array(
			'source_id' => (string) $cursor['source_id'],
			'known'     => $known,
		);
	}

	/**
	 * The selected partitions, and those the sync will copy or compare: the
	 * rule of step_uploads_plan_fast() on the fast path, all of them
	 * otherwise.
	 *
	 * @param array $selection selection() result.
	 * @param array $live      Live's uploads answer: source_id, generations, partitions.
	 * @param array $local     This sandbox's Uploads_State::snapshot().
	 * @param array $cursor    This sandbox's Uploads_State::cursor().
	 * @return array{all:string[],touched:string[]}
	 */
	public static function touched_partitions( $selection, $live, $local, $cursor ) {
		$all = array();
		foreach ( array_merge( array_keys( (array) $live['generations'] ), array_keys( (array) $live['partitions'] ), (array) ( $local['scopes'] ?? array() ), array_keys( (array) ( $local['generations'] ?? array() ) ) ) as $scope ) {
			$scope = (string) $scope;
			if ( Uploads_State::valid_scope( $scope ) && Uploads_State::scope_selected( $scope, $selection['uploads'] ) && ! in_array( $scope, $all, true ) ) {
				$all[] = $scope;
			}
		}
		sort( $all, SORT_STRING );
		if ( ! self::fast_uploads( $selection ) ) {
			return array(
				'all'     => $all,
				'touched' => $all,
			);
		}
		$touched = array();
		foreach ( $all as $scope ) {
			if ( ! Uploads_State::partition_committed( (string) $live['source_id'], $scope, $cursor ) ) {
				$touched[] = $scope;
				continue;
			}
			$entry = $cursor['partitions'][ $scope ];
			if ( $selection['full_audit']
				|| (int) ( $live['generations'][ $scope ] ?? 0 ) !== (int) ( $entry['source_generation'] ?? -1 )
				|| (int) ( $local['generations'][ $scope ] ?? 0 ) !== (int) ( $entry['local_generation'] ?? -1 ) ) {
				$touched[] = $scope;
			}
		}
		return array(
			'all'     => $all,
			'touched' => $touched,
		);
	}

	/**
	 * The comparison. Walks the selected directories in the job's order and
	 * keeps, for each check the files step will make, the free space it will
	 * want at that point, counting the stages earlier directories leave.
	 *
	 * @param array $in order; incremental; uploads_fast;
	 *                  code: dir => [ live => top => bytes, local => top => bytes of
	 *                  the entries the job stages, staged => those entries' names,
	 *                  links => whether the sandbox holds a symlink among them,
	 *                  local_complete ];
	 *                  uploads: [ live, local (null when not counted) ] over the touched
	 *                  partitions, or null; live_complete; free_content; free_uploads;
	 *                  same_volume.
	 * @return array{status:string,need:int,headroom:int,need_uploads:int|null,incomplete:bool}
	 */
	public static function assess( $in ) {
		$used         = 0;
		$need         = 0;
		$headroom     = 0;
		$need_uploads = 0;
		$incomplete   = empty( $in['live_complete'] );
		$require      = function ( $bytes, $kept ) use ( &$need, &$headroom ) {
			if ( $bytes > $need ) {
				$need     = $bytes;
				$headroom = $kept;
			}
		};
		foreach ( $in['order'] as $dir ) {
			if ( 'uploads' === $dir ) {
				if ( empty( $in['uploads'] ) ) {
					continue;
				}
				$live   = (int) $in['uploads']['live'];
				$growth = null === $in['uploads']['local'] ? null : max( 0, $live - (int) $in['uploads']['local'] );
				if ( null === $growth ) {
					$incomplete = true;
				}
				if ( empty( $in['incremental'] ) || empty( $in['uploads_fast'] ) ) {
					// The in-place check: what it fetches, batches and margin.
					$fetch = empty( $in['incremental'] ) ? $live : (int) $growth;
					$kept  = self::batch_headroom() + self::MARGIN;
					$require( $used + $fetch + $kept, $kept );
				}
				if ( ! empty( $in['same_volume'] ) ) {
					$require( $used + (int) $growth, 0 );
					$used += (int) $growth;
				} else {
					$need_uploads = max( $need_uploads, (int) $growth );
				}
				continue;
			}
			if ( ! isset( $in['code'][ $dir ] ) ) {
				continue;
			}
			$code = $in['code'][ $dir ];
			if ( empty( $code['local_complete'] ) ) {
				$incomplete = true;
			}
			// The job clones the staged entries first when the sync is
			// incremental, for plugins/, or when a symlink must be kept.
			$clone = ! empty( $in['incremental'] ) || 'plugins' === $dir || ! empty( $code['links'] );
			if ( $clone ) {
				$require( $used + array_sum( $code['local'] ) + self::MARGIN, self::MARGIN );
			}
			// Then, once the stage has lost what live does not have, it wants
			// twice what it fetches on top of the stage. Per entry the stage
			// and the fetch hold at least live's size, and the fetch at least
			// what the entry grew by (all of it in a full sync, or when the
			// entry is not staged). A same-size change is not seen: hence the
			// least need, and an estimate when it fits.
			$second  = 0;
			$fetched = 0;
			foreach ( $code['live'] as $top => $bytes ) {
				$top    = (string) $top;
				$staged = $clone && in_array( $top, $code['staged'], true );
				if ( empty( $in['incremental'] ) || ! $staged ) {
					$fetch = $bytes;
				} elseif ( ! empty( $code['local_complete'] ) ) {
					$fetch = max( 0, $bytes - (int) ( $code['local'][ $top ] ?? 0 ) );
				} else {
					$fetch = 0;
				}
				$second  += $bytes + $fetch;
				$fetched += $fetch;
			}
			$require( $used + $second + self::MARGIN, self::MARGIN );
			// A directory the job finds up to date loses its stage before the
			// next one; one that certainly changes (something fetched, or a
			// staged entry live does not have) keeps live's copy until the swap.
			$removed = array_diff( $code['staged'], array_map( 'strval', array_keys( $code['live'] ) ) );
			if ( empty( $in['incremental'] ) || $fetched > 0 || ! empty( $removed ) ) {
				$used += array_sum( $code['live'] );
			}
		}

		$same  = ! empty( $in['same_volume'] );
		$short = ( null !== $in['free_content'] && $need > $in['free_content'] )
			|| ( ! $same && null !== $in['free_uploads'] && $need_uploads > $in['free_uploads'] );
		$known = null !== $in['free_content'] && ( $same || null !== $in['free_uploads'] );
		return array(
			'status'       => $short ? 'short' : ( $incomplete || ! $known ? 'unknown' : 'fits' ),
			'need'         => $need,
			'headroom'     => $headroom,
			'need_uploads' => $same ? null : $need_uploads,
			'incomplete'   => $incomplete,
		);
	}

	/**
	 * Measures and compares for a sync started with $options. The counts are
	 * kept for CACHE_TTL per selection; free space is read now.
	 *
	 * @return array Figures and assess() output. status is none when no
	 *               directory is selected; reason says why live gave no sizes:
	 *               old, busy, malformed or error (message in error).
	 */
	public static function check( $options ) {
		$selection = self::selection( $options );
		$result    = array(
			'status'        => 'none',
			'reason'        => '',
			'error'         => '',
			'live_code'     => null,
			'live_uploads'  => null,
			'local_uploads' => null,
			'touched'       => 0,
			'selected'      => 0,
			'live_complete' => true,
			'incomplete'    => false,
			'free_content'  => null,
			'free_uploads'  => null,
			'same_volume'   => true,
			'simulated'     => null !== self::simulated_free( self::test_constant() ),
			'quota_hidden'  => self::quota_hidden(),
			'need'          => null,
			'headroom'      => 0,
			'need_uploads'  => null,
		);
		if ( empty( $selection['dirs'] ) ) {
			return $result;
		}

		$uploads_dir            = WP_CONTENT_DIR . '/uploads';
		$result['free_content'] = self::free_bytes( WP_CONTENT_DIR );
		$result['free_uploads'] = self::free_bytes( is_dir( $uploads_dir ) ? $uploads_dir : WP_CONTENT_DIR );
		$result['same_volume']  = self::same_volume( WP_CONTENT_DIR, $uploads_dir );
		$result['status']       = 'unknown';

		$counts = self::counts( $selection );
		if ( isset( $counts['reason'] ) ) {
			$result['reason'] = $counts['reason'];
			$result['error']  = $counts['error'];
			return $result;
		}
		if ( ! empty( $counts['code'] ) ) {
			$result['live_code'] = 0;
			foreach ( $counts['code'] as $code ) {
				$result['live_code'] += array_sum( $code['live'] );
			}
		}
		if ( null !== $counts['uploads'] ) {
			$result['live_uploads']  = $counts['uploads']['live'];
			$result['local_uploads'] = $counts['uploads']['local'];
			$result['touched']       = $counts['uploads']['touched'];
			$result['selected']      = $counts['uploads']['selected'];
		}
		$result['live_complete'] = $counts['live_complete'];
		return array_merge(
			$result,
			self::assess(
				array(
					'order'         => $selection['dirs'],
					'incremental'   => $selection['incremental'],
					'uploads_fast'  => $selection['uploads_fast'],
					'code'          => $counts['code'],
					'uploads'       => $counts['uploads'],
					'live_complete' => $counts['live_complete'],
					'free_content'  => $result['free_content'],
					'free_uploads'  => $result['free_uploads'],
					'same_volume'   => $result['same_volume'],
				)
			)
		);
	}

	/**
	 * Live's counts and the sandbox's, for one selection. Only live's answer
	 * is kept (live_answer()); the sandbox's files are counted every time,
	 * like its free space, so space freed here counts at the next comparison.
	 */
	private static function counts( $selection ) {
		$code_dirs = array_values( array_intersect( $selection['dirs'], self::CODE_DIRS ) );
		$uploads   = in_array( 'uploads', $selection['dirs'], true );
		$fast      = self::fast_uploads( $selection );
		$local     = $uploads ? Uploads_State::snapshot() : array();
		$local     = is_array( $local ) ? $local : array();
		$cursor    = Uploads_State::cursor();
		$known     = self::known_generations( $selection, $local, $cursor );
		$asked     = $selection['uploads'];
		if ( $uploads && ! $fast && is_array( $asked ) && ! in_array( 'other', $asked, true ) ) {
			// Outside the fast path a year also takes the files directly in
			// its folder, which live counts under "other".
			$asked[] = 'other';
		}
		$answer = self::live_answer(
			array(
				'dirs'      => $selection['dirs'],
				'uploads'   => $asked,
				'known'     => $known['known'],
				'source_id' => $known['source_id'],
			)
		);
		if ( isset( $answer['reason'] ) ) {
			return $answer;
		}
		$live_uploads = $answer['uploads'] ?? null;
		if ( ( ! empty( $code_dirs ) && ( ! isset( $answer['dirs'] ) || ! is_array( $answer['dirs'] ) ) )
			|| ( $uploads && ( ! is_array( $live_uploads ) || ! isset( $live_uploads['source_id'], $live_uploads['generations'], $live_uploads['partitions'] ) || ! is_array( $live_uploads['generations'] ) || ! is_array( $live_uploads['partitions'] ) ) ) ) {
			return array(
				'reason' => 'malformed',
				'error'  => '',
			);
		}

		$clock         = self::clock( microtime( true ) + self::LOCAL_BUDGET, null );
		$live_complete = true;
		$code          = array();
		foreach ( $code_dirs as $dir ) {
			$target  = WP_CONTENT_DIR . '/' . $dir;
			$listing = Files::top_level_listing( $target );
			$entries = array_merge( $listing['dirs'], $listing['files'] );
			$reply   = isset( $answer['dirs'][ $dir ] ) && is_array( $answer['dirs'][ $dir ] ) ? $answer['dirs'][ $dir ] : array();
			// What the job stages: plugins/ and themes/ set some entries
			// aside first, with the same rule; mu-plugins/ stages everything.
			$staged = null;
			if ( isset( Sync_Runner::KEPT_DIRS[ $dir ] ) ) {
				$plan   = Sync_Runner::set_aside_plan( $dir, $target, array_map( 'strval', (array) ( $reply['links'] ?? array() ) ), 'plugins' === $dir ? $selection['plugins'] : null );
				$staged = $plan['staged_tops'];
			}
			$staged_entries = null === $staged ? $entries : array_values( array_intersect( $entries, $staged ) );
			$tops           = array();
			foreach ( isset( $reply['tops'] ) && is_array( $reply['tops'] ) ? $reply['tops'] : array() as $top => $bytes ) {
				$top = (string) $top;
				// The sync skips a live entry the sandbox holds as a symlink, a
				// plugin outside the selection and the protected plugins.
				if ( in_array( $top, $listing['links'], true )
					|| ( 'plugins' === $dir && ( in_array( $top, Sync_Runner::PROTECTED_PLUGINS, true ) || ( is_array( $selection['plugins'] ) && ! in_array( $top, $selection['plugins'], true ) ) ) ) ) {
					continue;
				}
				$tops[ $top ] = max( 0, (int) $bytes );
			}
			$live_complete = $live_complete && ! empty( $reply['complete'] );
			$counted       = self::measure_tops( $target, $clock );
			$local_bytes   = array();
			foreach ( $staged_entries as $entry ) {
				$local_bytes[ $entry ] = (int) ( $counted['tops'][ $entry ] ?? 0 );
			}
			$code[ $dir ] = array(
				'live'           => $tops,
				'local'          => $local_bytes,
				'staged'         => $staged_entries,
				'links'          => ! empty( Files::symlink_paths( $target, $staged ) ),
				'local_complete' => $counted['complete'],
			);
		}

		$uploads_counts = null;
		if ( $uploads ) {
			$base = WP_CONTENT_DIR . '/uploads';
			if ( $fast ) {
				$partitions = self::touched_partitions( $selection, $live_uploads, $local, $cursor );
				$live_bytes = 0;
				foreach ( $partitions['touched'] as $scope ) {
					if ( isset( $live_uploads['partitions'][ $scope ] ) ) {
						$live_bytes += max( 0, (int) $live_uploads['partitions'][ $scope ] );
					} elseif ( in_array( $scope, (array) ( $live_uploads['unchanged'] ?? array() ), true ) ) {
						// Live skipped a partition the sync will touch after all.
						$live_complete = false;
					}
				}
				$counted     = self::measure_partitions( $base, $partitions['touched'], $clock );
				$local_bytes = $counted['complete'] ? array_sum( $counted['partitions'] ) : null;
				$touched     = count( $partitions['touched'] );
				$selected    = count( $partitions['all'] );
			} else {
				// Every selected file is compared, chosen as the job chooses it.
				$scopes = array( 'other' );
				foreach ( array_merge( array_keys( $live_uploads['partitions'] ), Uploads_State::discover_scopes( $base ) ) as $scope ) {
					$scope = (string) $scope;
					if ( 'other' !== $scope && Uploads_State::valid_scope( $scope ) && Uploads_State::scope_selected( $scope, $selection['uploads'] ) && ! in_array( $scope, $scopes, true ) ) {
						$scopes[] = $scope;
					}
				}
				$live_bytes  = self::selected_bytes( $live_uploads, $selection['uploads'] );
				$counted     = self::measure_partitions( $base, $scopes, $clock );
				$local_bytes = $counted['complete'] ? self::selected_bytes( $counted, $selection['uploads'] ) : null;
				$touched     = count( $scopes );
				$selected    = $touched;
			}
			$live_complete  = $live_complete && ! empty( $live_uploads['complete'] );
			$uploads_counts = array(
				'live'     => $live_bytes,
				'local'    => $local_bytes,
				'touched'  => $touched,
				'selected' => $selected,
			);
		}

		return array(
			'code'          => $code,
			'uploads'       => $uploads_counts,
			'live_complete' => $live_complete,
		);
	}

	/**
	 * Live's answer to `sizes`, kept for CACHE_TTL per request. A sync that
	 * ended since makes it stale, so its report is part of the key. An answer
	 * without sizes is not kept. Live counts one selection at a time: when it
	 * is busy, it is asked once more after a short wait.
	 *
	 * @return array Live's answer, or reason (old, busy, stopped, error) and error.
	 */
	private static function live_answer( $request ) {
		$report = get_option( Sync_Runner::OPT_LAST_REPORT );
		$key    = 'sandbox_sync_disk_' . md5(
			(string) wp_json_encode(
				array(
					$request,
					is_array( $report ) ? array( $report['job_id'] ?? '', $report['finished_at'] ?? 0 ) : null,
				)
			)
		);
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$body          = $request;
		$body['known'] = (object) $request['known'];
		for ( $attempt = 0; ; $attempt++ ) {
			$answer = Client::post_json(
				'sizes',
				$body,
				array(),
				array(
					'timeout'  => self::LIVE_BUDGET + 30,
					'attempts' => 1,
				)
			);
			if ( ! is_wp_error( $answer ) ) {
				break;
			}
			$data   = $answer->get_error_data();
			$source = is_array( $data ) && isset( $data['source_code'] ) ? (string) $data['source_code'] : '';
			if ( 'sizes_busy' === $source && 0 === $attempt ) {
				sleep( max( 0, (int) apply_filters( 'sandbox_sync_sizes_busy_wait', self::BUSY_WAIT ) ) );
				continue;
			}
			$reason = 'error';
			if ( 'http_400' === $answer->get_error_code() && false !== stripos( $answer->get_error_message(), 'Unknown action' ) ) {
				$reason = 'old';
			} elseif ( 'sizes_busy' === $source ) {
				$reason = 'busy';
			} elseif ( 'sizes_stopped' === $source ) {
				$reason = 'stopped';
			}
			return array(
				'reason' => $reason,
				'error'  => $answer->get_error_message(),
			);
		}
		set_transient( $key, $answer, self::CACHE_TTL );
		return $answer;
	}

	/**
	 * What to say about a check() result, one sentence per line, for the admin
	 * page and the command line alike.
	 *
	 * @return string[]
	 */
	public static function lines( $result ) {
		if ( 'none' === $result['status'] ) {
			return array();
		}
		$lines = array();
		$code  = $result['live_code'];
		$live  = $result['live_uploads'];
		if ( null === $code && null === $live ) {
			if ( 'old' === $result['reason'] ) {
				$why = 'live runs an older Sandbox Sync release that does not report it';
			} elseif ( 'busy' === $result['reason'] ) {
				$why = 'live is busy counting another selection';
			} elseif ( 'stopped' === $result['reason'] ) {
				$why = 'live stopped counting (emergency stop on live)';
			} elseif ( 'malformed' === $result['reason'] ) {
				$why = 'live sent an answer this release cannot read';
			} else {
				$why = 'live did not answer: ' . $result['error'];
			}
			$lines[] = sprintf( 'Live selection: size unknown (%s).', $why );
			$lines[] = sprintf( 'Free on sandbox: %s.', self::free_text( $result ) );
			$lines[] = 'Free space is not compared, so nothing holds the sync back.';
			$lines[] = 'The database is not counted.';
			return $lines;
		}

		$parts   = null !== $code && null !== $live ? sprintf( ' (code %s, uploads %s)', self::size( $code ), self::size( $live ) ) : '';
		$lines[] = sprintf( 'Live selection: %s %s%s.', $result['live_complete'] ? 'about' : 'at least', self::size( (int) $code + (int) $live ), $parts );
		if ( null !== $live && $result['touched'] < $result['selected'] ) {
			$lines[] = sprintf( 'Uploads unchanged since the last sync are not counted: %d of %d selected uploads months, which this sync will not copy.', $result['selected'] - $result['touched'], $result['selected'] );
		}
		if ( ! $result['live_complete'] ) {
			$lines[] = sprintf( 'Live stopped counting after %d seconds, so these are minimums.', self::LIVE_BUDGET );
		}
		if ( null !== $live && null === $result['local_uploads'] ) {
			$lines[] = sprintf( 'The uploads on the sandbox could not be counted in %d seconds, so what uploads add is not known.', self::LOCAL_BUDGET );
		} elseif ( null !== $live && $result['local_uploads'] > 0 ) {
			$lines[] = sprintf( 'Already on the sandbox in those uploads: about %s.', self::size( $result['local_uploads'] ) );
		}
		if ( 'fits' === $result['status'] ) {
			// The least the sync can need fits. A file changed without
			// changing size can make it need more, so this is no promise.
			$lines[] = sprintf( 'Free space looks sufficient for this selection (estimate: %s needed, %s free). The sync checks again as it copies.', self::estimate_text( $result ), self::free_text( $result ) );
			$lines[] = 'The database is not counted.';
			return $lines;
		}
		$lines[] = sprintf( 'Free on sandbox: %s.', self::free_text( $result ) );

		$need = self::need_text( $result );
		if ( 'short' === $result['status'] ) {
			$lines[] = sprintf( 'Needed: %s. Not enough space.', $need );
		} elseif ( ! empty( $result['incomplete'] ) ) {
			$lines[] = sprintf( 'Needed: %s so far. The check is incomplete, so this does not say the sync fits.', $need );
		} else {
			$lines[] = sprintf( 'Needed: %s. Free space is unknown, so it is not compared.', $need );
		}
		$lines[] = 'The database is not counted.';
		return $lines;
	}

	/**
	 * The comparison in one short sentence, for the sync page and for the log
	 * of a reset. The command line keeps every figure through lines(); a
	 * refused start on the page names the figures in its notice. A reset has
	 * no selection, so its sentence names the files of a reset.
	 *
	 * @param array $result check() result.
	 * @param bool  $reset  Whether the comparison is for a reset. Only the wording
	 *                      differs: what was measured comes from the options.
	 * @return string Empty when nothing was compared.
	 */
	public static function page_line( $result, $reset = false ) {
		if ( 'none' === $result['status'] ) {
			return '';
		}
		$files = $reset ? 'the files of a reset' : 'the selected files';
		if ( null === $result['live_code'] && null === $result['live_uploads'] ) {
			return sprintf( 'Free space not compared: live did not report the size of %s.', $files );
		}
		if ( 'fits' === $result['status'] ) {
			// An estimate, not a promise: the sync checks again as it copies.
			return sprintf( 'Free space looks sufficient for %s (%s needed, %s free).', $files, self::estimate_text( $result ), self::free_text( $result ) );
		}
		if ( 'short' === $result['status'] ) {
			return sprintf( 'Not enough free space for %s (%s needed, %s free).', $files, self::need_text( $result, false ), self::free_text( $result ) );
		}
		if ( ! empty( $result['incomplete'] ) ) {
			return 'Free space not compared: the check did not finish.';
		}
		if ( ! empty( $result['quota_hidden'] ) && null === $result['free_content'] ) {
			return sprintf( '%s need %s of free space.', ucfirst( $files ), self::need_text( $result, false ) );
		}
		return sprintf( '%s need %s. Free space on this sandbox is unknown, so it is not compared.', ucfirst( $files ), self::need_text( $result, false ) );
	}

	/**
	 * Why a sync was not started, in one notice. A reset has no selection to
	 * reduce, so its notice names the reset and only asks for space.
	 *
	 * @param array  $result  check() result with status short.
	 * @param string $context admin (the page offers Start anyway), cli (the
	 *                        command has --skip-disk-check), dry-run, or start
	 *                        (the start request itself).
	 * @param bool   $reset   Whether the sync is a reset.
	 */
	public static function refusal( $result, $context, $reset = false ) {
		if ( $reset ) {
			$message = sprintf(
				'%s: the reset needs %s free on this sandbox, and %s %s free. Free some space, then start the reset again.',
				'dry-run' === $context ? 'A reset would be refused' : 'Reset not started',
				self::need_text( $result, false ),
				self::free_text( $result ),
				empty( $result['same_volume'] ) ? 'are' : 'is'
			);
		} else {
			$message = sprintf(
				'%s: the selected files need %s free on this sandbox, and %s %s free. Free some space or select fewer files, then start again.',
				'dry-run' === $context ? 'A run with this selection would be refused' : 'Sync not started',
				self::need_text( $result, false ),
				self::free_text( $result ),
				empty( $result['same_volume'] ) ? 'are' : 'is'
			);
		}
		if ( 'cli' === $context || 'dry-run' === $context ) {
			$message .= ' To start anyway, run the command again with --skip-disk-check.';
		}
		return $message;
	}

	/** The line under the Start button before the first comparison. */
	public static function page_hint() {
		if ( self::quota_hidden() && null === self::simulated_free( self::test_constant() ) ) {
			return 'The selected files are measured before a sync starts.';
		}
		$uploads_dir = WP_CONTENT_DIR . '/uploads';
		$result      = array(
			'free_content' => self::free_bytes( WP_CONTENT_DIR ),
			'free_uploads' => self::free_bytes( is_dir( $uploads_dir ) ? $uploads_dir : WP_CONTENT_DIR ),
			'same_volume'  => self::same_volume( WP_CONTENT_DIR, $uploads_dir ),
			'simulated'    => null !== self::simulated_free( self::test_constant() ),
		);
		return sprintf( 'Free on sandbox: %s. The selected files are compared with it before a sync starts.', self::free_text( $result ) );
	}

	/**
	 * Free bytes at $path, or null when unknown. A positive
	 * SANDBOX_SYNC_TEST_FREE_SPACE replaces the real figure, for testing the
	 * refusal on a site with plenty of space. It is read here only: the checks
	 * that run during a sync still measure the disk.
	 */
	public static function free_bytes( $path ) {
		$simulated = self::simulated_free( self::test_constant() );
		if ( null !== $simulated ) {
			return $simulated;
		}
		if ( self::quota_hidden() ) {
			return null;
		}
		$free = @disk_free_space( $path );
		return false === $free ? null : (int) $free;
	}

	/**
	 * The test constant's value in bytes, or null when it is off: only a
	 * positive whole number (or a string of digits) turns it on, so false, 0
	 * or '' switch it off and '10GB' is not read as 10 bytes.
	 */
	public static function simulated_free( $value ) {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^[1-9]\d*$/', $value ) ) {
			return (int) $value;
		}
		return null;
	}

	private static function test_constant() {
		return defined( 'SANDBOX_SYNC_TEST_FREE_SPACE' ) ? constant( 'SANDBOX_SYNC_TEST_FREE_SPACE' ) : null;
	}

	/** What the system says when a write finds no room. */
	const FULL_PATTERN = '/No space left on device|Disk quota exceeded|out of free disk space/i';

	/** The first warning of a full disk since watch_writes(), if any. */
	private static $full_warning = null;

	/**
	 * Records, until stop_watching(), the first PHP warning that says a write
	 * found no room. Warnings silenced with @ are seen too, and every warning
	 * still goes on to the handler that was in place.
	 */
	public static function watch_writes() {
		self::$full_warning = null;
		$previous           = null;
		$previous           = set_error_handler(
			function ( $number, $text, $file = '', $line = 0 ) use ( &$previous ) {
				if ( null === self::$full_warning && preg_match( self::FULL_PATTERN, (string) $text ) ) {
					self::$full_warning = (string) $text;
				}
				return is_callable( $previous ) ? call_user_func( $previous, $number, $text, $file, $line ) : false;
			}
		);
	}

	/**
	 * Ends watch_writes().
	 *
	 * @return string|null The first warning of a full disk, if any.
	 */
	public static function stop_watching() {
		restore_error_handler();
		$warning            = self::$full_warning;
		self::$full_warning = null;
		return $warning;
	}

	/**
	 * Says so when a sync step failed because the sandbox ran out of disk
	 * space or disk quota, which on WP Cloud is the only way to learn it:
	 * the quota cannot be read beforehand (see quota_hidden()). Any other
	 * error is returned as it is.
	 *
	 * The database server reports its own lack of room in the error text
	 * (a full table, error 28 from the storage engine). A file write that
	 * fails gives the system's reason only in a PHP warning, such as
	 * "fwrite(): Write of 8192 bytes failed with errno=122 Disk quota
	 * exceeded", which watch_writes() records during the step.
	 *
	 * @param \WP_Error   $error   The step's error.
	 * @param string|null $warning What stop_watching() returned.
	 * @return \WP_Error
	 */
	public static function recognise_full( $error, $warning = null ) {
		if ( ! is_wp_error( $error ) || in_array( $error->get_error_code(), array( 'disk_space', 'disk_full', 'database_full' ), true ) ) {
			return $error;
		}
		$message = $error->get_error_message();
		$system  = self::FULL_PATTERN;
		if ( preg_match( '/The table .{1,200} is full|Got error 28 |Errcode: 28\b|errno: 28\b|Disk full/i', $message ) ) {
			return new \WP_Error( 'database_full', 'The database ran out of space. ' . $message );
		}
		if ( preg_match( $system, $message ) ) {
			return new \WP_Error( 'disk_full', 'The sandbox ran out of disk space. ' . $message );
		}
		if ( preg_match( $system, (string) $warning, $reason ) ) {
			return new \WP_Error( 'disk_full', sprintf( 'The sandbox ran out of disk space (%s). %s', $reason[0], $message ) );
		}
		return $error;
	}

	/**
	 * Whether the host limits each site by a quota PHP cannot see. WP Cloud
	 * (ATOMIC_SITE_ID defined) does: disk_free_space() reports its shared
	 * volume, terabytes, not what is left of the site's quota. Free space is
	 * then unknown, so nothing is compared and nothing is held back.
	 *
	 * Filter: sandbox_sync_disk_quota_hidden (bool).
	 */
	public static function quota_hidden() {
		return (bool) apply_filters( 'sandbox_sync_disk_quota_hidden', defined( 'ATOMIC_SITE_ID' ) );
	}

	/** Whether uploads/ shares wp-content's filesystem; assumed when unknown. */
	private static function same_volume( $content_dir, $uploads_dir ) {
		$content = @stat( $content_dir );
		$uploads = is_dir( $uploads_dir ) ? @stat( $uploads_dir ) : false;
		return false === $content || false === $uploads || $content['dev'] === $uploads['dev'];
	}

	private static function free_text( $result ) {
		$text = ! empty( $result['same_volume'] )
			? self::size( $result['free_content'] )
			: sprintf( '%s in wp-content and %s in uploads', self::size( $result['free_content'] ), self::size( $result['free_uploads'] ) );
		return $text . ( ! empty( $result['simulated'] ) ? ' (simulated by SANDBOX_SYNC_TEST_FREE_SPACE)' : '' );
	}

	/** "at least N, including H kept free for working files", or "no new space". */
	private static function need_text( $result, $with_headroom = true ) {
		$need = (int) $result['need'];
		if ( 0 === $need && empty( $result['need_uploads'] ) ) {
			return 'no new space';
		}
		$text = empty( $result['same_volume'] )
			? sprintf( 'at least %s in wp-content and %s in uploads', self::size( $need ), self::size( $result['need_uploads'] ) )
			: sprintf( 'at least %s', self::size( $need ) );
		if ( $with_headroom && ! empty( $result['headroom'] ) ) {
			$text .= sprintf( ', including %s kept free for working files', self::size( $result['headroom'] ) );
		}
		return $text;
	}

	/** "about N" (per volume when two), or "no new space". */
	private static function estimate_text( $result ) {
		$need = (int) $result['need'];
		if ( 0 === $need && empty( $result['need_uploads'] ) ) {
			return 'no new space';
		}
		return empty( $result['same_volume'] )
			? sprintf( 'about %s in wp-content and %s in uploads', self::size( $need ), self::size( $result['need_uploads'] ) )
			: sprintf( 'about %s', self::size( $need ) );
	}

	private static function size( $bytes ) {
		return null === $bytes ? 'unknown' : size_format( max( 0, (int) $bytes ), 1 );
	}
}
