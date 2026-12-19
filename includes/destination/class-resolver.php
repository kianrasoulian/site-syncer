<?php
/**
 * Resolves portable tokens into Destination IDs and URLs.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Util\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Resolver.
 */
final class Resolver {

	/**
	 * Mapper.
	 *
	 * @var Mapper
	 */
	private $mapper;

	/**
	 * Unresolved refs "type:id" => true.
	 *
	 * @var array<string,bool>
	 */
	private $unresolved = array();

	/**
	 * Constructor.
	 *
	 * @param Mapper $mapper Mapper.
	 */
	public function __construct( Mapper $mapper ) {
		$this->mapper = $mapper;
	}

	/**
	 * Local ID or 0.
	 *
	 * @param string $type Type.
	 * @param int    $sid  Source ID.
	 * @return int
	 */
	public function id( $type, $sid ) {
		$local = $this->mapper->local( $type, (int) $sid );
		if ( ! $local ) {
			$this->unresolved[ $type . ':' . (int) $sid ] = true;
		}
		return $local;
	}

	/**
	 * Parse a whole-value ref token.
	 *
	 * @param mixed $value Value.
	 * @return array|null [type, id]
	 */
	public static function parse_token( $value ) {
		if ( is_string( $value ) && preg_match( Tokens::RE_REF_EXACT, $value, $m ) ) {
			return array( $m[1], (int) $m[2] );
		}
		return null;
	}

	/**
	 * Resolve any value recursively.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public function resolve( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = $this->resolve( $v );
			}
			return $value;
		}
		if ( ! is_string( $value ) || false === strpos( $value, '{{sitesyncer:' ) ) {
			return $value;
		}
		$token = self::parse_token( $value );
		if ( $token ) {
			return $this->id( $token[0], $token[1] );
		}
		$self  = $this;
		$value = preg_replace_callback(
			Tokens::RE_REF_NUM,
			function ( $m ) use ( $self ) {
				return (string) $self->id( $m[1], (int) $m[2] );
			},
			$value
		);
		$value = preg_replace_callback(
			Tokens::RE_REF,
			function ( $m ) use ( $self ) {
				return (string) $self->id( $m[1], (int) $m[2] );
			},
			$value
		);
		return Tokens::detokenize_urls( $value );
	}

	/**
	 * Unresolved references.
	 *
	 * @return string[]
	 */
	public function unresolved() {
		return array_keys( $this->unresolved );
	}

	/**
	 * Mapper.
	 *
	 * @return Mapper
	 */
	public function mapper() {
		return $this->mapper;
	}
}
