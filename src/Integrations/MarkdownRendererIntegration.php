<?php
/**
 * Markdown Renderer for GitHub (GFMR) cooperation.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Lets WakaLang and the "Markdown Renderer for GitHub" plugin cooperate when
 * both are active, instead of one taking the other over.
 *
 * Division of labour:
 * - **WakaLang owns the site-wide language spine** — URL-prefix routing, the
 *   language switcher, hreflang, menu/link localization, current-language
 *   persistence. GFMR's own duplicate multilingual SEO is suppressed (the two
 *   `gfmr_multilingual_*` gate filters), so WakaLang is the single source of truth.
 * - **GFMR owns per-post content** — a single post can carry per-language
 *   markdown body / taxonomy / featured image, and GFMR renders the right variant
 *   from the URL path prefix WakaLang produces.
 *
 * For such a "self-translating" post (one post serving every language) WakaLang
 * therefore does **not** ask for a separate translated post: the meta box steps
 * aside (via the generic `wakalang_translations_*` seam) and the switcher /
 * hreflang point every language at the same post under its prefix (via the
 * existing `wakalang_translate_post_url` filter).
 *
 * **Fail-closed.** GFMR selects its body variant purely from the URL path prefix
 * (`detect_url_language_for_block()`), so cooperation only works when the two
 * plugins' language settings line up (GFMR path mode, WakaLang's 2-letter url
 * prefixes ⊆ GFMR's supported codes, matching default + hide-default policy).
 * When they do not, GFMR would silently render the wrong language; so cooperation
 * is enabled **only while `config_aligned()` holds** — otherwise WakaLang keeps
 * just the SEO suppression and shows an alignment notice.
 *
 * Coupling note: only `gfmr_multilingual_taxonomy_current_language` is a
 * documented GFMR extension point. `GFMR_Multilingual::get_post_available_languages()`
 * and the `GFMR_Settings` keys are GFMR-internal; every access is guarded
 * (`class_exists`/`method_exists`) and degrades to suppression-only when absent.
 * Detection seams are `protected` so unit tests can drive every path.
 */
class MarkdownRendererIntegration {

	/**
	 * GFMR settings class (the author's legacy namespace).
	 */
	const GFMR_SETTINGS_CLASS = '\\Wakalab\\WpGfmRenderer\\GFMR_Settings';

	/**
	 * GFMR multilingual class.
	 */
	const GFMR_MULTILINGUAL_CLASS = '\\Wakalab\\WpGfmRenderer\\GFMR_Multilingual';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Options gateway (url mode / default-prefix policy).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Prefix swapper.
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Request-context URL resolver (current URL).
	 *
	 * @var UrlResolver
	 */
	private $resolver;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param Options            $options    Options gateway.
	 * @param UrlBuilder         $builder    Prefix swapper.
	 * @param UrlResolver        $resolver   Request-context URL resolver.
	 * @param LanguageContext    $context    Current-language context.
	 */
	public function __construct(
		LanguageRepository $repository,
		Options $options,
		UrlBuilder $builder,
		UrlResolver $resolver,
		LanguageContext $context
	) {
		$this->repository = $repository;
		$this->options    = $options;
		$this->builder    = $builder;
		$this->resolver   = $resolver;
		$this->context    = $context;
	}

	/**
	 * Register the GFMR cooperation / compatibility hooks.
	 *
	 * No-op when GFMR is absent. Wired on `init` priority 0 so the suppression
	 * filters are in place before GFMR evaluates them (its URL rewriter runs on
	 * `init:5`, its multilingual layer on `wp`).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->markdown_renderer_active() ) {
			return;
		}

		// WakaLang owns site-wide multilingual SEO — suppress GFMR's duplicate
		// hreflang / canonical / URL rewriting. Its per-post body rendering reads
		// the URL path prefix directly and is unaffected.
		add_filter( 'gfmr_multilingual_url_enabled', '__return_false' );
		add_filter( 'gfmr_multilingual_enabled', '__return_false' );

		// WakaLang owns the site-wide language switcher. GFMR exposes this public
		// gate so cooperating multilingual plugins can suppress its own
		// header/footer/shortcode switchers before any duplicate HTML is rendered.
		add_filter( 'gfmr_language_switcher_enabled', array( $this, 'filter_gfmr_language_switcher_enabled' ), 10, 3 );

		// Cooperation is only safe when the two plugins' language settings line up
		// (otherwise GFMR would render the wrong body variant). Fail closed.
		if ( ! $this->config_aligned() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( $this, 'render_alignment_notice' ) );
			}

			return;
		}

		// Meta box: a GFMR self-translating post manages its own languages, so the
		// WakaLang grouping UI steps aside.
		add_filter( 'wakalang_translations_externally_managed', array( $this, 'filter_externally_managed' ), 10, 2 );
		add_filter( 'wakalang_translations_external_manager_notice', array( $this, 'filter_external_manager_notice' ), 10, 2 );

		// Switcher / hreflang: point every language at the same post under its
		// prefix (priority 11 wins over the translation table for these posts).
		add_filter( 'wakalang_translate_post_url', array( $this, 'filter_translate_post_url' ), 11, 3 );

		// Align GFMR's per-language taxonomy with WakaLang's current language.
		add_filter( 'gfmr_multilingual_taxonomy_current_language', array( $this, 'filter_taxonomy_language' ), 10, 3 );
	}

	/**
	 * Disable GFMR's own switcher output while WakaLang provides the site-wide UI.
	 *
	 * @param bool                $enabled Whether GFMR would render its switcher.
	 * @param string              $context GFMR render context (`header`, `footer`, `shortcode`).
	 * @param array<string,mixed> $args GFMR render args.
	 * @return bool
	 */
	public function filter_gfmr_language_switcher_enabled( $enabled, $context = '', $args = array() ) {
		unset( $enabled, $context, $args );

		return false;
	}

