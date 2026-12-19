<?php
/**
 * Portable tokens for IDs and site URLs.
 *
 * Source replaces local IDs/URLs with tokens; Destination resolves them.
 * Tokens are applied on unserialized PHP values, never on serialized strings.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Tokens.
 */
final class Tokens {

	/** Embedded ref token: {{sitesyncer:post:12}}. */
	const RE_REF = '/\{\{sitesyncer:(post|term|comment):(\d+)\}\}/';

	/** JSON-number ref token incl. quotes: "{{sitesyncer:post:12:n}}". */
	const RE_REF_NUM = '/"\{\{sitesyncer:(post|term|comment):(\d+):n\}\}"/';

	/** Whole-value ref token. */
	const RE_REF_EXACT = '/^\{\{sitesyncer:(post|term|comment):(\d+)(?::n)?\}\}$/';

	/** URL token. */
	const RE_URL = '/\{\{sitesyncer:url:(uploads|home|site)(_esc)?\}\}/';

	/**
	 * Cached source URL patterns.
	 *
	 * @var array|null
	 */
	private static $source_patterns = null;

	/**
	 * Build a ref token.
	 *
	 * @param string $type    post|term|comment.
	 * @param int    $id      ID.
	 * @param bool   $numeric JSON numeric form.
	 * @return string
	 */
	public static function ref( $type, $id, $numeric = false ) {
		return '{{sitesyncer:' . $type . ':' . (int) $id . ( $numeric ? ':n' : '' ) . '}}';
	}

	/**
	 * URL bases of this site.
	 *
	 * @return array<string,string>
	 */
	public static function url_bases() {
		$uploads = wp_upload_dir( null, false );
		$bases   = array(
			'uploads' => untrailingslashit( (string) $uploads['baseurl'] ),
			'home'    => untrailingslashit( home_url() ),
			'site'    => untrailingslashit( site_url() ),
		);
		if ( $bases['site'] === $bases['home'] ) {
			unset( $bases['site'] );
		}
		return $bases;
	}

	/**
	 * Source-side regex → token pairs, longest first.
	 *
	 * @return array<string,string>
	 */
	private static function source_patterns() {
		if ( null !== self::$source_patterns ) {
			return self::$source_patterns;
		}
		$pairs = array();
		foreach ( self::url_bases() as $name => $url ) {
			$no_scheme = preg_replace( '#^https?://#i', '', $url );
			foreach ( array( 'http://', 'https://' ) as $scheme ) {
				$plain                = $scheme . $no_scheme;
				$pairs[ $plain ]      = '{{sitesyncer:url:' . $name . '}}';
				$escaped              = str_replace( '/', '\\/', $plain );
				$pairs[ $escaped ]    = '{{sitesyncer:url:' . $name . '_esc}}';
			}
		}
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$patterns = array();
		foreach ( $pairs as $search => $token ) {
			$patterns[ '#' . preg_quote( $search, '#' ) . '(?![A-Za-z0-9\-]|\.[A-Za-z0-9\-])#i' ] = $token;
		}
		self::$source_patterns = $patterns;
		return $patterns;
	}

	/**
	 * Replace this site's URLs with tokens (Source).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function tokenize_urls( $value ) {
		if ( ! is_string( $value ) || '' === $value || false === stripos( $value, '//' ) && false === stripos( $value, '\\/\\/' ) ) {
			return $value;
		}
		foreach ( self::source_patterns() as $re => $token ) {
			$value = preg_replace( $re, $token, $value );
		}
		return $value;
	}

	/**
	 * Replace URL tokens with this site's URLs (Destination).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function detokenize_urls( $value ) {
		if ( ! is_string( $value ) || false === strpos( $value, '{{sitesyncer:url:' ) ) {
			return $value;
		}
		$bases = self::url_bases();
		return preg_replace_callback(
			self::RE_URL,
			function ( $m ) use ( $bases ) {
				$url = isset( $bases[ $m[1] ] ) ? $bases[ $m[1] ] : $bases['home'];
				return empty( $m[2] ) ? $url : str_replace( '/', '\\/', $url );
			},
			$value
		);
	}

	/**
	 * Recursively map every string in a value.
	 *
	 * @param mixed    $value    Value.
	 * @param callable $callback fn(string): mixed.
	 * @return mixed
	 * @throws UnsafeValueException When an object is found.
	 */
	public static function map_strings( $value, callable $callback ) {
		if ( is_string( $value ) ) {
			return $callback( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::map_strings( $v, $callback );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			throw new UnsafeValueException( 'Value contains a PHP object (' . esc_html( get_class( $value ) ) . ').' );
		}
		return $value;
	}

	/**
	 * Unserialize without instantiating objects.
	 *
	 * @param mixed $value Raw DB value.
	 * @return mixed
	 */
	public static function safe_unserialize( $value ) {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}
		$result = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return ( false === $result && 'b:0;' !== trim( $value ) ) ? $value : $result;
	}
}
