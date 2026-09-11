<?php
/**
 * Translation Hub URL builder preserving GET filter/sort state.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Builds shareable Hub URLs (pagination, sort, CSV export).
 */
class HubUrlBuilder {

	/**
	 * Build a Translation Hub URL from filter/sort state.
	 *
	 * @param array<string,mixed> $filters   Current filter/sort state.
	 * @param string[]            $exclude   Filter keys to drop entirely.
	 * @param array<string,mixed> $overrides Keys to set (or overwrite) after filtering.
	 * @return string
	 */
	public function filtered_url( array $filters, array $exclude, array $overrides ) {
		$args = array();
		foreach ( $filters as $key => $value ) {
			if ( in_array( $key, $exclude, true ) || '' === $value ) {
				continue;
			}
			$args[ $key ] = $value;
		}

		return add_query_arg( array_merge( $args, $overrides ), menu_page_url( HubController::PAGE_SLUG, false ) );
	}

	/**
	 * Build the URL that sorts by `$column`, preserving filters and toggling direction.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @param string              $column  Target sort column.
	 * @return string
	 */
	public function sort_url( array $filters, $column ) {
		$next_order = ( $filters['orderby'] === $column && 'ASC' === $filters['order'] ) ? 'DESC' : 'ASC';

		return $this->filtered_url(
			$filters,
			array( 'paged', 'orderby', 'order' ),
			array(
				'orderby' => $column,
				'order'   => $next_order,
			)
		);
	}

	/**
	 * The CSV export URL for the current filters.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @return string
	 */
	public function export_csv_url( array $filters ) {
		return $this->filtered_url( $filters, array( 'paged' ), array( HubController::EXPORT_VAR => 'csv' ) );
	}

	/**
	 * Build the URL for a given page number, preserving filters.
	 *
	 * @param array<string,mixed> $filters Current filter state.
	 * @param int                 $page    Target page number.
	 * @return string
	 */
	public function page_url( array $filters, $page ) {
		return $this->filtered_url( $filters, array( 'paged' ), array( 'paged' => max( 1, (int) $page ) ) );
	}
}
