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

ss_test_section( 'Safety: Jetpack offline mode outside the block' );
// A staging site as site-creation tooling leaves it: its own line before a
// sync's block, both turning offline mode on.
$staging = "<?php\ndefine( 'JETPACK_DEV_DEBUG', true );\ndefine( 'DISABLE_WP_CRON', true );\n\n" . Safety::build_config_block( array( 'JETPACK_DEV_DEBUG' => true, 'WP_ENVIRONMENT_TYPE' => 'staging' ) ) . "\n/* That's all, stop editing! */\n";
ss_assert( Safety::defines_outside_block( $staging, 'JETPACK_DEV_DEBUG' ), 'a line outside the block is seen' );
ss_assert( ! Safety::defines_outside_block( $staging, 'WP_ENVIRONMENT_TYPE' ), 'a constant only the block defines is not outside it' );
ss_assert( Safety::defines_outside_block( "<?php\ndefine('jetpack_dev_debug',TRUE);\n", 'JETPACK_DEV_DEBUG' ), 'any spacing or case counts' );
ss_assert( ! Safety::defines_outside_block( "<?php\ndefine( 'JETPACK_DEV_DEBUG_LOG', true );\n", 'JETPACK_DEV_DEBUG' ), 'a longer name does not count' );
// What opening Jetpack writes: the block without offline mode, and the
// outside line stripped.
$opened = Safety::upsert_config_block( Safety::strip_config_defines( $staging, array( 'JETPACK_DEV_DEBUG' ) ), Safety::build_config_block( array( 'WP_ENVIRONMENT_TYPE' => 'staging' ) ) );
ss_assert( false === strpos( $opened, 'JETPACK_DEV_DEBUG' ), 'opening Jetpack leaves no offline mode anywhere in the file' );
ss_assert( false !== strpos( $opened, "define( 'DISABLE_WP_CRON', true );" ), 'the site\'s other lines stay' );
ss_assert( false !== strpos( $opened, "define( 'WP_ENVIRONMENT_TYPE', 'staging' );" ), 'the block keeps its other constants' );
ss_assert( ! Safety::defines_outside_block( $opened, 'JETPACK_DEV_DEBUG' ), 'and nothing is left to report' );

ss_test_section( 'Safety: a define is removed only where nothing depends on it' );
$offline = "define( 'JETPACK_DEV_DEBUG', true );";
$next    = "define( 'DB_NAME', 'wp' );\n";
foreach (
	array(
		// label => [ before, after ].
		'a line and the comment that ends it go together, and nothing joins the opening tag' => array( "<?php\n{$offline} // offline on staging\n{$next}", "<?php\n{$next}" ),
		'a define inside braces goes, and the braces stay'                                  => array( "<?php\nif ( \$staging ) { {$offline} }\n{$next}", "<?php\nif ( \$staging ) {  }\n{$next}" ),
		'a define after the opening tag, on its line, leaves the tag whole'                 => array( "<?php {$offline} {$next}", "<?php  {$next}" ),
		'a define between two others leaves both'                                           => array( "<?php\n\$a = 1; {$offline} {$next}", "<?php\n\$a = 1;  {$next}" ),
		'a define written over several lines goes whole'                                    => array( "<?php\ndefine(\n\t'JETPACK_DEV_DEBUG',\n\ttrue\n);\n{$next}", "<?php\n{$next}" ),
		'a closing tag after the comment stays'                                             => array( "<?php\n{$offline} // offline ?>\n", "<?php\n // offline ?>\n" ),
	) as $label => $case
) {
	ss_assert_same( $case[1], Safety::strip_config_defines( $case[0], array( 'JETPACK_DEV_DEBUG' ) ), $label );
}
foreach (
	array(
		'a define under a condition without braces stays: without it, the condition would apply to the next line' => "<?php\nif ( \$staging )\n\t{$offline}\n{$next}",
		'so does one after else'                 => "<?php\nif ( \$live ) { \$a = 1; } else\n\t{$offline}\n{$next}",
		'and one that is part of an expression'  => "<?php\ndefined( 'JETPACK_DEV_DEBUG' ) || {$offline}\n{$next}",
		'and one whose value is not a plain one' => "<?php\ndefine( 'JETPACK_DEV_DEBUG', WP_DEBUG || true );\n{$next}",
	) as $label => $case
) {
	ss_assert_same( $case, Safety::strip_config_defines( $case, array( 'JETPACK_DEV_DEBUG' ) ), $label );
	ss_assert( Safety::defines_outside_block( $case, 'JETPACK_DEV_DEBUG' ), 'and is still reported: ' . $label );
}
foreach ( array( "// {$offline}", "# {$offline}", "/* {$offline} */", "// define( 'JETPACK_DEV_DEBUG', WP_DEBUG );" ) as $comment ) {
	$commented = "<?php\n{$comment}\n{$next}";
	ss_assert( ! Safety::defines_outside_block( $commented, 'JETPACK_DEV_DEBUG' ), 'a define in a comment defines nothing: ' . $comment );
	ss_assert_same( $commented, Safety::strip_config_defines( $commented, array( 'JETPACK_DEV_DEBUG' ) ), 'and the comment stays: ' . $comment );
}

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

ss_test_section( 'Safety: a sync without the request block' );
// What a request gets in this process: null, or the error that blocks it.
$ss_request = function ( $url ) {
	$answer = null;
	foreach ( $GLOBALS['ss_test_registered_filters']['pre_http_request'] ?? array() as $registered ) {
		$answer = call_user_func( $registered[0], $answer, array(), $url );
	}
	return $answer;
};
ss_test_reset_options();
$previous = Safety::engage_runtime_guard( 'https://live.example.com' );
ss_assert_same( null, $ss_request( 'https://live.example.com/?sandbox_sync=transfer' ), 'live can be reached while the sync runs' );
ss_assert( is_wp_error( $ss_request( 'https://api.production.example/' ) ), 'nothing else can, whatever the rules' );
ss_assert( ! is_wp_error( Safety::apply( array() ) ), 'the rules apply without the request block' );
ss_assert_same( false, get_option( Safety::OPT_BLOCK_HTTP ), 'which takes the allowlist away' );
ss_assert_same( null, $ss_request( 'https://live.example.com/?sandbox_sync=transfer' ), 'the last step of the same sync can still reach live' );
ss_assert_same( null, $ss_request( 'https://api.production.example/' ), 'and the block is off, as chosen' );
Safety::engage_runtime_guard( 'https://live.example.com' );
ss_assert( is_wp_error( $ss_request( 'https://api.production.example/' ) ), 'the next sync blocks requests again while it runs' );
ss_assert_same( null, $ss_request( 'https://live.example.com/' ), 'and reaches live' );
ss_assert_same( 1, count( $GLOBALS['ss_test_registered_filters']['pre_http_request'] ), 'with one block, not two' );

