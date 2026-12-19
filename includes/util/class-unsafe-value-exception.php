<?php
/**
 * Thrown when a value cannot be synchronized safely.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Unsafe value.
 */
class UnsafeValueException extends \RuntimeException {
}
