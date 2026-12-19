<?php
/**
 * Base class for optional plugin integrations.
 *
 * An integration registers itself only when its plugin is active. Third
 * parties can add their own via the `site_syncer_register_integrations` filter.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Integration.
 */
abstract class Integration {

	/**
	 * Identifier.
	 *
	 * @return string
	 */
	abstract public function id();

	/**
	 * Human name.
	 *
	 * @return string
	 */
	abstract public function name();

	/**
	 * Is the integrated plugin active.
	 *
	 * @return bool
	 */
	abstract public function is_active();

	/**
	 * Hooks on the Source.
	 */
	public function register_source() {
	}

	/**
	 * Hooks on the Destination.
	 */
	public function register_destination() {
	}
}
