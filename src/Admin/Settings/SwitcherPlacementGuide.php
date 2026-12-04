<?php
/**
 * Local placement guidance and public-page checks for the language switcher.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Translation\PostLanguageScope;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/** Describes configured scope without claiming that a theme has rendered it. */
class SwitcherPlacementGuide {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Public language URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Post language lookup.
	 *
	 * @var PostLanguageScope
	 */
	private $scope;

	/**
	 * Constructor.
	 *
	 * @param Options                $options Settings gateway.
	 * @param PostLanguageScope|null $scope   Optional shared post-language lookup.
	 */
	public function __construct( Options $options, ?PostLanguageScope $scope = null ) {
		global $wpdb;
		$this->languages = new LanguageRepository( $options );
		$this->builder   = new UrlBuilder( $this->languages, $options );
		$this->scope     = $scope ? $scope : new PostLanguageScope( new TranslationRepository( $wpdb, Database::table( $wpdb ) ) );
	}

	/**
	 * Render guidance. All placements remain readable when JavaScript is off.
	 *
	 * @return void
	 */
	public function render() {
		$guidance = array(
			'manual'     => __( 'Manual: appears only where you insert a block, shortcode, or template function. A sidebar used by posts may be absent on the home page or pages.', 'wakalang' ),
			'header'     => __( 'Page header: targets all front-end pages, including the home page, pages, and posts. Your theme must call wp_body_open(); this is the start of the page body, not necessarily inside its navigation header.', 'wakalang' ),
			'footer'     => __( 'Page footer: targets all front-end pages, including the home page, pages, and posts. Your theme must call wp_footer(); the theme controls the final position and visibility.', 'wakalang' ),
			'post_start' => __( 'Post content start: appears before the content of individual posts and pages, including a static home page. Your template must render the content. Posts-list home pages, archives, and search results are excluded.', 'wakalang' ),
			'post_end'   => __( 'Post content end: appears after the content of individual posts and pages, including a static home page. Your template must render the content. Posts-list home pages, archives, and search results are excluded.', 'wakalang' ),
		);
		$home_url = $this->builder->home( $this->languages->default_code() );
		?>
		<div class="wakalang-switcher-placement-guide">
			<div aria-live="polite">
				<?php foreach ( $guidance as $location => $description ) : ?>
					<div data-wakalang-placement="<?php echo esc_attr( $location ); ?>">
						<p class="description"><?php echo esc_html( $description ); ?></p>
						<?php if ( 'manual' === $location ) : ?>
							<ol>
								<li><?php esc_html_e( 'In the page, post, or Site Editor, insert the Language Switcher block. For a shared position, add it to a template part used by each page type you need.', 'wakalang' ); ?></li>
								<li><?php esc_html_e( 'Alternatively, insert a Shortcode block containing [wakalang_switcher]. In a classic theme, use a Shortcode widget in the relevant widget area.', 'wakalang' ); ?></li>
								<li><?php esc_html_e( 'Save the content or template, then check each public page below. A placement in one template does not add it to other templates.', 'wakalang' ); ?></li>
							</ol>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e( 'Saving settings does not verify theme output or guarantee a switcher on every page. Keep Show language switcher enabled and check each page type and language after saving; language links also depend on your fallback settings and available translations.', 'wakalang' ); ?></p>
			<p><strong><?php esc_html_e( 'Check public pages (opens in a new tab)', 'wakalang' ); ?></strong></p>
			<ul>
				<li><a href="<?php echo esc_url( $home_url ? $home_url : home_url( '/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open home page', 'wakalang' ); ?></a></li>
				<?php $this->render_sample( 'page', __( 'Open a published page', 'wakalang' ), __( 'No public page sample is available. Publish a page to check this page type.', 'wakalang' ) ); ?>
				<?php $this->render_sample( 'post', __( 'Open a published post', 'wakalang' ), __( 'No public post sample is available. Publish a post to check this page type.', 'wakalang' ) ); ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Link to a published, non-password-protected sample using its real permalink.
	 *
	 * @param string $post_type Post type.
	 * @param string $label     Link label.
	 * @param string $missing_message     Missing-sample explanation.
	 * @return void
	 */
	private function render_sample( $post_type, $label, $missing_message ) {
		$samples = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'post__not_in'   => 'page' === $post_type ? array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) ) : array(),
			)
		);
		$url     = false;
		if ( $samples ) {
			$code     = $this->scope->language_of( $samples[0]->ID );
			$language = $this->languages->get( $code ? $code : $this->languages->default_code() );
			$raw_url  = get_permalink( $samples[0] );
			if ( $raw_url && ( ! $language || ! $language->is_enabled() ) ) {
				$missing_message = __( 'The selected published sample belongs to an unavailable language. Enable its language or check another public page or post from the content list.', 'wakalang' );
			}
			if ( $language && $language->is_enabled() && $raw_url ) {
				$url = $this->builder->build( $raw_url, $language->code() );
			}
		}
		?>
		<li>
			<?php if ( $url ) : ?>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $label ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $missing_message ); ?>
			<?php endif; ?>
		</li>
		<?php
	}
}
