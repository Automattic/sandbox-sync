<?php
/** Start confirmation: the lines a run shows follow its mode and selection. */

use SandboxSync\Safety;
use SandboxSync\Start_Confirmation;
use SandboxSync\Sync_Runner;

ss_test_section( 'Start confirmation: lines follow the chosen mode' );

$confirm_strings = Start_Confirmation::strings();
$confirm_options = array(
	'db'                 => true,
	'dirs'               => array( 'plugins', 'mu-plugins', 'themes', 'uploads' ),
	'incremental'        => true,
	'excluded_tables'    => array(),
	'uploads_full_audit' => false,
	'uploads_adopt'      => false,
);
$confirm_all_dirs = 'plugins, mu-plugins, themes, uploads';

ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
	),
	Start_Confirmation::mode_lines( $confirm_options ),
	'a default run shows the incremental database line, then the incremental files line with every directory'
);

ss_assert_same(
	array(
		$confirm_strings['db_full'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_full'] ?? '' ),
	),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'incremental' => false ) ) ),
	'a full run shows the full database line, then the full files line'
);

ss_assert( ( $confirm_strings['db_incremental'] ?? '' ) !== ( $confirm_strings['db_full'] ?? '' ), 'the database sentence differs between an incremental and a full run' );
ss_assert( ( $confirm_strings['files_incremental'] ?? '' ) !== ( $confirm_strings['files_full'] ?? '' ), 'the files sentence differs between an incremental and a full run' );

ss_assert_same(
	array( $confirm_strings['db_incremental'] ?? null ),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'dirs' => array() ) ) ),
	'a database-only run shows no files line'
);

ss_assert_same(
	array( str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ) ),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'db' => false ) ) ),
	'a files-only run shows no database line'
);

ss_assert_same(
	array( str_replace( '%s', 'plugins, themes', $confirm_strings['files_incremental'] ?? '' ) ),
	Start_Confirmation::mode_lines(
		array(
			'db'          => false,
			'dirs'        => array( 'plugins', 'themes' ),
			'incremental' => true,
		)
	),
	'the files line names only the selected directories'
);

ss_test_section( 'Start confirmation: lines that only show when they apply' );

$confirm_local = array(
	'tables' => array( 'actionscheduler_logs', 'comments', 'posts' ),
	'prefix' => 'wp_',
);

ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', 'actionscheduler_logs', $confirm_strings['excluded'] ?? '' ),
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
	),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'excluded_tables' => array( 'actionscheduler_logs' ) ) ), $confirm_local ),
	'excluded tables add one line right after the database line, naming them'
);
ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', 'comments, posts', $confirm_strings['excluded'] ?? '' ),
		str_replace( '%s', 'comentts', $confirm_strings['excluded_unknown'] ?? '' ),
		str_replace( '%s', 'wp-options', $confirm_strings['excluded_ignored'] ?? '' ),
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
	),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'excluded_tables' => array( 'wp_comments, Posts', 'comentts', 'wp-options', 'comments' ) ) ), $confirm_local ),
	'the confirmation says which entries are tables here, which are not, and which are no table names'
);
ss_assert_same(
	array(
		'kept'    => array( 'comments', 'wp_stats' ),
		'unknown' => array( 'wp_missing' ),
		'ignored' => array(),
	),
	Start_Confirmation::resolve_excluded( array( 'wp_comments', 'wp_stats', 'wp_missing' ), array( 'comments', 'stats', 'wp_stats' ), 'wp_' ),
	'a name typed with the prefix is the table it names, unless a table has that very name after the prefix'
);
ss_assert_same(
	array(
		'kept'    => array(),
		'unknown' => array(),
		'ignored' => array(),
	),
	Start_Confirmation::resolve_excluded( 'comments', array( 'comments' ), 'wp_' ),
	'anything but a list of entries excludes nothing'
);
ss_assert_same(
	array( str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ) ),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'db'              => false,
				'excluded_tables' => array( 'actionscheduler_logs' ),
			)
		)
	),
	'excluded tables are not mentioned when the database is not synced'
);

