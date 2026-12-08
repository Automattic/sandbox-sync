<?php
/**
 * Safety tests: rule registry defaults, fnmatch pattern matching, and the
 * wp-config.php managed-block editing.
 */

use SandboxSync\Safety;

ss_test_section( 'Safety: rule registry' );

$rules = Safety::rules();
ss_assert( isset( $rules['scrub_secrets'], $rules['block_email'], $rules['constants'], $rules['disable_cron'] ), 'registry contains the core rules' );

$defaults = Safety::default_keys();
ss_assert( in_array( 'scrub_secrets', $defaults, true ), 'scrub_secrets is on by default' );
ss_assert( in_array( 'block_email', $defaults, true ), 'block_email is on by default' );
ss_assert( ! in_array( 'disable_cron', $defaults, true ), 'disable_cron is OFF by default (would stall our own cron worker)' );
ss_assert( ! isset( $rules['anonymize_pii'] ), 'anonymize_pii rule has been removed' );
ss_assert( ! in_array( 'anonymize_pii', $defaults, true ), 'anonymize_pii is not in the default set' );
foreach ( $rules as $key => $rule ) {
	ss_assert( ! empty( $rule['desc'] ) && false !== stripos( $rule['desc'], 'Changes:' ), "rule {$key} desc states what it changes" );
}

ss_test_section( 'Safety: pattern matching (Knife semantics)' );

$names = array(
	'newspack_mailchimp_api_key',
	'mailchimp-woocommerce-store_id',
	'woocommerce_stripe_settings',
	'jetpack_private_options',
	'siteurl',
	'blogname',
);

ss_assert_same(
	array( 'newspack_mailchimp_api_key' ),
	Safety::match_patterns( array( 'newspack_mailchimp_*' ), $names ),
	'prefix wildcard matches'
);
ss_assert_same(
	array( 'newspack_mailchimp_api_key', 'mailchimp-woocommerce-store_id' ),
	Safety::match_patterns( array( '*mailchimp*' ), $names ),
	'contains wildcard matches'
);
ss_assert_same(
	array( 'woocommerce_stripe_settings' ),
	Safety::match_patterns( array( 'woocommerce_stripe_settings' ), $names ),
	'exact name matches without wildcards'
);
ss_assert_same(
	array( 'newspack_mailchimp_api_key' ),
	Safety::match_patterns( array( 'NEWSPACK_MAILCHIMP_*' ), $names ),
	'matching is case-insensitive'
);
ss_assert_same( array(), Safety::match_patterns( array( 'stripe_*' ), $names ), 'non-matching pattern matches nothing' );
ss_assert_same(
	array( 'newspack_mailchimp_api_key' ),
	Safety::match_patterns( array( '*mailchimp*', 'newspack_*' ), array( 'newspack_mailchimp_api_key' ) ),
	'a name matching several patterns is returned once'
);

ss_test_section( 'Safety: wp-config managed block' );

$block = Safety::build_config_block(
	array(
		'JETPACK_DEV_DEBUG'   => true,
		'WP_ENVIRONMENT_TYPE' => 'staging',
	)
);
ss_assert( false !== strpos( $block, "if ( ! defined( 'JETPACK_DEV_DEBUG' ) ) { define( 'JETPACK_DEV_DEBUG', true ); }" ), 'boolean constants render as literals with guards' );
ss_assert( false !== strpos( $block, "define( 'WP_ENVIRONMENT_TYPE', 'staging' );" ), 'string constants are quoted' );
ss_assert_same( '', Safety::build_config_block( array() ), 'empty constants build an empty block' );

$config = <<<'PHP'
<?php
define( 'DB_NAME', 'wp' );

/* That's all, stop editing! Happy publishing. */
require_once ABSPATH . 'wp-settings.php';
PHP;

$updated = Safety::upsert_config_block( $config, $block );
ss_assert( false !== strpos( $updated, Safety::CONFIG_BLOCK_BEGIN ), 'block is inserted' );
ss_assert(
	strpos( $updated, Safety::CONFIG_BLOCK_END ) < strpos( $updated, "That's all" ),
	'block lands before the stop-editing line'
);
ss_assert( false !== strpos( $updated, "define( 'DB_NAME', 'wp' );" ), 'existing config is untouched' );

