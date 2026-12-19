<?php
/**
 * Elementor / Elementor Pro integration.
 *
 * Source: tokenizes attachment/template IDs inside _elementor_data,
 * _elementor_page_settings and theme-builder conditions; syncs the active kit.
 * Destination: purges generated CSS and rebuilds theme-builder conditions.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Integrations;

use SiteSyncer\Settings;
use SiteSyncer\Source\RefCollector;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor.
 */
final class Elementor extends Integration {

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'elementor';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name() {
		return 'Elementor';
	}

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'ELEMENTOR_VERSION' );
	}

	/**
	 * Source hooks.
	 */
	public function register_source() {
		add_filter( 'site_syncer_post_meta', array( $this, 'tokenize_meta' ), 10, 3 );
		add_filter( 'site_syncer_structure_options', array( $this, 'structure_options' ) );
		add_filter( 'site_syncer_setting_value', array( $this, 'setting_value' ), 10, 3 );
		add_filter( 'site_syncer_post_payload', array( $this, 'flag_active_kit' ), 10, 2 );
	}

	/**
	 * Mark the payload of the Source's active kit.
	 *
	 * The Destination then activates the synchronized kit even when the
	 * elementor_active_kit option itself never changed on the Source (for
	 * example because it was created before Site Syncer was installed).
	 *
	 * @param array    $payload Payload.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public function flag_active_kit( $payload, $post ) {
		if ( Settings::get( 'sync_structure' ) && (int) get_option( 'elementor_active_kit' ) === (int) $post->ID ) {
			$payload['elementor_active_kit'] = true;
		}
		return $payload;
	}

	/**
	 * Destination hooks.
	 */
	public function register_destination() {
		add_filter( 'site_syncer_destination_allowed_options', array( $this, 'structure_options' ) );
		add_action( 'site_syncer_after_apply_post', array( $this, 'after_apply_post' ), 10, 2 );
		add_action( 'site_syncer_after_apply_setting', array( $this, 'after_apply_setting' ), 10, 2 );
	}

	/**
	 * Add the active kit option.
	 *
	 * @param string[] $options Options.
	 * @return string[]
	 */
	public function structure_options( $options ) {
		$options[] = 'elementor_active_kit';
		return $options;
	}

	/**
	 * Setting value for the kit.
	 *
	 * @param mixed        $value Value.
	 * @param string       $key   Key.
	 * @param RefCollector $refs  Refs.
	 * @return mixed
	 */
	public function setting_value( $value, $key, $refs ) {
		if ( 'elementor_active_kit' !== $key ) {
			return $value;
		}
		$kit = (int) get_option( 'elementor_active_kit' );
		$t   = $kit ? $refs->post( $kit, false ) : null;
		return $t ? $t : 0;
	}

	/**
	 * Tokenize Elementor meta.
	 *
	 * @param array        $meta Meta.
	 * @param \WP_Post     $post Post.
	 * @param RefCollector $refs Refs.
	 * @return array
	 */
	public function tokenize_meta( $meta, $post, $refs ) {
		if ( isset( $meta['_elementor_data'][0] ) && is_string( $meta['_elementor_data'][0] ) ) {
			$data = json_decode( $meta['_elementor_data'][0], true );
			if ( is_array( $data ) ) {
				$meta['_elementor_data'][0] = wp_json_encode( $this->walk( $data, $refs ) );
			}
		}
		if ( isset( $meta['_elementor_page_settings'][0] ) && is_array( $meta['_elementor_page_settings'][0] ) ) {
			$meta['_elementor_page_settings'][0] = $this->walk( $meta['_elementor_page_settings'][0], $refs, false );
		}
		if ( isset( $meta['_elementor_conditions'][0] ) && is_array( $meta['_elementor_conditions'][0] ) ) {
			foreach ( $meta['_elementor_conditions'][0] as $i => $cond ) {
				$meta['_elementor_conditions'][0][ $i ] = $this->condition( (string) $cond, $refs );
			}
		}
		return $meta;
	}

	/**
	 * Walk Elementor data and tokenize IDs.
	 *
	 * @param array        $node    Node.
	 * @param RefCollector $refs    Refs.
	 * @param bool         $numeric JSON numeric tokens (true inside JSON strings).
	 * @return array
	 */
	private function walk( array $node, RefCollector $refs, $numeric = true ) {
		// Media control: {id, url[, source]}.
		if ( isset( $node['id'], $node['url'] ) && is_numeric( $node['id'] ) && (int) $node['id'] > 0 && ( ! isset( $node['source'] ) || 'library' === $node['source'] ) ) {
			$t = $refs->post( (int) $node['id'], true, $numeric );
			if ( $t ) {
				$node['id'] = $t;
			}
		}
		foreach ( array( 'template_id', 'popup_id' ) as $key ) {
			if ( isset( $node[ $key ] ) && is_numeric( $node[ $key ] ) && (int) $node[ $key ] > 0 ) {
				$t = $refs->post( (int) $node[ $key ], false, $numeric );
				if ( $t ) {
					$node[ $key ] = $t;
				}
			}
		}
		foreach ( $node as $k => $v ) {
			if ( is_array( $v ) ) {
				$node[ $k ] = $this->walk( $v, $refs, $numeric );
			}
		}
		return $node;
	}

	/**
	 * Tokenize a theme-builder condition, e.g. include/singular/page/12.
	 *
	 * @param string       $cond Condition.
	 * @param RefCollector $refs Refs.
	 * @return string
	 */
	private function condition( $cond, RefCollector $refs ) {
		if ( ! preg_match( '#^(include|exclude)/([^/]+)/([^/]+)/(\d+)$#', $cond, $m ) ) {
			return $cond;
		}
		$id = (int) $m[4];
		if ( 0 === strpos( $m[3], 'in_' ) || 'archive' === $m[2] ) {
			$t = $refs->term( $id );
		} elseif ( post_type_exists( $m[3] ) ) {
			$t = $refs->post( $id, false );
		} else {
			return $cond;
		}
		return $t ? $m[1] . '/' . $m[2] . '/' . $m[3] . '/' . $t : $cond;
	}

	/**
	 * Purge caches after a post was applied.
	 *
	 * @param int   $local   Local post ID.
	 * @param array $payload Payload.
	 */
	public function after_apply_post( $local, $payload ) {
		$meta = (array) ( $payload['meta'] ?? array() );
		if ( ! empty( $payload['elementor_active_kit'] ) && (int) get_option( 'elementor_active_kit' ) !== (int) $local ) {
			update_option( 'elementor_active_kit', (int) $local );
			$this->clear_all();
		}
		if ( ! isset( $meta['_elementor_data'] ) && ! isset( $meta['_elementor_page_settings'] ) && ! isset( $meta['_elementor_conditions'] ) ) {
			return;
		}
		delete_post_meta( $local, '_elementor_css' );
		delete_post_meta( $local, '_elementor_element_cache' );
		delete_post_meta( $local, '_elementor_page_assets' );
		$uploads = wp_upload_dir( null, false );
		$css     = trailingslashit( $uploads['basedir'] ) . 'elementor/css/post-' . (int) $local . '.css';
		if ( is_file( $css ) ) {
			wp_delete_file( $css );
		}
		if ( 'elementor_library' === get_post_type( $local ) ) {
			$this->regenerate_conditions();
			if ( 'kit' === get_post_meta( $local, '_elementor_template_type', true ) ) {
				$this->clear_all();
			}
		}
	}

	/**
	 * After a setting was applied.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function after_apply_setting( $key, $value ) {
		if ( 'elementor_active_kit' === $key ) {
			$this->clear_all();
		}
	}

	/**
	 * Rebuild Elementor Pro theme builder conditions cache.
	 */
	private function regenerate_conditions() {
		try {
			if ( class_exists( '\ElementorPro\Modules\ThemeBuilder\Module' ) ) {
				\ElementorPro\Modules\ThemeBuilder\Module::instance()->get_conditions_manager()->get_cache()->regenerate();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Clear all generated Elementor CSS.
	 */
	private function clear_all() {
		try {
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
