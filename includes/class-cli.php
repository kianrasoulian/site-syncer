<?php
/**
 * WP-CLI commands: wp site-syncer …
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

use SiteSyncer\Destination\Mapper;
use SiteSyncer\Source\Client;
use SiteSyncer\Source\Dispatcher;
use SiteSyncer\Source\Queue;
use SiteSyncer\Source\Reconciler;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Site Syncer.
 */
final class Cli {

	/**
	 * Show status.
	 *
	 * @subcommand status
	 */
	public function status() {
		$state = Settings::state();
		\WP_CLI::line( 'Role:               ' . Settings::role() );
		\WP_CLI::line( 'Site UUID:          ' . Settings::site_uuid() );
		\WP_CLI::line( 'Secret fingerprint: ' . ( Settings::secret_fingerprint() ? Settings::secret_fingerprint() : '(none)' ) );
		\WP_CLI::line( 'Scheduler:          ' . ( Scheduler::uses_action_scheduler() ? 'Action Scheduler' : 'WP-Cron' ) );
		\WP_CLI::line( 'Integrations:       ' . implode( ', ', array_keys( Plugin::instance()->integrations() ) ) );
		if ( Settings::is_source() ) {
			\WP_CLI::line( 'Destination:        ' . Settings::destination_url() );
			\WP_CLI::line( 'Queue:              ' . wp_json_encode( Queue::counts() ) );
			\WP_CLI::line( 'Last success:       ' . self::ts( $state['last_success'] ?? 0 ) );
			\WP_CLI::line( 'Last attempt:       ' . self::ts( $state['last_attempt'] ?? 0 ) );
			\WP_CLI::line( 'Last error:         ' . ( $state['last_error'] ?? '' ) );
			\WP_CLI::line( 'Paused until:       ' . ( Dispatcher::paused_until() ? self::ts( Dispatcher::paused_until() ) : 'not paused' ) );
			\WP_CLI::line( 'Reconcile:          ' . wp_json_encode( Reconciler::state()['totals'] ?? array() ) );
		}
		if ( Settings::is_destination() ) {
			\WP_CLI::line( 'Receiving:          ' . ( Settings::get( 'receiving' ) ? 'yes' : 'no' ) );
			\WP_CLI::line( 'Paired source:      ' . ( $state['source_site'] ?? '(none)' ) );
			\WP_CLI::line( 'Last contact:       ' . self::ts( $state['last_contact'] ?? 0 ) );
			foreach ( Mapper::counts() as $r ) {
				\WP_CLI::line( sprintf( 'Mapped %-8s %-20s %d (%d placeholders)', $r->entity_type, $r->subtype, $r->n, $r->stubs ) );
			}
		}
	}

	/**
	 * Format timestamp.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	private static function ts( $ts ) {
		return $ts ? gmdate( 'Y-m-d H:i:s', (int) $ts ) . ' UTC' : 'never';
	}

	/**
	 * Set the role.
	 *
	 * ## OPTIONS
	 *
	 * <role>
	 * : source, destination or none.
	 *
	 * @subcommand role
	 * @param array $args Args.
	 */
	public function role( $args ) {
		if ( ! in_array( $args[0], array( 'source', 'destination', 'none' ), true ) ) {
			\WP_CLI::error( 'Role must be source, destination or none.' );
		}
		Settings::update( array( 'role' => $args[0] ) );
		delete_option( 'site_syncer_schedule_sig' );
		\WP_CLI::success( 'Role set to ' . $args[0] . '.' );
	}

	/**
	 * Generate or set the shared secret.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : generate (prints the new secret once) or set (reads the secret from STDIN).
	 *
	 * @subcommand secret
	 * @param array $args Args.
	 */
	public function secret( $args ) {
		if ( Settings::secret_locked() ) {
			\WP_CLI::error( 'The secret is defined by SITE_SYNCER_SHARED_SECRET in wp-config.php.' );
		}
		if ( 'generate' === $args[0] ) {
			$secret = Settings::generate_secret();
			Settings::set_secret( $secret );
			Settings::set_state( array( 'source_site' => '' ) );
			\WP_CLI::line( $secret );
			\WP_CLI::success( 'Secret generated. Fingerprint: ' . Settings::secret_fingerprint() );
			return;
		}
		if ( 'set' === $args[0] ) {
			$secret = trim( (string) stream_get_contents( STDIN ) );
			if ( ! preg_match( '/^[A-Za-z0-9]{32,128}$/', $secret ) ) {
				\WP_CLI::error( 'Secret must be 32–128 alphanumeric characters.' );
			}
			Settings::set_secret( $secret );
			\WP_CLI::success( 'Secret stored. Fingerprint: ' . Settings::secret_fingerprint() );
			return;
		}
		\WP_CLI::error( 'Use generate or set.' );
	}

	/**
	 * Set a configuration value.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Setting key.
	 *
	 * <value>
	 * : Value (JSON accepted for arrays).
	 *
	 * @subcommand config
	 * @param array $args Args.
	 */
	public function config( $args ) {
		list( $key, $value ) = $args;
		if ( ! array_key_exists( $key, Settings::defaults() ) || 'role' === $key ) {
			\WP_CLI::error( 'Unknown key.' );
		}
		$decoded = json_decode( $value, true );
		$value   = null === $decoded ? $value : $decoded;
		if ( 'destination_url' === $key ) {
			$value = esc_url_raw( untrailingslashit( (string) $value ) );
		}
		Settings::update( array( $key => $value ) );
		delete_option( 'site_syncer_schedule_sig' );
		\WP_CLI::success( $key . ' updated.' );
	}

