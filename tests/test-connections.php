<?php
/** Sandbox connections: which ones a sync keeps, erases, spares and opens. */

use SandboxSync\Connections;
use SandboxSync\Safety;

ss_test_section( 'Connections: registry, selection and record' );

ss_test_reset_options();
ss_assert_same( array( 'jetpack', 'apple-news', 'esp', 'stripe', 'manager' ), Connections::keys(), 'the five connections, in display order' );
ss_assert_same( Connections::keys(), Connections::clean_selection( null ), 'a job without the option keeps all five' );
ss_assert_same( array( 'jetpack', 'stripe' ), Connections::clean_selection( array( 'stripe', 'nope', 'jetpack', 'stripe' ) ), 'only known keys, once each, in registry order' );
ss_assert_same( array(), Connections::clean_selection( array() ), 'an empty list keeps none' );
ss_assert_same( 'Newsletter ESP', Connections::label( 'esp' ), 'a connection has a label' );
ss_assert_same( 'nope', Connections::label( 'nope' ), 'an unknown key is its own label' );

update_option(
	Connections::OPT_STATE,
	array(
		'_host'   => 'example.com',
		'jetpack' => 'kept',
		'esp'     => 'bogus',
		'nope'    => 'kept',
		'stripe'  => array(),
	)
);
ss_assert_same( array( 'jetpack' => 'kept' ), Connections::record(), 'only valid entries count as decided before' );
update_option( Connections::OPT_STATE, 'garbage' );
ss_assert_same( array(), Connections::record(), 'a record that is no array is no record' );
ss_test_reset_options();
ss_assert_same( array(), Connections::record(), 'no record yet is an empty record' );

// The record belongs to one site. A copy of this database serving another
// host is a new sandbox: nothing has been decided there yet.
update_option(
	Connections::OPT_STATE,
	array(
		'_host'   => 'other.example',
		'jetpack' => 'kept',
	)
);
ss_assert_same( array(), Connections::record(), 'a record written on another host is no record here' );
update_option( Connections::OPT_STATE, array( 'jetpack' => 'kept' ) );
ss_assert_same( array(), Connections::record(), 'neither is a record that names no host' );
ss_assert_same( 'example.com', Connections::site_host(), 'the host is the one this site answers on' );

$connection_stored = Connections::state_to_store(
	array(
		'jetpack' => 'kept',
		'esp'     => 'not-an-outcome',
		'nope'    => 'kept',
	)
);
ss_assert_same(
	array(
		'jetpack' => 'kept',
		'_host'   => 'example.com',
	),
	$connection_stored,
	'what is stored: the outcome of each known connection and the host, nothing else'
);
update_option( Connections::OPT_STATE, $connection_stored );
ss_assert_same( array( 'jetpack' => 'kept' ), Connections::record(), 'and it reads back' );
ss_test_reset_options();

$connection_names = array(
	'jetpack_options',
	'newspack_integration_settings_esp_mailchimp_audience_id',
	'newspack_newsletters_lists',
	'newspack_mailchimp_api_key',
	'newspack_integration_settings_beehiiv_api_key',
	'newspack_integration_outgoing_fields_beehiiv',
	'newspack_integration_settings_example_api_key',
	'blogname',
);
ss_assert_same(
	array( 'newspack_integration_outgoing_fields_beehiiv', 'newspack_integration_settings_beehiiv_api_key', 'newspack_integration_settings_esp_mailchimp_audience_id', 'newspack_mailchimp_api_key', 'newspack_newsletters_lists' ),
	Connections::option_names( 'esp', $connection_names ),
	'the ESP unit: exact names, patterns and companions, sorted, with the list choices Reader Activation keeps for the account'
);
ss_assert_same(
	array( 'newspack_integration_settings_beehiiv_api_key', 'newspack_mailchimp_api_key', 'newspack_newsletters_lists' ),
	Connections::option_names( 'esp', $connection_names, false ),
	'without companions: what an erase touches'
);
ss_assert_same( array( 'jetpack_options' ), Connections::option_names( 'jetpack', $connection_names ), 'a unit only lists the options that exist' );
ss_assert_same( array(), Connections::option_names( 'nope', $connection_names ), 'an unknown connection has no options' );
foreach ( Connections::registry() as $connection_key => $connection ) {
	foreach ( array( 'label', 'help', 'exact', 'patterns', 'companions', 'companion_patterns', 'always_delete', 'plugins', 'origins' ) as $connection_field ) {
		ss_assert( array_key_exists( $connection_field, $connection ), "the {$connection_key} entry has its {$connection_field}" );
	}
	foreach ( $connection['plugins'] as $connection_plugin ) {
		ss_assert( 1 === preg_match( '#^[a-z0-9-]+/[a-z0-9-]+\.php$#', $connection_plugin ), "the {$connection_key} plugin is named by exact file, not by pattern" );
	}
	foreach ( $connection['origins'] as $connection_origin ) {
		ss_assert( 0 === strpos( $connection_origin, 'https://' ), "the {$connection_key} service is only reached over https" );
	}
}

ss_test_section( 'Connections: Knife backup copies' );

$connection_backups = array(
	'jetpack_options',
	'jetpack_secrets_knife_backup',
	'jetpack_private_options_knife_backup',
	'jetpack_active_modules_knife_backup',
	'newspack_manager_api_key_knife_backup',
	'newspack_manager_last_request_knife_backup',
	'newspack_manager_request_domain_knife_backup',
	'newspack_manager_data_report_last_run_knife_backup',
	'newspack_newsletters_mailchimp_api_key',
	'newspack_newsletters_mailchimp_api_key_knife_backup',
	'newspack_newsletters_active_campaign_key_knife_backup',
	'newspack_reader_activation_mailchimp_audience_id_knife_backup',
	'apple_news_settings_knife_backup',
	'woocommerce_stripe_settings_knife_backup',
);
ss_assert_same( array( 'jetpack_options' ), Connections::option_names( 'jetpack', $connection_backups ), 'a backup copy is not part of a connection: a kept connection does not carry it' );
ss_assert_same( array( 'newspack_newsletters_mailchimp_api_key' ), Connections::option_names( 'esp', $connection_backups ), 'not even where a pattern of the connection matches its name' );
ss_assert_same(
	array( 'jetpack_private_options_knife_backup', 'jetpack_secrets_knife_backup' ),
	Connections::backup_names( 'jetpack', $connection_backups ),
	'the backup copies of a connection: of its options and of what it always deletes, not of other options with the same prefix'
);
ss_assert_same(
	array( 'newspack_manager_api_key_knife_backup', 'newspack_manager_last_request_knife_backup', 'newspack_manager_request_domain_knife_backup' ),
	Connections::backup_names( 'manager', $connection_backups ),
	'the hub key\'s copies'
);
ss_assert_same(
	array( 'newspack_newsletters_active_campaign_key_knife_backup', 'newspack_newsletters_mailchimp_api_key_knife_backup' ),
	Connections::backup_names( 'esp', $connection_backups ),
	'the ESP\'s copies, by pattern as well, without those of the list choices it keeps with the account'
);
ss_assert_same( array(), Connections::backup_names( 'nope', $connection_backups ), 'an unknown connection has no backup copies' );

