<?php
/**
 * PSR-4 style autoloader using WordPress file naming.
 *
 * SiteSyncer\Source\PayloadBuilder → includes/source/class-payload-builder.php
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Class autoloader.
 */
final class Autoloader {

	const PREFIX = 'SiteSyncer\\';

	/**
	 * Register with SPL.
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file.
	 *
	 * @param string $class Fully qualified class name.
	 */
	public static function load( $class ) {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}
		$relative = substr( $class, strlen( self::PREFIX ) );
		$parts    = explode( '\\', $relative );
		$name     = array_pop( $parts );
		$dirs     = array_map( array( __CLASS__, 'kebab' ), $parts );
		$file     = SITE_SYNCER_DIR . 'includes/' . ( $dirs ? implode( '/', $dirs ) . '/' : '' ) . 'class-' . self::kebab( $name ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * CamelCase → kebab-case.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function kebab( $name ) {
		return strtolower( preg_replace( '/(?<!^)[A-Z]/', '-$0', $name ) );
	}
}
