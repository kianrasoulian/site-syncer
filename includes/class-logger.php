<?php
/**
 * Synchronization log.
 *
 * Never pass secrets, signatures, content bodies or e-mail addresses here.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Logger.
 */
final class Logger {

	/**
	 * Write a log row.
	 *
	 * @param string $level   info|warning|error.
	 * @param string $operation Operation (upsert, delete, send, apply, auth, media, reconcile…).
	 * @param string $message Message.
	 * @param array  $ctx     entity_type, entity_id, local_id, result, attempts, event_uuid.
	 */
	public static function log( $level, $operation, $message, array $ctx = array() ) {
		global $wpdb;
		$message = self::scrub( (string) $message );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			Installer::table( 'log' ),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'level'       => substr( (string) $level, 0, 10 ),
				'operation'   => substr( (string) $operation, 0, 40 ),
				'entity_type' => substr( (string) ( $ctx['entity_type'] ?? '' ), 0, 20 ),
				'entity_id'   => (int) ( $ctx['entity_id'] ?? 0 ),
				'local_id'    => (int) ( $ctx['local_id'] ?? 0 ),
				'result'      => substr( (string) ( $ctx['result'] ?? '' ), 0, 30 ),
				'attempts'    => (int) ( $ctx['attempts'] ?? 0 ),
				'event_uuid'  => substr( (string) ( $ctx['event_uuid'] ?? '' ), 0, 36 ),
				'message'     => function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 2000 ) : substr( $message, 0, 2000 ),
			)
		);
	}

	/**
	 * Info.
	 *
	 * @param string $op  Operation.
	 * @param string $msg Message.
	 * @param array  $ctx Context.
	 */
	public static function info( $op, $msg, array $ctx = array() ) {
		self::log( 'info', $op, $msg, $ctx );
	}

	/**
	 * Warning.
	 *
	 * @param string $op  Operation.
	 * @param string $msg Message.
	 * @param array  $ctx Context.
	 */
	public static function warning( $op, $msg, array $ctx = array() ) {
		self::log( 'warning', $op, $msg, $ctx );
	}

	/**
	 * Error.
	 *
	 * @param string $op  Operation.
	 * @param string $msg Message.
	 * @param array  $ctx Context.
	 */
	public static function error( $op, $msg, array $ctx = array() ) {
		self::log( 'error', $op, $msg, $ctx );
	}

	/**
	 * Remove anything that looks like a secret or an e-mail address.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function scrub( $message ) {
		$secret = Settings::secret();
		if ( $secret ) {
			$message = str_replace( $secret, '[redacted]', $message );
		}
		$message = preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $message );
		$message = preg_replace( '/\b[a-f0-9]{64}\b/i', '[redacted]', $message );
		return (string) $message;
	}

	/**
	 * Delete rows older than retention.
	 */
	public static function prune() {
		global $wpdb;
		$days = max( 1, (int) Settings::get( 'log_retention_days', 30 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Installer::table( 'log' ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
