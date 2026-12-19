<?php
/**
 * Applies term definitions and term events.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

defined( 'ABSPATH' ) || exit;

/**
 * Term importer.
 */
final class TermImporter {

	/**
	 * Resolver.
	 *
	 * @var Resolver
	 */
	private $resolver;

	/**
	 * Definitions available in the current event: sid => def.
	 *
	 * @var array
	 */
	private $defs = array();

	/**
	 * Applied in this request: sid => local id.
	 *
	 * @var array<int,int>
	 */
	private static $applied = array();

	/**
	 * Warnings.
	 *
	 * @var string[]
	 */
	public $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param Resolver $resolver Resolver.
	 */
	public function __construct( Resolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Apply all embedded definitions (parents first).
	 *
	 * @param array $defs sid => def.
	 */
	public function ensure( $defs ) {
		$this->defs = array();
		foreach ( (array) $defs as $sid => $def ) {
			if ( is_array( $def ) && isset( $def['taxonomy'], $def['name'] ) ) {
				$this->defs[ (int) $sid ] = $def;
			}
		}
		foreach ( array_keys( $this->defs ) as $sid ) {
			$this->apply_def( $sid, array() );
		}
	}

	/**
	 * Apply one definition.
	 *
	 * @param int   $sid   Source term ID.
	 * @param array $chain Recursion guard.
	 * @return int Local term ID (0 on failure).
	 */
	public function apply_def( $sid, array $chain ) {
		$sid = (int) $sid;
		if ( isset( self::$applied[ $sid ] ) ) {
			return self::$applied[ $sid ];
		}
		if ( ! isset( $this->defs[ $sid ] ) ) {
			return $this->resolver->mapper()->local( 'term', $sid );
		}
		if ( in_array( $sid, $chain, true ) ) {
			$this->warnings[] = sprintf( 'Circular term hierarchy at source term #%d.', $sid );
			return 0;
		}
		$def    = $this->defs[ $sid ];
		$tax    = (string) $def['taxonomy'];
		$mapper = $this->resolver->mapper();

		if ( ! taxonomy_exists( $tax ) ) {
			$this->warnings[] = sprintf( 'Taxonomy "%s" is not registered on the destination; term #%d skipped.', $tax, $sid );
			return 0;
		}

		$parent = 0;
		if ( ! empty( $def['parent'] ) ) {
			$chain[] = $sid;
			$parent  = $this->apply_def( (int) $def['parent'], $chain );
			if ( ! $parent ) {
				$this->warnings[] = sprintf( 'Parent of term "%s" (source #%d) is not available.', $def['name'], (int) $def['parent'] );
			}
		}

		$local = $mapper->local( 'term', $sid );
		$args  = array(
			'slug'        => (string) $def['slug'],
			'description' => (string) $this->resolver->resolve( (string) ( $def['description'] ?? '' ) ),
			'parent'      => (int) $parent,
		);

		if ( ! $local ) {
			$existing = get_term_by( 'slug', $def['slug'], $tax );
			if ( $existing && ! $mapper->by_local( 'term', (int) $existing->term_id ) ) {
				$local = (int) $existing->term_id;
			}
		}

		if ( $local ) {
			$current = get_term( $local, $tax );
			if ( ! $current || is_wp_error( $current ) ) {
				$local = 0;
			} elseif ( $current->name !== $def['name'] || $current->slug !== $args['slug'] || $current->description !== $args['description'] || (int) $current->parent !== $args['parent'] ) {
				$res = wp_update_term( $local, $tax, array_merge( $args, array( 'name' => (string) $def['name'] ) ) );
				if ( is_wp_error( $res ) ) {
					$this->warnings[] = sprintf( 'Term "%s" update failed: %s', $def['name'], $res->get_error_message() );
				}
			}
		}

		if ( ! $local ) {
			$res = wp_insert_term( (string) $def['name'], $tax, $args );
			if ( is_wp_error( $res ) ) {
				$existing_id = (int) $res->get_error_data( 'term_exists' );
				if ( $existing_id && ! $mapper->by_local( 'term', $existing_id ) ) {
					$local = $existing_id;
				} else {
					$this->warnings[] = sprintf( 'Term "%s" could not be created: %s', $def['name'], $res->get_error_message() );
					return 0;
				}
			} else {
				$local = (int) $res['term_id'];
			}
		}

		MetaWriter::sync( 'term', $local, (array) ( $def['meta'] ?? array() ), $this->resolver, array() );
		$mapper->set(
			'term',
			$sid,
			$local,
			array(
				'subtype' => $tax,
				'is_stub' => 0,
			)
		);
		clean_term_cache( $local, $tax );
		self::$applied[ $sid ] = $local;

		do_action( 'site_syncer_after_apply_term', $local, $def, $this->resolver );
		return $local;
	}

	/**
	 * Apply a term event.
	 *
	 * @param array $event Event.
	 * @return array Result.
	 */
	public function apply( array $event ) {
		$sid    = (int) $event['source_id'];
		$mapper = $this->resolver->mapper();

		if ( 'delete' === $event['type'] ) {
			$local = $mapper->local( 'term', $sid );
			if ( ! $local ) {
				return array( 'status' => 'noop' );
			}
			$term = get_term( $local );
			if ( $term && ! is_wp_error( $term ) ) {
				wp_delete_term( $local, $term->taxonomy );
			}
			$mapper->delete( 'term', $sid );
			return array(
				'status'   => 'applied',
				'local_id' => $local,
			);
		}

		$payload = (array) $event['payload'];
		$tax     = (string) ( $payload['taxonomy'] ?? '' );
		if ( ! taxonomy_exists( $tax ) ) {
			return array(
				'status'  => 'error',
				'code'    => 'unknown_taxonomy',
				'message' => sprintf( 'Taxonomy "%s" is not registered on the destination.', $tax ),
			);
		}
		$row = $mapper->row( 'term', $sid );
		if ( $row && (int) $row->source_version > (int) $event['version'] ) {
			return array(
				'status'   => 'skipped_stale',
				'local_id' => (int) $row->local_id,
			);
		}

		unset( self::$applied[ $sid ] );
		$this->ensure( (array) ( $payload['refs']['terms'] ?? array() ) );
		$local = isset( self::$applied[ $sid ] ) ? self::$applied[ $sid ] : 0;
		if ( ! $local ) {
			return array(
				'status'   => 'error',
				'code'     => 'apply_failed',
				'message'  => $this->warnings
					? implode( ' | ', $this->warnings )
					: ( isset( $payload['refs']['terms'][ $sid ] ) || isset( $payload['refs']['terms'][ (string) $sid ] )
						? sprintf( 'Term #%d could not be created or found.', $sid )
						: sprintf( 'The event does not contain the definition of term #%d (it carries %s).', $sid, implode( ', ', array_map( 'intval', array_keys( (array) ( $payload['refs']['terms'] ?? array() ) ) ) ) ) ),
			);
		}
		$mapper->set(
			'term',
			$sid,
			$local,
			array(
				'subtype'        => $tax,
				'source_version' => (int) $event['version'],
				'content_hash'   => (string) $event['hash'],
			)
		);
		return array(
			'status'   => 'applied',
			'local_id' => $local,
			'warnings' => $this->warnings,
		);
	}
}
