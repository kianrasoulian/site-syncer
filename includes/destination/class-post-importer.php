<?php
/**
 * Applies post, page, CPT, menu item and attachment events.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Post importer.
 */
final class PostImporter {

	/**
	 * Resolver.
	 *
	 * @var Resolver
	 */
	private $resolver;

	/**
	 * Warnings.
	 *
	 * @var string[]
	 */
	private $warnings = array();

	/**
	 * Stubs created: list of [entity, id, key].
	 *
	 * @var array
	 */
	private $stubs = array();

	/**
	 * Constructor.
	 *
	 * @param Resolver $resolver Resolver.
	 */
	public function __construct( Resolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Apply event.
	 *
	 * @param array $event Event.
	 * @return array Result.
	 */
	public function apply( array $event ) {
		if ( 'delete' === $event['type'] ) {
			return $this->delete( $event );
		}
		return $this->upsert( $event );
	}

	/**
	 * Upsert.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function upsert( array $event ) {
		$sid     = (int) $event['source_id'];
		$payload = (array) $event['payload'];
		$fields  = (array) ( $payload['fields'] ?? array() );
		$type    = (string) ( $fields['post_type'] ?? '' );
		$mapper  = $this->resolver->mapper();

		if ( '' === $type || ! post_type_exists( $type ) ) {
			return self::error( 'unknown_post_type', sprintf( 'Post type "%s" is not registered on the destination. Install/register it to receive this content.', $type ) );
		}

		$row = $mapper->row( 'post', $sid );
		if ( $row && ! $row->is_stub && (int) $row->source_version > (int) $event['version'] ) {
			return array(
				'status'   => 'skipped_stale',
				'local_id' => (int) $row->local_id,
			);
		}

		$refs = (array) ( $payload['refs'] ?? array() );

		// 1. Hard dependencies must exist before anything is written.
		$missing = array();
		foreach ( (array) ( $refs['posts'] ?? array() ) as $ref_sid => $info ) {
			$ref_sid = (int) $ref_sid;
			if ( $ref_sid === $sid || empty( $info['hard'] ) ) {
				continue;
			}
			if ( ! $mapper->local( 'post', $ref_sid ) ) {
				$missing[] = array(
					'entity' => 'post',
					'id'     => $ref_sid,
					'key'    => (string) ( $info['post_type'] ?? '' ),
				);
			}
		}
		if ( $missing ) {
			return array(
				'status'  => 'missing_dependencies',
				'missing' => $missing,
			);
		}

		// 2. Media files must be present.
		$local = $mapper->local( 'post', $sid );
		if ( 'attachment' === $type ) {
			$check = $this->check_files( (array) ( $payload['attachment'] ?? array() ), $local );
			if ( isset( $check['status'] ) ) {
				return $check;
			}
		}

		// 3. Terms (embedded definitions).
		$terms = new TermImporter( $this->resolver );
		$terms->ensure( (array) ( $refs['terms'] ?? array() ) );
		$this->warnings = array_merge( $this->warnings, $terms->warnings );

		// 4. Soft references → placeholders.
		foreach ( (array) ( $refs['posts'] ?? array() ) as $ref_sid => $info ) {
			$ref_sid = (int) $ref_sid;
			if ( $ref_sid !== $sid && empty( $info['hard'] ) && ! $mapper->local( 'post', $ref_sid ) ) {
				$this->stub( $ref_sid, (string) ( $info['post_type'] ?? '' ) );
			}
		}

		// 5. Adopt an existing identical post (destination seeded from a copy).
		if ( ! $local && Settings::get( 'adopt_existing' ) ) {
			$candidate = get_post( $sid );
			if ( $candidate && $candidate->post_type === $type && $candidate->guid === ( $fields['guid'] ?? null ) && ! $mapper->by_local( 'post', $sid ) ) {
				$local = $sid;
			}
		}

		// 6. Write the post.
		$postarr = array(
			'post_type'      => $type,
			'post_status'    => (string) $fields['post_status'],
			'post_title'     => (string) $this->resolver->resolve( (string) $fields['post_title'] ),
			'post_content'   => (string) $this->resolver->resolve( (string) $fields['post_content'] ),
			'post_excerpt'   => (string) $this->resolver->resolve( (string) $fields['post_excerpt'] ),
			'post_name'      => (string) $fields['post_name'],
			'post_date'      => (string) $fields['post_date'],
			'post_date_gmt'  => (string) $fields['post_date_gmt'],
			'menu_order'     => (int) $fields['menu_order'],
			'comment_status' => (string) $fields['comment_status'],
			'ping_status'    => (string) $fields['ping_status'],
			'post_password'  => (string) $fields['post_password'],
			'post_mime_type' => (string) $fields['post_mime_type'],
			'post_parent'    => empty( $fields['post_parent'] ) ? 0 : (int) $this->resolver->resolve( $fields['post_parent'] ),
			'post_author'    => Users::resolve( $payload['author'] ?? null ),
			'to_ping'        => '',
			'edit_date'      => true,
		);

		if ( 'attachment' === $type ) {
			$uploads         = wp_upload_dir( null, false );
			$postarr['guid'] = trailingslashit( $uploads['baseurl'] ) . $payload['attachment']['file'];
		}

		$postarr = apply_filters( 'site_syncer_pre_insert_post', $postarr, $payload, $event );

		if ( $local ) {
			$postarr['ID'] = $local;
			$result        = wp_update_post( wp_slash( $postarr ), true, true );
		} else {
			$result = wp_insert_post( wp_slash( $postarr ), true, true );
		}
		if ( is_wp_error( $result ) || ! $result ) {
			return self::error( 'apply_failed', is_wp_error( $result ) ? $result->get_error_message() : 'wp_insert_post failed.' );
		}
		$local = (int) $result;

		// Exact source dates (wp_update_post always bumps post_modified).
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_date'         => (string) $fields['post_date'],
				'post_date_gmt'     => (string) $fields['post_date_gmt'],
				'post_modified'     => (string) $fields['post_modified'],
				'post_modified_gmt' => (string) $fields['post_modified_gmt'],
			),
			array( 'ID' => $local )
		);
		clean_post_cache( $local );

		$actual = get_post( $local );
		if ( $actual && '' !== $fields['post_name'] && $actual->post_name !== $fields['post_name'] && 'attachment' !== $type ) {
			$this->warnings[] = sprintf( 'Slug "%s" was taken on the destination; WordPress used "%s".', $fields['post_name'], $actual->post_name );
		}

		// Map first so self-references resolve.
		$mapper->set(
			'post',
			$sid,
			$local,
			array(
				'subtype' => $type,
				'is_stub' => 0,
			)
		);

		// 7. Meta.
		MetaWriter::sync( 'post', $local, (array) ( $payload['meta'] ?? array() ), $this->resolver );

		if ( 'attachment' === $type ) {
			$this->apply_attachment_meta( $local, (array) $payload['attachment'] );
		}

		// 8. Terms.
		foreach ( (array) ( $payload['terms'] ?? array() ) as $tax => $sids ) {
			if ( ! taxonomy_exists( $tax ) ) {
				$this->warnings[] = sprintf( 'Taxonomy "%s" is not registered on the destination.', $tax );
				continue;
			}
			$ids = array();
			foreach ( (array) $sids as $tsid ) {
				$tid = $mapper->local( 'term', (int) $tsid );
				if ( $tid ) {
					$ids[] = $tid;
				} else {
					$this->warnings[] = sprintf( 'Term #%d (%s) is not available.', (int) $tsid, $tax );
				}
			}
			$set = wp_set_object_terms( $local, $ids, $tax, false );
			if ( is_wp_error( $set ) ) {
				$this->warnings[] = $set->get_error_message();
			}
		}

		// No pingbacks/enclosures from the mirror.
		delete_post_meta( $local, '_pingme' );
		delete_post_meta( $local, '_encloseme' );

		do_action( 'site_syncer_after_apply_post', $local, $payload, $event, $this->resolver );

		clean_post_cache( $local );
		$final = get_post( $local );
		$mapper->set(
			'post',
			$sid,
			$local,
			array(
				'subtype'        => $type,
				'source_version' => (int) $event['version'],
				'content_hash'   => (string) $event['hash'],
				'local_modified' => $final ? $final->post_modified_gmt : null,
				'is_stub'        => 0,
			)
		);

		foreach ( $this->resolver->unresolved() as $u ) {
			$this->warnings[] = 'Unresolved reference ' . $u . '.';
		}

		return array(
			'status'   => 'applied',
			'local_id' => $local,
			'stubs'    => $this->stubs,
			'warnings' => array_values( array_unique( $this->warnings ) ),
		);
	}

	/**
	 * Create a non-public placeholder for a soft reference.
	 *
	 * @param int    $sid  Source ID.
	 * @param string $type Post type.
	 */
	private function stub( $sid, $type ) {
		if ( ! $type || ! post_type_exists( $type ) || 'attachment' === $type ) {
			$this->warnings[] = sprintf( 'Referenced %s #%d cannot be prepared on the destination.', $type ? $type : 'post', $sid );
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'   => $type,
				'post_status' => 'draft',
				'post_title'  => sprintf( 'Pending synchronization (source #%d)', $sid ),
				'post_name'   => 'site-syncer-pending-' . $sid,
				'post_author' => Users::import_user_id(),
			),
			true,
			false
		);
		if ( is_wp_error( $id ) || ! $id ) {
			$this->warnings[] = sprintf( 'Placeholder for %s #%d failed.', $type, $sid );
			return;
		}
		$this->resolver->mapper()->set(
			'post',
			$sid,
			(int) $id,
			array(
				'subtype' => $type,
				'is_stub' => 1,
			)
		);
		$this->stubs[] = array(
			'entity' => 'post',
			'id'     => $sid,
			'key'    => $type,
		);
	}