// A sync that fails after its rules applied puts back the block it found.
ss_test_reset_options();
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example.com' ) );
$previous = Safety::engage_runtime_guard( 'https://live.example.com' );
Safety::apply( array() );
Safety::restore_runtime_guard( $previous );
ss_assert_same( array( 'https://live.example.com' ), get_option( Safety::OPT_BLOCK_HTTP ), 'a failed sync puts the earlier allowlist back' );
ss_assert( is_wp_error( $ss_request( 'https://api.production.example/' ) ), 'and the block with it' );

// Where there was none, none is left.
ss_test_reset_options();
$previous = Safety::engage_runtime_guard( 'https://live.example.com' );
Safety::restore_runtime_guard( $previous );
ss_assert_same( null, $ss_request( 'https://api.production.example/' ), 'a sandbox without the block gets none from a failed sync' );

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
// A plugin whose main file is named differently from its folder is matched by
// its folder too: Apple News ships as publish-to-apple-news/apple-news.php.
ss_assert_same(
	array( 'publish-to-apple-news/apple-news.php', 'wp-remote-users-sync/wprus.php' ),
	Safety::plugins_to_deactivate( array( 'publish-to-apple-news/apple-news.php', 'wp-remote-users-sync/wprus.php', 'akismet/akismet.php' ), Safety::DEACTIVATE_PLUGIN_PATTERNS, array() ),
	'a pattern matches the plugin folder as well as the main file'
);
ss_assert_same( array(), Safety::plugins_to_deactivate( array( 'publish-to-apple-news/apple-news.php' ), Safety::DEACTIVATE_PLUGIN_PATTERNS, array( 'publish-to-apple-news/apple-news.php' ) ), 'a kept connection\'s plugin is still spared' );
ss_assert_same( array( 'smtp.php' ), Safety::plugins_to_deactivate( array( 'smtp.php', 'hello.php' ), array( '*smtp*' ), array() ), 'a single-file plugin has no folder: its file name decides' );
ss_assert_same( array(), Safety::plugins_to_deactivate( array( 'newspack-manager-client/newspack-manager-client.php' ), array( 'newspack-manager' ), array() ), 'a pattern without wildcards matches the whole folder name, not a prefix' );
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

ss_test_section( 'Safety: whether wp-config.php keeps Jetpack offline' );
$ss_block   = Safety::build_config_block( array( 'JETPACK_DEV_DEBUG' => true ) );
$ss_outside = "<?php\ndefine( 'JETPACK_DEV_DEBUG', true );\n";
foreach (
	array(
		'a sync\'s line does'                                              => array( true, "<?php\n{$ss_block}\n", true ),
		'also in a request that read the file before the sync wrote it'    => array( true, "<?php\n{$ss_block}\n", null ),
		'a line outside the block does'                                    => array( true, $ss_outside, true ),
		'not where its condition does not hold'                            => array( false, "<?php\nif ( \$staging ) { define( 'JETPACK_DEV_DEBUG', true ); }\n", null ),
		'nor when it sets false'                                           => array( false, "<?php\ndefine( 'JETPACK_DEV_DEBUG', false );\n", false ),
		'nor when it sets false before a sync\'s line'                     => array( false, "<?php\ndefine( 'JETPACK_DEV_DEBUG', false );\n{$ss_block}\n", false ),
		'a constant set elsewhere is not the file\'s'                      => array( false, "<?php\ndefine( 'DB_NAME', 'wp' );\n", true ),
		'a line just removed no longer counts, though the request has it'  => array( false, "<?php\n// define( 'JETPACK_DEV_DEBUG', true );\n", true ),
	) as $label => $case
) {
	ss_assert_same( $case[0], Safety::config_keeps_offline( $case[1], $case[2] ), $label );
}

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
	'Apple News can reach its service until the next sync. Connect it now with a sandbox account, and later syncs keep the connection.',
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
// A staging site whose last sync wrote no constants: the tooling's line and
// no managed block. Taking that line out is the only change to the file.
file_put_contents( ABSPATH . 'wp-config.php', "<?php\ndefine( 'DB_NAME', 'wp' );\ndefine( 'JETPACK_DEV_DEBUG', true );\n\n/* That's all, stop editing! */\n" );
$safety_opened = Safety::allow_connection( 'jetpack' );
$safety_config = file_get_contents( ABSPATH . 'wp-config.php' );
ss_test_rmrf( ABSPATH . 'wp-config.php' );
ss_test_rmrf( ABSPATH . '.sandbox-sync-wp-config-backup.php' );
ss_assert_same( "<?php\ndefine( 'DB_NAME', 'wp' );\n\n/* That's all, stop editing! */\n", $safety_config, 'without a managed block, opening Jetpack still removes the offline mode line, and only that' );
ss_assert( ! is_wp_error( $safety_opened ), 'and the action succeeds' );
// A line that cannot go without changing another, next to a sync's block:
// the action is refused before it writes anything, the block included.
$safety_before = "<?php\nif ( \$staging )\n\tdefine( 'JETPACK_DEV_DEBUG', true );\ndefine( 'DB_NAME', 'wp' );\n\n" . Safety::build_config_block( array( 'JETPACK_DEV_DEBUG' => true ) ) . "\n\n/* That's all, stop editing! */\n";
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example' ) );
file_put_contents( ABSPATH . 'wp-config.php', $safety_before );
$safety_opened = Safety::allow_connection( 'jetpack' );
$safety_config = file_get_contents( ABSPATH . 'wp-config.php' );
ss_test_rmrf( ABSPATH . 'wp-config.php' );
ss_test_rmrf( ABSPATH . '.sandbox-sync-wp-config-backup.php' );
ss_assert_same( 'jetpack_offline', is_wp_error( $safety_opened ) ? $safety_opened->get_error_code() : null, 'a line that cannot be removed safely is refused' );
ss_assert_same( $safety_before, $safety_config, 'and wp-config.php is left as it was' );
ss_assert_same( array( 'https://live.example' ), get_option( Safety::OPT_BLOCK_HTTP ), 'and WordPress.com stays blocked' );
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



/**
 * A made-up Slack incoming webhook URL, built in pieces so that no literal
 * in this file has the full shape a secret scanner looks for.
 *
 * @param string $tail Last path segment.
 * @return string
 */
function ss_test_hook( $tail ) {
	return 'https://hooks.' . 'slack.com/services/' . 'T0000/' . 'B0000/' . $tail;
}

/**
 * A made-up Slack bot token, put together at run time so that no token-shaped
 * literal sits in the source for secret scanners to flag.
 *
 * @param string $tail The made-up part.
 */
function ss_test_bot_token( $tail ) {
	return 'xo' . 'xb-' . $tail;
}

