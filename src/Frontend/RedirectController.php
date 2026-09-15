<?php
/**
 * Front-end redirects for language negotiation and switcher cookies.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\BrowserLanguageDetector;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Handles root language negotiation and explicit switch persistence.
 */
class RedirectController {

	use FrontRequestGuard;

	const COOKIE_NAME        = 'wakalang_preferred_language';
	const SWITCH_QUERY_PARAM = 'wakalang_switch_language';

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
	 * Browser-language detector.
	 *
	 * @var BrowserLanguageDetector
	 */
	private $detector;

	/**
	 * URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository      $repository Language registry.
	 * @param Options                 $options    Options gateway.
	 * @param BrowserLanguageDetector $detector   Browser-language detector.
	 * @param UrlBuilder              $builder    URL builder.
	 * @param UrlPrefixParser         $parser     URL prefix parser.
	 */
	public function __construct( LanguageRepository $repository, Options $options, BrowserLanguageDetector $detector, UrlBuilder $builder, UrlPrefixParser $parser ) {
		$this->repository = $repository;
		$this->options    = $options;
		$this->detector   = $detector;
		$this->builder    = $builder;
		$this->parser     = $parser;
	}

	/**
	 * Register front-end redirect hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'handle' ), 1 );
	}

	/**
	 * Handle switch-cookie persistence and root negotiation.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		if ( $this->handle_explicit_switch() ) {
			return;
		}

		$this->maybe_redirect_root();
	}

	/**
	 * Append the explicit-switch marker to a switcher URL.
	 *
	 * Retained for add-on backward compatibility: since Issue #633 the core
	 * switcher emits clean URLs (matching the hreflang alternates) and the
	 * preferred-language cookie is persisted by a front-end script
	 * ({@see self::switch_script_data()}). The query-parameter flow itself
	 * keeps working via {@see self::handle_explicit_switch()}.
	 *
	 * @param string $url  Switcher URL.
	 * @param string $code Target language code.
	 * @return string
	 */
	public function mark_switch_url( $url, $code ) {
		if ( empty( $this->options->get_settings()['store_preferred_language_cookie'] ) ) {
			return $url;
		}

		return add_query_arg( self::SWITCH_QUERY_PARAM, $code, $url );
	}

	/**
	 * Config for the front-end switcher cookie script (Issue #633).
	 *
	 * Mirrors the attributes {@see self::set_preferred_cookie()} writes so the
	 * JS-persisted cookie is indistinguishable from a server-set one; the read
	 * path re-validates the value against the enabled-language registry.
	 *
	 * @return array<string,mixed>
	 */
	public function switch_script_data() {
		$codes = array();

		foreach ( $this->repository->enabled() as $language ) {
			$codes[] = $language->code();
		}

		return array(
			'cookieName'   => self::COOKIE_NAME,
			'codes'        => $codes,
			'cookiePath'   => $this->cookie_path(),
			'cookieDomain' => $this->cookie_domain(),
			'secure'       => (bool) is_ssl(),
			'lifetime'     => defined( 'YEAR_IN_SECONDS' ) ? YEAR_IN_SECONDS : 31536000,
		);
	}

