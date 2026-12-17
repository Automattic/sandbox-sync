<?php
/**
 * Sandbox connections: the integrations a sandbox may keep its own
 * connection to across a sync, instead of losing it to live's settings and
 * then to the safety rules.
 *
 * A connection is a set of options, kept or erased as a unit, plus the
 * plugin that uses them and the service it talks to. Everything decided
 * about one lives here as a pure function: what a sync does with it, which
 * values survive, which plugin is spared, which origin opens. The database
 * swap and the safety step only carry those decisions out.
 *
 * Two rules keep live's connections out, whatever is ticked:
 * - the first sync that meets a connection erases it, because a sandbox is
 *   usually a clone of live and its connections are live's until then;
 * - a connection whose settings identify the same account as live's is
 *   erased.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Connections {

	/**
	 * What this sandbox remembers about its connections. Survives the swap.
	 *  - <connection key> => the outcome of the last sync. A connection with
	 *    an entry has been decided once on this sandbox.
	 *  - _host: the host the record was written on. A copy of this database
	 *    that serves another host is another sandbox, and starts over.
	 */
	const OPT_STATE = 'sandbox_sync_connections';

	const KEPT                = 'kept';
	const KEPT_OFF            = 'kept_off';
	const NONE                = 'none';
	const ERASED              = 'erased';
	const ERASED_FIRST_SYNC   = 'erased_first_sync';
	const ERASED_SAME_AS_LIVE = 'erased_same_as_live';
	const ERASED_CLOSED       = 'erased_closed';

	const OUTCOMES = array(
		self::KEPT,
		self::KEPT_OFF,
		self::NONE,
		self::ERASED,
		self::ERASED_FIRST_SYNC,
		self::ERASED_SAME_AS_LIVE,
		self::ERASED_CLOSED,
	);

	/**
	 * The connections, in display order. Each entry:
	 *  - label, help: for the sync options
	 *  - exact, patterns: its options, kept or erased as a unit (fnmatch
	 *    patterns, case-insensitive)
	 *  - companions, companion_patterns: options that belong to the account
	 *    without being credentials; kept with the unit, left alone by an
	 *    erase and by the scrub rules
	 *  - always_delete: never kept and never left behind
	 *  - plugins: its own plugin, by exact file: a pattern would spare
	 *    every other plugin that matches it
	 *  - origins: its service. Fixed, never derived from a stored value.
	 *    A host starting with "*." stands for any subdomain.
	 *
	 * @return array[]
	 */
	public static function registry() {
		$esp_patterns = (array) apply_filters( 'sandbox_sync_newsletter_scrub_patterns', Safety::NEWSLETTER_OPTION_PATTERNS );
		$esp_fields   = array();
		// Integrations built on Newspack's integrations framework. "esp" is
		// Reader Activation's own: it holds no credential, only the audience
		// and list choices, which belong to the account all the same.
		foreach ( array( 'beehiiv', 'activecampaign', 'esp' ) as $integration ) {
			if ( 'esp' !== $integration ) {
				$esp_patterns[] = 'newspack_integration_settings_' . $integration . '_*';
			}
			foreach ( array( 'incoming_fields', 'outgoing_fields', 'metadata_prefix' ) as $kind ) {
				$esp_fields[] = 'newspack_integration_' . $kind . '_' . $integration;
			}
		}
		$esp_patterns[] = 'newspack_beehiiv_*';
		$esp_origins    = array();
		foreach ( self::ESP_ORIGINS as $origins ) {
			$esp_origins = array_merge( $esp_origins, $origins );
		}

		return array(
			'jetpack'    => array(
				'label'         => 'Jetpack',
				'help'          => 'The site connection, and the tokens of users who have the same ID and login on live. Connect Jetpack with a user that exists on live, or reconnect that user after a sync. Publicize, subscriptions and enhanced distribution stay off.',
				'exact'              => array( 'jetpack_options', 'jetpack_private_options' ),
				'patterns'           => array(),
				'companions'         => array(),
				'companion_patterns' => array(),
				'always_delete' => array( 'jetpack_secrets' ),
				'plugins'       => array( 'jetpack/jetpack.php' ),
				'origins'       => array( 'https://jetpack.wordpress.com', 'https://public-api.wordpress.com' ),
			),
			'apple-news' => array(
				'label'         => 'Apple News',
				'help'          => 'The channel, API key and secret of Publish to Apple News. Posts synced from live still carry the article IDs of live\'s channel.',
				'exact'              => array( 'apple_news_settings' ),
				'patterns'           => array(),
				'companions'         => array(),
				'companion_patterns' => array(),
				'always_delete' => array(),
				'plugins'       => array( 'publish-to-apple-news/apple-news.php' ),
				'origins'       => array( 'https://news-api.apple.com' ),
			),
			'esp'        => array(
				'label'         => 'Newsletter ESP',
				'help'          => 'The newsletter provider and its keys, including beehiiv and ActiveCampaign through Newspack\'s integrations, with the audience and list choices that go with the account. A second key for the same account as live\'s is not always detected: use a test account. That account receives the reader data this sandbox syncs to it.',
				'exact'              => Safety::NEWSLETTER_OPTIONS_TO_DELETE,
				'patterns'           => array_values( array_unique( $esp_patterns ) ),
				// The list choices, under their current names and the ones
				// they are migrated from.
				'companions'         => array_merge(
					$esp_fields,
					array(
						'newspack_reader_activation_mailchimp_audience_id',
						'newspack_reader_activation_mailchimp_reader_default_status',
						'newspack_reader_activation_active_campaign_master_list',
						'newspack_reader_activation_constant_contact_list_id',
						'newspack_reader_activation_sync_esp_delete',
					)
				),
				'companion_patterns' => array( 'newspack_integration_settings_esp_*' ),
				'always_delete' => array(),
				'plugins'       => array( 'newspack-newsletters/newspack-newsletters.php' ),
				// Every supported provider: what setting one up may reach.
				// A kept connection opens only those it has credentials for.
				'origins'       => array_values( array_unique( $esp_origins ) ),
			),
			'stripe'     => array(
				'label'         => 'Stripe',
				'help'          => 'The settings of WooCommerce Stripe Gateway. Kept working only in test mode, and only test keys may reach Stripe from a sandbox.',
				'exact'              => array( 'woocommerce_stripe_settings', 'woocommerce_stripe_account_settings', 'woocommerce_stripe_api_settings' ),
				'patterns'           => array(),
				'companions'         => array(),
				'companion_patterns' => array(),
				'always_delete' => array(),
				'plugins'       => array( 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php' ),
				'origins'       => array( 'https://api.stripe.com' ),
			),
			'manager'    => array(
				'label'         => 'Newspack Manager',
				'help'          => 'The key this sandbox\'s own hub issued to it. While ticked, and once this sandbox has a hub address of its own, the plugin is not deactivated, so that hub can issue one.',
				'exact'              => array( 'newspack_manager_api_key', 'newspack_manager_last_request', 'newspack_manager_request_domain' ),
				'patterns'           => array(),
				'companions'         => array(),
				'companion_patterns' => array(),
				'always_delete' => array(),
				'plugins'       => array( 'newspack-manager/newspack-manager.php' ),
				'origins'       => array(),
			),
		);
	}

	/** @return string[] Connection keys, in display order. */
	public static function keys() {
		return array_keys( self::registry() );
	}

	/**
	 * @param string $key Connection key.
	 * @return string Its label, or the key itself when it is unknown.
	 */
	public static function label( $key ) {
		$registry = self::registry();
		return isset( $registry[ $key ] ) ? $registry[ $key ]['label'] : (string) $key;
	}

	/**
	 * The connections a job keeps, from its `connections` option. Anything
	 * but a list means all of them: that is the default, and what a job
	 * created before this option existed gets.
	 *
	 * @param mixed $raw The option as given.
	 * @return string[] Known keys, in display order.
	 */
	public static function clean_selection( $raw ) {
		if ( ! is_array( $raw ) ) {
			return self::keys();
		}
		return array_values( array_intersect( self::keys(), array_filter( $raw, 'is_string' ) ) );
	}

	/**
	 * The host this site answers on, as the record stores it.
	 *
	 * @return string Lower-case host, with the port when there is one.
	 */
	public static function site_host() {
		$parts = wp_parse_url( home_url() );
		$host  = is_array( $parts ) && ! empty( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		return '' !== $host && ! empty( $parts['port'] ) ? $host . ':' . (int) $parts['port'] : $host;
	}

	/**
	 * The connections decided before on this sandbox, reduced to what can
	 * be trusted: known connections with a known outcome, and nothing at
	 * all when the record was written on another host.
	 *
	 * @return array<string,string> key => outcome.
	 */
	public static function record() {
		$stored = get_option( self::OPT_STATE );
		if ( ! is_array( $stored ) || ! isset( $stored['_host'] ) || '' === self::site_host() || self::site_host() !== $stored['_host'] ) {
			return array();
		}
		$outcomes = array();
		foreach ( self::keys() as $key ) {
			if ( isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) && in_array( $stored[ $key ], self::OUTCOMES, true ) ) {
				$outcomes[ $key ] = $stored[ $key ];
			}
		}
		return $outcomes;
	}

	/**
	 * The record to store once a sync has settled every connection.
	 *
	 * @param array $outcomes key => outcome.
	 * @return array The option value.
	 */
	public static function state_to_store( $outcomes ) {
		$state = array();
		foreach ( self::keys() as $key ) {
			if ( isset( $outcomes[ $key ] ) && in_array( $outcomes[ $key ], self::OUTCOMES, true ) ) {
				$state[ $key ] = $outcomes[ $key ];
			}
		}
		$state['_host'] = self::site_host();
		return $state;
	}

	/**
	 * The options of one connection among a table's option names. Knife
	 * backup copies are not among them, even where a pattern matches: a
	 * kept connection does not carry them (see backup_names()).
	 *
	 * @param string   $key             Connection key.
	 * @param string[] $all_names       Every option name of the table.
	 * @param bool     $with_companions Include the companions: yes to keep the unit, no to erase it.
	 * @return string[] Sorted names.
	 */
	public static function option_names( $key, $all_names, $with_companions = true ) {
		$registry = self::registry();
		if ( ! isset( $registry[ $key ] ) ) {
			return array();
		}
		$entry    = $registry[ $key ];
		$exact    = $with_companions ? array_merge( $entry['exact'], $entry['companions'] ) : $entry['exact'];
		$patterns = $with_companions ? array_merge( $entry['patterns'], $entry['companion_patterns'] ) : $entry['patterns'];
		$names    = array_merge(
			array_intersect( (array) $all_names, $exact ),
			Safety::match_patterns( $patterns, (array) $all_names )
		);
		$names = array_values(
			array_unique(
				array_filter(
					$names,
					static function ( $name ) {
						return is_string( $name ) && '' === Safety::knife_backup_original( $name );
					}
				)
			)
		);
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * The Knife backup copies of one connection's options, and of what it
	 * always deletes, among a table's option names. Those of its companions
	 * are not included: an erase leaves companions alone, and the scrub
	 * rule handles their copies like any other.
	 *
	 * @param string   $key       Connection key.
	 * @param string[] $all_names Every option name of the table.
	 * @return string[] Sorted names.
	 */
	public static function backup_names( $key, $all_names ) {
		$registry = self::registry();
		if ( ! isset( $registry[ $key ] ) ) {
			return array();
		}
		$names = array();
		foreach ( (array) $all_names as $name ) {
			$original = is_string( $name ) ? Safety::knife_backup_original( $name ) : '';
			if ( '' !== $original && ( in_array( $original, $registry[ $key ]['always_delete'], true ) || array() !== self::option_names( $key, array( $original ), false ) ) ) {
				$names[] = $name;
			}
		}
		$names = array_values( array_unique( $names ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * What a Knife backup copy of a connection's option becomes, kept or
	 * not: what its original becomes when erased. A backup copy on a
	 * sandbox is a copy of what a clone held, which is live's, and nothing
	 * on the sandbox reads it.
	 *
	 * @param string $key   Connection key.
	 * @param string $name  The backup copy's name, one of backup_names().
	 * @param mixed  $value Its current value.
	 * @return mixed Null to delete the option, else the value to store.
	 */
	public static function backup_value( $key, $name, $value ) {
		$original = Safety::knife_backup_original( $name );
		$registry = self::registry();
		if ( isset( $registry[ $key ] ) && in_array( $original, $registry[ $key ]['always_delete'], true ) ) {
			return null;
		}
		return self::erased_value( $key, $original, $value );
	}

	// -- Deciding the outcome ---------------------------------------------------------

	// ESP options that hold a credential: having one is being connected.
	const ESP_CREDENTIALS = array(
		'newspack_mailchimp_api_key',
		'newspack_newsletters_mailchimp_api_key',
		'newspack_newsletters_active_campaign_key',
		'newspack_newsletters_constant_contact_api_access_token',
		'newspack_newsletters_constant_contact_api_refresh_token',
		'newspack_newsletters_campaign_monitor_api_key',
		'newspack_newsletters_letterhead_api_key',
		'newspack_integration_settings_beehiiv_api_key',
		'newspack_integration_settings_activecampaign_api_key',
	);

	// ESP options stored beside a credential that name the account. Two
	// keys can open the same account; these catch that where they exist.
	const ESP_IDENTIFIERS = array(
		'newspack_newsletters_active_campaign_url',
		'newspack_newsletters_campaign_monitor_client_id',
		'newspack_integration_settings_beehiiv_publication_id',
		'newspack_integration_settings_activecampaign_api_url',
	);

	const ESP_URL_FIELDS = array(
		'newspack_newsletters_active_campaign_url',
		'newspack_integration_settings_activecampaign_api_url',
	);

	// The service behind each ESP credential. Two providers give every
	// account its own API host, hence the host suffixes.
	const ESP_ORIGINS = array(
		'newspack_mailchimp_api_key'                               => array( 'https://*.api.mailchimp.com' ),
		'newspack_newsletters_mailchimp_api_key'                   => array( 'https://*.api.mailchimp.com' ),
		'newspack_newsletters_active_campaign_key'                 => array( 'https://*.api-us1.com' ),
		'newspack_integration_settings_activecampaign_api_key'     => array( 'https://*.api-us1.com' ),
		'newspack_newsletters_constant_contact_api_access_token'   => array( 'https://api.cc.email', 'https://authz.constantcontact.com' ),
		'newspack_newsletters_constant_contact_api_refresh_token'  => array( 'https://api.cc.email', 'https://authz.constantcontact.com' ),
		'newspack_newsletters_campaign_monitor_api_key'            => array( 'https://api.createsend.com' ),
		// Promotions served into newsletters, not an email provider. Its key
		// is kept with the ESP all the same, and must reach the service.
		'newspack_newsletters_letterhead_api_key'                  => array( 'https://api.tryletterhead.com' ),
		'newspack_integration_settings_beehiiv_api_key'            => array( 'https://api.beehiiv.com' ),
	);

	const APPLE_NEWS_CREDENTIALS = array( 'api_key', 'api_secret', 'api_config_file', 'api_config_file_input' );
	const APPLE_NEWS_MATCH       = array( 'api_key', 'api_channel', 'api_config_file', 'api_config_file_input' );

	const STRIPE_CREDENTIALS = array( 'test_secret_key', 'test_publishable_key', 'secret_key', 'publishable_key', 'refresh_token', 'test_refresh_token' );

	/**
	 * The options an outcome is decided from.
	 *
	 * @param string $key Connection key.
	 * @return string[] Option names.
	 */
	public static function identity_names( $key ) {
		switch ( $key ) {
			case 'jetpack':
				return array( 'jetpack_options', 'jetpack_private_options' );
			case 'apple-news':
				return array( 'apple_news_settings' );
			case 'esp':
				return array_merge( self::ESP_CREDENTIALS, self::ESP_IDENTIFIERS );
			case 'stripe':
				return array( 'woocommerce_stripe_settings' );
			case 'manager':
				return array( 'newspack_manager_api_key' );
		}
		return array();
	}

	/**
	 * What identifies the account behind a connection's settings.
	 *
	 * @param string $key    Connection key.
	 * @param array  $values Option name => value, as the plugin stores it.
	 * @return array{credentials:array<string,string>,match:array<string,string>} `credentials`: the
	 *               non-empty credentials, without which there is no connection. `match`: the non-empty
	 *               fields compared with live's; one equal field means the same account.
	 */
	public static function identity( $key, $values ) {
		$values      = is_array( $values ) ? $values : array();
		$credentials = array();
		$match       = array();
		$option      = static function ( $name ) use ( $values ) {
			return isset( $values[ $name ] ) && is_array( $values[ $name ] ) ? $values[ $name ] : array();
		};

		switch ( $key ) {
			case 'jetpack':
				$id    = self::text( $option( 'jetpack_options' )['id'] ?? '' );
				$token = self::text( $option( 'jetpack_private_options' )['blog_token'] ?? '' );
				if ( '' !== $id && '0' !== $id && '' !== $token ) {
					$credentials['blog_token'] = $token;
					$match['id']               = $id;
					$match['blog_token']       = $token;
				}
				break;

			case 'apple-news':
				$settings = $option( 'apple_news_settings' );
				foreach ( self::APPLE_NEWS_CREDENTIALS as $field ) {
					$credentials[ $field ] = self::text( $settings[ $field ] ?? '' );
				}
				foreach ( self::APPLE_NEWS_MATCH as $field ) {
					$match[ $field ] = self::text( $settings[ $field ] ?? '' );
				}
				break;

			case 'esp':
				foreach ( self::ESP_CREDENTIALS as $name ) {
					$credentials[ $name ] = self::text( $values[ $name ] ?? '' );
				}
				$match = $credentials;
				foreach ( self::ESP_IDENTIFIERS as $name ) {
					$text           = self::text( $values[ $name ] ?? '' );
					$match[ $name ] = in_array( $name, self::ESP_URL_FIELDS, true ) ? self::url_host( $text ) : $text;
				}
				break;

			case 'stripe':
				$settings = $option( 'woocommerce_stripe_settings' );
				foreach ( self::STRIPE_CREDENTIALS as $field ) {
					$credentials[ $field ] = self::text( $settings[ $field ] ?? '' );
				}
				// Only the live-mode key says "this is live's account": the
				// test keys of that account are what a sandbox should use.
				$match['secret_key'] = $credentials['secret_key'];
				break;

			case 'manager':
				$credentials['api_key'] = self::text( $values['newspack_manager_api_key'] ?? '' );
				$match                  = $credentials;
				break;
		}

		$non_empty = static function ( $value ) {
			return '' !== $value;
		};
		return array(
			'credentials' => array_filter( $credentials, $non_empty ),
			'match'       => array_filter( $match, $non_empty ),
		);
	}

	/**
	 * Whether the Stripe settings are in test mode. Only an explicit "yes"
	 * counts: a missing value is not taken for the safe one.
	 *
	 * @param array $values Option name => value.
	 * @return bool
	 */
	public static function stripe_test_mode( $values ) {
		$settings = is_array( $values ) && isset( $values['woocommerce_stripe_settings'] ) ? $values['woocommerce_stripe_settings'] : null;
		return is_array( $settings ) && isset( $settings['testmode'] ) && 'yes' === $settings['testmode'];
	}

	/**
	 * What a sync does with one connection.
	 *
	 * @param string     $key     Connection key.
	 * @param bool       $ticked  Whether the sync is asked to keep it.
	 * @param bool       $seen    Whether an earlier sync decided it on this sandbox.
	 * @param array      $sandbox The sandbox's identity options: name => value.
	 * @param array|null $live    Live's incoming ones, or null when this sync replaces no options.
	 * @return string One of the outcome constants.
	 */
	public static function decide( $key, $ticked, $seen, $sandbox, $live ) {
		if ( ! $ticked ) {
			return self::ERASED;
		}
		// Before the first-sync rule: a sandbox with no credentials loses
		// nothing, and should not be told a connection was erased. Live's
		// incoming values are erased all the same, and the connection now
		// counts as decided: what is set up afterwards is the sandbox's own.
		$own = self::identity( $key, $sandbox );
		if ( empty( $own['credentials'] ) ) {
			return self::NONE;
		}
		if ( ! $seen ) {
			return self::ERASED_FIRST_SYNC;
		}
		if ( 'stripe' === $key && self::stripe_test_mode( $sandbox ) ) {
			return self::KEPT;
		}
		// One identifying value in common is the same account, under whichever
		// option either side holds it: a provider may read a key from an older
		// option name that live never rewrote. A sync that brings no live
		// options has nothing to compare with, and leaves the connection as
		// it is.
		if ( null !== $live && array() !== array_intersect( array_values( $own['match'] ), array_values( self::identity( $key, $live )['match'] ) ) ) {
			return self::ERASED_SAME_AS_LIVE;
		}
		return 'stripe' === $key ? self::KEPT_OFF : self::KEPT;
	}

	/**
	 * The outcome of every connection, in display order.
	 *
	 * @param string[]   $ticked  Connections the sync is asked to keep.
	 * @param array      $record  record(): the connections decided before.
	 * @param array      $sandbox The sandbox's identity options: name => value.
	 * @param array|null $live    Live's incoming ones, or null when this sync replaces no options.
	 * @return array<string,string> key => outcome.
	 */
	public static function decide_all( $ticked, $record, $sandbox, $live ) {
		$outcomes = array();
		foreach ( self::keys() as $key ) {
			$outcomes[ $key ] = self::decide( $key, in_array( $key, (array) $ticked, true ), isset( $record[ $key ] ), $sandbox, $live );
		}
		return $outcomes;
	}

	/**
	 * The outcomes of a sync over a sandbox a failed sync left closed. Such a
	 * sync ignores the record, because the options in place are live's copy
	 * from the failed sync: a connection it erases for want of a record is
	 * erased because of the closed state, and says so.
	 *
	 * @param array<string,string> $outcomes key => outcome, from decide_all() with no record.
	 * @return array<string,string>
	 */
	public static function over_closed_sandbox( $outcomes ) {
		foreach ( $outcomes as $key => $outcome ) {
			if ( self::ERASED_FIRST_SYNC === $outcome ) {
				$outcomes[ $key ] = self::ERASED_CLOSED;
			}
		}
		return $outcomes;
	}

	/**
	 * This site's identity options, read through the options API. For a
	 * sync that replaces no options: the swap step reads both tables itself.
	 *
	 * @return array Option name => value, for the options that exist.
	 */
	public static function current_values() {
		$values = array();
		foreach ( self::keys() as $key ) {
			foreach ( self::identity_names( $key ) as $name ) {
				$value = get_option( $name, null );
				if ( null !== $value ) {
					$values[ $name ] = $value;
				}
			}
		}
		return $values;
	}

	/**
	 * Whether an outcome leaves the connection without settings.
	 *
	 * @param string $outcome Outcome.
	 * @return bool
	 */
	public static function is_erased( $outcome ) {
		return ! self::protects( $outcome );
	}

	/**
	 * Whether an outcome keeps the sandbox's settings, working or not.
	 *
	 * @param string $outcome Outcome.
	 * @return bool
	 */
	public static function protects( $outcome ) {
		return self::KEPT === $outcome || self::KEPT_OFF === $outcome;
	}

	// -- Values ---------------------------------------------------------------------

	const APPLE_NEWS_API_FIELDS = array( 'api_key', 'api_secret', 'api_channel', 'api_config_file', 'api_config_file_input' );

	/**
	 * What an erased option becomes. The erase is complete on purpose: once a
	 * connection has been erased, anything found in its options was entered
	 * on the sandbox, and that is what lets a later sync keep it.
	 *
	 * @param string $key   Connection key.
	 * @param string $name  Option name, one of the connection's.
	 * @param mixed  $value Its current value.
	 * @return mixed Null to delete the option, else the value to store.
	 */
	public static function erased_value( $key, $name, $value ) {
		if ( 'jetpack' === $key || 'manager' === $key ) {
			return null;
		}
		if ( 'apple-news' === $key && 'apple_news_settings' === $name && is_array( $value ) ) {
			foreach ( self::APPLE_NEWS_API_FIELDS as $field ) {
				if ( array_key_exists( $field, $value ) ) {
					$value[ $field ] = '';
				}
			}
			return $value;
		}
		if ( 'stripe' === $key && 'woocommerce_stripe_settings' === $name && is_array( $value ) ) {
			$value             = self::without_stripe_credentials( $value, true );
			$value['testmode'] = 'yes';
			if ( array_key_exists( 'enabled', $value ) ) {
				$value['enabled'] = '';
			}
			return $value;
		}
		if ( 'esp' === $key ) {
			if ( in_array( $name, Safety::NEWSLETTER_OPTIONS_TO_DELETE, true ) ) {
				return null;
			}
			if ( 'newspack_newsletters_service_provider' === $name ) {
				return 'manual';
			}
		}
		return is_array( $value ) ? array() : '';
	}

	/**
	 * What a kept option becomes. Only Stripe changes. Kept in test mode, its
	 * live-mode credentials are emptied, so that switching test mode off on
	 * the sandbox afterwards cannot reach a real account. Kept outside test
	 * mode, no key is touched and the gateway is disabled.
	 *
	 * @param string $key     Connection key.
	 * @param string $outcome The connection's outcome.
	 * @param string $name    Option name.
	 * @param mixed  $value   Its value on the sandbox.
	 * @return mixed The value to keep.
	 */
	public static function kept_value( $key, $outcome, $name, $value ) {
		if ( 'stripe' !== $key || 'woocommerce_stripe_settings' !== $name || ! is_array( $value ) ) {
			return $value;
		}
		if ( self::KEPT === $outcome ) {
			return self::without_stripe_credentials( $value, false );
		}
		// Kept outside test mode: every key stays, and the gateway is
		// disabled in its own settings. "Switched off" must not depend on the
		// plugin denylist or the HTTP block, which are rules one can untick.
		if ( self::KEPT_OFF === $outcome && array_key_exists( 'enabled', $value ) ) {
			$value['enabled'] = '';
		}
		return $value;
	}

	/**
	 * Stripe gateway settings without their credentials. A credential is
	 * recognised by its name, so one a later plugin release adds is covered.
	 *
	 * @param array $settings  woocommerce_stripe_settings.
	 * @param bool  $test_mode Empty the test-mode credentials as well.
	 * @return array
	 */
	private static function without_stripe_credentials( $settings, $test_mode ) {
		foreach ( $settings as $field => $value ) {
			$field = (string) $field;
			if ( ! $test_mode && 0 === strpos( $field, 'test_' ) ) {
				continue;
			}
			if ( 1 === preg_match( '/(_key|_secret|_token)$/', $field ) ) {
				$settings[ $field ] = '';
			} elseif ( 'webhook_data' === $field || 'test_webhook_data' === $field ) {
				$settings[ $field ] = array();
			}
		}
		return $settings;
	}

	/**
	 * A kept Jetpack connection without the user tokens that no longer belong
	 * to the same person. Tokens are bound to user IDs, and the users table
	 * comes from live: an ID that is someone else after the swap would hand
	 * that person another user's WordPress.com token. The site connection
	 * itself does not depend on any user and is kept.
	 *
	 * @param mixed $options         jetpack_options.
	 * @param mixed $private_options jetpack_private_options.
	 * @param int[] $same_person_ids User IDs with the same login before and after the swap.
	 * @return array{options:mixed,private:mixed,dropped:int}
	 */
	public static function filter_jetpack_tokens( $options, $private_options, $same_person_ids ) {
		$dropped = 0;
		$same    = array_map( 'intval', (array) $same_person_ids );
		if ( is_array( $private_options ) && isset( $private_options['user_tokens'] ) && is_array( $private_options['user_tokens'] ) ) {
			foreach ( array_keys( $private_options['user_tokens'] ) as $user_id ) {
				if ( ! in_array( (int) $user_id, $same, true ) ) {
					unset( $private_options['user_tokens'][ $user_id ] );
					++$dropped;
				}
			}
		}
		if ( is_array( $options ) && isset( $options['master_user'] ) && ! in_array( (int) $options['master_user'], $same, true ) ) {
			unset( $options['master_user'] );
		}
		return array(
			'options' => $options,
			'private' => $private_options,
			'dropped' => $dropped,
		);
	}

	// -- Plugins and services ----------------------------------------------------------

	const STRIPE_API_HOST = 'api.stripe.com';

	/**
	 * Plugins the safety step must not force-deactivate: the own plugin of
	 * each kept connection.
	 *
	 * The Manager plugin follows its own rule, and only when this sandbox
	 * has a hub address of its own. Then it is spared whenever its
	 * connection is ticked, whatever the outcome: it has to be active for
	 * the connection to be set up at all. Without one, it is deactivated,
	 * ticked or kept.
	 *
	 * @param array       $outcomes   key => outcome.
	 * @param string[]    $ticked     Connections the sync is asked to keep.
	 * @param string|null $hub_origin hub_origin(): the sandbox's own hub, or ''; null reads it.
	 * @return string[] Plugin files, relative to the plugins directory.
	 */
	public static function spared_plugins( $outcomes, $ticked, $hub_origin = null ) {
		$plugins = array();
		foreach ( self::registry() as $key => $entry ) {
			if ( 'manager' === $key ) {
				$own_hub = '' !== (string) ( null === $hub_origin ? self::hub_origin() : $hub_origin );
				$spared  = $own_hub && in_array( $key, (array) $ticked, true );
			} else {
				$spared = isset( $outcomes[ $key ] ) && self::KEPT === $outcomes[ $key ];
			}
			if ( $spared ) {
				$plugins = array_merge( $plugins, $entry['plugins'] );
			}
		}
		return array_values( array_unique( $plugins ) );
	}

	/**
	 * Top-level plugin directories that stay active across the swap when
	 * they were active on the sandbox: those of spared_plugins().
	 *
	 * @param array       $outcomes   key => outcome.
	 * @param string[]    $ticked     Connections the sync is asked to keep.
	 * @param string|null $hub_origin hub_origin(): the sandbox's own hub, or ''; null reads it.
	 * @return string[]
	 */
	public static function carried_plugin_tops( $outcomes, $ticked, $hub_origin = null ) {
		$tops = array();
		foreach ( self::spared_plugins( $outcomes, $ticked, $hub_origin ) as $plugin ) {
			$tops[] = (string) strtok( $plugin, '/' );
		}
		return array_values( array_unique( $tops ) );
	}

	/**
	 * Origin of the hub this sandbox was given as its own. Only an override
	 * counts: without one, the sandbox would reach live's hub, which it has
	 * no business calling.
	 *
	 * @param mixed $override The hub address; null reads this site's wp-config.php constant.
	 * @return string Origin, or '' when there is none or it is not https.
	 */
	public static function hub_origin( $override = null ) {
		if ( null === $override ) {
			$override = defined( 'NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE' ) ? constant( 'NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE' ) : '';
		}
		$parts = is_string( $override ) ? wp_parse_url( trim( $override ) ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! isset( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return '';
		}
		// A hostname and nothing else: "*.example" would read as a wildcard
		// entry once it is on the allowlist.
		if ( 1 !== preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $parts['host'] ) ) {
			return '';
		}
		return 'https://' . strtolower( $parts['host'] ) . ( ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * The service of one connection, as allowlist entries.
	 *
	 * @param string $key Connection key.
	 * @return string[] Origins; a host starting with "*." stands for any subdomain.
	 */
	public static function origins( $key ) {
		$registry = self::registry();
		if ( ! isset( $registry[ $key ] ) ) {
			return array();
		}
		$origins = $registry[ $key ]['origins'];
		if ( 'manager' === $key && '' !== self::hub_origin() ) {
			$origins[] = self::hub_origin();
		}
		return $origins;
	}

	/**
	 * Origins the sandbox may reach after a sync: the service of each kept
	 * connection, and nothing else. For the ESP that is the provider it has
	 * credentials for, not every provider: an open origin is open to every
	 * plugin, and another plugin may hold live's key for another provider.
	 *
	 * @param array      $outcomes key => outcome.
	 * @param array|null $values   The sandbox's identity options now; null reads them.
	 * @return string[]
	 */
	public static function allowed_origins( $outcomes, $values = null ) {
		$origins = array();
		foreach ( self::keys() as $key ) {
			if ( ! isset( $outcomes[ $key ] ) || self::KEPT !== $outcomes[ $key ] ) {
				continue;
			}
			if ( 'esp' !== $key ) {
				$origins = array_merge( $origins, self::origins( $key ) );
				continue;
			}
			$values = null === $values ? self::current_values() : $values;
			foreach ( self::ESP_ORIGINS as $name => $service ) {
				if ( '' !== self::text( isset( $values[ $name ] ) ? $values[ $name ] : '' ) ) {
					$origins = array_merge( $origins, $service );
				}
			}
		}
		return array_values( array_unique( $origins ) );
	}

	/**
	 * Whether an outbound request may go, beyond its origin being listed.
	 * An open origin is open to every plugin on the sandbox, not only to
	 * the one the connection belongs to, and the database is full of live's
	 * data. For Stripe that is not acceptable: only a request signed with a
	 * test-mode key is let through.
	 *
	 * @param string $url  Request URL.
	 * @param mixed  $args Request arguments, as the HTTP API has them.
	 * @return bool
	 */
	public static function request_permitted( $url, $args ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || self::STRIPE_API_HOST !== strtolower( $host ) ) {
			return true;
		}
		$credentials = self::request_credentials( $args );
		if ( empty( $credentials ) ) {
			return false;
		}
		// Every one of them: a test key must not vouch for a live key sent
		// beside it under a differently-cased header name.
		foreach ( $credentials as $credential ) {
			if ( 1 !== preg_match( '/^(sk|rk|pk)_test_./', $credential ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The API keys a request authenticates with: the token of each Bearer
	 * header, the user of each Basic one. An Authorization header that
	 * cannot be read counts as an empty key, which is no test key.
	 *
	 * @param mixed $args Request arguments.
	 * @return string[] One entry per Authorization header.
	 */
	private static function request_credentials( $args ) {
		$headers = is_array( $args ) && isset( $args['headers'] ) ? $args['headers'] : array();
		if ( is_string( $headers ) ) {
			$lines   = preg_split( '/\r\n|\r|\n/', $headers );
			$headers = array();
			foreach ( false === $lines ? array() : $lines as $line ) {
				$colon = strpos( $line, ':' );
				if ( false !== $colon ) {
					$headers[] = array( trim( substr( $line, 0, $colon ) ), trim( substr( $line, $colon + 1 ) ) );
				}
			}
		} else {
			$pairs = array();
			foreach ( is_array( $headers ) ? $headers : array() as $name => $value ) {
				$pairs[] = array( $name, $value );
			}
			$headers = $pairs;
		}
		$credentials = array();
		foreach ( $headers as $header ) {
			list( $name, $value ) = $header;
			if ( 'authorization' !== strtolower( (string) $name ) ) {
				continue;
			}
			$credential = '';
			if ( is_string( $value ) && 1 === preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $value, $bearer ) ) {
				$credential = $bearer[1];
			} elseif ( is_string( $value ) && 1 === preg_match( '/^\s*Basic\s+(\S+)\s*$/i', $value, $basic ) ) {
				$decoded    = base64_decode( $basic[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reading an HTTP Basic credential.
				$credential = false === $decoded ? '' : (string) strtok( $decoded, ':' );
			}
			$credentials[] = $credential;
		}
		return $credentials;
	}

	// -- Wording -----------------------------------------------------------------------

	/**
	 * Why a connection ended a sync the way it did, as the rest of a sentence.
	 *
	 * @param string $outcome Outcome.
	 * @return string
	 */
	public static function reason( $outcome ) {
		$reasons = array(
			self::KEPT                => 'kept',
			self::KEPT_OFF            => 'kept but switched off: Stripe is not in test mode on this sandbox',
			self::NONE                => 'nothing to keep, this sandbox has no credentials for it',
			self::ERASED              => 'erased, as chosen',
			self::ERASED_FIRST_SYNC   => 'erased: no earlier sync had recorded it, so it could have been live\'s',
			self::ERASED_SAME_AS_LIVE => 'erased: its settings on this sandbox were the same as live\'s',
			self::ERASED_CLOSED       => 'erased: a failed sync had left this sandbox closed, so its settings could have been live\'s',
		);
		return isset( $reasons[ $outcome ] ) ? $reasons[ $outcome ] : '';
	}

	/**
	 * One job log line per connection.
	 *
	 * @param array $outcomes key => outcome.
	 * @return string[]
	 */
	public static function log_lines( $outcomes ) {
		$lines = array();
		foreach ( self::keys() as $key ) {
			if ( isset( $outcomes[ $key ] ) && '' !== self::reason( $outcomes[ $key ] ) ) {
				$lines[] = self::label( $key ) . ': ' . self::reason( $outcomes[ $key ] ) . '.';
			}
		}
		return $lines;
	}

	/**
	 * The outcomes as one phrase, for the sync history. Connections with
	 * nothing to keep are left out: they are not news.
	 *
	 * @param mixed $outcomes key => outcome, as a sync report stores it.
	 * @return string '' when there is nothing to say.
	 */
	public static function describe( $outcomes ) {
		if ( ! is_array( $outcomes ) ) {
			return '';
		}
		$notes  = array(
			self::KEPT_OFF            => ' (switched off)',
			self::ERASED_FIRST_SYNC   => ' (first sync)',
			self::ERASED_SAME_AS_LIVE => ' (same as live\'s)',
			self::ERASED_CLOSED       => ' (sandbox was closed)',
		);
		$groups = array(
			'kept'   => array(),
			'erased' => array(),
		);
		foreach ( self::keys() as $key ) {
			$outcome = isset( $outcomes[ $key ] ) ? $outcomes[ $key ] : '';
			if ( self::NONE === $outcome || ! in_array( $outcome, self::OUTCOMES, true ) ) {
				continue;
			}
			$groups[ self::protects( $outcome ) ? 'kept' : 'erased' ][] = self::label( $key ) . ( isset( $notes[ $outcome ] ) ? $notes[ $outcome ] : '' );
		}
		$parts = array();
		foreach ( $groups as $group => $names ) {
			if ( ! empty( $names ) ) {
				$parts[] = $group . ': ' . implode( ', ', $names );
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * What to tell the person once the sync has ended: every connection
	 * they asked to keep that was not kept working, and why. One that was
	 * erased by choice, or had nothing to keep, needs no telling.
	 *
	 * @param array    $outcomes key => outcome.
	 * @param string[] $ticked   Connections the sync was asked to keep.
	 * @return string[] Sentences.
	 */
	public static function not_kept_notices( $outcomes, $ticked ) {
		// One sentence per reason, not per connection: a first sync on a
		// cloned sandbox would otherwise say the same thing five times.
		$groups = array(
			self::ERASED_SAME_AS_LIVE => array(),
			self::ERASED_FIRST_SYNC   => array(),
			self::ERASED_CLOSED       => array(),
			self::KEPT_OFF            => array(),
		);
		foreach ( self::keys() as $key ) {
			if ( isset( $outcomes[ $key ], $groups[ $outcomes[ $key ] ] ) && in_array( $key, (array) $ticked, true ) ) {
				$groups[ $outcomes[ $key ] ][] = self::label( $key );
			}
		}

		$notices = array();
		$same    = $groups[ self::ERASED_SAME_AS_LIVE ];
		if ( 1 === count( $same ) ) {
			$notices[] = $same[0] . ' was not kept: its settings on this sandbox were the same as live\'s, so they were erased.';
		} elseif ( ! empty( $same ) ) {
			$notices[] = self::list_of( $same ) . ' were not kept: their settings on this sandbox were the same as live\'s, so they were erased.';
		}
		$first = $groups[ self::ERASED_FIRST_SYNC ];
		if ( 1 === count( $first ) ) {
			$notices[] = $first[0] . ' was erased: no earlier sync had recorded it. Set it up again on this sandbox and later syncs keep it.';
		} elseif ( ! empty( $first ) ) {
			$notices[] = self::list_of( $first ) . ' were erased: no earlier sync had recorded them. Set them up again on this sandbox and later syncs keep them.';
		}
		$closed = $groups[ self::ERASED_CLOSED ];
		if ( 1 === count( $closed ) ) {
			$notices[] = $closed[0] . ' was erased: a failed sync had left this sandbox closed, so its settings could have been live\'s. If this sandbox needs it, set it up again and later syncs keep it.';
		} elseif ( ! empty( $closed ) ) {
			$notices[] = self::list_of( $closed ) . ' were erased: a failed sync had left this sandbox closed, so their settings could have been live\'s. If this sandbox needs them, set them up again and later syncs keep them.';
		}
		if ( ! empty( $groups[ self::KEPT_OFF ] ) ) {
			$notices[] = 'Stripe was kept but stays switched off: it is not in test mode on this sandbox.';
		}
		return $notices;
	}

	/**
	 * Names as a phrase: "A", "A and B", "A, B and C".
	 *
	 * @param string[] $names At least one name.
	 * @return string
	 */
	private static function list_of( $names ) {
		$last = array_pop( $names );
		return empty( $names ) ? (string) $last : implode( ', ', $names ) . ' and ' . $last;
	}

	/**
	 * What to say next to the Manager tickbox about the hub this sandbox
	 * points at. Pure function (unit-tested).
	 *
	 * @param bool   $has_default_hub Whether the site has a default hub address.
	 * @param string $hub_origin      hub_origin(): the sandbox's own hub, or ''.
	 * @return string The warning, or ''.
	 */
	public static function manager_warning( $has_default_hub, $hub_origin ) {
		return $has_default_hub && '' === $hub_origin
			? 'This sandbox has no hub address of its own, so Newspack Manager points at the same hub as live, and each sync deactivates it. Define NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE in wp-config.php.'
			: '';
	}

	/**
	 * Each connection as the sync options show it: where the last sync left
	 * it, what to watch out for, and whether its service can be reached now.
	 *
	 * @return array[] key => [ label, help, state, warnings, open, offline, can_open ].
	 */
	public static function status() {
		$record  = self::record();
		$values  = self::current_values();
		$allowed = get_option( Safety::OPT_BLOCK_HTTP );
		$status  = array();
		foreach ( self::registry() as $key => $entry ) {
			$origins = self::origins( $key );
			// What it has to reach to work. A newsletter ESP needs the providers
			// it has credentials for, which is what a sync opens for it; with no
			// credentials it needs them all, so that any of them can be set up.
			$needed = $origins;
			if ( 'esp' === $key ) {
				$own    = self::allowed_origins( array( 'esp' => self::KEPT ), $values );
				$needed = empty( $own ) ? $origins : $own;
			}
			$warnings = array();
			// Only once a sync has recorded Stripe: before that the next sync
			// erases it, whatever mode it is in.
			if ( 'stripe' === $key && isset( $record['stripe'] ) && ! empty( self::identity( 'stripe', $values )['credentials'] ) && ! self::stripe_test_mode( $values ) ) {
				$warnings[] = 'Stripe is not in test mode on this sandbox, so a sync keeps its settings but leaves it switched off.';
			}
			if ( 'manager' === $key && '' !== self::manager_warning( defined( 'NEWSPACK_GOOGLE_OAUTH_PROXY' ), self::hub_origin() ) ) {
				$warnings[] = self::manager_warning( true, '' );
			}
			$status[ $key ] = array(
				'label'    => $entry['label'],
				'help'     => $entry['help'],
				'state'    => isset( $record[ $key ] )
					? 'After the last sync: ' . self::reason( $record[ $key ] ) . '.'
					: 'The first sync erases it, since it may still be live\'s. Set it up after that sync, and later syncs keep it while this box is ticked.',
				'warnings' => $warnings,
				// No allowlist means outbound requests are not blocked at all.
				'open'     => ! is_array( $allowed ) || ( ! empty( $needed ) && array() === array_diff( $needed, $allowed ) ),
				// Jetpack alone needs more than its service: see
				// Safety::allow_connection(), which lifts its offline mode too.
				'offline'  => 'jetpack' === $key && Safety::jetpack_kept_offline(),
				// Not before a sync has recorded it, nor while a failed sync left
				// the sandbox closed: see Safety::allow_connection().
				'can_open' => ! empty( $origins ) && isset( $record[ $key ] ) && null === Sync_Runner::left_swapped(),
			);
		}
		return $status;
	}

	/**
	 * The host of an account URL, however it was typed: with or without a
	 * scheme, a path or capitals.
	 *
	 * @param string $url Stored URL.
	 * @return string Lower-case host, or '' for an empty value.
	 */
	private static function url_host( $url ) {
		$rest = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', trim( (string) $url ) );
		return strtolower( (string) strtok( $rest, '/?#' ) );
	}

	/**
	 * A stored value as comparable text: scalars trimmed, anything else empty.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private static function text( $value ) {
		return is_scalar( $value ) && ! is_bool( $value ) ? trim( (string) $value ) : '';
	}
}
