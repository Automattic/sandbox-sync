<?php
/**
 * Tools > Sandbox Sync admin screen + AJAX handlers.
 *
 * The same screen serves both roles:
 *  - Source (live) box: pairing keys, list of paired sandboxes (with token
 *    expiry) and per-sandbox revocation.
 *  - Sandbox box: connection management, the "this site is a sandbox"
 *    guardrail flag, sync options (what to sync, incremental, background),
 *    the Reset sandbox button, and a live job panel (progress, per-step log,
 *    cancel) that reattaches to a running job when the page is reopened.
 *
 * Assets are inlined because the mu-plugin's class directory lives outside
 * wp-content (only the loader is symlinked into mu-plugins/), so there is no
 * URL to enqueue files from.
 */

namespace SandboxSync;

defined( 'ABSPATH' ) || exit;

class Admin_Page {

	const NONCE_ACTION = 'sandbox-sync';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'wp_ajax_sandbox_sync', array( __CLASS__, 'handle_ajax' ) );
	}

	public static function register_menu() {
		add_management_page(
			'Sandbox Sync',
			'Sandbox Sync',
			'manage_options',
			'sandbox-sync',
			array( __CLASS__, 'render_page' )
		);
	}

	// -- AJAX -----------------------------------------------------------------

	public static function handle_ajax() {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}

		$op = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';

		switch ( $op ) {
			case 'generate_key':
				wp_send_json_success(
					array(
						'message'     => 'Pairing key generated. Copy it to the sandbox now — it is shown only once.',
						'pairing_key' => Auth::generate_pairing_key(),
					)
				);
				break;

			case 'revoke':
				$hash = isset( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';
				if ( '' === $hash ) {
					Auth::revoke_source();
					wp_send_json_success( array( 'message' => 'All sandbox access revoked.' ) );
				}
				if ( ! Auth::revoke_sandbox( $hash ) ) {
					wp_send_json_error( array( 'message' => 'Unknown sandbox.' ) );
				}
				wp_send_json_success( array( 'message' => 'Sandbox access revoked.' ) );
				break;

			case 'connect':
				$source_url  = isset( $_POST['source_url'] ) ? esc_url_raw( wp_unslash( $_POST['source_url'] ) ) : '';
				$pairing_key = isset( $_POST['pairing_key'] ) ? sanitize_text_field( wp_unslash( $_POST['pairing_key'] ) ) : '';
				$site        = Client::handshake( $source_url, $pairing_key );
				if ( is_wp_error( $site ) ) {
					wp_send_json_error( array( 'message' => $site->get_error_message() ) );
				}
				wp_send_json_success(
					array(
						'message' => sprintf( 'Connected to %s.', isset( $site['home'] ) ? $site['home'] : $source_url ),
					)
				);
				break;

			case 'disconnect':
				Auth::disconnect();
				wp_send_json_success( array( 'message' => 'Disconnected from the source site.' ) );
				break;

			case 'set_sandbox_flag':
				$enabled = ! empty( $_POST['enabled'] ) && '0' !== $_POST['enabled'];
				Auth::set_sandbox_flag( $enabled );
				wp_send_json_success(
					array(
						'message' => $enabled
							? 'This site is now marked as a sandbox: syncs may overwrite it.'
							: 'Sandbox flag removed: syncs into this site are blocked.',
					)
				);
				break;

			case 'fetch_source_plugins':
				// The plugin rows alone, read again after a sync: one request
				// to live instead of the three the pickers need on load.
				$plugins = Client::get_json( 'plugins' );
				if ( is_wp_error( $plugins ) ) {
					wp_send_json_error( array( 'message' => $plugins->get_error_message() ) );
				}
				$compared = Plugin_Compare::compare( (array) ( $plugins['plugins'] ?? array() ), Plugin_Compare::read_local() );
				wp_send_json_success(
					array(
						'plugins'             => $compared['rows'],
						'channel'             => $compared['channel'],
						'first_sync_removals' => Sync_Runner::preview_first_sync_removals( $plugins ),
					)
				);
				break;

			case 'fetch_source_meta':
				// Plugin list, offerable wp-config constants and uploads
				// year/month layout from the live site, for the pickers.
				$metadata  = Client::get_json_parallel(
					array(
						'plugins'        => array(),
						'constants'      => array(),
						'uploads_scopes' => array(),
					)
				);
				$plugins   = $metadata['plugins'];
				$constants = $metadata['constants'];
				$uploads   = $metadata['uploads_scopes'];
				if ( is_wp_error( $plugins ) ) {
					wp_send_json_error( array( 'message' => $plugins->get_error_message() ) );
				}
				if ( is_wp_error( $constants ) ) {
					wp_send_json_error( array( 'message' => $constants->get_error_message() ) );
				}
				if ( is_wp_error( $uploads ) ) {
					wp_send_json_error( array( 'message' => $uploads->get_error_message() ) );
				}
				// Live's rows gain this sandbox's version, symlink and release
				// channel, so the picker shows what a sync would change or keep.
				$compared           = Plugin_Compare::compare( (array) ( $plugins['plugins'] ?? array() ), Plugin_Compare::read_local() );
				$plugins['plugins'] = $compared['rows'];
				// The last sync's selection applied to live's current lists. Only
				// the rows the picker lets one tick count: a symlink never travels.
				$selectable = array();
				foreach ( (array) $plugins['plugins'] as $row ) {
					if ( empty( $row['symlink'] ) && empty( $row['sandbox_symlink'] ) && isset( $row['top'] ) ) {
						$selectable[] = $row['top'];
					}
				}
				$sync_options = Remembered_Options::page_config();
				$picked       = Remembered_Options::picked( $sync_options['state'], $selectable, $uploads, wp_list_pluck( (array) $constants['constants'], 'name' ) );
				// A list that now ticks all of live's entries no longer reads as
				// "not the defaults" in the line above the form.
				$sync_options['differences'] = Remembered_Options::differences( $sync_options['state'], $picked['covers'] );
				wp_send_json_success(
					array(
						'plugins'   => $plugins['plugins'],
						'channel'   => $compared['channel'],
						'constants' => $constants['constants'],
						'uploads'   => $uploads,
						'picked'    => $picked,
						'remembered' => array(
							'line'        => Remembered_Options::summary( $sync_options ),
							'differences' => $sync_options['differences'],
						),
						// Sandbox-only plugins and themes a sync started now would keep,
						// and those it would still remove while no sync is recorded.
						'kept'                => Sync_Runner::preview_kept( $plugins ),
						'kept_plugins_picked' => Sync_Runner::preview_kept( $plugins, true ),
						'first_sync_removals' => Sync_Runner::preview_first_sync_removals( $plugins ),
					)
				);
				break;

			case 'allow_connection':
				// Opens one connection's service until the next sync, to set it up.
				$allowed = Safety::allow_connection( isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '' );
				if ( is_wp_error( $allowed ) ) {
					wp_send_json_error( array( 'message' => $allowed->get_error_message() ) );
				}
				wp_send_json_success( array( 'message' => $allowed ) );
				break;

			case 'connection_status':
				// The connection rows, read again after a sync or a setup action.
				wp_send_json_success( array( 'connections' => Connections::status() ) );
				break;

			case 'disk_check':
				// Run ahead of Start, when the page loads and when the
				// selection changes, so Start finds the answer ready. The
				// counts are kept for the start request to reuse.
				$raw_options = isset( $_POST['options'] ) ? json_decode( wp_unslash( $_POST['options'] ), true ) : array();
				set_time_limit( Disk_Space::LIVE_BUDGET + Disk_Space::LOCAL_BUDGET + 60 );
				$checked = Disk_Space::check( is_array( $raw_options ) ? $raw_options : array() );
				wp_send_json_success(
					array(
						'line'    => Disk_Space::page_line( $checked ),
						'refusal' => 'short' === $checked['status'] ? Disk_Space::refusal( $checked, 'admin' ) : '',
					)
				);
				break;

			case 'start_job':
				$raw_options = isset( $_POST['options'] ) ? json_decode( wp_unslash( $_POST['options'] ), true ) : array();
				$raw_options = is_array( $raw_options ) ? $raw_options : array();
				$background  = ! empty( $_POST['background'] ) && '0' !== $_POST['background'];

				// skip_disk_check in the options is the Start anyway choice.
				$job = Sync_Runner::start_job( $raw_options, $background, get_current_user_id() );
				if ( is_wp_error( $job ) && 'disk_space_short' === $job->get_error_code() ) {
					$checked = $job->get_error_data();
					wp_send_json_error(
						array(
							'message' => Disk_Space::refusal( $checked, 'admin' ),
							'disk'    => array(
								'line'    => Disk_Space::page_line( $checked ),
								'refusal' => Disk_Space::refusal( $checked, 'admin' ),
							),
						)
					);
				}
				// A start refused with a code of a reset is sent with its next
				// step: entries a reset could not put back stop any sync.
				if ( is_wp_error( $job ) ) {
					wp_send_json_error( array( 'message' => Sync_Runner::reset_error_text( $job ) ) );
				}
				// What the line above the options says now that this sync's
				// options are the remembered ones.
				wp_send_json_success(
					array(
						'job'        => Job::public_state( $job ),
						'remembered' => array( 'line' => Remembered_Options::summary( Remembered_Options::page_config() ) ),
					)
				);
				break;

			case 'reset_check':
				// The first press of Reset sandbox from live: what a reset
				// started now would change, and whether it fits. Nothing is
				// posted with it: a reset has no options to send.
				set_time_limit( Disk_Space::LIVE_BUDGET + Disk_Space::LOCAL_BUDGET + 60 );
				$checked = self::reset_check();
				if ( is_wp_error( $checked ) ) {
					wp_send_json_error( self::reset_error_data( $checked ) );
				}
				wp_send_json_success( $checked );
				break;

			case 'reset_start':
				// The second press, after the confirmation. Two posted values
				// are read and no other: the fingerprint of the check the
				// person was shown, and the Reset anyway choice.
				$posted = self::reset_posted( $_POST );
				$job    = self::reset_start( $posted['fingerprint'], $posted['skip_disk_check'], get_current_user_id() );
				if ( is_wp_error( $job ) ) {
					wp_send_json_error( self::reset_error_data( $job ) );
				}
				// The line above the sync options is left as it is: a reset is
				// not remembered.
				wp_send_json_success( array( 'job' => Job::public_state( $job ) ) );
				break;

			case 'job_tick':
				// Browser-driven processing: runs steps for a short budget if
				// the slice lock is free (the cron worker may hold it).
				$job = Sync_Runner::process_slice( 8 );
				wp_send_json_success( array( 'job' => self::public_job_state( $job ) ) );
				break;

			case 'job_status':
				wp_send_json_success( array( 'job' => self::public_job_state( Job::get() ) ) );
				break;

			case 'cancel_job':
				$job = Sync_Runner::cancel_job();
				if ( is_wp_error( $job ) ) {
					wp_send_json_error( array( 'message' => $job->get_error_message() ) );
				}
				wp_send_json_success(
					array(
						'message' => 'Emergency stop requested locally and signalled to the live source. Cleanup will run at the next safe checkpoint.',
						'job'     => Job::public_state( $job ),
					)
				);
				break;

			case 'cleanup':
				$result = Sync_Runner::cleanup();
				// A clean-up is refused with a code of a reset as well.
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( array( 'message' => Sync_Runner::reset_error_text( $result ) ) );
				}
				wp_send_json_success( array( 'message' => "Cleaned up ({$result} working tables dropped)." ) );
				break;

			case 'job_log':
				$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
				if ( ! self::history_has_job( $job_id ) ) {
					$current = Job::get();
					if ( ! is_array( $current ) || ! hash_equals( (string) $current['id'], $job_id ) ) {
						wp_send_json_error( array( 'message' => 'No retained log for that job.' ), 404 );
					}
				}
				$log = Job::read_log_file( $job_id );
				if ( is_wp_error( $log ) ) {
					wp_send_json_error( array( 'message' => $log->get_error_message() ), 400 );
				}
				wp_send_json_success(
					array(
						'job_id' => $job_id,
						'log'    => $log,
						'path'   => Job::log_path( $job_id ),
					)
				);
				break;

			default:
				wp_send_json_error( array( 'message' => 'Unknown operation.' ), 400 );
		}
	}

	/**
	 * What the page shows under Reset sandbox from live after its first
	 * press: what a reset started now would change in plugins/ and themes/,
	 * what a first sync still removes, and whether the reset fits on the
	 * disk. Nothing is moved, stored or remembered, and nothing of the sync
	 * form is read: the options are those of every reset
	 * (Sync_Runner::options_for_reset()).
	 *
	 * The fingerprint goes back with the start request. The start decides
	 * again and is refused when its own differs, so a reset never does
	 * something else than what was shown here.
	 *
	 * Live is asked once where its links point. The lines and the removals
	 * are read from that one answer.
	 *
	 * @return array|\WP_Error [ 'lines' => string[], the sentences of
	 *                         Sync_Runner::reset_preview(); 'first_sync' => string[], what a
	 *                         first sync removes, one sentence per directory;
	 *                         'first_sync_removals' => the same as names per directory
	 *                         (Sync_Runner::preview_first_sync_removals()), for the line the
	 *                         confirmation of any first sync has; 'fingerprint' => string;
	 *                         'disk' => [ 'line' => string, the comparison in one sentence,
	 *                         'refusal' => string, '' unless the reset cannot fit ] ]. The error
	 *                         is the one that would refuse the start of any sync on this site
	 *                         (Sync_Runner::sync_refusal()), job_running, or
	 *                         Sync_Runner::reset_preview()'s.
	 */
	public static function reset_check() {
		$refusal = Sync_Runner::sync_refusal();
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}
		// A running sync has its stages on the disk and keeps live busy: what a
		// reset would change, and what it needs, cannot be said until it ends.
		if ( Job::is_active( Job::get() ) ) {
			return new \WP_Error( 'job_running', 'A sync is already running. Cancel it first or wait for it to finish.' );
		}
		$response = Client::get_source_plugins();
		$preview  = Sync_Runner::reset_preview( $response );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$checked = Disk_Space::check( Sync_Runner::options_for_reset() );
		return array(
			'lines'               => $preview['lines'],
			'first_sync'          => $preview['first_sync'],
			'first_sync_removals' => Sync_Runner::preview_first_sync_removals( $response ),
			'fingerprint'         => $preview['fingerprint'],
			'disk'                => array(
				'line'    => Disk_Space::page_line( $checked, true ),
				'refusal' => 'short' === $checked['status'] ? Disk_Space::refusal( $checked, 'admin', true ) : '',
			),
		);
	}

	/**
	 * What the start of a reset reads from its request: the fingerprint of
	 * the check the person was shown, and the Reset anyway choice. Whatever
	 * else is posted, sync options included, is not read.
	 *
	 * The fingerprint is passed on as it was posted. reset_start() takes it
	 * only as 64 lower-case hexadecimal digits, which the slashes WordPress
	 * adds to a request leave as they are.
	 *
	 * @param mixed $posted The posted request ($_POST).
	 * @return array [ 'fingerprint' => string, '' when none was posted as a string;
	 *               'skip_disk_check' => bool, true for any value but an empty one and '0' ]:
	 *               the first two arguments of reset_start().
	 */
	public static function reset_posted( $posted ) {
		$posted = is_array( $posted ) ? $posted : array();
		return array(
			'fingerprint'     => isset( $posted['fingerprint'] ) && is_string( $posted['fingerprint'] ) ? $posted['fingerprint'] : '',
			'skip_disk_check' => ! empty( $posted['skip_disk_check'] ) && '0' !== $posted['skip_disk_check'],
		);
	}

	/**
	 * Starts a reset from the page, in the background. The job gets the
	 * options of every reset from Sync_Runner::start_job(): the page sends
	 * none.
	 *
	 * A start from the page is held to a check. The confirmation the person
	 * answered was built from one, so a request that brings no fingerprint of
	 * a check is refused before live is asked anything.
	 *
	 * @param mixed $fingerprint     The fingerprint reset_check() answered with.
	 * @param bool  $skip_disk_check The Reset anyway choice: start although the disk
	 *                               comparison says the reset cannot fit.
	 * @param int   $user_id         Admin whose session survives the swap.
	 * @return array|\WP_Error The created job. Errors: reset_check_missing, or
	 *                         Sync_Runner::start_job()'s.
	 */
	public static function reset_start( $fingerprint, $skip_disk_check, $user_id ) {
		if ( ! is_string( $fingerprint ) || 1 !== preg_match( '/^[0-9a-f]{64}\z/', $fingerprint ) ) {
			return new \WP_Error( 'reset_check_missing', 'A reset is started from a check of what it would change. Press Reset sandbox from live to check, then again to start.' );
		}
		return Sync_Runner::start_job(
			array(
				'skip_disk_check' => (bool) $skip_disk_check,
				'fingerprint'     => $fingerprint,
			),
			true,
			$user_id,
			'reset'
		);
	}

	/**
	 * What the page is sent when a check or a start of a reset is refused.
	 * A disk refusal carries the comparison, in the words of a reset, for the
	 * Reset anyway choice. An error of a reset is followed by its next step,
	 * as on the command line (Sync_Runner::reset_error_text()).
	 *
	 * @param \WP_Error $error What reset_check() or reset_start() returned.
	 * @return array [ 'message' => string ] and, for a disk refusal, 'disk' => [ 'line' =>
	 *               string, 'refusal' => string ].
	 */
	public static function reset_error_data( $error ) {
		$checked = $error->get_error_data();
		if ( 'disk_space_short' === $error->get_error_code() && is_array( $checked ) ) {
			$refusal = Disk_Space::refusal( $checked, 'admin', true );
			return array(
				'message' => $refusal,
				'disk'    => array(
					'line'    => Disk_Space::page_line( $checked, true ),
					'refusal' => $refusal,
				),
			);
		}
		return array( 'message' => Sync_Runner::reset_error_text( $error ) );
	}

	/** True when $job_id appears in the retained sync history. */
	private static function history_has_job( $job_id ) {
		if ( ! is_string( $job_id ) || ! preg_match( '/^[a-f0-9]{12}$/', $job_id ) ) {
			return false;
		}
		$history = get_option( Sync_Runner::OPT_HISTORY );
		if ( ! is_array( $history ) ) {
			return false;
		}
		foreach ( $history as $report ) {
			if ( ! empty( $report['job_id'] ) && hash_equals( (string) $report['job_id'], $job_id ) ) {
				return true;
			}
		}
		return false;
	}

	/** Adds best-effort source counters only while a directory plan is active. */
	private static function public_job_state( $job ) {
		$state = Job::public_state( $job );
		if ( ! is_array( $state ) || Job::S_RUNNING !== $state['status'] || ! isset( $job['steps'][ $job['current'] ] ) ) {
			return $state;
		}
		$step = $job['steps'][ $job['current'] ];
		$dir  = 'uploads_finalize' === $step['type'] ? 'uploads' : ( $step['args']['dir'] ?? '' );
		if ( ( 'dir_plan' !== $step['type'] && 'uploads_finalize' !== $step['type'] ) || '' === $dir ) {
			return $state;
		}
		$progress = Client::get_transfer_progress();
		if ( is_array( $progress )
			&& $dir === $progress['dir']
			&& time() - (int) $progress['updated_at'] <= 15 ) {
			$state['live_progress'] = $progress;
		}
		return $state;
	}

	// -- Page -----------------------------------------------------------------

	public static function render_page() {
		$connection  = Auth::get_connection();
		$history     = get_option( Sync_Runner::OPT_HISTORY );
		$history     = is_array( $history ) ? array_reverse( $history ) : array();
		$sandboxes   = Auth::get_sandboxes();
		$is_sandbox  = Auth::is_sandbox_site();
		$job         = Job::get();
		// The form opens with the options of the last sync started here.
		$sync_options = Remembered_Options::page_config();
		$form         = $sync_options['state'];
		$admin_config = wp_json_encode(
			array(
				// What the start confirmation says about a first sync until live
				// has answered, and if it never does: entries may go, unnamed.
				'firstSync'  => Sync_Runner::preview_first_sync_removals( null ),
				'nonce'      => wp_create_nonce( self::NONCE_ACTION ),
				'initialJob' => Job::page_state( $job ),
				'confirm'    => Start_Confirmation::strings(),
				// For the hint on the excluded tables box.
				'tables'     => Start_Confirmation::local_tables(),
				// The sandbox's connections: where the last sync left each one.
				'connections' => Connections::status(),
				// How long a free space comparison stays good for Start.
				'diskTtl'     => Disk_Space::CACHE_TTL,
				'syncOptions' => $sync_options,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		?>
		<div class="wrap">
			<h1>Sandbox Sync</h1>

			<div id="sbs-notice" class="notice" style="display:none;"><p></p></div>

			<?php
			$left_swapped = Sync_Runner::left_swapped();
			if ( null !== $left_swapped ) :
				$guard_until = Safety::activation_guard_expires_at();
				?>
				<div class="notice notice-error sbs-left-swapped">
					<p><strong>This sandbox was left closed by a failed sync.</strong>
						<?php
						echo esc_html(
							sprintf(
								'On %s a sync replaced the database and could not put the earlier data back. The sandbox may be running on live\'s data without the safety rules. Email and outbound requests stay blocked until a sync completes.',
								wp_date( 'Y-m-d H:i', (int) $left_swapped['since'] )
							)
						);
						?>
					</p>
					<p>
						<?php
						echo esc_html(
							$guard_until > 0
								? sprintf( 'Visitors get a 503 response until %s. The closure lasts one hour from the last failure so that the login page does not stay closed with it; after that the site is open as it is.', wp_date( 'H:i', $guard_until ) )
								: 'The one-hour closure for visitors has ended: the site is open as it is.'
						);
						?>
					</p>
					<p><?php echo esc_html( 'To fix it, start a sync with Database ticked, without excluding the options, users or usermeta tables or any table the failed sync replaced: it replaces the database, erases every connection as on a first sync, runs the safety rules, and drops the tables the failed sync kept. Or put the earlier tables back from the command line with wp sandbox-sync restore-earlier-tables.' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="sbs-cards">

				<div class="card sbs-card">
					<h2>This site as a source (live)</h2>
					<?php if ( ! empty( $sandboxes ) ) : ?>
						<table class="widefat striped" style="margin-bottom:12px;">
							<thead>
								<tr>
									<th>Paired sandbox</th>
									<th>Since</th>
									<th>Token expires</th>
									<th style="width:90px;"></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $sandboxes as $token_hash => $info ) : ?>
									<tr>
										<td><strong><?php echo esc_html( ! empty( $info['url'] ) ? $info['url'] : 'unknown' ); ?></strong></td>
										<td><?php echo ! empty( $info['paired_at'] ) ? esc_html( wp_date( 'Y-m-d H:i', (int) $info['paired_at'] ) ) : '—'; ?></td>
										<td><?php echo ! empty( $info['expires_at'] ) ? esc_html( wp_date( 'Y-m-d', (int) $info['expires_at'] ) ) : '—'; ?></td>
										<td><button class="button button-small sbs-revoke-one" data-hash="<?php echo esc_attr( $token_hash ); ?>">Revoke</button></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<?php if ( count( $sandboxes ) > 1 ) : ?>
							<p><button class="button" id="sbs-revoke-all">Revoke all sandboxes</button></p>
						<?php endif; ?>
					<?php else : ?>
						<p>No sandbox is paired with this site.</p>
					<?php endif; ?>
					<p>
						<button class="button button-secondary" id="sbs-generate-key">Generate pairing key</button>
					</p>
					<div id="sbs-key-box" style="display:none;">
						<p><strong>Pairing key (shown once, copy it now):</strong></p>
						<p><code id="sbs-key" style="user-select:all;font-size:14px;padding:6px;display:inline-block;background:#f0f0f1;"></code></p>
						<p class="description">Paste it in the “Connect” form on the sandbox site. The key is single-use; generate one key per sandbox you pair. Only its hash is stored here.</p>
					</div>
				</div>

				<div class="card sbs-card">
					<h2>This site as a sandbox</h2>

					<?php if ( $connection ) : ?>
						<p>
						Connected to source: <strong><?php echo esc_html( $connection['source_url'] ); ?></strong>
						<?php if ( ! empty( $connection['expires_at'] ) ) : ?>
							— token expires <?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $connection['expires_at'] ) ); ?>
							<?php if ( (int) $connection['expires_at'] <= time() + Auth::TOKEN_EXPIRY_WARNING ) : ?>
								<strong style="color:#b32d2e;">(re-pair soon)</strong>
							<?php endif; ?>
						<?php else : ?>
							— <strong style="color:#b32d2e;">token expiry unknown; re-pair to rotate this legacy credential</strong>
						<?php endif; ?>
							<button class="button button-small" id="sbs-disconnect" style="margin-left:8px;">Disconnect</button>
						</p>

						<p>
							<label>
								<input type="checkbox" id="sbs-sandbox-flag" <?php checked( $is_sandbox ); ?>>
								<strong>This site is a sandbox</strong> — its database and files may be overwritten by syncs.
							</label>
						</p>
						<p class="description" id="sbs-flag-warning" style="color:#b32d2e;<?php echo $is_sandbox ? 'display:none;' : ''; ?>">Syncing is blocked until this flag is enabled (direction guardrail).</p>

						<h3>Sync options</h3>
						<p class="description" id="sbs-remembered"<?php echo $sync_options['remembered'] && $sync_options['differences'] ? '' : ' style="display:none;"'; ?>>
							<span id="sbs-remembered-text">
							<?php echo esc_html( Remembered_Options::summary( $sync_options ) ); ?>
							</span>
							<a href="#" id="sbs-reset-options">Use the default options</a>
						</p>
						<?php if ( $sync_options['warnings'] ) : ?>
							<p class="description" id="sbs-remembered-warning"><?php echo esc_html( implode( ' ', $sync_options['warnings'] ) ); ?></p>
						<?php endif; ?>
						<p>
							<label><input type="checkbox" class="sbs-opt" id="sbs-opt-db" <?php checked( $form['db'] ); ?>> Database</label>
							<?php foreach ( Source_Endpoints::SYNCABLE_DIRS as $dir ) : ?>
								&nbsp; <label><input type="checkbox" class="sbs-opt sbs-opt-dir" value="<?php echo esc_attr( $dir ); ?>" <?php checked( in_array( $dir, $form['dirs'], true ) ); ?>> <?php echo esc_html( $dir ); ?>/</label>
							<?php endforeach; ?>
						</p>
						<p>
							<label><input type="checkbox" id="sbs-opt-incremental" <?php checked( $form['incremental'] ); ?>> Skip unchanged tables and files</label><br>
							<span class="description">Changed tables and files are replaced with the live version, posts one at a time; sandbox edits in what is replaced are lost. Untick to replace everything selected.</span>
						</p>
						<p>
							<label><input type="checkbox" id="sbs-opt-background" <?php checked( $form['background'] ); ?>> Run in background (keeps going if you close this tab)</label>
						</p>
						<p>
							<label><input type="checkbox" id="sbs-opt-uploads-audit"> Rescan all selected uploads folders (advanced)</label>
							<span class="description">Tick for one sync after files were added or changed outside WordPress (SFTP, scripts). Those changes are not tracked otherwise.</span>
						</p>
						<p>
							<label><input type="checkbox" id="sbs-opt-uploads-adopt"> Adopt existing uploads in never-synced folders (advanced)</label>
							<span class="description">Tick if uploads are already here from an interrupted first copy: periods never synced are compared file by file instead of copied again in full.</span>
						</p>

						<div class="sbs-accordion">

							<details class="sbs-acc">
								<summary>Plugins to sync <span class="sbs-acc-hint" id="sbs-plugins-hint">all</span></summary>
								<div class="sbs-acc-body">
									<p class="description">Fetched from the live site. Unselected plugins are neither downloaded nor deleted on the sandbox. <?php echo esc_html( is_array( get_option( Sync_Runner::OPT_SYNCED_PLUGINS ) ) ? 'Plugins that only this sandbox has are kept.' : 'No earlier sync is recorded on this sandbox yet: the next sync of all plugins still removes those live does not have, and keeps them from then on. A sync of only some plugins removes none, and keeps the ones only this sandbox has.' ); ?></p>
									<p>
										<button type="button" class="button button-small sbs-check-all" data-target="sbs-plugin">All</button>
										<button type="button" class="button button-small sbs-check-none" data-target="sbs-plugin">None</button>
									</p>
									<div id="sbs-plugins-list" class="sbs-picker">Loading plugin list from live…</div>
								</div>
							</details>

							<details class="sbs-acc">
								<summary>Uploads to sync <span class="sbs-acc-hint" id="sbs-uploads-hint">all</span></summary>
								<div class="sbs-acc-body">
									<p class="description">Leave every period ticked: after the first sync, a period with no changes is skipped, so it costs nothing. Untick one only to keep it off this sandbox, for example to save disk space; its files already here stay.</p>
									<p>
										<button type="button" class="button button-small" id="sbs-uploads-all">All</button>
										<button type="button" class="button button-small" id="sbs-uploads-none">None</button>
									</p>
									<div id="sbs-uploads-list" class="sbs-picker">Loading uploads layout from live…</div>
								</div>
							</details>

							<details class="sbs-acc">
								<summary>wp-config.php constants <span class="sbs-acc-hint" id="sbs-constants-hint">none</span></summary>
								<div class="sbs-acc-body">
									<p class="description">Simple scalar constants from the live site's <code>wp-config.php</code>. All are unselected by default; values are hidden during discovery and fetched only for the exact names selected when the sync runs. Credentials, salts, keys, tokens, passwords, URLs, paths and database settings are never offered.</p>
									<div id="sbs-constants-list" class="sbs-picker">Loading constants from live…</div>
								</div>
							</details>

							<details class="sbs-acc">
								<summary>Excluded tables <span class="sbs-acc-hint" id="sbs-excluded-hint">none</span></summary>
								<div class="sbs-acc-body">
									<p class="description">One table per line, without the prefix (e.g. <code>actionscheduler_logs</code>). Excluded tables keep their current sandbox content. The summary line above names any entry that is not a table here.</p>
									<textarea id="sbs-opt-excluded" rows="3" style="width:100%;"><?php echo esc_textarea( implode( "\n", $form['excluded_tables'] ) ); ?></textarea>
								</div>
							</details>

							<details class="sbs-acc">
								<summary>Schema-only tables <span class="sbs-acc-hint" id="sbs-schema-only-hint"><?php echo esc_html( $form['schema_only_tables'] ? count( $form['schema_only_tables'] ) . ' table(s)' : 'none' ); ?></span></summary>
								<div class="sbs-acc-body">
									<p class="description">One table per line, without the prefix. These tables are recreated atomically from the live schema but contain no live rows. Use this for disposable logs, caches, recovery data and other tables whose production contents should not enter the sandbox.</p>
									<textarea id="sbs-opt-schema-only" rows="3" style="width:100%;"><?php echo esc_textarea( implode( "\n", $form['schema_only_tables'] ) ); ?></textarea>
								</div>
							</details>

							<?php // Open when the last sync erased a connection, so the unticked box is seen. ?>
							<details class="sbs-acc"<?php echo array_diff( Connections::keys(), $form['connections'] ) ? ' open' : ''; ?>>
								<summary>Sandbox connections <span class="sbs-acc-hint" id="sbs-connections-hint"></span></summary>
								<div class="sbs-acc-body">
									<p class="description">A sync never leaves live's connections on this sandbox. Tick a connection to keep the one this sandbox has set up for itself; untick it to erase it. Whatever is ticked, the first sync that meets a connection erases it, and so does a sync that finds it is the same account as live's. To set a connection up afterwards, allow its service here, connect it, and later syncs keep it.</p>
									<div id="sbs-connections-list"></div>
								</div>
							</details>

							<?php // Open when the last sync left out a rule that is on by default, so the unticked box is seen. ?>
							<details class="sbs-acc"<?php echo array_diff( Safety::default_keys(), $form['safety'] ) ? ' open' : ''; ?>>
								<summary>Sandbox safety (keep/omit) <span class="sbs-acc-hint" id="sbs-safety-hint"></span></summary>
								<div class="sbs-acc-body">
									<p class="description">Applied after guarded database activation, before ordinary traffic resumes. These rules neutralize production integrations and secrets; they do <strong>not</strong> rewrite users or editorial content. Each checkbox describes exactly what it changes.</p>
									<?php foreach ( Safety::rules() as $key => $rule ) : ?>
										<label class="sbs-rule">
											<input type="checkbox" class="sbs-safety" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $form['safety'], true ) ); ?>>
											<span>
												<strong><?php echo esc_html( $rule['label'] ); ?></strong><br>
												<span class="description"><?php echo esc_html( $rule['desc'] ); ?></span>
											</span>
										</label>
									<?php endforeach; ?>
								</div>
							</details>

						</div>

						<p>
							<button class="button button-primary" id="sbs-start" <?php disabled( ! $is_sandbox ); ?>>Start sync from live</button>
							<button class="button" id="sbs-cancel" style="display:none;">Cancel sync</button>
						</p>
						<p class="description" id="sbs-disk-hint"><?php echo esc_html( Disk_Space::page_hint() ); ?></p>

						<?php // A reset reads nothing of the form above: its options are fixed on the server. ?>
						<h3>Reset sandbox</h3>
						<p class="description">Syncs the database and every directory from live with fixed options, whatever is ticked above, and lays out plugins and themes like live's, symlinks included; the first press only checks what it would change.</p>
						<p>
							<button class="button" id="sbs-reset" <?php disabled( ! $is_sandbox ); ?>>Reset sandbox from live</button>
						</p>
						<div id="sbs-reset-result" role="status"></div>

						<div id="sbs-job" style="display:none;">
							<h3>Sync job <code id="sbs-job-id"></code></h3>
							<div id="sbs-job-statusline"></div>
							<div style="background:#f0f0f1;border-radius:3px;height:20px;overflow:hidden;margin-bottom:8px;">
								<div id="sbs-progress-bar" style="background:#2271b1;height:100%;width:0;transition:width .3s;"></div>
							</div>
							<pre id="sbs-log" style="background:#1d2327;color:#c3e6cb;padding:12px;max-height:360px;overflow:auto;font-size:12px;line-height:1.6;border-radius:3px;"></pre>
						</div>
					<?php else : ?>
						<p>Connect this site to its live (source) site:</p>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="sbs-source-url">Live site URL</label></th>
								<td><input type="url" id="sbs-source-url" class="regular-text" placeholder="https://live.local"></td>
							</tr>
							<tr>
								<th scope="row"><label for="sbs-pairing-key">Pairing key</label></th>
								<td><input type="text" id="sbs-pairing-key" class="regular-text" placeholder="Key generated on the live site"></td>
							</tr>
						</table>
						<p><button class="button button-primary" id="sbs-connect">Connect</button></p>
					<?php endif; ?>

					<?php if ( ! empty( $history ) ) : ?>
						<details>
							<summary><strong>Sync history (last <?php echo (int) count( $history ); ?>)</strong></summary>
							<table class="widefat striped" style="margin-top:8px;">
								<thead><tr><th>Finished</th><th>Job</th><th>Status</th><th>Source</th><th>Tables</th><th>Dirs</th><th>Duration</th><th>Plugins and connections</th><th>Log</th></tr></thead>
								<tbody>
								<?php foreach ( $history as $report ) : ?>
									<?php
									$report_id  = (string) ( $report['job_id'] ?? '' );
									$has_log    = ! empty( $report['has_log'] ) || ( null !== Job::log_path( $report_id ) && is_file( (string) Job::log_path( $report_id ) ) );
									$duration_s = (int) ( $report['duration_s'] ?? 0 );
									?>
									<tr>
										<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) ( $report['finished_at'] ?? 0 ) ) ); ?></td>
										<td><code><?php echo esc_html( $report_id ); ?></code></td>
						<td title="<?php echo esc_attr( (string) ( $report['error'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $report['status'] ?? 'unknown' ) ); ?><?php echo ! empty( $report['error_info']['category'] ) ? '<br><small>' . esc_html( (string) $report['error_info']['category'] ) . '</small>' : ''; ?></td>
										<td><?php echo esc_html( (string) ( $report['source'] ?? '' ) ); ?></td>
										<td><?php echo (int) ( $report['tables_imported'] ?? 0 ); ?> imported / <?php echo (int) ( $report['tables_skipped'] ?? 0 ); ?> skipped</td>
										<td>
											<?php
											echo esc_html( implode( ', ', (array) ( $report['dirs'] ?? array() ) ) );
											$kept_summary = Sync_Runner::kept_summary( $report );
											echo '' !== $kept_summary ? '<br><small>' . esc_html( $kept_summary ) . '</small>' : '';
											?>
										</td>
										<td title="<?php echo esc_attr( $duration_s . 's' ); ?>"><?php echo esc_html( Job::format_duration( $duration_s ) ); ?></td>
										<td>
											<?php
											$plugins_summary = Sync_Runner::report_plugins_text( $report );
											echo '' !== $plugins_summary ? esc_html( $plugins_summary ) : '<span class="description">—</span>';
											// A reset names under its counts the entries it left alone, and why.
											foreach ( Sync_Runner::reset_report_lines( $report ) as $reset_line ) {
												echo '<br><small>' . esc_html( $reset_line ) . '</small>';
											}
											// Only a finished sync left its outcomes in place: a failed one was rolled back.
											$connections_summary = Job::S_DONE === ( $report['status'] ?? '' ) ? Connections::describe( $report['connections'] ?? null ) : '';
											echo '' !== $connections_summary ? '<br><small>connections: ' . esc_html( $connections_summary ) . '</small>' : '';
											?>
										</td>
										<td>
											<?php if ( $has_log ) : ?>
												<button type="button" class="button button-small sbs-view-log" data-job-id="<?php echo esc_attr( $report_id ); ?>">View</button>
											<?php else : ?>
												<span class="description">—</span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
							<dialog id="sbs-log-dialog" style="width:min(900px,92vw);max-height:80vh;padding:0;border:1px solid #c3c4c7;border-radius:4px;">
								<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px;border-bottom:1px solid #dcdcde;background:#f6f7f7;">
									<strong id="sbs-log-dialog-title">Job log</strong>
									<form method="dialog"><button class="button">Close</button></form>
								</div>
								<pre id="sbs-log-dialog-body" style="margin:0;padding:12px;max-height:calc(80vh - 52px);overflow:auto;background:#1d2327;color:#c3e6cb;font-size:12px;line-height:1.55;white-space:pre-wrap;"></pre>
							</dialog>
						</details>
					<?php endif; ?>
				</div>

			</div>
		</div>

		<style>
			<?php readfile( SANDBOX_SYNC_DIR . '/assets/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile,WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bundled CSS. ?>
		</style>

		<script>
			<?php echo 'window.SandboxSyncAdmin = ' . $admin_config . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_* encoded bootstrap data. ?>
		</script>
		<script>
			<?php readfile( SANDBOX_SYNC_DIR . '/assets/admin.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile,WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bundled JavaScript. ?>
		</script>
		<?php
	}
}
