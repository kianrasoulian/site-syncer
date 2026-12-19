<?php
/**
 * WPML integration: carries language and translation-group membership of
 * posts and terms, and rebuilds the translation links on the Destination.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Integrations;

use SiteSyncer\Destination\Resolver;
use SiteSyncer\Source\RefCollector;

defined( 'ABSPATH' ) || exit;

/**
 * WPML.
 */
final class Wpml extends Integration {

	/**
	 * Language before payload building.
	 *
	 * @var string|null
	 */
	private $previous_lang = null;

	/**
	 * Value of WPML's ID-adjustment switch before it was turned off.
	 *
	 * @var mixed
	 */
	private $previous_adjust = null;

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return 'wpml';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name() {
		return 'WPML';
	}

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * Source hooks.
	 */
	public function register_source() {
		add_action( 'site_syncer_before_build', array( $this, 'all_languages' ) );
		add_action( 'site_syncer_after_build', array( $this, 'restore_language' ) );
		add_filter( 'site_syncer_post_payload', array( $this, 'post_payload' ), 10, 2 );
		add_filter( 'site_syncer_term_payload', array( $this, 'term_payload' ), 10, 2 );
	}

	/**
	 * Destination hooks.
	 */
	public function register_destination() {
		add_action( 'site_syncer_before_apply', array( $this, 'all_languages' ) );
		add_action( 'site_syncer_after_apply', array( $this, 'restore_language' ) );
		add_action( 'site_syncer_after_apply_post', array( $this, 'apply_post' ), 5, 4 );
		add_action( 'site_syncer_after_apply_term', array( $this, 'apply_term' ), 5, 3 );
		add_action( 'site_syncer_after_apply_setting', array( $this, 'apply_setting' ), 5, 2 );
	}

	/**
	 * Keep WPML's per-language sticky lists in step with the synchronized list.
	 *
	 * WPML merges the old per-language lists into every update of
	 * sticky_posts and serves reads from sticky_posts_{lang}. Write the exact
	 * list without that merge, then drop the per-language copies: WPML
	 * rebuilds them from the main list on the next read.
	 *
	 * @param string $key   Option.
	 * @param mixed  $value Resolved value.
	 */
	public function apply_setting( $key, $value ) {
		global $wp_filter;
		if ( 'sticky_posts' !== $key ) {
			return;
		}
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', (array) $value ) ) ) );
		$saved = $wp_filter['pre_update_option_sticky_posts'] ?? null;
		unset( $wp_filter['pre_update_option_sticky_posts'] );
		update_option( 'sticky_posts', $ids );
		if ( null !== $saved ) {
			$wp_filter['pre_update_option_sticky_posts'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		$langs = (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		foreach ( array_keys( $langs ) as $lang ) {
			delete_option( 'sticky_posts_' . sanitize_key( $lang ) );
		}
	}

	/**
	 * Switch to "all languages" so term/post lookups are not filtered.
	 */
	public function all_languages() {
		if ( null === $this->previous_lang ) {
			$this->previous_lang   = (string) apply_filters( 'wpml_current_language', null );
			$this->previous_adjust = $GLOBALS['icl_adjust_id_url_filter_off'] ?? null;
		}
		do_action( 'wpml_switch_language', 'all' );
		// Without this, WPML's "adjust IDs" feature makes get_term() return
		// the translation in the request's language (e.g. in WP-Cron).
		$GLOBALS['icl_adjust_id_url_filter_off'] = true;
	}

	/**
	 * Restore language.
	 */
	public function restore_language() {
		if ( null !== $this->previous_lang ) {
			do_action( 'wpml_switch_language', $this->previous_lang ? $this->previous_lang : null );
			$this->previous_lang = null;
			if ( null === $this->previous_adjust ) {
				unset( $GLOBALS['icl_adjust_id_url_filter_off'] );
			} else {
				$GLOBALS['icl_adjust_id_url_filter_off'] = $this->previous_adjust;
			}
			$this->previous_adjust = null;
		}
	}

	/**
	 * Language details of an element.
	 *
	 * @param int    $id   Element ID (post ID or term_taxonomy_id).
	 * @param string $type Post type or taxonomy.
	 * @return array|null
	 */
	private function details( $id, $type ) {
		$d = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => (int) $id,
				'element_type' => $type,
			)
		);
		if ( ! $d || empty( $d->language_code ) ) {
			return null;
		}
		return array(
			'trid'   => (int) $d->trid,
			'lang'   => (string) $d->language_code,
			'source' => $d->source_language_code ? (string) $d->source_language_code : null,
		);
	}

	/**
	 * Post payload.
	 *
	 * @param array    $payload Payload.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public function post_payload( $payload, $post ) {
		$d = $this->details( $post->ID, $post->post_type );
		if ( $d ) {
			$payload['wpml'] = $d;
		}
		return $payload;
	}

	/**
	 * Term definition.
	 *
	 * @param array        $def  Def.
	 * @param \WP_Term     $term Term.
	 * @return array
	 */
	public function term_payload( $def, $term ) {
		$d = $this->details( $term->term_taxonomy_id, $term->taxonomy );
		if ( $d ) {
			$def['wpml'] = $d;
		}
		return $def;
	}

	/**
	 * Apply language details (Destination).
	 *
	 * @param int      $element_id   Element ID.
	 * @param string   $element_type post_{type} / tax_{taxonomy}.
	 * @param array    $wpml         trid, lang, source.
	 * @param Resolver $resolver     Resolver.
	 */
	private function set_language( $element_id, $element_type, array $wpml, Resolver $resolver ) {
		if ( empty( $wpml['lang'] ) || empty( $wpml['trid'] ) ) {
			return;
		}
		$mapper = $resolver->mapper();
		$trid   = $mapper->local( 'wpml_trid', (int) $wpml['trid'] );
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => (int) $element_id,
				'element_type'         => $element_type,
				'trid'                 => $trid ? $trid : false,
				'language_code'        => (string) $wpml['lang'],
				'source_language_code' => $wpml['source'] ?? null,
				'check_duplicates'     => false,
			)
		);
		if ( ! $trid ) {
			$new = (int) apply_filters( 'wpml_element_trid', null, (int) $element_id, $element_type );
			if ( $new ) {
				$mapper->set( 'wpml_trid', (int) $wpml['trid'], $new, array( 'subtype' => $element_type ) );
			}
		}
	}

	/**
	 * After a post was applied.
	 *
	 * @param int      $local    Local ID.
	 * @param array    $payload  Payload.
	 * @param array    $event    Event.
	 * @param Resolver $resolver Resolver.
	 */
	public function apply_post( $local, $payload, $event, $resolver ) {
		if ( empty( $payload['wpml'] ) ) {
			return;
		}
		$type = get_post_type( $local );
		if ( $type ) {
			$this->set_language( $local, 'post_' . $type, (array) $payload['wpml'], $resolver );
		}
	}

	/**
	 * After a term was applied.
	 *
	 * @param int      $local    Local term ID.
	 * @param array    $def      Def.
	 * @param Resolver $resolver Resolver.
	 */
	public function apply_term( $local, $def, $resolver ) {
		if ( empty( $def['wpml'] ) ) {
			return;
		}
		$term = get_term( $local );
		if ( $term && ! is_wp_error( $term ) ) {
			$this->set_language( (int) $term->term_taxonomy_id, 'tax_' . $term->taxonomy, (array) $def['wpml'], $resolver );
		}
	}
}
