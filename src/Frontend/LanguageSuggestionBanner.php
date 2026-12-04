<?php
/**
 * Visitor-side language suggestion banner.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageTag;
use WakaLang\Translation\TranslationResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Hands a small front-end script the page's translation availability and lets
 * the visitor's own browser decide whether to surface a "this page is also
 * available in English" bar (Issue #710, PRODUCT_SPEC §2.1).
 *
 * The server side deliberately does nothing visitor-dependent — no cookie
 * reads, no Accept-Language parsing, no redirects. Everything it passes to the
 * script (current language, the languages whose translation of this page
 * actually exists, the message templates) is invariant for the page URL, so a
 * prefixed URL stays fully page-cacheable. The candidate language is picked by
 * the script from `navigator.languages` / the preferred-language cookie, the
 * target URL is read from the hreflang alternates already in the document head
 * (no extra requests), and the dismissal is persisted in a session cookie —
 * all client-side.
 *
 * Off by default (opt-in setting). Never redirects (PRODUCT_SPEC §2.1): it
 * only ever adds a link the visitor can choose to follow. With JavaScript
 * disabled nothing is rendered at all.
 */
class LanguageSuggestionBanner {

	use FrontRequestGuard;

	const STYLE_HANDLE = 'wakalang-suggestion-banner';

	/**
	 * Whether this page has an interactive banner root to emit.
	 *
	 * @var bool
	 */
	private $interactive = false;

	/**
	 * Front-end script performing the browser-side candidate matching.
	 */
	const SCRIPT_HANDLE = 'wakalang-suggestion-banner';

	/**
	 * Localized JS config object for {@see self::SCRIPT_HANDLE}.
	 */
	const CONFIG_NAME = 'wakalangSuggestionBanner';

	/**
	 * Session cookie recording a dismissal ("don't show again this session").
	 */
	const DISMISS_COOKIE = 'wakalang_suggestion_dismissed';

	/**
	 * Placeholder the message template reserves for the target language's name.
	 */
	const MESSAGE_PLACEHOLDER = '%s';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Translation resolution (does a translation of this page actually exist?).
	 *
	 * @var TranslationResolver
	 */
	private $translations;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Per-language string store (the banner message override).
	 *
	 * @var StringTranslations
	 */
	private $strings;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository  $repository  Language registry.
	 * @param Options             $options     Options gateway.
	 * @param TranslationResolver $translations Translation resolution.
	 * @param LanguageContext     $context     Current-language context.
	 * @param StringTranslations  $strings     Per-language string store.
	 */
	public function __construct( LanguageRepository $repository, Options $options, TranslationResolver $translations, LanguageContext $context, StringTranslations $strings ) {
		$this->repository   = $repository;
		$this->options      = $options;
		$this->translations = $translations;
		$this->context      = $context;
		$this->strings      = $strings;
	}

	/**
	 * Hook into wp_enqueue_scripts (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'render_interactive_root' ), 5 );
	}

	/**
	 * Whether the banner script may be considered for the current request.
	 *
	 * @return bool
	 */
	public function should_enqueue() {
		if ( count( $this->repository->enabled() ) < 2 ) {
			return false;
		}

		/**
		 * Filter whether the language suggestion banner may render. (Provisional
		 * — the signature may change before 1.0.)
		 *
		 * @since 0.9.0
		 *
		 * @param bool $enabled The `language_suggestion_banner_enabled` setting.
		 */
		return (bool) apply_filters( 'wakalang_language_suggestion_banner_enabled', $this->options->language_suggestion_banner_enabled() );
	}

	/**
	 * Enqueue the banner stylesheet and config-carrying script.
	 *
	 * Nothing is enqueued when the current page has no translation in another
	 * enabled language — a page that can never show the banner never ships the
	 * script or its config, which also keeps the "no translation, no banner"
	 * acceptance clause true before the JS ever runs.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! $this->should_enqueue() ) {
			return;
		}

		$data = $this->script_data();

		if ( empty( $data['translations'] ) ) {
			return;
		}

		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/frontend/suggestion-banner.css', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false
		);
		wp_enqueue_style( self::STYLE_HANDLE );

		if ( LanguageInteractivity::available() ) {
			LanguageInteractivity::configure( 'banner', $data );
			$this->interactive = true;
			return;
		}
		LanguageInteractivity::enqueue_helper();

		wp_register_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/frontend/suggestion-banner.js', WAKALANG_PLUGIN_FILE ),
			array( LanguageInteractivity::HELPER_HANDLE ),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
		wp_localize_script( self::SCRIPT_HANDLE, self::CONFIG_NAME, $data );
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}

	/**
	 * No visitor data or visible banner is rendered by the server.
	 *
	 * @return void
	 */
	public function render_interactive_root() {
		if ( $this->interactive ) {
			echo '<div hidden data-wp-interactive="wakalang/frontend" data-wp-init="callbacks.suggest" data-wp-on--click="actions.rememberLanguage" data-wp-bind--hidden="state.bannerHidden"></div>';
		}
	}