// Rescan and adopt are read only when uploads are change-tracked, which is an
// incremental run with uploads_fast on (the default). Anywhere else the run
// ignores them, and saying so beats a silent full download.
$confirm_full_ignored = array(
	$confirm_strings['db_full'] ?? null,
	str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_full'] ?? '' ),
	$confirm_strings['uploads_ignored'] ?? null,
);
ss_assert_same(
	$confirm_full_ignored,
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'incremental'   => false,
				'uploads_adopt' => true,
			)
		)
	),
	'a full run says that adopt has no effect'
);
ss_assert_same(
	$confirm_full_ignored,
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'incremental'        => false,
				'uploads_full_audit' => true,
			)
		)
	),
	'a full run says that rescan has no effect'
);
ss_assert_same(
	Start_Confirmation::mode_lines( $confirm_options ),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'uploads_full_audit' => true,
				'uploads_adopt'      => true,
			)
		)
	),
	'rescan and adopt add no line to a run that uses them'
);
ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
		$confirm_strings['uploads_ignored'] ?? null,
	),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'uploads_fast'       => false,
				'uploads_full_audit' => true,
			)
		)
	),
	'rescan has no effect on an incremental run without change tracking either'
);
ss_assert_same(
	array(
		$confirm_strings['db_full'] ?? null,
		str_replace( '%s', 'plugins, mu-plugins, themes', $confirm_strings['files_full'] ?? '' ),
	),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'incremental'        => false,
				'dirs'               => array( 'plugins', 'mu-plugins', 'themes' ),
				'uploads_full_audit' => true,
				'uploads_adopt'      => true,
			)
		)
	),
	'uploads options show nothing when uploads are not synced'
);

ss_test_section( 'Start confirmation: connections' );

ss_assert_same(
	Start_Confirmation::mode_lines( $confirm_options, $confirm_local ),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'connections' => array( 'jetpack', 'apple-news', 'esp', 'stripe', 'manager' ) ) ), $confirm_local ),
	'keeping every connection, the default, adds no line'
);
$confirm_connection_lines = Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'connections' => array( 'jetpack', 'esp', 'manager' ) ) ), $confirm_local );
ss_assert_same(
	str_replace( '%s', 'Apple News, Stripe', $confirm_strings['connections_erased'] ?? '' ),
	end( $confirm_connection_lines ),
	'the connections a run erases by choice are named on the last line'
);
$confirm_connection_lines = Start_Confirmation::mode_lines(
	array_merge(
		$confirm_options,
		array(
			'db'          => false,
			'connections' => array(),
		)
	),
	$confirm_local
);
ss_assert_same(
	str_replace( '%s', 'Jetpack, Apple News, Newsletter ESP, Stripe, Newspack Manager', $confirm_strings['connections_erased'] ?? '' ),
	end( $confirm_connection_lines ),
	'a run without the database erases unticked connections too, and says so'
);

ss_test_section( 'Start confirmation: safety rules' );

$confirm_default_rules = Safety::default_keys();
ss_assert( count( $confirm_default_rules ) > 2, 'there are default safety rules to turn off' );

ss_assert_same( null, Start_Confirmation::safety_line( array() ), 'the default rules need no line' );
ss_assert_same( null, Start_Confirmation::safety_line( array( 'safety' => $confirm_default_rules ) ), 'the default rules, given explicitly, need no line' );
ss_assert_same(
	$confirm_strings['safety_none'] ?? null,
	Start_Confirmation::safety_line( array( 'safety' => array() ) ),
	'no selected rule shows the production-credentials warning'
);
ss_assert_same(
	str_replace( '%s', $confirm_default_rules[0] . ', ' . $confirm_default_rules[2], $confirm_strings['safety_off'] ?? '' ),
	Start_Confirmation::safety_line( array( 'safety' => array_values( array_diff( $confirm_default_rules, array( $confirm_default_rules[0], $confirm_default_rules[2] ) ) ) ) ),
	'default rules that are turned off are named'
);
// A job keeps only the rule keys it knows, so a mistyped key selects nothing.
ss_assert_same(
	$confirm_strings['safety_none'] ?? null,
	Start_Confirmation::safety_line( array( 'safety' => array( 'not_a_rule' ) ) ),
	'only mistyped rule keys show the production-credentials warning'
);
ss_assert_same(
	str_replace( '%s', implode( ', ', array_slice( $confirm_default_rules, 1 ) ), $confirm_strings['safety_off'] ?? '' ),
	Start_Confirmation::safety_line( array( 'safety' => array( 'not_a_rule', $confirm_default_rules[0] ) ) ),
	'a mistyped key does not count as a selected rule'
);

