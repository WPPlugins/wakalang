<?php
/**
 * Answers 404 for explicitly retired term archives.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WP_Query;
use WakaLang\Translation\TermArchiveExclusion;

defined( 'ABSPATH' ) || exit;

/**
 * Explicit term meta, never missing language links, controls archive retirement.
 */
class TermArchiveExclusionGuard {

	use FrontRequestGuard;

	/**
	 * Whether this request was retired.
	 *
	 * @var bool
	 */
	private $flagged = false;

	/**
	 * Register front-end guards, independent of the query-filter setting.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'pre_handle_404', array( $this, 'maybe_404' ), 10, 2 );
		add_filter( 'redirect_canonical', array( $this, 'suppress_redirect' ) );
	}

	/**
	 * Retire only a main-query term archive, after language resolution.
	 *
	 * @param mixed $preempt Earlier 404 handler's result.
	 * @param mixed $query Main query.
	 * @return mixed
	 */
	public function maybe_404( $preempt, $query ) {
		if ( $preempt || ! $query instanceof WP_Query || ! $query->is_main_query() ) {
			return $preempt;
		}

		$this->flagged = false;

		$term = $query->get_queried_object();
		if ( ! $term instanceof \WP_Term || ! TermArchiveExclusion::is_excluded( $term->term_id ) ) {
			return $preempt;
		}

		$query->set_404();
		status_header( 404 );
		nocache_headers();
		$this->flagged = true;

		return true;
	}

	/**
	 * Prevent canonical redirection from resurrecting a retired archive.
	 *
	 * @param mixed $redirect Proposed redirect.
	 * @return mixed
	 */
	public function suppress_redirect( $redirect ) {
		return $this->flagged ? false : $redirect;
	}
}
