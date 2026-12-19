<?php
/**
 * Verifies signed requests on the Destination.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Security;

use SiteSyncer\Installer;
use SiteSyncer\Logger;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Request verifier.
 */
final class RequestVerifier {

	const MAX_FAILURES = 30;
	const FAIL_WINDOW  = 900;

	/**
	 * Nonce of the verified request (used to sign the response).
	 *
	 * @var string
	 */
	private static $verified_nonce = '';

	/**
	 * Verified nonce.
	 *
	 * @return string
	 */
	public static function verified_nonce() {
		return self::$verified_nonce;
	}

	/**
	 * Verify a REST request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function verify( \WP_REST_Request $request ) {
		// WordPress may invoke the permission callback more than once per
		// request (e.g. rest_send_allow_header). Re-use the first verdict.
		$fingerprint = hash( 'sha256', (string) $request->get_header( 'x_site_syncer_nonce' ) . '|' . (string) $request->get_header( 'x_site_syncer_signature' ) );
		if ( isset( self::$verdicts[ $fingerprint ] ) ) {
			return self::$verdicts[ $fingerprint ];
		}
		self::$verdicts[ $fingerprint ] = self::verify_once( $request );
		return self::$verdicts[ $fingerprint ];
	}

	/**
	 * Verdicts already computed in this PHP request.
	 *
	 * @var array<string,true|\WP_Error>
	 */
	private static $verdicts = array();

	/**
	 * Verify a REST request (first time).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	private static function verify_once( \WP_REST_Request $request ) {
		$ip = self::client_ip();

		if ( self::failures( $ip ) >= self::MAX_FAILURES ) {
			return new \WP_Error( 'rate_limited', 'Too many failed authentication attempts.', array( 'status' => 429 ) );
		}

		$secret = Settings::secret();
		if ( '' === $secret ) {
			return new \WP_Error( 'not_configured', 'The destination has no shared secret configured.', array( 'status' => 503 ) );
		}

		$site  = (string) $request->get_header( 'x_site_syncer_site' );
		$ts    = (string) $request->get_header( 'x_site_syncer_timestamp' );
		$nonce = (string) $request->get_header( 'x_site_syncer_nonce' );
		$sig   = (string) $request->get_header( 'x_site_syncer_signature' );

		if ( ! wp_is_uuid( $site ) || ! ctype_digit( $ts ) || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return self::fail( $ip, 'missing_auth', 'Missing or malformed authentication headers.' );
		}

		$skew = abs( time() - (int) $ts );
		if ( $skew > Signer::WINDOW ) {
			return self::fail( $ip, 'clock_skew', 'Request timestamp outside the allowed window.', array( 'server_time' => time() ) );
		}

		$expected = hash_hmac( 'sha256', Signer::request_string( $request->get_method(), $request->get_route(), $request->get_query_params(), $ts, $nonce, $request->get_body() ), $secret );
		if ( ! hash_equals( $expected, $sig ) ) {
			return self::fail( $ip, 'bad_signature', 'Invalid request signature.' );
		}

		$pinned = (string) ( Settings::state()['source_site'] ?? '' );
		if ( $pinned && $pinned !== $site ) {
			return self::fail( $ip, 'unknown_source', 'Request comes from a different source installation than the paired one.', array(), 403 );
		}

		global $wpdb;
		$stored = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Installer::table( 'nonces' ) . ' (nonce, created_at) VALUES (%s, %s)', hash( 'sha256', $site . '|' . $nonce ), current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== (int) $stored ) {
			return self::fail( $ip, 'replay', 'Replayed request rejected.' );
		}

		self::$verified_nonce = $nonce;
		$state                = array( 'last_contact' => time() );
		if ( ! $pinned ) {
			$state['source_site'] = $site;
		}
		Settings::set_state( $state );
		return true;
	}

	/**
	 * Register a failure.
	 *
	 * @param string $ip      IP.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param array  $data    Extra data.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private static function fail( $ip, $code, $message, array $data = array(), $status = 401 ) {
		$key = 'site_syncer_fail_' . md5( $ip );
		set_transient( $key, self::failures( $ip ) + 1, self::FAIL_WINDOW );
		Logger::warning( 'auth', sprintf( 'Rejected request (%s) from %s.', $code, $ip ), array( 'result' => $code ) );
		return new \WP_Error( $code, $message, array_merge( $data, array( 'status' => $status ) ) );
	}

	/**
	 * Failure count.
	 *
	 * @param string $ip IP.
	 * @return int
	 */
	private static function failures( $ip ) {
		return (int) get_transient( 'site_syncer_fail_' . md5( $ip ) );
	}

	/**
	 * Client IP (REMOTE_ADDR only; proxy headers are not trusted).
	 *
	 * @return string
	 */
	private static function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	}

	/**
	 * Remove old nonces.
	 */
	public static function prune() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Installer::table( 'nonces' ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
