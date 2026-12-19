<?php
/**
 * Database installation and upgrades.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
final class Installer {

	/**
	 * Table names keyed by short name.
	 *
	 * @return array<string,string>
	 */
	public static function tables() {
		global $wpdb;
		$p = $wpdb->prefix . 'site_syncer_';
		return array(
			'queue'    => $p . 'queue',
			'map'      => $p . 'map',
			'received' => $p . 'received',
			'nonces'   => $p . 'nonces',
			'log'      => $p . 'log',
		);
	}

	/**
	 * Get one table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( $name ) {
		$t = self::tables();
		return $t[ $name ];
	}

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::install();
		if ( ! get_option( 'site_syncer_site_uuid' ) ) {
			add_option( 'site_syncer_site_uuid', wp_generate_uuid4(), '', false );
		}
		if ( false === get_option( 'site_syncer_settings' ) ) {
			add_option( 'site_syncer_settings', Settings::defaults(), '', true );
		}
	}

	/**
	 * Deactivation hook: remove scheduled jobs, keep data.
	 */
	public static function deactivate() {
		Scheduler::unschedule_all();
		delete_option( 'site_syncer_dispatch_lock' );
	}

	/**
	 * Run upgrades when the schema version changed.
	 */
	public static function maybe_upgrade() {
		$from = (int) get_option( 'site_syncer_db_version', 0 );
		if ( $from < SITE_SYNCER_DB_VERSION ) {
			self::install();
			if ( $from > 0 && $from < 2 ) {
				// 1.0.1: automatic attempts default 20 -> 5, then manual retry.
				$s = get_option( 'site_syncer_settings' );
				if ( is_array( $s ) && 20 === (int) ( $s['max_attempts'] ?? 0 ) ) {
					$s['max_attempts'] = 5;
					update_option( 'site_syncer_settings', $s );
					Settings::flush();
				}
			}
		}
	}

	/**
	 * Create or update tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = self::tables();

		$sql = array();

		$sql[] = "CREATE TABLE {$t['queue']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_uuid char(36) NOT NULL,
  event_type varchar(20) NOT NULL,
  entity_type varchar(20) NOT NULL,
  entity_id bigint(20) unsigned NOT NULL DEFAULT 0,
  entity_key varchar(191) NOT NULL DEFAULT '',
  priority tinyint(3) unsigned NOT NULL DEFAULT 50,
  status varchar(20) NOT NULL DEFAULT 'pending',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  dep_waits int(10) unsigned NOT NULL DEFAULT 0,
  claim_token varchar(32) NOT NULL DEFAULT '',
  locked_until datetime NULL DEFAULT NULL,
  next_attempt_at datetime NOT NULL,
  payload longtext NULL,
  last_error text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  sent_at datetime NULL DEFAULT NULL,
  acked_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_uuid (event_uuid),
  KEY status_next (status,next_attempt_at,priority),
  KEY entity (entity_type,entity_id,status),
  KEY claim (claim_token)
) $c;";

		$sql[] = "CREATE TABLE {$t['map']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entity_type varchar(20) NOT NULL,
  source_site char(36) NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  local_id bigint(20) unsigned NOT NULL,
  subtype varchar(191) NOT NULL DEFAULT '',
  source_version bigint(20) unsigned NOT NULL DEFAULT 0,
  content_hash char(40) NOT NULL DEFAULT '',
  local_modified datetime NULL DEFAULT NULL,
  is_stub tinyint(1) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source (entity_type,source_site,source_id),
  KEY local (entity_type,local_id)
) $c;";

		$sql[] = "CREATE TABLE {$t['received']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_uuid char(36) NOT NULL,
  event_type varchar(20) NOT NULL,
  entity_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  entity_key varchar(191) NOT NULL DEFAULT '',
  status varchar(30) NOT NULL,
  local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  deliveries int(10) unsigned NOT NULL DEFAULT 1,
  result text NULL,
  received_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_uuid (event_uuid),
  KEY received_at (received_at),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE {$t['nonces']} (
  nonce char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (nonce),
  KEY created_at (created_at)
) $c;";

		$sql[] = "CREATE TABLE {$t['log']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  level varchar(10) NOT NULL,
  operation varchar(40) NOT NULL DEFAULT '',
  entity_type varchar(20) NOT NULL DEFAULT '',
  entity_id bigint(20) unsigned NOT NULL DEFAULT 0,
  local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  result varchar(30) NOT NULL DEFAULT '',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  event_uuid char(36) NOT NULL DEFAULT '',
  message text NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY level (level),
  KEY entity (entity_type,entity_id)
) $c;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
		update_option( 'site_syncer_db_version', SITE_SYNCER_DB_VERSION, true );
	}

	/**
	 * Drop all plugin tables and options (uninstall).
	 */
	public static function uninstall() {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		foreach ( array( 'site_syncer_settings', 'site_syncer_secret', 'site_syncer_site_uuid', 'site_syncer_db_version', 'site_syncer_state', 'site_syncer_reconcile', 'site_syncer_dispatch_lock', 'site_syncer_api_style' ) as $opt ) {
			delete_option( $opt );
		}
	}
}