/** A token class that keeps its fields out of reach, as token classes do. */
final class SS_Test_Token_Holder {
	/** @var string */
	protected $access_token = 'MadeUpProtectedToken0123';
}

ss_test_section( 'Safety: backup copies with a _knife_backup suffix' );

ss_assert_same( 'jetpack_secrets', Safety::knife_backup_original( 'jetpack_secrets_knife_backup' ), 'a backup copy names its original' );
ss_assert_same( 'GOOGLESITEKIT_CREDENTIALS', Safety::knife_backup_original( 'GOOGLESITEKIT_CREDENTIALS_KNIFE_BACKUP' ), 'the suffix is recognised without regard to case, like the patterns' );
ss_assert_same( '', Safety::knife_backup_original( 'jetpack_secrets' ), 'an option without the suffix is no backup copy' );
ss_assert_same( '', Safety::knife_backup_original( '_knife_backup' ), 'the suffix alone names no original' );
ss_assert_same( '', Safety::knife_backup_original( 'jetpack_secrets_knife_backup_old' ), 'the suffix counts only at the end of the name' );

// Backups of options the scrub empties go with them, value or not, the way
// the patterns themselves always did.
ss_assert_same(
	array( 'googlesitekit_credentials_knife_backup', 'googlesitekit_analytics-4_settings_knife_backup', 'woocommerce_paypal_settings_knife_backup', 'newspack_ga4_info_knife_backup', 'klaviyo_api_key' ),
	Safety::scrub_targets(
		Safety::SCRUB_OPTION_PATTERNS,
		array( 'googlesitekit_credentials_knife_backup', 'googlesitekit_analytics-4_settings_knife_backup', 'woocommerce_paypal_settings_knife_backup', 'newspack_ga4_info_knife_backup', 'klaviyo_api_key', 'blogname' ),
		array(),
		array()
	),
	'the backup copy of a scrubbed option is scrubbed like the original'
);

// Any other backup copy: never read on a sandbox, and its value is the
// clone's, which is live's.
$scrub_backups = array(
	'newspack_recaptcha_use_captcha_knife_backup'        => '1',
	'jetpack_active_modules_knife_backup'                => array( 'stats', 'publicize' ),
	'newspack_manager_data_report_last_run_knife_backup' => '1700000000',
	'example_object_knife_backup'                        => (object) array( 'token' => 'MadeUp0123456789' ),
	'example_empty_knife_backup'                         => '',
	'example_empty_object_knife_backup'                  => (object) array(),
	'example_gone_knife_backup'                          => false,
);
ss_assert_same(
	array( 'newspack_recaptcha_use_captcha_knife_backup', 'jetpack_active_modules_knife_backup', 'newspack_manager_data_report_last_run_knife_backup', 'example_object_knife_backup' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_backups ), array(), $scrub_backups ),
	'every other backup copy that holds a value is scrubbed; an empty one is left alone'
);

ss_test_section( 'Safety: credentials no pattern names' );

$scrub_named = array( '_newspack_google_oauth', 'newspack_google_oauth_client_id', 'newspack_ga4_info', 'newspack_manager_content_restriction_global_key', 'newspack_nextdoor_settings' );
ss_assert_same(
	$scrub_named,
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_merge( $scrub_named, array( 'newspack_manager_recently_blocked_ips', 'blogname' ) ), array(), array() ),
	'Newspack\'s Google connection, the GA4 secret, the restricted-content key and the Nextdoor connection are named'
);

$scrub_caught = array(
	'example_slack_webhook'           => ss_test_hook( 'MadeUpMadeUpMadeUp000000' ),
	'example_notify_url'              => 'https://hooks.zapier.com/hooks/catch/000000/madeup0/',
	'example_chat_hook'               => 'https://discord.com/api/webhooks/000000000000000000/MadeUp',
	'example_slack_bot_token'         => ss_test_bot_token( '000000000000-0000000000000-MadeUpMadeUpMadeUp0000' ),
	'example_slack_signing_secret'    => '0123456789abcdef0123456789abcdef',
	'example_zapier_secret'           => 'MadeUpZapierSecret',
	'ga4_measurement_protocol_secret' => 'MadeUp-Secret_0123456789',
	'example_oauth_credentials'       => array( 'refresh_token' => '1//0gMadeUpMadeUp0123456789' ),
	'example_oauth_token'             => (object) array(
		'access_token'  => 'ya29.MadeUpMadeUp0123456789',
		'refresh_token' => '1//0gMadeUpMadeUp0123456789',
	),
	'example_private_key'             => "-----BEGIN PRIVATE KEY-----\nMadeUp0123\n-----END PRIVATE KEY-----",
	'example_basic_auth_secret'       => 'user0123:pass0123',
	'newspack_recaptcha_credentials'  => array(
		'v3' => array(
			'site_key'    => '6LcMadeUpMadeUpMadeUp0000000000000000000',
			'site_secret' => '6LcMadeUpMadeUpMadeUp1111111111111111111',
		),
	),
	'newspack_recaptcha_site_key'     => '6LcMadeUpMadeUpMadeUp0000000000000000000',
	'example_airtable_key'            => 'patMadeUp0000000.0123456789abcdef0123456789abcdef',
	'example_partner_api'             => 'MadeUpPartnerKey0123',
	'example_signing_key'             => "-----BEGIN RSA PRIVATE KEY-----\nMadeUp0123\n-----END RSA PRIVATE KEY-----",
	// Under a credential's name the name is trusted, whatever the characters.
	'newspack_salesforce_access_token' => '00D000000000000!AQ0AQMadeUp0123456789MadeUp_0123456789.MadeUp',
	'example_generated_secret'        => 'k#9Lm!2pQ$7vX@4zR&8tY*1u',
	'example_rest_credentials'        => 'abcd EFGH 1234 ijkl MNOP 5678',
	'example_header_token'            => 'Bearer MadeUpToken0123456789',
	'example_gcp_credentials'         => '{"type":"service_account","client_email":"madeup@example.com"}',
	'example_bearer_token'            => 'AAAAAAAAAAAAAAAAAAAAAMadeUp0123%2BMadeUp0123%3DMadeUp0123',
	'example_helpdesk_credentials'    => 'agent@example.com/token:MadeUpToken0123456789',
	'example_queue_credentials'       => 'amqps://user:MadeUpPass0123456789@broker.example.com/vhost',
	'example_app_access_token'        => '000000000000000|MadeUpSecret0123456789abcdef',
	'example_short_token'             => 'Ab3dEf7hIj1',
	'example_lower_secret'            => 'madeuplowercasesecretvalue',
	'example_smtp_password'           => 'Made Up Pass 0123',
	'example_holder_token'            => new SS_Test_Token_Holder(),
	'example_holder_token_knife_backup' => new SS_Test_Token_Holder(),
);
ss_assert_same(
	array_keys( $scrub_caught ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_caught ), array(), $scrub_caught ),
	'webhook URLs and credentials are scrubbed: under a credential\'s name any value that is not a switch, a number or short, objects included'
);

