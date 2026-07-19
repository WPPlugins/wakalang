<?php
/**
 * Translation Hub: content x language matrix admin screen (issue #284).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Translation\TranslationHubMatrix;

defined( 'ABSPATH' ) || exit;

/**
 * One operations screen for translation coverage and next steps: a row per
 * piece of content, a column per enabled language, a status badge and an
 * action link (create translation / edit) in every cell.
 *
 * Filters (post type, language, status, updated date, search) live entirely in
 * `$_GET` via a plain GET form, so every filtered view is a bookmarkable/
 * shareable URL. Row data comes from {@see TranslationHubMatrix}, which bounds
 * the query count regardless of page size (no N+1 across rows x languages).
 *
 * A user restricted by {@see TranslationPermissionService} (Issue #304) only
 * ever sees the language columns in their assigned allow-list — both the
 * table header/cells and the language filter dropdown, since both are driven
 * off the same (filtered) language list — and an out-of-allow-list `language`
 * GET filter is reset before it ever reaches the matrix query, so a crafted
 * URL cannot be used to infer which content has a translation in a language
 * outside the user's allow-list from row presence/absence alone.
 */
class TranslationHubPage {

	/**
	 * Submenu page slug.
	 */
	const PAGE_SLUG = 'wakalang-translation-hub';

	/**
	 * Rows per page.
	 */
	const PER_PAGE = 20;

	/**
	 * Matrix row builder.
	 *
	 * @var TranslationHubMatrix
	 */
	private $matrix;

	/**
	 * Translatable post type resolver (for the post-type filter's options).
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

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
	 * @param TranslatablePostTypes        $post_types  Translatable post type resolver.
	 * @param TranslationPermissionService $permissions Language allow-list permission service.
	 */
	public function __construct( TranslationHubMatrix $matrix, TranslatablePostTypes $post_types, TranslationPermissionService $permissions ) {
		$this->matrix      = $matrix;
		$this->post_types  = $post_types;
		$this->permissions = $permissions;
	}

	/**
	 * Register the admin_menu hook.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
	}

	/**
	 * Register the submenu page under the WakaLang top-level menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'Translation Hub', 'wakalang' ),
			__( 'Translation Hub', 'wakalang' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Parse and sanitize the filter/paging state from a `$_GET`-shaped array.
	 *
	 * Pure function (no super-global access) so it is directly unit-testable;
	 * {@see render()} is the only caller that reaches into `$_GET` itself.
	 *
	 * @param array<string,mixed> $get Raw request array.
	 * @return array{post_type:string,language:string,status:string,search:string,updated_since:string,updated_until:string,paged:int}
	 */
	public function filters_from_request( array $get ) {
		return array(
			'post_type'     => isset( $get['post_type'] ) ? sanitize_key( wp_unslash( $get['post_type'] ) ) : '',
			'language'      => isset( $get['language'] ) ? sanitize_key( wp_unslash( $get['language'] ) ) : '',
			'status'        => isset( $get['status'] ) ? sanitize_key( wp_unslash( $get['status'] ) ) : '',
			'search'        => isset( $get['search'] ) ? sanitize_text_field( wp_unslash( $get['search'] ) ) : '',
			'updated_since' => $this->sanitize_date( isset( $get['updated_since'] ) ? $get['updated_since'] : '' ),
			'updated_until' => $this->sanitize_date( isset( $get['updated_until'] ) ? $get['updated_until'] : '' ),
			'paged'         => isset( $get['paged'] ) ? max( 1, (int) $get['paged'] ) : 1,
		);
	}

	/**
	 * Reset the `language` filter to "all" when it names a language outside a
	 * restricted user's allow-list, before the filters ever reach the matrix
	 * query — an unrestricted user's filters are returned unchanged.
	 *
	 * @param array<string,mixed> $filters Filter state from {@see filters_from_request()}.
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
	 * The language columns visible to the current user: every enabled language
	 * for an unrestricted user (`can_access_language()` is unconditionally true
	 * for one), or only the assigned allow-list for a restricted one.
	 *
	 * @param \WakaLang\Language\Language[] $languages Enabled languages from {@see TranslationHubMatrix::fetch()}.
	 * @param int                           $user_id   Current user id.
	 * @return \WakaLang\Language\Language[]
	 */
	private function visible_languages( array $languages, $user_id ) {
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
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$filters             = $this->filters_from_request( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter state, the WP list-table convention; no state is written.
		$filters             = $this->scope_filters_to_allowed_languages( $filters, get_current_user_id() );
		$result              = $this->matrix->fetch( $filters, $filters['paged'], self::PER_PAGE );
		$result['languages'] = $this->visible_languages( $result['languages'], get_current_user_id() );
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Translation Hub', 'wakalang' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Every piece of content and how translated it is, in one place.', 'wakalang' ); ?>
			</p>
			<?php $this->render_filter_form( $filters, $result['languages'] ); ?>
			<?php $this->render_table( $result ); ?>
			<?php $this->render_pagination( $result, $filters ); ?>
		</div>
		<?php
	}

