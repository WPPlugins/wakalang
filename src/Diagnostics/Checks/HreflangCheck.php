<?php
/**
 * Check: hreflang preconditions (reciprocity, URL resolution, x-default).
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "hreflangの自己参照・相互参照・URL解決" (issue #286).
 *
 * Bounded, config-level: reciprocal hreflang needs at least two enabled
 * languages, every non-default enabled language needs a URL prefix so its pages
 * resolve to a distinct URL, and a manually set x-default URL must stay on this
 * site. Per-page reciprocity is emitted at render time by
 * {@see \WakaLang\Frontend\HreflangRenderer}; this check verifies the
 * preconditions without scanning posts.
 */
class HreflangCheck extends AbstractCheck {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 * @param Options            $options   Settings.
	 */
	public function __construct( LanguageRepository $languages, Options $options ) {
		$this->languages = $languages;
		$this->options   = $options;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'hreflang';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'hreflang', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$enabled  = $this->languages->enabled();
		$findings = array();
		$fix      = array(
			'label' => __( 'Open the Languages screen', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang' ),
		);

		if ( count( $enabled ) < 2 ) {
			return array(
				$this->recommended(
					'single_language',
					__( 'Fewer than two languages are enabled', 'wakalang' ),
					__( 'hreflang alternate links and the language switcher stay inactive until at least two languages are enabled.', 'wakalang' ),
					array(
						'type'  => 'setting',
						'value' => 'languages',
					),
					$fix
				),
			);
		}

		foreach ( $enabled as $language ) {
			if ( $language->is_default() ) {
				continue;
			}

			if ( '' === trim( (string) $language->url_prefix() ) ) {
				$findings[] = $this->critical(
					'missing_prefix',
					__( 'A language has no URL prefix', 'wakalang' ),
					sprintf(
						/* translators: %s: language code. */
						__( 'Language "%s" has no URL prefix, so its pages have no distinct URL and hreflang cannot reference them.', 'wakalang' ),
						$language->code()
					),
					array(
						'type'  => 'language',
						'value' => $language->code(),
					),
					$fix
				);
			}
		}

		$settings = $this->options->get_settings();
		if ( ! empty( $settings['enable_x_default'] ) && '' !== trim( (string) $settings['x_default_url'] ) ) {
			$x_default_host = wp_parse_url( (string) $settings['x_default_url'], PHP_URL_HOST );
			$home_host      = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			if ( $x_default_host && $home_host && strtolower( $x_default_host ) !== strtolower( $home_host ) ) {
				$findings[] = $this->recommended(
					'x_default_offsite',
					__( 'The x-default URL points off-site', 'wakalang' ),
					__( 'The configured x-default URL is on a different host than this site. Leave it blank to auto-derive the default-language URL, or point it at this site.', 'wakalang' ),
					array(
						'type'  => 'setting',
						'value' => 'x_default_url',
					),
					array(
						'label' => __( 'Open WakaLang Settings', 'wakalang' ),
						'url'   => admin_url( 'admin.php?page=wakalang-settings' ),
					)
				);
			}
		}

		return $this->problems_or_good(
			$findings,
			'hreflang_ready',
			__( 'hreflang is ready', 'wakalang' ),
			__( 'Every enabled language has a resolvable URL, so reciprocal hreflang alternates can be emitted.', 'wakalang' )
		);
	}
}