	/**
	 * Persist the explicit switch cookie and redirect to the clean URL.
	 *
	 * @return bool True when handled.
	 */
	private function handle_explicit_switch() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public language-switch link; the value is validated against the enabled-language registry below, no state-changing action is performed.
		$code = isset( $_GET[ self::SWITCH_QUERY_PARAM ] )
			? sanitize_key( wp_unslash( $_GET[ self::SWITCH_QUERY_PARAM ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
			: '';

		if ( '' === $code || ! $this->is_enabled_language( $code ) ) {
			return false;
		}

		if ( ! empty( $this->options->get_settings()['store_preferred_language_cookie'] ) ) {
			$this->set_preferred_cookie( $code );
		}

		$target = remove_query_arg( self::SWITCH_QUERY_PARAM, $this->current_url() );
		wp_safe_redirect( $target, 302 );
		exit;
	}

	/**
	 * Redirect the bare site root to the negotiated language home when enabled.
	 *
	 * @return void
	 */
	private function maybe_redirect_root() {
		if ( empty( $this->options->get_settings()['detect_browser_language_on_root'] ) ) {
			return;
		}

		if ( ! $this->is_site_root_request() ) {
			return;
		}

		if ( null !== $this->parser->parse_from_request() ) {
			return;
		}

		$code   = $this->preferred_cookie_language();
		$source = 'cookie';
		if ( '' === $code ) {
			$code   = $this->detector->detect_from_request();
			$source = 'accept_language';
		}
		if ( '' === $code ) {
			$code   = $this->repository->default_code();
			$source = 'default';
		}

		/**
		 * Filter the language detected for a prefix-less site-root visit.
		 *
		 * Never fires for a prefixed URL — the URL prefix remains the source
		 * of truth (PRODUCT_SPEC §2.1). `$source` is `cookie`,
		 * `accept_language`, or `default`. A returned code that is not an
		 * enabled language is ignored.
		 *
		 * @since 0.6.24
		 *
		 * @param string $code   Negotiated language code.
		 * @param string $source How `$code` was chosen.
		 */
		$filtered = apply_filters( 'wakalang_root_language_detected', $code, $source );
		if ( $this->is_enabled_language( (string) $filtered ) ) {
			$code = (string) $filtered;
		}

		$target = $this->builder->home( $code );
		if ( '' === $target || $this->same_url( $target, $this->current_url() ) ) {
			return;
		}

		$this->send_root_negotiation_cache_headers();
		wp_safe_redirect( $target, 302 );
		exit;
	}

	/**
	 * Prevent shared caches from storing a visitor-specific root negotiation.
	 *
	 * @return void
	 */
	private function send_root_negotiation_cache_headers() {
		if ( headers_sent() ) {
			return;
		}

		nocache_headers();
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private', true );
		header( 'Vary: Accept-Language, Cookie', false );
	}

	/**
	 * Read a valid preferred-language cookie.
	 *
	 * @return string Language code, or ''.
	 */
	private function preferred_cookie_language() {
		if ( empty( $this->options->get_settings()['store_preferred_language_cookie'] ) ) {
			return '';
		}

		$code = isset( $_COOKIE[ self::COOKIE_NAME ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) ) : '';

		return ( '' !== $code && $this->is_enabled_language( $code ) ) ? $code : '';
	}

	/**
	 * Store the preferred language cookie for explicit switch actions.
	 *
	 * @param string $code Language code.
	 * @return void
	 */
	private function set_preferred_cookie( $code ) {
		setcookie(
			self::COOKIE_NAME,
			$code,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => $this->cookie_path(),
				'domain'   => $this->cookie_domain(),
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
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

	/**
	 * Whether a language code is configured and enabled.
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	private function is_enabled_language( $code ) {
		$language = $this->repository->get( $code );

		return null !== $language && $language->is_enabled();
	}

	/**
	 * Whether the current request path is the configured site root.
	 *
	 * @return bool
	 */
	private function is_site_root_request() {
		$request = $this->normalized_path( $this->request_path() );
		$home    = $this->normalized_path( $this->raw_home_url() );

		return $request === $home;
	}

	/**
	 * Current absolute URL.
	 *
	 * @return string
	 */
	private function current_url() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return $this->raw_home_url() . ltrim( $request_uri, '/' );
	}

	/**
	 * Current request path without query or fragment.
	 *
	 * @return string
	 */
	private function request_path() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH );

		return is_string( $path ) ? $path : '/';
	}

	/**
	 * Normalize a URL/path to a leading-slash path without a trailing slash.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	private function normalized_path( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = is_string( $path ) ? $path : '/';
		$path = '/' . trim( $path, '/' );

		return '/' === $path ? '/' : rtrim( $path, '/' );
	}

	/**
	 * Compare URLs by normalized path only.
	 *
	 * @param string $a First URL.
	 * @param string $b Second URL.
	 * @return bool
	 */
	private function same_url( $a, $b ) {
		return $this->normalized_path( $a ) === $this->normalized_path( $b );
	}

	/**
	 * Raw site home URL without WakaLang home_url localization.
	 *
	 * @return string
	 */
	private function raw_home_url() {
		return HomeUrlFilter::raw_home_url();
	}
}
