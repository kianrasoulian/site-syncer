<?php
/**
 * Uninstall: removes plugin tables and options only when the administrator
 * enabled "Delete data on uninstall". Content and media are never removed.
 *
 * @package SiteSyncer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$site_syncer_settings = get_option( 'site_syncer_settings', array() );
if ( empty( $site_syncer_settings['delete_on_uninstall'] ) ) {
	return;
}

define( 'SITE_SYNCER_DIR', plugin_dir_path( __FILE__ ) );
require_once SITE_SYNCER_DIR . 'includes/class-autoloader.php';
\SiteSyncer\Autoloader::register();
\SiteSyncer\Scheduler::unschedule_all();
\SiteSyncer\Installer::uninstall();