$scrub_near_misses = array(
	// WordPress core: the address and the keys and salts it stores when wp-config.php defines none.
	'siteurl'                                    => ss_test_hook( 'MadeUp' ),
	'auth_key'                                   => 'MadeUp-Salt_0123456789abcdefABCDEF',
	'nonce_key'                                  => 'MadeUp-Salt_0123456789abcdefABCDEF',
	'secret_key'                                 => 'MadeUp-Salt_0123456789abcdefABCDEF',
	// Sandbox Sync's own: the sandbox's identity.
	'sandbox_sync_token'                         => 'MadeUpToken0123456789',
	'sandbox_sync_example_secret'                => 'MadeUpSecret0123456789',
	// A cache: an emptied transient would read as a cached value.
	'_transient_example_token'                   => 'MadeUpToken0123456789',
	'_site_transient_example_secret'             => 'MadeUpSecret0123456789',
	// Licence keys: the sandbox runs the same plugins as live.
	'example_plugin_license_key'                 => '0123456789abcdef0123456789abcdef',
	'example_pro_licence_key'                    => 'MadeUpLicence0123456789AB',
	'example_forms_key'                          => '0123456789abcdef0123456789abcdef',
	// Settings under a *_key or *_api name.
	'example_cache_key'                          => 'd41d8cd98f00b204e9800998ecf8427e',
	'example_export_key'                         => '/var/www/uploads/2026/export-keys',
	'example_endpoint_api'                       => 'api.example.com/v2/items',
	'example_remote_api'                         => 'https://api.example.com/v1/AbCdEf0123456789',
	'example_template_key'                       => 'single-post-layout-2',
	'example_bucket_key'                         => 'homepage-latest-v3-2026',
	'example_field_key'                          => 'field_5f3a2b1c4d5e6',
	'example_schedule_key'                       => '2026-12-08_nightly',
	'example_sort_key'                           => 'meta_value_num_priority2',
	'example_assets_version_key'                 => '2026.12.08-abcdef01',
	'example_short_key'                          => 'Ab3dEf7hIj1',
	'example_settings_key'                       => array( 'key' => 'MadeUpKey0123456789' ),
	'example_public_key'                         => "-----BEGIN PUBLIC KEY-----\nMadeUp0123\n-----END PUBLIC KEY-----",
	// Settings under a credential-shaped name.
	'example_reset_token'                        => '86400',
	'example_auth_token'                         => 'header',
	'example_webhook_secret'                     => 'required',
	'example_show_secret'                        => 'yes',
	'example_form_token'                         => array(
		'field' => 'csrf',
		'ttl'   => 3600,
	),
	'example_bearer_short_token'                 => 'Bearer abc',
	'example_timestamp_token'                    => '1733650000000',
	'example_ratio_secret'                       => '0.75',
	'example_api_key'                            => '',
	'example_empty_token'                        => (object) array(),
	// Neither name: settings.
	'woocommerce_registration_generate_password' => 'yes',
	'newspack_recaptcha_use_captcha'             => '1',
	'design_tokens'                              => array( 'color' => 'red' ),
	'example_secret_mode'                        => 'MadeUpValue0123456789',
	'blogdescription'                            => 'Notes on ' . ss_test_hook( 'MadeUp' ),
	'example_webhook'                            => 'https://example.com/hooks/madeup',
	'example_lookalike_hook'                     => 'http://hooks.slack.com.example.com/services/madeup',
);
ss_assert_same(
	array(),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_near_misses ), array(), $scrub_near_misses ),
	'core options, Sandbox Sync\'s own, transients, licence keys and settings that only look like credentials are not scrubbed'
);
$scrub_preserved = array();
foreach ( \SandboxSync\Auth::preserved_option_names() as $scrub_name ) {
	$scrub_preserved[ $scrub_name ] = 'MadeUpToken0123456789';
}
ss_assert_same( array(), Safety::scrub_targets( array( '*' ), array_keys( $scrub_preserved ), array(), $scrub_preserved ), 'the options a sandbox carries across the swap are never scrubbed, whatever the patterns say' );
ss_assert_same( array(), Safety::scrub_targets( array( '*' ), array( 'siteurl', 'home', 'nonce_salt', 'secret_key', 'recovery_keys' ), array(), array() ), 'nor are the site address, the keys and the salts' );

// Under a credential's name the name is trusted: these settings go too.
// The sandbox_sync_scrub_keep filter is the remedy for one that matters.
$scrub_lookalikes = array(
	'example_service_secret'  => 'api.example.com',
	'example_store_secret'    => '2026-12-08T10:00:00',
	'example_cert_secret'     => "-----BEGIN CERTIFICATE-----\nMadeUp0123\n-----END CERTIFICATE-----",
	'example_header_token'    => 'Authorization',
	'example_layout_token'    => 'single-post-layout-2',
	'example_export_secret'   => 'keys/2026/private.pem',
	'example_settings_tokens' => 'MadeUpToken0123456789',
);
ss_assert_same(
	array( 'example_service_secret', 'example_store_secret', 'example_cert_secret', 'example_header_token', 'example_layout_token', 'example_export_secret' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_lookalikes ), array(), $scrub_lookalikes ),
	'accepted look-alikes: a setting of 10 or more characters under a credential\'s name is scrubbed'
);

ss_test_section( 'Safety: private keys under any name' );

$scrub_private = array(
	'example_dkim_private'      => "-----BEGIN PRIVATE KEY-----\nMadeUp0123\n-----END PRIVATE KEY-----",
	'example_signing_pem'       => '{"private_key":"-----BEGIN PRIVATE KEY-----\\nMadeUp0123\\n-----END PRIVATE KEY-----\\n"}',
	'example_pair_key'          => array(
		'private' => "-----BEGIN EC PRIVATE KEY-----\nMadeUp0123\n-----END EC PRIVATE KEY-----",
		'public'  => "-----BEGIN PUBLIC KEY-----\nMadeUp0123\n-----END PUBLIC KEY-----",
	),
	'example_mail_settings'     => array( 'gpg' => "-----BEGIN PGP PRIVATE KEY BLOCK-----\nMadeUp0123\n-----END PGP PRIVATE KEY BLOCK-----" ),
	'example_licence_signing'   => "-----BEGIN OPENSSH PRIVATE KEY-----\nMadeUp0123\n-----END OPENSSH PRIVATE KEY-----",
	'example_certificate'       => "-----BEGIN CERTIFICATE-----\nMadeUp0123\n-----END CERTIFICATE-----",
	'example_public_pem'        => "-----BEGIN PUBLIC KEY-----\nMadeUp0123\n-----END PUBLIC KEY-----",
	'example_pgp_public'        => "-----BEGIN PGP PUBLIC KEY BLOCK-----\nMadeUp0123\n-----END PGP PUBLIC KEY BLOCK-----",
);
ss_assert_same(
	array( 'example_dkim_private', 'example_signing_pem', 'example_pair_key', 'example_mail_settings', 'example_licence_signing' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_private ), array(), $scrub_private ),
	'a PEM or PGP private key is scrubbed under any name, inside arrays and JSON too; certificates and public keys are not'
);

