<?php
/**
 * Collects references to other entities while a payload is built.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Settings;
use SiteSyncer\Util\MetaFilter;
use SiteSyncer\Util\Tokens;
use SiteSyncer\Util\UnsafeValueException;

defined( 'ABSPATH' ) || exit;

/**
 * Reference collector.
 */
final class RefCollector {

	/**
	 * Post refs: id => [post_type, hard].
	 *
	 * @var array<int,array>
	 */
	private $posts = array();

	/**
	 * Term refs: id => true.
	 *
	 * @var array<int,bool>
	 */
	private $terms = array();

	/**
	 * Comment refs: id => true.
	 *
	 * @var array<int,bool>
	 */
	private $comments = array();

	/**
	 * Warnings gathered while building.
	 *
	 * @var string[]
	 */
	public $warnings = array();

	/**
	 * Reference a post. Returns a token, or null when the post does not exist
	 * or is not synchronized.
	 *
	 * @param int       $id      Post ID.
	 * @param bool|null $hard    Hard dependency (defaults to true for attachments).
	 * @param bool      $numeric JSON numeric token.
	 * @return string|null
	 */
	public function post( $id, $hard = null, $numeric = false ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post || ! Settings::is_syncable_post_type( $post->post_type ) || 'auto-draft' === $post->post_status ) {
			return null;
		}
		if ( null === $hard ) {
			$hard = 'attachment' === $post->post_type;
		}
		$prev               = $this->posts[ $id ]['hard'] ?? false;
		$this->posts[ $id ] = array(
			'post_type' => $post->post_type,
			'hard'      => (bool) ( $hard || $prev ),
		);
		return Tokens::ref( 'post', $id, $numeric );
	}

	/**
	 * Reference a term.
	 *
	 * @param int  $id      Term ID.
	 * @param bool $numeric JSON numeric token.
	 * @return string|null
	 */
	public function term( $id, $numeric = false ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) || ! Settings::is_syncable_taxonomy( $term->taxonomy ) ) {
			return null;
		}
		$this->terms[ $id ] = true;
		return Tokens::ref( 'term', $id, $numeric );
	}

	/**
	 * Reference a comment (always hard).
	 *
	 * @param int $id Comment ID.
	 * @return string|null
	 */
	public function comment( $id ) {
		$id = (int) $id;
		if ( $id <= 0 || ! get_comment( $id ) ) {
			return null;
		}
		$this->comments[ $id ] = true;
		return Tokens::ref( 'comment', $id );
	}

	/**
	 * Replace an ID with a token, keeping the value when unknown.
	 *
	 * @param mixed  $value   ID value.
	 * @param string $type    post|term.
	 * @param bool   $numeric JSON numeric.
	 * @return mixed
	 */
	public function tokenize_id( $value, $type = 'post', $numeric = false ) {
		if ( ! is_numeric( $value ) || (int) $value <= 0 ) {
			return $value;
		}
		$token = 'term' === $type ? $this->term( (int) $value, $numeric ) : $this->post( (int) $value, null, $numeric );
		return null === $token ? $value : $token;
	}

	/**
	 * Tokenize a list of IDs: array or comma separated string.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  post|term.
	 * @return mixed
	 */
	public function tokenize_id_list( $value, $type = 'post' ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = $this->tokenize_id( $v, $type );
			}
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^\s*\d+(\s*,\s*\d+)*\s*$/', $value ) ) {
			$self = $this;
			return implode(
				',',
				array_map(
					function ( $id ) use ( $self, $type ) {
						return (string) $self->tokenize_id( trim( $id ), $type );
					},
					explode( ',', $value )
				)
			);
		}
		return $this->tokenize_id( $value, $type );
	}

	/**
	 * Build term definitions (with ancestors) for every referenced term.
	 *
	 * @return array<int,array>
	 */
	public function term_defs() {
		$defs  = array();
		$queue = array_keys( $this->terms );
		while ( $queue ) {
			$id = (int) array_shift( $queue );
			if ( isset( $defs[ $id ] ) ) {
				continue;
			}
			$def = self::term_def( $id, $this );
			if ( ! $def ) {
				continue;
			}
			$defs[ $id ] = $def;
			if ( $def['parent'] && ! isset( $defs[ $def['parent'] ] ) ) {
				$queue[] = $def['parent'];
			}
			foreach ( array_keys( $this->terms ) as $tid ) {
				if ( ! isset( $defs[ $tid ] ) && ! in_array( $tid, $queue, true ) ) {
					$queue[] = $tid;
				}
			}
		}
		return $defs;
	}

	/**
	 * Portable definition of one term.
	 *
	 * @param int          $id   Term ID.
	 * @param RefCollector $refs Collector for refs inside term meta.
	 * @return array|null
	 */
	public static function term_def( $id, RefCollector $refs ) {
		$term = get_term( (int) $id );
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}
		$meta = array();
		foreach ( (array) get_term_meta( $term->term_id ) as $key => $values ) {
			if ( MetaFilter::is_excluded( $key, 'term' ) ) {
				continue;
			}
			try {
				$vals = array_map( array( Tokens::class, 'safe_unserialize' ), (array) $values );
				$vals = Tokens::map_strings( $vals, array( Tokens::class, 'tokenize_urls' ) );
				if ( false === wp_json_encode( $vals ) ) {
					throw new UnsafeValueException( 'Value is not valid UTF-8.' );
				}
				$meta[ $key ] = $vals;
			} catch ( UnsafeValueException $e ) {
				$refs->warnings[] = sprintf( 'Term %d meta "%s" skipped: %s', $term->term_id, $key, $e->getMessage() );
			}
		}
		$def = array(
			'source_id'   => (int) $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => Tokens::tokenize_urls( $term->description ),
			'parent'      => (int) $term->parent,
			'meta'        => $meta,
		);
		return apply_filters( 'site_syncer_term_payload', $def, $term, $refs );
	}

	/**
	 * Export references for the payload.
	 *
	 * @return array
	 */
	public function export() {
		$terms = $this->term_defs();
		return array(
			'posts'    => (object) $this->posts,
			'terms'    => (object) $terms,
			'comments' => array_map( 'intval', array_keys( $this->comments ) ),
		);
	}
}
