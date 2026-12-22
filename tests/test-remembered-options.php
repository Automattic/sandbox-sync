<?php
/**
 * Remembered options: the sync form opens with the options of the last sync
 * started on its page. A sync started with `wp sandbox-sync run` is not
 * remembered, and neither is a reset.
 */

use SandboxSync\Auth;
use SandboxSync\Connections;
use SandboxSync\Job;
use SandboxSync\Remembered_Options;
use SandboxSync\Safety;
use SandboxSync\Sync_Runner;

/** Starts a job the way a caller does, then clears the job it created. */
function ss_remembered_start( $options, $background, $via ) {
	$job = Sync_Runner::start_job( $options, $background, 1, $via );
	if ( is_array( $job ) ) {
		$log = Job::log_path( $job['id'] );
		if ( is_string( $log ) && is_file( $log ) ) {
			unlink( $log );
		}
	}
	delete_option( Job::OPT );
	return $job;
}

ss_test_section( 'Remembered options: nothing stored yet' );
ss_test_reset_options();

$remembered_defaults = Remembered_Options::defaults();
$runner_defaults     = Sync_Runner::default_options();
ss_assert_same( Remembered_Options::defaults(), Remembered_Options::form_state(), 'with nothing stored the form shows the defaults' );
ss_assert_same( null, Remembered_Options::stored(), 'and nothing counts as remembered' );
foreach ( array( 'db', 'dirs', 'incremental', 'excluded_tables', 'schema_only_tables', 'safety', 'plugins', 'uploads_scope', 'config_constants', 'connections' ) as $remembered_key ) {
	ss_assert_same( $runner_defaults[ $remembered_key ], array_key_exists( $remembered_key, $remembered_defaults ) ? $remembered_defaults[ $remembered_key ] : 'missing', "the default form state matches the sync defaults for {$remembered_key}" );
}
ss_assert_same( true, $remembered_defaults['background'] ?? null, 'a sync runs in the background by default' );
ss_assert_same( array(), Remembered_Options::differences( $remembered_defaults ), 'the defaults differ from nothing' );

ss_test_section( 'Remembered options: a sync started from the page is stored' );
ss_test_reset_options();
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );

$remembered_job = ss_remembered_start(
	array(
		'db'                 => true,
		'dirs'               => array( 'plugins', 'uploads', 'not-a-dir' ),
		'incremental'        => false,
		'uploads_full_audit' => true,
		'uploads_adopt'      => true,
		'excluded_tables'    => array( 'actionscheduler_logs', 'bad;name' ),
		'schema_only_tables' => array(),
		'safety'             => array( 'scrub_secrets', 'block_email', 'no_such_rule' ),
		'plugins'            => array( 'akismet', 'dev tool!', 'newspack-plugin' ),
		'uploads_scope'      => array( '2025', '2026/11', 'everything' ),
		'config_constants'   => array( 'NEWSPACK_FOO', '1BAD' ),
		'connections'        => array( 'jetpack', 'unknown' ),
	),
	false,
	'page'
);
ss_assert( is_array( $remembered_job ), 'the job starts' );
$remembered = Remembered_Options::stored();
ss_assert( is_array( $remembered ), 'a started sync stores its options' );
ss_assert_same( Connections::site_host(), $remembered['host'] ?? null, 'with the host it was written on' );
ss_assert( isset( $remembered['saved_at'] ) && abs( time() - (int) $remembered['saved_at'] ) < 5, 'and when' );
ss_assert_same( array( 'plugins', 'uploads' ), $remembered['dirs'] ?? null, 'directories are stored as the start request cleaned them' );
ss_assert_same( false, $remembered['incremental'] ?? null, 'a full sync is remembered as one' );
ss_assert_same( false, $remembered['background'] ?? null, 'a foreground sync started from the page is remembered as one' );
ss_assert_same( array( 'actionscheduler_logs' ), $remembered['excluded_tables'] ?? null, 'an entry the start request ignores is not stored' );
ss_assert_same( array(), $remembered['schema_only_tables'] ?? null, 'an emptied schema-only list stays empty' );
ss_assert_same( array( 'scrub_secrets', 'block_email' ), $remembered['safety'] ?? null, 'unknown safety rules are not stored' );
ss_assert_same( array( 'akismet', 'newspack-plugin' ), $remembered['plugins'] ?? null, 'a plugin selection is stored as its list, without invalid names' );
ss_assert_same( array( '2025', '2026/11' ), $remembered['uploads_scope'] ?? null, 'an uploads selection is stored as its list' );
ss_assert_same( array( 'NEWSPACK_FOO' ), $remembered['config_constants'] ?? null, 'constants are stored without invalid names' );
ss_assert_same( array( 'jetpack' ), $remembered['connections'] ?? null, 'connections are stored without unknown keys' );
ss_assert_same( array_keys( Safety::rules() ), $remembered['safety_offered'] ?? null, 'the safety rules the form offered are stored with the choice' );
ss_assert_same( Connections::keys(), $remembered['connections_offered'] ?? null, 'and so are the connections' );
foreach ( array( 'uploads_full_audit', 'uploads_adopt', 'uploads_fast' ) as $one_off ) {
	ss_assert( ! array_key_exists( $one_off, $remembered ), "{$one_off} is a one-off and is not stored" );
}

