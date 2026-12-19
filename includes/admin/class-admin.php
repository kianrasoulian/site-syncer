<?php
/**
 * WordPress admin: Site Syncer menu.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Admin;

use SiteSyncer\Destination\Mapper;
use SiteSyncer\Installer;
use SiteSyncer\Logger;
use SiteSyncer\Plugin;
use SiteSyncer\Scheduler;
use SiteSyncer\Settings;
use SiteSyncer\Source\Client;
use SiteSyncer\Source\Dispatcher;
use SiteSyncer\Source\Queue;
use SiteSyncer\Source\Reconciler;
use SiteSyncer\Util\MetaFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
final class Admin {

	const SLUG = 'site-syncer';
	const CAP  = 'manage_options';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_site_syncer_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_site_syncer_action', array( $this, 'action' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Menu.
	 */
	public function menu() {
		add_menu_page( 'Site Syncer', 'Site Syncer', self::CAP, self::SLUG, array( $this, 'page_dashboard' ), 'dashicons-update', 81 );
		add_submenu_page( self::SLUG, 'Dashboard', 'Dashboard', self::CAP, self::SLUG, array( $this, 'page_dashboard' ) );
		add_submenu_page( self::SLUG, 'Settings', 'Settings', self::CAP, self::SLUG . '-settings', array( $this, 'page_settings' ) );
		if ( Settings::is_source() ) {
			$hook = add_submenu_page( self::SLUG, 'Outgoing events', 'Outgoing events', self::CAP, self::SLUG . '-events', array( $this, 'page_queue' ) );
			if ( $hook ) {
				add_action( 'load-' . $hook, array( $this, 'queue_bulk' ) );
			}
		} elseif ( Settings::is_destination() ) {
			add_submenu_page( self::SLUG, 'Incoming events', 'Incoming events', self::CAP, self::SLUG . '-events', array( $this, 'page_received' ) );
		}
		add_submenu_page( self::SLUG, 'Logs', 'Logs', self::CAP, self::SLUG . '-logs', array( $this, 'page_logs' ) );
	}

	/**
	 * CSS.
	 *
	 * @param string $hook Hook.
	 */
	public function assets( $hook ) {
		if ( false !== strpos( (string) $hook, self::SLUG ) ) {
			wp_enqueue_style( 'site-syncer-admin', SITE_SYNCER_URL . 'assets/admin.css', array(), SITE_SYNCER_VERSION );
		}
	}

	/* ------------------------------------------------------------ Helpers */

	/**
	 * Page URL.
	 *
	 * @param string $page Sub slug ('' for dashboard).
	 * @param array  $args Args.
	 * @return string
	 */
	private static function url( $page = '', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG . ( $page ? '-' . $page : '' ) ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Action button form.
	 *
	 * @param string $do      Action.
	 * @param string $label   Label.
	 * @param string $class   Button class.
	 * @param array  $extra   Hidden fields.
	 */
	private static function button( $do, $label, $class = 'secondary', array $extra = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="site-syncer-inline">';
		wp_nonce_field( 'site_syncer_action' );
		echo '<input type="hidden" name="action" value="site_syncer_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		submit_button( $label, $class, 'submit', false );
		echo '</form>';
	}

	/**
	 * Flash notice.
	 *
	 * @param string $msg  Message.
	 * @param string $type success|error|warning|info.
	 */
	private static function flash( $msg, $type = 'success' ) {
		set_transient(
			'site_syncer_notice_' . get_current_user_id(),
			array(
				'msg'  => $msg,
				'type' => $type,
			),
			60
		);
	}

	/**
	 * Print flash notice.
	 */
	private static function notices() {
		$n = get_transient( 'site_syncer_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'site_syncer_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . esc_attr( $n['type'] ) . ' is-dismissible"><p>' . wp_kses_post( $n['msg'] ) . '</p></div>';
		}
		if ( 'none' === Settings::role() ) {
			echo '<div class="notice notice-warning"><p>Choose a role (Source or Destination) in <a href="' . esc_url( self::url( 'settings' ) ) . '">Settings</a>. Nothing is synchronized until then.</p></div>';
		}
	}

	/**
	 * Format a timestamp in site time.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	private static function when( $ts ) {
		if ( ! $ts ) {
			return '—';
		}
		/* translators: %s: human time diff */
		return esc_html( wp_date( 'Y-m-d H:i:s', (int) $ts ) . ' (' . sprintf( '%s ago', human_time_diff( (int) $ts ) ) . ')' );
	}

	/**
	 * Format a UTC MySQL datetime in site time.
	 *
	 * @param string $dt Datetime.
	 * @return string
	 */
	private static function dt( $dt ) {
		return $dt ? esc_html( wp_date( 'Y-m-d H:i:s', strtotime( $dt . ' UTC' ) ) ) : '—';
	}

	/**
	 * Header with page tabs.
	 *
	 * @param string $title Title.
	 */
	private static function header( $title ) {
		echo '<div class="wrap site-syncer-wrap"><h1>Site Syncer <span class="site-syncer-role site-syncer-role-' . esc_attr( Settings::role() ) . '">' . esc_html( ucfirst( Settings::role() ) ) . '</span></h1>';
		echo '<h2 class="screen-reader-text">' . esc_html( $title ) . '</h2>';
		self::notices();
	}

	/* ------------------------------------------------------------ Dashboard */

	/**
	 * Dashboard page.
	 */
	public function page_dashboard() {
		global $wpdb;
		self::header( 'Dashboard' );
		$state = Settings::state();
		$role  = Settings::role();

		echo '<div class="site-syncer-cards">';
		if ( 'source' === $role ) {
			$conn   = $state['connection'] ?? array();
			$counts = Queue::counts();
			self::card( 'Connection', empty( $conn ) ? 'Not tested' : ( $conn['ok'] ? '<span class="site-syncer-ok">Connected</span>' : '<span class="site-syncer-bad">Failed</span>' ), empty( $conn ) ? '' : 'Checked ' . self::when( $conn['checked_at'] ?? 0 ) . ( empty( $conn['ok'] ) && ! empty( $conn['message'] ) ? '<br>' . esc_html( $conn['message'] ) : '' ) );
			self::card( 'Last successful sync', self::when( $state['last_success'] ?? 0 ) );
			self::card( 'Last attempt', self::when( $state['last_attempt'] ?? 0 ), ! empty( $state['last_error'] ) ? '<span class="site-syncer-bad">' . esc_html( $state['last_error'] ) . '</span>' : '' );
			$paused = Dispatcher::paused_until();
			self::card( 'Pending events', (string) ( $counts['pending'] + $counts['processing'] ), $paused ? '<span class="site-syncer-bad">' . esc_html( sprintf( 'Sending paused until %s: the destination refused or dropped requests (firewall?). "Synchronize now" overrides the pause.', wp_date( 'Y-m-d H:i:s', $paused ) ) ) . '</span>' : '' );
			self::card( 'Failed events', $counts['failed'] ? '<span class="site-syncer-bad">' . (int) $counts['failed'] . '</span>' : '0' );
			self::card( 'Synchronized (acknowledged)', (string) $counts['done'], 'Events kept for ' . (int) Settings::get( 'log_retention_days' ) . ' days' );
		} elseif ( 'destination' === $role ) {
			$total = 0;
			$lines = array();
			foreach ( Mapper::counts() as $r ) {
				if ( 'wpml_trid' === $r->entity_type ) {
					continue;
				}
				$total  += (int) $r->n;
				$lines[] = esc_html( sprintf( '%s %s: %d%s', $r->entity_type, $r->subtype, $r->n, $r->stubs ? sprintf( ' (%d placeholders)', $r->stubs ) : '' ) );
			}
			$failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Installer::table( 'received' ) . " WHERE status = 'error' AND updated_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)" ); // phpcs:ignore WordPress.DB
			self::card( 'Receiving', Settings::get( 'receiving' ) ? '<span class="site-syncer-ok">Enabled</span>' : '<span class="site-syncer-bad">Disabled</span>' );
			self::card( 'Last contact from source', self::when( $state['last_contact'] ?? 0 ), ! empty( $state['source_home'] ) ? esc_html( $state['source_home'] ) : '' );
			self::card( 'Last change received', self::when( $state['last_received'] ?? 0 ) );
			self::card( 'Failed events (24 h)', $failed ? '<span class="site-syncer-bad">' . $failed . '</span>' : '0' );
			self::card( 'Synchronized entities', (string) $total, implode( '<br>', $lines ) );
		}
		echo '</div>';

		if ( 'source' === $role ) {
			$data = $state['connection']['data'] ?? array();
			if ( ! empty( $data['missing_post_types'] ) || ! empty( $data['missing_taxonomies'] ) ) {
				echo '<div class="notice notice-error inline"><p><strong>Destination is missing registrations:</strong> ';
				echo esc_html( implode( ', ', array_merge( (array) $data['missing_post_types'], (array) $data['missing_taxonomies'] ) ) );
				echo '. Content of these types will fail with a clear error until they are registered on the destination.</p></div>';
			}
			$rec = Reconciler::state();
			if ( $rec ) {
				$t = $rec['totals'] ?? array();
				echo '<p><strong>Reconciliation:</strong> ' . ( ! empty( $rec['running'] ) ? 'running' : 'last run' ) . ' ' . esc_html( self::when( $rec['started_at'] ?? 0 ) ) . ' — ' . esc_html( sprintf( '%d checked, %d missing, %d outdated, %d placeholders, %d queued', $t['checked'] ?? 0, $t['missing'] ?? 0, $t['outdated'] ?? 0, $t['stub'] ?? 0, $t['enqueued'] ?? 0 ) ) . ( ! empty( $rec['last_error'] ) ? ' — <span class="site-syncer-bad">' . esc_html( $rec['last_error'] ) . '</span>' : '' ) . '</p>';
			}
			echo '<p>';
			self::button( 'test', 'Test connection' );
			self::button( 'run', 'Synchronize now', 'primary' );
			self::button( 'retry', 'Retry failed events' );
			self::button( 'reconcile_report', 'Compare (report only)' );
			self::button( 'reconcile_repair', 'Reconcile & repair' );
			if ( ! empty( $rec['running'] ) ) {
				self::button( 'reconcile_cancel', 'Cancel reconciliation' );
			}
			echo '</p>';
		}
		if ( 'destination' === $role && Settings::get( 'allow_reconcile_request' ) ) {
			echo '<p>';
			self::button( 'request_reconcile', 'Request reconciliation from source' );
			echo ' <span class="description">The source starts a repair run at its next hourly check. No data is sent from this site.</span></p>';
		}

		$integrations = Plugin::instance()->integrations();
		echo '<p class="description">Scheduler: ' . esc_html( Scheduler::uses_action_scheduler() ? 'Action Scheduler' : 'WP-Cron' ) . ' · Integrations: ' . esc_html( $integrations ? implode( ', ', array_map( function ( $i ) {
			return $i->name();
		}, $integrations ) ) : 'none' ) . ' · Site ID: <code>' . esc_html( Settings::site_uuid() ) . '</code></p>';

		echo '<h2>Recent activity</h2>';
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Installer::table( 'log' ) . ' ORDER BY id DESC LIMIT 15', ARRAY_A ); // phpcs:ignore WordPress.DB
		echo '<table class="widefat striped"><thead><tr><th>Time</th><th>Level</th><th>Operation</th><th>Entity</th><th>Result</th><th>Message</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">No activity yet.</td></tr>';
		}
		foreach ( (array) $rows as $r ) {
			echo '<tr><td>' . self::dt( $r['created_at'] ) . '</td><td><span class="site-syncer-level site-syncer-level-' . esc_attr( $r['level'] ) . '">' . esc_html( $r['level'] ) . '</span></td><td>' . esc_html( $r['operation'] ) . '</td><td>' . esc_html( $r['entity_type'] . ( $r['entity_id'] ? ' #' . $r['entity_id'] : '' ) ) . '</td><td>' . esc_html( $r['result'] ) . '</td><td>' . esc_html( $r['message'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table><p><a href="' . esc_url( self::url( 'logs' ) ) . '">All logs →</a></p></div>';
	}

	/**
	 * Card.
	 *
	 * @param string $title Title.
	 * @param string $value Value (HTML allowed, already escaped).
	 * @param string $sub   Subtitle (HTML, escaped).
	 */
	private static function card( $title, $value, $sub = '' ) {
		echo '<div class="site-syncer-card"><div class="site-syncer-card-title">' . esc_html( $title ) . '</div><div class="site-syncer-card-value">' . wp_kses_post( $value ) . '</div>' . ( $sub ? '<div class="site-syncer-card-sub">' . wp_kses_post( $sub ) . '</div>' : '' ) . '</div>';
	}

	/* ------------------------------------------------------------- Settings */

	/**
	 * Settings page.
	 */
	public function page_settings() {
		self::header( 'Settings' );
		$s    = Settings::all();
		$role = Settings::role();

		$shown = get_transient( 'site_syncer_new_secret_' . get_current_user_id() );
		if ( $shown ) {
			delete_transient( 'site_syncer_new_secret_' . get_current_user_id() );
			echo '<div class="notice notice-warning"><p><strong>New shared secret — copy it now, it will not be shown again:</strong></p><p><code class="site-syncer-secret">' . esc_html( $shown ) . '</code></p><p>Enter it in the Source settings (or define <code>SITE_SYNCER_SHARED_SECRET</code> in both wp-config.php files). Fingerprint: <code>' . esc_html( Settings::secret_fingerprint() ) . '</code></p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'site_syncer_save_settings' );
		echo '<input type="hidden" name="action" value="site_syncer_save_settings">';
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th>Role</th><td>';
		if ( Settings::role_locked() ) {
			echo '<strong>' . esc_html( $role ) . '</strong> <span class="description">(defined by SITE_SYNCER_ROLE in wp-config.php)</span>';
		} else {
			echo '<select name="site_syncer[role]">';
			foreach ( array(
				'none'        => 'Not configured',
				'source'      => 'Source (sends changes)',
				'destination' => 'Destination (receives changes)',
			) as $v => $l ) {
				echo '<option value="' . esc_attr( $v ) . '"' . selected( $s['role'], $v, false ) . '>' . esc_html( $l ) . '</option>';
			}
			echo '</select><p class="description">Synchronization is strictly one-way: Source → Destination. Save to show the role-specific options.</p>';
		}
		echo '</td></tr>';

		$fp = Settings::secret_fingerprint();
		if ( 'source' === $role ) {
			self::row_text( 'Destination URL', 'destination_url', $s['destination_url'], 'url', defined( 'SITE_SYNCER_DESTINATION_URL' ) ? 'Defined by SITE_SYNCER_DESTINATION_URL.' : 'Home URL of the mirror, e.g. https://backup.example.com' );
			echo '<tr><th>Shared secret</th><td>';
			if ( Settings::secret_locked() ) {
				echo 'Defined in wp-config.php. ';
			} else {
				echo '<input type="password" name="site_syncer[secret]" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( $fp ? 'Configured — leave empty to keep' : 'Paste the secret generated on the destination' ) . '">';
			}
			echo $fp ? ' <span class="description">Fingerprint: <code>' . esc_html( $fp ) . '</code> (must match the destination)</span>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</td></tr>';
			if ( 'local' === wp_get_environment_type() ) {
				self::row_check( 'Local TLS', 'insecure_ssl', $s['insecure_ssl'], 'Do not verify the destination certificate (local development only; ignored outside WP_ENVIRONMENT_TYPE=local).' );
			}
			self::row_number( 'Retry check interval (minutes)', 'interval_minutes', $s['interval_minutes'], 1, 1440, 'Changes are sent immediately in the background; this interval only drives retries.' );
			self::row_number( 'Events per request', 'batch_size', $s['batch_size'], 1, 25 );
			self::row_number( 'Request timeout (s)', 'timeout', $s['timeout'], 5, 120 );
			self::row_number( 'First retry delay (s)', 'retry_base', $s['retry_base'], 5, 3600, 'Doubles after every failure.' );
			self::row_number( 'Maximum retry delay (s)', 'retry_max', $s['retry_max'], 60, 86400 );
			self::row_number( 'Attempts before "failed"', 'max_attempts', $s['max_attempts'], 1, 100, 'Automatic attempts per event. After that the event is marked "failed" and is only sent again when you retry it on the Outgoing events page.' );
			self::row_number( 'Media chunk size (KB)', 'chunk_kb', $s['chunk_kb'], 256, 8192, 'Automatically reduced to the destination limit.' );

			echo '<tr><th>Content types</th><td>';
			$selected = (array) $s['post_types'];
			foreach ( Settings::candidate_post_types() as $type ) {
				$obj = get_post_type_object( $type );
				echo '<label class="site-syncer-check"><input type="checkbox" name="site_syncer[post_types][]" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, $selected, true ), true, false ) . '> ' . esc_html( ( $obj ? $obj->labels->name : $type ) . ' (' . $type . ')' ) . '</label>';
			}
			echo '<p class="description">None selected = all listed types (new custom post types are included automatically). Taxonomies of the selected types are synchronized.</p></td></tr>';
			self::row_check( 'Comments', 'sync_comments', $s['sync_comments'], 'Synchronize comments (including status changes and replies).' );
			self::row_check( 'Media', 'sync_media', $s['sync_media'], 'Synchronize attachments and push their files.' );
			self::row_check( 'Site structure', 'sync_structure', $s['sync_structure'], 'Menus, menu locations, front page / posts page, sticky posts' . ( isset( Plugin::instance()->integrations()['elementor'] ) ? ', Elementor kit' : '' ) . '.' );
			self::row_check( 'Daily reconciliation', 'reconcile_daily', $s['reconcile_daily'], 'Compare everything once a day and repair differences.' );
			self::row_number( 'Reconciliation hour', 'reconcile_hour', $s['reconcile_hour'], 0, 23 );
			echo '<tr><th>Extra excluded meta keys</th><td><textarea name="site_syncer[excluded_meta]" rows="4" class="large-text code">' . esc_textarea( $s['excluded_meta'] ) . '</textarea><p class="description">One pattern per line, * as wildcard. Always excluded: ' . esc_html( implode( ', ', array_slice( MetaFilter::default_patterns( 'post' ), 0, 14 ) ) ) . ' …</p></td></tr>';
		}

		if ( 'destination' === $role ) {
			self::row_check( 'Receiving', 'receiving', $s['receiving'], 'Accept changes from the source.' );
			echo '<tr><th>Shared secret</th><td>' . ( $fp ? 'Configured. Fingerprint: <code>' . esc_html( $fp ) . '</code>' : '<span class="site-syncer-bad">Not configured.</span>' ) . ( Settings::secret_locked() ? ' (wp-config.php)' : '' ) . '<p class="description">Use the button below the form to generate a new secret.</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<tr><th>Import user</th><td>';
			wp_dropdown_users(
				array(
					'name'              => 'site_syncer[import_user]',
					'selected'          => (int) $s['import_user'],
					'role__in'          => array( 'administrator' ),
					'show_option_none'  => 'First administrator',
					'option_none_value' => 0,
				)
			);
			echo '<p class="description">Applies incoming changes and owns posts whose author does not exist here.</p></td></tr>';
			self::row_check( 'Adopt existing content', 'adopt_existing', $s['adopt_existing'], 'When this site was created as a copy of the source: link existing posts with the same ID and GUID instead of creating duplicates.' );
			self::row_check( 'Reconciliation requests', 'allow_reconcile_request', $s['allow_reconcile_request'], 'Allow administrators here to ask the source for a reconciliation.' );
		}

		self::row_number( 'Keep logs (days)', 'log_retention_days', $s['log_retention_days'], 1, 365 );
		self::row_check( 'Uninstall', 'delete_on_uninstall', $s['delete_on_uninstall'], 'Delete the plugin tables and settings when the plugin is deleted (content and media are never deleted).' );
		echo '</table>';
		submit_button( 'Save settings' );
		echo '</form>';

		if ( 'destination' === $role && ! Settings::secret_locked() ) {
			echo '<h2>Shared secret</h2><p>Generating a new secret immediately invalidates the old one and un-pairs the current source.</p>';
			self::button( 'generate_secret', $fp ? 'Generate new secret' : 'Generate secret', $fp ? 'secondary' : 'primary' );
		}
		if ( 'source' === $role ) {
			echo '<h2>Connection</h2>';
			self::button( 'test', 'Test connection' );
		}
		echo '</div>';
	}

	/**
	 * Text row.
	 *
	 * @param string $label Label.
	 * @param string $key   Key.
	 * @param string $value Value.
	 * @param string $type  Input type.
	 * @param string $desc  Description.
	 */
	private static function row_text( $label, $key, $value, $type = 'text', $desc = '' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="' . esc_attr( $type ) . '" class="regular-text" name="site_syncer[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	/**
	 * Number row.
	 *
	 * @param string $label Label.
	 * @param string $key   Key.
	 * @param int    $value Value.
	 * @param int    $min   Min.
	 * @param int    $max   Max.
	 * @param string $desc  Description.
	 */
	private static function row_number( $label, $key, $value, $min, $max, $desc = '' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="number" class="small-text" min="' . (int) $min . '" max="' . (int) $max . '" name="site_syncer[' . esc_attr( $key ) . ']" value="' . (int) $value . '">' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $label Label.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param string $desc  Description.
	 */
	private static function row_check( $label, $key, $value, $desc ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="hidden" name="site_syncer[' . esc_attr( $key ) . ']" value="0"><label><input type="checkbox" name="site_syncer[' . esc_attr( $key ) . ']" value="1"' . checked( (bool) $value, true, false ) . '> ' . esc_html( $desc ) . '</label></td></tr>';
	}

	/**
	 * Save settings.
	 */
	public function save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'site_syncer_save_settings' );
		$in  = isset( $_POST['site_syncer'] ) && is_array( $_POST['site_syncer'] ) ? wp_unslash( $_POST['site_syncer'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$new = array();

		$ints = array(
			'interval_minutes'   => array( 1, 1440 ),
			'batch_size'         => array( 1, 25 ),
			'timeout'            => array( 5, 120 ),
			'retry_base'         => array( 5, 3600 ),
			'retry_max'          => array( 60, 86400 ),
			'max_attempts'       => array( 1, 100 ),
			'chunk_kb'           => array( 256, 8192 ),
			'reconcile_hour'     => array( 0, 23 ),
			'log_retention_days' => array( 1, 365 ),
			'import_user'        => array( 0, PHP_INT_MAX ),
		);
		foreach ( $ints as $k => $range ) {
			if ( isset( $in[ $k ] ) ) {
				$new[ $k ] = max( $range[0], min( $range[1], (int) $in[ $k ] ) );
			}
		}
		foreach ( array( 'sync_comments', 'sync_media', 'sync_structure', 'reconcile_daily', 'insecure_ssl', 'receiving', 'adopt_existing', 'allow_reconcile_request', 'delete_on_uninstall' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$new[ $k ] = (int) (bool) $in[ $k ];
			}
		}
		if ( isset( $in['role'] ) && ! Settings::role_locked() && in_array( $in['role'], array( 'none', 'source', 'destination' ), true ) ) {
			$new['role'] = $in['role'];
		}
		if ( isset( $in['destination_url'] ) ) {
			$new['destination_url'] = esc_url_raw( untrailingslashit( trim( (string) $in['destination_url'] ) ), array( 'https', 'http' ) );
		}
		if ( isset( $in['excluded_meta'] ) ) {
			$new['excluded_meta'] = sanitize_textarea_field( (string) $in['excluded_meta'] );
		}
		if ( Settings::is_source() ) {
			$new['post_types'] = isset( $in['post_types'] ) ? array_values( array_map( 'sanitize_key', (array) $in['post_types'] ) ) : array();
		}
		if ( ! empty( $in['secret'] ) && ! Settings::secret_locked() ) {
			$secret = trim( (string) $in['secret'] );
			if ( preg_match( '/^[A-Za-z0-9]{32,128}$/', $secret ) ) {
				Settings::set_secret( $secret );
			} else {
				self::flash( 'The secret was not saved: it must be 32–128 letters/digits.', 'error' );
			}
		}

		Settings::update( $new );
		MetaFilter::reset();
		delete_option( 'site_syncer_schedule_sig' );
		Logger::info( 'settings', 'Settings updated by user #' . get_current_user_id() . '.' );
		if ( ! get_transient( 'site_syncer_notice_' . get_current_user_id() ) ) {
			self::flash( 'Settings saved.' );
		}
		wp_safe_redirect( self::url( 'settings' ) );
		exit;
	}

	/**
	 * Handle action buttons.
	 */
	public function action() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'site_syncer_action' );
		$do   = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$back = wp_get_referer() ? wp_get_referer() : self::url();

		switch ( $do ) {
			case 'test':
				$res = Client::status();
				if ( $res['ok'] ) {
					$d    = (array) $res['data'];
					$miss = array_merge( (array) ( $d['missing_post_types'] ?? array() ), (array) ( $d['missing_taxonomies'] ?? array() ) );
					self::flash( 'Connected to ' . esc_html( $d['home'] ?? '' ) . ' (plugin ' . esc_html( $d['version'] ?? '?' ) . ', receiving: ' . ( ! empty( $d['receiving'] ) ? 'yes' : 'no' ) . ').' . ( $miss ? ' Missing on destination: ' . esc_html( implode( ', ', $miss ) ) . '.' : '' ), $miss ? 'warning' : 'success' );
				} else {
					self::flash( 'Connection failed: ' . esc_html( ( $res['error']['message'] ?? '' ) . ' [' . ( $res['error']['code'] ?? '' ) . ', HTTP ' . $res['status'] . ']' ), 'error' );
				}
				break;
			case 'run':
				Queue::expedite();
				$s = Dispatcher::run( 20, true );
				self::flash( $s['locked'] ? 'A synchronization run is already in progress.' : esc_html( sprintf( 'Sent %d, acknowledged %d, retrying %d, waiting %d, failed %d.', $s['sent'], $s['acked'], $s['retry'], $s['deferred'], $s['failed'] ) ), $s['failed'] ? 'warning' : 'success' );
				break;
			case 'retry':
				self::flash( Queue::retry_failed() . ' failed event(s) re-queued.' );
				break;
			case 'retry_one':
				self::retry_now( array( isset( $_REQUEST['id'] ) ? (int) $_REQUEST['id'] : 0 ) );
				break;
			case 'reconcile_report':
			case 'reconcile_repair':
				$ok = Reconciler::start( 'reconcile_repair' === $do, 'manual' );
				self::flash( $ok ? 'Reconciliation started in the background.' : 'A reconciliation is already running.', $ok ? 'success' : 'warning' );
				break;
			case 'reconcile_cancel':
				Reconciler::cancel();
				self::flash( 'Reconciliation cancelled.' );
				break;
			case 'generate_secret':
				if ( Settings::is_destination() && ! Settings::secret_locked() ) {
					$secret = Settings::generate_secret();
					Settings::set_secret( $secret );
					Settings::set_state( array( 'source_site' => '' ) );
					set_transient( 'site_syncer_new_secret_' . get_current_user_id(), $secret, 120 );
					Logger::info( 'settings', 'Shared secret regenerated by user #' . get_current_user_id() . '.' );
				}
				$back = self::url( 'settings' );
				break;
			case 'request_reconcile':
				Settings::set_state( array( 'reconcile_requested' => 1 ) );
				Logger::info( 'reconcile', 'Reconciliation requested by user #' . get_current_user_id() . '.' );
				self::flash( 'Request recorded. The source starts the reconciliation at its next hourly check.' );
				break;
		}
		wp_safe_redirect( $back );
		exit;
	}

	/* --------------------------------------------------------------- Tables */

	/**
	 * Outgoing queue (Source).
	 */
	public function page_queue() {
		self::header( 'Outgoing events' );
		echo '<p>';
		self::button( 'run', 'Synchronize now', 'primary' );
		self::button( 'retry', 'Retry all failed' );
		echo '</p>';
		$table = new ListTable(
			array(
				'table'     => Installer::table( 'queue' ),
				'columns'   => array(
					'id'              => 'ID',
					'updated_at'      => 'Updated',
					'event_type'      => 'Operation',
					'entity_type'     => 'Entity',
					'entity_id'       => 'Source ID',
					'status'          => 'Status',
					'attempts'        => 'Retries',
					'next_attempt_at' => 'Next attempt',
					'last_error'      => 'Last error',
				),
				'filters'   => array(
					'status'      => array( 'pending', 'processing', 'done', 'failed' ),
					'entity_type' => array( 'post', 'term', 'comment', 'setting' ),
				),
				'search'       => array( 'entity_key', 'last_error' ),
				'id_search'    => array( 'entity_id' ),
				'empty'        => 'The queue is empty.',
				'bulk_actions' => array( 'retry_selected' => 'Retry selected' ),
				'selectable'   => function ( $item ) {
					return in_array( $item['status'], array( 'failed', 'pending' ), true );
				},
				'render'    => function ( $item, $col ) {
					switch ( $col ) {
						case 'updated_at':
						case 'next_attempt_at':
							return self::dt( $item[ $col ] );
						case 'entity_type':
							$label = $item['entity_type'] . ( $item['entity_key'] ? ' (' . $item['entity_key'] . ')' : '' );
							if ( 'post' === $item['entity_type'] && get_post( (int) $item['entity_id'] ) ) {
								return '<a href="' . esc_url( get_edit_post_link( (int) $item['entity_id'] ) ) . '">' . esc_html( $label ) . '</a>';
							}
							return esc_html( $label );
						case 'status':
							$out = '<span class="site-syncer-status site-syncer-status-' . esc_attr( $item['status'] ) . '">' . esc_html( $item['status'] ) . '</span>';
							if ( 'failed' === $item['status'] || 'pending' === $item['status'] ) {
								// A link, not a button: this cell is inside the table's form.
								$url  = wp_nonce_url( add_query_arg( array( 'action' => 'site_syncer_action', 'do' => 'retry_one', 'id' => (int) $item['id'] ), admin_url( 'admin-post.php' ) ), 'site_syncer_action' );
								$out .= '<br><a class="button button-small" href="' . esc_url( $url ) . '">' . ( 'failed' === $item['status'] ? 'Retry' : 'Retry now' ) . '</a>';
							}
							if ( 'failed' === $item['status'] ) {
								$out .= '<br><span class="description">Automatic retries stopped. Waiting for a manual retry.</span>';
							}
							return $out;
						case 'last_error':
							return '<span class="site-syncer-msg">' . esc_html( (string) $item['last_error'] ) . '</span>';
					}
					return null;
				},
			)
		);
		self::table_form( $table, 'events' );
		echo '</div>';
	}

	/**
	 * Handle "Retry selected" on the Outgoing events page.
	 */
	public function queue_bulk() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '-1'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '-1' === $action || '' === $action ) {
			$action = isset( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '-1'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( 'retry_selected' !== $action ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'bulk-site-syncer-rows' );
		$ids = isset( $_REQUEST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['ids'] ) ) : array();
		self::retry_now( $ids );
		wp_safe_redirect( remove_query_arg( array( 'action', 'action2', 'ids', '_wpnonce', '_wp_http_referer' ), wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		exit;
	}

	/**
	 * Re-queue chosen events and send them right away (ignores a pause).
	 *
	 * @param int[] $ids Queue row IDs.
	 */
	private static function retry_now( array $ids ) {
		$n = Queue::retry_selected( $ids );
		if ( ! $n ) {
			self::flash( 'No event selected (only failed or pending events can be retried).', 'warning' );
			return;
		}
		$s = Dispatcher::run( 20, true );
		$c = Queue::counts();
		self::flash(
			esc_html(
				sprintf(
					'%d event(s) retried. Sent %d, acknowledged %d, waiting %d, retrying %d, failed %d. Queue: %d pending, %d failed.',
					$n,
					$s['sent'],
					$s['acked'],
					$s['deferred'],
					$s['retry'],
					$s['failed'],
					$c['pending'] + $c['processing'],
					$c['failed']
				)
			),
			$s['failed'] || $s['retry'] ? 'warning' : 'success'
		);
	}

	/**
	 * Incoming events (Destination).
	 */
	public function page_received() {
		self::header( 'Incoming events' );
		$table = new ListTable(
			array(
				'table'     => Installer::table( 'received' ),
				'columns'   => array(
					'id'          => 'ID',
					'updated_at'  => 'Processed',
					'event_type'  => 'Operation',
					'entity_type' => 'Entity',
					'source_id'   => 'Source ID',
					'local_id'    => 'Local ID',
					'status'      => 'Result',
					'deliveries'  => 'Deliveries',
					'result'      => 'Details',
				),
				'filters'   => array(
					'status'      => array( 'applied', 'noop', 'skipped_stale', 'missing_dependencies', 'missing_files', 'error' ),
					'entity_type' => array( 'post', 'term', 'comment', 'setting' ),
				),
				'search'    => array( 'entity_key', 'result' ),
				'id_search' => array( 'source_id', 'local_id' ),
				'empty'     => 'Nothing received yet.',
				'render'    => function ( $item, $col ) {
					switch ( $col ) {
						case 'updated_at':
							return self::dt( $item['updated_at'] );
						case 'entity_type':
							return esc_html( $item['entity_type'] . ( $item['entity_key'] ? ' (' . $item['entity_key'] . ')' : '' ) );
						case 'local_id':
							if ( 'post' === $item['entity_type'] && (int) $item['local_id'] && get_post( (int) $item['local_id'] ) ) {
								return '<a href="' . esc_url( get_edit_post_link( (int) $item['local_id'] ) ) . '">#' . (int) $item['local_id'] . '</a>';
							}
							return $item['local_id'] ? '#' . (int) $item['local_id'] : '—';
						case 'status':
							return '<span class="site-syncer-status site-syncer-status-' . esc_attr( $item['status'] ) . '">' . esc_html( $item['status'] ) . '</span>';
						case 'result':
							$r   = json_decode( (string) $item['result'], true );
							$msg = is_array( $r ) ? trim( ( $r['message'] ?? '' ) . ' ' . implode( ' | ', (array) ( $r['warnings'] ?? array() ) ) ) : '';
							return '<span class="site-syncer-msg">' . esc_html( Logger::scrub( $msg ) ) . '</span>';
					}
					return null;
				},
			)
		);
		self::table_form( $table, 'events' );
		echo '</div>';
	}

	/**
	 * Logs page.
	 */
	public function page_logs() {
		self::header( 'Logs' );
		$table = new ListTable(
			array(
				'table'     => Installer::table( 'log' ),
				'columns'   => array(
					'created_at'  => 'Date / time',
					'level'       => 'Level',
					'entity_type' => 'Entity type',
					'entity_id'   => 'Entity ID',
					'local_id'    => 'Destination ID',
					'operation'   => 'Operation',
					'result'      => 'Result',
					'attempts'    => 'Retries',
					'message'     => 'Details',
				),
				'filters'   => array(
					'level'       => array( 'info', 'warning', 'error' ),
					'entity_type' => array( 'post', 'attachment', 'term', 'comment', 'setting' ),
					'operation'   => array( 'upsert', 'delete', 'send', 'media', 'auth', 'build', 'apply', 'duplicate', 'reconcile', 'settings' ),
				),
				'search'    => array( 'message', 'result' ),
				'id_search' => array( 'entity_id', 'local_id' ),
				'empty'     => 'No log entries.',
				'render'    => function ( $item, $col ) {
					switch ( $col ) {
						case 'created_at':
							return self::dt( $item['created_at'] );
						case 'level':
							return '<span class="site-syncer-level site-syncer-level-' . esc_attr( $item['level'] ) . '">' . esc_html( $item['level'] ) . '</span>';
						case 'entity_id':
						case 'local_id':
							return $item[ $col ] ? '#' . (int) $item[ $col ] : '—';
						case 'message':
							return '<span class="site-syncer-msg">' . esc_html( (string) $item['message'] ) . '</span>';
					}
					return null;
				},
			)
		);
		self::table_form( $table, 'logs' );
		echo '</div>';
	}

	/**
	 * Render a list table in a GET form.
	 *
	 * @param ListTable $table Table.
	 * @param string    $page  Sub page.
	 */
	private static function table_form( ListTable $table, $page ) {
		$table->prepare_items();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG . '-' . $page ) . '">';
		$table->search_box( 'Search', 'site-syncer-search' );
		$table->display();
		echo '</form>';
	}
}
