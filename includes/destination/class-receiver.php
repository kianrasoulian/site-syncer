<?php
/**
 * Applies incoming events idempotently.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Context;
use SiteSyncer\Installer;
use SiteSyncer\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Receiver.
 */
final class Receiver {

	const ENTITIES = array( 'post', 'term', 'comment', 'setting' );
	const TYPES    = array( 'upsert', 'delete' );

	/** Results that complete an event (replayed on duplicate delivery). */
	const FINAL = array( 'applied', 'noop', 'skipped_stale' );

	/**
	 * Mapper.
	 *
	 * @var Mapper
	 */
	private $mapper;

	/**
	 * Constructor.
	 *
	 * @param string $source_site Source UUID.
	 */
	public function __construct( $source_site ) {
		$this->mapper = new Mapper( $source_site );
	}

	/**
	 * Mapper.
	 *
	 * @return Mapper
	 */
	public function mapper() {
		return $this->mapper;
	}

	/**
	 * Validate an event's shape.
	 *
	 * @param mixed $e Event.
	 * @return string|null Error message.
	 */
	public static function validate( $e ) {
		if ( ! is_array( $e ) ) {
			return 'Event must be an object.';
		}
		if ( ! isset( $e['id'] ) || ! wp_is_uuid( (string) $e['id'] ) ) {
			return 'Invalid event id.';
		}
		if ( ! in_array( $e['type'] ?? '', self::TYPES, true ) ) {
			return 'Invalid event type.';
		}
		if ( ! in_array( $e['entity'] ?? '', self::ENTITIES, true ) ) {
			return 'Invalid entity.';
		}
		if ( ! isset( $e['source_id'] ) || ! is_int( $e['source_id'] ) || $e['source_id'] < 0 ) {
			return 'Invalid source_id.';
		}
		if ( 'setting' !== $e['entity'] && $e['source_id'] < 1 ) {
			return 'Invalid source_id.';
		}
		if ( ! isset( $e['version'] ) || ! is_int( $e['version'] ) ) {
			return 'Invalid version.';
		}
		if ( ! is_string( $e['key'] ?? null ) || strlen( $e['key'] ) > 191 || ( '' !== $e['key'] && ! preg_match( '/^[A-Za-z0-9_\-:]+$/', $e['key'] ) ) ) {
			return 'Invalid key.';
		}
		if ( ! is_string( $e['hash'] ?? null ) || ! preg_match( '/^[a-f0-9]{40}$/', $e['hash'] ) ) {
			return 'Invalid hash.';
		}
		if ( 'upsert' === $e['type'] && ! is_array( $e['payload'] ?? null ) ) {
			return 'Missing payload.';
		}
		return null;
	}

	/**
	 * Handle a batch.
	 *
	 * @param array $events Events.
	 * @return array Results.
	 */
	public function handle( array $events ) {
		$results = array();
		foreach ( $events as $event ) {
			$results[] = $this->handle_one( $event );
		}
		return $results;
	}

