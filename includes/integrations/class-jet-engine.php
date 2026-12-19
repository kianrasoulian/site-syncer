<?php
/**
 * JetEngine integration: tokenizes IDs in media, gallery and posts fields
 * (including inside repeaters) for post and term meta boxes.
 *
 * JetEngine post type / taxonomy / meta box definitions themselves must exist
 * on the Destination (export/import them in JetEngine).
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Integrations;

use SiteSyncer\Source\RefCollector;

defined( 'ABSPATH' ) || exit;

/**
 * JetEngine.
 */
final class JetEngine extends Integration {

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'jet-engine';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name() {
		return 'JetEngine';
	}

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return function_exists( 'jet_engine' );
	}

	/**
	 * Source hooks.
	 */
	public function register_source() {
		add_filter( 'site_syncer_post_meta', array( $this, 'post_meta' ), 20, 3 );
		add_filter( 'site_syncer_term_payload', array( $this, 'term_payload' ), 20, 3 );
	}

	/**
	 * Field definitions for an object (post type or taxonomy), by name.
	 *
	 * @param string $object Object name.
	 * @return array<string,array>
	 */
	private function fields( $object ) {
		$out = array();
		try {
			$engine = jet_engine();
			if ( ! $engine || empty( $engine->meta_boxes ) ) {
				return $out;
			}
			$list = (array) $engine->meta_boxes->get_meta_fields_for_object( $object );
			foreach ( $list as $field ) {
				if ( is_array( $field ) && ! empty( $field['name'] ) ) {
					$out[ $field['name'] ] = $field;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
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
		return $this->tokenize_meta( $meta, $this->fields( $post->post_type ), $refs );
	}

	/**
	 * Term definition meta.
	 *
	 * @param array        $def  Definition.
	 * @param \WP_Term     $term Term.
	 * @param RefCollector $refs Refs.
	 * @return array
	 */
	public function term_payload( $def, $term, $refs ) {
		if ( ! empty( $def['meta'] ) ) {
			$def['meta'] = $this->tokenize_meta( (array) $def['meta'], $this->fields( $term->taxonomy ), $refs );
		}
		return $def;
	}

	/**
	 * Tokenize meta values by field definition.
	 *
	 * @param array        $meta   key => values.
	 * @param array        $fields name => def.
	 * @param RefCollector $refs   Refs.
	 * @return array
	 */
	private function tokenize_meta( array $meta, array $fields, RefCollector $refs ) {
		foreach ( $fields as $name => $field ) {
			if ( ! isset( $meta[ $name ] ) ) {
				continue;
			}
			foreach ( (array) $meta[ $name ] as $i => $value ) {
				$meta[ $name ][ $i ] = $this->value( $value, $field, $refs );
			}
		}
		return $meta;
	}

	/**
	 * Tokenize one field value.
	 *
	 * @param mixed        $value Value.
	 * @param array        $field Field def.
	 * @param RefCollector $refs  Refs.
	 * @return mixed
	 */
	private function value( $value, array $field, RefCollector $refs ) {
		$type = (string) ( $field['type'] ?? '' );
		switch ( $type ) {
			case 'media':
				if ( is_array( $value ) && isset( $value['id'] ) ) {
					$t           = $refs->post( (int) $value['id'], true );
					$value['id'] = $t ? $t : $value['id'];
					return $value;
				}
				return is_numeric( $value ) ? ( $refs->post( (int) $value, true ) ?? $value ) : $value;

			case 'gallery':
				if ( is_array( $value ) ) {
					foreach ( $value as $k => $item ) {
						if ( is_array( $item ) && isset( $item['id'] ) ) {
							$t                   = $refs->post( (int) $item['id'], true );
							$value[ $k ]['id']   = $t ? $t : $item['id'];
						} elseif ( is_numeric( $item ) ) {
							$value[ $k ] = $refs->post( (int) $item, true ) ?? $item;
						}
					}
					return $value;
				}
				if ( is_string( $value ) && preg_match( '/^\s*\d+(\s*,\s*\d+)*\s*$/', $value ) ) {
					$parts = array();
					foreach ( explode( ',', $value ) as $id ) {
						$parts[] = (string) ( $refs->post( (int) trim( $id ), true ) ?? trim( $id ) );
					}
					return implode( ',', $parts );
				}
				return $value;

			case 'posts':
				return $refs->tokenize_id_list( $value, 'post' );

			case 'repeater':
				$sub = array();
				foreach ( (array) ( $field['repeater-fields'] ?? array() ) as $sf ) {
					if ( is_array( $sf ) && ! empty( $sf['name'] ) ) {
						$sub[ $sf['name'] ] = $sf;
					}
				}
				if ( ! is_array( $value ) || ! $sub ) {
					return $value;
				}
				foreach ( $value as $row_key => $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					foreach ( $sub as $sname => $sdef ) {
						if ( isset( $row[ $sname ] ) ) {
							$value[ $row_key ][ $sname ] = $this->value( $row[ $sname ], $sdef, $refs );
						}
					}
				}
				return $value;
		}
		return $value;
	}
}
