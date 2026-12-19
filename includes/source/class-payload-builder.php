<?php
/**
 * Builds portable event payloads from current Source state.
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
 * Payload builder.
 */
final class PayloadBuilder {

	/**
	 * Build an event from a queue row.
	 *
	 * Returns array with keys: event (array) or skip (string reason).
	 *
	 * @param object $row Queue row.
	 * @return array
	 */
	public static function build( $row ) {
		do_action( 'site_syncer_before_build', $row );
		try {
			$type    = $row->event_type;
			$payload = null;
			$skip    = null;

			if ( 'upsert' === $type ) {
				switch ( $row->entity_type ) {
					case 'post':
						$payload = self::post( (int) $row->entity_id, $skip );
						break;
					case 'term':
						$payload = self::term( (int) $row->entity_id, $skip );
						break;
					case 'comment':
						$payload = self::comment( (int) $row->entity_id, $skip );
						break;
					case 'setting':
						$payload = self::setting( (string) $row->entity_key, $skip );
						break;
				}
				if ( null === $payload && 'gone' === $skip ) {
					// Entity disappeared after it was queued: deliver a delete instead.
					$type    = 'delete';
					$payload = array( 'key' => $row->entity_key );
					$skip    = null;
				}
			} else {
				$payload = $row->payload ? json_decode( $row->payload, true ) : array();
			}
		} finally {
			do_action( 'site_syncer_after_build', $row );
		}

		if ( null !== $skip ) {
			return array( 'skip' => $skip );
		}

		$hash = sha1( (string) wp_json_encode( $payload ) );
		return array(
			'event' => array(
				'id'        => $row->event_uuid,
				'type'      => $type,
				'entity'    => $row->entity_type,
				'source_id' => (int) $row->entity_id,
				'key'       => (string) $row->entity_key,
				'version'   => (int) round( microtime( true ) * 1000000 ),
				'hash'      => $hash,
				'payload'   => $payload,
			),
		);
	}

	/**
	 * Build only the hash of an entity (reconciliation).
	 *
	 * @param string $entity Entity type.
	 * @param int    $id     ID.
	 * @param string $key    Key.
	 * @return string|null
	 */
	public static function hash_of( $entity, $id, $key = '' ) {
		$row = (object) array(
			'event_uuid'  => '',
			'event_type'  => 'upsert',
			'entity_type' => $entity,
			'entity_id'   => $id,
			'entity_key'  => $key,
			'payload'     => null,
		);
		$res = self::build( $row );
		if ( empty( $res['event'] ) || 'upsert' !== $res['event']['type'] ) {
			return null;
		}
		return $res['event']['hash'];
	}

	/* ---------------------------------------------------------------- Posts */

	/**
	 * Post payload.
	 *
	 * @param int         $id   Post ID.
	 * @param string|null $skip Reason when null is returned.
	 * @return array|null
	 */
	public static function post( $id, &$skip ) {
		$post = get_post( $id );
		if ( ! $post ) {
			$skip = 'gone';
			return null;
		}
		if ( ! EventCapture::is_syncable_post( $post ) ) {
			$skip = 'not_syncable';
			return null;
		}

		$refs = new RefCollector();

		$author = get_userdata( (int) $post->post_author );
		$fields = array(
			'post_type'         => $post->post_type,
			'post_status'       => $post->post_status,
			'post_title'        => Tokens::tokenize_urls( $post->post_title ),
			'post_content'      => Tokens::tokenize_urls( ContentTokenizer::tokenize( $post->post_content, $refs ) ),
			'post_excerpt'      => Tokens::tokenize_urls( ContentTokenizer::tokenize( $post->post_excerpt, $refs ) ),
			'post_name'         => $post->post_name,
			'post_date'         => $post->post_date,
			'post_date_gmt'     => $post->post_date_gmt,
			'post_modified'     => $post->post_modified,
			'post_modified_gmt' => $post->post_modified_gmt,
			'menu_order'        => (int) $post->menu_order,
			'comment_status'    => $post->comment_status,
			'ping_status'       => $post->ping_status,
			'post_password'     => $post->post_password,
			'post_mime_type'    => $post->post_mime_type,
			'post_parent'       => $post->post_parent ? $refs->post( (int) $post->post_parent, false ) : null,
			'guid'              => $post->guid,
		);

		$payload = array(
			'fields'       => $fields,
			'author'       => $author ? array(
				'login' => $author->user_login,
				'email' => $author->user_email,
			) : null,
			'meta'         => self::post_meta( $post, $refs ),
			'terms'        => self::post_terms( $post, $refs ),
			'skipped_meta' => array(),
		);

		if ( 'attachment' === $post->post_type ) {
			$payload['attachment'] = self::attachment( $post );
			if ( null === $payload['attachment'] ) {
				$refs->warnings[] = 'Attachment file is missing on the source.';
			}
		}

		$payload = apply_filters( 'site_syncer_post_payload', $payload, $post, $refs );

		$payload['refs']         = $refs->export();
		$payload['skipped_meta'] = $refs->warnings;
		return $payload;
	}

