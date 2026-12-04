<?php
/**
 * Wording of the confirmation shown before a sync starts: what the chosen mode
 * replaces, skips and removes. The admin page and the CLI both take these
 * sentences from here.
 *
 * Kept short on purpose: a long confirmation is one people stop reading. It
 * says what a run replaces and removes, and leaves how to the README.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Start_Confirmation {

	/**
	 * The sentences, by key. The admin script receives this table as
	 * SandboxSyncAdmin.confirm and must pick the same keys, under the same
	 * conditions, as mode_lines() and safety_line().
	 *
	 * Lines are list items: lower-case first, no closing period. A %s takes a
	 * comma-separated list: directories, or safety rule keys.
	 *
	 * @return array<string, string>
	 */
	public static function strings() {
		return array(
			'intro'             => 'This will sync this sandbox from live:',
			// "On either site": a table is skipped only when its checksum is
			// unchanged on both sides, so one edited only here is replaced too.
			// A first sync has no recorded checksums and replaces everything.
			'db_incremental'    => 'database: tables changed on either site are replaced (all of them the first time); the rest are skipped',
			'db_full'           => 'database: every table is replaced',
			'excluded'          => 'excluded tables are kept: %s',
			'excluded_unknown'  => 'excluded, but not tables on this sandbox (check the spelling): %s',
			'excluded_ignored'  => 'not table names, ignored: %s',
			'files_incremental' => '%s: files that differ from live are replaced, files not on live are removed',
			'files_full'        => '%s: every file is downloaded again, files not on live are removed',
			'uploads_ignored'   => 'uploads: rescan and adopt have no effect on this run',
			'safety_off'        => 'safety rules off: %s',
			'safety_none'       => 'no safety rules: production credentials will stay live!',
			'outro'             => 'Sandbox changes in what is replaced will be lost. Continue?',
		);
	}

	/**
	 * The lines that depend on the mode and on what is selected, in display
	 * order: database, files.
	 *
	 * @param array      $options Sync options: db, dirs, incremental, excluded_tables, uploads_fast, uploads_full_audit, uploads_adopt.
	 * @param array|null $local   This sandbox's tables, as local_tables() returns them. Null reads them now.
	 * @return string[]
	 */
	public static function mode_lines( $options, $local = null ) {
		$strings     = self::strings();
		$incremental = ! empty( $options['incremental'] );
		$dirs        = isset( $options['dirs'] ) ? array_values( (array) $options['dirs'] ) : array();
		$lines       = array();

		if ( ! empty( $options['db'] ) ) {
			$lines[] = $strings[ $incremental ? 'db_incremental' : 'db_full' ];
			$local    = is_array( $local ) ? $local : self::local_tables();
			$excluded = self::resolve_excluded( isset( $options['excluded_tables'] ) ? $options['excluded_tables'] : array(), $local['tables'], $local['prefix'] );
			foreach ( array( 'kept', 'unknown', 'ignored' ) as $group ) {
				if ( ! empty( $excluded[ $group ] ) ) {
					$lines[] = sprintf( $strings[ 'kept' === $group ? 'excluded' : 'excluded_' . $group ], implode( ', ', $excluded[ $group ] ) );
				}
			}
		}

		if ( ! empty( $dirs ) ) {
			$lines[] = sprintf( $strings[ $incremental ? 'files_incremental' : 'files_full' ], implode( ', ', $dirs ) );
		}

		// Rescan and adopt are read only when uploads are change-tracked: an
		// incremental run with uploads_fast left on. Any other run downloads
		// uploads like the other directories, which is worth one line when the
		// person asked for the opposite.
		$tracked = $incremental && ( ! array_key_exists( 'uploads_fast', $options ) || ! empty( $options['uploads_fast'] ) );
		$asked   = ! empty( $options['uploads_full_audit'] ) || ! empty( $options['uploads_adopt'] );
		if ( in_array( 'uploads', $dirs, true ) && $asked && ! $tracked ) {
			$lines[] = $strings['uploads_ignored'];
		}

		return $lines;
	}

	/**
	 * Sorts what was typed as excluded tables into what a sync does with it.
	 * start_job() excludes 'kept' and 'unknown' and drops 'ignored'; the
	 * confirmation says which is which. The admin script mirrors this in
	 * resolveExcluded().
	 *
	 * An entry is a table name without the prefix. Several may share a line,
	 * separated by commas or spaces. One typed with the prefix is taken as
	 * the table it names, unless a table really has that name after the
	 * prefix.
	 *
	 * @param mixed    $raw    Entries as typed: a list of lines or names.
	 * @param string[] $tables This sandbox's table names without the prefix, lower-case.
	 * @param string   $prefix This sandbox's table prefix.
	 * @return array{kept:string[],unknown:string[],ignored:string[]} kept: tables on this sandbox. unknown:
	 *               valid names that are not, so only live can have them. ignored: not table names.
	 */
	public static function resolve_excluded( $raw, $tables, $prefix ) {
		$resolved = array(
			'kept'    => array(),
			'unknown' => array(),
			'ignored' => array(),
		);
		$prefix   = strtolower( (string) $prefix );
		foreach ( is_array( $raw ) ? $raw : array() as $line ) {
			foreach ( preg_split( '/[\s,]+/', is_scalar( $line ) ? (string) $line : '', -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
				$name = strtolower( $entry );
				if ( ! preg_match( '/^[a-z0-9_]+$/', $name ) ) {
					$resolved['ignored'][] = $entry;
					continue;
				}
				if ( ! in_array( $name, $tables, true ) && '' !== $prefix && 0 === strpos( $name, $prefix ) && in_array( substr( $name, strlen( $prefix ) ), $tables, true ) ) {
					$name = substr( $name, strlen( $prefix ) );
				}
				$resolved[ in_array( $name, $tables, true ) ? 'kept' : 'unknown' ][] = $name;
			}
		}
		return array_map(
			static function ( $names ) {
				return array_values( array_unique( $names ) );
			},
			$resolved
		);
	}

	/**
	 * This sandbox's tables, for resolve_excluded(): names without the
	 * prefix, the way an excluded table is written and matched.
	 *
	 * @return array{tables:string[],prefix:string}
	 */
	public static function local_tables() {
		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$tables = array();
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) ) {
			foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
				$table    = (string) $table;
				$tables[] = strtolower( '' !== $prefix && 0 === strpos( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table );
			}
		}
		return array(
			'tables' => $tables,
			'prefix' => $prefix,
		);
	}

	/**
	 * The safety line, or null when the default rules all apply. Goes by what
	 * a job keeps, which is known rule keys only, so a mistyped key reads as
	 * the unprotected run it would be.
	 *
	 * @param array $options Sync options: safety (absent means the default rules).
	 * @return string|null
	 */
	public static function safety_line( $options ) {
		$strings  = self::strings();
		$selected = array_key_exists( 'safety', $options ) && is_array( $options['safety'] ) ? $options['safety'] : Safety::default_keys();
		$applied  = array_intersect( $selected, array_keys( Safety::rules() ) );
		if ( empty( $applied ) ) {
			return $strings['safety_none'];
		}
		$off = array_values( array_diff( Safety::default_keys(), $applied ) );
		return empty( $off ) ? null : sprintf( $strings['safety_off'], implode( ', ', $off ) );
	}
}