// Erased as the original is, whatever the outcome: a backup copy on a
// sandbox is a copy of what a clone held, which is live's.
ss_assert_same( null, Connections::backup_value( 'jetpack', 'jetpack_secrets_knife_backup', array( 'x' => 'y' ) ), 'the copy of an option a connection always deletes is deleted' );
ss_assert_same( null, Connections::backup_value( 'manager', 'newspack_manager_api_key_knife_backup', 'MadeUpKey' ), 'the copy of a deleted option is deleted' );
ss_assert_same( null, Connections::backup_value( 'esp', 'newspack_newsletters_active_campaign_key_knife_backup', 'MadeUpKey' ), 'the copy of an ESP key the erase deletes is deleted' );
ss_assert_same( '', Connections::backup_value( 'esp', 'newspack_newsletters_mailchimp_api_key_knife_backup', 'MadeUpKey' ), 'the copy of an ESP key the erase empties is emptied' );
ss_assert_same(
	array(
		'api_key'   => '',
		'body_font' => 'Georgia',
	),
	Connections::backup_value(
		'apple-news',
		'apple_news_settings_knife_backup',
		array(
			'api_key'   => 'MadeUpKey',
			'body_font' => 'Georgia',
		)
	),
	'the copy of the Apple News settings loses its credentials like the original'
);
ss_assert_same(
	Connections::erased_value( 'stripe', 'woocommerce_stripe_settings', array( 'secret_key' => 'sk_live_madeup', 'testmode' => 'no', 'enabled' => 'yes' ) ),
	Connections::backup_value( 'stripe', 'woocommerce_stripe_settings_knife_backup', array( 'secret_key' => 'sk_live_madeup', 'testmode' => 'no', 'enabled' => 'yes' ) ),
	'the copy of the Stripe settings is erased like the original'
);

ss_test_section( 'Connections: what a sync does with a connection' );

$manager_own  = array( 'newspack_manager_api_key' => 'sandbox-key' );
$manager_live = array( 'newspack_manager_api_key' => 'live-key' );
ss_assert_same( 'erased', Connections::decide( 'manager', false, true, $manager_own, $manager_live ), 'not ticked: erased' );
ss_assert_same( 'erased', Connections::decide( 'manager', false, false, $manager_own, null ), 'not ticked comes before everything else' );
ss_assert_same( 'erased_first_sync', Connections::decide( 'manager', true, false, $manager_own, $manager_live ), 'never decided before: erased, whatever the sandbox has' );
ss_assert_same( 'none', Connections::decide( 'manager', true, false, array(), $manager_live ), 'never decided before and nothing on the sandbox: nothing was lost, so nothing is reported as erased' );
ss_assert_same( 'erased', Connections::decide( 'manager', false, false, array(), $manager_live ), 'not ticked is erased even with nothing on the sandbox: that is what was asked' );
ss_assert_same( 'none', Connections::decide( 'manager', true, true, array(), $manager_live ), 'no credentials on the sandbox: nothing to keep' );
ss_assert_same( 'none', Connections::decide( 'manager', true, true, array( 'newspack_manager_api_key' => '  ' ), $manager_live ), 'a blank value is no credential' );
ss_assert_same( 'erased_same_as_live', Connections::decide( 'manager', true, true, $manager_live, $manager_live ), 'the same key as live: erased' );
ss_assert_same( 'kept', Connections::decide( 'manager', true, true, $manager_own, $manager_live ), 'the sandbox\'s own: kept' );
ss_assert_same( 'kept', Connections::decide( 'manager', true, true, $manager_own, array() ), 'live has none: what the sandbox has is its own' );

// A sync that brings no live options has nothing to compare with.
ss_assert_same( 'kept', Connections::decide( 'manager', true, true, $manager_own, null ), 'without live\'s options, the sandbox\'s credentials are left as they are' );
ss_assert_same( 'none', Connections::decide( 'manager', true, true, array(), null ), 'without live\'s options and without credentials there is nothing to keep' );
ss_assert_same( 'erased_first_sync', Connections::decide( 'manager', true, false, $manager_own, null ), 'the first-sync rule holds for a sync that brings no live options' );

$stripe_settings = static function ( $settings ) {
	return array( 'woocommerce_stripe_settings' => $settings );
};
$stripe_on_live  = $stripe_settings(
	array(
		'testmode'        => 'no',
		'test_secret_key' => 'sk_test_shared',
		'secret_key'      => 'sk_live_shared',
	)
);
ss_assert_same(
	'kept',
	Connections::decide(
		'stripe',
		true,
		true,
		$stripe_settings(
			array(
				'testmode'        => 'yes',
				'test_secret_key' => 'sk_test_shared',
				'secret_key'      => 'sk_live_shared',
			)
		),
		$stripe_on_live
	),
	'Stripe in test mode is kept although its keys are the ones live has saved'
);
ss_assert_same(
	'kept_off',
	Connections::decide(
		'stripe',
		true,
		true,
		$stripe_settings(
			array(
				'testmode'   => 'no',
				'secret_key' => 'sk_live_other',
			)
		),
		$stripe_on_live
	),
	'Stripe outside test mode with a key of its own is kept, switched off'
);
ss_assert_same( 'erased_same_as_live', Connections::decide( 'stripe', true, true, $stripe_on_live, $stripe_on_live ), 'Stripe outside test mode with live\'s live key is erased' );
ss_assert_same( 'kept_off', Connections::decide( 'stripe', true, true, $stripe_on_live, null ), 'Stripe outside test mode stays switched off when there is nothing to compare with' );
ss_assert_same( 'kept_off', Connections::decide( 'stripe', true, true, $stripe_settings( array( 'test_secret_key' => 'sk_test_x' ) ), null ), 'only an explicit test mode counts as test mode' );
ss_assert_same( 'none', Connections::decide( 'stripe', true, true, $stripe_settings( array( 'testmode' => 'yes' ) ), null ), 'Stripe settings without any key are no connection' );

