<?php
/**
 * Settings access with wp-config.php constant overrides.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
final class Settings {

	const OPTION = 'site_syncer_settings';
	const SECRET = 'site_syncer_secret';
	const STATE  = 'site_syncer_state';

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'role'                    => 'none',
			// Source.
			'destination_url'         => '',
			'timeout'                 => 30,
			'batch_size'              => 10,
			'chunk_kb'                => 2048,
			'retry_base'              => 60,
			'retry_max'               => 21600,
			'max_attempts'            => 5,
			'interval_minutes'        => 5,
			'post_types'              => array(),
			'sync_comments'           => 1,
			'sync_media'              => 1,
			'sync_structure'          => 1,
			'reconcile_daily'         => 0,
			'reconcile_hour'          => 3,
			'excluded_meta'           => '',
			'insecure_ssl'            => 0,
			// Destination.
			'receiving'               => 1,
			'import_user'             => 0,
			'adopt_existing'          => 0,
			'allow_reconcile_request' => 1,
			// Common.
			'log_retention_days'      => 30,
			'delete_on_uninstall'     => 0,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Save settings (merged).
	 *
	 * @param array $values Values.
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		unset( $all['secret'] );
		update_option( self::OPTION, $all, true );
		self::$cache = null;
	}

	/**
	 * Flush runtime cache.
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Current role.
	 *
	 * @return string source|destination|none
	 */
	public static function role() {
		$role = defined( 'SITE_SYNCER_ROLE' ) ? (string) SITE_SYNCER_ROLE : (string) self::get( 'role', 'none' );
		return in_array( $role, array( 'source', 'destination' ), true ) ? $role : 'none';
	}

	/**
	 * Role is locked by a constant.
	 *
	 * @return bool
	 */
	public static function role_locked() {
		return defined( 'SITE_SYNCER_ROLE' );
	}

	/**
	 * Is Source.
	 *
	 * @return bool
	 */
	public static function is_source() {
		return 'source' === self::role();
	}

	/**
	 * Is Destination.
	 *
	 * @return bool
	 */
	public static function is_destination() {
		return 'destination' === self::role();
	}

	/**
	 * This installation's UUID.
	 *
	 * @return string
	 */
	public static function site_uuid() {
		$uuid = get_option( 'site_syncer_site_uuid' );
		if ( ! $uuid ) {
			$uuid = wp_generate_uuid4();
			update_option( 'site_syncer_site_uuid', $uuid, false );
		}
		return $uuid;
	}

	/**
	 * Destination base URL (no trailing slash).
	 *
	 * @return string
	 */
	public static function destination_url() {
		$url = defined( 'SITE_SYNCER_DESTINATION_URL' ) ? (string) SITE_SYNCER_DESTINATION_URL : (string) self::get( 'destination_url', '' );
		return untrailingslashit( $url );
	}

	/**
	 * Shared secret (plain).
	 *
	 * @return string
	 */
	public static function secret() {
		if ( defined( 'SITE_SYNCER_SHARED_SECRET' ) && SITE_SYNCER_SHARED_SECRET ) {
			return (string) SITE_SYNCER_SHARED_SECRET;
		}
		$stored = get_option( self::SECRET, '' );
		return $stored ? Crypto::decrypt( $stored ) : '';
	}

	/**
	 * Secret defined by constant.
	 *
	 * @return bool
	 */
	public static function secret_locked() {
		return defined( 'SITE_SYNCER_SHARED_SECRET' ) && SITE_SYNCER_SHARED_SECRET;
	}

	/**
	 * Store the secret encrypted, not autoloaded.
	 *
	 * @param string $secret Secret.
	 */
	public static function set_secret( $secret ) {
		update_option( self::SECRET, Crypto::encrypt( (string) $secret ), false );
	}

	/**
	 * Generate a new random secret (64 hex chars, 256 bits).
	 *
	 * @return string
	 */
	public static function generate_secret() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Non-reversible fingerprint to compare secrets across sites.
	 *
	 * @return string
	 */
	public static function secret_fingerprint() {
		$s = self::secret();
		return $s ? strtoupper( substr( hash( 'sha256', 'site-syncer-fp:' . $s ), 0, 12 ) ) : '';
	}

	/**
	 * Allowed to disable TLS verification (local environment only).
	 *
	 * @return bool
	 */
	public static function insecure_ssl() {
		return 'local' === wp_get_environment_type() && (bool) self::get( 'insecure_ssl' );
	}

	/**
	 * Post types that are never synchronized.
	 *
	 * @return string[]
	 */
	public static function never_post_types() {
		return array(
			'revision',
			'customize_changeset',
			'oembed_cache',
			'user_request',
			'wp_global_styles',
			'wp_template',
			'wp_template_part',
			'wp_font_family',
			'wp_font_face',
			'custom_css',
			'acf-field-group',
			'acf-field',
			'acf-post-type',
			'acf-taxonomy',
			'acf-ui-options-page',
			'scheduled-action',
			'shop_order',
			'shop_order_refund',
		);
	}

	/**
	 * Candidate post types for the settings screen.
	 *
	 * @return string[]
	 */
	public static function candidate_post_types() {
		$types = get_post_types( array( 'show_ui' => true ), 'names' );
		$types = array_diff( array_values( $types ), self::never_post_types(), array( 'attachment', 'nav_menu_item' ) );
		sort( $types );
		return $types;
	}

	/**
	 * Post types to synchronize.
	 *
	 * @return string[]
	 */
	public static function syncable_post_types() {
		$selected = (array) self::get( 'post_types', array() );
		$types    = $selected ? array_values( array_intersect( $selected, self::candidate_post_types() ) ) : self::candidate_post_types();
		if ( self::get( 'sync_media' ) ) {
			$types[] = 'attachment';
		}
		if ( self::get( 'sync_structure' ) ) {
			$types[] = 'nav_menu_item';
		}
		$types = array_values( array_unique( $types ) );
		return (array) apply_filters( 'site_syncer_syncable_post_types', $types );
	}

	/**
	 * Is a post type syncable.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function is_syncable_post_type( $type ) {
		return in_array( $type, self::syncable_post_types(), true );
	}

	/**
	 * Taxonomies to synchronize.
	 *
	 * @return string[]
	 */
	public static function syncable_taxonomies() {
		$tax = array();
		foreach ( self::syncable_post_types() as $type ) {
			$tax = array_merge( $tax, get_object_taxonomies( $type, 'names' ) );
		}
		if ( self::get( 'sync_structure' ) ) {
			$tax[] = 'nav_menu';
		}
		$tax = array_diff( array_unique( $tax ), array( 'wp_theme', 'wp_template_part_area', 'link_category' ) );
		return (array) apply_filters( 'site_syncer_syncable_taxonomies', array_values( $tax ) );
	}

	/**
	 * Is taxonomy syncable.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function is_syncable_taxonomy( $taxonomy ) {
		return in_array( $taxonomy, self::syncable_taxonomies(), true );
	}

	/**
	 * Admin-configured extra meta exclusion patterns.
	 *
	 * @return string[]
	 */
	public static function extra_meta_patterns() {
		$lines = preg_split( '/[\r\n]+/', (string) self::get( 'excluded_meta', '' ) );
		return array_values( array_filter( array_map( 'trim', $lines ) ) );
	}

	/**
	 * Runtime state (status, timestamps).
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Merge into runtime state.
	 *
	 * @param array $values Values.
	 */
	public static function set_state( array $values ) {
		update_option( self::STATE, array_merge( self::state(), $values ), false );
	}
}
