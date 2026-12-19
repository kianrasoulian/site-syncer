<?php
/**
 * Writes synchronized metadata on the Destination.
 *
 * Only keys delivered by the Source are touched; keys removed on the Source
 * are removed here. Destination-only keys are never modified.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

defined( 'ABSPATH' ) || exit;

/**
 * Meta writer.
 */
final class MetaWriter {

	const KEYS = '_site_syncer_synced_keys';

	/**
	 * Sync meta.
	 *
	 * @param string   $type     post|term|comment.
	 * @param int      $id       Local ID.
	 * @param array    $meta     key => list of values (tokenized).
	 * @param Resolver $resolver Resolver.
	 * @param string[] $zero_drop Keys removed when they resolve to 0.
	 */
	public static function sync( $type, $id, array $meta, Resolver $resolver, array $zero_drop = array( '_thumbnail_id' ) ) {
		$prev = get_metadata( $type, $id, self::KEYS, true );
		$prev = is_array( $prev ) ? $prev : array();
		$keys = array();

		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( '' === $key || 0 === strpos( $key, '_site_syncer_' ) || 0 === strpos( $key, Mapper::META_SOURCE_ID ) || Mapper::META_SOURCE_SITE === $key ) {
				continue;
			}
			$values = array_values( (array) $resolver->resolve( (array) $values ) );
			if ( in_array( $key, $zero_drop, true ) ) {
				$values = array_values(
					array_filter(
						$values,
						function ( $v ) {
							return ! empty( $v );
						}
					)
				);
				if ( ! $values ) {
					delete_metadata( $type, $id, $key );
					continue;
				}
			}
			$keys[]  = $key;
			$current = get_metadata( $type, $id, $key, false );
			if ( self::normalize( $current ) === self::normalize( $values ) ) {
				continue;
			}
			delete_metadata( $type, $id, $key );
			foreach ( $values as $v ) {
				add_metadata( $type, $id, $key, wp_slash( $v ) );
			}
		}

		foreach ( array_diff( $prev, $keys ) as $gone ) {
			delete_metadata( $type, $id, $gone );
		}
		update_metadata( $type, $id, self::KEYS, $keys );
	}

	/**
	 * Comparable representation (scalars as strings).
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function normalize( $v ) {
		$cast = function ( $x ) use ( &$cast ) {
			if ( is_array( $x ) ) {
				return array_map( $cast, $x );
			}
			if ( is_bool( $x ) ) {
				return $x ? '1' : '';
			}
			return is_scalar( $x ) ? (string) $x : $x;
		};
		return (string) wp_json_encode( $cast( $v ) );
	}
}
