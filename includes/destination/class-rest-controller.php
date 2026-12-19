<?php
/**
 * Authenticated REST endpoints on the Destination.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Security\RequestVerifier;
use SiteSyncer\Security\Signer;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
final class RestController {

	const NS        = 'site-syncer/v1';
	const MAX_BODY  = 8388608;
	const MAX_EVENT = 25;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_signed' ), 10, 4 );
	}

	/**
	 * Routes. Every route is POST and requires a valid signature.
	 */
	public function routes() {
		$auth = array( $this, 'authorize' );
		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'events' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/media/chunk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'media' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/manifest',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'manifest' ),
				'permission_callback' => $auth,
			)
		);
	}

	/**
	 * Permission callback: HMAC verification.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_REST_Request $request ) {
		return RequestVerifier::verify( $request );
	}

	/**
	 * Envelope response.
	 *
	 * @param mixed      $data   Data.
	 * @param array|null $error  Error.
	 * @param int        $status HTTP status.
	 * @return \WP_REST_Response
	 */
	private static function respond( $data, $error = null, $status = 200 ) {
		$res = new \WP_REST_Response(
			array(
				'data'  => $data,
				'error' => $error,
			),
			$status
		);
		$res->header( 'Cache-Control', 'no-store' );
		$res->header( 'X-Robots-Tag', 'noindex' );
		return $res;
	}

	/**
	 * Error envelope.
	 *
	 * @param int    $status  HTTP.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @return \WP_REST_Response
	 */
	private static function fail( $status, $code, $message ) {
		return self::respond(
			null,
			array(
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}

	/**
	 * Source site UUID of the verified request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function site( \WP_REST_Request $request ) {
		return (string) $request->get_header( 'x_site_syncer_site' );
	}

	/**
	 * Decode JSON body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|null
	 */
	private static function json( \WP_REST_Request $request ) {
		$body = $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return null;
		}
		$data = json_decode( $body, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * POST /status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function status( \WP_REST_Request $request ) {
		$in         = (array) self::json( $request );
		$types      = array_filter( (array) ( $in['post_types'] ?? array() ), 'is_string' );
		$taxonomies = array_filter( (array) ( $in['taxonomies'] ?? array() ), 'is_string' );
		$state      = Settings::state();
		$reconcile  = Settings::get( 'allow_reconcile_request' ) && ! empty( $state['reconcile_requested'] );
		if ( $reconcile ) {
			Settings::set_state( array( 'reconcile_requested' => 0 ) );
		}
		if ( ! empty( $in['home'] ) && is_string( $in['home'] ) ) {
			Settings::set_state( array( 'source_home' => esc_url_raw( $in['home'] ) ) );
		}
		return self::respond(
			array(
				'ok'                  => true,
				'receiving'           => (bool) Settings::get( 'receiving' ),
				'version'             => SITE_SYNCER_VERSION,
				'site'                => Settings::site_uuid(),
				'home'                => home_url(),
				'server_time'         => time(),
				'max_chunk'           => MediaReceiver::max_chunk(),
				'features'            => array( 'chunk_base64' ),
				'missing_post_types'  => array_values( array_filter( $types, function ( $t ) {
					return ! post_type_exists( $t );
				} ) ),
				'missing_taxonomies'  => array_values( array_filter( $taxonomies, function ( $t ) {
					return ! taxonomy_exists( $t );
				} ) ),
				'reconcile_requested' => $reconcile,
			)
		);
	}

	/**
	 * POST /events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function events( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'receiving' ) ) {
			return self::fail( 503, 'receiving_disabled', 'Receiving is disabled on the destination.' );
		}
		$in = self::json( $request );
		if ( null === $in ) {
			return self::fail( 400, 'invalid_payload', 'Body must be JSON (max 8 MB).' );
		}
		$events = $in['events'] ?? null;
		if ( ! is_array( $events ) || ! $events || count( $events ) > self::MAX_EVENT || array_keys( $events ) !== range( 0, count( $events ) - 1 ) ) {
			return self::fail( 400, 'invalid_payload', sprintf( 'events must be a list of 1–%d events.', self::MAX_EVENT ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$receiver = new Receiver( self::site( $request ) );
		$results  = $receiver->handle( $events );
		Settings::set_state( array( 'last_received' => time() ) );
		return self::respond( array( 'results' => $results ) );
	}

	/**
	 * POST /media/chunk.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function media( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'receiving' ) ) {
			return self::fail( 503, 'receiving_disabled', 'Receiving is disabled on the destination.' );
		}
		$user = get_current_user_id();
		wp_set_current_user( Users::import_user_id() );
		try {
			$res = MediaReceiver::handle( $request, new Mapper( self::site( $request ) ) );
		} finally {
			wp_set_current_user( $user );
		}
		return self::respond( $res['data'], $res['error'], $res['status'] );
	}

	/**
	 * POST /manifest.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function manifest( \WP_REST_Request $request ) {
		$in     = self::json( $request );
		$entity = (string) ( $in['entity'] ?? '' );
		$items  = $in['items'] ?? null;
		if ( ! in_array( $entity, array( 'post', 'term', 'comment' ), true ) || ! is_array( $items ) || count( $items ) > 500 ) {
			return self::fail( 400, 'invalid_payload', 'Invalid manifest.' );
		}
		$receiver = new Receiver( self::site( $request ) );
		return self::respond( $receiver->manifest( $entity, $items ) );
	}

	/**
	 * Serve our responses ourselves so the exact body bytes can be signed.
	 *
	 * @param bool              $served  Served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public function serve_signed( $served, $result, $request, $server ) {
		if ( $served || ! $request instanceof \WP_REST_Request || 0 !== strpos( $request->get_route(), '/' . self::NS . '/' ) ) {
			return $served;
		}
		$nonce = RequestVerifier::verified_nonce();
		if ( '' === $nonce ) {
			return $served;
		}
		$data = $server->response_to_data( $result, false );
		$body = (string) wp_json_encode( $data );
		if ( ! headers_sent() ) {
			header( 'X-Site-Syncer-Signature: ' . Signer::response_signature( Settings::secret(), $nonce, $body ) );
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return true;
	}
}
