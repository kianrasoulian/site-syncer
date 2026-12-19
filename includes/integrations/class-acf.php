<?php
/**
 * Advanced Custom Fields integration: tokenizes IDs in relational fields
 * (image, file, gallery, relationship, post object, page link, taxonomy),
 * including repeater / flexible content sub-fields.
 *
 * ACF field groups must exist on the Destination (sync via ACF JSON/export).
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Integrations;

use SiteSyncer\Source\RefCollector;

defined( 'ABSPATH' ) || exit;

/**
 * ACF.
 */
final class Acf extends Integration {

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'acf';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name() {
		return 'Advanced Custom Fields';
	}

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return function_exists( 'acf_get_field' );
	}

	/**
	 * Source hooks.
	 */
	public function register_source() {
		add_filter( 'site_syncer_post_meta', array( $this, 'post_meta' ), 30, 3 );
		add_filter( 'site_syncer_term_payload', array( $this, 'term_payload' ), 30, 3 );
	}

	/**
	 * Post meta.
	 *
	 * @param array        $meta Meta.
	 * @param \WP_Post     $post Post.
	 * @param RefCollector $refs Refs.
	 * @return array
	 */
	public function post_meta( $meta, $post, $refs ) {
		return $this->tokenize( (array) $meta, $refs );
	}

	/**
	 * Term definition.
	 *
	 * @param array        $def  Def.
	 * @param \WP_Term     $term Term.
	 * @param RefCollector $refs Refs.
	 * @return array
	 */
	public function term_payload( $def, $term, $refs ) {
		if ( ! empty( $def['meta'] ) ) {
			$def['meta'] = $this->tokenize( (array) $def['meta'], $refs );
		}
		return $def;
	}

	/**
	 * Tokenize every ACF value identified by its "_name" → field_key reference.
	 *
	 * @param array        $meta Meta.
	 * @param RefCollector $refs Refs.
	 * @return array
	 */
	private function tokenize( array $meta, RefCollector $refs ) {
		foreach ( $meta as $key => $values ) {
			if ( '' === $key || '_' === $key[0] ) {
				continue;
			}
			$ref = $meta[ '_' . $key ][0] ?? null;
			if ( ! is_string( $ref ) || 0 !== strpos( $ref, 'field_' ) ) {
				continue;
			}
			$field = acf_get_field( $ref );
			if ( ! is_array( $field ) ) {
				continue;
			}
			foreach ( (array) $values as $i => $v ) {
				$meta[ $key ][ $i ] = $this->value( $v, (string) $field['type'], $refs );
			}
		}
		return $meta;
	}

	/**
	 * Tokenize a value by field type.
	 *
	 * @param mixed        $v    Value.
	 * @param string       $type Field type.
	 * @param RefCollector $refs Refs.
	 * @return mixed
	 */
	private function value( $v, $type, RefCollector $refs ) {
		switch ( $type ) {
			case 'image':
			case 'file':
				return is_numeric( $v ) ? ( $refs->post( (int) $v, true ) ?? $v ) : $v;
			case 'gallery':
				if ( is_array( $v ) ) {
					foreach ( $v as $k => $id ) {
						$v[ $k ] = is_numeric( $id ) ? ( $refs->post( (int) $id, true ) ?? $id ) : $id;
					}
				}
				return $v;
			case 'relationship':
			case 'post_object':
			case 'page_link':
				return $refs->tokenize_id_list( $v, 'post' );
			case 'taxonomy':
				return $refs->tokenize_id_list( $v, 'term' );
		}
		return $v;
	}
}
