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
	 * The last outcome per connection: key => outcome. A connection with an
	 * entry has been decided once on this sandbox. Survives the swap.
	 */
	const OPT_STATE = 'sandbox_sync_connections';

	const KEPT                = 'kept';
	const KEPT_OFF            = 'kept_off';
	const NONE                = 'none';
	const ERASED              = 'erased';
	const ERASED_FIRST_SYNC   = 'erased_first_sync';
	const ERASED_SAME_AS_LIVE = 'erased_same_as_live';

	const OUTCOMES = array(
		self::KEPT,
		self::KEPT_OFF,
		self::NONE,
		self::ERASED,
		self::ERASED_FIRST_SYNC,
		self::ERASED_SAME_AS_LIVE,
	);

	/**
	 * The connections, in display order. Each entry:
	 *  - label, help: for the sync options
	 *  - exact, patterns: its options, kept or erased as a unit (fnmatch
	 *    patterns, case-insensitive)
	 *  - companions: options that belong to the account without being
	 *    credentials; kept with the unit, left alone by an erase
	 *  - always_delete: never kept and never left behind
	 *  - plugins: its own plugin, by exact file: a pattern would spare
	 *    every other plugin that matches it
	 *  - origins: its service. Fixed, never derived from a stored value.
	 *    A host starting with "*." stands for any subdomain.
	 *
	 * @return array[]
	 */
	public static function registry() {
		$integrations = array( 'beehiiv', 'activecampaign' );
		$esp_patterns = (array) apply_filters( 'sandbox_sync_newsletter_scrub_patterns', Safety::NEWSLETTER_OPTION_PATTERNS );
		$esp_fields   = array();
		foreach ( $integrations as $integration ) {
			$esp_patterns[] = 'newspack_integration_settings_' . $integration . '_*';
			foreach ( array( 'incoming_fields', 'outgoing_fields', 'metadata_prefix' ) as $kind ) {
				$esp_fields[] = 'newspack_integration_' . $kind . '_' . $integration;
			}
		}
		$esp_patterns[] = 'newspack_beehiiv_*';

		return array(
			'jetpack'    => array(
				'label'         => 'Jetpack',
				'help'          => 'The site connection, and the tokens of users who have the same ID and login on live. Connect Jetpack with a user that exists on live, or reconnect that user after a sync. Publicize, subscriptions and enhanced distribution stay off.',
				'exact'         => array( 'jetpack_options', 'jetpack_private_options' ),
				'patterns'      => array(),
				'companions'    => array(),
				'always_delete' => array( 'jetpack_secrets' ),
				'plugins'       => array( 'jetpack/jetpack.php' ),
				'origins'       => array( 'https://jetpack.wordpress.com', 'https://public-api.wordpress.com' ),
			),
			'apple-news' => array(
				'label'         => 'Apple News',
				'help'          => 'The channel, API key and secret of Publish to Apple News. Posts synced from live still carry the article IDs of live\'s channel.',
				'exact'         => array( 'apple_news_settings' ),
				'patterns'      => array(),
				'companions'    => array(),
				'always_delete' => array(),
				'plugins'       => array( 'publish-to-apple-news/apple-news.php' ),
				'origins'       => array( 'https://news-api.apple.com' ),
			),
			'esp'        => array(
				'label'         => 'Newsletter ESP',
				'help'          => 'The newsletter provider and its keys, including beehiiv and ActiveCampaign through Newspack\'s integrations (beehiiv also needs NEWSPACK_BEEHIIV_ENABLED in this sandbox\'s wp-config.php). A second key for the same account as live\'s is not detected: use a test account.',
				'exact'         => Safety::NEWSLETTER_OPTIONS_TO_DELETE,
				'patterns'      => array_values( array_unique( $esp_patterns ) ),
				'companions'    => array_merge(
					$esp_fields,
					array(
						'newspack_reader_activation_mailchimp_audience_id',
						'newspack_reader_activation_active_campaign_master_list',
						'newspack_reader_activation_constant_contact_list_id',
					)
				),
				'always_delete' => array(),
				'plugins'       => array( 'newspack-newsletters/newspack-newsletters.php' ),
				'origins'       => array(
					'https://*.api.mailchimp.com',
					'https://*.api-us1.com',
					'https://api.cc.email',
					'https://authz.constantcontact.com',
					'https://api.createsend.com',
					'https://api.beehiiv.com',
				),
			),
			'stripe'     => array(
				'label'         => 'Stripe',
				'help'          => 'The settings of WooCommerce Stripe Gateway. Kept working only in test mode, and only test keys may reach Stripe from a sandbox.',
				'exact'         => array( 'woocommerce_stripe_settings', 'woocommerce_stripe_account_settings', 'woocommerce_stripe_api_settings' ),
				'patterns'      => array(),
				'companions'    => array(),
				'always_delete' => array(),
				'plugins'       => array( 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php' ),
				'origins'       => array( 'https://api.stripe.com' ),
			),
			'manager'    => array(
				'label'         => 'Newspack Manager',
				'help'          => 'The key this sandbox\'s own hub issued to it. While ticked, the plugin is not deactivated, so a hub can issue one.',
				'exact'         => array( 'newspack_manager_api_key', 'newspack_manager_last_request', 'newspack_manager_request_domain' ),
				'patterns'      => array(),
				'companions'    => array(),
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
	 * The stored record, reduced to what can be trusted: known connections
	 * with a known outcome.
	 *
	 * @return array<string,string> key => outcome.
	 */
	public static function record() {
		$stored = get_option( self::OPT_STATE );
		$record = array();
		if ( ! is_array( $stored ) ) {
			return $record;
		}
		foreach ( self::keys() as $key ) {
			if ( isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) && in_array( $stored[ $key ], self::OUTCOMES, true ) ) {
				$record[ $key ] = $stored[ $key ];
			}
		}
		return $record;
	}

	/**
	 * The options of one connection among a table's option names.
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
		$entry = $registry[ $key ];
		$exact = $with_companions ? array_merge( $entry['exact'], $entry['companions'] ) : $entry['exact'];
		$names = array_merge(
			array_intersect( (array) $all_names, $exact ),
			Safety::match_patterns( $entry['patterns'], (array) $all_names )
		);
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		sort( $names, SORT_STRING );
		return $names;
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
					$match[ $name ] = in_array( $name, self::ESP_URL_FIELDS, true ) ? strtolower( rtrim( $text, '/' ) ) : $text;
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
		if ( ! $seen ) {
			return self::ERASED_FIRST_SYNC;
		}
		$own = self::identity( $key, $sandbox );
		if ( empty( $own['credentials'] ) ) {
			return self::NONE;
		}
		if ( 'stripe' === $key && self::stripe_test_mode( $sandbox ) ) {
			return self::KEPT;
		}
		if ( null !== $live ) {
			$theirs = self::identity( $key, $live );
			foreach ( $own['match'] as $field => $value ) {
				if ( isset( $theirs['match'][ $field ] ) && $theirs['match'][ $field ] === $value ) {
					return self::ERASED_SAME_AS_LIVE;
				}
			}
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
	 * What a kept option becomes. Only Stripe kept in test mode changes: its
	 * live-mode credentials are emptied, so that switching test mode off on
	 * the sandbox afterwards cannot reach a real account. Kept outside test
	 * mode, nothing is touched: those settings are switched off, not used.
	 *
	 * @param string $key     Connection key.
	 * @param string $outcome The connection's outcome.
	 * @param string $name    Option name.
	 * @param mixed  $value   Its value on the sandbox.
	 * @return mixed The value to keep.
	 */
	public static function kept_value( $key, $outcome, $name, $value ) {
		if ( 'stripe' === $key && self::KEPT === $outcome && 'woocommerce_stripe_settings' === $name && is_array( $value ) ) {
			return self::without_stripe_credentials( $value, false );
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