$jetpack_values = static function ( $id, $token ) {
	return array(
		'jetpack_options'         => array( 'id' => $id ),
		'jetpack_private_options' => array( 'blog_token' => $token ),
	);
};
ss_assert_same( 'kept', Connections::decide( 'jetpack', true, true, $jetpack_values( 222, 'sandbox.token' ), $jetpack_values( 111, 'live.token' ) ), 'Jetpack connected as another site: kept' );
ss_assert_same( 'erased_same_as_live', Connections::decide( 'jetpack', true, true, $jetpack_values( 111, 'other.token' ), $jetpack_values( '111', 'live.token' ) ), 'Jetpack with live\'s site ID, as a number or a string: erased' );
ss_assert_same( 'none', Connections::decide( 'jetpack', true, true, $jetpack_values( 222, '' ), null ), 'Jetpack without a site token is not connected' );
ss_assert_same( 'none', Connections::decide( 'jetpack', true, true, $jetpack_values( 0, 'sandbox.token' ), null ), 'Jetpack without a site ID is not connected' );

$apple_values = static function ( $settings ) {
	return array( 'apple_news_settings' => $settings );
};
$apple_on_live = $apple_values(
	array(
		'api_key'     => 'live-key',
		'api_secret'  => 'live-secret',
		'api_channel' => 'live-channel',
	)
);
ss_assert_same(
	'kept',
	Connections::decide(
		'apple-news',
		true,
		true,
		$apple_values(
			array(
				'api_key'     => 'test-key',
				'api_secret'  => 'test-secret',
				'api_channel' => 'test-channel',
			)
		),
		$apple_on_live
	),
	'Apple News with a channel and key of its own: kept'
);
ss_assert_same(
	'erased_same_as_live',
	Connections::decide(
		'apple-news',
		true,
		true,
		$apple_values(
			array(
				'api_key'     => 'another-key',
				'api_secret'  => 'another-secret',
				'api_channel' => 'live-channel',
			)
		),
		$apple_on_live
	),
	'Apple News with live\'s channel under another key: erased'
);
ss_assert_same( 'kept', Connections::decide( 'apple-news', true, true, $apple_values( array( 'api_config_file_input' => '{"channel_id":"test"}' ) ), $apple_on_live ), 'Apple News set up from a configuration file only counts as connected' );
ss_assert_same( 'none', Connections::decide( 'apple-news', true, true, $apple_values( array( 'api_channel' => 'test-channel' ) ), $apple_on_live ), 'an Apple News channel without a key is no connection' );

ss_assert_same( 'kept', Connections::decide( 'esp', true, true, array( 'newspack_mailchimp_api_key' => 'test-us1' ), array( 'newspack_mailchimp_api_key' => 'live-us2' ) ), 'another Mailchimp key: kept' );
ss_assert_same( 'erased_same_as_live', Connections::decide( 'esp', true, true, array( 'newspack_mailchimp_api_key' => ' live-us2 ' ), array( 'newspack_mailchimp_api_key' => 'live-us2' ) ), 'live\'s Mailchimp key: erased' );
ss_assert_same(
	'erased_same_as_live',
	Connections::decide(
		'esp',
		true,
		true,
		array(
			'newspack_newsletters_active_campaign_key' => 'second-key',
			'newspack_newsletters_active_campaign_url' => 'https://Account.api-us1.com/',
		),
		array(
			'newspack_newsletters_active_campaign_key' => 'first-key',
			'newspack_newsletters_active_campaign_url' => 'https://account.api-us1.com',
		)
	),
	'a second key on live\'s ActiveCampaign account is caught by the account URL, whatever its case or trailing slash'
);
ss_assert_same(
	'erased_same_as_live',
	Connections::decide(
		'esp',
		true,
		true,
		array(
			'newspack_integration_settings_beehiiv_api_key' => 'second-key',
			'newspack_integration_settings_beehiiv_publication_id' => 'pub_live',
		),
		array(
			'newspack_integration_settings_beehiiv_api_key' => 'first-key',
			'newspack_integration_settings_beehiiv_publication_id' => 'pub_live',
		)
	),
	'a second key on live\'s beehiiv publication is caught by the publication ID'
);
ss_assert_same(
	'kept',
	Connections::decide(
		'esp',
		true,
		true,
		array(
			'newspack_integration_settings_beehiiv_api_key' => 'test-key',
			'newspack_integration_settings_beehiiv_publication_id' => 'pub_test',
		),
		array(
			'newspack_integration_settings_beehiiv_api_key' => 'live-key',
			'newspack_integration_settings_beehiiv_publication_id' => 'pub_live',
			'newspack_mailchimp_api_key' => 'live-us2',
		)
	),
	'beehiiv on a test publication: kept, whatever else live uses'
);
ss_assert_same( 'none', Connections::decide( 'esp', true, true, array( 'newspack_newsletters_active_campaign_url' => 'https://account.api-us1.com' ), null ), 'an account URL without a key is no connection' );
ss_assert_same(
	'erased_same_as_live',
	Connections::decide( 'esp', true, true, array( 'newspack_mailchimp_api_key' => 'live-us2' ), array( 'newspack_newsletters_mailchimp_api_key' => 'live-us2' ) ),
	'live\'s Mailchimp key is recognised under the older option name live may still hold it in'
);
ss_assert_same(
	'erased_same_as_live',
	Connections::decide(
		'esp',
		true,
		true,
		array(
			'newspack_integration_settings_activecampaign_api_key' => 'second-key',
			'newspack_integration_settings_activecampaign_api_url' => 'https://ACCOUNT.api-us1.com/api/3',
		),
		array(
			'newspack_newsletters_active_campaign_key' => 'first-key',
			'newspack_newsletters_active_campaign_url' => 'account.api-us1.com',
		)
	),
	'one ActiveCampaign account is recognised by its host, whichever of the two places stores it and however the URL is written'
);

// A sync that brings no live options has nothing to compare with: a
// connection decided before is left as it is.
ss_assert_same( 'kept', Connections::decide( 'esp', true, true, array( 'newspack_mailchimp_api_key' => 'live-us2' ), null ), 'without live\'s options a connection decided before is kept as it is' );
ss_assert_same( 'kept', Connections::decide( 'manager', true, true, $manager_live, null ), 'the same holds for the hub key' );

// Values that are not what their plugin stores must not warn or count.
ss_assert_same(
	'none',
	Connections::decide(
		'jetpack',
		true,
		true,
		array(
			'jetpack_options'         => false,
			'jetpack_private_options' => 'not-an-array',
		),
		null
	),
	'Jetpack options that are no arrays are no connection'
);
ss_assert_same( 'none', Connections::decide( 'apple-news', true, true, $apple_values( '' ), $apple_on_live ), 'Apple News settings that are an empty string are no connection' );
ss_assert_same( 'none', Connections::decide( 'stripe', true, true, $stripe_settings( 'a-string' ), $stripe_on_live ), 'Stripe settings that are a string are no connection' );
ss_assert_same( 'none', Connections::decide( 'esp', true, true, array( 'newspack_mailchimp_api_key' => array( 'nested' ) ), null ), 'a credential that is an array is no credential' );
ss_assert_same( 'none', Connections::decide( 'nope', true, true, $manager_own, null ), 'an unknown connection has nothing to keep' );

