<?php
/**
 * Translation Hub filter parsing and scoped matrix fetch.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Translation\TranslationHubMatrix;
use WakaLang\Translation\TranslationHubQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Pure filter parsing plus the shared preamble before render/export diverge.
 */
class HubRequestState {

	/**
	 * Matrix row builder.
	 *
	 * @var TranslationHubMatrix
	 */
	private $matrix;

	/**
	 * Language allow-list permission service.
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Constructor.
	 *
	 * @param TranslationHubMatrix         $matrix      Matrix row builder.
	 * @param TranslationPermissionService $permissions Language allow-list.
	 */
	public function __construct( TranslationHubMatrix $matrix, TranslationPermissionService $permissions ) {
		$this->matrix      = $matrix;
		$this->permissions = $permissions;
	}

	/**
	 * Parse and sanitize filter/paging/sort state from a `$_GET`-shaped array.
	 *
	 * @param array<string,mixed> $get Raw request array.
	 * @return array{post_type:string,language:string,status:string,search:string,updated_since:string,updated_until:string,orderby:string,order:string,paged:int}
	 */
	public function filters_from_request( array $get ) {
		return array(
			'post_type'     => isset( $get['post_type'] ) ? sanitize_key( wp_unslash( $get['post_type'] ) ) : '',
			'language'      => isset( $get['language'] ) ? sanitize_key( wp_unslash( $get['language'] ) ) : '',
			'status'        => isset( $get['status'] ) ? sanitize_key( wp_unslash( $get['status'] ) ) : '',
			'search'        => isset( $get['search'] ) ? sanitize_text_field( wp_unslash( $get['search'] ) ) : '',
			'updated_since' => $this->sanitize_date( isset( $get['updated_since'] ) ? $get['updated_since'] : '' ),
			'updated_until' => $this->sanitize_date( isset( $get['updated_until'] ) ? $get['updated_until'] : '' ),
			'orderby'       => $this->sanitize_orderby( isset( $get['orderby'] ) ? $get['orderby'] : '' ),
			'order'         => $this->sanitize_order( isset( $get['order'] ) ? $get['order'] : '' ),
			'paged'         => isset( $get['paged'] ) ? max( 1, (int) $get['paged'] ) : 1,
		);
	}

	/**
	 * Parse `$get` into filters, scope to the user's language allow-list, and fetch.
	 *
	 * @param array<string,mixed> $get      Raw request array.
	 * @param int                 $per_page Page size.
	 * @param int|null            $page     Page number, or null to use the request's `paged`.
	 * @return array{filters:array<string,mixed>,result:array<string,mixed>}
	 */
	public function scoped_result( array $get, $per_page, $page = null ) {
		$filters = $this->filters_from_request( $get );
		$filters = $this->scope_filters_to_allowed_languages( $filters, get_current_user_id() );
		$page    = null === $page ? $filters['paged'] : (int) $page;

		$result              = $this->matrix->fetch( $filters, $page, $per_page );
		$result['languages'] = $this->visible_languages( $result['languages'], get_current_user_id() );

		return array(
			'filters' => $filters,
			'result'  => $result,
		);
	}

	/**
	 * Reset the `language` filter when it names a language outside the allow-list.
	 *
	 * @param array<string,mixed> $filters Filter state.
	 * @param int                 $user_id Current user id.
	 * @return array<string,mixed>
	 */
	private function scope_filters_to_allowed_languages( array $filters, $user_id ) {
		if ( '' === $filters['language'] || $this->permissions->can_access_language( $user_id, $filters['language'] ) ) {
			return $filters;
		}

		$filters['language'] = '';

		return $filters;
	}

	/**
	 * Language columns visible to the current user.
	 *
	 * @param \WakaLang\Language\Language[] $languages Enabled languages from fetch().
	 * @param int                           $user_id   Current user id.
	 * @return \WakaLang\Language\Language[]
	 */
	public function visible_languages( array $languages, $user_id ) {
		$permissions = $this->permissions;

		return array_values(
			array_filter(
				$languages,
				static function ( $language ) use ( $permissions, $user_id ) {
					return $permissions->can_access_language( $user_id, $language->code() );
				}
			)
		);
	}

	/**
	 * Validate a `Y-m-d` date filter value.
	 *
	 * @param mixed $value Raw request value.
	 * @return string
	 */
	private function sanitize_date( $value ) {
		$value = is_string( $value ) ? trim( wp_unslash( $value ) ) : '';

		return ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) ? $value : '';
	}

	/**
	 * Validate an `orderby` filter value.
	 *
	 * @param mixed $value Raw request value.
	 * @return string
	 */
	private function sanitize_orderby( $value ) {
		$value = is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';

		return isset( TranslationHubQuery::SORTABLE_COLUMNS[ $value ] ) ? $value : TranslationHubQuery::DEFAULT_ORDERBY;
	}

	/**
	 * Validate an `order` filter value.
	 *
	 * @param mixed $value Raw request value.
	 * @return string 'ASC' or 'DESC'.
	 */
	private function sanitize_order( $value ) {
		$value = is_string( $value ) ? strtoupper( sanitize_key( wp_unslash( $value ) ) ) : '';

		return in_array( $value, array( 'ASC', 'DESC' ), true ) ? $value : TranslationHubQuery::DEFAULT_ORDER;
	}
}
