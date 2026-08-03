<?php
/**
 * Admin-triggered refresh of the multilingual SEO consistency observation.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Seo\SeoConsistencyObserver;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the update trigger of the SEO consistency diagnostic (issue #289) off
 * the front end (issue #436).
 *
 * The diagnostic needs the real `<head>` a front-end page emits — WakaLang emits
 * no canonical / Open Graph / Twitter / Schema tags itself, so the only truthful
 * source is a genuine front-end render, and WakaLang never makes an outbound
 * request of its own (PRODUCT_SPEC §2.3, enforced by the security invariants
 * test). Rendering the head in-process from cron or wp-admin is not equivalent
 * either: {@see \WakaLang\Frontend\FrontRequestGuard} deliberately switches the
 * link-localization filters off outside a real front-end request, so such a
 * render would report every language's URLs as unprefixed.
 *
 * So the fetch is made by the **administrator's browser**, same-origin, while
 * they are on a screen that displays the diagnostic (WakaLang → Tools, or
 * Site Health): `assets/admin/seo-consistency-scan.js` fetches each stale
 * language's home URL, cuts the response at `</head>` and posts it back here,
 * where {@see SeoConsistencyObserver} parses and records it. Consequences:
 *
 * - an ordinary front-end GET runs no probe code and writes no option, so the
 *   `alloptions` cache is no longer invalidated by visitor traffic and a
 *   full-page-cached site no longer has an undefined refresh trigger;
 * - the refresh happens when someone is actually about to read the result, which
 *   keeps it at least as fresh as the previous 6-hour, traffic-dependent window.
 *
 * The posted head is only ever parsed for signals — it is never stored or echoed
 * — and the URL each observation is attributed to is resolved server-side from
 * the language registry, never taken from the request.
 */
class SeoConsistencyScanController {

	/**
	 * Ajax action name (also the nonce action).
	 */
	const AJAX_ACTION = 'wakalang_seo_consistency_scan';

	/**
	 * Script handle.
	 */
	const HANDLE = 'wakalang-seo-consistency-scan';

	/**
	 * Largest head payload accepted, in bytes. A real `<head>` is orders of
	 * magnitude smaller; anything bigger is rejected rather than truncated, since
	 * a cut-off head would be analysed as "canonical missing" and produce a
	 * finding that describes the truncation rather than the site.
	 */
	const MAX_HEAD_BYTES = 524288;

	/**
	 * Observation service.
	 *
	 * @var SeoConsistencyObserver
	 */
	private $observer;

	/**
	 * Constructor.
	 *
	 * @param SeoConsistencyObserver $observer Observation service.
	 */
	public function __construct( SeoConsistencyObserver $observer ) {
		$this->observer = $observer;
	}

	/**
	 * Hook the enqueue and the ajax endpoint.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax' ) );
	}

	/**
	 * Enqueue the refresher on the screens that display the diagnostic, and only
	 * when at least one language is actually due for re-observation.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_diagnostic_screen( (string) $hook_suffix ) ) {
			return;
		}

		$targets = $this->observer->due_targets();

		if ( empty( $targets ) ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/admin/seo-consistency-scan.js', WAKALANG_PLUGIN_FILE ),
			array(),
			AdminAssets::asset_version( 'assets/admin/seo-consistency-scan.js' ),
			true
		);

		wp_localize_script(
			self::HANDLE,
			'wakalangSeoConsistencyScan',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::AJAX_ACTION ),
				'targets' => $targets,
			)
		);
	}

	/**
	 * Whether the current admin screen displays the SEO consistency check.
	 *
	 * The WakaLang Tools screen renders it in the Multilingual Doctor panel; the
	 * core Site Health screen renders it as a status test.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return bool
	 */
	private function is_diagnostic_screen( $hook_suffix ) {
		if ( 'site-health.php' === $hook_suffix ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection to scope a script; no state changes.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return ToolsPage::PAGE_SLUG === $page;
	}

	/**
	 * Record one language's fetched head.
	 *
	 * @return void
	 */
	public function handle_ajax() {
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run this scan.', 'wakalang' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() above.
		// sanitize_text_field, not sanitize_key: a language code may carry a
		// mixed-case region subtag (`en-GB`), which sanitize_key would fold to
		// lowercase and no longer match the registry. The registry lookup in
		// observe() is the actual validation.
		$language = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; the head is parsed for SEO signals by SeoHeadParser and never stored or echoed, so tag-stripping sanitisation would destroy the very markup under analysis.
		$head = isset( $_POST['head'] ) ? (string) wp_unslash( $_POST['head'] ) : '';

		if ( strlen( $head ) > self::MAX_HEAD_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The page head was too large to analyse.', 'wakalang' ) ), 413 );
		}

		// An empty body is not evidence of anything. Recording it would analyse as
		// "canonical missing" and pin that invented finding for the whole refresh
		// interval, so refuse it and let the next visit try again.
		if ( '' === trim( $head ) ) {
			wp_send_json_error( array( 'message' => __( 'The page head was empty.', 'wakalang' ) ), 400 );
		}

		if ( ! $this->observer->observe( $language, $head ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown language.', 'wakalang' ) ), 400 );
		}

		wp_send_json_success( array( 'language' => $language ) );
	}
}
