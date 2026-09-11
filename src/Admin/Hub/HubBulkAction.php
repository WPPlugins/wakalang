<?php
/**
 * Translation Hub bulk "create translation" POST handling.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Application\BulkTranslationDraftService;
use WakaLang\Permissions\TranslationPermissionService;

defined( 'ABSPATH' ) || exit;

/**
 * Parses cell-selection checkboxes, enforces caps/allow-list, and redirects
 * with a result summary (issue #443).
 */
class HubBulkAction {

	/**
	 * Language allow-list permission service.
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Bulk translation-draft creation service.
	 *
	 * @var BulkTranslationDraftService
	 */
	private $bulk_create;

	/**
	 * URL builder for redirect targets.
	 *
	 * @var HubUrlBuilder
	 */
	private $urls;

	/**
	 * Constructor.
	 *
	 * @param TranslationPermissionService $permissions Language allow-list.
	 * @param BulkTranslationDraftService  $bulk_create Bulk draft creator.
	 * @param HubUrlBuilder                $urls        Filter-state URL builder.
	 */
	public function __construct( TranslationPermissionService $permissions, BulkTranslationDraftService $bulk_create, HubUrlBuilder $urls ) {
		$this->permissions = $permissions;
		$this->bulk_create = $bulk_create;
		$this->urls        = $urls;
	}

	/**
	 * Dispatch a bulk "create translation" POST from the matrix form.
	 *
	 * @param HubRequestState $state Shared filter parsing (POST body carries filter fields).
	 * @return void
	 */
	public function handle( HubRequestState $state ) {
		if ( ! isset( $_POST[ HubController::BULK_CREATE_FIELD ] ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		check_admin_referer( PostTranslationMetaBox::CREATE_NONCE );

		$raw = isset( $_POST[ HubController::SELECTION_FIELD ] ) && is_array( $_POST[ HubController::SELECTION_FIELD ] ) ? array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			},
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bulk nonce verified above; each value sanitized before parse_selection().
			wp_unslash( $_POST[ HubController::SELECTION_FIELD ] )
		) : array();
		$user_id = get_current_user_id();
		$pairs   = array();

		foreach ( (array) $raw as $value ) {
			$pair = $this->parse_selection( (string) $value );

			if ( null === $pair ) {
				continue;
			}

			if ( ! current_user_can( 'edit_post', $pair['post_id'] ) ) {
				continue;
			}

			if ( ! $this->permissions->can_access_language( $user_id, $pair['language'] ) ) {
				continue;
			}

			$pairs[] = $pair;
		}

		$result = $this->bulk_create->create_for_pairs( $pairs );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above; re-parses hidden filter-state fields the matrix form carried through.
		$posted_filters = $state->filters_from_request( wp_unslash( $_POST ) );

		wp_safe_redirect(
			$this->urls->filtered_url(
				$posted_filters,
				array(),
				array(
					HubController::BULK_STATUS_VAR => 1,
					'created'                      => (int) $result['created'],
					'skipped'                      => (int) $result['skipped'],
				)
			)
		);
		exit;
	}

	/**
	 * Render the bulk-create result notice from the redirect's query args.
	 *
	 * @return void
	 */
	public function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only summary of an already-verified bulk action redirect; no state change.
		if ( ! isset( $_GET[ HubController::BULK_STATUS_VAR ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$created = isset( $_GET['created'] ) ? (int) $_GET['created'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$skipped = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of translation drafts created, 2: number of selections skipped. */
					__( 'Created %1$d translation draft(s); skipped %2$d.', 'wakalang' ),
					$created,
					$skipped
				)
			)
		);
	}

	/**
	 * Parse one `"{post_id}:{language_code}"` selection checkbox value.
	 *
	 * @param string $value Raw checkbox value.
	 * @return array{post_id:int,language:string}|null Null when malformed.
	 */
	public function parse_selection( $value ) {
		if ( 1 !== substr_count( $value, ':' ) ) {
			return null;
		}

		list( $post_id, $language ) = explode( ':', $value, 2 );
		$post_id                    = (int) $post_id;
		$language                   = sanitize_key( $language );

		if ( $post_id <= 0 || '' === $language ) {
			return null;
		}

		return array(
			'post_id'  => $post_id,
			'language' => $language,
		);
	}
}
