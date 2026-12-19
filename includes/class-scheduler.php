<?php
/**
 * Background job scheduling: Action Scheduler when available, WP-Cron otherwise.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
final class Scheduler {

	const GROUP = 'site-syncer';

	const DISPATCH           = 'site_syncer_dispatch';
	const DISPATCH_RECURRING = 'site_syncer_dispatch_recurring';
	const MAINTENANCE        = 'site_syncer_maintenance';
	const HEARTBEAT          = 'site_syncer_heartbeat';
	const RECONCILE_STEP     = 'site_syncer_reconcile_step';
	const RECONCILE_DAILY    = 'site_syncer_reconcile_daily';

	/**
	 * Spawn WP-Cron at shutdown.
	 *
	 * @var bool
	 */
	private static $spawn = false;

	/**
	 * Register cron schedule filter and shutdown spawner.
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( 'shutdown', array( __CLASS__, 'maybe_spawn' ) );
	}

	/**
	 * Use Action Scheduler?
	 *
	 * @return bool
	 */
	public static function uses_action_scheduler() {
		return (bool) apply_filters( 'site_syncer_use_action_scheduler', function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) );
	}

	/**
	 * Add our interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$minutes                   = max( 1, (int) Settings::get( 'interval_minutes', 5 ) );
		$schedules['site_syncer_interval'] = array(
			'interval' => $minutes * MINUTE_IN_SECONDS,
			'display'  => sprintf( 'Site Syncer (every %d min)', $minutes ),
		);
		return $schedules;
	}

	/**
	 * Run a hook as soon as possible in the background.
	 *
	 * @param string $hook Hook.
	 */
	public static function async( $hook ) {
		// A run scheduled for later (a retry) must not delay a new change.
		self::no_later_than( $hook, time() );
		if ( ! self::uses_action_scheduler() ) {
			self::$spawn = true;
		}
	}

	/**
	 * Run a hook once after a delay.
	 *
	 * @param string $hook  Hook.
	 * @param int    $delay Seconds.
	 */
	public static function single( $hook, $delay ) {
		if ( self::uses_action_scheduler() ) {
			if ( ! as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
				as_schedule_single_action( time() + (int) $delay, $hook, array(), self::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + (int) $delay, $hook );
		}
		if ( $delay <= 0 ) {
			self::$spawn = true;
		}
	}

	/**
	 * Make sure a one-off run of $hook happens no later than $timestamp.
	 *
	 * Moves an already scheduled run earlier when needed, never later.
	 *
	 * @param string $hook      Hook.
	 * @param int    $timestamp Unix time.
	 */
	public static function no_later_than( $hook, $timestamp ) {
		$timestamp = max( time(), (int) $timestamp );
		if ( self::uses_action_scheduler() ) {
			$next = as_next_scheduled_action( $hook, array(), self::GROUP );
			if ( true === $next || ( is_int( $next ) && $next <= $timestamp ) ) {
				return;
			}
			if ( $next ) {
				as_unschedule_action( $hook, array(), self::GROUP );
			}
			as_schedule_single_action( $timestamp, $hook, array(), self::GROUP );
			return;
		}
		$next = wp_next_scheduled( $hook );
		if ( $next && $next <= $timestamp ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, $hook );
		}
		wp_schedule_single_event( $timestamp, $hook );
	}

	/**
	 * Ensure the recurring jobs for the current role exist.
	 */
	public static function ensure_recurring() {
		$want = array(
			self::MAINTENANCE => DAY_IN_SECONDS,
		);
		if ( Settings::is_source() ) {
			$want[ self::DISPATCH_RECURRING ] = max( 1, (int) Settings::get( 'interval_minutes', 5 ) ) * MINUTE_IN_SECONDS;
			$want[ self::HEARTBEAT ]          = HOUR_IN_SECONDS;
			if ( Settings::get( 'reconcile_daily' ) ) {
				$want[ self::RECONCILE_DAILY ] = DAY_IN_SECONDS;
			}
		}

		$signature = md5( wp_json_encode( array( $want, self::uses_action_scheduler(), (int) Settings::get( 'reconcile_hour', 3 ) ) ) );
		if ( get_option( 'site_syncer_schedule_sig' ) === $signature ) {
			return;
		}
		self::unschedule_recurring();
		foreach ( $want as $hook => $interval ) {
			$start = time() + 60;
			if ( self::RECONCILE_DAILY === $hook ) {
				$start = self::next_hour_timestamp( (int) Settings::get( 'reconcile_hour', 3 ) );
			}
			if ( self::uses_action_scheduler() ) {
				as_schedule_recurring_action( $start, $interval, $hook, array(), self::GROUP );
			} else {
				$recurrence = self::DISPATCH_RECURRING === $hook ? 'site_syncer_interval' : ( HOUR_IN_SECONDS === $interval ? 'hourly' : 'daily' );
				wp_schedule_event( $start, $recurrence, $hook );
			}
		}
		update_option( 'site_syncer_schedule_sig', $signature, false );
	}

	/**
	 * Next timestamp at the given site-local hour.
	 *
	 * @param int $hour Hour 0–23.
	 * @return int
	 */
	private static function next_hour_timestamp( $hour ) {
		$tz   = wp_timezone();
		$now  = new \DateTimeImmutable( 'now', $tz );
		$next = $now->setTime( $hour, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	}

	/**
	 * Remove recurring jobs.
	 */
	private static function unschedule_recurring() {
		foreach ( array( self::DISPATCH_RECURRING, self::MAINTENANCE, self::HEARTBEAT, self::RECONCILE_DAILY ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
		}
	}

	/**
	 * Remove every job.
	 */
	public static function unschedule_all() {
		self::unschedule_recurring();
		foreach ( array( self::DISPATCH, self::RECONCILE_STEP ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
		}
		delete_option( 'site_syncer_schedule_sig' );
	}

	/**
	 * Kick WP-Cron at the end of a request that queued work.
	 */
	public static function maybe_spawn() {
		if ( ! self::$spawn || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || wp_doing_cron() ) {
			return;
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}
}