ss_test_section( 'Safety: options exempted from the scrub' );

$scrub_keep_values = array(
	'example_service_api_key' => 'MadeUpKey0123456789',
	'example_other_api_key'   => 'MadeUpKey0123456789',
	'klaviyo_api_key'         => 'MadeUpKey0123456789',
	'example_slack_webhook'   => ss_test_hook( 'MadeUp' ),
);
ss_assert_same(
	array( 'example_other_api_key' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array_keys( $scrub_keep_values ), array(), $scrub_keep_values, array( 'example_service_api_key', 'KLAVIYO_*', 'example_slack_webhook' ) ),
	'an exempted option is left alone, named by the list or not; exemptions are names or patterns'
);
ss_assert_same(
	array( 'newspack_gnp_storage_secret' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array( 'newspack_gnp_storage_secret' ), array(), array( 'newspack_gnp_storage_secret' => 'AbCdEfGhIjKlMnOpQrStUvWxYz012345' ) ),
	'a directory name Newspack Manager keeps under a *_secret name looks like a credential'
);
ss_assert_same(
	array(),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, array( 'newspack_gnp_storage_secret' ), array(), array( 'newspack_gnp_storage_secret' => 'AbCdEfGhIjKlMnOpQrStUvWxYz012345' ), Safety::SCRUB_KEEP ),
	'so it is exempted by default'
);

ss_test_section( 'Safety: the scrub leaves a kept connection alone' );

$scrub_esp_names  = array(
	'newspack_integration_settings_beehiiv_api_key',
	'newspack_newsletters_mailchimp_api_key',
	'newspack_newsletters_mailchimp_api_key_knife_backup',
	'newspack_newsletters_list_token',
	'newspack_reader_activation_mailchimp_audience_id',
	'newspack_reader_activation_mailchimp_audience_id_knife_backup',
	'jetpack_secrets_knife_backup',
);
$scrub_esp_values = array_fill_keys( $scrub_esp_names, 'MadeUpKey0123456789' );
$scrub_esp_skip   = array_merge(
	\SandboxSync\Connections::option_names( 'esp', $scrub_esp_names ),
	\SandboxSync\Connections::backup_names( 'esp', $scrub_esp_names ),
	\SandboxSync\Connections::backup_names( 'jetpack', $scrub_esp_names )
);
ss_assert_same(
	array( 'newspack_reader_activation_mailchimp_audience_id_knife_backup' ),
	Safety::scrub_targets( Safety::SCRUB_OPTION_PATTERNS, $scrub_esp_names, $scrub_esp_skip, $scrub_esp_values ),
	'the options of a connection, and the backup copies the connection settles, are not scrubbed; a companion\'s backup copy is'
);

ss_assert( false !== strpos( $rules['scrub_secrets']['desc'], '_knife_backup' ), 'the scrub rule says it empties backup copies' );
ss_assert( false !== stripos( $rules['scrub_secrets']['desc'], 'webhook' ), 'and webhook URLs' );
ss_assert( false !== stripos( $rules['scrub_secrets']['desc'], 'under a credential\'s name' ), 'and options beyond the named list' );
ss_assert( false !== stripos( $rules['scrub_secrets']['desc'], 'private keys' ), 'and private keys' );
ss_assert( false !== stripos( $rules['scrub_secrets']['desc'], 'named for a licence unless the list names them' ), 'and says which licence keys it skips' );
ss_assert( false === strpos( $rules['scrub_secrets']['desc'], 'Knife' ), 'without assuming the reader knows the tool that makes the copies' );

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/** No object cache in these tests. */
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}
}
if ( ! function_exists( 'wp_cache_flush' ) ) {
	/** No object cache in these tests. */
	function wp_cache_flush() {
		return true;
	}
}
if ( ! function_exists( 'maybe_serialize' ) ) {
	/** WordPress core's maybe_serialize(), for the values these tests store. */
	function maybe_serialize( $data ) {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches core.
	}
}

/**
 * The $wpdb calls the safety step makes on the options table. The options
 * live in the test bootstrap's in-memory store; each read copies them into
 * an in-memory SQLite table and runs the statement there, so the webhook
 * LIKE query executes instead of being matched as text.
 */
final class SS_Test_Options_Wpdb {
	/** @var string */
	public $options = 'wp_options';

	/** @var string */
	public $last_error = '';

	/** @var string[] Every statement read. */
	public $reads = array();

	/** @var string A statement containing this text fails. */
	public $fail_on = '';

	/**
	 * @param string $text Text for a LIKE pattern.
	 * @return string
	 */
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Fills %s placeholders in order; an array of arguments counts as the list.
	 *
	 * @param string $query   Statement with placeholders.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return (string) preg_replace_callback(
			'/%s/',
			function () use ( &$args ) {
				return "'" . str_replace( "'", "''", (string) array_shift( $args ) ) . "'";
			},
			$query
		);
	}

	/**
	 * @param string $sql SELECT on the options table.
	 * @return string[] First column.
	 */
	public function get_col( $sql ) {
		$this->reads[]    = $sql;
		$this->last_error = '';
		if ( '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on ) ) {
			$this->last_error = 'refused';
			return array();
		}
		$pdo       = $this->table();
		$statement = $pdo->query( $sql );
		if ( false === $statement ) {
			$this->last_error = implode( ' ', $pdo->errorInfo() );
			return array();
		}
		return $statement->fetchAll( PDO::FETCH_COLUMN, 0 );
	}

	/** @return PDO The options as a table. */
	private function table() {
		$pdo = new PDO( 'sqlite::memory:' );
		$pdo->exec( 'CREATE TABLE wp_options (option_name TEXT, option_value TEXT)' );
		$insert = $pdo->prepare( 'INSERT INTO wp_options VALUES (?, ?)' );
		foreach ( $GLOBALS['ss_test_options'] as $name => $value ) {
			$insert->execute( array( $name, (string) maybe_serialize( $value ) ) );
		}
		return $pdo;
	}

	/**
	 * Runs an UPDATE or DELETE (the job lease's) and writes back the options
	 * it changed.
	 *
	 * @param string $sql Statement.
	 * @return int|false Rows changed.
	 */
	public function query( $sql ) {
		$this->last_error = '';
		$pdo              = $this->table();
		$changed          = $pdo->exec( $sql );
		if ( false === $changed ) {
			$this->last_error = implode( ' ', $pdo->errorInfo() );
			return false;
		}
		$rows = $pdo->query( 'SELECT option_name, option_value FROM wp_options' );
		$rows = false === $rows ? array() : $rows->fetchAll( PDO::FETCH_KEY_PAIR );
		foreach ( $GLOBALS['ss_test_options'] as $name => $value ) {
			if ( ! isset( $rows[ $name ] ) ) {
				unset( $GLOBALS['ss_test_options'][ $name ] );
			} elseif ( (string) maybe_serialize( $value ) !== $rows[ $name ] ) {
				$GLOBALS['ss_test_options'][ $name ] = maybe_unserialize( $rows[ $name ] );
			}
		}
		return $changed;
	}

	/**
	 * @param string $table Table.
	 * @param array  $data  option_value => stored value.
	 * @param array  $where option_name => name.
	 * @return int Rows changed.
	 */
	public function update( $table, $data, $where ) {
		$value = $data['option_value'];
		$GLOBALS['ss_test_options'][ $where['option_name'] ] = is_string( $value ) && is_serialized( $value ) ? unserialize( $value ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reading back what the test stored.
		return 1;
	}
}