$remembered_state = Remembered_Options::form_state();
ss_assert_same( array( 'plugins', 'uploads' ), $remembered_state['dirs'], 'the form opens with the stored directories' );
ss_assert_same( false, $remembered_state['incremental'], 'and the stored incremental choice' );
ss_assert_same( false, $remembered_state['background'], 'and the stored background choice' );
ss_assert_same( array( 'akismet', 'newspack-plugin' ), $remembered_state['plugins'], 'and the stored plugin list' );
ss_assert_same( array( 'scrub_secrets', 'block_email' ), $remembered_state['safety'], 'and the stored safety rules, unticked ones included' );
ss_assert_same(
	array( 'directories', 'skip unchanged', 'run in background', 'plugins', 'uploads', 'wp-config.php constants', 'excluded tables', 'schema-only tables', 'sandbox connections', 'safety rules' ),
	Remembered_Options::differences( $remembered_state ),
	'every section that differs from the defaults is named'
);

ss_test_section( 'Remembered options: a refused start changes nothing' );

$remembered_before = Remembered_Options::stored();
$remembered_none   = ss_remembered_start(
	array(
		'db'   => false,
		'dirs' => array(),
	),
	true,
	'page'
);
ss_assert( is_wp_error( $remembered_none ), 'a sync with nothing selected is refused' );
ss_assert_same( $remembered_before, Remembered_Options::stored(), 'and the remembered options stay those of the last sync that started' );

ss_test_section( 'Remembered options: a sync started from the command line' );

// A script that runs `wp sandbox-sync run --db-only` must not change what the
// page opens with: only syncs started on the page are remembered.
$remembered_before = Remembered_Options::stored();
$remembered_cli    = $runner_defaults;
$remembered_cli['dirs'] = array();
ss_assert( is_array( ss_remembered_start( $remembered_cli, false, 'cli' ) ), 'a command-line sync starts' );
ss_assert_same( $remembered_before, Remembered_Options::stored(), 'and leaves the remembered options as they were' );

delete_option( Remembered_Options::OPT );
ss_assert( is_array( ss_remembered_start( $remembered_cli, false, 'cli' ) ), 'a command-line sync starts with nothing remembered yet' );
ss_assert_same( null, Remembered_Options::stored(), 'and stores nothing' );

ss_test_section( 'Remembered options: what the pickers tick' );

$remembered_all = Remembered_Options::defaults();
$remembered_uploads = array(
	'years' => array(
		array(
			'year'   => '2026',
			'months' => array( '11', '12' ),
		),
		array(
			'year'   => '2025',
			'months' => array( '01', '02' ),
		),
		array(
			'year'   => '2024',
			'months' => array(),
		),
	),
	'other' => true,
);
$remembered_picked = Remembered_Options::picked( $remembered_all, array( 'akismet', 'new-on-live' ), $remembered_uploads, array( 'NEWSPACK_FOO' ) );
ss_assert_same( array( 'akismet', 'new-on-live' ), $remembered_picked['plugins'], 'after a sync of all plugins, a plugin live added since is ticked too' );
ss_assert_same( array( '2026/11', '2026/12', '2025/01', '2025/02', '2024', 'other' ), $remembered_picked['uploads'], 'after a sync of all uploads, every period is ticked' );
ss_assert_same( array(), $remembered_picked['constants'], 'no constant is ticked by default' );

