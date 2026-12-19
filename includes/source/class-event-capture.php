<?php
/**
 * Detects changes on the Source through WordPress hooks and enqueues events.
 *
 * Multiple hooks fire for one user action (e.g. save_post, meta updates,
 * term assignment). They all coalesce into one pending queue row per entity.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

use SiteSyncer\Context;
use SiteSyncer\Settings;
use SiteSyncer\Util\MetaFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Event capture.
 */
final class EventCapture {

	/**
	 * Entities being deleted in this request: "type:id" => true.
	 *
	 * @var array<string,bool>
	 */
	private $deleting = array();

	/**
	 * Entities already enqueued in this request: "type:id" => true.
	 *
	 * @var array<string,bool>
	 */
	private static $seen = array();

	/**
	 * Forget per-request de-duplication (called when the dispatcher runs in-process).
	 */
	public static function reset_seen() {
		self::$seen = array();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		// Posts.
		add_action( 'wp_after_insert_post', array( $this, 'on_post' ), 99, 1 );
		add_action( 'trashed_post', array( $this, 'on_post' ), 99, 1 );
		add_action( 'untrashed_post', array( $this, 'on_post' ), 99, 1 );
		add_action( 'add_attachment', array( $this, 'on_post' ), 99, 1 );
		add_action( 'edit_attachment', array( $this, 'on_post' ), 99, 1 );
		add_filter( 'wp_update_attachment_metadata', array( $this, 'on_attachment_metadata' ), 99, 2 );
		add_action( 'set_object_terms', array( $this, 'on_post' ), 99, 1 );
		add_action( 'added_post_meta', array( $this, 'on_post_meta' ), 99, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_post_meta' ), 99, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_post_meta' ), 99, 3 );
		add_action( 'before_delete_post', array( $this, 'on_post_delete' ), 1, 1 );
		add_action( 'delete_attachment', array( $this, 'on_post_delete' ), 1, 1 );

		// Terms.
		add_action( 'created_term', array( $this, 'on_term' ), 99, 3 );
		add_action( 'edited_term', array( $this, 'on_term' ), 99, 3 );
		add_action( 'added_term_meta', array( $this, 'on_term_meta' ), 99, 3 );
		add_action( 'updated_term_meta', array( $this, 'on_term_meta' ), 99, 3 );
		add_action( 'deleted_term_meta', array( $this, 'on_term_meta' ), 99, 3 );
		add_action( 'pre_delete_term', array( $this, 'on_term_delete' ), 1, 2 );
		add_action( 'edit_term_taxonomies', array( $this, 'on_term_taxonomies' ), 99, 1 );

		// Comments.
		add_action( 'wp_insert_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'edit_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'wp_set_comment_status', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'trashed_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'untrashed_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'spammed_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'unspammed_comment', array( $this, 'on_comment' ), 99, 1 );
		add_action( 'added_comment_meta', array( $this, 'on_comment_meta' ), 99, 3 );
		add_action( 'updated_comment_meta', array( $this, 'on_comment_meta' ), 99, 3 );
		add_action( 'deleted_comment_meta', array( $this, 'on_comment_meta' ), 99, 3 );
		add_action( 'delete_comment', array( $this, 'on_comment_delete' ), 1, 1 );

		// Structure settings.
		add_action( 'init', array( $this, 'register_option_hooks' ), 99 );
	}

	/**
	 * Hook option changes for structure settings (after integrations registered).
	 */
	public function register_option_hooks() {
		if ( ! Settings::get( 'sync_structure' ) ) {
			return;
		}
		foreach ( self::structure_options() as $option ) {
			add_action( 'update_option_' . $option, array( $this, 'on_option_changed' ), 99, 3 );
			add_action( 'add_option_' . $option, array( $this, 'on_option_added' ), 99, 2 );
		}
		$theme_mods = 'theme_mods_' . get_option( 'stylesheet' );
		add_action( 'update_option_' . $theme_mods, array( $this, 'on_theme_mods' ), 99, 2 );
		add_action( 'add_option_' . $theme_mods, array( $this, 'on_theme_mods_added' ), 99, 2 );
	}

	/**
	 * Option names synchronized as "structure settings".
	 *
	 * @return string[]
	 */
	public static function structure_options() {
		return (array) apply_filters( 'site_syncer_structure_options', array( 'show_on_front', 'page_on_front', 'page_for_posts', 'sticky_posts' ) );
	}