/**
 * Runs a private Safety method.
 *
 * @param string $method Method name.
 * @param mixed  ...$args Arguments.
 * @return mixed
 */
function ss_test_safety_call( $method, ...$args ) {
	$reflection = new ReflectionMethod( Safety::class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$reflection->setAccessible( true );
	}
	return $reflection->invokeArgs( null, $args );
}

/**
 * The options a sandbox runs on right after the swap from a live site that
 * is itself a staging clone.
 *
 * @return array
 */
function ss_test_scrub_store() {
	return array(
		'siteurl'                                          => 'https://sandbox.example',
		'sandbox_sync_token'                               => 'MadeUpToken0123456789',
		'blogname'                                         => 'Example',
		// Named by the list.
		'klaviyo_api_key'                                  => 'MadeUpKey0123456789',
		'newspack_ga4_info'                                => array(
			'measurement_id'              => 'G-MADEUP0',
			'measurement_protocol_secret' => 'MadeUp-Secret_0123456789',
		),
		'newspack_nextdoor_settings'                       => array(
			'client_id'        => 'madeup-client',
			'client_secret'    => 'MadeUpSecret0123456789',
			'access_token'     => 'MadeUpAccess0123456789',
			'refresh_token'    => 'MadeUpRefresh0123456789',
			'token_expires_at' => 1700000000,
			'page_id'          => '12345',
			'allowed_roles'    => array( 'administrator', 'editor' ),
		),
		'woocommerce_ppcp-gateway_settings_knife_backup'   => array(
			'enabled'       => 'yes',
			'client_secret' => 'MadeUpSecret0123456789',
			'title'         => 'PayPal',
		),
		// Judged on the value.
		'example_slack_webhook'                            => ss_test_hook( 'MadeUpMadeUp0000' ),
		'example_slack_bot_token'                          => ss_test_bot_token( '000000000000-MadeUpMadeUp0000' ),
		'example_oauth_token'                              => (object) array( 'access_token' => 'ya29.MadeUpMadeUp0123456789' ),
		'jetpack_active_modules_knife_backup'              => array( 'stats', 'publicize' ),
		'example_padded_hook'                              => '  ' . ss_test_hook( 'Padded0000' ),
		'example_mail_settings'                            => array( 'dkim' => "-----BEGIN PRIVATE KEY-----\nMadeUp0123\n-----END PRIVATE KEY-----" ),
		// Left alone.
		'example_cache_key'                                => 'd41d8cd98f00b204e9800998ecf8427e',
		'example_plugin_license_key'                       => '0123456789abcdef0123456789abcdef',
		'example_reset_token'                              => '86400',
		'_transient_example_hook'                          => ss_test_hook( 'Cached0000' ),
	);
}

ss_test_section( 'Safety: scrubbing the options table' );

$scrub_db_previous = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$scrub_db          = new SS_Test_Options_Wpdb();
$GLOBALS['wpdb']   = $scrub_db;

ss_test_reset_options();
$GLOBALS['ss_test_options'] = ss_test_scrub_store();
$scrub_db_result            = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), true );
$scrub_db_scrubbed          = is_array( $scrub_db_result ) ? $scrub_db_result : array();
sort( $scrub_db_scrubbed );
ss_assert_same(
	array( 'example_mail_settings', 'example_oauth_token', 'example_padded_hook', 'example_slack_bot_token', 'example_slack_webhook', 'jetpack_active_modules_knife_backup', 'klaviyo_api_key', 'newspack_ga4_info', 'newspack_nextdoor_settings', 'woocommerce_ppcp-gateway_settings_knife_backup' ),
	$scrub_db_scrubbed,
	'after options came from live: the named list, backup copies, credentials, webhook URLs (padded too) and private keys are scrubbed and listed'
);
ss_assert_same( '', get_option( 'example_slack_webhook' ), 'a webhook URL found by the query is emptied' );
ss_assert_same( '', get_option( 'example_oauth_token' ), 'a token stored as an object is emptied' );
ss_assert_same( array(), get_option( 'newspack_ga4_info' ), 'the GA4 info holds no secret any more' );
ss_assert_same(
	array(
		'client_id'        => 'madeup-client',
		'client_secret'    => '',
		'access_token'     => '',
		'refresh_token'    => '',
		'token_expires_at' => 0,
		'page_id'          => '12345',
		'allowed_roles'    => array( 'administrator', 'editor' ),
	),
	get_option( 'newspack_nextdoor_settings' ),
	'Nextdoor loses its credentials and keeps its other settings'
);
ss_assert_same(
	array(
		'enabled'       => '',
		'client_secret' => '',
		'title'         => 'PayPal',
	),
	get_option( 'woocommerce_ppcp-gateway_settings_knife_backup' ),
	'a backup copy gets its original\'s special case'
);
foreach ( array( 'siteurl', 'sandbox_sync_token', 'blogname', 'example_cache_key', 'example_plugin_license_key', 'example_reset_token', '_transient_example_hook' ) as $scrub_db_name ) {
	ss_assert_same( ss_test_scrub_store()[ $scrub_db_name ], get_option( $scrub_db_name ), "{$scrub_db_name} is left as it was" );
}
ss_assert( 1 === count( preg_grep( '/hooks\.slack\.com.*PRIVATE KEY/', $scrub_db->reads ) ), 'webhook URLs and private keys are found with one query' );
ss_assert_same( array(), get_option( 'example_mail_settings' ), 'a private key inside an array empties the option' );