$remembered_list                     = $remembered_all;
$remembered_list['plugins']          = array( 'akismet', 'removed-from-live' );
$remembered_list['uploads_scope']    = array( '2025', '2026/11', '2019' );
$remembered_list['config_constants'] = array( 'NEWSPACK_FOO', 'GONE_CONSTANT' );
$remembered_picked                   = Remembered_Options::picked( $remembered_list, array( 'akismet', 'new-on-live' ), $remembered_uploads, array( 'NEWSPACK_FOO', 'NEWSPACK_BAR' ) );
ss_assert_same( array( 'akismet' ), $remembered_picked['plugins'], 'after a sync of some plugins, a plugin live added since stays unticked, and one live removed is dropped' );
ss_assert_same( array( '2026/11', '2025/01', '2025/02' ), $remembered_picked['uploads'], 'a remembered year ticks all its months, new ones included; a remembered month ticks that month; a new month in a listed month\'s year stays unticked' );
ss_assert_same( array( 'NEWSPACK_FOO' ), $remembered_picked['constants'], 'a remembered constant is ticked; one live no longer offers is dropped' );
ss_assert_same( array(), $remembered_picked['covers'], 'lists that leave out some of what live has cover nothing' );

$remembered_full                  = $remembered_all;
$remembered_full['plugins']       = array( 'akismet', 'new-on-live', 'removed-from-live' );
$remembered_full['uploads_scope'] = array( '2026', '2025', '2024', 'other' );
$remembered_picked                = Remembered_Options::picked( $remembered_full, array( 'akismet', 'new-on-live' ), $remembered_uploads, array() );
ss_assert_same( array( 'plugins', 'uploads_scope' ), $remembered_picked['covers'], 'a list that ticks everything live has now covers it' );
ss_assert_same( array(), Remembered_Options::differences( $remembered_full, $remembered_picked['covers'] ), 'and the line does not name it as not the defaults' );
ss_assert_same( array( 'plugins', 'uploads' ), Remembered_Options::differences( $remembered_full ), 'while it still differs before live has answered' );
ss_assert_same( array(), Remembered_Options::picked( $remembered_all, array( 'akismet' ), $remembered_uploads, array() )['covers'], 'a selection of all needs no covering: it is the default' );

$remembered_list['plugins'] = array();
ss_assert_same( array(), Remembered_Options::picked( $remembered_list, array( 'akismet' ), $remembered_uploads, array() )['plugins'], 'a sync of no plugins is remembered as none' );

ss_test_section( 'Remembered options: safety rules and connections added later' );

update_option(
	Remembered_Options::OPT,
	array(
		'host'                => Connections::site_host(),
		'safety'              => array( 'scrub_secrets', 'retired_rule' ),
		'safety_offered'      => array( 'scrub_secrets', 'deactivate_plugins', 'retired_rule' ),
		'connections'         => array( 'jetpack' ),
		'connections_offered' => array( 'jetpack', 'apple-news' ),
	)
);
$remembered_state = Remembered_Options::form_state();
$remembered_rules = Safety::rules();
$remembered_safety = array( 'scrub_secrets' );
foreach ( $remembered_rules as $rule_key => $rule ) {
	if ( ! in_array( $rule_key, array( 'scrub_secrets', 'deactivate_plugins' ), true ) && $rule['default'] ) {
		$remembered_safety[] = $rule_key;
	}
}
ss_assert_same( $remembered_safety, $remembered_state['safety'], 'a rule unticked at the last sync stays unticked; a rule the form did not offer then gets its default; a retired rule is dropped' );
ss_assert( ! in_array( 'disable_cron', $remembered_state['safety'], true ), 'a rule that is off by default stays off when it is new' );
ss_assert_same( array( 'jetpack', 'esp', 'stripe', 'manager' ), $remembered_state['connections'], 'an unticked connection stays unticked; one the form did not offer then is ticked, as by default' );
ss_assert_same( array( 'plugins', 'mu-plugins', 'themes', 'uploads' ), $remembered_state['dirs'], 'a record without a key gets the default for it' );

