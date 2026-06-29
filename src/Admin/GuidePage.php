<?php
/**
 * In-plugin user guide screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the WakaLang user manual inside wp-admin.
 */
class GuidePage {

	const PAGE_SLUG            = 'wakalang-guide';
	const TAB_GETTING_STARTED  = 'getting-started';
	const TAB_USAGE            = 'usage';
	const TAB_FAQ              = 'faq';
	const TAB_TROUBLESHOOTING  = 'troubleshooting';
	const TAB_SUPPORT          = 'support';
	const TAB_PRO              = 'pro';
	const TAB_SYSTEM_INFO      = 'system-info';
	const SUPPORT_LINKS_FILTER = 'wakalang_support_links';

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Hook into admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
	}

	/**
	 * Add the Guide submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Guide', 'wakalang' ),
			__( 'Guide', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $hook );
	}

	/**
	 * Render the Guide screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$active_tab = $this->active_tab();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WakaLang — Guide', 'wakalang' ); ?></h1>
			<p class="description"><?php esc_html_e( 'The user manual, FAQ, troubleshooting checklist, and support information live here inside WordPress.', 'wakalang' ); ?></p>
			<?php $this->render_tabs( $active_tab ); ?>
			<div class="wakalang-guide">
				<?php $this->render_tab_content( $active_tab ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The active tab, allowlisted from the read-only tab query parameter.
	 *
	 * @return string
	 */
	public function active_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection for display; value is allowlisted below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_GETTING_STARTED;

		return isset( $this->tabs()[ $tab ] ) ? $tab : self::TAB_GETTING_STARTED;
	}

	/**
	 * Tab definitions.
	 *
	 * @return array<string,string>
	 */
	private function tabs() {
		return array(
			self::TAB_GETTING_STARTED => __( 'Getting Started', 'wakalang' ),
			self::TAB_USAGE           => __( 'Usage', 'wakalang' ),
			self::TAB_FAQ             => __( 'FAQ', 'wakalang' ),
			self::TAB_TROUBLESHOOTING => __( 'Troubleshooting', 'wakalang' ),
			self::TAB_SUPPORT         => __( 'Support', 'wakalang' ),
			self::TAB_PRO             => __( 'Pro', 'wakalang' ),
			self::TAB_SYSTEM_INFO     => __( 'System Information', 'wakalang' ),
		);
	}

	/**
	 * Render the tab bar.
	 *
	 * @param string $active_tab Active tab slug.
	 * @return void
	 */
	private function render_tabs( $active_tab ) {
		$base = menu_page_url( self::PAGE_SLUG, false );
		?>
		<h2 class="nav-tab-wrapper">
			<?php foreach ( $this->tabs() as $tab => $label ) : ?>
				<?php
				$url     = self::TAB_GETTING_STARTED === $tab ? $base : add_query_arg( array( 'tab' => $tab ), $base );
				$classes = 'nav-tab' . ( $active_tab === $tab ? ' nav-tab-active' : '' );
				?>
				<a class="<?php echo esc_attr( $classes ); ?>" href="<?php echo esc_url( $url ); ?>" <?php echo $active_tab === $tab ? 'aria-current="page"' : ''; ?>>
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
		</h2>
		<?php
	}

	/**
	 * Render the selected tab content.
	 *
	 * @param string $tab Tab slug.
	 * @return void
	 */
	private function render_tab_content( $tab ) {
		if ( self::TAB_USAGE === $tab ) {
			$this->render_usage();
		} elseif ( self::TAB_FAQ === $tab ) {
			$this->render_faq();
		} elseif ( self::TAB_TROUBLESHOOTING === $tab ) {
			$this->render_troubleshooting();
		} elseif ( self::TAB_SUPPORT === $tab ) {
			$this->render_support();
		} elseif ( self::TAB_PRO === $tab ) {
			$this->render_pro();
		} elseif ( self::TAB_SYSTEM_INFO === $tab ) {
			$this->render_system_info();
		} else {
			$this->render_getting_started();
		}
	}

	/**
	 * Render the Getting Started tab.
	 *
	 * @return void
	 */
	private function render_getting_started() {
		$this->render_steps(
			__( 'Start with the smallest working setup', 'wakalang' ),
			array(
				__( 'Open WakaLang → Languages and add every language your site will publish.', 'wakalang' ),
				__( 'Set the default language and confirm each URL prefix, such as /en/ or /ja/.', 'wakalang' ),
				__( 'Open WakaLang → Settings and choose whether the switcher appears in the header, footer, block, shortcode, or theme template.', 'wakalang' ),
				__( 'Edit each post, page, or term and assign its language in the WakaLang editor panel.', 'wakalang' ),
				__( 'Link translated versions into a translation group, then check the front end under each language prefix.', 'wakalang' ),
			)
		);
	}

	/**
	 * Render the Usage tab.
	 *
	 * @return void
	 */
	private function render_usage() {
		$this->render_cards(
			array(
				array(
					'title' => __( 'Languages and URLs', 'wakalang' ),
					'items' => array(
						__( 'The URL prefix is the source of truth for the current language.', 'wakalang' ),
						__( 'Changing language prefixes can require flushing rewrite rules and clearing caches.', 'wakalang' ),
						__( 'The default language keeps the behavior selected in URL mode settings.', 'wakalang' ),
					),
				),
				array(
					'title' => __( 'Switcher placement', 'wakalang' ),
					'items' => array(
						__( 'Use the automatic header or footer placement for site-wide navigation.', 'wakalang' ),
						__( 'Use the Language Switcher block, shortcode, or template function when a theme-specific position is better.', 'wakalang' ),
						__( 'The global switcher toggle hides the switcher without removing blocks or shortcodes from content.', 'wakalang' ),
					),
				),
				array(
					'title' => __( 'Translations and checks', 'wakalang' ),
					'items' => array(
						__( 'Use the editor panel to assign a language and connect translated versions.', 'wakalang' ),
						__( 'Use WakaLang → Tools to check translation coverage and maintenance status.', 'wakalang' ),
						__( 'Verify public pages, menus, archives, search results, feeds, and sitemaps under each language prefix.', 'wakalang' ),
					),
				),
			)
		);
	}

	/**
	 * Render the FAQ tab.
	 *
	 * @return void
	 */
	private function render_faq() {
		$this->render_questions(
			array(
				array(
					'question' => __( 'What should I do first after installing WakaLang?', 'wakalang' ),
					'answer'   => __( 'Add your languages, set the default language, choose switcher placement, then assign languages to your existing posts and pages.', 'wakalang' ),
				),
				array(
					'question' => __( 'Why are my settings not reflected on the front end?', 'wakalang' ),
					'answer'   => __( 'Flush rewrite rules from WakaLang → Tools, clear page and object caches, and confirm that you are viewing a URL with the expected language prefix.', 'wakalang' ),
				),
				array(
					'question' => __( 'Can WakaLang work with my theme or cache plugin?', 'wakalang' ),
					'answer'   => __( 'Yes in normal setups. Clear caches after changing URL, menu, or switcher settings, and temporarily disable optimization plugins when isolating a conflict.', 'wakalang' ),
				),
				array(
					'question' => __( 'What is the difference between Free and Pro?', 'wakalang' ),
					'answer'   => __( 'WakaLang Free handles manual multilingual publishing. WakaLang Pro is a separate add-on for licensed AI-assisted translation workflows and is not bundled in the free plugin.', 'wakalang' ),
				),
				array(
					'question' => __( 'Where can I get support?', 'wakalang' ),
					'answer'   => __( 'Use the WordPress.org support forum for the free plugin. Use the Pro support route for license, billing, refund, account, or paid add-on questions.', 'wakalang' ),
				),
			)
		);
	}

	/**
	 * Render the Troubleshooting tab.
	 *
	 * @return void
	 */
	private function render_troubleshooting() {
		$this->render_steps(
			__( 'Troubleshooting checklist', 'wakalang' ),
			array(
				__( 'Confirm the page URL includes the intended language prefix.', 'wakalang' ),
				__( 'Flush rewrite rules from WakaLang → Tools after changing prefixes or URL behavior.', 'wakalang' ),
				__( 'Clear page cache, object cache, CDN cache, and browser cache.', 'wakalang' ),
				__( 'Temporarily switch to a default theme or disable optimization plugins to isolate conflicts.', 'wakalang' ),
				__( 'Confirm your account can manage options when changing plugin settings.', 'wakalang' ),
				__( 'Copy the System Information summary before opening a support request.', 'wakalang' ),
			)
		);
	}

	/**
	 * Render the Support tab.
	 *
	 * @return void
	 */
	private function render_support() {
		$links = $this->support_links();
		?>
		<h2><?php esc_html_e( 'Support routes', 'wakalang' ); ?></h2>
		<p><?php esc_html_e( 'Free support and Pro support are intentionally separated so public forums do not receive private account, payment, or license details.', 'wakalang' ); ?></p>
		<table class="widefat striped">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Free plugin support', 'wakalang' ); ?></th>
					<td>
						<?php if ( ! empty( $links['free_support'] ) ) : ?>
							<a href="<?php echo esc_url( $links['free_support'] ); ?>"><?php esc_html_e( 'WordPress.org support forum', 'wakalang' ); ?></a>
						<?php else : ?>
							<?php esc_html_e( 'Use the WordPress.org support forum for WakaLang Free.', 'wakalang' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Pro, license, billing, refund, and account support', 'wakalang' ); ?></th>
					<td>
						<?php if ( ! empty( $links['pro_support'] ) ) : ?>
							<a href="<?php echo esc_url( $links['pro_support'] ); ?>"><?php esc_html_e( 'Open Pro support', 'wakalang' ); ?></a>
						<?php else : ?>
							<?php esc_html_e( 'No external Pro support URL is configured yet. Do not post license keys, API keys, account details, or payment information in the public forum.', 'wakalang' ); ?>
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the Pro tab.
	 *
	 * @return void
	 */
	private function render_pro() {
		$this->render_cards(
			array(
				array(
					'title' => __( 'What Free includes', 'wakalang' ),
					'items' => array(
						__( 'Language registration, URL-prefix routing, language switcher output, hreflang, link preservation, translation groups, term translation, SEO metadata, and coverage tools.', 'wakalang' ),
						__( 'No telemetry, no license checks, and no external translation service calls.', 'wakalang' ),
					),
				),
				array(
					'title' => __( 'What Pro adds', 'wakalang' ),
					'items' => array(
						__( 'WakaLang Pro is a separate add-on for licensed AI-assisted translation workflows.', 'wakalang' ),
						__( 'The free WordPress.org plugin does not bundle Pro code or locked Pro-only controls.', 'wakalang' ),
						__( 'When Pro is installed, license keys are entered on the Pro license screen, not on this free-plugin guide page.', 'wakalang' ),
					),
				),
				array(
					'title' => __( 'License troubleshooting', 'wakalang' ),
					'items' => array(
						__( 'Confirm the key was copied exactly and that the site can reach the license provider only when an administrator explicitly activates Pro.', 'wakalang' ),
						__( 'Do not share license keys, API keys, or payment details in the public WordPress.org forum.', 'wakalang' ),
					),
				),
			)
		);
	}

	/**
	 * Render the System Information tab.
	 *
	 * @return void
	 */
	private function render_system_info() {
		?>
		<h2><?php esc_html_e( 'System Information', 'wakalang' ); ?></h2>
		<p><?php esc_html_e( 'Share this summary when asking for support. It intentionally excludes API keys, license keys, tokens, and other secrets.', 'wakalang' ); ?></p>
		<table class="widefat striped">
			<tbody>
				<?php foreach ( $this->system_info_rows() as $label => $value ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td><?php echo esc_html( $value ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render an ordered list of steps.
	 *
	 * @param string            $title Title.
	 * @param array<int,string> $steps Steps.
	 * @return void
	 */
	private function render_steps( $title, array $steps ) {
		?>
		<h2><?php echo esc_html( $title ); ?></h2>
		<ol>
			<?php foreach ( $steps as $step ) : ?>
				<li><?php echo esc_html( $step ); ?></li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	/**
	 * Render card-like sections using core admin markup.
	 *
	 * @param array<int,array{title:string,items:array<int,string>}> $cards Cards.
	 * @return void
	 */
	private function render_cards( array $cards ) {
		foreach ( $cards as $card ) {
			?>
			<h2><?php echo esc_html( $card['title'] ); ?></h2>
			<ul>
				<?php foreach ( $card['items'] as $item ) : ?>
					<li><?php echo esc_html( $item ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php
		}
	}

	/**
	 * Render FAQ entries.
	 *
	 * @param array<int,array{question:string,answer:string}> $questions Questions.
	 * @return void
	 */
	private function render_questions( array $questions ) {
		foreach ( $questions as $entry ) {
			?>
			<h2><?php echo esc_html( $entry['question'] ); ?></h2>
			<p><?php echo esc_html( $entry['answer'] ); ?></p>
			<?php
		}
	}

	/**
	 * Support link configuration.
	 *
	 * @return array<string,string>
	 */
	private function support_links() {
		$links = apply_filters(
			'wakalang_support_links',
			array(
				'free_support'  => 'https://wordpress.org/support/plugin/wakalang/',
				'pro_support'   => '',
				'account'       => '',
				'documentation' => '',
			)
		);

		if ( ! is_array( $links ) ) {
			return array();
		}

		$clean = array();
		foreach ( $links as $key => $url ) {
			$clean[ sanitize_key( $key ) ] = esc_url_raw( (string) $url );
		}

		return $clean;
	}

	/**
	 * System information rows safe to display.
	 *
	 * @return array<string,string>
	 */
	private function system_info_rows() {
		$settings = $this->options->get_settings();
		$theme    = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;

		$theme_name    = is_object( $theme ) ? (string) $theme->get( 'Name' ) : '';
		$theme_version = is_object( $theme ) ? (string) $theme->get( 'Version' ) : '';

		$rows = array(
			__( 'WordPress version', 'wakalang' )      => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			__( 'PHP version', 'wakalang' )            => PHP_VERSION,
			__( 'WakaLang version', 'wakalang' )       => defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : '',
			__( 'Theme', 'wakalang' )                  => trim( $theme_name . ' ' . $theme_version ),
			__( 'Multisite', 'wakalang' )              => function_exists( 'is_multisite' ) && is_multisite() ? __( 'Yes', 'wakalang' ) : __( 'No', 'wakalang' ),
			__( 'Debug mode', 'wakalang' )             => defined( 'WP_DEBUG' ) && WP_DEBUG ? __( 'Enabled', 'wakalang' ) : __( 'Disabled', 'wakalang' ),
			__( 'URL mode', 'wakalang' )               => isset( $settings['url_mode'] ) ? (string) $settings['url_mode'] : '',
			__( 'Fallback mode', 'wakalang' )          => isset( $settings['fallback_mode'] ) ? (string) $settings['fallback_mode'] : '',
			__( 'Switcher', 'wakalang' )               => ! empty( $settings['show_switcher'] ) ? __( 'Enabled', 'wakalang' ) : __( 'Disabled', 'wakalang' ),
			__( 'Switcher placement', 'wakalang' )     => isset( $settings['switcher_location'] ) ? (string) $settings['switcher_location'] : '',
			__( 'Query filtering', 'wakalang' )        => ! empty( $settings['query_filter_enabled'] ) ? __( 'Enabled', 'wakalang' ) : __( 'Disabled', 'wakalang' ),
			__( 'Pro add-on', 'wakalang' )             => function_exists( 'wakalang_is_pro_active' ) && wakalang_is_pro_active() ? __( 'Active', 'wakalang' ) : __( 'Inactive', 'wakalang' ),
			__( 'License secret display', 'wakalang' ) => __( 'Hidden', 'wakalang' ),
		);

		return array_filter(
			$rows,
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);
	}
}
