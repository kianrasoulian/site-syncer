<?php
/**
 * Applies comment events. Destination-local comments are never touched.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

defined( 'ABSPATH' ) || exit;

/**
 * Comment importer.
 */
final class CommentImporter {

	/**
	 * Resolver.
	 *
	 * @var Resolver
	 */
	private $resolver;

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
	 * @return array
	 */
	public function apply( array $event ) {
		$sid    = (int) $event['source_id'];
		$mapper = $this->resolver->mapper();

		if ( 'delete' === $event['type'] ) {
			$local = $mapper->local( 'comment', $sid );
			if ( $local ) {
				wp_delete_comment( $local, true );
			}
			$mapper->delete( 'comment', $sid );
			return array(
				'status'   => $local ? 'applied' : 'noop',
				'local_id' => $local,
			);
		}

		$payload = (array) $event['payload'];
		$row     = $mapper->row( 'comment', $sid );
		if ( $row && (int) $row->source_version > (int) $event['version'] ) {
			return array(
				'status'   => 'skipped_stale',
				'local_id' => (int) $row->local_id,
			);
		}

		$post_ref   = Resolver::parse_token( $payload['post'] ?? null );
		$parent_ref = Resolver::parse_token( $payload['parent'] ?? null );
		if ( ! $post_ref ) {
			return array(
				'status'  => 'error',
				'code'    => 'invalid_payload',
				'message' => 'Comment has no post reference.',
			);
		}

		$missing = array();
		$post_id = $mapper->local( 'post', $post_ref[1] );
		if ( ! $post_id ) {
			$info      = $payload['refs']['posts'][ $post_ref[1] ] ?? array();
			$missing[] = array(
				'entity' => 'post',
				'id'     => $post_ref[1],
				'key'    => (string) ( $info['post_type'] ?? '' ),
			);
		}
		$parent_id = 0;
		if ( $parent_ref ) {
			$parent_id = $mapper->local( 'comment', $parent_ref[1] );
			if ( ! $parent_id ) {
				$missing[] = array(
					'entity' => 'comment',
					'id'     => $parent_ref[1],
					'key'    => '',
				);
			}
		}
		if ( $missing ) {
			return array(
				'status'  => 'missing_dependencies',
				'missing' => $missing,
			);
		}

		$f    = (array) $payload['fields'];
		$data = array(
			'comment_post_ID'      => $post_id,
			'comment_parent'       => $parent_id,
			'comment_author'       => (string) $f['comment_author'],
			'comment_author_email' => (string) $f['comment_author_email'],
			'comment_author_url'   => (string) $f['comment_author_url'],
			'comment_content'      => (string) $this->resolver->resolve( (string) $f['comment_content'] ),
			'comment_date'         => (string) $f['comment_date'],
			'comment_date_gmt'     => (string) $f['comment_date_gmt'],
			'comment_approved'     => (string) $f['comment_approved'],
			'comment_type'         => '' === (string) $f['comment_type'] ? 'comment' : (string) $f['comment_type'],
			'comment_karma'        => (int) $f['comment_karma'],
			'user_id'              => Users::resolve( $payload['user'] ?? null, false ),
			'comment_author_IP'    => '',
			'comment_agent'        => '',
		);

		$local = $mapper->local( 'comment', $sid );
		if ( $local ) {
			$data['comment_ID'] = $local;
			$res                = wp_update_comment( wp_slash( $data ), true );
			if ( is_wp_error( $res ) ) {
				return array(
					'status'  => 'error',
					'code'    => 'apply_failed',
					'message' => $res->get_error_message(),
				);
			}
		} else {
			$local = (int) wp_insert_comment( wp_slash( $data ) );
			if ( ! $local ) {
				return array(
					'status'  => 'error',
					'code'    => 'apply_failed',
					'message' => 'wp_insert_comment failed.',
				);
			}
		}

		// Exact dates and status (core recomputes GMT from the local timezone).
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->comments,
			array(
				'comment_date'     => $data['comment_date'],
				'comment_date_gmt' => $data['comment_date_gmt'],
				'comment_approved' => $data['comment_approved'],
			),
			array( 'comment_ID' => $local )
		);
		clean_comment_cache( $local );
		wp_update_comment_count( $post_id );

		$mapper->set( 'comment', $sid, $local );
		MetaWriter::sync( 'comment', $local, (array) ( $payload['meta'] ?? array() ), $this->resolver, array() );
		do_action( 'site_syncer_after_apply_comment', $local, $payload, $event, $this->resolver );

		$mapper->set(
			'comment',
			$sid,
			$local,
			array(
				'subtype'        => $data['comment_type'],
				'source_version' => (int) $event['version'],
				'content_hash'   => (string) $event['hash'],
			)
		);
		return array(
			'status'   => 'applied',
			'local_id' => $local,
		);
	}
}
