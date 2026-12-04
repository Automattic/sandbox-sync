#!/bin/bash
# Fixtures and checks for the connections a sandbox keeps across a sync:
# Jetpack, Apple News, the newsletter ESP, Stripe and Newspack Manager. The
# WordPress integration workflow runs the phases around its syncs; they work
# against any source/sandbox pair on one machine. None of the plugins has to
# be installed: a connection is the options it is stored in.
#
# Usage: fixtures/connections.sh <phase> <source-path> <sandbox-path>
#   seed          before the first sync: the source is connected to all five,
#                 and the sandbox holds a copy, as a clone of the source would
#   verify-first  after the first sync: everything was erased once
#   setup         before a later sync: the sandbox gets connections of its own
#   verify-kept   after any later sync
#   paste-live    before a sync without the database: a key of the source is
#                 put on the sandbox, and its Stripe leaves test mode
#   verify-pasted after that sync

set -euo pipefail

PHASE="${1:?Usage: connections.sh <phase> <source-path> <sandbox-path>}"
SOURCE="${2:?Missing source path}"
SANDBOX="${3:?Missing sandbox path}"

SOURCE_CONTENT="$SOURCE/wp-content"
SANDBOX_CONTENT="$SANDBOX/wp-content"

fail() {
	echo "connections [$PHASE]: $1" >&2
	exit 1
}

# A plugin that is only its header: enough to be listed, activated and matched.
write_plugin() {
	local dir="$1" slug="$2" name="$3"
	mkdir -p "$dir"
	printf '<?php\n/**\n * Plugin Name: %s\n */\n' "$name" >"$dir/$slug.php"
}

set_json() {
	wp option update "$2" "$3" --format=json --path="$1" --quiet
}

set_text() {
	wp option update "$2" "$3" --path="$1" --quiet
}

# Prints an option as JSON, or the word "missing" when it does not exist.
get_json() {
	wp option get "$2" --format=json --path="$1" 2>/dev/null || echo 'missing'
}

# expect <label> <site> <option> <php expression over $v> : the option, decoded
# into $v (null when it does not exist), must make the expression true.
expect() {
	local label="$1" site="$2" option="$3" check="$4" json
	json="$(get_json "$site" "$option")"
	# The value is the last line that is JSON: a site with debug output on
	# prints notices ahead of it.
	JSON="$json" CHECK="$check" php -r '
		$v = null;
		foreach ( array_reverse( preg_split( "/\\R/", trim( (string) getenv( "JSON" ) ) ) ) as $line ) {
			if ( "missing" === $line ) {
				break;
			}
			$decoded = json_decode( $line, true );
			if ( null !== $decoded || "null" === $line ) {
				$v = $decoded;
				break;
			}
		}
		exit( eval( "return (bool) ( " . getenv( "CHECK" ) . " );" ) ? 0 : 1 );
	' || fail "$label (the $option option is: $(printf '%s' "$json" | tail -n 1))"
}

# What a connected site holds. $2 marks whose values these are.
connect_site() {
	local site="$1" who="$2" site_id="$3"
	set_json "$site" jetpack_options "{\"id\":$site_id,\"master_user\":1}"
	set_json "$site" jetpack_private_options "{\"blog_token\":\"$who.blogtoken\",\"user_tokens\":{\"1\":\"$who.usertoken.1\"}}"
	set_json "$site" jetpack_secrets "{\"registration\":\"$who-secret\"}"
	set_json "$site" jetpack_active_modules '["stats","publicize","subscriptions"]'
	set_json "$site" apple_news_settings "{\"api_key\":\"$who-apple-key\",\"api_secret\":\"$who-apple-secret\",\"api_channel\":\"$who-channel\",\"body_font\":\"Georgia\"}"
	set_text "$site" newspack_newsletters_active_campaign_url "https://$who-account.api-us1.com"
	set_text "$site" newspack_newsletters_active_campaign_key "$who-esp-key"
	set_text "$site" newspack_integration_settings_beehiiv_api_key "$who-beehiiv-key"
	set_text "$site" newspack_integration_settings_beehiiv_publication_id "pub_$who"
	set_json "$site" newspack_integration_outgoing_fields_beehiiv "[\"${who}_field\"]"
	set_text "$site" newspack_reader_activation_active_campaign_master_list "$who-list"
	set_text "$site" newspack_integration_settings_esp_mailchimp_audience_id "$who-audience"
	set_json "$site" woocommerce_stripe_settings "{\"enabled\":\"yes\",\"testmode\":\"no\",\"title\":\"Card\",\"publishable_key\":\"pk_live_$who\",\"secret_key\":\"sk_live_$who\",\"webhook_secret\":\"whsec_live_$who\",\"test_publishable_key\":\"pk_test_$who\",\"test_secret_key\":\"sk_test_$who\"}"
	set_text "$site" newspack_manager_api_key "$who-hub-key"
	# Long ago: nothing on these sites should take the hub for connected.
	set_text "$site" newspack_manager_last_request 1000000000
	set_text "$site" newspack_manager_request_domain "$who-hub.example"
	# Not one of the five: a credential the general scrub rule covers.
	set_text "$site" newspack_integration_settings_example_api_key "$who-donations-key"
}