	/**
	 * Verify attachment files exist locally with the expected hash.
	 *
	 * @param array $att   Attachment payload.
	 * @param int   $local Local attachment ID (0 when new).
	 * @return array Empty when OK, otherwise a result.
	 */
	private function check_files( array $att, $local ) {
		if ( empty( $att['file'] ) || empty( $att['files'] ) ) {
			return self::error( 'invalid_payload', 'Attachment payload has no files.' );
		}
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( $uploads['basedir'] );
		$missing = array();
		foreach ( (array) $att['files'] as $f ) {
			$path = MediaReceiver::validate_path( (string) ( $f['path'] ?? '' ) );
			if ( is_wp_error( $path ) ) {
				return self::error( 'file_rejected', $path->get_error_message() );
			}
			$abs = $base . $path;
			if ( is_file( $abs ) && (int) filesize( $abs ) === (int) $f['size'] && hash_file( 'sha256', $abs ) === $f['sha256'] ) {
				continue;
			}
			if ( is_file( $abs ) && $path === $att['file'] ) {
				$owner = MediaReceiver::local_owner( $path );
				if ( $owner && $owner !== (int) $local && ! $this->resolver->mapper()->by_local( 'post', $owner ) ) {
					return self::error( 'file_collision', sprintf( 'A destination-only attachment (#%d) already uses %s.', $owner, $path ) );
				}
			}
			$missing[] = $path;
		}
		if ( $missing ) {
			return array(
				'status'        => 'missing_files',
				'missing_files' => $missing,
			);
		}
		return array();
	}