// Re-upserting replaces (never duplicates) the managed block.
$block2   = Safety::build_config_block( array( 'DISABLE_WP_CRON' => true ) );
$updated2 = Safety::upsert_config_block( $updated, $block2 );
ss_assert_same( 1, substr_count( $updated2, Safety::CONFIG_BLOCK_BEGIN ), 'upsert replaces instead of duplicating' );
ss_assert( false !== strpos( $updated2, 'DISABLE_WP_CRON' ), 'new constants land in the replaced block' );
ss_assert( false === strpos( $updated2, 'JETPACK_DEV_DEBUG' ), 'old constants are gone after replacement' );

// Empty block removes it entirely.
$removed = Safety::upsert_config_block( $updated2, '' );
ss_assert( false === strpos( $removed, Safety::CONFIG_BLOCK_BEGIN ), 'empty block removes the managed section' );

ss_test_section( 'Safety: strip prior CLI defines' );
$with_cli = "<?php\ndefine( 'JETPACK_DEV_DEBUG', true );\ndefine( 'WP_DEBUG', false );\n/* That's all, stop editing! */\n";
$stripped = Safety::strip_config_defines( $with_cli, array( 'JETPACK_DEV_DEBUG' ) );
ss_assert( false === strpos( $stripped, 'JETPACK_DEV_DEBUG' ), 'CLI define for listed name is removed' );
ss_assert( false !== strpos( $stripped, "define( 'WP_DEBUG', false )" ), 'unlisted defines are preserved' );

ss_test_section( 'Safety: replication denylist' );
ss_assert( false !== strpos( $removed, "define( 'DB_NAME', 'wp' );" ), 'removal leaves the rest of the config intact' );

// Config without a stop-editing line: block is appended.
$no_anchor = "<?php\ndefine( 'DB_NAME', 'wp' );\n";
$appended  = Safety::upsert_config_block( $no_anchor, $block );
ss_assert( false !== strpos( $appended, Safety::CONFIG_BLOCK_BEGIN ), 'block appended when no stop-editing anchor exists' );

// Numeric constants render unquoted.
$numeric_block = Safety::build_config_block( array( 'WP_MEMORY_LIMIT' => '256M', 'AUTOSAVE_INTERVAL' => 120 ) );
ss_assert( false !== strpos( $numeric_block, "define( 'AUTOSAVE_INTERVAL', 120 );" ), 'integer constants render unquoted' );
ss_assert( false !== strpos( $numeric_block, "define( 'WP_MEMORY_LIMIT', '256M' );" ), 'string constants stay quoted' );

ss_test_section( 'Safety: parsing live wp-config constants' );

$live_config = <<<'PHP'
<?php
define( 'DB_NAME', 'live_db' );
define( 'DB_PASSWORD', 'hunter2' );
define( 'AUTH_KEY', 'abc' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'AUTOSAVE_INTERVAL', 120 );
define( 'SOME_RATIO', 0.5 );
define( 'WP_MEMORY_LIMIT', '256M' );
define( "NEWSPACK_FLAG", "on" );
define( 'ESCAPED_STR', 'it\'s fine' );
define( 'MY_PATH', dirname( __FILE__ ) . '/tmp' );
define( 'FROM_ENV', getenv( 'FOO' ) );
define( 'WP_DEBUG', false ); // duplicate, first one wins
	define( 'INDENTED', 'yes' );

/* That's all, stop editing! Happy publishing. */
require_once ABSPATH . 'wp-settings.php';
PHP;

$parsed  = Safety::parse_config_constants( $live_config );
$by_name = array();
foreach ( $parsed as $constant ) {
	$by_name[ $constant['name'] ] = $constant;
}

