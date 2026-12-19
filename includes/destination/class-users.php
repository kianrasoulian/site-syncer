<?php
/**
 * Maps Source authors to Destination users. Users are never synchronized.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Destination;

use SiteSyncer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Users.
 */
final class Users {

	/**
	 * User that applies incoming changes (needs unfiltered_html).
	 *
	 * @return int
	 */
	public static function import_user_id() {
		$id = (int) Settings::get( 'import_user', 0 );
		if ( $id && get_userdata( $id ) ) {
			return $id;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		return $admins ? (int) $admins[0] : 0;
	}

	/**
	 * Local user ID for a Source author.
	 *
	 * @param array|null $author login, email.
	 * @param bool       $fallback Use the import user when not found.
	 * @return int
	 */
	public static function resolve( $author, $fallback = true ) {
		if ( is_array( $author ) ) {
			if ( ! empty( $author['login'] ) ) {
				$u = get_user_by( 'login', $author['login'] );
				if ( $u ) {
					return (int) $u->ID;
				}
			}
			if ( ! empty( $author['email'] ) ) {
				$u = get_user_by( 'email', $author['email'] );
				if ( $u ) {
					return (int) $u->ID;
				}
			}
		}
		return $fallback ? self::import_user_id() : 0;
	}
}