	/**
	 * Post meta with ID refs and URLs tokenized.
	 *
	 * @param \WP_Post     $post Post.
	 * @param RefCollector $refs Refs.
	 * @return array<string,array>
	 */
	private static function post_meta( $post, RefCollector $refs ) {
		$raw  = (array) get_post_meta( $post->ID );
		$meta = array();
		foreach ( $raw as $key => $values ) {
			if ( MetaFilter::is_excluded( $key, 'post' ) ) {
				continue;
			}
			$meta[ $key ] = array_map( array( Tokens::class, 'safe_unserialize' ), (array) $values );
		}

		// Core ID references.
		if ( isset( $meta['_thumbnail_id'] ) ) {
			$t = $refs->post( (int) $meta['_thumbnail_id'][0], true );
			if ( $t ) {
				$meta['_thumbnail_id'] = array( $t );
			} else {
				unset( $meta['_thumbnail_id'] );
			}
		}
		if ( 'nav_menu_item' === $post->post_type ) {
			$type   = $meta['_menu_item_type'][0] ?? '';
			$object = $meta['_menu_item_object'][0] ?? '';
			if ( isset( $meta['_menu_item_object_id'] ) ) {
				$oid = (int) $meta['_menu_item_object_id'][0];
				if ( 'post_type' === $type ) {
					$t = $refs->post( $oid, false );
				} elseif ( 'taxonomy' === $type ) {
					$t = $refs->term( $oid );
				} else {
					$t = (string) $oid;
				}
				if ( null === $t ) {
					$refs->warnings[] = sprintf( 'Menu item object %s #%d is not synchronized.', $object, $oid );
					$t                = '0';
				}
				$meta['_menu_item_object_id'] = array( $t );
			}
			if ( isset( $meta['_menu_item_menu_item_parent'] ) && (int) $meta['_menu_item_menu_item_parent'][0] ) {
				$t                                   = $refs->post( (int) $meta['_menu_item_menu_item_parent'][0], false );
				$meta['_menu_item_menu_item_parent'] = array( $t ? $t : '0' );
			}
		}

		$handlers = (array) apply_filters( 'site_syncer_meta_ref_handlers', array(), $post );
		foreach ( $handlers as $key => $cb ) {
			if ( isset( $meta[ $key ] ) && is_callable( $cb ) ) {
				$meta[ $key ] = call_user_func( $cb, $meta[ $key ], $post, $refs );
			}
		}

		$meta = (array) apply_filters( 'site_syncer_post_meta', $meta, $post, $refs );

		foreach ( $meta as $key => $values ) {
			try {
				$values = Tokens::map_strings( $values, array( Tokens::class, 'tokenize_urls' ) );
				if ( false === wp_json_encode( $values ) ) {
					throw new UnsafeValueException( 'Value is not valid UTF-8.' );
				}
				$meta[ $key ] = array_values( (array) $values );
			} catch ( UnsafeValueException $e ) {
				unset( $meta[ $key ] );
				$refs->warnings[] = sprintf( 'Meta "%s" skipped: %s', $key, $e->getMessage() );
			}
		}
		ksort( $meta );
		return $meta;
	}

