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

$connection_names = array(
	'jetpack_options',
	'newspack_newsletters_lists',
	'newspack_mailchimp_api_key',
	'newspack_integration_settings_beehiiv_api_key',
	'newspack_integration_outgoing_fields_beehiiv',
	'newspack_integration_settings_fundraiseup_api_key',
	'blogname',
);
ss_assert_same(
	array( 'newspack_integration_outgoing_fields_beehiiv', 'newspack_integration_settings_beehiiv_api_key', 'newspack_mailchimp_api_key', 'newspack_newsletters_lists' ),
	Connections::option_names( 'esp', $connection_names ),
	'the ESP unit: exact names, patterns and companions, sorted'
);
ss_assert_same(
	array( 'newspack_integration_settings_beehiiv_api_key', 'newspack_mailchimp_api_key', 'newspack_newsletters_lists' ),
	Connections::option_names( 'esp', $connection_names, false ),
	'without companions: what an erase touches'
);
ss_assert_same( array( 'jetpack_options' ), Connections::option_names( 'jetpack', $connection_names ), 'a unit only lists the options that exist' );
ss_assert_same( array(), Connections::option_names( 'nope', $connection_names ), 'an unknown connection has no options' );
foreach ( Connections::registry() as $connection_key => $connection ) {
	foreach ( array( 'label', 'help', 'exact', 'patterns', 'companions', 'always_delete', 'plugins', 'origins' ) as $connection_field ) {
		ss_assert( array_key_exists( $connection_field, $connection ), "the {$connection_key} entry has its {$connection_field}" );
	}
	foreach ( $connection['plugins'] as $connection_plugin ) {
		ss_assert( 1 === preg_match( '#^[a-z0-9-]+/[a-z0-9-]+\.php$#', $connection_plugin ), "the {$connection_key} plugin is named by exact file, not by pattern" );
	}
	foreach ( $connection['origins'] as $connection_origin ) {
		ss_assert( 0 === strpos( $connection_origin, 'https://' ), "the {$connection_key} service is only reached over https" );
	}
}
