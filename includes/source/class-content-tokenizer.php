<?php
/**
 * Replaces attachment/post IDs inside post content with portable tokens.
 *
 * Handles block comment attributes, wp-image-N classes, caption IDs and
 * gallery shortcodes. URLs are handled separately by Tokens::tokenize_urls().
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Content tokenizer.
 */
final class ContentTokenizer {

	/**
	 * Block attribute keys holding IDs: block => [attr => kind].
	 * kind: post|list (list of post IDs).
	 *
	 * @return array
	 */
	private static function block_map() {
		return (array) apply_filters(
			'site_syncer_block_id_attributes',
			array(
				'core/image'      => array( 'id' => 'post' ),
				'core/gallery'    => array( 'ids' => 'list' ),
				'core/file'       => array( 'id' => 'post' ),
				'core/cover'      => array( 'id' => 'post' ),
				'core/media-text' => array( 'mediaId' => 'post' ),
				'core/video'      => array( 'id' => 'post' ),
				'core/audio'      => array( 'id' => 'post' ),
				'core/block'      => array( 'ref' => 'post' ),
				'core/navigation' => array( 'ref' => 'post' ),
				'core/site-logo'  => array( 'id' => 'post' ),
			)
		);
	}

	/**
	 * Tokenize content.
	 *
	 * @param string       $content Content.
	 * @param RefCollector $refs    Collector.
	 * @return string
	 */
	public static function tokenize( $content, RefCollector $refs ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		// Block comment attributes.
		if ( false !== strpos( $content, '<!-- wp:' ) ) {
			$map     = self::block_map();
			$content = preg_replace_callback(
				'/<!--\s+wp:([a-z0-9_\/-]+)\s+(\{.*?\})\s+(\/?)-->/s',
				function ( $m ) use ( $map, $refs ) {
					$name = false === strpos( $m[1], '/' ) ? 'core/' . $m[1] : $m[1];
					if ( ! isset( $map[ $name ] ) ) {
						return $m[0];
					}
					$attrs = json_decode( $m[2], true );
					if ( ! is_array( $attrs ) ) {
						return $m[0];
					}
					$changed = false;
					foreach ( $map[ $name ] as $attr => $kind ) {
						if ( ! isset( $attrs[ $attr ] ) ) {
							continue;
						}
						if ( 'list' === $kind && is_array( $attrs[ $attr ] ) ) {
							foreach ( $attrs[ $attr ] as $i => $id ) {
								$t = is_numeric( $id ) ? $refs->post( (int) $id, null, true ) : null;
								if ( $t ) {
									$attrs[ $attr ][ $i ] = $t;
									$changed              = true;
								}
							}
						} elseif ( is_numeric( $attrs[ $attr ] ) ) {
							$t = $refs->post( (int) $attrs[ $attr ], null, true );
							if ( $t ) {
								$attrs[ $attr ] = $t;
								$changed        = true;
							}
						}
					}
					if ( ! $changed ) {
						return $m[0];
					}
					return '<!-- wp:' . $m[1] . ' ' . serialize_block_attributes( $attrs ) . ' ' . $m[3] . '-->';
				},
				$content
			);
		}

		// wp-image-123 classes.
		$content = preg_replace_callback(
			'/\bwp-image-(\d+)\b/',
			function ( $m ) use ( $refs ) {
				$t = $refs->post( (int) $m[1] );
				return $t ? 'wp-image-' . $t : $m[0];
			},
			$content
		);

		// [caption id="attachment_123"].
		$content = preg_replace_callback(
			'/(\[caption[^\]]*?\bid=["\']attachment_)(\d+)/',
			function ( $m ) use ( $refs ) {
				$t = $refs->post( (int) $m[2] );
				return $t ? $m[1] . $t : $m[0];
			},
			$content
		);

		// [gallery ids="1,2" include="3,4"].
		$content = preg_replace_callback(
			'/\[gallery\b[^\]]*\]/',
			function ( $m ) use ( $refs ) {
				return preg_replace_callback(
					'/\b(ids|include|exclude)=(["\'])([\d,\s]+)\2/',
					function ( $a ) use ( $refs ) {
						return $a[1] . '=' . $a[2] . $refs->tokenize_id_list( $a[3] ) . $a[2];
					},
					$m[0]
				);
			},
			$content
		);

		return $content;
	}
}