	/**
	 * Build the localized config for the banner script.
	 *
	 * Every value is invariant for the page URL — the browser decides the
	 * visitor-dependent parts (Issue #710). `translations` carries only the
	 * languages whose translation of this page *exists* (published), because
	 * hreflang alternates can declare a prefix-swapped URL even for a language
	 * with no actual translation; the banner must never point at a language
	 * whose content is missing.
	 *
	 * @return array<string,mixed>
	 */
	public function script_data() {
		$code = $this->context->get_current_language();

		return array(
			'current'         => $code,
			'message'         => $this->message( $code ),
			'translations'    => $this->translation_map( $code ),
			'preferredCookie' => RedirectController::COOKIE_NAME,
			'dismissCookie'   => self::DISMISS_COOKIE,
			'cookiePath'      => $this->cookie_path(),
			'cookieDomain'    => $this->cookie_domain(),
			'secure'          => (bool) is_ssl(),
			'labels'          => array(
				'close'  => __( 'Close', 'wakalang' ),
				'region' => __( 'Language suggestion', 'wakalang' ),
			),
		);
	}

	/**
	 * The languages whose published translation of the current page exists.
	 *
	 * Shaped as `code => { name, tag }` (display name + canonical BCP 47 tag for
	 * the rendered link's hreflang/lang attributes). Singular pages only: for
	 * archives/search there is no single object to translate, so the banner is
	 * never offered there. The current language is skipped — suggesting the
	 * language the visitor is already reading would be nonsense.
	 *
	 * @param string $current_code Current language code.
	 * @return array<string,array<string,string>>
	 */
	private function translation_map( $current_code ) {
		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return array();
		}

		$object_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $object_id <= 0 ) {
			return array();
		}

		$map = array();

		foreach ( $this->repository->enabled() as $language ) {
			$code = $language->code();

			if ( $code === $current_code ) {
				continue;
			}

			$target_id = $this->translations->resolve_object_id( 'post', $object_id, $code );
			if ( null === $target_id ) {
				continue;
			}

			$target_post = function_exists( 'get_post' ) ? get_post( $target_id ) : null;
			if ( null === $target_post || 'publish' !== $target_post->post_status ) {
				continue;
			}

			$map[ $code ] = array(
				'name' => $language->display_name(),
				'tag'  => LanguageTag::canonical( $code ),
			);
		}

		return $map;
	}

	/**
	 * The banner message template for the current language.
	 *
	 * The Tools screen's per-language `banner_message` override wins; otherwise
	 * the gettext default applies, which the locale switch already loads in the
	 * page's language. `%s` is replaced client-side with the target language's
	 * name (the target is only known after the browser-side matching).
	 *
	 * @param string $code Current language code.
	 * @return string
	 */
	private function message( $code ) {
		$stored = $this->strings->get( $code, 'banner_message' );

		if ( null !== $stored && '' !== $stored ) {
			return $stored;
		}

		return sprintf(
			/* translators: %s: target language's display name, e.g. "English". */
			__( 'This page is also available in %s.', 'wakalang' ),
			self::MESSAGE_PLACEHOLDER
		);
	}

	/**
	 * WordPress cookie path, with a defensive fallback for static analysis/tests.
	 *
	 * @return string
	 */
	private function cookie_path() {
		$path = defined( 'COOKIEPATH' ) ? (string) constant( 'COOKIEPATH' ) : '';

		return '' !== $path ? $path : '/';
	}

	/**
	 * WordPress cookie domain, with a defensive fallback for static analysis/tests.
	 *
	 * @return string
	 */
	private function cookie_domain() {
		return defined( 'COOKIE_DOMAIN' ) ? (string) constant( 'COOKIE_DOMAIN' ) : '';
	}
}