ss_assert_same(
	array(
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
		str_replace( '%s', 'akismet, jetpack', $confirm_strings['plugins_limited'] ?? '' ),
		str_replace( '%s', 'nothing', $confirm_strings['uploads_limited'] ?? '' ),
		str_replace( '%s', 'WP_CACHE', $confirm_strings['constants'] ?? '' ),
	),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'db'               => false,
				'plugins'          => array( 'akismet', 'jetpack' ),
				'uploads_scope'    => array(),
				'config_constants' => array( 'WP_CACHE' ),
			)
		)
	),
	'the command line names a plugin selection, an uploads scope and the replicated constants'
);
ss_assert_same(
	array( str_replace( '%s', 'mu-plugins', $confirm_strings['files_incremental'] ?? '' ) ),
	Start_Confirmation::mode_lines(
		array_merge(
			$confirm_options,
			array(
				'db'            => false,
				'dirs'          => array( 'mu-plugins' ),
				'plugins'       => array( 'akismet' ),
				'uploads_scope' => array( '2024' ),
			)
		)
	),
	'a selection in a directory that is not synced is not mentioned'
);

ss_test_section( 'Start confirmation: wording contract' );

ss_assert( count( $confirm_strings ) > 0, 'the sentence table is not empty' );
foreach ( $confirm_strings as $confirm_key => $confirm_text ) {
	ss_assert( is_string( $confirm_text ) && '' !== $confirm_text, "the {$confirm_key} sentence is a non-empty string" );
	ss_assert( 1 !== preg_match( '/\b[A-Z]{2,}\b/', (string) $confirm_text ), "the {$confirm_key} sentence has no all-caps word" );
	// The admin script fills one list into each of these sentences and
	// nothing anywhere else.
	ss_assert_same(
		in_array( $confirm_key, array( 'notice', 'files_incremental', 'files_full', 'plugins_limited', 'uploads_limited', 'constants', 'connections_erased', 'safety_off', 'excluded', 'excluded_unknown', 'excluded_ignored' ), true ) ? 1 : 0,
		substr_count( (string) $confirm_text, '%' ),
		"the {$confirm_key} sentence has exactly the placeholders the admin script fills"
	);
}
foreach ( array( 'files_incremental', 'files_full', 'safety_off' ) as $confirm_key ) {
	ss_assert_same( 1, substr_count( $confirm_strings[ $confirm_key ] ?? '', '%s' ), "the {$confirm_key} placeholder is %s" );
}
// A confirmation nobody reads protects nothing: keep every sentence short.
foreach ( $confirm_strings as $confirm_key => $confirm_text ) {
	ss_assert( str_word_count( (string) $confirm_text ) <= 22, "the {$confirm_key} sentence stays within 22 words" );
}

ss_test_section( 'Start confirmation: a reset from the command line' );

// The command line has its own opening line for a reset, and one list item
// for what a reset does on top of a sync. wp-admin shows neither.
ss_assert_same( 'This will reset this sandbox from live:', $confirm_strings['reset_intro'] ?? null, 'the prompt of a reset opens by saying it is a reset' );
ss_assert_same( 'plugins and themes: links and folders become what live has (the counts are above; the job log names the entries)', $confirm_strings['reset_layout'] ?? null, 'and has one list item for the layout of plugins and themes' );
// The lines above the prompt give counts per rule and name the entries left
// alone. The entries a reset changes are named in the job log.
ss_assert( false === strpos( (string) ( $confirm_strings['reset_layout'] ?? '' ), 'listed' ), 'the item points at no list of entries above the prompt: only counts are printed there' );
ss_assert( ( $confirm_strings['reset_intro'] ?? '' ) !== ( $confirm_strings['intro'] ?? '' ), 'the opening line of a reset is not that of a sync' );
foreach ( array( 'reset_intro', 'reset_layout' ) as $confirm_key ) {
	$confirm_text = (string) ( $confirm_strings[ $confirm_key ] ?? '' );
	ss_assert( '' !== $confirm_text && str_word_count( $confirm_text ) <= 22, "the {$confirm_key} sentence is there and stays within 22 words" );
	ss_assert( 1 !== preg_match( '/\b[A-Z]{2,}\b/', $confirm_text ), "the {$confirm_key} sentence has no all-caps word" );
	ss_assert_same( 0, substr_count( $confirm_text, '%' ), "the {$confirm_key} sentence takes no list" );
}
ss_assert_same( ':', substr( (string) ( $confirm_strings['reset_intro'] ?? '' ), -1 ), 'the opening line ends with a colon, like that of a sync: the list follows' );
ss_assert( 1 === preg_match( '/^[a-z].*[^.]\z/', (string) ( $confirm_strings['reset_layout'] ?? '' ) ), 'the list item starts in lower case and has no closing period, like the others' );

