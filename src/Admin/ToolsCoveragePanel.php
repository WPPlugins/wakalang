<?php
/**
 * "Translation coverage" panel for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Translation\CoverageReport;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the translation coverage report and confirms stale selections.
 *
 * GET requests read the bounded report. ToolsPage owns the shared capability
 * and admin nonce boundary, then dispatches preview/apply POSTs to handle().
 * Preview binds the visible page and source state to user/session nonces;
 * application delegates permission/state checks and guarded writes to
 * NeedsUpdateResolutionService. The shared action fields and COVERAGE_TAB keep
 * the Tools screen's form and redirect contracts in one place.
 *
 * ## Role split with the Translation Hub (issue #284)
 * This panel stays the quick, cheap-to-load "how many are left" summary (one
 * COUNT query per language, untranslated/needs-update only).
 * {@see TranslationHubPage} is the fuller operations view: every post type,
 * every status, and the create-translation/edit actions in place. This panel
 * links out to it rather than growing into it.
 */
class ToolsCoveragePanel {

	/**
	 * Untranslated-content coverage report.
	 *
	 * @var CoverageReport
	 */
	private $coverage;

	/**
	 * Confirmation and resolution service.
	 *
	 * @var \WakaLang\Application\NeedsUpdateResolutionService|null
	 */
	private $resolver;

	/**
	 * Selected confirmation rows for this request.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private $confirmation;


	/**
	 * Constructor.
	 *
	 * @param CoverageReport                                          $coverage Untranslated-content coverage report.
	 * @param \WakaLang\Application\NeedsUpdateResolutionService|null $resolver Confirmation service.
	 */
	public function __construct( CoverageReport $coverage, ?\WakaLang\Application\NeedsUpdateResolutionService $resolver = null ) {
		$this->resolver = $resolver;
		$this->coverage = $coverage;
	}