ss_assert_same(
	array(
		'jetpack'    => 'none',
		'apple-news' => 'erased',
		'esp'        => 'erased',
		'stripe'     => 'erased',
		'manager'    => 'kept',
	),
	Connections::decide_all( array( 'jetpack', 'manager' ), array( 'manager' => 'none' ), $manager_own, null ),
	'every connection gets an outcome: ticked ones by the record and what the sandbox has, the others erased'
);
ss_assert_same(
	'erased_first_sync',
	Connections::decide_all( array( 'manager' ), array(), $manager_own, null )['manager'],
	'a ticked connection the record does not have, with credentials on the sandbox, is erased once'
);

ss_assert( Connections::is_erased( 'erased' ) && Connections::is_erased( 'erased_first_sync' ) && Connections::is_erased( 'erased_same_as_live' ) && Connections::is_erased( 'none' ), 'every outcome but the two kept ones leaves no settings behind' );
ss_assert( ! Connections::is_erased( 'kept' ) && ! Connections::is_erased( 'kept_off' ), 'kept settings are not erased' );
ss_assert( Connections::protects( 'kept' ) && Connections::protects( 'kept_off' ) && ! Connections::protects( 'none' ) && ! Connections::protects( 'erased' ), 'kept and kept-off settings are protected from the scrubs' );
ss_assert( Connections::is_erased( 'something-else' ) && ! Connections::protects( 'something-else' ), 'an unknown outcome protects nothing' );

ss_test_reset_options();
update_option( 'newspack_manager_api_key', 'stored-key' );
update_option( 'woocommerce_stripe_settings', array( 'testmode' => 'yes' ) );
$connection_current = Connections::current_values();
ss_assert_same( 'stored-key', $connection_current['newspack_manager_api_key'] ?? null, 'the current values are read from this site\'s options' );
ss_assert_same( array( 'testmode' => 'yes' ), $connection_current['woocommerce_stripe_settings'] ?? null, 'arrays are read as arrays' );
ss_assert( ! array_key_exists( 'jetpack_options', $connection_current ), 'an option that does not exist is left out' );
ss_test_reset_options();
foreach ( Connections::keys() as $connection_key ) {
	ss_assert( array() !== Connections::identity_names( $connection_key ), "the {$connection_key} connection names the options its outcome is decided from" );
}

ss_test_section( 'Connections: erased and kept values' );

ss_assert_same( null, Connections::erased_value( 'jetpack', 'jetpack_private_options', array( 'blog_token' => 'a.b' ) ), 'an erased Jetpack option is deleted' );
ss_assert_same( null, Connections::erased_value( 'jetpack', 'jetpack_secrets', array( 'x' => 'y' ) ), 'Jetpack\'s registration secrets are deleted too' );
ss_assert_same( null, Connections::erased_value( 'manager', 'newspack_manager_api_key', 'key' ), 'an erased hub key is deleted' );

$apple_erased = Connections::erased_value(
	'apple-news',
	'apple_news_settings',
	array(
		'api_key'               => 'k',
		'api_secret'            => 's',
		'api_channel'           => 'c',
		'api_config_file'       => 'file',
		'api_config_file_input' => 'pasted',
		'api_autosync'          => 'yes',
		'body_font'             => 'Georgia',
	)
);
ss_assert_same(
	array(
		'api_key'               => '',
		'api_secret'            => '',
		'api_channel'           => '',
		'api_config_file'       => '',
		'api_config_file_input' => '',
		'api_autosync'          => 'yes',
		'body_font'             => 'Georgia',
	),
	$apple_erased,
	'erased Apple News settings lose the channel, key, secret and configuration file, and keep the rest'
);
ss_assert_same( '', Connections::erased_value( 'apple-news', 'apple_news_settings', 'not-an-array' ), 'Apple News settings that are no array are emptied' );

$stripe_full   = array(
	'enabled'              => 'yes',
	'testmode'             => 'no',
	'title'                => 'Card',
	'publishable_key'      => 'pk_live_1',
	'secret_key'           => 'sk_live_1',
	'webhook_secret'       => 'whsec_live',
	'refresh_token'        => 'rt_live',
	'webhook_data'         => array(
		'id'     => 'we_1',
		'secret' => 'whsec_live',
	),
	'test_publishable_key' => 'pk_test_1',
	'test_secret_key'      => 'sk_test_1',
	'test_webhook_secret'  => 'whsec_test',
	'test_refresh_token'   => 'rt_test',
	'test_webhook_data'    => array(
		'id'     => 'we_2',
		'secret' => 'whsec_test',
	),
	'future_api_key'       => 'unknown-to-this-release',
);
$stripe_erased = Connections::erased_value( 'stripe', 'woocommerce_stripe_settings', $stripe_full );
ss_assert_same( 'yes', $stripe_erased['testmode'] ?? null, 'erased Stripe settings are forced into test mode' );
ss_assert_same( '', $stripe_erased['enabled'] ?? null, 'the erased gateway is disabled' );
ss_assert_same( 'Card', $stripe_erased['title'] ?? null, 'settings that are no credentials stay' );
ss_assert_same( array(), $stripe_erased['webhook_data'] ?? null, 'stored webhook data is emptied' );
ss_assert_same( array(), $stripe_erased['test_webhook_data'] ?? null, 'test-mode webhook data too' );
$stripe_left = array();
foreach ( (array) $stripe_erased as $stripe_field => $stripe_value ) {
	if ( 1 === preg_match( '/(_key|_secret|_token)$/', $stripe_field ) && '' !== $stripe_value ) {
		$stripe_left[] = $stripe_field;
	}
}
ss_assert_same( array(), $stripe_left, 'no key, secret or token survives an erase, in either mode, including ones this release does not know' );
ss_assert_same( array(), Connections::erased_value( 'stripe', 'woocommerce_stripe_api_settings', array( 'secret_key' => 'x' ) ), 'the legacy Stripe options are emptied whole' );
ss_assert_same( '', Connections::erased_value( 'stripe', 'woocommerce_stripe_settings', 'a-string' ), 'Stripe settings that are no array are emptied' );

ss_assert_same( null, Connections::erased_value( 'esp', 'newspack_mailchimp_api_key', 'key-us1' ), 'ESP keys the newsletter rule deleted are still deleted' );
ss_assert_same( 'manual', Connections::erased_value( 'esp', 'newspack_newsletters_service_provider', 'mailchimp' ), 'the erased provider becomes manual' );
ss_assert_same( '', Connections::erased_value( 'esp', 'newspack_integration_settings_beehiiv_api_key', 'key' ), 'other ESP options are emptied' );
ss_assert_same( array(), Connections::erased_value( 'esp', 'newspack_newsletters_lists', array( 'a' ) ), 'ESP options that are arrays become empty arrays' );