	/**
	 * Handle one event.
	 *
	 * @param mixed $event Event.
	 * @return array
	 */
	private function handle_one( $event ) {
		$error = self::validate( $event );
		if ( $error ) {
			return array(
				'id'      => is_array( $event ) && isset( $event['id'] ) && is_string( $event['id'] ) ? $event['id'] : '',
				'status'  => 'error',
				'code'    => 'invalid_payload',
				'message' => $error,
			);
		}

		global $wpdb;
		$table = Installer::table( 'received' );
		$prev  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_uuid = %s", $event['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery

		if ( $prev && in_array( $prev->status, self::FINAL, true ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET deliveries = deliveries + 1, updated_at = %s WHERE id = %d", current_time( 'mysql', true ), $prev->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			Logger::info( 'duplicate', sprintf( 'Duplicate delivery of event for %s #%d ignored.', $event['entity'], $event['source_id'] ), $this->ctx( $event, 'duplicate', (int) $prev->local_id ) );
			return array(
				'id'       => $event['id'],
				'status'   => 'duplicate',
				'local_id' => (int) $prev->local_id,
			);
		}

		$result = $this->apply( $event );
		$result = array_merge( array( 'id' => $event['id'] ), $result );

		$data = array(
			'event_uuid'  => $event['id'],
			'event_type'  => $event['type'],
			'entity_type' => $event['entity'],
			'source_id'   => (int) $event['source_id'],
			'entity_key'  => (string) $event['key'],
			'status'      => (string) $result['status'],
			'local_id'    => (int) ( $result['local_id'] ?? 0 ),
			'result'      => (string) wp_json_encode( array_diff_key( $result, array( 'id' => 1 ) ) ),
			'updated_at'  => current_time( 'mysql', true ),
		);
		if ( $prev ) {
			$data['deliveries'] = (int) $prev->deliveries + 1;
			$wpdb->update( $table, $data, array( 'id' => (int) $prev->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$data['received_at'] = current_time( 'mysql', true );
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$this->log( $event, $result );
		return $result;
	}

	/**
	 * Apply inside transaction, as import user, with capture suppressed.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function apply( array $event ) {
		global $wpdb;
		$resolver   = new Resolver( $this->mapper );
		$prev_user  = get_current_user_id();
		$use_tx     = (bool) apply_filters( 'site_syncer_use_transactions', true );
		$entity_key = 'post' === $event['entity'] && 'attachment' === $event['key'] ? 'attachment' : $event['entity'];

		wp_set_current_user( Users::import_user_id() );
		if ( $use_tx ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		try {
			do_action( 'site_syncer_before_apply', $event, $resolver );
			$result = Context::applying(
				function () use ( $event, $resolver ) {
					switch ( $event['entity'] ) {
						case 'post':
							return ( new PostImporter( $resolver ) )->apply( $event );
						case 'term':
							return ( new TermImporter( $resolver ) )->apply( $event );
						case 'comment':
							return ( new CommentImporter( $resolver ) )->apply( $event );
						case 'setting':
							return ( new SettingsImporter( $resolver ) )->apply( $event );
					}
					return array(
						'status'  => 'error',
						'code'    => 'unsupported_entity',
						'message' => 'Unsupported entity.',
					);
				}
			);
			if ( $use_tx ) {
				if ( 'error' === $result['status'] ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} else {
					$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			do_action( 'site_syncer_after_apply', $event, $result );
			return $result;
		} catch ( \Throwable $t ) {
			if ( $use_tx ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return array(
				'status'  => 'error',
				'code'    => 'exception',
				'message' => sprintf( '%s in %s:%d', $t->getMessage(), basename( $t->getFile() ), $t->getLine() ),
			);
		} finally {
			wp_set_current_user( $prev_user );
			unset( $entity_key );
		}
	}

	/**
	 * Log result.
	 *
	 * @param array $event  Event.
	 * @param array $result Result.
	 */
	private function log( array $event, array $result ) {
		$status = (string) $result['status'];
		$ctx    = $this->ctx( $event, 'error' === $status ? (string) ( $result['code'] ?? 'error' ) : $status, (int) ( $result['local_id'] ?? 0 ) );
		$label  = sprintf( '%s %s #%d', ucfirst( $event['entity'] ), $event['key'], $event['source_id'] );
		if ( 'error' === $status ) {
			Logger::error( $event['type'], $label . ': ' . ( $result['message'] ?? '' ), $ctx );
		} elseif ( in_array( $status, array( 'missing_dependencies', 'missing_files' ), true ) ) {
			Logger::info( $event['type'], $label . ': ' . $status . '.', $ctx );
		} else {
			Logger::info( $event['type'], $label . ' → #' . (int) ( $result['local_id'] ?? 0 ) . ': ' . $status . '.', $ctx );
		}
		if ( ! empty( $result['warnings'] ) ) {
			Logger::warning( $event['type'], $label . ': ' . implode( ' | ', (array) $result['warnings'] ), $ctx );
		}
	}

	/**
	 * Log context.
	 *
	 * @param array  $event    Event.
	 * @param string $result   Result.
	 * @param int    $local_id Local ID.
	 * @return array
	 */
	private function ctx( array $event, $result, $local_id ) {
		return array(
			'entity_type' => 'post' === $event['entity'] && 'attachment' === $event['key'] ? 'attachment' : $event['entity'],
			'entity_id'   => (int) $event['source_id'],
			'local_id'    => $local_id,
			'result'      => $result,
			'event_uuid'  => $event['id'],
		);
	}

	/**
	 * Manifest comparison for reconciliation.
	 *
	 * @param string $entity Entity.
	 * @param array  $items  [id, hash].
	 * @return array
	 */
	public function manifest( $entity, array $items ) {
		$out = array(
			'missing'  => array(),
			'outdated' => array(),
			'stub'     => array(),
		);
		foreach ( $items as $item ) {
			$sid   = (int) ( $item['id'] ?? 0 );
			$hash  = (string) ( $item['hash'] ?? '' );
			$local = $this->mapper->local( $entity, $sid );
			if ( ! $sid ) {
				continue;
			}
			if ( ! $local ) {
				$out['missing'][] = $sid;
				continue;
			}
			$row = $this->mapper->row( $entity, $sid );
			if ( $row->is_stub ) {
				$out['stub'][] = $sid;
			} elseif ( $row->content_hash !== $hash ) {
				$out['outdated'][] = $sid;
			} elseif ( 'post' === $entity && $row->local_modified ) {
				$post = get_post( $local );
				if ( $post && $post->post_modified_gmt !== $row->local_modified ) {
					$out['outdated'][] = $sid;
				}
			}
		}
		return $out;
	}

	/**
	 * Prune old received rows.
	 */
	public static function prune() {
		global $wpdb;
		$days = max( 1, (int) \SiteSyncer\Settings::get( 'log_retention_days', 30 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Installer::table( 'received' ) . ' WHERE updated_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}
}
