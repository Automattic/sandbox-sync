<?php
/**
 * Post-sync sandbox safety (keep/omit rules), ported from the Knife's clone
 * safety flow (inc/knife-functions.php + setup_clone_safety) and extended.
 *
 * Database activation and these mutations run as one guarded job step, so
 * ordinary requests cannot observe cloned data before safety completes.
 * Every rule is a checkbox in the sync options; all are
 * on by default except DISABLE_WP_CRON (it would idle our own background
 * worker). Pattern lists are filterable. When the sync brought the
 * options table from live, the secrets rule also judges options by name
 * and value (see scrub_targets()); the sandbox_sync_scrub_keep filter
 * exempts options from all of the rule.
 *
 * Differences from the Knife worth knowing:
 * - No *_knife_backup copies of scrubbed options, and the copies that a
 *   live site made by the Knife passes on are erased: a sandbox's source of
 *   truth is the live site, re-syncing restores anything.
 * - Outgoing email is blocked by the mu-plugin before activation. A
 *   preinstalled Stop Emails plugin is activated as an optional second
 *   layer; packages are never downloaded while a sync is running.
 * - wp-config.php constants are written into a managed marker block on the
 *   real, writable site wp-config.php (always realpath'd — never beside a
 *   read-only `/wordpress/core` symlink). WP-CLI is only a fallback if that
 *   direct write is impossible. Selected live constants are replicated the
 *   same way.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Safety {

	// When set, the loader short-circuits wp_mail() and shows an admin notice.
	const OPT_BLOCK_EMAIL = 'sandbox_sync_block_email';
	const OPT_BLOCK_HTTP  = 'sandbox_sync_block_http';

	private static $email_hook_added   = false;
	private static $http_hook          = null;
	private static $marker_hooks_added = false;

	// The Stop Emails plugin (wordpress.org), the Knife's email kill switch.
	const STOP_EMAILS_SLUG = 'stop-emails';
	const STOP_EMAILS_FILE = 'stop-emails/stop-emails.php';

	const CONFIG_BLOCK_BEGIN   = '// BEGIN Sandbox Sync safety constants (managed block, do not edit)';
	const CONFIG_BLOCK_END     = '// END Sandbox Sync safety constants';
	// Names last applied via `wp config set` so a later sync can delete them
	// when the constants/disable_cron rules (or replicates) are cleared.
	const OPT_APPLIED_CONFIG   = 'sandbox_sync_applied_config_constants';
	const ACTIVATION_GUARD_TTL = 3600;

	/**
	 * Constants never offered for replication from the live wp-config.php:
	 * environment-specific paths/credentials and anything secret-shaped.
	 * The sandbox_sync_constant_denylist filter may add patterns but cannot
	 * remove these built-ins.
	 */
	const CONSTANT_DENYLIST = array(
		'DB_NAME',
		'DB_USER',
		'DB_PASSWORD',
		'DB_HOST',
		'DB_CHARSET',
		'DB_COLLATE',
		'WP_HOME',
		'WP_SITEURL',
		'WP_CONTENT_DIR',
		'WP_CONTENT_URL',
		'WP_PLUGIN_DIR',
		'WP_PLUGIN_URL',
		'WPMU_PLUGIN_DIR',
		'WP_TEMP_DIR',
		'WP_CACHE',
		'ABSPATH',
		'COOKIE_DOMAIN',
		'*_KEY',
		'*_SALT',
		'*_SECRET',
		'*_TOKEN',
		'*PASSWORD*',
		'*APIKEY*',
		'*CREDENTIAL*',
		'*PRIVATE*',
		'*ACCESS_KEY_ID*',
		'*CLIENT_SECRET*',
		'*CERT*',
	);

	/**
	 * Plugin patterns to deactivate (fnmatch against the main plugin file
	 * name and the plugin folder, case-insensitive). Taken from the Knife / Team 51 Safety Net
	 * denylist: email senders, payment gateways, remote-sync and publishing
	 * integrations.
	 */
	const DEACTIVATE_PLUGIN_PATTERNS = array(
		'ZeroBSCRM',
		'newspack-manager',
		'newspack-chartbeat',
		'*affirm*',
		'*afterpay*',
		'*algolia*',
		'*automator*',
		'*avatax*',
		'*console*',
		'*distributor*',
		'*hubspot*',
		'*in-stock-mailer-for-wc*',
		'*klaviyo*',
		'*leadin*',
		'*mail-bank*',
		'*mailchimp*',
		'*mailgun*',
		'*mailpoet*',
		'*mailster*',
		'*metorik*',
		'*microsoft-start*',
		'*paypal*',
		'*postmark*',
		'*postmatic*',
		'*publish-to-apple-news*',
		'*referralcandy*',
		'*sendgrid*',
		'*sendinblue*',
		'*shareasale*',
		'*shipstation*',
		'*smtp*',
		'*socketlabs*',
		'*sparkpost*',
		'*stripe*',
		'*webgility*',
		'*wp-remote-users-sync*',
		'*wp-ses*',
		'*wp-to-buffer-pro*',
		'*wpmandrill*',
		'*yotpo*',
		'*zapier*',
		'*zoho-mail*',
	);

	/**
	 * Option name patterns holding API keys/secrets, scrubbed to empty
	 * (or handled specially, see scrub_secrets). From the Knife scrublist.
	 */
	const SCRUB_OPTION_PATTERNS = array(
		'googlesitekit_analytics-4_settings',
		'googlesitekit_credentials',
		'klaviyo_api_key',
		'klaviyo_edd_license_key',
		'klaviyo_settings',
		'leadin_access_token',
		'novos_klaviyo_option_name',
		'shareasale_wc_tracker_options',
		'woocommerce-ppcp-settings',
		'woocommerce_afterpay_settings',
		'woocommerce_braintree_credit_card_settings',
		'woocommerce_braintree_paypal_settings',
		'woocommerce_paypal_settings',
		'woocommerce_ppcp-gateway_settings',
		'woocommerce_referralcandy_settings',
		'woocommerce_shipstation_auth_key',
		'woocommerce_stripe_settings',
		'woocommerce_stripe_account_settings',
		'woocommerce_stripe_api_settings',
		'woocommerce_woocommerce_payments_settings',
		'wpmandrill',
		'wprus',
		'yotpo_settings',
		'zmail_access_token',
		'zmail_auth_code',
		'zmail_integ_client_secret',
		'zmail_refresh_token',
		'passport_api_key',
		'passport_api_secret',
		// Newspack's Google connection (Ad Manager, Analytics): live's account.
		'_newspack_google_oauth',
		'newspack_google_oauth_client_id',
		// Newspack Manager secrets live's values must not reach a sandbox.
		// An empty value is replaced by the plugin.
		'newspack_ga4_info',
		'newspack_manager_content_restriction_global_key',
		// Newspack's Nextdoor connection: only its credentials are emptied.
		'newspack_nextdoor_settings',
		// Settings of integrations built on Newspack's integrations framework:
		// each stores its API key under this prefix.
		'newspack_integration_settings_*',
	);

	// What the Knife (Newspack's site-creation tool) appends to the name of
	// an option it moves aside on a staging clone. A live site made that
	// way syncs the copies too.
	const KNIFE_BACKUP_SUFFIX = '_knife_backup';

	/**
	 * Names that say "credential" (strong names): a plugin of the
	 * publisher's own, an integration added later. The name is trusted:
	 * anything stored under it goes unless it is plainly a setting (see
	 * holds_credential()). *_access_token, *_client_secret and the like are
	 * covered by the suffixes here.
	 */
	const SECRET_NAME_SHAPES = array(
		'*_secret',
		'*_secrets',
		'*_secret_key',
		'*_token',
		'*_password',
		'*_api_key',
		'*_apikey',
		'*_private_key',
		'*_access_key',
		'*_credential',
		'*_credentials',
	);

	// Under a strong name, a shorter value is a setting ("header",
	// "required"), not a credential.
	const CREDENTIAL_MIN_LENGTH = 10;

	/**
	 * Names that hold a credential only some of the time ("sort_key",
	 * "rest_api"): scrubbed when the value looks like a generated key (see
	 * looks_like_generated_key()).
	 */
	const KEY_NAME_SHAPES = array( '*_key', '*_api' );

	/**
	 * Licence keys match the shapes above. The sandbox runs live's plugins,
	 * and an emptied licence turns off their updates or licensed features.
	 */
	const LICENCE_NAME_SHAPES = array( '*licence*', '*license*' );

	/**
	 * Incoming webhook URLs: the URL is the credential, whatever the option
	 * is called. Matched on an option whose whole value is the URL.
	 */
	const SECRET_URL_PREFIXES = array(
		'https://hooks.slack.com/',
		'https://hooks.zapier.com/',
		'https://discord.com/api/webhooks/',
		'https://discordapp.com/api/webhooks/',
	);

	// A PEM or PGP private key: secret under any name, wherever it sits in
	// the value. Certificates and public keys do not match.
	const PRIVATE_KEY_PATTERN = '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY( BLOCK)?-----/';

	/**
	 * WordPress core options a scrub never touches: the site address, and
	 * the keys and salts core stores as options when wp-config.php defines
	 * none. Emptying those would log every user out and break nonces, and
	 * they are the sandbox's concern, not a third party's.
	 */
	const NEVER_SCRUBBED = array(
		'siteurl',
		'home',
		'auth_key',
		'auth_salt',
		'secure_auth_key',
		'secure_auth_salt',
		'logged_in_key',
		'logged_in_salt',
		'nonce_key',
		'nonce_salt',
		'secret_key',
		'recovery_keys',
	);

	/**
	 * Options the scrub leaves alone, by name or pattern; the
	 * sandbox_sync_scrub_keep filter changes the list.
	 * newspack_gnp_storage_secret names a directory under uploads, not a
	 * credential: emptied, it moves to a new directory and leaves the
	 * synced files behind.
	 */
	const SCRUB_KEEP = array( 'newspack_gnp_storage_secret' );

	// Credentials inside newspack_nextdoor_settings. The plugin merges the
	// option with its defaults, so the rest of the settings can stay.
	const NEXTDOOR_CREDENTIALS = array( 'client_secret', 'access_token', 'refresh_token' );

	/**
	 * Newsletter / ESP option patterns (scrubbed or deleted) — separate rule
	 * so it can be kept while other secrets are scrubbed, like in the Knife.
	 */
	const NEWSLETTER_OPTION_PATTERNS = array(
		'mailchimp-woocommerce*',
		'newspack_mailchimp_*',
		'newspack_newsletters_*',
		'newspack_nl_*',
		'jetpack_mailchimp',
		'mailster_options',
		'mc4wp',
	);

	// Deleted outright (Knife deletes these instead of emptying them).
	const NEWSLETTER_OPTIONS_TO_DELETE = array(
		'newspack_mailchimp_api_key',
		'newspack_newsletters_active_campaign_key',
		'newspack_newsletters_active_campaign_url',
		'newspack_newsletters_campaign_monitor_api_key',
		'newspack_newsletters_constant_contact_api_key',
		'newspack_newsletters_constant_contact_api_secret',
		'newspack_newsletters_letterhead_api_key',
	);

	const JETPACK_MODULES_TO_DISABLE = array( 'enhanced-distribution', 'publicize', 'subscriptions' );

	/**
	 * The keep/omit rule registry: key => [ label, description, default ].
	 * Order here is the order of application and of the UI checkboxes.
	 */
	public static function rules() {
		return array(
			'scrub_secrets'      => array(
				'label'   => 'Scrub API keys & payment secrets',
				'desc'    => 'Changes: empties credentials in wp_options: a named list (payment gateways, analytics, integration settings) and, when the sync brings the options from live, any value under a credential\'s name (a secret, token, password, API key or credentials) unless it is a switch, a number or short, generated-looking values under *_key and *_api names, private keys and Slack, Zapier and Discord webhook URLs under any name, and backup copies that site-creation tooling leaves with a _knife_backup suffix. Skips the options of a connection this sandbox keeps, options named for a licence unless the list names them, the site address, the salts and Sandbox Sync\'s own options. Does not touch users, posts, or comments.',
				'default' => true,
			),
			'deactivate_plugins' => array(
				'label'   => 'Deactivate risky plugins',
				'desc'    => 'Changes: removes matching entries from the active_plugins option only (email/SMTP, payment gateways, Distributor, Zapier, etc.), except the plugin of a connection this sandbox keeps. Plugin files stay on disk.',
				'default' => true,
			),
			'block_email'        => array(
				'label'   => 'Block outgoing email',
				'desc'    => 'Changes: sets a Sandbox Sync runtime flag that short-circuits wp_mail(), and activates a preinstalled Stop Emails plugin when available. No user or content rewrites.',
				'default' => true,
			),
			'block_http'         => array(
				'label'   => 'Block outbound HTTP requests',
				'desc'    => 'Changes: stores an allowlist option so WordPress HTTP API calls are denied except to the paired live source and to the service of each connection this sandbox keeps. No user or content rewrites.',
				'default' => true,
			),
			'woo_automations'    => array(
				'label'   => 'Disable WooCommerce webhooks & AutomateWoo',
				'desc'    => 'Changes: sets shop_webhook and AutomateWoo workflow post_status to disabled, clears AutomateWoo queue tables, and completes pending AutomateWoo Action Scheduler actions. Does not alter products, orders, or editorial posts.',
				'default' => true,
			),
			'discourage_search'  => array(
				'label'   => 'Discourage search engines',
				'desc'    => 'Changes: sets the blog_public option to 0 so the sandbox is not indexed.',
				'default' => true,
			),
			'constants'          => array(
				'label'   => 'Write safety constants to wp-config.php',
				'desc'    => 'Changes: writes WP_ENVIRONMENT_TYPE=staging, and JETPACK_DEV_DEBUG unless this sandbox keeps its own Jetpack connection (plus any selected live constants), into the managed wp-config.php block. Does not modify the database.',
				'default' => true,
			),
			'disable_cron'       => array(
				'label'   => 'Set DISABLE_WP_CRON in wp-config.php',
				'desc'    => 'Changes: adds DISABLE_WP_CRON to the managed wp-config.php block. Warning: background syncs then only progress while the Sandbox Sync page is open.',
				'default' => false,
			),
		);
	}

	public static function default_keys() {
		$keys = array();
		foreach ( self::rules() as $key => $rule ) {
			if ( $rule['default'] ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Applies the enabled rules. Returns log lines (also used as the step
	 * message), or WP_Error on a hard failure.
	 *
	 * @param string[] $enabled           Enabled rule keys.
	 * @param array    $replicated        Constants replicated from the live
	 *                                    wp-config.php: name => value.
	 * @return string[]|\WP_Error
	 */
	public static function apply( $enabled, $replicated = array(), $context = array() ) {
		$log = array();
		// The sandbox's connections: which ones the sync was asked to keep and
		// what was decided for each. Not a rule: live's connections never
		// stay, whichever rules are ticked. A caller that passes none leaves
		// every connection as it is.
		$connections = isset( $context['connections'] ) && is_array( $context['connections'] ) ? $context['connections'] : null;
		$outcomes    = null !== $connections && isset( $connections['outcomes'] ) && is_array( $connections['outcomes'] ) ? $connections['outcomes'] : array();
		$ticked      = null !== $connections && isset( $connections['ticked'] ) && is_array( $connections['ticked'] ) ? $connections['ticked'] : array();
		$settled     = array();
		// Whether the options table was replaced with live's. Without that,
		// the options are the sandbox's own.
		$from_live = ! empty( $context['options_replaced'] );
		try {

			// First, and once: the options of a connection are kept or erased
			// here and by nothing else. The scrub rules below skip them, kept
			// or not: a second, coarser pass over an erased option would work
			// from a cached copy of what it held before and write part of it
			// back.
			if ( null !== $connections ) {
				$connected = self::apply_connections( $outcomes );
				if ( is_wp_error( $connected ) ) {
					return $connected;
				}
				$settled = $connected['settled'];
				foreach ( Connections::log_lines( $outcomes ) as $line ) {
					$log[] = 'Connection ' . $line;
				}
				if ( ! empty( $connected['backups'] ) ) {
					$log[] = sprintf( 'Erased %d backup copy option(s) of connections: %s.', count( $connected['backups'] ), implode( ', ', $connected['backups'] ) );
				}
			}

			if ( in_array( 'scrub_secrets', $enabled, true ) ) {
				$patterns = apply_filters( 'sandbox_sync_scrub_patterns', self::SCRUB_OPTION_PATTERNS );
				$scrubbed = self::scrub_options( $patterns, $settled, $from_live );
				if ( is_wp_error( $scrubbed ) ) {
					return $scrubbed;
				}
				$log[] = sprintf( 'Scrubbed %d secret option(s)%s.', count( $scrubbed ), $scrubbed ? ': ' . implode( ', ', $scrubbed ) : '' );
			}

			if ( in_array( 'deactivate_plugins', $enabled, true ) ) {
				$patterns    = apply_filters( 'sandbox_sync_plugin_denylist', self::DEACTIVATE_PLUGIN_PATTERNS );
				$deactivated = self::deactivate_plugins( $patterns, Connections::spared_plugins( $outcomes, $ticked ) );
				if ( is_wp_error( $deactivated ) ) {
					return $deactivated;
				}
				$log[] = sprintf( 'Deactivated %d risky plugin(s)%s.', count( $deactivated ), $deactivated ? ': ' . implode( ', ', $deactivated ) : '' );
			}

			if ( in_array( 'woo_automations', $enabled, true ) ) {
				$woo = self::neutralize_woo_automations();
				if ( is_wp_error( $woo ) ) {
					return $woo;
				}
				$log[] = $woo;
			}

			if ( in_array( 'discourage_search', $enabled, true ) ) {
				update_option( 'blog_public', '0' );
				$log[] = 'Search engines discouraged (blog_public=0).';
			}

			// Email blocking is stateful: checked installs + activates Stop
			// Emails (and sets our belt-and-braces wp_mail short-circuit flag),
			// unchecked removes both — each sync's choices fully describe the
			// sandbox's state.
			if ( in_array( 'block_email', $enabled, true ) ) {
				$email_result = self::enable_email_block();
				if ( is_wp_error( $email_result ) ) {
					return $email_result;
				}
				update_option( self::OPT_BLOCK_EMAIL, 1, false );
				$log[] = $email_result;
			} else {
				$disabled = self::disable_email_block();
				if ( is_wp_error( $disabled ) ) {
					return $disabled;
				}
				delete_option( self::OPT_BLOCK_EMAIL );
			}

			// Safety constants first so they win over replicated live values when
			// both define the same name. Applied through WP-CLI, not direct edits.
			$constants = self::safety_constants( $enabled, $outcomes );
			foreach ( $replicated as $name => $value ) {
				if ( ! array_key_exists( $name, $constants ) ) {
					$constants[ $name ] = $value;
				}
			}
			$config_result = self::apply_config_constants( $constants );
			if ( is_wp_error( $config_result ) ) {
				return $config_result;
			}
			if ( '' !== $config_result ) {
				$log[] = $config_result;
			}

			// Keep the paired source reachable for future syncs, but deny every
			// other WordPress HTTP API destination once the safety step completes.
			if ( in_array( 'block_http', $enabled, true ) ) {
				$conn   = Auth::get_connection();
				$opened = Connections::allowed_origins( $outcomes );
				self::set_http_allowlist( array_merge( $conn ? array( $conn['source_url'] ) : array(), $opened ) );
				self::add_http_hook();
				$log[] = empty( $opened )
					? 'Outbound WordPress HTTP requests blocked except for the paired source.'
					: 'Outbound WordPress HTTP requests blocked except for the paired source and the kept connections: ' . implode( ', ', $opened ) . '.';
			} else {
				self::remove_http_block();
			}

			// Last: only a safety pass that got this far has decided anything.
			if ( null !== $connections ) {
				update_option( Connections::OPT_STATE, Connections::state_to_store( $outcomes ), false );
			}

			return $log;
		} finally {
			// Direct option writes intentionally bypass WordPress hooks. Never
			// leave a stale object-cache view behind, including on a hard failure.
			wp_cache_flush();
		}
	}

	// -- Connections ----------------------------------------------------------------

	/**
	 * Carries out what was decided for each connection, on the options the
	 * sandbox runs on now: keeps the kept ones, erases the rest. Jetpack's
	 * audience-facing modules are switched off either way.
	 *
	 * @param array $outcomes Connection key => outcome.
	 * @return array{settled:string[],backups:string[]}|\WP_Error `settled`: every option that belongs to a
	 *         connection, which the scrub rules leave alone. `backups`: the backup copies erased, for the log.
	 */
	private static function apply_connections( $outcomes ) {
		global $wpdb;

		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" );
		// An options table is never empty. An empty list is a failed read, and
		// going on would record connections as erased that are still there.
		if ( empty( $names ) || '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'connection_read', 'Could not list the options to settle the sandbox connections: ' . $wpdb->last_error );
		}
		$settled = array();
		$erased  = array();
		foreach ( Connections::registry() as $key => $entry ) {
			$outcome = isset( $outcomes[ $key ] ) ? $outcomes[ $key ] : '';
			foreach ( $entry['always_delete'] as $name ) {
				delete_option( $name );
			}

			$kept    = Connections::protects( $outcome );
			$unit    = Connections::option_names( $key, $names, $kept );
			$backups = Connections::backup_names( $key, $names );
			$settled = array_merge( $settled, Connections::option_names( $key, $names ), $backups );
			foreach ( $unit as $name ) {
				$current = get_option( $name );
				$value   = $kept ? Connections::kept_value( $key, $outcome, $name, $current ) : Connections::erased_value( $key, $name, $current );
				if ( null === $value ) {
					delete_option( $name );
				} elseif ( $value !== $current && ! self::update_option_direct( $name, $value ) ) {
					return new \WP_Error( 'connection_option', "Could not update the {$name} option of the {$entry['label']} connection." );
				}
			}
			// Kept or not: a backup copy on a sandbox is a copy of what a clone
			// held, which is live's. It goes the way an erased original goes.
			// Only a copy that held a value is reported.
			foreach ( $backups as $name ) {
				$current = get_option( $name );
				$value   = Connections::backup_value( $key, $name, $current );
				if ( null === $value ) {
					delete_option( $name );
				} elseif ( $value !== $current && ! self::update_option_direct( $name, $value ) ) {
					return new \WP_Error( 'connection_option', "Could not erase the {$name} backup copy of the {$entry['label']} connection." );
				}
				if ( $current && $value !== $current ) {
					$erased[] = $name;
				}
			}
			// The newsletter plugin needs a provider; without credentials that is "manual".
			if ( 'esp' === $key && ! $kept ) {
				update_option( 'newspack_newsletters_service_provider', 'manual' );
			}
		}

		$modules = get_option( 'jetpack_active_modules' );
		if ( is_array( $modules ) && array() !== array_intersect( $modules, self::JETPACK_MODULES_TO_DISABLE ) ) {
			if ( ! self::update_option_direct( 'jetpack_active_modules', array_values( array_diff( $modules, self::JETPACK_MODULES_TO_DISABLE ) ) ) ) {
				return new \WP_Error( 'safety_option', 'Could not update Jetpack modules safely.' );
			}
		}

		// The direct writes above bypass the options cache.
		wp_cache_flush();

		return array(
			'settled' => array_values( array_unique( $settled ) ),
			'backups' => array_values( array_unique( $erased ) ),
		);
	}

	/**
	 * The constants a sync writes to wp-config.php for the enabled rules,
	 * before any constant replicated from live. Pure function (unit-tested).
	 *
	 * Jetpack's offline mode is left out when the sandbox keeps its own
	 * Jetpack connection: offline, that connection would not work.
	 *
	 * No hub address is written: it is the sandbox's own line in
	 * wp-config.php.
	 *
	 * @param string[] $enabled  Enabled rule keys.
	 * @param array    $outcomes Connection key => outcome.
	 * @return array name => value.
	 */
	public static function safety_constants( $enabled, $outcomes ) {
		$constants = array();
		if ( in_array( 'constants', (array) $enabled, true ) ) {
			if ( ! isset( $outcomes['jetpack'] ) || Connections::KEPT !== $outcomes['jetpack'] ) {
				$constants['JETPACK_DEV_DEBUG'] = true;
			}
			$constants['WP_ENVIRONMENT_TYPE'] = 'staging';
		}
		if ( in_array( 'disable_cron', (array) $enabled, true ) ) {
			$constants['DISABLE_WP_CRON'] = true;
		}
		return $constants;
	}

	// -- Option scrubbing (port of knife_scrub_wp_options) -------------------------

	/**
	 * fnmatch-style, case-insensitive pattern matching of a list of names.
	 * Pure function (unit-tested).
	 *
	 * @return string[] Names matching at least one pattern.
	 */
	public static function match_patterns( $patterns, $names ) {
		$matched = array();
		foreach ( $names as $name ) {
			foreach ( $patterns as $pattern ) {
				if ( fnmatch( $pattern, $name, FNM_CASEFOLD ) ) {
					$matched[] = $name;
					break;
				}
			}
		}
		return $matched;
	}

	/**
	 * The original of a Knife backup copy.
	 *
	 * @param string $name Option name.
	 * @return string The original's name, or '' when the option is no backup copy.
	 */
	public static function knife_backup_original( $name ) {
		$name   = (string) $name;
		$length = strlen( self::KNIFE_BACKUP_SUFFIX );
		if ( strlen( $name ) <= $length || 0 !== substr_compare( $name, self::KNIFE_BACKUP_SUFFIX, -$length, $length, true ) ) {
			return '';
		}
		return substr( $name, 0, -$length );
	}

	/**
	 * Whether no scrub may touch an option: core's address, keys and salts,
	 * the sandbox's identity, and transients, which an emptied value would
	 * turn into a cached '' instead of a miss.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function never_scrubbed( $name ) {
		$lower = strtolower( (string) $name );
		return in_array( $lower, self::NEVER_SCRUBBED, true )
			|| 0 === strpos( $lower, 'sandbox_sync_' )
			|| 0 === strpos( $lower, '_transient_' )
			|| 0 === strpos( $lower, '_site_transient_' )
			|| in_array( (string) $name, Auth::preserved_option_names(), true );
	}

	/**
	 * Which test an option's value has to pass to be scrubbed, by its name.
	 * The one place that decides which values the scrub reads.
	 *
	 * @param string $name Option name.
	 * @return string 'backup', 'credential', 'key', or '' when only the tests that
	 *                apply under any name are left (webhook URL, private key).
	 */
	private static function value_test( $name ) {
		$name = array( (string) $name );
		if ( '' !== self::knife_backup_original( $name[0] ) ) {
			return 'backup';
		}
		if ( array() !== self::match_patterns( self::LICENCE_NAME_SHAPES, $name ) ) {
			return '';
		}
		if ( array() !== self::match_patterns( self::SECRET_NAME_SHAPES, $name ) ) {
			return 'credential';
		}
		return array() !== self::match_patterns( self::KEY_NAME_SHAPES, $name ) ? 'key' : '';
	}

	/**
	 * Which options the scrub empties. Pure function (unit-tested).
	 *
	 * An option matching a pattern is scrubbed as before, value or not, and
	 * so is the Knife backup copy of one. The rest is decided on the value,
	 * so only the options in $values can match: any other backup copy that
	 * holds something, a strong name with a value that is not plainly a
	 * setting, a *_key or *_api name with a generated-looking value, and,
	 * under any name, an incoming webhook URL or a private key.
	 *
	 * @param string[] $patterns Option name patterns.
	 * @param string[] $names    Every option name, in the order to report them.
	 * @param string[] $skip     Option names to leave alone: those of the sandbox's connections.
	 * @param array    $values   Option name => value, for the options read.
	 * @param string[] $keep     Names or patterns of options to leave alone.
	 * @return string[] Names to scrub.
	 */
	public static function scrub_targets( $patterns, $names, $skip, $values, $keep = array() ) {
		$skip    = array_flip( array_map( 'strval', (array) $skip ) );
		$keep    = array_values( array_filter( (array) $keep, 'is_string' ) );
		$targets = array();
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( isset( $skip[ $name ] ) || self::never_scrubbed( $name ) || array() !== self::match_patterns( $keep, array( $name ) ) ) {
				continue;
			}
			$original = self::knife_backup_original( $name );
			if ( array() !== self::match_patterns( (array) $patterns, '' === $original ? array( $name ) : array( $name, $original ) ) ) {
				$targets[] = $name;
				continue;
			}
			if ( ! is_array( $values ) || ! array_key_exists( $name, $values ) ) {
				continue;
			}
			$value = $values[ $name ];
			switch ( self::value_test( $name ) ) {
				case 'backup':
					// Never read on a sandbox: any value is the clone's, which is live's.
					$secret = ! self::is_empty_value( $value );
					break;
				case 'credential':
					$secret = self::holds_credential( $value );
					break;
				case 'key':
					$secret = self::looks_like_generated_key( $value );
					break;
				default:
					$secret = false;
			}
			$secret = $secret || self::is_secret_url( $value ) || self::holds_private_key( $value );
			if ( $secret ) {
				$targets[] = $name;
			}
		}
		return $targets;
	}

	/** Whether a stored value holds nothing. */
	private static function is_empty_value( $value ) {
		if ( is_object( $value ) ) {
			// Every property, whatever its visibility.
			$value = (array) $value;
		}
		return null === $value || false === $value || '' === $value || array() === $value;
	}

	/**
	 * Whether a value under a strong name holds a credential. The name is
	 * trusted, so the value only has to not be plainly a setting: an on/off
	 * or yes/no switch, a number, or text shorter than
	 * CREDENTIAL_MIN_LENGTH (after a leading "Bearer "). Any characters
	 * count. An array or object holds one when any value in it does; the
	 * whole option is then emptied.
	 *
	 * @param mixed $value Stored value.
	 * @param int   $depth Nesting level.
	 * @return bool
	 */
	private static function holds_credential( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			if ( $depth >= 5 ) {
				return false;
			}
			foreach ( $value as $item ) {
				if ( self::holds_credential( $item, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( (string) preg_replace( '/^\s*Bearer\s+/i', '', $value ) );
		return strlen( $value ) >= self::CREDENTIAL_MIN_LENGTH
			&& ! is_numeric( $value )
			&& ! in_array( strtolower( $value ), array( 'yes', 'no', 'on', 'off', 'true', 'false', 'enabled', 'disabled' ), true );
	}

	/**
	 * Whether a value under a *_key or *_api name looks generated: one word
	 * of 16 or more letters, digits, dots, dashes and underscores, with
	 * capitals, small letters and digits. That rules out an md5 or other
	 * hex hash, a URL, an absolute path, and most slugs, host names and
	 * dates; an identifier with a capital and a digit, such as
	 * "HomepageLayout_V3_2026", still matches.
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private static function looks_like_generated_key( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		return 1 === preg_match( '/^[A-Za-z0-9._-]{16,}$/', $value )
			&& 1 === preg_match( '/[A-Z]/', $value )
			&& 1 === preg_match( '/[a-z]/', $value )
			&& 1 === preg_match( '/[0-9]/', $value );
	}

	/**
	 * Whether a value holds a PEM or PGP private key anywhere: in a string,
	 * a JSON string, or any value of an array or object.
	 *
	 * @param mixed $value Stored value.
	 * @param int   $depth Nesting level.
	 * @return bool
	 */
	private static function holds_private_key( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			if ( $depth >= 5 ) {
				return false;
			}
			foreach ( $value as $item ) {
				if ( self::holds_private_key( $item, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && 1 === preg_match( self::PRIVATE_KEY_PATTERN, $value );
	}

	/** Whether a value is an incoming webhook URL, whole. */
	private static function is_secret_url( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		foreach ( self::SECRET_URL_PREFIXES as $prefix ) {
			if ( 0 === strncasecmp( $value, $prefix, strlen( $prefix ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Scrubs matching options: each becomes what scrubbed_value() makes of it.
	 *
	 * @param string[] $patterns  Option name patterns.
	 * @param string[] $skip      Option names to leave alone: those of the sandbox's connections, already kept or erased.
	 * @param bool     $from_live Whether the options table came from live. Only then are options judged on their value:
	 *                            otherwise they are the sandbox's own, and only what the patterns name goes, as before.
	 * @return string[]|\WP_Error Scrubbed option names.
	 */
	private static function scrub_options( $patterns, $skip, $from_live ) {
		global $wpdb;

		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" );
		if ( empty( $names ) || '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'scrub_read', 'Could not list the options to scrub: ' . $wpdb->last_error );
		}
		$keep = (array) apply_filters( 'sandbox_sync_scrub_keep', self::SCRUB_KEEP );

		$values = array();
		if ( $from_live ) {
			// Read only the values a test needs, and find webhook URLs and
			// private keys, which count under any name, with one query rather
			// than by reading every option. The query is wide (a URL inside an
			// array, a padded one); the tests on the values decide.
			foreach ( $names as $name ) {
				if ( '' !== self::value_test( $name ) ) {
					$values[ $name ] = get_option( $name );
				}
			}
			$likes = array();
			foreach ( self::SECRET_URL_PREFIXES as $prefix ) {
				$likes[] = '%' . $wpdb->esc_like( $prefix ) . '%';
			}
			$likes[] = '%' . $wpdb->esc_like( '-----BEGIN ' ) . '%' . $wpdb->esc_like( 'PRIVATE KEY' ) . '%';
			$hooks   = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE " . implode( ' OR ', array_fill( 0, count( $likes ), 'option_value LIKE %s' ) ), $likes ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per fixed pattern.
			if ( '' !== (string) $wpdb->last_error ) {
				return new \WP_Error( 'scrub_read', 'Could not look for webhook URLs and private keys among the options: ' . $wpdb->last_error );
			}
			foreach ( (array) $hooks as $name ) {
				$values[ $name ] = get_option( $name );
			}
		}

		$to_scrub = self::scrub_targets( $patterns, $names, $skip, $values, $keep );

		// Only the options whose value changes are written and listed: one
		// that holds nothing, or a gateway already without credentials, was
		// not scrubbed by this sync.
		$scrubbed = array();
		foreach ( $to_scrub as $name ) {
			$current = get_option( $name );
			if ( ! $current ) {
				continue;
			}
			$value = self::scrubbed_value( $name, $current );
			if ( $value === $current ) {
				continue;
			}
			if ( ! self::update_option_direct( $name, $value ) ) {
				return new \WP_Error( 'scrub_option', "Could not scrub safety-sensitive option {$name}." );
			}
			$scrubbed[] = $name;
		}

		return $scrubbed;
	}

	/**
	 * What the scrub rule makes of one option, with the Knife's special
	 * cases: payment gateway options keep their structure (only credential
	 * keys emptied, Stripe forced into test mode), and so do WP Remote Users
	 * Sync and Nextdoor; everything else becomes ''/[]. A Knife backup copy
	 * gets what its original gets.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $current Its value, not empty.
	 * @return mixed
	 */
	private static function scrubbed_value( $name, $current ) {
		$original = self::knife_backup_original( $name );
		$original = '' === $original ? $name : $original;

		if ( in_array( $original, array( 'woocommerce_stripe_settings', 'woocommerce_ppcp-gateway_settings', 'woocommerce-ppcp-settings' ), true ) ) {
			$value = is_array( $current ) ? $current : array();
			if ( 'woocommerce_stripe_settings' === $original ) {
				$value['testmode'] = 'yes';
			}
			foreach ( array( 'enabled', 'client_secret_production', 'client_id_production', 'client_secret', 'client_id', 'merchant_id', 'merchant_email', 'merchant_id_production', 'merchant_email_production', 'publishable_key', 'secret_key', 'webhook_secret' ) as $key ) {
				if ( array_key_exists( $key, $value ) ) {
					$value[ $key ] = '';
				}
			}
			return $value;
		}
		if ( 'wprus' === $original && is_array( $current ) ) {
			// WP Remote Users Sync: empty only the connection keys.
			if ( isset( $current['encryption'] ) && is_array( $current['encryption'] ) ) {
				foreach ( array( 'aes_key', 'hmac_key' ) as $key ) {
					if ( array_key_exists( $key, $current['encryption'] ) ) {
						$current['encryption'][ $key ] = '';
					}
				}
			}
			return $current;
		}
		if ( 'newspack_nextdoor_settings' === $original && is_array( $current ) ) {
			foreach ( self::NEXTDOOR_CREDENTIALS as $key ) {
				if ( array_key_exists( $key, $current ) ) {
					$current[ $key ] = '';
				}
			}
			if ( array_key_exists( 'token_expires_at', $current ) ) {
				$current['token_expires_at'] = 0;
			}
			return $current;
		}
		return is_array( $current ) ? array() : '';
	}

	/**
	 * Writes an option straight to the DB (no hooks — some plugins send
	 * notifications from option updates). Same trick as safety-net/Knife.
	 *
	 * The options cache is dropped with it. A later rule that reads the same
	 * option would otherwise get the value from before this write and put it
	 * back: the email rule adds Stop Emails to the activation list, and from
	 * a cached list it re-activated every plugin the denylist had just
	 * deactivated.
	 */
	private static function update_option_direct( $name, $value ) {
		global $wpdb;
		if ( is_array( $value ) ) {
			$value = serialize( $value ); // phpcs:ignore -- matching WP options storage.
		}
		$written = false !== $wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => $name ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return $written;
	}

	// -- Plugin deactivation (port of knife_deactivate_plugins) ----------------------

	/**
	 * Active plugins the denylist deactivates. Pure function (unit-tested).
	 * A pattern is matched against the plugin's main file name and its
	 * folder. A spared plugin is named by its exact file: the own plugin of
	 * a connection the sandbox keeps, where a pattern would let every
	 * look-alike through.
	 *
	 * @param mixed    $active   The active_plugins option.
	 * @param string[] $patterns Denylist patterns.
	 * @param string[] $spared   Plugin files to leave active.
	 * @return string[] Plugin files to deactivate.
	 */
	public static function plugins_to_deactivate( $active, $patterns, $spared ) {
		$to_deactivate = array();
		foreach ( is_array( $active ) ? $active : array() as $plugin ) {
			if ( ! is_string( $plugin ) || in_array( $plugin, (array) $spared, true ) ) {
				continue;
			}
			$filename = basename( $plugin );
			// The folder too: a main file can be named differently from its
			// plugin (publish-to-apple-news/apple-news.php).
			$folder = dirname( $plugin );
			foreach ( (array) $patterns as $pattern ) {
				if ( fnmatch( $pattern . '.php', $filename, FNM_CASEFOLD ) || ( '.' !== $folder && fnmatch( $pattern, $folder, FNM_CASEFOLD ) ) ) {
					$to_deactivate[] = $plugin;
					break;
				}
			}
		}
		return $to_deactivate;
	}

	/**
	 * @param string[] $patterns Denylist patterns.
	 * @param string[] $spared   Plugin files to leave active.
	 * @return string[]|\WP_Error Deactivated plugin paths.
	 */
	private static function deactivate_plugins( $patterns, $spared = array() ) {
		$active = get_option( 'active_plugins' );
		if ( ! is_array( $active ) || empty( $active ) ) {
			return array();
		}

		$to_deactivate = self::plugins_to_deactivate( $active, $patterns, $spared );

		if ( ! empty( $to_deactivate ) ) {
			// Direct option update on purpose: deactivation hooks of these
			// plugins could phone home or send email.
			if ( ! self::update_option_direct( 'active_plugins', array_values( array_diff( $active, $to_deactivate ) ) ) ) {
				return new \WP_Error( 'plugin_deactivation', 'Could not persist the safety plugin deactivation list.' );
			}
		}

		return $to_deactivate;
	}

	// -- Woo automations ------------------------------------------------------------

	private static function neutralize_woo_automations() {
		global $wpdb;
		$done = array();

		$webhooks = $wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'disabled' WHERE post_type = 'shop_webhook' AND post_status != 'disabled'" );
		if ( false === $webhooks ) {
			return new \WP_Error( 'woo_webhooks', 'Could not disable WooCommerce webhooks: ' . $wpdb->last_error );
		}
		$webhooks = (int) $webhooks;
		if ( $webhooks > 0 ) {
			$done[] = "{$webhooks} Woo webhook(s) disabled";
		}

		$workflows = $wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'aw-disabled' WHERE post_type = 'aw_workflow' AND post_status = 'publish'" );
		if ( false === $workflows ) {
			return new \WP_Error( 'woo_workflows', 'Could not disable AutomateWoo workflows: ' . $wpdb->last_error );
		}
		$workflows = (int) $workflows;
		if ( $workflows > 0 ) {
			$done[] = "{$workflows} AutomateWoo workflow(s) disabled";
		}

		$queue_table = $wpdb->prefix . 'automatewoo_queue';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) === $queue_table ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $queue_table ) ) ) {
				return new \WP_Error( 'woo_queue', 'Could not clear the AutomateWoo queue: ' . $wpdb->last_error );
			}
			$queue_meta = $wpdb->prefix . 'automatewoo_queue_meta';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_meta ) ) === $queue_meta && false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $queue_meta ) ) ) {
				return new \WP_Error( 'woo_queue_meta', 'Could not clear AutomateWoo queue metadata: ' . $wpdb->last_error );
			}
			$done[] = 'AutomateWoo queue cleared';
		}

		$as_table = $wpdb->prefix . 'actionscheduler_actions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $as_table ) ) === $as_table ) {
			$actions = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'complete' WHERE status = 'pending' AND hook LIKE %s", $as_table, '%' . $wpdb->esc_like( 'automatewoo' ) . '%' ) );
			if ( false === $actions ) {
				return new \WP_Error( 'woo_actions', 'Could not neutralize pending AutomateWoo actions: ' . $wpdb->last_error );
			}
			$actions = (int) $actions;
			if ( $actions > 0 ) {
				$done[] = "{$actions} pending AutomateWoo action(s) marked complete";
			}
		}

		return $done ? 'Woo automations: ' . implode( ', ', $done ) . '.' : 'Woo automations: nothing to disable.';
	}

	// -- Email blocking (Stop Emails plugin) --------------------------------------------

	/**
	 * Installs (if needed) and activates the Stop Emails plugin. It replaces
	 * the global PHPMailer instance, which also catches senders that bypass
	 * the wp_mail() filters.
	 *
	 * @return string|\WP_Error Log line.
	 */
	private static function enable_email_block() {
		$plugin_dir = WP_CONTENT_DIR . '/plugins/' . self::STOP_EMAILS_SLUG;

		$preinstalled = file_exists( $plugin_dir . '/stop-emails.php' );
		if ( $preinstalled ) {
			$active = get_option( 'active_plugins' );
			$active = is_array( $active ) ? $active : array();
			if ( ! in_array( self::STOP_EMAILS_FILE, $active, true ) ) {
				$active[] = self::STOP_EMAILS_FILE;
				sort( $active );
				if ( ! self::update_option_direct( 'active_plugins', $active ) ) {
					return new \WP_Error( 'email_plugin', 'Could not activate the preinstalled Stop Emails plugin.' );
				}
			}
		}

		return $preinstalled
			? 'Outgoing email blocked before activation; preinstalled Stop Emails plugin activated as a second layer.'
			: 'Outgoing email blocked before activation through pre_wp_mail. Stop Emails was not preinstalled, so no runtime package was downloaded.';
	}

	/**
	 * Deactivates Stop Emails (keeps the files around for the next enable).
	 */
	private static function disable_email_block() {
		$active = get_option( 'active_plugins' );
		if ( is_array( $active ) && in_array( self::STOP_EMAILS_FILE, $active, true ) ) {
			if ( ! self::update_option_direct( 'active_plugins', array_values( array_diff( $active, array( self::STOP_EMAILS_FILE ) ) ) ) ) {
				return new \WP_Error( 'email_plugin', 'Could not deactivate the Stop Emails plugin.' );
			}
		}
		return true;
	}

	// -- Live wp-config.php constants replication -----------------------------------------

	/**
	 * Parses define() statements out of wp-config.php contents. Pure
	 * function (unit-tested). Only simple scalar literals are replicable;
	 * expressions (paths built with dirname(), env lookups, …) are returned
	 * with replicable=false so the UI can show why they are not offered.
	 *
	 * @param string $contents wp-config.php contents.
	 * @return array[] Each entry: [ 'name', 'literal', 'value', 'replicable' ].
	 */
	public static function parse_config_constants( $contents ) {
		// Our own managed block must not show up as live constants.
		$contents = self::upsert_config_block( $contents, '' );

		preg_match_all(
			'/^\h*define\s*\(\s*([\'"])([A-Za-z_][A-Za-z0-9_]*)\1\s*,\s*(.+?)\s*\)\s*;/m',
			$contents,
			$matches,
			PREG_SET_ORDER
		);

		$constants = array();
		$seen      = array();
		foreach ( $matches as $match ) {
			$name    = $match[2];
			$literal = $match[3];
			if ( isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;

			$value      = null;
			$replicable = true;

			if ( preg_match( '/^(true|false)$/i', $literal ) ) {
				$value = 'true' === strtolower( $literal );
			} elseif ( is_numeric( $literal ) ) {
				$value = false === strpos( $literal, '.' ) ? (int) $literal : (float) $literal;
			} elseif ( preg_match( '/^\'((?:[^\'\\\\]|\\\\.)*)\'$/s', $literal, $str ) ) {
				$value = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $str[1] );
			} elseif ( preg_match( '/^"([^"$\\\\]*)"$/s', $literal, $str ) ) {
				// Double-quoted accepted only without escapes/interpolation.
				$value = $str[1];
			} else {
				$replicable = false;
			}

			$constants[] = array(
				'name'       => $name,
				'literal'    => strlen( $literal ) > 100 ? substr( $literal, 0, 97 ) . '…' : $literal,
				'value'      => $value,
				'replicable' => $replicable,
			);
		}

		return $constants;
	}

	/**
	 * Is this constant allowed to be offered for replication?
	 */
	public static function is_offerable_constant( $name ) {
		$filtered = apply_filters( 'sandbox_sync_constant_denylist', self::CONSTANT_DENYLIST );
		$denylist = array_values( array_unique( array_merge( self::CONSTANT_DENYLIST, (array) $filtered ) ) );
		return array() === self::match_patterns( $denylist, array( $name ) );
	}

	/**
	 * Replicable scalar constants minus the non-bypassable environment/secret
	 * denylist. Discovery returns names only; passing requested names returns
	 * values only for that exact selection during an active transfer session.
	 *
	 * @param string[]|null $requested_names Exact selected names, or null for discovery.
	 */
	public static function offered_constants( $requested_names = null ) {
		$path = self::locate_wp_config();
		if ( null === $path ) {
			return array();
		}
		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return array();
		}

		$include_values = is_array( $requested_names );
		$requested      = $include_values ? array_flip( array_values( array_unique( $requested_names ) ) ) : null;
		$offered        = array();
		foreach ( self::parse_config_constants( $contents ) as $constant ) {
			if ( ! $constant['replicable'] || ! self::is_offerable_constant( $constant['name'] )
				|| ( $include_values && ! isset( $requested[ $constant['name'] ] ) ) ) {
				continue;
			}
			$item = array( 'name' => $constant['name'] );
			if ( $include_values ) {
				$item['value'] = $constant['value'];
			}
			$offered[] = $item;
		}
		return $offered;
	}

	// -- wp-config.php constants -----------------------------------------------------

	/**
	 * Builds the managed constants block. Pure function (unit-tested).
	 *
	 * @param array $constants name => value (bool or string).
	 */
	public static function build_config_block( $constants ) {
		if ( empty( $constants ) ) {
			return '';
		}
		$lines = array( self::CONFIG_BLOCK_BEGIN );
		foreach ( $constants as $name => $value ) {
			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $name ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$literal = $value ? 'true' : 'false';
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$literal = (string) $value;
			} else {
				$literal = var_export( (string) $value, true );
			}
			$lines[] = "if ( ! defined( '{$name}' ) ) { define( '{$name}', {$literal} ); }";
		}
		$lines[] = self::CONFIG_BLOCK_END;
		return implode( "\n", $lines );
	}

	/**
	 * Reads the managed block back: the constants build_config_block() wrote,
	 * with their types. Pure function (unit-tested).
	 *
	 * @param string $contents wp-config.php contents.
	 * @return array name => value (bool, int, float or string); empty without a block.
	 */
	public static function parse_config_block( $contents ) {
		$pattern = '/' . preg_quote( self::CONFIG_BLOCK_BEGIN, '/' ) . '(.*?)' . preg_quote( self::CONFIG_BLOCK_END, '/' ) . '/s';
		if ( 1 !== preg_match( $pattern, (string) $contents, $block ) ) {
			return array();
		}
		$constants = array();
		// On line feeds only, which is what build_config_block() writes: a
		// byte-wise "any line break" would also split inside a multibyte
		// character and lose the constant it belongs to.
		foreach ( explode( "\n", $block[1] ) as $line ) {
			if ( 1 !== preg_match( '/^\s*if \( ! defined\( \'([A-Za-z_][A-Za-z0-9_]*)\' \) \) \{ define\( \'\1\', (.+) \); \}\s*$/', $line, $match ) ) {
				continue;
			}
			$literal = $match[2];
			if ( 'true' === $literal || 'false' === $literal ) {
				$constants[ $match[1] ] = 'true' === $literal;
			} elseif ( is_numeric( $literal ) ) {
				$constants[ $match[1] ] = false === strpos( $literal, '.' ) ? (int) $literal : (float) $literal;
			} elseif ( 1 === preg_match( '/^\'((?:[^\'\\\\]|\\\\.)*)\'$/s', $literal, $string ) ) {
				// var_export() escapes exactly these two characters.
				$constants[ $match[1] ] = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $string[1] );
			}
		}
		return $constants;
	}

	/**
	 * The define() calls for one constant in PHP source, read as PHP reads it:
	 * a define in a comment or a string is none.
	 *
	 * Each says whether its statement can go without changing another one: it
	 * stands on its own, after the opening tag, a semicolon or a brace, and
	 * sets a plain value. Without a define under a condition that has no
	 * braces, the condition would apply to the statement after it.
	 *
	 * @param string $contents PHP source.
	 * @param string $name     Constant name.
	 * @return array[] Each entry: [ 'start', 'end', 'removable' ], the first two as byte offsets.
	 */
	private static function find_config_defines( $contents, $name ) {
		$tokens = array(); // [ type or null, text, offset ], without whitespace and comments.
		$offset = 0;
		foreach ( token_get_all( $contents ) as $token ) {
			$type = is_array( $token ) ? $token[0] : null;
			$text = is_array( $token ) ? $token[1] : $token;
			if ( ! in_array( $type, array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$tokens[] = array( $type, $text, $offset );
			}
			$offset += strlen( $text );
		}

		$text_at = function ( $index ) use ( $tokens ) {
			return isset( $tokens[ $index ] ) ? $tokens[ $index ][1] : '';
		};
		$defines = array();
		foreach ( $tokens as $index => $token ) {
			// PHP 8 reads \define as one token.
			if ( null === $token[0] || 'define' !== strtolower( ltrim( $token[1], '\\' ) )
				|| '(' !== $text_at( $index + 1 ) || ',' !== $text_at( $index + 3 )
				|| T_CONSTANT_ENCAPSED_STRING !== $tokens[ $index + 2 ][0]
				|| 0 !== strcasecmp( trim( $text_at( $index + 2 ), '\'"' ), $name ) ) {
				continue;
			}
			$value = $index + ( '-' === $text_at( $index + 4 ) ? 5 : 4 );
			$plain = isset( $tokens[ $value ] ) && ( in_array( $tokens[ $value ][0], array( T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING ), true )
				|| in_array( strtolower( $text_at( $value ) ), array( 'true', 'false' ), true ) );
			$ends  = ')' === $text_at( $value + 1 ) && ';' === $text_at( $value + 2 );
			$alone = $index > 0 && ( T_OPEN_TAG === $tokens[ $index - 1 ][0] || in_array( $tokens[ $index - 1 ][1], array( ';', '{', '}' ), true ) );

			$defines[] = array(
				'start'     => $token[2],
				'end'       => $ends ? $tokens[ $value + 2 ][2] + 1 : $token[2],
				'removable' => $plain && $ends && $alone,
			);
		}
		return $defines;
	}

	/**
	 * Removes the define( 'NAME', … ) statements for the given names (e.g.
	 * leftovers from `wp config set`), with the rest of their line when that
	 * is only a comment. One that cannot go without changing another statement
	 * stays, and so does one in a comment. Pure function (unit-tested).
	 *
	 * @param string   $contents wp-config.php contents.
	 * @param string[] $names    Constant names to strip.
	 */
	public static function strip_config_defines( $contents, $names ) {
		$contents = (string) $contents;
		foreach ( (array) $names as $name ) {
			// From the last one, so that the offsets of the others still hold.
			foreach ( array_reverse( self::find_config_defines( $contents, (string) $name ) ) as $define ) {
				if ( ! $define['removable'] ) {
					continue;
				}
				$before = substr( $contents, 0, $define['start'] );
				$after  = substr( $contents, $define['end'] );
				$above  = rtrim( $before, " \t" );
				$opens  = '' === $above || "\n" === substr( $above, -1 );
				// Nothing else on the line, up to its end: a closing tag ends
				// a // comment, and must stay.
				if ( $opens && 1 === preg_match( '~^[ \t]*(?:(?://|#)(?:(?!\?>)[^\r\n])*|/\*(?:(?!\*/)[^\r\n])*\*/[ \t]*)?(?:\r\n|\r|\n|\z)~', $after, $rest ) ) {
					$before = $above;
					$after  = substr( $after, strlen( $rest[0] ) );
				}
				$contents = $before . $after;
			}
		}
		return $contents;
	}

	/**
	 * Whether wp-config.php contents define $name outside the managed block.
	 * Pure function (unit-tested).
	 *
	 * @param string $contents wp-config.php contents.
	 * @param string $name     Constant name.
	 */
	public static function defines_outside_block( $contents, $name ) {
		return array() !== self::find_config_defines( self::upsert_config_block( (string) $contents, '' ), (string) $name );
	}

	/**
	 * Inserts/replaces/removes the managed block in wp-config.php contents.
	 * Pure function (unit-tested). The block goes right before the
	 * "That's all, stop editing" line (or is appended) so any constants the
	 * site defines itself win — ours carry if-not-defined guards anyway.
	 *
	 * @param string $contents Current wp-config.php contents.
	 * @param string $block    From build_config_block(); '' removes the block.
	 */
	public static function upsert_config_block( $contents, $block ) {
		// Strip any existing managed block first.
		$pattern  = '/\n?' . preg_quote( self::CONFIG_BLOCK_BEGIN, '/' ) . '.*?' . preg_quote( self::CONFIG_BLOCK_END, '/' ) . '\n?/s';
		$contents = preg_replace( $pattern, "\n", $contents, 1 );

		if ( '' === $block ) {
			return $contents;
		}

		if ( preg_match( '/^.*That\'s all, stop editing.*$/m', $contents, $match ) ) {
			return str_replace( $match[0], $block . "\n\n" . $match[0], $contents );
		}
		return rtrim( $contents, "\n" ) . "\n\n" . $block . "\n";
	}

	/**
	 * Applies sandbox/live constants to wp-config.php.
	 *
	 * Primary: atomic write of the managed block beside the realpath'd,
	 * writable site config (never under read-only `/wordpress/core`).
	 * Fallback: WP-CLI `config set`/`delete` when the direct path is not
	 * writable — mid-job `proc_open` can fail after long imports, so CLI is
	 * not the default.
	 *
	 * @param array $constants name => value; empty removes the managed block.
	 * @return string|\WP_Error Log line ('' when nothing changed).
	 */
	private static function apply_config_constants( $constants ) {
		$desired = array();
		foreach ( (array) $constants as $name => $value ) {
			$name = (string) $name;
			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
				return new \WP_Error( 'config_name', "Refusing to set unsafe wp-config constant name {$name}." );
			}
			$desired[ $name ] = $value;
		}

		// Names previously written by the CLI fallback can shadow the managed
		// block's if-not-defined guards. Prefer stripping them from the file
		// during the direct write — do not spawn WP-CLI here (mid-job proc_open
		// is what failed in the first place).
		$previous = get_option( self::OPT_APPLIED_CONFIG, array() );
		$previous = is_array( $previous ) ? array_values( array_filter( array_map( 'strval', $previous ) ) ) : array();

		$direct = self::write_config_constants_direct( $desired, $previous );
		if ( ! is_wp_error( $direct ) ) {
			delete_option( self::OPT_APPLIED_CONFIG );
			return $direct;
		}

		$cli = self::apply_config_constants_via_cli( $desired );
		if ( ! is_wp_error( $cli ) ) {
			$suffix = '' === $cli ? 'WP-CLI fallback applied no constant changes.' : $cli;
			return $suffix . ' [direct write failed: ' . $direct->get_error_message() . ']';
		}

		return new \WP_Error(
			'config_write',
			sprintf(
				'Could not update wp-config.php constants (direct: %s; WP-CLI: %s).',
				$direct->get_error_message(),
				$cli->get_error_message()
			)
		);
	}

	/**
	 * Atomic managed-block write on the real writable wp-config.php.
	 *
	 * @param array    $constants   name => value.
	 * @param string[] $strip_names Extra define() names to remove (e.g. prior CLI applies).
	 * @return string|\WP_Error
	 */
	private static function write_config_constants_direct( $constants, $strip_names = array() ) {
		$path = self::locate_wp_config();
		if ( null === $path ) {
			return empty( $constants )
				? ''
				: new \WP_Error( 'no_wp_config', 'Could not locate a writable wp-config.php to set safety constants.' );
		}
		$resolved = realpath( $path );
		if ( false === $resolved ) {
			return new \WP_Error( 'no_wp_config', "Could not resolve wp-config.php path {$path}." );
		}
		$path = $resolved;
		$dir  = dirname( $path );
		if ( ! is_writable( $path ) || ! is_writable( $dir ) ) {
			return new \WP_Error( 'config_write', "wp-config.php is not replaceable at {$path} (file or parent directory is not writable)." );
		}

		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return new \WP_Error( 'config_read', "Could not read {$path}." );
		}
		$updated = self::strip_config_defines( $contents, $strip_names );
		$updated = self::upsert_config_block( $updated, self::build_config_block( $constants ) );
		// Against the file as it is on disk: a stripped define is a change too.
		if ( $updated === $contents ) {
			return '';
		}
		try {
			token_get_all( $updated, TOKEN_PARSE );
		} catch ( \ParseError $error ) {
			return new \WP_Error( 'config_syntax', 'Refusing to write wp-config.php because the generated file does not parse: ' . $error->getMessage() );
		}

		$mode   = @fileperms( $path );
		$owner  = @fileowner( $path );
		$group  = @filegroup( $path );
		$tmp    = $dir . '/.sandbox-sync-wp-config-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$backup = $dir . '/.sandbox-sync-wp-config-backup.php';
		$written = file_put_contents( $tmp, $updated, LOCK_EX );
		if ( false === $written || strlen( $updated ) !== $written ) {
			@unlink( $tmp );
			return new \WP_Error( 'config_write', "Could not write a complete temporary config in {$dir}." );
		}
		if ( false !== $mode ) {
			@chmod( $tmp, $mode & 0777 );
		}
		if ( false !== $owner ) {
			@chown( $tmp, $owner );
		}
		if ( false !== $group ) {
			@chgrp( $tmp, $group );
		}
		$verify = file_get_contents( $tmp );
		if ( $verify !== $updated ) {
			@unlink( $tmp );
			return new \WP_Error( 'config_verify', 'Temporary wp-config.php verification failed.' );
		}
		$fh = @fopen( $tmp, 'rb' );
		if ( $fh ) {
			if ( function_exists( 'fsync' ) && ! @fsync( $fh ) ) {
				fclose( $fh );
				@unlink( $tmp );
				return new \WP_Error( 'config_fsync', 'Could not flush the temporary wp-config.php to stable storage.' );
			}
			fclose( $fh );
		}
		if ( ! @copy( $path, $backup ) ) {
			@unlink( $tmp );
			return new \WP_Error( 'config_backup', "Could not create wp-config.php recovery copy {$backup}." );
		}
		@chmod( $backup, false !== $mode ? $mode & 0777 : 0600 );
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return new \WP_Error( 'config_rename', "Could not atomically activate the updated wp-config.php at {$path}." );
		}
		return empty( $constants )
			? 'Removed the safety constants block from wp-config.php.'
			: 'wp-config.php safety constants set: ' . implode( ', ', array_keys( $constants ) ) . '.';
	}

	/**
	 * WP-CLI fallback when the real wp-config parent directory is not writable.
	 *
	 * @param array $constants name => value.
	 * @return string|\WP_Error
	 */
	private static function apply_config_constants_via_cli( $constants ) {
		$previous = get_option( self::OPT_APPLIED_CONFIG, array() );
		if ( ! is_array( $previous ) ) {
			$previous = array();
		}

		$to_delete = array_values( array_diff( $previous, array_keys( $constants ) ) );
		foreach ( $to_delete as $name ) {
			$deleted = self::wp_config_cli_delete( $name );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		}

		$applied = array();
		foreach ( $constants as $name => $value ) {
			$set = self::wp_config_cli_set( $name, $value );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			$applied[] = $name;
		}

		if ( empty( $applied ) ) {
			delete_option( self::OPT_APPLIED_CONFIG );
			return empty( $to_delete ) ? '' : sprintf( 'Deleted %d previously applied constant(s) via WP-CLI.', count( $to_delete ) );
		}

		update_option( self::OPT_APPLIED_CONFIG, $applied, false );
		$msg = 'wp-config constants set via WP-CLI: ' . implode( ', ', $applied ) . '.';
		if ( ! empty( $to_delete ) ) {
			$msg .= sprintf( ' Deleted %d stale constant(s).', count( $to_delete ) );
		}
		return $msg;
	}

	/** @return true|\WP_Error */
	private static function wp_config_cli_set( $name, $value ) {
		$args = array( 'config', 'set', $name );
		if ( is_bool( $value ) ) {
			$args[] = $value ? 'true' : 'false';
			$args[] = '--raw';
		} elseif ( is_int( $value ) || is_float( $value ) ) {
			$args[] = (string) $value;
			$args[] = '--raw';
		} else {
			$args[] = (string) $value;
		}
		$args[] = '--type=constant';
		return self::run_wp_cli( $args );
	}

	/** @return true|\WP_Error */
	private static function wp_config_cli_delete( $name ) {
		$result = self::run_wp_cli( array( 'config', 'delete', $name, '--type=constant' ) );
		if ( is_wp_error( $result ) && false !== stripos( $result->get_error_message(), 'not defined' ) ) {
			return true;
		}
		return $result;
	}

	/**
	 * Runs `wp --path=<install> …` as an argv array (no shell).
	 *
	 * @param string[] $args WP-CLI arguments after the binary/`--path`.
	 * @return true|\WP_Error
	 */
	private static function run_wp_cli( array $args ) {
		$binary = self::find_wp_binary();
		$path   = self::wp_cli_install_path();
		if ( ! $binary ) {
			return new \WP_Error( 'config_cli', 'WP-CLI (`wp`) is not available.' );
		}
		if ( ! $path ) {
			return new \WP_Error( 'config_cli', 'Could not determine the WordPress install path for WP-CLI.' );
		}

		$cmd         = array_merge( array( $binary, '--path=' . $path, '--skip-plugins', '--skip-themes' ), array_values( $args ) );
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process = @proc_open( $cmd, $descriptors, $pipes, $path, null, array( 'bypass_shell' => true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
		if ( ! is_resource( $process ) ) {
			return new \WP_Error( 'config_cli', 'Could not start WP-CLI to update wp-config.php.' );
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		if ( 0 !== (int) $code ) {
			$detail = trim( $stderr . "\n" . $stdout );
			return new \WP_Error( 'config_cli', 'WP-CLI config update failed: ' . ( '' !== $detail ? $detail : 'exit ' . $code ) );
		}
		return true;
	}

	/** @return string|null Absolute path to the `wp` binary. */
	private static function find_wp_binary() {
		$candidates = array();
		$env        = getenv( 'WP_CLI_BIN' );
		if ( is_string( $env ) && '' !== $env ) {
			$candidates[] = $env;
		}
		$candidates[] = '/usr/local/bin/wp';
		$candidates[] = '/usr/bin/wp';
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate && is_executable( $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Docroot that contains the real wp-config.php (e.g. /srv/htdocs).
	 *
	 * @return string|null
	 */
	private static function wp_cli_install_path() {
		$config = self::locate_wp_config();
		if ( null === $config ) {
			return null;
		}
		$dir = dirname( $config );
		return is_dir( $dir ) ? $dir : null;
	}

	/**
	 * Locates wp-config.php the way WordPress does (ABSPATH, else one directory
	 * up when that parent is not another install), then resolves symlinks and
	 * prefers a path whose parent directory is writable.
	 *
	 * @return string|null Absolute real path when possible.
	 */
	public static function locate_wp_config() {
		$candidates = array();
		if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-config.php' ) ) {
			$candidates[] = ABSPATH . 'wp-config.php';
		}
		if ( defined( 'ABSPATH' ) ) {
			$parent_dir = dirname( ABSPATH );
			$parent     = $parent_dir . '/wp-config.php';
			if ( file_exists( $parent ) && ! file_exists( $parent_dir . '/wp-settings.php' ) ) {
				$candidates[] = $parent;
			}
		}

		$fallback = null;
		foreach ( $candidates as $candidate ) {
			$real = realpath( $candidate );
			if ( false === $real || ! is_readable( $real ) ) {
				continue;
			}
			if ( null === $fallback ) {
				$fallback = $real;
			}
			if ( is_writable( $real ) && is_writable( dirname( $real ) ) ) {
				return $real;
			}
		}
		return $fallback;
	}

	// -- Email blocking (loader hook) ---------------------------------------------------

	private static function activation_guard_path() {
		return WP_CONTENT_DIR . '/.sandbox-sync-activation-guard.php';
	}

	private static function read_activation_guard() {
		$path   = self::activation_guard_path();
		$raw    = is_file( $path ) ? @file_get_contents( $path ) : false;
		$prefix = "<?php exit; ?>\n";
		$guard  = false === $raw || 0 !== strpos( $raw, $prefix ) ? null : json_decode( substr( $raw, strlen( $prefix ) ), true );
		if ( ! is_array( $guard ) || empty( $guard['job_hash'] ) || empty( $guard['expires_at'] ) || (int) $guard['expires_at'] <= time() ) {
			if ( is_file( $path ) ) {
				@unlink( $path );
			}
			return null;
		}
		return $guard;
	}

	/**
	 * Establishes/renews the early-load activation guard for one job.
	 *
	 * @param string    $job_id Job.
	 * @param bool|null $closed Whether a failed sync left the sandbox closed,
	 *                          which changes what visitors are told; null
	 *                          keeps what the job's guard already says.
	 */
	public static function begin_activation_guard( $job_id, $closed = null ) {
		$job_hash = hash( 'sha256', (string) $job_id );
		$active   = self::read_activation_guard();
		if ( $active && ! hash_equals( (string) $active['job_hash'], $job_hash ) ) {
			return new \WP_Error( 'activation_guard_busy', 'Another job owns the sandbox activation guard.' );
		}
		if ( null === $closed ) {
			$closed = $active && ! empty( $active['closed'] );
		}
		$path  = self::activation_guard_path();
		$tmp   = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		$data  = "<?php exit; ?>\n" . wp_json_encode(
			array(
				'job_hash'   => $job_hash,
				'expires_at' => time() + self::ACTIVATION_GUARD_TTL,
				'closed'     => (bool) $closed,
			)
		);
		$wrote = file_put_contents( $tmp, $data, LOCK_EX ) === strlen( $data );
		@chmod( $tmp, 0600 );
		if ( ! $wrote || ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return new \WP_Error( 'activation_guard_write', 'Could not establish the sandbox activation guard.' );
		}
		return true;
	}

	/** @return int When the activation guard lapses, or 0 without one. */
	public static function activation_guard_expires_at() {
		$active = self::read_activation_guard();
		return $active ? (int) $active['expires_at'] : 0;
	}

	public static function end_activation_guard( $job_id ) {
		$active = self::read_activation_guard();
		if ( ! $active || ! hash_equals( (string) $active['job_hash'], hash( 'sha256', (string) $job_id ) ) ) {
			return false;
		}
		$path = self::activation_guard_path();
		return @unlink( $path ) || ! is_file( $path );
	}

	/**
	 * Called at mu-plugin load time. Cron, the authenticated AJAX controller,
	 * the Tools > Sandbox Sync admin screen, and WP-CLI may recover/monitor the
	 * guarded step; ordinary traffic receives 503.
	 */
	public static function enforce_activation_guard() {
		$guard = self::read_activation_guard();
		if ( ! $guard ) {
			return;
		}
		$is_cli        = defined( 'WP_CLI' ) && WP_CLI;
		$is_cron       = wp_doing_cron();
		$is_job_ajax   = wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'sandbox_sync' === (string) $_REQUEST['action'];
		// Allow the operator status UI through so a long uploads-finalize →
		// database → file-activation window does not look like a dead site.
		$is_admin_page = is_admin()
			&& isset( $_GET['page'] ) && 'sandbox-sync' === (string) $_GET['page'];
		if ( $is_cli || $is_cron || $is_job_ajax || $is_admin_page ) {
			return;
		}
		http_response_code( 503 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		header( 'Retry-After: 30' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		echo ! empty( $guard['closed'] )
			? 'This sandbox is closed: a sync failed after replacing its database and could not put the earlier data back (the live site is unaffected). An administrator can see what to do in Tools → Sandbox Sync or with wp sandbox-sync status.'
			: 'Sandbox Sync is activating freshly synced data on this sandbox (the live site is unaffected). Frontend traffic is paused until the job finishes activation — open Tools → Sandbox Sync or retry shortly.';
		exit;
	}

	/**
	 * Called from the loader on every request: enforces the email block and
	 * surfaces it to admins.
	 */
	public static function init() {
		if ( get_option( self::OPT_BLOCK_EMAIL ) ) {
			self::add_email_hook();
		}
		if ( get_option( self::OPT_BLOCK_HTTP ) ) {
			self::add_http_hook();
		}
		if ( Auth::is_sandbox_site() ) {
			self::add_sandbox_marker_hooks();
		}
	}

	/** Adds defense-in-depth indexing headers plus an unmistakable admin bar marker. */
	private static function add_sandbox_marker_hooks() {
		if ( self::$marker_hooks_added ) {
			return;
		}
		self::$marker_hooks_added = true;
		add_filter(
			'wp_headers',
			function ( $headers ) {
				$headers['X-Robots-Tag'] = 'noindex, nofollow, noarchive';
				return $headers;
			},
			PHP_INT_MAX
		);
		add_filter(
			'robots_txt',
			function () {
				return "User-agent: *\nDisallow: /\n";
			},
			PHP_INT_MAX
		);
		add_action(
			'admin_bar_menu',
			function ( $bar ) {
				if ( is_object( $bar ) && method_exists( $bar, 'add_node' ) ) {
					$bar->add_node(
						array(
							'id'    => 'sandbox-sync-environment',
							'title' => 'SANDBOX ENVIRONMENT',
							'href'  => admin_url( 'tools.php?page=sandbox-sync' ),
							'meta'  => array( 'class' => 'sandbox-sync-environment' ),
						)
					);
				}
			},
			1
		);
		add_action(
			'admin_head',
			function () {
				echo '<style>#wpadminbar .sandbox-sync-environment>.ab-item{background:#b32d2e!important;color:#fff!important;font-weight:700}</style>';
			}
		);
	}

	/**
	 * Enables process- and option-level guards before any cloned database or
	 * plugin code can become active. Returns the previous state for rollback.
	 */
	public static function engage_runtime_guard( $source_url ) {
		$previous = array(
			'email' => get_option( self::OPT_BLOCK_EMAIL, false ),
			'http'  => get_option( self::OPT_BLOCK_HTTP, false ),
		);
		update_option( self::OPT_BLOCK_EMAIL, 1, false );
		self::set_http_allowlist( array( $source_url ) );
		self::add_email_hook();
		self::add_http_hook();
		return $previous;
	}

	public static function restore_runtime_guard( $previous ) {
		if ( ! empty( $previous['email'] ) ) {
			update_option( self::OPT_BLOCK_EMAIL, $previous['email'], false );
		} else {
			delete_option( self::OPT_BLOCK_EMAIL );
		}
		if ( ! empty( $previous['http'] ) ) {
			update_option( self::OPT_BLOCK_HTTP, $previous['http'], false );
			self::add_http_hook();
		} else {
			self::remove_http_block();
		}
	}

	/**
	 * Lets one connection reach its service until the next sync, so that it
	 * can be set up on a sandbox that blocks outbound requests: Jetpack
	 * cannot connect without WordPress.com, and several providers check a
	 * key when it is saved. For Jetpack, offline mode is lifted too.
	 *
	 * Deliberately an action someone takes, per connection: nothing is open
	 * on a sandbox whose team sets up no connection. The next sync closes
	 * the service again unless the connection is by then the sandbox's own.
	 *
	 * Refused until a sync has recorded the connection. A sandbox that has
	 * not been through one may still hold live's credentials for it.
	 *
	 * @param string $key Connection key.
	 * @return string|\WP_Error What was done, in a sentence.
	 */
	public static function allow_connection( $key ) {
		if ( ! in_array( $key, Connections::keys(), true ) ) {
			return new \WP_Error( 'unknown_connection', sprintf( 'Unknown connection "%s". Known connections: %s.', (string) $key, implode( ', ', Connections::keys() ) ) );
		}
		if ( ! Auth::is_sandbox_site_now() ) {
			return new \WP_Error( 'not_a_sandbox', 'This site is not marked as a sandbox. Connections are only opened on a sandbox.' );
		}
		if ( Job::is_active( Job::get() ) ) {
			return new \WP_Error( 'job_running', 'A sync is running and decides what the sandbox may reach. Open the connection once it has finished.' );
		}
		// A failed sync left the options in place as live's copy: what the
		// sandbox holds for any connection may be live's credentials.
		if ( null !== Sync_Runner::left_swapped() ) {
			return new \WP_Error( 'left_swapped', 'A failed sync left this sandbox closed, possibly on live\'s data. Run a sync with the database first, or put the earlier tables back, then open the connection.' );
		}
		// Until a sync has dealt with a connection, what the sandbox holds
		// for it could be live's, and the next sync erases it anyway.
		if ( ! isset( Connections::record()[ $key ] ) ) {
			return new \WP_Error( 'not_recorded', sprintf( 'No sync has recorded %s on this sandbox yet, so what it holds for it could be live\'s. Run a sync first, then open the connection to set it up.', Connections::label( $key ) ) );
		}
		$origins = Connections::origins( $key );
		if ( 'manager' === $key && empty( $origins ) ) {
			return new \WP_Error( 'no_hub', 'This sandbox has no hub address of its own, so Newspack Manager points at the same hub as live. Define NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE in wp-config.php first.' );
		}

		// Offline mode first: the step that can fail. Opening the service
		// before it would leave WordPress.com reachable after an error.
		if ( 'jetpack' === $key ) {
			$online = self::lift_jetpack_offline_mode();
			if ( is_wp_error( $online ) ) {
				return $online;
			}
		}
		// No allowlist means outbound requests are not blocked: nothing to open.
		$allowed = get_option( self::OPT_BLOCK_HTTP );
		if ( is_array( $allowed ) ) {
			update_option( self::OPT_BLOCK_HTTP, array_values( array_unique( array_merge( $allowed, $origins ) ) ), false );
		}
		return Connections::label( $key ) . ' can reach its service until the next sync. Connect it now with a sandbox account, and later syncs keep the connection.';
	}

	/** Whether Jetpack is offline for a line that opening it for setup takes out. */
	public static function jetpack_kept_offline() {
		$path     = self::locate_wp_config();
		$contents = null === $path ? false : file_get_contents( $path );
		return false !== $contents && self::config_keeps_offline( $contents, defined( 'JETPACK_DEV_DEBUG' ) ? (bool) JETPACK_DEV_DEBUG : null );
	}

	/**
	 * Whether wp-config.php turns Jetpack's offline mode on. The constant
	 * tells what a line outside the block comes to, with its condition and its
	 * value; the file tells that the line is there. A sync's own line counts
	 * without the constant: PHP can serve the file from its cache for a moment
	 * after the sync wrote it. Pure function (unit-tested).
	 *
	 * @param string    $contents wp-config.php contents.
	 * @param bool|null $constant JETPACK_DEV_DEBUG in this request, null when not defined.
	 * @return bool
	 */
	public static function config_keeps_offline( $contents, $constant ) {
		if ( false === $constant ) {
			return false;
		}
		return ! empty( self::parse_config_block( $contents )['JETPACK_DEV_DEBUG'] )
			|| ( true === $constant && self::defines_outside_block( $contents, 'JETPACK_DEV_DEBUG' ) );
	}

	/**
	 * Takes JETPACK_DEV_DEBUG out of wp-config.php: the line a sync wrote in
	 * its block, and a line outside it, such as the one site-creation tooling
	 * writes on staging sites. In offline mode Jetpack cannot connect at all.
	 *
	 * Only this action removes the line outside the block. Until someone opens
	 * Jetpack, a sync's own line keeps the sandbox offline whatever else the
	 * file says.
	 *
	 * @return true|\WP_Error
	 */
	private static function lift_jetpack_offline_mode() {
		$path     = self::locate_wp_config();
		$contents = null === $path ? false : file_get_contents( $path );
		$block    = false === $contents ? array() : self::parse_config_block( $contents );
		$outside  = false !== $contents && self::defines_outside_block( $contents, 'JETPACK_DEV_DEBUG' );
		$refusal  = new \WP_Error( 'jetpack_offline', 'Jetpack cannot connect yet: this sandbox keeps it in offline mode. Ask a developer to remove JETPACK_DEV_DEBUG from wp-config.php, then try again.' );
		// Before anything is written, and before WP-CLI, which would remove a
		// line whatever depends on it.
		if ( $outside && self::defines_outside_block( self::strip_config_defines( $contents, array( 'JETPACK_DEV_DEBUG' ) ), 'JETPACK_DEV_DEBUG' ) ) {
			return $refusal;
		}
		if ( array_key_exists( 'JETPACK_DEV_DEBUG', $block ) || $outside ) {
			unset( $block['JETPACK_DEV_DEBUG'] );
			$written = self::write_config_constants_direct( $block, $outside ? array( 'JETPACK_DEV_DEBUG' ) : array() );
			if ( is_wp_error( $written ) && $outside ) {
				// Where the file cannot be replaced, WP-CLI may still edit it.
				$written = self::wp_config_cli_delete( 'JETPACK_DEV_DEBUG' );
			}
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			$after = file_get_contents( $path );
			if ( false !== $after && self::defines_outside_block( $after, 'JETPACK_DEV_DEBUG' ) ) {
				return $refusal;
			}
		}
		// Where the block could not be written, WP-CLI set the constants.
		$applied = get_option( self::OPT_APPLIED_CONFIG, array() );
		if ( is_array( $applied ) && in_array( 'JETPACK_DEV_DEBUG', $applied, true ) ) {
			$deleted = self::wp_config_cli_delete( 'JETPACK_DEV_DEBUG' );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
			update_option( self::OPT_APPLIED_CONFIG, array_values( array_diff( $applied, array( 'JETPACK_DEV_DEBUG' ) ) ), false );
		}
		return true;
	}

	private static function set_http_allowlist( $urls ) {
		// WordPress uses its HTTP API to spawn wp-cron.php and run loopback health
		// checks. Keep both configured local origins reachable while continuing to
		// deny every unrelated external destination.
		$urls[] = home_url();
		$urls[] = site_url();
		update_option( self::OPT_BLOCK_HTTP, self::http_origins( $urls ), false );
	}

	/**
	 * Whether a URL's origin is on the allowlist. Pure function
	 * (unit-tested). An entry is an origin, or "https://*.example.com" for
	 * any subdomain of example.com: such an entry matches at a label
	 * boundary, over https, on the default port, and nothing else.
	 *
	 * @param string   $url     Request URL.
	 * @param string[] $allowed Allowlist entries.
	 * @return bool
	 */
	public static function origin_allowed( $url, $allowed ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$port   = ! empty( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( in_array( $scheme . '://' . $host . ( $port ? ':' . $port : '' ), (array) $allowed, true ) ) {
			return true;
		}
		if ( 'https' !== $scheme || ( 0 !== $port && 443 !== $port ) ) {
			return false;
		}
		foreach ( (array) $allowed as $entry ) {
			if ( ! is_string( $entry ) || 0 !== strpos( $entry, 'https://*.' ) ) {
				continue;
			}
			$suffix = substr( $entry, strlen( 'https://*' ) );
			if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	private static function http_origins( $urls ) {
		$origins = array();
		foreach ( $urls as $url ) {
			$parts = wp_parse_url( $url );
			if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				continue;
			}
			$origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
			if ( ! empty( $parts['port'] ) ) {
				$origin .= ':' . (int) $parts['port'];
			}
			$origins[] = $origin;
		}
		return array_values( array_unique( $origins ) );
	}

	private static function add_email_hook() {
		if ( self::$email_hook_added ) {
			return;
		}
		self::$email_hook_added = true;
		// WP >= 5.7: short-circuits wp_mail() entirely.
		add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );

		add_action(
			'admin_notices',
			function () {
				if ( current_user_can( 'manage_options' ) ) {
					echo '<div class="notice notice-warning"><p><strong>Sandbox Sync:</strong> outgoing email is blocked on this site (sync safety rule). Manage it under Tools &rsaquo; Sandbox Sync.</p></div>';
				}
			}
		);
	}

	private static function add_http_hook() {
		if ( null !== self::$http_hook ) {
			return;
		}
		self::$http_hook = function ( $preempt, $args, $url ) {
			// Merge local origins at request time as well, so sites upgrading from
			// an older stored allowlist recover loopback behavior immediately.
			$allowed = array_values(
				array_unique(
					array_merge(
						(array) get_option( self::OPT_BLOCK_HTTP, array() ),
						self::http_origins( array( home_url(), site_url() ) )
					)
				)
			);
			if ( ! self::origin_allowed( $url, $allowed ) ) {
				return new \WP_Error( 'sandbox_sync_http_blocked', 'Outbound HTTP request blocked by Sandbox Sync safety policy.' );
			}
			if ( ! Connections::request_permitted( $url, $args ) ) {
				return new \WP_Error( 'sandbox_sync_http_blocked', 'Outbound HTTP request blocked by Sandbox Sync safety policy: only test-mode keys may reach Stripe from a sandbox.' );
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', self::$http_hook, PHP_INT_MAX, 3 );
	}

	/**
	 * Takes the request block off: the allowlist, and the hook of this
	 * process. Without its allowlist the hook denies everything, live
	 * included, and the sync still has live to call after its safety step.
	 */
	private static function remove_http_block() {
		delete_option( self::OPT_BLOCK_HTTP );
		if ( null !== self::$http_hook ) {
			remove_filter( 'pre_http_request', self::$http_hook, PHP_INT_MAX );
			self::$http_hook = null;
		}
	}
}
