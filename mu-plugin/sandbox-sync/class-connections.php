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
}
