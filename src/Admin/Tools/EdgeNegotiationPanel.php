<?php
/**
 * "Edge negotiation" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\EdgeNegotiationRules;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only panel showing Apache / nginx / Cloudflare snippets that answer the
 * site root at the edge (Issue #720). It writes no file and sends no request:
 * the administrator copies and applies the rules.
 */
class EdgeNegotiationPanel {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlBuilder         $builder    URL builder.
	 * @param Options            $options    Settings.
	 */
	public function __construct( LanguageRepository $repository, UrlBuilder $builder, Options $options ) {
		$this->repository = $repository;
		$this->builder    = $builder;
		$this->options    = $options;
	}

	/**
	 * Build the rules for the current registry.
	 *
	 * @return EdgeNegotiationRules
	 */
	public function rules() {
		$settings  = $this->options->get_settings();
		$root_path = (string) wp_parse_url( HomeUrlFilter::raw_home_url( '/' ), PHP_URL_PATH );
		$root_norm = '/' . trim( $root_path, '/' );
		$rows      = array();

		foreach ( $this->repository->enabled() as $language ) {
			$target = $this->builder->home( $language->code() );
			$path   = '/' . trim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' );

			$rows[] = array(
				'code'    => $language->code(),
				'locale'  => $language->locale(),
				'target'  => $target,
				'is_root' => $path === $root_norm,
			);
		}

		return new EdgeNegotiationRules(
			$rows,
			$this->repository->default_code(),
			! empty( $settings['store_preferred_language_cookie'] ),
			$root_path
		);
	}

	/**
	 * Render the section.
	 *
	 * @return void
	 */
	public function render() {
		$rules = $this->rules();
		?>
		<h2><?php esc_html_e( 'Edge negotiation', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Answer the site root (/) at your web server or CDN instead of WordPress, so the root can be cached. WakaLang only generates text here: it writes no file and sends no request. Copy a snippet and apply it yourself.', 'wakalang' ); ?>
		</p>
		<?php if ( ! $rules->is_available() ) : ?>
			<p><?php esc_html_e( 'Enable at least two languages to generate rules.', 'wakalang' ); ?></p>
			<?php
			return;
		endif;
		?>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'Order: preferred-language cookie, then Accept-Language, then the default language. The same order as WordPress root negotiation.', 'wakalang' ); ?></li>
			<li><?php esc_html_e( 'Only the bare root without a query string is handled. Apache and nginx rules use the first acceptable Accept-Language item in header order, which matches browsers because they send descending quality values. Filters on wakalang_root_language_detected are not applied at the edge.', 'wakalang' ); ?></li>
			<li><?php esc_html_e( 'Cloudflare rules read the first three Accept-Language items (sorted by quality). Cloudflare drops the * wildcard, so a header that starts with * picks the next listed language instead of the default. Check the rules in the dashboard expression preview before deploying.', 'wakalang' ); ?></li>
			<li><?php esc_html_e( 'After applying a snippet and checking it, you can turn off root language negotiation in Settings. The root is then answered at the edge and can be cached.', 'wakalang' ); ?></li>
		</ul>
		<?php
		$this->snippet( __( 'Apache (.htaccess)', 'wakalang' ), $rules->apache() );
		$this->snippet( __( 'nginx', 'wakalang' ), $rules->nginx() );
		$this->snippet( __( 'Cloudflare Redirect Rules', 'wakalang' ), $rules->cloudflare() );
	}

	/**
	 * Render one snippet.
	 *
	 * @param string $title Title.
	 * @param string $code  Snippet.
	 * @return void
	 */
	private function snippet( $title, $code ) {
		?>
		<h3><?php echo esc_html( $title ); ?></h3>
		<textarea class="large-text code" rows="<?php echo esc_attr( (string) min( 24, substr_count( $code, "\n" ) + 1 ) ); ?>" readonly="readonly" onfocus="this.select();"><?php echo esc_textarea( $code ); ?></textarea>
		<?php
	}
}