	/**
	 * Capture enabled for this request.
	 *
	 * @return bool
	 */
	private function active() {
		return ! Context::is_applying() && ! ( defined( 'WP_INSTALLING' ) && WP_INSTALLING );
	}

	/* ---------------------------------------------------------------- Posts */

	/**
	 * Post changed.
	 *
	 * @param int|\WP_Post $post Post or ID.
	 */
	public function on_post( $post ) {
		if ( ! $this->active() ) {
			return;
		}
		$post = get_post( $post );
		if ( ! $post || isset( $this->deleting[ 'post:' . $post->ID ] ) ) {
			return;
		}
		if ( ! self::is_syncable_post( $post ) ) {
			return;
		}
		$this->enqueue_once( 'upsert', 'post', $post->ID, $post->post_type );
	}

	/**
	 * Is a post eligible.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_syncable_post( $post ) {
		if ( in_array( $post->post_status, array( 'auto-draft' ), true ) ) {
			return false;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		if ( 'inherit' === $post->post_status && 'attachment' !== $post->post_type ) {
			return false;
		}
		return Settings::is_syncable_post_type( $post->post_type );
	}

	/**
	 * Attachment metadata regenerated.
	 *
	 * @param array $data Metadata.
	 * @param int   $id   Attachment ID.
	 * @return array
	 */
	public function on_attachment_metadata( $data, $id ) {
		$this->on_post( $id );
		return $data;
	}