ss_assert_same( true, $by_name['WP_DEBUG']['value'], 'boolean true parses' );
ss_assert_same( false, $by_name['WP_DEBUG_DISPLAY']['value'], 'boolean false parses' );
ss_assert_same( 120, $by_name['AUTOSAVE_INTERVAL']['value'], 'integer parses' );
ss_assert_same( 0.5, $by_name['SOME_RATIO']['value'], 'float parses' );
ss_assert_same( '256M', $by_name['WP_MEMORY_LIMIT']['value'], 'single-quoted string parses' );
ss_assert_same( 'on', $by_name['NEWSPACK_FLAG']['value'], 'double-quoted string parses' );
ss_assert_same( "it's fine", $by_name['ESCAPED_STR']['value'], 'escaped quote is unescaped' );
ss_assert_same( 'yes', $by_name['INDENTED']['value'], 'indented define parses' );
ss_assert( ! $by_name['MY_PATH']['replicable'], 'expressions are not replicable' );
ss_assert( ! $by_name['FROM_ENV']['replicable'], 'function calls are not replicable' );
ss_assert_same( true, $by_name['WP_DEBUG']['value'], 'duplicate define keeps the first value' );
ss_assert_same( 1, count( array_filter( $parsed, function ( $c ) { return 'WP_DEBUG' === $c['name']; } ) ), 'duplicates are collapsed' );

// Our own managed block never leaks into the parsed list.
$with_block = Safety::upsert_config_block( $live_config, Safety::build_config_block( array( 'JETPACK_DEV_DEBUG' => true ) ) );
$reparsed   = Safety::parse_config_constants( $with_block );
ss_assert_same( array(), array_filter( $reparsed, function ( $c ) { return 'JETPACK_DEV_DEBUG' === $c['name']; } ), 'managed block constants are excluded from parsing' );

ss_test_section( 'Safety: replication denylist' );

ss_assert( ! Safety::is_offerable_constant( 'DB_PASSWORD' ), 'DB credentials are never offered' );
ss_assert( ! Safety::is_offerable_constant( 'AUTH_KEY' ), 'salts/keys are never offered' );
ss_assert( ! Safety::is_offerable_constant( 'WP_HOME' ), 'URL constants are never offered' );
ss_assert( ! Safety::is_offerable_constant( 'MY_SERVICE_API_TOKEN' ), 'token-shaped names are never offered' );
ss_assert( ! Safety::is_offerable_constant( 'SMTP_PASSWORD_BACKUP' ), 'password-shaped names are never offered' );
ss_assert( Safety::is_offerable_constant( 'WP_DEBUG' ), 'WP_DEBUG is offerable' );
ss_assert( Safety::is_offerable_constant( 'WP_MEMORY_LIMIT' ), 'WP_MEMORY_LIMIT is offerable' );
ss_assert( Safety::is_offerable_constant( 'NEWSPACK_FLAG' ), 'custom constants are offerable by default' );
ss_assert( Safety::is_offerable_constant( 'SANDBOX_SYNC_TEST' ), 'custom boolean feature flags are offerable' );
ss_assert( ! Safety::is_offerable_constant( 'AWS_ACCESS_KEY_ID' ), 'access-key identifiers are denied' );
ss_assert( ! Safety::is_offerable_constant( 'GOOGLE_APPLICATION_CREDENTIALS' ), 'credential-shaped constants are denied' );

$GLOBALS['ss_test_filters']['sandbox_sync_constant_denylist'] = function () {
	return array();
};
ss_assert( ! Safety::is_offerable_constant( 'DB_PASSWORD' ), 'filters cannot remove the built-in credential denylist' );
unset( $GLOBALS['ss_test_filters']['sandbox_sync_constant_denylist'] );

$GLOBALS['ss_test_filters']['sandbox_sync_constant_denylist'] = function () {
	return array( 'NEWSPACK_FLAG' );
};
ss_assert( ! Safety::is_offerable_constant( 'NEWSPACK_FLAG' ), 'sites can add custom constant deny patterns' );
unset( $GLOBALS['ss_test_filters']['sandbox_sync_constant_denylist'] );

