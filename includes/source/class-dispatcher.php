<?php
/**
 * Sends queued events to the Destination and processes acknowledgements.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Logger;
use SiteSyncer\Scheduler;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Dispatcher.
 */
final class Dispatcher {

	const LOCK_OPTION = 'site_syncer_dispatch_lock';
	const MAX_BATCH   = 25;
	const MAX_BYTES   = 4194304;

	/** Errors that will not succeed on retry without a change. */
	const PERMANENT = array( 'unknown_post_type', 'unknown_taxonomy', 'invalid_payload', 'file_rejected', 'file_collision', 'payload_too_large', 'unsupported_entity' );

	/**
	 * Set when the destination refused or dropped a request in this run.
	 *
	 * @var bool
	 */
	private static $halted = false;

	/**
	 * Option: Unix time until which automatic sending is paused.
	 */
	const PAUSED_UNTIL = 'site_syncer_paused_until';

	/**
	 * Option: consecutive pauses (for the growing delay).
	 */
	const PAUSE_COUNT = 'site_syncer_pause_count';

	/**
	 * Unix time until which automatic runs are paused (0 = not paused).
	 *
	 * @return int
	 */
	public static function paused_until() {
		$until = (int) get_option( self::PAUSED_UNTIL, 0 );
		return $until > time() ? $until : 0;
	}

	/**
	 * Pause automatic sending after the destination refused or dropped a request.
	 *
	 * Every content change starts a background run. Without a pause, each run
	 * would hit a blocking firewall again and keep the block alive.
	 *
	 * @param string $reason Error message.
	 */
	private static function pause( $reason ) {
		self::$halted = true;
		$count = (int) get_option( self::PAUSE_COUNT, 0 ) + 1;
		$base  = max( 5, (int) Settings::get( 'retry_base', 60 ) );
		$delay = (int) min( max( $base, (int) Settings::get( 'retry_max', 21600 ) ), $base * pow( 2, min( 12, $count - 1 ) ) );
		$until = time() + $delay;
		update_option( self::PAUSE_COUNT, $count, false );
		update_option( self::PAUSED_UNTIL, $until, false );
		Scheduler::no_later_than( Scheduler::DISPATCH, $until );
		Settings::set_state( array( 'last_error' => $reason ) );
		Logger::warning(
			'send',
			sprintf( 'Sending paused for %d minute(s) because the destination refused or dropped a request. Queued events are kept and sent after the pause. "Synchronize now" overrides the pause.', (int) ceil( $delay / 60 ) ),
			array( 'result' => 'halted' )
		);
	}

	/**
	 * Clear the pause after a successful delivery.
	 */
	private static function resume() {
		if ( get_option( self::PAUSE_COUNT ) || get_option( self::PAUSED_UNTIL ) ) {
			delete_option( self::PAUSE_COUNT );
			delete_option( self::PAUSED_UNTIL );
		}
	}