	/**
	 * Test the connection to the Destination.
	 *
	 * @subcommand test
	 */
	public function test() {
		$res = Client::status();
		if ( ! $res['ok'] ) {
			\WP_CLI::error( sprintf( '%s (HTTP %d): %s', $res['error']['code'] ?? 'error', $res['status'], $res['error']['message'] ?? '' ) );
		}
		\WP_CLI::line( wp_json_encode( $res['data'], JSON_PRETTY_PRINT ) );
		\WP_CLI::success( 'Connected.' );
	}

	/**
	 * Process due events now.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Time budget. Default 25.
	 *
	 * [--all]
	 * : Also send events waiting for a retry.
	 *
	 * @subcommand dispatch
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function dispatch( $args, $assoc ) {
		if ( ! empty( $assoc['all'] ) ) {
			Queue::expedite();
		}
		$summary = Dispatcher::run( (int) ( $assoc['budget'] ?? 25 ), ! empty( $assoc['all'] ) );
		\WP_CLI::line( wp_json_encode( $summary ) );
		\WP_CLI::line( 'Queue: ' . wp_json_encode( Queue::counts() ) );
	}

	/**
	 * List queue rows.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter.
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * @subcommand queue
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function queue( $args, $assoc ) {
		global $wpdb;
		$table = Installer::table( 'queue' );
		$where = isset( $assoc['status'] ) ? $wpdb->prepare( 'WHERE status = %s', $assoc['status'] ) : '';
		$rows  = $wpdb->get_results( "SELECT id, event_type, entity_type, entity_id, entity_key, status, attempts, dep_waits, next_attempt_at, LEFT(last_error, 120) last_error FROM {$table} {$where} ORDER BY id DESC LIMIT " . (int) ( $assoc['limit'] ?? 20 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'event_type', 'entity_type', 'entity_id', 'entity_key', 'status', 'attempts', 'dep_waits', 'next_attempt_at', 'last_error' ) );
	}

	/**
	 * Retry failed events.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : One row only.
	 *
	 * @subcommand retry
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function retry( $args, $assoc ) {
		\WP_CLI::success( Queue::retry_failed( (int) ( $assoc['id'] ?? 0 ) ) . ' event(s) re-queued.' );
	}

	/**
	 * Enqueue an entity manually.
	 *
	 * ## OPTIONS
	 *
	 * <entity>
	 * : post, term, comment or setting.
	 *
	 * <id>
	 * : Source ID (0 for settings).
	 *
	 * [--key=<key>]
	 * : Post type, taxonomy or setting name.
	 *
	 * @subcommand enqueue
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function enqueue( $args, $assoc ) {
		$key = (string) ( $assoc['key'] ?? '' );
		if ( 'post' === $args[0] && '' === $key ) {
			$key = (string) get_post_type( (int) $args[1] );
		}
		if ( 'term' === $args[0] && '' === $key ) {
			$t   = get_term( (int) $args[1] );
			$key = $t && ! is_wp_error( $t ) ? $t->taxonomy : '';
		}
		$id = Queue::enqueue( 'upsert', $args[0], (int) $args[1], $key );
		\WP_CLI::success( 'Queued as row ' . $id . '.' );
	}

	/**
	 * Run reconciliation.
	 *
	 * ## OPTIONS
	 *
	 * [--repair]
	 * : Queue missing/outdated entities.
	 *
	 * [--sync]
	 * : Run all steps in this process.
	 *
	 * @subcommand reconcile
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function reconcile( $args, $assoc ) {
		if ( ! Reconciler::start( ! empty( $assoc['repair'] ), 'wp-cli' ) ) {
			\WP_CLI::error( 'A reconciliation is already running, or this site is not the source.' );
		}
		if ( ! empty( $assoc['sync'] ) ) {
			do {
				$s = Reconciler::step( 60 );
			} while ( ! empty( $s['running'] ) );
			\WP_CLI::line( wp_json_encode( $s['totals'] ) );
			if ( ! empty( $s['last_error'] ) ) {
				\WP_CLI::error( $s['last_error'] );
			}
		}
		\WP_CLI::success( 'Reconciliation ' . ( empty( $assoc['sync'] ) ? 'started in the background.' : 'finished.' ) );
	}

	/**
	 * Show recent log entries.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * [--level=<level>]
	 * : info, warning, error.
	 *
	 * @subcommand log
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 */
	public function log( $args, $assoc ) {
		global $wpdb;
		$table = Installer::table( 'log' );
		$where = isset( $assoc['level'] ) ? $wpdb->prepare( 'WHERE level = %s', $assoc['level'] ) : '';
		$rows  = $wpdb->get_results( "SELECT id, created_at, level, operation, entity_type, entity_id, local_id, result, LEFT(message, 160) message FROM {$table} {$where} ORDER BY id DESC LIMIT " . (int) ( $assoc['limit'] ?? 20 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'created_at', 'level', 'operation', 'entity_type', 'entity_id', 'local_id', 'result', 'message' ) );
	}
}
