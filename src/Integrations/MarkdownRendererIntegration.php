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
use WakaLang\Translation\TranslationRepository;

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
 * **Ownership (Issue #868).** "GFMR renders this post's Markdown" and "GFMR owns
 * this post's translation variants" are different facts. A post is treated as
 * GFMR self-translating only when (a) GFMR reports **two or more distinct language
 * variants** for it, and (b) it has **no WakaLang native translation relation**
 * (a translation group with another post). A single-language GFMR post
 * (`availableLanguages: ["ja"]`) is just rendered by GFMR, and a post linked to
 * another post through WakaLang is routed by that relation — so a 1-language =
 * 1-post pair is never taken over by the GFMR cooperation.
 *
 * Coupling note: `gfmr_multilingual_taxonomy_current_language` and the query
 * filter `gfmr_post_language_variants` are documented GFMR extension points (the
 * latter is read first; the internal `GFMR_Multilingual::get_post_available_languages()`
 * is only a fallback for a GFMR that does not register it). The `GFMR_Settings` keys
 * are GFMR-internal; every access is guarded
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
	 * GFMR's public query filter for a post's language variants.
	 */
	const GFMR_VARIANTS_FILTER = 'gfmr_post_language_variants';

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
	 * Translation links (native-relation lookup), or null when unavailable.
	 *
	 * @var TranslationRepository|null
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository         $repository   Language registry.
	 * @param Options                    $options      Options gateway.
	 * @param UrlBuilder                 $builder      Prefix swapper.
	 * @param UrlResolver                $resolver     Request-context URL resolver.
	 * @param LanguageContext            $context      Current-language context.
	 * @param TranslationRepository|null $translations Translation links; used to detect a WakaLang native relation.
	 */
	public function __construct(
		LanguageRepository $repository,
		Options $options,
		UrlBuilder $builder,
		UrlResolver $resolver,
		LanguageContext $context,
		?TranslationRepository $translations = null
	) {
		$this->repository   = $repository;
		$this->options      = $options;
		$this->builder      = $builder;
		$this->resolver     = $resolver;
		$this->context      = $context;
		$this->translations = $translations;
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

		// A post GFMR renders in several languages is served under each of those
		// prefixes (Issue #878). Registered before the alignment gate: serving the
		// post is what GFMR-only sites already did, so a settings mismatch must not
		// turn those URLs into 404s.
		add_filter( 'wakalang_post_served_in_language', array( $this, 'filter_post_served_in_language' ), 10, 3 );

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

		// Canonical: keep the SEO plugin (or core) as the only emitter, but move its
		// URL to the viewed language of a self-translating post (Issue #1053).
		add_filter( 'rank_math/frontend/canonical', array( $this, 'filter_canonical' ), 20 );
		add_filter( 'wpseo_canonical', array( $this, 'filter_canonical' ), 20 );
		add_filter( 'get_canonical_url', array( $this, 'filter_core_canonical' ), 20, 2 );

		// SEO title / meta description: a self-translating post keeps one value
		// per language, so `/en/<slug>/` does not show the Japanese description
		// (Issue #1094). The values still reach the page through the existing
		// SEO-plugin / core path of `Seo\SeoMetaRenderer`.
		add_filter( 'wakalang_seo_meta_language_variants', array( $this, 'filter_seo_language_variants' ), 10, 2 );
	}

	/**
	 * The non-default WakaLang languages a self-translating post serves itself.
	 *
	 * @param mixed $codes     Language codes declared so far.
	 * @param int   $object_id Post id.
	 * @return mixed
	 */
	public function filter_seo_language_variants( $codes, $object_id ) {
		$prefixes = $this->self_translating_prefixes( (int) $object_id );
		if ( empty( $prefixes ) ) {
			return $codes;
		}

		$codes   = is_array( $codes ) ? $codes : array();
		$default = $this->repository->default_code();
		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() === $default ) {
				continue;
			}

			if ( in_array( $this->two_letter( $language->url_prefix() ), $prefixes, true ) ) {
				$codes[] = $language->code();
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Point the canonical of a self-translating post at the viewed language.
	 *
	 * `/en/<slug>/` of a GFMR post with an English variant is that variant and
	 * is advertised in hreflang, but SEO plugins build the canonical from the
	 * post permalink, i.e. the default-language URL. Only the URL is changed, so
	 * the page still carries the single canonical tag its SEO plugin emits.
	 *
	 * @param mixed $canonical Canonical URL (Rank Math / Yoast may pass false).
	 * @return mixed
	 */
	public function filter_canonical( $canonical ) {
		if ( is_admin() || ! is_singular() ) {
			return $canonical;
		}

		return $this->localize_canonical( $canonical, (int) get_queried_object_id() );
	}

	/**
	 * Core `get_canonical_url` variant: only for the queried post itself.
	 *
	 * @param mixed $canonical Canonical URL.
	 * @param mixed $post      Post the canonical was built for.
	 * @return mixed
	 */
	public function filter_core_canonical( $canonical, $post = null ) {
		if ( is_admin() || ! is_singular() ) {
			return $canonical;
		}

		$queried = (int) get_queried_object_id();
		if ( ! $post instanceof \WP_Post || (int) $post->ID !== $queried ) {
			return $canonical;
		}

		return $this->localize_canonical( $canonical, $queried );
	}

	/**
	 * Rebuild a canonical URL under the current language when the post carries a
	 * GFMR variant for it; unchanged otherwise.
	 *
	 * @param mixed $canonical Canonical URL.
	 * @param int   $object_id Post id.
	 * @return mixed
	 */
	private function localize_canonical( $canonical, $object_id ) {
		if ( ! is_string( $canonical ) || '' === $canonical || $object_id <= 0 ) {
			return $canonical;
		}

		$current = $this->repository->get( $this->context->get_current_language() );
		if ( null === $current || $current->code() === $this->repository->default_code() ) {
			return $canonical;
		}

		$prefixes = $this->self_translating_prefixes( $object_id );
		if ( ! in_array( $this->two_letter( $current->url_prefix() ), $prefixes, true ) ) {
			return $canonical;
		}

		return $this->builder->build( $canonical, $current->code() );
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

		$prefixes = $this->self_translating_prefixes( $object_id );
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

		$prefixes = $this->self_translating_prefixes( $object_id );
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
	 * Serve a self-translating post under each of its GFMR language prefixes
	 * (Issue #878): `/en/<slug>/` of a post that carries an English variant is
	 * that variant, not another language's content under an English URL.
	 *
	 * @param bool   $served    Whether the post is served in the language.
	 * @param int    $object_id Post id.
	 * @param string $language  Language code of the URL prefix.
	 * @return bool
	 */
	public function filter_post_served_in_language( $served, $object_id, $language ) {
		if ( $served ) {
			return true;
		}

		$prefixes = $this->self_translating_prefixes( (int) $object_id );
		if ( empty( $prefixes ) ) {
			return false;
		}

		$target = $this->repository->get( (string) $language );

		return null !== $target && in_array( $this->two_letter( $target->url_prefix() ), $prefixes, true );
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
		return ! empty( $this->self_translating_prefixes( $object_id ) );
	}

	/**
	 * The language prefixes of a post that GFMR itself translates (self-translating),
	 * or an empty array when WakaLang should treat the post as an ordinary post.
	 *
	 * Empty when the post has a WakaLang native translation relation (that relation
	 * wins), or when GFMR reports fewer than two distinct variants (a single-language
	 * post is rendered by GFMR but not translated by it).
	 *
	 * @param int $object_id Post id.
	 * @return string[]
	 */
	private function self_translating_prefixes( $object_id ) {
		$prefixes = $this->gfmr_post_prefixes( $object_id );
		if ( count( $prefixes ) < 2 ) {
			return array();
		}

		if ( $this->has_native_translation( $object_id ) ) {
			return array();
		}

		return $prefixes;
	}

	/**
	 * Whether the post belongs to a WakaLang translation group with another post.
	 *
	 * @param int $object_id Post id.
	 * @return bool
	 */
	protected function has_native_translation( $object_id ) {
		if ( null === $this->translations ) {
			return false;
		}

		$link = $this->translations->find_for_object( 'post', (int) $object_id );
		if ( null === $link ) {
			return false;
		}

		foreach ( $this->translations->translations_in_group( $link->group_id() ) as $member ) {
			if ( 'post' === $member->object_type() && (int) $member->object_id() !== (int) $object_id ) {
				return true;
			}
		}

		return false;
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
		if ( $object_id <= 0 ) {
			return array();
		}

		$languages = $this->gfmr_post_language_variants( $object_id );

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
	 * The raw language codes GFMR reports for a post.
	 *
	 * Prefers GFMR's public query filter `gfmr_post_language_variants` (the
	 * contract for external multilingual plugins). Falls back to the GFMR-internal
	 * `GFMR_Multilingual::get_post_available_languages()` only when no callback is
	 * registered on that filter (an older GFMR), and to an empty array on any
	 * unexpected shape (fail-closed).
	 *
	 * @param int $object_id Post id (positive).
	 * @return array<int,mixed>
	 */
	private function gfmr_post_language_variants( $object_id ) {
		if ( has_filter( self::GFMR_VARIANTS_FILTER ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- GFMR-owned public filter, constant 'gfmr_post_language_variants'.
			$languages = apply_filters( self::GFMR_VARIANTS_FILTER, array(), $object_id );

			return is_array( $languages ) ? $languages : array();
		}

		if ( ! class_exists( self::GFMR_MULTILINGUAL_CLASS ) ) {
			return array();
		}

		$instance = call_user_func( array( self::GFMR_MULTILINGUAL_CLASS, 'get_instance' ) );
		if ( ! is_object( $instance ) || ! method_exists( $instance, 'get_post_available_languages' ) ) {
			return array();
		}

		$languages = $instance->get_post_available_languages( $object_id );

		return is_array( $languages ) ? $languages : array();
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