ss_test_section( 'Safety: pre-activation runtime guard' );
ss_test_reset_options();
$previous = Safety::engage_runtime_guard( 'https://live.example.com' );
ss_assert_same( 1, get_option( Safety::OPT_BLOCK_EMAIL ), 'runtime guard blocks email before activation' );
ss_assert_same( array( 'https://live.example.com', 'https://example.com', 'https://admin.example.com' ), get_option( Safety::OPT_BLOCK_HTTP ), 'runtime guard allows the paired source and WordPress loopback origins' );
ss_assert( isset( $GLOBALS['ss_test_registered_filters']['pre_wp_mail'] ), 'runtime email hook is registered immediately' );
ss_assert( isset( $GLOBALS['ss_test_registered_filters']['pre_http_request'] ), 'runtime HTTP hook is registered immediately' );
$http_guard = $GLOBALS['ss_test_registered_filters']['pre_http_request'][0][0];
ss_assert_same( false, $http_guard( false, array(), 'https://example.com/wp-cron.php' ), 'runtime HTTP guard permits the home-origin cron loopback' );
ss_assert_same( false, $http_guard( false, array(), 'https://admin.example.com/wp-json/' ), 'runtime HTTP guard permits a distinct site-url loopback origin' );
ss_assert( is_wp_error( $http_guard( false, array(), 'https://api.production.example/' ) ), 'runtime HTTP guard still blocks unrelated external origins' );
Safety::restore_runtime_guard( $previous );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_EMAIL ), 'email guard state restores after rollback' );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_HTTP ), 'HTTP guard state restores after rollback' );

ss_test_section( 'Safety: outbound allowlist' );

$safety_allowed = array( 'https://live.example', 'https://*.api.mailchimp.com', 'https://api.cc.email' );
ss_assert( Safety::origin_allowed( 'https://live.example/wp-json/x?y=1', $safety_allowed ), 'a listed origin is allowed, whatever the path' );
ss_assert( Safety::origin_allowed( 'HTTPS://LIVE.Example/', $safety_allowed ), 'scheme and host are compared without regard to case' );
ss_assert( ! Safety::origin_allowed( 'https://live.example:8443/', $safety_allowed ), 'another port is another origin' );
ss_assert( ! Safety::origin_allowed( 'http://live.example/', $safety_allowed ), 'another scheme is another origin' );
ss_assert( Safety::origin_allowed( 'https://us21.api.mailchimp.com/3.0/ping', $safety_allowed ), 'a wildcard entry allows a subdomain' );
ss_assert( Safety::origin_allowed( 'https://us21.api.mailchimp.com:443/3.0/ping', $safety_allowed ), 'with the default port spelled out too' );
ss_assert( ! Safety::origin_allowed( 'https://xapi.mailchimp.com/', $safety_allowed ), 'a wildcard matches at a label boundary only' );
ss_assert( ! Safety::origin_allowed( 'https://api.mailchimp.com/', $safety_allowed ), 'the bare suffix is not a subdomain of itself' );
ss_assert( ! Safety::origin_allowed( 'https://api.mailchimp.com.example.org/', $safety_allowed ), 'the suffix must end the host' );
ss_assert( ! Safety::origin_allowed( 'http://us21.api.mailchimp.com/', $safety_allowed ), 'a wildcard never allows plain http' );
ss_assert( ! Safety::origin_allowed( 'https://us21.api.mailchimp.com:8443/', $safety_allowed ), 'a wildcard covers the default port only' );
ss_assert( ! Safety::origin_allowed( 'https://live.example@evil.example/', $safety_allowed ), 'a listed host in the user part of a URL allows nothing' );
ss_assert( ! Safety::origin_allowed( 'https://evil.example/?next=https://live.example', $safety_allowed ), 'nor in its query' );
ss_assert( ! Safety::origin_allowed( 'not a url', $safety_allowed ), 'a string that is no URL is refused' );
ss_assert( ! Safety::origin_allowed( 'https://live.example/', array() ), 'an empty list allows nothing' );

ss_test_section( 'Safety: plugins to deactivate' );

