<?php
/**
 * What a reset changes at the top level of plugins/ and themes/ so that the
 * sandbox is laid out like live: which links are re-pointed, which folders
 * become links, and which links give way to live's folder.
 *
 * An ordinary sync never follows, overwrites or deletes a symlink. A reset
 * does, for one kind of link only. A managed link is a link whose text is
 * exactly "../../../wordpress/<plugins|themes>/<entry name>/<segment>", the
 * way the host links a package to one of its builds. Live supplies an entry
 * name and a segment. The link text is always written here from those two,
 * and the build it names must exist on this host.
 *
 * The class also holds the renames that carry those decisions out and take
 * them back. T is the directory, N an entry name, and NEW and OLD are two
 * side directories beside T (side_paths()):
 *
 *   rule             parked at the plan            apply            undo
 *   relink           NEW/N, link to live's build   NEW/N to T/N     OLD/N to T/N
 *                    OLD/N, link as it is now
 *   folder_to_link   NEW/N, link to live's build   T/N to OLD/N,    T/N to NEW/N,
 *                                                  NEW/N to T/N     OLD/N to T/N
 *   link_to_folder,  nothing                       T/N to OLD/N     OLD/N to T/N, when
 *   remove_backup                                                   T/N is free
 *   create_link      NEW/N, link to live's build   NEW/N to T/N     T/N to NEW/N
 *
 * Every symlink() happens at the plan, into a side directory. Applying and
 * undoing only rename, so a full disk cannot strand a rollback half way.
 *
 * Every path is a parameter: the class reads no job and no constant path.
 *
 * Shapes used throughout:
 *
 *  - entry: [ 'name' => string, 'kind' => 'link'|'dir'|'file',
 *    'text' => string, 'git' => bool ]. 'text' is the readlink() text of a
 *    link and '' otherwise. 'git' is true for a sandbox folder that holds a
 *    .git. Entries travel as lists and are never keyed by name: a name like
 *    "2024" would turn into an integer as an array key.
 *  - op: [ 'name' => string, 'rule' => string, 'for' => string,
 *    'was' => [ 'kind', 'text' ], 'to' => [ 'kind', 'text' ] ]. 'name' is the
 *    path the operation changes and 'for' the entry it belongs to: the two
 *    differ only for remove_backup, whose name is "<for>--symlink". 'was' is
 *    what the sandbox holds and 'to' what it holds after the reset, each with
 *    a kind of 'link', 'dir' or 'none'.
 *  - left: [ 'name' => string, 'reason' => string ], an entry a reset leaves
 *    to the ordinary sync and reports.
 *  - journal: [ 'state' => string, 'release' => string, 'target' => string,
 *    'new' => string, 'old' => string, 'ops' => op[], 'left' => left[] ], what
 *    a reset does to one directory. 'target' is the directory and 'new' and
 *    'old' its side directories. 'state' starts as 'planned' and belongs to
 *    the caller: no function here reads or changes it.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Reset_Layout {

	// Directories a reset lays out like live's.
	const DIRS = array( 'plugins', 'themes' );

	// Segments that name a release channel. Any other segment is a version.
	const SEGMENTS = array( 'latest', 'alpha', 'canary', 'previous' );

	// A branch build keeps the link it replaced beside it under this suffix.
	const BACKUP_SUFFIX = Plugin_Compare::BACKUP_SUFFIX;

	// Longest entry name or link text read from live, in bytes.
	const MAX_TEXT = 255;

	// Most links read from live per directory.
	const MAX_ENTRIES = 2000;

	// Most left-alone entries kept per directory once a reset is planned.
	const MAX_LEFT = 50;

	// Most entries one left-alone sentence names.
	const MAX_NAMED = 10;

	// What the name of a side directory starts with; the job id and the directory follow.
	const SIDE_PREFIX = '.sandbox-sync-links-';

	/**
	 * Rule of an operation => the kind of entry the sandbox holds before it,
	 * and the kind it holds after.
	 */
	const RULE_KINDS = array(
		'relink'         => array( 'link', 'link' ),
		'folder_to_link' => array( 'dir', 'link' ),
		'link_to_folder' => array( 'link', 'dir' ),
		'create_link'    => array( 'none', 'link' ),
		'remove_backup'  => array( 'link', 'none' ),
	);

	/**
	 * Rule of an operation => its key in counts(). A removed backup link has
	 * no count of its own: it goes with its entry.
	 */
	const COUNT_KEYS = array(
		'relink'         => 'relinked',
		'folder_to_link' => 'folders_to_links',
		'link_to_folder' => 'links_to_folders',
		'create_link'    => 'links_created',
	);

	/**
	 * Reason an entry is left alone => the sentence that reports it, in the
	 * order the sentences are given. %s is the list of names.
	 */
	const LEFT_SENTENCES = array(
		'sandbox_link_outside'  => 'Left alone, because the sandbox link, or the "--symlink" link beside the entry, does not point at the host\'s builds of it: %s.',
		'live_target_outside'   => 'Left alone, because live\'s link does not point at the host\'s builds of the entry: %s.',
		'build_missing'         => 'Left alone, because this sandbox\'s host does not hold the build live uses: %s.',
		'has_git'               => 'Left alone, because the sandbox folder is a Git checkout: %s. Remove the folder or its .git to let a reset replace it.',
		'not_a_directory'       => 'Left alone, because one site has a link where the other has a file: %s.',
		'backup_not_a_link'     => 'Left alone, because the "--symlink" entry beside it is a real folder or a file: %s.',
		'name_unsafe'           => 'Left alone, because the name holds characters a reset does not handle: %s.',
		'live_delivers_nothing' => 'Left alone, because live reports a folder but delivers no file for it: %s.',
	);

	// -- Managed links -------------------------------------------------------------

	/**
	 * Whether a reset handles an entry of this name. The name becomes part of
	 * a link text and of paths, so only plain names pass.
	 *
	 * @param mixed $name Entry name.
	 * @return bool
	 */
	public static function name_is_safe( $name ) {
		return is_string( $name )
			&& '.' !== $name
			&& '..' !== $name
			&& strlen( $name ) <= self::MAX_TEXT
			&& 1 === preg_match( '/^[A-Za-z0-9._-]+\z/', $name );
	}

	/**
	 * The segment a link text ends in, when the text is exactly the managed
	 * link of one entry. The backup link "<name>--symlink" is read with the
	 * name of the entry it backs up, not its own.
	 *
	 * @param string|false $text readlink() result.
	 * @param string       $dir  'plugins' or 'themes'.
	 * @param string       $slug Entry name the text must name.
	 * @return string|null 'latest', 'alpha', 'canary', 'previous' or a version;
	 *                     null when the text is not that entry's managed link.
	 */
	public static function segment( $text, $dir, $slug ) {
		if ( ! is_string( $text ) || ! in_array( $dir, self::DIRS, true ) || ! self::name_is_safe( $slug ) ) {
			return null;
		}
		$prefix = self::canonical_text( $dir, $slug, '' );
		if ( 0 !== strncmp( $text, $prefix, strlen( $prefix ) ) ) {
			return null;
		}
		$segment = (string) substr( $text, strlen( $prefix ) );
		if ( in_array( $segment, self::SEGMENTS, true ) || 1 === preg_match( '/^[0-9][0-9A-Za-z.+-]{0,63}\z/', $segment ) ) {
			return $segment;
		}
		return null;
	}

	/**
	 * The text of a managed link, as the sandbox writes it.
	 *
	 * @param string $dir     'plugins' or 'themes'.
	 * @param string $slug    Entry name.
	 * @param string $segment Channel or version.
	 * @return string
	 */
	public static function canonical_text( $dir, $slug, $segment ) {
		return '../../../wordpress/' . $dir . '/' . $slug . '/' . $segment;
	}

	// -- Live side -----------------------------------------------------------------

	/**
	 * Every top-level symlink of one directory with its text as written,
	 * backup links included. The names are the ones Files::top_level_listing()
	 * reports as links for the same directory.
	 *
	 * @param string $dir_path Directory to list. Never followed when it is a symlink.
	 * @return array[] Pairs of name and readlink() text, in name order.
	 * @throws \RuntimeException When the directory or one of its links cannot be read:
	 *                           an incomplete list would read as links live does not have.
	 */
	public static function link_texts( $dir_path ) {
		$pairs = array();
		if ( ! is_dir( $dir_path ) || is_link( $dir_path ) ) {
			return $pairs;
		}
		$names = @scandir( $dir_path );
		if ( false === $names ) {
			throw new \RuntimeException( 'A directory could not be listed.' );
		}
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			$path = $dir_path . '/' . $name;
			if ( '.' === $name || '..' === $name || ! is_link( $path ) ) {
				continue;
			}
			$text = @readlink( $path );
			if ( ! is_string( $text ) ) {
				throw new \RuntimeException( 'A link could not be read.' );
			}
			$pairs[] = array( (string) $name, $text );
		}
		return $pairs;
	}

	/**
	 * What live adds to its answer to the `plugins` action for a reset: its
	 * release and the links of both directories.
	 *
	 * @param string $content_dir wp-content directory; plugins/ and themes/ are read below it.
	 * @return array [ 'release' => string, 'plugins' => link_texts(), 'themes' => link_texts() ]
	 * @throws \RuntimeException See link_texts().
	 */
	public static function live_payload( $content_dir ) {
		$payload = array( 'release' => SANDBOX_SYNC_VERSION );
		foreach ( self::DIRS as $dir ) {
			$payload[ $dir ] = self::link_texts( $content_dir . '/' . $dir );
		}
		return $payload;
	}

	// -- Sandbox side --------------------------------------------------------------

	/**
	 * Live's entries of both directories, read from its answer to the
	 * `plugins` action. Links come from 'reset_layout', folders and files
	 * from 'tops'. The answer is used whole or not at all: both sites must
	 * run the same release, every name and text must be a string of at most
	 * MAX_TEXT bytes, and the links must be exactly the ones 'tops' names.
	 *
	 * @param mixed $response Decoded answer, or the error the request returned.
	 * @return array|\WP_Error [ 'plugins' => entries, 'themes' => entries ], each in name order.
	 *                         Errors: reset_needs_newer_live, reset_release_differs,
	 *                         reset_layout_invalid, or the request's own error.
	 */
	public static function read_live( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_array( $response ) ) {
			return self::invalid( 'the answer could not be read' );
		}
		// An earlier release does not send the key. A live site on this
		// release leaves it out as well when it cannot list plugins/ or
		// themes/ or read one of their links (Source_Endpoints::reset_layout()),
		// so the message blames neither.
		if ( ! array_key_exists( 'reset_layout', $response ) ) {
			return new \WP_Error( 'reset_needs_newer_live', 'The live site did not report where its plugin and theme links point, so a reset cannot run.' );
		}
		$layout = $response['reset_layout'];
		if ( ! is_array( $layout ) ) {
			return self::invalid( 'it is not a list of links' );
		}
		$release = isset( $layout['release'] ) ? $layout['release'] : null;
		if ( SANDBOX_SYNC_VERSION !== $release ) {
			return new \WP_Error(
				'reset_release_differs',
				sprintf(
					'A reset needs the same Sandbox Sync release on both sites (live: %s, sandbox: %s).',
					is_string( $release ) && 1 === preg_match( '/^[0-9A-Za-z.+-]{1,32}\z/', $release ) ? $release : 'unknown',
					SANDBOX_SYNC_VERSION
				)
			);
		}

		$read = array();
		foreach ( self::DIRS as $dir ) {
			$entries = self::live_entries(
				isset( $layout[ $dir ] ) ? $layout[ $dir ] : null,
				isset( $response['tops'] ) && is_array( $response['tops'] ) && isset( $response['tops'][ $dir ] ) ? $response['tops'][ $dir ] : null
			);
			if ( null === $entries ) {
				return self::invalid( sprintf( 'the entries of %s/ are malformed, too many, or not the links live lists there', $dir ) );
			}
			$read[ $dir ] = $entries;
		}
		return $read;
	}

	/**
	 * The sandbox's entries of one directory, read from disk. An entry that
	 * is neither a link nor a folder is a file, whatever kind of file it is:
	 * a reset creates no link under a name something holds.
	 *
	 * @param string $dir_path Directory to list. Never followed when it is a symlink.
	 * @return array[] Entries, in name order.
	 */
	public static function local_entries( $dir_path ) {
		$entries = array();
		if ( ! is_dir( $dir_path ) || is_link( $dir_path ) ) {
			return $entries;
		}
		$names = scandir( $dir_path );
		if ( false === $names ) {
			return $entries;
		}
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir_path . '/' . $name;
			if ( is_link( $path ) ) {
				// A link that cannot be read has no text, so it is no managed link.
				$entries[] = self::entry( (string) $name, 'link', (string) readlink( $path ) );
			} elseif ( is_dir( $path ) ) {
				// In a linked worktree or a submodule .git is a file.
				$entries[] = self::entry( (string) $name, 'dir', '', is_link( $path . '/.git' ) || file_exists( $path . '/.git' ) );
			} elseif ( file_exists( $path ) ) {
				// A regular file, and anything else that holds the name: a FIFO, a socket.
				$entries[] = self::entry( (string) $name, 'file' );
			}
		}
		return $entries;
	}

	// -- Decisions -----------------------------------------------------------------

	/**
	 * Decides every top-level entry of one directory.
	 *
	 *  - Live and the sandbox both hold a managed link: the sandbox link is
	 *    re-pointed when its segment differs (relink).
	 *  - Live holds a managed link, the sandbox a real folder: the folder is
	 *    replaced by the link, and a managed backup link beside it is removed
	 *    (folder_to_link, remove_backup).
	 *  - Live holds a managed link, the sandbox nothing: the link is created
	 *    (create_link).
	 *  - Live holds a real folder, the sandbox a managed link: the link gives
	 *    way to live's folder, which the sync then delivers. A managed backup
	 *    link beside it is removed when live has none (link_to_folder,
	 *    remove_backup).
	 *
	 * Every other pair gets no operation. A "<name>--symlink" link is the
	 * backup of <name> and never an entry of its own; no backup link is
	 * created or re-pointed.
	 *
	 * An entry one of these rules would change is left alone, and listed with
	 * the reason, when the name is not a plain one (name_unsafe), one side
	 * holds a file where the other holds a link (not_a_directory), a
	 * "<name>--symlink" on either site is not a link (backup_not_a_link), the
	 * sandbox link or a backup link to remove is not a managed link
	 * (sandbox_link_outside), live's link is not a managed link
	 * (live_target_outside), the build is not on this host (build_missing),
	 * or the sandbox folder holds a .git (has_git). The first reason in that
	 * order is the one given. Entries on which the two sites agree, and
	 * protected names, are neither changed nor listed.
	 *
	 * @param string   $dir          'plugins' or 'themes'.
	 * @param array[]  $live         Live's entries, from read_live().
	 * @param array[]  $local        The sandbox's entries, from local_entries().
	 * @param string[] $protected    Names with their own unconditional protection.
	 * @param callable $build_exists Given the text of a managed link, whether the build it
	 *                               names is a directory on this host.
	 * @return array [ 'ops' => op[], 'left' => left[] ], both in name order, a remove_backup
	 *               right after the operation of its entry. A name left as name_unsafe is
	 *               given with every byte outside printable ASCII, and each of < > & " and ',
	 *               replaced by "?". It is plain text all the same: a page escapes it.
	 */
	public static function decide_dir( $dir, array $live, array $local, array $protected, callable $build_exists ) {
		$decided = array(
			'ops'  => array(),
			'left' => array(),
		);
		if ( ! in_array( $dir, self::DIRS, true ) ) {
			return $decided;
		}

		$live_by  = self::by_name( $live );
		$local_by = self::by_name( $local );
		$names    = array();
		foreach ( array( $live_by, $local_by ) as $side ) {
			foreach ( $side as $entry ) {
				if ( ! self::is_backup_link( $entry ) ) {
					$names[] = $entry['name'];
				}
			}
		}
		$names = array_values( array_unique( $names ) );
		sort( $names, SORT_STRING );

		foreach ( $names as $name ) {
			if ( in_array( $name, $protected, true ) ) {
				continue;
			}
			$decision = self::decide(
				$dir,
				$name,
				self::own_entry( $live_by, $name ),
				self::own_entry( $local_by, $name ),
				self::any_entry( $live_by, $name . self::BACKUP_SUFFIX ),
				self::any_entry( $local_by, $name . self::BACKUP_SUFFIX ),
				$build_exists
			);
			if ( is_string( $decision ) ) {
				$decided['left'][] = array(
					'name'   => 'name_unsafe' === $decision ? self::printable( $name ) : $name,
					'reason' => $decision,
				);
			} else {
				$decided['ops'] = array_merge( $decided['ops'], $decision );
			}
		}
		return $decided;
	}

	/**
	 * One hash for the operations of a directory, whatever their order. The
	 * check before a reset, its start and its plan each decide on their own,
	 * and compare this to tell whether they decided the same.
	 *
	 * @param array[] $ops Operations.
	 * @return string SHA-256, hexadecimal.
	 */
	public static function fingerprint( array $ops ) {
		$lines = array();
		foreach ( $ops as $op ) {
			$line = '';
			foreach ( array( $op['name'], $op['rule'], $op['was']['kind'], $op['was']['text'], $op['to']['kind'], $op['to']['text'] ) as $field ) {
				$field = (string) $field;
				// Length first, so no text can pass for two fields.
				$line .= strlen( $field ) . ':' . $field . ';';
			}
			$lines[] = $line;
		}
		sort( $lines, SORT_STRING );
		return hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * Takes the entries with an operation out of the hands of the ordinary
	 * sync, in the plan Sync_Runner::set_aside_plan() made:
	 *
	 *  - no name with an operation is staged, so the entry is neither cloned
	 *    nor counted among the links the sync must not cross;
	 *  - a folder that becomes a link is no candidate to keep and is not set
	 *    aside, and stays among the entries that existed at the plan;
	 *  - a link that gives way to live's folder leaves the sandbox link
	 *    names, so the folder live delivers is recorded as synced.
	 *
	 * @param array   $plan Result of Sync_Runner::set_aside_plan().
	 * @param array[] $ops  Operations of the same directory.
	 * @return array The plan; equal to $plan when there is no operation.
	 */
	public static function edit_plan( array $plan, array $ops ) {
		$every   = array();
		$folders = array();
		$links   = array();
		foreach ( $ops as $op ) {
			$every[] = $op['name'];
			if ( 'folder_to_link' === $op['rule'] ) {
				$folders[] = $op['name'];
			} elseif ( 'link_to_folder' === $op['rule'] ) {
				$links[] = $op['name'];
			}
		}
		foreach (
			array(
				'staged_tops' => $every,
				'candidates'  => $folders,
				'set_aside'   => $folders,
				'local_links' => $links,
			) as $key => $names
		) {
			if ( ! empty( $names ) && isset( $plan[ $key ] ) && is_array( $plan[ $key ] ) ) {
				$plan[ $key ] = array_values( array_diff( $plan[ $key ], $names ) );
			}
		}
		return $plan;
	}

	/**
	 * Checks the operations against what live's file manifest delivers, once
	 * that manifest is in.
	 *
	 * A name live reported as a link, or one a removed backup link would
	 * free, must deliver no file: the layout changed since it was read, and
	 * 'error' names the entry. A folder live reported must deliver some:
	 * otherwise the sandbox link stays, with its backup link, and the entry
	 * is left alone as live_delivers_nothing.
	 *
	 * @param array[]  $ops         Operations of one directory.
	 * @param string[] $remote_tops Top-level names in live's file manifest.
	 * @return array [ 'ops' => op[] still to run, 'left' => left[] added here,
	 *               'error' => string|null ]. With an error, 'ops' is $ops and 'left' is empty.
	 */
	public static function settle( array $ops, array $remote_tops ) {
		$undelivered = array();
		foreach ( $ops as $op ) {
			$delivered = in_array( $op['name'], $remote_tops, true );
			if ( 'link_to_folder' !== $op['rule'] && $delivered ) {
				return array(
					'ops'   => $ops,
					'left'  => array(),
					'error' => $op['name'],
				);
			}
			if ( 'link_to_folder' === $op['rule'] && ! $delivered ) {
				$undelivered[] = $op['name'];
			}
		}

		$settled = array(
			'ops'   => array(),
			'left'  => array(),
			'error' => null,
		);
		foreach ( $ops as $op ) {
			if ( ! in_array( $op['for'], $undelivered, true ) ) {
				$settled['ops'][] = $op;
			} elseif ( 'link_to_folder' === $op['rule'] ) {
				$settled['left'][] = array(
					'name'   => $op['name'],
					'reason' => 'live_delivers_nothing',
				);
			}
		}
		return $settled;
	}

	// -- Parked entries, applying and undoing --------------------------------------

	/**
	 * The two side directories of one directory: 'new' holds the links a
	 * reset is about to put in place, 'old' what it moved out. Both sit
	 * beside the directory, at the depth of its entries, so that a relative
	 * link parked in either resolves to the same build as from the directory.
	 *
	 * @param string $content_dir wp-content directory.
	 * @param string $job_id      Job id. Only its letters and digits are used.
	 * @param string $dir         'plugins' or 'themes'.
	 * @return array [ 'new' => string, 'old' => string ]
	 */
	public static function side_paths( $content_dir, $job_id, $dir ) {
		$job_id = (string) preg_replace( '/[^a-z0-9]/i', '', (string) $job_id );
		$base   = $content_dir . '/' . self::SIDE_PREFIX . ( '' === $job_id ? 'unknown' : $job_id ) . '-' . $dir;
		return array(
			'new' => $base . '-new',
			'old' => $base . '-old',
		);
	}

	/**
	 * The journal of one directory, before anything is parked or moved.
	 * Nothing is written to disk.
	 *
	 * @param string  $target Directory the operations change.
	 * @param array   $sides  side_paths() result for that directory.
	 * @param array[] $ops    Operations still to run, from settle().
	 * @param array[] $left   Left-alone entries; the first MAX_LEFT are kept.
	 * @return array Journal in state 'planned', written by this release.
	 */
	public static function new_journal( $target, array $sides, array $ops, array $left ) {
		return array(
			'state'   => 'planned',
			'release' => SANDBOX_SYNC_VERSION,
			'target'  => $target,
			'new'     => isset( $sides['new'] ) ? $sides['new'] : '',
			'old'     => isset( $sides['old'] ) ? $sides['old'] : '',
			'ops'     => array_values( $ops ),
			'left'    => array_slice( array_values( $left ), 0, self::MAX_LEFT ),
		);
	}

	/**
	 * Creates both side directories and parks, in them, every link the
	 * operations need: the link to live's build for an entry that becomes or
	 * changes a link, and a spare of the present link for one that is
	 * re-pointed. Side directories that exist are emptied first, so a plan
	 * that runs again starts over.
	 *
	 * Nothing is emptied while a side directory holds a folder, or while an
	 * operation reads as applied: those are entries a reset moved out of the
	 * directory, and the only copy of them.
	 *
	 * @param array $journal Journal.
	 * @return true|\WP_Error reset_stage_refused when a side directory cannot be started over,
	 *                        emptied, created or filled; or the error of a journal that is
	 *                        not acted on (see apply()).
	 */
	public static function stage_links( array $journal ) {
		$read = self::open( $journal );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$sides = array( $read['new'], $read['old'] );

		// Both side directories are looked at before either is emptied.
		$started = false;
		foreach ( $sides as $side ) {
			if ( is_link( $side ) || ( file_exists( $side ) && ! is_dir( $side ) ) ) {
				return self::stage_refused( sprintf( '%s is in the way and is not a directory', $side ) );
			}
			if ( ! is_dir( $side ) ) {
				continue;
			}
			$started = true;
			$names   = @scandir( $side );
			if ( false === $names ) {
				return self::stage_refused( sprintf( '%s cannot be listed', $side ) );
			}
			foreach ( $names as $name ) {
				$path = $side . '/' . $name;
				if ( '.' !== $name && '..' !== $name && ! is_link( $path ) && is_dir( $path ) ) {
					return self::stage_refused( sprintf( '%s holds the folder %s, which was not put back in %s/', $side, self::printable( (string) $name ), $read['dir'] ) );
				}
			}
		}
		if ( $started ) {
			foreach ( $read['ops'] as $op ) {
				if ( in_array( self::state_of( $read, $op ), array( 'mid', 'to' ), true ) ) {
					return self::stage_refused( sprintf( '%s/%s is already changed, and what was moved out of it is still parked', $read['dir'], $op['name'] ) );
				}
			}
		}

		foreach ( $sides as $side ) {
			if ( ! is_dir( $side ) ) {
				if ( ! @mkdir( $side, 0755 ) ) {
					return self::stage_refused( sprintf( '%s cannot be created', $side ) );
				}
				continue;
			}
			$names = @scandir( $side );
			foreach ( false === $names ? array() : $names as $name ) {
				if ( '.' !== $name && '..' !== $name && ! @unlink( $side . '/' . $name ) ) {
					return self::stage_refused( sprintf( '%s cannot be emptied', $side ) );
				}
			}
		}

		foreach ( $read['ops'] as $op ) {
			foreach ( self::parked_links( $read, $op ) as $path => $text ) {
				if ( ! @symlink( $text, $path ) ) {
					return self::stage_refused( sprintf( 'the link %s cannot be made', $path ) );
				}
			}
		}
		clearstatcache( true );
		return true;
	}

	/**
	 * Where one operation stands, read from the directory and both side
	 * directories. Whether this reset applied an operation is told from the
	 * side directories and never from the directory alone: someone else may
	 * have given an entry the very link a reset was going to.
	 *
	 *  - 'was': the directory holds what the reset found, and nothing of the
	 *    entry was moved out. Whether the links parked for it are in place is
	 *    a separate question, which check() and apply() ask.
	 *  - 'mid', for folder_to_link only: the folder is parked, its link is
	 *    still parked too, and the name is free in the directory. A worker
	 *    stopped between the two renames leaves this, applying or undoing.
	 *  - 'to': the operation is applied, and what undoing it needs is parked.
	 *    A link that gave way to live's folder is applied once it is parked,
	 *    whatever the directory holds under its name by then.
	 *  - 'unknown': anything else, and any operation or journal that is
	 *    malformed. Nothing is moved for such an entry.
	 *
	 * @param array $journal Journal.
	 * @param array $op      One of its operations.
	 * @return string 'was', 'mid', 'to' or 'unknown'.
	 */
	public static function op_state( array $journal, array $op ) {
		$paths = self::paths( $journal );
		if ( null === $paths || ! self::valid_op( $op, $paths['dir'] ) ) {
			return 'unknown';
		}
		return self::state_of( $paths, $op );
	}

	/**
	 * Whether the operations of a journal can be applied, or already are:
	 * every entry is as the reset found it with its links parked, half way,
	 * or applied, every side directory an entry is still to move through is
	 * a directory of its own, no folder still to be replaced by a link holds
	 * a .git, and every build a link is still to point at exists. Run before
	 * the renames, and again by a step that is replayed. It moves nothing.
	 *
	 * @param array    $journal      Journal.
	 * @param callable $build_exists Given the text of a managed link, whether the build it
	 *                               names is a directory on this host.
	 * @return true|\WP_Error reset_layout_changed, naming the first entry that is not as
	 *                        planned; or the error of a journal that is not acted on (see apply()).
	 */
	public static function check( array $journal, callable $build_exists ) {
		$read = self::open( $journal );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		foreach ( $read['ops'] as $op ) {
			$state   = self::state_of( $read, $op );
			$blocked = self::blocked( $read, $op, $state );
			if ( null !== $blocked ) {
				return $blocked;
			}
			if ( 'to' !== $state && 'link' === $op['to']['kind'] && ! call_user_func( $build_exists, $op['to']['text'] ) ) {
				return self::changed( $read['dir'], $op['name'], 'The build %s would link to is no longer on this host.' );
			}
		}
		return true;
	}

	/**
	 * Applies the operations of a journal, in order, each from the state it
	 * is in: an applied one is skipped and a half-way one finished, so a step
	 * that is replayed continues. Only rename() is called.
	 *
	 * No entry is moved unless every entry can be: all states are read first.
	 * Applying then stops at the first rename the filesystem refuses, and
	 * undo() takes back what was done until then.
	 *
	 * @param array $journal Journal.
	 * @return true|\WP_Error reset_layout_changed when an entry, a parked link or a side
	 *                        directory still to move through is not as planned, or when
	 *                        a folder still to be replaced by a link holds a .git;
	 *                        reset_link_rename when a rename is refused. A journal
	 *                        is not acted on, and nothing is moved, when another release
	 *                        wrote it (reset_release_differs), when it is malformed or its
	 *                        side directories are not the ones beside its directory
	 *                        (reset_journal_invalid), or when its directory is not a real
	 *                        directory (reset_layout_changed).
	 */
	public static function apply( array $journal ) {
		$read = self::open( $journal );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		foreach ( $read['ops'] as $op ) {
			$blocked = self::blocked( $read, $op, self::state_of( $read, $op ) );
			if ( null !== $blocked ) {
				return $blocked;
			}
		}

		foreach ( $read['ops'] as $op ) {
			// Read again: the entry is moved from the state it is in now.
			$state   = self::state_of( $read, $op );
			$blocked = self::blocked( $read, $op, $state );
			if ( null !== $blocked ) {
				return $blocked;
			}
			foreach ( self::apply_moves( $read, $op, $state ) as $move ) {
				if ( ! @rename( $move[0], $move[1] ) ) {
					clearstatcache( true );
					return new \WP_Error( 'reset_link_rename', sprintf( 'Cannot move %s to %s.', $move[0], $move[1] ) );
				}
			}
		}
		clearstatcache( true );
		return true;
	}

	/**
	 * Takes back the operations of a journal, last one first, each from the
	 * state it is in: an applied or half-way one is restored, and one the
	 * directory already holds as the reset found it is left alone, so a
	 * rollback that runs again continues. Only rename() is called, and no
	 * side directory is ever created.
	 *
	 * An entry in no known state is not touched, and nothing leaves the
	 * directory unless what replaces it is parked. A link that gave way to
	 * live's folder returns only to a free name. Such entries, and those a
	 * refused rename left behind, are reported: what the reset parked for
	 * them is still in the side directories.
	 *
	 * @param array $journal Journal.
	 * @return array [ 'restored' => int, operations taken back by this call,
	 *               'incomplete' => string[], names of the operations that are not, in the
	 *               order of the journal ]. A journal that is not acted on (see apply())
	 *               reports every operation, "?" standing for one whose name cannot be read.
	 */
	public static function undo( array $journal ) {
		$result = array(
			'restored'   => 0,
			'incomplete' => array(),
		);
		$read   = self::same_release( $journal ) ? self::read_journal( $journal ) : null;
		if ( null === $read ) {
			$ops = isset( $journal['ops'] ) && is_array( $journal['ops'] ) ? $journal['ops'] : array( null );
			foreach ( $ops as $op ) {
				$result['incomplete'][] = is_array( $op ) && isset( $op['name'] ) && is_string( $op['name'] ) ? self::printable( $op['name'] ) : '?';
			}
			return $result;
		}

		$failed = array();
		foreach ( array_reverse( $read['ops'], true ) as $index => $op ) {
			$state = self::state_of( $read, $op );
			if ( 'was' === $state ) {
				continue;
			}
			$moves = self::undo_moves( $read, $op, $state );
			if ( null === $moves ) {
				$failed[ $index ] = true;
				continue;
			}
			foreach ( $moves as $move ) {
				if ( ! @rename( $move[0], $move[1] ) ) {
					$failed[ $index ] = true;
					continue 2;
				}
			}
			++$result['restored'];
		}
		foreach ( $read['ops'] as $index => $op ) {
			if ( isset( $failed[ $index ] ) ) {
				$result['incomplete'][] = $op['name'];
			}
		}
		clearstatcache( true );
		return $result;
	}

	/**
	 * Whether a reset holds an entry of a journal's directory moved, read
	 * from the directory and both side directories as undo() reads them, and
	 * not from the state the journal is stored with. A stored job can be
	 * older than the renames: a database rollback brings back the job as it
	 * was stored before the swap. It moves nothing.
	 *
	 * An entry is moved when its operation reads as applied or half way. So
	 * is one in no known state that left something in OLD: the folder or the
	 * link that was in the directory, or the spare of a re-pointed link whose
	 * new link is used up. An entry someone changed before the reset touched
	 * it left nothing there, and is not moved.
	 *
	 * @param array $journal Journal.
	 * @return bool For a journal that is not acted on (see apply()), whether a side directory
	 *              holds a folder: a reset parks links only, so a folder there left the
	 *              directory. False when the side directories are not the ones beside the
	 *              journal's directory: nothing is read, or deleted, for such a journal.
	 */
	public static function moved( array $journal ) {
		$paths = self::paths( $journal );
		if ( null === $paths ) {
			return false;
		}
		clearstatcache( true );
		$read = self::same_release( $journal ) ? self::read_journal( $journal ) : null;
		if ( null === $read ) {
			foreach ( array( $paths['new'], $paths['old'] ) as $side ) {
				$names = is_dir( $side ) && ! is_link( $side ) ? @scandir( $side ) : array();
				foreach ( false === $names ? array() : $names as $name ) {
					$path = $side . '/' . $name;
					if ( '.' !== $name && '..' !== $name && ! is_link( $path ) && is_dir( $path ) ) {
						return true;
					}
				}
			}
			return false;
		}

		foreach ( $read['ops'] as $op ) {
			$state = self::state_of( $read, $op );
			if ( 'mid' === $state || 'to' === $state ) {
				return true;
			}
			if ( 'unknown' !== $state ) {
				continue;
			}
			$old = self::at( $read['old'] . '/' . $op['name'] );
			$new = self::at( $read['new'] . '/' . $op['name'] );
			// The spare of a link still to re-point is the plan's: its new link is parked too.
			if ( 'none' !== $old['kind'] && ( 'relink' !== $op['rule'] || 'none' === $new['kind'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deletes both side directories with everything parked in them. After a
	 * reset that went through, this is where the folders and links it
	 * replaced stop existing. A link inside a parked folder is removed as a
	 * link: nothing is deleted through it.
	 *
	 * Only the side directories beside the journal's directory are deleted,
	 * whichever release wrote the journal.
	 *
	 * @param array $journal Journal.
	 * @return bool Whether neither side directory is left.
	 */
	public static function discard_sides( array $journal ) {
		$paths = self::paths( $journal );
		if ( null === $paths ) {
			return false;
		}
		clearstatcache( true );
		$gone = true;
		foreach ( array( $paths['new'], $paths['old'] ) as $side ) {
			if ( ! self::delete_tree( $side ) ) {
				$gone = false;
			}
		}
		clearstatcache( true );
		return $gone;
	}

	// -- Summaries -----------------------------------------------------------------

	/**
	 * How many entries each rule changes, and how many are left alone.
	 *
	 * @param array[] $ops  Operations, of one directory or of both.
	 * @param array[] $left Left-alone entries, likewise.
	 * @return array [ 'relinked', 'folders_to_links', 'links_to_folders', 'links_created', 'left' => int ]
	 */
	public static function counts( array $ops, array $left ) {
		$counts = array_fill_keys( array_values( self::COUNT_KEYS ), 0 );
		foreach ( $ops as $op ) {
			if ( isset( $op['rule'] ) && is_string( $op['rule'] ) && isset( self::COUNT_KEYS[ $op['rule'] ] ) ) {
				++$counts[ self::COUNT_KEYS[ $op['rule'] ] ];
			}
		}
		$counts['left'] = count( $left );
		return $counts;
	}

	/**
	 * The counts as one phrase, shared by the page, the command line, the job
	 * log and the history. A count of zero is left out.
	 *
	 * The counts are of links, and of folders that become links or the other
	 * way round. With none of them the phrase speaks of links only: the sync
	 * a reset runs still replaces every plugin and theme folder that differs
	 * from live's.
	 *
	 * @param array $counts  counts() result (missing keys read as zero).
	 * @param bool  $planned Whether the reset failed or was cancelled and its layout is back: none of
	 *                       the entries counted is changed, and the phrase opens with "Reset planned:".
	 * @return string "Reset: 12 re-pointed, 2 folders to links, 1 link to folder, 1 link created, 3 left alone".
	 */
	public static function describe( array $counts, $planned = false ) {
		$wording = array(
			'relinked'         => array( '%d re-pointed', '%d re-pointed' ),
			'folders_to_links' => array( '%d folder to link', '%d folders to links' ),
			'links_to_folders' => array( '%d link to folder', '%d links to folders' ),
			'links_created'    => array( '%d link created', '%d links created' ),
			'left'             => array( '%d left alone', '%d left alone' ),
		);
		$parts   = array();
		foreach ( $wording as $key => $forms ) {
			$count = isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
			if ( $count > 0 ) {
				$parts[] = sprintf( 1 === $count ? $forms[0] : $forms[1], $count );
			}
		}
		if ( empty( $parts ) ) {
			return 'Reset: no plugin or theme link to change';
		}
		return ( $planned ? 'Reset planned: ' : 'Reset: ' ) . implode( ', ', $parts );
	}

	/**
	 * The entries a reset left alone, one sentence per reason and not one per
	 * entry: a sandbox whose host holds none of live's builds leaves every
	 * entry alone for the same reason.
	 *
	 * @param array[] $left Left-alone entries.
	 * @return string[] Sentences in a fixed order of reasons. Each names at most MAX_NAMED
	 *                  entries and counts the rest. They are plain text, with quotes and
	 *                  apostrophes of their own: a page escapes them.
	 */
	public static function left_sentences( array $left ) {
		$by_reason = array();
		foreach ( $left as $entry ) {
			if ( is_array( $entry ) && isset( $entry['name'], $entry['reason'] ) && is_string( $entry['name'] ) && is_string( $entry['reason'] ) ) {
				$by_reason[ $entry['reason'] ][] = self::printable( $entry['name'] );
			}
		}

		$sentences = array();
		foreach ( self::LEFT_SENTENCES as $reason => $sentence ) {
			if ( isset( $by_reason[ $reason ] ) ) {
				$sentences[] = sprintf( $sentence, self::name_list( $by_reason[ $reason ] ) );
				unset( $by_reason[ $reason ] );
			}
		}
		// A reason this release does not know, read from a record another one wrote.
		ksort( $by_reason, SORT_STRING );
		foreach ( $by_reason as $names ) {
			$sentences[] = sprintf( 'Left alone: %s.', self::name_list( $names ) );
		}
		return $sentences;
	}

	// -- Internals -----------------------------------------------------------------

	/**
	 * Decides one entry.
	 *
	 * @param string   $dir          'plugins' or 'themes'.
	 * @param string   $name         Entry name.
	 * @param array    $live         Live's entry of that name; kind 'none' when it has none.
	 * @param array    $local        The sandbox's entry, likewise.
	 * @param array    $live_backup  Whatever live holds as "<name>--symlink".
	 * @param array    $local_backup Whatever the sandbox holds as "<name>--symlink".
	 * @param callable $build_exists See decide_dir().
	 * @return array[]|string Operations, none when the entry needs no change; or the reason
	 *                        the entry is left alone.
	 */
	private static function decide( $dir, $name, array $live, array $local, array $live_backup, array $local_backup, callable $build_exists ) {
		$rule = '';
		// A link on one side and a file on the other: no rule covers the pair.
		$mismatch = ( 'link' === $live['kind'] && 'file' === $local['kind'] ) || ( 'file' === $live['kind'] && 'link' === $local['kind'] );
		if ( 'link' === $live['kind'] && 'link' === $local['kind'] ) {
			if ( $live['text'] === $local['text'] ) {
				return array();
			}
			$rule = 'relink';
		} elseif ( 'link' === $live['kind'] && 'dir' === $local['kind'] ) {
			$rule = 'folder_to_link';
		} elseif ( 'link' === $live['kind'] && 'none' === $local['kind'] ) {
			$rule = 'create_link';
		} elseif ( 'dir' === $live['kind'] && 'link' === $local['kind'] ) {
			$rule = 'link_to_folder';
		} elseif ( ! $mismatch ) {
			return array();
		}

		if ( ! self::name_is_safe( $name ) ) {
			return 'name_unsafe';
		}
		if ( '' === $rule ) {
			return 'not_a_directory';
		}
		if ( in_array( $live_backup['kind'], array( 'dir', 'file' ), true ) || in_array( $local_backup['kind'], array( 'dir', 'file' ), true ) ) {
			return 'backup_not_a_link';
		}
		// A backup link beside a folder that becomes a link would list the
		// package twice. Beside live's folder it would read as a branch build,
		// unless live has one too.
		$removes_backup = 'link' === $local_backup['kind']
			&& ( 'folder_to_link' === $rule || ( 'link_to_folder' === $rule && 'link' !== $live_backup['kind'] ) );
		if ( 'link' === $local['kind'] && null === self::segment( $local['text'], $dir, $name ) ) {
			return 'sandbox_link_outside';
		}
		if ( $removes_backup && null === self::segment( $local_backup['text'], $dir, $name ) ) {
			return 'sandbox_link_outside';
		}

		$to = array(
			'kind' => 'dir',
			'text' => '',
		);
		if ( 'link' === $live['kind'] ) {
			$segment = self::segment( $live['text'], $dir, $name );
			if ( null === $segment ) {
				return 'live_target_outside';
			}
			// Live's text is never written: the sandbox writes its own from the name and the segment.
			$to = array(
				'kind' => 'link',
				'text' => self::canonical_text( $dir, $name, $segment ),
			);
			if ( ! call_user_func( $build_exists, $to['text'] ) ) {
				return 'build_missing';
			}
		}
		if ( 'folder_to_link' === $rule && ! empty( $local['git'] ) ) {
			return 'has_git';
		}

		$ops = array(
			array(
				'name' => $name,
				'rule' => $rule,
				'for'  => $name,
				'was'  => array(
					'kind' => $local['kind'],
					'text' => $local['text'],
				),
				'to'   => $to,
			),
		);
		if ( $removes_backup ) {
			$ops[] = array(
				'name' => $name . self::BACKUP_SUFFIX,
				'rule' => 'remove_backup',
				'for'  => $name,
				'was'  => array(
					'kind' => 'link',
					'text' => $local_backup['text'],
				),
				'to'   => array(
					'kind' => 'none',
					'text' => '',
				),
			);
		}
		return $ops;
	}

	/**
	 * Live's entries of one directory, or null when its answer cannot be used.
	 *
	 * @param mixed $pairs The directory's list in 'reset_layout': pairs of name and link text.
	 * @param mixed $tops  The directory's layout in 'tops': 'dirs', 'files' and 'links'.
	 * @return array[]|null Entries, in name order.
	 */
	private static function live_entries( $pairs, $tops ) {
		if ( ! self::is_list( $pairs ) || count( $pairs ) > self::MAX_ENTRIES || ! is_array( $tops ) ) {
			return null;
		}

		$texts = array();
		foreach ( $pairs as $pair ) {
			if ( ! self::is_list( $pair ) || 2 !== count( $pair ) || ! self::is_reported_name( $pair[0] ) || ! is_string( $pair[1] ) || strlen( $pair[1] ) > self::MAX_TEXT ) {
				return null;
			}
			if ( array_key_exists( $pair[0], $texts ) ) {
				return null;
			}
			$texts[ $pair[0] ] = $pair[1];
		}

		$entries = array();
		$seen    = array();
		foreach (
			array(
				'dirs'  => 'dir',
				'files' => 'file',
				'links' => 'link',
			) as $key => $kind
		) {
			if ( ! isset( $tops[ $key ] ) || ! self::is_list( $tops[ $key ] ) ) {
				return null;
			}
			foreach ( $tops[ $key ] as $name ) {
				// One name, one kind; and a link must come with its text.
				if ( ! self::is_reported_name( $name ) || isset( $seen[ $name ] ) || ( 'link' === $kind && ! array_key_exists( $name, $texts ) ) ) {
					return null;
				}
				$seen[ $name ] = true;
				$entries[]     = self::entry( $name, $kind, 'link' === $kind ? $texts[ $name ] : '' );
			}
		}
		// Every text has its link: the two lists hold the same names.
		if ( count( $tops['links'] ) !== count( $texts ) ) {
			return null;
		}

		usort(
			$entries,
			function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		return $entries;
	}

	/**
	 * One entry in the shape every function here reads.
	 *
	 * @param string $name Entry name.
	 * @param string $kind 'link', 'dir', 'file', or 'none' for an entry that is not there.
	 * @param string $text Link text.
	 * @param bool   $git  Whether a folder holds a .git.
	 * @return array
	 */
	private static function entry( $name, $kind, $text = '', $git = false ) {
		return array(
			'name' => $name,
			'kind' => $kind,
			'text' => $text,
			'git'  => $git,
		);
	}

	/**
	 * Entries by name, for lookups only. The keys are never read back as
	 * names: PHP turns a key like "2024" into an integer.
	 *
	 * @param array[] $entries Entries; anything malformed is skipped.
	 * @return array[]
	 */
	private static function by_name( array $entries ) {
		$by_name = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['name'], $entry['kind'] ) || ! is_string( $entry['name'] ) || '' === $entry['name'] || ! in_array( $entry['kind'], array( 'link', 'dir', 'file' ), true ) ) {
				continue;
			}
			$by_name[ $entry['name'] ] = self::entry(
				$entry['name'],
				$entry['kind'],
				isset( $entry['text'] ) && is_string( $entry['text'] ) ? $entry['text'] : '',
				! empty( $entry['git'] )
			);
		}
		return $by_name;
	}

	/**
	 * Whatever one side holds under a name.
	 *
	 * @param array[] $by_name by_name() result.
	 * @param string  $name    Entry name.
	 * @return array Entry; kind 'none' when the side holds nothing of that name.
	 */
	private static function any_entry( array $by_name, $name ) {
		return isset( $by_name[ $name ] ) ? $by_name[ $name ] : self::entry( $name, 'none' );
	}

	/**
	 * The entry one side holds under a name, a backup link not counting as one.
	 *
	 * @param array[] $by_name by_name() result.
	 * @param string  $name    Entry name.
	 * @return array Entry; kind 'none' when the side holds nothing but a backup link there.
	 */
	private static function own_entry( array $by_name, $name ) {
		$entry = self::any_entry( $by_name, $name );
		return self::is_backup_link( $entry ) ? self::entry( $name, 'none' ) : $entry;
	}

	/**
	 * Whether an entry is the "<name>--symlink" link beside a branch build.
	 *
	 * @param array $entry Entry.
	 * @return bool
	 */
	private static function is_backup_link( array $entry ) {
		$suffix = self::BACKUP_SUFFIX;
		return 'link' === $entry['kind']
			&& strlen( $entry['name'] ) > strlen( $suffix )
			&& substr( $entry['name'], -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Whether a value is a JSON list and not a map: links keyed by name would
	 * lose a name like "2024".
	 *
	 * @param mixed $value Decoded JSON value.
	 * @return bool
	 */
	private static function is_list( $value ) {
		return is_array( $value ) && array_values( $value ) === $value;
	}

	/**
	 * Whether live reported a usable entry name. Any character is read; a
	 * name a reset does not handle is refused when its entry is decided.
	 *
	 * @param mixed $name Reported name.
	 * @return bool
	 */
	private static function is_reported_name( $name ) {
		return is_string( $name ) && '' !== $name && strlen( $name ) <= self::MAX_TEXT;
	}

	/**
	 * A name for a log line or a terminal, whoever reported it: one line of
	 * printable ASCII. No safe name holds a character replaced here. The
	 * result is plain text and not HTML: a page escapes it like any other.
	 *
	 * @param string $name Entry name.
	 * @return string The name with every byte outside printable ASCII, and each of
	 *                < > & " and ', replaced by "?".
	 */
	private static function printable( $name ) {
		return (string) preg_replace( '/[^\x20-\x7E]|[<>&"\']/', '?', $name );
	}

	/**
	 * Names for a sentence: the first MAX_NAMED, then how many more.
	 *
	 * @param string[] $names Names, in the order to give them.
	 * @return string
	 */
	private static function name_list( array $names ) {
		$list = implode( ', ', array_slice( $names, 0, self::MAX_NAMED ) );
		$more = count( $names ) - self::MAX_NAMED;
		return $more > 0 ? sprintf( '%s and %d more', $list, $more ) : $list;
	}

	/**
	 * The error for an answer of live's that cannot be used.
	 *
	 * @param string $why What is wrong with it, to finish the sentence.
	 * @return \WP_Error
	 */
	private static function invalid( $why ) {
		return new \WP_Error( 'reset_layout_invalid', sprintf( 'The live site reported where its plugin and theme links point in a way that cannot be used: %s.', $why ) );
	}

	/**
	 * The paths of a journal, when they are the ones a reset uses: a
	 * directory named plugins or themes, and the two side directories
	 * side_paths() gives beside it. A journal is read from a stored record,
	 * and its paths are renamed into and deleted, so no other path passes.
	 *
	 * The paths are compared as they are written and are not normalised. The
	 * content directory is whatever comes before "/plugins" or "/themes" in
	 * the directory's path, a trailing slash of its own included, and the
	 * side directories are the ones side_paths() gives for exactly that text.
	 *
	 * @param array $journal Journal.
	 * @return array|null [ 'dir' => 'plugins'|'themes', 'target', 'new', 'old' => string ];
	 *                    null when a path is missing or is not one of those.
	 */
	private static function paths( array $journal ) {
		foreach ( array( 'target', 'new', 'old' ) as $key ) {
			if ( ! isset( $journal[ $key ] ) || ! is_string( $journal[ $key ] ) || '' === $journal[ $key ] ) {
				return null;
			}
		}
		$dir         = null;
		$content_dir = '';
		foreach ( self::DIRS as $name ) {
			$ending = '/' . $name;
			if ( strlen( $journal['target'] ) > strlen( $ending ) && substr( $journal['target'], -strlen( $ending ) ) === $ending ) {
				$dir         = $name;
				$content_dir = substr( $journal['target'], 0, -strlen( $ending ) );
			}
		}
		if ( null === $dir ) {
			return null;
		}

		// The job id is whatever sits between the prefix and the directory name.
		$prefix = $content_dir . '/' . self::SIDE_PREFIX;
		$suffix = '-' . $dir . '-new';
		if ( strlen( $journal['new'] ) <= strlen( $prefix ) + strlen( $suffix ) || 0 !== strncmp( $journal['new'], $prefix, strlen( $prefix ) ) ) {
			return null;
		}
		$job_id = substr( $journal['new'], strlen( $prefix ), -strlen( $suffix ) );
		$sides  = self::side_paths( $content_dir, $job_id, $dir );
		if ( 1 !== preg_match( '/^[A-Za-z0-9]+\z/', $job_id ) || $sides['new'] !== $journal['new'] || $sides['old'] !== $journal['old'] ) {
			return null;
		}
		return array(
			'dir'    => $dir,
			'target' => $journal['target'],
			'new'    => $journal['new'],
			'old'    => $journal['old'],
		);
	}

	/**
	 * Whether an operation is one decide_dir() makes for a directory: a known
	 * rule over plain names, between the kinds of that rule, and with no link
	 * text other than a managed link of its entry. A journal is read from a
	 * stored record, so this is what keeps a reset from making, moving or
	 * parking any other link.
	 *
	 * @param mixed  $op  Operation.
	 * @param string $dir 'plugins' or 'themes'.
	 * @return bool
	 */
	private static function valid_op( $op, $dir ) {
		if ( ! is_array( $op ) || ! isset( $op['name'], $op['rule'], $op['for'], $op['was'], $op['to'] ) ) {
			return false;
		}
		if ( ! is_string( $op['rule'] ) || ! isset( self::RULE_KINDS[ $op['rule'] ] ) || ! self::name_is_safe( $op['name'] ) || ! self::name_is_safe( $op['for'] ) ) {
			return false;
		}
		// Only a removed backup link changes another path than its entry.
		$changes = 'remove_backup' === $op['rule'] ? $op['for'] . self::BACKUP_SUFFIX : $op['for'];
		if ( $changes !== $op['name'] ) {
			return false;
		}
		foreach ( array( 'was', 'to' ) as $index => $side ) {
			$kind = self::RULE_KINDS[ $op['rule'] ][ $index ];
			if ( ! is_array( $op[ $side ] ) || ! isset( $op[ $side ]['kind'], $op[ $side ]['text'] ) || $kind !== $op[ $side ]['kind'] || ! is_string( $op[ $side ]['text'] ) ) {
				return false;
			}
			if ( 'link' === $kind ? null === self::segment( $op[ $side ]['text'], $dir, $op['for'] ) : '' !== $op[ $side ]['text'] ) {
				return false;
			}
		}
		// A link re-pointed to the text it has could not be told applied from not.
		return 'relink' !== $op['rule'] || $op['was']['text'] !== $op['to']['text'];
	}

	/**
	 * The paths and operations of a journal, when all of it can be acted on.
	 *
	 * @param array $journal Journal.
	 * @return array|null paths() result with 'ops' => op[]; null when a path or an operation
	 *                    is not valid, or two operations change the same name.
	 */
	private static function read_journal( array $journal ) {
		$read = self::paths( $journal );
		if ( null === $read || ! isset( $journal['ops'] ) || ! self::is_list( $journal['ops'] ) ) {
			return null;
		}
		// Keys for lookups only: a name like "2024" is an integer as a key.
		$seen = array();
		foreach ( $journal['ops'] as $op ) {
			if ( ! self::valid_op( $op, $read['dir'] ) || isset( $seen[ $op['name'] ] ) ) {
				return null;
			}
			$seen[ $op['name'] ] = true;
		}
		$read['ops'] = $journal['ops'];
		return $read;
	}

	/**
	 * Whether this release wrote a journal. Another release may park, apply
	 * and undo differently, so its journal is not acted on.
	 *
	 * @param array $journal Journal.
	 * @return bool
	 */
	private static function same_release( array $journal ) {
		return isset( $journal['release'] ) && SANDBOX_SYNC_VERSION === $journal['release'];
	}

	/**
	 * Reads a journal for a function that parks, checks or applies.
	 *
	 * @param array $journal Journal.
	 * @return array|\WP_Error read_journal() result; reset_release_differs, reset_journal_invalid,
	 *                         or reset_layout_changed when the directory is a link or missing.
	 */
	private static function open( array $journal ) {
		if ( ! self::same_release( $journal ) ) {
			return new \WP_Error( 'reset_release_differs', 'Another Sandbox Sync release recorded what this reset changes in plugins and themes, so this release does not act on that record.' );
		}
		$read = self::read_journal( $journal );
		if ( null === $read ) {
			return new \WP_Error( 'reset_journal_invalid', 'The record of what this reset changes in plugins and themes cannot be used, so nothing was moved for it.' );
		}
		clearstatcache( true );
		if ( is_link( $read['target'] ) || ! is_dir( $read['target'] ) ) {
			return new \WP_Error( 'reset_layout_changed', sprintf( '%s/ is no longer a directory of its own.', $read['dir'] ) );
		}
		return $read;
	}

	/**
	 * What one path holds.
	 *
	 * @param string $path Path. A link is read, never followed.
	 * @return array [ 'kind' => 'link'|'dir'|'other'|'none', 'text' => string ], the text
	 *               that of a link.
	 */
	private static function at( $path ) {
		if ( is_link( $path ) ) {
			return array(
				'kind' => 'link',
				'text' => (string) @readlink( $path ),
			);
		}
		if ( is_dir( $path ) ) {
			$kind = 'dir';
		} else {
			$kind = file_exists( $path ) ? 'other' : 'none';
		}
		return array(
			'kind' => $kind,
			'text' => '',
		);
	}

	/**
	 * Whether a path holds a link with exactly one text.
	 *
	 * @param array  $at   at() result.
	 * @param string $text Link text.
	 * @return bool
	 */
	private static function is_link_to( array $at, $text ) {
		return 'link' === $at['kind'] && $text === $at['text'];
	}

	/**
	 * The state of one valid operation. See op_state().
	 *
	 * @param array $paths paths() result.
	 * @param array $op    Operation.
	 * @return string 'was', 'mid', 'to' or 'unknown'.
	 */
	private static function state_of( array $paths, array $op ) {
		clearstatcache( true );
		$here = self::at( $paths['target'] . '/' . $op['name'] );
		$new  = self::at( $paths['new'] . '/' . $op['name'] );
		$old  = self::at( $paths['old'] . '/' . $op['name'] );
		$was  = $op['was']['text'];
		$to   = $op['to']['text'];

		switch ( $op['rule'] ) {
			case 'relink':
				if ( self::is_link_to( $here, $was ) ) {
					return 'was';
				}
				// Applied by this reset: its parked link is used up and the spare is there.
				if ( self::is_link_to( $here, $to ) && 'none' === $new['kind'] && self::is_link_to( $old, $was ) ) {
					return 'to';
				}
				break;
			case 'folder_to_link':
				if ( 'dir' === $here['kind'] && 'none' === $old['kind'] ) {
					return 'was';
				}
				if ( 'none' === $here['kind'] && 'dir' === $old['kind'] && self::is_link_to( $new, $to ) ) {
					return 'mid';
				}
				if ( self::is_link_to( $here, $to ) && 'none' === $new['kind'] && 'dir' === $old['kind'] ) {
					return 'to';
				}
				break;
			case 'link_to_folder':
				// The name is free for live's folder, which may be there by now.
				if ( self::is_link_to( $old, $was ) ) {
					return 'to';
				}
				if ( self::is_link_to( $here, $was ) && 'none' === $old['kind'] ) {
					return 'was';
				}
				break;
			case 'remove_backup':
				if ( 'none' === $here['kind'] && self::is_link_to( $old, $was ) ) {
					return 'to';
				}
				if ( self::is_link_to( $here, $was ) && 'none' === $old['kind'] ) {
					return 'was';
				}
				break;
			case 'create_link':
				if ( 'none' === $here['kind'] ) {
					return 'was';
				}
				if ( self::is_link_to( $here, $to ) && 'none' === $new['kind'] ) {
					return 'to';
				}
				break;
		}
		return 'unknown';
	}

	/**
	 * The links one operation has parked from the plan until it is applied:
	 * in NEW the link the entry gets, and for a re-pointed link a spare in
	 * OLD of the text it has.
	 *
	 * @param array $paths paths() result.
	 * @param array $op    Operation.
	 * @return string[] Path of each parked link => its text.
	 */
	private static function parked_links( array $paths, array $op ) {
		$links = array();
		if ( 'link' === $op['to']['kind'] ) {
			$links[ $paths['new'] . '/' . $op['name'] ] = $op['to']['text'];
		}
		if ( 'relink' === $op['rule'] ) {
			$links[ $paths['old'] . '/' . $op['name'] ] = $op['was']['text'];
		}
		return $links;
	}

	/**
	 * The side directories one operation moves through when it is applied:
	 * NEW for a rule that takes its link from there, OLD for a rule that
	 * moves the entry there or keeps a spare of it there.
	 *
	 * @param array $paths paths() result.
	 * @param array $op    Operation.
	 * @return string[] Paths of those side directories.
	 */
	private static function sides_used( array $paths, array $op ) {
		$sides = array();
		if ( 'link' === $op['to']['kind'] ) {
			$sides[] = $paths['new'];
		}
		if ( 'create_link' !== $op['rule'] ) {
			$sides[] = $paths['old'];
		}
		return $sides;
	}

	/**
	 * Why one operation cannot be applied from the state it is in, if it cannot.
	 *
	 * @param array  $paths paths() result.
	 * @param array  $op    Operation.
	 * @param string $state Its state_of().
	 * @return \WP_Error|null reset_layout_changed naming the entry, when it is in no known
	 *                        state, when a side directory it is still to move through is not
	 *                        a directory of its own, or when it is as the reset found it
	 *                        without the links parked for it, or is a folder to replace by
	 *                        a link that holds a .git.
	 */
	private static function blocked( array $paths, array $op, $state ) {
		if ( 'unknown' === $state ) {
			return self::changed( $paths['dir'], $op['name'], '%s is no longer as it was when the reset was planned.' );
		}
		if ( 'to' === $state ) {
			return null;
		}
		foreach ( self::sides_used( $paths, $op ) as $side ) {
			if ( is_link( $side ) || ! is_dir( $side ) ) {
				return self::changed( $paths['dir'], $op['name'], 'A directory the reset parks entries in is gone or is no longer a directory of its own, so %s cannot be changed.' );
			}
		}
		if ( 'was' !== $state ) {
			return null;
		}
		// A folder with a .git is a checkout, which a reset leaves alone
		// (decide()). The plan found none; the folder is read again here, as
		// local_entries() reads it: in a linked worktree or a submodule .git
		// is a file.
		if ( 'folder_to_link' === $op['rule'] ) {
			$git = $paths['target'] . '/' . $op['name'] . '/.git';
			if ( is_link( $git ) || file_exists( $git ) ) {
				return self::changed( $paths['dir'], $op['name'], '%s holds a .git now, so it is a checkout and is not replaced by a link.' );
			}
		}
		foreach ( self::parked_links( $paths, $op ) as $path => $text ) {
			if ( ! self::is_link_to( self::at( $path ), $text ) ) {
				return self::changed( $paths['dir'], $op['name'], 'The link parked for %s is no longer where the reset put it.' );
			}
		}
		return null;
	}

	/**
	 * The renames that apply one operation from its state.
	 *
	 * @param array  $paths paths() result.
	 * @param array  $op    Operation.
	 * @param string $state 'was', 'mid' or 'to'.
	 * @return array[] Pairs of from and to, in order; none for an applied operation.
	 */
	private static function apply_moves( array $paths, array $op, $state ) {
		$here = $paths['target'] . '/' . $op['name'];
		$new  = $paths['new'] . '/' . $op['name'];
		$old  = $paths['old'] . '/' . $op['name'];
		if ( 'mid' === $state ) {
			return array( array( $new, $here ) );
		}
		if ( 'was' !== $state ) {
			return array();
		}
		switch ( $op['rule'] ) {
			case 'folder_to_link':
				return array( array( $here, $old ), array( $new, $here ) );
			case 'link_to_folder':
			case 'remove_backup':
				return array( array( $here, $old ) );
			default:
				// A link renamed over the link it replaces, or into a free name.
				return array( array( $new, $here ) );
		}
	}

	/**
	 * The renames that take one operation back from its state.
	 *
	 * @param array  $paths paths() result.
	 * @param array  $op    Operation.
	 * @param string $state 'mid' or 'to'.
	 * @return array[]|null Pairs of from and to, in order; null when the operation cannot be
	 *                      taken back: no known state, or a name that is not free for the link
	 *                      that gave way to live's folder.
	 */
	private static function undo_moves( array $paths, array $op, $state ) {
		$here = $paths['target'] . '/' . $op['name'];
		$new  = $paths['new'] . '/' . $op['name'];
		$old  = $paths['old'] . '/' . $op['name'];
		if ( 'mid' === $state ) {
			return array( array( $old, $here ) );
		}
		if ( 'to' !== $state ) {
			return null;
		}
		switch ( $op['rule'] ) {
			case 'folder_to_link':
				// The folder is parked, or the state would not be 'to': the link leaves for it.
				return array( array( $here, $new ), array( $old, $here ) );
			case 'create_link':
				return array( array( $here, $new ) );
			case 'link_to_folder':
				$holds = self::at( $here );
				return 'none' === $holds['kind'] ? array( array( $old, $here ) ) : null;
			default:
				// A spare renamed over the re-pointed link, or a backup link into its free name.
				return array( array( $old, $here ) );
		}
	}

	/**
	 * Deletes a file, a link, or a folder with everything in it. A link is
	 * removed as a link and never followed.
	 *
	 * @param string $path Path.
	 * @return bool Whether nothing is left at the path.
	 */
	private static function delete_tree( $path ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			return @unlink( $path );
		}
		if ( ! is_dir( $path ) ) {
			return ! file_exists( $path ) || @unlink( $path );
		}
		$names = @scandir( $path );
		if ( false === $names ) {
			return false;
		}
		$emptied = true;
		foreach ( $names as $name ) {
			if ( '.' !== $name && '..' !== $name && ! self::delete_tree( $path . '/' . $name ) ) {
				$emptied = false;
			}
		}
		return $emptied && @rmdir( $path );
	}

	/**
	 * The error for an entry that is not as the reset planned it.
	 *
	 * @param string $dir  'plugins' or 'themes'.
	 * @param string $name Entry name.
	 * @param string $what Sentence, with %s for the entry.
	 * @return \WP_Error
	 */
	private static function changed( $dir, $name, $what ) {
		return new \WP_Error( 'reset_layout_changed', sprintf( $what, $dir . '/' . self::printable( $name ) ) );
	}

	/**
	 * The error for links that could not be parked.
	 *
	 * @param string $why What stopped it, to finish the sentence.
	 * @return \WP_Error
	 */
	private static function stage_refused( $why ) {
		return new \WP_Error( 'reset_stage_refused', sprintf( 'The links of the reset could not be parked: %s.', $why ) );
	}
}