$stripe_kept = Connections::kept_value( 'stripe', 'kept', 'woocommerce_stripe_settings', $stripe_full );
ss_assert_same( 'sk_test_1', $stripe_kept['test_secret_key'] ?? null, 'a kept Stripe connection keeps its test keys' );
ss_assert_same( 'rt_test', $stripe_kept['test_refresh_token'] ?? null, 'and its test refresh token' );
ss_assert_same( array( '', '', '', '' ), array( $stripe_kept['publishable_key'], $stripe_kept['secret_key'], $stripe_kept['webhook_secret'], $stripe_kept['refresh_token'] ), 'its live-mode keys are emptied: switching test mode off must not reach a real account' );
ss_assert_same( array(), $stripe_kept['webhook_data'] ?? null, 'live-mode webhook data is emptied' );
ss_assert_same( $stripe_full['test_webhook_data'], $stripe_kept['test_webhook_data'] ?? null, 'test-mode webhook data is kept' );
ss_assert_same( 'no', $stripe_kept['testmode'] ?? null, 'keeping does not change the mode' );
ss_assert_same( array_merge( $stripe_full, array( 'enabled' => '' ) ), Connections::kept_value( 'stripe', 'kept_off', 'woocommerce_stripe_settings', $stripe_full ), 'Stripe kept outside test mode keeps every key and has its gateway disabled: switched off whichever safety rules run' );
ss_assert_same( array( 'api_key' => 'k' ), Connections::kept_value( 'apple-news', 'kept', 'apple_news_settings', array( 'api_key' => 'k' ) ), 'other kept connections are left exactly as they are' );
ss_assert_same( 'a-string', Connections::kept_value( 'stripe', 'kept', 'woocommerce_stripe_settings', 'a-string' ), 'kept Stripe settings that are no array are left alone' );

$jetpack_filtered = Connections::filter_jetpack_tokens(
	array(
		'id'          => 222,
		'master_user' => 7,
	),
	array(
		'blog_token'  => 'site.token',
		'user_tokens' => array(
			7  => 'a.b.7',
			12 => 'c.d.12',
		),
	),
	array( 12 )
);
ss_assert_same( array( 12 => 'c.d.12' ), $jetpack_filtered['private']['user_tokens'] ?? null, 'a user token survives only when its ID is still the same person' );
ss_assert_same( 'site.token', $jetpack_filtered['private']['blog_token'] ?? null, 'the site token is kept either way' );
ss_assert( ! array_key_exists( 'master_user', $jetpack_filtered['options'] ), 'a connection owner whose token was dropped is no longer the owner' );
ss_assert_same( 222, $jetpack_filtered['options']['id'] ?? null, 'the site ID is kept' );
ss_assert_same( 1, $jetpack_filtered['dropped'], 'the dropped tokens are counted' );

$jetpack_untouched = Connections::filter_jetpack_tokens( array( 'master_user' => '7' ), array( 'user_tokens' => array( 7 => 'a.b.7' ) ), array( 7 ) );
ss_assert_same( '7', $jetpack_untouched['options']['master_user'] ?? null, 'an owner who is still the same person stays the owner' );
ss_assert_same( 0, $jetpack_untouched['dropped'], 'nothing is dropped when everyone is the same person' );
$jetpack_odd = Connections::filter_jetpack_tokens( false, 'not-an-array', array( 1 ) );
ss_assert_same( array( false, 'not-an-array', 0 ), array( $jetpack_odd['options'], $jetpack_odd['private'], $jetpack_odd['dropped'] ), 'Jetpack options that are no arrays are returned as they came' );

ss_test_section( 'Connections: spared plugins and open services' );

$connection_stripe_plugin  = 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php';
$connection_manager_plugin = 'newspack-manager/newspack-manager.php';
$connection_own_hub        = 'https://hub.example';
ss_assert_same(
	array( 'jetpack/jetpack.php', $connection_stripe_plugin ),
	Connections::spared_plugins(
		array(
			'jetpack' => 'kept',
			'stripe'  => 'kept',
			'manager' => 'erased',
		),
		array( 'jetpack', 'stripe' ),
		$connection_own_hub
	),
	'the plugin of a kept connection is spared; an unticked Manager is not'
);
ss_assert_same(
	array( $connection_manager_plugin ),
	Connections::spared_plugins(
		array(
			'stripe'  => 'kept_off',
			'manager' => 'erased_first_sync',
		),
		array( 'stripe', 'manager' ),
		$connection_own_hub
	),
	'Stripe kept outside test mode is not spared; a ticked Manager with a hub of its own is, whatever its outcome'
);
ss_assert_same( array(), Connections::spared_plugins( array(), array(), $connection_own_hub ), 'nothing kept and nothing ticked spares nothing' );
ss_assert_same(
	array( 'woocommerce-gateway-stripe', 'newspack-manager' ),
	Connections::carried_plugin_tops(
		array(
			'stripe'  => 'kept',
			'manager' => 'none',
		),
		array( 'stripe', 'manager' ),
		$connection_own_hub
	),
	'the same plugins stay active across the swap, named by their directory'
);

// Without a hub address of its own, Manager is deactivated as before, ticked
// or kept. Only Manager depends on it.
$connection_all_kept = array_fill_keys( Connections::keys(), 'kept' );
ss_assert_same(
	array( 'jetpack/jetpack.php', 'publish-to-apple-news/apple-news.php', 'newspack-newsletters/newspack-newsletters.php', $connection_stripe_plugin ),
	Connections::spared_plugins( $connection_all_kept, Connections::keys(), '' ),
	'without a hub of its own, every kept connection keeps its plugin except Manager'
);
ss_assert_same(
	array_values( array_diff( Connections::spared_plugins( $connection_all_kept, Connections::keys(), $connection_own_hub ), array( $connection_manager_plugin ) ) ),
	Connections::spared_plugins( $connection_all_kept, Connections::keys(), '' ),
	'and the other four are spared the same with or without one'
);
ss_assert_same(
	array(),
	Connections::spared_plugins( array( 'manager' => 'erased_first_sync' ), array( 'manager' ), '' ),
	'a ticked Manager on a fresh clone without a hub of its own is not spared'
);
ss_assert_same(
	array(),
	Connections::carried_plugin_tops( array( 'manager' => 'kept' ), array( 'manager' ), '' ),
	'nor is its activation carried across the swap'
);
ss_assert_same( Connections::spared_plugins( array( 'manager' => 'none' ), array( 'manager' ), '' ), Connections::spared_plugins( array( 'manager' => 'none' ), array( 'manager' ) ), 'by default the sandbox\'s own hub address decides: here it has none' );