update_option(
	Remembered_Options::OPT,
	array(
		'host'        => Connections::site_host(),
		'safety'      => array( 'scrub_secrets' ),
		'connections' => array(),
	)
);
$remembered_state = Remembered_Options::form_state();
ss_assert_same( array( 'scrub_secrets' ), $remembered_state['safety'], 'without a list of offered rules, every rule counts as offered' );
ss_assert_same( array(), $remembered_state['connections'], 'and every connection' );

ss_test_section( 'Remembered options: a damaged record' );

update_option( Remembered_Options::OPT, 'not an array' );
ss_assert_same( null, Remembered_Options::stored(), 'a value that is not a record counts as nothing remembered' );
ss_assert_same( Remembered_Options::defaults(), Remembered_Options::form_state(), 'and the form shows the defaults' );

update_option(
	Remembered_Options::OPT,
	array(
		'host'               => Connections::site_host(),
		'db'                 => 'yes',
		'dirs'               => 'plugins',
		'plugins'            => array( '../../etc', array( 'nested' ), 'akismet' ),
		'uploads_scope'      => 'all',
		'config_constants'   => array( '<script>' ),
		'excluded_tables'    => array( 'bad;name' ),
		'schema_only_tables' => array( 'Logs', 'a-b' ),
		'background'         => 'no',
	)
);
$remembered_state = Remembered_Options::form_state();
ss_assert_same( true, $remembered_state['db'], 'values are read back through the start request\'s cleaning' );
ss_assert_same( $runner_defaults['dirs'], $remembered_state['dirs'], 'a directory list that is not a list gets the default' );
ss_assert_same( array( 'etc', 'akismet' ), $remembered_state['plugins'], 'plugin names are cleaned as a start request cleans them' );
ss_assert_same( null, $remembered_state['uploads_scope'], 'an uploads scope that is not a list means all' );
ss_assert_same( array(), $remembered_state['config_constants'], 'invalid constant names are dropped' );
ss_assert_same( array(), $remembered_state['excluded_tables'], 'invalid table names are dropped' );
ss_assert_same( array( 'logs' ), $remembered_state['schema_only_tables'], 'schema-only names are cleaned as a start request cleans them' );
ss_assert_same( true, $remembered_state['background'], 'a background value that is not a boolean gets the default' );

ss_test_section( 'Remembered options: a record from another host' );

Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );
delete_option( Remembered_Options::OPT );
$remembered_options = $runner_defaults;
$remembered_options['safety'] = array( 'scrub_secrets' );
ss_assert( is_array( ss_remembered_start( $remembered_options, false, 'page' ) ), 'a sync starts on this host' );
ss_assert_same( array( 'scrub_secrets' ), Remembered_Options::form_state()['safety'], 'its options are remembered here' );
$remembered_home                 = $GLOBALS['ss_test_home_url'];
$GLOBALS['ss_test_home_url'] = 'https://copy.example';
ss_assert_same( null, Remembered_Options::stored(), 'a copy of the database on another host remembers nothing' );
ss_assert_same( Remembered_Options::defaults(), Remembered_Options::form_state(), 'its form opens with the defaults' );
ss_assert_same( false, Remembered_Options::page_config()['remembered'], 'and has no line above it' );
$GLOBALS['ss_test_home_url'] = $remembered_home;
$remembered_record           = get_option( Remembered_Options::OPT );
unset( $remembered_record['host'] );
update_option( Remembered_Options::OPT, $remembered_record );
ss_assert_same( null, Remembered_Options::stored(), 'a record that names no host is not trusted either' );
Auth::disconnect();

ss_test_section( 'Remembered options: the warning above the form' );

$remembered_warn = Remembered_Options::defaults();
ss_assert_same( array(), Remembered_Options::warnings( $remembered_warn ), 'the defaults warn of nothing' );
$remembered_warn['safety']      = array_values( array_diff( Safety::default_keys(), array( 'block_email', 'discourage_search' ) ) );
$remembered_warn['connections'] = array_values( array_diff( Connections::keys(), array( 'stripe' ) ) );
ss_assert_same(
	array( 'Safety rules off: Block outgoing email, Discourage search engines.', 'Connections erased: Stripe.' ),
	Remembered_Options::warnings( $remembered_warn ),
	'the safety rules that are off and the connections set to erase are named'
);
$remembered_warn['safety'][] = 'disable_cron';
ss_assert_same( 'Safety rules off: Block outgoing email, Discourage search engines.', Remembered_Options::warnings( $remembered_warn )[0], 'a rule that is off by default is not named when it is ticked or not' );
$remembered_warn['safety']      = array();
$remembered_warn['connections'] = Connections::keys();
ss_assert_same( array( 'No safety rules: production credentials will stay live!' ), Remembered_Options::warnings( $remembered_warn ), 'no rule at all gets the start confirmation\'s own warning' );

