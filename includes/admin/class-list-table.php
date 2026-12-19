<?php
/**
 * Generic paginated, filterable list table over a plugin table.
 *
 * @package SiteSyncer
 */

namespace SiteSyncer\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table.
 */
final class ListTable extends \WP_List_Table {

	/**
	 * Config: table, columns, filters, search, render.
	 *
	 * @var array
	 */
	private $cfg;

	/**
	 * Constructor.
	 *
	 * @param array $cfg Config.
	 */
	public function __construct( array $cfg ) {
		$this->cfg = $cfg;
		parent::__construct(
			array(
				'singular' => 'site-syncer-row',
				'plural'   => 'site-syncer-rows',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		if ( ! empty( $this->cfg['bulk_actions'] ) ) {
			return array( 'cb' => '<input type="checkbox" />' ) + $this->cfg['columns'];
		}
		return $this->cfg['columns'];
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return (array) ( $this->cfg['bulk_actions'] ?? array() );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		if ( isset( $this->cfg['selectable'] ) && is_callable( $this->cfg['selectable'] ) && ! call_user_func( $this->cfg['selectable'], $item ) ) {
			return '';
		}
		return '<input type="checkbox" name="ids[]" value="' . (int) $item['id'] . '" />';
	}

	/**
	 * Current filter value.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function filter_value( $key ) {
		return isset( $_GET[ 'f_' . $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ 'f_' . $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Query rows.
	 */
	public function prepare_items() {
		global $wpdb;
		$table    = $this->cfg['table'];
		$per_page = 25;
		$page     = $this->get_pagenum();
		$where    = array( '1=1' );

		foreach ( array_keys( $this->cfg['filters'] ?? array() ) as $col ) {
			$v = $this->filter_value( $col );
			if ( '' !== $v ) {
				$where[] = $wpdb->prepare( "{$col} = %s", $v ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search && ! empty( $this->cfg['search'] ) ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$parts = array();
			foreach ( $this->cfg['search'] as $col ) {
				$parts[] = $wpdb->prepare( "{$col} LIKE %s", $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( ctype_digit( $search ) && ! empty( $this->cfg['id_search'] ) ) {
				foreach ( $this->cfg['id_search'] as $col ) {
					$parts[] = $wpdb->prepare( "{$col} = %d", (int) $search ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
			$where[] = '(' . implode( ' OR ', $parts ) . ')';
		}
		$sql_where = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}" ); // phpcs:ignore WordPress.DB
		$this->items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which || empty( $this->cfg['filters'] ) ) {
			return;
		}
		echo '<div class="alignleft actions">';
		foreach ( $this->cfg['filters'] as $col => $options ) {
			$current = $this->filter_value( $col );
			echo '<select name="f_' . esc_attr( $col ) . '"><option value="">' . esc_html( ucfirst( str_replace( '_', ' ', $col ) ) ) . ': all</option>';
			foreach ( $options as $opt ) {
				echo '<option value="' . esc_attr( $opt ) . '"' . selected( $current, $opt, false ) . '>' . esc_html( $opt ) . '</option>';
			}
			echo '</select>';
		}
		submit_button( 'Filter', '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Default column.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 * @return string
	 */
	protected function column_default( $item, $column ) {
		if ( isset( $this->cfg['render'] ) && is_callable( $this->cfg['render'] ) ) {
			$out = call_user_func( $this->cfg['render'], $item, $column );
			if ( null !== $out ) {
				return $out;
			}
		}
		return esc_html( (string) ( $item[ $column ] ?? '' ) );
	}

	/**
	 * Empty message.
	 */
	public function no_items() {
		echo esc_html( $this->cfg['empty'] ?? 'Nothing here yet.' );
	}
}