	/**
	 * Acquire the run lock.
	 *
	 * @param int $ttl Seconds.
	 * @return bool
	 */
	private static function lock( $ttl ) {
		global $wpdb;
		$until = time() + $ttl;
		if ( add_option( self::LOCK_OPTION, (string) $until, '', false ) ) {
			return true;
		}
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) $until, self::LOCK_OPTION, time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		return 1 === (int) $n;
	}

	/**
	 * Release lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Process due events within a time budget.
	 *
	 * @param int  $budget Seconds.
	 * @param bool $force  Ignore a pause (manual run).
	 * @return array Summary.
	 */
	public static function run( $budget = 25, $force = false ) {
		$summary = array(
			'sent'     => 0,
			'acked'    => 0,
			'retry'    => 0,
			'failed'   => 0,
			'deferred' => 0,
			'skipped'  => 0,
			'locked'   => false,
			'paused'   => 0,
		);
		if ( ! Settings::is_source() ) {
			return $summary;
		}
		$until = self::paused_until();
		if ( $until && ! $force ) {
			Scheduler::no_later_than( Scheduler::DISPATCH, $until );
			$summary['paused'] = $until;
			return $summary;
		}
		if ( ! self::lock( $budget + 120 ) ) {
			$summary['locked'] = true;
			return $summary;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $budget + 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		EventCapture::reset_seen();
		self::$halted = false;

		$deadline = microtime( true ) + $budget;
		try {
			Queue::release_stale();
			while ( microtime( true ) < $deadline ) {
				$rows = Queue::claim( min( self::MAX_BATCH, max( 1, (int) Settings::get( 'batch_size', 10 ) ) ) );
				if ( ! $rows ) {
					break;
				}
				$continue = self::process_batch( $rows, $summary );
				if ( ! $continue ) {
					break;
				}
			}
		} finally {
			self::unlock();
		}
		// Lift a pause only after a run that delivered something and was not stopped.
		if ( ! self::$halted && $summary['acked'] > 0 ) {
			self::resume();
		}

		if ( Queue::has_due() && microtime( true ) >= $deadline ) {
			Scheduler::async( Scheduler::DISPATCH );
		} else {
			// Wake up exactly when the earliest retry is due instead of
			// waiting for the next recurring tick.
			$next = Queue::next_due_at();
			if ( $next ) {
				Scheduler::no_later_than( Scheduler::DISPATCH, $next );
			}
		}
		return $summary;
	}

	/**
	 * Send one claimed batch.
	 *
	 * @param object[] $rows    Rows.
	 * @param array    $summary Summary (by ref).
	 * @return bool Continue with further batches.
	 */
	private static function process_batch( array $rows, array &$summary ) {
		$events = array();
		$by_id  = array();
		$bytes  = 0;

		foreach ( $rows as $row ) {
			$built = PayloadBuilder::build( $row );
			if ( isset( $built['skip'] ) ) {
				Queue::done( $row->id );
				++$summary['skipped'];
				Logger::info(
					$row->event_type,
					sprintf( 'Skipped %s %s #%d (%s).', $row->entity_type, $row->entity_key, $row->entity_id, $built['skip'] ),
					self::ctx( $row, 'skipped' )
				);
				continue;
			}
			$event = $built['event'];
			$size  = strlen( (string) wp_json_encode( $event ) );
			if ( $size > self::MAX_BYTES ) {
				Queue::fail( $row, sprintf( 'Payload too large (%s).', size_format( $size ) ) );
				Logger::error( $row->event_type, 'Payload too large to send.', self::ctx( $row, 'payload_too_large' ) );
				++$summary['failed'];
				continue;
			}
			if ( $events && $bytes + $size > self::MAX_BYTES ) {
				// Put back for the next batch.
				Queue::defer( $row, 0, 'batch size limit', false );
				continue;
			}
			$bytes                 += $size;
			$events[]               = $event;
			$by_id[ $event['id'] ]  = array( $row, $event );
			if ( ! empty( $event['payload']['skipped_meta'] ) ) {
				Logger::warning( 'build', implode( ' | ', (array) $event['payload']['skipped_meta'] ), self::ctx( $row, 'partial' ) );
			}
		}

		if ( ! $events ) {
			return true;
		}

		Queue::mark_sent( array_map( 'intval', wp_list_pluck( array_column( $by_id, 0 ), 'id' ) ) );
		Settings::set_state( array( 'last_attempt' => time() ) );
		$summary['sent'] += count( $events );

		$res = Client::post_json( '/events', array( 'events' => $events ) );

		if ( ! $res['ok'] ) {
			$msg = sprintf( 'Delivery failed (HTTP %d, %s): %s', $res['status'], $res['error']['code'] ?? 'error', $res['error']['message'] ?? '' );
			$retryable = Client::is_retryable( $res );
			foreach ( $by_id as $pair ) {
				if ( $retryable ) {
					$s = Queue::retry( $pair[0], $msg );
					++$summary[ 'failed' === $s ? 'failed' : 'retry' ];
				} else {
					Queue::fail( $pair[0], $msg );
					++$summary['failed'];
				}
			}
			Settings::set_state( array( 'last_error' => $msg ) );
			Logger::error( 'send', $msg, array( 'result' => $res['error']['code'] ?? 'error' ) );
			if ( Client::is_blocking( $res ) ) {
				self::pause( $msg );
			}
			return false;
		}

		$results = array();
		foreach ( (array) ( $res['data']['results'] ?? array() ) as $r ) {
			if ( isset( $r['id'] ) ) {
				$results[ $r['id'] ] = $r;
			}
		}

		foreach ( $by_id as $uuid => $pair ) {
			list( $row, $event ) = $pair;
			$r                   = $results[ $uuid ] ?? null;
			if ( ! $r ) {
				Queue::retry( $row, 'No acknowledgement for event.' );
				++$summary['retry'];
				continue;
			}
			self::handle_result( $row, $event, $r, $summary );
		}
		return ! self::$halted;
	}

	/**
	 * Handle one acknowledgement.
	 *
	 * @param object $row     Row.
	 * @param array  $event   Event.
	 * @param array  $r       Result.
	 * @param array  $summary Summary.
	 */
	private static function handle_result( $row, array $event, array $r, array &$summary ) {
		$status = (string) ( $r['status'] ?? '' );

		foreach ( (array) ( $r['stubs'] ?? array() ) as $stub ) {
			if ( isset( $stub['entity'], $stub['id'] ) ) {
				Queue::enqueue( 'upsert', $stub['entity'], (int) $stub['id'], (string) ( $stub['key'] ?? '' ) );
			}
		}

		switch ( $status ) {
			case 'applied':
			case 'duplicate':
			case 'skipped_stale':
			case 'noop':
				Queue::done( $row->id );
				++$summary['acked'];
				Settings::set_state(
					array(
						'last_success' => time(),
						'last_error'   => '',
					)
				);
				Logger::info(
					$event['type'],
					sprintf( '%s %s #%d → destination #%d: %s.', ucfirst( $event['entity'] ), $event['key'], $event['source_id'], (int) ( $r['local_id'] ?? 0 ), $status ),
					self::ctx( $row, $status, (int) ( $r['local_id'] ?? 0 ) )
				);
				if ( ! empty( $r['warnings'] ) ) {
					Logger::warning( 'apply', implode( ' | ', (array) $r['warnings'] ), self::ctx( $row, 'warning', (int) ( $r['local_id'] ?? 0 ) ) );
				}
				return;

			case 'missing_dependencies':
				$names = array();
				foreach ( (array) ( $r['missing'] ?? array() ) as $dep ) {
					if ( ! isset( $dep['entity'], $dep['id'] ) ) {
						continue;
					}
					Queue::enqueue( 'upsert', $dep['entity'], (int) $dep['id'], (string) ( $dep['key'] ?? '' ), null, array( 'priority' => max( 0, (int) $row->priority - 1 ) ) );
					$names[] = $dep['entity'] . ' #' . (int) $dep['id'];
				}
				$s = Queue::defer( $row, 10, 'Waiting for dependencies: ' . implode( ', ', $names ) );
				++$summary[ 'failed' === $s ? 'failed' : 'deferred' ];
				Logger::info( $event['type'], 'Waiting for dependencies: ' . implode( ', ', $names ), self::ctx( $row, 'deferred' ) );
				return;

			case 'missing_files':
				$files = array();
				foreach ( (array) ( $event['payload']['attachment']['files'] ?? array() ) as $f ) {
					$files[ $f['path'] ] = $f;
				}
				if ( self::$halted ) {
					// The destination refused an earlier request in this run: wait.
					Queue::defer( $row, max( 5, self::paused_until() - time() ), 'Not sent: the destination refused or dropped an earlier request in this run.', false );
					++$summary['deferred'];
					return;
				}
				foreach ( (array) ( $r['missing_files'] ?? array() ) as $path ) {
					if ( ! isset( $files[ $path ] ) ) {
						continue;
					}
					$up = MediaUploader::upload( $files[ $path ] );
					if ( true !== $up ) {
						Queue::retry( $row, $up );
						++$summary['retry'];
						Logger::error( 'media', $up, self::ctx( $row, 'upload_failed' ) );
						if ( MediaUploader::$last_blocking ) {
							self::pause( $up );
						}
						return;
					}
				}
				$s = Queue::defer( $row, 0, 'Files uploaded; resending.' );
				++$summary[ 'failed' === $s ? 'failed' : 'deferred' ];
				return;

			default:
				$code = (string) ( $r['code'] ?? 'error' );
				$msg  = sprintf( '%s: %s', $code, (string) ( $r['message'] ?? 'Unknown error' ) );
				if ( in_array( $code, self::PERMANENT, true ) ) {
					Queue::fail( $row, $msg );
					++$summary['failed'];
				} else {
					$s = Queue::retry( $row, $msg );
					++$summary[ 'failed' === $s ? 'failed' : 'retry' ];
				}
				Settings::set_state( array( 'last_error' => $msg ) );
				Logger::error( $event['type'], $msg, self::ctx( $row, $code ) );
		}
	}

	/**
	 * Log context for a row.
	 *
	 * @param object $row      Row.
	 * @param string $result   Result.
	 * @param int    $local_id Destination ID.
	 * @return array
	 */
	private static function ctx( $row, $result, $local_id = 0 ) {
		return array(
			'entity_type' => 'post' === $row->entity_type && 'attachment' === $row->entity_key ? 'attachment' : $row->entity_type,
			'entity_id'   => (int) $row->entity_id,
			'local_id'    => (int) $local_id,
			'result'      => $result,
			'attempts'    => (int) $row->attempts,
			'event_uuid'  => $row->event_uuid,
		);
	}

	/**
	 * Hourly heartbeat: refresh connection status, honour reconcile requests.
	 */
	public static function heartbeat() {
		if ( ! Settings::is_source() || '' === Settings::destination_url() ) {
			return;
		}
		$res = Client::status();
		if ( $res['ok'] && ! empty( $res['data']['reconcile_requested'] ) && ! Reconciler::is_running() ) {
			Reconciler::start( true, 'destination request' );
		}
		if ( $res['ok'] && Queue::has_due() ) {
			Scheduler::async( Scheduler::DISPATCH );
		}
	}
}