// A second pass finds nothing left to remove, and lists nothing: the log
// names only the options whose value the rule changed.
$scrub_db_result = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), true );
ss_assert_same( array(), $scrub_db_result, 'options already emptied are not listed again' );
ss_test_reset_options();
$GLOBALS['ss_test_options'] = array(
	'siteurl'                     => 'https://sandbox.example',
	'klaviyo_api_key'             => '',
	'newspack_ga4_info'           => array(),
	'woocommerce_stripe_settings' => array(
		'testmode'   => 'yes',
		'enabled'    => '',
		'secret_key' => '',
		'title'      => 'Stripe',
	),
	'leadin_access_token'         => 'MadeUpToken0123456789',
);
$scrub_db_result = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), false );
ss_assert_same( array( 'leadin_access_token' ), $scrub_db_result, 'a named option that holds nothing, or a gateway already without credentials, is not listed' );

// A sync that brought no options from live: what is there is the sandbox's
// own, so only what the list names goes, as before.
ss_test_reset_options();
$GLOBALS['ss_test_options'] = ss_test_scrub_store();
$scrub_db->reads            = array();
$scrub_db_result            = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), false );
$scrub_db_scrubbed          = is_array( $scrub_db_result ) ? $scrub_db_result : array();
sort( $scrub_db_scrubbed );
ss_assert_same(
	array( 'klaviyo_api_key', 'newspack_ga4_info', 'newspack_nextdoor_settings', 'woocommerce_ppcp-gateway_settings_knife_backup' ),
	$scrub_db_scrubbed,
	'without options from live only the named list (and copies of it) is scrubbed'
);
foreach ( array( 'example_slack_webhook', 'example_slack_bot_token', 'example_oauth_token', 'jetpack_active_modules_knife_backup', 'example_padded_hook', 'example_mail_settings' ) as $scrub_db_name ) {
	// Loose comparison: a stored object is a copy, not the same instance.
	ss_assert( ss_test_scrub_store()[ $scrub_db_name ] == get_option( $scrub_db_name ), "{$scrub_db_name}, the sandbox's own, is left as it was" ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Objects compare by value.
}
ss_assert( array() === preg_grep( '/hooks\.slack\.com/', $scrub_db->reads ), 'and no webhook query runs' );

// Failed reads fail the step: going on would leave live's credentials.
ss_test_reset_options();
$GLOBALS['ss_test_options'] = ss_test_scrub_store();
$scrub_db->fail_on          = 'hooks.slack.com';
$scrub_db_result            = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), true );
ss_assert_same( 'scrub_read', is_wp_error( $scrub_db_result ) ? $scrub_db_result->get_error_code() : null, 'a failed webhook query fails the scrub' );
$scrub_db->fail_on = 'FROM wp_options';
$scrub_db_result   = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), false );
ss_assert_same( 'scrub_read', is_wp_error( $scrub_db_result ) ? $scrub_db_result->get_error_code() : null, 'so does a failed read of the option names' );
$scrub_db->fail_on = '';

// Exemptions come from the filter, with the built-in ones by default.
ss_test_reset_options();
$GLOBALS['ss_test_options'] = array(
	'siteurl'                     => 'https://sandbox.example',
	'newspack_gnp_storage_secret' => 'AbCdEfGhIjKlMnOpQrStUvWxYz012345',
	'example_service_api_key'     => 'MadeUpKey0123456789',
	'example_other_api_key'       => 'MadeUpKey0123456789',
);
$scrub_db_result = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), true );
ss_assert_same( array( 'example_service_api_key', 'example_other_api_key' ), $scrub_db_result, 'the built-in exemption holds without a filter' );
$GLOBALS['ss_test_options']['example_service_api_key'] = 'MadeUpKey0123456789';
$GLOBALS['ss_test_options']['example_other_api_key']   = 'MadeUpKey0123456789';
$GLOBALS['ss_test_filters']['sandbox_sync_scrub_keep'] = function ( $keep ) {
	$keep[] = 'example_service_*';
	return $keep;
};
$scrub_db_result = ss_test_safety_call( 'scrub_options', Safety::SCRUB_OPTION_PATTERNS, array(), true );
unset( $GLOBALS['ss_test_filters']['sandbox_sync_scrub_keep'] );
ss_assert_same( array( 'example_other_api_key' ), $scrub_db_result, 'the sandbox_sync_scrub_keep filter exempts more options' );
ss_assert_same( 'MadeUpKey0123456789', get_option( 'example_service_api_key' ), 'and they keep their value' );

// Whether the options came from live, as the safety step reads it from the
// job: the swap's mapping, which the release before this one writes too.
$scrub_job_swapped = array(
	'manifest' => array( 'site' => array( 'prefix' => 'live_' ) ),
	'db_swap'  => array(
		'state'   => 'active',
		'mapping' => array(
			'live_options' => array( 'target' => 'wp_options' ),
			'live_posts'   => array( 'target' => 'wp_posts' ),
		),
	),
);
$scrub_job_posts_only = $scrub_job_swapped;
unset( $scrub_job_posts_only['db_swap']['mapping']['live_options'] );
$scrub_job_files_only            = $scrub_job_swapped;
$scrub_job_files_only['db_swap'] = null;
ss_assert( \SandboxSync\Sync_Runner::options_came_from_live( $scrub_job_swapped ), 'a swap that replaced the options table: from live' );
ss_assert( ! \SandboxSync\Sync_Runner::options_came_from_live( $scrub_job_posts_only ), 'a swap without the options table: the sandbox\'s own' );
ss_assert( ! \SandboxSync\Sync_Runner::options_came_from_live( $scrub_job_files_only ), 'a sync without the database: the sandbox\'s own' );
ss_assert( ! \SandboxSync\Sync_Runner::options_came_from_live( array() ), 'a job without a manifest: the sandbox\'s own' );

// And what the safety step hands to the rules.
$scrub_context = new ReflectionMethod( \SandboxSync\Sync_Runner::class, 'safety_context' );
if ( PHP_VERSION_ID < 80100 ) {
	$scrub_context->setAccessible( true );
}
foreach ( array( true => $scrub_job_swapped, false => $scrub_job_files_only ) as $scrub_expected => $scrub_job ) {
	$scrub_job['connections'] = array( 'esp' => 'kept' );
	$scrub_job_context        = $scrub_context->invoke( null, $scrub_job, array( 'esp' ) );
	ss_assert_same( (bool) $scrub_expected, $scrub_job_context['options_replaced'], $scrub_expected ? 'the safety step tells the rules the options came from live' : 'and that they did not' );
	ss_assert_same(
		array(
			'ticked'   => array( 'esp' ),
			'outcomes' => array( 'esp' => 'kept' ),
		),
		$scrub_job_context['connections'],
		'with the connections'
	);
}

