<?php
/**
 * Plugin Name:       Site Syncer
 * Description:       One-way, event-driven content synchronization from a Source WordPress site to an independent Destination mirror.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Kian Rasoulian
 * Author URI:        https://github.com/kianrasoulian
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       site-syncer
 *
 * @package SiteSyncer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITE_SYNCER_VERSION', '1.0.2' );
define( 'SITE_SYNCER_DB_VERSION', 2 );
define( 'SITE_SYNCER_PROTOCOL', 'SITESYNCER1' );
define( 'SITE_SYNCER_FILE', __FILE__ );
define( 'SITE_SYNCER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_SYNCER_URL', plugin_dir_url( __FILE__ ) );

require_once SITE_SYNCER_DIR . 'includes/class-autoloader.php';
\SiteSyncer\Autoloader::register();

register_activation_hook( __FILE__, array( '\SiteSyncer\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\SiteSyncer\Installer', 'deactivate' ) );

\SiteSyncer\Plugin::instance()->boot();
