<?php
/**
 * Launch set admin screen (Issue #759).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Admin\AdminHeader;
use WakaLang\Admin\HelpTabs;
use WakaLang\Language\LanguageRepository;
use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\LaunchSet\LaunchReadinessEvaluator;
use WakaLang\LaunchSet\LaunchSetStore;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\StructureCheckStore;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Free surface for saved page sets and publish-readiness diagnostics.
 */
class LaunchSetPage {

	const PAGE_SLUG    = 'wakalang-launch-set';
	const NONCE_ACTION = 'wakalang_launch_set';
	const SET_VAR      = 'wakalang_launch_set_id';
	const SAVED_VAR    = 'wakalang_launch_set_saved';
	const DELETED_VAR  = 'wakalang_launch_set_deleted';

	/**
	 * Launch set persistence.
	 *
	 * @var LaunchSetStore
	 */
	private $store;

	/**
	 * Readiness evaluator.
	 *
	 * @var LaunchReadinessEvaluator
	 */
	private $evaluator;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Submitted form retained on validation errors.
	 *
	 * @var array<string,mixed>|null
	 */
	private $submitted = null;

	/**
	 * Shared repository for batched picker lookups.
	 *
	 * @var TranslationRepository|null
	 */
	private $picker_translations;

	/**
	 * Resolve the repository lazily so menu registration performs no queries.
	 *
	 * @return TranslationRepository
	 */
	private function picker_translations() {
		if ( null === $this->picker_translations ) {
			global $wpdb;
			$this->picker_translations = new TranslationRepository( $wpdb, Database::table( $wpdb ) );
		}
		return $this->picker_translations;
	}

	/**
	 * Constructor.
	 *
	 * @param LaunchSetStore|null           $store     Set persistence.
	 * @param LaunchReadinessEvaluator|null $evaluator Readiness engine.
	 * @param LanguageRepository|null       $languages Language registry.
	 */
	public function __construct( ?LaunchSetStore $store = null, ?LaunchReadinessEvaluator $evaluator = null, ?LanguageRepository $languages = null ) {
		$this->store     = $store ? $store : new LaunchSetStore();
		$this->languages = $languages ? $languages : new LanguageRepository( new \WakaLang\Infrastructure\Options() );

		if ( $evaluator ) {
			$this->evaluator = $evaluator;
		} else {
			global $wpdb;
			$this->evaluator = new LaunchReadinessEvaluator(
				new TranslationRepository( $wpdb, \WakaLang\Infrastructure\Database::table( $wpdb ) ),
				$this->languages,
				new StructureCheckStore(),
				new SeoMetaRepository()
			);
		}
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_wakalang_launch_set_search', array( $this, 'search_posts' ) );
	}