// mode_lines() adds the item for a reset, after the files line.
ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
		$confirm_strings['reset_layout'] ?? null,
	),
	Start_Confirmation::mode_lines( $confirm_options, $confirm_local, true ),
	'the prompt of a reset lists the database, the files, then the layout of plugins and themes'
);
ss_assert_same(
	array(
		$confirm_strings['db_full'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_full'] ?? '' ),
		$confirm_strings['reset_layout'] ?? null,
	),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'incremental' => false ) ), $confirm_local, true ),
	'on a closed sandbox, where a reset skips nothing, the first two lines are those of a full run'
);
ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', $confirm_all_dirs, $confirm_strings['files_incremental'] ?? '' ),
		$confirm_strings['reset_layout'] ?? null,
	),
	Start_Confirmation::mode_lines( Sync_Runner::options_for_reset(), $confirm_local, true ),
	'the options a reset runs with give those three lines and no other'
);
ss_assert_same( null, Start_Confirmation::safety_line( Sync_Runner::options_for_reset() ), 'and no safety line: a reset applies the default rules' );
ss_assert_same( Start_Confirmation::mode_lines( $confirm_options, $confirm_local ), Start_Confirmation::mode_lines( $confirm_options, $confirm_local, false ), 'a sync that is no reset gets the lines it had' );
ss_assert( ! in_array( $confirm_strings['reset_layout'] ?? null, Start_Confirmation::mode_lines( $confirm_options, $confirm_local ), true ), 'without the item of a reset' );
ss_assert_same(
	array(
		$confirm_strings['db_incremental'] ?? null,
		str_replace( '%s', 'mu-plugins, uploads', $confirm_strings['files_incremental'] ?? '' ),
	),
	Start_Confirmation::mode_lines( array_merge( $confirm_options, array( 'dirs' => array( 'mu-plugins', 'uploads' ) ) ), $confirm_local, true ),
	'the item is about plugins and themes: a run with neither does not get it'
);

ss_test_section( 'Start confirmation: a reset from the page' );

// wp-admin confirms a reset with a question and one notice of its own, as
// short as those of a sync. A reset has no selection, so neither takes a list.
ss_assert_same( 'Reset this sandbox from live?', $confirm_strings['reset_question'] ?? null, 'the confirmation of a reset asks whether to reset the sandbox' );
ss_assert_same( 'This replaces the database and files with live\'s, and lays out plugins and themes like live. Sandbox changes will be lost.', $confirm_strings['reset_notice'] ?? null, 'and says in one notice what is replaced, what happens to plugins and themes, and that sandbox changes are lost' );
foreach ( array( 'reset_question', 'reset_notice' ) as $confirm_key ) {
	$confirm_text = (string) ( $confirm_strings[ $confirm_key ] ?? '' );
	ss_assert( '' !== $confirm_text && str_word_count( $confirm_text ) <= 22, "the {$confirm_key} sentence is there and stays within 22 words" );
	ss_assert( 1 !== preg_match( '/\b[A-Z]{2,}\b/', $confirm_text ), "the {$confirm_key} sentence has no all-caps word" );
	ss_assert_same( 0, substr_count( $confirm_text, '%' ), "the {$confirm_key} sentence takes no list: a reset has no selection to name" );
}
ss_assert_same( '?', substr( (string) ( $confirm_strings['reset_question'] ?? '' ), -1 ), 'the question of a reset ends with a question mark, like that of a sync' );
ss_assert( ( $confirm_strings['reset_question'] ?? '' ) !== ( $confirm_strings['question'] ?? '' ), 'the question of a reset is not that of a sync' );
ss_assert( ( $confirm_strings['reset_notice'] ?? '' ) !== ( $confirm_strings['notice'] ?? '' ), 'nor is its notice' );
ss_assert( false !== strpos( (string) ( $confirm_strings['reset_notice'] ?? '' ), 'Sandbox changes will be lost.' ), 'the notice of a reset ends on what is lost, as that of a sync does' );
ss_assert_same(
	array( 'Sync this sandbox from live?', 'This replaces %s with the copy from live. Sandbox changes there will be lost.' ),
	array( $confirm_strings['question'] ?? null, $confirm_strings['notice'] ?? null ),
	'the question and the notice of a sync read as they did'
);
// The command line has its own opening line and list for a reset.
$confirm_reset_lines = Start_Confirmation::mode_lines( Sync_Runner::options_for_reset(), $confirm_local, true );
ss_assert( ! in_array( $confirm_strings['reset_question'] ?? null, $confirm_reset_lines, true ) && ! in_array( $confirm_strings['reset_notice'] ?? null, $confirm_reset_lines, true ), 'the prompt of the command line lists neither sentence of the page' );
