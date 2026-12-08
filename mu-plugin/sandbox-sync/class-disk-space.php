<?php
/**
 * Free disk space on the sandbox, compared with the selected files before a
 * sync starts.
 *
 * The files step checks free space per directory, once the job runs. On a
 * sandbox with less disk than live's uploads that check fails after the
 * database and code steps have taken their time. This comparison runs before
 * anything starts, from both the admin page and the command line.
 *
 * It compares the least the sync can need, so that it never refuses a sync
 * that would have fit:
 *  - plugins, mu-plugins and themes are staged as a complete copy of live's
 *    selection before the swap, whether the stage is cloned from the sandbox
 *    or downloaded, so their full size on live counts;
 *  - uploads are updated in place and the sandbox ends up with live's files
 *    in the selected years and months, so they count by what they grow: live's
 *    selection minus what the sandbox holds there now, never below zero;
 *  - the headroom is what the per-directory checks keep free on top: a 64 MiB
 *    margin, and room for the uploads download batches in flight.
 * The database is not compared: managed database services keep their storage
 * where PHP cannot measure it (see docs/COMPATIBILITY.md).
 *
 * Live reports the sizes through the bearer-only `sizes` action. A live
 * release without it answers "Unknown action": the size is unknown, and
 * nothing is refused.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Disk_Space {

	// The margin the per-directory checks keep free on top of what they need.
	const MARGIN = 67108864; // 64 MiB.

	// Seconds live spends counting before it answers with what it has. A count
	// cut short is still a minimum, so the comparison stays valid.
	const LIVE_BUDGET = 20;

	// Seconds the sandbox spends counting its own uploads. A count cut short
	// here would overstate what uploads grow by, so uploads are then left out.
	const LOCAL_BUDGET = 15;

	// -- Source side ----------------------------------------------------------

	/**
	 * Reads a `sizes` request body.
	 *
	 * @param mixed $body Decoded JSON: dirs, and uploads (null for all).
	 * @return array{dirs:string[],uploads:string[]|null}|\WP_Error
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
				if ( ! is_string( $entry ) || ! self::valid_selection_entry( $entry ) ) {
					return new \WP_Error( 'sizes_request', 'An invalid uploads entry was requested.' );
				}
			}
			$uploads = array_values( array_unique( $body['uploads'] ) );
		}
		return array(
			'dirs'    => array_values( array_unique( $body['dirs'] ) ),
			'uploads' => $uploads,
		);
	}

	/**
	 * What live answers to `sizes`: code per top-level entry, so the sandbox
	 * can leave out what it does not stage, and the selected uploads as one
	 * total. Everything shares one deadline.
	 *
	 * @param string[]      $dirs        Directories asked about.
	 * @param string[]|null $selection   Uploads selection, null for all.
	 * @param float         $deadline    microtime() at which counting stops.
	 * @param string        $content_dir wp-content of this site.
	 * @return array
	 */
	public static function live_sizes( $dirs, $selection, $deadline, $content_dir = WP_CONTENT_DIR ) {
		$sizes = array( 'dirs' => array() );
		foreach ( $dirs as $dir ) {
			if ( 'uploads' !== $dir ) {
				$sizes['dirs'][ $dir ] = self::measure_tops( $content_dir . '/' . $dir, $deadline );
			}
		}
		if ( in_array( 'uploads', $dirs, true ) ) {
			$sizes['uploads'] = self::measure_uploads( $content_dir . '/uploads', $selection, $deadline );
		}
		return $sizes;
	}

	/**
	 * Bytes per top-level entry of a code directory. Symlinks are skipped, as
	 * the sync skips them.
	 *
	 * @return array{tops:array<string,int>,complete:bool}
	 */
	public static function measure_tops( $base_dir, $deadline ) {
		$measured = array(
			'tops'     => array(),
			'complete' => true,
		);
		foreach ( Files::walk( $base_dir ) as $file ) {
			if ( microtime( true ) >= $deadline ) {
				$measured['complete'] = false;
				break;
			}
			$top                      = explode( '/', $file['p'], 2 )[0];
			$measured['tops'][ $top ] = ( $measured['tops'][ $top ] ?? 0 ) + (int) $file['s'];
		}
		return $measured;
	}

	/**
	 * Bytes and files of the selected uploads partitions, read from the disk.
	 * Only the selected months are walked.
	 *
	 * @param string        $base_dir  Uploads directory.
	 * @param string[]|null $selection Uploads selection, null for all.
	 * @param float         $deadline  microtime() at which counting stops.
	 * @return array{bytes:int,files:int,complete:bool}
	 */
	public static function measure_uploads( $base_dir, $selection, $deadline ) {
		$measured = array(
			'bytes'    => 0,
			'files'    => 0,
			'complete' => true,
		);
		if ( ! is_dir( $base_dir ) || is_link( $base_dir ) ) {
			return $measured;
		}
		$scopes = array();
		foreach ( (array) @scandir( $base_dir ) as $year ) {
			$year_dir = $base_dir . '/' . $year;
			if ( ! preg_match( '/^\d{4}$/', (string) $year ) || is_link( $year_dir ) || ! is_dir( $year_dir ) ) {
				continue;
			}
			foreach ( (array) @scandir( $year_dir ) as $month ) {
				$scope = $year . '/' . $month;
				if ( Uploads_State::valid_scope( $scope ) && ! is_link( $year_dir . '/' . $month ) && is_dir( $year_dir . '/' . $month ) && Uploads_State::scope_selected( $scope, $selection ) ) {
					$scopes[] = $scope;
				}
			}
		}
		if ( Uploads_State::scope_selected( 'other', $selection ) ) {
			$scopes[] = 'other';
		}
		foreach ( $scopes as $scope ) {
			foreach ( Files::walk_upload_scope( $base_dir, $scope, false ) as $file ) {
				if ( microtime( true ) >= $deadline ) {
					$measured['complete'] = false;
					return $measured;
				}
				$measured['bytes'] += (int) $file['s'];
				++$measured['files'];
			}
		}
		return $measured;
	}

	// -- Sandbox side ---------------------------------------------------------

	/**
	 * Bytes of live's code that the sync stages: the selected plugins only,
	 * and nothing the sandbox holds as a symlink, since the live copy of those
	 * is skipped.
	 *
	 * @param array         $live_dirs   Live's answer: dir => {tops, complete}.
	 * @param string[]      $code_dirs   Selected code directories.
	 * @param string[]|null $plugins     Plugin selection, null for all.
	 * @param array         $local_links dir => names the sandbox holds as symlinks.
	 * @return array{bytes:int,complete:bool}
	 */
	public static function code_bytes( $live_dirs, $code_dirs, $plugins, $local_links ) {
		$bytes    = 0;
		$complete = true;
		foreach ( $code_dirs as $dir ) {
			if ( ! isset( $live_dirs[ $dir ]['tops'] ) || ! is_array( $live_dirs[ $dir ]['tops'] ) ) {
				$complete = false;
				continue;
			}
			$complete = $complete && ! empty( $live_dirs[ $dir ]['complete'] );
			foreach ( $live_dirs[ $dir ]['tops'] as $top => $top_bytes ) {
				$top = (string) $top;
				if ( in_array( $top, (array) ( $local_links[ $dir ] ?? array() ), true ) ) {
					continue;
				}
				if ( 'plugins' === $dir && is_array( $plugins ) && ! in_array( $top, $plugins, true ) ) {
					continue;
				}
				$bytes += max( 0, (int) $top_bytes );
			}
		}
		return array(
			'bytes'    => $bytes,
			'complete' => $complete,
		);
	}

	/**
	 * The comparison. Figures in bytes: code (null when no code directory is
	 * selected), live_uploads (null when uploads are not selected),
	 * local_uploads (null when the sandbox could not count them),
	 * free_content and free_uploads (null when unknown), same_volume.
	 *
	 * The status is short when a part that could be compared does not fit,
	 * fits when every part was compared and fits, and unknown otherwise. Only
	 * short refuses a sync.
	 *
	 * @param array $figures See above.
	 * @return array{status:string,need:int,need_content:int,need_uploads:int|null,headroom:int}
	 */
	public static function compare( $figures ) {
		$with_uploads = null !== ( $figures['live_uploads'] ?? null );
		$headroom     = self::MARGIN + ( $with_uploads ? Client::parallel_downloads() * Files::BATCH_MAX_BYTES : 0 );
		$need_content = (int) ( $figures['code'] ?? 0 ) + $headroom;
		$need_uploads = 0;
		if ( $with_uploads ) {
			$need_uploads = null === ( $figures['local_uploads'] ?? null )
				? null
				: max( 0, (int) $figures['live_uploads'] - (int) $figures['local_uploads'] );
		}
		$free_content = $figures['free_content'] ?? null;
		$free_uploads = $figures['free_uploads'] ?? null;

		if ( ! empty( $figures['same_volume'] ) ) {
			$parts = array( array( $need_content + (int) $need_uploads, $free_content ) );
			if ( null === $need_uploads ) {
				$parts[] = array( null, $free_content );
			}
		} else {
			$parts = array(
				array( $need_content, $free_content ),
				array( $need_uploads, $free_uploads ),
			);
		}
		$short = false;
		$known = true;
		foreach ( $parts as $part ) {
			list( $need, $free ) = $part;
			if ( null === $need || null === $free ) {
				$known = false;
			} elseif ( (int) $free < $need ) {
				$short = true;
			}
		}
		return array(
			'status'       => $short ? 'short' : ( $known ? 'fits' : 'unknown' ),
			'need'         => $need_content + (int) $need_uploads,
			'need_content' => $need_content,
			'need_uploads' => $need_uploads,
			'headroom'     => $headroom,
		);
	}

	/**
	 * Measures and compares for a sync started with $options. Asks live once,
	 * without retrying: the answer informs and must not hold the start up.
	 *
	 * @param array  $options     Sync options, as start_job() takes them.
	 * @param string $content_dir wp-content of this sandbox.
	 * @return array Figures, compare() output, and status none when no
	 *               directory is selected. reason says why live gave no
	 *               sizes: old, malformed or error (message in error).
	 */
	public static function check( $options, $content_dir = WP_CONTENT_DIR ) {
		$options   = is_array( $options ) ? $options : array();
		$asked     = isset( $options['dirs'] ) && is_array( $options['dirs'] ) ? $options['dirs'] : Source_Endpoints::SYNCABLE_DIRS;
		$dirs      = array_values( array_intersect( Source_Endpoints::SYNCABLE_DIRS, $asked ) );
		$code_dirs = array_values( array_diff( $dirs, array( 'uploads' ) ) );
		$uploads   = in_array( 'uploads', $dirs, true );
		$result    = array(
			'status'        => 'none',
			'reason'        => '',
			'error'         => '',
			'code'          => null,
			'live_uploads'  => null,
			'local_uploads' => null,
			'complete'      => true,
			'free_content'  => null,
			'free_uploads'  => null,
			'same_volume'   => true,
			'simulated'     => self::simulated(),
			'need'          => null,
			'need_content'  => null,
			'need_uploads'  => null,
			'headroom'      => null,
		);
		if ( empty( $dirs ) ) {
			return $result;
		}

		$uploads_dir            = $content_dir . '/uploads';
		$result['free_content'] = self::free_bytes( $content_dir );
		$result['free_uploads'] = self::free_bytes( is_dir( $uploads_dir ) ? $uploads_dir : $content_dir );
		$result['same_volume']  = self::same_volume( $content_dir, $uploads_dir );
		$result['status']       = 'unknown';

		$selection = self::clean_selection( $options['uploads_scope'] ?? null );
		$answer    = Client::post_json(
			'sizes',
			array(
				'dirs'    => $dirs,
				'uploads' => $selection,
			),
			array(),
			array(
				'timeout'  => self::LIVE_BUDGET + 30,
				'attempts' => 1,
			)
		);
		if ( is_wp_error( $answer ) ) {
			$result['reason'] = 'http_400' === $answer->get_error_code() && false !== stripos( $answer->get_error_message(), 'Unknown action' ) ? 'old' : 'error';
			$result['error']  = $answer->get_error_message();
			return $result;
		}
		if ( ( ! empty( $code_dirs ) && ( ! isset( $answer['dirs'] ) || ! is_array( $answer['dirs'] ) ) )
			|| ( $uploads && ( ! isset( $answer['uploads']['bytes'] ) || ! is_numeric( $answer['uploads']['bytes'] ) ) ) ) {
			$result['reason'] = 'malformed';
			return $result;
		}

		if ( ! empty( $code_dirs ) ) {
			$plugins            = isset( $options['plugins'] ) && is_array( $options['plugins'] ) ? array_map( 'strval', $options['plugins'] ) : null;
			$code               = self::code_bytes( $answer['dirs'], $code_dirs, $plugins, self::local_links( $content_dir, $code_dirs ) );
			$result['code']     = $code['bytes'];
			$result['complete'] = $code['complete'];
		}
		if ( $uploads ) {
			$result['live_uploads']  = max( 0, (int) $answer['uploads']['bytes'] );
			$result['complete']      = $result['complete'] && ! empty( $answer['uploads']['complete'] );
			$local                   = self::measure_uploads( $uploads_dir, $selection, microtime( true ) + self::LOCAL_BUDGET );
			$result['local_uploads'] = $local['complete'] ? $local['bytes'] : null;
		}
		return array_merge( $result, self::compare( $result ) );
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
		$code  = $result['code'];
		$live  = $result['live_uploads'];
		if ( null === $code && null === $live ) {
			if ( 'old' === $result['reason'] ) {
				$why = 'live runs an older Sandbox Sync release that does not report it';
			} elseif ( 'malformed' === $result['reason'] ) {
				$why = 'live sent an answer this release cannot read';
			} else {
				$why = 'live did not answer: ' . $result['error'];
			}
			$lines[] = sprintf( 'Live selection: size unknown (%s).', $why );
		} else {
			$parts   = null !== $code && null !== $live ? sprintf( ' (code %s, uploads %s)', self::size( $code ), self::size( $live ) ) : '';
			$lines[] = $result['complete']
				? sprintf( 'Live selection: about %s%s.', self::size( (int) $code + (int) $live ), $parts )
				: sprintf( 'Live selection: at least %s%s. Live stopped counting after %d seconds.', self::size( (int) $code + (int) $live ), $parts, self::LIVE_BUDGET );
			if ( null !== $live && null === $result['local_uploads'] ) {
				$lines[] = sprintf( 'The uploads on the sandbox could not be counted in %d seconds, so uploads are not compared.', self::LOCAL_BUDGET );
			} elseif ( null !== $live && $result['local_uploads'] > 0 ) {
				$lines[] = sprintf( 'Already on the sandbox in the selected uploads: about %s.', self::size( $result['local_uploads'] ) );
			}
		}
		$lines[] = sprintf( 'Free on sandbox: %s.', self::free_text( $result ) );

		if ( null === $code && null === $live ) {
			$lines[] = 'Free space is not compared, so nothing holds the sync back.';
		} elseif ( 'short' === $result['status'] ) {
			$lines[] = sprintf( 'Needed: at least %s, including %s kept free for working files. Not enough space.', self::need_text( $result ), self::size( $result['headroom'] ) );
		} elseif ( 'fits' === $result['status'] ) {
			$lines[] = sprintf( 'Needed: at least %s, including %s kept free for working files. Enough space.', self::need_text( $result ), self::size( $result['headroom'] ) );
		} elseif ( null === $result['free_content'] || ( empty( $result['same_volume'] ) && null === $result['free_uploads'] ) ) {
			$lines[] = sprintf( 'Needed: at least %s. Free space is unknown, so it is not compared.', self::need_text( $result ) );
		} else {
			$lines[] = sprintf( 'Needed without uploads: at least %s. Enough space for that part.', self::size( $result['need_content'] ) );
		}
		$lines[] = 'The database is not counted.';
		return $lines;
	}

	/**
	 * Why a sync was not started, in one notice.
	 *
	 * @param array $result  check() result with status short.
	 * @param bool  $cli     Said on the command line, which has the override.
	 * @param bool  $dry_run Said by a dry run, which starts nothing either way.
	 */
	public static function refusal( $result, $cli, $dry_run = false ) {
		$message = sprintf(
			'%s: the selected files need at least %s free on this sandbox, and %s %s free. Free some space or select fewer files, then start again.',
			$dry_run ? 'A run with this selection would be refused' : 'Sync not started',
			self::need_text( $result ),
			self::free_text( $result ),
			empty( $result['same_volume'] ) ? 'are' : 'is'
		);
		return $message . ( $cli
			? ' To start anyway, run the command again with --skip-disk-check.'
			: ' The command line can start it anyway: wp sandbox-sync run --skip-disk-check.' );
	}

	/** The line under the Start button before anything is measured. */
	public static function page_hint( $content_dir = WP_CONTENT_DIR ) {
		$uploads_dir = $content_dir . '/uploads';
		$result      = array(
			'free_content' => self::free_bytes( $content_dir ),
			'free_uploads' => self::free_bytes( is_dir( $uploads_dir ) ? $uploads_dir : $content_dir ),
			'same_volume'  => self::same_volume( $content_dir, $uploads_dir ),
			'simulated'    => self::simulated(),
		);
		return sprintf( 'Free on sandbox: %s. The selected files are measured against it when the sync starts.', self::free_text( $result ) );
	}

	/**
	 * Free bytes at $path, or null when unknown. The constant
	 * SANDBOX_SYNC_TEST_FREE_SPACE replaces the real figure, for testing the
	 * refusal on a site with plenty of space. It is read here only: the checks
	 * that run during a sync still measure the disk.
	 */
	public static function free_bytes( $path ) {
		if ( self::simulated() ) {
			return max( 0, (int) constant( 'SANDBOX_SYNC_TEST_FREE_SPACE' ) );
		}
		$free = @disk_free_space( $path );
		return false === $free ? null : (int) $free;
	}

	private static function simulated() {
		return defined( 'SANDBOX_SYNC_TEST_FREE_SPACE' );
	}

	/** Whether uploads/ shares wp-content's filesystem; assumed when unknown. */
	private static function same_volume( $content_dir, $uploads_dir ) {
		$content = @stat( $content_dir );
		$uploads = is_dir( $uploads_dir ) ? @stat( $uploads_dir ) : false;
		return false === $content || false === $uploads || $content['dev'] === $uploads['dev'];
	}

	/** @return array dir => top-level names this sandbox holds as symlinks. */
	private static function local_links( $content_dir, $code_dirs ) {
		$links = array();
		foreach ( $code_dirs as $dir ) {
			$links[ $dir ] = array();
			foreach ( (array) @scandir( $content_dir . '/' . $dir ) as $entry ) {
				if ( '.' !== $entry && '..' !== $entry && is_link( $content_dir . '/' . $dir . '/' . $entry ) ) {
					$links[ $dir ][] = (string) $entry;
				}
			}
		}
		return $links;
	}

	/** The uploads selection as start_job() reads it: null for all. */
	private static function clean_selection( $selection ) {
		if ( ! is_array( $selection ) ) {
			return null;
		}
		$clean = array();
		foreach ( $selection as $entry ) {
			$entry = trim( (string) $entry );
			if ( self::valid_selection_entry( $entry ) ) {
				$clean[] = $entry;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	private static function valid_selection_entry( $entry ) {
		return 'other' === $entry || (bool) preg_match( '#^\d{4}(/\d{2})?$#', $entry );
	}

	private static function free_text( $result ) {
		$text = ! empty( $result['same_volume'] )
			? self::size( $result['free_content'] )
			: sprintf( '%s in wp-content and %s in uploads', self::size( $result['free_content'] ), self::size( $result['free_uploads'] ) );
		return $text . ( ! empty( $result['simulated'] ) ? ' (simulated by SANDBOX_SYNC_TEST_FREE_SPACE)' : '' );
	}

	private static function need_text( $result ) {
		return ! empty( $result['same_volume'] )
			? self::size( $result['need'] )
			: sprintf( '%s in wp-content and %s in uploads', self::size( $result['need_content'] ), self::size( $result['need_uploads'] ) );
	}

	private static function size( $bytes ) {
		return null === $bytes ? 'unknown' : size_format( max( 0, (int) $bytes ), 1 );
	}
}