	/**
	 * Register the Launch set submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'Launch set', 'wakalang' ),
			__( 'Launch set', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $hook );
	}

	/**
	 * Handle save/delete POST actions.
	 *
	 * @return void
	 */
	public function handle_post() {
		if ( ! isset( $_POST['wakalang_launch_set_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$action = sanitize_key( (string) wp_unslash( $_POST['wakalang_launch_set_action'] ) );

		if ( 'delete' === $action ) {
			$id = isset( $_POST['set_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['set_id'] ) ) : '';
			if ( $id && $this->store->delete( $id ) ) {
				$this->redirect(
					array(
						self::DELETED_VAR => '1',
					)
				);
			}
			return;
		}

		if ( 'save' !== $action ) {
			return;
		}

		$input                       = array(
			'id'        => isset( $_POST['set_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['set_id'] ) ) : '',
			'name'      => isset( $_POST['set_name'] ) ? sanitize_text_field( wp_unslash( $_POST['set_name'] ) ) : '',
			'post_ids'  => isset( $_POST['post_ids'] ) ? sanitize_textarea_field( wp_unslash( $_POST['post_ids'] ) ) : '',
			'languages' => isset( $_POST['languages'] ) && is_array( $_POST['languages'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['languages'] ) ) : array(),
			'checks'    => isset( $_POST['checks'] ) && is_array( $_POST['checks'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['checks'] ) ) : array(),
		);
		$this->submitted             = $input;
		$ids                         = preg_split( '/[\s,]+/', (string) $input['post_ids'], -1, PREG_SPLIT_NO_EMPTY );
		$ids                         = array_values( array_unique( array_filter( array_map( 'absint', $ids ? $ids : array() ) ) ) );
		$this->submitted['post_ids'] = $ids;
		$existing                    = $this->store->get( $input['id'] );
		$previous                    = is_array( $existing ) && isset( $existing['post_ids'] ) ? (array) $existing['post_ids'] : array();
		if ( count( $ids ) > LaunchSetStore::MAX_POSTS ) {
			add_settings_error( self::PAGE_SLUG, 'wakalang_launch_set', __( 'A launch set can contain up to 100 pages.', 'wakalang' ), 'error' );
			return;
		}
		$this->picker_translations()->find_for_objects( 'post', $ids );
		foreach ( array_diff( $ids, $previous ) as $id ) {
			$item = $this->describe_post( $id );
			if ( '' !== $item['reason'] ) {
				add_settings_error( self::PAGE_SLUG, 'wakalang_launch_set', $item['reason'], 'error' );
				return;
			}
		}
		$result = $this->store->save( $input );

		if ( is_wp_error( $result ) ) {
			add_settings_error( self::PAGE_SLUG, 'wakalang_launch_set', $result->get_error_message(), 'error' );
			return;
		}

		$this->redirect(
			array(
				self::SET_VAR   => $result['id'],
				self::SAVED_VAR => '1',
			)
		);
	}

	/**
	 * Load the page picker only on this screen.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( 'wakalang_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_script( 'wakalang-launch-set-picker', plugins_url( 'assets/admin/launch-set-picker.js', WAKALANG_PLUGIN_FILE ), array(), WAKALANG_VERSION, true );
	}

	/**
	 * Authenticated, local title search. No unreadable metadata leaves PHP.
	 *
	 * @return void
	 */
	public function search_posts() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array(), 403 );
		}
		$search = isset( $_POST['search'] ) && is_string( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		$page   = isset( $_POST['search_page'] ) ? max( 1, absint( $_POST['search_page'] ) ) : 1;
		$posts  = '' !== trim( $search ) ? get_posts(
			array(
				's'              => $search,
				'search_columns' => array( 'post_title' ),
				'post_type'      => ( new TranslatablePostTypes( new Options() ) )->all(),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 20,
				'paged'          => min( 1000, $page ),
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		) : array(); // get_posts() skips query filters by default, so no explicit suppress_filters.
		$this->picker_translations()->find_for_objects( 'post', array_map( 'intval', wp_list_pluck( $posts, 'ID' ) ) );
		$items = array();
		foreach ( $posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = $this->describe_post( (int) $post->ID );
			}
		}
		wp_send_json_success(
			array(
				'items' => $items,
				'more'  => 20 === count( $posts ) && $page < 1000,
			)
		);
	}

	/**
	 * Describe a saved ID without silently discarding unavailable entries.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	public function describe_post( $id ) {
		$item = array(
			'id'     => $id,
			'title'  => __( 'Unavailable page', 'wakalang' ),
			'type'   => '',
			'status' => '',
			'reason' => __( 'This page was deleted or you do not have permission to edit it.', 'wakalang' ),
		);
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
			return $item;
		}
		$types          = new TranslatablePostTypes( new Options() );
		$status         = get_post_status_object( $post->post_status );
		$item['title']  = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'wakalang' );
		$item['type']   = $types->label( $post->post_type );
		$item['status'] = $status ? $status->label : $post->post_status;
		$item['reason'] = '';
		$link           = $this->picker_translations()->find_for_object( 'post', $id );
		if ( ! $types->supports( $post->post_type ) ) {
			$item['reason'] = __( 'This post type is not enabled for translation.', 'wakalang' );
		} elseif ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			$item['reason'] = __( 'This page is not available for selection.', 'wakalang' );
		} elseif ( $link && $link->language_code() !== $this->languages->default_code() ) {
			$item['reason'] = __( 'Select a page in the default language.', 'wakalang' );
		}
		return $item;
	}

	/**
	 * Render a progressively enhanced picker; keep the existing CSV contract.
	 *
	 * @param int[] $ids Saved IDs.
	 * @return void
	 */
	private function render_picker( array $ids ) {
		$this->picker_translations()->find_for_objects( 'post', $ids );
		$items = array_map( array( $this, 'describe_post' ), array_map( 'intval', $ids ) );
		$text  = array(
			'loading'  => __( 'Searching…', 'wakalang' ),
			'empty'    => __( 'No matching pages. Try another title.', 'wakalang' ),
			'failed'   => __( 'Could not load pages. Try searching again.', 'wakalang' ),
			'add'      => __( 'Add', 'wakalang' ),
			'remove'   => __( 'Remove', 'wakalang' ),
			'selected' => __( 'Already selected', 'wakalang' ),
			'limit'    => __( 'A launch set can contain up to 100 pages.', 'wakalang' ),
			'done'     => __( 'Search complete. Choose a page below.', 'wakalang' ),
		);
		?>
		<div id="wakalang-launch-picker" data-items="<?php echo esc_attr( (string) wp_json_encode( $items ) ); ?>" data-text="<?php echo esc_attr( (string) wp_json_encode( $text ) ); ?>" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
			<div class="wakalang-picker-ui" hidden>
				<label for="wakalang-launch-search"><?php esc_html_e( 'Search pages by title', 'wakalang' ); ?></label><br />
				<input type="search" id="wakalang-launch-search" class="regular-text" aria-describedby="wakalang-launch-search-status" />
				<button type="button" class="button" data-search><?php esc_html_e( 'Search pages', 'wakalang' ); ?></button>
				<p id="wakalang-launch-search-status" role="status" aria-live="polite"></p>
				<ul data-results aria-label="<?php esc_attr_e( 'Search results', 'wakalang' ); ?>"></ul>
				<button type="button" class="button" data-more hidden style="display:none"><?php esc_html_e( 'More results', 'wakalang' ); ?></button>
				<h3><?php esc_html_e( 'Selected pages', 'wakalang' ); ?></h3>
				<ul data-selected aria-label="<?php esc_attr_e( 'Selected pages', 'wakalang' ); ?>"></ul>
			</div>
			<p class="description"><?php esc_html_e( 'Choose pages in the default language. Unavailable saved pages remain selected until you remove them.', 'wakalang' ); ?></p>
			<details data-ids><summary><?php esc_html_e( 'Page IDs (advanced)', 'wakalang' ); ?></summary>
				<label class="screen-reader-text" for="wakalang-launch-set-posts"><?php esc_html_e( 'Page IDs', 'wakalang' ); ?></label>
				<textarea name="post_ids" id="wakalang-launch-set-posts" rows="3" class="large-text code"><?php echo esc_textarea( implode( ',', array_map( 'intval', $ids ) ) ); ?></textarea>
			</details>
		</div>
		<?php
	}

	/**
	 * Redirect back to the Launch set screen.
	 *
	 * @param array<string,string> $args Query args.
	 * @return void
	 */
	private function redirect( array $args ) {
		$args['page'] = self::PAGE_SLUG;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render the Launch set screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$requested_id = isset( $_GET[ self::SET_VAR ] ) ? sanitize_key( (string) wp_unslash( $_GET[ self::SET_VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $requested_id ) {
			$this->store->set_active( $requested_id );
		}

		$set       = null !== $this->submitted ? $this->submitted : $this->store->active();
		$report    = is_array( $set ) ? $this->evaluator->evaluate( $set ) : array(
			'ready' => false,
			'cells' => array(),
		);
		$checks    = LaunchSetStore::default_checks();
		$enabled   = $this->languages->enabled();
		$default   = $this->languages->default_code();
		$post_ids  = is_array( $set ) && isset( $set['post_ids'] ) ? $set['post_ids'] : array();
		$langs     = is_array( $set ) && isset( $set['languages'] ) ? $set['languages'] : array();
		$saved_chk = is_array( $set ) && isset( $set['checks'] ) ? $set['checks'] : $checks;

		settings_errors( self::PAGE_SLUG );
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Launch set', 'wakalang' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Save the pages you plan to publish overseas, pick target languages, and review what is still missing before go-live.', 'wakalang' ); ?></p>

			<?php if ( isset( $_GET[ self::SAVED_VAR ] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Launch set saved.', 'wakalang' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET[ self::DELETED_VAR ] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Launch set deleted.', 'wakalang' ); ?></p></div>
			<?php endif; ?>

			<hr class="wp-header-end" />

			<form method="post">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="wakalang_launch_set_action" value="save" />
				<input type="hidden" name="set_id" value="<?php echo esc_attr( is_array( $set ) && isset( $set['id'] ) ? (string) $set['id'] : '' ); ?>" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wakalang-launch-set-name"><?php esc_html_e( 'Set name', 'wakalang' ); ?></label></th>
						<td><input name="set_name" id="wakalang-launch-set-name" type="text" class="regular-text" value="<?php echo esc_attr( is_array( $set ) && isset( $set['name'] ) ? (string) $set['name'] : '' ); ?>" required /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Pages', 'wakalang' ); ?></th>
						<td>
							<?php $this->render_picker( (array) $post_ids ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Target languages', 'wakalang' ); ?></th>
						<td>
							<?php foreach ( $enabled as $language ) : ?>
								<?php
								if ( $language->code() === $default ) {
									continue; }
								?>
								<label style="display:inline-block;margin-right:12px;">
									<input type="checkbox" name="languages[]" value="<?php echo esc_attr( $language->code() ); ?>" <?php checked( in_array( $language->code(), (array) $langs, true ) ); ?> />
									<?php echo esc_html( $language->name() ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Readiness checks', 'wakalang' ); ?></th>
						<td>
							<?php
							$labels = array(
								'translation'      => __( 'Translation exists', 'wakalang' ),
								'publish_status'   => __( 'Published', 'wakalang' ),
								'source_freshness' => __( 'Marked current (no source update pending)', 'wakalang' ),
								'structure'        => __( 'Structure match', 'wakalang' ),
								'links'            => __( 'Internal links', 'wakalang' ),
								'seo'              => __( 'SEO meta filled when source has SEO', 'wakalang' ),
							);
							foreach ( $labels as $key => $label ) :
								?>
								<label style="display:block;margin-bottom:4px;">
									<input type="checkbox" name="checks[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $saved_chk[ $key ] ) ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save launch set', 'wakalang' ); ?></button>
				</p>
			</form>

			<?php if ( is_array( $set ) && ! empty( $set['id'] ) ) : ?>
				<form method="post" style="margin-top:-12px;margin-bottom:24px;">
					<?php wp_nonce_field( self::NONCE_ACTION ); ?>
					<input type="hidden" name="wakalang_launch_set_action" value="delete" />
					<input type="hidden" name="set_id" value="<?php echo esc_attr( (string) $set['id'] ); ?>" />
					<button type="submit" class="button button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Delete this launch set?', 'wakalang' ) ); ?>');"><?php esc_html_e( 'Delete set', 'wakalang' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( is_array( $set ) ) : ?>
				<h2><?php esc_html_e( 'Publish readiness', 'wakalang' ); ?></h2>
				<p>
					<?php if ( ! empty( $report['ready'] ) ) : ?>
						<span class="dashicons dashicons-yes-alt" style="color:#008a20;"></span>
						<?php esc_html_e( 'All checked items look ready for the selected languages.', 'wakalang' ); ?>
					<?php else : ?>
						<span class="dashicons dashicons-warning" style="color:#dba617;"></span>
						<?php esc_html_e( 'Some items still need attention before overseas launch.', 'wakalang' ); ?>
					<?php endif; ?>
				</p>

				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Page', 'wakalang' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'wakalang' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Findings', 'wakalang' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $report['cells'] ) ) : ?>
							<tr><td colspan="4"><?php esc_html_e( 'No readable pages in this set yet.', 'wakalang' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $report['cells'] as $cell ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $cell['title'] ); ?> <span class="description">(#<?php echo (int) $cell['anchor_id']; ?>)</span></td>
									<td><code><?php echo esc_html( (string) $cell['language'] ); ?></code></td>
									<td><?php echo ! empty( $cell['ready'] ) ? esc_html__( 'Ready', 'wakalang' ) : esc_html__( 'Needs work', 'wakalang' ); ?></td>
									<td>
										<?php if ( empty( $cell['findings'] ) ) : ?>
											<?php esc_html_e( 'None', 'wakalang' ); ?>
										<?php else : ?>
											<ul style="margin:0;padding-left:18px;">
												<?php foreach ( $cell['findings'] as $finding ) : ?>
													<li>
														<?php echo esc_html( isset( $finding['message'] ) ? (string) $finding['message'] : '' ); ?>
														<?php if ( ! empty( $finding['edit_url'] ) ) : ?>
															<a href="<?php echo esc_url( (string) $finding['edit_url'] ); ?>"><?php esc_html_e( 'Fix', 'wakalang' ); ?></a>
														<?php endif; ?>
													</li>
												<?php endforeach; ?>
											</ul>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>

				<?php
				/**
				 * Fires after the Free launch-set readiness table.
				 *
				 * Pro renders AI estimate/enqueue controls here (Issue #759).
				 *
				 * @since 0.6.0
				 *
				 * @param array<string,mixed> $set    Active launch set.
				 * @param array<string,mixed> $report Readiness report from {@see LaunchReadinessEvaluator::evaluate()}.
				 */
				do_action( 'wakalang_launch_set_after_readiness', $set, $report );
				?>
			<?php endif; ?>
		</div>
		<?php
	}
}
