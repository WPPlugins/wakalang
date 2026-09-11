<?php
/**
 * Translation Hub admin screen controller (issue #284, #722).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

use WakaLang\Admin\AdminHeader;
use WakaLang\Admin\HelpTabs;
use WakaLang\Admin\LanguagesPage;
use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Application\BulkTranslationDraftService;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Translation\TranslationHubMatrix;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates the Translation Hub screen: filters, list table, CSV, bulk create.
 */
class HubController {

	const PAGE_SLUG = 'wakalang-translation-hub';

	const PER_PAGE = 20;

	const PER_PAGE_OPTION = 'wakalang_hub_per_page';

	const EXPORT_VAR = 'wakalang_hub_export';

	const CSV_EXPORT_LIMIT = 5000;

	const SELECTION_FIELD = 'wakalang_hub_selection';

	const BULK_CREATE_FIELD = 'wakalang_hub_bulk_create';

	const BULK_STATUS_VAR = 'wakalang_hub_bulk';

	/**
	 * Translatable post type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Filter parsing and scoped matrix fetch.
	 *
	 * @var HubRequestState
	 */
	private $request_state;

	/**
	 * Shareable Hub URL builder.
	 *
	 * @var HubUrlBuilder
	 */
	private $urls;

	/**
	 * Bulk create translation handler.
	 *
	 * @var HubBulkAction
	 */
	private $bulk_action;

	/**
	 * CSV export builder/streamer.
	 *
	 * @var HubCsvExporter
	 */
	private $csv_exporter;

	/**
	 * Internal helper.
	 *
	 * @param TranslationHubMatrix         $matrix      Matrix builder.
	 * @param TranslatablePostTypes        $post_types  Post type resolver.
	 * @param TranslationPermissionService $permissions Language allow-list.
	 * @param BulkTranslationDraftService  $bulk_create Bulk draft service.
	 * @param HubCsvExporter|null          $csv_exporter Optional CSV exporter (tests).
	 */
	public function __construct( TranslationHubMatrix $matrix, TranslatablePostTypes $post_types, TranslationPermissionService $permissions, BulkTranslationDraftService $bulk_create, ?HubCsvExporter $csv_exporter = null ) {
		$this->post_types    = $post_types;
		$this->urls          = new HubUrlBuilder();
		$this->request_state = new HubRequestState( $matrix, $permissions );
		$this->bulk_action   = new HubBulkAction( $permissions, $bulk_create, $this->urls );
		$this->csv_exporter  = null !== $csv_exporter ? $csv_exporter : $this->make_csv_exporter();
	}

	/**
	 * Factory for the CSV exporter (overridable in tests).
	 *
	 * @return HubCsvExporter
	 */
	protected function make_csv_exporter() {
		return new HubCsvExporter();
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk_create' ) );
	}

	/**
	 * Register the Hub submenu and page hooks.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'Translation Hub', 'wakalang' ),
			__( 'Translation Hub', 'wakalang' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		add_action( "load-{$hook}", array( $this, 'add_screen_options' ) );
		add_action( "load-{$hook}", array( $this, 'maybe_export_csv' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( $this, 'save_screen_option' ), 10, 3 );

		( new HelpTabs() )->register( $hook );
	}

	/**
	 * Register the per-page Screen Options field.
	 *
	 * @return void
	 */
	public function add_screen_options() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Rows per page', 'wakalang' ),
				'default' => self::PER_PAGE,
				'option'  => self::PER_PAGE_OPTION,
			)
		);
	}

	/**
	 * Validate a submitted Screen Options `per_page` value.
	 *
	 * @param mixed  $status Option save status.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return mixed
	 */
	public function save_screen_option( $status, $option, $value ) {
		if ( self::PER_PAGE_OPTION !== $option ) {
			return $status;
		}

		$value = (int) $value;

		return ( $value > 0 && $value <= 999 ) ? $value : $status;
	}

	/**
	 * Parse filter/paging/sort state from a request array.
	 *
	 * @param array<string,mixed> $get Raw request array.
	 * @return array<string,mixed>
	 */
	public function filters_from_request( array $get ) {
		return $this->request_state->filters_from_request( $get );
	}

	/**
	 * Build CSV rows for a matrix result.
	 *
	 * @param array<string,mixed> $result Matrix result.
	 * @return array<int,array<int,string>>
	 */
	public function csv_rows( array $result ) {
		return $this->csv_exporter->csv_rows( $result );
	}

	/**
	 * Stream a CSV export when requested on `load-{hook}`.
	 *
	 * @return void
	 */
	public function maybe_export_csv() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->csv_exporter->maybe_export( $_GET, $this->request_state );
	}

	/**
	 * Dispatch bulk-create POST submissions.
	 *
	 * @return void
	 */
	public function handle_bulk_create() {
		$this->bulk_action->handle( $this->request_state );
	}

	/**
	 * Render the Hub screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$scoped  = $this->request_state->scoped_result( $_GET, $this->per_page() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filters = $scoped['filters'];
		$result  = $scoped['result'];

		$list_table = new HubListTable( $filters, $result, $this->urls );
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Translation Hub', 'wakalang' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Every piece of content and how translated it is, in one place.', 'wakalang' ); ?>
			</p>
			<?php $this->bulk_action->render_notice(); ?>
			<?php $this->render_filter_form( $filters, $result['languages'] ); ?>
			<p>
				<a class="button" href="<?php echo esc_url( $this->urls->export_csv_url( $filters ) ); ?>">
					<?php esc_html_e( 'Export CSV', 'wakalang' ); ?>
				</a>
			</p>
			<form method="post">
				<?php wp_nonce_field( PostTranslationMetaBox::CREATE_NONCE ); ?>
				<?php $this->render_filter_state_fields( $filters ); ?>
				<?php $list_table->display_table(); ?>
				<?php if ( ! empty( $result['rows'] ) ) : ?>
					<?php $list_table->render_bulk_actions(); ?>
				<?php endif; ?>
			</form>
			<?php $this->render_pagination( $result, $filters ); ?>
		</div>
		<?php
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed>           $filters   Filter state.
	 * @param \WakaLang\Language\Language[] $languages Enabled languages.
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
			<?php
			$this->render_filter_state_fields(
				array(
					'orderby' => $filters['orderby'],
					'order'   => $filters['order'],
				)
			);
			?>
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
	 * Internal helper.
	 *
	 * @param string               $name        Field name.
	 * @param string               $label       Label.
	 * @param array<string,string> $choices     Options.
	 * @param string               $current     Selected value.
	 * @param string               $empty_label Empty option label.
	 * @param bool                 $is_disabled Disabled state.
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
	 * Internal helper.
	 *
	 * @param array<string,mixed> $filters Filter state subset.
	 * @return void
	 */
	private function render_filter_state_fields( array $filters ) {
		foreach ( $filters as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $key ), esc_attr( $value ) );
		}
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $result  Fetch result.
	 * @param array<string,mixed> $filters Filter state.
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
				<a class="button" href="<?php echo esc_url( $this->urls->page_url( $filters, $page - 1 ) ); ?>">&laquo; <?php esc_html_e( 'Previous', 'wakalang' ); ?></a>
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
				<a class="button" href="<?php echo esc_url( $this->urls->page_url( $filters, $page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'wakalang' ); ?> &raquo;</a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $filters Filter state.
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
	 * Internal helper.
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
	 * Internal helper.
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
	 * Internal helper.
	 *
	 * @return int
	 */
	private function per_page() {
		$stored = (int) get_user_meta( get_current_user_id(), self::PER_PAGE_OPTION, true );

		return $stored > 0 ? $stored : self::PER_PAGE;
	}
}
