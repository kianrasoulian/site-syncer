<?php
/**
 * Signed HTTPS client to the Destination.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Security\Signer;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Client.
 */
final class Client {

	const NS = '/site-syncer/v1';

	/**
	 * POST JSON to a route.
	 *
	 * @param string $path    Route path below the namespace, e.g. /events.
	 * @param array  $data    Body data.
	 * @param int    $timeout Timeout seconds.
	 * @return array{ok:bool,status:int,data:mixed,error:?array}
	 */
	public static function post_json( $path, array $data, $timeout = 0 ) {
		return self::send( $path, (string) wp_json_encode( $data ), array(), 'application/json', $timeout );
	}

	/**
	 * POST raw bytes to a route with query args.
	 *
	 * @param string $path    Path.
	 * @param string $bytes   Body.
	 * @param array  $query   Query args.
	 * @param int    $timeout Timeout.
	 * @return array
	 */
	public static function post_raw( $path, $bytes, array $query, $timeout = 0 ) {
		return self::send( $path, $bytes, $query, 'application/octet-stream', $timeout );
	}

	/**
	 * Send a signed request.
	 *
	 * @param string $path         Path.
	 * @param string $body         Body.
	 * @param array  $query        Query.
	 * @param string $content_type Content type.
	 * @param int    $timeout      Timeout.
	 * @param bool   $retry_style  Retry with the other URL style on 404.
	 * @return array
	 */
	private static function send( $path, $body, array $query, $content_type, $timeout, $retry_style = true ) {
		$base   = Settings::destination_url();
		$secret = Settings::secret();
		if ( '' === $base || '' === $secret ) {
			return self::result( false, 0, null, 'not_configured', 'Destination URL or shared secret is not configured.' );
		}
		if ( 0 !== stripos( $base, 'https://' ) && ! Settings::insecure_ssl() ) {
			return self::result( false, 0, null, 'https_required', 'The destination URL must use https://.' );
		}

		$route   = self::NS . $path;
		$style   = get_option( 'site_syncer_api_style', 'pretty' );
		$headers = Signer::sign_request( $secret, 'POST', $route, $query, $body, Settings::site_uuid() );

		if ( 'pretty' === $style ) {
			$url = $base . '/wp-json' . $route;
			if ( $query ) {
				$url .= '?' . Signer::canonical_query( $query );
			}
		} else {
			$url = $base . '/?rest_route=' . rawurlencode( $route );
			if ( $query ) {
				$url .= '&' . Signer::canonical_query( $query );
			}
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => $timeout ? $timeout : max( 5, (int) Settings::get( 'timeout', 30 ) ),
				'redirection' => 0,
				'sslverify'   => ! Settings::insecure_ssl(),
				'user-agent'  => 'SiteSyncer/' . SITE_SYNCER_VERSION,
				'headers'     => array_merge( $headers, array( 'Content-Type' => $content_type ) ),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$msg = $response->get_error_message();
			if ( preg_match( '/Connection timed out|Failed to connect|Couldn\'t connect|Connection refused/i', $msg ) ) {
				return self::result(
					false,
					0,
					null,
					'unreachable',
					sprintf(
						/* translators: %s: cURL error. */
						'Could not connect to the destination (%s). If earlier requests worked, a firewall on the destination server (for example Imunify360, ModSecurity, fail2ban or Cloudflare) has probably blocked this server\'s IP address. Ask the destination host to whitelist it for /wp-json/site-syncer/. Otherwise the destination is offline.',
						$msg
					)
				);
			}
			return self::result( false, 0, null, 'transport', $msg );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$json   = json_decode( $raw, true );

		if ( $status >= 300 && $status < 400 ) {
			return self::result( false, $status, null, 'redirect', 'The destination answered with a redirect. Check the destination URL (scheme, www).' );
		}

		if ( 404 === $status && ! is_array( $json ) && $retry_style ) {
			update_option( 'site_syncer_api_style', 'pretty' === $style ? 'query' : 'pretty', false );
			return self::send( $path, $body, $query, $content_type, $timeout, false );
		}
		if ( 404 === $status && is_array( $json ) && 'rest_no_route' === ( $json['code'] ?? '' ) ) {
			return self::result( false, $status, null, 'plugin_missing', 'Site Syncer is not active on the destination, or its role is not "destination".' );
		}

		if ( ! is_array( $json ) ) {
			if ( in_array( $status, array( 403, 406, 429 ), true ) ) {
				return self::result(
					false,
					$status,
					null,
					'blocked_by_firewall',
					sprintf(
						'The destination server refused the request (HTTP %d) before it reached WordPress. A web application firewall (for example ModSecurity, Imunify360, LiteSpeed or Cloudflare) blocked it. Whitelist this server\'s IP address for /wp-json/site-syncer/ on the destination.',
						$status
					)
				);
			}
			return self::result( false, $status, null, 'bad_response', sprintf( 'Unexpected non-JSON response (HTTP %d).', $status ) );
		}

		// Error produced before authentication succeeded (WP_Error format).
		if ( isset( $json['code'], $json['message'] ) && ! array_key_exists( 'error', $json ) ) {
			return self::result( false, $status, $json['data'] ?? null, (string) $json['code'], (string) ( $json['message'] ?? '' ) );
		}

		$sig = (string) wp_remote_retrieve_header( $response, 'x-site-syncer-signature' );
		if ( ! $sig || ! hash_equals( Signer::response_signature( $secret, $headers['X-Site-Syncer-Nonce'], $raw ), $sig ) ) {
			return self::result( false, $status, null, 'bad_response_signature', 'The destination response is not signed correctly.' );
		}

		$error = isset( $json['error'] ) && is_array( $json['error'] ) ? $json['error'] : null;
		$ok    = $status >= 200 && $status < 300 && ! $error;
		return self::result( $ok, $status, $json['data'] ?? null, $error['code'] ?? null, $error['message'] ?? null );
	}

	/**
	 * Result helper.
	 *
	 * @param bool        $ok      OK.
	 * @param int         $status  HTTP status.
	 * @param mixed       $data    Data.
	 * @param string|null $code    Error code.
	 * @param string|null $message Error message.
	 * @return array
	 */
	private static function result( $ok, $status, $data, $code = null, $message = null ) {
		return array(
			'ok'     => (bool) $ok,
			'status' => (int) $status,
			'data'   => $data,
			'error'  => $code ? array(
				'code'    => (string) $code,
				'message' => (string) $message,
			) : null,
		);
	}

	/**
	 * Is an error retryable.
	 *
	 * @param array $res Result.
	 * @return bool
	 */
	public static function is_retryable( array $res ) {
		$status = (int) $res['status'];
		$code   = (string) ( $res['error']['code'] ?? '' );
		if ( in_array( $code, array( 'invalid_payload', 'payload_too_large' ), true ) ) {
			return false;
		}
		return 0 === $status || 429 === $status || $status >= 500 || in_array( $status, array( 401, 403, 404, 409 ), true ) || in_array( $code, array( 'bad_response_signature', 'bad_response', 'transport', 'not_configured', 'unreachable', 'blocked_by_firewall' ), true );
	}

	/**
	 * Does this error mean the destination (or its firewall) is refusing us?
	 *
	 * Further requests in the same run would only make a firewall block
	 * longer, so the caller should stop and wait for the next retry.
	 *
	 * @param array $res Result.
	 * @return bool
	 */
	public static function is_blocking( array $res ) {
		$code = (string) ( $res['error']['code'] ?? '' );
		return 429 === (int) $res['status'] || in_array( $code, array( 'unreachable', 'blocked_by_firewall' ), true );
	}

	/**
	 * Handshake / connection test.
	 *
	 * @return array
	 */
	public static function status() {
		$res = self::post_json(
			'/status',
			array(
				'site'       => Settings::site_uuid(),
				'home'       => home_url(),
				'version'    => SITE_SYNCER_VERSION,
				'post_types' => Settings::syncable_post_types(),
				'taxonomies' => Settings::syncable_taxonomies(),
			),
			20
		);
		Settings::set_state(
			array(
				'connection' => array(
					'ok'         => $res['ok'],
					'checked_at' => time(),
					'message'    => $res['ok'] ? '' : ( $res['error']['message'] ?? 'Unknown error' ),
					'code'       => $res['ok'] ? '' : ( $res['error']['code'] ?? '' ),
					'data'       => $res['ok'] ? $res['data'] : null,
				),
			)
		);
		return $res;
	}
}