	/**
	 * Render the GET filter form.
	 *
	 * @param array<string,mixed>           $filters   Current filter state.
	 * @param \WakaLang\Language\Language[] $languages Enabled languages (shared with {@see render_table()} via the matrix result, so both read the same set).
	 * @return void
	 */
	private function render_filter_form( array $filters, array $languages ) {
		$language_choices = array();
		foreach ( $languages as $language ) {
			$language_choices[ $language->code() ] = $language->display_name();
		}
		?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
			<p class="wakalang-hub-filters">
				<?php $this->render_select( 'post_type', __( 'Content type', 'wakalang' ), $this->post_type_choices(), $filters['post_type'], __( 'All types', 'wakalang' ) ); ?>
				<?php $this->render_select( 'language', __( 'Language', 'wakalang' ), $language_choices, $filters['language'], __( 'All languages', 'wakalang' ) ); ?>
				<?php $this->render_select( 'status', __( 'Status', 'wakalang' ), $this->status_choices(), $filters['status'], __( 'Any status', 'wakalang' ), '' === $filters['language'] ); ?>
				<label>
					<?php esc_html_e( 'Search', 'wakalang' ); ?>
					<input type="search" name="search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Updated since', 'wakalang' ); ?>
					<input type="date" name="updated_since" value="<?php echo esc_attr( $filters['updated_since'] ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Updated until', 'wakalang' ); ?>
					<input type="date" name="updated_until" value="<?php echo esc_attr( $filters['updated_until'] ); ?>" />
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wakalang' ); ?></button>
				<?php if ( $this->has_active_filter( $filters ) ) : ?>
					<a class="button-link" href="<?php echo esc_url( menu_page_url( self::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Clear filters', 'wakalang' ); ?></a>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Render one `<label><select>` filter control.
	 *
	 * @param string               $name        Field name.
	 * @param string               $label       Field label.
	 * @param array<string,string> $choices     Options as value => label.
	 * @param string               $current     Currently selected value ('' for the empty option).
	 * @param string               $empty_label Label for the leading "any/all" option.
	 * @param bool                 $is_disabled Whether to render the `disabled` attribute.
	 * @return void
	 */
	private function render_select( $name, $label, array $choices, $current, $empty_label, $is_disabled = false ) {
		?>
		<label>
			<?php echo esc_html( $label ); ?>
			<select name="<?php echo esc_attr( $name ); ?>" <?php disabled( true, $is_disabled ); ?>>
				<option value=""><?php echo esc_html( $empty_label ); ?></option>
				<?php foreach ( $choices as $value => $choice_label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $choice_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Render the matrix table.
	 *
	 * @param array<string,mixed> $result {@see TranslationHubMatrix::fetch()} result.
	 * @return void
	 */
	private function render_table( array $result ) {
		$languages = $result['languages'];
		?>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Content', 'wakalang' ); ?></th>
					<?php foreach ( $languages as $language ) : ?>
						<th><?php echo esc_html( $language->display_name() ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $result['rows'] ) ) : ?>
					<tr><td colspan="<?php echo esc_attr( (string) ( 1 + count( $languages ) ) ); ?>"><?php esc_html_e( 'No content matches the current filters.', 'wakalang' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $result['rows'] as $row ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( $row['title'] ); ?></strong>
							<div class="wakalang-hub-cell-actions"><?php echo esc_html( $row['post_type'] ); ?></div>
						</td>
						<?php foreach ( $languages as $language ) : ?>
							<td><?php $this->render_cell( isset( $row['cells'][ $language->code() ] ) ? $row['cells'][ $language->code() ] : null, (int) $row['id'] ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render one (row, language) cell: a status badge plus its action link.
	 *
	 * Action links use a page-local `.wakalang-hub-cell-actions` wrapper, not
	 * WordPress core's `.row-actions` — that class is hover/focus-revealed by
	 * wp-admin's list-table CSS (built for `WP_List_Table`'s own markup
	 * contract), which would hide these links until the row is hovered.
	 *
	 * @param array<string,mixed>|null $cell      Cell data, or null if the language is unknown.
	 * @param int                      $anchor_id The owning row's anchor post id (for "create translation").
	 * @return void
	 */
	private function render_cell( $cell, $anchor_id ) {
		if ( null === $cell ) {
			return;
		}

		$status_class = 'wakalang-hub-status--' . sanitize_html_class( $cell['status'] );
		?>
		<span class="wakalang-hub-status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $this->status_label( $cell['status'] ) ); ?></span>
		<?php if ( ! empty( $cell['needs_update'] ) ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--needs-update"><?php esc_html_e( 'Needs update', 'wakalang' ); ?></span>
		<?php endif; ?>
		<div class="wakalang-hub-cell-actions">
			<?php if ( ! empty( $cell['post_id'] ) ) : ?>
				<a href="<?php echo esc_url( get_edit_post_link( (int) $cell['post_id'], 'url' ) ); ?>"><?php esc_html_e( 'Edit', 'wakalang' ); ?></a>
				<?php $permalink = 'published' === $cell['status'] ? get_permalink( (int) $cell['post_id'] ) : false; ?>
				<?php if ( $permalink ) : ?>
					| <a href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'wakalang' ); ?></a>
				<?php endif; ?>
			<?php elseif ( 'untranslated' === $cell['status'] ) : ?>
				<a href="<?php echo esc_url( PostTranslationMetaBox::create_translation_url( $anchor_id, (string) $cell['language'] ) ); ?>" class="button button-small"><?php esc_html_e( 'Create translation', 'wakalang' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render prev/next pagination.
	 *
	 * @param array<string,mixed> $result  {@see TranslationHubMatrix::fetch()} result.
	 * @param array<string,mixed> $filters Current filter state.
	 * @return void
	 */
	private function render_pagination( array $result, array $filters ) {
		$total_pages = (int) ceil( max( 0, (int) $result['total'] ) / max( 1, (int) $result['per_page'] ) );

		if ( $total_pages <= 1 ) {
			return;
		}

		$page = (int) $result['page'];
		?>
		<p class="wakalang-hub-pagination">
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( $this->page_url( $filters, $page - 1 ) ); ?>">&laquo; <?php esc_html_e( 'Previous', 'wakalang' ); ?></a>
			<?php endif; ?>
			<?php
			printf(
				/* translators: 1: current page, 2: total pages */
				esc_html__( 'Page %1$d of %2$d', 'wakalang' ),
				(int) $page,
				(int) $total_pages
			);
			?>
			<?php if ( $page < $total_pages ) : ?>
				<a class="button" href="<?php echo esc_url( $this->page_url( $filters, $page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'wakalang' ); ?> &raquo;</a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Build the URL for a given page number, preserving the current filters.
	 *
	 * @param array<string,mixed> $filters Current filter state.
	 * @param int                 $page    Target page number.
	 * @return string
	 */
	private function page_url( array $filters, $page ) {
		$args = array();
		foreach ( $filters as $key => $value ) {
			if ( 'paged' === $key || '' === $value ) {
				continue;
			}
			$args[ $key ] = $value;
		}
		$args['paged'] = max( 1, (int) $page );

		return add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) );
	}

	/**
	 * Whether any filter is currently active (for the "clear filters" link).
	 *
	 * @param array<string,mixed> $filters Current filter state.
	 * @return bool
	 */
	private function has_active_filter( array $filters ) {
		foreach ( array( 'post_type', 'language', 'status', 'search', 'updated_since', 'updated_until' ) as $key ) {
			if ( '' !== $filters[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Post-type filter options: translatable types the current user may edit.
	 *
	 * @return array<string,string>
	 */
	private function post_type_choices() {
		$choices = array();
		foreach ( $this->post_types->all() as $slug ) {
			$object = get_post_type_object( $slug );
			if ( $object && isset( $object->cap->edit_posts ) && ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			$choices[ $slug ] = $this->post_types->label( $slug );
		}

		return $choices;
	}

	/**
	 * Status filter options.
	 *
	 * @return array<string,string>
	 */
	private function status_choices() {
		return array(
			'untranslated' => __( 'Untranslated', 'wakalang' ),
			'draft'        => __( 'Draft', 'wakalang' ),
			'published'    => __( 'Published', 'wakalang' ),
			'needs_update' => __( 'Needs update', 'wakalang' ),
		);
	}

	/**
	 * Human label for a cell status (including add-on statuses this class does
	 * not itself produce, e.g. Pro's "pending_review" — falls back to the raw
	 * value so an unrecognised status still renders legibly).
	 *
	 * @param string $status Status value.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = $this->status_choices();

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( '_', ' ', (string) $status ) );
	}

	/**
	 * Validate a `Y-m-d` date filter value.
	 *
	 * @param mixed $value Raw request value.
	 * @return string The value unchanged if it looks like `Y-m-d`, otherwise ''.
	 */
	private function sanitize_date( $value ) {
		$value = is_string( $value ) ? trim( wp_unslash( $value ) ) : '';

		return ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) ? $value : '';
	}
}
