<?php
/**
 * Persistent event queue (Source).
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Installer;
use SiteSyncer\Scheduler;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
final class Queue {

	const PENDING    = 'pending';
	const PROCESSING = 'processing';
	const DONE       = 'done';
	const FAILED     = 'failed';

	const LOCK_SECONDS = 300;

	/**
	 * Default priority per entity (lower runs first).
	 *
	 * @param string $entity_type Entity.
	 * @param string $key         Subtype.
	 * @return int
	 */
	public static function priority_for( $entity_type, $key = '' ) {
		if ( 'term' === $entity_type ) {
			return 10;
		}
		if ( 'post' === $entity_type && 'attachment' === $key ) {
			return 20;
		}
		if ( 'post' === $entity_type && 'nav_menu_item' === $key ) {
			return 40;
		}
		if ( 'post' === $entity_type ) {
			return 30;
		}
		if ( 'comment' === $entity_type ) {
			return 50;
		}
		return 60;
	}

	/**
	 * Table.
	 *
	 * @return string
	 */
	private static function table() {
		return Installer::table( 'queue' );
	}

	/**
	 * Now (UTC, MySQL format).
	 *
	 * @param int $offset Seconds.
	 * @return string
	 */
	private static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * Add or coalesce an event.
	 *
	 * At most one pending/failed row exists per entity. A later change rewrites
	 * that row with a new event UUID, so an earlier delivered UUID never masks
	 * newer state. A delete supersedes an upsert.
	 *
	 * @param string     $event_type  upsert|delete.
	 * @param string     $entity_type post|term|comment|setting.
	 * @param int        $entity_id   Source ID (0 for settings).
	 * @param string     $entity_key  Post type, taxonomy or setting name.
	 * @param array|null $payload     Tombstone payload for deletes.
	 * @param array      $opts        priority, delay.
	 * @return int Row ID.
	 */
	public static function enqueue( $event_type, $entity_type, $entity_id, $entity_key = '', $payload = null, array $opts = array() ) {
		global $wpdb;
		$table    = self::table();
		$priority = isset( $opts['priority'] ) ? (int) $opts['priority'] : self::priority_for( $entity_type, $entity_key );
		$delay    = isset( $opts['delay'] ) ? (int) $opts['delay'] : 0;
		$json     = null === $payload ? null : wp_json_encode( $payload );

		$existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, event_type, priority FROM {$table} WHERE entity_type = %s AND entity_id = %d AND entity_key = %s AND status IN ('pending','failed') ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$entity_type,
				$entity_id,
				$entity_key
			)
		);

		if ( $existing ) {
			$type = $event_type;
			$data = array(
				'event_uuid'      => wp_generate_uuid4(),
				'event_type'      => $type,
				'priority'        => min( $priority, (int) $existing->priority ),
				'status'          => self::PENDING,
				'attempts'        => 0,
				'dep_waits'       => 0,
				'next_attempt_at' => self::now( $delay ),
				'last_error'      => null,
				'updated_at'      => self::now(),
			);
			if ( 'delete' === $type ) {
				$data['payload'] = $json;
			} elseif ( 'delete' !== $existing->event_type ) {
				$data['payload'] = null;
			}
			$wpdb->update( $table, $data, array( 'id' => (int) $existing->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id = (int) $existing->id;
		} else {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'event_uuid'      => wp_generate_uuid4(),
					'event_type'      => $event_type,
					'entity_type'     => $entity_type,
					'entity_id'       => (int) $entity_id,
					'entity_key'      => (string) $entity_key,
					'priority'        => $priority,
					'status'          => self::PENDING,
					'next_attempt_at' => self::now( $delay ),
					'payload'         => $json,
					'created_at'      => self::now(),
					'updated_at'      => self::now(),
				)
			);
			$id = (int) $wpdb->insert_id;
		}

		if ( $delay <= 0 ) {
			Scheduler::async( Scheduler::DISPATCH );
		}
		return $id;
	}

	/**
	 * Return stale "processing" rows to pending.
	 */
	public static function release_stale() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', claim_token = '' WHERE status = 'processing' AND locked_until < %s", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Atomically claim due events.
	 *
	 * @param int $limit Limit.
	 * @return object[]
	 */
	public static function claim( $limit ) {
		global $wpdb;
		$table = self::table();
		$token = bin2hex( random_bytes( 16 ) );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'processing', claim_token = %s, locked_until = %s WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY priority ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$token,
				self::now( self::LOCK_SECONDS ),
				self::now(),
				max( 1, (int) $limit )
			)
		);
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE claim_token = %s ORDER BY priority ASC, id ASC", $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Mark an event acknowledged.
	 *
	 * @param int $id Row ID.
	 */
	public static function done( $id ) {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'status'      => self::DONE,
				'claim_token' => '',
				'acked_at'    => self::now(),
				'updated_at'  => self::now(),
				'last_error'  => null,
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Schedule a retry with exponential backoff, or fail after max attempts.
	 *
	 * @param object $row   Row.
	 * @param string $error Error.
	 * @return string New status.
	 */
	public static function retry( $row, $error ) {
		global $wpdb;
		$attempts = (int) $row->attempts + 1;
		$max      = max( 1, (int) Settings::get( 'max_attempts', 5 ) );
		$base     = max( 5, (int) Settings::get( 'retry_base', 60 ) );
		$cap      = max( $base, (int) Settings::get( 'retry_max', 21600 ) );
		$delay    = (int) min( $cap, $base * pow( 2, min( 20, $attempts - 1 ) ) );
		$delay   += wp_rand( 0, (int) max( 1, $delay * 0.1 ) );
		$status   = $attempts >= $max ? self::FAILED : self::PENDING;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'status'          => $status,
				'attempts'        => $attempts,
				'claim_token'     => '',
				'next_attempt_at' => self::now( $delay ),
				'last_error'      => (string) $error,
				'updated_at'      => self::now(),
			),
			array( 'id' => (int) $row->id )
		);
		return $status;
	}

	/**
	 * Mark failed immediately (permanent error).
	 *
	 * @param object $row   Row.
	 * @param string $error Error.
	 */
	public static function fail( $row, $error ) {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'status'      => self::FAILED,
				'attempts'    => (int) $row->attempts + 1,
				'claim_token' => '',
				'last_error'  => (string) $error,
				'updated_at'  => self::now(),
			),
			array( 'id' => (int) $row->id )
		);
	}

	/**
	 * Put back to pending for a quick retry without counting an attempt
	 * (dependency wait or after a media upload).
	 *
	 * @param object $row      Row.
	 * @param int    $delay    Delay.
	 * @param string $reason   Reason.
	 * @param bool   $dep_wait Count as dependency wait.
	 * @return string New status.
	 */
	public static function defer( $row, $delay, $reason, $dep_wait = true ) {
		global $wpdb;
		$waits = (int) $row->dep_waits + ( $dep_wait ? 1 : 0 );
		if ( $waits > 10 ) {
			self::fail( $row, 'Dependencies could not be resolved: ' . $reason );
			return self::FAILED;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'status'          => self::PENDING,
				'dep_waits'       => $waits,
				'claim_token'     => '',
				'next_attempt_at' => self::now( $delay ),
				'last_error'      => (string) $reason,
				'updated_at'      => self::now(),
			),
			array( 'id' => (int) $row->id )
		);
		return self::PENDING;
	}

	/**
	 * Mark sent timestamp.
	 *
	 * @param int[] $ids IDs.
	 */
	public static function mark_sent( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$table = self::table();
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET sent_at = %s WHERE id IN ({$in})", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Requeue failed events.
	 *
	 * @param int $id Optional single row.
	 * @return int Rows.
	 */
	public static function retry_failed( $id = 0 ) {
		global $wpdb;
		$table = self::table();
		$where = $id ? $wpdb->prepare( ' AND id = %d', $id ) : '';
		$n     = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, dep_waits = 0, next_attempt_at = %s WHERE status = 'failed'{$where}", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( $n ) {
			Scheduler::async( Scheduler::DISPATCH );
		}
		return $n;
	}

	/**
	 * Manually retry chosen events (failed or pending): reset attempts, due now.
	 *
	 * @param int[] $ids Row IDs.
	 * @return int Rows.
	 */
	public static function retry_selected( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$table = self::table();
		$in    = implode( ',', $ids );
		$n     = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, dep_waits = 0, claim_token = '', next_attempt_at = %s WHERE id IN ({$in}) AND status IN ('failed','pending')", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return $n;
	}

	/**
	 * Retry pending events now (skip backoff).
	 *
	 * @return int
	 */
	public static function expedite() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET next_attempt_at = %s WHERE status = 'pending'", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Counts per status.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		$table  = self::table();
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) n FROM {$table} GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$counts = array(
			self::PENDING    => 0,
			self::PROCESSING => 0,
			self::DONE       => 0,
			self::FAILED     => 0,
		);
		foreach ( (array) $rows as $r ) {
			$counts[ $r->status ] = (int) $r->n;
		}
		return $counts;
	}

	/**
	 * Has due work.
	 *
	 * @return bool
	 */
	public static function has_due() {
		global $wpdb;
		$table = self::table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE status = 'pending' AND next_attempt_at <= %s LIMIT 1", self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Unix time of the earliest pending retry, or 0 when nothing is waiting.
	 *
	 * @return int
	 */
	public static function next_due_at() {
		global $wpdb;
		$table = self::table();
		$next  = $wpdb->get_var( "SELECT MIN(next_attempt_at) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return $next ? (int) strtotime( $next . ' UTC' ) : 0;
	}

	/**
	 * Remove acknowledged rows older than the retention period.
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$days  = max( 1, (int) Settings::get( 'log_retention_days', 30 ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'done' AND acked_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}
}