ss_assert_same( '', Connections::hub_origin(), 'no hub address of its own: no hub origin' );
ss_assert_same( 'https://hub.example', Connections::hub_origin( 'https://Hub.example/path/' ), 'a hub address gives its origin' );
ss_assert_same( 'https://hub.example:8443', Connections::hub_origin( 'https://hub.example:8443' ), 'a port is part of the origin' );
ss_assert_same( '', Connections::hub_origin( 'http://hub.example' ), 'a hub that is not https is not opened' );
ss_assert_same( '', Connections::hub_origin( 'not a url' ), 'a hub address that is no URL is not opened' );
ss_assert_same( '', Connections::hub_origin( 'https://*.example' ), 'a hub address cannot name a wildcard host' );
ss_assert_same( '', Connections::hub_origin( 'https://hub_.example' ), 'nor a host that is no hostname' );
ss_assert_same( '', Connections::hub_origin( array( 'https://hub.example' ) ), 'a hub address that is no string is not opened' );
ss_assert_same( array(), Connections::origins( 'manager' ), 'without a hub address the Manager connection opens nothing' );
ss_assert_same( array( 'https://news-api.apple.com' ), Connections::origins( 'apple-news' ), 'a connection opens its own service' );
ss_assert_same( array(), Connections::origins( 'nope' ), 'an unknown connection opens nothing' );

$connection_open = Connections::allowed_origins(
	array(
		'jetpack'    => 'kept',
		'apple-news' => 'kept_off',
		'esp'        => 'none',
		'stripe'     => 'erased_same_as_live',
		'manager'    => 'erased',
	)
);
ss_assert_same( array( 'https://jetpack.wordpress.com', 'https://public-api.wordpress.com' ), $connection_open, 'only a kept connection opens its service' );
ss_assert_same( array(), Connections::allowed_origins( array() ), 'no outcomes, nothing opened' );
ss_assert_same(
	array( 'https://api.beehiiv.com' ),
	Connections::allowed_origins( array( 'esp' => 'kept' ), array( 'newspack_integration_settings_beehiiv_api_key' => 'test-key' ) ),
	'a kept ESP opens the provider it has credentials for, not every provider'
);
ss_assert_same(
	array( 'https://*.api.mailchimp.com', 'https://*.api-us1.com' ),
	Connections::allowed_origins(
		array( 'esp' => 'kept' ),
		array(
			'newspack_mailchimp_api_key' => 'test-us1',
			'newspack_newsletters_active_campaign_key' => 'test-key',
			'newspack_integration_settings_beehiiv_api_key' => '',
		)
	),
	'two providers with credentials open two services'
);
ss_assert_same( array(), Connections::allowed_origins( array( 'esp' => 'kept' ), array() ), 'a kept ESP without credentials opens nothing' );
ss_assert_same(
	array( 'https://api.tryletterhead.com' ),
	Connections::allowed_origins( array( 'esp' => 'kept' ), array( 'newspack_newsletters_letterhead_api_key' => 'test-key' ) ),
	'a kept Letterhead key opens Letterhead\'s API'
);
ss_assert_same(
	array(),
	array_values( array_diff( Connections::ESP_CREDENTIALS, array_keys( Connections::ESP_ORIGINS ) ) ),
	'every ESP credential names its service: one that counts as kept must be able to reach it'
);
ss_assert( in_array( 'https://api.beehiiv.com', Connections::origins( 'esp' ), true ) && in_array( 'https://*.api.mailchimp.com', Connections::origins( 'esp' ), true ), 'setting an ESP up may reach any supported provider: which one is not known yet' );
ss_assert( in_array( 'https://api.stripe.com', Connections::allowed_origins( array( 'stripe' => 'kept' ) ), true ), 'kept Stripe opens the Stripe API' );

ss_test_section( 'Connections: only test keys reach Stripe' );

$stripe_api   = 'https://api.stripe.com/v1/payment_intents';
$stripe_basic = static function ( $key ) {
	return array( 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $key . ':' ) ) );
};
ss_assert( Connections::request_permitted( $stripe_api, $stripe_basic( 'sk_test_51abc' ) ), 'a test secret key in Basic form passes' );
ss_assert( ! Connections::request_permitted( $stripe_api, $stripe_basic( 'sk_live_51abc' ) ), 'a live secret key in Basic form is refused' );
ss_assert( Connections::request_permitted( $stripe_api, array( 'headers' => array( 'authorization' => 'Bearer rk_test_51abc' ) ) ), 'a restricted test key in Bearer form passes, whatever the case of the header name' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => array( 'AUTHORIZATION' => 'Bearer rk_live_51abc' ) ) ), 'a restricted live key is refused, whatever the case of the header name' );
ss_assert( Connections::request_permitted( $stripe_api, array( 'headers' => "Content-Type: application/x-www-form-urlencoded\r\nAuthorization: Bearer sk_test_51abc\r\n" ) ), 'headers given as one string are read too' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => "Authorization: Bearer sk_live_51abc\r\n" ) ), 'a live key in a header string is refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => array() ) ), 'a request without credentials is refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, array() ), 'a request without headers is refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, 'not-an-array' ), 'request arguments that are no array are refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => array( 'Authorization' => 'Basic !!!not-base64!!!' ) ) ), 'credentials that cannot be read are refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => array( 'Authorization' => 'Bearer sk_test' ) ) ), 'a key that only resembles a test key is refused' );
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => array( 'Authorization' => array( 'Bearer sk_test_51abc' ) ) ) ), 'a header that is no string is refused' );
ss_assert(
	! Connections::request_permitted(
		$stripe_api,
		array(
			'headers' => array(
				'Authorization' => 'Bearer sk_test_51abc',
				'authorization' => 'Bearer sk_live_51abc',
			),
		)
	),
	'a live key behind a test key is refused: every credential a request carries must be a test key'
);
ss_assert( ! Connections::request_permitted( $stripe_api, array( 'headers' => "Authorization: Bearer sk_test_51abc\r\nauthorization: Bearer sk_live_51abc\r\n" ) ), 'in a header string too' );
ss_assert( ! Connections::request_permitted( 'https://API.Stripe.com/v1/charges', $stripe_basic( 'sk_live_51abc' ) ), 'the host is matched without regard to case' );
ss_assert( Connections::request_permitted( 'https://news-api.apple.com/channels/abc', array() ), 'requests to other services are not this check\'s concern' );
ss_assert( Connections::request_permitted( 'not a url', array() ), 'neither are strings that are no URL: the allowlist refuses those' );

ss_test_section( 'Connections: wording' );

