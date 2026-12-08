<?php
/**
 * The options of the last sync started on this sandbox, from the page or the
 * command line, so the sync form opens with them instead of the defaults.
 *
 * Only the form reads them: `wp sandbox-sync run` takes its flags and nothing
 * else, so a script gives the same run every time. The record is written when
 * a job starts, and is among the options carried across the database swap.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Remembered_Options {

	const OPT = 'sandbox_sync_last_options';

	// What the form needs to show a sync again. The uploads rescan and adopt
	// boxes are left out: each repairs one sync, and the next one should not
	// repeat it unasked.
	const KEYS = array( 'db', 'dirs', 'incremental', 'excluded_tables', 'schema_only_tables', 'safety', 'plugins', 'uploads_scope', 'config_constants', 'connections' );

	// Form sections, in the order the form shows them, for the line that
	// names where the remembered options differ from the defaults.
	const LABELS = array(
		'db'                 => 'database',
		'dirs'               => 'directories',
		'incremental'        => 'skip unchanged',
		'background'         => 'run in background',
		'plugins'            => 'plugins',
		'uploads_scope'      => 'uploads',
		'config_constants'   => 'wp-config.php constants',
		'excluded_tables'    => 'excluded tables',
		'schema_only_tables' => 'schema-only tables',
		'connections'        => 'sandbox connections',
		'safety'             => 'safety rules',
	);

	/**
	 * Stores the options of a sync that has just started.
	 *
	 * @param array  $clean      Options as Sync_Runner::clean_options() returns them.
	 * @param bool   $background Whether the sync runs in the background.
	 * @param string $via        'page' or 'cli'. The command line always runs in
	 *                           the foreground, so it leaves the remembered
	 *                           background choice as it was.
	 */
	public static function remember( $clean, $background, $via ) {
		$record = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $clean ) ) {
				$record[ $key ] = $clean[ $key ];
			}
		}
		// The rules and connections the run could choose from: one added
		// later was never unticked, and opens with its default.
		$record['safety_offered']      = array_keys( Safety::rules() );
		$record['connections_offered'] = Connections::keys();
		$record['via']                 = 'cli' === $via ? 'cli' : 'page';
		$record['saved_at']            = time();
		// A copy of this database on another host is another sandbox, whose
		// form should not open with this one's choices (as Connections::record()).
		$record['host'] = Connections::site_host();
		if ( 'cli' !== $via ) {
			$record['background'] = (bool) $background;
		} else {
			$previous = self::stored();
			if ( null !== $previous && is_bool( $previous['background'] ?? null ) ) {
				$record['background'] = $previous['background'];
			}
		}
		update_option( self::OPT, $record, false );
	}

	/**
	 * @return array|null The stored record, or null when there is none or it
	 *                    was written on another host.
	 */
	public static function stored() {
		$record = get_option( self::OPT );
		$host   = Connections::site_host();
		if ( ! is_array( $record ) || ! isset( $record['host'] ) || '' === $host || $host !== $record['host'] ) {
			return null;
		}
		return $record;
	}

	/** @return array The form's options when nothing is remembered. */
	public static function defaults() {
		$defaults               = array_intersect_key( Sync_Runner::default_options(), array_flip( self::KEYS ) );
		$defaults['background'] = true;
		return $defaults;
	}

	/**
	 * The options the form opens with: the remembered ones, read back through
	 * the start request's cleaning, with defaults for anything missing.
	 *
	 * @return array Keys of defaults().
	 */
	public static function form_state() {
		$record = self::stored();
		if ( null === $record ) {
			return self::defaults();
		}
		$state = array_intersect_key(
			Sync_Runner::clean_options( array_intersect_key( $record, array_flip( self::KEYS ) ) + Sync_Runner::default_options() ),
			array_flip( self::KEYS )
		);

		$state['safety'] = self::with_new_defaults(
			$state['safety'],
			$record['safety_offered'] ?? null,
			Safety::rules(),
			static function ( $rule ) {
				return ! empty( $rule['default'] );
			}
		);
		$state['connections'] = self::with_new_defaults(
			$state['connections'],
			$record['connections_offered'] ?? null,
			array_flip( Connections::keys() ),
			static function () {
				return true;
			}
		);
		$state['background'] = is_bool( $record['background'] ?? null ) ? $record['background'] : true;

		return array_merge( self::defaults(), $state );
	}

	/**
	 * A remembered selection of keys, in the order of the known ones: a key
	 * the form offered then is ticked as it was, any other gets its default.
	 *
	 * @param string[]   $selected Cleaned selection.
	 * @param mixed      $offered  Keys the form offered then; not a list means all.
	 * @param array      $known    Current entries, by key.
	 * @param callable   $default  Whether an entry is ticked by default.
	 * @return string[]
	 */
	private static function with_new_defaults( $selected, $offered, $known, $default ) {
		$offered = is_array( $offered ) ? array_filter( $offered, 'is_string' ) : array_keys( $known );
		$ticked  = array();
		foreach ( $known as $key => $entry ) {
			if ( in_array( $key, $offered, true ) ? in_array( $key, $selected, true ) : $default( $entry ) ) {
				$ticked[] = (string) $key;
			}
		}
		return $ticked;
	}

	/**
	 * The form sections in which $state is not the default.
	 *
	 * @param array    $state  As form_state() returns it.
	 * @param string[] $covers Keys whose list ticks everything live has now
	 *                         (picked()): the pickers then show all, as by default.
	 * @return string[] Section labels, in form order.
	 */
	public static function differences( $state, $covers = array() ) {
		$defaults = self::defaults();
		$labels   = array();
		foreach ( self::LABELS as $key => $label ) {
			if ( in_array( $key, $covers, true ) ) {
				continue;
			}
			$value   = $state[ $key ] ?? null;
			$default = $defaults[ $key ];
			if ( is_array( $value ) && is_array( $default ) ) {
				sort( $value );
				sort( $default );
			}
			if ( $value !== $default ) {
				$labels[] = $label;
			}
		}
		return $labels;
	}

	/**
	 * What the pickers tick, from live's current lists. A selection of all
	 * (null) ticks every entry, those live added since included. A list ticks
	 * the entries it names that live still has, and nothing new: the last
	 * sync took only those. An uploads year in the list ticks all its months.
	 *
	 * @param array    $state     As form_state() returns it.
	 * @param string[] $plugins   Plugin top-level names live offers.
	 * @param mixed    $uploads   Live's uploads layout: years (year, months) and other.
	 * @param string[] $constants Constant names live offers.
	 * @return array{plugins:string[],uploads:string[],constants:string[],covers:string[]} covers: keys
	 *               (plugins, uploads_scope) whose list ticks everything live has now.
	 */
	public static function picked( $state, $plugins, $uploads, $constants ) {
		$plugins = array_values( array_unique( array_map( 'strval', (array) $plugins ) ) );
		$scope   = $state['uploads_scope'] ?? null;
		$periods = array();
		foreach ( (array) ( $uploads['years'] ?? array() ) as $year ) {
			$name   = (string) ( $year['year'] ?? '' );
			$months = (array) ( $year['months'] ?? array() );
			if ( empty( $months ) ) {
				if ( null === $scope || in_array( $name, $scope, true ) ) {
					$periods[] = $name;
				}
				continue;
			}
			foreach ( $months as $month ) {
				$period = $name . '/' . $month;
				if ( null === $scope || in_array( $name, $scope, true ) || in_array( $period, $scope, true ) ) {
					$periods[] = $period;
				}
			}
		}
		if ( ! empty( $uploads['other'] ) && ( null === $scope || in_array( 'other', $scope, true ) ) ) {
			$periods[] = 'other';
		}

		$picked = array(
			'plugins'   => null === ( $state['plugins'] ?? null ) ? $plugins : array_values( array_intersect( $plugins, $state['plugins'] ) ),
			'uploads'   => $periods,
			'constants' => array_values( array_intersect( array_map( 'strval', (array) $constants ), (array) ( $state['config_constants'] ?? array() ) ) ),
			'covers'    => array(),
		);
		// A list that ticks everything live has now looks like the default.
		if ( is_array( $state['plugins'] ?? null ) && count( $picked['plugins'] ) === count( $plugins ) ) {
			$picked['covers'][] = 'plugins';
		}
		if ( is_array( $scope ) && count( $periods ) === count( self::picked( array( 'uploads_scope' => null ), array(), $uploads, array() )['uploads'] ) ) {
			$picked['covers'][] = 'uploads_scope';
		}
		return $picked;
	}

	/**
	 * What the remembered options leave unprotected, said as a warning above
	 * the form: safety rules on by default that are off, and connections set
	 * to erase. The sentences are the command line's (Start_Confirmation),
	 * with labels instead of keys.
	 *
	 * @param array $state As form_state() returns it.
	 * @return string[]
	 */
	public static function warnings( $state ) {
		$strings  = Start_Confirmation::strings();
		$warnings = array();
		$rules    = Safety::rules();
		$safety   = (array) ( $state['safety'] ?? array() );
		if ( empty( array_intersect( $safety, array_keys( $rules ) ) ) ) {
			$warnings[] = ucfirst( $strings['safety_none'] );
		} else {
			$off = array_diff( Safety::default_keys(), $safety );
			if ( ! empty( $off ) ) {
				$labels     = array_map(
					static function ( $key ) use ( $rules ) {
						return $rules[ $key ]['label'];
					},
					$off
				);
				$warnings[] = ucfirst( sprintf( $strings['safety_off'], implode( ', ', $labels ) ) ) . '.';
			}
		}
		$erased = array_diff( Connections::keys(), (array) ( $state['connections'] ?? array() ) );
		if ( ! empty( $erased ) ) {
			$warnings[] = ucfirst( sprintf( $strings['connections_erased'], implode( ', ', array_map( array( Connections::class, 'label' ), $erased ) ) ) ) . '.';
		}
		return $warnings;
	}

	/**
	 * The line above the form: whose options it shows, and where they are
	 * not the defaults. Empty when nothing is remembered.
	 *
	 * @param array $config As page_config() returns it.
	 * @return string
	 */
	public static function summary( $config ) {
		if ( empty( $config['remembered'] ) ) {
			return '';
		}
		$when = ! empty( $config['saved_at'] ) ? ' ' . wp_date( 'Y-m-d H:i', (int) $config['saved_at'] ) : '';
		$via  = isset( $config['via'] ) ? $config['via'] : '';
		$text = sprintf(
			'The form shows the options of the last sync, started%s %s.',
			$when,
			'cli' === $via ? 'from the command line' : 'on this page'
		);
		return $text . ( ! empty( $config['differences'] ) ? ' Not the defaults: ' . implode( ', ', $config['differences'] ) . '.' : ' They are the defaults.' );
	}

	/**
	 * What the page needs: the state the form opens with, the defaults for
	 * the reset link, and when and where the remembered sync was started.
	 *
	 * @return array
	 */
	public static function page_config() {
		$record = self::stored();
		$state  = self::form_state();
		return array(
			'state'       => $state,
			'defaults'    => self::defaults(),
			'remembered'  => null !== $record,
			'saved_at'    => null !== $record ? (int) ( $record['saved_at'] ?? 0 ) : 0,
			'via'         => null !== $record && 'cli' === ( $record['via'] ?? '' ) ? 'cli' : 'page',
			'differences' => self::differences( $state ),
			'warnings'    => null !== $record ? self::warnings( $state ) : array(),
		);
	}
}
