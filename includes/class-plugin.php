<?php
/**
 * Plugin bootstrap: loads only the code for the configured role.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

use SiteSyncer\Destination\MediaReceiver;
use SiteSyncer\Destination\Receiver;
use SiteSyncer\Destination\RestController;
use SiteSyncer\Security\RequestVerifier;
use SiteSyncer\Source\Dispatcher;
use SiteSyncer\Source\EventCapture;
use SiteSyncer\Source\Queue;
use SiteSyncer\Source\Reconciler;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Active integrations.
	 *
	 * @var Integrations\Integration[]
	 */
	private $integrations = array();

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot.
	 */
	public function boot() {
		Scheduler::register();
		add_action( 'plugins_loaded', array( Installer::class, 'maybe_upgrade' ), 5 );
		add_action( 'plugins_loaded', array( $this, 'load' ), 20 );
	}

	/**
	 * Load role-specific components.
	 */
	public function load() {
		$role = Settings::role();

		foreach ( (array) apply_filters( 'site_syncer_register_integrations', array( new Integrations\Elementor(), new Integrations\JetEngine(), new Integrations\Wpml(), new Integrations\Acf() ) ) as $integration ) {
			if ( $integration instanceof Integrations\Integration && $integration->is_active() ) {
				$this->integrations[ $integration->id() ] = $integration;
			}
		}

		if ( 'source' === $role ) {
			( new EventCapture() )->register();
			foreach ( $this->integrations as $integration ) {
				$integration->register_source();
			}
			add_action( Scheduler::DISPATCH, array( $this, 'dispatch' ) );
			add_action( Scheduler::DISPATCH_RECURRING, array( $this, 'dispatch_if_due' ) );
			add_action( Scheduler::HEARTBEAT, array( Dispatcher::class, 'heartbeat' ) );
			add_action( Scheduler::RECONCILE_STEP, array( Reconciler::class, 'step' ) );
			add_action( Scheduler::RECONCILE_DAILY, array( Reconciler::class, 'daily' ) );
		} elseif ( 'destination' === $role ) {
			( new RestController() )->register();
			foreach ( $this->integrations as $integration ) {
				$integration->register_destination();
			}
		}

		add_action( Scheduler::MAINTENANCE, array( $this, 'maintenance' ) );
		add_action( 'init', array( Scheduler::class, 'ensure_recurring' ), 20 );

		if ( is_admin() ) {
			( new Admin\Admin() )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'site-syncer', Cli::class );
		}
	}

	/**
	 * Active integrations.
	 *
	 * @return Integrations\Integration[]
	 */
	public function integrations() {
		return $this->integrations;
	}

	/**
	 * Dispatch job.
	 */
	public function dispatch() {
		Dispatcher::run();
	}

	/**
	 * Recurring dispatch: only when something is due (no idle network traffic).
	 */
	public function dispatch_if_due() {
		if ( Queue::has_due() ) {
			Dispatcher::run();
		}
	}

	/**
	 * Daily maintenance.
	 */
	public function maintenance() {
		Logger::prune();
		if ( Settings::is_source() ) {
			Queue::prune();
		}
		if ( Settings::is_destination() ) {
			RequestVerifier::prune();
			Receiver::prune();
			MediaReceiver::cleanup();
		}
	}
}