$connection_outcomes = array(
	'jetpack'    => 'kept',
	'apple-news' => 'erased_same_as_live',
	'esp'        => 'erased_first_sync',
	'stripe'     => 'kept_off',
	'manager'    => 'none',
);
ss_assert_same(
	array(
		'Jetpack: kept.',
		'Apple News: erased: its settings on this sandbox were the same as live\'s.',
		'Newsletter ESP: erased: no earlier sync had recorded it, so it could have been live\'s.',
		'Stripe: kept but switched off: Stripe is not in test mode on this sandbox.',
		'Newspack Manager: nothing to keep, this sandbox has no credentials for it.',
	),
	Connections::log_lines( $connection_outcomes ),
	'the job log has one line per connection, with the reason'
);
ss_assert_same( 'erased, as chosen', Connections::reason( 'erased' ), 'an unticked connection is erased as chosen' );
ss_assert_same( '', Connections::reason( 'something-else' ), 'an unknown outcome has no reason' );
ss_assert_same(
	'kept: Jetpack, Stripe (switched off); erased: Apple News (same as live\'s), Newsletter ESP (first sync)',
	Connections::describe( $connection_outcomes ),
	'the history phrase groups kept and erased connections and leaves out those with nothing to keep'
);
ss_assert_same(
	'erased: Jetpack, Stripe',
	Connections::describe(
		array(
			'jetpack' => 'erased',
			'stripe'  => 'erased',
			'manager' => 'none',
		)
	),
	'connections erased by choice need no explanation'
);
ss_assert_same( '', Connections::describe( array( 'manager' => 'none' ) ), 'nothing kept and nothing erased: no phrase' );
ss_assert_same( '', Connections::describe( null ), 'a report without outcomes has no phrase' );
ss_assert_same( '', Connections::describe( array() ), 'nor one with an empty list' );
ss_assert_same(
	array(
		'Apple News was not kept: its settings on this sandbox were the same as live\'s, so they were erased.',
		'Newsletter ESP was erased: no earlier sync had recorded it. Set it up again on this sandbox and later syncs keep it.',
		'Stripe was kept but stays switched off: it is not in test mode on this sandbox.',
	),
	Connections::not_kept_notices( $connection_outcomes, Connections::keys() ),
	'the finished job names every ticked connection that was not kept working'
);
ss_assert_same(
	array(
		'Jetpack and Apple News were not kept: their settings on this sandbox were the same as live\'s, so they were erased.',
		'Newsletter ESP, Stripe and Newspack Manager were erased: no earlier sync had recorded them. Set them up again on this sandbox and later syncs keep them.',
	),
	Connections::not_kept_notices(
		array(
			'jetpack'    => 'erased_same_as_live',
			'apple-news' => 'erased_same_as_live',
			'esp'        => 'erased_first_sync',
			'stripe'     => 'erased_first_sync',
			'manager'    => 'erased_first_sync',
		),
		Connections::keys()
	),
	'connections that share a reason share a sentence: a first sync does not print five'
);

// Over a sandbox a failed sync left closed, the record is ignored and the
// options in place came from live: the reason is the closed state.
$closed_outcomes = Connections::over_closed_sandbox(
	array(
		'jetpack'    => 'none',
		'apple-news' => 'erased',
		'esp'        => 'erased_first_sync',
		'stripe'     => 'erased_first_sync',
		'manager'    => 'none',
	)
);
ss_assert_same(
	array(
		'jetpack'    => 'none',
		'apple-news' => 'erased',
		'esp'        => 'erased_closed',
		'stripe'     => 'erased_closed',
		'manager'    => 'none',
	),
	$closed_outcomes,
	'over a closed sandbox, a connection erased for want of a record is erased for the closed state; the others stay as decided'
);
ss_assert( Connections::is_erased( 'erased_closed' ), 'erased for the closed state counts as erased' );
ss_assert_same(
	array(
		'Apple News: erased, as chosen.',
		'Newsletter ESP: erased: a failed sync had left this sandbox closed, so its settings could have been live\'s.',
		'Stripe: erased: a failed sync had left this sandbox closed, so its settings could have been live\'s.',
		'Jetpack: nothing to keep, this sandbox has no credentials for it.',
	),
	array_merge(
		array_slice( Connections::log_lines( $closed_outcomes ), 1, 3 ),
		array_slice( Connections::log_lines( $closed_outcomes ), 0, 1 )
	),
	'the job log gives the closed state as the reason, not a missing record'
);
ss_assert_same(
	'erased: Apple News, Newsletter ESP (sandbox was closed), Stripe (sandbox was closed)',
	Connections::describe( $closed_outcomes ),
	'the history phrase names the closed state'
);
ss_assert_same(
	array( 'Newsletter ESP and Stripe were erased: a failed sync had left this sandbox closed, so their settings could have been live\'s. If this sandbox needs them, set them up again and later syncs keep them.' ),
	Connections::not_kept_notices( $closed_outcomes, Connections::keys() ),
	'the finished job says the closed state erased them, and does not claim the sandbox had them'
);
ss_assert_same(
	array( 'Stripe was erased: a failed sync had left this sandbox closed, so its settings could have been live\'s. If this sandbox needs it, set it up again and later syncs keep it.' ),
	Connections::not_kept_notices( array( 'stripe' => 'erased_closed' ), Connections::keys() ),
	'one connection gets the singular sentence'
);
ss_assert_same(
	array( 'stripe' => 'erased_closed' ),
	array_diff_key( Connections::state_to_store( array( 'stripe' => 'erased_closed' ) ), array( '_host' => true ) ),
	'the record keeps the outcome, so the next sync counts the connection as decided'
);
ss_assert_same(
	array(),
	Connections::not_kept_notices(
		array(
			'jetpack' => 'erased',
			'esp'     => 'erased_first_sync',
			'manager' => 'none',
			'stripe'  => 'kept',
		),
		array( 'jetpack', 'stripe', 'manager' )
	),
	'a connection erased by choice, one with nothing to keep, one that was not ticked, and a kept one need no notice'
);

ss_test_section( 'Connections: the job carries the choice and the outcomes' );

ss_assert_same( Connections::keys(), \SandboxSync\Sync_Runner::default_options()['connections'] ?? null, 'a sync keeps every connection by default' );
ss_assert( in_array( Connections::OPT_STATE, \SandboxSync\Auth::preserved_option_names(), true ), 'the record survives the database swap' );

$connection_job                = \SandboxSync\Job::create( array( 'connections' => array( 'jetpack', 'stripe' ) ), 1, false );
$connection_state              = \SandboxSync\Job::public_state( $connection_job );
ss_assert_same( array(), $connection_state['connections'] ?? null, 'a job that has not decided yet reports no outcomes' );
ss_assert_same( array(), $connection_state['connection_notices'] ?? null, 'and no notices' );
$connection_job['connections'] = array(
	'jetpack' => 'erased_same_as_live',
	'esp'     => 'erased_first_sync',
	'stripe'  => 'kept',
);
$connection_state              = \SandboxSync\Job::public_state( $connection_job );
ss_assert_same( $connection_job['connections'], $connection_state['connections'] ?? null, 'the page gets the outcomes' );
ss_assert_same(
	array( 'Jetpack was not kept: its settings on this sandbox were the same as live\'s, so they were erased.' ),
	$connection_state['connection_notices'] ?? null,
	'and a notice for each ticked connection that was not kept'
);

