<?php
/** Scoped transfer renewal/recovery tests over simulated HTTP responses. */

use SandboxSync\Auth;
use SandboxSync\Client;

ss_test_section( 'Client: expired scoped-session recovery' );
ss_test_reset_options();

Auth::save_connection( 'https://live.example.com', 'test-bearer' );
$transfer_id = str_repeat( 'd', 64 );
update_option( Client::OPT_TRANSFER_ID, $transfer_id, false );
update_option( Client::OPT_TRANSFER_RENEWED_AT, time() - Client::TRANSFER_RENEW_INTERVAL - 1, false );

$operations = array();
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( &$operations, $transfer_id ) {
	$body         = json_decode( $args['body'], true );
	$operations[] = $body;
	if ( 'renew' === $body['operation'] ) {
		return array(
			'response' => array( 'code' => 403 ),
			'body'     => wp_json_encode( array( 'error' => 'A valid scoped transfer session is required.', 'code' => 'transfer_owner' ) ),
		);
	}
	if ( 'begin' === $body['operation'] ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'transfer_id' => $transfer_id, 'expires_at' => time() + 43200 ) ),
		);
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'scoped'                  => true,
				'table_count'             => count( $body['tables'] ),
				'schema_only_table_count' => count( $body['schema_only_tables'] ),
			)
		),
	);
};

$options = array(
	'db'                 => true,
	'dirs'               => array( 'uploads' ),
	'config_constants'   => array( 'WP_DEBUG' ),
	'schema_only_tables' => array( 'disposable_log' ),
);
$tables      = array( 'wp_posts', 'wp_disposable_log' );
$schema_only = array( 'wp_disposable_log' );
$recovered   = Client::maintain_transfer_session( $options, $tables, $schema_only );

ss_assert_same( 'reopened', $recovered, 'an explicitly expired/missing grant is reopened automatically' );
ss_assert_same( array( 'renew', 'begin', 'scope' ), array_column( $operations, 'operation' ), 'recovery renews, reopens, then restores table scope in order' );
ss_assert_same( array( 'uploads' ), $operations[1]['dirs'], 'recovery retains the exact selected directory scope' );
ss_assert_same( array( 'WP_DEBUG' ), $operations[1]['constants'], 'recovery retains the exact selected constant scope' );
ss_assert_same( $tables, $operations[2]['tables'], 'recovery restores only the exact included table list' );
ss_assert_same( $schema_only, $operations[2]['schema_only_tables'], 'recovery restores the exact schema-only subset' );
ss_assert( (int) get_option( Client::OPT_TRANSFER_RENEWED_AT ) >= time() - 1, 'successful recovery records a fresh local keepalive time' );

ss_test_section( 'Client: scoped-session recovery fails closed' );

update_option( Client::OPT_TRANSFER_RENEWED_AT, time() - Client::TRANSFER_RENEW_INTERVAL - 1, false );
$calls = 0;
$GLOBALS['ss_test_remote_post'] = function () use ( &$calls ) {
	++$calls;
	return array(
		'response' => array( 'code' => 403 ),
		'body'     => wp_json_encode( array( 'error' => 'Directory not allowed.', 'code' => 'transfer_scope' ) ),
	);
};
$denied = Client::maintain_transfer_session( $options, $tables, $schema_only );
ss_assert( is_wp_error( $denied ), 'an unrelated scope denial is not converted into a new grant' );
ss_assert_same( 1, $calls, 'an unrelated 403 fails closed without begin or scope requests' );

unset( $GLOBALS['ss_test_remote_post'] );
Auth::disconnect();

ss_test_section( 'Client: text of a failed source response is safe to repeat' );

ss_assert_same(
	'boom) [2026-12-04 09:00:00] Sync complete. x y',
	Client::source_error_text( array( 'error' => "boom)\r\n[2026-12-04 09:00:00] Sync complete.\x00x\xE2\x80\xA8y" ), '' ),
	'line breaks and other control characters in the error the source names become spaces'
);
ss_assert_same( '<html> Bad Gateway', Client::source_error_text( null, "<html>\n\tBad Gateway\n" ), 'a body that is not JSON is quoted on one line' );
ss_assert_same( 200, strlen( Client::source_error_text( array( 'error' => str_repeat( 'a', 500 ) ), '' ) ), 'the error the source names is cut to 200 bytes, like a raw body' );
ss_assert_same( '{"error":["a"]}', Client::source_error_text( array( 'error' => array( 'a' ) ), '{"error":["a"]}' ), 'an error that is not text falls back to the body' );

$client_log_job = array(
	'id'  => '',
	'log' => array(),
);
SandboxSync\Job::log( $client_log_job, "first\n[2026-12-04 09:00:00] second" );
ss_assert_same( 'first [2026-12-04 09:00:00] second', $client_log_job['log'][0][1], 'a job log entry stays on one line whatever its message holds' );

ss_test_section( 'Client: no request to the source follows a redirect' );

// WordPress would resend the bearer token to wherever a redirect points and
// take that answer for live's. Every wp_remote_*() call in the client names
// its TLS check, so that line stands for one set of request arguments.
$client_source = (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/class-client.php' );
ss_assert( substr_count( $client_source, "'sslverify'" ) > 0, 'the client names its TLS check on its WordPress HTTP requests' );
ss_assert_same(
	substr_count( $client_source, "'sslverify'" ),
	preg_match_all( "/'redirection'\s+=> 0,\s+'sslverify'/", $client_source ),
	'every WordPress HTTP request to the source refuses redirects'
);
ss_assert_same( 0, preg_match_all( '/CURLOPT_FOLLOWLOCATION\s+=> true/', $client_source ), 'and no cURL request follows one either' );
