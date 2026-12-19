<?php
/**
 * Applies allow-listed structure settings. Nothing else is ever written.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

defined( 'ABSPATH' ) || exit;

/**
 * Settings importer.
 */
final class SettingsImporter {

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
	 * Options the Destination accepts.
	 *
	 * @return string[]
	 */
	public static function allowed() {
		return (array) apply_filters( 'site_syncer_destination_allowed_options', array( 'show_on_front', 'page_on_front', 'page_for_posts', 'sticky_posts', 'nav_menu_locations' ) );
	}

	/**
	 * Apply.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	public function apply( array $event ) {
		$key = (string) $event['key'];
		if ( ! in_array( $key, self::allowed(), true ) || in_array( $key, array( 'siteurl', 'home', 'blog_public', 'active_plugins', 'template', 'stylesheet' ), true ) ) {
			return array(
				'status'  => 'error',
				'code'    => 'unsupported_entity',
				'message' => sprintf( 'Setting "%s" is not accepted by the destination.', $key ),
			);
		}
		if ( 'delete' === $event['type'] ) {
			return array( 'status' => 'noop' );
		}

		$payload = (array) $event['payload'];
		$refs    = (array) ( $payload['refs'] ?? array() );
		$terms   = new TermImporter( $this->resolver );
		$terms->ensure( (array) ( $refs['terms'] ?? array() ) );

		$stubs   = array();
		$mapper  = $this->resolver->mapper();
		foreach ( (array) ( $refs['posts'] ?? array() ) as $sid => $info ) {
			if ( ! $mapper->local( 'post', (int) $sid ) ) {
				$stubs[] = array(
					'entity' => 'post',
					'id'     => (int) $sid,
					'key'    => (string) ( $info['post_type'] ?? '' ),
				);
			}
		}
		if ( $stubs ) {
			// Let the referenced content arrive first, then retry this setting.
			return array(
				'status'  => 'missing_dependencies',
				'missing' => $stubs,
			);
		}

		$value    = $this->resolver->resolve( $payload['value'] ?? null );
		$warnings = $terms->warnings;

		switch ( $key ) {
			case 'show_on_front':
				update_option( 'show_on_front', 'page' === $value ? 'page' : 'posts' );
				break;
			case 'page_on_front':
			case 'page_for_posts':
				update_option( $key, (int) $value );
				break;
			case 'sticky_posts':
				update_option( 'sticky_posts', array_values( array_filter( array_map( 'intval', (array) $value ) ) ) );
				break;
			case 'nav_menu_locations':
				if ( ( $payload['stylesheet'] ?? '' ) !== get_option( 'stylesheet' ) ) {
					return array(
						'status'   => 'applied',
						'warnings' => array( sprintf( 'Menu locations not applied: source theme "%s" differs from destination theme "%s".', $payload['stylesheet'] ?? '', get_option( 'stylesheet' ) ) ),
					);
				}
				$locations = (array) get_theme_mod( 'nav_menu_locations', array() );
				foreach ( (array) $value as $loc => $term_id ) {
					if ( (int) $term_id ) {
						$locations[ $loc ] = (int) $term_id;
					}
				}
				set_theme_mod( 'nav_menu_locations', $locations );
				break;
			default:
				update_option( $key, $value );
		}

		do_action( 'site_syncer_after_apply_setting', $key, $value, $payload, $this->resolver );
		return array(
			'status'   => 'applied',
			'warnings' => $warnings,
		);
	}
}
