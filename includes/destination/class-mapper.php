<?php
/**
 * Stable Source → Destination entity mapping.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Mapper.
 */
final class Mapper {

	const META_SOURCE_ID   = '_site_syncer_source_id';
	const META_SOURCE_SITE = '_site_syncer_source_site';

	/**
	 * Source installation UUID of the current request.
	 *
	 * @var string
	 */
	private $site;

	/**
	 * Request-level cache: "entity:sid" => row|false.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Constructor.
	 *
	 * @param string $source_site Source site UUID.
	 */
	public function __construct( $source_site ) {
		$this->site = (string) $source_site;
	}

	/**
	 * Source site.
	 *
	 * @return string
	 */
	public function site() {
		return $this->site;
	}

	/**
	 * Raw map row.
	 *
	 * @param string $entity    Entity.
	 * @param int    $source_id Source ID.
	 * @return object|null
	 */
	public function row( $entity, $source_id ) {
		$k = $entity . ':' . (int) $source_id;
		if ( array_key_exists( $k, $this->cache ) ) {
			return $this->cache[ $k ] ? $this->cache[ $k ] : null;
		}
		global $wpdb;
		$row               = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Installer::table( 'map' ) . ' WHERE entity_type = %s AND source_site = %s AND source_id = %d', $entity, $this->site, (int) $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		$this->cache[ $k ] = $row ? $row : false;
		return $row ? $row : null;
	}

	/**
	 * Local ID for a source ID; drops mappings whose local object vanished.
	 *
	 * @param string $entity    post|term|comment|wpml_trid.
	 * @param int    $source_id Source ID.
	 * @return int
	 */
	public function local( $entity, $source_id ) {
		$row = $this->row( $entity, $source_id );
		if ( ! $row ) {
			return 0;
		}
		$id     = (int) $row->local_id;
		$exists = true;
		if ( 'post' === $entity ) {
			$exists = (bool) get_post( $id );
		} elseif ( 'term' === $entity ) {
			$t      = get_term( $id );
			$exists = $t && ! is_wp_error( $t );
		} elseif ( 'comment' === $entity ) {
			$exists = (bool) get_comment( $id );
		}
		if ( ! $exists ) {
			$this->delete( $entity, $source_id );
			return 0;
		}
		return $id;
	}

	/**
	 * Find source ID for a local object.
	 *
	 * @param string $entity   Entity.
	 * @param int    $local_id Local ID.
	 * @return object|null
	 */
	public function by_local( $entity, $local_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Installer::table( 'map' ) . ' WHERE entity_type = %s AND local_id = %d LIMIT 1', $entity, (int) $local_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Create or update a mapping.
	 *
	 * @param string $entity    Entity.
	 * @param int    $source_id Source ID.
	 * @param int    $local_id  Local ID.
	 * @param array  $fields    subtype, source_version, content_hash, local_modified, is_stub.
	 */
	public function set( $entity, $source_id, $local_id, array $fields = array() ) {
		global $wpdb;
		$table = Installer::table( 'map' );
		$data  = array_merge(
			array(
				'entity_type' => $entity,
				'source_site' => $this->site,
				'source_id'   => (int) $source_id,
				'local_id'    => (int) $local_id,
				'updated_at'  => current_time( 'mysql', true ),
			),
			$fields
		);
		$row   = $this->row( $entity, $source_id );
		if ( $row ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		unset( $this->cache[ $entity . ':' . (int) $source_id ] );

		$meta_type = in_array( $entity, array( 'post', 'term', 'comment' ), true ) ? $entity : null;
		if ( $meta_type ) {
			update_metadata( $meta_type, (int) $local_id, self::META_SOURCE_ID, (int) $source_id );
			update_metadata( $meta_type, (int) $local_id, self::META_SOURCE_SITE, $this->site );
		}
	}

	/**
	 * Remove a mapping.
	 *
	 * @param string $entity    Entity.
	 * @param int    $source_id Source ID.
	 */
	public function delete( $entity, $source_id ) {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Installer::table( 'map' ),
			array(
				'entity_type' => $entity,
				'source_site' => $this->site,
				'source_id'   => (int) $source_id,
			)
		);
		unset( $this->cache[ $entity . ':' . (int) $source_id ] );
	}

	/**
	 * Count mapped entities per type.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT entity_type, subtype, SUM(is_stub) stubs, COUNT(*) n FROM ' . Installer::table( 'map' ) . ' GROUP BY entity_type, subtype' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		return (array) $rows;
	}
}