	/**
	 * Render the "Translation coverage" section (PRODUCT_SPEC §9.6 / §2.2).
	 *
	 * A per-language summary of how many published, default-language posts still
	 * lack a translation into each language, each with a drill-down link. The
	 * summary runs only cheap COUNT queries; the bounded, paged row enumeration
	 * runs only when an admin drills into a single language.
	 *
	 * @return void
	 */
	public function render() {
		if ( null !== $this->confirmation ) {
			$this->render_confirmation();
			return;
		}
		$summary = $this->coverage->summary();

		?>
		<h2><?php esc_html_e( 'Translation coverage', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Published posts and pages in the default language that have no translation yet. Use this to track manual translation progress.', 'wakalang' ); ?>
			<a href="<?php echo esc_url( $this->hub_url() ); ?>"><?php esc_html_e( 'Open the Translation Hub for the full matrix.', 'wakalang' ); ?></a>
		</p>
		<?php

		if ( empty( $summary ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to see its translation coverage.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filter (GET).
		$selected = isset( $_GET['wakalang_coverage'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_coverage'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filter (GET).
		$selected_stale = isset( $_GET['wakalang_coverage_stale'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_coverage_stale'] ) ) : '';
		?>
		<table class="widefat striped" style="max-width:40em;">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Untranslated', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Needs update', 'wakalang' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wakalang' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $summary as $row ) : ?>
					<?php $code = $row['language']->code(); ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row['language']->display_name() ); ?></th>
						<td><?php echo esc_html( number_format_i18n( (int) $row['count'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['needs_update_count'] ) ); ?></td>
						<td>
							<?php if ( (int) $row['count'] > 0 ) : ?>
								<a href="<?php echo esc_url( $this->url( $code ) ); ?>"><?php esc_html_e( 'View untranslated', 'wakalang' ); ?></a>
								·
								<a href="<?php echo esc_url( $this->hub_url( $code, 'untranslated' ) ); ?>"><?php esc_html_e( 'Open in Hub', 'wakalang' ); ?></a>
							<?php else : ?>
								<span class="description"><?php esc_html_e( 'All translated', 'wakalang' ); ?></span>
							<?php endif; ?>
							<?php if ( (int) $row['needs_update_count'] > 0 ) : ?>
								<br /><a href="<?php echo esc_url( $this->stale_url( $code ) ); ?>"><?php esc_html_e( 'View needs update', 'wakalang' ); ?></a>
								·
								<a href="<?php echo esc_url( $this->hub_url( $code, 'needs_update' ) ); ?>"><?php esc_html_e( 'Open in Hub', 'wakalang' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php

		// Drive the drill-down off the summary already in hand: it carries each
		// reportable Language and its count, so the detail view re-derives neither
		// (no second COUNT query, no re-scan of the language registry). An unknown
		// or default-language $selected simply matches no row. The untranslated and
		// needs-update selectors are independent — both can match (the same or a
		// different language) and both render, each with its own paging query var
		// (issue #444: they used to share one page var and one always won).
		foreach ( $summary as $row ) {
			if ( '' !== $selected && $row['language']->code() === $selected ) {
				$this->render_detail( $row['language'], (int) $row['count'] );
			}
			if ( '' !== $selected_stale && $row['language']->code() === $selected_stale ) {
				$this->render_stale_detail( $row['language'], (int) $row['needs_update_count'] );
			}
		}
	}

	/**
	 * Render the paged list of untranslated posts for one language.
	 *
	 * @param \WakaLang\Language\Language $language Reportable target language (from the summary).
	 * @param int                         $total    Untranslated count (already computed by the summary).
	 * @return void
	 */
	private function render_detail( $language, $total ) {
		$code  = $language->code();
		$pages = (int) max( 1, (int) ceil( $total / CoverageReport::PER_PAGE ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging value (GET); coerced to a bounded integer.
		$current = isset( $_GET['coverage_paged'] ) ? max( 1, (int) $_GET['coverage_paged'] ) : 1;
		$current = min( $current, $pages );
		$offset  = ( $current - 1 ) * CoverageReport::PER_PAGE;

		$rows = $this->coverage->list_for( $code, CoverageReport::PER_PAGE, $offset );
		?>
		<h3>
			<?php
			printf(
				/* translators: %s: language name. */
				esc_html__( 'Untranslated into %s', 'wakalang' ),
				esc_html( $language->display_name() )
			);
			?>
		</h3>
		<?php if ( empty( $rows ) ) : ?>
			<p class="description"><?php esc_html_e( 'Nothing to translate.', 'wakalang' ); ?></p>
			<?php
			return;
		endif;
		?>
		<ul class="ul-disc">
			<?php foreach ( $rows as $row ) : ?>
				<?php $this->render_post_row( $row ); ?>
			<?php endforeach; ?>
		</ul>
		<?php
		$this->render_pagination( $code, $current, $pages );
	}

	/**
	 * Render translations marked as needing update for one language.
	 *
	 * @param \WakaLang\Language\Language $language Reportable target language.
	 * @param int                         $total    Needs-update count.
	 * @return void
	 */
	private function render_stale_detail( $language, $total ) {
		$code  = $language->code();
		$pages = (int) max( 1, (int) ceil( $total / CoverageReport::PER_PAGE ) );

		// A distinct query var from the untranslated drill-down's coverage_paged
		// (issue #444), so both drill-downs can paginate independently in one URL.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging value (GET); coerced to a bounded integer.
		$current = isset( $_GET['coverage_stale_paged'] ) ? max( 1, (int) $_GET['coverage_stale_paged'] ) : 1;
		$current = min( $current, $pages );
		$offset  = ( $current - 1 ) * CoverageReport::PER_PAGE;

		$rows = $this->coverage->list_needs_update_for( $code, CoverageReport::PER_PAGE, $offset );
		?>
		<h3>
			<?php
			printf(
				/* translators: %s: language name. */
				esc_html__( 'Translations needing update in %s', 'wakalang' ),
				esc_html( $language->display_name() )
			);
			?>
		</h3>
		<?php if ( empty( $rows ) ) : ?>
			<p class="description"><?php esc_html_e( 'No translations need update.', 'wakalang' ); ?></p>
			<?php
			return;
		endif;
		?>
		<form method="post">
			<?php ToolsPage::render_form_action_fields( 'preview_needs_update' ); ?>
			<input type="hidden" name="wakalang_coverage_stale" value="<?php echo esc_attr( $code ); ?>" />
			<input type="hidden" name="tab" value="<?php echo esc_attr( ToolsPage::COVERAGE_TAB ); ?>" />
			<input type="hidden" name="coverage_stale_paged" value="<?php echo esc_attr( (string) $current ); ?>" />
			<input type="hidden" name="wakalang_coverage_scope" value="<?php echo esc_attr( wp_create_nonce( $this->scope_action( $code, $current, $rows ) ) ); ?>" />
			<ul class="ul-disc">
				<?php foreach ( $rows as $row ) : ?>
					<?php $this->render_post_row( $row, true ); ?>
				<?php endforeach; ?>
			</ul>
			<?php submit_button( __( 'Review selected translations', 'wakalang' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
		$this->render_pagination( $code, $current, $pages, true );
	}

	/**
	 * Handle the nonce-checked Tools dispatch for preview or application.
	 *
	 * @param bool $apply Whether to apply a confirmed selection.
	 * @return void
	 */
	public function handle( $apply ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- ToolsPage verifies its shared admin nonce before dispatch; scope and state nonces are checked below.
		$language           = isset( $_POST['wakalang_coverage_stale'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_coverage_stale'] ) ) : '';
		$page               = isset( $_POST['coverage_stale_paged'] ) ? max( 1, absint( $_POST['coverage_stale_paged'] ) ) : 1;
		$ids                = isset( $_POST['wakalang_resolve_ids'] ) && is_array( $_POST['wakalang_resolve_ids'] ) ? array_values( array_unique( array_map( 'absint', array_filter( wp_unslash( $_POST['wakalang_resolve_ids'] ), 'is_scalar' ) ) ) ) : array();
		$ids                = array_slice( $ids, 0, CoverageReport::PER_PAGE );
		$counts             = array(
			'resolved' => 0,
			'skipped'  => 0,
			'failed'   => 0,
		);
		$this->confirmation = array();
		if ( null === $this->resolver ) {
			return;
		}
		if ( ! $apply ) {
			$rows  = $this->coverage->list_needs_update_for( $language, CoverageReport::PER_PAGE, ( $page - 1 ) * CoverageReport::PER_PAGE );
			$scope = isset( $_POST['wakalang_coverage_scope'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_coverage_scope'] ) ) : '';
			if ( ! wp_verify_nonce( $scope, $this->scope_action( $language, $page, $rows ) ) ) {
				return;
			}
			$ids = array_intersect( $ids, array_column( $rows, 'ID' ) );
		}
		foreach ( $ids as $id ) {
			if ( $apply ) {
				$token = isset( $_POST['wakalang_confirmed'][ $id ] ) && is_string( $_POST['wakalang_confirmed'][ $id ] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_confirmed'][ $id ] ) ) : '';
				++$counts[ $this->resolver->resolve_confirmed( $id, $language, $token ) ];
			} else {
				$row = $this->resolver->confirmation_for( $id, $language );
				if ( null !== $row ) {
					$this->confirmation[] = $row;
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $apply ) {
			ToolsPage::redirect_with_args(
				array_merge(
					$counts,
					array(
						'wakalang_tools'          => 'needs_update_resolved',
						'wakalang_coverage_stale' => $language,
					)
				),
				ToolsPage::COVERAGE_TAB
			);
		}
	}

	/**
	 * Bind a selection to the rendered report page.
	 *
	 * @param string                $language Report language.
	 * @param int                   $page Page number.
	 * @param array<string,mixed>[] $rows Visible report rows.
	 * @return string
	 */
	private function scope_action( $language, $page, array $rows ) {
		return 'wakalang_coverage_' . $language . '_' . $page . '_' . implode( ',', array_column( $rows, 'ID' ) );
	}

	/**
	 * Render a read-only preview and explicit confirmation form.
	 *
	 * @return void
	 */
	private function render_confirmation() {
		$confirmation = $this->confirmation;
		if ( null === $confirmation ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Confirm translations as current', 'wakalang' ) . '</h2>';
		printf( '<p>%s</p>', esc_html( sprintf( /* translators: %d: selected translation count. */ __( 'Selected translations: %d', 'wakalang' ), count( $confirmation ) ) ) );
		echo '<p>' . esc_html__( 'Review the source changes before continuing. Translation content will not change.', 'wakalang' ) . '</p>';
		if ( empty( $confirmation ) ) {
			echo '<p>' . esc_html__( 'No eligible translations selected. Return to coverage and select the current page again.', 'wakalang' ) . '</p>';
		} else {
			echo '<form method="post">';
			ToolsPage::render_form_action_fields( 'resolve_needs_update' );
			echo '<input type="hidden" name="tab" value="coverage" />';
			echo '<input type="hidden" name="wakalang_coverage_stale" value="' . esc_attr( $confirmation[0]['language'] ) . '" />';
			echo '<ul class="ul-disc">';
			foreach ( $confirmation as $row ) {
				echo '<li>' . esc_html( '' !== $row['title'] ? $row['title'] : __( '(no title)', 'wakalang' ) ) . ' (' . esc_html( $row['language'] ) . ') ';
				$edit = get_edit_post_link( $row['id'], 'raw' );
				if ( null !== $edit ) {
					echo '<a target="_blank" rel="noopener" href="' . esc_url( $edit ) . '">' . esc_html__( 'Review source changes in editor (opens in a new tab)', 'wakalang' ) . '</a>';
				}
				if ( $row['diff_empty'] ) {
					echo '<p class="description">' . esc_html__( 'No source differences remain in the available revision comparison.', 'wakalang' ) . '</p>';
				}
				if ( ! $row['diff_available'] ) {
					echo '<p class="description">' . esc_html( $row['source_available'] ? __( 'Source comparison unavailable: the baseline revision is missing or revisions are disabled.', 'wakalang' ) : __( 'Source comparison unavailable: the source post or source relationship is missing.', 'wakalang' ) ) . '</p>';
				}
				echo '<input type="hidden" name="wakalang_resolve_ids[]" value="' . esc_attr( (string) $row['id'] ) . '" />';
				echo '<input type="hidden" name="wakalang_confirmed[' . esc_attr( (string) $row['id'] ) . ']" value="' . esc_attr( wp_create_nonce( 'wakalang_resolve_' . $row['id'] . '_' . $row['fingerprint'] ) ) . '" /></li>';
			}
			echo '</ul>';
			submit_button( __( 'Confirm and mark as current', 'wakalang' ), 'primary', 'submit', false );
			echo '</form>';
		}
		echo '<p><a href="' . esc_url(
			add_query_arg(
				array(
					'page' => ToolsPage::PAGE_SLUG,
					'tab'  => ToolsPage::COVERAGE_TAB,
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html__( 'Return to coverage', 'wakalang' ) . '</a></p>';
	}

	/**
	 * Render one post row for coverage drill-down lists.
	 *
	 * @param array<string,mixed> $row           Post row.
	 * @param bool                $with_checkbox Whether to prefix the row with a
	 *                                            bulk-resolve checkbox (#439 stale drill-down only).
	 * @return void
	 */
	private function render_post_row( array $row, $with_checkbox = false ) {
		$post_id = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
		$title   = isset( $row['post_title'] ) && '' !== $row['post_title']
			? (string) $row['post_title']
			: __( '(no title)', 'wakalang' );
		$edit    = get_edit_post_link( $post_id );
		$label   = $edit
			? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>'
			: esc_html( $title );
		?>
		<li>
			<?php if ( $with_checkbox && $post_id > 0 ) : ?>
				<label>
					<input type="checkbox" name="wakalang_resolve_ids[]" value="<?php echo esc_attr( (string) $post_id ); ?>" />
					<?php echo $label; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_url()/esc_html(). ?>
				</label>
			<?php else : ?>
				<?php echo $label; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_url()/esc_html(). ?>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Render simple Prev/Next pagination for the drill-down list.
	 *
	 * @param string $code    Target language code.
	 * @param int    $current Current page (1-based).
	 * @param int    $pages   Total page count.
	 * @param bool   $stale   Whether to link to the needs-update drill-down.
	 * @return void
	 */
	private function render_pagination( $code, $current, $pages, $stale = false ) {
		if ( $pages < 2 ) {
			return;
		}

		echo '<p>';
		if ( $current > 1 ) {
			printf(
				'<a class="button" href="%s">%s</a> ',
				esc_url( $stale ? $this->stale_url( $code, $current - 1 ) : $this->url( $code, $current - 1 ) ),
				esc_html__( '&larr; Previous', 'wakalang' )
			);
		}
		printf(
			/* translators: 1: current page number, 2: total page count. */
			esc_html__( 'Page %1$d of %2$d', 'wakalang' ),
			(int) $current,
			(int) $pages
		);
		echo ' ';
		if ( $current < $pages ) {
			printf(
				'<a class="button" href="%s">%s</a>',
				esc_url( $stale ? $this->stale_url( $code, $current + 1 ) : $this->url( $code, $current + 1 ) ),
				esc_html__( 'Next &rarr;', 'wakalang' )
			);
		}
		echo '</p>';
	}

	/**
	 * The Tools-screen URL for a language's coverage drill-down (and page).
	 *
	 * @param string $code Target language code.
	 * @param int    $page Page number (omitted when 1).
	 * @return string
	 */
	private function url( $code, $page = 1 ) {
		$args = array( 'wakalang_coverage' => $code );

		if ( $page > 1 ) {
			$args['coverage_paged'] = (int) $page;
		}

		return add_query_arg( $args, menu_page_url( ToolsPage::PAGE_SLUG, false ) );
	}

	/**
	 * The Tools-screen URL for a language's needs-update drill-down.
	 *
	 * @param string $code Target language code.
	 * @param int    $page Page number (omitted when 1).
	 * @return string
	 */
	private function stale_url( $code, $page = 1 ) {
		$args = array( 'wakalang_coverage_stale' => $code );

		if ( $page > 1 ) {
			$args['coverage_stale_paged'] = (int) $page;
		}

		return add_query_arg( $args, menu_page_url( ToolsPage::PAGE_SLUG, false ) );
	}

	/**
	 * The Translation Hub screen URL, optionally pre-filtered to a language and
	 * status so a summary row's drill-down links open the same view there.
	 *
	 * @param string $code   Target language code, or '' for no language filter.
	 * @param string $status Status filter ('untranslated'/'needs_update'), or ''.
	 * @return string
	 */
	private function hub_url( $code = '', $status = '' ) {
		$args = array();

		if ( '' !== $code ) {
			$args['language'] = $code;
		}
		if ( '' !== $status ) {
			$args['status'] = $status;
		}

		return add_query_arg( $args, menu_page_url( TranslationHubPage::PAGE_SLUG, false ) );
	}
}