	/**
	 * Term relationships per taxonomy.
	 *
	 * @param \WP_Post     $post Post.
	 * @param RefCollector $refs Refs.
	 * @return array<string,int[]>
	 */
	private static function post_terms( $post, RefCollector $refs ) {
		$out = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $tax ) {
			if ( ! Settings::is_syncable_taxonomy( $tax ) ) {
				continue;
			}
			$ids = wp_get_object_terms(
				$post->ID,
				$tax,
				array(
					'fields'  => 'ids',
					'orderby' => 'term_order',
				)
			);
			if ( is_wp_error( $ids ) ) {
				continue;
			}
			$list = array();
			foreach ( $ids as $tid ) {
				if ( $refs->term( (int) $tid ) ) {
					$list[] = (int) $tid;
				}
			}
			sort( $list );
			$out[ $tax ] = $list;
		}
		ksort( $out );
		return (object) $out;
	}

	/**
	 * Attachment file manifest.
	 *
	 * @param \WP_Post $post Attachment.
	 * @return array|null
	 */
	public static function attachment( $post ) {
		$rel = (string) get_post_meta( $post->ID, '_wp_attached_file', true );
		if ( '' === $rel ) {
			return null;
		}
		$uploads  = wp_upload_dir( null, false );
		$basedir  = trailingslashit( $uploads['basedir'] );
		$metadata = wp_get_attachment_metadata( $post->ID, true );
		$metadata = is_array( $metadata ) ? $metadata : array();

		$files   = array();
		$dir     = dirname( $rel );
		$dir     = ( '.' === $dir ) ? '' : trailingslashit( $dir );
		$paths   = array( $rel );
		$sizes   = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();
		foreach ( $sizes as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$paths[] = $dir . $size['file'];
			}
		}
		if ( ! empty( $metadata['original_image'] ) ) {
			$paths[] = $dir . $metadata['original_image'];
		}
		$paths = array_values( array_unique( $paths ) );

		$cache   = get_post_meta( $post->ID, '_site_syncer_file_hashes', true );
		$cache   = is_array( $cache ) ? $cache : array();
		$changed = false;
		foreach ( $paths as $p ) {
			$abs = $basedir . $p;
			if ( ! is_file( $abs ) ) {
				continue;
			}
			$size  = (int) filesize( $abs );
			$mtime = (int) filemtime( $abs );
			if ( isset( $cache[ $p ] ) && $cache[ $p ]['size'] === $size && $cache[ $p ]['mtime'] === $mtime ) {
				$sha = $cache[ $p ]['sha256'];
			} else {
				$sha         = hash_file( 'sha256', $abs );
				$cache[ $p ] = array(
					'size'   => $size,
					'mtime'  => $mtime,
					'sha256' => $sha,
				);
				$changed     = true;
			}
			$files[] = array(
				'path'   => $p,
				'size'   => $size,
				'sha256' => $sha,
			);
		}
		if ( $changed ) {
			update_post_meta( $post->ID, '_site_syncer_file_hashes', array_intersect_key( $cache, array_flip( $paths ) ) );
		}
		if ( ! $files ) {
			return null;
		}

		try {
			$metadata = Tokens::map_strings( $metadata, array( Tokens::class, 'tokenize_urls' ) );
		} catch ( UnsafeValueException $e ) {
			$metadata = array();
		}

		return array(
			'file'     => $rel,
			'metadata' => $metadata,
			'files'    => $files,
		);
	}

	/* ---------------------------------------------------------------- Terms */

	/**
	 * Term payload.
	 *
	 * @param int         $id   Term ID.
	 * @param string|null $skip Reason.
	 * @return array|null
	 */
	public static function term( $id, &$skip ) {
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) ) {
			$skip = 'gone';
			return null;
		}
		if ( ! Settings::is_syncable_taxonomy( $term->taxonomy ) ) {
			$skip = 'not_syncable';
			return null;
		}
		$refs = new RefCollector();
		$refs->term( $term->term_id );
		$payload = array(
			'taxonomy' => $term->taxonomy,
			'refs'     => $refs->export(),
		);
		$payload['skipped_meta'] = $refs->warnings;
		return $payload;
	}

	/* ------------------------------------------------------------- Comments */

	/**
	 * Comment payload.
	 *
	 * @param int         $id   Comment ID.
	 * @param string|null $skip Reason.
	 * @return array|null
	 */
	public static function comment( $id, &$skip ) {
		$c = get_comment( $id );
		if ( ! $c ) {
			$skip = 'gone';
			return null;
		}
		if ( ! EventCapture::is_syncable_comment( $c ) ) {
			$skip = 'not_syncable';
			return null;
		}
		$refs = new RefCollector();
		$post = $refs->post( (int) $c->comment_post_ID, true );
		if ( ! $post ) {
			$skip = 'not_syncable';
			return null;
		}
		$parent = (int) $c->comment_parent ? $refs->comment( (int) $c->comment_parent ) : null;

		$user = $c->user_id ? get_userdata( (int) $c->user_id ) : null;

		$meta = array();
		foreach ( (array) get_comment_meta( $c->comment_ID ) as $key => $values ) {
			if ( MetaFilter::is_excluded( $key, 'comment' ) ) {
				continue;
			}
			try {
				$vals = array_map( array( Tokens::class, 'safe_unserialize' ), (array) $values );
				$vals = Tokens::map_strings( $vals, array( Tokens::class, 'tokenize_urls' ) );
				if ( false === wp_json_encode( $vals ) ) {
					throw new UnsafeValueException( 'Value is not valid UTF-8.' );
				}
				$meta[ $key ] = array_values( $vals );
			} catch ( UnsafeValueException $e ) {
				$refs->warnings[] = sprintf( 'Comment meta "%s" skipped: %s', $key, $e->getMessage() );
			}
		}
		ksort( $meta );

		$payload = array(
			'post'   => $post,
			'parent' => $parent,
			'fields' => array(
				'comment_author'       => $c->comment_author,
				'comment_author_email' => $c->comment_author_email,
				'comment_author_url'   => $c->comment_author_url,
				'comment_content'      => Tokens::tokenize_urls( $c->comment_content ),
				'comment_date'         => $c->comment_date,
				'comment_date_gmt'     => $c->comment_date_gmt,
				'comment_approved'     => (string) $c->comment_approved,
				'comment_type'         => (string) $c->comment_type,
				'comment_karma'        => (int) $c->comment_karma,
			),
			'user'   => $user ? array(
				'login' => $user->user_login,
				'email' => $user->user_email,
			) : null,
			'meta'   => (object) $meta,
		);

		$payload                 = apply_filters( 'site_syncer_comment_payload', $payload, $c, $refs );
		$payload['refs']         = $refs->export();
		$payload['skipped_meta'] = $refs->warnings;
		return $payload;
	}

	/* ------------------------------------------------------------- Settings */

	/**
	 * Structure setting payload.
	 *
	 * @param string      $key  Setting.
	 * @param string|null $skip Reason.
	 * @return array|null
	 */
	public static function setting( $key, &$skip ) {
		$refs = new RefCollector();
		switch ( $key ) {
			case 'show_on_front':
				$value = (string) get_option( 'show_on_front' );
				break;
			case 'page_on_front':
			case 'page_for_posts':
				$id    = (int) get_option( $key );
				$value = $id ? $refs->post( $id, false ) : 0;
				$value = null === $value ? 0 : $value;
				break;
			case 'sticky_posts':
				$value = array();
				foreach ( (array) get_option( 'sticky_posts', array() ) as $id ) {
					$t = $refs->post( (int) $id, false );
					if ( $t ) {
						$value[] = $t;
					}
				}
				break;
			case 'nav_menu_locations':
				$value = array();
				foreach ( (array) get_theme_mod( 'nav_menu_locations', array() ) as $loc => $term_id ) {
					$t = $term_id ? $refs->term( (int) $term_id ) : null;
					if ( $t ) {
						$value[ $loc ] = $t;
					}
				}
				$value = (object) $value;
				break;
			default:
				$value = apply_filters( 'site_syncer_setting_value', null, $key, $refs );
				if ( null === $value ) {
					$skip = 'not_syncable';
					return null;
				}
		}
		try {
			$value = Tokens::map_strings( $value instanceof \stdClass ? (array) $value : $value, array( Tokens::class, 'tokenize_urls' ) );
		} catch ( UnsafeValueException $e ) {
			$skip = 'not_syncable';
			return null;
		}
		return array(
			'value'      => is_array( $value ) && 'nav_menu_locations' === $key ? (object) $value : $value,
			'stylesheet' => get_option( 'stylesheet' ),
			'refs'       => $refs->export(),
		);
	}
}