// The rule as a sync runs it: the safety step itself, from wp-admin and
// the CLI alike, with a job whose swap did or did not replace the options.
$scrub_step = new ReflectionMethod( \SandboxSync\Sync_Runner::class, 'step_safety' );
if ( PHP_VERSION_ID < 80100 ) {
	$scrub_step->setAccessible( true );
}
foreach ( array( 'swapped' => $scrub_job_swapped, 'posts only' => $scrub_job_posts_only, 'files only' => $scrub_job_files_only ) as $scrub_case => $scrub_step_job ) {
	ss_test_reset_options();
	$GLOBALS['ss_test_options'] = ss_test_scrub_store();
	ss_assert_same( true, \SandboxSync\Job::acquire_slice_lock( 'scrub-step-job' ), "safety step ({$scrub_case}): the test worker holds the lease" );
	$scrub_step_job += array(
		'id'          => 'scrub-step-job',
		'user_id'     => 1,
		'log'         => array(),
		'options'     => array( 'safety' => array( 'scrub_secrets' ) ),
		'connections' => array(),
	);
	$scrub_step_result = $scrub_step->invokeArgs( null, array( &$scrub_step_job ) );
	ss_assert( ! is_wp_error( $scrub_step_result ), "safety step ({$scrub_case}) runs" );
	$scrub_from_live = 'swapped' === $scrub_case;
	ss_assert_same( $scrub_from_live ? '' : ss_test_hook( 'MadeUpMadeUp0000' ), get_option( 'example_slack_webhook' ), $scrub_from_live ? 'a swap that replaced the options table: the step judges them on their value' : "{$scrub_case}: the step leaves the sandbox's own values alone" );
	ss_assert_same( '', get_option( 'klaviyo_api_key' ), "{$scrub_case}: the named list is scrubbed either way" );
	\SandboxSync\Job::release_slice_lock();
}

ss_test_section( 'Safety: erasing the backup copies of connection options' );

ss_test_reset_options();
$GLOBALS['ss_test_options'] = array(
	'siteurl'                                             => 'https://sandbox.example',
	// The sandbox's own ESP, kept.
	'newspack_newsletters_mailchimp_api_key'              => 'MadeUpSandboxKey0123-us1',
	'newspack_newsletters_service_provider'               => 'mailchimp',
	// Backup copies of connection options.
	'newspack_newsletters_mailchimp_api_key_knife_backup' => 'MadeUpLiveKey0123-us1',
	'newspack_newsletters_active_campaign_key_knife_backup' => 'MadeUpLiveKey0123',
	'jetpack_secrets_knife_backup'                        => array( 'registration' => 'MadeUp0123' ),
	'jetpack_private_options_knife_backup'                => array( 'blog_token' => 'MadeUp.0123' ),
	'newspack_manager_api_key_knife_backup'               => 'MadeUpHubKey0123',
	'apple_news_settings_knife_backup'                    => array(
		'api_key'   => 'MadeUpKey0123',
		'body_font' => 'Georgia',
	),
	// Not a connection's.
	'jetpack_active_modules_knife_backup'                 => array( 'stats' ),
);
$scrub_db_connections = ss_test_safety_call(
	'apply_connections',
	array(
		'jetpack'    => \SandboxSync\Connections::ERASED,
		'apple-news' => \SandboxSync\Connections::ERASED,
		'esp'        => \SandboxSync\Connections::KEPT,
		'stripe'     => \SandboxSync\Connections::NONE,
		'manager'    => \SandboxSync\Connections::ERASED,
	)
);
ss_assert( is_array( $scrub_db_connections ), 'the connections are settled' );
$scrub_db_backups = is_array( $scrub_db_connections ) ? $scrub_db_connections['backups'] : array();
sort( $scrub_db_backups );
ss_assert_same(
	array( 'apple_news_settings_knife_backup', 'jetpack_private_options_knife_backup', 'jetpack_secrets_knife_backup', 'newspack_manager_api_key_knife_backup', 'newspack_newsletters_active_campaign_key_knife_backup', 'newspack_newsletters_mailchimp_api_key_knife_backup' ),
	$scrub_db_backups,
	'the backup copies erased with the connections are reported, for the job log'
);
ss_assert( is_array( $scrub_db_connections ) && array() === array_diff( $scrub_db_backups, $scrub_db_connections['settled'] ), 'and the scrub leaves them alone afterwards' );
ss_assert_same( 'MadeUpSandboxKey0123-us1', get_option( 'newspack_newsletters_mailchimp_api_key' ), 'a kept connection keeps its own options' );
ss_assert_same( 'mailchimp', get_option( 'newspack_newsletters_service_provider' ), 'all of them' );
ss_assert_same( '', get_option( 'newspack_newsletters_mailchimp_api_key_knife_backup' ), 'its backup copy is emptied all the same, as an erase empties the original' );
ss_assert_same( false, get_option( 'newspack_newsletters_active_campaign_key_knife_backup' ), 'and deleted where an erase deletes the original' );
ss_assert_same( false, get_option( 'jetpack_secrets_knife_backup' ), 'the copy of what Jetpack always deletes is deleted' );
ss_assert_same( false, get_option( 'jetpack_private_options_knife_backup' ), 'so is the copy of an erased Jetpack option' );
ss_assert_same( false, get_option( 'newspack_manager_api_key_knife_backup' ), 'and of the hub key' );
ss_assert_same(
	array(
		'api_key'   => '',
		'body_font' => 'Georgia',
	),
	get_option( 'apple_news_settings_knife_backup' ),
	'the Apple News copy loses its credentials like the original'
);
ss_assert_same( array( 'stats' ), get_option( 'jetpack_active_modules_knife_backup' ), 'a copy of another option is left to the scrub rule' );

// The next sync finds the copies already erased: nothing to report.
$GLOBALS['ss_test_options']['newspack_manager_api_key_knife_backup'] = '';
$scrub_db_connections = ss_test_safety_call(
	'apply_connections',
	array(
		'jetpack'    => \SandboxSync\Connections::ERASED,
		'apple-news' => \SandboxSync\Connections::ERASED,
		'esp'        => \SandboxSync\Connections::KEPT,
		'stripe'     => \SandboxSync\Connections::NONE,
		'manager'    => \SandboxSync\Connections::ERASED,
	)
);
ss_assert_same( array(), is_array( $scrub_db_connections ) ? $scrub_db_connections['backups'] : null, 'copies that hold nothing any more, emptied or deleted, are not reported again' );
ss_assert_same( false, get_option( 'newspack_manager_api_key_knife_backup' ), 'an empty copy of a deleted option is still deleted' );

$GLOBALS['wpdb'] = $scrub_db_previous;
ss_test_reset_options();