	/**
	 * Post meta changed.
	 *
	 * @param int|int[] $meta_id   Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Key.
	 */
	public function on_post_meta( $meta_id, $object_id, $meta_key ) {
		if ( MetaFilter::is_excluded( $meta_key, 'post' ) && ! in_array( $meta_key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
			return;
		}
		$this->on_post( (int) $object_id );
	}

	/**
	 * Post is about to be deleted permanently: store a tombstone.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_post_delete( $post_id ) {
		if ( ! $this->active() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! Settings::is_syncable_post_type( $post->post_type ) || 'auto-draft' === $post->post_status || wp_is_post_revision( $post ) ) {
			return;
		}
		$key = 'post:' . $post->ID;
		if ( isset( $this->deleting[ $key ] ) ) {
			return;
		}
		$this->deleting[ $key ] = true;
		Queue::enqueue( 'delete', 'post', $post->ID, $post->post_type, array( 'post_type' => $post->post_type ) );
	}

	/* ---------------------------------------------------------------- Terms */

	/**
	 * Term created or edited.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_term( $term_id, $tt_id = 0, $taxonomy = '' ) {
		if ( ! $this->active() || isset( $this->deleting[ 'term:' . $term_id ] ) ) {
			return;
		}
		if ( ! $taxonomy ) {
			$term = get_term( $term_id );
			if ( ! $term || is_wp_error( $term ) ) {
				return;
			}
			$taxonomy = $term->taxonomy;
		}
		if ( ! Settings::is_syncable_taxonomy( $taxonomy ) ) {
			return;
		}
		$this->enqueue_once( 'upsert', 'term', (int) $term_id, $taxonomy );
	}

	/**
	 * Term meta changed.
	 *
	 * @param int|int[] $meta_id   Meta ID.
	 * @param int       $object_id Term ID.
	 * @param string    $meta_key  Key.
	 */
	public function on_term_meta( $meta_id, $object_id, $meta_key ) {
		if ( MetaFilter::is_excluded( $meta_key, 'term' ) ) {
			return;
		}
		$this->on_term( (int) $object_id );
	}

	/**
	 * Term about to be deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_term_delete( $term_id, $taxonomy ) {
		if ( ! $this->active() || ! Settings::is_syncable_taxonomy( $taxonomy ) ) {
			return;
		}
		$this->deleting[ 'term:' . $term_id ] = true;
		Queue::enqueue( 'delete', 'term', (int) $term_id, $taxonomy, array( 'taxonomy' => $taxonomy ) );
	}

	/**
	 * Term parents changed in bulk (children re-parented after a delete).
	 *
	 * @param int[] $tt_ids Term taxonomy IDs.
	 */
	public function on_term_taxonomies( $tt_ids ) {
		global $wpdb;
		$tt_ids = array_filter( array_map( 'intval', (array) $tt_ids ) );
		if ( ! $tt_ids || ! $this->active() ) {
			return;
		}
		$rows = $wpdb->get_results( 'SELECT term_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode( ',', $tt_ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $r ) {
			$this->on_term( (int) $r->term_id, 0, $r->taxonomy );
		}
	}

	/* ------------------------------------------------------------- Comments */

	/**
	 * Is comment eligible.
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return bool
	 */
	public static function is_syncable_comment( $comment ) {
		if ( ! Settings::get( 'sync_comments' ) ) {
			return false;
		}
		$types = (array) apply_filters( 'site_syncer_comment_types', array( 'comment', 'pingback', 'trackback', 'review', '' ) );
		if ( ! in_array( (string) $comment->comment_type, $types, true ) ) {
			return false;
		}
		$post = get_post( (int) $comment->comment_post_ID );
		return $post && Settings::is_syncable_post_type( $post->post_type );
	}

	/**
	 * Comment changed.
	 *
	 * @param int|\WP_Comment $comment Comment or ID.
	 */
	public function on_comment( $comment ) {
		if ( ! $this->active() ) {
			return;
		}
		$comment = get_comment( $comment );
		if ( ! $comment || isset( $this->deleting[ 'comment:' . $comment->comment_ID ] ) || ! self::is_syncable_comment( $comment ) ) {
			return;
		}
		$this->enqueue_once( 'upsert', 'comment', (int) $comment->comment_ID, '' );
	}

	/**
	 * Comment meta changed.
	 *
	 * @param int|int[] $meta_id   Meta ID.
	 * @param int       $object_id Comment ID.
	 * @param string    $meta_key  Key.
	 */
	public function on_comment_meta( $meta_id, $object_id, $meta_key ) {
		if ( MetaFilter::is_excluded( $meta_key, 'comment' ) ) {
			return;
		}
		$this->on_comment( (int) $object_id );
	}

	/**
	 * Comment about to be deleted. Children get re-parented by core afterwards.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function on_comment_delete( $comment_id ) {
		if ( ! $this->active() ) {
			return;
		}
		$comment = get_comment( $comment_id );
		if ( ! $comment || ! self::is_syncable_comment( $comment ) ) {
			return;
		}
		$this->deleting[ 'comment:' . $comment_id ] = true;
		Queue::enqueue( 'delete', 'comment', (int) $comment_id, '', array() );
		$children = get_comments(
			array(
				'parent' => (int) $comment_id,
				'fields' => 'ids',
				'status' => 'all',
			)
		);
		foreach ( (array) $children as $child ) {
			$this->on_comment( (int) $child );
		}
	}

	/* ------------------------------------------------------------- Settings */

	/**
	 * Structure option updated.
	 *
	 * @param mixed  $old    Old value.
	 * @param mixed  $value  New value.
	 * @param string $option Option.
	 */
	public function on_option_changed( $old, $value, $option ) {
		if ( $this->active() && $old !== $value ) {
			$this->enqueue_once( 'upsert', 'setting', 0, $option );
		}
	}

	/**
	 * Structure option added.
	 *
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 */
	public function on_option_added( $option, $value ) {
		if ( $this->active() ) {
			$this->enqueue_once( 'upsert', 'setting', 0, $option );
		}
	}

	/**
	 * Theme mods updated: only nav menu locations are synchronized.
	 *
	 * @param mixed $old   Old.
	 * @param mixed $value New.
	 */
	public function on_theme_mods( $old, $value ) {
		$o = is_array( $old ) && isset( $old['nav_menu_locations'] ) ? $old['nav_menu_locations'] : array();
		$n = is_array( $value ) && isset( $value['nav_menu_locations'] ) ? $value['nav_menu_locations'] : array();
		if ( $this->active() && $o !== $n ) {
			$this->enqueue_once( 'upsert', 'setting', 0, 'nav_menu_locations' );
		}
	}

	/**
	 * Theme mods created.
	 *
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 */
	public function on_theme_mods_added( $option, $value ) {
		$this->on_theme_mods( array(), $value );
	}

	/* -------------------------------------------------------------- Helpers */

	/**
	 * Enqueue at most once per entity per request.
	 *
	 * @param string $event  Event.
	 * @param string $entity Entity.
	 * @param int    $id     ID.
	 * @param string $key    Key.
	 */
	private function enqueue_once( $event, $entity, $id, $key ) {
		$k = $entity . ':' . $id . ':' . $key;
		if ( isset( self::$seen[ $k ] ) ) {
			return;
		}
		self::$seen[ $k ] = true;
		Queue::enqueue( $event, $entity, $id, $key );
	}
}