# Whether the sync history has a line matching the pattern. The output is read
# whole first: grep -q would close the pipe on the first match and, under
# pipefail, a writer cut short reads as a failure.
history_has() {
	local history
	history="$(wp sandbox-sync history --path="$SANDBOX")"
	grep -Eq "$1" <<<"$history"
}

record_is() {
	expect "the record should say $1 is $2" "$SANDBOX" sandbox_sync_connections "is_array( \$v ) && in_array( ( \$v['$1'] ?? '' ), explode( '|', '$2' ), true )"
}

case "$PHASE" in
	seed)
		connect_site "$SOURCE" live 1001
		# A sandbox made as a clone of the source starts with the source's connections.
		connect_site "$SANDBOX" live 1001

		# Plugins the safety step has to get right: the gateway a Stripe
		# connection belongs to, and one more that the denylist deactivates.
		write_plugin "$SOURCE_CONTENT/plugins/woocommerce-gateway-stripe" woocommerce-gateway-stripe 'SS Stripe Gateway Stub'
		write_plugin "$SOURCE_CONTENT/plugins/ss-zapier-bridge" ss-zapier-bridge 'SS Denylisted Stub'
		wp plugin activate woocommerce-gateway-stripe ss-zapier-bridge --path="$SOURCE" --quiet
		# Preinstalled on the sandbox: the email rule activates it, after the
		# denylist has run, by writing the activation list a second time.
		write_plugin "$SANDBOX_CONTENT/plugins/stop-emails" stop-emails 'SS Stop Emails Stub'
		;;

	verify-first)
		for key in jetpack apple-news esp stripe manager; do
			record_is "$key" erased_first_sync
		done
		for option in jetpack_options jetpack_private_options jetpack_secrets newspack_manager_api_key newspack_manager_last_request newspack_manager_request_domain newspack_newsletters_active_campaign_key newspack_newsletters_active_campaign_url; do
			expect "the first sync should delete $option" "$SANDBOX" "$option" 'null === $v'
		done
		expect 'the first sync should empty the Apple News credentials and keep the other settings' "$SANDBOX" apple_news_settings "'' === \$v['api_key'] && '' === \$v['api_secret'] && '' === \$v['api_channel'] && 'Georgia' === \$v['body_font']"
		expect 'the first sync should empty the beehiiv key' "$SANDBOX" newspack_integration_settings_beehiiv_api_key "'' === \$v"
		expect 'an erased ESP should fall back to the manual provider' "$SANDBOX" newspack_newsletters_service_provider "'manual' === \$v"
		expect 'an erase should leave the field mapping alone' "$SANDBOX" newspack_integration_outgoing_fields_beehiiv "array( 'live_field' ) === \$v"
		expect 'neither an erase nor the scrub rules should empty the audience choice' "$SANDBOX" newspack_integration_settings_esp_mailchimp_audience_id "'live-audience' === \$v"
		expect 'the first sync should leave Stripe without any key, in test mode' "$SANDBOX" woocommerce_stripe_settings "'yes' === \$v['testmode'] && '' === \$v['enabled'] && '' === \$v['secret_key'] && '' === \$v['publishable_key'] && '' === \$v['webhook_secret'] && '' === \$v['test_secret_key'] && '' === \$v['test_publishable_key'] && 'Card' === \$v['title']"
		expect 'the general scrub should empty other integration credentials' "$SANDBOX" newspack_integration_settings_example_api_key "'' === \$v"
		expect 'the audience-facing Jetpack modules should be off' "$SANDBOX" jetpack_active_modules "array( 'stats' ) === \$v"
		expect 'no service should be open after a sync that kept nothing' "$SANDBOX" sandbox_sync_block_http "is_array( \$v ) && array() === preg_grep( '/wordpress\\.com|stripe|apple|api-us1|beehiiv/', \$v )"
		history_has '^ +connections: erased: Jetpack \(first sync\), Apple News \(first sync\), Newsletter ESP \(first sync\), Stripe \(first sync\), Newspack Manager \(first sync\)' || fail 'the history should say what the first sync erased'
		wp plugin is-active stop-emails --path="$SANDBOX" || fail 'the email rule should activate the preinstalled Stop Emails plugin'
		! wp plugin is-active ss-zapier-bridge --path="$SANDBOX" || fail 'a denylisted plugin should still be deactivated after the email rule wrote the activation list'
		! wp plugin is-active woocommerce-gateway-stripe --path="$SANDBOX" || fail 'the gateway of an erased Stripe connection should be deactivated'

		# Setting a connection up: its service is opened on request, and for
		# Jetpack offline mode is lifted. The next sync decides again.
		grep -q "JETPACK_DEV_DEBUG" "$SANDBOX/wp-config.php" || fail 'a sandbox without a Jetpack connection should be in offline mode'
		wp sandbox-sync allow-connection jetpack --path="$SANDBOX" >/dev/null || fail 'allowing Jetpack failed'
		! grep -q "JETPACK_DEV_DEBUG" "$SANDBOX/wp-config.php" || fail 'allowing Jetpack should lift offline mode'
		wp sandbox-sync allow-connection apple-news --path="$SANDBOX" >/dev/null || fail 'allowing Apple News failed'
		expect 'allowing a connection should open its service and only that' "$SANDBOX" sandbox_sync_block_http "in_array( 'https://jetpack.wordpress.com', \$v, true ) && in_array( 'https://news-api.apple.com', \$v, true ) && ! in_array( 'https://api.stripe.com', \$v, true )"
		! wp sandbox-sync allow-connection not-a-connection --path="$SANDBOX" >/dev/null 2>&1 || fail 'an unknown connection should be refused'
		;;

	setup)
		# Its own Jetpack connection. User 1 has the same login on both sites.
		# A user who exists only on the sandbox, and a new one on the source
		# who is likely to get the same ID, must not keep or inherit a token.
		wp user create ss-sandbox-tester ss-sandbox-tester@example.invalid --role=editor --path="$SANDBOX" --quiet 2>/dev/null || true
		wp user create ss-live-author ss-live-author@example.invalid --role=author --path="$SOURCE" --quiet 2>/dev/null || true
		# Last line only: a site with debug output on prints notices first.
		tester_id="$(wp user get ss-sandbox-tester --field=ID --path="$SANDBOX" | tail -n 1)"
		case "$tester_id" in
			''|*[!0-9]*) fail "could not read the ID of the sandbox-only user (got: $tester_id)" ;;
		esac
		set_json "$SANDBOX" jetpack_options '{"id":2002,"master_user":1}'
		set_json "$SANDBOX" jetpack_private_options "{\"blog_token\":\"sandbox.blogtoken\",\"user_tokens\":{\"1\":\"sandbox.usertoken.1\",\"$tester_id\":\"sandbox.usertoken.$tester_id\"}}"
		# Apple News: another key, but the source's channel.
		set_json "$SANDBOX" apple_news_settings '{"api_key":"sandbox-apple-key","api_secret":"sandbox-apple-secret","api_channel":"live-channel","body_font":"Georgia"}'
		# Its own ESP accounts.
		set_text "$SANDBOX" newspack_newsletters_active_campaign_url 'https://sandbox-account.api-us1.com'
		set_text "$SANDBOX" newspack_newsletters_active_campaign_key 'sandbox-esp-key'
		set_text "$SANDBOX" newspack_integration_settings_beehiiv_api_key 'sandbox-beehiiv-key'
		set_text "$SANDBOX" newspack_integration_settings_beehiiv_publication_id 'pub_sandbox'
		set_json "$SANDBOX" newspack_integration_outgoing_fields_beehiiv '["sandbox_field"]'
		set_text "$SANDBOX" newspack_reader_activation_active_campaign_master_list 'sandbox-list'
		set_text "$SANDBOX" newspack_integration_settings_esp_mailchimp_audience_id 'sandbox-audience'
		# Stripe in test mode, with the source's live-mode keys left in.
		set_json "$SANDBOX" woocommerce_stripe_settings '{"enabled":"yes","testmode":"yes","title":"Card","publishable_key":"pk_live_live","secret_key":"sk_live_live","test_publishable_key":"pk_test_sandbox","test_secret_key":"sk_test_sandbox"}'
		# The tester switches the gateway on to configure it. The source has it off.
		wp plugin activate woocommerce-gateway-stripe --path="$SANDBOX" --quiet
		wp plugin deactivate woocommerce-gateway-stripe --path="$SOURCE" --quiet
		# A key from a hub of its own.
		set_text "$SANDBOX" newspack_manager_api_key 'sandbox-hub-key'
		set_text "$SANDBOX" newspack_manager_last_request 1000000001
		set_text "$SANDBOX" newspack_manager_request_domain 'sandbox-hub.example'
		;;

	verify-kept)
		record_is jetpack kept
		record_is apple-news 'erased_same_as_live|none'
		record_is esp kept
		record_is stripe kept
		record_is manager kept
		expect 'the sandbox should keep its own Jetpack site connection' "$SANDBOX" jetpack_options "2002 === \$v['id'] && 1 === \$v['master_user']"
		expect 'the sandbox should keep only the token of a user who is the same person on the source' "$SANDBOX" jetpack_private_options "'sandbox.blogtoken' === \$v['blog_token'] && array( 1 ) === array_keys( \$v['user_tokens'] ) && 'sandbox.usertoken.1' === \$v['user_tokens'][1]"
		expect 'the registration secrets of the source should not stay' "$SANDBOX" jetpack_secrets 'null === $v'
		expect 'the audience-facing Jetpack modules should be off' "$SANDBOX" jetpack_active_modules "array( 'stats' ) === \$v"
		expect 'Apple News on the channel of the source should be erased' "$SANDBOX" apple_news_settings "'' === \$v['api_key'] && '' === \$v['api_secret'] && '' === \$v['api_channel'] && 'Georgia' === \$v['body_font']"
		expect 'the sandbox should keep its own ESP account' "$SANDBOX" newspack_newsletters_active_campaign_url "'https://sandbox-account.api-us1.com' === \$v"
		expect 'the sandbox should keep its own ESP key' "$SANDBOX" newspack_newsletters_active_campaign_key "'sandbox-esp-key' === \$v"
		expect 'the sandbox should keep its own beehiiv key' "$SANDBOX" newspack_integration_settings_beehiiv_api_key "'sandbox-beehiiv-key' === \$v"
		expect 'the sandbox should keep its own beehiiv publication' "$SANDBOX" newspack_integration_settings_beehiiv_publication_id "'pub_sandbox' === \$v"
		expect 'the field mapping should travel with the kept ESP' "$SANDBOX" newspack_integration_outgoing_fields_beehiiv "array( 'sandbox_field' ) === \$v"
		expect 'the list choice should travel with the kept ESP' "$SANDBOX" newspack_reader_activation_active_campaign_master_list "'sandbox-list' === \$v"
		expect 'the audience choice should travel with the kept ESP' "$SANDBOX" newspack_integration_settings_esp_mailchimp_audience_id "'sandbox-audience' === \$v"
		expect 'Stripe in test mode should keep its test keys and lose its live-mode ones' "$SANDBOX" woocommerce_stripe_settings "'yes' === \$v['testmode'] && 'yes' === \$v['enabled'] && 'sk_test_sandbox' === \$v['test_secret_key'] && 'pk_test_sandbox' === \$v['test_publishable_key'] && '' === \$v['secret_key'] && '' === \$v['publishable_key']"
		expect 'the sandbox should keep the key of its own hub' "$SANDBOX" newspack_manager_api_key "'sandbox-hub-key' === \$v"
		expect 'the sandbox should keep its own hub domain' "$SANDBOX" newspack_manager_request_domain "'sandbox-hub.example' === \$v"
		expect 'the general scrub should still empty other integration credentials' "$SANDBOX" newspack_integration_settings_example_api_key "'' === \$v"
		expect 'the kept services should be open' "$SANDBOX" sandbox_sync_block_http "is_array( \$v ) && in_array( 'https://jetpack.wordpress.com', \$v, true ) && in_array( 'https://public-api.wordpress.com', \$v, true ) && in_array( 'https://*.api-us1.com', \$v, true ) && in_array( 'https://api.beehiiv.com', \$v, true ) && in_array( 'https://api.stripe.com', \$v, true )"
		expect 'the service of an erased connection should stay closed' "$SANDBOX" sandbox_sync_block_http "! in_array( 'https://news-api.apple.com', \$v, true )"
		expect 'a kept ESP should open only the providers it has credentials for' "$SANDBOX" sandbox_sync_block_http "! in_array( 'https://*.api.mailchimp.com', \$v, true ) && ! in_array( 'https://api.createsend.com', \$v, true )"
		expect 'the record should belong to this host and hold no credential' "$SANDBOX" sandbox_sync_connections "isset( \$v['_host'], \$v['_salt'], \$v['_live']['esp'] ) && false === strpos( json_encode( \$v ), 'live-esp-key' ) && false === strpos( json_encode( \$v ), 'live-beehiiv-key' )"
		history_has '^ +connections: kept: Jetpack, Newsletter ESP, Stripe, Newspack Manager' || fail 'the history should name the kept connections'
		wp plugin is-active woocommerce-gateway-stripe --path="$SANDBOX" || fail 'the gateway of a kept Stripe connection should stay active, although the source has it off'
		! wp plugin is-active ss-zapier-bridge --path="$SANDBOX" || fail 'a denylisted plugin should still be deactivated'
		wp plugin is-active stop-emails --path="$SANDBOX" || fail 'the Stop Emails plugin should stay active'
		;;

	paste-live)
		# Someone puts a key of the source on the sandbox. A sync without the
		# database brings no options of the source to compare with.
		set_text "$SANDBOX" newspack_integration_settings_beehiiv_api_key 'live-beehiiv-key'
		# And switches the sandbox's own Stripe account out of test mode.
		set_json "$SANDBOX" woocommerce_stripe_settings '{"enabled":"yes","testmode":"no","title":"Card","publishable_key":"pk_live_sandbox","secret_key":"sk_live_sandbox","test_publishable_key":"pk_test_sandbox","test_secret_key":"sk_test_sandbox"}'
		;;

	verify-pasted)
		record_is esp erased_same_as_live
		record_is jetpack kept
		expect 'a key of the source should be erased by a sync that brings no options' "$SANDBOX" newspack_integration_settings_beehiiv_api_key "'' === \$v"
		expect 'the rest of that connection goes with it' "$SANDBOX" newspack_newsletters_active_campaign_key 'null === $v'
		expect 'its service should be closed again' "$SANDBOX" sandbox_sync_block_http "array() === preg_grep( '/api-us1|beehiiv/', \$v ) && in_array( 'https://jetpack.wordpress.com', \$v, true )"

		record_is stripe kept_off
		expect 'Stripe outside test mode should keep every key and have its gateway disabled' "$SANDBOX" woocommerce_stripe_settings "'no' === \$v['testmode'] && '' === \$v['enabled'] && 'sk_live_sandbox' === \$v['secret_key'] && 'pk_live_sandbox' === \$v['publishable_key'] && 'sk_test_sandbox' === \$v['test_secret_key']"
		expect 'Stripe outside test mode should not be reachable' "$SANDBOX" sandbox_sync_block_http "! in_array( 'https://api.stripe.com', \$v, true )"
		! wp plugin is-active woocommerce-gateway-stripe --path="$SANDBOX" || fail 'the gateway of a Stripe connection kept outside test mode should be deactivated'
		;;

	*)
		fail "unknown phase: $PHASE"
		;;
esac

echo "connections [$PHASE]: ok"
