<?php
/**
 * Full reconciliation: compares Source entity hashes with what the
 * Destination last applied, and (in repair mode) re-queues differences.
 * Never deletes Destination records.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Logger;
use SiteSyncer\Scheduler;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reconciler.
 */
final class Reconciler {

	const OPTION = 'site_syncer_reconcile';
	const CHUNK  = 50;

	/**
	 * Current state.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Save state.
	 *
	 * @param array $s State.
	 */
	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Is a run in progress (and not stale).
	 *
	 * @return bool
	 */
	public static function is_running() {
		$s = self::state();
		return ! empty( $s['running'] ) && ( time() - (int) ( $s['touched_at'] ?? 0 ) ) < HOUR_IN_SECONDS;
	}

	/**
	 * Start a run.
	 *
	 * @param bool   $repair Enqueue fixes.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public static function start( $repair, $reason = 'manual' ) {
		if ( ! Settings::is_source() || self::is_running() ) {
			return false;
		}
		$phases = array();
		foreach ( Settings::syncable_taxonomies() as $tax ) {
			$phases[] = array( 'term', $tax );
		}
		foreach ( Settings::syncable_post_types() as $type ) {
			$phases[] = array( 'post', $type );
		}
		if ( Settings::get( 'sync_comments' ) ) {
			$phases[] = array( 'comment', '' );
		}
		if ( Settings::get( 'sync_structure' ) ) {
			$phases[] = array( 'setting', '' );
		}
		self::save(
			array(
				'running'    => true,
				'repair'     => (bool) $repair,
				'reason'     => $reason,
				'started_at' => time(),
				'touched_at' => time(),
				'phases'     => $phases,
				'phase'      => 0,
				'cursor'     => 0,
				'totals'     => array(
					'checked'  => 0,
					'missing'  => 0,
					'outdated' => 0,
					'stub'     => 0,
					'enqueued' => 0,
				),
				'last_error' => '',
			)
		);
		Logger::info( 'reconcile', sprintf( 'Reconciliation started (%s, %s).', $repair ? 'repair' : 'report only', $reason ) );
		Scheduler::single( Scheduler::RECONCILE_STEP, 0 );
		return true;
	}

	/**
	 * Cancel a run.
	 */
	public static function cancel() {
		$s            = self::state();
		$s['running'] = false;
		self::save( $s );
	}

	/**
	 * Daily scheduled run.
	 */
	public static function daily() {
		if ( Settings::get( 'reconcile_daily' ) ) {
			self::start( true, 'daily schedule' );
		}
	}

	/**
	 * Run steps within a time budget.
	 *
	 * @param int $budget Seconds.
	 * @return array State.
	 */
	public static function step( $budget = 20 ) {
		$s = self::state();
		if ( empty( $s['running'] ) ) {
			return $s;
		}
		$deadline = microtime( true ) + $budget;

		while ( microtime( true ) < $deadline && $s['phase'] < count( $s['phases'] ) ) {
			list( $entity, $key ) = $s['phases'][ $s['phase'] ];

			if ( 'setting' === $entity ) {
				if ( $s['repair'] ) {
					foreach ( array_merge( EventCapture::structure_options(), array( 'nav_menu_locations' ) ) as $opt ) {
						Queue::enqueue( 'upsert', 'setting', 0, $opt );
						++$s['totals']['enqueued'];
					}
				}
				++$s['phase'];
				$s['cursor'] = 0;
				continue;
			}

			$ids = self::next_ids( $entity, $key, (int) $s['cursor'] );
			if ( ! $ids ) {
				++$s['phase'];
				$s['cursor'] = 0;
				continue;
			}

			$items = array();
			foreach ( $ids as $id ) {
				$hash = PayloadBuilder::hash_of( $entity, $id, $key );
				if ( $hash ) {
					$items[] = array(
						'id'   => (int) $id,
						'hash' => $hash,
					);
				}
			}
			$s['cursor'] = (int) end( $ids );

			if ( $items ) {
				$res = Client::post_json(
					'/manifest',
					array(
						'entity' => $entity,
						'key'    => $key,
						'items'  => $items,
					),
					60
				);
				if ( ! $res['ok'] ) {
					$s['last_error'] = $res['error']['message'] ?? 'manifest request failed';
					$s['running']    = false;
					$s['touched_at'] = time();
					self::save( $s );
					Logger::error( 'reconcile', 'Reconciliation stopped: ' . $s['last_error'] );
					return $s;
				}
				$s['totals']['checked'] += count( $items );
				foreach ( array( 'missing', 'outdated', 'stub' ) as $kind ) {
					$list                   = array_map( 'intval', (array) ( $res['data'][ $kind ] ?? array() ) );
					$s['totals'][ $kind ] += count( $list );
					if ( $s['repair'] ) {
						foreach ( $list as $id ) {
							Queue::enqueue( 'upsert', $entity, $id, 'post' === $entity || 'term' === $entity ? $key : '', null, array( 'delay' => 1 ) );
							++$s['totals']['enqueued'];
						}
					}
				}
			}
			$s['touched_at'] = time();
			self::save( $s );
		}

		$s['touched_at'] = time();
		if ( $s['phase'] >= count( $s['phases'] ) ) {
			$s['running']     = false;
			$s['finished_at'] = time();
			Logger::info(
				'reconcile',
				sprintf(
					'Reconciliation finished: %d checked, %d missing, %d outdated, %d placeholders, %d queued.',
					$s['totals']['checked'],
					$s['totals']['missing'],
					$s['totals']['outdated'],
					$s['totals']['stub'],
					$s['totals']['enqueued']
				)
			);
			if ( $s['totals']['enqueued'] ) {
				Scheduler::async( Scheduler::DISPATCH );
			}
		} else {
			Scheduler::single( Scheduler::RECONCILE_STEP, 1 );
		}
		self::save( $s );
		return $s;
	}

	/**
	 * Next IDs for a phase.
	 *
	 * @param string $entity Entity.
	 * @param string $key    Subtype.
	 * @param int    $after  Cursor.
	 * @return int[]
	 */
	private static function next_ids( $entity, $key, $after ) {
		global $wpdb;
		if ( 'post' === $entity ) {
			$status = 'attachment' === $key ? "post_status NOT IN ('auto-draft')" : "post_status NOT IN ('auto-draft','inherit')";
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND {$status} AND ID > %d ORDER BY ID ASC LIMIT %d", $key, $after, self::CHUNK ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		if ( 'term' === $entity ) {
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND term_id > %d ORDER BY term_id ASC LIMIT %d", $key, $after, self::CHUNK ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( 'comment' === $entity ) {
			$types = Settings::syncable_post_types();
			if ( ! $types ) {
				return array();
			}
			$in = implode( ',', array_map( array( $wpdb, 'prepare' ), array_fill( 0, count( $types ), '%s' ), $types ) );
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type IN ({$in}) AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT %d", $after, self::CHUNK ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		return array();
	}
}
