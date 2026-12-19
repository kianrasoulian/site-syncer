<?php
/**
 * Decides which metadata keys are synchronized.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Util;

use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Meta filter.
 */
final class MetaFilter {

	/**
	 * Compiled regex per object type.
	 *
	 * @var array<string,string>
	 */
	private static $compiled = array();

	/**
	 * Default exclusion patterns (glob syntax, case-insensitive).
	 *
	 * @param string $object_type post|term|comment.
	 * @return string[]
	 */
	public static function default_patterns( $object_type ) {
		$common = array(
			// Internal sync bookkeeping.
			'_site_syncer_*',
			'_site_syncer_*',
			// Locks, sessions, secrets, nonces.
			'_edit_lock',
			'_edit_last',
			'*session*',
			'*password*',
			'*passwd*',
			'*_token',
			'*_token_*',
			'*nonce*',
			'*secret*',
			'*api_key*',
			// Transients and caches.
			'_transient_*',
			'_site_transient_*',
			'*_cache',
			'*_cache_*',
			'_oembed_*',
			// Pings.
			'_encloseme',
			'_pingme',
			'_trackbackme',
			// Known plugin caches/temporary values.
			'_elementor_css',
			'_elementor_element_cache',
			'_elementor_page_assets',
			'litespeed*',
			'_litespeed*',
			'rank_math_analytic_object_id',
			'rank_math_internal_links_processed',
			'wpml_media_processed',
			'_wpml_word_count',
			'_wpml_location_migration_done',
			'_last_translation_edit_mode',
		);
		if ( 'post' === $object_type ) {
			// Handled explicitly by the attachment payload.
			$common[] = '_wp_attached_file';
			$common[] = '_wp_attachment_metadata';
		}
		if ( 'comment' === $object_type ) {
			$common[] = 'akismet_*';
		}
		return $common;
	}

	/**
	 * Is a meta key excluded.
	 *
	 * @param string $key         Meta key.
	 * @param string $object_type post|term|comment.
	 * @return bool
	 */
	public static function is_excluded( $key, $object_type = 'post' ) {
		if ( ! isset( self::$compiled[ $object_type ] ) ) {
			$patterns = array_merge( self::default_patterns( $object_type ), Settings::extra_meta_patterns() );
			$patterns = (array) apply_filters( 'site_syncer_excluded_meta_patterns', $patterns, $object_type );
			$parts    = array();
			foreach ( $patterns as $p ) {
				$parts[] = str_replace( '\*', '.*', preg_quote( (string) $p, '/' ) );
			}
			self::$compiled[ $object_type ] = $parts ? '/^(?:' . implode( '|', $parts ) . ')$/i' : '/^$/';
		}
		return (bool) preg_match( self::$compiled[ $object_type ], (string) $key );
	}

	/**
	 * Reset compiled cache (after settings change).
	 */
	public static function reset() {
		self::$compiled = array();
	}
}
