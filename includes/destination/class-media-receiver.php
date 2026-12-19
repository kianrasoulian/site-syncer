<?php
/**
 * Receives chunked media uploads pushed by the Source.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Media receiver.
 */
final class MediaReceiver {

	const TMP_DIR   = 'site-syncer-tmp';
	const MAX_FILE  = 2147483648;
	const MAX_CHUNK = 8388608;

	/** Extensions never written, whatever the MIME configuration says. */
	const DENY_EXT = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'pl', 'py', 'cgi', 'asp', 'aspx', 'jsp', 'sh', 'bash', 'exe', 'dll', 'bat', 'cmd', 'com', 'htaccess', 'htpasswd', 'shtml', 'ini', 'user.ini' );

	/**
	 * Largest chunk this server accepts.
	 *
	 * @return int
	 */
	public static function max_chunk() {
		$post_max = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$limit    = $post_max > 0 ? (int) floor( $post_max * 0.9 ) : self::MAX_CHUNK;
		return max( 262144, min( self::MAX_CHUNK, $limit ) );
	}

	/**
	 * Validate a relative upload path.
	 *
	 * @param string $path Path.
	 * @return string|\WP_Error Normalized path.
	 */
	public static function validate_path( $path ) {
		$path = (string) $path;
		if ( '' === $path || strlen( $path ) > 400 || false !== strpos( $path, "\0" ) || false !== strpos( $path, '\\' ) || ':' === substr( $path, 1, 1 ) || '/' === $path[0] || preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			return new \WP_Error( 'file_rejected', 'Invalid file path.' );
		}
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' === $seg || '.' === $seg || '..' === $seg || '.' === $seg[0] ) {
				return new \WP_Error( 'file_rejected', 'Invalid file path segment.' );
			}
		}
		if ( 0 === strpos( $path, self::TMP_DIR . '/' ) ) {
			return new \WP_Error( 'file_rejected', 'Reserved path.' );
		}
		$name  = basename( $path );
		$parts = explode( '.', strtolower( $name ) );
		array_shift( $parts );
		foreach ( $parts as $ext ) {
			if ( in_array( $ext, self::DENY_EXT, true ) ) {
				return new \WP_Error( 'file_rejected', sprintf( 'File type ".%s" is never accepted.', $ext ) );
			}
		}
		$type = wp_check_filetype( $name, get_allowed_mime_types() );
		if ( empty( $type['ext'] ) ) {
			return new \WP_Error( 'file_rejected', sprintf( 'File type of "%s" is not allowed on the destination (check allowed upload types, e.g. SVG support).', $name ) );
		}
		return $path;
	}

	/**
	 * Attachment that owns a file path, if any.
	 *
	 * @param string $path Relative path.
	 * @return int
	 */
	public static function local_owner( $path ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $path ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Temporary directory (protected).
	 *
	 * @return string
	 */
	private static function tmp_dir() {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . self::TMP_DIR;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Handle one chunk.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param Mapper           $mapper  Mapper.
	 * @return array{status:int,data:?array,error:?array}
	 */
	public static function handle( \WP_REST_Request $request, Mapper $mapper ) {
		$upload = (string) $request->get_param( 'upload' );
		$index  = (string) $request->get_param( 'index' );
		$total  = (string) $request->get_param( 'total' );
		$sha    = strtolower( (string) $request->get_param( 'sha256' ) );
		$size   = (string) $request->get_param( 'size' );
		$path   = self::validate_path( (string) $request->get_param( 'path' ) );

		if ( is_wp_error( $path ) ) {
			return self::err( 422, 'file_rejected', $path->get_error_message() );
		}
		if ( ! wp_is_uuid( $upload ) || ! ctype_digit( $index ) || ! ctype_digit( $total ) || ! ctype_digit( $size ) || ! preg_match( '/^[a-f0-9]{64}$/', $sha ) ) {
			return self::err( 400, 'invalid_payload', 'Invalid upload parameters.' );
		}
		$index = (int) $index;
		$total = (int) $total;
		$size  = (int) $size;
		if ( $total < 1 || $total > 100000 || $index >= $total || $size > self::MAX_FILE ) {
			return self::err( 400, 'invalid_payload', 'Upload parameters out of range.' );
		}
		$body = $request->get_body();
		if ( strlen( $body ) > self::max_chunk() ) {
			return self::err( 413, 'payload_too_large', 'Chunk too large.' );
		}
		// Chunks may be sent as base64 text: some web application firewalls
		// reject binary request bodies that happen to match attack patterns.
		$encoding = (string) $request->get_param( 'encoding' );
		if ( 'base64' === $encoding ) {
			$body = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $body ) {
				return self::err( 400, 'invalid_payload', 'Chunk is not valid base64.' );
			}
		} elseif ( '' !== $encoding && 'raw' !== $encoding ) {
			return self::err( 400, 'invalid_payload', 'Unknown chunk encoding.' );
		}

		$dir = self::tmp_dir() . '/' . $upload;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		file_put_contents( $dir . '/' . $index . '.part', $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$parts = glob( $dir . '/*.part' );
		if ( count( (array) $parts ) < $total ) {
			return array(
				'status' => 200,
				'data'   => array( 'status' => 'partial' ),
				'error'  => null,
			);
		}

		// Assemble.
		$assembled = $dir . '/assembled';
		$out       = fopen( $assembled, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		for ( $i = 0; $i < $total; $i++ ) {
			$part = $dir . '/' . $i . '.part';
			if ( ! is_file( $part ) ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				self::rmdir( $dir );
				return self::err( 400, 'invalid_payload', 'Missing chunk ' . $i . '.' );
			}
			$in = fopen( $part, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			stream_copy_to_stream( $in, $out );
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( (int) filesize( $assembled ) !== $size || ! hash_equals( $sha, (string) hash_file( 'sha256', $assembled ) ) ) {
			self::rmdir( $dir );
			return self::err( 422, 'checksum_mismatch', 'Uploaded file failed size/SHA-256 verification.' );
		}

		$check = wp_check_filetype_and_ext( $assembled, basename( $path ), get_allowed_mime_types() );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			self::rmdir( $dir );
			return self::err( 422, 'file_rejected', sprintf( 'Content of "%s" does not match an allowed file type.', basename( $path ) ) );
		}

		$uploads = wp_upload_dir( null, false );
		$target  = trailingslashit( $uploads['basedir'] ) . $path;
		if ( is_file( $target ) ) {
			$owner = self::local_owner( $path );
			if ( $owner && ! $mapper->by_local( 'post', $owner ) ) {
				self::rmdir( $dir );
				return self::err( 409, 'file_collision', sprintf( 'Destination-only attachment #%d already uses this file.', $owner ) );
			}
		}
		wp_mkdir_p( dirname( $target ) );
		if ( ! @rename( $assembled, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @copy( $assembled, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				self::rmdir( $dir );
				return self::err( 500, 'write_failed', 'Could not write the file into the uploads directory.' );
			}
		}
		$stat = stat( dirname( $target ) );
		$mode = $stat ? ( $stat['mode'] & 0000666 ) : 0;
		self::fs()->chmod( $target, $mode ? $mode : 0644 );
		self::rmdir( $dir );

		return array(
			'status' => 200,
			'data'   => array(
				'status' => 'complete',
				'path'   => $path,
			),
			'error'  => null,
		);
	}

	/**
	 * Error result.
	 *
	 * @param int    $status  HTTP.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @return array
	 */
	private static function err( $status, $code, $message ) {
		Logger::error(
			'media',
			$message,
			array(
				'entity_type' => 'attachment',
				'result'      => $code,
			)
		);
		return array(
			'status' => $status,
			'data'   => null,
			'error'  => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}

	/**
	 * Remove a temp directory.
	 *
	 * @param string $dir Directory.
	 */
	private static function rmdir( $dir ) {
		$base = self::tmp_dir() . '/';
		// Only ever delete an upload folder inside the plugin's temp directory.
		if ( 0 !== strpos( (string) $dir, $base ) || strlen( (string) $dir ) <= strlen( $base ) || ! is_dir( $dir ) ) {
			return;
		}
		self::fs()->rmdir( $dir, true );
	}

	/**
	 * Direct filesystem access for the plugin's own temp and upload files.
	 *
	 * The REST request runs without user credentials, so the direct method is used.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	private static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new \WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/**
	 * Remove abandoned uploads older than 24 h.
	 */
	public static function cleanup() {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( $uploads['basedir'] ) . self::TMP_DIR;
		foreach ( (array) glob( $base . '/*', GLOB_ONLYDIR ) as $dir ) {
			if ( filemtime( $dir ) < time() - DAY_IN_SECONDS ) {
				self::rmdir( $dir );
			}
		}
	}
}