	/**
	 * Attachment file meta.
	 *
	 * @param int   $local Local ID.
	 * @param array $att   Attachment payload.
	 */
	private function apply_attachment_meta( $local, array $att ) {
		update_post_meta( $local, '_wp_attached_file', $att['file'] );
		$meta = $this->resolver->resolve( (array) ( $att['metadata'] ?? array() ) );
		if ( $meta ) {
			wp_update_attachment_metadata( $local, $meta );
		}
		update_post_meta( $local, '_site_syncer_files', wp_list_pluck( (array) $att['files'], 'path' ) );
	}

	/**
	 * Delete.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function delete( array $event ) {
		$sid    = (int) $event['source_id'];
		$mapper = $this->resolver->mapper();
		$local  = $mapper->local( 'post', $sid );
		if ( ! $local ) {
			$mapper->delete( 'post', $sid );
			return array( 'status' => 'noop' );
		}
		$post = get_post( $local );

		if ( 'attachment' === $post->post_type ) {
			wp_delete_attachment( $local, true );
			$mapper->delete( 'post', $sid );
			return array(
				'status'   => 'applied',
				'local_id' => $local,
			);
		}

		// Keep destination-local comments: trash instead of deleting.
		$local_comments = $this->local_comment_count( $local );
		if ( $local_comments ) {
			wp_trash_post( $local );
			return array(
				'status'   => 'applied',
				'local_id' => $local,
				'warnings' => array( sprintf( 'Moved to trash instead of deleting: %d destination-only comment(s) are attached.', $local_comments ) ),
			);
		}

		wp_delete_post( $local, true );
		$mapper->delete( 'post', $sid );
		return array(
			'status'   => 'applied',
			'local_id' => $local,
		);
	}

	/**
	 * Comments on a local post that did not come from the Source.
	 *
	 * @param int $post_id Post.
	 * @return int
	 */
	private function local_comment_count( $post_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = %s WHERE c.comment_post_ID = %d AND m.meta_id IS NULL",
				Mapper::META_SOURCE_ID,
				$post_id
			)
		);
	}

	/**
	 * Error result.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @return array
	 */
	private static function error( $code, $message ) {
		return array(
			'status'  => 'error',
			'code'    => $code,
			'message' => $message,
		);
	}
}
