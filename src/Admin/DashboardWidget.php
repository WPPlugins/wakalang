<?php
/**
 * WordPress dashboard widget summarizing translation coverage.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\Options;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Translation\CoverageReport;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces {@see CoverageReport}'s per-language untranslated / needs-update
 * counts on the core WordPress dashboard (issue #636), the way other plugins
 * expose pending-work summaries (e.g. comment moderation) without requiring a
 * visit to the WakaLang admin screens. Each row links into the
 * {@see TranslationHubPage} filtered view — the same drill-down target the
 * Tools screen's coverage panel ({@see ToolsCoveragePanel}) links to.
 *
 * Gated on `edit_posts` (the same standard the Translation Hub itself gates
 * on), independent of the Tools screen's `manage_options` page-level gate, so
 * any user who can usefully act on the numbers sees the widget. A user
 * restricted by {@see TranslationPermissionService} (Issue #304) only sees
 * their assigned languages' rows — matching the Translation Hub's own
 * allow-list scoping (PRODUCT_SPEC §9.1) over this same underlying data.
 *
 * The dashboard is loaded far more often than the Tools/Hub screens, so the
 * full (unscoped) summary — 2 anti-join queries per enabled non-default
 * language — is cached in a short-lived, site-wide transient rather than
 * recomputed on every dashboard view (CoverageReport itself only memoises
 * per-request, see its class docblock); the allow-list scoping above is
 * applied per-render, after the cached read, so the cache stays shared and
 * user-independent. A `Language` value object is not stored in the cache;
 * only the primitives the widget renders are, keeping the cached shape
 * independent of that class. The cache is invalidated proactively on the
 * writes that can change it (a translation link/unlink, or the language
 * registry itself) rather than relying on the TTL alone, so a "no other
 * language yet" empty state does not linger after a language is added.
 */
class DashboardWidget {

	/**
	 * `wp_add_dashboard_widget()` id.
	 */
	const WIDGET_ID = 'wakalang_translation_coverage';

	/**
	 * Transient key for the cached summary rows.
	 */
	const CACHE_KEY = 'wakalang_dashboard_coverage_summary';

	/**
	 * Cache lifetime — a backstop under the proactive invalidation above, for
	 * any write path that does not fire one of the hooked events.
	 */
	const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Untranslated-content coverage report.
	 *
	 * @var CoverageReport
	 */
	private $coverage;

	/**
	 * Language allow-list permission service (Issue #304).
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Constructor.
	 *
	 * @param CoverageReport               $coverage    Untranslated-content coverage report.
	 * @param TranslationPermissionService $permissions Language allow-list permission service.
	 */
	public function __construct( CoverageReport $coverage, TranslationPermissionService $permissions ) {
		$this->coverage    = $coverage;
		$this->permissions = $permissions;
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_dashboard_setup', array( $this, 'register' ) );
		add_action( 'wakalang_translation_group_updated', array( $this, 'flush_cache' ) );
		add_action( 'update_option_' . Options::LANGUAGES, array( $this, 'flush_cache' ) );
		add_action( 'add_option_' . Options::LANGUAGES, array( $this, 'flush_cache' ) );
	}

	/**
	 * Register the dashboard widget for a user who can act on its numbers.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'WakaLang Translation Coverage', 'wakalang' ),
			array( $this, 'render' )
		);
	}

	/**
	 * Discard the cached summary so the next render re-queries it.
	 *
	 * @return void
	 */
	public function flush_cache() {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Render the widget body.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$summary = $this->visible_summary();

		if ( empty( $summary ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to see its translation coverage.', 'wakalang' ); ?>
			</p>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<p>
					<a href="<?php echo esc_url( menu_page_url( LanguagesPage::MENU_SLUG, false ) ); ?>"><?php esc_html_e( 'Manage languages', 'wakalang' ); ?></a>
				</p>
			<?php endif; ?>
			<?php
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Untranslated', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Needs update', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $summary as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row['name'] ); ?></th>
						<td><?php $this->render_count_cell( $row['code'], (int) $row['count'], 'untranslated' ); ?></td>
						<td><?php $this->render_count_cell( $row['code'], (int) $row['needs_update_count'], 'needs_update' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p>
			<a href="<?php echo esc_url( menu_page_url( TranslationHubPage::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Open the Translation Hub', 'wakalang' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Render one count cell, linking into the Translation Hub's matching
	 * filtered view when there is something to act on.
	 *
	 * @param string $code   Language code.
	 * @param int    $count  Count to display.
	 * @param string $status Translation Hub status filter value.
	 * @return void
	 */
	private function render_count_cell( $code, $count, $status ) {
		$formatted = number_format_i18n( $count );

		if ( $count <= 0 ) {
			echo esc_html( $formatted );
			return;
		}

		printf(
			'<a href="%s">%s</a>',
			esc_url( $this->hub_url( $code, $status ) ),
			esc_html( $formatted )
		);
	}

	/**
	 * The cached summary, scoped to the current user's language allow-list
	 * (Issue #304) — every row for an unrestricted user, only the assigned
	 * languages for a restricted one.
	 *
	 * @return array<int,array{code:string,name:string,count:int,needs_update_count:int}>
	 */
	private function visible_summary() {
		$summary = $this->cached_summary();
		$user_id = get_current_user_id();

		if ( ! $this->permissions->is_restricted_user( $user_id ) ) {
			return $summary;
		}

		$permissions = $this->permissions;

		return array_values(
			array_filter(
				$summary,
				static function ( $row ) use ( $permissions, $user_id ) {
					return $permissions->can_access_language( $user_id, $row['code'] );
				}
			)
		);
	}

	/**
	 * The site-wide cached summary, keyed to the primitives the widget needs
	 * rather than the {@see CoverageReport::summary()} return shape (Language
	 * value objects) — shared across every viewer regardless of their own
	 * allow-list, which is applied afterward by {@see visible_summary()}.
	 *
	 * @return array<int,array{code:string,name:string,count:int,needs_update_count:int}>
	 */
	private function cached_summary() {
		$cached = get_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$summary = array();

		foreach ( $this->coverage->summary() as $row ) {
			$summary[] = array(
				'code'               => $row['language']->code(),
				'name'               => $row['language']->display_name(),
				'count'              => (int) $row['count'],
				'needs_update_count' => (int) $row['needs_update_count'],
			);
		}

		set_transient( self::CACHE_KEY, $summary, self::CACHE_TTL );

		return $summary;
	}

	/**
	 * The Translation Hub screen URL, pre-filtered to a language and status.
	 *
	 * @param string $code   Target language code.
	 * @param string $status Status filter ('untranslated'/'needs_update').
	 * @return string
	 */
	private function hub_url( $code, $status ) {
		return add_query_arg(
			array(
				'language' => $code,
				'status'   => $status,
			),
			menu_page_url( TranslationHubPage::PAGE_SLUG, false )
		);
	}
}
