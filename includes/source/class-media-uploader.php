<?php
/**
 * Pushes media files to the Destination in signed chunks.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Logger;
use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Media uploader.
 */
final class MediaUploader {

	/**
	 * Effective chunk size in bytes.
	 *
	 * @return int
	 */
	public static function chunk_size() {
		$size  = max( 256, min( 8192, (int) Settings::get( 'chunk_kb', 2048 ) ) ) * 1024;
		$state = Settings::state();
		$max   = (int) ( $state['connection']['data']['max_chunk'] ?? 0 );
		if ( $max > 0 ) {
			// Leave room for base64 (4/3 larger) so a chunk can always be resent encoded.
			$size = min( $size, self::supports_base64() ? (int) floor( $max * 0.74 ) : $max );
		}
		return $size;
	}

	/**
	 * Result code of the last failed chunk request, if it means "blocked".
	 *
	 * @var bool
	 */
	public static $last_blocking = false;

	/**
	 * Transient that remembers a firewall rejected binary chunks.
	 */
	const BASE64_FLAG = 'site_syncer_media_base64';

	/**
	 * Does the destination accept base64 chunks?
	 *
	 * @return bool
	 */
	public static function supports_base64() {
		static $probed = false;
		$state = Settings::state();
		$data  = $state['connection']['data'] ?? null;
		if ( is_array( $data ) && ! array_key_exists( 'features', $data ) && ! $probed ) {
			// Status cached by an older version: ask the destination once.
			$probed = true;
			$res    = Client::status();
			$data   = $res['ok'] ? $res['data'] : null;
		}
		if ( ! is_array( $data ) || ! array_key_exists( 'features', $data ) ) {
			return false;
		}
		return in_array( 'chunk_base64', (array) $data['features'], true );
	}

	/**
	 * Encoding to start with: base64 after a firewall rejected binary chunks.
	 *
	 * @return string raw|base64
	 */
	public static function initial_encoding() {
		return ( get_transient( self::BASE64_FLAG ) && self::supports_base64() ) ? 'base64' : 'raw';
	}

	/**
	 * Send one chunk.
	 *
	 * @param string $bytes    Raw bytes.
	 * @param array  $query    Query.
	 * @param string $encoding raw|base64.
	 * @return array Client result.
	 */
	private static function send_chunk( $bytes, array $query, $encoding ) {
		$timeout = max( 30, (int) Settings::get( 'timeout', 30 ) * 2 );
		if ( 'base64' === $encoding ) {
			$query['encoding'] = 'base64';
			return Client::post_raw( '/media/chunk', base64_encode( $bytes ), $query, $timeout ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return Client::post_raw( '/media/chunk', $bytes, $query, $timeout );
	}

	/**
	 * Upload one file (relative to uploads basedir).
	 *
	 * @param array $file path, size, sha256.
	 * @return true|string True or error message.
	 */
	public static function upload( array $file ) {
		$uploads = wp_upload_dir( null, false );
		$abs     = trailingslashit( $uploads['basedir'] ) . $file['path'];
		if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
			return 'Source file is missing: ' . $file['path'];
		}
		if ( hash_file( 'sha256', $abs ) !== $file['sha256'] ) {
			return 'Source file changed during upload: ' . $file['path'];
		}

		$chunk = self::chunk_size();
		$size  = (int) filesize( $abs );
		$total = max( 1, (int) ceil( $size / $chunk ) );
		$id    = wp_generate_uuid4();
		$fh    = fopen( $abs, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return 'Cannot open source file: ' . $file['path'];
		}

		self::$last_blocking = false;
		$encoding            = self::initial_encoding();
		try {
			for ( $i = 0; $i < $total; $i++ ) {
				$bytes = (string) fread( $fh, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$query = array(
					'upload' => $id,
					'path'   => $file['path'],
					'index'  => (string) $i,
					'total'  => (string) $total,
					'sha256' => $file['sha256'],
					'size'   => (string) $size,
				);
				$res = null;
				for ( $try = 0; $try < 3; $try++ ) {
					$res = self::send_chunk( $bytes, $query, $encoding );
					if ( $res['ok'] ) {
						break;
					}
					$code = (string) ( $res['error']['code'] ?? '' );
					// Only content filters (403/406) react to the bytes; 429 is a rate limit.
					if ( 'blocked_by_firewall' === $code && in_array( (int) $res['status'], array( 403, 406 ), true ) && 'raw' === $encoding && self::supports_base64() ) {
						// A WAF may have matched a pattern inside the binary data:
						// resend as base64 text, and keep doing so for a week.
						$encoding = 'base64';
						set_transient( self::BASE64_FLAG, 1, WEEK_IN_SECONDS );
						Logger::warning(
							'media',
							sprintf( 'The destination firewall rejected a binary chunk of %s (HTTP %d). Resending media as base64 from now on.', $file['path'], (int) $res['status'] ),
							array(
								'entity_type' => 'attachment',
								'result'      => 'base64_fallback',
							)
						);
						continue;
					}
					// Blocked or unreachable: more requests would only prolong a firewall block.
					if ( Client::is_blocking( $res ) || ! Client::is_retryable( $res ) ) {
						break;
					}
					sleep( 1 + $try );
				}
				if ( ! $res['ok'] ) {
					self::$last_blocking = Client::is_blocking( $res );
					return sprintf( 'Upload of %s failed at chunk %d/%d: %s', $file['path'], $i + 1, $total, $res['error']['message'] ?? 'unknown error' );
				}
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		Logger::info(
			'media',
			sprintf( 'Uploaded %s (%s%s).', $file['path'], size_format( $size ), 'base64' === $encoding ? ', base64' : '' ),
			array(
				'entity_type' => 'attachment',
				'result'      => 'uploaded',
			)
		);
		return true;
	}
}