	/**
	 * Declare a GFMR self-translating post's translations externally managed.
	 *
	 * @param bool $managed   Whether already declared managed.
	 * @param int  $object_id Post id.
	 * @return bool
	 */
	public function filter_externally_managed( $managed, $object_id ) {
		if ( $managed ) {
			return true;
		}

		return $this->gfmr_post_is_multilingual( $object_id );
	}

	/**
	 * The "managed by Markdown Renderer" meta-box notice.
	 *
	 * @param string $notice    Existing notice (respected when non-empty).
	 * @param int    $object_id Post id.
	 * @return string
	 */
	public function filter_external_manager_notice( $notice, $object_id ) {
		if ( '' !== (string) $notice ) {
			return $notice;
		}

		$prefixes = $this->gfmr_post_prefixes( $object_id );
		if ( empty( $prefixes ) ) {
			return $notice;
		}

		return esc_html(
			sprintf(
				/* translators: %s: comma-separated language URL prefixes. */
				__( 'This post\'s languages (%s) are managed by Markdown Renderer for GitHub. WakaLang routes the matching URL prefixes to this post automatically.', 'wakalang' ),
				implode( ', ', $prefixes )
			)
		);
	}

	/**
	 * Resolve a self-translating post's per-language URL to the same post under
	 * the target prefix (keeping the current request's query / fragment).
	 *
	 * @param string $url             Default (prefix-swapped) URL.
	 * @param int    $object_id       Queried object id (0 on non-singular).
	 * @param string $target_language Target language code.
	 * @return string Resolved URL, or '' when the post has no such variant.
	 */
	public function filter_translate_post_url( $url, $object_id, $target_language ) {
		if ( (int) $object_id <= 0 ) {
			return $url;
		}

		$prefixes = $this->gfmr_post_prefixes( $object_id );
		if ( empty( $prefixes ) ) {
			return $url;
		}

		$language = $this->repository->get( (string) $target_language );
		if ( null === $language ) {
			return $url;
		}

		if ( ! in_array( $this->two_letter( $language->url_prefix() ), $prefixes, true ) ) {
			// No variant for this language → let WakaLang fall back (hreflang skip
			// / switcher fallback) instead of pointing at a non-existent version.
			return '';
		}

		return $this->builder->build( $this->resolver->current_url(), (string) $target_language );
	}

	/**
	 * Feed WakaLang's current language to GFMR's per-language taxonomy (front-end
	 * only; admin/REST save keeps GFMR's own resolution).
	 *
	 * @param string              $language Default language code.
	 * @param int                 $object_id Post id.
	 * @param array<string,mixed> $settings GFMR settings.
	 * @return string
	 */
	public function filter_taxonomy_language( $language, $object_id, $settings ) {
		unset( $object_id, $settings );

		if ( is_admin() ) {
			return $language;
		}

		$current = $this->repository->get( $this->context->get_current_language() );
		if ( null === $current ) {
			return $language;
		}

		return $this->two_letter( $current->url_prefix() );
	}

	/**
	 * Output the language-settings alignment notice.
	 *
	 * @return void
	 */
	public function render_alignment_notice() {
		if ( ! $this->is_wakalang_admin_screen() ) {
			return;
		}

		$issues = $this->config_mismatches();
		if ( empty( $issues ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p><p>%s</p></div>',
			esc_html__( 'WakaLang and Markdown Renderer for GitHub have mismatched language settings, so per-post language cooperation is paused until they match:', 'wakalang' ),
			esc_html( implode( '  •  ', $issues ) )
		);
	}

	/**
	 * Whether the current admin screen is a WakaLang screen or the Plugins screen.
	 *
	 * Keeps the alignment notice limited in scope so it never appears on unrelated
	 * dashboard pages. Every WakaLang admin screen id contains "wakalang" (the
	 * top-level menu slug); the Plugins screen id is "plugins".
	 *
	 * @return bool
	 */
	private function is_wakalang_admin_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( null === $screen ) {
			return false;
		}

		return false !== strpos( $screen->id, 'wakalang' ) || 'plugins' === $screen->id;
	}

	/**
	 * Whether the Markdown Renderer for GitHub plugin is active.
	 *
	 * @return bool
	 */
	protected function markdown_renderer_active() {
		return defined( 'GFMR_VERSION' );
	}