$safety_active = array(
	'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php',
	'stripe-extra/stripe-extra.php',
	'newspack-manager/newspack-manager.php',
	'akismet/akismet.php',
);
ss_assert_same(
	array( 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php', 'stripe-extra/stripe-extra.php', 'newspack-manager/newspack-manager.php' ),
	Safety::plugins_to_deactivate( $safety_active, array( '*stripe*', 'newspack-manager' ), array() ),
	'active plugins whose main file matches a pattern are deactivated'
);
ss_assert_same(
	array( 'stripe-extra/stripe-extra.php' ),
	Safety::plugins_to_deactivate( $safety_active, array( '*stripe*', 'newspack-manager' ), array( 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php', 'newspack-manager/newspack-manager.php' ) ),
	'a spared plugin is left active by its exact file; another plugin matching the same pattern is not'
);
ss_assert_same( array(), Safety::plugins_to_deactivate( false, array( '*stripe*' ), array() ), 'no activation list, nothing to deactivate' );
ss_assert_same( array(), Safety::plugins_to_deactivate( array( 'STRIPE/Stripe.php', 7 ), array(), array() ), 'no patterns, nothing to deactivate' );
ss_assert_same( array( 'STRIPE/Stripe.php' ), Safety::plugins_to_deactivate( array( 'STRIPE/Stripe.php', 7 ), array( '*stripe*' ), array() ), 'patterns are matched without regard to case, and entries that are no strings are skipped' );

ss_test_section( 'Safety: connections moved out of the rule list' );

ss_assert( ! isset( $rules['jetpack'] ) && ! isset( $rules['newsletters'] ), 'the Jetpack and newsletter rules are gone: the connection choices replace them' );
ss_assert_same(
	array( 'newspack_integration_settings_example_api_key', 'newspack_integration_settings_beehiiv_api_key' ),
	Safety::match_patterns( Safety::SCRUB_OPTION_PATTERNS, array( 'newspack_integration_settings_example_api_key', 'newspack_integration_settings_beehiiv_api_key', 'newspack_integration_outgoing_fields_beehiiv', 'blogname' ) ),
	'credentials saved through Newspack\'s integration settings are scrubbed like other secrets'
);

ss_test_section( 'Safety: constants a sync writes' );

ss_assert_same(
	array(
		'JETPACK_DEV_DEBUG'   => true,
		'WP_ENVIRONMENT_TYPE' => 'staging',
	),
	Safety::safety_constants( array( 'constants' ), array( 'jetpack' => 'erased_first_sync' ) ),
	'the constants rule puts Jetpack in offline mode when its connection is not kept'
);
ss_assert_same(
	array( 'WP_ENVIRONMENT_TYPE' => 'staging' ),
	Safety::safety_constants( array( 'constants' ), array( 'jetpack' => 'kept' ) ),
	'a kept Jetpack connection is not put in offline mode: it would not work'
);
ss_assert_same(
	array(
		'JETPACK_DEV_DEBUG'   => true,
		'WP_ENVIRONMENT_TYPE' => 'staging',
	),
	Safety::safety_constants( array( 'constants' ), array() ),
	'without outcomes the rule writes what it always wrote'
);
ss_assert_same( array(), Safety::safety_constants( array(), array( 'jetpack' => 'erased' ) ), 'no rule, no constants' );
ss_assert_same( array( 'DISABLE_WP_CRON' => true ), Safety::safety_constants( array( 'disable_cron' ), array() ), 'the cron rule writes its own constant' );

// The hub address is the sandbox's own line in wp-config.php.
ss_assert( ! array_key_exists( 'NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE', Safety::safety_constants( array( 'constants' ), array() ) ), 'a sync writes no hub address' );

ss_test_section( 'Safety: reading the managed block back' );

$safety_block_constants = array(
	'A_BOOL'   => true,
	'OFF'      => false,
	'AN_INT'   => 5,
	'A_FLOAT'  => 1.5,
	'A_STRING' => "it's a \\ path",
);
$safety_block_contents  = "<?php\ndefine( 'DB_NAME', 'wordpress' );\n" . Safety::build_config_block( $safety_block_constants ) . "\n/* That's all, stop editing! */\n";
ss_assert_same( $safety_block_constants, Safety::parse_config_block( $safety_block_contents ), 'the managed block reads back as the constants it was built from, with their types' );
ss_assert_same( array(), Safety::parse_config_block( "<?php\ndefine( 'DB_NAME', 'wordpress' );\n" ), 'a file without the block has no managed constants' );
ss_assert_same( array(), Safety::parse_config_block( '' ), 'neither has an empty file' );
$safety_block_multibyte = array(
	'A_NAME'  => 'Ångström',
	'A_WORD'  => 'хлеб',
	'THE_END' => true,
);
ss_assert_same(
	$safety_block_multibyte,
	Safety::parse_config_block( Safety::build_config_block( $safety_block_multibyte ) ),
	'a value with multibyte characters reads back whole: rewriting the block must not drop a constant'
);

ss_test_section( 'Safety: opening a connection for setup' );

ss_test_reset_options();
ss_assert_same( 'unknown_connection', is_wp_error( Safety::allow_connection( 'nope' ) ) ? Safety::allow_connection( 'nope' )->get_error_code() : null, 'an unknown connection is refused' );
ss_assert_same( 'not_a_sandbox', is_wp_error( Safety::allow_connection( 'apple-news' ) ) ? Safety::allow_connection( 'apple-news' )->get_error_code() : null, 'a site that is not flagged as a sandbox opens nothing' );

\SandboxSync\Auth::set_sandbox_flag( true );
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example' ) );
// Before a sync has dealt with a connection, what the sandbox holds for
// it could be live's: its service must not be opened for that.
ss_assert_same( 'not_recorded', is_wp_error( Safety::allow_connection( 'apple-news' ) ) ? Safety::allow_connection( 'apple-news' )->get_error_code() : null, 'a connection no sync has recorded yet is not opened' );
ss_assert_same( array( 'https://live.example' ), get_option( Safety::OPT_BLOCK_HTTP ), 'and the allowlist stays as it was' );
update_option(
	\SandboxSync\Connections::OPT_STATE,
	\SandboxSync\Connections::state_to_store(
		array(
			'jetpack'    => 'erased_first_sync',
			'apple-news' => 'erased_first_sync',
			'stripe'     => 'erased_first_sync',
			'manager'    => 'erased_first_sync',
		)
	)
);
ss_assert_same(
	'Apple News can reach its service until the next sync. Connect it on this sandbox now; later syncs keep a connection that is this sandbox\'s own.',
	Safety::allow_connection( 'apple-news' ),
	'opening a connection says what it did and what comes next'
);
ss_assert_same( array( 'https://live.example', 'https://news-api.apple.com' ), get_option( Safety::OPT_BLOCK_HTTP ), 'its service joins the allowlist' );
Safety::allow_connection( 'apple-news' );
ss_assert_same( array( 'https://live.example', 'https://news-api.apple.com' ), get_option( Safety::OPT_BLOCK_HTTP ), 'opening it twice lists it once' );
ss_assert( ! is_wp_error( Safety::allow_connection( 'jetpack' ) ), 'Jetpack can be opened where there is no wp-config.php block to change' );
ss_assert( in_array( 'https://jetpack.wordpress.com', (array) get_option( Safety::OPT_BLOCK_HTTP ), true ), 'and WordPress.com joins the allowlist' );
// Offline mode set through the WP-CLI fallback, which cannot be undone
// here (no wp-config.php under the test ABSPATH): the action fails, and
// must leave WordPress.com as blocked as it found it.
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example' ) );
update_option( Safety::OPT_APPLIED_CONFIG, array( 'JETPACK_DEV_DEBUG' ) );
ss_assert( is_wp_error( Safety::allow_connection( 'jetpack' ) ), 'opening Jetpack fails when its offline mode cannot be lifted' );
ss_assert_same( array( 'https://live.example' ), get_option( Safety::OPT_BLOCK_HTTP ), 'and WordPress.com stays blocked: a failed action opens nothing' );
delete_option( Safety::OPT_APPLIED_CONFIG );
ss_assert_same( 'no_hub', is_wp_error( Safety::allow_connection( 'manager' ) ) ? Safety::allow_connection( 'manager' )->get_error_code() : null, 'Newspack Manager is not opened without a hub address of the sandbox\'s own' );

$safety_running_job = \SandboxSync\Job::create( array(), 1, false );
\SandboxSync\Job::save( $safety_running_job );
ss_assert_same( 'job_running', is_wp_error( Safety::allow_connection( 'stripe' ) ) ? Safety::allow_connection( 'stripe' )->get_error_code() : null, 'nothing is opened while a sync is running: the sync owns the allowlist' );

ss_test_reset_options();
\SandboxSync\Auth::set_sandbox_flag( true );
update_option( \SandboxSync\Connections::OPT_STATE, \SandboxSync\Connections::state_to_store( array( 'stripe' => 'erased_first_sync' ) ) );
ss_assert( is_string( Safety::allow_connection( 'stripe' ) ), 'a sandbox that does not block outbound requests has nothing to open' );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_HTTP ), 'and gets no allowlist it did not have' );
ss_test_reset_options();

