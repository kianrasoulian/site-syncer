<?php
/**
 * Runtime context flags.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Context: suppresses outgoing event capture while incoming events are applied.
 */
final class Context {

	/**
	 * Nesting depth of apply operations.
	 *
	 * @var int
	 */
	private static $applying = 0;

	/**
	 * Run a callback in "applying" mode.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public static function applying( callable $callback ) {
		++self::$applying;
		try {
			return $callback();
		} finally {
			--self::$applying;
		}
	}

	/**
	 * Is an incoming event being applied.
	 *
	 * @return bool
	 */
	public static function is_applying() {
		return self::$applying > 0;
	}
}