ss_test_section( 'Remembered options: the line above the form' );

ss_assert_same( '', Remembered_Options::summary( array( 'remembered' => false ) ), 'nothing remembered, no line' );
ss_assert_same(
	'The next sync uses the last sync\'s options, which are not the defaults.',
	Remembered_Options::summary(
		array(
			'remembered'  => true,
			'saved_at'    => gmmktime( 14, 2, 0, 12, 8, 2026 ),
			'differences' => array( 'plugins', 'safety rules' ),
		)
	),
	'the line says the form is not the defaults, without listing where: the sections show it'
);
ss_assert_same(
	'',
	Remembered_Options::summary(
		array(
			'remembered'  => true,
			'saved_at'    => 0,
			'differences' => array(),
		)
	),
	'the defaults need no line'
);

ss_test_section( 'Remembered options: a reset' );

// A reset runs with fixed options. It reads nothing of what the page
// remembers and is not remembered itself: the form opens as it did before.
ss_test_reset_options();
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );
$remembered_options                = $runner_defaults;
$remembered_options['dirs']        = array( 'plugins' );
$remembered_options['safety']      = array( 'scrub_secrets' );
$remembered_options['connections'] = array( 'stripe' );
ss_assert( is_array( ss_remembered_start( $remembered_options, false, 'page' ) ), 'a sync starts from the page' );
$remembered_before = Remembered_Options::stored();
ss_assert( is_array( $remembered_before ) && array( 'plugins' ) === $remembered_before['dirs'], 'and is remembered' );

// Live reports its links, and has none: the reset has no entry to decide.
$remembered_layout             = array(
	'dirs'  => array(),
	'files' => array(),
	'links' => array(),
);
$GLOBALS['ss_test_remote_get'] = function () use ( $remembered_layout ) {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'plugins'      => array(),
				'tops'         => array(
					'plugins' => $remembered_layout,
					'themes'  => $remembered_layout,
				),
				'reset_layout' => array(
					'release' => SANDBOX_SYNC_VERSION,
					'plugins' => array(),
					'themes'  => array(),
				),
			)
		),
	);
};
$remembered_reset              = ss_remembered_start(
	array(
		'dirs'        => array( 'themes' ),
		'safety'      => array(),
		'connections' => array(),
	),
	false,
	'reset'
);
ss_assert( is_array( $remembered_reset ) && ! empty( $remembered_reset['reset'] ), 'a reset starts' );
ss_assert_same( $remembered_before, Remembered_Options::stored(), 'and leaves the remembered options as they were' );
ss_assert_same( array( 'plugins' ), Remembered_Options::form_state()['dirs'], 'the form still opens with the directories of the last sync started on the page' );
ss_assert_same( Safety::default_keys(), is_array( $remembered_reset ) ? $remembered_reset['options']['safety'] : null, 'the reset applied the default safety rules, not the remembered ones' );
ss_assert_same( Connections::keys(), is_array( $remembered_reset ) ? $remembered_reset['options']['connections'] : null, 'and kept every connection, not the remembered selection' );

delete_option( Remembered_Options::OPT );
ss_assert( is_array( ss_remembered_start( array(), false, 'reset' ) ), 'a reset starts with nothing remembered yet' );
ss_assert_same( null, Remembered_Options::stored(), 'and stores nothing' );
unset( $GLOBALS['ss_test_remote_get'] );
Auth::disconnect();

ss_test_section( 'Remembered options: survive the database swap' );

ss_assert( in_array( Remembered_Options::OPT, Auth::preserved_option_names(), true ), 'the remembered options are carried into the swapped database' );
ss_assert( ! in_array( Remembered_Options::OPT, Auth::source_role_option_names(), true ), 'and are not stripped as a source-role option' );

ss_test_reset_options();