$connection_report_writer = new ReflectionMethod( \SandboxSync\Sync_Runner::class, 'write_report' );
if ( PHP_VERSION_ID < 80100 ) {
	$connection_report_writer->setAccessible( true );
}
ss_test_reset_options();
$connection_job['steps']    = array();
$connection_job['imported'] = array();
$connection_job['options']  = array_merge( \SandboxSync\Sync_Runner::default_options(), array( 'connections' => array( 'jetpack', 'stripe' ) ) );
$connection_report_writer->invoke( null, $connection_job );
$connection_history = get_option( \SandboxSync\Sync_Runner::OPT_HISTORY );
ss_assert_same( $connection_job['connections'], $connection_history[0]['connections'] ?? null, 'the sync report records the outcomes' );
unset( $connection_job['connections'] );
$connection_report_writer->invoke( null, $connection_job );
$connection_history = get_option( \SandboxSync\Sync_Runner::OPT_HISTORY );
ss_assert( ! array_key_exists( 'connections', $connection_history[1] ?? array( 'connections' => 1 ) ), 'a job that decided nothing records nothing' );
ss_test_reset_options();

ss_test_section( 'Connections: what the page shows' );

ss_test_reset_options();
$connection_status = Connections::status();
ss_assert_same( Connections::keys(), array_keys( $connection_status ), 'the page gets every connection, in order' );
ss_assert_same(
	'The first sync erases it, since it may still be live\'s. Set it up after that sync, and later syncs keep it while this box is ticked.',
	$connection_status['jetpack']['state'] ?? null,
	'before any record, a connection says the next sync erases it'
);
ss_assert_same( array( 'Jetpack', array(), true ), array( $connection_status['jetpack']['label'], $connection_status['jetpack']['warnings'], $connection_status['jetpack']['open'] ), 'a sandbox that does not block outbound requests has every service open' );
ss_assert( '' !== $connection_status['esp']['help'], 'each connection carries its help line' );

// A cloned sandbox holds live's Stripe settings, outside test mode. The
// next sync erases them, so the row must not say that a sync keeps them.
update_option(
	'woocommerce_stripe_settings',
	array(
		'testmode'   => 'no',
		'secret_key' => 'sk_live_cloned',
	)
);
ss_assert_same( array(), Connections::status()['stripe']['warnings'], 'a Stripe connection no sync has recorded carries no test-mode warning: the next sync erases it' );
ss_test_reset_options();

update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example', 'https://jetpack.wordpress.com', 'https://public-api.wordpress.com' ) );
update_option(
	Connections::OPT_STATE,
	Connections::state_to_store(
		array(
			'jetpack' => 'kept',
			'stripe'  => 'kept_off',
			'esp'     => 'erased_same_as_live',
		)
	)
);
$connection_status = Connections::status();
ss_assert_same( 'After the last sync: kept.', $connection_status['jetpack']['state'], 'a recorded connection says how the last sync left it' );
ss_assert_same( 'After the last sync: erased: its settings on this sandbox were the same as live\'s.', $connection_status['esp']['state'], 'with the reason' );
ss_assert( false !== strpos( $connection_status['apple-news']['state'], 'The first sync erases it' ), 'a connection the record does not have is still to be erased once' );
ss_assert_same( array( true, false, false ), array( $connection_status['jetpack']['open'], $connection_status['apple-news']['open'], $connection_status['manager']['open'] ), 'a service is open when the allowlist has all of it' );
ss_assert_same( array( true, false ), array( $connection_status['jetpack']['can_open'], $connection_status['manager']['can_open'] ), 'a connection without a known service cannot be opened' );
ss_assert( ! $connection_status['apple-news']['can_open'], 'nor can one that no sync has recorded yet: what the sandbox holds for it could be live\'s' );
// An open service is not enough for Jetpack: offline, it cannot connect, and
// the row must still offer the action that lifts it.
ss_assert_same( false, $connection_status['jetpack']['offline'], 'Jetpack is not offline where wp-config.php does not say so' );
file_put_contents( ABSPATH . 'wp-config.php', "<?php\n" . Safety::build_config_block( array( 'JETPACK_DEV_DEBUG' => true ) ) . "\n" );
$connection_status = Connections::status();
ss_test_rmrf( ABSPATH . 'wp-config.php' );
ss_assert_same( array( true, true ), array( $connection_status['jetpack']['open'], $connection_status['jetpack']['offline'] ), 'with its service open and its offline mode on, the row knows both' );
ss_assert_same( false, $connection_status['stripe']['offline'], 'offline mode is Jetpack\'s only' );

update_option(
	'woocommerce_stripe_settings',
	array(
		'testmode'   => 'no',
		'secret_key' => 'sk_live_own',
	)
);
ss_assert_same(
	array( 'Stripe is not in test mode on this sandbox, so a sync keeps its settings but leaves it switched off.' ),
	Connections::status()['stripe']['warnings'],
	'Stripe outside test mode carries a warning'
);
update_option(
	'woocommerce_stripe_settings',
	array(
		'testmode'        => 'yes',
		'test_secret_key' => 'sk_test_own',
	)
);
ss_assert_same( array(), Connections::status()['stripe']['warnings'], 'Stripe in test mode does not' );
update_option( 'woocommerce_stripe_settings', array( 'testmode' => 'no' ) );
ss_assert_same( array(), Connections::status()['stripe']['warnings'], 'nor do Stripe settings without any key' );
ss_test_reset_options();

// A kept ESP opens the providers it has credentials for, not every
// provider. That is all it needs: the page must not offer to open it.
update_option( Connections::OPT_STATE, Connections::state_to_store( array( 'esp' => 'kept' ) ) );
update_option( 'newspack_integration_settings_beehiiv_api_key', 'own-key' );
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example', 'https://api.beehiiv.com' ) );
ss_assert( Connections::status()['esp']['open'], 'a newsletter ESP is open when the providers it has credentials for are' );
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example' ) );
ss_assert( ! Connections::status()['esp']['open'], 'and closed when one of them is not' );
update_option( 'newspack_integration_settings_beehiiv_api_key', '' );
update_option( Safety::OPT_BLOCK_HTTP, array( 'https://live.example', 'https://api.beehiiv.com' ) );
ss_assert( ! Connections::status()['esp']['open'], 'without credentials it needs every provider, so that any of them can be set up' );
ss_test_reset_options();

ss_assert_same(
	'This sandbox has no hub address of its own, so Newspack Manager points at the same hub as live, and each sync deactivates it. Define NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE in wp-config.php.',
	Connections::manager_warning( true, '' ),
	'a sandbox on the default hub is warned'
);
ss_assert_same( '', Connections::manager_warning( true, 'https://hub.example' ), 'a sandbox with a hub of its own is not' );
ss_assert_same( '', Connections::manager_warning( false, '' ), 'nor is a site without any hub' );