	/**
	 * Whether the two plugins' language settings allow cooperation.
	 *
	 * @return bool
	 */
	protected function config_aligned() {
		return empty( $this->config_mismatches() );
	}

	/**
	 * The list of language-setting mismatches (empty = aligned), for the admin
	 * notice and the alignment gate.
	 *
	 * @return string[]
	 */
	protected function config_mismatches() {
		$gfmr = $this->gfmr_config();
		if ( null === $gfmr ) {
			return array( __( 'Markdown Renderer for GitHub language settings are unavailable.', 'wakalang' ) );
		}

		$issues = array();

		if ( 'path' !== $gfmr['url_mode'] ) {
			$issues[] = __( 'Set Markdown Renderer for GitHub to path-based URL mode.', 'wakalang' );
		}

		foreach ( $this->repository->enabled() as $language ) {
			$prefix = $this->two_letter( $language->url_prefix() );

			if ( '' === $prefix ) {
				/* translators: %s: language code. */
				$issues[] = sprintf( __( 'Language %s needs a 2-letter URL prefix to match Markdown Renderer.', 'wakalang' ), $language->code() );
				continue;
			}

			if ( ! in_array( $prefix, $gfmr['supported'], true ) ) {
				/* translators: %s: two-letter language prefix. */
				$issues[] = sprintf( __( 'Markdown Renderer is missing the %s language.', 'wakalang' ), $prefix );
			}
		}

		$default_prefix = $this->two_letter( $this->repository->get_default()->url_prefix() );
		if ( '' !== $default_prefix && $default_prefix !== $gfmr['default'] ) {
			$issues[] = __( 'Match the default language in both plugins.', 'wakalang' );
		}

		if ( $this->options->hides_default_prefix() !== $gfmr['hide_default'] ) {
			$issues[] = __( 'Match the hide-default-prefix setting in both plugins.', 'wakalang' );
		}

		return $issues;
	}

	/**
	 * Whether a post is a GFMR self-translating (multilingual) post.
	 *
	 * @param int $object_id Post id.
	 * @return bool
	 */
	protected function gfmr_post_is_multilingual( $object_id ) {
		return ! empty( $this->gfmr_post_prefixes( $object_id ) );
	}

	/**
	 * The 2-letter language prefixes a GFMR post carries variants for (fail-safe:
	 * empty on any error so we never wrongly hide the meta box).
	 *
	 * @param int $object_id Post id.
	 * @return string[]
	 */
	protected function gfmr_post_prefixes( $object_id ) {
		$object_id = (int) $object_id;
		if ( $object_id <= 0 || ! class_exists( self::GFMR_MULTILINGUAL_CLASS ) ) {
			return array();
		}

		$instance = call_user_func( array( self::GFMR_MULTILINGUAL_CLASS, 'get_instance' ) );
		if ( ! is_object( $instance ) || ! method_exists( $instance, 'get_post_available_languages' ) ) {
			return array();
		}

		$languages = $instance->get_post_available_languages( $object_id );
		if ( ! is_array( $languages ) ) {
			return array();
		}

		$prefixes = array();
		foreach ( $languages as $language ) {
			$prefix = $this->two_letter( $language );
			if ( '' !== $prefix ) {
				$prefixes[] = $prefix;
			}
		}

		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * GFMR's multilingual settings, or null when unreadable.
	 *
	 * @return array{url_mode:string,supported:string[],default:string,hide_default:bool,switcher:bool}|null
	 */
	protected function gfmr_config() {
		if ( ! class_exists( self::GFMR_SETTINGS_CLASS ) ) {
			return null;
		}

		$settings = call_user_func( array( self::GFMR_SETTINGS_CLASS, 'get_instance' ) );
		if ( ! is_object( $settings ) || ! method_exists( $settings, 'get' ) ) {
			return null;
		}

		$supported = array();
		foreach ( (array) $settings->get( 'multilingual_supported_languages', array() ) as $code ) {
			$prefix = $this->two_letter( $code );
			if ( '' !== $prefix ) {
				$supported[] = $prefix;
			}
		}

		$switcher = $settings->get( 'multilingual_switcher_inline', true )
			|| $settings->get( 'multilingual_switcher_header', false )
			|| $settings->get( 'multilingual_switcher_footer', false );

		return array(
			'url_mode'     => (string) $settings->get( 'multilingual_url_mode', '' ),
			'supported'    => array_values( array_unique( $supported ) ),
			'default'      => $this->two_letter( $settings->get( 'multilingual_default_language', '' ) ),
			'hide_default' => (bool) $settings->get( 'multilingual_hide_default_lang', false ),
			'switcher'     => (bool) $switcher,
		);
	}

	/**
	 * Normalise a language code/prefix to a GFMR-compatible 2-letter code, or ''
	 * when it is not a plain 2-letter code (no silent truncation — a non-2-letter
	 * value is treated as incompatible).
	 *
	 * @param mixed $code Code or prefix.
	 * @return string
	 */
	private function two_letter( $code ) {
		$code = strtolower( (string) $code );

		return preg_match( '/^[a-z]{2}$/', $code ) ? $code : '';
	}
}
